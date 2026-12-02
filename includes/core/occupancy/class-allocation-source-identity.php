<?php
/**
 * Generic allocation source identity.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Occupancy;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Identifies the producer-owned fact without requiring reservation storage. */
final class AllocationSourceIdentity {
	/** @var string */
	private $type;

	/** @var string */
	private $key;

	/** Construct one canonical source identity. */
	public function __construct( string $type, string $key ) {
		$type = trim( $type );
		$key  = trim( $key );
		if ( '' === $type || strlen( $type ) > 64 || 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $type ) ) {
			throw new InvalidArgumentException( 'Allocation source type must be a lowercase identifier.' );
		}
		if ( '' === $key || strlen( $key ) > 191 ) {
			throw new InvalidArgumentException( 'Allocation source key must contain 1 to 191 characters.' );
		}

		$this->type = $type;
		$this->key  = $key;
	}

	/** Return the generic producer type. */
	public function type(): string {
		return $this->type;
	}

	/** Return the producer-owned stable key. */
	public function key(): string {
		return $this->key;
	}

	/** Whether two source identities are exactly equal. */
	public function equals( self $other ): bool {
		return $this->type === $other->type && $this->key === $other->key;
	}
}
