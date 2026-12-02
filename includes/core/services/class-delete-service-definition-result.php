<?php
/**
 * Structured Service Definition delete result.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reports expected safe-delete outcomes without exposing persistence errors. */
final class DeleteServiceDefinitionResult {
	public const DELETED          = 'deleted';
	public const NOT_FOUND        = 'not_found';
	public const IN_USE           = 'in_use';
	public const HISTORY_UNKNOWN  = 'history_unknown';
	public const LOCK_UNAVAILABLE = 'lock_unavailable';

	/** @var string */ private $status;

	public function __construct( string $status ) {
		$this->status = $status;
	}

	public function status(): string {
		return $this->status;
	}

	public function succeeded(): bool {
		return self::DELETED === $this->status;
	}
}
