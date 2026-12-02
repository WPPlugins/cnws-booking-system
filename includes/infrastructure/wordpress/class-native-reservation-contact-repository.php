<?php
/**
 * Native WPDB reservation contact repository.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

use DateTimeZone;
use RuntimeException;
use CNWSBooking\Contracts\ClockInterface;
use CNWSBooking\Contracts\ReservationContactRepositoryInterface;
use CNWSBooking\Core\Reservations\ReservationContact;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Booking System owns these custom tables. Capacity, locks and idempotency must read the live rows inside
// transactions, so the storage layer queries them directly and deliberately bypasses the object cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Stores one contact snapshot per reservation; personal data never leaves this table in logs or errors. */
final class NativeReservationContactRepository implements ReservationContactRepositoryInterface {
	/** @var object */ private $wpdb;
	/** @var ClockInterface */ private $clock;
	/** @var string */ private $table;

	public function __construct( $wpdb, ClockInterface $clock ) {
		$this->wpdb  = $wpdb;
		$this->clock = $clock;
		$this->table = DatabaseSchema::table( $wpdb, 'reservation_contacts' );
	}

	public function find( int $reservation_id ): ?array {
		$rows = $this->find_many( array( $reservation_id ) );
		return $rows[ $reservation_id ] ?? null;
	}

	/** Return contacts keyed by reservation ID with one bounded query. */
	public function find_many( array $reservation_ids ): array {
		$wpdb = $this->wpdb;
		$ids  = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $reservation_ids ),
					static function ( int $id ): bool {
						return $id > 0;
					}
				)
			)
		);
		if ( empty( $ids ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN () placeholders are built for the spread IDs.
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE reservation_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $this->table, ...$ids ), ARRAY_A );
		$contacts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$contacts[ (int) $row['reservation_id'] ] = $this->map_row( $row );
		}

		return $contacts;
	}

	/** Return every contact with one email address, oldest reservation first. */
	public function find_by_email( string $email ): array {
		$wpdb  = $this->wpdb;
		$email = strtolower( trim( $email ) );
		if ( '' === $email ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE email = %s ORDER BY reservation_id ASC', $this->table, $email ),
			ARRAY_A
		);

		return array_map( array( $this, 'map_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Find contacts for a search term, newest reservation first.
	 *
	 * Three or more digits search phone numbers whatever their formatting, a term with @ searches email,
	 * anything else searches names. Anonymized contacts are never returned.
	 */
	public function search( string $term, int $limit = 200 ): array {
		$wpdb   = $this->wpdb;
		$term   = trim( $term );
		$digits = self::digits( $term );
		if ( strlen( $digits ) >= 3 && strlen( $digits ) >= strlen( (string) preg_replace( '/[\s+()\-.]/', '', $term ) ) ) {
			$column = 'phone_digits';
			// A country code typed in front still finds a number stored without it.
			$value = strlen( $digits ) > 8 ? substr( $digits, -8 ) : $digits;
		} elseif ( false !== strpos( $term, '@' ) ) {
			$column = 'email';
			$value  = strtolower( $term );
		} elseif ( strlen( $term ) >= 2 ) {
			$column = 'name';
			$value  = $term;
		} else {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE anonymized = %d AND %i LIKE %s ORDER BY reservation_id DESC LIMIT %d',
				$this->table,
				0,
				$column,
				'%' . $wpdb->esc_like( $value ) . '%',
				max( 1, min( 500, $limit ) )
			),
			ARRAY_A
		);

		return array_map( array( $this, 'map_row' ), is_array( $rows ) ? $rows : array() );
	}

	/** Phone digits only, so differently formatted numbers match. */
	public static function digits( string $value ): string {
		return substr( (string) preg_replace( '/\D+/', '', $value ), 0, 32 );
	}

	/** Insert or replace the reservation's contact snapshot. */
	public function save( int $reservation_id, ReservationContact $contact ): void {
		$wpdb = $this->wpdb;
		if ( $reservation_id < 1 ) {
			throw new RuntimeException( 'A contact needs an existing reservation.' );
		}
		$now                    = $this->timestamp();
		$fields                 = array_merge(
			$contact->to_array(),
			array(
				'anonymized' => 0,
				'updated_at' => $now,
			)
		);
		$fields['phone_digits'] = self::digits( (string) ( $fields['phone'] ?? '' ) );
		if ( null !== $this->find( $reservation_id ) ) {
			$ok = $wpdb->update( $this->table, $fields, array( 'reservation_id' => $reservation_id ) );
		} else {
			$ok = $wpdb->insert(
				$this->table,
				array_merge(
					array(
						'reservation_id' => $reservation_id,
						'created_at'     => $now,
					),
					$fields
				)
			);
		}
		if ( false === $ok ) {
			throw new RuntimeException( 'Could not save the reservation contact.' );
		}
	}

	public function delete( int $reservation_id ): void {
		$wpdb = $this->wpdb;
		if ( false === $wpdb->delete( $this->table, array( 'reservation_id' => $reservation_id ) ) ) {
			throw new RuntimeException( 'Could not remove the reservation contact.' );
		}
	}

	/** Remove the personal data but keep the row, so history shows that a contact existed. */
	public function anonymize( int $reservation_id ): bool {
		$wpdb   = $this->wpdb;
		$result = $wpdb->update(
			$this->table,
			array(
				'name'       => '',
				'email'      => '',
				'phone'      => '',
				'locale'     => '',
				'anonymized' => 1,
				'updated_at' => $this->timestamp(),
			),
			array( 'reservation_id' => $reservation_id )
		);
		if ( false === $result ) {
			throw new RuntimeException( 'Could not anonymize the reservation contact.' );
		}

		return $result > 0;
	}

	private function map_row( array $row ): array {
		return array(
			'reservation_id' => (int) $row['reservation_id'],
			'name'           => (string) $row['name'],
			'email'          => (string) $row['email'],
			'phone'          => (string) $row['phone'],
			'locale'         => (string) $row['locale'],
			'anonymized'     => 1 === (int) $row['anonymized'],
		);
	}

	private function timestamp(): string {
		return $this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
