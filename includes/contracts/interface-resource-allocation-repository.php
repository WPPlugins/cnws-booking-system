<?php
/**
 * Resource allocation persistence contract.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Contracts;

use DateTimeImmutable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Persists ledger facts without deciding whether capacity is available. */
interface ResourceAllocationRepositoryInterface {
	/** Return one allocation record or null. */
	public function find( int $allocation_id ): ?array;

	/** Return one allocation by its stable producer-owned identity. */
	public function find_by_source( string $source_type, string $source_key ): ?array;

	/** Return active allocations whose blocked interval, buffers included, overlaps the half-open range. */
	public function find_overlapping( int $resource_id, DateTimeImmutable $starts_at, DateTimeImmutable $ends_at, int $exclude_allocation_id = 0 ): array;

	/** Return active allocations in one bounded range, optionally for selected resources. */
	public function find_active_in_range( DateTimeImmutable $starts_at, DateTimeImmutable $ends_at, array $resource_ids = array() ): array;

	/** Insert one validated allocation and return its generated ID. */
	public function create( array $allocation ): int;

	/** Replace mutable fields of one existing allocation. */
	public function update( int $allocation_id, array $allocation ): bool;

	/** Mark one source allocation released while retaining its history. */
	public function release_by_source( string $source_type, string $source_key ): bool;
}
