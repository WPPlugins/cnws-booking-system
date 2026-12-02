<?php
/**
 * Anchored fortnightly recurring schedule.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Availability;

use DateTimeImmutable;
use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Alternates two weekly schedules against an explicit Monday anchor. */
final class FortnightlySchedule implements ResourceScheduleInterface {
	/** @var DateTimeImmutable */
	private $anchor;

	/** @var WeeklySchedule */
	private $week_one;

	/** @var WeeklySchedule */
	private $week_two;

	/** Construct a deterministic two-week cycle. */
	public function __construct( DateTimeImmutable $anchor, WeeklySchedule $week_one, WeeklySchedule $week_two ) {
		if ( 1 !== (int) $anchor->format( 'N' ) ) {
			throw new InvalidArgumentException( 'A fortnightly schedule anchor must be a Monday.' );
		}

		$this->anchor   = $anchor->setTime( 12, 0 );
		$this->week_one = $week_one;
		$this->week_two = $week_two;
	}

	/** Return normalized intervals for a concrete date. */
	public function intervals_for( DateTimeImmutable $date ): IntervalSet {
		$schedule = 1 === $this->cycle_week_for( $date ) ? $this->week_one : $this->week_two;
		return $schedule->intervals_for( $date->setTimezone( $this->anchor->getTimezone() ) );
	}

	/** Resolve one concrete date to cycle week 1 or 2. */
	public function cycle_week_for( DateTimeImmutable $date ): int {
		$timezone = $this->anchor->getTimezone();
		$local    = $date->setTimezone( $timezone );
		$target   = new DateTimeImmutable( $local->format( 'Y-m-d' ) . ' 12:00:00', $timezone );
		$days     = (int) $this->anchor->diff( $target )->format( '%r%a' );
		$weeks    = (int) floor( $days / 7 );
		$parity   = ( ( $weeks % 2 ) + 2 ) % 2;

		return 0 === $parity ? 1 : 2;
	}

	/** Return the recurrence identifier. */
	public function recurrence(): string {
		return 'fortnightly';
	}

	/** Return the Monday that starts cycle week 1. */
	public function anchor_date(): string {
		return $this->anchor->format( 'Y-m-d' );
	}
}
