<?php
/**
 * Posted availability form parsing.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Admin\Availability;

use DateTimeImmutable;
use InvalidArgumentException;
use CNWSBooking\Core\Availability\SchedulePeriod;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Turns unslashed week-grid and period fields into API definitions; error messages are notice codes. */
final class AvailabilityInput {
	public const INVALID_TIME   = 'invalid_time';
	public const OVERLAP        = 'overlap';
	public const INVALID_PERIOD = 'invalid_period';

	/**
	 * Parse one week grid: `[weekday => ['open' => 1, 'ranges' => [['start' => 'HH:MM', 'end' => 'HH:MM']]]]`.
	 *
	 * Closed days and blank rows are skipped. An end of 00:00 means midnight at the end of the day.
	 *
	 * @return array<int,array<int,array{start:string,end:string}>>
	 */
	public static function week( $raw ): array {
		$days = array();
		if ( ! is_array( $raw ) ) {
			return $days;
		}
		for ( $weekday = 1; $weekday <= 7; ++$weekday ) {
			$day = $raw[ $weekday ] ?? null;
			if ( ! is_array( $day ) || empty( $day['open'] ) ) {
				continue;
			}
			$ranges = array();
			foreach ( is_array( $day['ranges'] ?? null ) ? $day['ranges'] : array() as $range ) {
				if ( ! is_array( $range ) ) {
					continue;
				}
				$start = self::time( $range['start'] ?? '' );
				$end   = self::time( $range['end'] ?? '' );
				if ( '' === $start && '' === $end ) {
					continue;
				}
				$end = '00:00' === $end ? '24:00' : $end;
				if ( '' === $start || '' === $end || $end <= $start ) {
					throw new InvalidArgumentException( self::INVALID_TIME ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal code, never printed.
				}
				$ranges[] = array(
					'start' => $start,
					'end'   => $end,
				);
			}
			usort(
				$ranges,
				static function ( array $left, array $right ): int {
					return strcmp( $left['start'], $right['start'] );
				}
			);
			for ( $index = 1, $count = count( $ranges ); $index < $count; ++$index ) {
				if ( $ranges[ $index ]['start'] < $ranges[ $index - 1 ]['end'] ) {
					throw new InvalidArgumentException( self::OVERLAP ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal code, never printed.
				}
			}
			if ( ! empty( $ranges ) ) {
				$days[ $weekday ] = $ranges;
			}
		}

		return $days;
	}

	/**
	 * Parse posted periods, each with label, valid_from, valid_to and a `days` week grid.
	 *
	 * @return array<int,array{label:string,valid_from:string,valid_to:string,days:array}>
	 */
	public static function periods( $raw ): array {
		$periods = array();
		foreach ( is_array( $raw ) ? $raw : array() as $period ) {
			if ( ! is_array( $period ) ) {
				continue;
			}
			$label = is_scalar( $period['label'] ?? '' ) ? sanitize_text_field( (string) ( $period['label'] ?? '' ) ) : '';
			$from  = self::date( $period['valid_from'] ?? '' );
			$to    = self::date( $period['valid_to'] ?? '' );
			if ( '' === $from || '' === $to || $to < $from || self::length( $label ) > 100 ) {
				throw new InvalidArgumentException( self::INVALID_PERIOD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal code, never printed.
			}
			$periods[] = array(
				'label'      => $label,
				'valid_from' => $from,
				'valid_to'   => $to,
				'days'       => self::week( $period['days'] ?? array() ),
			);
		}
		if ( count( $periods ) > SchedulePeriod::MAX_PERIODS ) {
			throw new InvalidArgumentException( self::INVALID_PERIOD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal code, never printed.
		}
		usort(
			$periods,
			static function ( array $left, array $right ): int {
				return strcmp( $left['valid_from'], $right['valid_from'] );
			}
		);
		for ( $index = 1, $count = count( $periods ); $index < $count; ++$index ) {
			if ( $periods[ $index ]['valid_from'] <= $periods[ $index - 1 ]['valid_to'] ) {
				throw new InvalidArgumentException( self::INVALID_PERIOD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal code, never printed.
			}
		}

		return $periods;
	}

	/** Return a valid HH:MM value or an empty string. */
	public static function time( $value ): string {
		$value = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
		return 1 === preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value ) ? $value : '';
	}

	/** Return a valid Y-m-d value or an empty string. */
	public static function date( $value ): string {
		$value = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
		$date  = DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
		return false !== $date && $date->format( 'Y-m-d' ) === $value ? $value : '';
	}

	private static function length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
	}
}
