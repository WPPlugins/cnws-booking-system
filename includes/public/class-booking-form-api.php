<?php
/** Public customer booking form contract (API 1.1). @package CNWSBooking */

namespace CNWSBooking\PublicApi;

use DateTimeImmutable;
use Throwable;
use CNWSBooking\Frontend\FormSettings;
use CNWSBooking\Infrastructure\WordPress\NativeServiceFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core's one customer booking form and the providers that fill it.
 *
 * A provider (the built-in simple calendar, Treatments, later Restaurant) supplies its services, the candidate
 * resources per requirement and optional extra steps. Core owns the form, the free-time search, the booking
 * command, the mails and the styling. Several providers may be registered: the form shows the services of every
 * available non-fallback provider and uses fallback providers only when no other provider offers a service.
 */
final class BookingFormApi {
	public const PRODUCER     = 'cnwsbooking_form';
	public const NONCE_ACTION = 'cnwsbooking_form';
	private const WINDOW      = 600;
	private const IDENTIFIER  = '/^[a-z][a-z0-9_]{0,63}$/';
	private const FIELD_TYPES = array( 'text', 'textarea', 'email', 'tel', 'number', 'select', 'checkbox' );

	/** @var array<string,array> */ private $providers       = array();
	/** @var array<string,array> */ private $payment_methods = array();
	/** @var AvailabilityApi */ private $availability;
	/** @var ReservationsApi */ private $reservations;
	/** @var NativeServiceFactory */ private $factory;
	/** @var callable|null Core's form markup; set by the frontend when it registers. */ private $renderer;

	public function __construct( AvailabilityApi $availability, ReservationsApi $reservations, NativeServiceFactory $factory ) {
		$this->factory      = $factory;
		$this->availability = $availability;
		$this->reservations = $reservations;
	}

	/** @internal Core's frontend hands over how the form is drawn. */
	public function use_renderer( callable $renderer ): void {
		$this->renderer = $renderer;
	}

	/**
	 * The booking form's markup with its assets enqueued, for a module that shows the form in its own place, such as a
	 * popup (API 1.1, 0.6.0). A deferred form waits for `window.CNWSBookingForm.mount( element, { service, date } )`
	 * instead of starting when the page loads. Empty before `init`.
	 */
	public function render_form( bool $deferred = false, array $providers = array() ): string {
		return null === $this->renderer ? '' : (string) call_user_func( $this->renderer, $deferred, $providers );
	}

	/**
	 * Provider IDs from a shortcode or block attribute, such as "treatments_hair, courts": the form shows only their
	 * services. Empty shows every provider's.
	 *
	 * @param mixed $value Comma-separated IDs or a list.
	 * @return string[]
	 */
	public static function provider_list( $value ): array {
		$ids = is_array( $value ) ? $value : explode( ',', (string) $value );

		return array_values( array_unique( array_filter( array_map( static fn( $id ): string => sanitize_key( trim( (string) $id ) ), $ids ), static fn( string $id ): bool => 1 === preg_match( self::IDENTIFIER, $id ) ) ) );
	}

	/**
	 * Whether a request carries the form's nonce (from the form's session route, header X-CNWSBooking-Nonce).
	 *
	 * A module's own form routes use this as their permission check, like Core's form routes.
	 */
	public function verify_nonce( string $nonce ): bool {
		return '' !== $nonce && false !== wp_verify_nonce( $nonce, self::NONCE_ACTION );
	}

	/**
	 * Count one action of this visitor and say whether it is still allowed: at most $limit per bucket in ten minutes.
	 *
	 * The visitor's address is hashed and never stored. A module uses its own bucket names, for example for codes.
	 */
	public function allow( string $bucket, int $limit ): bool {
		$key   = 'cnwsbooking_rl_' . sanitize_key( $bucket ) . '_' . substr( hash_hmac( 'sha256', $this->client_address(), wp_salt( 'nonce' ) ), 0, 32 );
		$now   = time();
		$entry = get_transient( $key );
		if ( ! is_array( $entry ) || (int) ( $entry['until'] ?? 0 ) <= $now ) {
			$entry = array(
				'count' => 0,
				'until' => $now + self::WINDOW,
			);
		}
		if ( (int) $entry['count'] >= $limit ) {
			return false;
		}
		$entry['count'] = (int) $entry['count'] + 1;
		set_transient( $key, $entry, max( 1, (int) $entry['until'] - $now ) );

		return true;
	}

	/** The visitor's address for the rate limit. */
	private function client_address(): string {
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		/**
		 * Filters the visitor address used for the booking form's rate limit (API 1.1).
		 *
		 * Behind a trusted proxy or CDN every visitor arrives from the proxy's address; return the client address
		 * the proxy forwards. Only trust a header your own proxy sets, never one the visitor can send.
		 *
		 * @param string $address REMOTE_ADDR.
		 */
		$filtered = (string) apply_filters( 'cnwsbooking_form_client_ip', $address );

		return false !== filter_var( $filtered, FILTER_VALIDATE_IP ) ? $filtered : $address;
	}

	/**
	 * Register a way to pay online when booking (API 1.1). Core takes no payments itself.
	 *
	 * Keys: id, label (string or Closure), available (callable( string $provider_id, int $definition_id ): bool),
	 * required (callable(): bool, whether customers must pay this way) and start (callable( int $reservation_id,
	 * array $summary ): array). The booking waits as pending, holding its time and sending no mail, until the module calls
	 * confirm_payment(). start returns { redirect: URL } to send the customer to payment, or { confirm: true } when
	 * there is nothing to pay; anything else cancels the booking. It can run twice for a retried submit.
	 */
	public function register_payment_method( array $method ): Result {
		$id = sanitize_key( (string) ( $method['id'] ?? '' ) );
		if ( '' === $id || 'on_arrival' === $id || ! is_callable( $method['available'] ?? null ) || ! is_callable( $method['start'] ?? null ) ) {
			return Result::error( 'payment_method_invalid', __( 'The payment method is not complete.', 'cnws-booking-system' ) );
		}
		$this->payment_methods[ $id ] = array(
			'id'        => $id,
			'label'     => $method['label'] ?? $id,
			'available' => $method['available'],
			'required'  => is_callable( $method['required'] ?? null ) ? $method['required'] : static fn(): bool => false,
			'start'     => $method['start'],
		);

		return Result::success( 'payment_method_registered', array( 'id' => $id ) );
	}

	/** The form's two base colours, as hex: primary (buttons and choices) and accent (hover). */
	public function brand_colours(): array {
		$settings = FormSettings::get();

		return array(
			'primary' => (string) $settings['primary_color'],
			'accent'  => (string) $settings['accent_color'],
		);
	}

	/**
	 * Change the form's base colours, for a module that designs the form instead of the Booking form settings. A colour
	 * left out keeps its value; an invalid one is refused.
	 */
	public function set_brand_colours( array $colours ): Result {
		$settings = FormSettings::get();
		$keys     = array(
			'primary' => 'primary_color',
			'accent'  => 'accent_color',
		);
		foreach ( $keys as $name => $key ) {
			if ( ! array_key_exists( $name, $colours ) ) {
				continue;
			}
			$colour = sanitize_hex_color( (string) $colours[ $name ] );
			if ( ! is_string( $colour ) || '' === $colour ) {
				return Result::error( 'invalid_brand_colour', __( 'Choose a colour.', 'cnws-booking-system' ), array( 'colour' => $name ) );
			}
			$settings[ $key ] = strtolower( $colour );
		}
		FormSettings::save( $settings );

		return Result::success( 'brand_colours_saved', $this->brand_colours() );
	}

	/**
	 * The customer card of the person using the form, or 0: one a module recognised, such as by a code sent to their
	 * email, otherwise the card with the signed-in user's email. Modules use it for what belongs to a person, such as a
	 * punch card or a membership.
	 */
	public function visitor_customer(): int {
		/**
		 * The customer card of the person using the booking form, when a module recognised them.
		 *
		 * @param int $customer_id 0 when not recognised.
		 */
		$recognised = (int) apply_filters( 'cnwsbooking_form_visitor_customer', 0 );
		if ( $recognised > 0 ) {
			return $recognised;
		}
		$user  = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$email = null !== $user && ! empty( $user->ID ) ? (string) $user->user_email : '';
		foreach ( '' !== $email ? $this->factory->customers()->find_by_email( $email ) : array() as $card ) {
			if ( empty( $card['anonymized'] ) ) {
				return (int) $card['id'];
			}
		}

		return 0;
	}

	/**
	 * How a form booking is paid, as its mails and the calendar show it: on arrival, or online through the payment
	 * method the customer chose. The payment method's module can say more, such as a deposit and what is left to pay.
	 */
	public static function payment_text( array $summary, int $reservation_id ): string {
		$payment = (string) ( $summary['payment'] ?? '' );
		$text    = '' === $payment || 'on_arrival' === $payment ? __( 'Pay on arrival', 'cnws-booking-system' ) : __( 'Paid online', 'cnws-booking-system' );

		/**
		 * Change how a form booking's payment is described in its mails and in the calendar.
		 *
		 * @param string $text           The text.
		 * @param int    $reservation_id The booking.
		 * @param array  $summary        The form summary; `payment` is on_arrival or a payment method ID.
		 */
		return (string) apply_filters( 'cnwsbooking_payment_text', $text, $reservation_id, $summary );
	}

	/** The online choices for one service as { options: [ { id, label } ], required }; empty options means pay on arrival. */
	public function payment_options( string $provider_id, int $definition_id ): array {
		$options  = array();
		$required = false;
		foreach ( $this->payment_methods as $method ) {
			if ( call_user_func( $method['available'], $provider_id, $definition_id ) ) {
				$options[] = array(
					'id'    => $method['id'],
					'label' => is_callable( $method['label'] ) ? (string) call_user_func( $method['label'] ) : (string) $method['label'],
				);
				$required  = $required || (bool) call_user_func( $method['required'] );
			}
		}

		return array(
			'options'  => $options,
			'required' => $required,
		);
	}

	/**
	 * A pending booking was paid: it becomes confirmed, and the mails and module hooks of a new booking run now.
	 *
	 * @return bool False when the booking is no longer waiting, for example when its time ran out.
	 */
	public function confirm_payment( int $reservation_id ): bool {
		$summary = $this->summary( $reservation_id );
		if ( null === $summary || 'on_arrival' === (string) ( $summary['payment'] ?? 'on_arrival' ) || ! $this->reservations->confirm( $reservation_id )->is_success() ) {
			return false;
		}
		$this->reservations->enable_notifications( $reservation_id );
		/** This action is documented in book(). */
		do_action( 'cnwsbooking_form_booking_created', $reservation_id, $summary );

		return true;
	}

	/**
	 * Register a provider.
	 *
	 * Keys: provider_id, label (string or Closure), availability_scope, services (callable(): list of
	 * { definition_id, name, duration_minutes?, description?, category?, category_order? }; the form groups services
	 * under their category name, categories in category_order), candidates (callable( int $definition_id,
	 * array $answers ): [phase][requirement_key] => resource IDs). Optional: fallback (bool), available
	 * (callable(): bool, for example a licence gate), steps (callable( int $definition_id ): list of steps),
	 * slot_options (callable( int $definition_id, array $answers ): preferred_resource_ids and
	 * balance_resource_types) and party_size (callable( int $definition_id ): largest party, 0 to not ask).
	 */
	public function register_provider( array $provider ): Result {
		$id    = (string) ( $provider['provider_id'] ?? '' );
		$label = $provider['label'] ?? '';
		$scope = (string) ( $provider['availability_scope'] ?? '' );
		$valid = 1 === preg_match( self::IDENTIFIER, $id ) && 1 === preg_match( '/^[a-z][a-z0-9_-]{0,63}$/', $scope )
			&& ( $label instanceof \Closure || ( is_string( $label ) && '' !== trim( $label ) ) )
			&& is_callable( $provider['services'] ?? null ) && is_callable( $provider['candidates'] ?? null );
		foreach ( array( 'available', 'steps', 'slot_options', 'party_size' ) as $optional ) {
			$valid = $valid && ( ! isset( $provider[ $optional ] ) || is_callable( $provider[ $optional ] ) );
		}
		if ( ! $valid ) {
			return Result::error( 'invalid_booking_provider', __( 'The booking form provider description is invalid.', 'cnws-booking-system' ), array( 'provider_id' => $id ) );
		}
		$this->providers[ $id ] = array(
			'provider_id'        => $id,
			'label'              => $label,
			'availability_scope' => $scope,
			'fallback'           => ! empty( $provider['fallback'] ),
			'services'           => $provider['services'],
			'candidates'         => $provider['candidates'],
			'available'          => $provider['available'] ?? null,
			'steps'              => $provider['steps'] ?? null,
			'slot_options'       => $provider['slot_options'] ?? null,
			'party_size'         => $provider['party_size'] ?? null,
		);

		return Result::success( 'booking_provider_registered', array( 'provider_id' => $id ) );
	}

	/** Registered provider IDs, in registration order. */
	public function provider_ids(): array {
		return array_keys( $this->providers );
	}

	/** Whether a provider's services are on the form right now. */
	public function is_shown( string $provider_id ): bool {
		foreach ( $this->catalog() as $service ) {
			if ( $service['provider_id'] === $provider_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Services shown on the form: every available non-fallback provider's, or the fallback providers' when none has any.
	 *
	 * @return array<int,array{key:string,provider_id:string,definition_id:int,name:string,duration_minutes:int,description:string,category:string,category_order:int}>
	 */
	public function catalog(): array {
		$primary  = array();
		$fallback = array();
		foreach ( $this->providers as $provider ) {
			if ( null !== $provider['available'] && ! call_user_func( $provider['available'] ) ) {
				continue;
			}
			$services = $this->provider_services( $provider );
			if ( $provider['fallback'] ) {
				$fallback = array_merge( $fallback, $services );
			} else {
				$primary = array_merge( $primary, $services );
			}
		}

		return empty( $primary ) ? $fallback : $primary;
	}

	/** One service with its steps, extra fields and party question, or null when it is not on the form. */
	public function service( string $key ): ?array {
		foreach ( $this->catalog() as $service ) {
			if ( $service['key'] !== $key ) {
				continue;
			}
			$provider              = $this->providers[ $service['provider_id'] ];
			$service['steps']      = $this->steps( $provider, $service['definition_id'] );
			$service['fields']     = $this->fields( $provider, $service['definition_id'] );
			$service['party_size'] = null === $provider['party_size'] ? 0 : max( 0, min( 999, (int) call_user_func( $provider['party_size'], $service['definition_id'] ) ) );
			$service['payment']    = $this->payment_options( $service['provider_id'], $service['definition_id'] );

			return $service;
		}

		return null;
	}

	/**
	 * Free start times for one service on one day as `{ time, ends, label }`.
	 *
	 * Uses Core's free-time search with the provider's candidates; `cnwsbooking_form_slots` may drop or label times.
	 */
	public function times( string $key, string $date, array $answers = array(), int $party_size = 1 ): Result {
		$prepared = $this->prepare( $key, $date, $answers, $party_size );
		if ( $prepared instanceof Result ) {
			return $prepared;
		}
		$times = array();
		foreach ( $prepared['slots'] as $slot ) {
			$times[] = array(
				'time'  => $slot['time'],
				'ends'  => $slot['ends'],
				'label' => $slot['label'],
			);
		}

		return Result::success( 'booking_times_found', $times, '', array( 'date' => $date ) );
	}

	/**
	 * Book one free time from the customer form.
	 *
	 * Request keys: service, date (Y-m-d), time (H:i), answers, fields, contact { name, email, phone }, payment, party_size,
	 * command_id (8–64 letters, digits or dashes, kept for retries) and optional locale. The chosen time is searched
	 * again, checked with preflight and created atomically, so a time taken meanwhile is refused.
	 *
	 * Customer cards: customer_id is the card of the person booking and attendee_id the card of the person who comes;
	 * the caller has verified both (Core's form only sets them through cnwsbooking_form_booking_request). A contact
	 * field left empty is taken from the customer_id card. Without customer_id the booking joins the card with the
	 * same phone and email, or a new card is made.
	 */
	public function book( array $request ): Result {
		$command_id = (string) ( $request['command_id'] ?? '' );
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{8,64}$/D', $command_id ) ) {
			return $this->invalid( array( 'form' => __( 'The booking could not be sent. Reload the page and try again.', 'cnws-booking-system' ) ) );
		}
		// A retried submit (for example after a lost response) returns the booking it already made.
		$existing = $this->factory->reservations()->find_by_idempotency_key( \CNWSBooking\Core\IdempotencyKey::from_command( self::PRODUCER, $command_id )->value() );
		$summary  = null === $existing ? null : $this->summary( (int) $existing['id'] );
		if ( null !== $summary ) {
			$waiting = 'on_arrival' !== (string) ( $summary['payment'] ?? 'on_arrival' ) && 'pending' === (string) $existing['status'];

			return $waiting ? $this->start_payment( (int) $existing['id'], $summary ) : Result::success( 'booking_created', $summary, '', array( 'reservation_id' => (int) $existing['id'] ) );
		}
		$key     = (string) ( $request['service'] ?? '' );
		$service = $this->service( $key );
		if ( null === $service ) {
			return Result::error( 'booking_service_unavailable', __( 'This service can no longer be booked online.', 'cnws-booking-system' ) );
		}
		$party   = max( 1, (int) ( $request['party_size'] ?? 1 ) );
		$errors  = array();
		$contact = $this->contact( $this->contact_input( $request ), $errors );
		$fields  = $this->field_values( $service['fields'], is_array( $request['fields'] ?? null ) ? $request['fields'] : array(), $errors );
		if ( $service['party_size'] > 0 && $party > $service['party_size'] ) {
			$errors['party_size'] = sprintf(
				/* translators: %d: largest party that can be booked online. */
				__( 'Online booking takes up to %d people.', 'cnws-booking-system' ),
				$service['party_size']
			);
		}
		$choices = $service['payment'];
		$payment = sanitize_key( (string) ( $request['payment'] ?? '' ) );
		if ( ! in_array( $payment, array_column( $choices['options'], 'id' ), true ) ) {
			if ( $choices['required'] ) {
				$errors['payment'] = __( 'Choose how to pay.', 'cnws-booking-system' );
			}
			$payment = 'on_arrival';
		}
		$people = $this->people( $request, $errors );
		$errors = (array) apply_filters( 'cnwsbooking_form_validate', $errors, $request, $service['definition_id'], $service['provider_id'] );
		if ( ! empty( $errors ) ) {
			return $this->invalid( $errors );
		}
		$time    = (string) ( $request['time'] ?? '' );
		$date    = (string) ( $request['date'] ?? '' );
		$answers = is_array( $request['answers'] ?? null ) ? $request['answers'] : array();
		if ( 1 !== preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/D', $time ) ) {
			return $this->invalid( array( 'time' => __( 'This time cannot be booked. Choose another time.', 'cnws-booking-system' ) ) );
		}
		$prepared = $this->prepare( $key, $date, $answers, $party );
		$taken    = Result::error( 'booking_time_taken', __( 'Sorry, this time was just taken. Choose another time.', 'cnws-booking-system' ) );
		if ( $prepared instanceof Result ) {
			// prepare() answers "no times" with an empty success; for a booking that means the time is gone.
			return $prepared->is_success() ? $taken : $prepared;
		}
		$slot = null;
		foreach ( $prepared['slots'] as $candidate ) {
			if ( $candidate['time'] === $time ) {
				$slot = $candidate;
				break;
			}
		}
		if ( null === $slot ) {
			return $taken;
		}
		$provider = $this->providers[ $service['provider_id'] ];
		$starts   = $date . ' ' . $time . ':00';
		$context  = array(
			'party_size'                       => $party,
			'availability_scope'               => $provider['availability_scope'],
			'allow_soft_availability_override' => false,
		);
		if ( ! $this->reservations->preflight_from_definition( $service['definition_id'], $starts, $slot['assignments'], $context )->is_success() ) {
			return $taken;
		}
		$locale = (string) ( $request['locale'] ?? '' );
		if ( 1 === preg_match( '/^[a-z]{2}(_[A-Z]{2})?$/D', $locale ) ) {
			$contact['locale'] = $locale;
		}
		$created = $this->reservations->create_from_definition(
			$service['definition_id'],
			$starts,
			$slot['assignments'],
			array_merge(
				$context,
				array(
					'producer'   => self::PRODUCER,
					'command_id' => $command_id,
					'status'     => 'on_arrival' === $payment ? 'confirmed' : 'pending',
					'contact'    => $contact,
				)
			)
		);
		if ( ! $created->is_success() ) {
			return in_array( $created->code(), array( 'capacity_conflict', 'soft_unavailable', 'lock_unavailable' ), true )
				? $taken
				: Result::error( 'booking_failed', __( 'The booking could not be completed. Try again or contact us.', 'cnws-booking-system' ), array( 'code' => $created->code() ) );
		}
		$reservation_id = (int) $created->context()['reservation_id'];
		$summary        = array(
			'reservation_id' => $reservation_id,
			'provider_id'    => $service['provider_id'],
			'definition_id'  => $service['definition_id'],
			'service'        => $service['name'],
			'date'           => $date,
			'time'           => $time,
			'ends'           => $slot['ends'],
			'party_size'     => $party,
			'answers'        => $prepared['answers'],
			'fields'         => $fields,
			'payment'        => $payment,
		);
		if ( 'created' === $created->code() ) {
			$summary = array_merge( $summary, $this->link_people( $reservation_id, $people, $contact, $request ) );
			$this->store( $reservation_id, $summary );
			/**
			 * Fires as soon as the form placed a booking, also one that waits for payment (API 1.1), so a module can
			 * lock its price before the payment starts. The customer has not been told anything yet.
			 *
			 * @param int   $reservation_id New reservation.
			 * @param array $summary        As for cnwsbooking_form_booking_created.
			 */
			do_action( 'cnwsbooking_form_booking_placed', $reservation_id, $summary );
			if ( 'on_arrival' !== $payment ) {
				return $this->start_payment( $reservation_id, $summary );
			}
			$this->reservations->enable_notifications( $reservation_id );
			/**
			 * Fires after the customer form created a booking (API 1.1). Core's mailer sends the confirmations here.
			 *
			 * @param int   $reservation_id New reservation.
			 * @param array $summary        provider_id, definition_id, service, date, time, ends, party_size,
			 *                              answers (step ID => { value, label }), fields (field ID => { label, value }), payment.
			 */
			do_action( 'cnwsbooking_form_booking_created', $reservation_id, $summary );
		}

		return Result::success( 'booking_created', $summary, '', array( 'reservation_id' => $reservation_id ) );
	}

	/** The booking form's stored summary for one reservation, or null for bookings made elsewhere. */
	public function summary( int $reservation_id ): ?array {
		$meta = $this->reservations->meta( $reservation_id );
		$form = $meta->is_success() ? ( $meta->data()['core_form'] ?? null ) : null;

		return is_array( $form ) ? $form : null;
	}

	/**
	 * Change one step answer in a booking's stored summary, so mails and details stay true after a staff change.
	 *
	 * Only a step the customer answered can change. A module calling this on `cnwsbooking_reservation_rescheduled`
	 * at a priority below 20 runs before Core's change mails.
	 */
	public function set_answer( int $reservation_id, string $step_id, string $value, string $label ): bool {
		$summary = $this->summary( $reservation_id );
		if ( null === $summary || ! is_array( $summary['answers'][ $step_id ] ?? null ) ) {
			return false;
		}
		$summary['answers'][ $step_id ]['value'] = sanitize_text_field( $value );
		$summary['answers'][ $step_id ]['label'] = sanitize_text_field( $label );
		$this->factory->meta()->set( $reservation_id, 'core_form', $summary );

		return true;
	}

	/**
	 * The different services one customer card booked most recently, newest first, for "Book again".
	 *
	 * Only services still on the form are returned, each with the answers of its latest booking (for example the
	 * chosen practitioner) so the form can suggest them again. Cancelled bookings are skipped.
	 *
	 * @return array<int,array{key:string,name:string,duration_minutes:int,answers:array,last_date:string}>
	 */
	public function recent_services( int $customer_id, int $limit = 4 ): array {
		$catalog = array();
		foreach ( $this->catalog() as $service ) {
			$catalog[ $service['key'] ] = $service;
		}
		$ids          = $this->factory->customers()->reservations_for( $customer_id, 40 );
		$reservations = $this->factory->reservations()->find_many( $ids );
		$recent       = array();
		foreach ( $ids as $id ) {
			$summary = $this->summary( $id );
			$key     = is_array( $summary ) ? $summary['provider_id'] . ':' . $summary['definition_id'] : '';
			if ( isset( $recent[ $key ] ) || ! isset( $catalog[ $key ] ) || 'cancelled' === ( $reservations[ $id ]['status'] ?? 'cancelled' ) ) {
				continue;
			}
			$answers = array();
			foreach ( (array) ( $summary['answers'] ?? array() ) as $step => $answer ) {
				$answers[ (string) $step ] = array(
					'value' => (string) ( $answer['value'] ?? '' ),
					'label' => (string) ( $answer['label'] ?? '' ),
				);
			}
			$recent[ $key ] = array(
				'key'              => $key,
				'name'             => $catalog[ $key ]['name'],
				'duration_minutes' => $catalog[ $key ]['duration_minutes'],
				'answers'          => $answers,
				'last_date'        => (string) ( $summary['date'] ?? '' ),
			);
			if ( count( $recent ) >= max( 1, $limit ) ) {
				break;
			}
		}

		return array_values( $recent );
	}

	/**
	 * Free start times per resource for one service on one day, for a module that lets the customer pick both at once.
	 *
	 * Same checks as times(), with the same filters. `$requirement_key` names the requirement to split on; each of its
	 * candidates is searched on its own. Returns { time, ends, label, resources: IDs } sorted by time and no booking data.
	 * Book the chosen pair with book() and an answer that narrows the candidates to that resource.
	 */
	public function times_by_resource( string $key, string $date, array $answers, int $party_size, string $requirement_key ): Result {
		$checked = $this->check( $key, $date, $answers );
		if ( $checked instanceof Result ) {
			return $checked;
		}
		$ids = array();
		foreach ( $checked['candidates'] as $requirements ) {
			foreach ( (array) ( $requirements[ $requirement_key ] ?? array() ) as $id ) {
				$ids[ (int) $id ] = (int) $id;
			}
		}
		$times = array();
		foreach ( $ids as $id ) {
			$narrowed = $checked['candidates'];
			foreach ( $narrowed as $sequence => $requirements ) {
				if ( isset( $requirements[ $requirement_key ] ) ) {
					$narrowed[ $sequence ][ $requirement_key ] = array( $id );
				}
			}
			$slots = $this->search( $checked, $date, $narrowed, $party_size );
			if ( $slots instanceof Result ) {
				return $slots;
			}
			foreach ( $slots as $slot ) {
				if ( ! isset( $times[ $slot['time'] ] ) ) {
					$times[ $slot['time'] ] = array(
						'time'      => $slot['time'],
						'ends'      => $slot['ends'],
						'label'     => $slot['label'],
						'resources' => array(),
					);
				}
				$times[ $slot['time'] ]['resources'][] = $id;
			}
		}
		ksort( $times, SORT_STRING );

		return Result::success( 'booking_times_found', array_values( $times ), '', array( 'date' => $date ) );
	}

	/** Check the request and run the free-time search; returns a failure Result or prepared slots with their assignments. */
	private function prepare( string $key, string $date, array $answers, int $party_size ) {
		$checked = $this->check( $key, $date, $answers );
		if ( $checked instanceof Result ) {
			return $checked;
		}
		$slots = $this->search( $checked, $date, $checked['candidates'], $party_size );

		return $slots instanceof Result ? $slots : array(
			'service' => $checked['service'],
			'answers' => $checked['answers'],
			'slots'   => $slots,
		);
	}

	/** The service, date and answers checked, with the provider's candidates; a failure Result, or "no times" without candidates. */
	private function check( string $key, string $date, array $answers ) {
		$service = $this->service( $key );
		if ( null === $service ) {
			return Result::error( 'booking_service_unavailable', __( 'This service can no longer be booked online.', 'cnws-booking-system' ) );
		}
		$timezone = wp_timezone();
		$day      = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $timezone );
		$now      = new DateTimeImmutable( 'now', $timezone );
		$horizon  = max( 1, (int) apply_filters( 'cnwsbooking_form_horizon_days', 180, $service['provider_id'], $service['definition_id'] ) );
		if ( false === $day || $day->format( 'Y-m-d' ) !== $date || $date < $now->format( 'Y-m-d' ) || $day > $now->modify( '+' . $horizon . ' days' ) ) {
			return $this->invalid( array( 'date' => __( 'Choose a date from today onwards.', 'cnws-booking-system' ) ) );
		}
		$errors = array();
		$chosen = $this->answers( $service['steps'], $answers, $errors );
		if ( ! empty( $errors ) ) {
			return $this->invalid( $errors );
		}
		$values   = array_map(
			static function ( array $answer ): string {
				return $answer['value'];
			},
			$chosen
		);
		$provider = $this->providers[ $service['provider_id'] ];
		try {
			$candidates = (array) call_user_func( $provider['candidates'], $service['definition_id'], $values );
			$extra      = null === $provider['slot_options'] ? array() : (array) call_user_func( $provider['slot_options'], $service['definition_id'], $values );
		} catch ( Throwable $error ) {
			$candidates = array();
		}
		// No one who can do a phase, such as a treatment no staff member has the skill for, means no free times, not an error.
		$nobody = static function ( $phase ): bool {
			return is_array( $phase ) && in_array( array(), $phase, true );
		};
		if ( empty( $candidates ) || array() !== array_filter( $candidates, $nobody ) ) {
			return Result::success( 'booking_times_found', array() );
		}

		return array(
			'service'    => $service,
			'provider'   => $provider,
			'answers'    => $chosen,
			'values'     => $values,
			'candidates' => $candidates,
			'options'    => array_intersect_key( $extra ?? array(), array_flip( array( 'preferred_resource_ids', 'balance_resource_types' ) ) ),
		);
	}

	/**
	 * Free times among the given candidates, filtered like the customer sees them.
	 *
	 * @return array|Result Slots, or a failure Result.
	 */
	private function search( array $checked, string $date, array $candidates, int $party_size ) {
		$service  = $checked['service'];
		$provider = $checked['provider'];
		$values   = $checked['values'];
		$timezone = wp_timezone();
		$now      = new DateTimeImmutable( 'now', $timezone );
		$found    = $this->availability->find_slots(
			$service['definition_id'],
			$date,
			$candidates,
			array_merge(
				$checked['options'],
				array(
					'availability_scope' => $provider['availability_scope'],
					'party_size'         => max( 1, $party_size ),
				)
			)
		);
		if ( ! $found->is_success() ) {
			return Result::error( 'booking_times_failed', __( 'Free times could not be loaded. Try again.', 'cnws-booking-system' ) );
		}
		$lead  = $now->modify( '+' . max( 0, (int) apply_filters( 'cnwsbooking_form_lead_minutes', 0, $service['provider_id'], $service['definition_id'] ) ) . ' minutes' );
		$slots = array();
		foreach ( (array) $found->data() as $slot ) {
			$start = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', (string) $slot['starts_at'], $timezone );
			if ( false === $start || $start <= $lead ) {
				continue;
			}
			$slots[] = array(
				'time'        => substr( (string) $slot['starts_at'], 11, 5 ),
				'ends'        => substr( (string) $slot['ends_at'], 11, 5 ),
				'label'       => '',
				'assignments' => $slot['assignments'],
			);
		}
		/**
		 * Filter or label the customer's free times (API 1.1).
		 *
		 * Each slot has time, ends, label and assignments ([phase][requirement_key] => resource ID). Remove slots to
		 * hide them or set `label` to show a short note; changed assignments are ignored.
		 */
		$filtered = apply_filters(
			'cnwsbooking_form_slots',
			$slots,
			array(
				'provider_id'   => $provider['provider_id'],
				'definition_id' => $service['definition_id'],
				'date'          => $date,
				'answers'       => $values,
				'party_size'    => $party_size,
			)
		);
		$known    = array();
		foreach ( $slots as $slot ) {
			$known[ $slot['time'] ] = $slot;
		}
		$clean = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $slot ) {
			$time = is_array( $slot ) ? (string) ( $slot['time'] ?? '' ) : '';
			if ( isset( $known[ $time ] ) ) {
				$clean[ $time ] = array_merge( $known[ $time ], array( 'label' => sanitize_text_field( (string) ( $slot['label'] ?? '' ) ) ) );
			}
		}

		return array_values( $clean );
	}

	/** @return array<int,array> */
	private function provider_services( array $provider ): array {
		try {
			$list = (array) call_user_func( $provider['services'] );
		} catch ( Throwable $error ) {
			return array();
		}
		$services = array();
		foreach ( $list as $item ) {
			$definition_id = is_array( $item ) ? (int) ( $item['definition_id'] ?? 0 ) : 0;
			$name          = is_array( $item ) ? trim( (string) ( $item['name'] ?? '' ) ) : '';
			if ( $definition_id < 1 || '' === $name ) {
				continue;
			}
			$services[] = array(
				'key'              => $provider['provider_id'] . ':' . $definition_id,
				'provider_id'      => $provider['provider_id'],
				'definition_id'    => $definition_id,
				'name'             => $name,
				'duration_minutes' => max( 0, (int) ( $item['duration_minutes'] ?? 0 ) ),
				'description'      => trim( (string) ( $item['description'] ?? '' ) ),
				'category'         => substr( trim( (string) ( $item['category'] ?? '' ) ), 0, 100 ),
				'category_order'   => max( 0, min( 9999, (int) ( $item['category_order'] ?? 0 ) ) ),
				'price'            => mb_substr( sanitize_text_field( (string) ( $item['price'] ?? '' ) ), 0, 40 ),
			);
		}

		return $services;
	}

	/**
	 * Extra steps before the time choice, from the provider and the `cnwsbooking_form_steps` filter.
	 *
	 * A step is { id, label, description?, required?, options: [ { value, label, description? } ] }.
	 */
	private function steps( array $provider, int $definition_id ): array {
		$steps = null === $provider['steps'] ? array() : (array) call_user_func( $provider['steps'], $definition_id );
		$steps = (array) apply_filters( 'cnwsbooking_form_steps', $steps, $definition_id, $provider['provider_id'] );
		$clean = array();
		foreach ( $steps as $step ) {
			$id    = is_array( $step ) ? (string) ( $step['id'] ?? '' ) : '';
			$label = is_array( $step ) ? sanitize_text_field( (string) ( $step['label'] ?? '' ) ) : '';
			if ( 1 !== preg_match( self::IDENTIFIER, $id ) || '' === $label || isset( $clean[ $id ] ) ) {
				continue;
			}
			$options = array();
			foreach ( is_array( $step['options'] ?? null ) ? $step['options'] : array() as $option ) {
				$value = is_array( $option ) ? (string) ( $option['value'] ?? '' ) : '';
				$text  = is_array( $option ) ? sanitize_text_field( (string) ( $option['label'] ?? '' ) ) : '';
				if ( 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $value ) && '' !== $text ) {
					$options[ $value ] = array(
						'value'       => $value,
						'label'       => $text,
						'description' => sanitize_text_field( (string) ( $option['description'] ?? '' ) ),
					);
				}
			}
			if ( empty( $options ) ) {
				continue;
			}
			$clean[ $id ] = array(
				'id'          => $id,
				'label'       => $label,
				'description' => sanitize_text_field( (string) ( $step['description'] ?? '' ) ),
				'required'    => ! isset( $step['required'] ) || (bool) $step['required'],
				'options'     => array_values( $options ),
			);
		}

		return array_values( $clean );
	}

	/**
	 * Extra fields with the contact details, from the `cnwsbooking_form_fields` filter, after Core's own message field.
	 *
	 * A field is { id, label, type (text, textarea, email, tel, number, select, checkbox), required?, options?, maxlength? }.
	 * IDs starting with `core_` are Core's own.
	 */
	private function fields( array $provider, int $definition_id ): array {
		$core  = array(
			array(
				'id'        => 'core_note',
				'label'     => __( 'Message', 'cnws-booking-system' ),
				'type'      => 'textarea',
				'required'  => false,
				'maxlength' => 1000,
			),
		);
		$extra = (array) apply_filters( 'cnwsbooking_form_fields', array(), $definition_id, $provider['provider_id'] );
		$clean = array();
		foreach ( array_merge( $core, $extra ) as $index => $field ) {
			$id    = is_array( $field ) ? (string) ( $field['id'] ?? '' ) : '';
			$type  = is_array( $field ) ? (string) ( $field['type'] ?? 'text' ) : '';
			$label = is_array( $field ) ? sanitize_text_field( (string) ( $field['label'] ?? '' ) ) : '';
			if ( 1 !== preg_match( self::IDENTIFIER, $id ) || ( $index > 0 && 0 === strpos( $id, 'core_' ) ) || ! in_array( $type, self::FIELD_TYPES, true ) || '' === $label || isset( $clean[ $id ] ) ) {
				continue;
			}
			$options = array();
			foreach ( 'select' === $type && is_array( $field['options'] ?? null ) ? $field['options'] : array() as $value => $text ) {
				if ( is_scalar( $text ) && '' !== trim( (string) $text ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', (string) $value ) ) {
					$options[] = array(
						'value' => (string) $value,
						'label' => sanitize_text_field( (string) $text ),
					);
				}
			}
			if ( 'select' === $type && empty( $options ) ) {
				continue;
			}
			$clean[ $id ] = array(
				'id'        => $id,
				'label'     => $label,
				'type'      => $type,
				'required'  => ! empty( $field['required'] ),
				'options'   => $options,
				'maxlength' => max( 1, min( 'textarea' === $type ? 2000 : 191, (int) ( $field['maxlength'] ?? ( 'textarea' === $type ? 1000 : 191 ) ) ) ),
			);
		}

		return array_values( $clean );
	}

	/** Validate step answers against the offered options; returns step ID => { value, label }. */
	private function answers( array $steps, array $answers, array &$errors ): array {
		$chosen = array();
		foreach ( $steps as $step ) {
			$value = isset( $answers[ $step['id'] ] ) && is_scalar( $answers[ $step['id'] ] ) ? (string) $answers[ $step['id'] ] : '';
			$match = null;
			foreach ( $step['options'] as $option ) {
				if ( $option['value'] === $value ) {
					$match = $option;
				}
			}
			if ( null === $match ) {
				if ( $step['required'] || '' !== $value ) {
					/* translators: %s: step label, for example "Staff". */
					$errors[ 'step_' . $step['id'] ] = sprintf( __( 'Choose an option for %s.', 'cnws-booking-system' ), $step['label'] );
				}
				continue;
			}
			$chosen[ $step['id'] ] = array(
				'value' => $match['value'],
				'label' => $match['label'],
				'step'  => $step['label'],
			);
		}

		return $chosen;
	}

	/** Validate the extra fields; returns field ID => { label, value } for filled fields. */
	private function field_values( array $fields, array $input, array &$errors ): array {
		$values = array();
		foreach ( $fields as $field ) {
			$raw   = isset( $input[ $field['id'] ] ) && is_scalar( $input[ $field['id'] ] ) ? (string) $input[ $field['id'] ] : '';
			$value = 'textarea' === $field['type'] ? sanitize_textarea_field( $raw ) : sanitize_text_field( $raw );
			$value = 'checkbox' === $field['type'] ? ( '' !== $value && '0' !== $value ? '1' : '' ) : $value;
			$bad   = strlen( $value ) > $field['maxlength']
				|| ( 'email' === $field['type'] && '' !== $value && ! is_email( $value ) )
				|| ( 'number' === $field['type'] && '' !== $value && ! is_numeric( $value ) )
				|| ( 'select' === $field['type'] && '' !== $value && ! in_array( $value, array_column( $field['options'], 'value' ), true ) );
			if ( $bad || ( $field['required'] && '' === $value ) ) {
				/* translators: %s: field label. */
				$errors[ 'field_' . $field['id'] ] = sprintf( __( 'Check the field %s.', 'cnws-booking-system' ), $field['label'] );
				continue;
			}
			if ( '' !== $value ) {
				$label = $value;
				foreach ( $field['options'] as $option ) {
					$label = $option['value'] === $value ? $option['label'] : $label;
				}
				$values[ $field['id'] ] = array(
					'label' => $field['label'],
					'value' => 'checkbox' === $field['type'] ? __( 'Yes', 'cnws-booking-system' ) : $label,
					'raw'   => $value,
				);
			}
		}

		return $values;
	}

	/** The contact as given, with empty fields taken from the booker's card when the caller named one. */
	private function contact_input( array $request ): array {
		$input = is_array( $request['contact'] ?? null ) ? $request['contact'] : array();
		$card  = (int) ( $request['customer_id'] ?? 0 ) > 0 ? $this->factory->customers()->find( (int) $request['customer_id'] ) : null;
		if ( null === $card || $card['anonymized'] ) {
			return $input;
		}
		foreach ( array( 'name', 'email', 'phone' ) as $key ) {
			if ( '' === trim( (string) ( $input[ $key ] ?? '' ) ) ) {
				$input[ $key ] = $card[ $key ];
			}
		}

		return $input;
	}

	private function contact( array $input, array &$errors ): array {
		$name  = sanitize_text_field( (string) ( $input['name'] ?? '' ) );
		$email = sanitize_email( (string) ( $input['email'] ?? '' ) );
		$phone = sanitize_text_field( (string) ( $input['phone'] ?? '' ) );
		if ( '' === $name || strlen( $name ) > 191 ) {
			$errors['contact_name'] = __( 'Enter your name.', 'cnws-booking-system' );
		}
		if ( '' === $email || ! is_email( $email ) ) {
			$errors['contact_email'] = __( 'Enter a valid email address.', 'cnws-booking-system' );
		}
		if ( 1 !== preg_match( '/^[0-9+() .\/-]{6,40}$/D', $phone ) || strlen( (string) preg_replace( '/\D+/', '', $phone ) ) < 6 ) {
			$errors['contact_phone'] = __( 'Enter a valid phone number.', 'cnws-booking-system' );
		}

		return array(
			'name'  => $name,
			'email' => $email,
			'phone' => $phone,
		);
	}

	/**
	 * Check who books and who comes before anything is created.
	 *
	 * @return array{booker:?array,attendee_id:int}
	 */
	private function people( array $request, array &$errors ): array {
		$customers = $this->factory->customers();
		$booker    = null;
		$id        = (int) ( $request['customer_id'] ?? 0 );
		if ( $id > 0 ) {
			$booker = $customers->find( $id );
			if ( null === $booker || $booker['anonymized'] ) {
				$errors['form'] = __( 'The booking could not be sent. Reload the page and try again.', 'cnws-booking-system' );
				$booker         = null;
			}
		}
		$attendee_id = (int) ( $request['attendee_id'] ?? 0 );
		if ( $attendee_id > 0 && ( null === $booker || $attendee_id !== $booker['id'] ) ) {
			$card = null === $booker ? null : $customers->find( $attendee_id );
			if ( null === $card || $card['anonymized'] ) {
				$errors['attendee'] = __( 'Choose who is coming again.', 'cnws-booking-system' );
			}
		}

		return array(
			'booker'      => $booker,
			'attendee_id' => $attendee_id,
		);
	}

	/**
	 * Link the new reservation to the card of the person who comes and the card that booked it.
	 *
	 * Runs after the booking exists; a failure here leaves the booking and its contact as they are.
	 *
	 * @return array Summary additions: customer_id, booker_id and, when someone books for another person, attendee and booked_by.
	 */
	private function link_people( int $reservation_id, array $people, array $contact, array $request ): array {
		$customers = $this->factory->customers();
		try {
			$booker = $people['booker'] ?? $customers->find_by_phone_and_email( $contact['phone'], $contact['email'] );
			if ( null === $booker ) {
				$booker = $customers->find( $customers->create( $contact ) );
			}
			$attendee_id = $people['attendee_id'] > 0 ? $people['attendee_id'] : $booker['id'];
			/**
			 * Filters the card of the person who comes, once the booking exists (API 1.1, 0.6.0).
			 *
			 * A module that lets a customer book for someone new, such as a child, makes that card here. A card that
			 * does not exist falls back to the booker's own card.
			 *
			 * @param int   $attendee_id    Card of the person who comes; the booker's card by default.
			 * @param array $booker         Card that booked: id, name, email, phone, birth_year.
			 * @param array $request        The booking request, as given to book().
			 * @param int   $reservation_id The new reservation.
			 */
			$filtered = (int) apply_filters( 'cnwsbooking_form_attendee', $attendee_id, $booker, $request, $reservation_id );
			if ( $filtered !== $attendee_id ) {
				$card        = $customers->find( $filtered );
				$attendee_id = null === $card || $card['anonymized'] ? $attendee_id : $filtered;
			}
			$customers->link( $reservation_id, $attendee_id, $booker['id'] );
		} catch ( Throwable $error ) {
			return array();
		}
		$added = array(
			'customer_id' => $attendee_id,
			'booker_id'   => $booker['id'],
		);
		if ( $attendee_id !== $booker['id'] ) {
			$attendee           = $customers->find( $attendee_id );
			$added['attendee']  = null === $attendee ? '' : $attendee['name'];
			$added['booked_by'] = $booker['name'];
		}

		return $added;
	}

	/** Keep the form summary, the customer's message and module field values with the reservation. */
	/** Hand a pending booking to its payment method; without a way to pay, the time is given back. */
	private function start_payment( int $reservation_id, array $summary ): Result {
		$method  = $this->payment_methods[ (string) $summary['payment'] ] ?? null;
		$started = null === $method ? array() : (array) call_user_func( $method['start'], $reservation_id, $summary );
		$context = array( 'reservation_id' => $reservation_id );
		if ( ! empty( $started['redirect'] ) ) {
			return Result::success( 'booking_awaiting_payment', array_merge( $summary, array( 'redirect' => (string) $started['redirect'] ) ), '', $context );
		}
		if ( ! empty( $started['confirm'] ) && $this->confirm_payment( $reservation_id ) ) {
			return Result::success( 'booking_created', $summary, '', $context );
		}
		$this->reservations->cancel( $reservation_id );

		return Result::error( 'booking_failed', __( 'The payment could not be started, so the time was not booked. Try again or contact us.', 'cnws-booking-system' ) );
	}

	private function store( int $reservation_id, array $summary ): void {
		foreach ( $summary['fields'] as $id => $field ) {
			if ( 0 !== strpos( $id, 'core_' ) ) {
				$this->reservations->set_meta( $reservation_id, $id, $field['raw'] );
			}
		}
		$this->factory->meta()->set( $reservation_id, 'core_form', $summary );
	}

	private function invalid( array $errors ): Result {
		$clean = array();
		foreach ( $errors as $key => $message ) {
			if ( is_string( $key ) && is_string( $message ) && '' !== $message ) {
				$clean[ sanitize_key( $key ) ] = sanitize_text_field( $message );
			}
		}

		return Result::error( 'booking_invalid', __( 'Check the highlighted fields.', 'cnws-booking-system' ), array( 'errors' => $clean ) );
	}
}
