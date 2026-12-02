<?php
/**
 * Uninstall cleanup for CNWS Appointment Booking.
 *
 * Data is deleted only when the owner has ticked "Delete the booking data when the plugin is deleted" under
 * Booking → Settings → Data. Modules such as Booking Pro and Courts keep their own data and have their own
 * choice on the same page.
 *
 * @package CNWSBooking
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/infrastructure/wordpress/class-database-schema.php';

/** Remove Core's own data on one site. */
function cnwsbooking_uninstall_site(): void {
	global $wpdb;
	if ( '1' !== (string) get_option( 'cnwsbooking_delete_data_on_uninstall', '0' ) ) {
		return;
	}
	foreach ( \CNWSBooking\Infrastructure\WordPress\DatabaseSchema::tables( $wpdb ) as $table ) {
		$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $table ) . '`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Fixed plugin-owned table names.
	}
	// The cnwsbooking_ prefix is Core's own; modules use their own prefixes, such as cnwsbookingcourts_.
	foreach ( array( 'cnwsbooking\_%', '\_transient\_cnwsbooking\_%', '\_transient\_timeout\_cnwsbooking\_%' ) as $pattern ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $pattern ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall removes the plugin's own options once.
	}
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", 'cnwsbooking\_%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall removes the plugin's own user settings once.
	wp_cache_flush();
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $cnwsbooking_site_id ) {
		switch_to_blog( (int) $cnwsbooking_site_id );
		cnwsbooking_uninstall_site();
		restore_current_blog();
	}
} else {
	cnwsbooking_uninstall_site();
}
// The update check is cached once for the whole network.
delete_site_transient( 'cnwsbooking_update_release' );
