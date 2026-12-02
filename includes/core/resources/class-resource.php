<?php
/**
 * Generic bookable resource.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Resources;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Describes one independently allocatable resource without consumer context.
 */
final class Resource {
	public const MAX_BUFFER_MINUTES   = 240;
	public const MIN_DURATION_PERCENT = 50;
	public const MAX_DURATION_PERCENT = 300;
	public const SLOT_INTERVALS       = array( 5, 10, 15, 20, 30, 45, 60 );

	/** @var int */
	private $id;

	/** @var string */
	private $name;

	/** @var string */
	private $type;

	/** @var bool */
	private $active;

	/** @var int */
	private $capacity;

	/** @var int */
	private $buffer_before;

	/** @var int */
	private $buffer_after;

	/** @var int */
	private $duration_percent;

	/** @var int */
	private $slot_interval;

	/**
	 * @param int    $id Resource identifier.
	 * @param string $name Human-readable resource name.
	 * @param string $type Generic resource type identifier.
	 * @param bool   $active Whether the resource may participate in allocation.
	 * @param int    $capacity Simultaneous allocation capacity.
	 * @param int    $buffer_before Minutes the resource is blocked before each booking.
	 * @param int    $buffer_after Minutes the resource is blocked after each booking.
	 */
	public function __construct( int $id, string $name, string $type, bool $active = true, int $capacity = 1, int $buffer_before = 0, int $buffer_after = 0, int $duration_percent = 100, int $slot_interval = 0 ) {
		$name = trim( $name );
		$type = trim( $type );

		if ( $id < 1 ) {
			throw new InvalidArgumentException( 'A resource ID must be a positive integer.' );
		}
		if ( '' === $name ) {
			throw new InvalidArgumentException( 'A resource name is required.' );
		}
		if ( '' === $type || 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $type ) ) {
			throw new InvalidArgumentException( 'A resource type must be a lowercase identifier.' );
		}
		if ( $capacity < 1 ) {
			throw new InvalidArgumentException( 'Resource capacity must be at least one.' );
		}
		if ( $buffer_before < 0 || $buffer_after < 0 || $buffer_before > self::MAX_BUFFER_MINUTES || $buffer_after > self::MAX_BUFFER_MINUTES ) {
			throw new InvalidArgumentException( 'Resource buffers must be between 0 and 240 minutes.' );
		}
		if ( $duration_percent < self::MIN_DURATION_PERCENT || $duration_percent > self::MAX_DURATION_PERCENT ) {
			throw new InvalidArgumentException( 'Resource tempo must be between 50 and 300 percent.' );
		}
		if ( 0 !== $slot_interval && ! in_array( $slot_interval, self::SLOT_INTERVALS, true ) ) {
			throw new InvalidArgumentException( 'The resource start interval is not supported.' );
		}

		$this->id               = $id;
		$this->name             = $name;
		$this->type             = $type;
		$this->active           = $active;
		$this->capacity         = $capacity;
		$this->buffer_before    = $buffer_before;
		$this->buffer_after     = $buffer_after;
		$this->duration_percent = $duration_percent;
		$this->slot_interval    = $slot_interval;
	}

	/** Build a resource from one storage-neutral repository record. */
	public static function from_array( array $record ): self {
		if ( ! array_key_exists( 'id', $record ) || ! array_key_exists( 'name', $record ) || ! array_key_exists( 'type', $record ) ) {
			throw new InvalidArgumentException( 'Resource records require id, name, and type.' );
		}

		$active = array_key_exists( 'active', $record ) ? (bool) $record['active'] : 'inactive' !== ( $record['status'] ?? 'active' );

		return new self(
			(int) $record['id'],
			(string) $record['name'],
			(string) $record['type'],
			$active,
			array_key_exists( 'capacity', $record ) ? (int) $record['capacity'] : 1,
			(int) ( $record['buffer_before_minutes'] ?? 0 ),
			(int) ( $record['buffer_after_minutes'] ?? 0 ),
			(int) ( $record['duration_percent'] ?? 100 ),
			(int) ( $record['slot_interval_minutes'] ?? 0 )
		);
	}

	/** Return the repository identifier. */
	public function id(): int {
		return $this->id;
	}

	/** Return the display name. */
	public function name(): string {
		return $this->name;
	}

	/** Return the generic type identifier. */
	public function type(): string {
		return $this->type;
	}

	/** Whether the resource is active. */
	public function is_active(): bool {
		return $this->active;
	}

	/** Return simultaneous allocation capacity. */
	public function capacity(): int {
		return $this->capacity;
	}

	/** Minutes blocked before each booking, for preparation. */
	public function buffer_before_minutes(): int {
		return $this->buffer_before;
	}

	/** Minutes blocked after each booking, for cleaning or turnover. */
	public function buffer_after_minutes(): int {
		return $this->buffer_after;
	}

	/** How long this resource takes compared with the template, for example 125 for a quarter longer. */
	public function duration_percent(): int {
		return $this->duration_percent;
	}

	/** Own start interval in minutes, or 0 to use the service or scope interval. */
	public function slot_interval_minutes(): int {
		return $this->slot_interval;
	}

	/** Return the storage-neutral resource fields. */
	public function to_array(): array {
		return array(
			'id'                    => $this->id,
			'name'                  => $this->name,
			'type'                  => $this->type,
			'active'                => $this->active,
			'capacity'              => $this->capacity,
			'buffer_before_minutes' => $this->buffer_before,
			'buffer_after_minutes'  => $this->buffer_after,
			'duration_percent'      => $this->duration_percent,
			'slot_interval_minutes' => $this->slot_interval,
		);
	}
}
