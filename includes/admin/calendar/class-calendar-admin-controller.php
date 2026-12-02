<?php
/** Neutral read-only Calendar admin preview controller. @package CNWSBooking */

namespace CNWSBooking\Admin\Calendar;

use DateTimeInterface;
use Throwable;
use CNWSBooking\Application\Calendar\CalendarDetailService;
use CNWSBooking\Application\Calendar\CalendarProjectionService;
use CNWSBooking\Contracts\CalendarDetailProviderInterface;
use CNWSBooking\Contracts\CalendarProjectionProviderInterface;
use CNWSBooking\Contracts\CalendarUiPresenterInterface;
use CNWSBooking\Infrastructure\WordPress\NativeAvailabilityRepository;
use CNWSBooking\Infrastructure\WordPress\NativePhaseRepository;
use CNWSBooking\Infrastructure\WordPress\NativeReservationRepository;
use CNWSBooking\Infrastructure\WordPress\NativeResourceAllocationRepository;
use CNWSBooking\Infrastructure\WordPress\NativeResourceRepository;
use CNWSBooking\Infrastructure\WordPress\WordPressClock;
use CNWSBooking\Infrastructure\WordPress\WpdbTransactionManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Registers a provisional administrator-only preview over Step 7 providers. */
final class CalendarAdminController {
	private const PAGE_SLUG     = 'cnwsbooking-calendar-preview';
	private const DETAIL_ACTION = 'cnwsbooking_calendar_detail';
	private const DETAIL_NONCE  = 'cnwsbooking_calendar_detail';

	/** @var CalendarProjectionProviderInterface|null */ private $projections;
	/** @var CalendarDetailProviderInterface|null */ private $details;
	/** @var CalendarUiPresenterInterface */ private $presenter;
	/** @var string */ private $page_hook = '';

	public function __construct( ?CalendarProjectionProviderInterface $projections = null, ?CalendarDetailProviderInterface $details = null, ?CalendarUiPresenterInterface $presenter = null ) {
		$this->projections = $projections;
		$this->details     = $details;
		$this->presenter   = null !== $presenter ? $presenter : new DefaultCalendarPresenter();
	}

	/** Register hooks without performing reads on ordinary requests. */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 30 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_' . self::DETAIL_ACTION, array( $this, 'ajax_detail' ) );
	}

	/** Register only the neutral preview, last in the Booking menu. */
	public function register_menu(): void {
		if ( ! $this->preview_enabled() ) {
			return;
		}
		$capability      = $this->capability();
		$this->page_hook = (string) add_submenu_page(
			\CNWSBooking\PublicApi\CalendarUiApi::MENU_PARENT,
			__( 'Calendar Preview', 'cnws-booking-system' ),
			__( 'Calendar Preview', 'cnws-booking-system' ),
			$capability,
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/** Load component assets only on this preview screen. */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array_filter( array( $this->page_hook ) ), true ) ) {
			return;
		}
		wp_enqueue_style( 'cnwsbooking-calendar-admin', plugins_url( 'assets/css/admin-calendar.css', CNWSBOOKING_PLUGIN_FILE ), array(), cnwsbooking_asset_version( 'assets/css/admin-calendar.css' ) );
		wp_enqueue_script( 'cnwsbooking-calendar-admin', plugins_url( 'assets/js/admin-calendar.js', CNWSBOOKING_PLUGIN_FILE ), array(), cnwsbooking_asset_version( 'assets/js/admin-calendar.js' ), true );
		wp_localize_script(
			'cnwsbooking-calendar-admin',
			'CNWSBookingCalendar',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( self::DETAIL_NONCE ),
				'action'   => self::DETAIL_ACTION,
				'timezone' => wp_timezone()->getName(),
				'strings'  => array(
					'loading'   => __( 'Loading details…', 'cnws-booking-system' ),
					'error'     => __( 'The reservation details could not be loaded.', 'cnws-booking-system' ),
					'status'    => __( 'Status', 'cnws-booking-system' ),
					'partySize' => __( 'Party size', 'cnws-booking-system' ),
					'start'     => __( 'Start', 'cnws-booking-system' ),
					'end'       => __( 'End', 'cnws-booking-system' ),
					'customer'  => __( 'Customer reference', 'cnws-booking-system' ),
					'service'   => __( 'Service', 'cnws-booking-system' ),
				),
			)
		);
	}

	/** Render one bounded server projection; details remain lazy. */
	public function render_page(): void {
		if ( ! current_user_can( $this->capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to view this Calendar.', 'cnws-booking-system' ) );
		}
		try {
			$clock             = new WordPressClock();
			$now               = $clock->now();
			$state             = CalendarUiState::from_request( $this->request(), $this->presenter->config(), wp_timezone(), $now );
			$provider          = $this->projection_provider();
			$projection        = $provider->project( $state->query() );
			$filter_projection = $state->has_filters() ? $provider->project( $state->unfiltered_query() ) : $projection;
			$base_url          = admin_url( 'admin.php' );
			$navigation        = array(
				'previous'      => add_query_arg( $state->query_args( -$state->period() ), $base_url ),
				'today'         => add_query_arg( $state->query_args( 0, $now->setTimezone( $state->timezone() )->setTime( 0, 0 ) ), $base_url ),
				'next'          => add_query_arg( $state->query_args( $state->period() ), $base_url ),
				'clear_filters' => add_query_arg(
					array(
						'page'   => self::PAGE_SLUG,
						'date'   => $state->date()->format( 'Y-m-d' ),
						'mode'   => $state->mode(),
						'period' => $state->period(),
					),
					$base_url
				),
			);
			$renderer          = new CalendarRenderer( $this->presenter );
			echo $renderer->render( $projection, $filter_projection, $state, $now, $navigation ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Renderer escapes every dynamic value at its output context.
		} catch ( Throwable $error ) {
			echo '<div class="wrap"><h1>' . esc_html( $this->presenter->page_title() ) . '</h1><div class="notice notice-error"><p>' . esc_html__( 'The Calendar preview could not be loaded.', 'cnws-booking-system' ) . '</p></div></div>';
		}
	}

	/** Return one validated read-only detail payload. */
	public function ajax_detail(): void {
		check_ajax_referer( self::DETAIL_NONCE, 'nonce' );
		if ( ! current_user_can( $this->capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to view this Calendar.', 'cnws-booking-system' ) ), 403 );
			return;
		}
		$entity_type    = isset( $_POST['entity_type'] ) && is_scalar( $_POST['entity_type'] ) ? sanitize_key( wp_unslash( $_POST['entity_type'] ) ) : '';
		$reservation_id = isset( $_POST['reservation_id'] ) && is_scalar( $_POST['reservation_id'] ) ? absint( wp_unslash( $_POST['reservation_id'] ) ) : 0;
		if ( 'reservation' !== $entity_type || $reservation_id < 1 ) {
			wp_send_json_error( array( 'message' => __( 'The Calendar entity is invalid.', 'cnws-booking-system' ) ), 400 );
			return;
		}
		try {
			$detail = $this->detail_provider()->get_reservation_detail( $reservation_id );
		} catch ( Throwable $error ) {
			wp_send_json_error( array( 'message' => __( 'The reservation details could not be loaded.', 'cnws-booking-system' ) ), 500 );
			return;
		}
		if ( null === $detail ) {
			wp_send_json_error( array( 'message' => __( 'The reservation could not be found.', 'cnws-booking-system' ) ), 404 );
			return;
		}
		wp_send_json_success( $this->json_value( $detail->to_array() ) );
	}

	private function projection_provider(): CalendarProjectionProviderInterface {
		if ( null === $this->projections ) {
			$services          = $this->native_services();
			$this->projections = new CalendarProjectionService( $services['resources'], $services['allocations'], $services['reservations'], $services['phases'], $services['availability'], wp_timezone() );
		}
		return $this->projections;
	}

	private function detail_provider(): CalendarDetailProviderInterface {
		if ( null === $this->details ) {
			$services      = $this->native_services();
			$this->details = new CalendarDetailService( $services['reservations'], $services['phases'], $services['resources'] );
		}
		return $this->details;
	}

	/** Build repository adapters lazily so registration has no database cost. */
	private function native_services(): array {
		global $wpdb;
		$clock        = new WordPressClock();
		$transactions = new WpdbTransactionManager( $wpdb );
		$resources    = new NativeResourceRepository( $wpdb, $clock );
		return array(
			'resources'    => $resources,
			'allocations'  => new NativeResourceAllocationRepository( $wpdb, $clock ),
			'reservations' => new NativeReservationRepository( $wpdb, $clock ),
			'phases'       => new NativePhaseRepository( $wpdb, $clock ),
			'availability' => new NativeAvailabilityRepository( $wpdb, $resources, $transactions, $clock, wp_timezone() ),
		);
	}

	private function capability(): string {
		$capability = apply_filters( 'cnwsbooking_calendar_preview_capability', 'manage_options' );
		if ( ! is_string( $capability ) || '' === sanitize_key( $capability ) ) {
			return 'manage_options';
		}
		return sanitize_key( $capability );
	}

	/** Keep the foundation preview invisible unless development explicitly opts in. */
	private function preview_enabled(): bool {
		$enabled = defined( 'CNWSBOOKING_ENABLE_CALENDAR_PREVIEW' ) && true === CNWSBOOKING_ENABLE_CALENDAR_PREVIEW;
		return (bool) apply_filters( 'cnwsbooking_enable_calendar_preview', $enabled );
	}

	private function request(): array {
		$source = map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only Calendar view state.
		return array(
			'date'                   => isset( $source['date'] ) && is_scalar( $source['date'] ) ? sanitize_text_field( $source['date'] ) : null,
			'mode'                   => isset( $source['mode'] ) && is_scalar( $source['mode'] ) ? sanitize_key( $source['mode'] ) : null,
			'period'                 => isset( $source['period'] ) && is_scalar( $source['period'] ) ? absint( $source['period'] ) : null,
			'resource_types'         => $this->sanitize_keys( $source['resource_types'] ?? array() ),
			'resource_ids'           => $this->sanitize_ids( $source['resource_ids'] ?? array() ),
			'reservation_statuses'   => $this->sanitize_keys( $source['reservation_statuses'] ?? array() ),
			'service_definition_ids' => $this->sanitize_ids( $source['service_definition_ids'] ?? array() ),
		);
	}

	private function sanitize_keys( $values ): array {
		$values = is_array( $values ) ? $values : array( $values );
		$values = array_filter( $values, 'is_scalar' );
		return array_values( array_filter( array_map( 'sanitize_key', $values ) ) );
	}

	private function sanitize_ids( $values ): array {
		$values = is_array( $values ) ? $values : array( $values );
		$values = array_filter( $values, 'is_scalar' );
		return array_values( array_filter( array_map( 'absint', $values ) ) );
	}

	private function json_value( $value ) {
		if ( $value instanceof DateTimeInterface ) {
			return $value->format( DATE_ATOM );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = $this->json_value( $item );
			}
		}
		return $value;
	}
}
