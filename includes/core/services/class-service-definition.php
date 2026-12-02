<?php
/**
 * Generic reusable service definition.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Names a reusable bookable service without module-specific vocabulary. */
final class ServiceDefinition {
	public const PROVENANCE_COMPLETE       = 'complete';
	public const PROVENANCE_LEGACY_UNKNOWN = 'legacy_unknown';
	public const SLOT_INTERVALS            = array( 5, 10, 15, 30, 60 );
	/** @var int */
	private $id;
	/** @var string */
	private $name;
	/** @var string */
	private $type;
	/** @var bool */
	private $active;
	/** @var DateTimeImmutable|null */
	private $created_at;
	/** @var DateTimeImmutable|null */
	private $updated_at;
	/** @var string */
	private $provenance_state;
	/** @var int|null */
	private $slot_interval;

	public function __construct( int $id, string $name, string $type, bool $active = true, ?DateTimeImmutable $created_at = null, ?DateTimeImmutable $updated_at = null, string $provenance_state = self::PROVENANCE_COMPLETE, ?int $slot_interval = null ) {
		$name = trim( $name );
		$type = trim( $type );
		if ( $id < 0 ) {
			throw new InvalidArgumentException( 'A service definition ID cannot be negative.' );
		}
		if ( '' === $name || strlen( $name ) > 191 ) {
			throw new InvalidArgumentException( 'Service definition name must contain 1 to 191 characters.' );
		}
		if ( '' === $type || strlen( $type ) > 64 || 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $type ) ) {
			throw new InvalidArgumentException( 'Service type must be a lowercase identifier.' );
		}
		if ( ! in_array( $provenance_state, array( self::PROVENANCE_COMPLETE, self::PROVENANCE_LEGACY_UNKNOWN ), true ) ) {
			throw new InvalidArgumentException( 'Service Definition provenance state is invalid.' );
		}
		if ( null !== $slot_interval && ! in_array( $slot_interval, self::SLOT_INTERVALS, true ) ) {
			throw new InvalidArgumentException( 'Service Definition start interval is not supported.' );
		}

		$utc                    = new DateTimeZone( 'UTC' );
		$this->id               = $id;
		$this->name             = $name;
		$this->type             = $type;
		$this->active           = $active;
		$this->created_at       = null === $created_at ? null : $created_at->setTimezone( $utc );
		$this->updated_at       = null === $updated_at ? null : $updated_at->setTimezone( $utc );
		$this->provenance_state = $provenance_state;
		$this->slot_interval    = $slot_interval;
	}

	public static function from_array( array $record ): self {
		return new self(
			isset( $record['id'] ) ? (int) $record['id'] : 0,
			(string) ( $record['name'] ?? '' ),
			(string) ( $record['service_type'] ?? $record['type'] ?? '' ),
			array_key_exists( 'active', $record ) ? (bool) $record['active'] : true,
			isset( $record['created_at'] ) ? self::date_time( $record['created_at'] ) : null,
			isset( $record['updated_at'] ) ? self::date_time( $record['updated_at'] ) : null,
			(string) ( $record['provenance_state'] ?? self::PROVENANCE_COMPLETE ),
			isset( $record['slot_interval_minutes'] ) && '' !== (string) $record['slot_interval_minutes'] ? (int) $record['slot_interval_minutes'] : null
		);
	}

	public function id(): int {
		return $this->id;
	}

	public function name(): string {
		return $this->name;
	}

	public function type(): string {
		return $this->type;
	}

	public function is_active(): bool {
		return $this->active;
	}

	public function provenance_state(): string {
		return $this->provenance_state;
	}

	/** Minutes between allowed start times, counted from local midnight; null allows any whole minute. */
	public function slot_interval_minutes(): ?int {
		return $this->slot_interval;
	}

	/** Whether a local start time falls on the definition's start interval. */
	public function allows_start( \DateTimeInterface $local_start ): bool {
		if ( null === $this->slot_interval ) {
			return true;
		}
		$minutes = (int) $local_start->format( 'G' ) * 60 + (int) $local_start->format( 'i' );

		return 0 === $minutes % $this->slot_interval;
	}

	public function to_array(): array {
		return array(
			'id'                    => $this->id,
			'name'                  => $this->name,
			'service_type'          => $this->type,
			'active'                => $this->active,
			'provenance_state'      => $this->provenance_state,
			'slot_interval_minutes' => $this->slot_interval,
			'created_at'            => $this->created_at,
			'updated_at'            => $this->updated_at,
		);
	}

	private static function date_time( $value ): DateTimeImmutable {
		if ( $value instanceof DateTimeImmutable ) {
			return $value->setTimezone( new DateTimeZone( 'UTC' ) );
		}

		return new DateTimeImmutable( (string) $value, new DateTimeZone( 'UTC' ) );
	}
}
