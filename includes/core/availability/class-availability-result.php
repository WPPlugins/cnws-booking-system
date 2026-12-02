<?php
/**
 * Soft availability result.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Availability;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Carries effective intervals and the first failed soft-availability layer. */
final class AvailabilityResult {
	public const AVAILABLE                 = 'available';
	public const RESOURCE_NOT_FOUND        = 'resource_not_found';
	public const RESOURCE_INACTIVE         = 'resource_inactive';
	public const OUTSIDE_OPENING_HOURS     = 'outside_opening_hours';
	public const OUTSIDE_RESOURCE_SCHEDULE = 'outside_resource_schedule';
	public const BLOCKED_BY_EXCEPTION      = 'blocked_by_exception';

	/** @var string */
	private $reason;

	/** @var IntervalSet */
	private $intervals;

	/** Construct a result from one reason and its effective interval set. */
	public function __construct( string $reason, IntervalSet $intervals ) {
		$this->reason    = $reason;
		$this->intervals = $intervals;
	}

	/** Build an available result. */
	public static function available( IntervalSet $intervals ): self {
		return new self( self::AVAILABLE, $intervals );
	}

	/** Build an unavailable result with no effective intervals. */
	public static function unavailable( string $reason ): self {
		return new self( $reason, new IntervalSet() );
	}

	/** Whether at least one effective interval is available. */
	public function is_available(): bool {
		return self::AVAILABLE === $this->reason && ! $this->intervals->is_empty();
	}

	/** Return the stable availability reason identifier. */
	public function reason(): string {
		return $this->reason;
	}

	/** Return normalized effective intervals. */
	public function intervals(): IntervalSet {
		return $this->intervals;
	}
}
