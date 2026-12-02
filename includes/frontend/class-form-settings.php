<?php
/** Booking form and mail settings. @package CNWSBooking */

namespace CNWSBooking\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Central defaults and sanitizing for the two brand colours, the business notification address and which business mails are sent. */
final class FormSettings {
	public const OPTION = 'cnwsbooking_form_settings';

	public static function defaults(): array {
		return array(
			'primary_color'        => '#2b5f75',
			'accent_color'         => '#d9822b',
			'notification_email'   => '',
			'business_new_mail'    => true,
			'business_change_mail' => true,
			'booking_page'         => 0,
		);
	}

	/**
	 * The page with the booking form, where the search bar sends its visitors: the chosen page, otherwise the first
	 * published page that holds the block or the shortcode. Empty when there is none.
	 */
	public static function booking_page_url(): string {
		$page = self::booking_page_id();
		$url  = $page > 0 ? get_permalink( $page ) : false;

		return is_string( $url ) ? $url : '';
	}

	/** The chosen page while it is published, otherwise the one found automatically; 0 when there is none. */
	public static function booking_page_id(): int {
		$page = (int) self::get()['booking_page'];

		return $page > 0 && 'publish' === get_post_status( $page ) ? $page : self::find_booking_page();
	}

	/** The first published page with the form; looked up once per request. */
	public static function find_booking_page(): int {
		static $found = null;
		if ( null === $found ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One small lookup per request, only when no booking page is chosen; post content cannot be searched exactly through WP_Query.
			$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND ( post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID ASC LIMIT 1", '%' . $wpdb->esc_like( '<!-- wp:cnwsbooking/booking-form' ) . '%', '%' . $wpdb->esc_like( '[' . BookingForm::SHORTCODE ) . '%' ) );
		}

		return $found;
	}

	/** Stored settings merged over the defaults. */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );

		return array_merge( self::defaults(), is_array( $stored ) ? array_intersect_key( $stored, self::defaults() ) : array() );
	}

	/** Address that receives new-booking and cancellation notices: the setting, otherwise the site admin email. */
	public static function notification_email(): string {
		$email = (string) self::get()['notification_email'];

		return '' !== $email ? $email : (string) get_option( 'admin_email', '' );
	}

	/** Sanitize posted settings; invalid colours fall back to the defaults. */
	public static function sanitize( array $input ): array {
		$defaults = self::defaults();
		$clean    = array();
		foreach ( array( 'primary_color', 'accent_color' ) as $key ) {
			$color         = sanitize_hex_color( (string) ( $input[ $key ] ?? '' ) );
			$clean[ $key ] = is_string( $color ) && '' !== $color ? strtolower( $color ) : $defaults[ $key ];
		}
		$clean['booking_page']       = absint( $input['booking_page'] ?? 0 );
		$email                       = sanitize_email( (string) ( $input['notification_email'] ?? '' ) );
		$clean['notification_email'] = '' !== $email && is_email( $email ) ? $email : '';
		// A missing key keeps the default, so saving only colours never switches mails off.
		foreach ( array( 'business_new_mail', 'business_change_mail' ) as $key ) {
			$clean[ $key ] = array_key_exists( $key, $input ) ? ! empty( $input[ $key ] ) : $defaults[ $key ];
		}

		return $clean;
	}

	/** Whether the business receives this kind of mail; the log keeps it either way. */
	public static function business_mail_enabled( string $type ): bool {
		$settings = self::get();

		return 'business_new' === $type ? (bool) $settings['business_new_mail'] : (bool) $settings['business_change_mail'];
	}

	public static function save( array $input ): void {
		update_option( self::OPTION, self::sanitize( $input ), true );
	}
}
