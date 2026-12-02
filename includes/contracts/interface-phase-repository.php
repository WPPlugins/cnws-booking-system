<?php
/**
 * Reservation phase repository contract.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Separates definition templates from immutable reservation snapshots.
 */
interface PhaseRepositoryInterface {
	/** Return ordered phase templates for one service definition. */
	public function get_definition_phases( int $service_definition_id ): array;

	/** Return ordered immutable phase snapshots for one reservation. */
	public function get_reservation_phases( int $reservation_id ): array;

	/** Return ordered snapshot phases keyed by reservation ID in one batch. */
	public function get_reservation_phases_batch( array $reservation_ids ): array;

	/** Atomically replace active reservation phase snapshots inside a transaction. */
	public function replace_reservation_phases( int $reservation_id, array $phases ): void;

	/** Return ordered concrete resource requirements for one phase. */
	public function get_phase_requirements( int $reservation_phase_id ): array;

	/** Return concrete requirements keyed by phase ID in one batch. */
	public function get_phase_requirements_batch( array $phase_ids ): array;

	/** Return all concrete requirements keyed by reservation phase ID. */
	public function get_reservation_requirements( int $reservation_id ): array;

	/** Replace one phase's immutable concrete resource requirements. */
	public function replace_phase_requirements( int $reservation_phase_id, array $requirements ): void;
}
