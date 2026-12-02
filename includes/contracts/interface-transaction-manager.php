<?php
/**
 * Transaction manager contract.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Defines the atomic persistence boundary used by reservation allocation.
 */
interface TransactionManagerInterface {
	/** Begin one transaction. */
	public function begin(): void;

	/** Commit the active transaction. */
	public function commit(): void;

	/** Roll back the active transaction. */
	public function rollback(): void;

	/** Whether this manager currently owns an active transaction. */
	public function is_active(): bool;
}
