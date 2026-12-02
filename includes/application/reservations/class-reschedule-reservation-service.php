<?php
/**
 * Atomic reservation reschedule use case.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Application\Reservations;

use DateTimeImmutable;
use Throwable;
use CNWSBooking\Contracts\PhaseRepositoryInterface;
use CNWSBooking\Contracts\ReservationRepositoryInterface;
use CNWSBooking\Contracts\ResourceAllocationRepositoryInterface;
use CNWSBooking\Contracts\ResourceLockManagerInterface;
use CNWSBooking\Contracts\ResourceRepositoryInterface;
use CNWSBooking\Contracts\ServiceDefinitionRepositoryInterface;
use CNWSBooking\Contracts\TransactionManagerInterface;
use CNWSBooking\Core\Availability\AvailabilityResult;
use CNWSBooking\Core\Availability\ResourceAvailabilityService;
use CNWSBooking\Core\Occupancy\CapacityService;
use CNWSBooking\Core\Occupancy\ResourceAllocation;
use CNWSBooking\Core\Reservations\PhaseResourceRequirement;
use CNWSBooking\Core\Reservations\Reservation;
use CNWSBooking\Core\Reservations\ReservationAllocationPlanner;
use CNWSBooking\Core\Reservations\ReservationPhase;
use CNWSBooking\Core\Reservations\ReservationPreflightResult;
use CNWSBooking\Core\Resources\Resource;
use CNWSBooking\Core\Services\ServiceDefinition;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Moves a whole reservation journey to a new start and optionally to other resources of the same type.
 *
 * The journey keeps its phase lengths and gaps, and each allocation row is updated in place
 * instead of released and recreated. A moved requirement takes the new resource's buffers.
 * The reservation's own current allocations never conflict with its new interval.
 */
final class RescheduleReservationService {
	const MOVED            = 'reservation_rescheduled';
	const UNCHANGED        = 'reservation_unchanged';
	const NOT_FOUND        = 'reservation_not_found';
	const NOT_MOVABLE      = 'reservation_not_movable';
	const LOCK_UNAVAILABLE = 'reservation_lock_unavailable';

	/** @var ReservationRepositoryInterface */
	private $reservations;
	/** @var PhaseRepositoryInterface */
	private $phases;
	/** @var ResourceRepositoryInterface */
	private $resources;
	/** @var ResourceAllocationRepositoryInterface */
	private $allocations;
	/** @var ResourceAvailabilityService */
	private $availability;
	/** @var ResourceLockManagerInterface */
	private $locks;
	/** @var TransactionManagerInterface */
	private $transactions;
	/** @var CapacityService */
	private $capacity;
	/** @var ReservationAllocationPlanner */
	private $planner;
	/** @var ServiceDefinitionRepositoryInterface|null */
	private $definitions;

	public function __construct( ReservationRepositoryInterface $reservations, PhaseRepositoryInterface $phases, ResourceRepositoryInterface $resources, ResourceAllocationRepositoryInterface $allocations, ResourceAvailabilityService $availability, ResourceLockManagerInterface $locks, TransactionManagerInterface $transactions, CapacityService $capacity, ReservationAllocationPlanner $planner, ?ServiceDefinitionRepositoryInterface $definitions = null ) {
		$this->definitions  = $definitions;
		$this->reservations = $reservations;
		$this->phases       = $phases;
		$this->resources    = $resources;
		$this->allocations  = $allocations;
		$this->availability = $availability;
		$this->locks        = $locks;
		$this->transactions = $transactions;
		$this->capacity     = $capacity;
		$this->planner      = $planner;
	}

	/**
	 * Evaluate a move without locks or writes.
	 *
	 * @param array<int,int> $resource_moves Current resource ID => new resource ID.
	 */
	public function preflight( int $reservation_id, DateTimeImmutable $new_start, string $availability_scope = 'default', array $resource_moves = array() ): ReservationPreflightResult {
		$candidate = $this->candidate( $reservation_id, $new_start, $resource_moves );
		if ( ! is_array( $candidate ) ) {
			return new ReservationPreflightResult( $candidate );
		}
		$failure = $this->failure( $candidate, $availability_scope );

		return $failure ?? new ReservationPreflightResult( ReservationPreflightResult::AVAILABLE, $this->preview( $candidate ) );
	}

	/**
	 * Move the reservation atomically and return the outcome code with any failure context.
	 *
	 * @param array<int,int> $resource_moves Current resource ID => new resource ID.
	 * @return array{code:string,context:array}
	 */
	public function reschedule( int $reservation_id, DateTimeImmutable $new_start, string $availability_scope = 'default', int $lock_timeout_seconds = 5, array $resource_moves = array() ): array {
		$candidate = $this->candidate( $reservation_id, $new_start, $resource_moves );
		if ( ! is_array( $candidate ) ) {
			return array(
				'code'    => $candidate,
				'context' => array(),
			);
		}
		$resource_ids = $this->resource_ids( array_merge( $candidate['plan'], $candidate['previous'] ) );
		if ( ! $this->locks->acquire( $resource_ids, $lock_timeout_seconds ) ) {
			return array(
				'code'    => self::LOCK_UNAVAILABLE,
				'context' => array(),
			);
		}

		try {
			$this->transactions->begin();
			$candidate = $this->candidate( $reservation_id, $new_start, $resource_moves );
			if ( ! is_array( $candidate ) || $this->resource_ids( array_merge( $candidate['plan'], $candidate['previous'] ) ) !== $resource_ids ) {
				$this->transactions->rollback();
				return array(
					'code'    => is_array( $candidate ) ? self::NOT_MOVABLE : $candidate,
					'context' => array(),
				);
			}
			if ( 0 === $candidate['offset'] && ! $candidate['moved'] ) {
				$this->transactions->rollback();
				return array(
					'code'    => self::UNCHANGED,
					'context' => array(),
				);
			}
			$failure = $this->failure( $candidate, $availability_scope );
			if ( null !== $failure ) {
				$this->transactions->rollback();
				return array(
					'code'    => $failure->code(),
					'context' => $failure->context(),
				);
			}

			$moved = $candidate['reservation'];
			$this->reservations->update(
				$reservation_id,
				array(
					'starts_at' => $moved->starts_at(),
					'ends_at'   => $moved->ends_at(),
				)
			);
			$requirements_by_sequence = array();
			foreach ( $candidate['bundles'] as $bundle ) {
				$requirements_by_sequence[ $bundle['phase']->sequence() ] = $bundle['requirements'];
			}
			$this->phases->replace_reservation_phases(
				$reservation_id,
				array_map(
					static function ( array $bundle ): array {
						return $bundle['phase']->to_array(); },
					$candidate['bundles']
				)
			);
			foreach ( $this->phases->get_reservation_phases( $reservation_id ) as $stored_phase ) {
				$this->phases->replace_phase_requirements(
					(int) $stored_phase['id'],
					array_map(
						static function ( PhaseResourceRequirement $requirement ): array {
							return $requirement->to_array(); },
						$requirements_by_sequence[ (int) $stored_phase['sequence'] ] ?? array()
					)
				);
			}
			foreach ( $candidate['plan'] as $index => $allocation ) {
				$previous = $candidate['previous'][ $index ]->source();
				$current  = $this->allocations->find_by_source( $previous->type(), $previous->key() );
				if ( null === $current ) {
					$this->allocations->create( $allocation->to_array() );
					continue;
				}
				$this->allocations->update(
					(int) $current['id'],
					array(
						'resource_id'           => $allocation->resource_id(),
						'source_key'            => $allocation->source()->key(),
						'starts_at'             => $allocation->starts_at(),
						'ends_at'               => $allocation->ends_at(),
						'buffer_before_minutes' => $allocation->buffer_before_minutes(),
						'buffer_after_minutes'  => $allocation->buffer_after_minutes(),
						'status'                => ResourceAllocation::STATUS_ACTIVE,
					)
				);
			}
			$this->transactions->commit();

			return array(
				'code'    => self::MOVED,
				'context' => array(),
			);
		} catch ( Throwable $error ) {
			$this->transactions->rollback();
			throw $error;
		} finally {
			$this->locks->release( $resource_ids );
		}
	}

	/**
	 * The stored reservation shifted to the new start, or a failure code.
	 *
	 * @return array|string
	 */
	private function candidate( int $reservation_id, DateTimeImmutable $new_start, array $resource_moves = array() ) {
		$record = $reservation_id > 0 ? $this->reservations->find( $reservation_id ) : null;
		if ( null === $record ) {
			return self::NOT_FOUND;
		}
		$reservation = Reservation::from_array( $record );
		if ( ! in_array( $reservation->status(), array( Reservation::STATUS_PENDING, Reservation::STATUS_CONFIRMED ), true ) || '00' !== $new_start->format( 's' ) ) {
			return self::NOT_MOVABLE;
		}
		if ( ! $this->start_allowed( $reservation, $new_start ) ) {
			return ReservationPreflightResult::START_NOT_ON_INTERVAL;
		}
		$offset       = $new_start->getTimestamp() - $reservation->starts_at()->getTimestamp();
		$requirements = $this->phases->get_reservation_requirements( $reservation_id );
		$bundles      = array();
		$current      = array();
		$moved_any    = false;
		$unused       = $resource_moves;
		foreach ( $this->phases->get_reservation_phases( $reservation_id ) as $phase_record ) {
			$phase               = ReservationPhase::from_array( $phase_record );
			$items               = array_map( array( PhaseResourceRequirement::class, 'from_array' ), $requirements[ $phase->id() ] ?? array() );
			$current[]           = array(
				'phase'        => $phase,
				'requirements' => $items,
			);
			$fields              = $phase->to_array();
			$fields['starts_at'] = $this->shift( $phase->starts_at(), $offset );
			$fields['ends_at']   = $this->shift( $phase->ends_at(), $offset );
			$moved_items         = array();
			foreach ( $items as $item ) {
				$target = (int) ( $resource_moves[ $item->resource_id() ] ?? 0 );
				unset( $unused[ $item->resource_id() ] );
				if ( $target < 1 || $target === $item->resource_id() ) {
					$moved_items[] = $item;
					continue;
				}
				$replacement = $this->moved_requirement( $item, $target );
				if ( ! $replacement instanceof PhaseResourceRequirement ) {
					return $replacement;
				}
				$moved_items[] = $replacement;
				$moved_any     = true;
			}
			$bundles[] = array(
				'phase'        => ReservationPhase::from_array( $fields ),
				'requirements' => $moved_items,
			);
		}
		if ( ! $bundles || ! empty( $unused ) ) {
			return self::NOT_MOVABLE;
		}
		$fields              = $reservation->to_array();
		$fields['starts_at'] = $this->shift( $reservation->starts_at(), $offset );
		$fields['ends_at']   = $this->shift( $reservation->ends_at(), $offset );
		$moved               = Reservation::from_array( $fields );
		$previous            = $this->planner->plan( $reservation, $current );

		return array(
			'offset'      => $offset,
			'moved'       => $moved_any,
			'reservation' => $moved,
			'bundles'     => $bundles,
			'plan'        => $this->planner->plan( $moved, $bundles ),
			'previous'    => $previous,
			'own'         => $this->source_keys( $previous ),
		);
	}

	/**
	 * The requirement on another resource of the same type, with that resource's buffers, or a failure code.
	 *
	 * @return PhaseResourceRequirement|string
	 */
	private function moved_requirement( PhaseResourceRequirement $requirement, int $target ) {
		$from = $this->resources->find( $requirement->resource_id() );
		$to   = $this->resources->find( $target );
		if ( null === $to ) {
			return ReservationPreflightResult::RESOURCE_NOT_FOUND;
		}
		$resource = Resource::from_array( $to );
		if ( null === $from || Resource::from_array( $from )->type() !== $resource->type() ) {
			return self::NOT_MOVABLE;
		}
		$fields                          = $requirement->to_array();
		$fields['resource_id']           = $target;
		$fields['buffer_before_minutes'] = (int) ( $to['buffer_before_minutes'] ?? 0 );
		$fields['buffer_after_minutes']  = (int) ( $to['buffer_after_minutes'] ?? 0 );

		return PhaseResourceRequirement::from_array( $fields );
	}

	/** First soft or hard reason the moved journey cannot be booked, ignoring its own current allocations. */
	private function failure( array $candidate, string $availability_scope ): ?ReservationPreflightResult {
		foreach ( $candidate['plan'] as $allocation ) {
			$reason = $this->availability->resolve_interval( $allocation->resource_id(), $allocation->starts_at(), $allocation->ends_at(), $availability_scope );
			if ( AvailabilityResult::AVAILABLE !== $reason ) {
				return new ReservationPreflightResult(
					$reason,
					array(),
					array(
						'resource_id'        => $allocation->resource_id(),
						'requested_interval' => array(
							'starts_at' => $allocation->starts_at(),
							'ends_at'   => $allocation->ends_at(),
						),
					)
				);
			}
		}
		$accepted = array();
		foreach ( $candidate['plan'] as $allocation ) {
			$record = $this->resources->find( $allocation->resource_id() );
			if ( null === $record ) {
				return new ReservationPreflightResult( ReservationPreflightResult::RESOURCE_NOT_FOUND, array(), array( 'resource_id' => $allocation->resource_id() ) );
			}
			$resource = Resource::from_array( $record );
			if ( ! $resource->is_active() ) {
				return new ReservationPreflightResult( ReservationPreflightResult::RESOURCE_INACTIVE, array(), array( 'resource_id' => $allocation->resource_id() ) );
			}
			$others = array();
			foreach ( $this->allocations->find_overlapping( $resource->id(), $allocation->blocked_starts_at(), $allocation->blocked_ends_at() ) as $row ) {
				$model = ResourceAllocation::from_array( $row );
				if ( ! isset( $candidate['own'][ $model->source()->type() . "\0" . $model->source()->key() ] ) ) {
					$others[] = $model;
				}
			}
			$capacity = $this->capacity->check( $resource->capacity(), $allocation, array_merge( $others, $accepted ) );
			if ( ! $capacity->is_available() ) {
				return new ReservationPreflightResult(
					ReservationPreflightResult::CAPACITY_CONFLICT,
					array(),
					array(
						'resource_id'        => $allocation->resource_id(),
						'requested_interval' => array(
							'starts_at' => $allocation->starts_at(),
							'ends_at'   => $allocation->ends_at(),
						),
					)
				);
			}
			$accepted[] = $allocation;
		}

		return null;
	}

	private function preview( array $candidate ): array {
		$moved = $candidate['reservation'];
		return array(
			'available'   => true,
			'journey'     => array(
				'starts_at' => $moved->starts_at(),
				'ends_at'   => $moved->ends_at(),
			),
			'allocations' => array_map(
				static function ( ResourceAllocation $allocation ): array {
					return array(
						'resource_id'    => $allocation->resource_id(),
						'starts_at'      => $allocation->starts_at(),
						'ends_at'        => $allocation->ends_at(),
						'capacity_units' => $allocation->capacity_units(),
					);
				},
				$candidate['plan']
			),
		);
	}

	/** @param ResourceAllocation[] $plan */
	private function resource_ids( array $plan ): array {
		$ids = array_values(
			array_unique(
				array_map(
					static function ( ResourceAllocation $allocation ): int {
						return $allocation->resource_id();
					},
					$plan
				)
			)
		);
		sort( $ids );
		return $ids;
	}

	/** @param ResourceAllocation[] $plan */
	private function source_keys( array $plan ): array {
		$keys = array();
		foreach ( $plan as $allocation ) {
			$keys[ $allocation->source()->type() . "\0" . $allocation->source()->key() ] = true;
		}
		return $keys;
	}

	/** A booking made from a definition keeps the definition's start interval when it moves. */
	private function start_allowed( Reservation $reservation, DateTimeImmutable $new_start ): bool {
		$definition_id = $reservation->source_service_definition_id();
		$record        = null === $definition_id || null === $this->definitions ? null : $this->definitions->find( $definition_id );

		return null === $record || ServiceDefinition::from_array( $record )->allows_start( $new_start->setTimezone( wp_timezone() ) );
	}

	private function shift( DateTimeImmutable $time, int $offset ): DateTimeImmutable {
		return $time->setTimestamp( $time->getTimestamp() + $offset );
	}
}
