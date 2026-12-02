<?php
/**
 * General opening-hours model.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Availability;

use DateTimeImmutable;
use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Distinguishes explicit configured hours from the closed unconfigured state. */
final class GeneralOpeningHours {
	/** @var bool */
	private $configured;

	/** @var WeeklySchedule */
	private $schedule;

	/** @var SchedulePeriod[] */
	private $periods;

	/** Construct opening hours with explicit configured state. */
	public function __construct( bool $configured, ?WeeklySchedule $schedule = null, array $periods = array() ) {
		if ( $configured && null === $schedule ) {
			throw new InvalidArgumentException( 'Configured opening hours require a weekly schedule.' );
		}

		$this->configured = $configured;
		$this->schedule   = $schedule ?? new WeeklySchedule();
		$this->periods    = array_values( $periods );
	}

	/** Build the explicit closed state used when no hours are configured. */
	public static function unconfigured(): self {
		return new self( false );
	}

	/** Build opening hours from a storage-neutral record. */
	public static function from_array( array $record ): self {
		$configured = (bool) ( $record['configured'] ?? false );
		if ( ! $configured ) {
			return self::unconfigured();
		}
		if ( ! isset( $record['days'] ) || ! is_array( $record['days'] ) ) {
			throw new InvalidArgumentException( 'Configured opening hours require weekday intervals.' );
		}

		$periods = array();
		if ( ! empty( $record['periods'] ) ) {
			if ( ! is_array( $record['periods'] ) ) {
				throw new InvalidArgumentException( 'Opening-hour periods must be an array.' );
			}
			$periods = SchedulePeriod::list_from_array(
				$record['periods'],
				static function ( array $period ): ResourceScheduleInterface {
					if ( ! isset( $period['days'] ) || ! is_array( $period['days'] ) ) {
						throw new InvalidArgumentException( 'Opening-hour periods require weekday intervals.' );
					}
					return WeeklySchedule::from_array( $period['days'] );
				}
			);
		}

		return new self( true, WeeklySchedule::from_array( $record['days'] ), $periods );
	}

	/** Whether a stored opening-hours configuration exists. */
	public function is_configured(): bool {
		return $this->configured;
	}

	/** Resolve opening intervals for one concrete date; a covering period replaces the base week. */
	public function intervals_for( DateTimeImmutable $date ): IntervalSet {
		if ( ! $this->configured ) {
			return new IntervalSet();
		}
		foreach ( $this->periods as $period ) {
			if ( $period->covers( $date ) ) {
				return $period->schedule()->intervals_for( $date );
			}
		}

		return $this->schedule->intervals_for( $date );
	}

	/** The base week without periods. */
	public function base(): WeeklySchedule {
		return $this->schedule;
	}

	/** @return SchedulePeriod[] */
	public function periods(): array {
		return $this->periods;
	}
}
