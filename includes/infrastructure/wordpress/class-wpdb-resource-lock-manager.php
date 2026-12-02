<?php
/**
 * MySQL advisory resource lock manager.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

use InvalidArgumentException;
use CNWSBooking\Contracts\ResourceLockManagerInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Booking System owns these custom tables. Capacity, locks and idempotency must read the live rows inside
// transactions, so the storage layer queries them directly and deliberately bypasses the object cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Acquires resource-scoped advisory locks in ascending resource-ID order. */
final class WpdbResourceLockManager implements ResourceLockManagerInterface {
	/** @var object */
	private $wpdb;

	/** @var array<int,bool> */
	private $held = array();

	/** Construct a lock manager for one WPDB connection. */
	public function __construct( $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/** Acquire all unique resource IDs and unwind partial acquisition on failure. */
	public function acquire( array $lock_keys, int $timeout_seconds = 5 ): bool {
		$wpdb         = $this->wpdb;
		$resource_ids = $this->resource_ids( $lock_keys );
		if ( $timeout_seconds < 0 ) {
			throw new InvalidArgumentException( 'Resource lock timeout cannot be negative.' );
		}
		$acquired = array();
		foreach ( $resource_ids as $resource_id ) {
			if ( isset( $this->held[ $resource_id ] ) ) {
				continue;
			}
			$result = $wpdb->get_var(
				$wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $this->name( $resource_id ), $timeout_seconds )
			);
			if ( 1 !== (int) $result ) {
				$this->release( $acquired );
				return false;
			}
			$this->held[ $resource_id ] = true;
			$acquired[]                 = $resource_id;
		}

		return true;
	}

	/** Release only locks held by this manager, in reverse deterministic order. */
	public function release( array $lock_keys ): void {
		$wpdb         = $this->wpdb;
		$resource_ids = array_reverse( $this->resource_ids( $lock_keys ) );
		foreach ( $resource_ids as $resource_id ) {
			if ( ! isset( $this->held[ $resource_id ] ) ) {
				continue;
			}
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name( $resource_id ) ) );
			unset( $this->held[ $resource_id ] );
		}
	}

	/** Validate, deduplicate and sort resource lock IDs. */
	private function resource_ids( array $lock_keys ): array {
		$resource_ids = array();
		foreach ( $lock_keys as $lock_key ) {
			$resource_id = (int) $lock_key;
			if ( $resource_id < 1 || (string) $resource_id !== (string) $lock_key ) {
				throw new InvalidArgumentException( 'Resource locks require positive integer resource IDs.' );
			}
			$resource_ids[ $resource_id ] = $resource_id;
		}
		$resource_ids = array_values( $resource_ids );
		sort( $resource_ids, SORT_NUMERIC );

		return $resource_ids;
	}

	/** Return one collision-free deterministic advisory lock name. */
	private function name( int $resource_id ): string {
		return 'cnwsbooking_resource_' . $resource_id;
	}
}
