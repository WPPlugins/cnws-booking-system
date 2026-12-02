<?php
/** Calendar UI presenter contract. @package CNWSBooking */

namespace CNWSBooking\Contracts;

use CNWSBooking\Core\Calendar\CalendarUiConfig;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Supplies neutral labels and scale configuration without owning Calendar data. */
interface CalendarUiPresenterInterface {
	public function config(): CalendarUiConfig;
	public function page_title(): string;
	public function group_label( string $group_key, string $projected_label ): string;
	/** Return compact event content with a required title and optional metadata. */
	public function event_content( array $event ): array;
}
