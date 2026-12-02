<?php
/**
 * Atomic reservation cancellation use case.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Application\Reservations;

use Throwable;
use CNWSBooking\Contracts\PhaseRepositoryInterface;
use CNWSBooking\Contracts\ReservationRepositoryInterface;
use CNWSBooking\Contracts\ResourceAllocationRepositoryInterface;
use CNWSBooking\Contracts\ResourceLockManagerInterface;
use CNWSBooking\Contracts\TransactionManagerInterface;
use CNWSBooking\Core\Reservations\PhaseResourceRequirement;
use CNWSBooking\Core\Reservations\Reservation;
use CNWSBooking\Core\Reservations\ReservationAllocationPlanner;
use CNWSBooking\Core\Reservations\ReservationPhase;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Cancels the aggregate while retaining snapshots and released ledger history. */
final class CancelReservationService {
	/** @var ReservationRepositoryInterface */
	private $reservations;
	/** @var PhaseRepositoryInterface */
	private $phases;
	/** @var ResourceAllocationRepositoryInterface */
	private $allocations;
	/** @var ResourceLockManagerInterface */
	private $locks;
	/** @var TransactionManagerInterface */
	private $transactions;
	/** @var ReservationAllocationPlanner */
	private $planner;

	public function __construct( ReservationRepositoryInterface $reservations, PhaseRepositoryInterface $phases, ResourceAllocationRepositoryInterface $allocations, ResourceLockManagerInterface $locks, TransactionManagerInterface $transactions, ReservationAllocationPlanner $planner ) {
		$this->reservations = $reservations;
		$this->phases       = $phases;
		$this->allocations  = $allocations;
		$this->locks        = $locks;
		$this->transactions = $transactions;
		$this->planner      = $planner;
	}

	/** Cancel once; a repeated cancellation is a successful no-op. */
	public function cancel( int $reservation_id, int $lock_timeout_seconds = 5 ): bool {
		$record = $this->reservations->find( $reservation_id );
		if ( null === $record ) {
			return false;
		}
		$reservation  = Reservation::from_array( $record );
		$bundles      = $this->load_bundles( $reservation_id );
		$plan         = $this->planner->plan( $reservation, $bundles );
		$resource_ids = array_values(
			array_unique(
				array_map(
					static function ( $allocation ): int {
						return $allocation->resource_id();
					},
					$plan
				)
			)
		);
		if ( ! $this->locks->acquire( $resource_ids, $lock_timeout_seconds ) ) {
			return false;
		}

		try {
			$this->transactions->begin();
			$fresh = $this->reservations->find( $reservation_id );
			if ( null === $fresh ) {
				$this->transactions->rollback();
				return false;
			}
			if ( Reservation::STATUS_CANCELLED === (string) $fresh['status'] ) {
				$this->transactions->commit();
				return true;
			}
			$this->reservations->update( $reservation_id, array( 'status' => Reservation::STATUS_CANCELLED ) );
			foreach ( $plan as $allocation ) {
				$this->allocations->release_by_source( $allocation->source()->type(), $allocation->source()->key() );
			}
			$this->transactions->commit();

			return true;
		} catch ( Throwable $error ) {
			$this->transactions->rollback();
			throw $error;
		} finally {
			$this->locks->release( $resource_ids );
		}
	}

	/** Reconstruct planner bundles entirely from persisted snapshots. */
	private function load_bundles( int $reservation_id ): array {
		$requirements = $this->phases->get_reservation_requirements( $reservation_id );
		$bundles      = array();
		foreach ( $this->phases->get_reservation_phases( $reservation_id ) as $phase_record ) {
			$phase     = ReservationPhase::from_array( $phase_record );
			$bundles[] = array(
				'phase'        => $phase,
				'requirements' => array_map( array( PhaseResourceRequirement::class, 'from_array' ), $requirements[ $phase->id() ] ?? array() ),
			);
		}

		return $bundles;
	}
}
