<?php
/**
 * Pure resource capacity resolver.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Occupancy;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Evaluates capacity over every boundary segment of a candidate interval, buffers included. */
final class CapacityService {
	/** Resolve one candidate against already-loaded ledger facts. */
	public function check( int $resource_capacity, ResourceAllocation $candidate, array $existing_allocations, int $exclude_allocation_id = 0, ?AllocationSourceIdentity $exclude_source = null ): CapacityResult {
		if ( $resource_capacity < 1 ) {
			throw new InvalidArgumentException( 'Resource capacity must be at least one.' );
		}
		if ( $candidate->capacity_units() > $resource_capacity ) {
			return new CapacityResult( false, $resource_capacity, $candidate->capacity_units(), $resource_capacity );
		}

		$relevant = array();
		$points   = array(
			$candidate->blocked_starts_at()->getTimestamp(),
			$candidate->blocked_ends_at()->getTimestamp(),
		);
		foreach ( $existing_allocations as $allocation ) {
			if ( ! $allocation instanceof ResourceAllocation ) {
				throw new InvalidArgumentException( 'Capacity checks require ResourceAllocation models.' );
			}
			if ( ! $allocation->is_active() || $allocation->resource_id() !== $candidate->resource_id() ) {
				continue;
			}
			if ( $exclude_allocation_id > 0 && $allocation->id() === $exclude_allocation_id ) {
				continue;
			}
			if ( null !== $exclude_source && $allocation->source()->equals( $exclude_source ) ) {
				continue;
			}
			if ( ! $allocation->overlaps( $candidate->blocked_starts_at(), $candidate->blocked_ends_at() ) ) {
				continue;
			}

			$relevant[] = $allocation;
			$points[]   = max( $points[0], $allocation->blocked_starts_at()->getTimestamp() );
			$points[]   = min( $points[1], $allocation->blocked_ends_at()->getTimestamp() );
		}

		$points = array_values( array_unique( $points ) );
		sort( $points, SORT_NUMERIC );
		$minimum_free = $resource_capacity;
		$conflicts    = array();
		for ( $index = 0, $count = count( $points ) - 1; $index < $count; $index++ ) {
			$segment_start = $points[ $index ];
			$segment_end   = $points[ $index + 1 ];
			if ( $segment_end <= $segment_start ) {
				continue;
			}

			$consumed = 0;
			$covering = array();
			foreach ( $relevant as $allocation ) {
				if ( $allocation->blocked_starts_at()->getTimestamp() < $segment_end && $allocation->blocked_ends_at()->getTimestamp() > $segment_start ) {
					$consumed  += $allocation->capacity_units();
					$covering[] = $allocation;
				}
			}
			$minimum_free = min( $minimum_free, max( 0, $resource_capacity - $consumed ) );
			if ( $consumed + $candidate->capacity_units() > $resource_capacity ) {
				foreach ( $covering as $allocation ) {
					$conflicts[ $allocation->id() . ':' . $allocation->source()->type() . ':' . $allocation->source()->key() ] = $allocation;
				}
			}
		}

		return new CapacityResult( array() === $conflicts, $resource_capacity, $candidate->capacity_units(), $minimum_free, array_values( $conflicts ) );
	}
}
