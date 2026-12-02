<?php
/**
 * Resource repository contract.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Supplies storage-neutral resource records and allocation candidates.
 */
interface ResourceRepositoryInterface {
	/** Return one resource record or null when it does not exist. */
	public function find( int $resource_id ): ?array;

	/** Return all resource records in deterministic repository order. */
	public function find_all(): array;

	/** Return all active resource records in deterministic repository order. */
	public function find_active(): array;

	/** Return active resources of one registered resource type. */
	public function find_active_by_type( string $resource_type ): array;

	/** Return deterministic candidates matching normalized requirement criteria. */
	public function find_candidates( array $requirement ): array;
}
