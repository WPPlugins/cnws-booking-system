<?php
/**
 * Atomic resource allocation use case.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Application\Occupancy;

use RuntimeException;
use CNWSBooking\Contracts\ResourceAllocationRepositoryInterface;
use CNWSBooking\Contracts\ResourceLockManagerInterface;
use CNWSBooking\Contracts\ResourceRepositoryInterface;
use CNWSBooking\Contracts\TransactionManagerInterface;
use CNWSBooking\Core\Occupancy\AllocationOperationResult;
use CNWSBooking\Core\Occupancy\CapacityService;
use CNWSBooking\Core\Occupancy\ResourceAllocation;
use CNWSBooking\Core\Resources\Resource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Revalidates hard capacity after acquiring a resource-scoped lock. */
final class AtomicAllocationService {
	/** @var ResourceRepositoryInterface */
	private $resources;

	/** @var ResourceAllocationRepositoryInterface */
	private $allocations;

	/** @var ResourceLockManagerInterface */
	private $locks;

	/** @var TransactionManagerInterface */
	private $transactions;

	/** @var CapacityService */
	private $capacity;

	/** Construct the atomic allocation boundary. */
	public function __construct( ResourceRepositoryInterface $resources, ResourceAllocationRepositoryInterface $allocations, ResourceLockManagerInterface $locks, TransactionManagerInterface $transactions, CapacityService $capacity ) {
		$this->resources    = $resources;
		$this->allocations  = $allocations;
		$this->locks        = $locks;
		$this->transactions = $transactions;
		$this->capacity     = $capacity;
	}

	/** Create or replace one source allocation under a post-lock capacity check. */
	public function save( array $allocation, int $lock_timeout_seconds = 5 ): AllocationOperationResult {
		$candidate       = ResourceAllocation::from_array( $allocation );
		$resource_record = $this->resources->find( $candidate->resource_id() );
		if ( null === $resource_record ) {
			return new AllocationOperationResult( AllocationOperationResult::RESOURCE_NOT_FOUND );
		}
		$resource = Resource::from_array( $resource_record );
		if ( ! $resource->is_active() ) {
			return new AllocationOperationResult( AllocationOperationResult::RESOURCE_INACTIVE );
		}
		if ( ! $this->locks->acquire( array( $resource->id() ), $lock_timeout_seconds ) ) {
			return new AllocationOperationResult( AllocationOperationResult::LOCK_UNAVAILABLE );
		}

		try {
			$this->transactions->begin();
			$fresh_resource_record = $this->resources->find( $candidate->resource_id() );
			if ( null === $fresh_resource_record ) {
				$this->transactions->rollback();
				return new AllocationOperationResult( AllocationOperationResult::RESOURCE_NOT_FOUND );
			}
			$resource = Resource::from_array( $fresh_resource_record );
			if ( ! $resource->is_active() ) {
				$this->transactions->rollback();
				return new AllocationOperationResult( AllocationOperationResult::RESOURCE_INACTIVE );
			}
			$existing_record = $this->allocations->find_by_source( $candidate->source()->type(), $candidate->source()->key() );
			$existing        = null === $existing_record ? null : ResourceAllocation::from_array( $existing_record );
			if ( null !== $existing && $existing->resource_id() !== $candidate->resource_id() ) {
				throw new RuntimeException( 'Moving an allocation between resources requires a future multi-resource command.' );
			}
			if ( null !== $existing && $existing->same_definition( $candidate ) ) {
				$this->transactions->commit();
				return new AllocationOperationResult( AllocationOperationResult::UNCHANGED, $existing->id() );
			}

			$exclude_id = null === $existing ? 0 : $existing->id();
			$records    = $this->allocations->find_overlapping( $resource->id(), $candidate->blocked_starts_at(), $candidate->blocked_ends_at(), $exclude_id );
			$models     = array_map( array( ResourceAllocation::class, 'from_array' ), $records );
			$capacity   = $this->capacity->check( $resource->capacity(), $candidate, $models, $exclude_id, $candidate->source() );
			if ( ! $capacity->is_available() ) {
				$this->transactions->rollback();
				return new AllocationOperationResult( AllocationOperationResult::CAPACITY_CONFLICT, $exclude_id, $capacity );
			}

			if ( null === $existing ) {
				$allocation_id = $this->allocations->create( $candidate->to_array() );
				$status        = AllocationOperationResult::ALLOCATED;
			} else {
				$this->allocations->update( $existing->id(), $candidate->to_array() );
				$allocation_id = $existing->id();
				$status        = AllocationOperationResult::UPDATED;
			}
			$this->transactions->commit();

			return new AllocationOperationResult( $status, $allocation_id, $capacity );
		} catch ( \Throwable $throwable ) {
			$this->transactions->rollback();
			throw $throwable;
		} finally {
			$this->locks->release( array( $resource->id() ) );
		}
	}

	/** Release one allocation atomically while retaining its audit row. */
	public function release( string $source_type, string $source_key, int $lock_timeout_seconds = 5 ): bool {
		$record = $this->allocations->find_by_source( $source_type, $source_key );
		if ( null === $record ) {
			return false;
		}
		$allocation = ResourceAllocation::from_array( $record );
		if ( ! $this->locks->acquire( array( $allocation->resource_id() ), $lock_timeout_seconds ) ) {
			return false;
		}

		try {
			$this->transactions->begin();
			$fresh = $this->allocations->find_by_source( $source_type, $source_key );
			if ( null === $fresh ) {
				$this->transactions->rollback();
				return false;
			}
			if ( ResourceAllocation::STATUS_RELEASED === (string) $fresh['status'] ) {
				$this->transactions->commit();
				return true;
			}
			$released = $this->allocations->release_by_source( $source_type, $source_key );
			$this->transactions->commit();

			return $released;
		} catch ( \Throwable $throwable ) {
			$this->transactions->rollback();
			throw $throwable;
		} finally {
			$this->locks->release( array( $allocation->resource_id() ) );
		}
	}
}
