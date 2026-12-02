<?php
/** Validated Calendar UI query state. @package CNWSBooking */

namespace CNWSBooking\Admin\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use CNWSBooking\Core\Calendar\CalendarQuery;
use CNWSBooking\Core\Calendar\CalendarUiConfig;
use CNWSBooking\Core\Reservations\Reservation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Preserves visible range and filters in URL-addressable state. */
final class CalendarUiState {
	/** @var CalendarUiConfig */ private $config;
	/** @var DateTimeZone */ private $timezone;
	/** @var DateTimeImmutable */ private $date;
	/** @var string */ private $mode;
	/** @var int */ private $period;
	/** @var array */ private $filters;

	public function __construct( CalendarUiConfig $config, DateTimeZone $timezone, string $date, string $mode, int $period, array $filters = array() ) {
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $timezone );
		$errors = DateTimeImmutable::getLastErrors();
		if ( false === $parsed || ( false !== $errors && ( $errors['warning_count'] || $errors['error_count'] ) ) || $parsed->format( 'Y-m-d' ) !== $date ) {
			throw new InvalidArgumentException( 'Calendar UI date must use YYYY-MM-DD.' );
		}
		if ( ! $config->supports( $mode, $period ) ) {
			throw new InvalidArgumentException( 'Calendar UI mode and period combination is unsupported.' );
		}
		$this->config   = $config;
		$this->timezone = $timezone;
		$this->date     = $parsed;
		$this->mode     = $mode;
		$this->period   = $period;
		$statuses       = array_values( array_intersect( self::keys( $filters['reservation_statuses'] ?? array() ), Reservation::statuses() ) );
		$this->filters  = array(
			'resource_types'         => self::keys( $filters['resource_types'] ?? array() ),
			'resource_ids'           => self::ids( $filters['resource_ids'] ?? array() ),
			'reservation_statuses'   => $statuses,
			'service_definition_ids' => self::ids( $filters['service_definition_ids'] ?? array() ),
		);
		$this->query();
	}

	public static function from_request( array $request, CalendarUiConfig $config, DateTimeZone $timezone, DateTimeImmutable $now ): self {
		$mode   = isset( $request['mode'] ) ? (string) $request['mode'] : $config->default_mode();
		$period = isset( $request['period'] ) ? (int) $request['period'] : $config->default_period();
		if ( ! in_array( $mode, $config->modes(), true ) ) {
			$mode = $config->default_mode();
		}
		if ( ! $config->supports( $mode, $period ) ) {
			$periods = $config->periods( $mode );
			$period  = $mode === $config->default_mode() && in_array( $config->default_period(), $periods, true ) ? $config->default_period() : $periods[0];
		}
		$date = isset( $request['date'] ) && is_string( $request['date'] ) ? $request['date'] : '';
		if ( '' === $date && isset( $request['initial_date'] ) && is_string( $request['initial_date'] ) ) {
			$date = $request['initial_date'];
		}
		if ( ! self::valid_date( $date, $timezone ) ) {
			$date = $now->setTimezone( $timezone )->format( 'Y-m-d' );
		}

		return new self( $config, $timezone, $date, $mode, $period, $request );
	}

	/** The admin Calendar is behind the module capability, so its events carry the contact name. */
	public function query(): CalendarQuery {
		return new CalendarQuery(
			$this->date->setTimezone( new DateTimeZone( 'UTC' ) ),
			$this->date->modify( '+' . $this->period . ' days' )->setTimezone( new DateTimeZone( 'UTC' ) ),
			$this->filters['resource_types'],
			$this->filters['resource_ids'],
			$this->filters['reservation_statuses'],
			$this->filters['service_definition_ids'],
			true
		);
	}

	public function unfiltered_query(): CalendarQuery {
		return new CalendarQuery( $this->query()->starts_at(), $this->query()->ends_at() );
	}

	public function mode(): string {
		return $this->mode;
	}

	public function period(): int {
		return $this->period;
	}

	public function date(): DateTimeImmutable {
		return $this->date;
	}

	public function timezone(): DateTimeZone {
		return $this->timezone;
	}

	public function config(): CalendarUiConfig {
		return $this->config;
	}

	public function filters(): array {
		return $this->filters;
	}

	public function has_filters(): bool {
		return (bool) array_filter( $this->filters );
	}

	public function query_args( int $shift_days = 0, ?DateTimeImmutable $date = null ): array {
		$date = null !== $date ? $date : $this->date->modify( sprintf( '%+d days', $shift_days ) );
		$args = array(
			'page'   => 'cnwsbooking-calendar-preview',
			'date'   => $date->format( 'Y-m-d' ),
			'mode'   => $this->mode,
			'period' => $this->period,
		);
		foreach ( $this->filters as $key => $values ) {
			if ( $values ) {
				$args[ $key ] = $values;
			}
		}

		return $args;
	}

	/** Return every local day in the visible range. */
	public function days(): array {
		$days = array();
		for ( $offset = 0; $offset < $this->period; ++$offset ) {
			$days[] = $this->date->modify( '+' . $offset . ' days' );
		}
		return $days;
	}

	private static function keys( $values ): array {
		$values = is_array( $values ) ? $values : array( $values );
		return array_values(
			array_unique(
				array_filter(
					array_map(
						static function ( $value ): string {
							$value = strtolower( trim( (string) $value ) );
							return 1 === preg_match( '/^[a-z][a-z0-9_-]*$/', $value ) ? $value : '';
						},
						$values
					)
				)
			)
		);
	}

	private static function ids( $values ): array {
		$values = is_array( $values ) ? $values : array( $values );
		$ids    = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $values ),
					static function ( int $id ): bool {
						return $id > 0;
					}
				)
			)
		);
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	private static function valid_date( string $date, DateTimeZone $timezone ): bool {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return false;
		}
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $timezone );
		$errors = DateTimeImmutable::getLastErrors();
		return false !== $parsed
			&& ( false === $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) )
			&& $parsed->format( 'Y-m-d' ) === $date;
	}
}
