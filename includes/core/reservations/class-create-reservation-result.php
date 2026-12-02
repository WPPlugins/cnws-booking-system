<?php
/**
 * Structured create-reservation result.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Reservations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reports expected command rejection without using persistence exceptions. */
final class CreateReservationResult {
	public const CREATED               = 'created';
	public const EXISTING              = 'existing';
	public const IDEMPOTENCY_CONFLICT  = 'idempotency_conflict';
	public const SOFT_UNAVAILABLE      = 'soft_unavailable';
	public const CAPACITY_CONFLICT     = 'capacity_conflict';
	public const LOCK_UNAVAILABLE      = 'lock_unavailable';
	public const DEFINITION_NOT_FOUND  = 'definition_not_found';
	public const DEFINITION_INACTIVE   = 'definition_inactive';
	public const START_NOT_ON_INTERVAL = 'start_not_on_interval';

	/** @var string */
	private $status;
	/** @var int */
	private $reservation_id;
	/** @var string */
	private $reason;
	/** @var bool */
	private $soft_override_used;
	/** @var string[] */
	private $soft_override_reasons;

	public function __construct( string $status, int $reservation_id = 0, string $reason = '', bool $soft_override_used = false, array $soft_override_reasons = array() ) {
		$this->status                = $status;
		$this->reservation_id        = max( 0, $reservation_id );
		$this->reason                = $reason;
		$this->soft_override_used    = $soft_override_used;
		$this->soft_override_reasons = array_values( array_unique( $soft_override_reasons ) );
	}

	public function status(): string {
		return $this->status;
	}

	public function succeeded(): bool {
		return in_array( $this->status, array( self::CREATED, self::EXISTING ), true );
	}

	public function reservation_id(): int {
		return $this->reservation_id;
	}

	public function reason(): string {
		return $this->reason;
	}

	public function soft_override_used(): bool {
		return $this->soft_override_used;
	}

	public function soft_override_reasons(): array {
		return $this->soft_override_reasons;
	}
}
