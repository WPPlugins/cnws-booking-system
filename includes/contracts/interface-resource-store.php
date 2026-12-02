<?php
/**
 * Resource write contract.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Persists validated resource records without expanding the query contract. */
interface ResourceStoreInterface {
	/** Create one resource and return its canonical identifier. */
	public function create( array $resource ): int;

	/** Apply allowed changes to one resource. */
	public function update( int $resource_id, array $changes ): bool;

	/** Make one resource inactive without removing related availability data. */
	public function deactivate( int $resource_id ): bool;
}
