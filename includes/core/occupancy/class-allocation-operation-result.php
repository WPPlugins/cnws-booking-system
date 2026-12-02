<?php
/**
 * Atomic allocation operation result.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Occupancy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Describes a persistence outcome without introducing booking vocabulary. */
final class AllocationOperationResult {
	public const ALLOCATED          = 'allocated';
	public const UPDATED            = 'updated';
	public const UNCHANGED          = 'unchanged';
	public const CAPACITY_CONFLICT  = 'capacity_conflict';
	public const RESOURCE_INACTIVE  = 'resource_inactive';
	public const RESOURCE_NOT_FOUND = 'resource_not_found';
	public const LOCK_UNAVAILABLE   = 'lock_unavailable';

	/** @var string */
	private $status;

	/** @var int */
	private $allocation_id;

	/** @var CapacityResult|null */
	private $capacity_result;

	/** Construct one immutable operation result. */
	public function __construct( string $status, int $allocation_id = 0, ?CapacityResult $capacity_result = null ) {
		$this->status          = $status;
		$this->allocation_id   = max( 0, $allocation_id );
		$this->capacity_result = $capacity_result;
	}

	/** Return the stable operation outcome. */
	public function status(): string {
		return $this->status;
	}

	/** Whether the requested allocation is now active in the ledger. */
	public function succeeded(): bool {
		return in_array( $this->status, array( self::ALLOCATED, self::UPDATED, self::UNCHANGED ), true );
	}

	/** Return the persisted allocation ID when successful. */
	public function allocation_id(): int {
		return $this->allocation_id;
	}

	/** Return hard-capacity detail when a capacity check ran. */
	public function capacity_result(): ?CapacityResult {
		return $this->capacity_result;
	}
}
