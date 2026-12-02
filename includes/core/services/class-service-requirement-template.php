<?php
/**
 * Generic phase resource requirement template.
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

/** Describes the resource constraint which a caller must resolve explicitly in v1. */
final class ServiceRequirementTemplate {
	public const KIND_RESOURCE_TYPE  = 'resource_type';
	public const KIND_EXACT_RESOURCE = 'exact_resource';

	/** @var int */ private $id;
	/** @var int */ private $phase_template_id;
	/** @var string */ private $key;
	/** @var string */ private $kind;
	/** @var string|null */ private $resource_type;
	/** @var int|null */ private $exact_resource_id;
	/** @var int */ private $capacity_units;
	/** @var string|null */ private $continuity_key;
	/** @var DateTimeImmutable|null */ private $created_at;
	/** @var DateTimeImmutable|null */ private $updated_at;

	public function __construct( int $id, int $phase_template_id, string $key, string $kind, ?string $resource_type, ?int $exact_resource_id, int $capacity_units = 1, ?string $continuity_key = null, bool $required = true, ?DateTimeImmutable $created_at = null, ?DateTimeImmutable $updated_at = null ) {
		$key            = trim( $key );
		$resource_type  = null === $resource_type ? null : trim( $resource_type );
		$continuity_key = null === $continuity_key ? null : trim( $continuity_key );
		if ( $id < 0 || $phase_template_id < 0 || $capacity_units < 1 ) {
			throw new InvalidArgumentException( 'Requirement template IDs and capacity units are invalid.' );
		}
		if ( '' === $key || strlen( $key ) > 64 || 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $key ) ) {
			throw new InvalidArgumentException( 'Requirement key must be a lowercase identifier.' );
		}
		if ( ! in_array( $kind, array( self::KIND_RESOURCE_TYPE, self::KIND_EXACT_RESOURCE ), true ) ) {
			throw new InvalidArgumentException( 'Requirement kind is not supported.' );
		}
		if ( ! $required ) {
			throw new InvalidArgumentException( 'Optional requirements are reserved for a later contract version.' );
		}
		if ( self::KIND_RESOURCE_TYPE === $kind && ( null === $resource_type || 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $resource_type ) ) ) {
			throw new InvalidArgumentException( 'A resource-type requirement needs a valid resource type.' );
		}
		if ( self::KIND_EXACT_RESOURCE === $kind && ( null === $exact_resource_id || $exact_resource_id < 1 ) ) {
			throw new InvalidArgumentException( 'An exact-resource requirement needs a resource ID.' );
		}
		if ( null !== $continuity_key && ( '' === $continuity_key || strlen( $continuity_key ) > 191 ) ) {
			throw new InvalidArgumentException( 'Continuity key must contain 1 to 191 characters.' );
		}

		$utc                     = new DateTimeZone( 'UTC' );
		$this->id                = $id;
		$this->phase_template_id = $phase_template_id;
		$this->key               = $key;
		$this->kind              = $kind;
		$this->resource_type     = $resource_type;
		$this->exact_resource_id = $exact_resource_id;
		$this->capacity_units    = $capacity_units;
		$this->continuity_key    = $continuity_key;
		$this->created_at        = null === $created_at ? null : $created_at->setTimezone( $utc );
		$this->updated_at        = null === $updated_at ? null : $updated_at->setTimezone( $utc );
	}

	public static function from_array( array $record ): self {
		return new self(
			isset( $record['id'] ) ? (int) $record['id'] : 0,
			isset( $record['phase_template_id'] ) ? (int) $record['phase_template_id'] : 0,
			(string) ( $record['requirement_key'] ?? '' ),
			(string) ( $record['requirement_kind'] ?? '' ),
			isset( $record['resource_type'] ) && '' !== (string) $record['resource_type'] ? (string) $record['resource_type'] : null,
			isset( $record['exact_resource_id'] ) && (int) $record['exact_resource_id'] > 0 ? (int) $record['exact_resource_id'] : null,
			isset( $record['capacity_units'] ) ? (int) $record['capacity_units'] : 1,
			isset( $record['continuity_key'] ) && '' !== (string) $record['continuity_key'] ? (string) $record['continuity_key'] : null,
			array_key_exists( 'required', $record ) ? (bool) $record['required'] : true,
			isset( $record['created_at'] ) ? self::date_time( $record['created_at'] ) : null,
			isset( $record['updated_at'] ) ? self::date_time( $record['updated_at'] ) : null
		);
	}

	public function id(): int {
		return $this->id;
	}

	public function phase_template_id(): int {
		return $this->phase_template_id;
	}

	public function key(): string {
		return $this->key;
	}

	public function kind(): string {
		return $this->kind;
	}

	public function resource_type(): ?string {
		return $this->resource_type;
	}

	public function exact_resource_id(): ?int {
		return $this->exact_resource_id;
	}

	public function capacity_units(): int {
		return $this->capacity_units;
	}

	public function continuity_key(): ?string {
		return $this->continuity_key;
	}

	public function to_array(): array {
		return array(
			'id'                => $this->id,
			'phase_template_id' => $this->phase_template_id,
			'requirement_key'   => $this->key,
			'requirement_kind'  => $this->kind,
			'resource_type'     => $this->resource_type,
			'exact_resource_id' => $this->exact_resource_id,
			'capacity_units'    => $this->capacity_units,
			'continuity_key'    => $this->continuity_key,
			'required'          => true,
			'created_at'        => $this->created_at,
			'updated_at'        => $this->updated_at,
		);
	}

	private static function date_time( $value ): DateTimeImmutable {
		if ( $value instanceof DateTimeImmutable ) {
			return $value->setTimezone( new DateTimeZone( 'UTC' ) );
		}

		return new DateTimeImmutable( (string) $value, new DateTimeZone( 'UTC' ) );
	}
}
