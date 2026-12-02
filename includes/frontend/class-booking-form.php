<?php
/** Customer booking form: block, shortcode, assets and REST routes. @package CNWSBooking */

namespace CNWSBooking\Frontend;

use WP_REST_Request;
use WP_REST_Response;
use CNWSBooking\PublicApi\BookingFormApi;
use CNWSBooking\PublicApi\Result;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders one form component for the block and the shortcode.
 *
 * Assets are registered on every request but enqueued only where a block or shortcode is rendered.
 * The REST routes are public because customers are anonymous; they check the form nonce, a honeypot,
 * a minimum fill time and a per-visitor rate limit, and they never take personal data in the URL.
 */
final class BookingForm {
	public const SHORTCODE                = 'cnwsbooking_form';
	public const HANDLE                   = 'cnwsbooking-form';
	public const REST_NAME                = 'cnwsbooking/v1';
	public const NONCE_ACTION             = BookingFormApi::NONCE_ACTION;
	private const MAX_BOOKINGS_PER_WINDOW = 5;
	private const MAX_SEARCHES_PER_WINDOW = 120;
	private const MIN_FILL_MILLISECONDS   = 3000;

	/** @var BookingFormApi */ private $form;

	public function __construct( BookingFormApi $form ) {
		$this->form = $form;
	}

	public function register(): void {
		$this->form->use_renderer( array( $this, 'render' ) );
		add_action( 'init', array( $this, 'register_assets_and_block' ) );
		add_shortcode( self::SHORTCODE, array( $this, 'render_shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_for_shortcode' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_assets_and_block(): void {
		$url = plugins_url( '', CNWSBOOKING_PLUGIN_FILE );
		wp_register_style( self::HANDLE, $url . '/assets/css/booking-form.css', array(), cnwsbooking_asset_version( 'assets/css/booking-form.css' ) );
		wp_add_inline_style( self::HANDLE, self::token_css() );
		wp_register_script( self::HANDLE, $url . '/assets/js/booking-form.js', array(), cnwsbooking_asset_version( 'assets/js/booking-form.js' ), true );
		wp_register_script( self::HANDLE . '-editor', $url . '/assets/js/booking-form-block.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-server-side-render' ), cnwsbooking_asset_version( 'assets/js/booking-form-block.js' ), true );
		wp_set_script_translations( self::HANDLE . '-editor', 'cnws-booking-system' );
		if ( function_exists( 'register_block_type' ) ) {
			register_block_type( CNWSBOOKING_PLUGIN_DIR . 'assets/blocks/booking-form', array( 'render_callback' => array( $this, 'render_block' ) ) );
		}
	}

	/**
	 * The two brand colours from the settings plus every other design token with its fixed default.
	 *
	 * Paid modules may override any token with `cnwsbooking_form_tokens` or their own stylesheet on `.cnwsbooking-form`.
	 */
	public static function tokens(): array {
		$settings = FormSettings::get();
		$tokens   = array(
			'primary'      => $settings['primary_color'],
			'accent'       => $settings['accent_color'],
			'on-primary'   => '#ffffff',
			'text'         => '#1d2327',
			'muted'        => '#5b6470',
			'surface'      => '#ffffff',
			'surface-alt'  => '#f4f6f8',
			'border'       => '#d5dae0',
			'error'        => '#b32d2e',
			'success'      => '#1e7e34',
			'radius'       => '10px',
			'radius-small' => '6px',
			'gap'          => '1rem',
			'font-family'  => 'inherit',
			'font-size'    => '1rem',
			'heading-size' => '1.25rem',
			'max-width'    => '40rem',
			'focus'        => '0 0 0 3px rgba(0, 0, 0, 0.2)',
		);
		$filtered = apply_filters( 'cnwsbooking_form_tokens', $tokens );
		$clean    = array();
		foreach ( is_array( $filtered ) ? $filtered : $tokens as $name => $value ) {
			if ( is_string( $name ) && 1 === preg_match( '/^[a-z][a-z0-9-]{0,40}$/', $name ) && is_scalar( $value ) && 1 === preg_match( '/^[#(),.%\/\sa-zA-Z0-9-]{1,120}$/', (string) $value ) ) {
				$clean[ $name ] = (string) $value;
			}
		}

		return $clean;
	}

	/** CSS custom properties for the tokens; values are restricted to safe characters. */
	public static function token_css(): string {
		$css = '';
		foreach ( self::tokens() as $name => $value ) {
			$css .= '--cnwsbooking-' . $name . ':' . $value . ';';
		}

		return '.cnwsbooking-form,.cnwsbooking-search,.cnwsbooking-tokens{' . $css . '}';
	}

	public function enqueue_for_shortcode(): void {
		$post = get_post();
		if ( is_singular() && $post instanceof \WP_Post && has_shortcode( (string) $post->post_content, self::SHORTCODE ) ) {
			wp_enqueue_style( self::HANDLE );
		}
	}

	/** `[cnwsbooking_form providers="treatments_hair"]` shows only those providers' services, such as one trade's. */
	public function render_shortcode( $attributes = array() ): string {
		$attributes = shortcode_atts( array( 'providers' => '' ), is_array( $attributes ) ? $attributes : array(), self::SHORTCODE );

		return $this->render( false, BookingFormApi::provider_list( $attributes['providers'] ) );
	}

	public function render_block( $attributes = array(), string $content = '' ): string {
		$providers = BookingFormApi::provider_list( is_array( $attributes ) ? ( $attributes['providers'] ?? '' ) : '' );
		// The block editor asks for a preview through the block renderer; the live form needs the page's script and session.
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST && isset( $_GET['cnwsbooking_preview'] ) && current_user_can( 'edit_posts' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preview for editors.
			return $this->preview( $providers );
		}

		return $this->render( false, $providers );
	}

	/** The form's first step as it will look, with the real services by category, for the block editor. */
	public function preview( array $providers = array() ): string {
		$services = $this->form->catalog();
		if ( $providers ) {
			$services = array_filter( $services, static fn( array $service ): bool => in_array( strtok( (string) $service['key'], ':' ), $providers, true ) );
		}
		$groups = array();
		foreach ( $services as $service ) {
			$groups[ (string) $service['category'] ][] = $service;
		}
		$html = '<div class="cnwsbooking-form cnwsbooking-form--preview"><h2 class="cnwsbooking-form__title">' . esc_html__( 'Book a time', 'cnws-booking-system' ) . '</h2><div class="cnwsbooking-form__body">';
		if ( empty( $services ) ) {
			$html .= '<p class="cnwsbooking-form__hint">' . esc_html__( 'Online booking is not available right now.', 'cnws-booking-system' ) . ' ' . esc_html__( 'Set up services under Booking → Services and opening hours under Booking → Settings.', 'cnws-booking-system' ) . '</p>';

			return $html . '</div></div>';
		}
		$html .= '<h3 class="cnwsbooking-form__step-title">' . esc_html__( 'Choose a service', 'cnws-booking-system' ) . '</h3><div class="cnwsbooking-form__categories">';
		$first = true;
		foreach ( array_slice( $groups, 0, 6, true ) as $category => $items ) {
			/* translators: %d: number of services in the category. */
			$count = sprintf( 1 === count( $items ) ? __( '%d choice', 'cnws-booking-system' ) : __( '%d choices', 'cnws-booking-system' ), count( $items ) );
			$html .= '<details class="cnwsbooking-form__category"' . ( $first ? ' open' : '' ) . '><summary><span class="cnwsbooking-form__category-name">' . esc_html( '' !== $category ? $category : __( 'Other services', 'cnws-booking-system' ) ) . '</span><span class="cnwsbooking-form__choice-meta">' . esc_html( $count ) . '</span></summary><div class="cnwsbooking-form__choices">';
			foreach ( array_slice( $items, 0, 4 ) as $item ) {
				/* translators: %d: duration in minutes. */
				$meta  = implode( ' · ', array_filter( array( $item['duration_minutes'] > 0 ? sprintf( __( '%d min', 'cnws-booking-system' ), $item['duration_minutes'] ) : '', (string) ( $item['price'] ?? '' ) ) ) );
				$html .= '<div class="cnwsbooking-form__choice"><label><span class="cnwsbooking-form__choice-text"><span class="cnwsbooking-form__choice-label">' . esc_html( (string) $item['name'] ) . '</span>' . ( '' !== $meta ? '<span class="cnwsbooking-form__choice-meta">' . esc_html( $meta ) . '</span>' : '' ) . '</span></label></div>';
			}
			$html .= '</div></details>';
			$first = false;
		}
		$html .= '</div><p class="cnwsbooking-form__hint">' . esc_html__( 'Preview. Customers book on the published page.', 'cnws-booking-system' ) . '</p>';

		return $html . '</div></div>';
	}

	/**
	 * One container the script fills in; the configuration travels as a data attribute, not inline script.
	 *
	 * A deferred form is started by window.CNWSBookingForm.mount(), for example when a popup opens.
	 */
	public function render( bool $deferred = false, array $providers = array() ): string {
		wp_enqueue_style( self::HANDLE );
		wp_enqueue_script( self::HANDLE );
		/**
		 * Fires when a page shows the booking form, after its script is enqueued (API 1.1, 0.6.0).
		 *
		 * A module enqueues its form extension here: a script that depends on the handle cnwsbooking-form and calls
		 * window.CNWSBookingForm.extend().
		 */
		do_action( 'cnwsbooking_form_enqueue' );
		$config    = array(
			'rest'    => esc_url_raw( rest_url( self::REST_NAME . '/form' ) ),
			'locale'  => determine_locale(),
			'strings' => self::strings(),
		);
		$providers = BookingFormApi::provider_list( $providers );
		$services  = $this->form->catalog();
		if ( $providers ) {
			$config['providers'] = $providers;
			$services            = array_filter( $services, static fn( array $service ): bool => in_array( strtok( (string) $service['key'], ':' ), $providers, true ) );
		}
		$empty = empty( $services );

		return '<div class="cnwsbooking-form" data-cnwsbooking-form="' . esc_attr( (string) wp_json_encode( $config ) ) . '"' . ( $deferred ? ' data-cnwsbooking-deferred' : '' ) . '>'
			. '<p class="cnwsbooking-form__loading" aria-live="polite">' . esc_html( $empty ? __( 'Online booking is not available right now.', 'cnws-booking-system' ) : __( 'Loading the booking form…', 'cnws-booking-system' ) ) . '</p>'
			. '<noscript><p>' . esc_html__( 'Online booking needs JavaScript. Please contact us to book.', 'cnws-booking-system' ) . '</p></noscript></div>';
	}

	/** Translated texts for the script, so it needs no translation library on the page. */
	private static function strings(): array {
		return array(
			'title'         => __( 'Book a time', 'cnws-booking-system' ),
			'loading'       => __( 'Loading…', 'cnws-booking-system' ),
			'stepService'   => __( 'Choose a service', 'cnws-booking-system' ),
			'stepTime'      => __( 'Choose a date and time', 'cnws-booking-system' ),
			'stepContact'   => __( 'Your details', 'cnws-booking-system' ),
			'stepExtra'     => __( 'Anything we should know?', 'cnws-booking-system' ),
			'stepConfirm'   => __( 'Confirm your booking', 'cnws-booking-system' ),
			/* translators: 1: current step number, 2: number of steps. */
			'progress'      => __( 'Step %1$d of %2$d', 'cnws-booking-system' ),
			/* translators: %d: duration in minutes. */
			'minutes'       => __( '%d min', 'cnws-booking-system' ),
			'date'          => __( 'Date', 'cnws-booking-system' ),
			'times'         => __( 'Free times', 'cnws-booking-system' ),
			'noTimes'       => __( 'No free times on this date. Try another date.', 'cnws-booking-system' ),
			'nextDay'       => __( 'Show the next day', 'cnws-booking-system' ),
			'loadingTimes'  => __( 'Finding free times…', 'cnws-booking-system' ),
			'party'         => __( 'Number of people', 'cnws-booking-system' ),
			'name'          => __( 'Name', 'cnws-booking-system' ),
			'email'         => __( 'Email', 'cnws-booking-system' ),
			'phone'         => __( 'Phone', 'cnws-booking-system' ),
			'required'      => __( '(required)', 'cnws-booking-system' ),
			'next'          => __( 'Next', 'cnws-booking-system' ),
			'back'          => __( 'Back', 'cnws-booking-system' ),
			'book'          => __( 'Confirm booking', 'cnws-booking-system' ),
			'booking'       => __( 'Booking…', 'cnws-booking-system' ),
			'service'       => __( 'Service', 'cnws-booking-system' ),
			'when'          => __( 'Time', 'cnws-booking-system' ),
			'payment'       => __( 'Payment', 'cnws-booking-system' ),
			'payOnArrival'  => __( 'Pay on arrival', 'cnws-booking-system' ),
			'chooseService' => __( 'Choose a service.', 'cnws-booking-system' ),
			'chooseTime'    => __( 'Choose a free time.', 'cnws-booking-system' ),
			'doneTitle'     => __( 'Thank you – your booking is confirmed', 'cnws-booking-system' ),
			'doneText'      => __( 'We have sent a confirmation to your email.', 'cnws-booking-system' ),
			'bookAgain'     => __( 'Make another booking', 'cnws-booking-system' ),
			'error'         => __( 'Something went wrong. Try again.', 'cnws-booking-system' ),
			'unavailable'   => __( 'Online booking is not available right now.', 'cnws-booking-system' ),
			'honeypot'      => __( 'Leave this field empty', 'cnws-booking-system' ),
			'selected'      => __( 'selected', 'cnws-booking-system' ),
			'errorName'     => __( 'Enter your name.', 'cnws-booking-system' ),
			'errorEmail'    => __( 'Enter a valid email address.', 'cnws-booking-system' ),
			'errorPhone'    => __( 'Enter a valid phone number.', 'cnws-booking-system' ),
			/* translators: %s: field label. */
			'errorField'    => __( 'Check the field %s.', 'cnws-booking-system' ),
			'otherServices' => __( 'Other services', 'cnws-booking-system' ),
			/* translators: %d: number of services in a category. */
			'choices'       => __( '%d choices', 'cnws-booking-system' ),
			/* translators: %d: always 1. */
			'oneChoice'     => __( '%d choice', 'cnws-booking-system' ),
		);
	}

	public function register_routes(): void {
		$public = array( $this, 'can_use_form' );
		register_rest_route(
			self::REST_NAME,
			'/form/session',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_session' ),
				'permission_callback' => array( $this, 'can_open_session' ),
			)
		);
		register_rest_route(
			self::REST_NAME,
			'/form/services',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_services' ),
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			self::REST_NAME,
			'/form/service',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_service' ),
				'permission_callback' => $public,
				'args'                => array(
					'service' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		register_rest_route(
			self::REST_NAME,
			'/form/times',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_times' ),
				'permission_callback' => $public,
				'args'                => array(
					'service' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'date'    => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'party'   => array(
						'type'              => 'integer',
						'default'           => 1,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
		register_rest_route(
			self::REST_NAME,
			'/form/bookings',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_book' ),
				'permission_callback' => $public,
			)
		);
	}

	/**
	 * The session route is open to every visitor: it only hands out the form nonce and today's date.
	 *
	 * Pages with the form are often cached, so the form fetches both here instead of trusting the HTML.
	 */
	public function can_open_session(): bool {
		return true;
	}

	public function rest_session(): WP_REST_Response {
		$response = new WP_REST_Response(
			array(
				'nonce' => wp_create_nonce( self::NONCE_ACTION ),
				'today' => wp_date( 'Y-m-d' ),
			),
			200
		);
		$response->header( 'Cache-Control', 'no-store, max-age=0' );

		return $response;
	}

	/** The other form endpoints require the nonce from the session route. */
	public function can_use_form( WP_REST_Request $request ): bool {
		return $this->form->verify_nonce( (string) $request->get_header( 'x_cnwsbooking_nonce' ) );
	}

	public function rest_services(): WP_REST_Response {
		$services = array();
		foreach ( $this->form->catalog() as $service ) {
			$services[] = array_intersect_key( $service, array_flip( array( 'key', 'name', 'duration_minutes', 'price', 'description', 'category', 'category_order' ) ) );
		}

		return new WP_REST_Response( array( 'services' => $services ), 200 );
	}

	public function rest_service( WP_REST_Request $request ): WP_REST_Response {
		$service = $this->form->service( (string) $request->get_param( 'service' ) );
		if ( null === $service ) {
			return $this->error( Result::error( 'booking_service_unavailable', __( 'This service can no longer be booked online.', 'cnws-booking-system' ) ), 404 );
		}
		$fields = array_map(
			static function ( array $field ): array {
				return array_intersect_key( $field, array_flip( array( 'id', 'label', 'type', 'required', 'options', 'maxlength' ) ) );
			},
			$service['fields']
		);

		return new WP_REST_Response(
			array(
				'key'        => $service['key'],
				'name'       => $service['name'],
				'steps'      => $service['steps'],
				'fields'     => $fields,
				'party_size' => $service['party_size'],
				'payment'    => $service['payment'],
			),
			200
		);
	}

	public function rest_times( WP_REST_Request $request ): WP_REST_Response {
		if ( ! $this->form->allow( 'search', self::MAX_SEARCHES_PER_WINDOW ) ) {
			return $this->error( Result::error( 'rate_limited', __( 'Too many requests. Wait a few minutes and try again.', 'cnws-booking-system' ) ), 429 );
		}
		$answers = $request->get_param( 'answers' );
		$result  = $this->form->times( (string) $request->get_param( 'service' ), (string) $request->get_param( 'date' ), $this->scalar_map( $answers ), max( 1, (int) $request->get_param( 'party' ) ) );

		return $result->is_success() ? new WP_REST_Response( array( 'times' => $result->data() ), 200 ) : $this->error( $result, 400 );
	}

	public function rest_book( WP_REST_Request $request ): WP_REST_Response {
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : array();
		if ( '' !== trim( (string) ( $body['website'] ?? '' ) ) || (int) ( $body['elapsed'] ?? 0 ) < self::MIN_FILL_MILLISECONDS ) {
			return $this->error( Result::error( 'booking_rejected', __( 'The booking could not be sent. Try again.', 'cnws-booking-system' ) ), 400 );
		}
		if ( ! $this->form->allow( 'book', self::MAX_BOOKINGS_PER_WINDOW ) ) {
			return $this->error( Result::error( 'rate_limited', __( 'Too many bookings from this connection. Wait a few minutes and try again.', 'cnws-booking-system' ) ), 429 );
		}
		$booking = array(
			'service'    => sanitize_text_field( (string) ( $body['service'] ?? '' ) ),
			'date'       => sanitize_text_field( (string) ( $body['date'] ?? '' ) ),
			'time'       => sanitize_text_field( (string) ( $body['time'] ?? '' ) ),
			'answers'    => $this->scalar_map( $body['answers'] ?? array() ),
			'fields'     => $this->scalar_map( $body['fields'] ?? array(), true ),
			'contact'    => $this->scalar_map( $body['contact'] ?? array() ),
			'party_size' => absint( $body['party_size'] ?? 1 ),
			'payment'    => sanitize_key( (string) ( $body['payment'] ?? '' ) ),
			'command_id' => sanitize_text_field( (string) ( $body['command_id'] ?? '' ) ),
			'locale'     => sanitize_text_field( (string) ( $body['locale'] ?? '' ) ),
		);
		/**
		 * Filters a booking from the customer form before it is checked (API 1.1, 0.6.0).
		 *
		 * A module that recognises the customer sets customer_id (a card it has verified, for example by a code) and
		 * attendee_id (a card that customer may book for); an empty contact is then taken from the customer_id card. Everything in
		 * $body comes from the visitor and must be checked; Core never takes a card ID from the request itself.
		 *
		 * @param array $booking service, date, time, answers, fields, contact, party_size, command_id, locale.
		 * @param array $body    The request body as sent by the form, unchecked.
		 */
		$booking = (array) apply_filters( 'cnwsbooking_form_booking_request', $booking, $body );
		$result  = $this->form->book( $booking );
		if ( ! $result->is_success() ) {
			return $this->error( $result, 'booking_time_taken' === $result->code() ? 409 : 400 );
		}
		$summary = $result->data();

		return new WP_REST_Response(
			array(
				'service'    => $summary['service'],
				'date'       => $summary['date'],
				'date_label' => wp_date( (string) get_option( 'date_format', 'Y-m-d' ), strtotime( $summary['date'] . ' 12:00:00 ' . wp_timezone_string() ) ),
				'time'       => $summary['time'],
				'ends'       => $summary['ends'],
				'party_size' => $summary['party_size'],
				'payment'    => $summary['payment'],
				'paid_with'  => BookingFormApi::payment_text( $summary, (int) ( $summary['reservation_id'] ?? 0 ) ),
				'redirect'   => esc_url_raw( (string) ( $summary['redirect'] ?? '' ) ),
			),
			201
		);
	}

	/** Keep only scalar values with identifier keys. */
	private function scalar_map( $values, bool $multiline = false ): array {
		$clean = array();
		foreach ( is_array( $values ) ? $values : array() as $key => $value ) {
			if ( is_string( $key ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $key ) && is_scalar( $value ) ) {
				$clean[ $key ] = $multiline ? sanitize_textarea_field( (string) $value ) : sanitize_text_field( (string) $value );
			}
		}

		return $clean;
	}

	private function error( Result $result, int $status ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'code'    => $result->code(),
				'message' => $result->message(),
				'errors'  => $result->context()['errors'] ?? array(),
			),
			$status
		);
	}
}
