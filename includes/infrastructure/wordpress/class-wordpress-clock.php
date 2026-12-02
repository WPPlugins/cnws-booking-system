<?php
/**
 * WordPress application clock.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

use DateTimeImmutable;
use CNWSBooking\Contracts\ClockInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Supplies current time in the configured WordPress timezone. */
final class WordPressClock implements ClockInterface {
	/** Return current immutable application time. */
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( 'now', wp_timezone() );
	}
}
