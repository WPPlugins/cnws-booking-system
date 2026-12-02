<?php
/**
 * Availability write contract.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Persists complete validated availability definitions and concrete blocks. */
interface AvailabilityStoreInterface {
	/** Replace the global opening-hours configuration atomically. */
	public function replace_general_opening_hours( array $definition, string $scope_key = 'default' ): void;

	/** Replace one resource's complete recurring schedule atomically. */
	public function replace_resource_availability( int $resource_id, array $definition ): void;

	/** Create or update a canonical exception and return its identifier. */
	public function save_exception( array $exception ): int;

	/** Update one resource-owned exception while retaining its canonical ID. */
	public function update_exception( int $exception_id, array $exception ): bool;

	/** Remove one resource-owned exception. */
	public function remove_exception( int $resource_id, int $exception_id ): bool;
}
