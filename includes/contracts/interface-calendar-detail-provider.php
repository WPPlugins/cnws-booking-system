<?php
/** Calendar detail provider contract. @package CNWSBooking */

namespace CNWSBooking\Contracts;

use CNWSBooking\Core\Calendar\CalendarDetail;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Resolves read-only drawer/detail data for one canonical reservation. */
interface CalendarDetailProviderInterface {
	public function get_reservation_detail( int $reservation_id ): ?CalendarDetail;
}
