<?php
/** Public shared availability screens integration service. @package CNWSBooking */

namespace CNWSBooking\PublicApi;

use CNWSBooking\PublicApi\Availability\AvailabilityUiMount;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Lets a module show Core's opening hours, resource plan, blocks and month screens on its own page. */
final class AvailabilityUiApi {
	private const MAX_GROUPS = 6;

	/** @var ModuleRegistry */ private $modules;
	/** @var AvailabilityApi */ private $availability;
	/** @var ResourcesApi */ private $resources;
	/** @var array<string,AvailabilityUiMount> */ private $mounts = array();

	public function __construct( ModuleRegistry $modules, AvailabilityApi $availability, ResourcesApi $resources ) {
		$this->modules      = $modules;
		$this->availability = $availability;
		$this->resources    = $resources;
	}

	/**
	 * Register the screens for one module.
	 *
	 * Keys: module_id, page_slug, capability (default: the module's), scope (default: the module's
	 * availability scope), base_args (query args that select the view on the module page),
	 * resource_groups (`key => ['label' => …, 'types' => […]]`; only these resource types are shown; a label may be
	 * a callable so modules can translate it after `init`),
	 * on_duty_group (group counted as working in the month view), can_write (callable returning bool)
	 * and locked_message (shown while can_write is false).
	 */
	public function register_availability( array $configuration ): Result {
		$module_id = (string) ( $configuration['module_id'] ?? '' );
		$module    = $this->modules->get( $module_id );
		if ( null === $module ) {
			return Result::error( 'module_not_registered', __( 'The module must be registered before mounting availability screens.', 'cnws-booking-system' ), array( 'module_id' => $module_id ) );
		}
		if ( isset( $this->mounts[ $module_id ] ) ) {
			return Result::success(
				'availability_registered',
				array(
					'module_id' => $module_id,
					'page_slug' => $this->mounts[ $module_id ]->page_slug(),
				)
			);
		}
		$identifier = static function ( $value ): bool {
			return is_string( $value ) && strlen( $value ) <= 64 && 1 === preg_match( '/^[a-z][a-z0-9_-]*$/', $value );
		};
		$page_slug  = $configuration['page_slug'] ?? '';
		$capability = $configuration['capability'] ?? ( $module['capability'] ?? '' );
		$scope_key  = $configuration['scope'] ?? $module['availability_scope'];
		if ( ! $identifier( $page_slug ) ) {
			return Result::error( 'invalid_page_slug', __( 'The availability page slug is invalid.', 'cnws-booking-system' ) );
		}
		if ( ! $identifier( $capability ) ) {
			return Result::error( 'invalid_capability', __( 'A valid availability capability is required.', 'cnws-booking-system' ) );
		}
		if ( ! $identifier( $scope_key ) ) {
			return Result::error( 'invalid_scope_key', __( 'The availability scope is invalid.', 'cnws-booking-system' ), array( 'scope_key' => $scope_key ) );
		}
		$base_args = array();
		foreach ( (array) ( $configuration['base_args'] ?? array() ) as $key => $value ) {
			if ( ! $identifier( $key ) || ! is_scalar( $value ) || in_array( $key, array( 'page', 'availability_section', 'resource_id', 'month', 'group', AvailabilityUiMount::NOTICE_PARAM ), true ) ) {
				return Result::error( 'invalid_base_args', __( 'The availability page arguments are invalid.', 'cnws-booking-system' ) );
			}
			$base_args[ $key ] = sanitize_key( (string) $value );
		}
		$groups = array();
		foreach ( (array) ( $configuration['resource_groups'] ?? array() ) as $key => $group ) {
			$types = is_array( $group ) && is_array( $group['types'] ?? null ) ? array_values( $group['types'] ) : array();
			$label = is_array( $group ) ? ( $group['label'] ?? null ) : null;
			$label = is_string( $label ) ? trim( $label ) : ( is_callable( $label ) ? $label : '' );
			if ( ! $identifier( $key ) || AvailabilityUiMount::ALL_GROUP === $key || '' === $label || empty( $types ) || count( $types ) !== count( array_filter( $types, $identifier ) ) ) {
				return Result::error( 'invalid_resource_groups', __( 'The availability resource groups are invalid.', 'cnws-booking-system' ) );
			}
			$groups[ $key ] = array(
				'label' => $label,
				'types' => $types,
			);
		}
		$on_duty = (string) ( $configuration['on_duty_group'] ?? '' );
		$writer  = $configuration['can_write'] ?? null;
		if ( count( $groups ) > self::MAX_GROUPS || ( '' !== $on_duty && ! isset( $groups[ $on_duty ] ) ) || ( null !== $writer && ! is_callable( $writer ) ) ) {
			return Result::error( 'invalid_availability_configuration', __( 'The availability screen configuration is invalid.', 'cnws-booking-system' ) );
		}

		$mount = new AvailabilityUiMount(
			array(
				'module_id'       => $module_id,
				'page_slug'       => $page_slug,
				'capability'      => $capability,
				'scope_key'       => $scope_key,
				'base_args'       => $base_args,
				'resource_groups' => $groups,
				'on_duty_group'   => $on_duty,
				'can_write'       => $writer,
				'locked_message'  => is_string( $configuration['locked_message'] ?? null ) ? $configuration['locked_message'] : '',
			),
			$this->availability,
			$this->resources
		);
		$mount->register();
		$this->mounts[ $module_id ] = $mount;

		return Result::success(
			'availability_registered',
			array(
				'module_id' => $module_id,
				'page_slug' => $page_slug,
				'action'    => $mount->action(),
			)
		);
	}

	public function mount( string $module_id ): ?AvailabilityUiMount {
		return $this->mounts[ $module_id ] ?? null;
	}
}
