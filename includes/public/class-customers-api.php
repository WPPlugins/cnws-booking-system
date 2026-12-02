<?php
/** Public customer card service. @package CNWSBooking */

namespace CNWSBooking\PublicApi;

use DateTimeInterface;
use Throwable;
use CNWSBooking\Infrastructure\WordPress\NativeServiceFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Customer cards for modules (API 1.1, 0.6.0): the person, the bookings they come to and the staff's notes. A module
 * keeps its own data about a card in its own tables, keyed by the card ID, such as who books for whom, and follows the
 * actions cnwsbooking_customers_merged and cnwsbooking_customer_anonymized.
 */
final class CustomersApi {
	/** @var NativeServiceFactory */ private $factory;

	public function __construct( NativeServiceFactory $factory ) {
		$this->factory = $factory;
	}

	/** One card: id, name, email, phone, birth_year, anonymized, created_at (ATOM). */
	public function get( int $customer_id ): Result {
		$card = $this->factory->customers()->find( $customer_id );

		return null === $card ? $this->not_found( $customer_id ) : Result::success( 'customer_found', $this->public_card( $card ) );
	}

	/** Cards keyed by ID, for a module that lists several people at once; unknown IDs are left out. */
	public function get_many( array $customer_ids ): Result {
		return Result::success( 'customers_listed', array_map( array( $this, 'public_card' ), $this->factory->customers()->find_many( array_slice( $customer_ids, 0, 500 ) ) ) );
	}

	/** The cards with this phone number (the last eight digits match), newest first; anonymized cards are left out. */
	public function find_by_phone( string $phone ): Result {
		return Result::success( 'customers_listed', array_map( array( $this, 'public_card' ), $this->factory->customers()->find_by_phone( $phone ) ) );
	}

	/** The cards with this email, for a module's personal data export. */
	public function find_by_email( string $email ): Result {
		return Result::success( 'customers_listed', array_map( array( $this, 'public_card' ), $this->factory->customers()->find_by_email( $email ) ) );
	}

	/** Make a card for a person, such as a child booked by a parent; needs a name. Returns the new card. */
	public function create( array $fields ): Result {
		try {
			$id = $this->factory->customers()->create( array_intersect_key( $fields, array_flip( array( 'name', 'email', 'phone', 'birth_year' ) ) ) );
		} catch ( Throwable $error ) {
			return Result::error( 'customer_write_failed', __( 'The customer could not be saved.', 'cnws-booking-system' ) );
		}

		return $this->get( $id );
	}

	/** Change name, email, phone or year of birth; other keys are ignored. */
	public function update( int $customer_id, array $fields ): Result {
		$card = $this->factory->customers()->find( $customer_id );
		if ( null === $card || $card['anonymized'] ) {
			return $this->not_found( $customer_id );
		}
		try {
			$this->factory->customers()->update( $customer_id, array_intersect_key( $fields, array_flip( array( 'name', 'email', 'phone', 'birth_year' ) ) ) );
		} catch ( Throwable $error ) {
			return Result::error( 'customer_write_failed', __( 'The customer could not be saved.', 'cnws-booking-system' ), array( 'customer_id' => $customer_id ) );
		}

		return $this->get( $customer_id );
	}

	/** The card of the person who comes to a reservation and the card that booked it, or null. */
	public function for_reservation( int $reservation_id ): Result {
		return Result::success( 'customer_link_found', $this->factory->customers()->link_for( $reservation_id ) );
	}

	/** Reservation IDs the person comes to, newest first. */
	public function reservations( int $customer_id, int $limit = 50 ): Result {
		return Result::success( 'customer_reservations_listed', $this->factory->customers()->reservations_for( $customer_id, $limit ) );
	}

	/** The staff's note on the card ($reservation_id 0) or for one visit. */
	public function note( int $customer_id, int $reservation_id = 0 ): Result {
		return Result::success( 'customer_note_found', $this->factory->customers()->note( $customer_id, $reservation_id ) );
	}

	/** Save or, when empty, remove a note on the card or for one visit. */
	public function save_note( int $customer_id, int $reservation_id, string $note ): Result {
		$card = $this->factory->customers()->find( $customer_id );
		if ( null === $card || $card['anonymized'] ) {
			return $this->not_found( $customer_id );
		}
		try {
			$this->factory->customers()->save_note( $customer_id, $reservation_id, $note, function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		} catch ( Throwable $error ) {
			return Result::error( 'customer_write_failed', __( 'The notes could not be saved.', 'cnws-booking-system' ), array( 'customer_id' => $customer_id ) );
		}

		return Result::success( 'customer_note_saved', null );
	}

	/** The notes of the card's visits, newest first, keyed by reservation ID. */
	public function visit_notes( int $customer_id, int $limit = 50 ): Result {
		return Result::success( 'customer_notes_listed', $this->factory->customers()->visit_notes( $customer_id, $limit ) );
	}

	/**
	 * Two cards turned out to be one person: the bookings and notes of $from move to $into and $from is removed.
	 *
	 * The module decides which cards may be merged; it moves its own data on cnwsbooking_customers_merged.
	 */
	public function merge( int $from, int $into ): Result {
		try {
			$merged = $this->factory->customers()->merge( $from, $into );
		} catch ( Throwable $error ) {
			$merged = false;
		}

		return $merged ? $this->get( $into ) : Result::error( 'customer_merge_failed', __( 'The cards could not be merged.', 'cnws-booking-system' ), array( 'customer_id' => $into ) );
	}

	/** The reservations the card booked, also for other people, newest first. */
	public function booked_by( int $customer_id, int $limit = 50 ): Result {
		return Result::success( 'customer_reservations_listed', $this->factory->customers()->reservations_booked_by( $customer_id, $limit ) );
	}

	public function public_card( array $card ): array {
		return array(
			'id'         => (int) $card['id'],
			'name'       => (string) $card['name'],
			'email'      => (string) $card['email'],
			'phone'      => (string) $card['phone'],
			'birth_year' => (int) $card['birth_year'],
			'anonymized' => (bool) $card['anonymized'],
			'created_at' => $card['created_at'] instanceof DateTimeInterface ? $card['created_at']->format( DATE_ATOM ) : '',
		);
	}

	private function not_found( int $customer_id ): Result {
		return Result::error( 'customer_not_found', __( 'This customer card no longer exists.', 'cnws-booking-system' ), array( 'customer_id' => $customer_id ) );
	}
}
