<?php
/**
 * Read-only in-memory repositories over one preloaded day.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Application\Availability;

use DateTimeImmutable;
use LogicException;
use CNWSBooking\Contracts\AvailabilityRepositoryInterface;
use CNWSBooking\Contracts\ResourceAllocationRepositoryInterface;
use CNWSBooking\Contracts\ResourceRepositoryInterface;
use CNWSBooking\Contracts\ServiceDefinitionRepositoryInterface;
use CNWSBooking\Core\Occupancy\ResourceAllocation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Resources loaded once; lookups never reach the database. */
final class DaySnapshotResources implements ResourceRepositoryInterface {
	/** @var array<int,array> */ private $records = array();

	public function __construct( array $records ) {
		foreach ( $records as $record ) {
			$this->records[ (int) $record['id'] ] = $record;
		}
	}

	public function find( int $resource_id ): ?array {
		return $this->records[ $resource_id ] ?? null;
	}

	public function find_all(): array {
		return array_values( $this->records );
	}

	public function find_active(): array {
		return array_values(
			array_filter(
				$this->records,
				static function ( array $record ): bool {
					return ! empty( $record['active'] );
				}
			)
		);
	}

	public function find_active_by_type( string $resource_type ): array {
		return array_values(
			array_filter(
				$this->find_active(),
				static function ( array $record ) use ( $resource_type ): bool {
					return $resource_type === $record['type'];
				}
			)
		);
	}

	public function find_candidates( array $requirement ): array {
		return array_values(
			array_filter(
				$this->find_active(),
				static function ( array $record ) use ( $requirement ): bool {
					return ( ! isset( $requirement['resource_id'] ) || (int) $requirement['resource_id'] === (int) $record['id'] )
						&& ( ! isset( $requirement['type'] ) || (string) $requirement['type'] === $record['type'] )
						&& ( ! isset( $requirement['minimum_capacity'] ) || (int) $record['capacity'] >= (int) $requirement['minimum_capacity'] );
				}
			)
		);
	}
}

/** Opening hours, plans and blocks for the candidate resources, loaded once. */
final class DaySnapshotAvailability implements AvailabilityRepositoryInterface {
	/** @var string */ private $scope_key;
	/** @var array */ private $opening_hours;
	/** @var array<int,array> */ private $schedules;
	/** @var array<int,array> */ private $exceptions;

	public function __construct( string $scope_key, array $opening_hours, array $schedules, array $exceptions ) {
		$this->scope_key     = $scope_key;
		$this->opening_hours = $opening_hours;
		$this->schedules     = $schedules;
		$this->exceptions    = $exceptions;
	}

	public function get_general_opening_hours( string $scope_key = 'default' ): array {
		if ( $scope_key !== $this->scope_key ) {
			throw new LogicException( 'The day snapshot holds one availability scope.' );
		}
		return $this->opening_hours;
	}

	public function get_resource_availability( int $resource_id ): array {
		return $this->schedules[ $resource_id ] ?? array( 'follows_opening_hours' => true );
	}

	public function get_resource_availability_batch( array $resource_ids ): array {
		$result = array();
		foreach ( $resource_ids as $resource_id ) {
			$result[ (int) $resource_id ] = $this->get_resource_availability( (int) $resource_id );
		}
		return $result;
	}

	public function get_resource_schedule( int $resource_id, DateTimeImmutable $date ): array {
		throw new LogicException( 'The day snapshot resolves schedules through the factory.' );
	}

	public function get_resource_exceptions( int $resource_id, DateTimeImmutable $start, DateTimeImmutable $end ): array {
		$first = $start->format( 'Y-m-d' );
		$last  = $end->modify( '-1 second' )->format( 'Y-m-d' );
		return array_values(
			array_filter(
				$this->exceptions[ $resource_id ] ?? array(),
				static function ( array $exception ) use ( $first, $last ): bool {
					return $exception['date'] >= $first && $exception['date'] <= $last;
				}
			)
		);
	}

	public function get_resource_exceptions_batch( array $resource_ids, DateTimeImmutable $start, DateTimeImmutable $end ): array {
		$result = array();
		foreach ( $resource_ids as $resource_id ) {
			$result[ (int) $resource_id ] = $this->get_resource_exceptions( (int) $resource_id, $start, $end );
		}
		return $result;
	}

	public function get_used_capacity( int $resource_id, DateTimeImmutable $start, DateTimeImmutable $end, int $exclude_reservation_id = 0 ): int {
		return 0;
	}
}

/** Active allocations around the day, loaded once; this snapshot never writes. */
final class DaySnapshotAllocations implements ResourceAllocationRepositoryInterface {
	/** @var array<int,ResourceAllocation[]> */ private $by_resource = array();

	public function __construct( array $records ) {
		foreach ( $records as $record ) {
			$allocation                                        = ResourceAllocation::from_array( $record );
			$this->by_resource[ $allocation->resource_id() ][] = array( $allocation, $record );
		}
	}

	public function find_overlapping( int $resource_id, DateTimeImmutable $starts_at, DateTimeImmutable $ends_at, int $exclude_allocation_id = 0 ): array {
		$records = array();
		foreach ( $this->by_resource[ $resource_id ] ?? array() as $entry ) {
			list( $allocation, $record ) = $entry;
			if ( $allocation->id() !== $exclude_allocation_id && $allocation->blocked_starts_at() < $ends_at && $allocation->blocked_ends_at() > $starts_at ) {
				$records[] = $record;
			}
		}
		return $records;
	}

	/** @return int Number of allocations of one resource that start on the local date. */
	public function count_on( int $resource_id, string $date, \DateTimeZone $timezone ): int {
		$count = 0;
		foreach ( $this->by_resource[ $resource_id ] ?? array() as $entry ) {
			if ( $entry[0]->starts_at()->setTimezone( $timezone )->format( 'Y-m-d' ) === $date ) {
				++$count;
			}
		}
		return $count;
	}

	public function find( int $allocation_id ): ?array {
		throw new LogicException( 'Not available in a day snapshot.' );
	}

	public function find_by_source( string $source_type, string $source_key ): ?array {
		throw new LogicException( 'Not available in a day snapshot.' );
	}

	public function find_active_in_range( DateTimeImmutable $starts_at, DateTimeImmutable $ends_at, array $resource_ids = array() ): array {
		throw new LogicException( 'Not available in a day snapshot.' );
	}

	public function create( array $allocation ): int {
		throw new LogicException( 'A day snapshot never writes.' );
	}

	public function update( int $allocation_id, array $allocation ): bool {
		throw new LogicException( 'A day snapshot never writes.' );
	}

	public function release_by_source( string $source_type, string $source_key ): bool {
		throw new LogicException( 'A day snapshot never writes.' );
	}
}

/** One definition aggregate, loaded once. */
final class DaySnapshotDefinitions implements ServiceDefinitionRepositoryInterface {
	/** @var array */ private $aggregate;

	public function __construct( array $aggregate ) {
		$this->aggregate = $aggregate;
	}

	public function get_aggregate( int $definition_id ): ?array {
		return (int) $this->aggregate['id'] === $definition_id ? $this->aggregate : null;
	}

	public function find( int $definition_id ): ?array {
		throw new LogicException( 'Not available in a day snapshot.' );
	}

	public function find_active(): array {
		throw new LogicException( 'Not available in a day snapshot.' );
	}

	public function get_phase_templates( int $definition_id ): array {
		throw new LogicException( 'Not available in a day snapshot.' );
	}

	public function get_phase_requirements( int $phase_template_id ): array {
		throw new LogicException( 'Not available in a day snapshot.' );
	}

	public function save_aggregate( array $aggregate ): int {
		throw new LogicException( 'A day snapshot never writes.' );
	}

	public function deactivate( int $definition_id ): bool {
		throw new LogicException( 'A day snapshot never writes.' );
	}

	public function delete_aggregate( int $definition_id ): void {
		throw new LogicException( 'A day snapshot never writes.' );
	}
}
