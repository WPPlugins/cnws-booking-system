<?php
/** Read-only reservation detail projection. @package CNWSBooking */

namespace CNWSBooking\Application\Calendar;

use CNWSBooking\Contracts\CalendarDetailProviderInterface;
use CNWSBooking\Contracts\CalendarReservationContextProviderInterface;
use CNWSBooking\Contracts\PhaseRepositoryInterface;
use CNWSBooking\Contracts\ReservationContactRepositoryInterface;
use CNWSBooking\Contracts\ReservationLinkRepositoryInterface;
use CNWSBooking\Contracts\ReservationRepositoryInterface;
use CNWSBooking\Contracts\ResourceRepositoryInterface;
use CNWSBooking\Core\Calendar\CalendarDetail;
use CNWSBooking\Core\Resources\Resource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Assembles one drawer-ready data contract from immutable reservation facts. */
final class CalendarDetailService implements CalendarDetailProviderInterface {
	/** @var ReservationRepositoryInterface */ private $reservations;
	/** @var PhaseRepositoryInterface */ private $phases;
	/** @var ResourceRepositoryInterface */ private $resources;
	/** @var CalendarReservationContextProviderInterface|null */ private $contexts;
	/** @var ReservationContactRepositoryInterface|null */ private $contacts;
	/** @var ReservationLinkRepositoryInterface|null */ private $links;

	public function __construct( ReservationRepositoryInterface $reservations, PhaseRepositoryInterface $phases, ResourceRepositoryInterface $resources, ?CalendarReservationContextProviderInterface $contexts = null, ?ReservationContactRepositoryInterface $contacts = null, ?ReservationLinkRepositoryInterface $links = null ) {
		$this->contacts     = $contacts;
		$this->links        = $links;
		$this->reservations = $reservations;
		$this->phases       = $phases;
		$this->resources    = $resources;
		$this->contexts     = $contexts;
	}

	public function get_reservation_detail( int $reservation_id ): ?CalendarDetail {
		$reservation = $this->reservations->find( $reservation_id );
		if ( null === $reservation ) {
			return null;
		}
		$phases           = $this->phases->get_reservation_phases_batch( array( $reservation_id ) )[ $reservation_id ] ?? array();
		$phase_ids        = array_map(
			static function ( array $phase ): int {
				return (int) $phase['id'];
			},
			$phases
		);
		$requirements     = $this->phases->get_phase_requirements_batch( $phase_ids );
		$resource_records = array();
		foreach ( $this->resources->find_all() as $record ) {
			$resource_records[ (int) $record['id'] ] = Resource::from_array( $record );
		}
		$resource_summaries = array();
		$phase_summaries    = array();
		foreach ( $phases as $phase ) {
			$phase_resources = array();
			foreach ( $requirements[ (int) $phase['id'] ] ?? array() as $requirement ) {
				$resource_id = (int) $requirement['resource_id'];
				if ( ! isset( $resource_records[ $resource_id ] ) ) {
					continue;
				}
				$resource                           = $resource_records[ $resource_id ];
				$summary                            = array(
					'resource_id'    => $resource_id,
					'group'          => $resource->type(),
					'label'          => $resource->name(),
					'capacity_units' => (int) $requirement['capacity_units'],
				);
				$phase_resources[]                  = $summary;
				$resource_summaries[ $resource_id ] = array(
					'resource_id' => $resource_id,
					'group'       => $resource->type(),
					'label'       => $resource->name(),
				);
			}
			$phase_summaries[] = array(
				'phase_id'          => (int) $phase['id'],
				'sequence'          => (int) $phase['sequence'],
				'title'             => (string) $phase['title'],
				'phase_kind'        => (string) $phase['phase_kind'],
				'starts_at'         => $phase['starts_at'],
				'ends_at'           => $phase['ends_at'],
				'customer_occupied' => (bool) $phase['customer_occupied'],
				'resources'         => $phase_resources,
			);
		}
		$contexts = null === $this->contexts ? array() : $this->contexts->get_for_reservations( array( $reservation_id ) );
		$context  = is_array( $contexts[ $reservation_id ] ?? null ) ? $contexts[ $reservation_id ] : array();
		$service  = isset( $context['service_definition_id'] ) ? array(
			'definition_id' => (int) $context['service_definition_id'],
			'name'          => $context['service_name'] ?? null,
		) : null;
		$title    = isset( $context['service_name'] ) && '' !== trim( (string) $context['service_name'] )
			? (string) $context['service_name']
			: (string) ( $phases[0]['title'] ?? 'reservation-' . $reservation_id );

		return new CalendarDetail(
			$reservation_id,
			$title,
			(string) $reservation['status'],
			$reservation['starts_at'],
			$reservation['ends_at'],
			(int) $reservation['party_size'],
			$reservation['customer_type'],
			$reservation['customer_key'],
			$service,
			$phase_summaries,
			array_values( $resource_summaries ),
			$reservation['source_service_definition_id'] ?? null,
			null === $this->contacts ? null : $this->contacts->find( $reservation_id ),
			null === $this->links ? array() : $this->links->for_reservation( $reservation_id )
		);
	}
}
