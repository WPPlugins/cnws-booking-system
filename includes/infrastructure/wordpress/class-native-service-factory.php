<?php
/**
 * Internal native service composition root.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

use CNWSBooking\Application\Calendar\CalendarDetailService;
use CNWSBooking\Application\Calendar\CalendarProjectionService;
use CNWSBooking\Application\Reservations\CancelReservationService;
use CNWSBooking\Application\Reservations\CreateReservationService;
use CNWSBooking\Application\Reservations\RescheduleReservationService;
use CNWSBooking\Application\Services\CreateReservationFromDefinitionService;
use CNWSBooking\Application\Services\DeleteServiceDefinitionService;
use CNWSBooking\Contracts\CalendarReservationContextProviderInterface;
use CNWSBooking\Core\Availability\ResourceAvailabilityService;
use CNWSBooking\Core\Occupancy\CapacityService;
use CNWSBooking\Core\Reservations\ReservationAllocationPlanner;
use CNWSBooking\Core\Services\ReservationTemplateMaterializer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Builds intentional application services without exposing repository wiring. */
final class NativeServiceFactory {
	/** @var string */
	private $database_identity = '';

	/** @var array<string,object> */
	private $services = array();

	/** Return the canonical native resource repository. */
	public function resources(): NativeResourceRepository {
		return $this->service(
			'resources',
			function () {
				return new NativeResourceRepository( $this->database(), $this->clock() );
			}
		);
	}

	/** Return the canonical native availability repository. */
	public function availability(): NativeAvailabilityRepository {
		return $this->service(
			'availability',
			function () {
				return new NativeAvailabilityRepository( $this->database(), $this->resources(), $this->transactions(), $this->clock(), wp_timezone() );
			}
		);
	}

	/** Return reusable service-definition storage. */
	public function definitions(): NativeServiceDefinitionRepository {
		return $this->service(
			'definitions',
			function () {
				return new NativeServiceDefinitionRepository( $this->database(), $this->transactions(), $this->clock() );
			}
		);
	}

	/** Return canonical reservation storage. */
	public function reservations(): NativeReservationRepository {
		return $this->service(
			'reservations',
			function () {
				return new NativeReservationRepository( $this->database(), $this->clock() );
			}
		);
	}

	/** Return immutable phase storage. */
	public function phases(): NativePhaseRepository {
		return $this->service(
			'phases',
			function () {
				return new NativePhaseRepository( $this->database(), $this->clock() );
			}
		);
	}

	/** Return reservation contact snapshots. */
	public function contacts(): NativeReservationContactRepository {
		return $this->service(
			'contacts',
			function () {
				return new NativeReservationContactRepository( $this->database(), $this->clock() );
			}
		);
	}

	/** Return generic reservation links. */
	public function links(): NativeReservationLinkRepository {
		return $this->service(
			'links',
			function () {
				return new NativeReservationLinkRepository( $this->database(), $this->clock() );
			}
		);
	}

	/** Return per-reservation values such as booking-form answers and settlement. */
	public function meta(): NativeReservationMetaRepository {
		return $this->service(
			'meta',
			function () {
				return new NativeReservationMetaRepository( $this->database(), $this->clock() );
			}
		);
	}

	/** Return the booking mail log. */
	public function mail_log(): NativeMailLogRepository {
		return $this->service(
			'mail_log',
			function () {
				return new NativeMailLogRepository( $this->database(), $this->clock() );
			}
		);
	}

	/** Return the customer cards. */
	public function customers(): NativeCustomerRepository {
		return $this->service(
			'customers',
			function () {
				return new NativeCustomerRepository( $this->database(), $this->clock() );
			}
		);
	}

	/** Return the canonical occupancy ledger. */
	public function allocations(): NativeResourceAllocationRepository {
		return $this->service(
			'allocations',
			function () {
				return new NativeResourceAllocationRepository( $this->database(), $this->clock() );
			}
		);
	}

	/** Return the scoped soft-availability application service. */
	public function resource_availability(): ResourceAvailabilityService {
		return $this->service(
			'resource_availability',
			function () {
				return new ResourceAvailabilityService( $this->resources(), $this->availability(), wp_timezone() );
			}
		);
	}

	/** Return the atomic explicit-snapshot reservation command. */
	public function create_reservation(): CreateReservationService {
		return $this->service(
			'create_reservation',
			function () {
				return new CreateReservationService(
					$this->reservations(),
					$this->phases(),
					$this->resources(),
					$this->allocations(),
					$this->resource_availability(),
					$this->locks(),
					$this->transactions(),
					new CapacityService(),
					new ReservationAllocationPlanner(),
					$this->contacts(),
					$this->links()
				);
			}
		);
	}

	/** Return the free start time search over one preloaded day. */
	public function slot_finder(): \CNWSBooking\Application\Availability\SlotFinderService {
		return $this->service(
			'slot_finder',
			function () {
				return new \CNWSBooking\Application\Availability\SlotFinderService(
					array(
						'definitions'      => $this->definitions(),
						'resources'        => $this->resources(),
						'availability'     => $this->availability(),
						'allocations'      => $this->allocations(),
						'reservations'     => $this->reservations(),
						'phases'           => $this->phases(),
						'resource_locks'   => $this->locks(),
						'transactions'     => $this->transactions(),
						'contacts'         => $this->contacts(),
						'links'            => $this->links(),
						'definition_locks' => $this->definition_locks(),
					)
				);
			}
		);
	}

	/** Return reservation creation from reusable definitions. */
	public function create_from_definition(): CreateReservationFromDefinitionService {
		return $this->service(
			'create_from_definition',
			function () {
				return new CreateReservationFromDefinitionService(
					$this->definitions(),
					$this->resources(),
					new ReservationTemplateMaterializer(),
					$this->create_reservation(),
					$this->definition_locks()
				);
			}
		);
	}

	/** Return provenance-safe Service Definition deletion. */
	public function delete_definition(): DeleteServiceDefinitionService {
		return $this->service(
			'delete_definition',
			function () {
				return new DeleteServiceDefinitionService(
					$this->definitions(),
					$this->reservations(),
					$this->definition_locks(),
					$this->transactions()
				);
			}
		);
	}

	/** Return the atomic cancellation command. */
	public function cancel_reservation(): CancelReservationService {
		return $this->service(
			'cancel_reservation',
			function () {
				return new CancelReservationService(
					$this->reservations(),
					$this->phases(),
					$this->allocations(),
					$this->locks(),
					$this->transactions(),
					new ReservationAllocationPlanner()
				);
			}
		);
	}

	/** Return the atomic reschedule command. */
	public function reschedule_reservation(): RescheduleReservationService {
		return $this->service(
			'reschedule_reservation',
			function () {
				return new RescheduleReservationService(
					$this->reservations(),
					$this->phases(),
					$this->resources(),
					$this->allocations(),
					$this->resource_availability(),
					$this->locks(),
					$this->transactions(),
					new CapacityService(),
					new ReservationAllocationPlanner(),
					$this->definitions()
				);
			}
		);
	}

	/** Build one bounded Calendar projection provider for a scope/context pair. */
	public function calendar_projection( string $scope_key = 'default', ?CalendarReservationContextProviderInterface $contexts = null ): CalendarProjectionService {
		return new CalendarProjectionService(
			$this->resources(),
			$this->allocations(),
			$this->reservations(),
			$this->phases(),
			$this->availability(),
			wp_timezone(),
			$contexts,
			$scope_key,
			$this->contacts(),
			$this->links(),
			array( $this->customers(), 'attendee_names' )
		);
	}

	/** Build one Calendar detail provider with optional module context. */
	public function calendar_detail( ?CalendarReservationContextProviderInterface $contexts = null ): CalendarDetailService {
		return new CalendarDetailService( $this->reservations(), $this->phases(), $this->resources(), $contexts, $this->contacts(), $this->links() );
	}

	/** Return the shared transaction boundary. */
	private function transactions(): WpdbTransactionManager {
		return $this->service(
			'transactions',
			function () {
				return new WpdbTransactionManager( $this->database() );
			}
		);
	}

	/** Return the shared resource lock manager. */
	private function locks(): WpdbResourceLockManager {
		return $this->service(
			'locks',
			function () {
				return new WpdbResourceLockManager( $this->database() );
			}
		);
	}

	/** Return the shared Service Definition lock manager. */
	private function definition_locks(): WpdbServiceDefinitionLockManager {
		return $this->service(
			'definition_locks',
			function () {
				return new WpdbServiceDefinitionLockManager( $this->database() );
			}
		);
	}

	/** Return the application clock. */
	private function clock(): WordPressClock {
		return $this->service(
			'clock',
			function () {
				return new WordPressClock();
			}
		);
	}

	/** Return one cached service, resetting safely when a test swaps the WPDB object. */
	private function service( string $key, callable $factory ) {
		$this->database();
		if ( ! isset( $this->services[ $key ] ) ) {
			$this->services[ $key ] = $factory();
		}

		return $this->services[ $key ];
	}

	/** Return the active WordPress database and keep the composition cache coherent. */
	private function database() {
		global $wpdb;

		$identity = is_object( $wpdb ) ? spl_object_hash( $wpdb ) : '';
		if ( $identity !== $this->database_identity ) {
			$this->database_identity = $identity;
			$this->services          = array();
		}

		return $wpdb;
	}
}
