<?php
/** The built-in simple booking module. @package CNWSBooking */

namespace CNWSBooking\Simple;

use CNWSBooking\PublicApi\PublicApi;
use CNWSBooking\PublicApi\Result;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One calendar with unlimited services, for a single practitioner or a capacity such as tables.
 *
 * It is an ordinary module: it registers at `cnwsbooking_api_ready` and uses only the Public API, the same
 * contract as the paid modules. It is the form's fallback provider, so a paid module that offers services
 * takes over the form without two competing setups of the same service.
 */
final class SimpleModule {
	public const MODULE_ID     = 'simple';
	public const SCOPE         = 'simple';
	public const RESOURCE_TYPE = 'calendar';
	public const CAPABILITY    = 'manage_options';
	public const OPTION        = 'cnwsbooking_simple';
	public const MAX_PARTY     = 999;

	/** @var PublicApi */ private $api;

	public function __construct( PublicApi $api ) {
		$this->api = $api;
	}

	/** Register the module, its form provider and admin screens; performs no database writes. */
	public function register(): Result {
		$registered = $this->api->modules()->register(
			array(
				'module_id'          => self::MODULE_ID,
				'module_version'     => CNWSBOOKING_VERSION,
				'requires_core_api'  => '1.1',
				'before_core_api'    => '2.0',
				'availability_scope' => self::SCOPE,
				'capability'         => self::CAPABILITY,
				'host_calendar'      => array(
					'label'          => static function (): string {
						return __( 'Services', 'cnws-booking-system' ); },
					'resource_types' => array( self::RESOURCE_TYPE ),
					'calendar_url'   => add_query_arg( array( 'page' => SimpleAdmin::BOOKINGS_PAGE ), admin_url( 'admin.php' ) ),
					'date_param'     => 'date',
					'capability'     => self::CAPABILITY,
					// Staff cannot create bookings here, so a host gets no create_url.
					'actions'        => array(
						'preflight_ajax'  => 'cnwsbooking_simple_preflight',
						'reschedule_post' => 'cnwsbooking_simple_reschedule',
						'cancel_post'     => 'cnwsbooking_simple_cancel',
						'nonce_action'    => 'cnwsbooking_simple_booking',
					),
					'visible'        => static function (): bool {
						return ! empty( self::state()['services'] ); },
				),
			)
		);
		if ( ! $registered->is_success() ) {
			return $registered;
		}

		return $this->api->booking_form()->register_provider(
			array(
				'provider_id'        => self::MODULE_ID,
				'label'              => static function (): string {
					return __( 'Calendar', 'cnws-booking-system' ); },
				'availability_scope' => self::SCOPE,
				'fallback'           => true,
				'services'           => array( $this, 'services' ),
				'candidates'         => array( $this, 'candidates' ),
				'party_size'         => array( $this, 'party_size' ),
			)
		);
	}

	public function api(): PublicApi {
		return $this->api;
	}

	/** Stored module state: calendar resource, own services and the largest online party. */
	public static function state(): array {
		$state = get_option( self::OPTION, array() );
		$state = is_array( $state ) ? $state : array();

		return array(
			'resource_id' => (int) ( $state['resource_id'] ?? 0 ),
			'services'    => is_array( $state['services'] ?? null ) ? $state['services'] : array(),
			'max_party'   => max( 1, min( self::MAX_PARTY, (int) ( $state['max_party'] ?? 20 ) ) ),
		);
	}

	private static function save_state( array $state ): void {
		update_option( self::OPTION, $state, true );
	}

	/** The calendar resource; created on first use from the admin, never on an ordinary request. */
	public function resource(): ?array {
		$state = self::state();
		if ( $state['resource_id'] < 1 ) {
			return null;
		}
		$found = $this->api->resources()->get( $state['resource_id'] );

		return $found->is_success() ? $found->data() : null;
	}

	public function ensure_resource(): ?array {
		$resource = $this->resource();
		if ( null !== $resource ) {
			if ( empty( $resource['active'] ) ) {
				$resource = $this->api->resources()->update( (int) $resource['id'], array( 'active' => true ) )->data();
			}
			return $resource;
		}
		$created = $this->api->resources()->create(
			array(
				'name'     => __( 'Calendar', 'cnws-booking-system' ),
				'type'     => self::RESOURCE_TYPE,
				'active'   => true,
				'capacity' => 1,
			)
		);
		if ( ! $created->is_success() ) {
			return null;
		}
		$state                = self::state();
		$state['resource_id'] = (int) $created->data()['id'];
		self::save_state( $state );

		return $created->data();
	}

	/** Change the calendar's name, capacity and the largest online party. */
	public function save_calendar( string $name, int $capacity, int $max_party ): Result {
		$resource = $this->ensure_resource();
		if ( null === $resource ) {
			return Result::error( 'resource_write_failed', __( 'The calendar could not be created.', 'cnws-booking-system' ) );
		}
		$name    = '' !== trim( $name ) ? $name : (string) $resource['name'];
		$updated = $this->api->resources()->update(
			(int) $resource['id'],
			array(
				'name'     => $name,
				'capacity' => max( 1, min( 9999, $capacity ) ),
			)
		);
		if ( ! $updated->is_success() ) {
			return $updated;
		}
		$state              = self::state();
		$state['max_party'] = max( 1, min( self::MAX_PARTY, $max_party ) );
		self::save_state( $state );

		return $updated;
	}

	/**
	 * Create or update one service with a single duration on the calendar.
	 *
	 * @param array $service id (0 to create), name, duration_minutes (5–720), description, active.
	 */
	public function save_service( array $service ): Result {
		$resource = $this->ensure_resource();
		$id       = (int) ( $service['id'] ?? 0 );
		$name     = trim( (string) ( $service['name'] ?? '' ) );
		$duration = (int) ( $service['duration_minutes'] ?? 0 );
		$state    = self::state();
		if ( null === $resource ) {
			return Result::error( 'resource_write_failed', __( 'The calendar could not be created.', 'cnws-booking-system' ) );
		}
		if ( '' === $name || strlen( $name ) > 191 || $duration < 5 || $duration > 720 ) {
			return Result::error( 'invalid_service', __( 'Enter a name and a duration between 5 and 720 minutes.', 'cnws-booking-system' ) );
		}
		if ( $id > 0 && ! isset( $state['services'][ $id ] ) ) {
			return Result::error( 'definition_not_found', __( 'The service could not be found.', 'cnws-booking-system' ) );
		}
		$aggregate = array(
			'name'         => $name,
			'service_type' => 'appointment',
			'active'       => ! isset( $service['active'] ) || (bool) $service['active'],
			'phases'       => array(
				array(
					'sequence'          => 1,
					'title'             => $name,
					'duration_minutes'  => $duration,
					'phase_kind'        => 'active',
					'customer_occupied' => true,
					'requirements'      => array(
						array(
							'requirement_key'   => 'calendar',
							'requirement_kind'  => 'exact_resource',
							'resource_type'     => self::RESOURCE_TYPE,
							'exact_resource_id' => (int) $resource['id'],
							'capacity_units'    => 1,
							'required'          => true,
						),
					),
				),
			),
		);
		if ( $id > 0 ) {
			$aggregate['id'] = $id;
		}
		$saved = $this->api->services()->save( $aggregate );
		if ( ! $saved->is_success() ) {
			return $saved;
		}
		$id                       = (int) $saved->data()['id'];
		$state['services'][ $id ] = array(
			'duration_minutes' => $duration,
			'description'      => sanitize_textarea_field( (string) ( $service['description'] ?? '' ) ),
			'category'         => substr( sanitize_text_field( (string) ( $service['category'] ?? '' ) ), 0, 100 ),
			'position'         => (int) ( $state['services'][ $id ]['position'] ?? count( $state['services'] ) ),
		);
		self::save_state( $state );

		return $saved;
	}

	/** Delete a never-booked service; a service with bookings is deactivated so history stays intact. */
	public function delete_service( int $definition_id ): Result {
		$state = self::state();
		if ( ! isset( $state['services'][ $definition_id ] ) ) {
			return Result::error( 'definition_not_found', __( 'The service could not be found.', 'cnws-booking-system' ) );
		}
		$deleted = $this->api->services()->delete( $definition_id );
		if ( $deleted->is_success() || 'service_definition_not_found' === $deleted->code() ) {
			unset( $state['services'][ $definition_id ] );
			self::save_state( $state );
			return Result::success( 'service_deleted', array( 'definition_id' => $definition_id ) );
		}

		return $this->api->services()->deactivate( $definition_id );
	}

	/**
	 * All own services with their stored settings, in the saved order.
	 *
	 * @return array<int,array{definition_id:int,name:string,duration_minutes:int,description:string,category:string,active:bool}>
	 */
	public function all_services(): array {
		$state = self::state();
		if ( empty( $state['services'] ) ) {
			return array();
		}
		$services = array();
		foreach ( $state['services'] as $id => $settings ) {
			$found = $this->api->services()->get( (int) $id );
			if ( ! $found->is_success() ) {
				continue;
			}
			$services[] = array(
				'definition_id'    => (int) $id,
				'name'             => (string) $found->data()['name'],
				'duration_minutes' => (int) $settings['duration_minutes'],
				'description'      => (string) $settings['description'],
				'category'         => (string) ( $settings['category'] ?? '' ),
				'active'           => ! empty( $found->data()['active'] ),
				'position'         => (int) ( $settings['position'] ?? 0 ),
			);
		}
		usort(
			$services,
			static function ( array $left, array $right ): int {
				return array( $left['position'], $left['name'] ) <=> array( $right['position'], $right['name'] );
			}
		);

		return $services;
	}

	/** Form provider: active own services, read with one query; a category comes in the order of its first service. */
	public function services(): array {
		$state = self::state();
		if ( empty( $state['services'] ) || $state['resource_id'] < 1 ) {
			return array();
		}
		$active = $this->api->services()->active();
		$names  = array();
		foreach ( $active->is_success() ? (array) $active->data() : array() as $definition ) {
			$names[ (int) $definition['id'] ] = (string) $definition['name'];
		}
		$services = array();
		foreach ( $state['services'] as $id => $settings ) {
			if ( isset( $names[ (int) $id ] ) ) {
				$services[] = array(
					'definition_id'    => (int) $id,
					'name'             => $names[ (int) $id ],
					'duration_minutes' => (int) $settings['duration_minutes'],
					'description'      => (string) $settings['description'],
					'category'         => (string) ( $settings['category'] ?? '' ),
					'position'         => (int) ( $settings['position'] ?? 0 ),
				);
			}
		}
		usort(
			$services,
			static function ( array $left, array $right ): int {
				return array( $left['position'], $left['name'] ) <=> array( $right['position'], $right['name'] );
			}
		);
		$order = array();
		foreach ( $services as $index => $service ) {
			$order[ $service['category'] ]        = $order[ $service['category'] ] ?? count( $order );
			$services[ $index ]['category_order'] = $order[ $service['category'] ];
		}

		return $services;
	}

	/** Form provider: every service books the one calendar. */
	public function candidates( int $definition_id, array $answers ): array {
		$state = self::state();

		return isset( $state['services'][ $definition_id ] ) && $state['resource_id'] > 0 ? array( 1 => array( 'calendar' => array( $state['resource_id'] ) ) ) : array();
	}

	/** Form provider: ask for the number of people only when the calendar takes several bookings at once. */
	public function party_size( int $definition_id ): int {
		$resource = $this->resource();

		return null !== $resource && (int) $resource['capacity'] > 1 ? self::state()['max_party'] : 0;
	}
}
