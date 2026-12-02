<?php
/**
 * Native WPDB reservation repository.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use CNWSBooking\Contracts\ClockInterface;
use CNWSBooking\Contracts\ReservationRepositoryInterface;
use CNWSBooking\Core\Reservations\Reservation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Booking System owns these custom tables. Capacity, locks and idempotency must read the live rows inside
// transactions, so the storage layer queries them directly and deliberately bypasses the object cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Persists canonical standalone reservation journeys. */
final class NativeReservationRepository implements ReservationRepositoryInterface {
	/** @var object */
	private $wpdb;
	/** @var ClockInterface */
	private $clock;
	/** @var string */
	private $table;

	public function __construct( $wpdb, ClockInterface $clock ) {
		$this->wpdb  = $wpdb;
		$this->clock = $clock;
		$this->table = DatabaseSchema::table( $wpdb, 'reservations' );
	}

	public function find( int $reservation_id ): ?array {
		$wpdb = $this->wpdb;
		if ( $reservation_id < 1 ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', $this->table, $reservation_id ), ARRAY_A );

		return is_array( $row ) ? $this->map_row( $row ) : null;
	}

	/** Return reservations keyed by ID with one bounded query. */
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
		$rows         = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $this->table, ...$ids ), ARRAY_A );
		$reservations = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$reservations[ (int) $row['id'] ] = $this->map_row( $row );
		}

		return $reservations;
	}

	public function find_by_idempotency_key( string $idempotency_key ): ?array {
		$wpdb = $this->wpdb;
		if ( '' === trim( $idempotency_key ) ) {
			return null;
		}
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE idempotency_key = %s LIMIT 1', $this->table, $idempotency_key ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->map_row( $row ) : null;
	}

	/** Return journeys intersecting one half-open UTC range in deterministic order. */
	public function find_in_range( DateTimeImmutable $starts_at, DateTimeImmutable $ends_at, array $statuses = array() ): array {
		$wpdb = $this->wpdb;
		if ( $ends_at <= $starts_at ) {
			return array();
		}
		$allowed  = array( Reservation::STATUS_PENDING, Reservation::STATUS_CONFIRMED, Reservation::STATUS_CANCELLED, Reservation::STATUS_COMPLETED );
		$statuses = array_values( array_unique( array_map( 'strval', $statuses ) ) );
		foreach ( $statuses as $status ) {
			if ( ! in_array( $status, $allowed, true ) ) {
				throw new InvalidArgumentException( 'Reservation status filter is invalid.' );
			}
		}
		if ( empty( $statuses ) ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i WHERE starts_at < %s AND ends_at > %s ORDER BY starts_at ASC, ends_at ASC, id ASC', $this->table, $this->utc( $ends_at ), $this->utc( $starts_at ) ),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN () placeholders are built for the spread IDs.
				$wpdb->prepare(
					'SELECT * FROM %i WHERE starts_at < %s AND ends_at > %s AND status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ') ORDER BY starts_at ASC, ends_at ASC, id ASC',
					$this->table,
					$this->utc( $ends_at ),
					$this->utc( $starts_at ),
					...$statuses
				),
				ARRAY_A
			);
		}

		return array_map( array( $this, 'map_row' ), is_array( $rows ) ? $rows : array() );
	}

	public function has_source_service_definition( int $definition_id ): bool {
		$wpdb = $this->wpdb;
		if ( $definition_id < 1 ) {
			return false;
		}
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id FROM %i WHERE source_service_definition_id = %d LIMIT 1', $this->table, $definition_id ),
			ARRAY_A
		);
		return is_array( $row );
	}

	public function create( array $reservation, string $idempotency_key ): int {
		$wpdb  = $this->wpdb;
		$model = Reservation::from_array(
			array_merge(
				$reservation,
				array(
					'id'              => 0,
					'idempotency_key' => $idempotency_key,
				)
			)
		);
		$now   = $this->timestamp();
		$ok    = $wpdb->insert(
			$this->table,
			array(
				'status'                       => $model->status(),
				'starts_at'                    => $this->utc( $model->starts_at() ),
				'ends_at'                      => $this->utc( $model->ends_at() ),
				'party_size'                   => $model->party_size(),
				'customer_type'                => $model->to_array()['customer_type'],
				'customer_key'                 => $model->to_array()['customer_key'],
				'source_service_definition_id' => $model->source_service_definition_id(),
				'idempotency_key'              => $model->idempotency_key()->value(),
				'command_fingerprint'          => $model->command_fingerprint(),
				'soft_override_used'           => $model->soft_override_used() ? 1 : 0,
				'soft_override_reasons'        => $this->encode_reasons( $model->soft_override_reasons() ),
				'created_at'                   => $now,
				'updated_at'                   => $now,
			)
		);
		if ( false === $ok ) {
			throw new RuntimeException( 'Could not create the reservation.' );
		}

		return (int) $wpdb->insert_id;
	}

	public function update( int $reservation_id, array $changes ): bool {
		$wpdb    = $this->wpdb;
		$current = $this->find( $reservation_id );
		if ( null === $current ) {
			return false;
		}
		$model  = Reservation::from_array(
			array_merge(
				$current,
				$changes,
				array(
					'id'                  => $reservation_id,
					'idempotency_key'     => $current['idempotency_key'],
					'command_fingerprint' => $current['command_fingerprint'],
				)
			)
		);
		$fields = $model->to_array();
		$result = $wpdb->update(
			$this->table,
			array(
				'status'                => $model->status(),
				'starts_at'             => $this->utc( $model->starts_at() ),
				'ends_at'               => $this->utc( $model->ends_at() ),
				'party_size'            => $model->party_size(),
				'customer_type'         => $fields['customer_type'],
				'customer_key'          => $fields['customer_key'],
				'soft_override_used'    => $model->soft_override_used() ? 1 : 0,
				'soft_override_reasons' => $this->encode_reasons( $model->soft_override_reasons() ),
				'updated_at'            => $this->timestamp(),
			),
			array( 'id' => $reservation_id )
		);
		if ( false === $result ) {
			throw new RuntimeException( 'Could not update the reservation.' );
		}

		return true;
	}

	private function map_row( array $row ): array {
		$reasons = json_decode( (string) $row['soft_override_reasons'], true );
		return Reservation::from_array(
			array(
				'id'                           => (int) $row['id'],
				'status'                       => (string) $row['status'],
				'starts_at'                    => (string) $row['starts_at'],
				'ends_at'                      => (string) $row['ends_at'],
				'party_size'                   => (int) $row['party_size'],
				'customer_type'                => null === $row['customer_type'] ? null : (string) $row['customer_type'],
				'customer_key'                 => null === $row['customer_key'] ? null : (string) $row['customer_key'],
				'source_service_definition_id' => isset( $row['source_service_definition_id'] ) ? (int) $row['source_service_definition_id'] : null,
				'idempotency_key'              => (string) $row['idempotency_key'],
				'command_fingerprint'          => (string) $row['command_fingerprint'],
				'soft_override_used'           => 1 === (int) $row['soft_override_used'],
				'soft_override_reasons'        => is_array( $reasons ) ? $reasons : array(),
				'created_at'                   => (string) $row['created_at'],
				'updated_at'                   => (string) $row['updated_at'],
			)
		)->to_array();
	}

	private function encode_reasons( array $reasons ): string {
		$encoded = wp_json_encode( array_values( $reasons ) );
		return false === $encoded ? '[]' : $encoded;
	}

	private function utc( DateTimeImmutable $date_time ): string {
		return $date_time->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	private function timestamp(): string {
		return $this->utc( $this->clock->now() );
	}
}
