<?php
/**
 * Native WPDB reservation phase repository.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use CNWSBooking\Contracts\ClockInterface;
use CNWSBooking\Contracts\PhaseRepositoryInterface;
use CNWSBooking\Core\Reservations\PhaseResourceRequirement;
use CNWSBooking\Core\Reservations\ReservationPhase;
use CNWSBooking\Core\Services\ServicePhaseTemplate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Booking System owns these custom tables. Capacity, locks and idempotency must read the live rows inside
// transactions, so the storage layer queries them directly and deliberately bypasses the object cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Persists immutable phase and concrete resource-requirement snapshots. */
final class NativePhaseRepository implements PhaseRepositoryInterface {
	/** @var object */
	private $wpdb;
	/** @var ClockInterface */
	private $clock;
	/** @var array<string,string> */
	private $tables;

	public function __construct( $wpdb, ClockInterface $clock ) {
		$this->wpdb   = $wpdb;
		$this->clock  = $clock;
		$this->tables = DatabaseSchema::tables( $wpdb );
	}

	public function get_definition_phases( int $service_definition_id ): array {
		$wpdb = $this->wpdb;
		if ( $service_definition_id < 1 ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE service_definition_id = %d ORDER BY sequence ASC, id ASC',
				$this->tables['service_phase_templates'],
				$service_definition_id
			),
			ARRAY_A
		);

		return array_map(
			static function ( array $row ): array {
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
			},
			is_array( $rows ) ? $rows : array()
		);
	}

	public function get_reservation_phases( int $reservation_id ): array {
		$wpdb = $this->wpdb;
		if ( $reservation_id < 1 ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE reservation_id = %d ORDER BY sequence ASC, id ASC',
				$this->tables['reservation_phases'],
				$reservation_id
			),
			ARRAY_A
		);

		return array_map( array( $this, 'map_phase' ), is_array( $rows ) ? $rows : array() );
	}

	/** Return all requested reservation phases with one bounded query. */
	public function get_reservation_phases_batch( array $reservation_ids ): array {
		$wpdb            = $this->wpdb;
		$reservation_ids = $this->positive_ids( $reservation_ids );
		$result          = array_fill_keys( $reservation_ids, array() );
		if ( empty( $reservation_ids ) ) {
			return $result;
		}
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN () placeholders are built for the spread IDs.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE reservation_id IN (' . implode( ', ', array_fill( 0, count( $reservation_ids ), '%d' ) ) . ') ORDER BY reservation_id ASC, sequence ASC, id ASC', $this->tables['reservation_phases'], ...$reservation_ids ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$result[ (int) $row['reservation_id'] ][] = $this->map_phase( $row );
		}

		return $result;
	}

	public function replace_reservation_phases( int $reservation_id, array $phases ): void {
		$wpdb = $this->wpdb;
		if ( $reservation_id < 1 ) {
			throw new RuntimeException( 'Reservation phases require an existing reservation ID.' );
		}
		foreach ( $this->get_reservation_phases( $reservation_id ) as $existing ) {
			$this->delete_where( $this->tables['phase_resource_requirements'], array( 'reservation_phase_id' => (int) $existing['id'] ) );
		}
		$this->delete_where( $this->tables['reservation_phases'], array( 'reservation_id' => $reservation_id ) );
		$now = $this->timestamp();
		foreach ( $phases as $phase ) {
			$model = ReservationPhase::from_array(
				array_merge(
					$phase,
					array(
						'id'             => 0,
						'reservation_id' => $reservation_id,
					)
				)
			);
			$ok    = $wpdb->insert(
				$this->tables['reservation_phases'],
				array(
					'reservation_id'    => $reservation_id,
					'sequence'          => $model->sequence(),
					'title'             => $model->to_array()['title'],
					'phase_kind'        => $model->to_array()['phase_kind'],
					'starts_at'         => $this->utc( $model->starts_at() ),
					'ends_at'           => $this->utc( $model->ends_at() ),
					'customer_occupied' => $model->to_array()['customer_occupied'] ? 1 : 0,
					'created_at'        => $now,
					'updated_at'        => $now,
				)
			);
			if ( false === $ok ) {
				throw new RuntimeException( 'Could not persist reservation phases.' );
			}
		}
	}

	public function get_phase_requirements( int $reservation_phase_id ): array {
		$wpdb = $this->wpdb;
		if ( $reservation_phase_id < 1 ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE reservation_phase_id = %d ORDER BY resource_id ASC, id ASC',
				$this->tables['phase_resource_requirements'],
				$reservation_phase_id
			),
			ARRAY_A
		);

		return array_map( array( $this, 'map_requirement' ), is_array( $rows ) ? $rows : array() );
	}

	/** Return all requested phase requirements with one bounded query. */
	public function get_phase_requirements_batch( array $phase_ids ): array {
		$wpdb      = $this->wpdb;
		$phase_ids = $this->positive_ids( $phase_ids );
		$result    = array_fill_keys( $phase_ids, array() );
		if ( empty( $phase_ids ) ) {
			return $result;
		}
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN () placeholders are built for the spread IDs.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE reservation_phase_id IN (' . implode( ', ', array_fill( 0, count( $phase_ids ), '%d' ) ) . ') ORDER BY reservation_phase_id ASC, resource_id ASC, id ASC', $this->tables['phase_resource_requirements'], ...$phase_ids ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$result[ (int) $row['reservation_phase_id'] ][] = $this->map_requirement( $row );
		}

		return $result;
	}

	public function get_reservation_requirements( int $reservation_id ): array {
		$requirements = array();
		foreach ( $this->get_reservation_phases( $reservation_id ) as $phase ) {
			$requirements[ (int) $phase['id'] ] = $this->get_phase_requirements( (int) $phase['id'] );
		}

		return $requirements;
	}

	public function replace_phase_requirements( int $reservation_phase_id, array $requirements ): void {
		$wpdb = $this->wpdb;
		if ( $reservation_phase_id < 1 ) {
			throw new RuntimeException( 'Resource requirements require an existing phase ID.' );
		}
		$this->delete_where( $this->tables['phase_resource_requirements'], array( 'reservation_phase_id' => $reservation_phase_id ) );
		$now = $this->timestamp();
		foreach ( $requirements as $requirement ) {
			$model = PhaseResourceRequirement::from_array(
				array_merge(
					$requirement,
					array(
						'id'                   => 0,
						'reservation_phase_id' => $reservation_phase_id,
					)
				)
			);
			$ok    = $wpdb->insert(
				$this->tables['phase_resource_requirements'],
				array(
					'reservation_phase_id'  => $reservation_phase_id,
					'resource_id'           => $model->resource_id(),
					'capacity_units'        => $model->capacity_units(),
					'continuity_key'        => $model->continuity_key(),
					'buffer_before_minutes' => $model->buffer_before_minutes(),
					'buffer_after_minutes'  => $model->buffer_after_minutes(),
					'created_at'            => $now,
					'updated_at'            => $now,
				)
			);
			if ( false === $ok ) {
				throw new RuntimeException( 'Could not persist phase resource requirements.' );
			}
		}
	}

	private function map_phase( array $row ): array {
		return ReservationPhase::from_array(
			array(
				'id'                => (int) $row['id'],
				'reservation_id'    => (int) $row['reservation_id'],
				'sequence'          => (int) $row['sequence'],
				'title'             => (string) $row['title'],
				'phase_kind'        => (string) $row['phase_kind'],
				'starts_at'         => (string) $row['starts_at'],
				'ends_at'           => (string) $row['ends_at'],
				'customer_occupied' => 1 === (int) $row['customer_occupied'],
				'created_at'        => (string) $row['created_at'],
				'updated_at'        => (string) $row['updated_at'],
			)
		)->to_array();
	}

	private function map_requirement( array $row ): array {
		return PhaseResourceRequirement::from_array(
			array(
				'id'                    => (int) $row['id'],
				'reservation_phase_id'  => (int) $row['reservation_phase_id'],
				'resource_id'           => (int) $row['resource_id'],
				'capacity_units'        => (int) $row['capacity_units'],
				'continuity_key'        => null === $row['continuity_key'] ? null : (string) $row['continuity_key'],
				'buffer_before_minutes' => isset( $row['buffer_before_minutes'] ) ? (int) $row['buffer_before_minutes'] : null,
				'buffer_after_minutes'  => isset( $row['buffer_after_minutes'] ) ? (int) $row['buffer_after_minutes'] : null,
				'created_at'            => (string) $row['created_at'],
				'updated_at'            => (string) $row['updated_at'],
			)
		)->to_array();
	}

	private function delete_where( string $table, array $where ): void {
		$wpdb = $this->wpdb;
		if ( false === $wpdb->delete( $table, $where ) ) {
			throw new RuntimeException( 'Could not replace reservation snapshot rows.' );
		}
	}

	private function utc( DateTimeImmutable $date_time ): string {
		return $date_time->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	private function timestamp(): string {
		return $this->utc( $this->clock->now() );
	}

	private function positive_ids( array $ids ): array {
		$ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $ids ),
					static function ( int $id ): bool {
						return $id > 0;
					}
				)
			)
		);
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}
}
