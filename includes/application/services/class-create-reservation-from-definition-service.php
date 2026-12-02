<?php
/**
 * Reservation creation from one reusable service definition.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Application\Services;

use DateTimeImmutable;
use InvalidArgumentException;
use CNWSBooking\Application\Reservations\CreateReservationService;
use CNWSBooking\Contracts\ResourceRepositoryInterface;
use CNWSBooking\Contracts\ServiceDefinitionLockManagerInterface;
use CNWSBooking\Contracts\ServiceDefinitionRepositoryInterface;
use CNWSBooking\Core\Reservations\CreateReservationResult;
use CNWSBooking\Core\Reservations\ReservationPreflightResult;
use CNWSBooking\Core\Resources\Resource;
use CNWSBooking\Core\Services\ReservationTemplateMaterializer;
use CNWSBooking\Core\Services\ServiceDefinition;
use CNWSBooking\Core\Services\ServicePhaseTemplate;
use CNWSBooking\Core\Services\ServiceRequirementTemplate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Loads and validates a template, then delegates all atomic writes to Step 5. */
final class CreateReservationFromDefinitionService {
	/** @var ServiceDefinitionRepositoryInterface */ private $definitions;
	/** @var ResourceRepositoryInterface */ private $resources;
	/** @var ReservationTemplateMaterializer */ private $materializer;
	/** @var CreateReservationService */ private $reservations;
	/** @var ServiceDefinitionLockManagerInterface */ private $locks;

	public function __construct( ServiceDefinitionRepositoryInterface $definitions, ResourceRepositoryInterface $resources, ReservationTemplateMaterializer $materializer, CreateReservationService $reservations, ServiceDefinitionLockManagerInterface $locks ) {
		$this->definitions  = $definitions;
		$this->resources    = $resources;
		$this->materializer = $materializer;
		$this->reservations = $reservations;
		$this->locks        = $locks;
	}

	/** Create one canonical reservation from explicit concrete assignments. */
	public function create( int $definition_id, DateTimeImmutable $starts_at, array $assignments, array $context, int $lock_timeout_seconds = 5 ): CreateReservationResult {
		if ( $definition_id < 1 ) {
			return new CreateReservationResult( CreateReservationResult::DEFINITION_NOT_FOUND );
		}
		if ( ! $this->locks->acquire( $definition_id, $lock_timeout_seconds ) ) {
			return new CreateReservationResult( CreateReservationResult::LOCK_UNAVAILABLE );
		}
		try {
			$aggregate = $this->definitions->get_aggregate( $definition_id );
			if ( null === $aggregate ) {
				return new CreateReservationResult( CreateReservationResult::DEFINITION_NOT_FOUND );
			}
			$definition = ServiceDefinition::from_array( $aggregate );
			if ( ! $definition->is_active() ) {
				return new CreateReservationResult( CreateReservationResult::DEFINITION_INACTIVE );
			}
			if ( ! $definition->allows_start( $starts_at->setTimezone( wp_timezone() ) ) ) {
				return new CreateReservationResult( CreateReservationResult::START_NOT_ON_INTERVAL );
			}

			$bundles = array();
			foreach ( $aggregate['phases'] as $phase_record ) {
				$phase        = ServicePhaseTemplate::from_array( $phase_record );
				$requirements = array();
				foreach ( $phase_record['requirements'] ?? array() as $requirement_record ) {
					$requirement = ServiceRequirementTemplate::from_array( $requirement_record );
					$this->validate_assignment( $phase->sequence(), $requirement, $assignments );
					$requirements[] = $requirement;
				}
				$bundles[] = array(
					'phase'        => $phase,
					'requirements' => $requirements,
				);
			}

			$command = $this->materializer->materialize( $definition, $bundles, $starts_at, $assignments, $context, $this->duration_percents( $assignments ) );
			return $this->reservations->create( $command, $lock_timeout_seconds, $definition_id );
		} finally {
			$this->locks->release( $definition_id );
		}
	}

	/** Materialize and evaluate one definition without creating or locking canonical data. */
	public function preflight( int $definition_id, DateTimeImmutable $starts_at, array $assignments, array $context = array() ): ReservationPreflightResult {
		if ( $definition_id < 1 ) {
			return new ReservationPreflightResult( ReservationPreflightResult::DEFINITION_NOT_FOUND );
		}
		$aggregate = $this->definitions->get_aggregate( $definition_id );
		if ( null === $aggregate ) {
			return new ReservationPreflightResult( ReservationPreflightResult::DEFINITION_NOT_FOUND, array(), array( 'definition_id' => $definition_id ) );
		}
		$definition = ServiceDefinition::from_array( $aggregate );
		if ( ! $definition->is_active() ) {
			return new ReservationPreflightResult( ReservationPreflightResult::DEFINITION_INACTIVE, array(), array( 'definition_id' => $definition_id ) );
		}
		if ( ! $definition->allows_start( $starts_at->setTimezone( wp_timezone() ) ) ) {
			return new ReservationPreflightResult(
				ReservationPreflightResult::START_NOT_ON_INTERVAL,
				array(),
				array(
					'definition_id'         => $definition_id,
					'slot_interval_minutes' => $definition->slot_interval_minutes(),
				)
			);
		}

		$bundles    = array();
		$continuity = array();
		foreach ( $aggregate['phases'] as $phase_record ) {
			$phase        = ServicePhaseTemplate::from_array( $phase_record );
			$requirements = array();
			foreach ( $phase_record['requirements'] ?? array() as $requirement_record ) {
				$requirement = ServiceRequirementTemplate::from_array( $requirement_record );
				$failure     = $this->assignment_failure( $phase->sequence(), $requirement, $assignments );
				if ( null !== $failure ) {
					return $failure;
				}
				$resource_id = (int) $assignments[ $phase->sequence() ][ $requirement->key() ];
				$key         = $requirement->continuity_key();
				if ( null !== $key && isset( $continuity[ $key ] ) && $continuity[ $key ] !== $resource_id ) {
					return new ReservationPreflightResult(
						ReservationPreflightResult::CONTINUITY_MISMATCH,
						array(),
						array(
							'phase_sequence'  => $phase->sequence(),
							'requirement_key' => $requirement->key(),
							'continuity_key'  => $key,
							'resource_id'     => $resource_id,
						)
					);
				}
				if ( null !== $key ) {
					$continuity[ $key ] = $resource_id;
				}
				$requirements[] = $requirement;
			}
			$bundles[] = array(
				'phase'        => $phase,
				'requirements' => $requirements,
			);
		}

		$preflight_context = array_merge(
			$context,
			array(
				'producer'   => 'cnwsbooking_preflight',
				'command_id' => hash( 'sha256', $definition_id . '|' . $starts_at->format( DATE_ATOM ) . '|' . (string) wp_json_encode( $assignments ) ),
			)
		);
		$command           = $this->materializer->materialize( $definition, $bundles, $starts_at, $assignments, $preflight_context, $this->duration_percents( $assignments ) );
		return $this->reservations->preflight( $command, $definition_id );
	}

	/** @return array<int,int> Tempo per assigned resource, read once per resource. */
	private function duration_percents( array $assignments ): array {
		$percents = array();
		foreach ( $assignments as $phase_assignments ) {
			foreach ( is_array( $phase_assignments ) ? $phase_assignments : array() as $resource_id ) {
				$resource_id = (int) $resource_id;
				if ( $resource_id > 0 && ! isset( $percents[ $resource_id ] ) ) {
					$record                   = $this->resources->find( $resource_id );
					$percents[ $resource_id ] = null === $record ? 100 : (int) ( $record['duration_percent'] ?? 100 );
				}
			}
		}

		return $percents;
	}

	/** Verify type, activity, exact identity, and units before Step 5 acquires locks. */
	private function validate_assignment( int $sequence, ServiceRequirementTemplate $requirement, array $assignments ): void {
		if ( null !== $this->assignment_failure( $sequence, $requirement, $assignments ) ) {
			throw new InvalidArgumentException( 'The assigned resource does not satisfy the template requirement.' );
		}
	}

	/** Return a structured expected assignment failure, or null when valid. */
	private function assignment_failure( int $sequence, ServiceRequirementTemplate $requirement, array $assignments ): ?ReservationPreflightResult {
		$base        = array(
			'phase_sequence'  => $sequence,
			'requirement_key' => $requirement->key(),
		);
		$resource_id = isset( $assignments[ $sequence ][ $requirement->key() ] ) ? (int) $assignments[ $sequence ][ $requirement->key() ] : 0;
		if ( $resource_id < 1 ) {
			return new ReservationPreflightResult( ReservationPreflightResult::ASSIGNMENT_MISSING, array(), $base );
		}
		$record = $this->resources->find( $resource_id );
		if ( null === $record ) {
			return new ReservationPreflightResult( ReservationPreflightResult::RESOURCE_NOT_FOUND, array(), array_merge( $base, array( 'resource_id' => $resource_id ) ) );
		}
		$resource = Resource::from_array( $record );
		if ( ! $resource->is_active() ) {
			return new ReservationPreflightResult( ReservationPreflightResult::RESOURCE_INACTIVE, array(), array_merge( $base, array( 'resource_id' => $resource_id ) ) );
		}
		$reason = '';
		if ( null !== $requirement->resource_type() && $resource->type() !== $requirement->resource_type() ) {
			$reason = 'resource_type_mismatch';
		} elseif ( null !== $requirement->exact_resource_id() && $resource->id() !== $requirement->exact_resource_id() ) {
			$reason = 'exact_resource_mismatch';
		} elseif ( $requirement->capacity_units() > $resource->capacity() ) {
			$reason = 'capacity_units_exceeded';
		}
		return '' === $reason ? null : new ReservationPreflightResult(
			ReservationPreflightResult::INVALID_ASSIGNMENT,
			array(),
			array_merge(
				$base,
				array(
					'resource_id' => $resource_id,
					'reason'      => $reason,
				)
			)
		);
	}
}
