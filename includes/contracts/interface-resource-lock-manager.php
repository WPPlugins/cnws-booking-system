<?php
/**
 * Resource lock manager contract.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates deterministic per-resource locks independently of SQL dialect.
 */
interface ResourceLockManagerInterface {
	/** Acquire all unique positive resource IDs in deterministic order. */
	public function acquire( array $lock_keys, int $timeout_seconds = 5 ): bool;

	/** Release resource IDs previously acquired by this manager. */
	public function release( array $lock_keys ): void;
}
