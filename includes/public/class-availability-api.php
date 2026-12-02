<?php
/** Public scoped availability API. @package CNWSBooking */

namespace CNWSBooking\PublicApi;

use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;
use CNWSBooking\Infrastructure\WordPress\NativeServiceFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Stable commands and queries for opening hours, schedules, exceptions, and resolution. */
final class AvailabilityApi {
	public const MAX_BATCH_RESOURCES = 200;
	public const MAX_BATCH_DAYS      = 62;

	/** @var NativeServiceFactory */ private $factory;

	public function __construct( NativeServiceFactory $factory ) {
		$this->factory = $factory;
	}

	public function get_general_opening_hours( string $scope_key = 'default' ): Result {
		if ( ! $this->valid_scope( $scope_key ) ) {
			return $this->invalid_scope( $scope_key );
		}
		return Result::success( 'opening_hours_found', $this->factory->availability()->get_general_opening_hours( $scope_key ), '', array( 'scope_key' => $scope_key ) );
	}

	public function set_general_opening_hours( string $scope_key, array $definition ): Result {
		if ( ! $this->valid_scope( $scope_key ) ) {
			return $this->invalid_scope( $scope_key );
		}
		try {
			$this->factory->availability()->replace_general_opening_hours( $definition, $scope_key );
			return Result::success( 'opening_hours_saved', $this->factory->availability()->get_general_opening_hours( $scope_key ), '', array( 'scope_key' => $scope_key ) );
		} catch ( InvalidArgumentException $error ) {
			return Result::error( 'invalid_opening_hours', __( 'The opening-hours payload is invalid.', 'cnws-booking-system' ), array( 'scope_key' => $scope_key ) );
		} catch ( Throwable $error ) {
			return Result::error( 'availability_write_failed', __( 'The opening hours could not be saved.', 'cnws-booking-system' ), array( 'scope_key' => $scope_key ) );
		}
	}

	public function get_resource_schedule( int $resource_id ): Result {
		if ( $resource_id < 1 || null === $this->factory->resources()->find( $resource_id ) ) {
			return $this->resource_not_found( $resource_id );
		}
		return Result::success( 'resource_schedule_found', $this->factory->availability()->get_resource_availability( $resource_id ) );
	}

	/** Return plans for many resources in one read; resources without their own plan have `follows_opening_hours`. */
	public function get_resource_schedules( array $resource_ids ): Result {
		$resource_ids = $this->batch_ids( $resource_ids );
		if ( null === $resource_ids ) {
			return Result::error( 'invalid_resource_ids', __( 'Too many or invalid resources were requested.', 'cnws-booking-system' ) );
		}

		return Result::success( 'resource_schedules_found', $this->factory->availability()->get_resource_availability_batch( $resource_ids ) );
	}

	public function set_resource_schedule( int $resource_id, array $definition ): Result {
		if ( $resource_id < 1 || null === $this->factory->resources()->find( $resource_id ) ) {
			return $this->resource_not_found( $resource_id );
		}
		try {
			$this->factory->availability()->replace_resource_availability( $resource_id, $definition );
			return Result::success( 'resource_schedule_saved', $this->factory->availability()->get_resource_availability( $resource_id ) );
		} catch ( InvalidArgumentException $error ) {
			return Result::error( 'invalid_resource_schedule', __( 'The resource schedule payload is invalid.', 'cnws-booking-system' ), array( 'resource_id' => $resource_id ) );
		} catch ( Throwable $error ) {
			return Result::error( 'availability_write_failed', __( 'The resource schedule could not be saved.', 'cnws-booking-system' ), array( 'resource_id' => $resource_id ) );
		}
	}

	public function resolve_date( int $resource_id, string $date, string $scope_key = 'default' ): Result {
		if ( ! $this->valid_scope( $scope_key ) ) {
			return $this->invalid_scope( $scope_key );
		}
		if ( $resource_id < 1 || null === $this->factory->resources()->find( $resource_id ) ) {
			return $this->resource_not_found( $resource_id );
		}
		try {
			$result = $this->factory->resource_availability()->resolve( $resource_id, new DateTimeImmutable( $date, wp_timezone() ), $scope_key );
			return Result::success(
				'availability_resolved',
				array(
					'available' => $result->is_available(),
					'reason'    => $result->reason(),
					'intervals' => $result->intervals()->to_array(),
				),
				'',
				array(
					'resource_id' => $resource_id,
					'scope_key'   => $scope_key,
					'date'        => $date,
				)
			);
		} catch ( Throwable $error ) {
			return Result::error( 'invalid_date', __( 'The availability date is invalid.', 'cnws-booking-system' ), array( 'date' => $date ) );
		}
	}

	public function resolve_range( int $resource_id, string $starts_on, string $ends_on, string $scope_key = 'default' ): Result {
		if ( ! $this->valid_scope( $scope_key ) ) {
			return $this->invalid_scope( $scope_key );
		}
		try {
			$start = new DateTimeImmutable( $starts_on, wp_timezone() );
			$end   = new DateTimeImmutable( $ends_on, wp_timezone() );
			$start = $start->setTime( 0, 0 );
			$end   = $end->setTime( 0, 0 );
			if ( $end < $start ) {
				throw new InvalidArgumentException( 'Range end precedes start.' );
			}
			if ( (int) $start->diff( $end )->format( '%a' ) > 366 ) {
				throw new InvalidArgumentException( 'Range exceeds the public bound.' );
			}
			if ( $resource_id < 1 || null === $this->factory->resources()->find( $resource_id ) ) {
				return $this->resource_not_found( $resource_id );
			}
			$days = array();
			for ( $cursor = $start; $cursor <= $end; $cursor = $cursor->modify( '+1 day' ) ) {
				$result = $this->factory->resource_availability()->resolve( $resource_id, $cursor, $scope_key );
				$days[] = array(
					'date'      => $cursor->format( 'Y-m-d' ),
					'available' => $result->is_available(),
					'reason'    => $result->reason(),
					'intervals' => $result->intervals()->to_array(),
				);
			}
			return Result::success(
				'availability_range_resolved',
				$days,
				'',
				array(
					'resource_id' => $resource_id,
					'scope_key'   => $scope_key,
				)
			);
		} catch ( Throwable $error ) {
			return Result::error( 'invalid_range', __( 'The availability range is invalid.', 'cnws-booking-system' ) );
		}
	}

	/** Resolve many resources over at most 62 days, such as one month view, with bounded reads. */
	public function resolve_range_many( array $resource_ids, string $starts_on, string $ends_on, string $scope_key = 'default' ): Result {
		if ( ! $this->valid_scope( $scope_key ) ) {
			return $this->invalid_scope( $scope_key );
		}
		$resource_ids = $this->batch_ids( $resource_ids );
		if ( null === $resource_ids ) {
			return Result::error( 'invalid_resource_ids', __( 'Too many or invalid resources were requested.', 'cnws-booking-system' ) );
		}
		try {
			$start = ( new DateTimeImmutable( $starts_on, wp_timezone() ) )->setTime( 0, 0 );
			$end   = ( new DateTimeImmutable( $ends_on, wp_timezone() ) )->setTime( 0, 0 );
			if ( $end < $start || (int) $start->diff( $end )->format( '%a' ) >= self::MAX_BATCH_DAYS ) {
				throw new InvalidArgumentException( 'Batch range is outside the public bound.' );
			}
			$resolved = $this->factory->resource_availability()->resolve_range_many( $resource_ids, $start, $end, $scope_key );
		} catch ( Throwable $error ) {
			return Result::error( 'invalid_range', __( 'The availability range is invalid.', 'cnws-booking-system' ) );
		}
		$data = array();
		foreach ( $resolved as $resource_id => $days ) {
			foreach ( $days as $date => $result ) {
				$data[ $resource_id ][] = array(
					'date'      => $date,
					'available' => $result->is_available(),
					'reason'    => $result->reason(),
					'intervals' => $result->intervals()->to_array(),
				);
			}
		}

		return Result::success( 'availability_ranges_resolved', $data, '', array( 'scope_key' => $scope_key ) );
	}

	/** List exceptions for many resources in one read; unknown resources return an empty list. */
	public function list_exceptions_many( array $resource_ids, string $starts_at, string $ends_at ): Result {
		$resource_ids = $this->batch_ids( $resource_ids );
		if ( null === $resource_ids ) {
			return Result::error( 'invalid_resource_ids', __( 'Too many or invalid resources were requested.', 'cnws-booking-system' ) );
		}
		try {
			$start = new DateTimeImmutable( $starts_at, wp_timezone() );
			$end   = new DateTimeImmutable( $ends_at, wp_timezone() );
			if ( $end <= $start || (int) $start->diff( $end )->format( '%a' ) > self::MAX_BATCH_DAYS ) {
				throw new InvalidArgumentException( 'Exception query range is invalid.' );
			}
			return Result::success( 'exceptions_listed', $this->factory->availability()->get_resource_exceptions_batch( $resource_ids, $start, $end ) );
		} catch ( Throwable $error ) {
			return Result::error( 'invalid_range', __( 'The exception query range is invalid.', 'cnws-booking-system' ) );
		}
	}

	/**
	 * Free start times for one service definition on one day.
	 *
	 * `$candidates` lists the allowed resources per requirement as [phase_sequence][requirement_key] => IDs in the
	 * module's order. Options: availability_scope, party_size, preferred_resource_ids (tried first, such as the
	 * customer's usual practitioner), balance_resource_types (least busy first for these types) and limit.
	 * Each slot carries the assignments that passed the ordinary preflight; creating the booking checks again.
	 */
	public function find_slots( int $definition_id, string $date, array $candidates, array $options = array() ): Result {
		$scope_key = (string) ( $options['availability_scope'] ?? 'default' );
		if ( ! $this->valid_scope( $scope_key ) ) {
			return $this->invalid_scope( $scope_key );
		}
		$total = 0;
		foreach ( $candidates as $requirements ) {
			foreach ( is_array( $requirements ) ? $requirements : array() as $ids ) {
				$total += is_array( $ids ) ? count( $ids ) : 1;
			}
		}
		if ( $definition_id < 1 || empty( $candidates ) || $total > self::MAX_BATCH_RESOURCES ) {
			return Result::error( 'invalid_slot_query', __( 'The free time search is invalid.', 'cnws-booking-system' ) );
		}
		try {
			$found = $this->factory->slot_finder()->find(
				$definition_id,
				$date,
				$candidates,
				array(
					'scope'                  => $scope_key,
					'party_size'             => (int) ( $options['party_size'] ?? 1 ),
					'preferred_resource_ids' => array_map( 'intval', (array) ( $options['preferred_resource_ids'] ?? array() ) ),
					'balance_resource_types' => array_map( 'sanitize_key', (array) ( $options['balance_resource_types'] ?? array() ) ),
					'limit'                  => (int) ( $options['limit'] ?? 96 ),
				)
			);
		} catch ( InvalidArgumentException $error ) {
			return Result::error(
				'invalid_slot_query',
				__( 'The free time search is invalid.', 'cnws-booking-system' ),
				array(
					'definition_id' => $definition_id,
					'date'          => $date,
				)
			);
		} catch ( Throwable $error ) {
			return Result::error( 'slot_search_failed', __( 'Free times could not be found.', 'cnws-booking-system' ), array( 'definition_id' => $definition_id ) );
		}

		return Result::success(
			'slots_found',
			$found['slots'],
			'',
			array(
				'date'      => $date,
				'truncated' => $found['truncated'],
				'scope_key' => $scope_key,
			)
		);
	}

	public function create_exception( array $exception ): Result {
		$resource_id = (int) ( $exception['resource_id'] ?? 0 );
		if ( $resource_id < 1 || null === $this->factory->resources()->find( $resource_id ) ) {
			return $this->resource_not_found( $resource_id );
		}
		try {
			$id = $this->factory->availability()->save_exception( $exception );
			return Result::success( 'exception_created', array( 'exception_id' => $id ) );
		} catch ( InvalidArgumentException $error ) {
			return Result::error( 'invalid_exception', __( 'The availability exception payload is invalid.', 'cnws-booking-system' ) );
		} catch ( Throwable $error ) {
			return Result::error( 'availability_write_failed', __( 'The availability exception could not be created.', 'cnws-booking-system' ) );
		}
	}

	public function update_exception( int $exception_id, array $exception ): Result {
		$resource_id = (int) ( $exception['resource_id'] ?? 0 );
		if ( $resource_id < 1 || null === $this->factory->resources()->find( $resource_id ) ) {
			return $this->resource_not_found( $resource_id );
		}
		try {
			if ( ! $this->factory->availability()->update_exception( $exception_id, $exception ) ) {
				return Result::error( 'exception_not_found', __( 'The availability exception could not be found.', 'cnws-booking-system' ), array( 'exception_id' => $exception_id ) );
			}
			return Result::success( 'exception_updated', array( 'exception_id' => $exception_id ) );
		} catch ( InvalidArgumentException $error ) {
			return Result::error( 'invalid_exception', __( 'The availability exception payload is invalid.', 'cnws-booking-system' ), array( 'exception_id' => $exception_id ) );
		} catch ( Throwable $error ) {
			return Result::error( 'availability_write_failed', __( 'The availability exception could not be updated.', 'cnws-booking-system' ), array( 'exception_id' => $exception_id ) );
		}
	}

	public function remove_exception( int $resource_id, int $exception_id ): Result {
		if ( ! $this->factory->availability()->remove_exception( $resource_id, $exception_id ) ) {
			return Result::error(
				'exception_not_found',
				__( 'The availability exception could not be found.', 'cnws-booking-system' ),
				array(
					'resource_id'  => $resource_id,
					'exception_id' => $exception_id,
				)
			);
		}

		return Result::success( 'exception_removed', array( 'exception_id' => $exception_id ) );
	}

	public function list_exceptions( int $resource_id, string $starts_at, string $ends_at ): Result {
		if ( $resource_id < 1 || null === $this->factory->resources()->find( $resource_id ) ) {
			return $this->resource_not_found( $resource_id );
		}
		try {
			$start = new DateTimeImmutable( $starts_at, wp_timezone() );
			$end   = new DateTimeImmutable( $ends_at, wp_timezone() );
			if ( $end <= $start ) {
				throw new InvalidArgumentException( 'Exception query range is invalid.' );
			}
			return Result::success( 'exceptions_listed', $this->factory->availability()->get_resource_exceptions( $resource_id, $start, $end ) );
		} catch ( Throwable $error ) {
			return Result::error( 'invalid_range', __( 'The exception query range is invalid.', 'cnws-booking-system' ) );
		}
	}

	/** Return unique positive IDs within the batch bound, or null when the request is unusable. */
	private function batch_ids( array $resource_ids ): ?array {
		$ids = array();
		foreach ( $resource_ids as $resource_id ) {
			if ( ! is_int( $resource_id ) && ! ( is_string( $resource_id ) && ctype_digit( $resource_id ) ) ) {
				return null;
			}
			if ( (int) $resource_id > 0 ) {
				$ids[ (int) $resource_id ] = (int) $resource_id;
			}
		}

		return count( $ids ) > self::MAX_BATCH_RESOURCES ? null : array_values( $ids );
	}

	private function valid_scope( string $scope_key ): bool {
		return strlen( $scope_key ) <= 64 && 1 === preg_match( '/^[a-z][a-z0-9_-]*$/', $scope_key );
	}

	private function invalid_scope( string $scope_key ): Result {
		return Result::error( 'invalid_scope_key', __( 'The availability scope is invalid.', 'cnws-booking-system' ), array( 'scope_key' => $scope_key ) );
	}

	private function resource_not_found( int $resource_id ): Result {
		return Result::error( 'resource_not_found', __( 'The resource could not be found.', 'cnws-booking-system' ), array( 'resource_id' => $resource_id ) );
	}
}
