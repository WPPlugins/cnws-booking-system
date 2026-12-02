<?php
/**
 * Pure reservation allocation planner.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Reservations;

use InvalidArgumentException;
use CNWSBooking\Core\Occupancy\AllocationSourceIdentity;
use CNWSBooking\Core\Occupancy\ResourceAllocation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Converts immutable phase requirements into traceable occupancy facts. */
final class ReservationAllocationPlanner {
	/**
	 * @param Reservation $reservation Reservation journey and idempotency identity.
	 * @param array<int,array{phase:ReservationPhase,requirements:array<int,PhaseResourceRequirement>}> $bundles Ordered phase bundles.
	 * @return ResourceAllocation[]
	 */
	public function plan( Reservation $reservation, array $bundles ): array {
		if ( empty( $bundles ) ) {
			throw new InvalidArgumentException( 'A reservation requires at least one phase.' );
		}
		usort(
			$bundles,
			static function ( array $left, array $right ): int {
				return $left['phase']->sequence() <=> $right['phase']->sequence();
			}
		);

		$sequences          = array();
		$continuity         = array();
		$allocations        = array();
		$previous_end       = null;
		$planned            = array();
		$resources_by_phase = array();
		$phase_windows      = array();
		$position           = 0;
		foreach ( $bundles as $bundle ) {
			if ( ! isset( $bundle['phase'], $bundle['requirements'] ) || ! $bundle['phase'] instanceof ReservationPhase || ! is_array( $bundle['requirements'] ) ) {
				throw new InvalidArgumentException( 'Allocation plans require phase and requirement models.' );
			}
			$phase = $bundle['phase'];
			if ( isset( $sequences[ $phase->sequence() ] ) ) {
				throw new InvalidArgumentException( 'Reservation phase sequences must be unique.' );
			}
			if ( null !== $previous_end && $phase->starts_at() < $previous_end ) {
				throw new InvalidArgumentException( 'Reservation phases must not overlap.' );
			}
			$sequences[ $phase->sequence() ] = true;
			$previous_end                    = $phase->ends_at();
			$phase_resources                 = array();
			foreach ( $bundle['requirements'] as $requirement ) {
				if ( ! $requirement instanceof PhaseResourceRequirement ) {
					throw new InvalidArgumentException( 'Allocation plans require PhaseResourceRequirement models.' );
				}
				if ( isset( $phase_resources[ $requirement->resource_id() ] ) ) {
					throw new InvalidArgumentException( 'A resource may appear only once in one phase.' );
				}
				$phase_resources[ $requirement->resource_id() ] = true;
				$key = $requirement->continuity_key();
				if ( null !== $key && isset( $continuity[ $key ] ) && $continuity[ $key ] !== $requirement->resource_id() ) {
					throw new InvalidArgumentException( 'A continuity key must retain the same concrete resource.' );
				}
				if ( null !== $key ) {
					$continuity[ $key ] = $requirement->resource_id();
				}
				$planned[] = array(
					'index'       => $position,
					'phase'       => $phase,
					'requirement' => $requirement,
				);
			}
			$resources_by_phase[ $position ] = $phase_resources;
			$phase_windows[ $position ]      = $phase;
			++$position;
		}
		foreach ( $planned as $item ) {
			$phase       = $item['phase'];
			$requirement = $item['requirement'];
			$index       = $item['index'];
			$resource_id = $requirement->resource_id();
			// A resource kept across adjacent phases of one journey has no turnover in between.
			$continues_from = $index > 0 && isset( $resources_by_phase[ $index - 1 ][ $resource_id ] ) && $phase_windows[ $index - 1 ]->ends_at() == $phase->starts_at(); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Compares DateTime instants.
			$continues_into = isset( $resources_by_phase[ $index + 1 ][ $resource_id ] ) && $phase_windows[ $index + 1 ]->starts_at() == $phase->ends_at(); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Compares DateTime instants.
			$source_key     = $reservation->idempotency_key()->value() . ':' . $phase->sequence() . ':' . $resource_id;
			$allocations[]  = new ResourceAllocation(
				0,
				$resource_id,
				new AllocationSourceIdentity( 'reservation_phase', $source_key ),
				$phase->starts_at(),
				$phase->ends_at(),
				$requirement->capacity_units(),
				ResourceAllocation::STATUS_ACTIVE,
				null,
				null,
				$continues_from ? 0 : (int) $requirement->buffer_before_minutes(),
				$continues_into ? 0 : (int) $requirement->buffer_after_minutes()
			);
		}
		$first = $bundles[0]['phase'];
		$last  = $bundles[ count( $bundles ) - 1 ]['phase'];
		if ( $reservation->starts_at() != $first->starts_at() || $reservation->ends_at() != $last->ends_at() ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Compares DateTime instants.
			throw new InvalidArgumentException( 'Reservation journey must equal the complete phase envelope.' );
		}
		if ( empty( $allocations ) ) {
			throw new InvalidArgumentException( 'A reservation requires at least one concrete resource requirement.' );
		}

		return $allocations;
	}
}
