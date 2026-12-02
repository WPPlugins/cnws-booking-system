<?php
/**
 * Generic reservation aggregate root.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Reservations;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use CNWSBooking\Core\IdempotencyKey;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Stores the full customer journey independently from resource occupancy. */
final class Reservation {
	public const STATUS_PENDING   = 'pending';
	public const STATUS_CONFIRMED = 'confirmed';
	public const STATUS_CANCELLED = 'cancelled';
	public const STATUS_COMPLETED = 'completed';

	/** @var int */
	private $id;

	/** @var string */
	private $status;

	/** @var DateTimeImmutable */
	private $starts_at;

	/** @var DateTimeImmutable */
	private $ends_at;

	/** @var int */
	private $party_size;

	/** @var string|null */
	private $customer_type;

	/** @var string|null */
	private $customer_key;

	/** @var IdempotencyKey */
	private $idempotency_key;

	/** @var string */
	private $command_fingerprint;

	/** @var bool */
	private $soft_override_used;

	/** @var string[] */
	private $soft_override_reasons;

	/** @var DateTimeImmutable|null */
	private $created_at;

	/** @var DateTimeImmutable|null */
	private $updated_at;
	/** @var int|null */
	private $source_service_definition_id;

	/** Construct one validated reservation journey. */
	public function __construct( int $id, string $status, DateTimeImmutable $starts_at, DateTimeImmutable $ends_at, int $party_size, ?string $customer_type, ?string $customer_key, IdempotencyKey $idempotency_key, string $command_fingerprint, bool $soft_override_used = false, array $soft_override_reasons = array(), ?DateTimeImmutable $created_at = null, ?DateTimeImmutable $updated_at = null, ?int $source_service_definition_id = null ) {
		$utc           = new DateTimeZone( 'UTC' );
		$starts_at     = $starts_at->setTimezone( $utc );
		$ends_at       = $ends_at->setTimezone( $utc );
		$customer_type = null === $customer_type ? null : trim( $customer_type );
		$customer_key  = null === $customer_key ? null : trim( $customer_key );
		if ( $id < 0 || $ends_at <= $starts_at || $party_size < 1 ) {
			throw new InvalidArgumentException( 'Reservation ID, journey interval, and party size are invalid.' );
		}
		if ( ! in_array( $status, self::statuses(), true ) ) {
			throw new InvalidArgumentException( 'Reservation status is invalid.' );
		}
		if ( ( null === $customer_type ) !== ( null === $customer_key ) ) {
			throw new InvalidArgumentException( 'Customer type and key must both be supplied or both be omitted.' );
		}
		if ( null !== $customer_type && ( '' === $customer_type || strlen( $customer_type ) > 64 || 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $customer_type ) ) ) {
			throw new InvalidArgumentException( 'Customer type must be a lowercase identifier.' );
		}
		if ( null !== $customer_key && ( '' === $customer_key || strlen( $customer_key ) > 191 ) ) {
			throw new InvalidArgumentException( 'Customer key must contain 1 to 191 characters.' );
		}
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $command_fingerprint ) ) {
			throw new InvalidArgumentException( 'Reservation command fingerprint must be a SHA-256 value.' );
		}
		if ( null !== $source_service_definition_id && $source_service_definition_id < 1 ) {
			throw new InvalidArgumentException( 'Reservation Service Definition provenance must be null or a positive ID.' );
		}
		foreach ( $soft_override_reasons as $reason ) {
			if ( ! is_string( $reason ) || '' === trim( $reason ) ) {
				throw new InvalidArgumentException( 'Soft override reasons must be non-empty strings.' );
			}
		}

		$this->id                           = $id;
		$this->status                       = $status;
		$this->starts_at                    = $starts_at;
		$this->ends_at                      = $ends_at;
		$this->party_size                   = $party_size;
		$this->customer_type                = $customer_type;
		$this->customer_key                 = $customer_key;
		$this->idempotency_key              = $idempotency_key;
		$this->command_fingerprint          = $command_fingerprint;
		$this->soft_override_used           = $soft_override_used;
		$this->soft_override_reasons        = array_values( array_unique( $soft_override_reasons ) );
		$this->created_at                   = null === $created_at ? null : $created_at->setTimezone( $utc );
		$this->updated_at                   = null === $updated_at ? null : $updated_at->setTimezone( $utc );
		$this->source_service_definition_id = $source_service_definition_id;
	}

	/** Build one reservation from a storage-neutral record. */
	public static function from_array( array $record ): self {
		foreach ( array( 'status', 'starts_at', 'ends_at', 'idempotency_key', 'command_fingerprint' ) as $required ) {
			if ( ! array_key_exists( $required, $record ) ) {
				throw new InvalidArgumentException( 'Reservation records require status, journey, idempotency, and fingerprint values.' );
			}
		}

		return new self(
			isset( $record['id'] ) ? (int) $record['id'] : 0,
			(string) $record['status'],
			self::date_time( $record['starts_at'] ),
			self::date_time( $record['ends_at'] ),
			isset( $record['party_size'] ) ? (int) $record['party_size'] : 1,
			isset( $record['customer_type'] ) ? (string) $record['customer_type'] : null,
			isset( $record['customer_key'] ) ? (string) $record['customer_key'] : null,
			new IdempotencyKey( (string) $record['idempotency_key'] ),
			(string) $record['command_fingerprint'],
			! empty( $record['soft_override_used'] ),
			isset( $record['soft_override_reasons'] ) && is_array( $record['soft_override_reasons'] ) ? $record['soft_override_reasons'] : array(),
			isset( $record['created_at'] ) ? self::date_time( $record['created_at'] ) : null,
			isset( $record['updated_at'] ) ? self::date_time( $record['updated_at'] ) : null,
			isset( $record['source_service_definition_id'] ) ? (int) $record['source_service_definition_id'] : null
		);
	}

	/** Return supported generic statuses. */
	public static function statuses(): array {
		return array( self::STATUS_PENDING, self::STATUS_CONFIRMED, self::STATUS_CANCELLED, self::STATUS_COMPLETED );
	}

	public function id(): int {
		return $this->id;
	}

	public function status(): string {
		return $this->status;
	}

	public function starts_at(): DateTimeImmutable {
		return $this->starts_at;
	}

	public function ends_at(): DateTimeImmutable {
		return $this->ends_at;
	}

	public function party_size(): int {
		return $this->party_size;
	}

	public function idempotency_key(): IdempotencyKey {
		return $this->idempotency_key;
	}

	public function command_fingerprint(): string {
		return $this->command_fingerprint;
	}

	public function soft_override_used(): bool {
		return $this->soft_override_used;
	}

	public function soft_override_reasons(): array {
		return $this->soft_override_reasons;
	}

	public function source_service_definition_id(): ?int {
		return $this->source_service_definition_id;
	}

	/** Return all storage-neutral fields. */
	public function to_array(): array {
		return array(
			'id'                           => $this->id,
			'status'                       => $this->status,
			'starts_at'                    => $this->starts_at,
			'ends_at'                      => $this->ends_at,
			'party_size'                   => $this->party_size,
			'customer_type'                => $this->customer_type,
			'customer_key'                 => $this->customer_key,
			'source_service_definition_id' => $this->source_service_definition_id,
			'idempotency_key'              => $this->idempotency_key->value(),
			'command_fingerprint'          => $this->command_fingerprint,
			'soft_override_used'           => $this->soft_override_used,
			'soft_override_reasons'        => $this->soft_override_reasons,
			'created_at'                   => $this->created_at,
			'updated_at'                   => $this->updated_at,
		);
	}

	/** Normalize a concrete date-time to UTC. */
	private static function date_time( $value ): DateTimeImmutable {
		if ( $value instanceof DateTimeImmutable ) {
			return $value->setTimezone( new DateTimeZone( 'UTC' ) );
		}
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			throw new InvalidArgumentException( 'Reservation date-times must be immutable values or UTC strings.' );
		}

		return new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
	}
}
