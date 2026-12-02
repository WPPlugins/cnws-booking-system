<?php
/**
 * Normalized daily interval set.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Availability;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sorts intervals and merges every overlap or adjacency into canonical form.
 */
final class IntervalSet {
	/** @var array<int,TimeInterval> */
	private $intervals;

	/** @param array<int,TimeInterval> $intervals Daily intervals. */
	public function __construct( array $intervals = array() ) {
		foreach ( $intervals as $interval ) {
			if ( ! $interval instanceof TimeInterval ) {
				throw new InvalidArgumentException( 'Interval sets accept only TimeInterval values.' );
			}
		}

		usort(
			$intervals,
			static function ( TimeInterval $left, TimeInterval $right ): int {
				return $left->start_minutes() <=> $right->start_minutes();
			}
		);

		$normalized = array();
		foreach ( $intervals as $interval ) {
			$last_index = count( $normalized ) - 1;
			if ( $last_index < 0 || $interval->start_minutes() > $normalized[ $last_index ]->end_minutes() ) {
				$normalized[] = $interval;
				continue;
			}

			$normalized[ $last_index ] = TimeInterval::from_minutes(
				$normalized[ $last_index ]->start_minutes(),
				max( $normalized[ $last_index ]->end_minutes(), $interval->end_minutes() )
			);
		}

		$this->intervals = $normalized;
	}

	/** Build a normalized set from repository interval records. */
	public static function from_array( array $records ): self {
		return new self(
			array_map(
				static function ( array $record ): TimeInterval {
					return TimeInterval::from_array( $record );
				},
				$records
			)
		);
	}

	/** Return an unrestricted whole-day set. */
	public static function whole_day(): self {
		return new self( array( new TimeInterval( '00:00', '24:00' ) ) );
	}

	/** Whether no time remains in this set. */
	public function is_empty(): bool {
		return empty( $this->intervals );
	}

	/** Return normalized TimeInterval values. */
	public function intervals(): array {
		return $this->intervals;
	}

	/** Intersect this set with another normalized set. */
	public function intersect( self $other ): self {
		$intersections = array();
		foreach ( $this->intervals as $left ) {
			foreach ( $other->intervals as $right ) {
				$start = max( $left->start_minutes(), $right->start_minutes() );
				$end   = min( $left->end_minutes(), $right->end_minutes() );
				if ( $start < $end ) {
					$intersections[] = TimeInterval::from_minutes( $start, $end );
				}
			}
		}

		return new self( $intersections );
	}

	/** Subtract another normalized set from this set. */
	public function subtract( self $blocked ): self {
		$remaining = $this->intervals;
		foreach ( $blocked->intervals as $block ) {
			$next = array();
			foreach ( $remaining as $interval ) {
				if ( $block->end_minutes() <= $interval->start_minutes() || $block->start_minutes() >= $interval->end_minutes() ) {
					$next[] = $interval;
					continue;
				}
				if ( $block->start_minutes() > $interval->start_minutes() ) {
					$next[] = TimeInterval::from_minutes( $interval->start_minutes(), min( $block->start_minutes(), $interval->end_minutes() ) );
				}
				if ( $block->end_minutes() < $interval->end_minutes() ) {
					$next[] = TimeInterval::from_minutes( max( $block->end_minutes(), $interval->start_minutes() ), $interval->end_minutes() );
				}
			}
			$remaining = $next;
		}

		return new self( $remaining );
	}

	/** Return normalized storage-neutral intervals. */
	public function to_array(): array {
		return array_map(
			static function ( TimeInterval $interval ): array {
				return $interval->to_array();
			},
			$this->intervals
		);
	}
}
