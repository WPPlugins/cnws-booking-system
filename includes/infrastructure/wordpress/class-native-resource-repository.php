<?php
/**
 * Native WPDB resource repository.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

use RuntimeException;
use CNWSBooking\Contracts\ClockInterface;
use CNWSBooking\Contracts\ResourceRepositoryInterface;
use CNWSBooking\Contracts\ResourceStoreInterface;
use CNWSBooking\Core\Resources\Resource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Booking System owns these custom tables. Capacity, locks and idempotency must read the live rows inside
// transactions, so the storage layer queries them directly and deliberately bypasses the object cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Persists and queries canonical standalone resource records. */
final class NativeResourceRepository implements ResourceRepositoryInterface, ResourceStoreInterface {
	/** @var object */
	private $wpdb;

	/** @var ClockInterface */
	private $clock;

	/** @var string */
	private $table;

	/** Construct the native resource repository. */
	public function __construct( $wpdb, ClockInterface $clock ) {
		$this->wpdb  = $wpdb;
		$this->clock = $clock;
		$this->table = DatabaseSchema::table( $wpdb, 'resources' );
	}

	/** Return one resource record or null. */
	public function find( int $resource_id ): ?array {
		$wpdb = $this->wpdb;
		if ( $resource_id < 1 ) {
			return null;
		}
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', $this->table, $resource_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->map_row( $row ) : null;
	}

	/** Return all resources in canonical ID order. */
	public function find_all(): array {
		$wpdb = $this->wpdb;
		return $this->map_rows( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC', $this->table ), ARRAY_A ) );
	}

	/** Return active resources in canonical ID order. */
	public function find_active(): array {
		$wpdb = $this->wpdb;
		return $this->map_rows( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE active = 1 ORDER BY id ASC', $this->table ), ARRAY_A ) );
	}

	/** Return active resources of one validated type. */
	public function find_active_by_type( string $resource_type ): array {
		$wpdb = $this->wpdb;
		$this->validated_type( $resource_type );
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE active = 1 AND type = %s ORDER BY id ASC', $this->table, $resource_type ),
			ARRAY_A
		);

		return $this->map_rows( $rows );
	}

	/** Return deterministic active candidates matching supported criteria. */
	public function find_candidates( array $requirement ): array {
		$type = isset( $requirement['type'] ) ? (string) $requirement['type'] : null;
		if ( null !== $type ) {
			$this->validated_type( $type );
		}
		$resource_id = isset( $requirement['resource_id'] ) ? max( 0, (int) $requirement['resource_id'] ) : null;
		$minimum     = isset( $requirement['minimum_capacity'] ) ? max( 1, (int) $requirement['minimum_capacity'] ) : 1;
		$candidates  = null === $type ? $this->find_active() : $this->find_active_by_type( $type );

		return array_values(
			array_filter(
				$candidates,
				static function ( array $resource ) use ( $resource_id, $minimum ): bool {
					return ( null === $resource_id || (int) $resource['id'] === $resource_id ) && (int) $resource['capacity'] >= $minimum;
				}
			)
		);
	}

	/** Create one validated resource. */
	public function create( array $resource ): int {
		$wpdb  = $this->wpdb;
		$model = Resource::from_array(
			array(
				'id'                    => 1,
				'name'                  => $resource['name'] ?? '',
				'type'                  => $resource['type'] ?? '',
				'active'                => $resource['active'] ?? true,
				'capacity'              => $resource['capacity'] ?? 1,
				'buffer_before_minutes' => $resource['buffer_before_minutes'] ?? 0,
				'buffer_after_minutes'  => $resource['buffer_after_minutes'] ?? 0,
				'duration_percent'      => $resource['duration_percent'] ?? 100,
				'slot_interval_minutes' => $resource['slot_interval_minutes'] ?? 0,
			)
		);
		$now   = $this->timestamp();
		$ok    = $wpdb->insert(
			$this->table,
			array(
				'name'                  => $model->name(),
				'type'                  => $model->type(),
				'active'                => $model->is_active() ? 1 : 0,
				'capacity'              => $model->capacity(),
				'buffer_before_minutes' => $model->buffer_before_minutes(),
				'buffer_after_minutes'  => $model->buffer_after_minutes(),
				'duration_percent'      => $model->duration_percent(),
				'slot_interval_minutes' => $model->slot_interval_minutes(),
				'created_at'            => $now,
				'updated_at'            => $now,
			),
			array( '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s' )
		);
		if ( false === $ok ) {
			throw new RuntimeException( 'Could not create the resource.' );
		}

		return (int) $wpdb->insert_id;
	}

	/** Apply validated changes to one resource. */
	public function update( int $resource_id, array $changes ): bool {
		$wpdb    = $this->wpdb;
		$current = $this->find( $resource_id );
		if ( null === $current ) {
			return false;
		}
		$model  = Resource::from_array( array_merge( $current, $changes, array( 'id' => $resource_id ) ) );
		$result = $wpdb->update(
			$this->table,
			array(
				'name'                  => $model->name(),
				'type'                  => $model->type(),
				'active'                => $model->is_active() ? 1 : 0,
				'capacity'              => $model->capacity(),
				'buffer_before_minutes' => $model->buffer_before_minutes(),
				'buffer_after_minutes'  => $model->buffer_after_minutes(),
				'duration_percent'      => $model->duration_percent(),
				'slot_interval_minutes' => $model->slot_interval_minutes(),
				'updated_at'            => $this->timestamp(),
			),
			array( 'id' => $resource_id ),
			array( '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	/** Deactivate a resource while preserving related schedules and exceptions. */
	public function deactivate( int $resource_id ): bool {
		return $this->update( $resource_id, array( 'active' => false ) );
	}

	/** Validate one type through the domain model. */
	private function validated_type( string $resource_type ): void {
		new Resource( 1, 'Validation', $resource_type );
	}

	/** Map database scalar strings to the public repository record contract. */
	private function map_row( array $row ): array {
		return array(
			'id'                    => (int) $row['id'],
			'name'                  => (string) $row['name'],
			'type'                  => (string) $row['type'],
			'active'                => 1 === (int) $row['active'],
			'capacity'              => max( 1, (int) $row['capacity'] ),
			'buffer_before_minutes' => (int) ( $row['buffer_before_minutes'] ?? 0 ),
			'buffer_after_minutes'  => (int) ( $row['buffer_after_minutes'] ?? 0 ),
			'duration_percent'      => (int) ( $row['duration_percent'] ?? 100 ) > 0 ? (int) ( $row['duration_percent'] ?? 100 ) : 100,
			'slot_interval_minutes' => (int) ( $row['slot_interval_minutes'] ?? 0 ),
		);
	}

	/** Map result rows deterministically. */
	private function map_rows( $rows ): array {
		return array_map( array( $this, 'map_row' ), is_array( $rows ) ? $rows : array() );
	}

	/** Return one local application timestamp for WordPress DATETIME columns. */
	private function timestamp(): string {
		return $this->clock->now()->format( 'Y-m-d H:i:s' );
	}
}
