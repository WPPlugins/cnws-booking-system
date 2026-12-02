<?php
/**
 * Reservation link repository contract.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Contracts;

use CNWSBooking\Core\Reservations\ReservationLink;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores generic links between reservations and records outside Core.
 */
interface ReservationLinkRepositoryInterface {
	/** Return one reservation's links. */
	public function for_reservation( int $reservation_id ): array;

	/** Return links keyed by reservation ID. */
	public function for_reservations( array $reservation_ids ): array;

	/** Return every link of one type pointing at any of the keys. */
	public function find_by_keys( string $link_type, array $link_keys ): array;

	/** Set one reservation's link of the link's type. */
	public function save( int $reservation_id, ReservationLink $link ): void;

	/** Remove one reservation's link of one type. */
	public function delete( int $reservation_id, string $link_type ): void;
}
