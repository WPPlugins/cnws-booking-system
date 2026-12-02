<?php
/** Public Calendar projection and detail API. @package CNWSBooking */

namespace CNWSBooking\PublicApi;

use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;
use CNWSBooking\Contracts\CalendarDetailProviderInterface;
use CNWSBooking\Contracts\CalendarProjectionProviderInterface;
use CNWSBooking\Contracts\CalendarReservationContextProviderInterface;
use CNWSBooking\Core\Calendar\CalendarQuery;
use CNWSBooking\Infrastructure\WordPress\NativeServiceFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Stable facade for bounded neutral Calendar data. */
final class CalendarApi {
	/** @var NativeServiceFactory */ private $factory;

	public function __construct( NativeServiceFactory $factory ) {
		$this->factory = $factory;
	}

	public function projection( array $query, string $scope_key = 'default', ?CalendarReservationContextProviderInterface $contexts = null ): Result {
		if ( ! $this->valid_scope( $scope_key ) ) {
			return Result::error( 'invalid_scope_key', __( 'The availability scope is invalid.', 'cnws-booking-system' ), array( 'scope_key' => $scope_key ) );
		}
		try {
			$calendar_query = $this->query( $query );
			$projection     = $this->projection_provider( $scope_key, $contexts )->project( $calendar_query );
			return Result::success( 'calendar_projected', $projection->to_array(), '', array( 'scope_key' => $scope_key ) );
		} catch ( InvalidArgumentException $error ) {
			return Result::error( 'invalid_calendar_query', __( 'The Calendar query is invalid.', 'cnws-booking-system' ) );
		} catch ( Throwable $error ) {
			return Result::error( 'calendar_query_failed', __( 'The Calendar projection could not be loaded.', 'cnws-booking-system' ) );
		}
	}

	public function detail( int $reservation_id, ?CalendarReservationContextProviderInterface $contexts = null ): Result {
		try {
			$detail = $this->detail_provider( $contexts )->get_reservation_detail( $reservation_id );
			return null === $detail
				? Result::error( 'reservation_not_found', __( 'The reservation could not be found.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) )
				: Result::success( 'calendar_detail_found', $detail->to_array() );
		} catch ( Throwable $error ) {
			return Result::error( 'calendar_detail_failed', __( 'The Calendar detail could not be loaded.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}
	}

	public function projection_provider( string $scope_key = 'default', ?CalendarReservationContextProviderInterface $contexts = null ): CalendarProjectionProviderInterface {
		if ( ! $this->valid_scope( $scope_key ) ) {
			throw new InvalidArgumentException( 'The availability scope is invalid.' );
		}
		return $this->factory->calendar_projection( $scope_key, $contexts );
	}

	public function detail_provider( ?CalendarReservationContextProviderInterface $contexts = null ): CalendarDetailProviderInterface {
		return $this->factory->calendar_detail( $contexts );
	}

	private function query( array $query ): CalendarQuery {
		if ( empty( $query['starts_at'] ) || empty( $query['ends_at'] ) ) {
			throw new InvalidArgumentException( 'Calendar range is required.' );
		}
		$start = new DateTimeImmutable( (string) $query['starts_at'], wp_timezone() );
		$end   = new DateTimeImmutable( (string) $query['ends_at'], wp_timezone() );
		if ( $end->getTimestamp() - $start->getTimestamp() > 366 * 86400 ) {
			throw new InvalidArgumentException( 'Calendar range exceeds the public bound.' );
		}

		return new CalendarQuery(
			$start,
			$end,
			is_array( $query['resource_types'] ?? null ) ? $query['resource_types'] : array(),
			is_array( $query['resource_ids'] ?? null ) ? $query['resource_ids'] : array(),
			is_array( $query['reservation_statuses'] ?? null ) ? $query['reservation_statuses'] : array(),
			is_array( $query['service_definition_ids'] ?? null ) ? $query['service_definition_ids'] : array(),
			! empty( $query['include_contact'] )
		);
	}

	private function valid_scope( string $scope_key ): bool {
		return strlen( $scope_key ) <= 64 && 1 === preg_match( '/^[a-z][a-z0-9_-]*$/', $scope_key );
	}
}
