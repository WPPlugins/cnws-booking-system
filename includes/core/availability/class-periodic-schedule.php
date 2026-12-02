<?php
/**
 * Resource schedule with dated periods.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Availability;

use DateTimeImmutable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Uses the period that covers a date and otherwise the base schedule. */
final class PeriodicSchedule implements ResourceScheduleInterface {
	/** @var ResourceScheduleInterface */ private $base;
	/** @var SchedulePeriod[] */ private $periods;

	/** @param SchedulePeriod[] $periods Validated, non-overlapping periods. */
	public function __construct( ResourceScheduleInterface $base, array $periods ) {
		$this->base    = $base;
		$this->periods = array_values( $periods );
	}

	public function intervals_for( DateTimeImmutable $date ): IntervalSet {
		foreach ( $this->periods as $period ) {
			if ( $period->covers( $date ) ) {
				return $period->schedule()->intervals_for( $date );
			}
		}

		return $this->base->intervals_for( $date );
	}

	public function recurrence(): string {
		return $this->base->recurrence();
	}

	public function base(): ResourceScheduleInterface {
		return $this->base;
	}

	/** @return SchedulePeriod[] */
	public function periods(): array {
		return $this->periods;
	}
}
