<?php
/**
 * Reservation contact snapshot.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Reservations;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Who a reservation is for, as given when it was booked.
 *
 * It is a snapshot: a host's guest record may change later without changing this.
 */
final class ReservationContact {
	/** @var string */ private $name;
	/** @var string */ private $email;
	/** @var string */ private $phone;
	/** @var string */ private $locale;

	public function __construct( string $name, string $email = '', string $phone = '', string $locale = '' ) {
		$name   = trim( $name );
		$email  = trim( $email );
		$phone  = trim( $phone );
		$locale = trim( $locale );
		if ( '' === $name && '' === $email && '' === $phone ) {
			throw new InvalidArgumentException( 'A contact needs a name, an email address or a phone number.' );
		}
		if ( strlen( $name ) > 191 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $name ) ) {
			throw new InvalidArgumentException( 'Contact name must be at most 191 printable characters.' );
		}
		if ( '' !== $email && ( strlen( $email ) > 191 || false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) ) {
			throw new InvalidArgumentException( 'Contact email address is invalid.' );
		}
		if ( strlen( $phone ) > 64 || 1 !== preg_match( '/^[0-9+().\/\s-]*$/', $phone ) ) {
			throw new InvalidArgumentException( 'Contact phone number is invalid.' );
		}
		if ( '' !== $locale && 1 !== preg_match( '/^[a-z]{2,3}(?:_[A-Z]{2})?$/', $locale ) ) {
			throw new InvalidArgumentException( 'Contact locale is invalid.' );
		}

		$this->name   = $name;
		$this->email  = strtolower( $email );
		$this->phone  = $phone;
		$this->locale = $locale;
	}

	public static function from_array( array $record ): self {
		foreach ( array( 'name', 'email', 'phone', 'locale' ) as $field ) {
			if ( isset( $record[ $field ] ) && ! is_scalar( $record[ $field ] ) ) {
				throw new InvalidArgumentException( 'Contact fields must be text.' );
			}
		}

		return new self(
			(string) ( $record['name'] ?? '' ),
			(string) ( $record['email'] ?? '' ),
			(string) ( $record['phone'] ?? '' ),
			(string) ( $record['locale'] ?? '' )
		);
	}

	public function name(): string {
		return $this->name;
	}

	public function email(): string {
		return $this->email;
	}

	public function phone(): string {
		return $this->phone;
	}

	public function locale(): string {
		return $this->locale;
	}

	public function to_array(): array {
		return array(
			'name'   => $this->name,
			'email'  => $this->email,
			'phone'  => $this->phone,
			'locale' => $this->locale,
		);
	}
}
