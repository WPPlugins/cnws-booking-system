<?php
/**
 * The owner's choice, per plugin, of deleting its data when the plugin is deleted.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One page under Settings → System lists the choice of Core and of every module, so the owner finds them
 * in one place. Each plugin reads its own option in its uninstall.php, which runs without the other plugins loaded.
 */
final class DataRemoval {
	public const OPTION = 'cnwsbooking_delete_data_on_uninstall';

	/** Option names a choice may use: plugin-owned and ending in _delete_data_on_uninstall. */
	private const OPTION_PATTERN = '/^cnws[a-z0-9]*_delete_data_on_uninstall$/';

	/**
	 * Core's own choice first, then the modules' from the cnwsbooking_uninstall_choices filter.
	 *
	 * @return array<string,array{option:string,label:string,description:string}>
	 */
	public static function choices(): array {
		$choices = array(
			'core' => array(
				'option'      => self::OPTION,
				'label'       => __( 'Delete the booking data when the plugin is deleted', 'cnws-booking-system' ),
				'description' => __( 'Deleting CNWS Appointment Booking under Plugins then removes every booking, customer, service, opening hour, the email log and the settings. This cannot be undone.', 'cnws-booking-system' ),
			),
		);
		$added   = apply_filters( 'cnwsbooking_uninstall_choices', array() );
		foreach ( is_array( $added ) ? $added : array() as $key => $choice ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key || isset( $choices[ $key ] ) || ! is_array( $choice ) ) {
				continue;
			}
			$option = (string) ( $choice['option'] ?? '' );
			$label  = trim( (string) ( $choice['label'] ?? '' ) );
			if ( '' === $label || 1 !== preg_match( self::OPTION_PATTERN, $option ) || in_array( $option, array_column( $choices, 'option' ), true ) ) {
				continue;
			}
			$choices[ $key ] = array(
				'option'      => $option,
				'label'       => $label,
				'description' => trim( (string) ( $choice['description'] ?? '' ) ),
			);
		}

		return $choices;
	}

	public static function chosen( string $option ): bool {
		return '1' === (string) get_option( $option, '0' );
	}

	/**
	 * Store every listed choice; the ones not ticked are switched off.
	 *
	 * @param string[] $ticked Keys of the ticked choices.
	 */
	public static function save( array $ticked ): void {
		foreach ( self::choices() as $key => $choice ) {
			update_option( $choice['option'], in_array( $key, $ticked, true ) ? '1' : '0', false );
		}
	}
}
