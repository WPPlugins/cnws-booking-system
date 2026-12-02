<?php
/**
 * WordPress personal data export and erasure for customer cards, reservation contacts, form details and booking emails.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Connects reservation contacts to Tools → Export/Erase Personal Data, matched by email address. */
final class PrivacyTools {
	private const PAGE_SIZE = 50;

	/** @var NativeServiceFactory */ private $factory;

	public function __construct( NativeServiceFactory $factory ) {
		$this->factory = $factory;
	}

	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );
	}

	public function add_exporter( $exporters ): array {
		$exporters                        = is_array( $exporters ) ? $exporters : array();
		$exporters['cnws-booking-system'] = array(
			'exporter_friendly_name' => __( 'CNWS Appointment Booking reservations', 'cnws-booking-system' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	public function add_eraser( $erasers ): array {
		$erasers                        = is_array( $erasers ) ? $erasers : array();
		$erasers['cnws-booking-system'] = array(
			'eraser_friendly_name' => __( 'CNWS Appointment Booking reservations', 'cnws-booking-system' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/** Export one page of reservation contacts with this email address. */
	public function export( $email_address, $page = 1 ): array {
		$contacts     = $this->page( (string) $email_address, (int) $page );
		$reservations = $this->factory->reservations()->find_many( array_column( $contacts['items'], 'reservation_id' ) );
		$data         = array();
		foreach ( $contacts['items'] as $contact ) {
			$reservation = $reservations[ $contact['reservation_id'] ] ?? null;
			$data[]      = array(
				'group_id'    => 'cnws-booking-system-reservations',
				'group_label' => __( 'Reservations', 'cnws-booking-system' ),
				'item_id'     => 'cnws-booking-system-reservation-' . $contact['reservation_id'],
				'data'        => array(
					array(
						'name'  => __( 'Reservation', 'cnws-booking-system' ),
						'value' => (string) $contact['reservation_id'],
					),
					array(
						'name'  => __( 'Starts', 'cnws-booking-system' ),
						'value' => null === $reservation ? '' : wp_date( 'Y-m-d H:i', $reservation['starts_at']->getTimestamp() ),
					),
					array(
						'name'  => __( 'Name', 'cnws-booking-system' ),
						'value' => $contact['name'],
					),
					array(
						'name'  => __( 'Email', 'cnws-booking-system' ),
						'value' => $contact['email'],
					),
					array(
						'name'  => __( 'Phone', 'cnws-booking-system' ),
						'value' => $contact['phone'],
					),
				),
			);
			// The booking form keeps the customer's message and module fields with the reservation.
			$form = $this->factory->meta()->for_reservation( (int) $contact['reservation_id'] )['core_form'] ?? null;
			foreach ( is_array( $form ) ? (array) ( $form['fields'] ?? array() ) : array() as $field ) {
				$data[ count( $data ) - 1 ]['data'][] = array(
					'name'  => (string) ( $field['label'] ?? '' ),
					'value' => (string) ( $field['value'] ?? '' ),
				);
			}
		}
		foreach ( $this->factory->mail_log()->for_reservations( array_column( $contacts['items'], 'reservation_id' ) ) as $mail ) {
			if ( '' === $mail['subject'] && '' === $mail['message'] ) {
				continue;
			}
			$data[] = array(
				'group_id'    => 'cnws-booking-system-mails',
				'group_label' => __( 'Booking emails', 'cnws-booking-system' ),
				'item_id'     => 'cnws-booking-system-mail-' . $mail['id'],
				'data'        => array(
					array(
						'name'  => __( 'Sent', 'cnws-booking-system' ),
						'value' => wp_date( 'Y-m-d H:i', $mail['created_at']->getTimestamp() ),
					),
					array(
						'name'  => __( 'Recipient', 'cnws-booking-system' ),
						'value' => $mail['recipient'],
					),
					array(
						'name'  => __( 'Subject', 'cnws-booking-system' ),
						'value' => $mail['subject'],
					),
					array(
						'name'  => __( 'Text', 'cnws-booking-system' ),
						'value' => $mail['message'],
					),
				),
			);
		}

		if ( 1 === max( 1, (int) $page ) ) {
			$data = array_merge( $this->customer_cards( (string) $email_address ), $data );
		}

		return array(
			'data' => $data,
			'done' => $contacts['done'],
		);
	}

	/** The customer cards with this address and the staff's notes on them. */
	private function customer_cards( string $email ): array {
		$customers = $this->factory->customers();
		$data      = array();
		foreach ( $customers->find_by_email( $email ) as $card ) {
			if ( $card['anonymized'] ) {
				continue;
			}
			$data[] = array(
				'group_id'    => 'cnws-booking-system-customers',
				'group_label' => __( 'Customer cards', 'cnws-booking-system' ),
				'item_id'     => 'cnws-booking-system-customer-' . $card['id'],
				'data'        => array(
					array(
						'name'  => __( 'Name', 'cnws-booking-system' ),
						'value' => $card['name'],
					),
					array(
						'name'  => __( 'Email', 'cnws-booking-system' ),
						'value' => $card['email'],
					),
					array(
						'name'  => __( 'Phone', 'cnws-booking-system' ),
						'value' => $card['phone'],
					),
					array(
						'name'  => __( 'Year of birth', 'cnws-booking-system' ),
						'value' => $card['birth_year'] > 0 ? (string) $card['birth_year'] : '',
					),
					array(
						'name'  => __( 'Staff notes', 'cnws-booking-system' ),
						'value' => implode( "\n\n", array_filter( array_merge( array( $customers->note( $card['id'] ) ), array_values( $customers->visit_notes( $card['id'], 500 ) ) ) ) ),
					),
				),
			);
		}

		return $data;
	}

	/**
	 * Remove the personal parts of a reservation that live outside the contact: the form's message and module
	 * fields, and the text of its mails. The booking, its answers (such as the chosen practitioner) and the
	 * settlement stay, so the calendar and the accounts remain correct.
	 */
	private function erase_reservation_details( int $reservation_id ): bool {
		$removed = false;
		$meta    = $this->factory->meta();
		$form    = $meta->for_reservation( $reservation_id )['core_form'] ?? null;
		if ( is_array( $form ) && ! empty( $form['fields'] ) ) {
			foreach ( array_keys( (array) $form['fields'] ) as $field_id ) {
				if ( 0 !== strpos( (string) $field_id, 'core_' ) ) {
					$meta->delete( $reservation_id, (string) $field_id );
				}
			}
			$form['fields'] = array();
			$meta->set( $reservation_id, 'core_form', $form );
			$removed = true;
		}
		if ( is_array( $form ) && ( ! empty( $form['attendee'] ) || ! empty( $form['booked_by'] ) ) ) {
			$form['attendee']  = '';
			$form['booked_by'] = '';
			$meta->set( $reservation_id, 'core_form', $form );
			$removed = true;
		}

		return $this->factory->mail_log()->anonymize_reservation( $reservation_id ) || $removed;
	}

	/**
	 * Anonymize the customer cards and one page of reservation contacts; the reservations themselves stay so
	 * occupancy history holds. People the card booked for keep their own card and are released from it.
	 */
	public function erase( $email_address, $page = 1 ): array {
		$removed = false;
		foreach ( $this->factory->customers()->find_by_email( (string) $email_address ) as $card ) {
			$removed = $this->factory->customers()->anonymize( $card['id'] ) || $removed;
		}
		// Erased rows no longer match the address, so every call reads the first page again.
		$contacts = $this->page( (string) $email_address, 1 );
		foreach ( $contacts['items'] as $contact ) {
			$removed = $this->erase_reservation_details( (int) $contact['reservation_id'] ) || $removed;
			$removed = $this->factory->contacts()->anonymize( $contact['reservation_id'] ) || $removed;
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => $contacts['done'],
		);
	}

	private function page( string $email, int $page ): array {
		$all   = $this->factory->contacts()->find_by_email( $email );
		$page  = max( 1, $page );
		$items = array_slice( $all, ( $page - 1 ) * self::PAGE_SIZE, self::PAGE_SIZE );

		return array(
			'items' => $items,
			'done'  => count( $all ) <= $page * self::PAGE_SIZE,
		);
	}
}
