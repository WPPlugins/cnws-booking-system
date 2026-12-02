<?php
/**
 * Dated availability period.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Availability;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** One inclusive date range, such as summer or Christmas, with its own recurring schedule. */
final class SchedulePeriod {
	public const MAX_PERIODS = 24;

	/** @var string */ private $label;
	/** @var string */ private $valid_from;
	/** @var string */ private $valid_to;
	/** @var ResourceScheduleInterface */ private $schedule;

	public function __construct( string $label, string $valid_from, string $valid_to, ResourceScheduleInterface $schedule ) {
		$label = trim( $label );
		if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $label ) : strlen( $label ) ) > 100 ) {
			throw new InvalidArgumentException( 'Period labels are limited to 100 characters.' );
		}
		self::assert_date( $valid_from );
		self::assert_date( $valid_to );
		if ( $valid_to < $valid_from ) {
			throw new InvalidArgumentException( 'A period must not end before it starts.' );
		}
		$this->label      = $label;
		$this->valid_from = $valid_from;
		$this->valid_to   = $valid_to;
		$this->schedule   = $schedule;
	}

	/**
	 * Build and validate periods from storage-neutral records.
	 *
	 * @param array    $records Period records with label, valid_from, valid_to and schedule data.
	 * @param callable $build   Maps one record to its ResourceScheduleInterface.
	 * @return SchedulePeriod[] Sorted by start date.
	 */
	public static function list_from_array( array $records, callable $build ): array {
		if ( count( $records ) > self::MAX_PERIODS ) {
			throw new InvalidArgumentException( 'Too many availability periods.' );
		}
		$periods = array();
		foreach ( $records as $record ) {
			if ( ! is_array( $record ) ) {
				throw new InvalidArgumentException( 'Each period must be an array.' );
			}
			$periods[] = new self( (string) ( $record['label'] ?? '' ), (string) ( $record['valid_from'] ?? '' ), (string) ( $record['valid_to'] ?? '' ), $build( $record ) );
		}
		usort(
			$periods,
			static function ( self $left, self $right ): int {
				return strcmp( $left->valid_from, $right->valid_from );
			}
		);
		for ( $index = 1, $count = count( $periods ); $index < $count; ++$index ) {
			if ( $periods[ $index ]->valid_from <= $periods[ $index - 1 ]->valid_to ) {
				throw new InvalidArgumentException( 'Availability periods must not overlap.' );
			}
		}

		return $periods;
	}

	/** Whether the local calendar date lies inside the inclusive range. */
	public function covers( DateTimeImmutable $date, ?DateTimeZone $timezone = null ): bool {
		$day = ( null === $timezone ? $date : $date->setTimezone( $timezone ) )->format( 'Y-m-d' );

		return $day >= $this->valid_from && $day <= $this->valid_to;
	}

	public function label(): string {
		return $this->label;
	}

	public function valid_from(): string {
		return $this->valid_from;
	}

	public function valid_to(): string {
		return $this->valid_to;
	}

	public function schedule(): ResourceScheduleInterface {
		return $this->schedule;
	}

	private static function assert_date( string $value ): void {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
		if ( false === $date || $date->format( 'Y-m-d' ) !== $value ) {
			throw new InvalidArgumentException( 'Period dates must use valid Y-m-d notation.' );
		}
	}
}
