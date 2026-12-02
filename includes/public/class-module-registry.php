<?php
/** Public external-module registration contract. @package CNWSBooking */

namespace CNWSBooking\PublicApi;

use InvalidArgumentException;
use CNWSBooking\Core\Reservations\ReservationContact;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Holds compatible module metadata for the current request without licensing semantics. */
final class ModuleRegistry {
	/** @var array<string,array> */ private $modules       = array();
	/** @var array<string,array> */ private $host_contexts = array();

	public function register( array $module ): Result {
		$module_id  = (string) ( $module['module_id'] ?? '' );
		$version    = trim( (string) ( $module['module_version'] ?? '' ) );
		$minimum    = (string) ( $module['requires_core_api'] ?? '1.0' );
		$maximum    = (string) ( $module['before_core_api'] ?? '2.0' );
		$scope_key  = (string) ( $module['availability_scope'] ?? $module_id );
		$capability = (string) ( $module['capability'] ?? '' );
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_-]{0,63}$/', $module_id ) ) {
			return Result::error( 'invalid_module_id', __( 'The module ID is invalid.', 'cnws-booking-system' ) );
		}
		if ( '' === $version ) {
			return Result::error( 'invalid_module_version', __( 'The module version is required.', 'cnws-booking-system' ), array( 'module_id' => $module_id ) );
		}
		if ( ! cnwsbooking_api_is_compatible( $minimum, $maximum ) ) {
			return Result::error(
				'incompatible_core_api',
				__( 'The module does not support the active Booking System API.', 'cnws-booking-system' ),
				array(
					'module_id'         => $module_id,
					'requires_core_api' => $minimum,
					'before_core_api'   => $maximum,
					'active_core_api'   => CNWSBOOKING_API_VERSION,
				)
			);
		}
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_-]{0,63}$/', $scope_key ) ) {
			return Result::error( 'invalid_scope_key', __( 'The availability scope is invalid.', 'cnws-booking-system' ), array( 'scope_key' => $scope_key ) );
		}
		if ( '' !== $capability && 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $capability ) ) {
			return Result::error( 'invalid_capability', __( 'The module capability is invalid.', 'cnws-booking-system' ), array( 'capability' => $capability ) );
		}
		$host_calendar = null;
		if ( array_key_exists( 'host_calendar', $module ) ) {
			$host_calendar = $this->host_calendar( $module['host_calendar'], $capability );
			if ( null === $host_calendar ) {
				return Result::error( 'invalid_host_calendar', __( 'The host calendar description is invalid.', 'cnws-booking-system' ), array( 'module_id' => $module_id ) );
			}
		}

		$record = array_merge(
			$module,
			array(
				'module_id'          => $module_id,
				'module_version'     => $version,
				'requires_core_api'  => $minimum,
				'before_core_api'    => $maximum,
				'availability_scope' => $scope_key,
				'capability'         => $capability,
				'host_calendar'      => $host_calendar,
			)
		);
		if ( isset( $this->modules[ $module_id ] ) && $this->metadata( $this->modules[ $module_id ] ) !== $this->metadata( $record ) ) {
			return Result::error( 'module_already_registered', __( 'The module ID is already registered with different metadata.', 'cnws-booking-system' ), array( 'module_id' => $module_id ) );
		}
		$this->modules[ $module_id ] = $record;

		return Result::success( 'module_registered', $this->metadata( $record ) );
	}

	public function get( string $module_id ): ?array {
		return $this->modules[ $module_id ] ?? null;
	}

	public function all(): array {
		return array_map( array( $this, 'metadata' ), array_values( $this->modules ) );
	}

	/**
	 * Calendars that a host product, such as Hotel, may show inside its own calendar.
	 *
	 * Each entry names the module's availability scope and the resource types it owns
	 * so the host can read the public Calendar projection. Registration order is kept.
	 */
	public function host_calendars(): array {
		$calendars = array();
		foreach ( $this->modules as $module ) {
			if ( ! is_array( $module['host_calendar'] ?? null ) ) {
				continue;
			}
			$calendar = $module['host_calendar'];
			$visible  = $calendar['visible'] ?? null;
			unset( $calendar['visible'] );
			if ( $visible instanceof \Closure && ! $visible() ) {
				continue;
			}
			if ( $calendar['resource_ids'] ?? null ) {
				$calendar['resource_ids'] = array_values( array_unique( array_map( 'intval', (array) ( $calendar['resource_ids'] )() ) ) );
			} else {
				unset( $calendar['resource_ids'] );
			}
			$label = $calendar['label'] instanceof \Closure ? ( $calendar['label'] )() : $calendar['label'];
			$label = is_string( $label ) ? trim( $label ) : '';
			if ( '' === $label || strlen( $label ) > 191 ) {
				continue;
			}
			$calendar['label'] = $label;
			$calendars[]       = array_merge(
				array(
					'module_id'          => $module['module_id'],
					'availability_scope' => $module['availability_scope'],
				),
				$calendar
			);
		}

		return $calendars;
	}

	/**
	 * Let a host product describe one kind of record that bookings may link to, such as a hotel stay.
	 *
	 * `search` is a callable ( string $term ) => list of { key, label, contact? }; `describe` is a callable
	 * ( string[] $keys ) => [ key => { label, url?, status? } ]. Modules call them through
	 * search_host_context() and describe_host_context(), which validate what the host returns.
	 * `label` may be a Closure so the host can register before translations load.
	 */
	public function register_host_context( string $type, array $args ): Result {
		$label      = $args['label'] ?? '';
		$label      = $label instanceof \Closure ? $label : trim( is_string( $label ) ? $label : '' );
		$capability = (string) ( $args['capability'] ?? '' );
		$host_id    = (string) ( $args['host_id'] ?? '' );
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_-]{0,63}$/', $type ) || '' === $label || ( is_string( $label ) && strlen( $label ) > 191 )
			|| ! is_callable( $args['search'] ?? null ) || ! is_callable( $args['describe'] ?? null )
			|| ( '' !== $capability && 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $capability ) )
			|| ( '' !== $host_id && 1 !== preg_match( '/^[a-z][a-z0-9_-]{0,63}$/', $host_id ) ) ) {
			return Result::error( 'invalid_host_context', __( 'The host context description is invalid.', 'cnws-booking-system' ), array( 'type' => $type ) );
		}
		$this->host_contexts[ $type ] = array(
			'type'       => $type,
			'host_id'    => $host_id,
			'label'      => $label,
			'capability' => $capability,
			'search'     => $args['search'],
			'describe'   => $args['describe'],
		);

		return Result::success( 'host_context_registered', array( 'type' => $type ) );
	}

	/** Host contexts with translated labels, without their callbacks. */
	public function host_contexts(): array {
		$contexts = array();
		foreach ( $this->host_contexts as $context ) {
			$label = $context['label'] instanceof \Closure ? ( $context['label'] )() : $context['label'];
			if ( is_string( $label ) && '' !== trim( $label ) ) {
				$contexts[] = array(
					'type'       => $context['type'],
					'host_id'    => $context['host_id'],
					'label'      => trim( $label ),
					'capability' => $context['capability'],
				);
			}
		}

		return $contexts;
	}

	/**
	 * Search the host's records for a booking form; returns at most 20 validated matches.
	 *
	 * The host checks its own capability; this also refuses when the current user lacks it.
	 */
	public function search_host_context( string $type, string $term ): Result {
		$context = $this->host_contexts[ $type ] ?? null;
		if ( null === $context ) {
			return Result::error( 'host_context_not_found', __( 'The host context is not available.', 'cnws-booking-system' ), array( 'type' => $type ) );
		}
		if ( '' !== $context['capability'] && ! current_user_can( $context['capability'] ) ) {
			return Result::error( 'host_context_forbidden', __( 'You are not allowed to search these records.', 'cnws-booking-system' ), array( 'type' => $type ) );
		}
		$term = trim( $term );
		if ( '' === $term || strlen( $term ) > 191 ) {
			return Result::success( 'host_context_searched', array() );
		}
		$matches = array();
		foreach ( (array) call_user_func( $context['search'], $term ) as $item ) {
			$key   = is_array( $item ) ? trim( (string) ( $item['key'] ?? '' ) ) : '';
			$label = is_array( $item ) ? trim( (string) ( $item['label'] ?? '' ) ) : '';
			if ( '' === $key || strlen( $key ) > 191 || '' === $label ) {
				continue;
			}
			$contact = null;
			if ( is_array( $item['contact'] ?? null ) ) {
				try {
					$contact = ReservationContact::from_array( $item['contact'] )->to_array();
				} catch ( InvalidArgumentException $error ) {
					$contact = null;
				}
			}
			$matches[] = array(
				'key'     => $key,
				'label'   => $label,
				'contact' => $contact,
			);
			if ( count( $matches ) >= 20 ) {
				break;
			}
		}

		return Result::success( 'host_context_searched', $matches );
	}

	/** Describe linked host records in one batch: [ key => { label, url, status } ] for keys the host knows. */
	public function describe_host_context( string $type, array $keys ): Result {
		$context = $this->host_contexts[ $type ] ?? null;
		if ( null === $context ) {
			return Result::error( 'host_context_not_found', __( 'The host context is not available.', 'cnws-booking-system' ), array( 'type' => $type ) );
		}
		if ( '' !== $context['capability'] && ! current_user_can( $context['capability'] ) ) {
			return Result::error( 'host_context_forbidden', __( 'You are not allowed to see these records.', 'cnws-booking-system' ), array( 'type' => $type ) );
		}
		$keys = array_values(
			array_unique(
				array_filter(
					array_map( 'strval', $keys ),
					static function ( string $key ): bool {
						return '' !== $key && strlen( $key ) <= 191;
					}
				)
			)
		);
		if ( empty( $keys ) ) {
			return Result::success( 'host_context_described', array() );
		}
		$described = array();
		foreach ( (array) call_user_func( $context['describe'], $keys ) as $key => $item ) {
			$key = (string) $key;
			if ( ! in_array( $key, $keys, true ) || ! is_array( $item ) || '' === trim( (string) ( $item['label'] ?? '' ) ) ) {
				continue;
			}
			$url               = (string) ( $item['url'] ?? '' );
			$described[ $key ] = array(
				'label'  => trim( (string) $item['label'] ),
				'url'    => '' !== $url && in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true ) ? $url : '',
				'status' => trim( (string) ( $item['status'] ?? '' ) ),
			);
		}

		return Result::success( 'host_context_described', $described );
	}

	private function metadata( array $module ): array {
		return array_intersect_key(
			$module,
			array_flip( array( 'module_id', 'module_version', 'requires_core_api', 'before_core_api', 'availability_scope', 'capability' ) )
		);
	}

	/** Normalize an optional host calendar description, or return null when it is invalid. */
	private function host_calendar( $description, string $module_capability ): ?array {
		if ( ! is_array( $description ) ) {
			return null;
		}
		// A callable label lets modules register before init and translate only when a host asks.
		$label      = $description['label'] ?? '';
		$label      = $label instanceof \Closure ? $label : trim( is_string( $label ) ? $label : '' );
		$types      = $description['resource_types'] ?? array();
		$url        = (string) ( $description['calendar_url'] ?? '' );
		$date_param = (string) ( $description['date_param'] ?? '' );
		$capability = (string) ( $description['capability'] ?? $module_capability );
		if ( '' === $label || ( is_string( $label ) && strlen( $label ) > 191 ) || ! is_array( $types ) || array() === $types ) {
			return null;
		}
		$resource_types = array();
		foreach ( $types as $type ) {
			if ( ! is_string( $type ) || 1 !== preg_match( '/^[a-z][a-z0-9_-]{0,63}$/', $type ) ) {
				return null;
			}
			$resource_types[ $type ] = $type;
		}
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( '' !== $url && ( false === filter_var( $url, FILTER_VALIDATE_URL ) || ! in_array( $scheme, array( 'http', 'https' ), true ) ) ) {
			return null;
		}
		if ( ( '' !== $date_param && 1 !== preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $date_param ) )
			|| ( '' !== $capability && 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $capability ) ) ) {
			return null;
		}

		$actions = $this->host_actions( $description['actions'] ?? array() );
		$visible = $description['visible'] ?? null;
		$ids     = $description['resource_ids'] ?? null;
		if ( null === $actions || ( null !== $visible && ! $visible instanceof \Closure ) || ( null !== $ids && ! $ids instanceof \Closure ) ) {
			return null;
		}

		// `visible` lets a module leave hosts' calendars while it is not in use; it is asked when a host lists them.
		return array(
			'label'          => $label,
			'resource_types' => array_values( $resource_types ),
			'calendar_url'   => $url,
			'date_param'     => $date_param,
			'capability'     => $capability,
			'actions'        => $actions,
		) + ( null === $visible ? array() : array( 'visible' => $visible ) ) + ( null === $ids ? array() : array( 'resource_ids' => $ids ) );
	}

	/**
	 * Normalize the module-owned commands a host may offer for a booking, or return null when invalid.
	 *
	 * Names are WordPress admin-post/AJAX action names and a nonce action owned by the module;
	 * the host only posts to them. `create_url` is a Closure ( Y-m-d, H:i, resource ID ) => URL.
	 */
	private function host_actions( $actions ): ?array {
		if ( ! is_array( $actions ) ) {
			return null;
		}
		$clean = array();
		foreach ( array( 'preflight_ajax', 'reschedule_post', 'cancel_post', 'nonce_action' ) as $key ) {
			$name = $actions[ $key ] ?? '';
			if ( ! is_string( $name ) || ( '' !== $name && 1 !== preg_match( '/^[a-z][a-z0-9_]{0,99}$/', $name ) ) ) {
				return null;
			}
			if ( '' !== $name ) {
				$clean[ $key ] = $name;
			}
		}
		if ( isset( $actions['create_url'] ) ) {
			if ( ! $actions['create_url'] instanceof \Closure ) {
				return null;
			}
			$clean['create_url'] = $actions['create_url'];
		}
		$commands = array_intersect_key( $clean, array_flip( array( 'preflight_ajax', 'reschedule_post', 'cancel_post' ) ) );
		if ( $commands && ! isset( $clean['nonce_action'] ) ) {
			return null;
		}

		return $clean;
	}
}
