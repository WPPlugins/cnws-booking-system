<?php
/** Optional Calendar reservation context contract. @package CNWSBooking */

namespace CNWSBooking\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Supplies optional service/module context in one batch without changing snapshots. */
interface CalendarReservationContextProviderInterface {
	/** Return context records keyed by reservation ID. */
	public function get_for_reservations( array $reservation_ids ): array;
}
