<?php
/** Public resource commands and queries. @package CNWSBooking */

namespace CNWSBooking\PublicApi;

use InvalidArgumentException;
use Throwable;
use CNWSBooking\Core\Resources\Resource;
use CNWSBooking\Infrastructure\WordPress\NativeServiceFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Stable resource boundary for external modules. */
final class ResourcesApi {
	/** @var NativeServiceFactory */ private $factory;

	public function __construct( NativeServiceFactory $factory ) {
		$this->factory = $factory;
	}

	public function create( array $resource ): Result {
		$validation = $this->validate( $resource, false );
		if ( null !== $validation ) {
			return $validation;
		}
		try {
			$id = $this->factory->resources()->create( $this->fields( $resource ) );
			return Result::success( 'resource_created', $this->factory->resources()->find( $id ) );
		} catch ( InvalidArgumentException $error ) {
			return Result::error( 'invalid_resource', __( 'The resource payload is invalid.', 'cnws-booking-system' ) );
		} catch ( Throwable $error ) {
			return Result::error( 'resource_write_failed', __( 'The resource could not be created.', 'cnws-booking-system' ) );
		}
	}

	public function update( int $resource_id, array $changes ): Result {
		if ( $resource_id < 1 || null === $this->factory->resources()->find( $resource_id ) ) {
			return Result::error( 'resource_not_found', __( 'The resource could not be found.', 'cnws-booking-system' ), array( 'resource_id' => $resource_id ) );
		}
		$current = $this->factory->resources()->find( $resource_id );
		if ( empty( $this->fields( $changes ) ) ) {
			return Result::error( 'invalid_resource', __( 'No supported resource fields were supplied.', 'cnws-booking-system' ) );
		}
		$validation = $this->validate( array_merge( $current, $changes ), true );
		if ( null !== $validation ) {
			return $validation;
		}
		try {
			$this->factory->resources()->update( $resource_id, $this->fields( $changes ) );
			return Result::success( 'resource_updated', $this->factory->resources()->find( $resource_id ) );
		} catch ( Throwable $error ) {
			return Result::error( 'resource_write_failed', __( 'The resource could not be updated.', 'cnws-booking-system' ), array( 'resource_id' => $resource_id ) );
		}
	}

	public function get( int $resource_id ): Result {
		$resource = $resource_id > 0 ? $this->factory->resources()->find( $resource_id ) : null;
		return null === $resource
			? Result::error( 'resource_not_found', __( 'The resource could not be found.', 'cnws-booking-system' ), array( 'resource_id' => $resource_id ) )
			: Result::success( 'resource_found', $resource );
	}

	public function all(): Result {
		return Result::success( 'resources_listed', $this->factory->resources()->find_all() );
	}

	public function active( string $resource_type = '' ): Result {
		try {
			$resources = '' === $resource_type
				? $this->factory->resources()->find_active()
				: $this->factory->resources()->find_active_by_type( $resource_type );
			return Result::success( 'resources_listed', $resources );
		} catch ( InvalidArgumentException $error ) {
			return Result::error( 'invalid_type', __( 'The resource type is invalid.', 'cnws-booking-system' ), array( 'type' => $resource_type ) );
		}
	}

	public function deactivate( int $resource_id ): Result {
		if ( $resource_id < 1 || null === $this->factory->resources()->find( $resource_id ) ) {
			return Result::error( 'resource_not_found', __( 'The resource could not be found.', 'cnws-booking-system' ), array( 'resource_id' => $resource_id ) );
		}
		try {
			$this->factory->resources()->deactivate( $resource_id );
			return Result::success( 'resource_deactivated', $this->factory->resources()->find( $resource_id ) );
		} catch ( Throwable $error ) {
			return Result::error( 'resource_write_failed', __( 'The resource could not be deactivated.', 'cnws-booking-system' ), array( 'resource_id' => $resource_id ) );
		}
	}

	private function validate( array $resource, bool $updating ): ?Result {
		$name     = trim( (string) ( $resource['name'] ?? '' ) );
		$type     = trim( (string) ( $resource['type'] ?? '' ) );
		$capacity = isset( $resource['capacity'] ) ? (int) $resource['capacity'] : 1;
		if ( '' === $name || strlen( $name ) > 191 ) {
			return Result::error( 'invalid_name', __( 'A resource name is required.', 'cnws-booking-system' ) );
		}
		if ( '' === $type || strlen( $type ) > 64 || 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $type ) ) {
			return Result::error( 'invalid_type', __( 'The resource type is invalid.', 'cnws-booking-system' ), array( 'type' => $type ) );
		}
		if ( $capacity < 1 ) {
			return Result::error( 'invalid_capacity', __( 'Resource capacity must be at least one.', 'cnws-booking-system' ), array( 'capacity' => $capacity ) );
		}
		foreach ( array( 'buffer_before_minutes', 'buffer_after_minutes' ) as $field ) {
			$buffer = $resource[ $field ] ?? 0;
			if ( ! is_numeric( $buffer ) || (int) $buffer != $buffer || (int) $buffer < 0 || (int) $buffer > Resource::MAX_BUFFER_MINUTES ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Rejects numeric strings with decimals.
				return Result::error( 'invalid_buffer', __( 'Resource buffers must be between 0 and 240 minutes.', 'cnws-booking-system' ), array( 'field' => $field ) );
			}
		}
		$percent = $resource['duration_percent'] ?? 100;
		if ( ! is_numeric( $percent ) || (int) $percent != $percent || (int) $percent < Resource::MIN_DURATION_PERCENT || (int) $percent > Resource::MAX_DURATION_PERCENT ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Rejects numeric strings with decimals.
			return Result::error( 'invalid_duration_percent', __( 'Resource tempo must be between 50 and 300 percent.', 'cnws-booking-system' ) );
		}
		$interval = $resource['slot_interval_minutes'] ?? 0;
		if ( ! is_numeric( $interval ) || ( 0 !== (int) $interval && ! in_array( (int) $interval, Resource::SLOT_INTERVALS, true ) ) ) {
			return Result::error( 'invalid_slot_interval', __( 'The start interval must be 5, 10, 15, 20, 30, 45 or 60 minutes.', 'cnws-booking-system' ) );
		}
		return null;
	}

	private function fields( array $resource ): array {
		return array_intersect_key( $resource, array_flip( array( 'name', 'type', 'active', 'capacity', 'buffer_before_minutes', 'buffer_after_minutes', 'duration_percent', 'slot_interval_minutes' ) ) );
	}
}
