<?php
/**
 * Native WPDB customer card repository.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use CNWSBooking\Contracts\ClockInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Booking System owns these custom tables; customer lookups must see the rows a booking just wrote.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Customer cards and their link to reservations.
 *
 * A card is one person with their own history. Personal data never leaves this class in logs or errors.
 */
final class NativeCustomerRepository {
	public const NOTE_LENGTH = 2000;

	/** @var object */ private $wpdb;
	/** @var ClockInterface */ private $clock;
	/** @var string */ private $table;
	/** @var string */ private $links;
	/** @var string */ private $notes;

	public function __construct( $wpdb, ClockInterface $clock ) {
		$this->wpdb  = $wpdb;
		$this->clock = $clock;
		$this->table = DatabaseSchema::table( $wpdb, 'customers' );
		$this->links = DatabaseSchema::table( $wpdb, 'customer_reservations' );
		$this->notes = DatabaseSchema::table( $wpdb, 'customer_notes' );
	}

	/** The last eight digits, so a number typed with or without a country code finds the same card. */
	public static function phone_key( string $phone ): string {
		$digits = (string) preg_replace( '/\D+/', '', $phone );

		return strlen( $digits ) > 8 ? substr( $digits, -8 ) : $digits;
	}

	public function find( int $id ): ?array {
		$wpdb = $this->wpdb;
		if ( $id < 1 ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table, $id ), ARRAY_A );

		return is_array( $row ) ? $this->map_row( $row ) : null;
	}

	/** Cards keyed by ID with one bounded query. */
	public function find_many( array $ids ): array {
		$wpdb = $this->wpdb;
		$ids  = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN () placeholders are built for the spread IDs.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $this->table, ...$ids ), ARRAY_A );
		$cards = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$cards[ (int) $row['id'] ] = $this->map_row( $row );
		}

		return $cards;
	}

	/** The cards with this phone number that are not anonymized, newest first. */
	public function find_by_phone( string $phone ): array {
		$wpdb = $this->wpdb;
		$key  = self::phone_key( $phone );
		if ( strlen( $key ) < 6 ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE phone_key = %s AND anonymized = %d ORDER BY id DESC', $this->table, $key, 0 ),
			ARRAY_A
		);

		return array_map( array( $this, 'map_row' ), is_array( $rows ) ? $rows : array() );
	}

	/** A card with exactly this phone and email; used to attach a booking from someone who is not recognised. */
	public function find_by_phone_and_email( string $phone, string $email ): ?array {
		$wpdb  = $this->wpdb;
		$key   = self::phone_key( $phone );
		$email = strtolower( trim( $email ) );
		if ( strlen( $key ) < 6 || '' === $email ) {
			return null;
		}
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE phone_key = %s AND email = %s AND anonymized = %d ORDER BY id DESC LIMIT 1', $this->table, $key, $email, 0 ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->map_row( $row ) : null;
	}

	/** Every card with this email address, for the personal data tools. */
	public function find_by_email( string $email ): array {
		$wpdb  = $this->wpdb;
		$email = strtolower( trim( $email ) );
		if ( '' === $email ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s ORDER BY id ASC', $this->table, $email ), ARRAY_A );

		return array_map( array( $this, 'map_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Two cards turned out to be one person: move the bookings and notes of $from to $into and remove $from. A module
	 * decides which cards may be merged and moves its own data on the action below.
	 */
	public function merge( int $from, int $into ): bool {
		$wpdb   = $this->wpdb;
		$source = $this->find( $from );
		$target = $this->find( $into );
		if ( null === $source || null === $target || $from === $into || $source['anonymized'] || $target['anonymized'] ) {
			return false;
		}
		if ( false === $wpdb->update( $this->links, array( 'customer_id' => $into ), array( 'customer_id' => $from ) ) ) {
			throw new RuntimeException( 'Could not move the bookings.' );
		}
		$wpdb->update( $this->links, array( 'booker_id' => $into ), array( 'booker_id' => $from ) );
		$card_note = trim( $this->note( $into ) . "\n\n" . $this->note( $from ) );
		$wpdb->delete(
			$this->notes,
			array(
				'customer_id'    => $from,
				'reservation_id' => 0,
			)
		);
		$wpdb->update( $this->notes, array( 'customer_id' => $into ), array( 'customer_id' => $from ) );
		$this->save_note( $into, 0, $card_note );
		if ( 0 === $target['birth_year'] && $source['birth_year'] > 0 ) {
			$wpdb->update( $this->table, array( 'birth_year' => $source['birth_year'] ), array( 'id' => $into ) );
		}
		$wpdb->delete( $this->table, array( 'id' => $from ) );
		/**
		 * Fires after two cards of the same person were merged (API 1.1, 0.6.0); a module moves its own data.
		 *
		 * @param int $from The card that is gone.
		 * @param int $into The card that remains.
		 */
		do_action( 'cnwsbooking_customers_merged', $from, $into );

		return true;
	}

	/**
	 * Cards for the admin list, newest first. Three or more digits search phone numbers, a term with @ searches
	 * email, anything else searches names. Anonymized cards are never returned.
	 */
	public function search( string $term, int $limit = 100 ): array {
		$wpdb   = $this->wpdb;
		$term   = trim( $term );
		$digits = (string) preg_replace( '/\D+/', '', $term );
		$limit  = max( 1, min( 500, $limit ) );
		if ( '' === $term ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE anonymized = %d ORDER BY id DESC LIMIT %d', $this->table, 0, $limit ), ARRAY_A );

			return array_map( array( $this, 'map_row' ), is_array( $rows ) ? $rows : array() );
		}
		if ( strlen( $digits ) >= 3 && strlen( $digits ) >= strlen( (string) preg_replace( '/[\s+()\-.]/', '', $term ) ) ) {
			$column = 'phone_key';
			$value  = self::phone_key( $digits );
		} elseif ( false !== strpos( $term, '@' ) ) {
			$column = 'email';
			$value  = strtolower( $term );
		} else {
			$column = 'name';
			$value  = $term;
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE anonymized = %d AND %i LIKE %s ORDER BY id DESC LIMIT %d', $this->table, 0, $column, '%' . $wpdb->esc_like( $value ) . '%', $limit ),
			ARRAY_A
		);

		return array_map( array( $this, 'map_row' ), is_array( $rows ) ? $rows : array() );
	}

	/** The first letter of a name in upper case, or '#' when it is not a letter. */
	public static function initial( string $name ): string {
		$first = mb_strtoupper( mb_substr( trim( $name ), 0, 1 ) );

		return 1 === preg_match( '/^\p{L}$/u', $first ) ? $first : '#';
	}

	/** The initials that have at least one customer, for the A–Z register. */
	public function initials(): array {
		$wpdb     = $this->wpdb;
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT name FROM %i WHERE anonymized = %d ORDER BY id DESC LIMIT %d', $this->table, 0, 20000 ), ARRAY_A );
		$initials = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$initials[ self::initial( (string) $row['name'] ) ] = true;
		}

		return $initials;
	}

	/**
	 * The customers whose name starts with this letter, sorted by name. The database collation may treat Å like A, so
	 * the letter is checked again here.
	 */
	public function by_initial( string $letter, int $limit = 1000 ): array {
		$wpdb   = $this->wpdb;
		$letter = mb_strtoupper( mb_substr( $letter, 0, 1 ) );
		$rows   = '#' === $letter
			? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE anonymized = %d ORDER BY id DESC LIMIT %d', $this->table, 0, 20000 ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE anonymized = %d AND name LIKE %s ORDER BY id DESC LIMIT %d', $this->table, 0, $wpdb->esc_like( $letter ) . '%', $limit * 2 ), ARRAY_A );
		$cards  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( self::initial( (string) $row['name'] ) === $letter ) {
				$cards[] = $this->map_row( $row );
			}
		}
		usort(
			$cards,
			static function ( array $a, array $b ): int {
				return strcasecmp( $a['name'], $b['name'] );
			}
		);

		return array_slice( $cards, 0, $limit );
	}

	/**
	 * Create a card and return its ID.
	 *
	 * @param array $fields name, email, phone, birth_year.
	 */
	public function create( array $fields ): int {
		$wpdb = $this->wpdb;
		$now  = $this->timestamp();
		$row  = array_merge(
			$this->clean( $fields ),
			array(
				'anonymized' => 0,
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		if ( '' === $row['name'] ) {
			throw new RuntimeException( 'A customer card needs a name.' );
		}
		if ( false === $wpdb->insert( $this->table, $row ) ) {
			throw new RuntimeException( 'Could not save the customer card.' );
		}

		return (int) $wpdb->insert_id;
	}

	/** Change name, contact details or birth year; only the keys given are changed. */
	public function update( int $id, array $fields ): void {
		$wpdb    = $this->wpdb;
		$allowed = array_intersect_key( $fields, array_flip( array( 'name', 'email', 'phone', 'birth_year' ) ) );
		if ( empty( $allowed ) ) {
			return;
		}
		$row = array_intersect_key( $this->clean( array_merge( $this->find( $id ) ?? array(), $allowed ) ), $allowed + array( 'phone_key' => true ) );
		if ( isset( $row['name'] ) && '' === $row['name'] ) {
			throw new RuntimeException( 'A customer card needs a name.' );
		}
		$row['updated_at'] = $this->timestamp();
		if ( false === $wpdb->update( $this->table, $row, array( 'id' => $id ) ) ) {
			throw new RuntimeException( 'Could not save the customer card.' );
		}
	}

	/**
	 * Remove the personal data; the bookings stay, without a name.
	 */
	public function anonymize( int $id ): bool {
		$wpdb = $this->wpdb;
		$card = $this->find( $id );
		if ( null === $card || $card['anonymized'] ) {
			return false;
		}
		$wpdb->delete( $this->notes, array( 'customer_id' => $id ) );
		$result = $wpdb->update(
			$this->table,
			array(
				'name'       => '',
				'email'      => '',
				'phone'      => '',
				'phone_key'  => '',
				'birth_year' => 0,
				'anonymized' => 1,
				'updated_at' => $this->timestamp(),
			),
			array( 'id' => $id )
		);
		if ( false === $result ) {
			throw new RuntimeException( 'Could not anonymize the customer card.' );
		}
		/**
		 * Fires after a card was anonymized (API 1.1, 0.6.0); a module erases its own personal data about it.
		 *
		 * @param int $id The anonymized card.
		 */
		do_action( 'cnwsbooking_customer_anonymized', $id );

		return $result > 0;
	}

	/** Record who comes to a reservation and who booked it; booking twice for the same reservation replaces the link. */
	public function link( int $reservation_id, int $customer_id, int $booker_id ): void {
		$wpdb = $this->wpdb;
		$wpdb->delete( $this->links, array( 'reservation_id' => $reservation_id ) );
		$ok = $wpdb->insert(
			$this->links,
			array(
				'reservation_id' => $reservation_id,
				'customer_id'    => $customer_id,
				'booker_id'      => $booker_id,
				'created_at'     => $this->timestamp(),
			)
		);
		if ( false === $ok ) {
			throw new RuntimeException( 'Could not link the reservation to the customer card.' );
		}
	}

	/** The link of one reservation as { customer_id, booker_id }, or null. */
	public function link_for( int $reservation_id ): ?array {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE reservation_id = %d', $this->links, $reservation_id ), ARRAY_A );

		return is_array( $row ) ? array(
			'customer_id' => (int) $row['customer_id'],
			'booker_id'   => (int) $row['booker_id'],
		) : null;
	}

	/**
	 * The name of the person who comes, keyed by reservation ID, for reservations booked for someone else.
	 *
	 * Two bounded queries; reservations a customer booked for themselves are left out, since their contact is the person.
	 */
	public function attendee_names( array $reservation_ids ): array {
		$wpdb = $this->wpdb;
		$ids  = array_values( array_unique( array_filter( array_map( 'intval', $reservation_ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN () placeholders are built for the spread IDs.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE reservation_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $this->links, ...$ids ), ARRAY_A );
		$links = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( (int) $row['customer_id'] !== (int) $row['booker_id'] ) {
				$links[ (int) $row['reservation_id'] ] = (int) $row['customer_id'];
			}
		}
		$cards = $this->find_many( array_values( $links ) );
		$names = array();
		foreach ( $links as $reservation_id => $customer_id ) {
			if ( isset( $cards[ $customer_id ] ) && '' !== $cards[ $customer_id ]['name'] ) {
				$names[ $reservation_id ] = $cards[ $customer_id ]['name'];
			}
		}

		return $names;
	}

	/** Reservation IDs where the card is the person who comes, newest first. */
	public function reservations_for( int $customer_id, int $limit = 50 ): array {
		return $this->reservation_ids( 'customer_id', $customer_id, $limit );
	}

	/** Reservation IDs the card booked, also for other people, newest first. */
	public function reservations_booked_by( int $booker_id, int $limit = 50 ): array {
		return $this->reservation_ids( 'booker_id', $booker_id, $limit );
	}

	private function reservation_ids( string $column, int $id, int $limit ): array {
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT reservation_id FROM %i WHERE %i = %d ORDER BY reservation_id DESC LIMIT %d', $this->links, $column, $id, max( 1, min( 500, $limit ) ) ),
			ARRAY_A
		);

		return array_map( 'intval', array_column( is_array( $rows ) ? $rows : array(), 'reservation_id' ) );
	}

	/** The staff's note: on the card when $reservation_id is 0, otherwise for that visit. Empty when there is none. */
	public function note( int $customer_id, int $reservation_id = 0 ): string {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT note FROM %i WHERE customer_id = %d AND reservation_id = %d', $this->notes, $customer_id, $reservation_id ), ARRAY_A );

		return is_array( $row ) ? (string) $row['note'] : '';
	}

	/** Save or, when empty, remove one note; $user_id is the staff member who wrote it. */
	public function save_note( int $customer_id, int $reservation_id, string $note, int $user_id = 0 ): void {
		$wpdb = $this->wpdb;
		$note = mb_substr( trim( str_replace( "\r\n", "\n", $note ) ), 0, self::NOTE_LENGTH );
		$key  = array(
			'customer_id'    => $customer_id,
			'reservation_id' => max( 0, $reservation_id ),
		);
		$wpdb->delete( $this->notes, $key );
		if ( '' === $note || $customer_id < 1 ) {
			return;
		}
		$row = array_merge(
			$key,
			array(
				'note'       => $note,
				'updated_by' => max( 0, $user_id ),
				'updated_at' => $this->timestamp(),
			)
		);
		if ( false === $wpdb->insert( $this->notes, $row ) ) {
			throw new RuntimeException( 'Could not save the note.' );
		}
	}

	/** The card's notes for its visits, newest visit first, keyed by reservation ID. */
	public function visit_notes( int $customer_id, int $limit = 50 ): array {
		$wpdb  = $this->wpdb;
		$rows  = $wpdb->get_results(
			$wpdb->prepare( 'SELECT reservation_id, note FROM %i WHERE customer_id = %d AND reservation_id > %d ORDER BY reservation_id DESC LIMIT %d', $this->notes, $customer_id, 0, max( 1, min( 500, $limit ) ) ),
			ARRAY_A
		);
		$notes = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$notes[ (int) $row['reservation_id'] ] = (string) $row['note'];
		}

		return $notes;
	}

	/** Trim and bound the stored values; phone_key always follows the phone. */
	private function clean( array $fields ): array {
		$year  = (int) ( $fields['birth_year'] ?? 0 );
		$now   = (int) $this->clock->now()->format( 'Y' );
		$phone = substr( trim( (string) ( $fields['phone'] ?? '' ) ), 0, 64 );

		return array(
			'name'       => substr( trim( (string) ( $fields['name'] ?? '' ) ), 0, 191 ),
			'email'      => substr( strtolower( trim( (string) ( $fields['email'] ?? '' ) ) ), 0, 191 ),
			'phone'      => $phone,
			'phone_key'  => self::phone_key( $phone ),
			'birth_year' => $year >= $now - 120 && $year <= $now ? $year : 0,
		);
	}

	private function map_row( array $row ): array {
		return array(
			'id'         => (int) $row['id'],
			'name'       => (string) $row['name'],
			'email'      => (string) $row['email'],
			'phone'      => (string) $row['phone'],
			'birth_year' => (int) $row['birth_year'],
			'anonymized' => 1 === (int) $row['anonymized'],
			'created_at' => new DateTimeImmutable( (string) $row['created_at'], new DateTimeZone( 'UTC' ) ),
		);
	}

	private function timestamp(): string {
		return $this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
