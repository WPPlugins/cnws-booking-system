<?php
/**
 * Native WPDB reservation link repository.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

use DateTimeZone;
use RuntimeException;
use CNWSBooking\Contracts\ClockInterface;
use CNWSBooking\Contracts\ReservationLinkRepositoryInterface;
use CNWSBooking\Core\Reservations\ReservationLink;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Booking System owns these custom tables. Capacity, locks and idempotency must read the live rows inside
// transactions, so the storage layer queries them directly and deliberately bypasses the object cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Stores generic links between reservations and host or module records. */
final class NativeReservationLinkRepository implements ReservationLinkRepositoryInterface {
	/** @var object */ private $wpdb;
	/** @var ClockInterface */ private $clock;
	/** @var string */ private $table;

	public function __construct( $wpdb, ClockInterface $clock ) {
		$this->wpdb  = $wpdb;
		$this->clock = $clock;
		$this->table = DatabaseSchema::table( $wpdb, 'reservation_links' );
	}

	/** Return one reservation's links in type order. */
	public function for_reservation( int $reservation_id ): array {
		return $this->for_reservations( array( $reservation_id ) )[ $reservation_id ] ?? array();
	}

	/** Return links keyed by reservation ID with one bounded query. */
	public function for_reservations( array $reservation_ids ): array {
		$wpdb = $this->wpdb;
		$ids  = $this->positive_ids( $reservation_ids );
		if ( empty( $ids ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN () placeholders are built for the spread IDs.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE reservation_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY reservation_id ASC, link_type ASC', $this->table, ...$ids ), ARRAY_A );
		$links = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$links[ (int) $row['reservation_id'] ][] = $this->map_row( $row );
		}

		return $links;
	}

	/** Return every link of one type pointing at any of the given keys. */
	public function find_by_keys( string $link_type, array $link_keys ): array {
		$wpdb = $this->wpdb;
		$keys = array_values(
			array_unique(
				array_filter(
					array_map( 'strval', $link_keys ),
					static function ( string $key ): bool {
						return '' !== $key && strlen( $key ) <= 191;
					}
				)
			)
		);
		if ( empty( $keys ) || 1 !== preg_match( '/^[a-z][a-z0-9_-]{0,63}$/', $link_type ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN () placeholders are built for the spread IDs.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE link_type = %s AND link_key IN (' . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ') ORDER BY reservation_id ASC', $this->table, $link_type, ...$keys ), ARRAY_A );

		return array_map( array( $this, 'map_row' ), is_array( $rows ) ? $rows : array() );
	}

	/** Set the reservation's link of this type, replacing an earlier one. */
	public function save( int $reservation_id, ReservationLink $link ): void {
		$wpdb = $this->wpdb;
		if ( $reservation_id < 1 ) {
			throw new RuntimeException( 'A link needs an existing reservation.' );
		}
		$this->delete( $reservation_id, $link->type() );
		$ok = $wpdb->insert(
			$this->table,
			array(
				'reservation_id' => $reservation_id,
				'link_type'      => $link->type(),
				'link_key'       => $link->key(),
				'owner'          => $link->owner(),
				'created_at'     => $this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
			)
		);
		if ( false === $ok ) {
			throw new RuntimeException( 'Could not save the reservation link.' );
		}
	}

	public function delete( int $reservation_id, string $link_type ): void {
		$wpdb = $this->wpdb;
		if ( false === $wpdb->delete(
			$this->table,
			array(
				'reservation_id' => $reservation_id,
				'link_type'      => $link_type,
			)
		) ) {
			throw new RuntimeException( 'Could not remove the reservation link.' );
		}
	}

	private function map_row( array $row ): array {
		return array(
			'reservation_id' => (int) $row['reservation_id'],
			'type'           => (string) $row['link_type'],
			'key'            => (string) $row['link_key'],
			'owner'          => (string) $row['owner'],
		);
	}

	private function positive_ids( array $ids ): array {
		return array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $ids ),
					static function ( int $id ): bool {
						return $id > 0;
					}
				)
			)
		);
	}
}
