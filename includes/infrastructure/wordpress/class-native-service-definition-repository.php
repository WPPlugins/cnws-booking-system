<?php
/**
 * Native WPDB service-definition aggregate repository.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use CNWSBooking\Contracts\ClockInterface;
use CNWSBooking\Contracts\ServiceDefinitionRepositoryInterface;
use CNWSBooking\Contracts\TransactionManagerInterface;
use CNWSBooking\Core\Services\ServiceDefinition;
use CNWSBooking\Core\Services\ServicePhaseTemplate;
use CNWSBooking\Core\Services\ServiceRequirementTemplate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Booking System owns these custom tables. Capacity, locks and idempotency must read the live rows inside
// transactions, so the storage layer queries them directly and deliberately bypasses the object cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Owns reusable definition templates while leaving reservation snapshots untouched. */
final class NativeServiceDefinitionRepository implements ServiceDefinitionRepositoryInterface {
	/** @var object */ private $wpdb;
	/** @var TransactionManagerInterface */ private $transactions;
	/** @var ClockInterface */ private $clock;
	/** @var array<string,string> */ private $tables;

	public function __construct( $wpdb, TransactionManagerInterface $transactions, ClockInterface $clock ) {
		$this->wpdb         = $wpdb;
		$this->transactions = $transactions;
		$this->clock        = $clock;
		$this->tables       = DatabaseSchema::tables( $wpdb );
	}

	public function find( int $definition_id ): ?array {
		$wpdb = $this->wpdb;
		if ( $definition_id < 1 ) {
			return null;
		}
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', $this->tables['service_definitions'], $definition_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->map_definition( $row ) : null;
	}

	public function find_active(): array {
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE active = 1 ORDER BY id ASC', $this->tables['service_definitions'] ), ARRAY_A );
		return array_map( array( $this, 'map_definition' ), is_array( $rows ) ? $rows : array() );
	}

	public function get_phase_templates( int $definition_id ): array {
		$wpdb = $this->wpdb;
		if ( $definition_id < 1 ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE service_definition_id = %d ORDER BY sequence ASC, id ASC',
				$this->tables['service_phase_templates'],
				$definition_id
			),
			ARRAY_A
		);

		return array_map( array( $this, 'map_phase' ), is_array( $rows ) ? $rows : array() );
	}

	public function get_phase_requirements( int $phase_template_id ): array {
		$wpdb = $this->wpdb;
		if ( $phase_template_id < 1 ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE phase_template_id = %d ORDER BY id ASC',
				$this->tables['service_phase_requirements'],
				$phase_template_id
			),
			ARRAY_A
		);

		return array_map( array( $this, 'map_requirement' ), is_array( $rows ) ? $rows : array() );
	}

	public function get_aggregate( int $definition_id ): ?array {
		$definition = $this->find( $definition_id );
		if ( null === $definition ) {
			return null;
		}
		$phases = $this->get_phase_templates( $definition_id );
		foreach ( $phases as $index => $phase ) {
			$phases[ $index ]['requirements'] = $this->get_phase_requirements( (int) $phase['id'] );
		}
		$definition['phases'] = $phases;

		return $definition;
	}

	public function save_aggregate( array $aggregate ): int {
		$wpdb          = $this->wpdb;
		$prepared      = $this->prepare_aggregate( $aggregate );
		$definition    = $prepared['definition'];
		$definition_id = $definition->id();
		if ( $definition_id > 0 && null === $this->find( $definition_id ) ) {
			throw new InvalidArgumentException( 'Cannot replace a missing service definition.' );
		}

		$this->transactions->begin();
		try {
			$now = $this->timestamp();
			if ( $definition_id < 1 ) {
				$ok = $wpdb->insert(
					$this->tables['service_definitions'],
					array(
						'name'                  => $definition->name(),
						'service_type'          => $definition->type(),
						'active'                => $definition->is_active() ? 1 : 0,
						'provenance_state'      => ServiceDefinition::PROVENANCE_COMPLETE,
						'slot_interval_minutes' => $definition->slot_interval_minutes(),
						'created_at'            => $now,
						'updated_at'            => $now,
					)
				);
				if ( false === $ok ) {
					throw new RuntimeException( 'Could not create the service definition.' );
				}
				$definition_id = (int) $wpdb->insert_id;
			} else {
				$updated = $wpdb->update(
					$this->tables['service_definitions'],
					array(
						'name'                  => $definition->name(),
						'service_type'          => $definition->type(),
						'active'                => $definition->is_active() ? 1 : 0,
						'slot_interval_minutes' => $definition->slot_interval_minutes(),
						'updated_at'            => $now,
					),
					array( 'id' => $definition_id )
				);
				if ( false === $updated ) {
					throw new RuntimeException( 'Could not update the service definition.' );
				}
				$this->delete_templates( $definition_id );
			}

			foreach ( $prepared['phases'] as $bundle ) {
				$phase  = $bundle['phase'];
				$fields = $phase->to_array();
				$ok     = $wpdb->insert(
					$this->tables['service_phase_templates'],
					array(
						'service_definition_id' => $definition_id,
						'sequence'              => $phase->sequence(),
						'title'                 => $fields['title'],
						'duration_minutes'      => $phase->duration_minutes(),
						'phase_kind'            => $fields['phase_kind'],
						'customer_occupied'     => $fields['customer_occupied'] ? 1 : 0,
						'created_at'            => $now,
						'updated_at'            => $now,
					)
				);
				if ( false === $ok ) {
					throw new RuntimeException( 'Could not persist service phase templates.' );
				}
				$phase_template_id = (int) $wpdb->insert_id;
				foreach ( $bundle['requirements'] as $requirement ) {
					$ok = $wpdb->insert(
						$this->tables['service_phase_requirements'],
						array(
							'phase_template_id' => $phase_template_id,
							'requirement_key'   => $requirement->key(),
							'requirement_kind'  => $requirement->kind(),
							'resource_type'     => $requirement->resource_type(),
							'exact_resource_id' => $requirement->exact_resource_id(),
							'capacity_units'    => $requirement->capacity_units(),
							'continuity_key'    => $requirement->continuity_key(),
							'required'          => 1,
							'created_at'        => $now,
							'updated_at'        => $now,
						)
					);
					if ( false === $ok ) {
						throw new RuntimeException( 'Could not persist service requirement templates.' );
					}
				}
			}
			$this->transactions->commit();

			return $definition_id;
		} catch ( Throwable $error ) {
			$this->transactions->rollback();
			throw $error;
		}
	}

	public function deactivate( int $definition_id ): bool {
		$wpdb = $this->wpdb;
		if ( null === $this->find( $definition_id ) ) {
			return false;
		}
		$result = $wpdb->update(
			$this->tables['service_definitions'],
			array(
				'active'     => 0,
				'updated_at' => $this->timestamp(),
			),
			array( 'id' => $definition_id )
		);
		if ( false === $result ) {
			throw new RuntimeException( 'Could not deactivate the service definition.' );
		}

		return true;
	}

	public function delete_aggregate( int $definition_id ): void {
		$wpdb = $this->wpdb;
		if ( null === $this->find( $definition_id ) ) {
			throw new RuntimeException( 'Cannot delete a missing Service Definition.' );
		}
		$this->delete_templates( $definition_id );
		if ( false === $wpdb->delete( $this->tables['service_definitions'], array( 'id' => $definition_id ) ) ) {
			throw new RuntimeException( 'Could not delete the Service Definition.' );
		}
	}

	/** Validate the entire replacement before opening its transaction. */
	private function prepare_aggregate( array $aggregate ): array {
		$definition = ServiceDefinition::from_array( $aggregate );
		$bundles    = array();
		$sequences  = array();
		foreach ( $aggregate['phases'] ?? array() as $phase_record ) {
			$phase = ServicePhaseTemplate::from_array(
				array_merge( $phase_record, array( 'service_definition_id' => $definition->id() ) )
			);
			if ( isset( $sequences[ $phase->sequence() ] ) ) {
				throw new InvalidArgumentException( 'Phase template sequences must be unique.' );
			}
			$sequences[ $phase->sequence() ] = true;
			$keys                            = array();
			$requirements                    = array();
			foreach ( $phase_record['requirements'] ?? array() as $requirement_record ) {
				$requirement = ServiceRequirementTemplate::from_array(
					array_merge( $requirement_record, array( 'phase_template_id' => $phase->id() ) )
				);
				if ( isset( $keys[ $requirement->key() ] ) ) {
					throw new InvalidArgumentException( 'Requirement keys must be unique inside one phase.' );
				}
				$keys[ $requirement->key() ] = true;
				$requirements[]              = $requirement;
			}
			$bundles[] = array(
				'phase'        => $phase,
				'requirements' => $requirements,
			);
		}
		if ( empty( $bundles ) ) {
			throw new InvalidArgumentException( 'A service definition requires at least one phase template.' );
		}
		usort(
			$bundles,
			static function ( array $left, array $right ): int {
				return $left['phase']->sequence() <=> $right['phase']->sequence();
			}
		);

		return array(
			'definition' => $definition,
			'phases'     => $bundles,
		);
	}

	private function delete_templates( int $definition_id ): void {
		$wpdb = $this->wpdb;
		foreach ( $this->get_phase_templates( $definition_id ) as $phase ) {
			if ( false === $wpdb->delete( $this->tables['service_phase_requirements'], array( 'phase_template_id' => (int) $phase['id'] ) ) ) {
				throw new RuntimeException( 'Could not replace service requirement templates.' );
			}
		}
		if ( false === $wpdb->delete( $this->tables['service_phase_templates'], array( 'service_definition_id' => $definition_id ) ) ) {
			throw new RuntimeException( 'Could not replace service phase templates.' );
		}
	}

	private function map_definition( array $row ): array {
		return ServiceDefinition::from_array(
			array(
				'id'                    => (int) $row['id'],
				'name'                  => (string) $row['name'],
				'service_type'          => (string) $row['service_type'],
				'active'                => 1 === (int) $row['active'],
				'provenance_state'      => (string) ( $row['provenance_state'] ?? ServiceDefinition::PROVENANCE_COMPLETE ),
				'slot_interval_minutes' => isset( $row['slot_interval_minutes'] ) ? (int) $row['slot_interval_minutes'] : null,
				'created_at'            => (string) $row['created_at'],
				'updated_at'            => (string) $row['updated_at'],
			)
		)->to_array();
	}

	private function map_phase( array $row ): array {
		return ServicePhaseTemplate::from_array(
			array(
				'id'                    => (int) $row['id'],
				'service_definition_id' => (int) $row['service_definition_id'],
				'sequence'              => (int) $row['sequence'],
				'title'                 => (string) $row['title'],
				'duration_minutes'      => (int) $row['duration_minutes'],
				'phase_kind'            => (string) $row['phase_kind'],
				'customer_occupied'     => 1 === (int) $row['customer_occupied'],
				'created_at'            => (string) $row['created_at'],
				'updated_at'            => (string) $row['updated_at'],
			)
		)->to_array();
	}

	private function map_requirement( array $row ): array {
		return ServiceRequirementTemplate::from_array(
			array(
				'id'                => (int) $row['id'],
				'phase_template_id' => (int) $row['phase_template_id'],
				'requirement_key'   => (string) $row['requirement_key'],
				'requirement_kind'  => (string) $row['requirement_kind'],
				'resource_type'     => $row['resource_type'],
				'exact_resource_id' => $row['exact_resource_id'],
				'capacity_units'    => (int) $row['capacity_units'],
				'continuity_key'    => $row['continuity_key'],
				'required'          => 1 === (int) $row['required'],
				'created_at'        => (string) $row['created_at'],
				'updated_at'        => (string) $row['updated_at'],
			)
		)->to_array();
	}

	private function timestamp(): string {
		return $this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
