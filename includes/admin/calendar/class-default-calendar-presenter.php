<?php
/** Default neutral Calendar UI presenter. @package CNWSBooking */

namespace CNWSBooking\Admin\Calendar;

use CNWSBooking\Core\Calendar\CalendarUiConfig;
use CNWSBooking\PublicApi\Calendar\ModuleCalendarPresenterInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Provides a standalone foundation preview without module vocabulary. */
final class DefaultCalendarPresenter implements ModuleCalendarPresenterInterface {
	/** @var CalendarUiConfig */ private $config;

	public function __construct( ?CalendarUiConfig $config = null ) {
		$this->config = null !== $config ? $config : new CalendarUiConfig();
	}

	public function config(): CalendarUiConfig {
		return $this->config;
	}

	public function page_title(): string {
		return __( 'Calendar Preview', 'cnws-booking-system' );
	}

	public function page_subtitle(): string {
		return __( 'Shared read-only Calendar foundation', 'cnws-booking-system' );
	}

	public function group_label( string $group_key, string $projected_label ): string {
		return '' !== trim( $projected_label ) ? $projected_label : $group_key;
	}

	public function event_content( array $event ): array {
		return array(
			'title'    => (string) ( $event['title'] ?? '' ),
			'metadata' => '',
		);
	}

	public function resource_content( array $resource ): array {
		return array(
			'title'    => (string) ( $resource['label'] ?? '' ),
			/* translators: %d: number of simultaneous bookings. */
			'metadata' => sprintf( __( 'Capacity %d', 'cnws-booking-system' ), (int) ( $resource['capacity'] ?? 0 ) ),
		);
	}

	public function empty_state(): array {
		return array(
			'title'   => __( 'Nothing to show yet', 'cnws-booking-system' ),
			'message' => __( 'No resources or reservations are available for this view.', 'cnws-booking-system' ),
			'actions' => array(),
		);
	}

	public function filter_labels(): array {
		return array();
	}

	public function detail_presentation( array $detail ): array {
		return array(
			'labels'   => array(),
			'sections' => array(),
		);
	}
}
