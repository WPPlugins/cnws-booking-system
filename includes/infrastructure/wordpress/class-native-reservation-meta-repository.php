<?php
/**
 * Native WPDB reservation meta repository.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

use DateTimeZone;
use RuntimeException;
use CNWSBooking\Contracts\ClockInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Booking System owns these custom tables. Capacity, locks and idempotency must read the live rows inside
// transactions, so the storage layer queries them directly and deliberately bypasses the object cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Stores small JSON values per reservation and key, such as booking-form answers or the settlement. */
final class NativeReservationMetaRepository {
	public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

	/** @var object */ private $wpdb;
	/** @var ClockInterface */ private $clock;
	/** @var string */ private $table;

	public function __construct( $wpdb, ClockInterface $clock ) {
		$this->wpdb  = $wpdb;
		$this->clock = $clock;
		$this->table = DatabaseSchema::table( $wpdb, 'reservation_meta' );
	}

	/** Return one reservation's values keyed by meta key. */
	public function for_reservation( int $reservation_id ): array {
		return $this->for_reservations( array( $reservation_id ) )[ $reservation_id ] ?? array();
	}

	/** Return values keyed by reservation ID and meta key with one bounded query. */
	public function for_reservations( array $reservation_ids ): array {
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
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE reservation_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY reservation_id ASC, meta_key ASC', $this->table, ...$ids ), ARRAY_A );
		$values = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$values[ (int) $row['reservation_id'] ][ (string) $row['meta_key'] ] = json_decode( (string) $row['meta_value'], true );
		}

		return $values;
	}

	/** Replace one value; scalars and arrays of scalars only. */
	public function set( int $reservation_id, string $key, $value ): void {
		$wpdb = $this->wpdb;
		if ( $reservation_id < 1 || 1 !== preg_match( self::KEY_PATTERN, $key ) ) {
			throw new RuntimeException( 'The reservation meta key is invalid.' );
		}
		$encoded = wp_json_encode( $value );
		if ( false === $encoded || strlen( $encoded ) > 65535 ) {
			throw new RuntimeException( 'The reservation meta value cannot be stored.' );
		}
		$this->delete( $reservation_id, $key );
		$ok = $wpdb->insert(
			$this->table,
			array(
				'reservation_id' => $reservation_id,
				'meta_key'       => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Own indexed table, not postmeta.
				'meta_value'     => $encoded, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Own table, read by primary key.
				'updated_at'     => $this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
			)
		);
		if ( false === $ok ) {
			throw new RuntimeException( 'Could not save the reservation meta value.' );
		}
	}

	public function delete( int $reservation_id, string $key ): void {
		$wpdb = $this->wpdb;
		if ( false === $wpdb->delete(
			$this->table,
			array(
				'reservation_id' => $reservation_id,
				'meta_key'       => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Own indexed table.
			)
		) ) {
			throw new RuntimeException( 'Could not remove the reservation meta value.' );
		}
	}
}
