<?php
/**
 * Service definition aggregate repository contract.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Persists reusable service templates independently from reservation snapshots. */
interface ServiceDefinitionRepositoryInterface {
	/** Return one definition record or null. */
	public function find( int $definition_id ): ?array;

	/** Return active definitions in deterministic ID order. */
	public function find_active(): array;

	/** Return ordered phase templates for one definition. */
	public function get_phase_templates( int $definition_id ): array;

	/** Return ordered requirement templates for one phase template. */
	public function get_phase_requirements( int $phase_template_id ): array;

	/** Return a complete definition aggregate or null. */
	public function get_aggregate( int $definition_id ): ?array;

	/** Atomically create or replace one complete definition aggregate. */
	public function save_aggregate( array $aggregate ): int;

	/** Deactivate a definition without touching historical reservations. */
	public function deactivate( int $definition_id ): bool;

	/** Delete one aggregate after the application layer has proved eligibility. */
	public function delete_aggregate( int $definition_id ): void;
}
