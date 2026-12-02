<?php
/** Public reusable availability screens mount. @package CNWSBooking */

namespace CNWSBooking\PublicApi\Availability;

use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;
use CNWSBooking\Admin\Availability\AvailabilityInput;
use CNWSBooking\Admin\Availability\AvailabilityMonthSummary;
use CNWSBooking\Admin\Availability\AvailabilityRenderer;
use CNWSBooking\PublicApi\AvailabilityApi;
use CNWSBooking\PublicApi\ResourcesApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Renders opening hours, resource plans, blocks and the month calendar inside a module page and saves them. */
final class AvailabilityUiMount {
	public const SECTIONS     = array( 'opening-hours', 'resource-schedule', 'exceptions', 'month' );
	public const NOTICE_PARAM = 'cnwsbooking_av_notice';
	public const ALL_GROUP    = 'all';

	/** @var array */ private $settings;
	/** @var AvailabilityApi */ private $availability;
	/** @var ResourcesApi */ private $resources;
	/** @var string */ private $page_hook = '';
	/** @var bool */ private $registered  = false;

	/**
	 * @param array $settings Validated by AvailabilityUiApi: module_id, page_slug, capability, scope_key,
	 *                        base_args, resource_groups, on_duty_group, can_write, locked_message.
	 */
	public function __construct( array $settings, AvailabilityApi $availability, ResourcesApi $resources ) {
		$this->settings     = $settings;
		$this->availability = $availability;
		$this->resources    = $resources;
	}

	/** Register the scoped assets and the admin-post save handler once. */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_' . $this->action(), array( $this, 'handle_save' ) );
	}

	public function module_id(): string {
		return $this->settings['module_id'];
	}

	public function page_slug(): string {
		return $this->settings['page_slug'];
	}

	public function capability(): string {
		return $this->settings['capability'];
	}

	public function scope_key(): string {
		return $this->settings['scope_key'];
	}

	public function action(): string {
		return 'cnwsbooking_availability_' . str_replace( '-', '_', $this->module_id() );
	}

	public function nonce_action(): string {
		return $this->action();
	}

	/** @return array<string,array{label:string,types:string[]}> */
	public function resource_groups(): array {
		return array_map(
			static function ( array $group ): array {
				$group['label'] = is_callable( $group['label'] ) ? (string) call_user_func( $group['label'] ) : $group['label'];
				return $group;
			},
			$this->settings['resource_groups']
		);
	}
	public function on_duty_group(): string {
		return $this->settings['on_duty_group'];
	}

	public function locked_message(): string {
		return $this->settings['locked_message'];
	}

	/** @return array<string,string> Query arguments that select the module's availability view. */
	public function base_args(): array {
		return $this->settings['base_args'];
	}

	/** Whether the module currently allows changes, such as while its license is active. */
	public function can_write(): bool {
		$callback = $this->settings['can_write'];
		return null === $callback || (bool) call_user_func( $callback );
	}

	/** Bind the hook suffix returned by the module's add_submenu_page() call. */
	public function set_page_hook( string $page_hook ): void {
		$this->page_hook = $page_hook;
	}

	/** Enqueue the shared assets only on the bound module page. */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( '' === $this->page_hook || $hook_suffix !== $this->page_hook ) {
			return;
		}
		$this->enqueue_shared_assets();
	}

	public function enqueue_shared_assets(): void {
		wp_enqueue_style( 'cnwsbooking-availability-admin', plugins_url( 'assets/css/admin-availability.css', CNWSBOOKING_PLUGIN_FILE ), array(), cnwsbooking_asset_version( 'assets/css/admin-availability.css' ) );
		wp_enqueue_script( 'cnwsbooking-availability-admin', plugins_url( 'assets/js/admin-availability.js', CNWSBOOKING_PLUGIN_FILE ), array(), cnwsbooking_asset_version( 'assets/js/admin-availability.js' ), true );
		wp_localize_script(
			'cnwsbooking-availability-admin',
			'CNWSBookingAvailability',
			array(
				'invalidTime'   => __( 'Each time range must end after it starts.', 'cnws-booking-system' ),
				'overlap'       => __( 'Time ranges on the same day must not overlap.', 'cnws-booking-system' ),
				'invalidPeriod' => __( 'Each period needs a start and end date, and periods must not overlap.', 'cnws-booking-system' ),
				'confirmRemove' => __( 'Remove this block?', 'cnws-booking-system' ),
				'confirmPeriod' => __( 'Remove this period? It is deleted when you save.', 'cnws-booking-system' ),
				'confirmFollow' => __( 'Remove the own plan and its periods so the resource follows the opening hours?', 'cnws-booking-system' ),
			)
		);
	}

	/** Return the module page URL for the availability view with extra arguments. */
	public function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => $this->page_slug() ), $this->settings['base_args'], $args ), admin_url( 'admin.php' ) );
	}

	/** Return the availability screens for the current request, for the module to echo inside its own page. */
	public function render( ?array $request = null ): string {
		if ( ! current_user_can( $this->capability() ) ) {
			return '<div class="notice notice-error"><p>' . esc_html__( 'You are not allowed to manage availability.', 'cnws-booking-system' ) . '</p></div>';
		}
		$state     = $this->state( null === $request ? $this->request() : $request );
		$resources = $this->module_resources();
		$filtered  = $this->filter_resources( $resources, $state['group'] );
		if ( $state['resource_id'] > 0 && ! isset( $filtered[ $state['resource_id'] ] ) ) {
			$state['resource_id'] = 0;
		}
		try {
			$data = $this->section_data( $state, $resources, $filtered );
		} catch ( Throwable $error ) {
			return '<div class="notice notice-error"><p>' . esc_html__( 'The availability could not be loaded.', 'cnws-booking-system' ) . '</p></div>';
		}

		return ( new AvailabilityRenderer( $this ) )->render( $state, $filtered, $data );
	}

	/** Verify, apply one posted command and return to the same section. */
	public function handle_save(): void {
		check_admin_referer( $this->nonce_action() );
		if ( ! current_user_can( $this->capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to manage availability.', 'cnws-booking-system' ), '', array( 'response' => 403 ) );
		}
		$outcome = $this->process( wp_unslash( $_POST ) );
		wp_safe_redirect( $this->url( array_merge( $outcome['args'], array( self::NOTICE_PARAM => $outcome['notice'] ) ) ) );
		exit;
	}

	/**
	 * Apply one unslashed, already authorized command.
	 *
	 * @return array{notice:string,args:array<string,scalar>}
	 */
	public function process( array $post ): array {
		$command     = is_scalar( $post['command'] ?? '' ) ? sanitize_key( (string) ( $post['command'] ?? '' ) ) : '';
		$resource_id = absint( $post['resource_id'] ?? 0 );
		$month       = is_scalar( $post['month'] ?? '' ) ? sanitize_text_field( (string) ( $post['month'] ?? '' ) ) : '';
		$args        = array( 'availability_section' => 'opening_hours' === $command ? 'opening-hours' : ( in_array( $command, array( 'schedule', 'follow_opening_hours' ), true ) ? 'resource-schedule' : 'exceptions' ) );
		if ( $resource_id > 0 ) {
			$args['resource_id'] = $resource_id;
		}
		if ( 1 === preg_match( '/^\d{4}-\d{2}$/', $month ) ) {
			$args['month'] = $month;
		}
		if ( ! in_array( $command, array( 'opening_hours', 'schedule', 'follow_opening_hours', 'save_exception', 'remove_exception' ), true ) ) {
			return array(
				'notice' => 'error',
				'args'   => $args,
			);
		}
		if ( ! $this->can_write() ) {
			return array(
				'notice' => 'locked',
				'args'   => $args,
			);
		}
		try {
			$result = $this->apply( $command, $post, $resource_id );
		} catch ( InvalidArgumentException $error ) {
			$code = in_array( $error->getMessage(), array( AvailabilityInput::INVALID_TIME, AvailabilityInput::OVERLAP, AvailabilityInput::INVALID_PERIOD ), true ) ? $error->getMessage() : 'invalid';
			return array(
				'notice' => $code,
				'args'   => $args,
			);
		}
		if ( $result->is_success() ) {
			return array(
				'notice' => 'remove_exception' === $command ? 'removed' : 'saved',
				'args'   => $args,
			);
		}

		return array(
			'notice' => 0 === strpos( $result->code(), 'invalid_' ) ? 'invalid' : 'error',
			'args'   => $args,
		);
	}

	private function apply( string $command, array $post, int $resource_id ) {
		if ( 'opening_hours' === $command ) {
			return $this->availability->set_general_opening_hours(
				$this->scope_key(),
				array(
					'configured'            => true,
					'days'                  => AvailabilityInput::week( $post['days'] ?? array() ),
					'slot_interval_minutes' => in_array( absint( $post['slot_interval_minutes'] ?? 0 ), \CNWSBooking\Core\Resources\Resource::SLOT_INTERVALS, true ) ? absint( $post['slot_interval_minutes'] ) : 0,
					'periods'               => AvailabilityInput::periods( $post['periods'] ?? array() ),
				)
			);
		}
		if ( 'follow_opening_hours' === $command ) {
			$this->require_module_resource( $resource_id );
			return $this->availability->set_resource_schedule( $resource_id, array( 'follows_opening_hours' => true ) );
		}
		if ( 'schedule' === $command ) {
			$this->require_module_resource( $resource_id );
			$periods               = array_map(
				static function ( array $period ): array {
					return array(
						'label'      => $period['label'],
						'valid_from' => $period['valid_from'],
						'valid_to'   => $period['valid_to'],
						'recurrence' => 'weekly',
						'days'       => $period['days'],
					);
				},
				AvailabilityInput::periods( $post['periods'] ?? array() )
			);
			$weeks                 = is_array( $post['weeks'] ?? null ) ? $post['weeks'] : array();
			$recurrence            = 'fortnightly' === ( $post['recurrence'] ?? '' ) ? 'fortnightly' : 'weekly';
			$definition            = 'weekly' === $recurrence
				? array(
					'recurrence' => 'weekly',
					'days'       => AvailabilityInput::week( $weeks[1] ?? array() ),
				)
				: array(
					'recurrence'  => 'fortnightly',
					'anchor_date' => AvailabilityInput::date( $post['anchor_date'] ?? '' ),
					'weeks'       => array(
						1 => AvailabilityInput::week( $weeks[1] ?? array() ),
						2 => AvailabilityInput::week( $weeks[2] ?? array() ),
					),
				);
			$definition['periods'] = $periods;

			return $this->availability->set_resource_schedule( $resource_id, $definition );
		}
		$this->require_module_resource( $resource_id );
		$exception_id = absint( $post['exception_id'] ?? 0 );
		if ( 'remove_exception' === $command ) {
			return $this->availability->remove_exception( $resource_id, $exception_id );
		}
		$whole_day = ! empty( $post['whole_day'] );
		$payload   = array(
			'resource_id' => $resource_id,
			'date'        => AvailabilityInput::date( $post['date'] ?? '' ),
			'whole_day'   => $whole_day,
			'note'        => is_scalar( $post['note'] ?? '' ) ? sanitize_text_field( (string) ( $post['note'] ?? '' ) ) : '',
		);
		if ( ! $whole_day ) {
			$payload['start'] = AvailabilityInput::time( $post['start'] ?? '' );
			$payload['end']   = AvailabilityInput::time( $post['end'] ?? '' );
			$payload['end']   = '00:00' === $payload['end'] ? '24:00' : $payload['end'];
		}

		return $exception_id > 0 ? $this->availability->update_exception( $exception_id, $payload ) : $this->availability->create_exception( $payload );
	}

	/** Reject resources outside the module's resource groups, so one module cannot edit another's plan. */
	private function require_module_resource( int $resource_id ): void {
		if ( ! isset( $this->module_resources()[ $resource_id ] ) ) {
			throw new InvalidArgumentException( 'invalid' );
		}
	}

	private function request(): array {
		$source = map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state; saving verifies its nonce.
		$value  = static function ( string $key ) use ( $source ): string {
			return isset( $source[ $key ] ) && is_scalar( $source[ $key ] ) ? sanitize_text_field( (string) $source[ $key ] ) : '';
		};

		return array(
			'section'     => sanitize_key( $value( 'availability_section' ) ),
			'resource_id' => absint( $value( 'resource_id' ) ),
			'month'       => $value( 'month' ),
			'group'       => isset( $source['group'] ) ? sanitize_key( $value( 'group' ) ) : null,
			'notice'      => sanitize_key( $value( self::NOTICE_PARAM ) ),
		);
	}

	/** Normalize request values; an explicit group choice is remembered per user. */
	private function state( array $request ): array {
		$section = (string) ( $request['section'] ?? '' );
		$month   = (string) ( $request['month'] ?? '' );
		$group   = $request['group'] ?? null;
		$meta    = 'cnwsbooking_availability_group_' . str_replace( '-', '_', $this->module_id() );
		$user_id = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		if ( null === $group && $user_id > 0 ) {
			$group = (string) get_user_meta( $user_id, $meta, true );
		}
		$group = self::ALL_GROUP === $group || isset( $this->resource_groups()[ (string) $group ] ) ? (string) $group : self::ALL_GROUP;
		if ( null !== ( $request['group'] ?? null ) && $user_id > 0 ) {
			update_user_meta( $user_id, $meta, $group );
		}

		return array(
			'section'     => in_array( $section, self::SECTIONS, true ) ? $section : 'opening-hours',
			'resource_id' => (int) ( $request['resource_id'] ?? 0 ),
			'month'       => 1 === preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ? $month : wp_date( 'Y-m' ),
			'group'       => $group,
			'notice'      => (string) ( $request['notice'] ?? '' ),
		);
	}

	/** @return array<int,array> Active resources of the module's resource types, keyed by ID. */
	private function module_resources(): array {
		$types = array();
		foreach ( $this->resource_groups() as $group ) {
			$types = array_merge( $types, $group['types'] );
		}
		$result    = $this->resources->active();
		$resources = array();
		foreach ( $result->is_success() && is_array( $result->data() ) ? $result->data() : array() as $resource ) {
			if ( empty( $types ) || in_array( (string) ( $resource['type'] ?? '' ), $types, true ) ) {
				$resources[ (int) $resource['id'] ] = $resource;
			}
		}

		return $resources;
	}

	private function filter_resources( array $resources, string $group ): array {
		if ( self::ALL_GROUP === $group ) {
			return $resources;
		}
		$types = $this->resource_groups()[ $group ]['types'];
		return array_filter(
			$resources,
			static function ( array $resource ) use ( $types ): bool {
				return in_array( (string) ( $resource['type'] ?? '' ), $types, true );
			}
		);
	}

	private function section_data( array $state, array $resources, array $filtered ): array {
		$first = new DateTimeImmutable( $state['month'] . '-01', wp_timezone() );
		$next  = $first->modify( 'first day of next month' );
		$last  = $next->modify( '-1 day' );
		$range = array( $first->format( 'Y-m-d 00:00:00' ), $next->format( 'Y-m-d 00:00:00' ) );
		if ( 'opening-hours' === $state['section'] ) {
			$result = $this->availability->get_general_opening_hours( $this->scope_key() );
			$plans  = $this->availability->get_resource_schedules( array_slice( array_keys( $resources ), 0, AvailabilityApi::MAX_BATCH_RESOURCES ) );
			return array(
				'opening_hours' => $result->is_success() ? $result->data() : array( 'configured' => false ),
				'plans'         => $plans->is_success() ? $plans->data() : array(),
				'resources'     => $resources,
			);
		}
		if ( 'resource-schedule' === $state['section'] ) {
			$schedule = array(
				'recurrence'            => 'weekly',
				'days'                  => array(),
				'follows_opening_hours' => true,
			);
			if ( $state['resource_id'] > 0 ) {
				$result   = $this->availability->get_resource_schedule( $state['resource_id'] );
				$schedule = $result->is_success() ? $result->data() : $schedule;
			}
			$hours = $this->availability->get_general_opening_hours( $this->scope_key() );
			return array(
				'schedule'      => $schedule,
				'opening_hours' => $hours->is_success() ? $hours->data() : array( 'configured' => false ),
			);
		}
		if ( 'exceptions' === $state['section'] ) {
			$rows = array();
			if ( $state['resource_id'] > 0 ) {
				$result = $this->availability->list_exceptions( $state['resource_id'], $range[0], $range[1] );
				$rows   = $result->is_success() ? $result->data() : array();
			}
			return array( 'exceptions' => $rows );
		}

		$dates = array();
		for ( $cursor = $first; $cursor < $next; $cursor = $cursor->modify( '+1 day' ) ) {
			$dates[] = $cursor->format( 'Y-m-d' );
		}
		if ( $state['resource_id'] > 0 ) {
			$days       = $this->availability->resolve_range( $state['resource_id'], $first->format( 'Y-m-d' ), $last->format( 'Y-m-d' ), $this->scope_key() );
			$exceptions = $this->availability->list_exceptions( $state['resource_id'], $range[0], $range[1] );
			return array(
				'dates'   => $dates,
				'days'    => $days->is_success() ? $days->data() : array(),
				'summary' => AvailabilityMonthSummary::build( $dates, $resources, null, array( $state['resource_id'] => $exceptions->is_success() ? $exceptions->data() : array() ) ),
			);
		}
		$limit     = AvailabilityApi::MAX_BATCH_RESOURCES;
		$truncated = count( $filtered ) > $limit;
		$on_duty   = null;
		if ( '' !== $this->on_duty_group() ) {
			$duty_ids = array_slice( array_keys( $this->filter_resources( $resources, $this->on_duty_group() ) ), 0, $limit );
			if ( ! empty( $duty_ids ) ) {
				$resolved = $this->availability->resolve_range_many( $duty_ids, $first->format( 'Y-m-d' ), $last->format( 'Y-m-d' ), $this->scope_key() );
				$on_duty  = $resolved->is_success() ? $resolved->data() : array();
			}
		}
		$ids        = array_slice( array_keys( $filtered ), 0, $limit );
		$exceptions = empty( $ids ) ? null : $this->availability->list_exceptions_many( $ids, $range[0], $range[1] );

		return array(
			'dates'     => $dates,
			'summary'   => AvailabilityMonthSummary::build( $dates, $resources, $on_duty, null !== $exceptions && $exceptions->is_success() ? $exceptions->data() : array() ),
			'truncated' => $truncated,
		);
	}
}
