<?php
/**
 * Native WPDB resource allocation repository.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use CNWSBooking\Contracts\ClockInterface;
use CNWSBooking\Contracts\ResourceAllocationRepositoryInterface;
use CNWSBooking\Core\Occupancy\AllocationSourceIdentity;
use CNWSBooking\Core\Occupancy\ResourceAllocation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Booking System owns these custom tables. Capacity, locks and idempotency must read the live rows inside
// transactions, so the storage layer queries them directly and deliberately bypasses the object cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Maps generic allocations to canonical UTC ledger rows. */
final class NativeResourceAllocationRepository implements ResourceAllocationRepositoryInterface {
	/** @var object */
	private $wpdb;

	/** @var ClockInterface */
	private $clock;

	/** @var string */
	private $table;

	/** Construct the native ledger repository. */
	public function __construct( $wpdb, ClockInterface $clock ) {
		$this->wpdb  = $wpdb;
		$this->clock = $clock;
		$this->table = DatabaseSchema::table( $wpdb, 'resource_allocations' );
	}

	/** Return one allocation record or null. */
	public function find( int $allocation_id ): ?array {
		$wpdb = $this->wpdb;
		if ( $allocation_id < 1 ) {
			return null;
		}
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', $this->table, $allocation_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->map_row( $row ) : null;
	}

	/** Return one allocation by canonical source identity. */
	public function find_by_source( string $source_type, string $source_key ): ?array {
		$wpdb   = $this->wpdb;
		$source = new AllocationSourceIdentity( $source_type, $source_key );
		$row    = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE source_type = %s AND source_key = %s LIMIT 1',
				$this->table,
				$source->type(),
				$source->key()
			),
			ARRAY_A
		);

		return is_array( $row ) ? $this->map_row( $row ) : null;
	}

	/**
	 * Return active allocations whose blocked interval, buffers included, intersects the half-open UTC range.
	 *
	 * The indexed query widens the range by the largest possible buffer; the exact buffer test runs in PHP.
	 */
	public function find_overlapping( int $resource_id, DateTimeImmutable $starts_at, DateTimeImmutable $ends_at, int $exclude_allocation_id = 0 ): array {
		$wpdb = $this->wpdb;
		if ( $resource_id < 1 || $ends_at <= $starts_at ) {
			return array();
		}
		$margin = ResourceAllocation::MAX_BUFFER_MINUTES . ' minutes';
		// An excluded ID of 0 matches no row, so one query serves both cases.
		$rows = $this->map_rows(
			$wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE resource_id = %d AND status = %s AND starts_at < %s AND ends_at > %s AND id != %d ORDER BY starts_at ASC, ends_at ASC, id ASC',
					$this->table,
					$resource_id,
					ResourceAllocation::STATUS_ACTIVE,
					$this->utc( $ends_at->modify( '+' . $margin ) ),
					$this->utc( $starts_at->modify( '-' . $margin ) ),
					max( 0, $exclude_allocation_id )
				),
				ARRAY_A
			)
		);

		return array_values(
			array_filter(
				$rows,
				static function ( array $row ) use ( $starts_at, $ends_at ): bool {
					return ResourceAllocation::from_array( $row )->overlaps( $starts_at, $ends_at );
				}
			)
		);
	}

	/** Return every active allocation intersecting one bounded UTC range. */
	public function find_active_in_range( DateTimeImmutable $starts_at, DateTimeImmutable $ends_at, array $resource_ids = array() ): array {
		$wpdb = $this->wpdb;
		if ( $ends_at <= $starts_at ) {
			return array();
		}
		$resource_ids = $this->positive_ids( $resource_ids );
		if ( empty( $resource_ids ) ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i WHERE status = %s AND starts_at < %s AND ends_at > %s ORDER BY resource_id ASC, starts_at ASC, ends_at ASC, id ASC', $this->table, ResourceAllocation::STATUS_ACTIVE, $this->utc( $ends_at ), $this->utc( $starts_at ) ),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN () placeholders are built for the spread IDs.
				$wpdb->prepare(
					'SELECT * FROM %i WHERE status = %s AND starts_at < %s AND ends_at > %s AND resource_id IN (' . implode( ', ', array_fill( 0, count( $resource_ids ), '%d' ) ) . ') ORDER BY resource_id ASC, starts_at ASC, ends_at ASC, id ASC',
					$this->table,
					ResourceAllocation::STATUS_ACTIVE,
					$this->utc( $ends_at ),
					$this->utc( $starts_at ),
					...$resource_ids
				),
				ARRAY_A
			);
		}

		return $this->map_rows( $rows );
	}

	/** Insert one validated allocation. */
	public function create( array $allocation ): int {
		$wpdb  = $this->wpdb;
		$model = ResourceAllocation::from_array( $allocation );
		$now   = $this->timestamp();
		$ok    = $wpdb->insert(
			$this->table,
			array(
				'resource_id'           => $model->resource_id(),
				'source_type'           => $model->source()->type(),
				'source_key'            => $model->source()->key(),
				'starts_at'             => $this->utc( $model->starts_at() ),
				'ends_at'               => $this->utc( $model->ends_at() ),
				'capacity_units'        => $model->capacity_units(),
				'status'                => $model->status(),
				'buffer_before_minutes' => $model->buffer_before_minutes(),
				'buffer_after_minutes'  => $model->buffer_after_minutes(),
				'created_at'            => $now,
				'updated_at'            => $now,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%s', '%s' )
		);
		if ( false === $ok ) {
			throw new RuntimeException( 'Could not create the resource allocation.' );
		}

		return (int) $wpdb->insert_id;
	}

	/** Replace mutable fields of one validated allocation. */
	public function update( int $allocation_id, array $allocation ): bool {
		$wpdb    = $this->wpdb;
		$current = $this->find( $allocation_id );
		if ( null === $current ) {
			return false;
		}
		$model  = ResourceAllocation::from_array( array_merge( $current, $allocation, array( 'id' => $allocation_id ) ) );
		$result = $wpdb->update(
			$this->table,
			array(
				'resource_id'           => $model->resource_id(),
				'source_type'           => $model->source()->type(),
				'source_key'            => $model->source()->key(),
				'starts_at'             => $this->utc( $model->starts_at() ),
				'ends_at'               => $this->utc( $model->ends_at() ),
				'capacity_units'        => $model->capacity_units(),
				'status'                => $model->status(),
				'buffer_before_minutes' => $model->buffer_before_minutes(),
				'buffer_after_minutes'  => $model->buffer_after_minutes(),
				'updated_at'            => $this->timestamp(),
			),
			array( 'id' => $allocation_id ),
			array( '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%s' ),
			array( '%d' )
		);
		if ( false === $result ) {
			throw new RuntimeException( 'Could not update the resource allocation.' );
		}

		return true;
	}

	/** Mark one source allocation released without deleting history. */
	public function release_by_source( string $source_type, string $source_key ): bool {
		$record = $this->find_by_source( $source_type, $source_key );
		if ( null === $record ) {
			return false;
		}

		return $this->update( (int) $record['id'], array( 'status' => ResourceAllocation::STATUS_RELEASED ) );
	}

	/** Map one row to the storage-neutral repository record. */
	private function map_row( array $row ): array {
		return ResourceAllocation::from_array(
			array(
				'id'                    => (int) $row['id'],
				'resource_id'           => (int) $row['resource_id'],
				'source_type'           => (string) $row['source_type'],
				'source_key'            => (string) $row['source_key'],
				'starts_at'             => (string) $row['starts_at'],
				'ends_at'               => (string) $row['ends_at'],
				'capacity_units'        => (int) $row['capacity_units'],
				'status'                => (string) $row['status'],
				'created_at'            => (string) $row['created_at'],
				'updated_at'            => (string) $row['updated_at'],
				'buffer_before_minutes' => (int) ( $row['buffer_before_minutes'] ?? 0 ),
				'buffer_after_minutes'  => (int) ( $row['buffer_after_minutes'] ?? 0 ),
			)
		)->to_array();
	}

	/** Map result rows deterministically. */
	private function map_rows( $rows ): array {
		return array_map( array( $this, 'map_row' ), is_array( $rows ) ? $rows : array() );
	}

	/** Format one concrete instant for the UTC DATETIME column. */
	private function utc( DateTimeImmutable $date_time ): string {
		return $date_time->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/** Return one UTC audit timestamp. */
	private function timestamp(): string {
		return $this->utc( $this->clock->now() );
	}

	/** Normalize a caller-supplied ID list before building prepared IN clauses. */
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
