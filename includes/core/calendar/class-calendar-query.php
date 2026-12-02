<?php
/** Bounded Calendar query. @package CNWSBooking */

namespace CNWSBooking\Core\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use CNWSBooking\Core\Reservations\Reservation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Carries range and neutral filters independently from any visual timescale. */
final class CalendarQuery {
	/** @var DateTimeImmutable */ private $starts_at;
	/** @var DateTimeImmutable */ private $ends_at;
	/** @var string[] */ private $resource_types;
	/** @var int[] */ private $resource_ids;
	/** @var string[] */ private $reservation_statuses;
	/** @var int[] */ private $service_definition_ids;
	/** @var bool */ private $include_contact;

	public function __construct( DateTimeImmutable $starts_at, DateTimeImmutable $ends_at, array $resource_types = array(), array $resource_ids = array(), array $reservation_statuses = array(), array $service_definition_ids = array(), bool $include_contact = false ) {
		$utc       = new DateTimeZone( 'UTC' );
		$starts_at = $starts_at->setTimezone( $utc );
		$ends_at   = $ends_at->setTimezone( $utc );
		if ( $ends_at <= $starts_at ) {
			throw new InvalidArgumentException( 'Calendar query end must be later than its start.' );
		}
		$resource_types = array_values( array_unique( array_map( 'strval', $resource_types ) ) );
		foreach ( $resource_types as $type ) {
			if ( 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $type ) ) {
				throw new InvalidArgumentException( 'Calendar resource types must be lowercase identifiers.' );
			}
		}
		$allowed_statuses     = array( Reservation::STATUS_PENDING, Reservation::STATUS_CONFIRMED, Reservation::STATUS_CANCELLED, Reservation::STATUS_COMPLETED );
		$reservation_statuses = array_values( array_unique( array_map( 'strval', $reservation_statuses ) ) );
		foreach ( $reservation_statuses as $status ) {
			if ( ! in_array( $status, $allowed_statuses, true ) ) {
				throw new InvalidArgumentException( 'Calendar reservation status is invalid.' );
			}
		}

		$this->starts_at              = $starts_at;
		$this->ends_at                = $ends_at;
		$this->resource_types         = $resource_types;
		$this->resource_ids           = self::positive_ids( $resource_ids );
		$this->reservation_statuses   = $reservation_statuses;
		$this->service_definition_ids = self::positive_ids( $service_definition_ids );
		$this->include_contact        = $include_contact;
	}

	public function starts_at(): DateTimeImmutable {
		return $this->starts_at;
	}

	public function ends_at(): DateTimeImmutable {
		return $this->ends_at;
	}

	public function resource_types(): array {
		return $this->resource_types;
	}

	public function resource_ids(): array {
		return $this->resource_ids;
	}

	public function reservation_statuses(): array {
		return $this->reservation_statuses;
	}

	public function service_definition_ids(): array {
		return $this->service_definition_ids;
	}

	/** Whether events carry the contact and links; callers must only ask for it on screens for authorised staff. */
	public function include_contact(): bool {
		return $this->include_contact;
	}

	private static function positive_ids( array $ids ): array {
		$ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $ids ),
					static function ( int $id ): bool {
						return $id > 0;
					}
				)
			)
		);
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}
}
