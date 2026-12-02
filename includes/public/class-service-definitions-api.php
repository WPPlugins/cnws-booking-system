<?php
/** Public Service Definition aggregate API. @package CNWSBooking */

namespace CNWSBooking\PublicApi;

use InvalidArgumentException;
use Throwable;
use CNWSBooking\Infrastructure\WordPress\NativeServiceFactory;
use CNWSBooking\Core\Services\DeleteServiceDefinitionResult;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Stable aggregate boundary for generic reusable definitions and templates. */
final class ServiceDefinitionsApi {
	/** @var NativeServiceFactory */ private $factory;

	public function __construct( NativeServiceFactory $factory ) {
		$this->factory = $factory;
	}

	public function save( array $aggregate ): Result {
		$id = isset( $aggregate['id'] ) ? (int) $aggregate['id'] : 0;
		if ( $id > 0 && null === $this->factory->definitions()->find( $id ) ) {
			return Result::error( 'definition_not_found', __( 'The service definition could not be found.', 'cnws-booking-system' ), array( 'definition_id' => $id ) );
		}
		$exact_resource = $this->missing_exact_resource( $aggregate );
		if ( $exact_resource > 0 ) {
			return Result::error( 'resource_not_found', __( 'An exact resource requirement refers to a missing resource.', 'cnws-booking-system' ), array( 'resource_id' => $exact_resource ) );
		}
		try {
			$definition_id = $this->factory->definitions()->save_aggregate( $aggregate );
			return Result::success( $id > 0 ? 'definition_updated' : 'definition_created', $this->factory->definitions()->get_aggregate( $definition_id ) );
		} catch ( InvalidArgumentException $error ) {
			return Result::error( 'invalid_definition', __( 'The service definition payload is invalid.', 'cnws-booking-system' ) );
		} catch ( Throwable $error ) {
			return Result::error( 'definition_write_failed', __( 'The service definition could not be saved.', 'cnws-booking-system' ) );
		}
	}

	public function get( int $definition_id ): Result {
		$definition = $definition_id > 0 ? $this->factory->definitions()->get_aggregate( $definition_id ) : null;
		return null === $definition
			? Result::error( 'definition_not_found', __( 'The service definition could not be found.', 'cnws-booking-system' ), array( 'definition_id' => $definition_id ) )
			: Result::success( 'definition_found', $definition );
	}

	public function active(): Result {
		return Result::success( 'definitions_listed', $this->factory->definitions()->find_active() );
	}

	public function phases( int $definition_id ): Result {
		if ( $definition_id < 1 || null === $this->factory->definitions()->find( $definition_id ) ) {
			return Result::error( 'definition_not_found', __( 'The service definition could not be found.', 'cnws-booking-system' ), array( 'definition_id' => $definition_id ) );
		}

		return Result::success( 'phase_templates_listed', $this->factory->definitions()->get_phase_templates( $definition_id ) );
	}

	public function requirements( int $phase_template_id ): Result {
		if ( $phase_template_id < 1 ) {
			return Result::error( 'phase_template_not_found', __( 'The phase template could not be found.', 'cnws-booking-system' ), array( 'phase_template_id' => $phase_template_id ) );
		}
		$requirements = $this->factory->definitions()->get_phase_requirements( $phase_template_id );

		return Result::success( 'requirement_templates_listed', $requirements );
	}

	public function deactivate( int $definition_id ): Result {
		if ( $definition_id < 1 || null === $this->factory->definitions()->find( $definition_id ) ) {
			return Result::error( 'definition_not_found', __( 'The service definition could not be found.', 'cnws-booking-system' ), array( 'definition_id' => $definition_id ) );
		}
		try {
			$this->factory->definitions()->deactivate( $definition_id );
			return Result::success( 'definition_deactivated', $this->factory->definitions()->get_aggregate( $definition_id ) );
		} catch ( Throwable $error ) {
			return Result::error( 'definition_write_failed', __( 'The service definition could not be deactivated.', 'cnws-booking-system' ), array( 'definition_id' => $definition_id ) );
		}
	}

	/** Permanently delete only a provably never-used Service Definition. */
	public function delete( int $definition_id ): Result {
		try {
			$result  = $this->factory->delete_definition()->delete( $definition_id );
			$context = array( 'definition_id' => $definition_id );
			switch ( $result->status() ) {
				case DeleteServiceDefinitionResult::DELETED:
					return Result::success( 'service_definition_deleted', array( 'definition_id' => $definition_id ) );
				case DeleteServiceDefinitionResult::NOT_FOUND:
					return Result::error( 'service_definition_not_found', __( 'The service definition could not be found.', 'cnws-booking-system' ), $context );
				case DeleteServiceDefinitionResult::IN_USE:
					return Result::error( 'service_definition_in_use', __( 'This service has booking history and cannot be permanently deleted. Deactivate it instead.', 'cnws-booking-system' ), $context );
				case DeleteServiceDefinitionResult::HISTORY_UNKNOWN:
					return Result::error( 'service_definition_history_unknown', __( 'This service predates complete usage tracking and cannot be permanently deleted safely. Deactivate it instead.', 'cnws-booking-system' ), $context );
				default:
					return Result::error( 'service_definition_delete_failed', __( 'The service definition could not be deleted.', 'cnws-booking-system' ), $context );
			}
		} catch ( Throwable $error ) {
			return Result::error( 'service_definition_delete_failed', __( 'The service definition could not be deleted.', 'cnws-booking-system' ), array( 'definition_id' => $definition_id ) );
		}
	}

	private function missing_exact_resource( array $aggregate ): int {
		foreach ( $aggregate['phases'] ?? array() as $phase ) {
			foreach ( $phase['requirements'] ?? array() as $requirement ) {
				if ( 'exact_resource' !== (string) ( $requirement['requirement_kind'] ?? '' ) ) {
					continue;
				}
				$resource_id = (int) ( $requirement['exact_resource_id'] ?? 0 );
				if ( $resource_id > 0 && null === $this->factory->resources()->find( $resource_id ) ) {
					return $resource_id;
				}
			}
		}

		return 0;
	}
}
