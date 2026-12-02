<?php
/**
 * Repository-driven resource availability service.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Availability;

use DateTimeImmutable;
use DateTimeZone;
use CNWSBooking\Contracts\AvailabilityRepositoryInterface;
use CNWSBooking\Contracts\ResourceRepositoryInterface;
use CNWSBooking\Core\Resources\Resource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Loads storage-neutral facts, maps them to models, and delegates pure resolution. */
final class ResourceAvailabilityService {
	/** @var ResourceRepositoryInterface */
	private $resources;

	/** @var AvailabilityRepositoryInterface */
	private $availability;

	/** @var AvailabilityResolver */
	private $resolver;

	/** @var DateTimeZone */
	private $timezone;

	/** Construct the repository-driven soft-availability boundary. */
	public function __construct( ResourceRepositoryInterface $resources, AvailabilityRepositoryInterface $availability, DateTimeZone $timezone ) {
		$this->resources    = $resources;
		$this->availability = $availability;
		$this->timezone     = $timezone;
		$this->resolver     = new AvailabilityResolver( $timezone );
	}

	/** Resolve one resource and concrete date without database logic in the algorithm. */
	public function resolve( int $resource_id, DateTimeImmutable $date, string $scope_key = 'default' ): AvailabilityResult {
		$record = $this->resources->find( $resource_id );
		if ( null === $record ) {
			return AvailabilityResult::unavailable( AvailabilityResult::RESOURCE_NOT_FOUND );
		}

		$resource      = Resource::from_array( $record );
		$opening_hours = GeneralOpeningHours::from_array( $this->availability->get_general_opening_hours( $scope_key ) );
		$schedule      = ResourceScheduleFactory::from_array( $this->availability->get_resource_availability( $resource_id ), $this->timezone );
		$local_date    = $date->setTimezone( $this->timezone );
		$start         = $local_date->setTime( 0, 0 );
		$end           = $start->modify( '+1 day' );
		$exceptions    = array_map(
			function ( array $exception ): AvailabilityException {
				return AvailabilityException::from_array( $exception, $this->timezone );
			},
			$this->availability->get_resource_exceptions( $resource_id, $start, $end )
		);

		return $this->resolver->resolve( $resource, $local_date, $opening_hours, $schedule, $exceptions );
	}

	/**
	 * Resolve many resources over one inclusive local date range with a constant number of reads.
	 *
	 * Unknown resource IDs are omitted from the result.
	 *
	 * @return array<int,array<string,AvailabilityResult>> Results keyed by resource ID and Y-m-d date.
	 */
	public function resolve_range_many( array $resource_ids, DateTimeImmutable $first_day, DateTimeImmutable $last_day, string $scope_key = 'default' ): array {
		$wanted  = array_flip(
			array_filter(
				array_map( 'intval', $resource_ids ),
				static function ( int $id ): bool {
					return $id > 0;
				}
			)
		);
		$records = array();
		foreach ( empty( $wanted ) ? array() : $this->resources->find_all() as $record ) {
			if ( isset( $wanted[ (int) $record['id'] ] ) ) {
				$records[ (int) $record['id'] ] = $record;
			}
		}
		if ( empty( $records ) ) {
			return array();
		}
		$ids           = array_keys( $records );
		$opening_hours = GeneralOpeningHours::from_array( $this->availability->get_general_opening_hours( $scope_key ) );
		$schedules     = $this->availability->get_resource_availability_batch( $ids );
		$start         = $first_day->setTimezone( $this->timezone )->setTime( 0, 0 );
		$end           = $last_day->setTimezone( $this->timezone )->setTime( 0, 0 )->modify( '+1 day' );
		$exceptions    = $this->availability->get_resource_exceptions_batch( $ids, $start, $end );
		$results       = array();
		foreach ( $ids as $resource_id ) {
			$schedule                = ResourceScheduleFactory::from_array( $schedules[ $resource_id ] ?? array( 'follows_opening_hours' => true ), $this->timezone );
			$models                  = array_map(
				function ( array $exception ): AvailabilityException {
					return AvailabilityException::from_array( $exception, $this->timezone );
				},
				$exceptions[ $resource_id ] ?? array()
			);
			$results[ $resource_id ] = $this->resolver->resolve_range( Resource::from_array( $records[ $resource_id ] ), $start, $end->modify( '-1 day' ), $opening_hours, $schedule, $models );
		}

		return $results;
	}

	/** Return the first soft layer that does not fully contain a concrete interval. */
	public function resolve_interval( int $resource_id, DateTimeImmutable $starts_at, DateTimeImmutable $ends_at, string $scope_key = 'default' ): string {
		if ( $ends_at <= $starts_at ) {
			return AvailabilityResult::OUTSIDE_RESOURCE_SCHEDULE;
		}
		$record = $this->resources->find( $resource_id );
		if ( null === $record ) {
			return AvailabilityResult::RESOURCE_NOT_FOUND;
		}
		$resource = Resource::from_array( $record );
		if ( ! $resource->is_active() ) {
			return AvailabilityResult::RESOURCE_INACTIVE;
		}

		$opening_hours = GeneralOpeningHours::from_array( $this->availability->get_general_opening_hours( $scope_key ) );
		$schedule      = ResourceScheduleFactory::from_array( $this->availability->get_resource_availability( $resource_id ), $this->timezone );
		$local_start   = $starts_at->setTimezone( $this->timezone );
		$local_end     = $ends_at->setTimezone( $this->timezone );
		$cursor        = $local_start->setTime( 0, 0 );
		while ( $cursor < $local_end ) {
			$day_end       = $cursor->modify( '+1 day' );
			$segment_start = $local_start > $cursor ? $local_start : $cursor;
			$segment_end   = $local_end < $day_end ? $local_end : $day_end;
			$start_minutes = ( (int) $segment_start->format( 'H' ) * 60 ) + (int) $segment_start->format( 'i' );
			$end_minutes   = $segment_end == $day_end ? 1440 : ( ( (int) $segment_end->format( 'H' ) * 60 ) + (int) $segment_end->format( 'i' ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Compares DateTime instants.
			if ( ! $this->contains( $opening_hours->intervals_for( $cursor ), $start_minutes, $end_minutes ) ) {
				return AvailabilityResult::OUTSIDE_OPENING_HOURS;
			}
			$resource_intervals = $schedule->intervals_for( $cursor );
			if ( ! $this->contains( $resource_intervals, $start_minutes, $end_minutes ) ) {
				return AvailabilityResult::OUTSIDE_RESOURCE_SCHEDULE;
			}
			$effective  = $opening_hours->intervals_for( $cursor )->intersect( $resource_intervals );
			$exceptions = array_map(
				function ( array $exception ): AvailabilityException {
					return AvailabilityException::from_array( $exception, $this->timezone );
				},
				$this->availability->get_resource_exceptions( $resource_id, $cursor, $day_end )
			);
			$blocked    = array();
			foreach ( $exceptions as $exception ) {
				if ( $exception->applies_to( $resource_id, $cursor ) ) {
					$blocked = array_merge( $blocked, $exception->blocked_intervals()->intervals() );
				}
			}
			if ( ! $this->contains( $effective->subtract( new IntervalSet( $blocked ) ), $start_minutes, $end_minutes ) ) {
				return AvailabilityResult::BLOCKED_BY_EXCEPTION;
			}
			$cursor = $day_end;
		}

		return AvailabilityResult::AVAILABLE;
	}

	/** Whether one normalized daily set fully contains the requested segment. */
	private function contains( IntervalSet $intervals, int $start_minutes, int $end_minutes ): bool {
		foreach ( $intervals->intervals() as $interval ) {
			if ( $interval->start_minutes() <= $start_minutes && $interval->end_minutes() >= $end_minutes ) {
				return true;
			}
		}

		return false;
	}
}
