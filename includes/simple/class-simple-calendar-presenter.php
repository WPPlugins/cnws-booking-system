<?php
/** Calendar presentation for the simple module. @package CNWSBooking */

namespace CNWSBooking\Simple;

use CNWSBooking\Core\Calendar\CalendarUiConfig;
use CNWSBooking\PublicApi\Calendar\ModuleCalendarPresenterInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Shows the calendar's bookings with the customer and the drawer's cancel and move commands. */
final class SimpleCalendarPresenter implements ModuleCalendarPresenterInterface {
	/** @var CalendarUiConfig */ private $config;
	/** @var callable */ private $actions;

	public function __construct( callable $actions ) {
		$this->actions = $actions;
		$this->config  = new CalendarUiConfig(
			array(
				'time' => array( 1, 3, 7 ),
				'date' => array( 7, 14, 30 ),
			),
			'time',
			7,
			420,
			1320
		);
	}

	public function config(): CalendarUiConfig {
		return $this->config;
	}

	public function page_title(): string {
		return __( 'Bookings', 'cnws-booking-system' );
	}

	public function page_subtitle(): string {
		return __( 'Bookings made online and their payment status.', 'cnws-booking-system' );
	}

	public function group_label( string $group_key, string $projected_label ): string {
		return SimpleModule::RESOURCE_TYPE === $group_key ? __( 'Calendar', 'cnws-booking-system' ) : $projected_label;
	}

	public function resource_content( array $resource ): array {
		$capacity = (int) ( $resource['capacity'] ?? 1 );

		return array(
			'title'    => (string) ( $resource['label'] ?? '' ),
			/* translators: %d: number of bookings the calendar takes at the same time. */
			'metadata' => $capacity > 1 ? sprintf( __( '%d at a time', 'cnws-booking-system' ), $capacity ) : '',
		);
	}

	public function event_content( array $event ): array {
		return array(
			'title'    => (string) ( $event['title'] ?? '' ),
			'metadata' => trim( (string) ( $event['context']['attendee_name'] ?? $event['context']['contact_name'] ?? '' ) ),
		);
	}

	public function empty_state(): array {
		return array(
			'title'   => __( 'No calendar yet', 'cnws-booking-system' ),
			'message' => __( 'Create a service to set up the calendar.', 'cnws-booking-system' ),
			'actions' => array(
				array(
					'label' => __( 'Create service', 'cnws-booking-system' ),
					'url'   => admin_url( 'admin.php?page=' . SimpleAdmin::SETUP_PAGE ),
				),
			),
		);
	}

	public function filter_labels(): array {
		return array();
	}

	public function detail_presentation( array $detail ): array {
		return array(
			'labels'   => array( 'partySize' => __( 'People', 'cnws-booking-system' ) ),
			'sections' => array(),
			'actions'  => (array) call_user_func( $this->actions, $detail ),
		);
	}
}
