<?php
/**
 * Concrete resource availability exception.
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

/** Blocks a whole date or one local-time interval for a resource. */
final class AvailabilityException {
	/** @var int */
	private $resource_id;

	/** @var string */
	private $date;

	/** @var TimeInterval|null */
	private $interval;

	/** @var string */
	private $note;

	/** @var string */
	private $reference;

	/** Construct one whole-day or partial exception. */
	private function __construct( int $resource_id, DateTimeImmutable $date, ?TimeInterval $interval, string $note, string $reference ) {
		if ( $resource_id < 1 ) {
			throw new InvalidArgumentException( 'An availability exception requires a positive resource ID.' );
		}

		$this->resource_id = $resource_id;
		$this->date        = $date->format( 'Y-m-d' );
		$this->interval    = $interval;
		$this->note        = trim( $note );
		$this->reference   = trim( $reference );
	}

	/** Block the complete local date. */
	public static function whole_day( int $resource_id, DateTimeImmutable $date, string $note = '', string $reference = '' ): self {
		return new self( $resource_id, $date, null, $note, $reference );
	}

	/** Block one half-open local-time interval. */
	public static function partial( int $resource_id, DateTimeImmutable $date, TimeInterval $interval, string $note = '', string $reference = '' ): self {
		return new self( $resource_id, $date, $interval, $note, $reference );
	}

	/** Build an exception from a storage-neutral record. */
	public static function from_array( array $record, DateTimeZone $timezone ): self {
		if ( ! isset( $record['resource_id'], $record['date'] ) || ! is_string( $record['date'] ) ) {
			throw new InvalidArgumentException( 'Exception records require resource_id and date.' );
		}
		$date      = self::parse_date( $record['date'], $timezone );
		$note      = (string) ( $record['note'] ?? '' );
		$reference = (string) ( $record['reference'] ?? '' );
		if ( (bool) ( $record['whole_day'] ?? false ) ) {
			return self::whole_day( (int) $record['resource_id'], $date, $note, $reference );
		}

		return self::partial( (int) $record['resource_id'], $date, TimeInterval::from_array( $record ), $note, $reference );
	}

	/** Whether this exception blocks the resource on the supplied local date. */
	public function applies_to( int $resource_id, DateTimeImmutable $date ): bool {
		return $this->resource_id === $resource_id && $this->date === $date->format( 'Y-m-d' );
	}

	/** Return the blocked time set. */
	public function blocked_intervals(): IntervalSet {
		return null === $this->interval ? IntervalSet::whole_day() : new IntervalSet( array( $this->interval ) );
	}

	/** Return a canonical storage-neutral exception record. */
	public function to_array(): array {
		$record = array(
			'resource_id' => $this->resource_id,
			'date'        => $this->date,
			'whole_day'   => null === $this->interval,
			'note'        => $this->note,
			'reference'   => $this->reference,
		);
		if ( null !== $this->interval ) {
			$record = array_merge( $record, $this->interval->to_array() );
		}

		return $record;
	}

	/** Parse one exact local calendar date. */
	private static function parse_date( string $value, DateTimeZone $timezone ): DateTimeImmutable {
		$date   = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $timezone );
		$errors = DateTimeImmutable::getLastErrors();
		if ( false === $date || ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) || $date->format( 'Y-m-d' ) !== $value ) {
			throw new InvalidArgumentException( 'Exception dates must use valid Y-m-d notation.' );
		}

		return $date;
	}
}
