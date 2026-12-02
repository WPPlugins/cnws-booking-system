<?php
/** Per-resource Calendar availability projection. @package CNWSBooking */

namespace CNWSBooking\Core\Calendar;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Carries effective concrete intervals and the Step 2 reason for one local date. */
final class CalendarAvailabilityDay {
	/** @var array */ private $fields;

	/** @param array $blocks Blocked intervals (starts_at, ends_at, note) from availability exceptions. */
	public function __construct( int $resource_id, string $date, string $status, array $intervals, array $blocks = array() ) {
		if ( $resource_id < 1 || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || '' === trim( $status ) ) {
			throw new InvalidArgumentException( 'Calendar availability identity is invalid.' );
		}
		$this->fields = array(
			'resource_id' => $resource_id,
			'date'        => $date,
			'status'      => $status,
			'intervals'   => array_values( $intervals ),
			'blocks'      => array_values( $blocks ),
		);
	}

	public function to_array(): array {
		return $this->fields;
	}
}
