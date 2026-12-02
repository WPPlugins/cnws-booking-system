<?php
/** Bounded read-only Calendar projection service. @package CNWSBooking */

namespace CNWSBooking\Application\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use CNWSBooking\Contracts\AvailabilityRepositoryInterface;
use CNWSBooking\Contracts\CalendarProjectionProviderInterface;
use CNWSBooking\Contracts\CalendarReservationContextProviderInterface;
use CNWSBooking\Contracts\PhaseRepositoryInterface;
use CNWSBooking\Contracts\ReservationContactRepositoryInterface;
use CNWSBooking\Contracts\ReservationLinkRepositoryInterface;
use CNWSBooking\Contracts\ReservationRepositoryInterface;
use CNWSBooking\Contracts\ResourceAllocationRepositoryInterface;
use CNWSBooking\Contracts\ResourceRepositoryInterface;
use CNWSBooking\Core\Availability\AvailabilityException;
use CNWSBooking\Core\Availability\AvailabilityResolver;
use CNWSBooking\Core\Availability\GeneralOpeningHours;
use CNWSBooking\Core\Availability\ResourceScheduleFactory;
use CNWSBooking\Core\Calendar\CalendarAvailabilityDay;
use CNWSBooking\Core\Calendar\CalendarEvent;
use CNWSBooking\Core\Calendar\CalendarProjection;
use CNWSBooking\Core\Calendar\CalendarQuery;
use CNWSBooking\Core\Calendar\CalendarResource;
use CNWSBooking\Core\Calendar\CalendarResourceGroup;
use CNWSBooking\Core\Occupancy\ResourceAllocation;
use CNWSBooking\Core\Reservations\ReservationPhase;
use CNWSBooking\Core\Resources\Resource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Batch-loads canonical facts and assembles neutral resource timeline data in memory. */
final class CalendarProjectionService implements CalendarProjectionProviderInterface {
	/** @var ResourceRepositoryInterface */ private $resources;
	/** @var ResourceAllocationRepositoryInterface */ private $allocations;
	/** @var ReservationRepositoryInterface */ private $reservations;
	/** @var PhaseRepositoryInterface */ private $phases;
	/** @var AvailabilityRepositoryInterface */ private $availability;
	/** @var DateTimeZone */ private $timezone;
	/** @var CalendarReservationContextProviderInterface|null */ private $contexts;
	/** @var string */ private $availability_scope;
	/** @var ReservationContactRepositoryInterface|null */ private $contacts;
	/** @var ReservationLinkRepositoryInterface|null */ private $links;
	/** @var callable|null */ private $attendee_names;

	public function __construct( ResourceRepositoryInterface $resources, ResourceAllocationRepositoryInterface $allocations, ReservationRepositoryInterface $reservations, PhaseRepositoryInterface $phases, AvailabilityRepositoryInterface $availability, DateTimeZone $timezone, ?CalendarReservationContextProviderInterface $contexts = null, string $availability_scope = 'default', ?ReservationContactRepositoryInterface $contacts = null, ?ReservationLinkRepositoryInterface $links = null, ?callable $attendee_names = null ) {
		$this->attendee_names     = $attendee_names;
		$this->contacts           = $contacts;
		$this->links              = $links;
		$this->resources          = $resources;
		$this->allocations        = $allocations;
		$this->reservations       = $reservations;
		$this->phases             = $phases;
		$this->availability       = $availability;
		$this->timezone           = $timezone;
		$this->contexts           = $contexts;
		$this->availability_scope = $availability_scope;
	}

	public function project( CalendarQuery $query ): CalendarProjection {
		$resource_models = $this->selected_resources( $query );
		$resource_ids    = array_keys( $resource_models );

		$reservation_rows    = $this->reservations->find_in_range( $query->starts_at(), $query->ends_at(), $query->reservation_statuses() );
		$reservations_by_key = array();
		$reservations_by_id  = array();
		foreach ( $reservation_rows as $reservation ) {
			$reservations_by_key[ (string) $reservation['idempotency_key'] ] = $reservation;
			$reservations_by_id[ (int) $reservation['id'] ]                  = $reservation;
		}
		$reservation_ids = array_keys( $reservations_by_id );
		$phase_rows      = $this->phases->get_reservation_phases_batch( $reservation_ids );
		$contexts        = null === $this->contexts ? array() : $this->contexts->get_for_reservations( $reservation_ids );
		$people          = $query->include_contact() && null !== $this->contacts ? $this->contacts->find_many( $reservation_ids ) : array();
		$links           = $query->include_contact() && null !== $this->links ? $this->links->for_reservations( $reservation_ids ) : array();
		// Someone booked for another person (a parent for a child): the card shows who comes, the contact stays the booker.
		if ( $query->include_contact() && null !== $this->attendee_names ) {
			foreach ( (array) call_user_func( $this->attendee_names, $reservation_ids ) as $reservation_id => $name ) {
				$people[ (int) $reservation_id ]['attendee_name'] = (string) $name;
			}
		}
		$events = $this->events( $query, $resource_ids, $reservations_by_key, $phase_rows, $contexts, $people, $links );
		// An archived resource stays on the Calendar only while it has bookings in the period, so history stays readable.
		$booked = array();
		foreach ( $events as $event ) {
			$booked[ $event->to_array()['resource_id'] ] = true;
		}
		$resource_models = array_filter(
			$resource_models,
			static function ( Resource $resource ) use ( $booked ): bool {
				return $resource->is_active() || isset( $booked[ $resource->id() ] );
			}
		);
		$resource_rows   = array();
		$grouped         = array();
		foreach ( $resource_models as $resource ) {
			$row                        = new CalendarResource( $resource, $resource->id() );
			$resource_rows[]            = $row;
			$grouped[ $row->group() ][] = $row->id();
		}
		ksort( $grouped, SORT_STRING );
		$groups = array();
		foreach ( $grouped as $group => $ids ) {
			$groups[] = new CalendarResourceGroup( $group, $ids );
		}
		$backgrounds = $this->availability( $query, $resource_models );

		return new CalendarProjection( $query, $groups, $resource_rows, $events, $backgrounds );
	}

	/** Return selected resources keyed by canonical ID. */
	private function selected_resources( CalendarQuery $query ): array {
		$selected = array();
		foreach ( $this->resources->find_all() as $record ) {
			$resource = Resource::from_array( $record );
			if ( $query->resource_ids() && ! in_array( $resource->id(), $query->resource_ids(), true ) ) {
				continue;
			}
			if ( $query->resource_types() && ! in_array( $resource->type(), $query->resource_types(), true ) ) {
				continue;
			}
			$selected[ $resource->id() ] = $resource;
		}

		return $selected;
	}

	/** Project exact active allocation intervals and map reservation snapshots when traceable. */
	private function events( CalendarQuery $query, array $resource_ids, array $reservations_by_key, array $phase_rows, array $contexts, array $contacts = array(), array $links = array() ): array {
		$events = array();
		if ( empty( $resource_ids ) ) {
			return $events;
		}
		$allocations = $this->allocations->find_active_in_range( $query->starts_at(), $query->ends_at(), $resource_ids );
		foreach ( $allocations as $record ) {
			$allocation = ResourceAllocation::from_array( $record );
			$source     = $allocation->source();
			if ( 'reservation_phase' !== $source->type() ) {
				if ( $query->service_definition_ids() ) {
					continue;
				}
				$events[] = new CalendarEvent(
					'allocation',
					$allocation->id(),
					$allocation->resource_id(),
					$allocation->starts_at(),
					$allocation->ends_at(),
					$source->type(),
					$allocation->status(),
					$allocation->capacity_units(),
					null,
					null,
					null,
					null,
					array( 'source_type' => $source->type() )
				);
				continue;
			}

			$identity    = $this->reservation_source( $source->key(), $allocation->resource_id() );
			$reservation = null === $identity ? null : ( $reservations_by_key[ $identity['idempotency_key'] ] ?? null );
			if ( null === $reservation ) {
				continue;
			}
			$reservation_id        = (int) $reservation['id'];
			$context               = is_array( $contexts[ $reservation_id ] ?? null ) ? $contexts[ $reservation_id ] : array();
			$service_definition_id = isset( $context['service_definition_id'] ) ? (int) $context['service_definition_id'] : ( isset( $reservation['source_service_definition_id'] ) ? (int) $reservation['source_service_definition_id'] : null );
			if ( $query->service_definition_ids() && ( null === $service_definition_id || ! in_array( $service_definition_id, $query->service_definition_ids(), true ) ) ) {
				continue;
			}
			$phase = $this->phase_by_sequence( $phase_rows[ $reservation_id ] ?? array(), $identity['sequence'] );
			if ( null === $phase ) {
				continue;
			}
			$fields   = $phase->to_array();
			$events[] = new CalendarEvent(
				'reservation',
				$reservation_id,
				$allocation->resource_id(),
				$allocation->starts_at(),
				$allocation->ends_at(),
				$fields['title'],
				(string) $reservation['status'],
				$allocation->capacity_units(),
				$reservation_id,
				$phase->id(),
				$phase->sequence(),
				$service_definition_id,
				array(
					'service_name'          => $context['service_name'] ?? null,
					'phase_kind'            => (string) $fields['phase_kind'],
					'contact_name'          => $this->contact_field( $contacts, $reservation_id, 'name' ),
					'attendee_name'         => $this->contact_field( $contacts, $reservation_id, 'attendee_name' ),
					'contact_phone'         => $this->contact_field( $contacts, $reservation_id, 'phone' ),
					'contact_email'         => $this->contact_field( $contacts, $reservation_id, 'email' ),
					'links'                 => array_map(
						static function ( array $link ): array {
							return array(
								'type'  => $link['type'],
								'key'   => $link['key'],
								'owner' => $link['owner'],
							); },
						$links[ $reservation_id ] ?? array()
					),
					'buffer_before_minutes' => $allocation->buffer_before_minutes(),
					'buffer_after_minutes'  => $allocation->buffer_after_minutes(),
				)
			);
		}

		return $events;
	}

	/** Resolve availability with the unchanged Step 2 algorithm over batch-loaded facts. */
	private function availability( CalendarQuery $query, array $resources ): array {
		if ( empty( $resources ) ) {
			return array();
		}
		$resource_ids = array_keys( $resources );
		$opening      = GeneralOpeningHours::from_array( $this->availability->get_general_opening_hours( $this->availability_scope ) );
		$schedules    = $this->availability->get_resource_availability_batch( $resource_ids );
		$exceptions   = $this->availability->get_resource_exceptions_batch( $resource_ids, $query->starts_at(), $query->ends_at() );
		$resolver     = new AvailabilityResolver( $this->timezone );
		$days         = array();
		foreach ( $resources as $resource_id => $resource ) {
			$schedule            = ResourceScheduleFactory::from_array( $schedules[ $resource_id ], $this->timezone );
			$resource_exceptions = array_map(
				function ( array $record ): AvailabilityException {
					return AvailabilityException::from_array( $record, $this->timezone ); },
				$exceptions[ $resource_id ] ?? array()
			);
			$cursor              = $query->starts_at()->setTimezone( $this->timezone )->setTime( 0, 0 );
			$local_end           = $query->ends_at()->setTimezone( $this->timezone );
			while ( $cursor < $local_end ) {
				$result    = $resolver->resolve( $resource, $cursor, $opening, $schedule, $resource_exceptions );
				$intervals = array();
				foreach ( $result->intervals()->intervals() as $interval ) {
					$starts_at = $this->at_minutes( $cursor, $interval->start_minutes() )->setTimezone( new DateTimeZone( 'UTC' ) );
					$ends_at   = $this->at_minutes( $cursor, $interval->end_minutes() )->setTimezone( new DateTimeZone( 'UTC' ) );
					$starts_at = $starts_at > $query->starts_at() ? $starts_at : $query->starts_at();
					$ends_at   = $ends_at < $query->ends_at() ? $ends_at : $query->ends_at();
					if ( $ends_at > $starts_at ) {
						$intervals[] = array(
							'starts_at' => $starts_at,
							'ends_at'   => $ends_at,
						);
					}
				}
				$blocks = array();
				foreach ( $resource_exceptions as $exception ) {
					if ( ! $exception->applies_to( $resource_id, $cursor ) ) {
						continue;
					}
					$note = (string) ( $exception->to_array()['note'] ?? '' );
					foreach ( $exception->blocked_intervals()->intervals() as $interval ) {
						$starts_at = $this->at_minutes( $cursor, $interval->start_minutes() )->setTimezone( new DateTimeZone( 'UTC' ) );
						$ends_at   = $this->at_minutes( $cursor, $interval->end_minutes() )->setTimezone( new DateTimeZone( 'UTC' ) );
						$starts_at = $starts_at > $query->starts_at() ? $starts_at : $query->starts_at();
						$ends_at   = $ends_at < $query->ends_at() ? $ends_at : $query->ends_at();
						if ( $ends_at > $starts_at ) {
							$blocks[] = array(
								'starts_at' => $starts_at,
								'ends_at'   => $ends_at,
								'note'      => $note,
							);
						}
					}
				}
				$days[] = new CalendarAvailabilityDay( $resource_id, $cursor->format( 'Y-m-d' ), $result->reason(), $intervals, $blocks );
				$cursor = $cursor->modify( '+1 day' );
			}
		}

		return $days;
	}

	private function contact_field( array $contacts, int $reservation_id, string $field ): ?string {
		$value = (string) ( $contacts[ $reservation_id ][ $field ] ?? '' );
		return '' === $value ? null : $value;
	}

	private function reservation_source( string $source_key, int $resource_id ): ?array {
		$parts = explode( ':', $source_key );
		if ( 3 !== count( $parts ) || 64 !== strlen( $parts[0] ) || (int) $parts[1] < 1 || (int) $parts[2] !== $resource_id ) {
			return null;
		}

		return array(
			'idempotency_key' => $parts[0],
			'sequence'        => (int) $parts[1],
		);
	}

	private function phase_by_sequence( array $records, int $sequence ): ?ReservationPhase {
		foreach ( $records as $record ) {
			$phase = ReservationPhase::from_array( $record );
			if ( $phase->sequence() === $sequence ) {
				return $phase;
			}
		}

		return null;
	}

	private function at_minutes( DateTimeImmutable $date, int $minutes ): DateTimeImmutable {
		if ( 1440 === $minutes ) {
			return $date->modify( '+1 day' )->setTime( 0, 0 );
		}
		return $date->setTime( intdiv( $minutes, 60 ), $minutes % 60 );
	}
}
