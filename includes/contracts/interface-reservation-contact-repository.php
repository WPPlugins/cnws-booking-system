<?php
/**
 * Reservation contact repository contract.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Contracts;

use CNWSBooking\Core\Reservations\ReservationContact;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores one contact snapshot per reservation.
 */
interface ReservationContactRepositoryInterface {
	/** Return one reservation's contact or null. */
	public function find( int $reservation_id ): ?array;

	/** Return contacts keyed by reservation ID. */
	public function find_many( array $reservation_ids ): array;

	/** Return every contact with one email address. */
	public function find_by_email( string $email ): array;

	/** Return contacts matching phone digits, email or name, newest reservation first. */
	public function search( string $term, int $limit = 200 ): array;

	/** Insert or replace one reservation's contact. */
	public function save( int $reservation_id, ReservationContact $contact ): void;

	/** Remove one reservation's contact. */
	public function delete( int $reservation_id ): void;

	/** Clear the personal data of one contact and keep the row. */
	public function anonymize( int $reservation_id ): bool;
}
