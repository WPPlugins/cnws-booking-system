<?php
/**
 * Daily time interval value.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Availability;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Represents one half-open local-time interval: start is included, end is not.
 */
final class TimeInterval {
	/** @var int */
	private $start_minutes;

	/** @var int */
	private $end_minutes;

	/** Construct one valid interval in HH:MM notation. */
	public function __construct( string $start, string $end ) {
		$this->start_minutes = self::parse_time( $start );
		$this->end_minutes   = self::parse_time( $end );

		if ( $this->end_minutes <= $this->start_minutes ) {
			throw new InvalidArgumentException( 'A time interval must end after it starts.' );
		}
	}

	/** Build an interval from minute offsets in the local day. */
	public static function from_minutes( int $start_minutes, int $end_minutes ): self {
		if ( $start_minutes < 0 || $start_minutes > 1439 || $end_minutes < 1 || $end_minutes > 1440 ) {
			throw new InvalidArgumentException( 'Interval minute offsets must fit within one day.' );
		}

		return new self( self::format_minutes( $start_minutes ), self::format_minutes( $end_minutes ) );
	}

	/** Build an interval from an associative or two-value repository record. */
	public static function from_array( array $record ): self {
		$start = $record['start'] ?? ( $record[0] ?? null );
		$end   = $record['end'] ?? ( $record[1] ?? null );
		if ( ! is_string( $start ) || ! is_string( $end ) ) {
			throw new InvalidArgumentException( 'Interval records require string start and end values.' );
		}

		return new self( $start, $end );
	}

	/** Start offset in minutes from local midnight. */
	public function start_minutes(): int {
		return $this->start_minutes;
	}

	/** End offset in minutes from local midnight. */
	public function end_minutes(): int {
		return $this->end_minutes;
	}

	/** Return a storage-neutral interval. */
	public function to_array(): array {
		return array(
			'start' => self::format_minutes( $this->start_minutes ),
			'end'   => self::format_minutes( $this->end_minutes ),
		);
	}

	/** Convert strict HH:MM notation to a local-day minute offset. */
	private static function parse_time( string $time ): int {
		if ( 1 !== preg_match( '/^(?:([01][0-9]|2[0-3]):([0-5][0-9])|24:00)$/', $time, $matches ) ) {
			throw new InvalidArgumentException( 'Time values must use 24-hour HH:MM notation.' );
		}
		if ( '24:00' === $time ) {
			return 1440;
		}

		return ( (int) $matches[1] * 60 ) + (int) $matches[2];
	}

	/** Convert a local-day minute offset to HH:MM notation. */
	private static function format_minutes( int $minutes ): string {
		if ( 1440 === $minutes ) {
			return '24:00';
		}

		return sprintf( '%02d:%02d', (int) floor( $minutes / 60 ), $minutes % 60 );
	}
}
