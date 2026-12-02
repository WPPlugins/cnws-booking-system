<?php
/**
 * Clock contract.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Contracts;

use DateTimeImmutable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Supplies deterministic current time to future domain services.
 */
interface ClockInterface {
	/** Return the current immutable time in the configured application timezone. */
	public function now(): DateTimeImmutable;
}
