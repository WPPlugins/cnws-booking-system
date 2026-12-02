<?php
/**
 * Service Definition lock manager contract.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Serializes definition-origin reservation creation and aggregate deletion. */
interface ServiceDefinitionLockManagerInterface {
	/** Acquire the lock for one positive Service Definition ID. */
	public function acquire( int $definition_id, int $timeout_seconds = 5 ): bool;

	/** Release the lock when held by this manager. */
	public function release( int $definition_id ): void;
}
