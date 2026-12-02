<?php
/**
 * Native WPDB availability repository.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use CNWSBooking\Contracts\AvailabilityRepositoryInterface;
use CNWSBooking\Contracts\AvailabilityStoreInterface;
use CNWSBooking\Contracts\ClockInterface;
use CNWSBooking\Contracts\ResourceRepositoryInterface;
use CNWSBooking\Contracts\TransactionManagerInterface;
use CNWSBooking\Core\Availability\AvailabilityException;
use CNWSBooking\Core\Availability\FortnightlySchedule;
use CNWSBooking\Core\Availability\GeneralOpeningHours;
use CNWSBooking\Core\Availability\PeriodicSchedule;
use CNWSBooking\Core\Availability\ResourceScheduleFactory;
use CNWSBooking\Core\Availability\ResourceScheduleInterface;
use CNWSBooking\Core\Availability\SchedulePeriod;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Booking System owns these custom tables. Capacity, locks and idempotency must read the live rows inside
// transactions, so the storage layer queries them directly and deliberately bypasses the object cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Persists availability facts while leaving resolution in the pure core. */
final class NativeAvailabilityRepository implements AvailabilityRepositoryInterface, AvailabilityStoreInterface {
	/** @var object */
	private $wpdb;

	/** @var ResourceRepositoryInterface */
	private $resources;

	/** @var TransactionManagerInterface */
	private $transactions;

	/** @var ClockInterface */
	private $clock;

	/** @var DateTimeZone */
	private $timezone;

	/** @var array<string,string> */
	private $tables;

	/** Construct the native availability repository. */
	public function __construct( $wpdb, ResourceRepositoryInterface $resources, TransactionManagerInterface $transactions, ClockInterface $clock, DateTimeZone $timezone ) {
		$this->wpdb         = $wpdb;
		$this->resources    = $resources;
		$this->transactions = $transactions;
		$this->clock        = $clock;
		$this->timezone     = $timezone;
		$this->tables       = DatabaseSchema::tables( $wpdb );
	}

	/** Return explicit configured state and global weekday intervals. */
	public function get_general_opening_hours( string $scope_key = 'default' ): array {
		$wpdb       = $this->wpdb;
		$scope_key  = $this->scope_key( $scope_key );
		$configured = $this->opening_hours_configured( $scope_key );
		if ( ! $configured ) {
			return array( 'configured' => false );
		}

		if ( 'default' === $scope_key ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT weekday, start_time, end_time FROM %i ORDER BY weekday ASC, start_time ASC, end_time ASC', $this->tables['opening_hours'] ),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT weekday, start_time, end_time FROM %i WHERE scope_key = %s ORDER BY weekday ASC, start_time ASC, end_time ASC',
					$this->tables['scoped_opening_hours'],
					$scope_key
				),
				ARRAY_A
			);
		}
		$days = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$days[ (int) $row['weekday'] ][] = array(
				'start' => $this->read_time( $row['start_time'] ),
				'end'   => $this->read_time( $row['end_time'] ),
			);
		}

		$definition = array(
			'configured' => true,
			'days'       => $days,
		);
		$periods    = $this->read_periods( 'scope', array( $scope_key ) )[ $scope_key ];
		if ( ! empty( $periods ) ) {
			$definition['periods'] = $periods;
		}
		$intervals = get_option( DatabaseSchema::SLOT_INTERVALS_OPTION, array() );
		if ( is_array( $intervals ) && ! empty( $intervals[ $scope_key ] ) ) {
			$definition['slot_interval_minutes'] = (int) $intervals[ $scope_key ];
		}

		return $definition;
	}

	/** Return one complete weekly or fortnightly base schedule definition. */
	public function get_resource_availability( int $resource_id ): array {
		$wpdb = $this->wpdb;
		if ( $resource_id < 1 ) {
			return array(
				'recurrence' => 'weekly',
				'days'       => array(),
			);
		}
		$settings = $wpdb->get_row(
			$wpdb->prepare( 'SELECT schedule_type, anchor_date FROM %i WHERE resource_id = %d LIMIT 1', $this->tables['resource_schedules'], $resource_id ),
			ARRAY_A
		);
		if ( ! is_array( $settings ) ) {
			return self::follows_opening_hours();
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT cycle_week, weekday, start_time, end_time FROM %i WHERE resource_id = %d ORDER BY cycle_week ASC, weekday ASC, start_time ASC, end_time ASC',
				$this->tables['resource_schedule_intervals'],
				$resource_id
			),
			ARRAY_A
		);
		if ( 'fortnightly' === $settings['schedule_type'] ) {
			$definition = array(
				'recurrence'  => 'fortnightly',
				'anchor_date' => (string) $settings['anchor_date'],
				'timezone'    => $this->timezone->getName(),
				'weeks'       => array(
					1 => array(),
					2 => array(),
				),
			);
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$definition['weeks'][ (int) $row['cycle_week'] ][ (int) $row['weekday'] ][] = $this->map_interval( $row );
			}

			return $this->with_periods( $definition, $resource_id );
		}

		$days = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$days[ (int) $row['weekday'] ][] = $this->map_interval( $row );
		}

		return $this->with_periods(
			array(
				'recurrence' => 'weekly',
				'days'       => $days,
			),
			$resource_id
		);
	}

	/** Return base schedules for many resources using two bounded reads. */
	public function get_resource_availability_batch( array $resource_ids ): array {
		$wpdb         = $this->wpdb;
		$resource_ids = $this->positive_ids( $resource_ids );
		$definitions  = array();
		foreach ( $resource_ids as $resource_id ) {
			$definitions[ $resource_id ] = self::follows_opening_hours();
		}
		if ( empty( $resource_ids ) ) {
			return $definitions;
		}
		$settings = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN () placeholders are built for the spread IDs.
			$wpdb->prepare( 'SELECT resource_id, schedule_type, anchor_date FROM %i WHERE resource_id IN (' . implode( ', ', array_fill( 0, count( $resource_ids ), '%d' ) ) . ') ORDER BY resource_id ASC', $this->tables['resource_schedules'], ...$resource_ids ),
			ARRAY_A
		);
		$intervals = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN () placeholders are built for the spread IDs.
			$wpdb->prepare( 'SELECT resource_id, cycle_week, weekday, start_time, end_time FROM %i WHERE resource_id IN (' . implode( ', ', array_fill( 0, count( $resource_ids ), '%d' ) ) . ') ORDER BY resource_id ASC, cycle_week ASC, weekday ASC, start_time ASC, end_time ASC', $this->tables['resource_schedule_intervals'], ...$resource_ids ),
			ARRAY_A
		);
		foreach ( is_array( $settings ) ? $settings : array() as $row ) {
			$resource_id = (int) $row['resource_id'];
			if ( 'fortnightly' === $row['schedule_type'] ) {
				$definitions[ $resource_id ] = array(
					'recurrence'  => 'fortnightly',
					'anchor_date' => (string) $row['anchor_date'],
					'timezone'    => $this->timezone->getName(),
					'weeks'       => array(
						1 => array(),
						2 => array(),
					),
				);
			} else {
				$definitions[ $resource_id ] = array(
					'recurrence' => 'weekly',
					'days'       => array(),
				);
			}
		}
		foreach ( is_array( $intervals ) ? $intervals : array() as $row ) {
			$resource_id = (int) $row['resource_id'];
			if ( 'fortnightly' === $definitions[ $resource_id ]['recurrence'] ) {
				$definitions[ $resource_id ]['weeks'][ (int) $row['cycle_week'] ][ (int) $row['weekday'] ][] = $this->map_interval( $row );
			} else {
				$definitions[ $resource_id ]['days'][ (int) $row['weekday'] ][] = $this->map_interval( $row );
			}
		}
		foreach ( $this->read_periods( 'resource', array_map( 'strval', $resource_ids ) ) as $owner_key => $periods ) {
			if ( ! empty( $periods ) ) {
				$definitions[ (int) $owner_key ]['periods'] = $periods;
			}
		}

		return $definitions;
	}

	/** Return effective resource schedule intervals for one concrete date. */
	public function get_resource_schedule( int $resource_id, DateTimeImmutable $date ): array {
		$schedule = ResourceScheduleFactory::from_array( $this->get_resource_availability( $resource_id ), $this->timezone );
		return $schedule->intervals_for( $date->setTimezone( $this->timezone ) )->to_array();
	}

	/** Return concrete exceptions whose dates overlap a half-open date/time range. */
	public function get_resource_exceptions( int $resource_id, DateTimeImmutable $start, DateTimeImmutable $end ): array {
		$wpdb = $this->wpdb;
		if ( $resource_id < 1 || $end <= $start ) {
			return array();
		}
		$local_start = $start->setTimezone( $this->timezone );
		$local_last  = $end->setTimezone( $this->timezone )->modify( '-1 microsecond' );
		$rows        = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, resource_id, exception_date, whole_day, start_time, end_time, note FROM %i WHERE resource_id = %d AND exception_date >= %s AND exception_date <= %s ORDER BY exception_date ASC, start_time ASC, id ASC',
				$this->tables['availability_exceptions'],
				$resource_id,
				$local_start->format( 'Y-m-d' ),
				$local_last->format( 'Y-m-d' )
			),
			ARRAY_A
		);

		return array_map( array( $this, 'map_exception' ), is_array( $rows ) ? $rows : array() );
	}

	/** Return range-bounded exceptions for many resources using one read. */
	public function get_resource_exceptions_batch( array $resource_ids, DateTimeImmutable $start, DateTimeImmutable $end ): array {
		$wpdb         = $this->wpdb;
		$resource_ids = $this->positive_ids( $resource_ids );
		$result       = array_fill_keys( $resource_ids, array() );
		if ( empty( $resource_ids ) || $end <= $start ) {
			return $result;
		}
		$local_start = $start->setTimezone( $this->timezone );
		$local_last  = $end->setTimezone( $this->timezone )->modify( '-1 microsecond' );
		$args        = array_merge( $resource_ids, array( $local_start->format( 'Y-m-d' ), $local_last->format( 'Y-m-d' ) ) );
		$rows        = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN () placeholders are built for the spread IDs.
			$wpdb->prepare(
				'SELECT id, resource_id, exception_date, whole_day, start_time, end_time, note FROM %i WHERE resource_id IN (' . implode( ', ', array_fill( 0, count( $resource_ids ), '%d' ) ) . ') AND exception_date >= %s AND exception_date <= %s ORDER BY resource_id ASC, exception_date ASC, start_time ASC, id ASC',
				$this->tables['availability_exceptions'],
				...$args
			),
			ARRAY_A
		);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$result[ (int) $row['resource_id'] ][] = $this->map_exception( $row );
		}

		return $result;
	}

	/** Native occupancy storage is intentionally deferred beyond Step 3. */
	public function get_used_capacity( int $resource_id, DateTimeImmutable $start, DateTimeImmutable $end, int $exclude_reservation_id = 0 ): int {
		return 0;
	}

	/** Replace global opening hours while preserving configured-versus-closed state. */
	public function replace_general_opening_hours( array $definition, string $scope_key = 'default' ): void {
		$wpdb      = $this->wpdb;
		$scope_key = $this->scope_key( $scope_key );
		$model     = GeneralOpeningHours::from_array( $definition );
		$rows      = $model->is_configured() ? $this->canonical_week( $model ) : array();

		// A definition without the periods key comes from a caller that predates periods; keep its stored periods.
		$replace_periods = array_key_exists( 'periods', $definition );

		$this->transactions->begin();
		try {
			$table = $this->tables['opening_hours'];
			if ( 'default' === $scope_key ) {
				if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) ) ) {
					throw new RuntimeException( 'Could not clear general opening hours.' );
				}
			} else {
				$table = $this->tables['scoped_opening_hours'];
				if ( false === $wpdb->delete( $table, array( 'scope_key' => $scope_key ), array( '%s' ) ) ) {
					throw new RuntimeException( 'Could not clear scoped general opening hours.' );
				}
			}
			foreach ( $rows as $row ) {
				if ( 'default' !== $scope_key ) {
					$row = array_merge( array( 'scope_key' => $scope_key ), $row );
				}
				$this->insert_interval( $table, $row );
			}
			if ( $replace_periods ) {
				$this->write_periods( 'scope', $scope_key, $model->periods() );
			}
			if ( array_key_exists( 'slot_interval_minutes', $definition ) ) {
				$interval  = (int) $definition['slot_interval_minutes'];
				$intervals = get_option( DatabaseSchema::SLOT_INTERVALS_OPTION, array() );
				$intervals = is_array( $intervals ) ? $intervals : array();
				if ( 0 !== $interval && ! in_array( $interval, \CNWSBooking\Core\Resources\Resource::SLOT_INTERVALS, true ) ) {
					throw new InvalidArgumentException( 'The start interval is not supported.' );
				}
				if ( 0 === $interval ) {
					unset( $intervals[ $scope_key ] );
				} else {
					$intervals[ $scope_key ] = $interval;
				}
				update_option( DatabaseSchema::SLOT_INTERVALS_OPTION, $intervals, false );
			}
			if ( 'default' === $scope_key ) {
				update_option( DatabaseSchema::OPENING_CONFIGURED_OPTION, $model->is_configured() ? '1' : '0', false );
			} else {
				$configured_scopes               = get_option( DatabaseSchema::SCOPED_OPENING_CONFIGURED_OPTION, array() );
				$configured_scopes               = is_array( $configured_scopes ) ? $configured_scopes : array();
				$configured_scopes[ $scope_key ] = $model->is_configured() ? '1' : '0';
				update_option( DatabaseSchema::SCOPED_OPENING_CONFIGURED_OPTION, $configured_scopes, false );
			}
			$this->transactions->commit();
		} catch ( Throwable $error ) {
			$this->transactions->rollback();
			throw $error;
		}
	}

	/** Definition of a resource without its own plan: it follows the opening hours of the scope. */
	public static function follows_opening_hours(): array {
		return array(
			'recurrence'            => 'weekly',
			'days'                  => array(),
			'follows_opening_hours' => true,
		);
	}

	/** Replace one complete recurring resource schedule atomically; `follows_opening_hours` removes the own plan. */
	public function replace_resource_availability( int $resource_id, array $definition ): void {
		$wpdb = $this->wpdb;
		$this->require_resource( $resource_id );
		if ( ! empty( $definition['follows_opening_hours'] ) ) {
			$this->transactions->begin();
			try {
				$this->delete_resource_rows( $this->tables['resource_schedule_intervals'], $resource_id );
				$this->delete_resource_rows( $this->tables['resource_schedules'], $resource_id );
				$this->write_periods( 'resource', (string) $resource_id, array() );
				$this->transactions->commit();
			} catch ( Throwable $error ) {
				$this->transactions->rollback();
				throw $error;
			}
			return;
		}
		$schedule   = ResourceScheduleFactory::from_array( $definition, $this->timezone );
		$periods    = $schedule instanceof PeriodicSchedule ? $schedule->periods() : array();
		$schedule   = $schedule instanceof PeriodicSchedule ? $schedule->base() : $schedule;
		$recurrence = $schedule->recurrence();
		$anchor     = 'fortnightly' === $recurrence ? (string) $definition['anchor_date'] : null;
		$rows       = $this->canonical_schedule( $schedule, $recurrence, $anchor );
		$now        = $this->timestamp();

		$this->transactions->begin();
		try {
			$this->delete_resource_rows( $this->tables['resource_schedule_intervals'], $resource_id );
			$this->delete_resource_rows( $this->tables['resource_schedules'], $resource_id );
			$inserted = $wpdb->insert(
				$this->tables['resource_schedules'],
				array(
					'resource_id'   => $resource_id,
					'schedule_type' => $recurrence,
					'anchor_date'   => $anchor,
					'updated_at'    => $now,
				),
				array( '%d', '%s', '%s', '%s' )
			);
			if ( false === $inserted ) {
				throw new RuntimeException( 'Could not store resource schedule settings.' );
			}
			foreach ( $rows as $row ) {
				$row['resource_id'] = $resource_id;
				$this->insert_interval( $this->tables['resource_schedule_intervals'], $row );
			}
			if ( array_key_exists( 'periods', $definition ) ) {
				$this->write_periods( 'resource', (string) $resource_id, $periods );
			}
			$this->transactions->commit();
		} catch ( Throwable $error ) {
			$this->transactions->rollback();
			throw $error;
		}
	}

	/** Create or update one canonical resource exception idempotently. */
	public function save_exception( array $exception ): int {
		$wpdb   = $this->wpdb;
		$model  = AvailabilityException::from_array( $exception, $this->timezone );
		$record = $model->to_array();
		$this->require_resource( (int) $record['resource_id'] );
		$key      = hash( 'sha256', implode( '|', array( $record['resource_id'], $record['date'], $record['whole_day'] ? '1' : '0', $record['start'] ?? '', $record['end'] ?? '' ) ) );
		$existing = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, created_at FROM %i WHERE identity_key = %s LIMIT 1', $this->tables['availability_exceptions'], $key ),
			ARRAY_A
		);
		$data     = array(
			'resource_id'    => (int) $record['resource_id'],
			'exception_date' => $record['date'],
			'whole_day'      => $record['whole_day'] ? 1 : 0,
			'start_time'     => isset( $record['start'] ) ? $this->write_time( $record['start'] ) : null,
			'end_time'       => isset( $record['end'] ) ? $this->write_time( $record['end'] ) : null,
			'note'           => $record['note'],
			'identity_key'   => $key,
			'updated_at'     => $this->timestamp(),
		);
		if ( is_array( $existing ) ) {
			$result = $wpdb->update( $this->tables['availability_exceptions'], $data, array( 'id' => (int) $existing['id'] ) );
			if ( false === $result ) {
				throw new RuntimeException( 'Could not update the availability exception.' );
			}

			return (int) $existing['id'];
		}

		$data['created_at'] = $data['updated_at'];
		$result             = $wpdb->insert( $this->tables['availability_exceptions'], $data );
		if ( false === $result ) {
			throw new RuntimeException( 'Could not create the availability exception.' );
		}

		return (int) $wpdb->insert_id;
	}

	/** Update one exception in place while retaining its stable canonical ID. */
	public function update_exception( int $exception_id, array $exception ): bool {
		$wpdb = $this->wpdb;
		if ( $exception_id < 1 ) {
			return false;
		}
		$model  = AvailabilityException::from_array( $exception, $this->timezone );
		$record = $model->to_array();
		$this->require_resource( (int) $record['resource_id'] );
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, resource_id FROM %i WHERE id = %d LIMIT 1',
				$this->tables['availability_exceptions'],
				$exception_id
			),
			ARRAY_A
		);
		if ( ! is_array( $existing ) || (int) $existing['resource_id'] !== (int) $record['resource_id'] ) {
			return false;
		}
		$key    = hash( 'sha256', implode( '|', array( $record['resource_id'], $record['date'], $record['whole_day'] ? '1' : '0', $record['start'] ?? '', $record['end'] ?? '' ) ) );
		$result = $wpdb->update(
			$this->tables['availability_exceptions'],
			array(
				'exception_date' => $record['date'],
				'whole_day'      => $record['whole_day'] ? 1 : 0,
				'start_time'     => isset( $record['start'] ) ? $this->write_time( $record['start'] ) : null,
				'end_time'       => isset( $record['end'] ) ? $this->write_time( $record['end'] ) : null,
				'note'           => $record['note'],
				'identity_key'   => $key,
				'updated_at'     => $this->timestamp(),
			),
			array(
				'id'          => $exception_id,
				'resource_id' => (int) $record['resource_id'],
			)
		);

		return false !== $result;
	}

	/** Remove one exception only when it belongs to the supplied resource. */
	public function remove_exception( int $resource_id, int $exception_id ): bool {
		$wpdb = $this->wpdb;
		if ( $resource_id < 1 || $exception_id < 1 ) {
			return false;
		}
		$result = $wpdb->delete(
			$this->tables['availability_exceptions'],
			array(
				'id'          => $exception_id,
				'resource_id' => $resource_id,
			),
			array( '%d', '%d' )
		);

		return false !== $result && $result > 0;
	}

	/** Return canonical configured opening rows for all ISO weekdays. */
	private function canonical_week( GeneralOpeningHours $opening_hours ): array {
		$rows   = array();
		$monday = new DateTimeImmutable( '2026-01-05 12:00:00', $this->timezone );
		for ( $weekday = 1; $weekday <= 7; ++$weekday ) {
			$date = $monday->modify( '+' . ( $weekday - 1 ) . ' days' );
			foreach ( $opening_hours->base()->intervals_for( $date )->to_array() as $interval ) {
				$rows[] = array(
					'weekday'    => $weekday,
					'start_time' => $this->write_time( $interval['start'] ),
					'end_time'   => $this->write_time( $interval['end'] ),
				);
			}
		}

		return $rows;
	}

	/** Return canonical interval rows for one validated recurring schedule. */
	private function canonical_schedule( ResourceScheduleInterface $schedule, string $recurrence, ?string $anchor ): array {
		$rows       = array();
		$week_count = 'fortnightly' === $recurrence ? 2 : 1;
		$monday     = 'fortnightly' === $recurrence ? new DateTimeImmutable( $anchor . ' 12:00:00', $this->timezone ) : new DateTimeImmutable( '2026-01-05 12:00:00', $this->timezone );
		for ( $cycle_week = 1; $cycle_week <= $week_count; ++$cycle_week ) {
			for ( $weekday = 1; $weekday <= 7; ++$weekday ) {
				$offset = ( ( $cycle_week - 1 ) * 7 ) + ( $weekday - 1 );
				$date   = $monday->modify( '+' . $offset . ' days' );
				foreach ( $schedule->intervals_for( $date )->to_array() as $interval ) {
					$rows[] = array(
						'cycle_week' => $cycle_week,
						'weekday'    => $weekday,
						'start_time' => $this->write_time( $interval['start'] ),
						'end_time'   => $this->write_time( $interval['end'] ),
					);
				}
			}
		}

		return $rows;
	}

	/** Add stored dated periods to one resource definition when any exist. */
	private function with_periods( array $definition, int $resource_id ): array {
		$periods = $this->read_periods( 'resource', array( (string) $resource_id ) )[ (string) $resource_id ];
		if ( ! empty( $periods ) ) {
			$definition['periods'] = $periods;
		}

		return $definition;
	}

	/** Return period definitions for many owners using two bounded reads. */
	private function read_periods( string $owner_type, array $owner_keys ): array {
		$wpdb   = $this->wpdb;
		$result = array_fill_keys( $owner_keys, array() );
		// Sites without periods, such as most hotel calendars, skip both period reads.
		if ( empty( $owner_keys ) || '1' !== (string) get_option( DatabaseSchema::PERIODS_PRESENT_OPTION, '0' ) ) {
			return $result;
		}
		$periods = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN () placeholders are built for the spread IDs.
			$wpdb->prepare(
				'SELECT id, owner_key, label, valid_from, valid_to, schedule_type, anchor_date FROM %i WHERE owner_type = %s AND owner_key IN (' . implode( ', ', array_fill( 0, count( $owner_keys ), '%s' ) ) . ') ORDER BY owner_key ASC, valid_from ASC',
				$this->tables['availability_periods'],
				$owner_type,
				...$owner_keys
			),
			ARRAY_A
		);
		if ( ! is_array( $periods ) || empty( $periods ) ) {
			return $result;
		}
		$period_ids = array_map( 'intval', array_column( $periods, 'id' ) );
		$intervals  = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN () placeholders are built for the spread IDs.
			$wpdb->prepare(
				'SELECT period_id, cycle_week, weekday, start_time, end_time FROM %i WHERE period_id IN (' . implode( ', ', array_fill( 0, count( $period_ids ), '%d' ) ) . ') ORDER BY period_id ASC, cycle_week ASC, weekday ASC, start_time ASC, end_time ASC',
				$this->tables['availability_period_intervals'],
				...$period_ids
			),
			ARRAY_A
		);
		$by_period = array();
		foreach ( is_array( $intervals ) ? $intervals : array() as $row ) {
			$by_period[ (int) $row['period_id'] ][] = $row;
		}
		foreach ( $periods as $period ) {
			$definition  = array(
				'label'      => (string) $period['label'],
				'valid_from' => (string) $period['valid_from'],
				'valid_to'   => (string) $period['valid_to'],
			);
			$fortnightly = 'resource' === $owner_type && 'fortnightly' === $period['schedule_type'];
			if ( $fortnightly ) {
				$definition += array(
					'recurrence'  => 'fortnightly',
					'anchor_date' => (string) $period['anchor_date'],
					'timezone'    => $this->timezone->getName(),
					'weeks'       => array(
						1 => array(),
						2 => array(),
					),
				);
			} else {
				$definition += 'resource' === $owner_type ? array(
					'recurrence' => 'weekly',
					'days'       => array(),
				) : array( 'days' => array() );
			}
			foreach ( $by_period[ (int) $period['id'] ] ?? array() as $row ) {
				if ( $fortnightly ) {
					$definition['weeks'][ (int) $row['cycle_week'] ][ (int) $row['weekday'] ][] = $this->map_interval( $row );
				} else {
					$definition['days'][ (int) $row['weekday'] ][] = $this->map_interval( $row );
				}
			}
			$result[ (string) $period['owner_key'] ][] = $definition;
		}

		return $result;
	}

	/**
	 * Replace one owner's dated periods inside the caller's transaction.
	 *
	 * @param SchedulePeriod[] $periods Validated periods.
	 */
	private function write_periods( string $owner_type, string $owner_key, array $periods ): void {
		$wpdb     = $this->wpdb;
		$existing = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id FROM %i WHERE owner_type = %s AND owner_key = %s', $this->tables['availability_periods'], $owner_type, $owner_key ),
			ARRAY_A
		);
		foreach ( is_array( $existing ) ? $existing : array() as $row ) {
			if ( false === $wpdb->delete( $this->tables['availability_period_intervals'], array( 'period_id' => (int) $row['id'] ), array( '%d' ) ) ) {
				throw new RuntimeException( 'Could not replace availability periods.' );
			}
		}
		if ( false === $wpdb->delete(
			$this->tables['availability_periods'],
			array(
				'owner_type' => $owner_type,
				'owner_key'  => $owner_key,
			),
			array( '%s', '%s' )
		) ) {
			throw new RuntimeException( 'Could not replace availability periods.' );
		}
		foreach ( $periods as $period ) {
			$schedule = $period->schedule();
			$anchor   = $schedule instanceof FortnightlySchedule ? $schedule->anchor_date() : null;
			$inserted = $wpdb->insert(
				$this->tables['availability_periods'],
				array(
					'owner_type'    => $owner_type,
					'owner_key'     => $owner_key,
					'label'         => $period->label(),
					'valid_from'    => $period->valid_from(),
					'valid_to'      => $period->valid_to(),
					'schedule_type' => $schedule->recurrence(),
					'anchor_date'   => $anchor,
					'updated_at'    => $this->timestamp(),
				),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
			if ( false === $inserted ) {
				throw new RuntimeException( 'Could not store an availability period.' );
			}
			$period_id = (int) $wpdb->insert_id;
			foreach ( $this->canonical_schedule( $schedule, $schedule->recurrence(), $anchor ) as $row ) {
				$row['period_id'] = $period_id;
				$this->insert_interval( $this->tables['availability_period_intervals'], $row );
			}
		}
		$any = $wpdb->get_row( $wpdb->prepare( 'SELECT id FROM %i LIMIT 1', $this->tables['availability_periods'] ), ARRAY_A );
		update_option( DatabaseSchema::PERIODS_PRESENT_OPTION, null === $any ? '0' : '1', true );
	}

	/** Insert one canonical interval row. */
	private function insert_interval( string $table, array $row ): void {
		$wpdb = $this->wpdb;
		if ( false === $wpdb->insert( $table, $row ) ) {
			throw new RuntimeException( 'Could not store an availability interval.' );
		}
	}

	/** Delete resource-owned rows with a prepared identifier value. */
	private function delete_resource_rows( string $table, int $resource_id ): void {
		$wpdb = $this->wpdb;
		if ( false === $wpdb->delete( $table, array( 'resource_id' => $resource_id ), array( '%d' ) ) ) {
			throw new RuntimeException( 'Could not replace resource availability.' );
		}
	}

	/** Ensure application-level resource integrity without database foreign keys. */
	private function require_resource( int $resource_id ): void {
		if ( null === $this->resources->find( $resource_id ) ) {
			throw new RuntimeException( 'Availability data requires an existing resource.' );
		}
	}

	/** Map one stored interval to Step 2 HH:MM wall-clock notation. */
	private function map_interval( array $row ): array {
		return array(
			'start' => $this->read_time( $row['start_time'] ),
			'end'   => $this->read_time( $row['end_time'] ),
		);
	}

	/** Map one stored exception to the Step 2 repository contract. */
	private function map_exception( array $row ): array {
		$exception = array(
			'id'          => (int) $row['id'],
			'resource_id' => (int) $row['resource_id'],
			'date'        => (string) $row['exception_date'],
			'whole_day'   => 1 === (int) $row['whole_day'],
			'note'        => (string) $row['note'],
		);
		if ( ! $exception['whole_day'] ) {
			$exception['start'] = $this->read_time( $row['start_time'] );
			$exception['end']   = $this->read_time( $row['end_time'] );
		}

		return $exception;
	}

	/** Convert a TIME column to canonical HH:MM wall-clock notation. */
	private function read_time( $time ): string {
		return substr( (string) $time, 0, 5 );
	}

	/** Convert canonical HH:MM notation to a TIME column value. */
	private function write_time( string $time ): string {
		return $time . ':00';
	}

	/** Return one local application timestamp for WordPress DATETIME columns. */
	private function timestamp(): string {
		return $this->clock->now()->format( 'Y-m-d H:i:s' );
	}

	private function positive_ids( array $ids ): array {
		$ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $ids ),
					static function ( int $id ): bool {
						return $id > 0;
					}
				)
			)
		);
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/** Validate one neutral module availability scope. */
	private function scope_key( string $scope_key ): string {
		$scope_key = trim( $scope_key );
		if ( '' === $scope_key || strlen( $scope_key ) > 64 || 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $scope_key ) ) {
			throw new InvalidArgumentException( 'Availability scope must be a lowercase identifier.' );
		}

		return $scope_key;
	}

	/** Return configured state for exactly the requested scope with no fallback. */
	private function opening_hours_configured( string $scope_key ): bool {
		if ( 'default' === $scope_key ) {
			return '1' === (string) get_option( DatabaseSchema::OPENING_CONFIGURED_OPTION, '0' );
		}
		$configured_scopes = get_option( DatabaseSchema::SCOPED_OPENING_CONFIGURED_OPTION, array() );
		return is_array( $configured_scopes ) && '1' === (string) ( $configured_scopes[ $scope_key ] ?? '0' );
	}
}
