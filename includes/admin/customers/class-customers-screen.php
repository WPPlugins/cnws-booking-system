<?php
/** Customer cards screen. @package CNWSBooking */

namespace CNWSBooking\Admin\Customers;

use RuntimeException;
use CNWSBooking\Infrastructure\WordPress\NativeCustomerRepository;
use CNWSBooking\Infrastructure\WordPress\NativeServiceFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists customer cards and shows one card with its details, the staff's notes and its bookings.
 *
 * A module adds its own sections to a card (cnwsbooking_customer_screen_sections) and a line under a name in the list
 * (cnwsbooking_customer_list_notes).
 */
final class CustomersScreen {
	public const NOTICE      = 'cnwsbooking_customer_notice';
	private const CAPABILITY = 'manage_options';
	private const ACTIONS    = array( 'save', 'note' );

	/** @var NativeServiceFactory */ private $factory;
	/** @var string */ private $page_slug;
	/** @var string */ private $base_url = '';

	/** $page_slug is the admin page that shows this screen. */
	public function __construct( NativeServiceFactory $factory, string $page_slug ) {
		$this->factory   = $factory;
		$this->page_slug = $page_slug;
	}

	public function register(): void {
		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_cnwsbooking_customer_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	/** Echo the screen; the caller has checked the capability. $base_url points at this screen. */
	public function render( string $base_url ): void {
		$this->base_url = $base_url;
		$this->notice();
		$id = isset( $_GET['customer'] ) ? absint( wp_unslash( $_GET['customer'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only selection.
		if ( $id > 0 ) {
			$this->render_card( $id );
			return;
		}
		$this->render_list();
	}

	private function render_list(): void {
		$term = isset( $_GET['customer_search'] ) ? sanitize_text_field( wp_unslash( $_GET['customer_search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search.
		$args = wp_parse_args( (string) wp_parse_url( $this->base_url, PHP_URL_QUERY ) );
		echo '<p>' . esc_html__( 'A customer card is made the first time someone books with the form. Bookings with the same phone number and email are gathered on one card.', 'cnws-booking-system' ) . '</p>';
		echo '<form method="get" class="cnwsbooking-customer-search">';
		foreach ( $args as $key => $value ) {
			if ( 'letter' !== $key ) {
				echo '<input type="hidden" name="' . esc_attr( (string) $key ) . '" value="' . esc_attr( (string) $value ) . '">';
			}
		}
		echo '<label class="screen-reader-text" for="cnwsbooking-customer-search">' . esc_html__( 'Search customers', 'cnws-booking-system' ) . '</label>';
		echo '<input type="search" id="cnwsbooking-customer-search" name="customer_search" value="' . esc_attr( $term ) . '" placeholder="' . esc_attr__( 'Name, phone or email', 'cnws-booking-system' ) . '"> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Search', 'cnws-booking-system' ) . '</button></form>';
		$letter = '' === $term ? $this->letter_register( $args ) : '';
		$cards  = '' !== $letter ? $this->factory->customers()->by_initial( $letter ) : $this->factory->customers()->search( $term );
		if ( empty( $cards ) ) {
			echo '<p>' . esc_html( '' === $term ? __( 'No customers yet.', 'cnws-booking-system' ) : __( 'No customers match the search.', 'cnws-booking-system' ) ) . '</p>';
			return;
		}
		/**
		 * Filters a short line shown under each name in the customer list (API 1.1, 0.6.0), such as who books for the person.
		 *
		 * @param array $notes        Card ID => text; empty by default.
		 * @param int[] $customer_ids The cards on this page.
		 */
		$notes = (array) apply_filters( 'cnwsbooking_customer_list_notes', array(), array_column( $cards, 'id' ) );
		echo '<table class="widefat striped cnwsbooking-admin-table cnwsbooking-customers"><thead><tr>';
		foreach ( array( __( 'Name', 'cnws-booking-system' ), __( 'Phone', 'cnws-booking-system' ), __( 'Email', 'cnws-booking-system' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $cards as $card ) {
			echo '<tr><td><a href="' . esc_url( add_query_arg( 'customer', $card['id'], $this->base_url ) ) . '" data-cnwsbooking-card="' . esc_attr( (string) $card['id'] ) . '"><strong>' . esc_html( $card['name'] ) . '</strong></a>';
			if ( '' !== (string) ( $notes[ $card['id'] ] ?? '' ) && is_scalar( $notes[ $card['id'] ] ) ) {
				echo '<br><span class="description">' . esc_html( (string) $notes[ $card['id'] ] ) . '</span>';
			}
			echo '</td><td class="cnwsbooking-customer-phone">' . esc_html( '' !== $card['phone'] ? $card['phone'] : '–' ) . '</td><td>' . esc_html( '' !== $card['email'] ? $card['email'] : '–' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * The A–Z register above the list: one link per letter, letters without customers greyed out. Returns the chosen
	 * letter, by default the first letter that has customers.
	 */
	private function letter_register( array $args ): string {
		$initials = $this->factory->customers()->initials();
		$letters  = array_merge( range( 'A', 'Z' ), array( 'Æ', 'Ø', 'Å' ) );
		$letters  = array_merge( $letters, array_values( array_diff( array_keys( $initials ), $letters, array( '#' ) ) ), array( '#' ) );
		$chosen   = isset( $_GET['letter'] ) ? mb_strtoupper( mb_substr( sanitize_text_field( wp_unslash( $_GET['letter'] ) ), 0, 1 ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only register.
		if ( ! isset( $initials[ $chosen ] ) ) {
			$chosen = '';
			foreach ( $letters as $letter ) {
				if ( isset( $initials[ $letter ] ) ) {
					$chosen = $letter;
					break;
				}
			}
		}
		if ( '' === $chosen ) {
			return '';
		}
		echo '<nav class="cnwsbooking-customer-register" aria-label="' . esc_attr__( 'Customers by letter', 'cnws-booking-system' ) . '">';
		foreach ( $letters as $letter ) {
			if ( '#' === $letter && ! isset( $initials['#'] ) ) {
				continue;
			}
			if ( ! isset( $initials[ $letter ] ) ) {
				echo '<span aria-hidden="true">' . esc_html( $letter ) . '</span>';
				continue;
			}
			$url = add_query_arg( array_merge( $args, array( 'letter' => $letter ) ), admin_url( 'admin.php' ) );
			echo '<a href="' . esc_url( $url ) . '"' . ( $letter === $chosen ? ' class="is-active" aria-current="page"' : '' ) . '>' . esc_html( $letter ) . '</a>';
		}
		echo '</nav>';

		return $chosen;
	}

	private function render_card( int $id ): void {
		$customers = $this->factory->customers();
		$card      = $customers->find( $id );
		echo '<p class="cnwsbooking-customer-back"><a class="button" href="' . esc_url( remove_query_arg( 'customer', $this->base_url ) ) . '">&larr; ' . esc_html__( 'All customers', 'cnws-booking-system' ) . '</a>';
		/**
		 * Fires beside the way back on one customer card (API 1.1, 0.6.0); a module echoes its own buttons.
		 *
		 * @param int $id The customer card.
		 */
		do_action( 'cnwsbooking_customer_screen_actions', $id );
		echo '</p>';
		if ( null === $card || $card['anonymized'] ) {
			echo '<p>' . esc_html__( 'This customer card no longer exists.', 'cnws-booking-system' ) . '</p>';
			return;
		}
		echo '<h2 class="cnwsbooking-customer-name">' . esc_html( $card['name'] );
		if ( $card['birth_year'] > 0 ) {
			echo ' <span class="cnwsbooking-customer-age">' . esc_html( $this->age_label( $card['birth_year'] ) ) . '</span>';
		}
		echo '</h2>';
		/**
		 * Filters whether the card's own phone and email are edited here (API 1.1, 0.6.0). A module returns false for a
		 * person whose contact goes through someone else, such as a child booked by a parent.
		 *
		 * @param bool  $with_contact Default true.
		 * @param array $card         id, name, email, phone, birth_year.
		 */
		$this->details_form( $card, (bool) apply_filters( 'cnwsbooking_customer_screen_contact', true, $card ) );
		$this->note_form( $card );
		/**
		 * Fires between the notes and the bookings of one customer card (API 1.1, 0.6.0); a module echoes its sections.
		 *
		 * @param array  $card     id, name, email, phone, birth_year.
		 * @param string $base_url This screen; add_query_arg( 'customer', $id, $base_url ) opens another card.
		 */
		do_action( 'cnwsbooking_customer_screen_sections', $card, $this->base_url );
		$this->bookings( $card );
	}

	/** Name and year of birth; a card that books for itself also has its own mobile number and email. */
	private function details_form( array $card, bool $with_contact ): void {
		echo '<section class="cnwsbooking-customer-section"><h3>' . esc_html__( 'Details', 'cnws-booking-system' ) . '</h3>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden_action( 'save' );
		echo '<input type="hidden" name="customer_id" value="' . esc_attr( (string) $card['id'] ) . '">';
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->text_row( 'name', __( 'Name', 'cnws-booking-system' ), $card['name'], 'text', true );
		if ( $with_contact ) {
			$this->text_row( 'phone', __( 'Mobile number', 'cnws-booking-system' ), $card['phone'], 'tel' );
			$this->text_row( 'email', __( 'Email', 'cnws-booking-system' ), $card['email'], 'email' );
		}
		$this->year_row( $card['birth_year'] );
		echo '</tbody></table>';
		submit_button( __( 'Save customer', 'cnws-booking-system' ), 'primary', 'submit', false );
		echo '</form></section>';
	}

	/** The fixed note the staff see at every visit; the note for each visit is in the bookings below. */
	private function note_form( array $card ): void {
		$note = $this->factory->customers()->note( $card['id'] );
		echo '<section class="cnwsbooking-customer-section"><h3>' . esc_html__( 'Staff notes', 'cnws-booking-system' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Only the staff see the notes, in the calendar and here. Write what to remember at every visit, such as allergies or wishes. Notes for one visit, such as the colour and products used, are written in the calendar.', 'cnws-booking-system' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden_action( 'note' );
		echo '<input type="hidden" name="customer_id" value="' . esc_attr( (string) $card['id'] ) . '">';
		echo '<label class="screen-reader-text" for="cnwsbooking-customer-note">' . esc_html__( 'Note on the card', 'cnws-booking-system' ) . '</label>';
		echo '<textarea id="cnwsbooking-customer-note" class="large-text" name="card_note" rows="3" maxlength="' . esc_attr( (string) NativeCustomerRepository::NOTE_LENGTH ) . '">' . esc_textarea( $note ) . '</textarea>';
		echo '<p>';
		submit_button( __( 'Save note', 'cnws-booking-system' ), 'secondary', 'submit', false );
		echo '</p></form></section>';
	}

	/** Bookings where the card is the person who comes or the person who booked, newest first. */
	private function bookings( array $card ): void {
		$customers = $this->factory->customers();
		$ids       = array_unique( array_merge( $customers->reservations_for( $card['id'] ), $customers->reservations_booked_by( $card['id'] ) ) );
		rsort( $ids );
		echo '<section class="cnwsbooking-customer-section"><h3>' . esc_html__( 'Bookings', 'cnws-booking-system' ) . '</h3>';
		if ( empty( $ids ) ) {
			echo '<p class="description">' . esc_html__( 'No bookings yet.', 'cnws-booking-system' ) . '</p></section>';
			return;
		}
		$reservations = $this->factory->reservations()->find_many( $ids );
		$headings     = array( __( 'Time', 'cnws-booking-system' ), __( 'Service', 'cnws-booking-system' ), __( 'Coming', 'cnws-booking-system' ), __( 'Booked by', 'cnws-booking-system' ), __( 'Status', 'cnws-booking-system' ), __( 'Note', 'cnws-booking-system' ) );
		$notes        = $customers->visit_notes( $card['id'], 500 );
		echo '<table class="widefat striped cnwsbooking-admin-table cnwsbooking-customer-bookings"><thead><tr>';
		foreach ( $headings as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$names = array();
		foreach ( $ids as $id ) {
			$reservation = $reservations[ $id ] ?? null;
			$link        = $customers->link_for( $id );
			if ( null === $reservation || null === $link ) {
				continue;
			}
			foreach ( array( $link['customer_id'], $link['booker_id'] ) as $person_id ) {
				if ( ! isset( $names[ $person_id ] ) ) {
					$person              = $customers->find( $person_id );
					$names[ $person_id ] = null === $person ? '–' : $person['name'];
				}
			}
			$summary = $this->factory->meta()->for_reservation( $id )['core_form'] ?? array();
			$time    = wp_date( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ), $reservation['starts_at']->getTimestamp() );
			$values  = array( (string) $time, (string) ( $summary['service'] ?? '–' ), $names[ $link['customer_id'] ], $names[ $link['booker_id'] ], $this->status_label( $reservation['status'] ), $notes[ $id ] ?? '' );
			echo '<tr>';
			// The column name repeats in data-label, so the stacked rows on a phone still say what each value is.
			foreach ( $values as $index => $value ) {
				echo '<td data-label="' . esc_attr( $headings[ $index ] ) . '">' . esc_html( $value ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></section>';
	}

	public function handle_save(): void {
		$id   = $this->verify( 'save' );
		$card = $this->factory->customers()->find( $id );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in verify().
		$fields = array(
			'name'       => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'birth_year' => isset( $_POST['birth_year'] ) ? absint( wp_unslash( $_POST['birth_year'] ) ) : 0,
		);
		// A form without contact fields keeps what is stored.
		if ( isset( $_POST['phone'] ) ) {
			$fields['phone'] = sanitize_text_field( wp_unslash( $_POST['phone'] ) );
		}
		if ( isset( $_POST['email'] ) ) {
			$fields['email'] = sanitize_email( wp_unslash( $_POST['email'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( null === $card || $card['anonymized'] || '' === $fields['name'] ) {
			$this->back( 'invalid', $id );
		}
		try {
			$this->factory->customers()->update( $id, $fields );
		} catch ( RuntimeException $error ) {
			$this->back( 'failed', $id );
		}
		$this->back( 'saved', $id );
	}

	public function handle_note(): void {
		$id   = $this->verify( 'note' );
		$card = $this->factory->customers()->find( $id );
		$note = isset( $_POST['card_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['card_note'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify().
		if ( null === $card || $card['anonymized'] ) {
			$this->back( 'failed', $id );
		}
		try {
			$this->factory->customers()->save_note( $id, 0, $note, get_current_user_id() );
		} catch ( RuntimeException $error ) {
			$this->back( 'failed', $id );
		}
		$this->back( 'note_saved', $id );
	}

	private function notice(): void {
		$code     = isset( $_GET[ self::NOTICE ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice code.
		$messages = array(
			'saved'      => array( 'success', __( 'The customer was saved.', 'cnws-booking-system' ) ),
			'note_saved' => array( 'success', __( 'The note was saved.', 'cnws-booking-system' ) ),
			'invalid'    => array( 'error', __( 'Enter a name.', 'cnws-booking-system' ) ),
			'failed'     => array( 'error', __( 'The customer could not be saved.', 'cnws-booking-system' ) ),
		);
		if ( isset( $messages[ $code ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $messages[ $code ][0] ) . ' is-dismissible"><p>' . esc_html( $messages[ $code ][1] ) . '</p></div>';
		}
	}

	/** Check capability and nonce; returns the posted customer ID. */
	private function verify( string $action ): int {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'cnws-booking-system' ), 403 );
		}
		check_admin_referer( 'cnwsbooking_customer_' . $action );

		return isset( $_POST['customer_id'] ) ? absint( wp_unslash( $_POST['customer_id'] ) ) : 0;
	}

	private function back( string $notice, int $customer_id ): void {
		$url = add_query_arg(
			array(
				'page'       => $this->page_slug,
				'customer'   => $customer_id,
				self::NOTICE => $notice,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	private function hidden_action( string $action ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( 'cnwsbooking_customer_' . $action ) . '">';
		wp_nonce_field( 'cnwsbooking_customer_' . $action );
	}

	private function text_row( string $name, string $label, string $value, string $type, bool $required = false, string $prefix = 'cnwsbooking-customer-' ): void {
		$id = $prefix . $name;
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><input id="' . esc_attr( $id ) . '" class="regular-text" type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" maxlength="191" value="' . esc_attr( $value ) . '"' . ( $required ? ' required' : '' ) . '></td></tr>';
	}

	private function year_row( int $year, string $prefix = 'cnwsbooking-customer-' ): void {
		$id        = $prefix . 'birth-year';
		$this_year = (int) wp_date( 'Y' );
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Year of birth', 'cnws-booking-system' ) . '</label></th><td><input id="' . esc_attr( $id ) . '" class="small-text" type="number" name="birth_year" min="' . esc_attr( (string) ( $this_year - 120 ) ) . '" max="' . esc_attr( (string) $this_year ) . '" value="' . esc_attr( $year > 0 ? (string) $year : '' ) . '">';
		echo '<p class="description">' . esc_html__( 'Optional. Shows the age to the staff, for example for children.', 'cnws-booking-system' ) . '</p></td></tr>';
	}

	private function age_label( int $birth_year ): string {
		return sprintf(
			/* translators: %d: age in years. */
			_n( '%d year', '%d years', max( 0, (int) wp_date( 'Y' ) - $birth_year ), 'cnws-booking-system' ),
			max( 0, (int) wp_date( 'Y' ) - $birth_year )
		);
	}

	private function status_label( string $status ): string {
		$labels = array(
			'pending'   => __( 'Pending', 'cnws-booking-system' ),
			'confirmed' => __( 'Confirmed', 'cnws-booking-system' ),
			'cancelled' => __( 'Cancelled', 'cnws-booking-system' ),
			'completed' => __( 'Completed', 'cnws-booking-system' ),
		);

		return $labels[ $status ] ?? $status;
	}
}
