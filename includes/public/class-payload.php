<?php
/** Internal public-payload normalization helper. @package CNWSBooking */

namespace CNWSBooking\PublicApi\Internal;

use DateTimeInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Normalizes date/time values without leaking persistence implementation. */
final class Payload {
	public static function normalize( $value ) {
		if ( $value instanceof DateTimeInterface ) {
			return $value->format( DATE_ATOM );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::normalize( $item );
			}
		}

		return $value;
	}
}
