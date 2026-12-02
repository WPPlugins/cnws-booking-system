<?php
/**
 * Plugin Name: CNWS Appointment Booking
 * Description: Online appointment and reservation booking with a booking form, opening hours, capacity and email confirmations.
 * Version: 0.7.0
 * Requires at least: 6.2
 * Requires PHP: 8.0
 * Author: CN WebStyle
 * Author URI: https://web-style.dk/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: cnws-booking-system
 *
 * @package CNWSBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CNWSBOOKING_VERSION', '0.7.0' );
define( 'CNWSBOOKING_API_VERSION', '1.1' );
define( 'CNWSBOOKING_SCHEMA_VERSION', '1.13.0' );
define( 'CNWSBOOKING_PLUGIN_FILE', __FILE__ );
define( 'CNWSBOOKING_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

/**
 * Version of one asset: the plugin version plus the file's modification time, so a browser fetches the new file after
 * every update instead of keeping a cached copy of the same plugin version.
 */
function cnwsbooking_asset_version( string $relative_path ): string {
	$modified = @filemtime( CNWSBOOKING_PLUGIN_DIR . ltrim( $relative_path, '/' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing file falls back to the plugin version.

	return false === $modified ? CNWSBOOKING_VERSION : CNWSBOOKING_VERSION . '.' . $modified;
}

/**
 * Check whether the active Booking System API satisfies an integration range.
 *
 * The lower bound is inclusive and the optional upper bound is exclusive.
 *
 * @param string $minimum_api_version Minimum supported API version.
 * @param string $maximum_api_version Optional first unsupported API version.
 * @return bool
 */
function cnwsbooking_api_is_compatible( $minimum_api_version, $maximum_api_version = '' ) {
	if ( version_compare( CNWSBOOKING_API_VERSION, (string) $minimum_api_version, '<' ) ) {
		return false;
	}

	return '' === (string) $maximum_api_version || version_compare( CNWSBOOKING_API_VERSION, (string) $maximum_api_version, '<' );
}

/**
 * Return the supported public Module API after cnwsbooking_api_ready fires.
 *
 * @return \CNWSBooking\PublicApi\PublicApi|null
 */
function cnwsbooking_api(): ?\CNWSBooking\PublicApi\PublicApi {
	return CNWSBooking_Plugin::api();
}

require_once CNWSBOOKING_PLUGIN_DIR . 'includes/class-cnwsbooking-plugin.php';

CNWSBooking_Plugin::register();
