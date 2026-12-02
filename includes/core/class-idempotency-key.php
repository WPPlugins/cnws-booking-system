<?php
/**
 * Neutral reservation command idempotency identity.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Identifies one caller-issued command without deriving identity from Hotel data.
 */
final class IdempotencyKey {
	/** @var string */
	private $value;

	/**
	 * @param string $value Caller-supplied stable command identity.
	 */
	public function __construct( string $value ) {
		$value = trim( $value );
		if ( '' === $value ) {
			throw new InvalidArgumentException( 'An idempotency key must not be empty.' );
		}

		$this->value = $value;
	}

	/** Build a fixed-width identity from a producer and its unique command ID. */
	public static function from_command( string $producer, string $command_id ): self {
		$producer   = trim( $producer );
		$command_id = trim( $command_id );
		if ( '' === $producer || '' === $command_id ) {
			throw new InvalidArgumentException( 'Producer and command ID are required.' );
		}

		return new self( hash( 'sha256', $producer . "\0" . $command_id ) );
	}

	/** Return the storage-safe identity. */
	public function value(): string {
		return $this->value;
	}

	/** Return the storage-safe identity when used as a string. */
	public function __toString(): string {
		return $this->value;
	}
}
