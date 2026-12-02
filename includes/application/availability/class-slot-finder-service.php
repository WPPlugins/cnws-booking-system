<?php
/**
 * Free start times for a service definition on one day.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Application\Availability;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use CNWSBooking\Application\Reservations\CreateReservationService;
use CNWSBooking\Application\Services\CreateReservationFromDefinitionService;
use CNWSBooking\Contracts\AvailabilityRepositoryInterface;
use CNWSBooking\Contracts\PhaseRepositoryInterface;
use CNWSBooking\Contracts\ReservationContactRepositoryInterface;
use CNWSBooking\Contracts\ReservationLinkRepositoryInterface;
use CNWSBooking\Contracts\ReservationRepositoryInterface;
use CNWSBooking\Contracts\ResourceAllocationRepositoryInterface;
use CNWSBooking\Contracts\ResourceLockManagerInterface;
use CNWSBooking\Contracts\ResourceRepositoryInterface;
use CNWSBooking\Contracts\ServiceDefinitionLockManagerInterface;
use CNWSBooking\Contracts\ServiceDefinitionRepositoryInterface;
use CNWSBooking\Contracts\TransactionManagerInterface;
use CNWSBooking\Core\Availability\GeneralOpeningHours;
use CNWSBooking\Core\Availability\ResourceAvailabilityService;
use CNWSBooking\Core\Occupancy\CapacityService;
use CNWSBooking\Core\Reservations\ReservationAllocationPlanner;
use CNWSBooking\Core\Services\ReservationTemplateMaterializer;
use CNWSBooking\Core\Services\ServiceDefinition;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs the ordinary definition preflight for every candidate start, against one day loaded into memory.
 *
 * The answer therefore matches booking exactly while the number of database reads stays constant.
 * A found slot is a suggestion: creating the booking checks everything again under locks.
 */
final class SlotFinderService {
	public const DEFAULT_INTERVAL     = 15;
	public const MAX_CHECKS_PER_START = 40;
	public const MAX_CHECKS_PER_DAY   = 1500;

	/** @var array */ private $deps;

	/**
	 * @param array $deps definitions, resources, availability, allocations, reservations, phases, resource_locks,
	 *                    transactions, contacts, links and definition_locks from the native factory.
	 */
	public function __construct( array $deps ) {
		$this->deps = $deps;
	}

	/**
	 * @param array $candidates [phase_sequence][requirement_key] => resource IDs in the module's order.
	 * @param array $options    scope, party_size, preferred_resource_ids, balance_resource_types, limit.
	 * @return array{slots:array<int,array>,truncated:bool}
	 */
	public function find( int $definition_id, string $date, array $candidates, array $options = array() ): array {
		$timezone = wp_timezone();
		$day      = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $timezone );
		if ( false === $day || $day->format( 'Y-m-d' ) !== $date ) {
			throw new InvalidArgumentException( 'The date must use Y-m-d notation.' );
		}
		$aggregate = $this->deps['definitions']->get_aggregate( $definition_id );
		if ( null === $aggregate || ! ServiceDefinition::from_array( $aggregate )->is_active() ) {
			throw new InvalidArgumentException( 'The service definition is not available.' );
		}
		$scope  = (string) ( $options['scope'] ?? 'default' );
		$groups = $this->groups( $aggregate, $candidates );
		$ids    = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group['candidates'] );
		}
		$ids = array_values( array_unique( $ids ) );

		$utc          = new DateTimeZone( 'UTC' );
		$window_start = $day->modify( '-1 day' )->setTimezone( $utc );
		$window_end   = $day->modify( '+2 days' )->setTimezone( $utc );
		$opening      = $this->deps['availability']->get_general_opening_hours( $scope );
		$resources    = new DaySnapshotResources( $this->deps['resources']->find_all() );
		$availability = new DaySnapshotAvailability(
			$scope,
			$opening,
			$this->deps['availability']->get_resource_availability_batch( $ids ),
			$this->deps['availability']->get_resource_exceptions_batch( $ids, $window_start, $window_end )
		);
		$allocations  = new DaySnapshotAllocations( $this->deps['allocations']->find_active_in_range( $window_start->modify( '-240 minutes' ), $window_end->modify( '+240 minutes' ), $ids ) );
		$preflight    = new CreateReservationFromDefinitionService(
			new DaySnapshotDefinitions( $aggregate ),
			$resources,
			new ReservationTemplateMaterializer(),
			new CreateReservationService(
				$this->deps['reservations'],
				$this->deps['phases'],
				$resources,
				$allocations,
				new ResourceAvailabilityService( $resources, $availability, $timezone ),
				$this->deps['resource_locks'],
				$this->deps['transactions'],
				new CapacityService(),
				new ReservationAllocationPlanner(),
				$this->deps['contacts'],
				$this->deps['links']
			),
			$this->deps['definition_locks']
		);

		$groups  = $this->order( $groups, $resources, $allocations, $date, $timezone, $options );
		$default = (int) ( $aggregate['slot_interval_minutes'] ?? 0 );
		$default = $default > 0 ? $default : (int) ( $opening['slot_interval_minutes'] ?? 0 );
		$default = $default > 0 ? $default : self::DEFAULT_INTERVAL;
		$own     = array();
		$step    = $default;
		foreach ( $ids as $resource_id ) {
			$record              = $resources->find( $resource_id );
			$own[ $resource_id ] = null === $record ? 0 : (int) ( $record['slot_interval_minutes'] ?? 0 );
			if ( $own[ $resource_id ] > 0 ) {
				$step = self::gcd( $step, $own[ $resource_id ] );
			}
		}
		$open    = empty( $opening['configured'] ) ? array() : GeneralOpeningHours::from_array( $opening )->intervals_for( $day->setTime( 12, 0 ) )->intervals();
		$limit   = max( 1, min( 96, (int) ( $options['limit'] ?? 96 ) ) );
		$context = array(
			'availability_scope'               => $scope,
			'party_size'                       => max( 1, (int) ( $options['party_size'] ?? 1 ) ),
			'allow_soft_availability_override' => false,
		);
		$slots   = array();
		$checks  = 0;
		foreach ( $open as $interval ) {
			$end_minute = $interval->end_minutes();
			for ( $minute = (int) ceil( $interval->start_minutes() / $step ) * $step; $minute < $end_minute; $minute += $step ) {
				if ( $checks >= self::MAX_CHECKS_PER_DAY || count( $slots ) >= $limit ) {
					break 2;
				}
				$starts_at = $day->setTime( intdiv( $minute, 60 ), $minute % 60 );
				$slot      = $this->first_fit( $preflight, $definition_id, $starts_at, $minute, $groups, $own, $default, $context, $checks );
				if ( null !== $slot ) {
					$slots[] = $slot;
				}
			}
		}

		return array(
			'slots'     => $slots,
			'truncated' => $checks >= self::MAX_CHECKS_PER_DAY,
		);
	}

	/** Try resource combinations in preference order until one passes the ordinary preflight. */
	private function first_fit( CreateReservationFromDefinitionService $preflight, int $definition_id, DateTimeImmutable $starts_at, int $minute, array $groups, array $own, int $default, array $context, int &$checks ): ?array {
		$positions = array_fill( 0, count( $groups ), 0 );
		$tries     = 0;
		while ( true ) {
			$choice = array();
			foreach ( $groups as $index => $group ) {
				$choice[ $index ] = $group['candidates'][ $positions[ $index ] ];
			}
			if ( $this->aligned( $minute, $choice, $own, $default ) ) {
				++$tries;
				++$checks;
				$assignments = array();
				foreach ( $groups as $index => $group ) {
					foreach ( $group['occurrences'] as $occurrence ) {
						$assignments[ $occurrence['sequence'] ][ $occurrence['requirement_key'] ] = $choice[ $index ];
					}
				}
				$result = $preflight->preflight( $definition_id, $starts_at, $assignments, $context );
				if ( $result->is_available() ) {
					$journey = $result->data()['journey'];
					return array(
						'starts_at'   => $starts_at->format( 'Y-m-d H:i' ),
						'ends_at'     => $journey['ends_at']->setTimezone( $starts_at->getTimezone() )->format( 'Y-m-d H:i' ),
						'choices'     => $choice,
						'assignments' => $assignments,
					);
				}
				if ( $tries >= self::MAX_CHECKS_PER_START || $checks >= self::MAX_CHECKS_PER_DAY ) {
					return null;
				}
			}
			// Advance the last group first, so earlier groups keep their most preferred resource longest.
			$index = count( $groups ) - 1;
			while ( $index >= 0 ) {
				++$positions[ $index ];
				if ( $positions[ $index ] < count( $groups[ $index ]['candidates'] ) ) {
					break;
				}
				$positions[ $index ] = 0;
				--$index;
			}
			if ( $index < 0 ) {
				return null;
			}
		}
	}

	/** A start must suit every chosen resource with its own interval, or the service/scope interval otherwise. */
	private function aligned( int $minute, array $choice, array $own, int $default ): bool {
		$checked = false;
		foreach ( $choice as $resource_id ) {
			if ( ! empty( $own[ $resource_id ] ) ) {
				$checked = true;
				if ( 0 !== $minute % $own[ $resource_id ] ) {
					return false;
				}
			}
		}

		return $checked || 0 === $minute % $default;
	}

	/** One choice per requirement, or per continuity key across phases, with its allowed resources. */
	private function groups( array $aggregate, array $candidates ): array {
		$groups = array();
		foreach ( $aggregate['phases'] ?? array() as $phase ) {
			$sequence = (int) $phase['sequence'];
			foreach ( $phase['requirements'] ?? array() as $requirement ) {
				$key  = (string) $requirement['requirement_key'];
				$ids  = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $candidates[ $sequence ][ $key ] ?? array() ) ) ) ) );
				$link = (string) ( $requirement['continuity_key'] ?? '' );
				$name = '' !== $link ? 'continuity:' . $link : 'phase:' . $sequence . ':' . $key;
				if ( ! isset( $groups[ $name ] ) ) {
					$groups[ $name ] = array(
						'candidates'  => $ids,
						'occurrences' => array(),
					);
				} else {
					$groups[ $name ]['candidates'] = array_values( array_intersect( $groups[ $name ]['candidates'], $ids ) );
				}
				$groups[ $name ]['occurrences'][] = array(
					'sequence'        => $sequence,
					'requirement_key' => $key,
				);
			}
		}
		foreach ( $groups as $group ) {
			if ( empty( $group['candidates'] ) ) {
				throw new InvalidArgumentException( 'Every requirement needs at least one candidate resource.' );
			}
		}

		return array_values( $groups );
	}

	/**
	 * Preferred resources first (for example the customer's usual practitioner), then, for the resource types in
	 * `balance_resource_types`, the least busy that day; other types keep the module's order.
	 */
	private function order( array $groups, DaySnapshotResources $resources, DaySnapshotAllocations $allocations, string $date, DateTimeZone $timezone, array $options ): array {
		$preferred = array_map( 'intval', (array) ( $options['preferred_resource_ids'] ?? array() ) );
		$balance   = array_map( 'strval', (array) ( $options['balance_resource_types'] ?? array() ) );
		foreach ( $groups as $index => $group ) {
			$list   = $group['candidates'];
			$record = $resources->find( (int) $list[0] );
			if ( null !== $record && in_array( (string) $record['type'], $balance, true ) && count( $list ) > 1 ) {
				$load = array();
				foreach ( $list as $position => $resource_id ) {
					$load[ $resource_id ] = array( $allocations->count_on( $resource_id, $date, $timezone ), $position );
				}
				usort(
					$list,
					static function ( int $left, int $right ) use ( $load ): int {
						return $load[ $left ] <=> $load[ $right ];
					}
				);
			}
			$first                          = array_values( array_intersect( $preferred, $list ) );
			$groups[ $index ]['candidates'] = array_values( array_unique( array_merge( $first, $list ) ) );
		}

		return $groups;
	}

	private static function gcd( int $left, int $right ): int {
		while ( 0 !== $right ) {
			list( $left, $right ) = array( $right, $left % $right );
		}
		return max( 1, $left );
	}
}
