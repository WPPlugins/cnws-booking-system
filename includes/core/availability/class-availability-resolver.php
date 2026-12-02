<?php
/**
 * Pure soft availability resolver.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Availability;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use CNWSBooking\Core\Resources\Resource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Applies opening hours, resource schedule, then concrete exceptions. */
final class AvailabilityResolver {
	/** @var DateTimeZone */
	private $timezone;

	/** Construct a resolver for one explicit application timezone. */
	public function __construct( DateTimeZone $timezone ) {
		$this->timezone = $timezone;
	}

	/** Resolve effective soft availability for one concrete local date. */
	public function resolve( Resource $resource, DateTimeImmutable $date, GeneralOpeningHours $opening_hours, ResourceScheduleInterface $schedule, array $exceptions = array() ): AvailabilityResult {
		$date = $date->setTimezone( $this->timezone );
		if ( ! $resource->is_active() ) {
			return AvailabilityResult::unavailable( AvailabilityResult::RESOURCE_INACTIVE );
		}

		$general = $opening_hours->intervals_for( $date );
		if ( $general->is_empty() ) {
			return AvailabilityResult::unavailable( AvailabilityResult::OUTSIDE_OPENING_HOURS );
		}

		$resource_intervals = $schedule->intervals_for( $date );
		if ( $resource_intervals->is_empty() ) {
			return AvailabilityResult::unavailable( AvailabilityResult::OUTSIDE_RESOURCE_SCHEDULE );
		}

		$effective = $general->intersect( $resource_intervals );
		if ( $effective->is_empty() ) {
			return AvailabilityResult::unavailable( AvailabilityResult::OUTSIDE_RESOURCE_SCHEDULE );
		}

		$blocked = array();
		foreach ( $exceptions as $exception ) {
			if ( ! $exception instanceof AvailabilityException ) {
				throw new InvalidArgumentException( 'The resolver accepts only AvailabilityException values.' );
			}
			if ( $exception->applies_to( $resource->id(), $date ) ) {
				$blocked = array_merge( $blocked, $exception->blocked_intervals()->intervals() );
			}
		}

		$remaining = $effective->subtract( new IntervalSet( $blocked ) );
		if ( $remaining->is_empty() && ! empty( $blocked ) ) {
			return AvailabilityResult::unavailable( AvailabilityResult::BLOCKED_BY_EXCEPTION );
		}

		return AvailabilityResult::available( $remaining );
	}

	/** Resolve every local date in one inclusive date range. */
	public function resolve_range( Resource $resource, DateTimeImmutable $start, DateTimeImmutable $end, GeneralOpeningHours $opening_hours, ResourceScheduleInterface $schedule, array $exceptions = array() ): array {
		$cursor = $start->setTimezone( $this->timezone )->setTime( 12, 0 );
		$last   = $end->setTimezone( $this->timezone )->setTime( 12, 0 );
		if ( $last < $cursor ) {
			throw new InvalidArgumentException( 'Availability range end must not precede its start.' );
		}

		$results = array();
		while ( $cursor <= $last ) {
			$results[ $cursor->format( 'Y-m-d' ) ] = $this->resolve( $resource, $cursor, $opening_hours, $schedule, $exceptions );
			$cursor                                = $cursor->add( new DateInterval( 'P1D' ) );
		}

		return $results;
	}
}
