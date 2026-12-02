<?php
/**
 * Storage-neutral resource schedule factory.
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

/** Maps repository records to validated recurring schedule models. */
final class ResourceScheduleFactory {
	/** Build one weekly or fortnightly resource schedule, with its dated periods when present. */
	public static function from_array( array $definition, DateTimeZone $default_timezone ): ResourceScheduleInterface {
		if ( ! empty( $definition['follows_opening_hours'] ) ) {
			return self::whole_week();
		}
		$base = self::base_from_array( $definition, $default_timezone );
		if ( empty( $definition['periods'] ) ) {
			return $base;
		}
		if ( ! is_array( $definition['periods'] ) ) {
			throw new InvalidArgumentException( 'Schedule periods must be an array.' );
		}
		$periods = SchedulePeriod::list_from_array(
			$definition['periods'],
			static function ( array $period ) use ( $definition, $default_timezone ): ResourceScheduleInterface {
				$period['timezone'] = $period['timezone'] ?? ( $definition['timezone'] ?? null );
				if ( null === $period['timezone'] ) {
					unset( $period['timezone'] );
				}
				return self::base_from_array( $period, $default_timezone );
			}
		);

		return new PeriodicSchedule( $base, $periods );
	}

	/** A resource without its own plan is available whenever the opening hours allow. */
	public static function whole_week(): WeeklySchedule {
		$days = array();
		for ( $weekday = 1; $weekday <= 7; ++$weekday ) {
			$days[ $weekday ] = array(
				array(
					'start' => '00:00',
					'end'   => '24:00',
				),
			);
		}

		return WeeklySchedule::from_array( $days );
	}

	/** Build the recurring schedule without periods. */
	private static function base_from_array( array $definition, DateTimeZone $default_timezone ): ResourceScheduleInterface {
		$recurrence = (string) ( $definition['recurrence'] ?? 'weekly' );
		if ( 'weekly' === $recurrence ) {
			return WeeklySchedule::from_array( self::days( $definition ) );
		}
		if ( 'fortnightly' !== $recurrence ) {
			throw new InvalidArgumentException( 'Resource schedule recurrence must be weekly or fortnightly.' );
		}
		if ( ! isset( $definition['anchor_date'], $definition['weeks'] ) || ! is_array( $definition['weeks'] ) || ! array_key_exists( 1, $definition['weeks'] ) || ! array_key_exists( 2, $definition['weeks'] ) ) {
			throw new InvalidArgumentException( 'Fortnightly schedules require anchor_date and cycle weeks 1 and 2.' );
		}
		foreach ( array_keys( $definition['weeks'] ) as $cycle_week ) {
			if ( ! in_array( (int) $cycle_week, array( 1, 2 ), true ) ) {
				throw new InvalidArgumentException( 'Fortnightly cycle weeks must be 1 or 2.' );
			}
		}

		$timezone = isset( $definition['timezone'] ) ? new DateTimeZone( (string) $definition['timezone'] ) : $default_timezone;
		$anchor   = self::date( (string) $definition['anchor_date'], $timezone );

		return new FortnightlySchedule(
			$anchor,
			WeeklySchedule::from_array( $definition['weeks'][1] ),
			WeeklySchedule::from_array( $definition['weeks'][2] )
		);
	}

	/** Return and validate weekly day records. */
	private static function days( array $definition ): array {
		if ( ! isset( $definition['days'] ) || ! is_array( $definition['days'] ) ) {
			throw new InvalidArgumentException( 'Weekly schedules require weekday intervals.' );
		}

		return $definition['days'];
	}

	/** Parse one exact anchor date. */
	private static function date( string $value, DateTimeZone $timezone ): DateTimeImmutable {
		$date   = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $timezone );
		$errors = DateTimeImmutable::getLastErrors();
		if ( false === $date || ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) || $date->format( 'Y-m-d' ) !== $value ) {
			throw new InvalidArgumentException( 'Schedule anchor dates must use valid Y-m-d notation.' );
		}

		return $date;
	}
}
