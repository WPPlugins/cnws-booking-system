<?php
/**
 * Reservation repository contract.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Contracts;

use DateTimeImmutable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists canonical reservations without assuming Hotel or order context.
 */
interface ReservationRepositoryInterface {
	/** Return one canonical reservation or null. */
	public function find( int $reservation_id ): ?array;

	/** Return reservations keyed by ID. */
	public function find_many( array $reservation_ids ): array;

	/** Return the reservation created by one explicit command identity. */
	public function find_by_idempotency_key( string $idempotency_key ): ?array;

	/** Return journeys intersecting one bounded range, optionally filtered by status. */
	public function find_in_range( DateTimeImmutable $starts_at, DateTimeImmutable $ends_at, array $statuses = array() ): array;

	/** Whether any canonical reservation originated from one Service Definition. */
	public function has_source_service_definition( int $definition_id ): bool;

	/** Create one reservation and return its canonical identifier. */
	public function create( array $reservation, string $idempotency_key ): int;

	/** Persist an allowed reservation-state update. */
	public function update( int $reservation_id, array $changes ): bool;
}
