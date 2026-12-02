<?php
/**
 * WPDB transaction manager.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

use RuntimeException;
use CNWSBooking\Contracts\TransactionManagerInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Booking System owns these custom tables. Capacity, locks and idempotency must read the live rows inside
// transactions, so the storage layer queries them directly and deliberately bypasses the object cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Coordinates one local database transaction for atomic replacement writes. */
final class WpdbTransactionManager implements TransactionManagerInterface {
	/** @var object */
	private $wpdb;

	/** @var bool */
	private $active = false;

	/** Construct a transaction boundary for one WPDB connection. */
	public function __construct( $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/** Begin one transaction. */
	public function begin(): void {
		$wpdb = $this->wpdb;
		if ( $this->active ) {
			throw new RuntimeException( 'A Booking System transaction is already active.' );
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw new RuntimeException( 'Could not start the Booking System transaction.' );
		}
		$this->active = true;
	}

	/** Commit the active transaction. */
	public function commit(): void {
		$wpdb = $this->wpdb;
		if ( ! $this->active ) {
			return;
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			throw new RuntimeException( 'Could not commit the Booking System transaction.' );
		}
		$this->active = false;
	}

	/** Roll back the active transaction. */
	public function rollback(): void {
		$wpdb = $this->wpdb;
		if ( ! $this->active ) {
			return;
		}
		$wpdb->query( 'ROLLBACK' );
		$this->active = false;
	}

	/** Whether this manager currently owns an active transaction. */
	public function is_active(): bool {
		return $this->active;
	}
}
