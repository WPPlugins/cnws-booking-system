<?php
/**
 * Weekly recurring schedule.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Availability;

use DateTimeImmutable;
use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Maps ISO weekdays 1 through 7 to zero or more intervals. */
final class WeeklySchedule implements ResourceScheduleInterface {
	/** @var array<int,IntervalSet> */
	private $days = array();

	/** @param array<int,array<int,TimeInterval>|IntervalSet> $days Weekday intervals. */
	public function __construct( array $days = array() ) {
		foreach ( $days as $weekday => $intervals ) {
			$weekday = (int) $weekday;
			if ( $weekday < 1 || $weekday > 7 ) {
				throw new InvalidArgumentException( 'Weekly schedules use ISO weekdays 1 through 7.' );
			}
			$this->days[ $weekday ] = $intervals instanceof IntervalSet ? $intervals : new IntervalSet( $intervals );
		}
	}

	/** Build a weekly schedule from repository interval records. */
	public static function from_array( array $days ): self {
		$sets = array();
		foreach ( $days as $weekday => $records ) {
			if ( ! is_array( $records ) ) {
				throw new InvalidArgumentException( 'Each weekday schedule must be an interval array.' );
			}
			$sets[ (int) $weekday ] = IntervalSet::from_array( $records );
		}

		return new self( $sets );
	}

	/** Return normalized intervals for a concrete date. */
	public function intervals_for( DateTimeImmutable $date ): IntervalSet {
		$weekday = (int) $date->format( 'N' );
		return $this->days[ $weekday ] ?? new IntervalSet();
	}

	/** Return the recurrence identifier. */
	public function recurrence(): string {
		return 'weekly';
	}
}
