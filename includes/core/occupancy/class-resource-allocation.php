<?php
/**
 * Concrete resource occupancy allocation.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Occupancy;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Represents one capacity-consuming half-open UTC interval. */
final class ResourceAllocation {
	public const STATUS_ACTIVE      = 'active';
	public const STATUS_RELEASED    = 'released';
	public const MAX_BUFFER_MINUTES = 240;

	/** @var int */
	private $id;

	/** @var int */
	private $resource_id;

	/** @var AllocationSourceIdentity */
	private $source;

	/** @var DateTimeImmutable */
	private $starts_at;

	/** @var DateTimeImmutable */
	private $ends_at;

	/** @var int */
	private $capacity_units;

	/** @var string */
	private $status;

	/** @var DateTimeImmutable|null */
	private $created_at;

	/** @var DateTimeImmutable|null */
	private $updated_at;

	/** @var int */
	private $buffer_before;

	/** @var int */
	private $buffer_after;

	/**
	 * Construct one validated allocation; ID zero denotes an unpersisted candidate.
	 *
	 * Buffers widen only the interval that blocks capacity; the booked interval stays exact.
	 */
	public function __construct( int $id, int $resource_id, AllocationSourceIdentity $source, DateTimeImmutable $starts_at, DateTimeImmutable $ends_at, int $capacity_units = 1, string $status = self::STATUS_ACTIVE, ?DateTimeImmutable $created_at = null, ?DateTimeImmutable $updated_at = null, int $buffer_before = 0, int $buffer_after = 0 ) {
		$utc       = new DateTimeZone( 'UTC' );
		$starts_at = $starts_at->setTimezone( $utc );
		$ends_at   = $ends_at->setTimezone( $utc );
		if ( $id < 0 || $resource_id < 1 ) {
			throw new InvalidArgumentException( 'Allocation and resource IDs must be valid integers.' );
		}
		if ( $ends_at <= $starts_at ) {
			throw new InvalidArgumentException( 'Allocation end must be later than its start.' );
		}
		if ( $capacity_units < 1 ) {
			throw new InvalidArgumentException( 'Allocation capacity units must be at least one.' );
		}
		if ( ! in_array( $status, array( self::STATUS_ACTIVE, self::STATUS_RELEASED ), true ) ) {
			throw new InvalidArgumentException( 'Allocation status is invalid.' );
		}
		if ( $buffer_before < 0 || $buffer_after < 0 || $buffer_before > self::MAX_BUFFER_MINUTES || $buffer_after > self::MAX_BUFFER_MINUTES ) {
			throw new InvalidArgumentException( 'Allocation buffers must be between 0 and 240 minutes.' );
		}

		$this->id             = $id;
		$this->resource_id    = $resource_id;
		$this->source         = $source;
		$this->starts_at      = $starts_at;
		$this->ends_at        = $ends_at;
		$this->capacity_units = $capacity_units;
		$this->status         = $status;
		$this->created_at     = null === $created_at ? null : $created_at->setTimezone( $utc );
		$this->updated_at     = null === $updated_at ? null : $updated_at->setTimezone( $utc );
		$this->buffer_before  = $buffer_before;
		$this->buffer_after   = $buffer_after;
	}

	/** Build a model from a storage-neutral record. */
	public static function from_array( array $record ): self {
		foreach ( array( 'resource_id', 'source_type', 'source_key', 'starts_at', 'ends_at' ) as $required ) {
			if ( ! array_key_exists( $required, $record ) ) {
				throw new InvalidArgumentException( 'Allocation records require resource, source, start, and end values.' );
			}
		}

		return new self(
			isset( $record['id'] ) ? (int) $record['id'] : 0,
			(int) $record['resource_id'],
			new AllocationSourceIdentity( (string) $record['source_type'], (string) $record['source_key'] ),
			self::date_time( $record['starts_at'] ),
			self::date_time( $record['ends_at'] ),
			isset( $record['capacity_units'] ) ? (int) $record['capacity_units'] : 1,
			isset( $record['status'] ) ? (string) $record['status'] : self::STATUS_ACTIVE,
			isset( $record['created_at'] ) ? self::date_time( $record['created_at'] ) : null,
			isset( $record['updated_at'] ) ? self::date_time( $record['updated_at'] ) : null,
			(int) ( $record['buffer_before_minutes'] ?? 0 ),
			(int) ( $record['buffer_after_minutes'] ?? 0 )
		);
	}

	/** Return the ledger identifier, or zero before persistence. */
	public function id(): int {
		return $this->id;
	}

	/** Return the allocated resource ID. */
	public function resource_id(): int {
		return $this->resource_id;
	}

	/** Return the producer-owned source identity. */
	public function source(): AllocationSourceIdentity {
		return $this->source;
	}

	/** Return the inclusive UTC start instant. */
	public function starts_at(): DateTimeImmutable {
		return $this->starts_at;
	}

	/** Return the exclusive UTC end instant. */
	public function ends_at(): DateTimeImmutable {
		return $this->ends_at;
	}

	/** Return consumed capacity units. */
	public function capacity_units(): int {
		return $this->capacity_units;
	}

	/** Return the minimal audit status. */
	public function status(): string {
		return $this->status;
	}

	/** Return the persisted creation instant when available. */
	public function created_at(): ?DateTimeImmutable {
		return $this->created_at;
	}

	/** Return the persisted update instant when available. */
	public function updated_at(): ?DateTimeImmutable {
		return $this->updated_at;
	}

	/** Whether this allocation currently consumes capacity. */
	public function is_active(): bool {
		return self::STATUS_ACTIVE === $this->status;
	}

	/** Return the preparation minutes blocked before the booked interval. */
	public function buffer_before_minutes(): int {
		return $this->buffer_before;
	}

	/** Return the turnover minutes blocked after the booked interval. */
	public function buffer_after_minutes(): int {
		return $this->buffer_after;
	}

	/** Return the first instant this allocation blocks capacity. */
	public function blocked_starts_at(): DateTimeImmutable {
		return $this->starts_at->modify( '-' . $this->buffer_before . ' minutes' );
	}

	/** Return the instant after which this allocation stops blocking capacity. */
	public function blocked_ends_at(): DateTimeImmutable {
		return $this->ends_at->modify( '+' . $this->buffer_after . ' minutes' );
	}

	/** Whether this allocation's blocked interval, buffers included, intersects another half-open interval. */
	public function overlaps( DateTimeImmutable $starts_at, DateTimeImmutable $ends_at ): bool {
		return $this->blocked_starts_at() < $ends_at && $this->blocked_ends_at() > $starts_at;
	}

	/** Whether a repeated source command has the same effective definition. */
	public function same_definition( self $other ): bool {
		return $this->resource_id === $other->resource_id
			&& $this->source->equals( $other->source )
			&& $this->starts_at == $other->starts_at // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Compares DateTime instants.
			&& $this->ends_at == $other->ends_at // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Compares DateTime instants.
			&& $this->capacity_units === $other->capacity_units
			&& $this->status === $other->status
			&& $this->buffer_before === $other->buffer_before
			&& $this->buffer_after === $other->buffer_after;
	}

	/** Return the storage-neutral allocation fields. */
	public function to_array(): array {
		return array(
			'id'                    => $this->id,
			'resource_id'           => $this->resource_id,
			'source_type'           => $this->source->type(),
			'source_key'            => $this->source->key(),
			'starts_at'             => $this->starts_at,
			'ends_at'               => $this->ends_at,
			'capacity_units'        => $this->capacity_units,
			'status'                => $this->status,
			'created_at'            => $this->created_at,
			'updated_at'            => $this->updated_at,
			'buffer_before_minutes' => $this->buffer_before,
			'buffer_after_minutes'  => $this->buffer_after,
		);
	}

	/** Normalize a date-time value to an immutable UTC instant. */
	private static function date_time( $value ): DateTimeImmutable {
		if ( $value instanceof DateTimeImmutable ) {
			return $value->setTimezone( new DateTimeZone( 'UTC' ) );
		}
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			throw new InvalidArgumentException( 'Allocation date-times must be immutable values or UTC strings.' );
		}

		return new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
	}
}
