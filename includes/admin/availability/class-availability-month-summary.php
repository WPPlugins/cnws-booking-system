<?php
/**
 * Month overview counts.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Admin\Availability;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Combines batch-resolved days and exceptions into per-day counts for the month calendar. */
final class AvailabilityMonthSummary {
	/**
	 * Build one entry per date.
	 *
	 * A resource counts as on duty when its day resolves as available, so partial blocks still count
	 * while whole-day blocks, and blocks covering all working time, do not.
	 *
	 * @param string[]          $dates      Y-m-d dates in display order.
	 * @param array<int,array>  $resources  Resource records keyed by ID, with at least `name`.
	 * @param array<int,array>  $resolved   Day rows (`date`, `available`) keyed by on-duty resource ID; null disables the count.
	 * @param array<int,array>  $exceptions Exception rows keyed by resource ID.
	 * @return array<string,array{on_duty:int|null,blocks:array<int,array{resource_id:int,name:string,whole_day:bool,start:string,end:string,note:string}>}>
	 */
	public static function build( array $dates, array $resources, ?array $resolved, array $exceptions ): array {
		$summary = array();
		foreach ( $dates as $date ) {
			$summary[ $date ] = array(
				'on_duty' => null === $resolved ? null : 0,
				'blocks'  => array(),
			);
		}
		foreach ( null === $resolved ? array() : $resolved as $days ) {
			foreach ( $days as $day ) {
				if ( isset( $summary[ $day['date'] ] ) && ! empty( $day['available'] ) ) {
					++$summary[ $day['date'] ]['on_duty'];
				}
			}
		}
		foreach ( $exceptions as $resource_id => $rows ) {
			foreach ( $rows as $row ) {
				$date = (string) ( $row['date'] ?? '' );
				if ( ! isset( $summary[ $date ] ) ) {
					continue;
				}
				$summary[ $date ]['blocks'][] = array(
					'resource_id' => (int) $resource_id,
					'name'        => (string) ( $resources[ $resource_id ]['name'] ?? '' ),
					'whole_day'   => ! empty( $row['whole_day'] ),
					'start'       => (string) ( $row['start'] ?? '' ),
					'end'         => (string) ( $row['end'] ?? '' ),
					'note'        => (string) ( $row['note'] ?? '' ),
				);
			}
		}
		foreach ( $summary as $date => $entry ) {
			usort(
				$summary[ $date ]['blocks'],
				static function ( array $left, array $right ): int {
					return array( ! $left['whole_day'], $left['start'], $left['name'] ) <=> array( ! $right['whole_day'], $right['start'], $right['name'] );
				}
			);
		}

		return $summary;
	}
}
