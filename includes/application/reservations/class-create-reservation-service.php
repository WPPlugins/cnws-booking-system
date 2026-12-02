<?php
/**
 * Atomic standalone reservation creation use case.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Application\Reservations;

use InvalidArgumentException;
use Throwable;
use CNWSBooking\Contracts\PhaseRepositoryInterface;
use CNWSBooking\Contracts\ReservationContactRepositoryInterface;
use CNWSBooking\Contracts\ReservationLinkRepositoryInterface;
use CNWSBooking\Contracts\ReservationRepositoryInterface;
use CNWSBooking\Contracts\ResourceAllocationRepositoryInterface;
use CNWSBooking\Contracts\ResourceLockManagerInterface;
use CNWSBooking\Contracts\ResourceRepositoryInterface;
use CNWSBooking\Contracts\TransactionManagerInterface;
use CNWSBooking\Core\Availability\AvailabilityResult;
use CNWSBooking\Core\Availability\ResourceAvailabilityService;
use CNWSBooking\Core\IdempotencyKey;
use CNWSBooking\Core\Occupancy\CapacityService;
use CNWSBooking\Core\Occupancy\ResourceAllocation;
use CNWSBooking\Core\Reservations\CreateReservationResult;
use CNWSBooking\Core\Reservations\PhaseResourceRequirement;
use CNWSBooking\Core\Reservations\Reservation;
use CNWSBooking\Core\Reservations\ReservationAllocationPlanner;
use CNWSBooking\Core\Reservations\ReservationPhase;
use CNWSBooking\Core\Reservations\ReservationPreflightResult;
use CNWSBooking\Core\Reservations\ReservationContact;
use CNWSBooking\Core\Reservations\ReservationLink;
use CNWSBooking\Core\Resources\Resource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Creates the reservation snapshot and every occupancy fact in one transaction. */
final class CreateReservationService {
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
	/** @var ReservationContactRepositoryInterface|null */
	private $contacts;
	/** @var ReservationLinkRepositoryInterface|null */
	private $links;

	public function __construct( ReservationRepositoryInterface $reservations, PhaseRepositoryInterface $phases, ResourceRepositoryInterface $resources, ResourceAllocationRepositoryInterface $allocations, ResourceAvailabilityService $availability, ResourceLockManagerInterface $locks, TransactionManagerInterface $transactions, CapacityService $capacity, ReservationAllocationPlanner $planner, ?ReservationContactRepositoryInterface $contacts = null, ?ReservationLinkRepositoryInterface $links = null ) {
		$this->contacts     = $contacts;
		$this->links        = $links;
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

	/** Validate and create one complete reservation snapshot atomically. */
	public function create( array $command, int $lock_timeout_seconds = 5, ?int $source_service_definition_id = null ): CreateReservationResult {
		$prepared       = $this->prepare( $command, $source_service_definition_id );
		$reservation    = $prepared['reservation'];
		$bundles        = $prepared['bundles'];
		$plan           = $prepared['plan'];
		$allow_override = $prepared['allow_override'];
		$existing       = $this->reservations->find_by_idempotency_key( $reservation->idempotency_key()->value() );
		if ( null !== $existing ) {
			return $this->idempotent_result( $existing, $reservation );
		}

		$soft_failures  = $this->soft_failures( $plan, $prepared['availability_scope'] );
		$soft_rejection = $this->soft_rejection( $soft_failures, $allow_override );
		if ( null !== $soft_rejection ) {
			return $soft_rejection;
		}
		$resource_ids = array_values(
			array_unique(
				array_map(
					static function ( ResourceAllocation $allocation ): int {
						return $allocation->resource_id();
					},
					$plan
				)
			)
		);
		if ( ! $this->locks->acquire( $resource_ids, $lock_timeout_seconds ) ) {
			return new CreateReservationResult( CreateReservationResult::LOCK_UNAVAILABLE );
		}

		try {
			$this->transactions->begin();
			$existing = $this->reservations->find_by_idempotency_key( $reservation->idempotency_key()->value() );
			if ( null !== $existing ) {
				$this->transactions->rollback();
				return $this->idempotent_result( $existing, $reservation );
			}

			$post_lock_failures = $this->soft_failures( $plan, $prepared['availability_scope'] );
			$soft_rejection     = $this->soft_rejection( $post_lock_failures, $allow_override );
			if ( null !== $soft_rejection ) {
				$this->transactions->rollback();
				return $soft_rejection;
			}
			$all_failures                                = array_values( array_unique( array_merge( $soft_failures, $post_lock_failures ), SORT_REGULAR ) );
			$override_reasons                            = array_values( array_unique( array_column( $all_failures, 'audit' ) ) );
			$reservation_fields                          = $reservation->to_array();
			$reservation_fields['soft_override_used']    = ! empty( $override_reasons );
			$reservation_fields['soft_override_reasons'] = $override_reasons;
			$reservation                                 = Reservation::from_array( $reservation_fields );

			$hard_failure = $this->hard_failure( $plan );
			if ( null !== $hard_failure ) {
				$this->transactions->rollback();
				if ( ReservationPreflightResult::CAPACITY_CONFLICT === $hard_failure->code() ) {
					return new CreateReservationResult( CreateReservationResult::CAPACITY_CONFLICT, 0, ReservationPreflightResult::CAPACITY_CONFLICT, ! empty( $override_reasons ), $override_reasons );
				}
				return new CreateReservationResult( CreateReservationResult::SOFT_UNAVAILABLE, 0, $hard_failure->code() );
			}

			$reservation_id = $this->reservations->create( $reservation->to_array(), $reservation->idempotency_key()->value() );
			$this->phases->replace_reservation_phases(
				$reservation_id,
				array_map(
					static function ( array $bundle ): array {
						return $bundle['phase']->to_array(); },
					$bundles
				)
			);
			$stored_phases            = $this->phases->get_reservation_phases( $reservation_id );
			$requirements_by_sequence = array();
			foreach ( $bundles as $bundle ) {
				$requirements_by_sequence[ $bundle['phase']->sequence() ] = $bundle['requirements'];
			}
			foreach ( $stored_phases as $stored_phase ) {
				$requirements = $requirements_by_sequence[ (int) $stored_phase['sequence'] ] ?? array();
				$this->phases->replace_phase_requirements(
					(int) $stored_phase['id'],
					array_map(
						static function ( PhaseResourceRequirement $requirement ): array {
							return $requirement->to_array(); },
						$requirements
					)
				);
			}
			foreach ( $plan as $allocation ) {
				$this->allocations->create( $allocation->to_array() );
			}
			if ( null !== $prepared['contact'] && null !== $this->contacts ) {
				$this->contacts->save( $reservation_id, $prepared['contact'] );
			}
			foreach ( null === $this->links ? array() : $prepared['links'] as $link ) {
				$this->links->save( $reservation_id, $link );
			}
			$this->transactions->commit();

			return new CreateReservationResult( CreateReservationResult::CREATED, $reservation_id, '', ! empty( $override_reasons ), $override_reasons );
		} catch ( Throwable $error ) {
			$this->transactions->rollback();
			throw $error;
		} finally {
			$this->locks->release( $resource_ids );
		}
	}

	/** Evaluate the canonical reservation plan without locks, transactions, or writes. */
	public function preflight( array $command, ?int $source_service_definition_id = null ): ReservationPreflightResult {
		$prepared       = $this->prepare( $command, $source_service_definition_id );
		$plan           = $prepared['plan'];
		$soft_failures  = $this->soft_failures( $plan, $prepared['availability_scope'] );
		$overridable    = array( AvailabilityResult::OUTSIDE_OPENING_HOURS, AvailabilityResult::OUTSIDE_RESOURCE_SCHEDULE, AvailabilityResult::BLOCKED_BY_EXCEPTION );
		$override_audit = array();
		foreach ( $soft_failures as $failure ) {
			if ( ! $prepared['allow_override'] || ! in_array( $failure['reason'], $overridable, true ) ) {
				return new ReservationPreflightResult( $failure['reason'], array(), $failure['context'] );
			}
			$override_audit[] = $failure['audit'];
		}

		$hard_failure = $this->hard_failure( $plan );
		if ( null !== $hard_failure ) {
			return $hard_failure;
		}

		return new ReservationPreflightResult(
			ReservationPreflightResult::AVAILABLE,
			$this->preflight_preview( $prepared, array_values( array_unique( $override_audit ) ) )
		);
	}

	/** Validate command facts and build their immutable pure-domain representation. */
	private function prepare( array $command, ?int $source_service_definition_id ): array {
		$idempotency = IdempotencyKey::from_command( (string) ( $command['producer'] ?? '' ), (string) ( $command['command_id'] ?? '' ) );
		$status      = (string) ( $command['status'] ?? Reservation::STATUS_PENDING );
		if ( ! in_array( $status, array( Reservation::STATUS_PENDING, Reservation::STATUS_CONFIRMED ), true ) ) {
			throw new InvalidArgumentException( 'New reservations must start pending or confirmed.' );
		}
		$bundles = array();
		foreach ( $command['phases'] ?? array() as $phase_record ) {
			$phase = ReservationPhase::from_array( $phase_record );
			if ( '00' !== $phase->starts_at()->format( 's' ) || '00' !== $phase->ends_at()->format( 's' ) ) {
				throw new InvalidArgumentException( 'Reservation phases must align to whole minutes.' );
			}
			$requirements = array();
			foreach ( $phase_record['resources'] ?? array() as $requirement ) {
				$requirements[] = PhaseResourceRequirement::from_array( $requirement );
			}
			usort(
				$requirements,
				static function ( PhaseResourceRequirement $left, PhaseResourceRequirement $right ): int {
					return $left->resource_id() <=> $right->resource_id();
				}
			);
			$bundles[] = array(
				'phase'        => $phase,
				'requirements' => $requirements,
			);
		}
		if ( empty( $bundles ) ) {
			throw new InvalidArgumentException( 'A reservation requires at least one phase.' );
		}
		usort(
			$bundles,
			static function ( array $left, array $right ): int {
				return $left['phase']->sequence() <=> $right['phase']->sequence();
			}
		);
		$contact     = $this->contact( $command );
		$links       = $this->links( $command );
		$canonical   = $this->canonical_command( $status, $command, $bundles, $source_service_definition_id, $contact, $links );
		$fingerprint = hash( 'sha256', (string) json_encode( $canonical, JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Stored idempotency fingerprints must stay byte-identical.
		$bundles     = $this->with_resource_buffers( $bundles );
		$first       = $bundles[0]['phase'];
		$last        = $bundles[ count( $bundles ) - 1 ]['phase'];
		$reservation = new Reservation(
			0,
			$status,
			$first->starts_at(),
			$last->ends_at(),
			isset( $command['party_size'] ) ? (int) $command['party_size'] : 1,
			isset( $command['customer_type'] ) ? (string) $command['customer_type'] : null,
			isset( $command['customer_key'] ) ? (string) $command['customer_key'] : null,
			$idempotency,
			$fingerprint,
			false,
			array(),
			null,
			null,
			$source_service_definition_id
		);
		$plan        = $this->planner->plan( $reservation, $bundles );

		return array(
			'reservation'        => $reservation,
			'bundles'            => $bundles,
			'plan'               => $plan,
			'allow_override'     => ! empty( $command['allow_soft_availability_override'] ),
			'availability_scope' => (string) ( $command['availability_scope'] ?? 'default' ),
			'contact'            => $contact,
			'links'              => $links,
		);
	}

	/** Return the optional contact snapshot, or null when the command has none. */
	private function contact( array $command ): ?ReservationContact {
		$contact = $command['contact'] ?? null;
		if ( null === $contact || array() === $contact ) {
			return null;
		}
		if ( ! is_array( $contact ) ) {
			throw new InvalidArgumentException( 'The reservation contact must be an array.' );
		}

		return ReservationContact::from_array( $contact );
	}

	/** @return ReservationLink[] Optional links, at most one of each type. */
	private function links( array $command ): array {
		$records = $command['links'] ?? array();
		if ( ! is_array( $records ) ) {
			throw new InvalidArgumentException( 'Reservation links must be a list.' );
		}
		$links = array();
		foreach ( $records as $record ) {
			$link = ReservationLink::from_array( is_array( $record ) ? $record : array() );
			if ( isset( $links[ $link->type() ] ) ) {
				throw new InvalidArgumentException( 'A reservation may have only one link of each type.' );
			}
			$links[ $link->type() ] = $link;
		}
		ksort( $links, SORT_STRING );

		return array_values( $links );
	}

	/** Give each requirement without its own buffers the buffers of its resource, so the snapshot keeps them. */
	private function with_resource_buffers( array $bundles ): array {
		$resources = array();
		foreach ( $bundles as $index => $bundle ) {
			foreach ( $bundle['requirements'] as $position => $requirement ) {
				$id = $requirement->resource_id();
				if ( ! array_key_exists( $id, $resources ) ) {
					$record           = $this->resources->find( $id );
					$resources[ $id ] = null === $record ? null : Resource::from_array( $record );
				}
				if ( null !== $resources[ $id ] ) {
					$bundles[ $index ]['requirements'][ $position ] = $requirement->with_resource_buffers( $resources[ $id ]->buffer_before_minutes(), $resources[ $id ]->buffer_after_minutes() );
				}
			}
		}

		return $bundles;
	}

	/** Produce a deterministic material-command representation for conflict detection. */
	private function canonical_command( string $status, array $command, array $bundles, ?int $source_service_definition_id, ?ReservationContact $contact = null, array $links = array() ): array {
		$phases = array();
		foreach ( $bundles as $bundle ) {
			$phase        = $bundle['phase'];
			$requirements = array();
			foreach ( $bundle['requirements'] as $requirement ) {
				$fields = array(
					'resource_id'    => $requirement->resource_id(),
					'capacity_units' => $requirement->capacity_units(),
					'continuity_key' => $requirement->continuity_key(),
				);
				// Optional facts join the fingerprint only when present, so earlier commands keep their fingerprints.
				if ( null !== $requirement->buffer_before_minutes() || null !== $requirement->buffer_after_minutes() ) {
					$fields['buffers'] = array( $requirement->buffer_before_minutes(), $requirement->buffer_after_minutes() );
				}
				$requirements[] = $fields;
			}
			$phase_fields = $phase->to_array();
			$phases[]     = array(
				'sequence'          => $phase->sequence(),
				'title'             => $phase_fields['title'],
				'phase_kind'        => $phase_fields['phase_kind'],
				'starts_at'         => $phase->starts_at()->format( DATE_ATOM ),
				'ends_at'           => $phase->ends_at()->format( DATE_ATOM ),
				'customer_occupied' => $phase_fields['customer_occupied'],
				'resources'         => $requirements,
			);
		}

		$canonical = array(
			'status'                       => $status,
			'source_service_definition_id' => $source_service_definition_id,
			'party_size'                   => isset( $command['party_size'] ) ? (int) $command['party_size'] : 1,
			'customer_type'                => $command['customer_type'] ?? null,
			'customer_key'                 => $command['customer_key'] ?? null,
			'allow_override'               => ! empty( $command['allow_soft_availability_override'] ),
			'availability_scope'           => (string) ( $command['availability_scope'] ?? 'default' ),
			'phases'                       => $phases,
		);
		if ( null !== $contact ) {
			$canonical['contact'] = $contact->to_array();
		}
		if ( array() !== $links ) {
			$canonical['links'] = array_map(
				static function ( ReservationLink $link ): array {
					return $link->to_array();
				},
				$links
			);
		}

		return $canonical;
	}

	/** Return each allocation's precise first failed soft layer. */
	private function soft_failures( array $plan, string $availability_scope ): array {
		$failures = array();
		foreach ( $plan as $allocation ) {
			$reason = $this->availability->resolve_interval( $allocation->resource_id(), $allocation->starts_at(), $allocation->ends_at(), $availability_scope );
			if ( AvailabilityResult::AVAILABLE !== $reason ) {
				$failures[] = array(
					'reason'  => $reason,
					'audit'   => 'resource:' . $allocation->resource_id() . ':' . $reason,
					'context' => array(
						'resource_id'        => $allocation->resource_id(),
						'requested_interval' => array(
							'starts_at' => $allocation->starts_at(),
							'ends_at'   => $allocation->ends_at(),
						),
					),
				);
			}
		}

		return $failures;
	}

	/** Return a soft rejection unless every failure is explicitly overridable. */
	private function soft_rejection( array $failures, bool $allow_override ): ?CreateReservationResult {
		if ( empty( $failures ) ) {
			return null;
		}
		$overridable = array( AvailabilityResult::OUTSIDE_OPENING_HOURS, AvailabilityResult::OUTSIDE_RESOURCE_SCHEDULE, AvailabilityResult::BLOCKED_BY_EXCEPTION );
		foreach ( $failures as $failure ) {
			if ( ! $allow_override || ! in_array( $failure['reason'], $overridable, true ) ) {
				return new CreateReservationResult( CreateReservationResult::SOFT_UNAVAILABLE, 0, $failure['reason'] );
			}
		}

		return null;
	}

	/** Resolve a repeated command or a material idempotency-key conflict. */
	private function idempotent_result( array $existing, Reservation $candidate ): CreateReservationResult {
		if ( (string) $existing['command_fingerprint'] !== $candidate->command_fingerprint() ) {
			return new CreateReservationResult( CreateReservationResult::IDEMPOTENCY_CONFLICT, (int) $existing['id'] );
		}

		return new CreateReservationResult(
			CreateReservationResult::EXISTING,
			(int) $existing['id'],
			'',
			! empty( $existing['soft_override_used'] ),
			$existing['soft_override_reasons'] ?? array()
		);
	}

	/** Return a presentation-neutral preview of the already-materialized candidate. */
	private function preflight_preview( array $prepared, array $override_reasons ): array {
		$phases = array();
		foreach ( $prepared['bundles'] as $bundle ) {
			$phase                   = $bundle['phase'];
			$phase_data              = $phase->to_array();
			$phase_data['resources'] = array_map(
				static function ( PhaseResourceRequirement $requirement ): array {
					return $requirement->to_array(); },
				$bundle['requirements']
			);
			$phases[]                = $phase_data;
		}
		$allocations = array_map(
			static function ( ResourceAllocation $allocation ): array {
				return array(
					'resource_id'           => $allocation->resource_id(),
					'starts_at'             => $allocation->starts_at(),
					'ends_at'               => $allocation->ends_at(),
					'capacity_units'        => $allocation->capacity_units(),
					'buffer_before_minutes' => $allocation->buffer_before_minutes(),
					'buffer_after_minutes'  => $allocation->buffer_after_minutes(),
				);
			},
			$prepared['plan']
		);
		$reservation = $prepared['reservation'];

		return array(
			'available'                    => true,
			'source_service_definition_id' => $reservation->source_service_definition_id(),
			'journey'                      => array(
				'starts_at' => $reservation->starts_at(),
				'ends_at'   => $reservation->ends_at(),
			),
			'phases'                       => $phases,
			'allocations'                  => $allocations,
			'soft_override_used'           => ! empty( $override_reasons ),
			'soft_override_reasons'        => $override_reasons,
		);
	}

	/** Return safe hard-conflict detail without reservation/customer metadata. */
	private function capacity_context( ResourceAllocation $candidate, \CNWSBooking\Core\Occupancy\CapacityResult $capacity ): array {
		$conflicts = array_map(
			static function ( ResourceAllocation $allocation ): array {
				return array(
					'starts_at'      => $allocation->starts_at(),
					'ends_at'        => $allocation->ends_at(),
					'capacity_units' => $allocation->capacity_units(),
				);
			},
			$capacity->conflicting_allocations()
		);

		return array(
			'resource_id'           => $candidate->resource_id(),
			'requested_interval'    => array(
				'starts_at' => $candidate->starts_at(),
				'ends_at'   => $candidate->ends_at(),
			),
			'conflicting_intervals' => $conflicts,
			'resource_capacity'     => $capacity->resource_capacity(),
			'requested_units'       => $capacity->requested_units(),
			'available_units'       => $capacity->available_units(),
		);
	}

	/** Run the hard resource/capacity evaluation shared by preflight and final create. */
	private function hard_failure( array $plan ): ?ReservationPreflightResult {
		$accepted = array();
		foreach ( $plan as $candidate ) {
			$resource_record = $this->resources->find( $candidate->resource_id() );
			if ( null === $resource_record ) {
				return new ReservationPreflightResult( ReservationPreflightResult::RESOURCE_NOT_FOUND, array(), array( 'resource_id' => $candidate->resource_id() ) );
			}
			$resource = Resource::from_array( $resource_record );
			if ( ! $resource->is_active() ) {
				return new ReservationPreflightResult( ReservationPreflightResult::RESOURCE_INACTIVE, array(), array( 'resource_id' => $candidate->resource_id() ) );
			}
			$records  = $this->allocations->find_overlapping( $resource->id(), $candidate->blocked_starts_at(), $candidate->blocked_ends_at() );
			$models   = array_merge( array_map( array( ResourceAllocation::class, 'from_array' ), $records ), $accepted );
			$capacity = $this->capacity->check( $resource->capacity(), $candidate, $models );
			if ( ! $capacity->is_available() ) {
				return new ReservationPreflightResult( ReservationPreflightResult::CAPACITY_CONFLICT, array(), $this->capacity_context( $candidate, $capacity ) );
			}
			$accepted[] = $candidate;
		}

		return null;
	}
}
