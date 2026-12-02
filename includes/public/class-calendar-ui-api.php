<?php
/** Public shared Calendar UI integration service. @package CNWSBooking */

namespace CNWSBooking\PublicApi;

use CNWSBooking\Contracts\CalendarDetailProviderInterface;
use CNWSBooking\Contracts\CalendarProjectionProviderInterface;
use CNWSBooking\Contracts\CalendarReservationContextProviderInterface;
use CNWSBooking\Infrastructure\WordPress\NativeServiceFactory;
use CNWSBooking\PublicApi\Calendar\CalendarUiMount;
use CNWSBooking\PublicApi\Calendar\ScopedProjectionProvider;
use CNWSBooking\PublicApi\Calendar\ModuleCalendarPresenterInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Registers scoped module mounts while Core retains shell/assets/accessibility ownership. */
final class CalendarUiApi {
	public const MENU_PARENT = AdminShell::PAGE_PARENT;

	/** @var ModuleRegistry */ private $modules;
	/** @var CalendarApi */ private $calendar;
	/** @var array<string,CalendarUiMount> */ private $mounts = array();
	/** @var ReservationsApi|null */ private $reservations;
	/** @var NativeServiceFactory|null */ private $factory;
	/** @var AdminShell */ private $shell;

	public function __construct( ModuleRegistry $modules, CalendarApi $calendar, ?ReservationsApi $reservations = null, ?NativeServiceFactory $factory = null ) {
		$this->shell = new AdminShell();
		$this->shell->register_hooks();
		$this->factory      = $factory;
		$this->reservations = $reservations;
		$this->modules      = $modules;
		$this->calendar     = $calendar;
	}

	/**
	 * The parent for a module's admin pages (API 1.1, 0.6.0). Modules pass it to add_submenu_page() and register each
	 * page with register_navigation(); WordPress then shows only the one Booking item.
	 */
	public function menu_parent(): string {
		return self::MENU_PARENT;
	}

	/**
	 * Add a module page to the Booking navigation (API 1.1, 0.6.0): area calendar, customers, catalog, sales or
	 * settings, a key, a label (string or callable), the admin page slug and optional args, position and primary
	 * (the calendar the Booking menu opens).
	 */
	public function register_navigation( array $item ): Result {
		return $this->shell->register( $item );
	}

	/** The Booking top navigation and the tabs of the item's area, for the module to echo at the top of its page. */
	public function render_navigation( string $key ): string {
		return $this->shell->render( $key );
	}

	public function register_calendar( array $configuration ): Result {
		$module_id = (string) ( $configuration['module_id'] ?? '' );
		$module    = $this->modules->get( $module_id );
		if ( null === $module ) {
			return Result::error( 'module_not_registered', __( 'The module must be registered before mounting a Calendar.', 'cnws-booking-system' ), array( 'module_id' => $module_id ) );
		}
		if ( isset( $this->mounts[ $module_id ] ) ) {
			return Result::success(
				'calendar_registered',
				array(
					'module_id' => $module_id,
					'page_slug' => $this->mounts[ $module_id ]->page_slug(),
				)
			);
		}
		$page_slug  = (string) ( $configuration['page_slug'] ?? '' );
		$capability = (string) ( $configuration['capability'] ?? $module['capability'] ?? '' );
		$scope_key  = (string) ( $configuration['availability_scope'] ?? $module['availability_scope'] );
		$presenter  = $configuration['presenter'] ?? null;
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $page_slug ) ) {
			return Result::error( 'invalid_page_slug', __( 'The Calendar page slug is invalid.', 'cnws-booking-system' ) );
		}
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $capability ) ) {
			return Result::error( 'invalid_capability', __( 'A valid Calendar capability is required.', 'cnws-booking-system' ) );
		}
		if ( strlen( $scope_key ) > 64 || 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $scope_key ) ) {
			return Result::error( 'invalid_scope_key', __( 'The availability scope is invalid.', 'cnws-booking-system' ), array( 'scope_key' => $scope_key ) );
		}
		if ( ! $presenter instanceof ModuleCalendarPresenterInterface ) {
			return Result::error( 'invalid_calendar_presenter', __( 'The Calendar presenter does not implement the public module contract.', 'cnws-booking-system' ) );
		}
		$contexts = $configuration['context_provider'] ?? null;
		if ( null !== $contexts && ! $contexts instanceof CalendarReservationContextProviderInterface ) {
			return Result::error( 'invalid_context_provider', __( 'The Calendar context provider is invalid.', 'cnws-booking-system' ) );
		}
		$projections = $configuration['projection_provider'] ?? $this->calendar->projection_provider( $scope_key, $contexts );
		$details     = $configuration['detail_provider'] ?? $this->calendar->detail_provider( $contexts );
		if ( ! $projections instanceof CalendarProjectionProviderInterface || ! $details instanceof CalendarDetailProviderInterface ) {
			return Result::error( 'invalid_calendar_provider', __( 'The Calendar providers do not implement the public contracts.', 'cnws-booking-system' ) );
		}
		// API 1.1: `resource_types` keeps the Calendar to the module's own resources, so modules never show each other's.
		$types = array();
		if ( isset( $configuration['resource_types'] ) ) {
			$types = is_array( $configuration['resource_types'] ) ? array_values( $configuration['resource_types'] ) : array();
			foreach ( $types as $type ) {
				if ( ! is_string( $type ) || 1 !== preg_match( '/^[a-z][a-z0-9_-]{0,63}$/', $type ) ) {
					$types = array();
					break;
				}
			}
			if ( empty( $types ) ) {
				return Result::error( 'invalid_calendar_resource_types', __( 'The Calendar resource types are invalid.', 'cnws-booking-system' ) );
			}
		}
		// `resource_ids` (a Closure) keeps a module with several calendars, such as one per trade, to each calendar's own resources.
		$resource_ids = $configuration['resource_ids'] ?? null;
		if ( null !== $resource_ids && ! $resource_ids instanceof \Closure ) {
			return Result::error( 'invalid_calendar_resource_ids', __( 'The Calendar resource list is invalid.', 'cnws-booking-system' ) );
		}
		if ( ! empty( $types ) || null !== $resource_ids ) {
			$projections = new ScopedProjectionProvider( $projections, $types, $resource_ids );
		}

		$mount = new CalendarUiMount( $module_id, $page_slug, $capability, $presenter, $projections, $details, '', '', $this->modules, $this->reservations, $types, $this->factory );
		$mount->limit_resources( $resource_ids );
		$mount->register();
		$this->mounts[ $module_id ] = $mount;

		return Result::success(
			'calendar_registered',
			array(
				'module_id'     => $module_id,
				'page_slug'     => $page_slug,
				'detail_action' => $mount->detail_action(),
			)
		);
	}

	public function mount( string $module_id ): ?CalendarUiMount {
		return $this->mounts[ $module_id ] ?? null;
	}

	public function enqueue_calendar_assets( string $module_id ): Result {
		$mount = $this->mount( $module_id );
		if ( null === $mount ) {
			return Result::error( 'calendar_not_registered', __( 'The module Calendar is not registered.', 'cnws-booking-system' ), array( 'module_id' => $module_id ) );
		}
		$mount->enqueue_shared_assets();
		return Result::success( 'calendar_assets_enqueued', array( 'module_id' => $module_id ) );
	}
}
