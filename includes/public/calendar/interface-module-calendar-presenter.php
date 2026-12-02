<?php
/** Public module Calendar presenter contract. @package CNWSBooking */

namespace CNWSBooking\PublicApi\Calendar;

use CNWSBooking\Contracts\CalendarUiPresenterInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Supplies presentation only; no persistence or business decisions belong here. */
interface ModuleCalendarPresenterInterface extends CalendarUiPresenterInterface {
	public function page_subtitle(): string;

	/** Return resource title and optional metadata. */
	public function resource_content( array $resource ): array;

	/** Return optional title, message and escaped-link actions for an empty projection. */
	public function empty_state(): array;

	/** Return optional neutral labels, including period_labels keyed by configured day count. */
	public function filter_labels(): array;

	/** Return drawer label overrides and optional structured module sections. */
	public function detail_presentation( array $detail ): array;
}
