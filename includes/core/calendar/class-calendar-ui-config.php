<?php
/** Neutral Calendar UI scale configuration. @package CNWSBooking */

namespace CNWSBooking\Core\Calendar;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Defines available date/time scales independently from any module. */
final class CalendarUiConfig {
	/** @var array<string,int[]> */ private $periods;
	/** @var string */ private $default_mode;
	/** @var int */ private $default_period;
	/** @var int */ private $day_start_minutes;
	/** @var int */ private $day_end_minutes;
	/** @var bool */ private $slot_selection_enabled;
	/** @var int */ private $slot_interval_minutes;

	public function __construct( array $periods = array(), string $default_mode = 'time', int $default_period = 3, int $day_start_minutes = 480, int $day_end_minutes = 1200, bool $slot_selection_enabled = false, int $slot_interval_minutes = 15 ) {
		$periods = ! empty( $periods ) ? $periods : array(
			'time' => array( 1, 3, 7 ),
			'date' => array( 7, 14, 30 ),
		);
		if ( ! isset( $periods['time'], $periods['date'] ) || ! in_array( $default_mode, array( 'date', 'time' ), true ) ) {
			throw new InvalidArgumentException( 'Calendar UI modes must include date and time.' );
		}
		foreach ( $periods as $mode => $values ) {
			if ( ! in_array( $mode, array( 'date', 'time' ), true ) || empty( $values ) ) {
				throw new InvalidArgumentException( 'Calendar UI period configuration is invalid.' );
			}
			$values = array_values( array_unique( array_map( 'intval', $values ) ) );
			foreach ( $values as $days ) {
				if ( $days < 1 || $days > 366 ) {
					throw new InvalidArgumentException( 'Calendar UI periods must contain positive bounded day counts.' );
				}
			}
			sort( $values, SORT_NUMERIC );
			$periods[ $mode ] = $values;
		}
		if ( ! in_array( $default_period, $periods[ $default_mode ], true ) || $day_start_minutes < 0 || $day_end_minutes > 1440 || $day_end_minutes <= $day_start_minutes ) {
			throw new InvalidArgumentException( 'Calendar UI defaults or time-of-day bounds are invalid.' );
		}
		if ( ! in_array( $slot_interval_minutes, array( 5, 10, 15, 30, 60 ), true ) ) {
			throw new InvalidArgumentException( 'Calendar UI slot intervals must be 5, 10, 15, 30, or 60 minutes.' );
		}
		$this->periods                = $periods;
		$this->default_mode           = $default_mode;
		$this->default_period         = $default_period;
		$this->day_start_minutes      = $day_start_minutes;
		$this->day_end_minutes        = $day_end_minutes;
		$this->slot_selection_enabled = $slot_selection_enabled;
		$this->slot_interval_minutes  = $slot_interval_minutes;
	}

	public function modes(): array {
		return array( 'time', 'date' );
	}

	public function periods( string $mode ): array {
		return $this->periods[ $mode ] ?? array();
	}

	public function default_mode(): string {
		return $this->default_mode;
	}

	public function default_period(): int {
		return $this->default_period;
	}

	public function day_start_minutes(): int {
		return $this->day_start_minutes;
	}

	public function day_end_minutes(): int {
		return $this->day_end_minutes;
	}

	public function slot_selection_enabled(): bool {
		return $this->slot_selection_enabled;
	}

	public function slot_interval_minutes(): int {
		return $this->slot_interval_minutes;
	}

	public function supports( string $mode, int $period ): bool {
		return in_array( $period, $this->periods( $mode ), true );
	}
}
