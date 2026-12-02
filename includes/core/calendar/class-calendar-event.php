<?php
/** Neutral Calendar occupancy event. @package CNWSBooking */

namespace CNWSBooking\Core\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Represents one concrete resource-allocation interval, never a synthetic journey. */
final class CalendarEvent {
	/** @var array */ private $fields;

	public function __construct( string $entity_type, int $entity_id, int $resource_id, DateTimeImmutable $starts_at, DateTimeImmutable $ends_at, string $title, string $status, int $capacity_units = 1, ?int $reservation_id = null, ?int $phase_id = null, ?int $phase_sequence = null, ?int $service_definition_id = null, array $context = array() ) {
		$entity_type = trim( $entity_type );
		$title       = trim( $title );
		$status      = trim( $status );
		$utc         = new DateTimeZone( 'UTC' );
		$starts_at   = $starts_at->setTimezone( $utc );
		$ends_at     = $ends_at->setTimezone( $utc );
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $entity_type ) || $entity_id < 1 || $resource_id < 1 || $ends_at <= $starts_at ) {
			throw new InvalidArgumentException( 'Calendar event identity, resource, or interval is invalid.' );
		}
		if ( '' === $title || strlen( $title ) > 191 || '' === $status || $capacity_units < 1 ) {
			throw new InvalidArgumentException( 'Calendar event title, status, or capacity is invalid.' );
		}
		$this->fields = array(
			'entity_type'           => $entity_type,
			'entity_id'             => $entity_id,
			'reservation_id'        => $reservation_id,
			'resource_id'           => $resource_id,
			'starts_at'             => $starts_at,
			'ends_at'               => $ends_at,
			'title'                 => $title,
			'status'                => $status,
			'capacity_units'        => $capacity_units,
			'phase_id'              => $phase_id,
			'phase_sequence'        => $phase_sequence,
			'service_definition_id' => $service_definition_id,
			'read_only'             => true,
			'draggable'             => false,
			'context'               => $context,
		);
	}

	public function to_array(): array {
		return $this->fields;
	}
}
