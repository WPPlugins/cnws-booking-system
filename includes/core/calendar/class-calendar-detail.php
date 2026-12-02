<?php
/** Read-only Calendar entity detail. @package CNWSBooking */

namespace CNWSBooking\Core\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Neutral drawer/detail data assembled from canonical reservation snapshots. */
final class CalendarDetail {
	/** @var array */ private $fields;

	public function __construct( int $reservation_id, string $title, string $status, DateTimeImmutable $starts_at, DateTimeImmutable $ends_at, int $party_size, ?string $customer_type, ?string $customer_key, ?array $service, array $phases, array $resources, ?int $source_service_definition_id = null, ?array $contact = null, array $links = array() ) {
		$utc       = new DateTimeZone( 'UTC' );
		$starts_at = $starts_at->setTimezone( $utc );
		$ends_at   = $ends_at->setTimezone( $utc );
		if ( $reservation_id < 1 || '' === trim( $title ) || '' === trim( $status ) || $ends_at <= $starts_at || $party_size < 1 ) {
			throw new InvalidArgumentException( 'Calendar detail identity, timing, or status is invalid.' );
		}
		$this->fields = array(
			'entity_type'                  => 'reservation',
			'entity_id'                    => $reservation_id,
			'reservation_id'               => $reservation_id,
			'title'                        => $title,
			'status'                       => $status,
			'starts_at'                    => $starts_at,
			'ends_at'                      => $ends_at,
			'party_size'                   => $party_size,
			'customer'                     => array(
				'type' => $customer_type,
				'key'  => $customer_key,
			),
			'contact'                      => null === $contact ? null : array_intersect_key( $contact, array_flip( array( 'name', 'email', 'phone', 'locale', 'anonymized' ) ) ),
			'links'                        => array_values(
				array_map(
					static function ( array $link ): array {
						return array_intersect_key( $link, array_flip( array( 'type', 'key', 'owner' ) ) ); },
					$links
				)
			),
			'source_service_definition_id' => $source_service_definition_id,
			'service'                      => $service,
			'phases'                       => array_values( $phases ),
			'resources'                    => array_values( $resources ),
			'actions'                      => array(),
			'read_only'                    => true,
		);
	}

	public function to_array(): array {
		return $this->fields;
	}
}
