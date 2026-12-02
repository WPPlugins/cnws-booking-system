<?php
/**
 * Structured non-persistent reservation preflight result.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Reservations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Carries a booking decision and safe module-facing diagnostic context. */
final class ReservationPreflightResult {
	public const AVAILABLE             = 'reservation_preflight_available';
	public const DEFINITION_NOT_FOUND  = 'definition_not_found';
	public const DEFINITION_INACTIVE   = 'definition_inactive';
	public const START_NOT_ON_INTERVAL = 'start_not_on_interval';
	public const ASSIGNMENT_MISSING    = 'assignment_missing';
	public const INVALID_ASSIGNMENT    = 'invalid_definition_assignment';
	public const CONTINUITY_MISMATCH   = 'continuity_mismatch';
	public const RESOURCE_NOT_FOUND    = 'resource_not_found';
	public const RESOURCE_INACTIVE     = 'resource_inactive';
	public const CAPACITY_CONFLICT     = 'capacity_conflict';

	/** @var string */ private $code;
	/** @var array */ private $data;
	/** @var array */ private $context;

	public function __construct( string $code, array $data = array(), array $context = array() ) {
		$this->code    = $code;
		$this->data    = $data;
		$this->context = $context;
	}

	public function is_available(): bool {
		return self::AVAILABLE === $this->code;
	}

	public function code(): string {
		return $this->code;
	}

	public function data(): array {
		return $this->data;
	}

	public function context(): array {
		return $this->context;
	}
}
