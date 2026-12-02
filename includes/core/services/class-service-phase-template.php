<?php
/**
 * Relative phase template for a reusable service definition.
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

/** Defines one ordered relative-duration phase before reservation materialization. */
final class ServicePhaseTemplate {
	/** @var int */
	private $id;
	/** @var int */
	private $definition_id;
	/** @var int */
	private $sequence;
	/** @var string */
	private $title;
	/** @var int */
	private $duration_minutes;
	/** @var string */
	private $kind;
	/** @var bool */
	private $customer_occupied;
	/** @var DateTimeImmutable|null */
	private $created_at;
	/** @var DateTimeImmutable|null */
	private $updated_at;

	public function __construct( int $id, int $definition_id, int $sequence, string $title, int $duration_minutes, string $kind = 'active', bool $customer_occupied = true, ?DateTimeImmutable $created_at = null, ?DateTimeImmutable $updated_at = null ) {
		$title = trim( $title );
		$kind  = trim( $kind );
		if ( $id < 0 || $definition_id < 0 || $sequence < 1 || $duration_minutes < 1 ) {
			throw new InvalidArgumentException( 'Phase template IDs, sequence, and duration are invalid.' );
		}
		if ( '' === $title || strlen( $title ) > 191 ) {
			throw new InvalidArgumentException( 'Phase template title must contain 1 to 191 characters.' );
		}
		if ( '' === $kind || strlen( $kind ) > 64 || 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $kind ) ) {
			throw new InvalidArgumentException( 'Phase template kind must be a lowercase identifier.' );
		}

		$utc                     = new DateTimeZone( 'UTC' );
		$this->id                = $id;
		$this->definition_id     = $definition_id;
		$this->sequence          = $sequence;
		$this->title             = $title;
		$this->duration_minutes  = $duration_minutes;
		$this->kind              = $kind;
		$this->customer_occupied = $customer_occupied;
		$this->created_at        = null === $created_at ? null : $created_at->setTimezone( $utc );
		$this->updated_at        = null === $updated_at ? null : $updated_at->setTimezone( $utc );
	}

	public static function from_array( array $record ): self {
		return new self(
			isset( $record['id'] ) ? (int) $record['id'] : 0,
			isset( $record['service_definition_id'] ) ? (int) $record['service_definition_id'] : 0,
			isset( $record['sequence'] ) ? (int) $record['sequence'] : 0,
			(string) ( $record['title'] ?? '' ),
			isset( $record['duration_minutes'] ) ? (int) $record['duration_minutes'] : 0,
			(string) ( $record['phase_kind'] ?? 'active' ),
			array_key_exists( 'customer_occupied', $record ) ? (bool) $record['customer_occupied'] : true,
			isset( $record['created_at'] ) ? self::date_time( $record['created_at'] ) : null,
			isset( $record['updated_at'] ) ? self::date_time( $record['updated_at'] ) : null
		);
	}

	public function id(): int {
		return $this->id;
	}

	public function definition_id(): int {
		return $this->definition_id;
	}

	public function sequence(): int {
		return $this->sequence;
	}

	public function duration_minutes(): int {
		return $this->duration_minutes;
	}

	public function to_array(): array {
		return array(
			'id'                    => $this->id,
			'service_definition_id' => $this->definition_id,
			'sequence'              => $this->sequence,
			'title'                 => $this->title,
			'duration_minutes'      => $this->duration_minutes,
			'phase_kind'            => $this->kind,
			'customer_occupied'     => $this->customer_occupied,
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
