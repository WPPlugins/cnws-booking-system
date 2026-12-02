<?php
/**
 * Concrete phase resource requirement snapshot.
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

/** Binds one phase to one concrete resource and positive capacity amount. */
final class PhaseResourceRequirement {
	/** @var int */
	private $id;
	/** @var int */
	private $phase_id;
	/** @var int */
	private $resource_id;
	/** @var int */
	private $capacity_units;
	/** @var string|null */
	private $continuity_key;
	/** @var DateTimeImmutable|null */
	private $created_at;
	/** @var DateTimeImmutable|null */
	private $updated_at;
	/** @var int|null */
	private $buffer_before;
	/** @var int|null */
	private $buffer_after;

	/**
	 * Construct one concrete requirement.
	 *
	 * A null buffer means "use the resource's buffer"; creation resolves it into the snapshot.
	 */
	public function __construct( int $id, int $phase_id, int $resource_id, int $capacity_units = 1, ?string $continuity_key = null, ?DateTimeImmutable $created_at = null, ?DateTimeImmutable $updated_at = null, ?int $buffer_before = null, ?int $buffer_after = null ) {
		$continuity_key = null === $continuity_key ? null : trim( $continuity_key );
		if ( $id < 0 || $phase_id < 0 || $resource_id < 1 || $capacity_units < 1 ) {
			throw new InvalidArgumentException( 'Requirement IDs and capacity units are invalid.' );
		}
		if ( null !== $continuity_key && ( '' === $continuity_key || strlen( $continuity_key ) > 191 ) ) {
			throw new InvalidArgumentException( 'Continuity key must contain 1 to 191 characters.' );
		}
		foreach ( array( $buffer_before, $buffer_after ) as $buffer ) {
			if ( null !== $buffer && ( $buffer < 0 || $buffer > 240 ) ) {
				throw new InvalidArgumentException( 'Requirement buffers must be between 0 and 240 minutes.' );
			}
		}
		$this->buffer_before = $buffer_before;
		$this->buffer_after  = $buffer_after;

		$utc                  = new DateTimeZone( 'UTC' );
		$this->id             = $id;
		$this->phase_id       = $phase_id;
		$this->resource_id    = $resource_id;
		$this->capacity_units = $capacity_units;
		$this->continuity_key = $continuity_key;
		$this->created_at     = null === $created_at ? null : $created_at->setTimezone( $utc );
		$this->updated_at     = null === $updated_at ? null : $updated_at->setTimezone( $utc );
	}

	/** Build one requirement from a storage-neutral record. */
	public static function from_array( array $record ): self {
		return new self(
			isset( $record['id'] ) ? (int) $record['id'] : 0,
			isset( $record['reservation_phase_id'] ) ? (int) $record['reservation_phase_id'] : 0,
			isset( $record['resource_id'] ) ? (int) $record['resource_id'] : 0,
			isset( $record['capacity_units'] ) ? (int) $record['capacity_units'] : 1,
			isset( $record['continuity_key'] ) && '' !== (string) $record['continuity_key'] ? (string) $record['continuity_key'] : null,
			isset( $record['created_at'] ) ? self::date_time( $record['created_at'] ) : null,
			isset( $record['updated_at'] ) ? self::date_time( $record['updated_at'] ) : null,
			isset( $record['buffer_before_minutes'] ) ? (int) $record['buffer_before_minutes'] : null,
			isset( $record['buffer_after_minutes'] ) ? (int) $record['buffer_after_minutes'] : null
		);
	}

	/** Return a copy whose unset buffers take the resource's own buffers. */
	public function with_resource_buffers( int $buffer_before, int $buffer_after ): self {
		return new self(
			$this->id,
			$this->phase_id,
			$this->resource_id,
			$this->capacity_units,
			$this->continuity_key,
			$this->created_at,
			$this->updated_at,
			$this->buffer_before ?? $buffer_before,
			$this->buffer_after ?? $buffer_after
		);
	}

	public function buffer_before_minutes(): ?int {
		return $this->buffer_before;
	}

	public function buffer_after_minutes(): ?int {
		return $this->buffer_after;
	}

	public function id(): int {
		return $this->id;
	}

	public function phase_id(): int {
		return $this->phase_id;
	}

	public function resource_id(): int {
		return $this->resource_id;
	}

	public function capacity_units(): int {
		return $this->capacity_units;
	}

	public function continuity_key(): ?string {
		return $this->continuity_key;
	}

	public function to_array(): array {
		return array(
			'id'                    => $this->id,
			'reservation_phase_id'  => $this->phase_id,
			'resource_id'           => $this->resource_id,
			'capacity_units'        => $this->capacity_units,
			'continuity_key'        => $this->continuity_key,
			'buffer_before_minutes' => $this->buffer_before,
			'buffer_after_minutes'  => $this->buffer_after,
			'created_at'            => $this->created_at,
			'updated_at'            => $this->updated_at,
		);
	}

	private static function date_time( $value ): DateTimeImmutable {
		if ( $value instanceof DateTimeImmutable ) {
			return $value->setTimezone( new DateTimeZone( 'UTC' ) );
		}

		return new DateTimeImmutable( (string) $value, new DateTimeZone( 'UTC' ) );
	}
}
