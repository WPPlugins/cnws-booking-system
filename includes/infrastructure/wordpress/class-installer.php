<?php
/**
 * Native schema installer and upgrade runner.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Booking System owns these custom tables. Capacity, locks and idempotency must read the live rows inside
// transactions, so the storage layer queries them directly and deliberately bypasses the object cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Applies versioned additive schema migrations through WordPress dbDelta. */
final class Installer {
	/** @var object */
	private $wpdb;

	/** Construct an installer for the active site database prefix. */
	public function __construct( $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/** Perform only a cheap option comparison when schema is current. */
	public function maybe_upgrade(): void {
		$current = (string) get_option( DatabaseSchema::SCHEMA_VERSION_OPTION, '' );
		if ( '' !== $current && version_compare( $current, CNWSBOOKING_SCHEMA_VERSION, '>=' ) ) {
			return;
		}

		$this->upgrade();
	}

	/** Repeat-safely ensure the base schema on every explicit activation. */
	public function activate(): void {
		$current = (string) get_option( DatabaseSchema::SCHEMA_VERSION_OPTION, '' );
		$this->install_1_0_0();
		if ( version_compare( $current, '1.0.0', '<' ) ) {
			update_option( DatabaseSchema::SCHEMA_VERSION_OPTION, '1.0.0', false );
		}
		$this->upgrade();
	}

	/** Apply every required additive migration and record the resulting version. */
	public function upgrade(): void {
		$current    = (string) get_option( DatabaseSchema::SCHEMA_VERSION_OPTION, '' );
		$migrations = array(
			'1.0.0'  => 'install_1_0_0',
			'1.1.0'  => 'install_1_1_0',
			'1.2.0'  => 'install_1_2_0',
			'1.3.0'  => 'install_1_3_0',
			'1.4.0'  => 'install_1_4_0',
			'1.5.0'  => 'install_1_5_0',
			'1.6.0'  => 'install_1_6_0',
			'1.7.0'  => 'install_1_7_0',
			'1.8.0'  => 'install_1_8_0',
			'1.9.0'  => 'install_1_9_0',
			'1.10.0' => 'install_1_10_0',
			'1.11.0' => 'install_1_11_0',
			'1.13.0' => 'install_1_13_0',
		);
		foreach ( $migrations as $version => $method ) {
			if ( ! version_compare( $current, $version, '<' ) ) {
				continue;
			}

			$this->{$method}();
			update_option( DatabaseSchema::SCHEMA_VERSION_OPTION, $version, false );
			$current = $version;
		}
	}

	/** Install the first native resource and availability schema. */
	private function install_1_0_0(): void {
		$wpdb = $this->wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		foreach ( DatabaseSchema::queries_1_0_0( $wpdb ) as $query ) {
			dbDelta( $query );
		}
	}

	/** Install the resource occupancy ledger without changing existing tables. */
	private function install_1_1_0(): void {
		$wpdb = $this->wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		foreach ( DatabaseSchema::queries_1_1_0( $wpdb ) as $query ) {
			dbDelta( $query );
		}
	}

	/** Install canonical reservation and immutable phase snapshot storage. */
	private function install_1_2_0(): void {
		$wpdb = $this->wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		foreach ( DatabaseSchema::queries_1_2_0( $wpdb ) as $query ) {
			dbDelta( $query );
		}
	}

	/** Install reusable service definitions and relative phase templates. */
	private function install_1_3_0(): void {
		$wpdb = $this->wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		foreach ( DatabaseSchema::queries_1_3_0( $wpdb ) as $query ) {
			dbDelta( $query );
		}
	}

	/** Install module-scoped general opening hours without rewriting default data. */
	private function install_1_4_0(): void {
		$wpdb = $this->wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		foreach ( DatabaseSchema::queries_1_4_0( $wpdb ) as $query ) {
			dbDelta( $query );
		}
	}

	/** Add provenance fields and conservatively classify pre-existing definitions. */
	private function install_1_5_0(): void {
		$wpdb = $this->wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		foreach ( DatabaseSchema::queries_1_5_0( $wpdb ) as $query ) {
			dbDelta( $query );
		}

		$tables                  = DatabaseSchema::tables( $wpdb );
		$has_legacy_reservations = null !== $wpdb->get_row( $wpdb->prepare( 'SELECT id FROM %i LIMIT 1', $tables['reservations'] ), ARRAY_A );
		$state                   = $has_legacy_reservations ? 'legacy_unknown' : 'complete';
		$definitions             = $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id ASC', $tables['service_definitions'] ), ARRAY_A );
		foreach ( is_array( $definitions ) ? $definitions : array() as $definition ) {
			$result = $wpdb->update(
				$tables['service_definitions'],
				array( 'provenance_state' => $state ),
				array( 'id' => (int) $definition['id'] )
			);
			if ( false === $result ) {
				throw new \RuntimeException( 'Could not classify Service Definition provenance.' );
			}
		}
	}

	/** Add contacts, links, buffers and start intervals; existing rows keep neutral defaults. */
	private function install_1_6_0(): void {
		$wpdb = $this->wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		foreach ( DatabaseSchema::queries_1_6_0( $wpdb ) as $query ) {
			dbDelta( $query );
		}
	}

	/** Add dated periods; existing schedules and opening hours stay as base plans. */
	private function install_1_7_0(): void {
		$wpdb = $this->wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		foreach ( DatabaseSchema::queries_1_7_0( $wpdb ) as $query ) {
			dbDelta( $query );
		}
	}

	/** Add tempo and start interval columns to resources with neutral defaults. */
	private function install_1_8_0(): void {
		$wpdb = $this->wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		foreach ( DatabaseSchema::queries_1_8_0( $wpdb ) as $query ) {
			dbDelta( $query );
		}
		$table = DatabaseSchema::table( $wpdb, 'reservation_contacts' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( 'SELECT reservation_id, phone FROM %i WHERE phone != %s AND phone_digits = %s', $table, '', '' ),
			ARRAY_A
		);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$wpdb->update( $table, array( 'phone_digits' => substr( (string) preg_replace( '/\D+/', '', (string) $row['phone'] ), 0, 32 ) ), array( 'reservation_id' => (int) $row['reservation_id'] ) );
		}
	}

	/** Add the reservation meta table; existing reservations simply have no values. */
	private function install_1_9_0(): void {
		$wpdb = $this->wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		foreach ( DatabaseSchema::queries_1_9_0( $wpdb ) as $query ) {
			dbDelta( $query );
		}
		// 0.6.0 removed the own updater; its cached release information is no longer read.
		delete_site_transient( 'cnwsbooking_update_release' );
	}

	/** Add the mail log table; it starts empty. */
	private function install_1_10_0(): void {
		$wpdb = $this->wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		foreach ( DatabaseSchema::queries_1_10_0( $wpdb ) as $query ) {
			dbDelta( $query );
		}
	}

	/** Add customer cards; existing bookings keep their contact snapshot and get a card with the next booking. */
	private function install_1_11_0(): void {
		$wpdb = $this->wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		foreach ( DatabaseSchema::queries_1_11_0( $wpdb ) as $query ) {
			dbDelta( $query );
		}
	}

	/** Add the staff's notes on customer cards and visits. */
	private function install_1_13_0(): void {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		foreach ( DatabaseSchema::queries_1_13_0( $this->wpdb ) as $query ) {
			dbDelta( $query );
		}
	}
}
