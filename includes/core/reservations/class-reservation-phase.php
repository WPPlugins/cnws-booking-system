<?php
/**
 * Immutable reservation phase snapshot.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Reservations;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Describes one sequential part of the customer journey. */
final class ReservationPhase {
	/** @var int */
	private $id;
	/** @var int */
	private $reservation_id;
	/** @var int */
	private $sequence;
	/** @var string */
	private $title;
	/** @var string */
	private $kind;
	/** @var DateTimeImmutable */
	private $starts_at;
	/** @var DateTimeImmutable */
	private $ends_at;
	/** @var bool */
	private $customer_occupied;
	/** @var DateTimeImmutable|null */
	private $created_at;
	/** @var DateTimeImmutable|null */
	private $updated_at;

	/** Construct one validated phase snapshot. */
	public function __construct( int $id, int $reservation_id, int $sequence, string $title, string $kind, DateTimeImmutable $starts_at, DateTimeImmutable $ends_at, bool $customer_occupied = true, ?DateTimeImmutable $created_at = null, ?DateTimeImmutable $updated_at = null ) {
		$utc       = new DateTimeZone( 'UTC' );
		$title     = trim( $title );
		$kind      = trim( $kind );
		$starts_at = $starts_at->setTimezone( $utc );
		$ends_at   = $ends_at->setTimezone( $utc );
		if ( $id < 0 || $reservation_id < 0 || $sequence < 1 || $ends_at <= $starts_at ) {
			throw new InvalidArgumentException( 'Phase IDs, sequence, and interval are invalid.' );
		}
		if ( '' === $title || strlen( $title ) > 191 ) {
			throw new InvalidArgumentException( 'Phase title must contain 1 to 191 characters.' );
		}
		if ( '' === $kind || strlen( $kind ) > 64 || 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $kind ) ) {
			throw new InvalidArgumentException( 'Phase kind must be a lowercase identifier.' );
		}

		$this->id                = $id;
		$this->reservation_id    = $reservation_id;
		$this->sequence          = $sequence;
		$this->title             = $title;
		$this->kind              = $kind;
		$this->starts_at         = $starts_at;
		$this->ends_at           = $ends_at;
		$this->customer_occupied = $customer_occupied;
		$this->created_at        = null === $created_at ? null : $created_at->setTimezone( $utc );
		$this->updated_at        = null === $updated_at ? null : $updated_at->setTimezone( $utc );
	}

	/** Build a phase from a storage-neutral record. */
	public static function from_array( array $record ): self {
		return new self(
			isset( $record['id'] ) ? (int) $record['id'] : 0,
			isset( $record['reservation_id'] ) ? (int) $record['reservation_id'] : 0,
			isset( $record['sequence'] ) ? (int) $record['sequence'] : 0,
			(string) ( $record['title'] ?? '' ),
			(string) ( $record['phase_kind'] ?? 'active' ),
			self::date_time( $record['starts_at'] ?? null ),
			self::date_time( $record['ends_at'] ?? null ),
			array_key_exists( 'customer_occupied', $record ) ? (bool) $record['customer_occupied'] : true,
			isset( $record['created_at'] ) ? self::date_time( $record['created_at'] ) : null,
			isset( $record['updated_at'] ) ? self::date_time( $record['updated_at'] ) : null
		);
	}

	public function id(): int {
		return $this->id;
	}

	public function reservation_id(): int {
		return $this->reservation_id;
	}

	public function sequence(): int {
		return $this->sequence;
	}

	public function starts_at(): DateTimeImmutable {
		return $this->starts_at;
	}

	public function ends_at(): DateTimeImmutable {
		return $this->ends_at;
	}

	public function to_array(): array {
		return array(
			'id'                => $this->id,
			'reservation_id'    => $this->reservation_id,
			'sequence'          => $this->sequence,
			'title'             => $this->title,
			'phase_kind'        => $this->kind,
			'starts_at'         => $this->starts_at,
			'ends_at'           => $this->ends_at,
			'customer_occupied' => $this->customer_occupied,
			'created_at'        => $this->created_at,
			'updated_at'        => $this->updated_at,
		);
	}

	private static function date_time( $value ): DateTimeImmutable {
		if ( $value instanceof DateTimeImmutable ) {
			return $value->setTimezone( new DateTimeZone( 'UTC' ) );
		}
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			throw new InvalidArgumentException( 'Phase date-times must be immutable values or UTC strings.' );
		}

		return new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
	}
}
