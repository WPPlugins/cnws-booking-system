<?php
/** The business's own details for emails and documents. @package CNWSBooking */

namespace CNWSBooking\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Name, address, company registration number and contact details, set once under Booking → Settings → Company details. */
final class CompanyDetails {
	public const OPTION = 'cnwsbooking_company';

	/** Field => maximum length. */
	private const FIELDS = array(
		'name'         => 191,
		'address'      => 191,
		'postcode'     => 20,
		'city'         => 100,
		'country'      => 100,
		'vat_number'   => 50,
		'phone'        => 50,
		'email'        => 191,
		'website'      => 191,
		'bank_account' => 100,
	);

	public static function defaults(): array {
		return array_fill_keys( array_keys( self::FIELDS ), '' );
	}

	/** Stored details merged over the empty defaults. */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );

		return array_merge( self::defaults(), is_array( $stored ) ? array_map( 'strval', array_intersect_key( $stored, self::FIELDS ) ) : array() );
	}

	/** The business name: the setting, otherwise the site title. */
	public static function name(): string {
		$name = self::get()['name'];

		return '' !== $name ? $name : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}

	public static function sanitize( array $input ): array {
		$clean = array();
		foreach ( self::FIELDS as $key => $length ) {
			$value = trim( sanitize_text_field( (string) ( $input[ $key ] ?? '' ) ) );
			if ( 'email' === $key ) {
				$value = is_email( $value ) ? sanitize_email( $value ) : '';
			} elseif ( 'website' === $key ) {
				$value = '' === $value ? '' : esc_url_raw( false === strpos( $value, '://' ) ? 'https://' . $value : $value, array( 'http', 'https' ) );
			}
			$clean[ $key ] = mb_substr( $value, 0, $length );
		}

		return $clean;
	}

	public static function save( array $input ): void {
		update_option( self::OPTION, self::sanitize( $input ), false );
	}

	/**
	 * The signature under emails and on documents, one line each: name, address, postcode and city, country,
	 * registration number, phone, email and website. Without details it is the site title and address.
	 */
	public static function lines(): array {
		$details = self::get();
		if ( '' === implode( '', $details ) ) {
			return array( self::name(), home_url( '/' ) );
		}
		$lines = array(
			self::name(),
			$details['address'],
			trim( $details['postcode'] . ' ' . $details['city'] ),
			$details['country'],
			/* translators: %s: company registration (VAT) number. */
			'' === $details['vat_number'] ? '' : sprintf( __( 'Company reg. no. %s', 'cnws-booking-system' ), $details['vat_number'] ),
			/* translators: %s: phone number. */
			'' === $details['phone'] ? '' : sprintf( __( 'Phone %s', 'cnws-booking-system' ), $details['phone'] ),
			$details['email'],
			'' === $details['website'] ? home_url( '/' ) : $details['website'],
		);

		return array_values( array_filter( $lines, static fn( string $line ): bool => '' !== $line ) );
	}
}
