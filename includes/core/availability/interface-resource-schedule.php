<?php
/**
 * Resource base availability schedule contract.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Availability;

use DateTimeImmutable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Resolves recurring base availability for a concrete local date. */
interface ResourceScheduleInterface {
	/** Return normalized intervals for the supplied date. */
	public function intervals_for( DateTimeImmutable $date ): IntervalSet;

	/** Return the recurrence identifier. */
	public function recurrence(): string;
}
