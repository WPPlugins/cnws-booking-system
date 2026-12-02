<?php
/**
 * Generic reservation link.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Reservations;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ties a reservation to something outside Core, such as a hotel stay or a delivery place.
 *
 * Core does not interpret the type or key; the product that registered the type does.
 * A reservation has at most one link of each type.
 */
final class ReservationLink {
	/** @var string */ private $type;
	/** @var string */ private $key;
	/** @var string */ private $owner;

	public function __construct( string $type, string $key, string $owner = '' ) {
		$type  = trim( $type );
		$key   = trim( $key );
		$owner = trim( $owner );
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_-]{0,63}$/', $type ) ) {
			throw new InvalidArgumentException( 'Link type must be a lowercase identifier.' );
		}
		if ( '' === $key || strlen( $key ) > 191 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $key ) ) {
			throw new InvalidArgumentException( 'Link key must contain 1 to 191 printable characters.' );
		}
		if ( '' !== $owner && 1 !== preg_match( '/^[a-z][a-z0-9_-]{0,63}$/', $owner ) ) {
			throw new InvalidArgumentException( 'Link owner must be a lowercase identifier.' );
		}

		$this->type  = $type;
		$this->key   = $key;
		$this->owner = $owner;
	}

	public static function from_array( array $record ): self {
		foreach ( array( 'type', 'key', 'owner' ) as $field ) {
			if ( isset( $record[ $field ] ) && ! is_scalar( $record[ $field ] ) ) {
				throw new InvalidArgumentException( 'Link fields must be text.' );
			}
		}

		return new self( (string) ( $record['type'] ?? '' ), (string) ( $record['key'] ?? '' ), (string) ( $record['owner'] ?? '' ) );
	}

	public function type(): string {
		return $this->type;
	}

	public function key(): string {
		return $this->key;
	}

	public function owner(): string {
		return $this->owner;
	}

	public function to_array(): array {
		return array(
			'type'  => $this->type,
			'key'   => $this->key,
			'owner' => $this->owner,
		);
	}
}
