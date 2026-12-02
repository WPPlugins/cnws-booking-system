<?php
/**
 * Availability repository contract.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Contracts;

use DateTimeImmutable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Supplies the ordered facts needed by the future availability resolver.
 */
interface AvailabilityRepositoryInterface {
	/** Return configured state and general opening periods keyed by ISO weekday. */
	public function get_general_opening_hours( string $scope_key = 'default' ): array;

	/** Return one weekly or anchored fortnightly base availability definition. */
	public function get_resource_availability( int $resource_id ): array;

	/** Return complete base definitions keyed by resource ID in one batch. */
	public function get_resource_availability_batch( array $resource_ids ): array;

	/** Return effective resource schedule rows for one date when a caller needs raw records. */
	public function get_resource_schedule( int $resource_id, DateTimeImmutable $date ): array;

	/** Return exceptions overlapping one half-open interval. */
	public function get_resource_exceptions( int $resource_id, DateTimeImmutable $start, DateTimeImmutable $end ): array;

	/** Return range-bounded exceptions keyed by resource ID in one batch. */
	public function get_resource_exceptions_batch( array $resource_ids, DateTimeImmutable $start, DateTimeImmutable $end ): array;

	/** Return occupied units in one half-open interval. */
	public function get_used_capacity( int $resource_id, DateTimeImmutable $start, DateTimeImmutable $end, int $exclude_reservation_id = 0 ): int;
}
