<?php
/**
 * Native database schema definition.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Infrastructure\WordPress;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Owns canonical table and option identifiers for native storage. */
final class DatabaseSchema {
	public const SCHEMA_VERSION_OPTION            = 'cnwsbooking_schema_version';
	public const OPENING_CONFIGURED_OPTION        = 'cnwsbooking_opening_hours_configured';
	public const SCOPED_OPENING_CONFIGURED_OPTION = 'cnwsbooking_scoped_opening_hours_configured';
	public const PERIODS_PRESENT_OPTION           = 'cnwsbooking_availability_periods_present';
	public const SLOT_INTERVALS_OPTION            = 'cnwsbooking_scope_slot_intervals';

	private const TABLES = array(
		'resources'                     => 'cnwsbooking_resources',
		'opening_hours'                 => 'cnwsbooking_opening_hours',
		'scoped_opening_hours'          => 'cnwsbooking_scoped_opening_hours',
		'resource_schedules'            => 'cnwsbooking_resource_schedules',
		'resource_schedule_intervals'   => 'cnwsbooking_resource_schedule_intervals',
		'availability_exceptions'       => 'cnwsbooking_availability_exceptions',
		'availability_periods'          => 'cnwsbooking_availability_periods',
		'availability_period_intervals' => 'cnwsbooking_availability_period_intervals',
		'resource_allocations'          => 'cnwsbooking_resource_allocations',
		'reservations'                  => 'cnwsbooking_reservations',
		'reservation_phases'            => 'cnwsbooking_reservation_phases',
		'phase_resource_requirements'   => 'cnwsbooking_phase_resource_requirements',
		'service_definitions'           => 'cnwsbooking_service_definitions',
		'service_phase_templates'       => 'cnwsbooking_service_phase_templates',
		'service_phase_requirements'    => 'cnwsbooking_service_phase_requirements',
		'reservation_contacts'          => 'cnwsbooking_reservation_contacts',
		'reservation_links'             => 'cnwsbooking_reservation_links',
		'reservation_meta'              => 'cnwsbooking_reservation_meta',
		'mail_log'                      => 'cnwsbooking_mail_log',
		'customers'                     => 'cnwsbooking_customers',
		'customer_reservations'         => 'cnwsbooking_customer_reservations',
		'customer_notes'                => 'cnwsbooking_customer_notes',
	);

	/** Return one trusted table name using the active site's prefix. */
	public static function table( $wpdb, string $key ): string {
		if ( ! isset( self::TABLES[ $key ] ) ) {
			throw new InvalidArgumentException( 'Unknown Booking System table key.' );
		}

		return $wpdb->prefix . self::TABLES[ $key ];
	}

	/** Return every canonical table name keyed by responsibility. */
	public static function tables( $wpdb ): array {
		$tables = array();
		foreach ( array_keys( self::TABLES ) as $key ) {
			$tables[ $key ] = self::table( $wpdb, $key );
		}

		return $tables;
	}

	/** Return the additive schema statements consumed by WordPress dbDelta. */
	public static function queries_1_0_0( $wpdb ): array {
		$tables          = self::tables( $wpdb );
		$charset_collate = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$tables['resources']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				name varchar(191) NOT NULL,
				type varchar(64) NOT NULL,
				active tinyint(1) unsigned NOT NULL DEFAULT 1,
				capacity int(10) unsigned NOT NULL DEFAULT 1,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY active (active),
				KEY type_active (type, active)
			) {$charset_collate};",
			"CREATE TABLE {$tables['opening_hours']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				weekday tinyint(1) unsigned NOT NULL,
				start_time time NOT NULL,
				end_time time NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY interval_identity (weekday, start_time, end_time),
				KEY weekday_start (weekday, start_time)
			) {$charset_collate};",
			"CREATE TABLE {$tables['resource_schedules']} (
				resource_id bigint(20) unsigned NOT NULL,
				schedule_type varchar(20) NOT NULL,
				anchor_date date DEFAULT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (resource_id),
				KEY schedule_type (schedule_type)
			) {$charset_collate};",
			"CREATE TABLE {$tables['resource_schedule_intervals']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				resource_id bigint(20) unsigned NOT NULL,
				cycle_week tinyint(1) unsigned NOT NULL DEFAULT 1,
				weekday tinyint(1) unsigned NOT NULL,
				start_time time NOT NULL,
				end_time time NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY interval_identity (resource_id, cycle_week, weekday, start_time, end_time),
				KEY resource_cycle_day (resource_id, cycle_week, weekday)
			) {$charset_collate};",
			"CREATE TABLE {$tables['availability_exceptions']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				resource_id bigint(20) unsigned NOT NULL,
				exception_date date NOT NULL,
				whole_day tinyint(1) unsigned NOT NULL DEFAULT 0,
				start_time time DEFAULT NULL,
				end_time time DEFAULT NULL,
				note text NOT NULL,
				identity_key char(64) NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY identity_key (identity_key),
				KEY resource_date (resource_id, exception_date),
				KEY exception_date (exception_date)
			) {$charset_collate};",
		);
	}

	/** Return the Step 4 occupancy-ledger migration statement. */
	public static function queries_1_1_0( $wpdb ): array {
		$tables          = self::tables( $wpdb );
		$charset_collate = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$tables['resource_allocations']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				resource_id bigint(20) unsigned NOT NULL,
				source_type varchar(64) NOT NULL,
				source_key varchar(191) NOT NULL,
				starts_at datetime NOT NULL,
				ends_at datetime NOT NULL,
				capacity_units int(10) unsigned NOT NULL DEFAULT 1,
				status varchar(20) NOT NULL DEFAULT 'active',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY source_identity (source_type, source_key),
				KEY resource_time (resource_id, status, starts_at, ends_at),
				KEY status_updated (status, updated_at)
			) {$charset_collate};",
		);
	}

	/** Return the Step 5 reservation and phase snapshot migration statements. */
	public static function queries_1_2_0( $wpdb ): array {
		$tables          = self::tables( $wpdb );
		$charset_collate = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$tables['reservations']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				status varchar(20) NOT NULL DEFAULT 'pending',
				starts_at datetime NOT NULL,
				ends_at datetime NOT NULL,
				party_size int(10) unsigned NOT NULL DEFAULT 1,
				customer_type varchar(64) DEFAULT NULL,
				customer_key varchar(191) DEFAULT NULL,
				idempotency_key char(64) NOT NULL,
				command_fingerprint char(64) NOT NULL,
				soft_override_used tinyint(1) unsigned NOT NULL DEFAULT 0,
				soft_override_reasons text NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY idempotency_key (idempotency_key),
				KEY status_start (status, starts_at),
				KEY journey_range (starts_at, ends_at)
			) {$charset_collate};",
			"CREATE TABLE {$tables['reservation_phases']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				reservation_id bigint(20) unsigned NOT NULL,
				sequence int(10) unsigned NOT NULL,
				title varchar(191) NOT NULL,
				phase_kind varchar(64) NOT NULL DEFAULT 'active',
				starts_at datetime NOT NULL,
				ends_at datetime NOT NULL,
				customer_occupied tinyint(1) unsigned NOT NULL DEFAULT 1,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY reservation_sequence (reservation_id, sequence),
				KEY reservation_time (reservation_id, starts_at, ends_at)
			) {$charset_collate};",
			"CREATE TABLE {$tables['phase_resource_requirements']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				reservation_phase_id bigint(20) unsigned NOT NULL,
				resource_id bigint(20) unsigned NOT NULL,
				capacity_units int(10) unsigned NOT NULL DEFAULT 1,
				continuity_key varchar(191) DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY phase_resource (reservation_phase_id, resource_id),
				KEY resource_phase (resource_id, reservation_phase_id)
			) {$charset_collate};",
		);
	}

	/** Return the Step 6 reusable service-definition migration statements. */
	public static function queries_1_3_0( $wpdb ): array {
		$tables          = self::tables( $wpdb );
		$charset_collate = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$tables['service_definitions']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				name varchar(191) NOT NULL,
				service_type varchar(64) NOT NULL,
				active tinyint(1) unsigned NOT NULL DEFAULT 1,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY active (active),
				KEY type_active (service_type, active)
			) {$charset_collate};",
			"CREATE TABLE {$tables['service_phase_templates']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				service_definition_id bigint(20) unsigned NOT NULL,
				sequence int(10) unsigned NOT NULL,
				title varchar(191) NOT NULL,
				duration_minutes int(10) unsigned NOT NULL,
				phase_kind varchar(64) NOT NULL DEFAULT 'active',
				customer_occupied tinyint(1) unsigned NOT NULL DEFAULT 1,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY definition_sequence (service_definition_id, sequence),
				KEY definition_order (service_definition_id, sequence, id)
			) {$charset_collate};",
			"CREATE TABLE {$tables['service_phase_requirements']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				phase_template_id bigint(20) unsigned NOT NULL,
				requirement_key varchar(64) NOT NULL,
				requirement_kind varchar(32) NOT NULL,
				resource_type varchar(64) DEFAULT NULL,
				exact_resource_id bigint(20) unsigned DEFAULT NULL,
				capacity_units int(10) unsigned NOT NULL DEFAULT 1,
				continuity_key varchar(191) DEFAULT NULL,
				required tinyint(1) unsigned NOT NULL DEFAULT 1,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY phase_requirement_key (phase_template_id, requirement_key),
				KEY phase_order (phase_template_id, id),
				KEY resource_type (resource_type),
				KEY exact_resource (exact_resource_id)
			) {$charset_collate};",
		);
	}

	/** Return the additive module-scoped general opening-hours table. */
	public static function queries_1_4_0( $wpdb ): array {
		$tables          = self::tables( $wpdb );
		$charset_collate = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$tables['scoped_opening_hours']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				scope_key varchar(64) NOT NULL,
				weekday tinyint(1) unsigned NOT NULL,
				start_time time NOT NULL,
				end_time time NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY scope_interval_identity (scope_key, weekday, start_time, end_time),
				KEY scope_weekday_start (scope_key, weekday, start_time)
			) {$charset_collate};",
		);
	}

	/** Add canonical definition provenance without changing snapshot ownership. */
	public static function queries_1_5_0( $wpdb ): array {
		$tables          = self::tables( $wpdb );
		$charset_collate = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$tables['reservations']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				status varchar(20) NOT NULL DEFAULT 'pending',
				starts_at datetime NOT NULL,
				ends_at datetime NOT NULL,
				party_size int(10) unsigned NOT NULL DEFAULT 1,
				customer_type varchar(64) DEFAULT NULL,
				customer_key varchar(191) DEFAULT NULL,
				source_service_definition_id bigint(20) unsigned DEFAULT NULL,
				idempotency_key char(64) NOT NULL,
				command_fingerprint char(64) NOT NULL,
				soft_override_used tinyint(1) unsigned NOT NULL DEFAULT 0,
				soft_override_reasons text NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY idempotency_key (idempotency_key),
				KEY status_start (status, starts_at),
				KEY journey_range (starts_at, ends_at),
				KEY source_service_definition (source_service_definition_id)
			) {$charset_collate};",
			"CREATE TABLE {$tables['service_definitions']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				name varchar(191) NOT NULL,
				service_type varchar(64) NOT NULL,
				active tinyint(1) unsigned NOT NULL DEFAULT 1,
				provenance_state varchar(20) NOT NULL DEFAULT 'complete',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY active (active),
				KEY type_active (service_type, active)
			) {$charset_collate};",
		);
	}

	/**
	 * Add contact snapshots, generic reservation links, resource buffers and start intervals.
	 *
	 * Every new column has a neutral default, so existing rows keep their current behaviour.
	 */
	public static function queries_1_6_0( $wpdb ): array {
		$tables          = self::tables( $wpdb );
		$charset_collate = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$tables['resources']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				name varchar(191) NOT NULL,
				type varchar(64) NOT NULL,
				active tinyint(1) unsigned NOT NULL DEFAULT 1,
				capacity int(10) unsigned NOT NULL DEFAULT 1,
				buffer_before_minutes smallint(5) unsigned NOT NULL DEFAULT 0,
				buffer_after_minutes smallint(5) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY active (active),
				KEY type_active (type, active)
			) {$charset_collate};",
			"CREATE TABLE {$tables['resource_allocations']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				resource_id bigint(20) unsigned NOT NULL,
				source_type varchar(64) NOT NULL,
				source_key varchar(191) NOT NULL,
				starts_at datetime NOT NULL,
				ends_at datetime NOT NULL,
				buffer_before_minutes smallint(5) unsigned NOT NULL DEFAULT 0,
				buffer_after_minutes smallint(5) unsigned NOT NULL DEFAULT 0,
				capacity_units int(10) unsigned NOT NULL DEFAULT 1,
				status varchar(20) NOT NULL DEFAULT 'active',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY source_identity (source_type, source_key),
				KEY resource_time (resource_id, status, starts_at, ends_at),
				KEY status_updated (status, updated_at)
			) {$charset_collate};",
			"CREATE TABLE {$tables['phase_resource_requirements']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				reservation_phase_id bigint(20) unsigned NOT NULL,
				resource_id bigint(20) unsigned NOT NULL,
				capacity_units int(10) unsigned NOT NULL DEFAULT 1,
				continuity_key varchar(191) DEFAULT NULL,
				buffer_before_minutes smallint(5) unsigned DEFAULT NULL,
				buffer_after_minutes smallint(5) unsigned DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY phase_resource (reservation_phase_id, resource_id),
				KEY resource_phase (resource_id, reservation_phase_id)
			) {$charset_collate};",
			"CREATE TABLE {$tables['service_definitions']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				name varchar(191) NOT NULL,
				service_type varchar(64) NOT NULL,
				active tinyint(1) unsigned NOT NULL DEFAULT 1,
				provenance_state varchar(20) NOT NULL DEFAULT 'complete',
				slot_interval_minutes smallint(5) unsigned DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY active (active),
				KEY type_active (service_type, active)
			) {$charset_collate};",
			"CREATE TABLE {$tables['reservation_contacts']} (
				reservation_id bigint(20) unsigned NOT NULL,
				name varchar(191) NOT NULL DEFAULT '',
				email varchar(191) NOT NULL DEFAULT '',
				phone varchar(64) NOT NULL DEFAULT '',
				locale varchar(20) NOT NULL DEFAULT '',
				anonymized tinyint(1) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (reservation_id),
				KEY email (email)
			) {$charset_collate};",
			"CREATE TABLE {$tables['reservation_links']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				reservation_id bigint(20) unsigned NOT NULL,
				link_type varchar(64) NOT NULL,
				link_key varchar(191) NOT NULL,
				owner varchar(64) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY reservation_type (reservation_id, link_type),
				KEY type_key (link_type, link_key)
			) {$charset_collate};",
		);
	}

	/** Add tempo and own start interval to resources and searchable phone digits to contacts; defaults keep existing behaviour. */
	public static function queries_1_8_0( $wpdb ): array {
		$tables          = self::tables( $wpdb );
		$charset_collate = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$tables['resources']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				name varchar(191) NOT NULL,
				type varchar(64) NOT NULL,
				active tinyint(1) unsigned NOT NULL DEFAULT 1,
				capacity int(10) unsigned NOT NULL DEFAULT 1,
				buffer_before_minutes smallint(5) unsigned NOT NULL DEFAULT 0,
				buffer_after_minutes smallint(5) unsigned NOT NULL DEFAULT 0,
				duration_percent smallint(5) unsigned NOT NULL DEFAULT 100,
				slot_interval_minutes smallint(5) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY active (active),
				KEY type_active (type, active)
			) {$charset_collate};",
			"CREATE TABLE {$tables['reservation_contacts']} (
				reservation_id bigint(20) unsigned NOT NULL,
				name varchar(191) NOT NULL DEFAULT '',
				email varchar(191) NOT NULL DEFAULT '',
				phone varchar(64) NOT NULL DEFAULT '',
				phone_digits varchar(32) NOT NULL DEFAULT '',
				locale varchar(20) NOT NULL DEFAULT '',
				anonymized tinyint(1) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (reservation_id),
				KEY email (email),
				KEY phone_digits (phone_digits)
			) {$charset_collate};",
		);
	}

	/** Return the additive dated-period tables for resource schedules and opening hours. */
	public static function queries_1_7_0( $wpdb ): array {
		$tables          = self::tables( $wpdb );
		$charset_collate = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$tables['availability_periods']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				owner_type varchar(20) NOT NULL,
				owner_key varchar(64) NOT NULL,
				label varchar(100) NOT NULL DEFAULT '',
				valid_from date NOT NULL,
				valid_to date NOT NULL,
				schedule_type varchar(20) NOT NULL DEFAULT 'weekly',
				anchor_date date DEFAULT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY owner_dates (owner_type, owner_key, valid_from)
			) {$charset_collate};",
			"CREATE TABLE {$tables['availability_period_intervals']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				period_id bigint(20) unsigned NOT NULL,
				cycle_week tinyint(1) unsigned NOT NULL DEFAULT 1,
				weekday tinyint(1) unsigned NOT NULL,
				start_time time NOT NULL,
				end_time time NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY period_interval (period_id, cycle_week, weekday, start_time, end_time),
				KEY period_id (period_id)
			) {$charset_collate};",
		);
	}

	/** Add generic per-reservation values: booking-form answers, notification opt-in and settlement. */
	public static function queries_1_9_0( $wpdb ): array {
		$tables          = self::tables( $wpdb );
		$charset_collate = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$tables['reservation_meta']} (
				reservation_id bigint(20) unsigned NOT NULL,
				meta_key varchar(64) NOT NULL,
				meta_value longtext NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (reservation_id, meta_key),
				KEY meta_key (meta_key)
			) {$charset_collate};",
		);
	}

	/** Add the log of booking mails, including mails that were not sent because they are switched off. */
	public static function queries_1_10_0( $wpdb ): array {
		$tables          = self::tables( $wpdb );
		$charset_collate = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$tables['mail_log']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				reservation_id bigint(20) unsigned NOT NULL DEFAULT 0,
				mail_type varchar(40) NOT NULL,
				recipient varchar(191) NOT NULL DEFAULT '',
				subject varchar(255) NOT NULL DEFAULT '',
				message longtext NOT NULL,
				status varchar(20) NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY reservation_id (reservation_id),
				KEY created_at (created_at),
				KEY type_created (mail_type, created_at)
			) {$charset_collate};",
		);
	}

	/**
	 * Add customer cards and the link from a reservation to the person who comes and the person who booked.
	 *
	 * phone_key holds the last eight digits so numbers typed with or without a country code match.
	 */
	public static function queries_1_11_0( $wpdb ): array {
		$tables          = self::tables( $wpdb );
		$charset_collate = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$tables['customers']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				name varchar(191) NOT NULL DEFAULT '',
				email varchar(191) NOT NULL DEFAULT '',
				phone varchar(64) NOT NULL DEFAULT '',
				phone_key varchar(32) NOT NULL DEFAULT '',
				birth_year smallint(4) unsigned NOT NULL DEFAULT 0,
				anonymized tinyint(1) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY phone_key (phone_key),
				KEY email (email)
			) {$charset_collate};",
			"CREATE TABLE {$tables['customer_reservations']} (
				reservation_id bigint(20) unsigned NOT NULL,
				customer_id bigint(20) unsigned NOT NULL,
				booker_id bigint(20) unsigned NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (reservation_id),
				KEY customer_id (customer_id),
				KEY booker_id (booker_id)
			) {$charset_collate};",
		);
	}

	/**
	 * Add the staff's notes on a customer: reservation_id 0 is the fixed note on the card, any other is the note for that visit.
	 *
	 * The notes are for the staff only and never reach the booking form.
	 */
	public static function queries_1_13_0( $wpdb ): array {
		$tables          = self::tables( $wpdb );
		$charset_collate = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$tables['customer_notes']} (
				customer_id bigint(20) unsigned NOT NULL,
				reservation_id bigint(20) unsigned NOT NULL DEFAULT 0,
				note text NOT NULL,
				updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (customer_id, reservation_id),
				KEY reservation_id (reservation_id)
			) {$charset_collate};",
		);
	}
}
