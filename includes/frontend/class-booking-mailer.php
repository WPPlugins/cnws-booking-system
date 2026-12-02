<?php
/** Booking confirmation, change and cancellation mails. @package CNWSBooking */

namespace CNWSBooking\Frontend;

use DateTimeImmutable;
use DateTimeInterface;
use CNWSBooking\Infrastructure\WordPress\NativeServiceFactory;
use CNWSBooking\PublicApi\BookingFormApi;
use CNWSBooking\PublicApi\PublicApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends plain-text mails with wp_mail() to the customer and the business.
 *
 * Bookings from the form always get mails. Other bookings get cancellation and change mails only when their
 * module opted in with `reservations()->enable_notifications()`. Modules add content with
 * `cnwsbooking_mail_sections` and may change any mail with `cnwsbooking_mail`.
 */
final class BookingMailer {
	public const TYPES = array( 'customer_confirmation', 'business_new', 'customer_changed', 'business_changed', 'customer_cancelled', 'business_cancelled' );

	/** @var PublicApi */ private $api;
	/** @var NativeServiceFactory */ private $factory;

	public function __construct( PublicApi $api, NativeServiceFactory $factory ) {
		$this->api     = $api;
		$this->factory = $factory;
	}

	public function register(): void {
		add_action( 'cnwsbooking_form_booking_created', array( $this, 'booking_created' ), 20, 2 );
		add_action( 'cnwsbooking_reservation_rescheduled', array( $this, 'booking_changed' ), 20, 2 );
		add_action( 'cnwsbooking_reservation_cancelled', array( $this, 'booking_cancelled' ), 20, 1 );
	}

	public function booking_created( int $reservation_id, array $summary = array() ): void {
		$context = $this->context( $reservation_id );
		if ( null !== $context ) {
			$this->send( 'customer_confirmation', $context );
			$this->send( 'business_new', $context );
		}
	}

	public function booking_changed( int $reservation_id, $previous_start = null ): void {
		$context = $this->api->reservations()->notifications_enabled( $reservation_id ) ? $this->context( $reservation_id ) : null;
		if ( null === $context ) {
			return;
		}
		if ( $previous_start instanceof DateTimeInterface ) {
			$previous                  = DateTimeImmutable::createFromInterface( $previous_start )->setTimezone( wp_timezone() );
			$context['previous_label'] = $this->when( $previous, null );
		}
		$this->send( 'customer_changed', $context );
		$this->send( 'business_changed', $context );
	}

	public function booking_cancelled( int $reservation_id ): void {
		$context = $this->api->reservations()->notifications_enabled( $reservation_id ) ? $this->context( $reservation_id ) : null;
		if ( null !== $context ) {
			$this->send( 'customer_cancelled', $context );
			$this->send( 'business_cancelled', $context );
		}
	}

	/** Everything a template needs, read through the Public API. */
	public function context( int $reservation_id ): ?array {
		$reservation = $this->api->reservations()->get( $reservation_id );
		$contact     = $this->api->reservations()->contact( $reservation_id );
		if ( ! $reservation->is_success() || ! $contact->is_success() || ! is_array( $contact->data() ) ) {
			return null;
		}
		$data    = $reservation->data();
		$person  = $contact->data();
		$summary = $this->api->booking_form()->summary( $reservation_id );
		$start   = $data['starts_at'] instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface( $data['starts_at'] ) : new DateTimeImmutable( (string) $data['starts_at'] );
		$end     = $data['ends_at'] instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface( $data['ends_at'] ) : new DateTimeImmutable( (string) $data['ends_at'] );
		$service = is_array( $summary ) ? (string) $summary['service'] : '';
		if ( '' === $service && ! empty( $data['source_service_definition_id'] ) ) {
			$definition = $this->api->services()->get( (int) $data['source_service_definition_id'] );
			$service    = $definition->is_success() ? (string) $definition->data()['name'] : '';
		}

		return array(
			'reservation_id' => $reservation_id,
			'service'        => $service,
			'starts_at'      => $start->setTimezone( wp_timezone() ),
			'ends_at'        => $end->setTimezone( wp_timezone() ),
			'party_size'     => (int) $data['party_size'],
			'status'         => (string) $data['status'],
			'contact'        => array(
				'name'   => (string) ( $person['name'] ?? '' ),
				'email'  => (string) ( $person['email'] ?? '' ),
				'phone'  => (string) ( $person['phone'] ?? '' ),
				'locale' => (string) ( $person['locale'] ?? '' ),
			),
			'summary'        => $summary,
			'anonymized'     => ! empty( $person['anonymized'] ),
		);
	}

	/**
	 * Compose, send and log one mail; returns whether wp_mail() accepted it.
	 *
	 * Business mails that are switched off in the settings are composed and logged as `disabled` instead of sent,
	 * so staff can still read them in the mail log.
	 */
	public function send( string $type, array $context ): bool {
		if ( $context['anonymized'] ) {
			return false;
		}
		$customer = 0 === strpos( $type, 'customer_' );
		$to       = $customer ? $context['contact']['email'] : FormSettings::notification_email();
		if ( '' === $to || ! is_email( $to ) ) {
			$this->log(
				$type,
				$context['reservation_id'],
				array(
					'to'      => '',
					'subject' => '',
					'message' => '',
				),
				'skipped'
			);
			return false;
		}
		$switched = $customer && '' !== $context['contact']['locale'] && function_exists( 'switch_to_locale' ) && switch_to_locale( $context['contact']['locale'] );
		$mail     = $this->compose( $type, $context, $to );
		if ( $switched ) {
			restore_previous_locale();
		}
		/**
		 * Change a booking mail before it is sent (API 1.1). Return an empty `to` to skip it.
		 *
		 * `parts` holds what the text was made of (greeting, intro, sections, signature), so a module can draw the same
		 * mail its own way. A module that sets `html` sends an HTML mail; `message` then travels with it as the plain
		 * text version and is what the mail log keeps.
		 *
		 * @param array  $mail    to, subject, message, headers, parts; optional html.
		 * @param string $type    One of BookingMailer::TYPES.
		 * @param array  $context reservation_id, service, starts_at, ends_at, party_size, status, contact, summary.
		 */
		$mail = apply_filters( 'cnwsbooking_mail', $mail, $type, $context );
		if ( ! is_array( $mail ) || empty( $mail['to'] ) ) {
			$this->log( $type, $context['reservation_id'], is_array( $mail ) ? $mail : array(), 'skipped' );
			return false;
		}
		if ( ! $customer && ! FormSettings::business_mail_enabled( $type ) ) {
			$this->log( $type, $context['reservation_id'], $mail, 'disabled' );
			return false;
		}
		$sent = self::deliver( $mail );
		$this->log( $type, $context['reservation_id'], $mail, $sent ? 'sent' : 'failed' );
		do_action( 'cnwsbooking_mail_sent', $type, $context['reservation_id'], $sent );

		return $sent;
	}

	/** Hand the mail to wp_mail(); an HTML mail carries its plain text as the alternative part. */
	private static function deliver( array $mail ): bool {
		$html    = is_string( $mail['html'] ?? null ) && '' !== trim( $mail['html'] ) ? $mail['html'] : '';
		$headers = (array) ( $mail['headers'] ?? array() );
		if ( '' === $html ) {
			return (bool) wp_mail( $mail['to'], (string) $mail['subject'], (string) $mail['message'], $headers );
		}
		$headers   = array_values(
			array_filter(
				$headers,
				static function ( $header ): bool {
					return 0 !== stripos( trim( (string) $header ), 'content-type:' );
				}
			)
		);
		$headers[] = 'Content-Type: text/html; charset=UTF-8';
		$text      = (string) $mail['message'];
		$alternate = static function ( $phpmailer ) use ( $text ): void {
			$phpmailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's property.
		};
		add_action( 'phpmailer_init', $alternate );
		try {
			return (bool) wp_mail( $mail['to'], (string) $mail['subject'], $html, $headers );
		} finally {
			remove_action( 'phpmailer_init', $alternate );
		}
	}

	/** Write one mail log entry and, at most once a day, remove entries older than the retention period. */
	private function log( string $type, int $reservation_id, array $mail, string $status ): void {
		try {
			$log = $this->factory->mail_log();
			$log->add( $reservation_id, $type, (string) ( is_array( $mail['to'] ?? null ) ? implode( ', ', $mail['to'] ) : ( $mail['to'] ?? '' ) ), (string) ( $mail['subject'] ?? '' ), (string) ( $mail['message'] ?? '' ), $status );
			if ( false === get_transient( 'cnwsbooking_mail_log_purged' ) ) {
				set_transient( 'cnwsbooking_mail_log_purged', 1, DAY_IN_SECONDS );
				$log->purge_older_than( self::retention_days() );
			}
		} catch ( \Throwable $error ) {
			// A full or missing log must never stop a booking or its mails.
			unset( $error );
		}
	}

	/** Days mail log entries are kept; they contain customer details. */
	public static function retention_days(): int {
		return max( 1, (int) apply_filters( 'cnwsbooking_mail_log_days', 180 ) );
	}

	private function compose( string $type, array $context, string $to ): array {
		$site     = CompanyDetails::name();
		$customer = 0 === strpos( $type, 'customer_' );
		$name     = $context['contact']['name'];
		$when     = $this->when( $context['starts_at'], $context['ends_at'] );
		switch ( $type ) {
			case 'customer_confirmation':
				/* translators: %s: site name. */
				$subject = sprintf( __( 'Your booking at %s is confirmed', 'cnws-booking-system' ), $site );
				$intro   = __( 'Thank you for your booking. Here are the details.', 'cnws-booking-system' );
				break;
			case 'customer_changed':
				/* translators: %s: site name. */
				$subject = sprintf( __( 'Your booking at %s has been changed', 'cnws-booking-system' ), $site );
				$intro   = __( 'Your booking has been moved to a new time.', 'cnws-booking-system' );
				break;
			case 'customer_cancelled':
				/* translators: %s: site name. */
				$subject = sprintf( __( 'Your booking at %s has been cancelled', 'cnws-booking-system' ), $site );
				$intro   = __( 'Your booking has been cancelled. Contact us if you would like a new time.', 'cnws-booking-system' );
				break;
			case 'business_changed':
				/* translators: 1: customer name, 2: date and time. */
				$subject = sprintf( __( 'Booking moved: %1$s, %2$s', 'cnws-booking-system' ), $name, $when );
				$intro   = __( 'A booking has been moved.', 'cnws-booking-system' );
				break;
			case 'business_cancelled':
				/* translators: 1: customer name, 2: date and time. */
				$subject = sprintf( __( 'Booking cancelled: %1$s, %2$s', 'cnws-booking-system' ), $name, $when );
				$intro   = __( 'A booking has been cancelled.', 'cnws-booking-system' );
				break;
			default:
				/* translators: 1: customer name, 2: date and time. */
				$subject = sprintf( __( 'New booking: %1$s, %2$s', 'cnws-booking-system' ), $name, $when );
				$intro   = __( 'A new booking was made online.', 'cnws-booking-system' );
		}
		$rows = array();
		if ( '' !== $context['service'] ) {
			$rows[] = array( __( 'Service', 'cnws-booking-system' ), $context['service'] );
		}
		$rows[] = array( __( 'Time', 'cnws-booking-system' ), $when );
		if ( isset( $context['previous_label'] ) ) {
			$rows[] = array( __( 'Previous time', 'cnws-booking-system' ), $context['previous_label'] );
		}
		if ( $context['party_size'] > 1 ) {
			$rows[] = array( __( 'Number of people', 'cnws-booking-system' ), (string) $context['party_size'] );
		}
		foreach ( (array) ( $context['summary']['answers'] ?? array() ) as $answer ) {
			$rows[] = array( (string) $answer['step'], (string) $answer['label'] );
		}
		if ( ! $customer ) {
			$rows[] = array( __( 'Customer', 'cnws-booking-system' ), $name );
			$rows[] = array( __( 'Email', 'cnws-booking-system' ), $context['contact']['email'] );
			$rows[] = array( __( 'Phone', 'cnws-booking-system' ), $context['contact']['phone'] );
		}
		foreach ( (array) ( $context['summary']['fields'] ?? array() ) as $field ) {
			$rows[] = array( (string) $field['label'], (string) $field['value'] );
		}
		if ( is_array( $context['summary'] ) && 'customer_cancelled' !== $type ) {
			$rows[] = array( __( 'Payment', 'cnws-booking-system' ), BookingFormApi::payment_text( $context['summary'], (int) ( $context['reservation_id'] ?? 0 ) ) );
		}
		$sections = array(
			array(
				'title' => '',
				'rows'  => $rows,
			),
		);
		/**
		 * Add or change mail sections (API 1.1). A section is { title, rows: [ [ label, value ] ] } or { title, text }.
		 *
		 * @param array  $sections Sections in order.
		 * @param string $type     One of BookingMailer::TYPES.
		 * @param array  $context  The mail context.
		 */
		$sections = (array) apply_filters( 'cnwsbooking_mail_sections', $sections, $type, $context );
		/* translators: %s: customer name. */
		$greeting = $customer && '' !== $name ? sprintf( __( 'Hello %s,', 'cnws-booking-system' ), $name ) : '';
		$clean    = array();
		foreach ( $sections as $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}
			$rows = array();
			foreach ( is_array( $section['rows'] ?? null ) ? $section['rows'] : array() as $row ) {
				if ( is_array( $row ) && isset( $row[0], $row[1] ) && '' !== trim( (string) $row[1] ) ) {
					$rows[] = array( wp_strip_all_tags( (string) $row[0] ), wp_strip_all_tags( (string) $row[1] ) );
				}
			}
			$clean[] = array(
				'title' => wp_strip_all_tags( trim( (string) ( $section['title'] ?? '' ) ) ),
				'text'  => isset( $section['text'] ) ? wp_strip_all_tags( (string) $section['text'] ) : '',
				'rows'  => $rows,
			);
		}
		$lines   = '' !== $greeting ? array( $greeting, '' ) : array();
		$lines[] = $intro;
		foreach ( $clean as $section ) {
			$lines[] = '';
			if ( '' !== $section['title'] ) {
				$lines[] = $section['title'];
			}
			if ( '' !== $section['text'] ) {
				$lines[] = $section['text'];
			}
			foreach ( $section['rows'] as $row ) {
				$lines[] = $row[0] . ': ' . $row[1];
			}
		}
		$signature = CompanyDetails::lines();
		$lines[]   = '';
		$lines[]   = '--';
		$lines     = array_merge( $lines, $signature );

		$reply   = $customer ? FormSettings::notification_email() : $context['contact']['email'];
		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		if ( '' !== $reply && is_email( $reply ) ) {
			$headers[] = 'Reply-To: ' . $reply;
		}

		return array(
			'to'      => $to,
			'subject' => wp_strip_all_tags( $subject ),
			'message' => implode( "\n", $lines ),
			'headers' => $headers,
			'parts'   => array(
				'greeting'  => $greeting,
				'intro'     => $intro,
				'sections'  => $clean,
				'signature' => $signature,
			),
		);
	}

	/** Date and time in the site's formats, for example "28 October 2026 10:00–11:00". */
	private function when( DateTimeImmutable $start, ?DateTimeImmutable $end ): string {
		$date = wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $start->getTimestamp() );
		$time = wp_date( (string) get_option( 'time_format', 'H:i' ), $start->getTimestamp() );
		if ( null !== $end ) {
			$time .= '–' . wp_date( (string) get_option( 'time_format', 'H:i' ), $end->getTimestamp() );
		}

		return $date . ' ' . $time;
	}
}
