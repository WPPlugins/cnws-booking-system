<?php
/** Complete Calendar read model. @package CNWSBooking */

namespace CNWSBooking\Core\Calendar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Immutable container for one bounded projection response. */
final class CalendarProjection {
	/** @var CalendarQuery */ private $query;
	/** @var CalendarResourceGroup[] */ private $groups;
	/** @var CalendarResource[] */ private $resources;
	/** @var CalendarEvent[] */ private $events;
	/** @var CalendarAvailabilityDay[] */ private $availability;

	public function __construct( CalendarQuery $query, array $groups, array $resources, array $events, array $availability ) {
		$this->query        = $query;
		$this->groups       = $groups;
		$this->resources    = $resources;
		$this->events       = $events;
		$this->availability = $availability;
	}

	public function resources(): array {
		return $this->resources;
	}

	public function events(): array {
		return $this->events;
	}

	public function to_array(): array {
		return array(
			'range'        => array(
				'starts_at' => $this->query->starts_at(),
				'ends_at'   => $this->query->ends_at(),
			),
			'groups'       => array_map(
				static function ( CalendarResourceGroup $item ): array {
					return $item->to_array(); },
				$this->groups
			),
			'resources'    => array_map(
				static function ( CalendarResource $item ): array {
					return $item->to_array(); },
				$this->resources
			),
			'events'       => array_map(
				static function ( CalendarEvent $item ): array {
					return $item->to_array(); },
				$this->events
			),
			'availability' => array_map(
				static function ( CalendarAvailabilityDay $item ): array {
					return $item->to_array(); },
				$this->availability
			),
		);
	}
}
