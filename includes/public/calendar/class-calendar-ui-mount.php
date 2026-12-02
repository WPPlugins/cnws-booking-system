<?php
/** Public reusable Calendar UI mount. @package CNWSBooking */

namespace CNWSBooking\PublicApi\Calendar;

use DateTimeInterface;
use Throwable;
use CNWSBooking\Admin\Calendar\CalendarRenderer;
use CNWSBooking\Admin\Calendar\CalendarUiState;
use CNWSBooking\Contracts\CalendarDetailProviderInterface;
use CNWSBooking\Contracts\CalendarProjectionProviderInterface;
use CNWSBooking\Infrastructure\WordPress\NativeCustomerRepository;
use CNWSBooking\Infrastructure\WordPress\NativeServiceFactory;
use CNWSBooking\PublicApi\BookingFormApi;
use CNWSBooking\PublicApi\ModuleRegistry;
use CNWSBooking\PublicApi\ReservationsApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Mounts the shared read-only shell on a module-owned WordPress admin page. */
final class CalendarUiMount {
	public const SETTLE_NOTICE = 'cnwsbooking_settled';

	/** @var string */ private $module_id;
	/** @var string */ private $page_slug;
	/** @var string */ private $capability;
	/** @var ModuleCalendarPresenterInterface */ private $presenter;
	/** @var CalendarProjectionProviderInterface */ private $projections;
	/** @var CalendarDetailProviderInterface */ private $details;
	/** @var string */ private $page_hook = '';
	/** @var bool */ private $registered  = false;
	/** @var string */ private $detail_action;
	/** @var string */ private $detail_nonce_action;
	/** @var ModuleRegistry|null */ private $registry;
	/** @var ReservationsApi|null */ private $reservations;
	/** @var string[] Resource types this Calendar shows; empty shows all. */ private $resource_types;
	/** @var \Closure|null The resource IDs this Calendar shows, when a module limits it to its own. */ private $resource_ids = null;
	/** @var NativeServiceFactory|null Customer cards for the staff's notes. */ private $factory;

	public function __construct( string $module_id, string $page_slug, string $capability, ModuleCalendarPresenterInterface $presenter, CalendarProjectionProviderInterface $projections, CalendarDetailProviderInterface $details, string $detail_action = '', string $detail_nonce_action = '', ?ModuleRegistry $registry = null, ?ReservationsApi $reservations = null, array $resource_types = array(), ?NativeServiceFactory $factory = null ) {
		$this->factory             = $factory;
		$this->resource_types      = array_values( $resource_types );
		$this->registry            = $registry;
		$this->reservations        = $reservations;
		$this->module_id           = $module_id;
		$this->page_slug           = $page_slug;
		$this->capability          = $capability;
		$this->presenter           = $presenter;
		$this->projections         = $projections;
		$this->details             = $details;
		$this->detail_action       = '' !== $detail_action ? $detail_action : 'cnwsbooking_calendar_detail_' . $module_id;
		$this->detail_nonce_action = '' !== $detail_nonce_action ? $detail_nonce_action : $this->detail_action;
	}

	/** Register the mount's scoped assets and private detail endpoint once. */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_' . $this->detail_action(), array( $this, 'ajax_detail' ) );
		if ( null !== $this->reservations ) {
			add_action( 'admin_post_' . $this->settle_action(), array( $this, 'handle_settle' ) );
		}
		if ( null !== $this->factory ) {
			add_action( 'admin_post_' . $this->notes_action(), array( $this, 'handle_notes' ) );
		}
	}

	/** Admin-post action of the drawer's notes command for this mount. */
	public function notes_action(): string {
		return 'cnwsbooking_notes_' . str_replace( '-', '_', $this->module_id );
	}

	/** Save the staff's notes for the person who comes: the note for this visit and the note on their card. */
	public function handle_notes(): void {
		if ( ! current_user_can( $this->capability ) ) {
			wp_die( esc_html__( 'You are not allowed to change bookings.', 'cnws-booking-system' ), 403 );
		}
		check_admin_referer( $this->notes_action() );
		$id       = isset( $_POST['reservation_id'] ) ? absint( wp_unslash( $_POST['reservation_id'] ) ) : 0;
		$fallback = add_query_arg( 'page', $this->page_slug, admin_url( 'admin.php' ) );
		$target   = isset( $_POST['return_to'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['return_to'] ) ), $fallback ) : $fallback;
		$detail   = $id > 0 ? $this->details->get_reservation_detail( $id ) : null;
		$card     = null === $detail || ! $this->shows( $detail->to_array() ) ? null : $this->note_card( $id );
		if ( null === $card ) {
			wp_safe_redirect( add_query_arg( self::SETTLE_NOTICE, 'notes_not_found', $target ) );
			exit;
		}
		$customers = $this->factory->customers();
		try {
			$customers->save_note( $card['id'], $id, isset( $_POST['visit_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['visit_note'] ) ) : '', get_current_user_id() );
			$customers->save_note( $card['id'], 0, isset( $_POST['card_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['card_note'] ) ) : '', get_current_user_id() );
		} catch ( Throwable $error ) {
			wp_safe_redirect( add_query_arg( self::SETTLE_NOTICE, 'notes_error', $target ) );
			exit;
		}
		wp_safe_redirect( add_query_arg( self::SETTLE_NOTICE, 'notes_saved', $target ) );
		exit;
	}

	/**
	 * A module's customer card for the person who comes (API 1.1, 0.6.0). When the filter cnwsbooking_customer_card
	 * returns an array, the drawer opens as the module's card with the booking's details on a Booking tab, and the
	 * notes and the settlement are left to the card.
	 */
	private function customer_card( int $reservation_id ): ?array {
		$card = $this->note_card( $reservation_id );
		if ( null === $card ) {
			return null;
		}
		$module_card = apply_filters( 'cnwsbooking_customer_card', null, $card['id'], $reservation_id );

		return is_array( $module_card ) ? $module_card : null;
	}

	/** The card of the person who comes to this reservation, or null when the booking has no customer card. */
	private function note_card( int $reservation_id ): ?array {
		$link = null === $this->factory ? null : $this->factory->customers()->link_for( $reservation_id );
		$card = null === $link ? null : $this->factory->customers()->find( $link['customer_id'] );

		return null === $card || $card['anonymized'] ? null : $card;
	}

	/**
	 * Drawer section and command for the staff's notes: the fixed note on the card, this visit and the three visits before.
	 *
	 * A note for a visit holds what was done, such as the hair colour and the products used, so the next visit can repeat it.
	 */
	private function notes_presentation( array $payload ): array {
		$id   = (int) ( $payload['reservation_id'] ?? 0 );
		$card = $id > 0 ? $this->note_card( $id ) : null;
		if ( null === $card ) {
			return array(
				'sections' => array(),
				'actions'  => array(),
			);
		}
		$customers = $this->factory->customers();
		$card_note = $customers->note( $card['id'] );
		$visit     = $customers->note( $card['id'], $id );
		$earlier   = array_slice( array_diff_key( $customers->visit_notes( $card['id'], 4 ), array( $id => true ) ), 0, 3, true );
		$starts    = empty( $earlier ) ? array() : $this->factory->reservations()->find_many( array_keys( $earlier ) );
		$rows      = array(
			array(
				'label' => __( 'On the card', 'cnws-booking-system' ),
				'value' => $card_note,
			),
			array(
				'label' => __( 'This visit', 'cnws-booking-system' ),
				'value' => $visit,
			),
		);
		foreach ( $earlier as $reservation_id => $note ) {
			$rows[] = array(
				'label' => isset( $starts[ $reservation_id ] ) ? (string) wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $starts[ $reservation_id ]['starts_at']->getTimestamp() ) : __( 'Earlier visit', 'cnws-booking-system' ),
				'value' => $note,
			);
		}
		$rows = array_values(
			array_filter(
				$rows,
				static function ( array $row ): bool {
					return '' !== $row['value'];
				}
			)
		);
		if ( empty( $rows ) ) {
			$rows[] = array(
				'label' => __( 'Notes', 'cnws-booking-system' ),
				'value' => __( 'None yet', 'cnws-booking-system' ),
			);
		}

		return array(
			'sections' => array(
				array(
					'title' => sprintf(
						/* translators: %s: name of the person who comes. */
						__( 'Staff notes on %s', 'cnws-booking-system' ),
						$card['name']
					),
					'rows'  => $rows,
				),
			),
			'actions'  => array(
				array(
					'kind'        => 'form',
					'label'       => '' === $card_note . $visit ? __( 'Write notes', 'cnws-booking-system' ) : __( 'Change notes', 'cnws-booking-system' ),
					'post_action' => $this->notes_action(),
					'nonce'       => wp_create_nonce( $this->notes_action() ),
					'fields'      => array( 'reservation_id' => $id ),
					'submit'      => __( 'Save notes', 'cnws-booking-system' ),
					'inputs'      => array(
						array(
							'name'      => 'visit_note',
							'type'      => 'textarea',
							'label'     => __( 'This visit, such as colour and products', 'cnws-booking-system' ),
							'value'     => $visit,
							'maxlength' => NativeCustomerRepository::NOTE_LENGTH,
						),
						array(
							'name'      => 'card_note',
							'type'      => 'textarea',
							'label'     => __( 'On the card, shown at every visit', 'cnws-booking-system' ),
							'value'     => $card_note,
							'maxlength' => NativeCustomerRepository::NOTE_LENGTH,
						),
					),
				),
			),
		);
	}

	/** Admin-post action of the drawer's "Mark as settled" command for this mount. */
	public function settle_action(): string {
		return 'cnwsbooking_settle_' . str_replace( '-', '_', $this->module_id );
	}

	/** Mark a booking as settled or remove the mark, then return to the Calendar (API 1.1). */
	public function handle_settle(): void {
		if ( ! current_user_can( $this->capability ) ) {
			wp_die( esc_html__( 'You are not allowed to change bookings.', 'cnws-booking-system' ), 403 );
		}
		check_admin_referer( $this->settle_action() );
		$id       = isset( $_POST['reservation_id'] ) ? absint( wp_unslash( $_POST['reservation_id'] ) ) : 0;
		$remove   = isset( $_POST['settle_mode'] ) && 'remove' === sanitize_key( wp_unslash( $_POST['settle_mode'] ) );
		$fallback = add_query_arg( 'page', $this->page_slug, admin_url( 'admin.php' ) );
		$target   = isset( $_POST['return_to'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['return_to'] ) ), $fallback ) : $fallback;
		$detail   = $id > 0 ? $this->details->get_reservation_detail( $id ) : null;
		if ( null === $detail || ! $this->shows( $detail->to_array() ) ) {
			wp_safe_redirect( add_query_arg( self::SETTLE_NOTICE, 'settle_not_found', $target ) );
			exit;
		}
		$result   = $remove
			? $this->reservations->unsettle( $id )
			: $this->reservations->settle(
				$id,
				array(
					'amount'   => isset( $_POST['settle_amount'] ) ? sanitize_text_field( wp_unslash( $_POST['settle_amount'] ) ) : '',
					'products' => isset( $_POST['settle_products'] ) ? sanitize_text_field( wp_unslash( $_POST['settle_products'] ) ) : '',
					'method'   => isset( $_POST['settle_method'] ) ? sanitize_key( wp_unslash( $_POST['settle_method'] ) ) : '',
					'note'     => isset( $_POST['settle_note'] ) ? sanitize_text_field( wp_unslash( $_POST['settle_note'] ) ) : '',
				)
			);
		$failures = array(
			'invalid_settlement'         => 'settle_failed',
			'reservation_not_settleable' => 'settle_cancelled',
		);
		wp_safe_redirect( add_query_arg( self::SETTLE_NOTICE, $result->is_success() ? $result->code() : ( $failures[ $result->code() ] ?? 'settle_error' ), $target ) );
		exit;
	}

	/** Keep this Calendar to the resources the Closure returns. */
	public function limit_resources( ?\Closure $resource_ids ): void {
		$this->resource_ids = $resource_ids;
	}

	/** Whether a reservation uses at least one resource of this Calendar, so modules and trades never act on each other's bookings. */
	private function shows( array $detail ): bool {
		$allowed = ScopedProjectionProvider::allowed_ids( $this->resource_ids );
		if ( empty( $this->resource_types ) && null === $allowed ) {
			return true;
		}
		foreach ( (array) ( $detail['resources'] ?? array() ) as $resource ) {
			$type_ok = empty( $this->resource_types ) || in_array( (string) ( $resource['group'] ?? '' ), $this->resource_types, true );
			$id_ok   = null === $allowed || in_array( (int) ( $resource['resource_id'] ?? $resource['id'] ?? 0 ), $allowed, true );
			if ( $type_ok && $id_ok ) {
				return true;
			}
		}

		return false;
	}

	/** Result notice after the drawer's settlement command. */
	private function settle_notice(): string {
		$code     = isset( $_GET[ self::SETTLE_NOTICE ] ) ? sanitize_key( wp_unslash( $_GET[ self::SETTLE_NOTICE ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice code.
		$messages = array(
			'reservation_settled'   => array( 'success', __( 'The booking was marked as settled.', 'cnws-booking-system' ) ),
			'reservation_unsettled' => array( 'success', __( 'The settlement was removed.', 'cnws-booking-system' ) ),
			'settle_failed'         => array( 'error', __( 'Enter an amount of zero or more and choose a payment method.', 'cnws-booking-system' ) ),
			'settle_cancelled'      => array( 'error', __( 'A cancelled reservation cannot be marked as settled.', 'cnws-booking-system' ) ),
			'settle_not_found'      => array( 'error', __( 'The booking could not be found in this calendar.', 'cnws-booking-system' ) ),
			'settle_error'          => array( 'error', __( 'The settlement could not be saved.', 'cnws-booking-system' ) ),
			'notes_saved'           => array( 'success', __( 'The notes were saved.', 'cnws-booking-system' ) ),
			'notes_not_found'       => array( 'error', __( 'Notes can only be written for a booking with a customer card.', 'cnws-booking-system' ) ),
			'notes_error'           => array( 'error', __( 'The notes could not be saved.', 'cnws-booking-system' ) ),
		);
		if ( ! isset( $messages[ $code ] ) ) {
			return '';
		}

		return '<div class="notice notice-' . esc_attr( $messages[ $code ][0] ) . ' is-dismissible"><p>' . esc_html( $messages[ $code ][1] ) . '</p></div>';
	}

	/** Drawer section and commands for the settlement of one booking. */
	private function settlement_presentation( array $payload ): array {
		$id   = (int) ( $payload['reservation_id'] ?? 0 );
		$none = array(
			'sections' => array(),
			'actions'  => array(),
		);
		if ( null === $this->reservations || $id < 1 ) {
			return $none;
		}
		$settlement = $this->reservations->settlement( $id )->data();
		// A cancelled booking cannot be settled, but a settlement made before the cancellation stays visible and can be removed.
		$cancelled = 'cancelled' === (string) ( $payload['status'] ?? '' );
		if ( $cancelled && ! is_array( $settlement ) ) {
			return $none;
		}
		$methods  = ReservationsApi::settlement_methods();
		$nonce    = wp_create_nonce( $this->settle_action() );
		$sections = array();
		$actions  = array();
		$options  = array();
		foreach ( $methods as $code => $label ) {
			$options[] = array(
				'value' => $code,
				'label' => $label,
			);
		}
		if ( is_array( $settlement ) ) {
			$rows = array(
				array(
					'label' => __( 'Treatment or service', 'cnws-booking-system' ),
					'value' => number_format_i18n( (float) $settlement['amount'], 2 ),
				),
				array(
					'label' => __( 'Products', 'cnws-booking-system' ),
					'value' => (float) ( $settlement['products'] ?? 0 ) > 0 ? number_format_i18n( (float) $settlement['products'], 2 ) : '',
				),
				array(
					'label' => __( 'Payment method', 'cnws-booking-system' ),
					'value' => $methods[ $settlement['method'] ] ?? $settlement['method'],
				),
			);
			if ( '' !== (string) $settlement['note'] ) {
				$rows[] = array(
					'label' => __( 'Note', 'cnws-booking-system' ),
					'value' => (string) $settlement['note'],
				);
			}
			$sections[] = array(
				'title' => __( 'Settled', 'cnws-booking-system' ),
				'rows'  => array_values(
					array_filter(
						$rows,
						static function ( array $row ): bool {
							return '' !== $row['value'];
						}
					)
				),
			);
			$actions[]  = array(
				'kind'        => 'post',
				'label'       => __( 'Remove settlement', 'cnws-booking-system' ),
				'post_action' => $this->settle_action(),
				'nonce'       => $nonce,
				'fields'      => array(
					'reservation_id' => $id,
					'settle_mode'    => 'remove',
				),
				'confirm'     => __( 'Remove the settlement from this booking?', 'cnws-booking-system' ),
			);
		} else {
			$sections[] = array(
				'title' => __( 'Payment', 'cnws-booking-system' ),
				'rows'  => array(
					array(
						'label' => __( 'Status', 'cnws-booking-system' ),
						'value' => __( 'Not settled', 'cnws-booking-system' ),
					),
				),
			);
		}
		if ( $cancelled ) {
			return array(
				'sections' => $sections,
				'actions'  => $actions,
			);
		}
		$actions[] = array(
			'kind'        => 'form',
			'label'       => is_array( $settlement ) ? __( 'Change settlement', 'cnws-booking-system' ) : __( 'Mark as settled', 'cnws-booking-system' ),
			'post_action' => $this->settle_action(),
			'nonce'       => $nonce,
			'fields'      => array(
				'reservation_id' => $id,
				'settle_mode'    => 'settle',
			),
			'submit'      => __( 'Save', 'cnws-booking-system' ),
			'inputs'      => array(
				array(
					'name'      => 'settle_amount',
					'type'      => 'number',
					'label'     => __( 'Treatment or service', 'cnws-booking-system' ),
					/**
						 * The amount the settlement form suggests for a booking not yet settled (API 1.1), such as a module's price.
						 *
						 * @param string $amount         Empty by default, otherwise digits with up to two decimals.
						 * @param int    $reservation_id The booking.
						 */
					'value'     => is_array( $settlement ) ? (string) $settlement['amount'] : (string) apply_filters( 'cnwsbooking_settlement_default_amount', '', $id ),
					'maxlength' => 12,
				),
				array(
					'name'      => 'settle_products',
					'type'      => 'number',
					'label'     => __( 'Products sold (optional)', 'cnws-booking-system' ),
					'value'     => is_array( $settlement ) && (float) ( $settlement['products'] ?? 0 ) > 0 ? (string) $settlement['products'] : '',
					'maxlength' => 12,
					'optional'  => true,
				),
				array(
					'name'    => 'settle_method',
					'type'    => 'select',
					'label'   => __( 'Payment method', 'cnws-booking-system' ),
					'value'   => is_array( $settlement ) ? (string) $settlement['method'] : 'card',
					'options' => $options,
				),
				array(
					'name'      => 'settle_note',
					'type'      => 'text',
					'label'     => __( 'Note (optional)', 'cnws-booking-system' ),
					'value'     => is_array( $settlement ) ? (string) $settlement['note'] : '',
					'maxlength' => 191,
				),
			),
		);

		return array(
			'sections' => $sections,
			'actions'  => $actions,
		);
	}

	/** The booking form's answers and the customer's message for the drawer. */
	private function form_section( array $payload ): array {
		$summary = null === $this->reservations ? null : ( $this->reservations->meta( (int) ( $payload['reservation_id'] ?? 0 ) )->data()['core_form'] ?? null );
		if ( ! is_array( $summary ) ) {
			return array();
		}
		$rows = array();
		// Someone booked for another person, such as a parent for a child: the business sees both.
		if ( '' !== (string) ( $summary['attendee'] ?? '' ) ) {
			$rows[] = array(
				'label' => __( 'Coming', 'cnws-booking-system' ),
				'value' => (string) $summary['attendee'],
			);
			$rows[] = array(
				'label' => __( 'Booked by', 'cnws-booking-system' ),
				'value' => (string) ( $summary['booked_by'] ?? '' ),
			);
		}
		foreach ( (array) ( $summary['answers'] ?? array() ) as $answer ) {
			$rows[] = array(
				'label' => (string) ( $answer['step'] ?? '' ),
				'value' => (string) ( $answer['label'] ?? '' ),
			);
		}
		foreach ( (array) ( $summary['fields'] ?? array() ) as $field ) {
			$rows[] = array(
				'label' => (string) ( $field['label'] ?? '' ),
				'value' => (string) ( $field['value'] ?? '' ),
			);
		}
		$rows[] = array(
			'label' => __( 'Payment', 'cnws-booking-system' ),
			'value' => BookingFormApi::payment_text( $summary, (int) ( $payload['reservation_id'] ?? 0 ) ),
		);

		return array(
			'title' => __( 'Booked online', 'cnws-booking-system' ),
			'rows'  => array_values(
				array_filter(
					$rows,
					static function ( array $row ): bool {
						return '' !== $row['label'] && '' !== $row['value'];
					}
				)
			),
		);
	}

	/** Bind the hook suffix returned by the module's add_menu/submenu call. */
	public function set_page_hook( string $page_hook ): void {
		$this->page_hook = $page_hook;
	}

	public function page_slug(): string {
		return $this->page_slug;
	}

	public function capability(): string {
		return $this->capability;
	}

	public function detail_action(): string {
		return $this->detail_action;
	}

	public function detail_nonce_action(): string {
		return $this->detail_nonce_action;
	}

	/** Enqueue shared assets only on the bound module page. */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( '' === $this->page_hook || $hook_suffix !== $this->page_hook ) {
			return;
		}
		$this->enqueue_shared_assets();
	}

	/** Explicitly enqueue the shared assets without exposing their paths. */
	public function enqueue_shared_assets(): void {
		wp_enqueue_style( 'cnwsbooking-calendar-admin', plugins_url( 'assets/css/admin-calendar.css', CNWSBOOKING_PLUGIN_FILE ), array(), cnwsbooking_asset_version( 'assets/css/admin-calendar.css' ) );
		wp_enqueue_script( 'cnwsbooking-calendar-admin', plugins_url( 'assets/js/admin-calendar.js', CNWSBOOKING_PLUGIN_FILE ), array(), cnwsbooking_asset_version( 'assets/js/admin-calendar.js' ), true );
		wp_localize_script(
			'cnwsbooking-calendar-admin',
			'CNWSBookingCalendar',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'postUrl'  => admin_url( 'admin-post.php' ),
				'nonce'    => wp_create_nonce( $this->detail_nonce_action() ),
				'action'   => $this->detail_action(),
				'timezone' => wp_timezone()->getName(),
				'strings'  => $this->default_detail_labels(),
			)
		);
	}

	/** Echo a capability-checked module page callback. */
	public function render_page(): void {
		if ( ! current_user_can( $this->capability ) ) {
			wp_die( esc_html__( 'You are not allowed to view this Calendar.', 'cnws-booking-system' ) );
		}
		echo $this->render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CalendarRenderer escapes output contextually.
	}

	/** Return the shared shell HTML for a sanitized request. */
	public function render( ?array $request = null ): string {
		try {
			$now               = new \DateTimeImmutable( 'now', wp_timezone() );
			$state             = CalendarUiState::from_request( null === $request ? $this->request() : $request, $this->presenter->config(), wp_timezone(), $now );
			$projection        = $this->projections->project( $state->query() );
			$filter_projection = $state->has_filters() ? $this->projections->project( $state->unfiltered_query() ) : $projection;
			$base_url          = admin_url( 'admin.php' );
			$navigation        = array(
				'previous'      => add_query_arg( array_merge( $state->query_args( -$state->period() ), array( 'page' => $this->page_slug ) ), $base_url ),
				'today'         => add_query_arg( array_merge( $state->query_args( 0, $now->setTimezone( $state->timezone() )->setTime( 0, 0 ) ), array( 'page' => $this->page_slug ) ), $base_url ),
				'next'          => add_query_arg( array_merge( $state->query_args( $state->period() ), array( 'page' => $this->page_slug ) ), $base_url ),
				'clear_filters' => add_query_arg(
					array(
						'page'   => $this->page_slug,
						'date'   => $state->date()->format( 'Y-m-d' ),
						'mode'   => $state->mode(),
						'period' => $state->period(),
					),
					$base_url
				),
			);
			return $this->settle_notice() . ( new CalendarRenderer( $this->presenter, $this->page_slug, $this->module_id ) )->render( $projection, $filter_projection, $state, $now, $navigation );
		} catch ( Throwable $error ) {
			return '<div class="wrap"><h1>' . esc_html( $this->presenter->page_title() ) . '</h1><div class="notice notice-error"><p>' . esc_html__( 'The Calendar could not be loaded.', 'cnws-booking-system' ) . '</p></div></div>';
		}
	}

	/** Return one secured, presenter-enriched drawer payload. */
	public function ajax_detail(): void {
		check_ajax_referer( $this->detail_nonce_action(), 'nonce' );
		if ( ! current_user_can( $this->capability ) ) {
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
			$detail = $this->details->get_reservation_detail( $reservation_id );
		} catch ( Throwable $error ) {
			wp_send_json_error( array( 'message' => __( 'The reservation details could not be loaded.', 'cnws-booking-system' ) ), 500 );
			return;
		}
		$payload = null === $detail ? null : $detail->to_array();
		if ( null === $payload || ! $this->shows( $payload ) ) {
			wp_send_json_error( array( 'message' => __( 'The reservation could not be found.', 'cnws-booking-system' ) ), 404 );
			return;
		}
		$payload['linked']         = $this->linked_records( $payload['links'] ?? array() );
		$payload['reservation_id'] = $reservation_id;
		$presentation              = $this->presenter->detail_presentation( $payload );
		$settlement                = $this->settlement_presentation( $payload );
		$form                      = $this->form_section( $payload );
		$card                      = $this->customer_card( $reservation_id );
		// With a customer card the notes and the settlement are on the card, where the treatment is also timed.
		$none                     = array(
			'sections' => array(),
			'actions'  => array(),
		);
		$notes                    = null === $card ? $this->notes_presentation( $payload ) : $none;
		$settlement               = null === $card ? $settlement : $none;
		$presentation['sections'] = array_merge( is_array( $presentation['sections'] ?? null ) ? $presentation['sections'] : array(), $form ? array( $form ) : array(), $notes['sections'], $settlement['sections'] );
		$presentation['actions']  = self::detail_actions( array_merge( is_array( $presentation['actions'] ?? null ) ? $presentation['actions'] : array(), $notes['actions'], $settlement['actions'] ) );
		/**
		 * Buttons a module adds to a booking's drawer (API 1.1), each { label, data: { attribute => value } }.
		 *
		 * @param array $buttons        Empty by default.
		 * @param int   $reservation_id The booking.
		 * @param bool  $has_card       Whether the drawer shows a customer card.
		 */
		$presentation['buttons']  = array_values( (array) apply_filters( 'cnwsbooking_calendar_detail_buttons', array(), $reservation_id, null !== $card ) );
		$payload['presentation']  = $presentation;
		$payload['customer_card'] = $card;
		wp_send_json_success( $this->json_value( $payload ) );
	}

	/**
	 * Describe the reservation's links through the hosts that registered their type, for the drawer.
	 *
	 * @return array<int,array{type:string,context:string,label:string,url:string,status:string}>
	 */
	private function linked_records( array $links ): array {
		if ( null === $this->registry || empty( $links ) ) {
			return array();
		}
		$contexts = array();
		foreach ( $this->registry->host_contexts() as $context ) {
			$contexts[ $context['type'] ] = $context['label'];
		}
		$linked = array();
		foreach ( $links as $link ) {
			$type = (string) ( $link['type'] ?? '' );
			$key  = (string) ( $link['key'] ?? '' );
			if ( ! isset( $contexts[ $type ] ) ) {
				continue;
			}
			$described = $this->registry->describe_host_context( $type, array( $key ) );
			$record    = $described->is_success() ? ( $described->data()[ $key ] ?? null ) : null;
			if ( null !== $record ) {
				$linked[] = array(
					'type'    => $type,
					'context' => $contexts[ $type ],
					'label'   => $record['label'],
					'url'     => $record['url'],
					'status'  => $record['status'],
				);
			}
		}

		return $linked;
	}

	/**
	 * Keep only well-formed module drawer actions.
	 *
	 * `reschedule` renders a date/time form that asks the module's AJAX preflight before its
	 * admin-post command may be submitted; `post` renders one confirmed admin-post button;
	 * `form` renders up to eight text, email, tel, number, select or textarea `inputs` behind a toggle; a textarea holds
	 * up to 2000 characters, the others 191.
	 * Core renders and submits them; the module checks capability, nonce and ownership.
	 */
	public static function detail_actions( $actions ): array {
		$clean = array();
		$name  = static fn( $value ): bool => is_string( $value ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,99}$/', $value );
		$text  = static fn( $value ): string => is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
		foreach ( is_array( $actions ) ? $actions : array() as $action ) {
			$kind = is_array( $action ) ? ( $action['kind'] ?? '' ) : '';
			if ( ! in_array( $kind, array( 'reschedule', 'post', 'form' ), true ) || ! $name( $action['post_action'] ?? null ) || '' === $text( $action['label'] ?? '' ) || '' === $text( $action['nonce'] ?? '' ) ) {
				continue;
			}
			$fields = array();
			foreach ( is_array( $action['fields'] ?? null ) ? $action['fields'] : array() as $key => $value ) {
				if ( is_string( $key ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $key ) && is_scalar( $value ) ) {
					$fields[ $key ] = (string) $value;
				}
			}
			$item = array(
				'kind'        => $kind,
				'label'       => $text( $action['label'] ),
				'post_action' => $action['post_action'],
				'nonce'       => $text( $action['nonce'] ),
				'fields'      => $fields,
				'submit'      => $text( $action['submit'] ?? $action['label'] ),
				'confirm'     => $text( $action['confirm'] ?? '' ),
			);
			if ( 'reschedule' === $kind ) {
				$date = $text( $action['date'] ?? '' );
				$time = $text( $action['time'] ?? '' );
				if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || 1 !== preg_match( '/^\d{2}:\d{2}$/', $time ) ) {
					continue;
				}
				$item['date']             = $date;
				$item['time']             = $time;
				$item['preflight_action'] = $name( $action['preflight_action'] ?? null ) ? $action['preflight_action'] : '';
				$item['texts']            = array();
				foreach ( array( 'date', 'time', 'checking', 'choose', 'error' ) as $key ) {
					$item['texts'][ $key ] = $text( $action['texts'][ $key ] ?? '' );
				}
			}
			if ( 'form' === $kind ) {
				$item['inputs'] = array();
				foreach ( is_array( $action['inputs'] ?? null ) ? array_slice( $action['inputs'], 0, 8 ) : array() as $input ) {
					$type = is_array( $input ) ? (string) ( $input['type'] ?? 'text' ) : '';
					if ( ! $name( $input['name'] ?? null ) || ! in_array( $type, array( 'text', 'email', 'tel', 'number', 'select', 'textarea' ), true ) || '' === $text( $input['label'] ?? '' ) || isset( $fields[ $input['name'] ] ) ) {
						continue;
					}
					$clean_input = array(
						'name'      => $input['name'],
						'type'      => $type,
						'label'     => $text( $input['label'] ),
						'value'     => 'textarea' === $type && is_scalar( $input['value'] ?? '' ) ? sanitize_textarea_field( (string) ( $input['value'] ?? '' ) ) : $text( $input['value'] ?? '' ),
						'maxlength' => min( 'textarea' === $type ? 2000 : 191, max( 1, (int) ( $input['maxlength'] ?? 191 ) ) ),
						'optional'  => ! empty( $input['optional'] ),
					);
					if ( 'select' === $type ) {
						$clean_input['options'] = array();
						foreach ( is_array( $input['options'] ?? null ) ? $input['options'] : array() as $option ) {
							if ( is_array( $option ) && '' !== $text( $option['value'] ?? '' ) && '' !== $text( $option['label'] ?? '' ) ) {
								$clean_input['options'][] = array(
									'value' => $text( $option['value'] ),
									'label' => $text( $option['label'] ),
								);
							}
						}
						if ( empty( $clean_input['options'] ) ) {
							continue;
						}
					}
					$item['inputs'][] = $clean_input;
				}
				if ( empty( $item['inputs'] ) ) {
					continue;
				}
			}
			$clean[] = $item;
		}

		return $clean;
	}

	private function request(): array {
		$source = map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only Calendar view state.
		return array(
			'date'                   => isset( $source['date'] ) && is_scalar( $source['date'] ) ? sanitize_text_field( $source['date'] ) : null,
			'initial_date'           => isset( $source['initial_date'] ) && is_scalar( $source['initial_date'] ) ? sanitize_text_field( $source['initial_date'] ) : null,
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
		return array_values( array_filter( array_map( 'sanitize_key', array_filter( $values, 'is_scalar' ) ) ) );
	}

	private function sanitize_ids( $values ): array {
		$values = is_array( $values ) ? $values : array( $values );
		return array_values( array_filter( array_map( 'absint', array_filter( $values, 'is_scalar' ) ) ) );
	}

	private function default_detail_labels(): array {
		return array(
			'loading'      => __( 'Loading details…', 'cnws-booking-system' ),
			'error'        => __( 'The reservation details could not be loaded.', 'cnws-booking-system' ),
			'status'       => __( 'Status', 'cnws-booking-system' ),
			// The drawer shows these instead of the stored status value.
			'statusNames'  => array(
				'pending'   => __( 'Pending', 'cnws-booking-system' ),
				'confirmed' => __( 'Confirmed', 'cnws-booking-system' ),
				'cancelled' => __( 'Cancelled', 'cnws-booking-system' ),
				'completed' => __( 'Completed', 'cnws-booking-system' ),
			),
			'partySize'    => __( 'Party size', 'cnws-booking-system' ),
			'start'        => __( 'Start', 'cnws-booking-system' ),
			'end'          => __( 'End', 'cnws-booking-system' ),
			'customer'     => __( 'Customer reference', 'cnws-booking-system' ),
			'contactName'  => __( 'Customer', 'cnws-booking-system' ),
			'phone'        => __( 'Phone', 'cnws-booking-system' ),
			'email'        => __( 'Email', 'cnws-booking-system' ),
			'service'      => __( 'Service', 'cnws-booking-system' ),
			'changeTime'   => __( 'Change time', 'cnws-booking-system' ),
			'editCustomer' => __( 'Edit customer', 'cnws-booking-system' ),
		);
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
