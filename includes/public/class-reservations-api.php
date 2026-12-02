<?php
/** Public reservation commands and queries. @package CNWSBooking */

namespace CNWSBooking\PublicApi;

use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;
use CNWSBooking\Core\Reservations\CreateReservationResult;
use CNWSBooking\Core\Reservations\Reservation;
use CNWSBooking\Core\Reservations\ReservationContact;
use CNWSBooking\Core\Reservations\ReservationLink;
use CNWSBooking\Core\Reservations\ReservationPreflightResult;
use CNWSBooking\Infrastructure\WordPress\NativeServiceFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Stable module-safe facade over canonical reservation application services. */
final class ReservationsApi {
	/** @var NativeServiceFactory */ private $factory;

	public function __construct( NativeServiceFactory $factory ) {
		$this->factory = $factory;
	}

	public function create( array $command ): Result {
		$scope_key = (string) ( $command['availability_scope'] ?? 'default' );
		if ( ! $this->valid_scope( $scope_key ) ) {
			return Result::error( 'invalid_scope_key', __( 'The availability scope is invalid.', 'cnws-booking-system' ), array( 'scope_key' => $scope_key ) );
		}
		$invalid = $this->invalid_contact_or_links( $command );
		if ( null !== $invalid ) {
			return $invalid;
		}
		try {
			return $this->creation_result( $this->factory->create_reservation()->create( $command ), (string) ( $command['producer'] ?? '' ) );
		} catch ( InvalidArgumentException $error ) {
			return Result::error( 'invalid_reservation', __( 'The reservation payload is invalid.', 'cnws-booking-system' ) );
		} catch ( Throwable $error ) {
			return Result::error( 'reservation_write_failed', __( 'The reservation could not be created.', 'cnws-booking-system' ) );
		}
	}

	public function create_from_definition( int $definition_id, string $starts_at, array $assignments, array $context ): Result {
		$scope_key = (string) ( $context['availability_scope'] ?? 'default' );
		if ( ! $this->valid_scope( $scope_key ) ) {
			return Result::error( 'invalid_scope_key', __( 'The availability scope is invalid.', 'cnws-booking-system' ), array( 'scope_key' => $scope_key ) );
		}
		$invalid = $this->invalid_contact_or_links( $context );
		if ( null !== $invalid ) {
			return $invalid;
		}
		try {
			$start = new DateTimeImmutable( $starts_at, wp_timezone() );
			return $this->creation_result( $this->factory->create_from_definition()->create( $definition_id, $start, $assignments, $context ), (string) ( $context['producer'] ?? '' ) );
		} catch ( InvalidArgumentException $error ) {
			return Result::error( 'invalid_definition_assignment', __( 'The definition assignment payload is invalid.', 'cnws-booking-system' ), array( 'definition_id' => $definition_id ) );
		} catch ( Throwable $error ) {
			return Result::error( 'reservation_write_failed', __( 'The reservation could not be created.', 'cnws-booking-system' ), array( 'definition_id' => $definition_id ) );
		}
	}

	/** Evaluate a definition booking without creating reservations, phases, requirements, or allocations. */
	public function preflight_from_definition( int $definition_id, string $starts_at, array $assignments, array $context = array() ): Result {
		$scope_key = (string) ( $context['availability_scope'] ?? 'default' );
		if ( ! $this->valid_scope( $scope_key ) ) {
			return Result::error( 'invalid_scope_key', __( 'The availability scope is invalid.', 'cnws-booking-system' ), array( 'scope_key' => $scope_key ) );
		}
		try {
			$start  = new DateTimeImmutable( $starts_at, wp_timezone() );
			$result = $this->factory->create_from_definition()->preflight( $definition_id, $start, $assignments, $context );
			if ( $result->is_available() ) {
				return Result::success( $result->code(), $result->data(), '', $result->context() );
			}
			return Result::error( $result->code(), $this->preflight_message( $result->code() ), $result->context() );
		} catch ( InvalidArgumentException $error ) {
			return Result::error( 'invalid_definition_assignment', __( 'The definition assignment payload is invalid.', 'cnws-booking-system' ), array( 'definition_id' => $definition_id ) );
		} catch ( Throwable $error ) {
			return Result::error( 'reservation_preflight_failed', __( 'The reservation preflight could not be completed.', 'cnws-booking-system' ), array( 'definition_id' => $definition_id ) );
		}
	}

	public function get( int $reservation_id ): Result {
		$reservation = $reservation_id > 0 ? $this->factory->reservations()->find( $reservation_id ) : null;
		return null === $reservation
			? Result::error( 'reservation_not_found', __( 'The reservation could not be found.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) )
			: Result::success( 'reservation_found', $reservation );
	}

	public function cancel( int $reservation_id ): Result {
		$before = $reservation_id > 0 ? $this->factory->reservations()->find( $reservation_id ) : null;
		if ( null === $before ) {
			return Result::error( 'reservation_not_found', __( 'The reservation could not be found.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}
		try {
			if ( ! $this->factory->cancel_reservation()->cancel( $reservation_id ) ) {
				return Result::error( 'reservation_cancel_failed', __( 'The reservation could not be cancelled.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
			}
			if ( Reservation::STATUS_CANCELLED !== (string) $before['status'] ) {
				/**
				 * Fires once after a reservation was cancelled (API 1.1).
				 *
				 * @param int $reservation_id Cancelled reservation.
				 */
				do_action( 'cnwsbooking_reservation_cancelled', $reservation_id );
			}
			return Result::success( 'reservation_cancelled', $this->factory->reservations()->find( $reservation_id ) );
		} catch ( Throwable $error ) {
			return Result::error( 'reservation_cancel_failed', __( 'The reservation could not be cancelled.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}
	}

	/** A pending reservation becomes confirmed (API 1.1). Its time was held all along, so nothing is searched again. */
	public function confirm( int $reservation_id ): Result {
		$before = $reservation_id > 0 ? $this->factory->reservations()->find( $reservation_id ) : null;
		if ( null === $before || Reservation::STATUS_PENDING !== (string) $before['status'] ) {
			return Result::error( 'reservation_not_pending', __( 'The reservation is not waiting to be confirmed.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}
		$this->factory->reservations()->update( $reservation_id, array( 'status' => Reservation::STATUS_CONFIRMED ) );

		return Result::success( 'reservation_confirmed', $this->factory->reservations()->find( $reservation_id ) );
	}

	/**
	 * Evaluate moving a whole reservation without writing.
	 *
	 * Context: `availability_scope` and `resource_moves` (API 1.1, current resource ID => new resource of the same type).
	 */
	public function preflight_reschedule( int $reservation_id, string $starts_at, array $context = array() ): Result {
		$scope_key = (string) ( $context['availability_scope'] ?? 'default' );
		if ( ! $this->valid_scope( $scope_key ) ) {
			return Result::error( 'invalid_scope_key', __( 'The availability scope is invalid.', 'cnws-booking-system' ), array( 'scope_key' => $scope_key ) );
		}
		try {
			$result = $this->factory->reschedule_reservation()->preflight( $reservation_id, new DateTimeImmutable( $starts_at, wp_timezone() ), $scope_key, $this->resource_moves( $context ) );
			if ( $result->is_available() ) {
				return Result::success( $result->code(), $result->data(), '', array( 'reservation_id' => $reservation_id ) );
			}
			return Result::error( $result->code(), $this->reschedule_message( $result->code() ), array_merge( $result->context(), array( 'reservation_id' => $reservation_id ) ) );
		} catch ( Throwable $error ) {
			return Result::error( 'reservation_preflight_failed', __( 'The reservation preflight could not be completed.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}
	}

	/**
	 * Move a whole reservation to a new start with the same phases, and with the same resources unless the context
	 * has `resource_moves` (API 1.1, current resource ID => new resource of the same type).
	 */
	public function reschedule( int $reservation_id, string $starts_at, array $context = array() ): Result {
		$scope_key = (string) ( $context['availability_scope'] ?? 'default' );
		if ( ! $this->valid_scope( $scope_key ) ) {
			return Result::error( 'invalid_scope_key', __( 'The availability scope is invalid.', 'cnws-booking-system' ), array( 'scope_key' => $scope_key ) );
		}
		try {
			$before  = $this->factory->reservations()->find( $reservation_id );
			$outcome = $this->factory->reschedule_reservation()->reschedule( $reservation_id, new DateTimeImmutable( $starts_at, wp_timezone() ), $scope_key, 5, $this->resource_moves( $context ) );
			if ( 'reservation_rescheduled' === $outcome['code'] && null !== $before ) {
				/**
				 * Fires after a reservation moved to a new start (API 1.1).
				 *
				 * @param int                $reservation_id Moved reservation.
				 * @param \DateTimeInterface $previous_start Start before the move.
				 */
				do_action( 'cnwsbooking_reservation_rescheduled', $reservation_id, $before['starts_at'] );
			}
			if ( in_array( $outcome['code'], array( 'reservation_rescheduled', 'reservation_unchanged' ), true ) ) {
				return Result::success( $outcome['code'], $this->factory->reservations()->find( $reservation_id ), '', array( 'reservation_id' => $reservation_id ) );
			}
			return Result::error( $outcome['code'], $this->reschedule_message( $outcome['code'] ), array_merge( $outcome['context'], array( 'reservation_id' => $reservation_id ) ) );
		} catch ( Throwable $error ) {
			return Result::error( 'reservation_reschedule_failed', __( 'The reservation could not be moved.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}
	}

	public function detail( int $reservation_id ): Result {
		try {
			$detail = $this->factory->calendar_detail()->get_reservation_detail( $reservation_id );
			return null === $detail
				? Result::error( 'reservation_not_found', __( 'The reservation could not be found.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) )
				: Result::success( 'reservation_detail_found', $detail->to_array() );
		} catch ( Throwable $error ) {
			return Result::error( 'reservation_query_failed', __( 'The reservation detail could not be loaded.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}
	}

	public function query( string $starts_at, string $ends_at, array $statuses = array() ): Result {
		try {
			foreach ( $statuses as $status ) {
				if ( ! in_array( $status, Reservation::statuses(), true ) ) {
					throw new InvalidArgumentException( 'Reservation status is invalid.' );
				}
			}
			$start = new DateTimeImmutable( $starts_at, wp_timezone() );
			$end   = new DateTimeImmutable( $ends_at, wp_timezone() );
			if ( $end <= $start ) {
				throw new InvalidArgumentException( 'Reservation query range is invalid.' );
			}
			return Result::success( 'reservations_listed', $this->factory->reservations()->find_in_range( $start, $end, $statuses ) );
		} catch ( Throwable $error ) {
			return Result::error( 'invalid_range', __( 'The reservation query range is invalid.', 'cnws-booking-system' ) );
		}
	}

	/** Return the reservation's contact snapshot; data is null when it has none. */
	public function contact( int $reservation_id ): Result {
		if ( ! $this->exists( $reservation_id ) ) {
			return $this->not_found( $reservation_id );
		}

		return Result::success( 'reservation_contact_found', $this->factory->contacts()->find( $reservation_id ), '', array( 'reservation_id' => $reservation_id ) );
	}

	/**
	 * Find earlier customers for the booking form.
	 *
	 * Searches phone digits, then email (a term with @), then name. Customers are grouped by phone digits,
	 * otherwise email, otherwise name. Each carries visits, the last visit and the resources used most often,
	 * so a module can suggest the practitioner the customer usually has. Cancelled bookings are not counted.
	 * Only for staff screens: the result contains personal data.
	 */
	public function search_contacts( string $term, int $limit = 10 ): Result {
		$contacts = $this->factory->contacts()->search( $term, 200 );
		$groups   = array();
		foreach ( $contacts as $contact ) {
			$digits = \CNWSBooking\Infrastructure\WordPress\NativeReservationContactRepository::digits( $contact['phone'] );
			$key    = '' !== $digits ? 'phone:' . $digits : ( '' !== $contact['email'] ? 'email:' . strtolower( $contact['email'] ) : 'name:' . strtolower( $contact['name'] ) );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'name'            => $contact['name'],
					'email'           => $contact['email'],
					'phone'           => $contact['phone'],
					'reservation_ids' => array(),
				);
			}
			$groups[ $key ]['reservation_ids'][] = (int) $contact['reservation_id'];
		}
		$groups = array_slice( array_values( $groups ), 0, max( 1, min( 25, $limit ) ) );
		$ids    = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group['reservation_ids'] );
		}
		$reservations = $this->factory->reservations()->find_many( $ids );
		$phases       = $this->factory->phases()->get_reservation_phases_batch( array_keys( $reservations ) );
		$phase_ids    = array();
		foreach ( $phases as $list ) {
			foreach ( $list as $phase ) {
				$phase_ids[] = (int) $phase['id'];
			}
		}
		$requirements = $this->factory->phases()->get_phase_requirements_batch( $phase_ids );
		$result       = array();
		foreach ( $groups as $group ) {
			$visits = 0;
			$last   = null;
			$used   = array();
			foreach ( $group['reservation_ids'] as $reservation_id ) {
				$reservation = $reservations[ $reservation_id ] ?? null;
				if ( null === $reservation || 'cancelled' === (string) ( $reservation['status'] ?? '' ) ) {
					continue;
				}
				++$visits;
				$starts = $reservation['starts_at'] instanceof \DateTimeInterface ? $reservation['starts_at'] : new DateTimeImmutable( (string) $reservation['starts_at'], new \DateTimeZone( 'UTC' ) );
				$last   = null === $last || $starts > $last ? $starts : $last;
				$seen   = array();
				foreach ( $phases[ $reservation_id ] ?? array() as $phase ) {
					foreach ( $requirements[ (int) $phase['id'] ] ?? array() as $requirement ) {
						$seen[ (int) $requirement['resource_id'] ] = true;
					}
				}
				foreach ( array_keys( $seen ) as $resource_id ) {
					$used[ $resource_id ] = ( $used[ $resource_id ] ?? 0 ) + 1;
				}
			}
			arsort( $used );
			$usual = array();
			foreach ( $used as $resource_id => $count ) {
				$usual[] = array(
					'resource_id' => $resource_id,
					'visits'      => $count,
				);
			}
			$result[] = array(
				'name'       => $group['name'],
				'email'      => $group['email'],
				'phone'      => $group['phone'],
				'visits'     => $visits,
				'last_visit' => null === $last ? null : $last,
				'usual'      => $usual,
			);
		}

		return Result::success( 'contacts_found', $result );
	}

	/** Replace the reservation's contact snapshot; a contact without name, email and phone removes it. */
	public function update_contact( int $reservation_id, array $contact ): Result {
		if ( ! $this->exists( $reservation_id ) ) {
			return $this->not_found( $reservation_id );
		}
		try {
			$blank = '' === trim( (string) ( $contact['name'] ?? '' ) . (string) ( $contact['email'] ?? '' ) . (string) ( $contact['phone'] ?? '' ) );
			if ( $blank ) {
				$this->factory->contacts()->delete( $reservation_id );
			} else {
				$this->factory->contacts()->save( $reservation_id, ReservationContact::from_array( $contact ) );
			}
			return Result::success( 'reservation_contact_updated', $this->factory->contacts()->find( $reservation_id ), '', array( 'reservation_id' => $reservation_id ) );
		} catch ( InvalidArgumentException $error ) {
			return Result::error( 'invalid_contact', __( 'The contact details are invalid.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		} catch ( Throwable $error ) {
			return Result::error( 'reservation_write_failed', __( 'The contact could not be saved.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}
	}

	/** Return the reservation's links. */
	public function links( int $reservation_id ): Result {
		if ( ! $this->exists( $reservation_id ) ) {
			return $this->not_found( $reservation_id );
		}

		return Result::success( 'reservation_links_listed', $this->factory->links()->for_reservation( $reservation_id ), '', array( 'reservation_id' => $reservation_id ) );
	}

	/** Set the reservation's link of one type, such as `hotel_booking`, replacing an earlier one. */
	public function link( int $reservation_id, string $type, string $key, string $owner = '' ): Result {
		if ( ! $this->exists( $reservation_id ) ) {
			return $this->not_found( $reservation_id );
		}
		try {
			$this->factory->links()->save( $reservation_id, new ReservationLink( $type, $key, $owner ) );
			return Result::success( 'reservation_linked', $this->factory->links()->for_reservation( $reservation_id ), '', array( 'reservation_id' => $reservation_id ) );
		} catch ( InvalidArgumentException $error ) {
			return Result::error( 'invalid_link', __( 'The link is invalid.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		} catch ( Throwable $error ) {
			return Result::error( 'reservation_write_failed', __( 'The link could not be saved.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}
	}

	/** Remove the reservation's link of one type. */
	public function unlink( int $reservation_id, string $type ): Result {
		if ( ! $this->exists( $reservation_id ) ) {
			return $this->not_found( $reservation_id );
		}
		try {
			$this->factory->links()->delete( $reservation_id, $type );
			return Result::success( 'reservation_unlinked', $this->factory->links()->for_reservation( $reservation_id ), '', array( 'reservation_id' => $reservation_id ) );
		} catch ( Throwable $error ) {
			return Result::error( 'reservation_write_failed', __( 'The link could not be removed.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}
	}

	/**
	 * Return the reservations linked to any of the keys, in start order, with one bounded set of queries.
	 *
	 * Hosts use it to list, for example, every module booking on the hotel stays shown in a calendar.
	 * Each item carries no contact data: reservation ID, link key and owner, status, times, party size and title.
	 */
	public function find_by_link( string $type, array $keys, array $statuses = array() ): Result {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_-]{0,63}$/', $type ) || count( $keys ) > 500 ) {
			return Result::error( 'invalid_link_query', __( 'The link query is invalid.', 'cnws-booking-system' ) );
		}
		foreach ( $statuses as $status ) {
			if ( ! in_array( $status, Reservation::statuses(), true ) ) {
				return Result::error( 'invalid_link_query', __( 'The link query is invalid.', 'cnws-booking-system' ) );
			}
		}
		try {
			$links        = $this->factory->links()->find_by_keys( $type, $keys );
			$reservations = $this->factory->reservations()->find_many( array_column( $links, 'reservation_id' ) );
			$names        = array();
			$items        = array();
			foreach ( $links as $link ) {
				$reservation = $reservations[ $link['reservation_id'] ] ?? null;
				if ( null === $reservation || ( $statuses && ! in_array( $reservation['status'], $statuses, true ) ) ) {
					continue;
				}
				$definition_id = $reservation['source_service_definition_id'] ?? null;
				if ( null !== $definition_id && ! array_key_exists( $definition_id, $names ) ) {
					$definition              = $this->factory->definitions()->find( (int) $definition_id );
					$names[ $definition_id ] = null === $definition ? '' : (string) $definition['name'];
				}
				$items[] = array(
					'reservation_id'               => $link['reservation_id'],
					'link_key'                     => $link['key'],
					'owner'                        => $link['owner'],
					'status'                       => $reservation['status'],
					'starts_at'                    => $reservation['starts_at'],
					'ends_at'                      => $reservation['ends_at'],
					'party_size'                   => $reservation['party_size'],
					'source_service_definition_id' => $definition_id,
					'title'                        => null === $definition_id ? '' : $names[ $definition_id ],
				);
			}
			usort(
				$items,
				static function ( array $left, array $right ): int {
					return array( $left['starts_at'], $left['reservation_id'] ) <=> array( $right['starts_at'], $right['reservation_id'] );
				}
			);

			return Result::success( 'reservations_listed', $items );
		} catch ( Throwable $error ) {
			return Result::error( 'reservation_query_failed', __( 'The linked reservations could not be loaded.', 'cnws-booking-system' ) );
		}
	}

	/** Return a precise error for an invalid optional contact or link, before anything is locked or written. */
	private function invalid_contact_or_links( array $command ): ?Result {
		$contact = $command['contact'] ?? null;
		try {
			if ( null !== $contact && array() !== $contact ) {
				ReservationContact::from_array( is_array( $contact ) ? $contact : array() );
			}
		} catch ( InvalidArgumentException $error ) {
			return Result::error( 'invalid_contact', __( 'The contact details are invalid.', 'cnws-booking-system' ) );
		}
		try {
			$types = array();
			foreach ( is_array( $command['links'] ?? array() ) ? ( $command['links'] ?? array() ) : array( null ) as $link ) {
				$type = ReservationLink::from_array( is_array( $link ) ? $link : array() )->type();
				if ( isset( $types[ $type ] ) ) {
					throw new InvalidArgumentException( 'Duplicate link type.' );
				}
				$types[ $type ] = true;
			}
		} catch ( InvalidArgumentException $error ) {
			return Result::error( 'invalid_link', __( 'The link is invalid.', 'cnws-booking-system' ) );
		}

		return null;
	}

	private function exists( int $reservation_id ): bool {
		return $reservation_id > 0 && null !== $this->factory->reservations()->find( $reservation_id );
	}

	private function not_found( int $reservation_id ): Result {
		return Result::error( 'reservation_not_found', __( 'The reservation could not be found.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
	}

	/** Return the reservation's stored values keyed by meta key (API 1.1). */
	public function meta( int $reservation_id ): Result {
		if ( ! $this->exists( $reservation_id ) ) {
			return $this->not_found( $reservation_id );
		}

		return Result::success( 'reservation_meta_found', $this->public_meta( $this->factory->meta()->for_reservation( $reservation_id ) ), '', array( 'reservation_id' => $reservation_id ) );
	}

	/**
	 * Store one module value on a reservation (API 1.1); null removes it.
	 *
	 * Keys match `^[a-z][a-z0-9_]{0,63}$` and should start with the module's prefix. Keys starting with `core_`
	 * are reserved. Values are scalars or arrays of scalars, at most 64 KB as JSON.
	 */
	public function set_meta( int $reservation_id, string $key, $value ): Result {
		if ( ! $this->exists( $reservation_id ) ) {
			return $this->not_found( $reservation_id );
		}
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $key ) || 0 === strpos( $key, 'core_' ) || ! $this->storable( $value ) ) {
			return Result::error( 'invalid_reservation_meta', __( 'The reservation value is invalid.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}
		try {
			$this->write_meta( $reservation_id, $key, $value );
			return Result::success( 'reservation_meta_saved', $this->public_meta( $this->factory->meta()->for_reservation( $reservation_id ) ), '', array( 'reservation_id' => $reservation_id ) );
		} catch ( Throwable $error ) {
			return Result::error( 'reservation_write_failed', __( 'The reservation value could not be saved.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}
	}

	/** Payment methods a settlement may name; filterable labels keyed by stable method codes. */
	public static function settlement_methods(): array {
		$methods  = array(
			'cash'      => __( 'Cash', 'cnws-booking-system' ),
			'card'      => __( 'Card', 'cnws-booking-system' ),
			'mobilepay' => __( 'MobilePay', 'cnws-booking-system' ),
			'invoice'   => __( 'Invoice', 'cnws-booking-system' ),
			'other'     => __( 'Other', 'cnws-booking-system' ),
		);
		$filtered = apply_filters( 'cnwsbooking_settlement_methods', $methods );
		$clean    = array();
		foreach ( is_array( $filtered ) ? $filtered : $methods as $code => $label ) {
			if ( is_string( $code ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,31}$/', $code ) && is_string( $label ) && '' !== trim( $label ) ) {
				$clean[ $code ] = trim( $label );
			}
		}

		return ! empty( $clean ) ? $clean : $methods;
	}

	/** Return the settlement (`amount`, `products`, `method`, `note`, `settled_at`, `settled_by`) or null (API 1.1). */
	public function settlement( int $reservation_id ): Result {
		if ( ! $this->exists( $reservation_id ) ) {
			return $this->not_found( $reservation_id );
		}

		return Result::success( 'reservation_settlement_found', $this->factory->meta()->for_reservation( $reservation_id )['core_settlement'] ?? null, '', array( 'reservation_id' => $reservation_id ) );
	}

	/**
	 * Mark a reservation as settled with an amount and payment method (API 1.1).
	 *
	 * This records that the customer has paid; it is not a receipt or a till entry. Marking again replaces it.
	 * `amount` is what was paid for the treatment or service; the optional `products` (0.6.0) is what was paid for
	 * products sold with it. Sales and staff commission keep the two apart.
	 */
	public function settle( int $reservation_id, array $settlement ): Result {
		$reservation = $reservation_id > 0 ? $this->factory->reservations()->find( $reservation_id ) : null;
		if ( null === $reservation ) {
			return $this->not_found( $reservation_id );
		}
		if ( Reservation::STATUS_CANCELLED === (string) $reservation['status'] ) {
			return Result::error( 'reservation_not_settleable', __( 'A cancelled reservation cannot be marked as settled.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}
		$amount   = str_replace( array( ' ', ',' ), array( '', '.' ), trim( (string) ( $settlement['amount'] ?? '' ) ) );
		$products = str_replace( array( ' ', ',' ), array( '', '.' ), trim( (string) ( $settlement['products'] ?? '' ) ) );
		$products = '' === $products ? '0' : $products;
		$method   = (string) ( $settlement['method'] ?? '' );
		$note     = trim( (string) ( $settlement['note'] ?? '' ) );
		if ( 1 !== preg_match( '/^\d{1,9}(\.\d{1,2})?$/D', $amount ) || 1 !== preg_match( '/^\d{1,9}(\.\d{1,2})?$/D', $products ) || ! isset( self::settlement_methods()[ $method ] ) || strlen( $note ) > 191 ) {
			return Result::error( 'invalid_settlement', __( 'Enter an amount of zero or more and choose a payment method.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}
		$value = array(
			'amount'     => number_format( (float) $amount, 2, '.', '' ),
			'products'   => number_format( (float) $products, 2, '.', '' ),
			'method'     => $method,
			'note'       => $note,
			'settled_at' => gmdate( 'c' ),
			'settled_by' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
		);
		try {
			$this->write_meta( $reservation_id, 'core_settlement', $value );
		} catch ( Throwable $error ) {
			return Result::error( 'reservation_write_failed', __( 'The settlement could not be saved.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}
		/**
		 * Fires after a reservation was marked as settled (API 1.1).
		 *
		 * @param int   $reservation_id Settled reservation.
		 * @param array $settlement     amount, products, method, note, settled_at, settled_by.
		 */
		do_action( 'cnwsbooking_reservation_settled', $reservation_id, $value );

		return Result::success( 'reservation_settled', $value, '', array( 'reservation_id' => $reservation_id ) );
	}

	/**
	 * The settled bookings that start from $from to $to (local dates `Y-m-d`, both included, a year at most), for
	 * sales reports (API 1.1, 0.6.0). Each row: `reservation_id`, `starts_at` (ATOM, local time), `status`, `amount`,
	 * `products`, `method`, `resource_ids` (the resources of its phases) and `service_definition_id` (null when the booking
	 * came from no service; missing on older Cores). Cancelled bookings are left out.
	 */
	public function settlements( string $from, string $to ): Result {
		try {
			if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $from ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $to ) ) {
				throw new InvalidArgumentException( 'The settlement dates are invalid.' );
			}
			$zone  = wp_timezone();
			$start = new DateTimeImmutable( $from, $zone );
			$end   = ( new DateTimeImmutable( $to, $zone ) )->modify( '+1 day' );
			if ( $end <= $start || $start < $end->modify( '-367 days' ) ) {
				throw new InvalidArgumentException( 'The settlement range is invalid.' );
			}
		} catch ( Throwable $error ) {
			return Result::error( 'invalid_range', __( 'The reservation query range is invalid.', 'cnws-booking-system' ) );
		}
		$utc   = new \DateTimeZone( 'UTC' );
		$found = $this->factory->reservations()->find_in_range( $start->setTimezone( $utc ), $end->setTimezone( $utc ) );
		$meta  = $this->factory->meta()->for_reservations( array_column( $found, 'id' ) );
		$rows  = array();
		$keys  = array();
		foreach ( $found as $reservation ) {
			$settlement = $meta[ $reservation['id'] ]['core_settlement'] ?? null;
			$starts_at  = $reservation['starts_at']->setTimezone( $zone );
			if ( Reservation::STATUS_CANCELLED === $reservation['status'] || ! is_array( $settlement ) || $starts_at < $start || $starts_at >= $end ) {
				continue;
			}
			$keys[ (string) $reservation['idempotency_key'] ] = (int) $reservation['id'];
			$rows[ (int) $reservation['id'] ]                 = array(
				'reservation_id'        => (int) $reservation['id'],
				'starts_at'             => $starts_at->format( DATE_ATOM ),
				'status'                => (string) $reservation['status'],
				'amount'                => (string) ( $settlement['amount'] ?? '0.00' ),
				'products'              => (string) ( $settlement['products'] ?? '0.00' ),
				'method'                => (string) ( $settlement['method'] ?? '' ),
				'resource_ids'          => array(),
				'service_definition_id' => isset( $reservation['source_service_definition_id'] ) ? (int) $reservation['source_service_definition_id'] : null,
			);
		}
		// Allocations name their reservation by its idempotency key: "<key>:<phase>:<resource>".
		foreach ( empty( $rows ) ? array() : $this->factory->allocations()->find_active_in_range( $start->setTimezone( $utc ), $end->setTimezone( $utc ) ) as $allocation ) {
			$key = substr( (string) $allocation['source_key'], 0, (int) strpos( (string) $allocation['source_key'] . ':', ':' ) );
			if ( 'reservation_phase' === $allocation['source_type'] && isset( $keys[ $key ] ) && ! in_array( (int) $allocation['resource_id'], $rows[ $keys[ $key ] ]['resource_ids'], true ) ) {
				$rows[ $keys[ $key ] ]['resource_ids'][] = (int) $allocation['resource_id'];
			}
		}

		return Result::success( 'settlements_listed', array_values( $rows ) );
	}

	/** Remove the settlement mark (API 1.1). */
	public function unsettle( int $reservation_id ): Result {
		if ( ! $this->exists( $reservation_id ) ) {
			return $this->not_found( $reservation_id );
		}
		try {
			$this->factory->meta()->delete( $reservation_id, 'core_settlement' );
		} catch ( Throwable $error ) {
			return Result::error( 'reservation_write_failed', __( 'The settlement could not be removed.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}

		return Result::success( 'reservation_unsettled', null, '', array( 'reservation_id' => $reservation_id ) );
	}

	/**
	 * Ask Core to send customer mails for this reservation when it is cancelled or moved (API 1.1).
	 *
	 * The booking form sets this for its own bookings. Modules opt in for theirs; nothing is mailed without it.
	 */
	public function enable_notifications( int $reservation_id, bool $enabled = true ): Result {
		if ( ! $this->exists( $reservation_id ) ) {
			return $this->not_found( $reservation_id );
		}
		try {
			$enabled ? $this->write_meta( $reservation_id, 'core_notify', true ) : $this->factory->meta()->delete( $reservation_id, 'core_notify' );
		} catch ( Throwable $error ) {
			return Result::error( 'reservation_write_failed', __( 'The reservation value could not be saved.', 'cnws-booking-system' ), array( 'reservation_id' => $reservation_id ) );
		}

		return Result::success( 'reservation_notifications_updated', $enabled, '', array( 'reservation_id' => $reservation_id ) );
	}

	/** Whether Core sends customer mails for this reservation. */
	public function notifications_enabled( int $reservation_id ): bool {
		return $reservation_id > 0 && ! empty( $this->factory->meta()->for_reservation( $reservation_id )['core_notify'] );
	}

	/** Internal write used by Core features for reserved `core_` keys. */
	private function write_meta( int $reservation_id, string $key, $value ): void {
		if ( null === $value ) {
			$this->factory->meta()->delete( $reservation_id, $key );
			return;
		}
		$this->factory->meta()->set( $reservation_id, $key, $value );
	}

	/** Module values plus Core's booking-form answers, without Core's private flags. */
	private function public_meta( array $meta ): array {
		unset( $meta['core_notify'] );
		return $meta;
	}

	private function storable( $value ): bool {
		if ( null === $value || is_scalar( $value ) ) {
			return true;
		}
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $key => $item ) {
			if ( ! is_scalar( $key ) || ( ! is_scalar( $item ) && null !== $item ) ) {
				return false;
			}
		}

		return true;
	}

	private function creation_result( CreateReservationResult $result, string $producer = '' ): Result {
		if ( CreateReservationResult::CREATED === $result->status() ) {
			/**
			 * Fires once after a new reservation was stored (API 1.1); idempotent replays do not fire it.
			 *
			 * @param int    $reservation_id New reservation.
			 * @param string $producer       Producer that issued the command.
			 */
			do_action( 'cnwsbooking_reservation_created', $result->reservation_id(), $producer );
		}
		$context = array(
			'reservation_id'        => $result->reservation_id(),
			'reason'                => $result->reason(),
			'soft_override_used'    => $result->soft_override_used(),
			'soft_override_reasons' => $result->soft_override_reasons(),
		);
		if ( ! $result->succeeded() ) {
			return Result::error( $result->status(), __( 'The reservation command was rejected.', 'cnws-booking-system' ), $context );
		}

		return Result::success(
			$result->status(),
			array(
				'reservation'           => $this->factory->reservations()->find( $result->reservation_id() ),
				'soft_override_used'    => $result->soft_override_used(),
				'soft_override_reasons' => $result->soft_override_reasons(),
			),
			'',
			array( 'reservation_id' => $result->reservation_id() )
		);
	}

	private function valid_scope( string $scope_key ): bool {
		return strlen( $scope_key ) <= 64 && 1 === preg_match( '/^[a-z][a-z0-9_-]*$/', $scope_key );
	}

	/** @return array<int,int> */
	private function resource_moves( array $context ): array {
		$moves = array();
		foreach ( is_array( $context['resource_moves'] ?? null ) ? $context['resource_moves'] : array() as $from => $to ) {
			$moves[ (int) $from ] = (int) $to;
		}

		return $moves;
	}

	private function reschedule_message( string $code ): string {
		switch ( $code ) {
			case 'reservation_not_found':
				return __( 'The reservation could not be found.', 'cnws-booking-system' );
			case 'reservation_not_movable':
				return __( 'Only pending or confirmed reservations can be moved, to a whole minute.', 'cnws-booking-system' );
			case 'reservation_lock_unavailable':
				return __( 'The reservation is being changed by someone else. Try again.', 'cnws-booking-system' );
			default:
				return $this->preflight_message( $code );
		}
	}

	private function preflight_message( string $code ): string {
		switch ( $code ) {
			case ReservationPreflightResult::DEFINITION_NOT_FOUND:
				return __( 'The service definition could not be found.', 'cnws-booking-system' );
			case ReservationPreflightResult::DEFINITION_INACTIVE:
				return __( 'The service definition is inactive.', 'cnws-booking-system' );
			case ReservationPreflightResult::ASSIGNMENT_MISSING:
				return __( 'A required resource assignment is missing.', 'cnws-booking-system' );
			case ReservationPreflightResult::CONTINUITY_MISMATCH:
				return __( 'A continuity requirement does not use the same resource across phases.', 'cnws-booking-system' );
			case ReservationPreflightResult::RESOURCE_NOT_FOUND:
				return __( 'An assigned resource could not be found.', 'cnws-booking-system' );
			case ReservationPreflightResult::RESOURCE_INACTIVE:
				return __( 'An assigned resource is inactive.', 'cnws-booking-system' );
			case ReservationPreflightResult::START_NOT_ON_INTERVAL:
				return __( 'The start time is not one of the service\'s allowed start times.', 'cnws-booking-system' );
			case ReservationPreflightResult::CAPACITY_CONFLICT:
				return __( 'An assigned resource does not have enough capacity for the requested interval.', 'cnws-booking-system' );
			case 'outside_opening_hours':
				return __( 'The requested interval is outside the configured opening hours.', 'cnws-booking-system' );
			case 'outside_resource_schedule':
				return __( 'The requested interval is outside the resource schedule.', 'cnws-booking-system' );
			case 'blocked_by_exception':
				return __( 'The requested interval is blocked by an availability exception.', 'cnws-booking-system' );
			default:
				return __( 'The reservation preflight was rejected.', 'cnws-booking-system' );
		}
	}
}
