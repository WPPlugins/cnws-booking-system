<?php
/** Calendar projection provider contract. @package CNWSBooking */

namespace CNWSBooking\Contracts;

use CNWSBooking\Core\Calendar\CalendarProjection;
use CNWSBooking\Core\Calendar\CalendarQuery;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Produces one bounded module-neutral read model without mutations. */
interface CalendarProjectionProviderInterface {
	public function project( CalendarQuery $query ): CalendarProjection;
}
