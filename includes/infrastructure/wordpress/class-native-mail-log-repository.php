<?php
/**
 * Native WPDB booking mail log.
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

/** Keeps one row per booking mail, sent or not, so staff can see what customers and the business were told. */
final class NativeMailLogRepository {
	public const STATUSES = array( 'sent', 'failed', 'disabled', 'skipped' );

	/** @var object */ private $wpdb;
	/** @var ClockInterface */ private $clock;
	/** @var string */ private $table;

	public function __construct( $wpdb, ClockInterface $clock ) {
		$this->wpdb  = $wpdb;
		$this->clock = $clock;
		$this->table = DatabaseSchema::table( $wpdb, 'mail_log' );
	}

	/** Store one entry and return its ID. */
	public function add( int $reservation_id, string $type, string $recipient, string $subject, string $message, string $status ): int {
		$wpdb = $this->wpdb;
		if ( ! in_array( $status, self::STATUSES, true ) || 1 !== preg_match( '/^[a-z][a-z_]{0,39}$/', $type ) ) {
			throw new RuntimeException( 'The mail log entry is invalid.' );
		}
		$ok = $wpdb->insert(
			$this->table,
			array(
				'reservation_id' => max( 0, $reservation_id ),
				'mail_type'      => $type,
				'recipient'      => substr( $recipient, 0, 191 ),
				'subject'        => substr( $subject, 0, 255 ),
				'message'        => $message,
				'status'         => $status,
				'created_at'     => $this->now(),
			)
		);
		if ( false === $ok ) {
			throw new RuntimeException( 'Could not write the mail log.' );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Newest entries first, optionally limited to some mail types; one more row than asked shows that a next page exists.
	 *
	 * @param string[] $types Mail types, or empty for all.
	 */
	public function latest( array $types, int $per_page, int $page ): array {
		$wpdb   = $this->wpdb;
		$types  = array_values(
			array_filter(
				$types,
				static function ( $type ): bool {
					return is_string( $type ) && 1 === preg_match( '/^[a-z][a-z_]{0,39}$/', $type );
				}
			)
		);
		$limit  = max( 1, min( 200, $per_page ) ) + 1;
		$offset = max( 0, $page - 1 ) * max( 1, min( 200, $per_page ) );
		if ( empty( $types ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d', $this->table, $limit, $offset ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN () placeholders are built for the spread types.
				$wpdb->prepare( 'SELECT * FROM %i WHERE mail_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d', $this->table, ...array_merge( $types, array( $limit, $offset ) ) ),
				ARRAY_A
			);
		}

		return array_map( array( $this, 'map_row' ), is_array( $rows ) ? $rows : array() );
	}

	/** Entries for some reservations, oldest first, for the personal-data export. */
	public function for_reservations( array $reservation_ids ): array {
		$wpdb = $this->wpdb;
		$ids  = $this->positive_ids( $reservation_ids );
		if ( empty( $ids ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN () placeholders are built for the spread IDs.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE reservation_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY created_at ASC, id ASC', $this->table, ...$ids ), ARRAY_A );

		return array_map( array( $this, 'map_row' ), is_array( $rows ) ? $rows : array() );
	}

	/** Remove recipient, subject and text of a reservation's entries; type, status and time stay. */
	public function anonymize_reservation( int $reservation_id ): bool {
		$wpdb = $this->wpdb;
		if ( $reservation_id < 1 ) {
			return false;
		}
		$result = $wpdb->update(
			$this->table,
			array(
				'recipient' => '',
				'subject'   => '',
				'message'   => '',
			),
			array( 'reservation_id' => $reservation_id )
		);
		if ( false === $result ) {
			throw new RuntimeException( 'Could not anonymize the mail log.' );
		}

		return $result > 0;
	}

	/** Delete entries older than the given number of days. */
	public function purge_older_than( int $days ): int {
		$wpdb   = $this->wpdb;
		$cutoff = $this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) )->modify( '-' . max( 1, $days ) . ' days' )->format( 'Y-m-d H:i:s' );
		$result = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $this->table, $cutoff ) );

		return false === $result ? 0 : (int) $result;
	}

	private function map_row( array $row ): array {
		return array(
			'id'             => (int) $row['id'],
			'reservation_id' => (int) $row['reservation_id'],
			'type'           => (string) $row['mail_type'],
			'recipient'      => (string) $row['recipient'],
			'subject'        => (string) $row['subject'],
			'message'        => (string) $row['message'],
			'status'         => (string) $row['status'],
			'created_at'     => new \DateTimeImmutable( (string) $row['created_at'], new DateTimeZone( 'UTC' ) ),
		);
	}

	private function now(): string {
		return $this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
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
