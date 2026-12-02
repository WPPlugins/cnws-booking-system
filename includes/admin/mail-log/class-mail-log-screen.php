<?php
/** Booking mail log screen. @package CNWSBooking */

namespace CNWSBooking\Admin\MailLog;

use CNWSBooking\Frontend\BookingMailer;
use CNWSBooking\Infrastructure\WordPress\NativeMailLogRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Lists booking mails, newest first, with a filter for new, moved and cancelled bookings. */
final class MailLogScreen {
	public const PER_PAGE = 50;

	/** @var NativeMailLogRepository */ private $log;

	public function __construct( NativeMailLogRepository $log ) {
		$this->log = $log;
	}

	/** Filter key => mail types. */
	public static function filters(): array {
		return array(
			'all'       => array(),
			'cancelled' => array( 'customer_cancelled', 'business_cancelled' ),
			'changed'   => array( 'customer_changed', 'business_changed' ),
			'new'       => array( 'customer_confirmation', 'business_new' ),
		);
	}

	/** Echo the screen; the caller has checked the capability. $base_url points at this screen. */
	public function render( string $base_url ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filter and page choice.
		$filter = isset( $_GET['mail_filter'] ) ? sanitize_key( wp_unslash( $_GET['mail_filter'] ) ) : 'all';
		$page   = isset( $_GET['mail_page'] ) ? max( 1, absint( wp_unslash( $_GET['mail_page'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$filters = self::filters();
		$filter  = isset( $filters[ $filter ] ) ? $filter : 'all';
		$rows    = $this->log->latest( $filters[ $filter ], self::PER_PAGE, $page );
		$more    = count( $rows ) > self::PER_PAGE;
		$rows    = array_slice( $rows, 0, self::PER_PAGE );
		$labels  = array(
			'all'       => __( 'All', 'cnws-booking-system' ),
			'cancelled' => __( 'Cancellations', 'cnws-booking-system' ),
			'changed'   => __( 'Moved', 'cnws-booking-system' ),
			'new'       => __( 'New bookings', 'cnws-booking-system' ),
		);

		echo '<p>' . esc_html(
			sprintf(
				/* translators: %d: number of days entries are kept. */
				__( 'Every booking email is listed here, also the ones the business has switched off in Settings. Entries are deleted after %d days.', 'cnws-booking-system' ),
				BookingMailer::retention_days()
			)
		) . '</p>';
		echo '<ul class="subsubsub">';
		$links = array();
		foreach ( $labels as $key => $label ) {
			$links[] = '<li><a href="' . esc_url( add_query_arg( 'mail_filter', $key, $base_url ) ) . '"' . ( $key === $filter ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		echo implode( ' | ', $links ) . '</ul><br class="clear">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each link is escaped above.

		if ( empty( $rows ) ) {
			echo '<p>' . esc_html__( 'No emails yet.', 'cnws-booking-system' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped cnwsbooking-admin-table cnwsbooking-mail-log"><thead><tr>';
		foreach ( array( __( 'Time', 'cnws-booking-system' ), __( 'Email', 'cnws-booking-system' ), __( 'Recipient', 'cnws-booking-system' ), __( 'Status', 'cnws-booking-system' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$time = wp_date( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ), $row['created_at']->getTimestamp() );
			echo '<tr><td>' . esc_html( (string) $time ) . '</td><td>';
			if ( '' === $row['subject'] && '' === $row['message'] ) {
				echo esc_html( self::type_label( $row['type'] ) );
			} else {
				echo '<details><summary>' . esc_html( '' !== $row['subject'] ? $row['subject'] : self::type_label( $row['type'] ) ) . '</summary><pre class="cnwsbooking-mail-log-message">' . esc_html( $row['message'] ) . '</pre></details>';
			}
			echo '<span class="description">' . esc_html( self::type_label( $row['type'] ) ) . '</span></td>';
			echo '<td>' . esc_html( '' !== $row['recipient'] ? $row['recipient'] : '–' ) . '</td>';
			echo '<td><span class="cnwsbooking-mail-status is-' . esc_attr( $row['status'] ) . '">' . esc_html( self::status_label( $row['status'] ) ) . '</span></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="cnwsbooking-mail-log-pages">';
		if ( $page > 1 ) {
			echo '<a class="button" href="' . esc_url(
				add_query_arg(
					array(
						'mail_filter' => $filter,
						'mail_page'   => $page - 1,
					),
					$base_url
				)
			) . '">' . esc_html__( 'Newer', 'cnws-booking-system' ) . '</a> ';
		}
		if ( $more ) {
			echo '<a class="button" href="' . esc_url(
				add_query_arg(
					array(
						'mail_filter' => $filter,
						'mail_page'   => $page + 1,
					),
					$base_url
				)
			) . '">' . esc_html__( 'Older', 'cnws-booking-system' ) . '</a>';
		}
		echo '</p>';
	}

	public static function type_label( string $type ): string {
		$labels = array(
			'customer_confirmation' => __( 'Confirmation to the customer', 'cnws-booking-system' ),
			'business_new'          => __( 'New booking to the business', 'cnws-booking-system' ),
			'customer_changed'      => __( 'Change to the customer', 'cnws-booking-system' ),
			'business_changed'      => __( 'Change to the business', 'cnws-booking-system' ),
			'customer_cancelled'    => __( 'Cancellation to the customer', 'cnws-booking-system' ),
			'business_cancelled'    => __( 'Cancellation to the business', 'cnws-booking-system' ),
		);

		return $labels[ $type ] ?? $type;
	}

	public static function status_label( string $status ): string {
		$labels = array(
			'sent'     => __( 'Sent', 'cnws-booking-system' ),
			'failed'   => __( 'Could not be sent', 'cnws-booking-system' ),
			'disabled' => __( 'Not sent (switched off)', 'cnws-booking-system' ),
			'skipped'  => __( 'Not sent (no address)', 'cnws-booking-system' ),
		);

		return $labels[ $status ] ?? $status;
	}
}
