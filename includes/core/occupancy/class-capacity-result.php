<?php
/**
 * Pure capacity-check result.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Occupancy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Carries the hard decision and enough context for later orchestration. */
final class CapacityResult {
	public const AVAILABLE = 'available';
	public const CONFLICT  = 'capacity_conflict';

	/** @var bool */
	private $available;

	/** @var int */
	private $resource_capacity;

	/** @var int */
	private $requested_units;

	/** @var int */
	private $available_units;

	/** @var ResourceAllocation[] */
	private $conflicts;

	/** Construct an immutable capacity result. */
	public function __construct( bool $available, int $resource_capacity, int $requested_units, int $available_units, array $conflicts = array() ) {
		$this->available         = $available;
		$this->resource_capacity = $resource_capacity;
		$this->requested_units   = $requested_units;
		$this->available_units   = max( 0, $available_units );
		$this->conflicts         = array_values( $conflicts );
	}

	/** Whether all candidate segments fit. */
	public function is_available(): bool {
		return $this->available;
	}

	/** Return the stable hard-capacity reason. */
	public function reason(): string {
		return $this->available ? self::AVAILABLE : self::CONFLICT;
	}

	/** Return total resource capacity. */
	public function resource_capacity(): int {
		return $this->resource_capacity;
	}

	/** Return requested candidate units. */
	public function requested_units(): int {
		return $this->requested_units;
	}

	/** Return the minimum free units observed across the candidate interval. */
	public function available_units(): int {
		return $this->available_units;
	}

	/** Return allocations participating in at least one overflowing segment. */
	public function conflicting_allocations(): array {
		return $this->conflicts;
	}
}
