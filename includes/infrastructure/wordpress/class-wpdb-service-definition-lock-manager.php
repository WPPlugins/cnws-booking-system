<?php
/**
 * MySQL advisory Service Definition lock manager.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

use InvalidArgumentException;
use CNWSBooking\Contracts\ServiceDefinitionLockManagerInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Booking System owns these custom tables. Capacity, locks and idempotency must read the live rows inside
// transactions, so the storage layer queries them directly and deliberately bypasses the object cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Uses one collision-free advisory lock namespace for definition operations. */
final class WpdbServiceDefinitionLockManager implements ServiceDefinitionLockManagerInterface {
	/** @var object */ private $wpdb;
	/** @var array<int,bool> */ private $held = array();

	public function __construct( $wpdb ) {
		$this->wpdb = $wpdb;
	}

	public function acquire( int $definition_id, int $timeout_seconds = 5 ): bool {
		$wpdb = $this->wpdb;
		if ( $definition_id < 1 || $timeout_seconds < 0 ) {
			throw new InvalidArgumentException( 'Service Definition locks require a positive ID and non-negative timeout.' );
		}
		if ( isset( $this->held[ $definition_id ] ) ) {
			return true;
		}
		$result = $wpdb->get_var(
			$wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $this->name( $definition_id ), $timeout_seconds )
		);
		if ( 1 !== (int) $result ) {
			return false;
		}
		$this->held[ $definition_id ] = true;
		return true;
	}

	public function release( int $definition_id ): void {
		$wpdb = $this->wpdb;
		if ( ! isset( $this->held[ $definition_id ] ) ) {
			return;
		}
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name( $definition_id ) ) );
		unset( $this->held[ $definition_id ] );
	}

	private function name( int $definition_id ): string {
		return 'cnwsbooking_definition_' . $definition_id;
	}
}
