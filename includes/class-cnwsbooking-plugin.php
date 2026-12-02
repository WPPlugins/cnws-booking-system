<?php
/**
 * Minimal plugin bootstrap.
 *
 * @package CNWSBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads the public foundation contracts without registering product behavior.
 */
final class CNWSBooking_Plugin {
	/** @var bool */
	private static $registered = false;

	/** @var bool */
	private static $booted = false;

	/** @var \CNWSBooking\Admin\Calendar\CalendarAdminController|null */
	private static $calendar_admin;

	/** @var \CNWSBooking\PublicApi\PublicApi|null */
	private static $api;

	/** @var \CNWSBooking\Infrastructure\WordPress\NativeServiceFactory|null */
	private static $factory;

	/** Register the bootstrap at a stable WordPress lifecycle point. */
	public static function register() {
		if ( self::$registered ) {
			return;
		}

		self::$registered = true;
		add_action( 'plugins_loaded', array( __CLASS__, 'boot' ), 5 );
		register_activation_hook( CNWSBOOKING_PLUGIN_FILE, array( __CLASS__, 'activate' ) );
	}

	/** Install or upgrade native storage during activation. */
	public static function activate() {
		self::load_foundation();
		self::installer()->activate();
	}

	/** Load public contracts and announce the compatible API. */
	public static function boot() {
		if ( self::$booted ) {
			return;
		}

		self::load_foundation();
		self::installer()->maybe_upgrade();
		$factory       = new \CNWSBooking\Infrastructure\WordPress\NativeServiceFactory();
		self::$factory = $factory;
		self::$api     = new \CNWSBooking\PublicApi\PublicApi( $factory );
		( new \CNWSBooking\Infrastructure\WordPress\PrivacyTools( $factory ) )->register();
		self::calendar_admin()->register();
		( new \CNWSBooking\Frontend\BookingForm( self::$api->booking_form() ) )->register();
		( new \CNWSBooking\Frontend\BookingSearch( self::$api->booking_form() ) )->register();
		( new \CNWSBooking\Frontend\BookingMailer( self::$api, $factory ) )->register();
		add_action( 'cnwsbooking_api_ready', array( __CLASS__, 'boot_simple_module' ), 5, 1 );
		self::$booted = true;

		do_action( 'cnwsbooking_loaded', CNWSBOOKING_VERSION, CNWSBOOKING_API_VERSION );
		do_action( 'cnwsbooking_api_ready', self::$api, CNWSBOOKING_API_VERSION );
	}

	/**
	 * Start the built-in simple module like any other module, through the documented ready hook.
	 *
	 * @param \CNWSBooking\PublicApi\PublicApi $api Public API facade.
	 */
	public static function boot_simple_module( $api ) {
		$module = new \CNWSBooking\Simple\SimpleModule( $api );
		if ( $module->register()->is_success() && is_admin() ) {
			$customers = new \CNWSBooking\Admin\Customers\CustomersScreen( self::$factory, \CNWSBooking\Simple\SimpleAdmin::CUSTOMERS_PAGE );
			( new \CNWSBooking\Simple\SimpleAdmin( $module, self::$factory->mail_log(), $customers ) )->register();
		}
	}

	/** Whether the foundation contracts have been loaded. */
	public static function is_booted() {
		return self::$booted;
	}

	/** Return the API only after the documented ready lifecycle has completed. */
	public static function api(): ?\CNWSBooking\PublicApi\PublicApi {
		return self::$booted ? self::$api : null;
	}

	/** Load the explicit public contracts and standalone core. */
	private static function load_foundation() {
		$files = array(
			'includes/contracts/interface-resource-repository.php',
			'includes/contracts/interface-resource-store.php',
			'includes/contracts/interface-resource-allocation-repository.php',
			'includes/contracts/interface-service-definition-repository.php',
			'includes/contracts/interface-reservation-repository.php',
			'includes/contracts/interface-reservation-contact-repository.php',
			'includes/contracts/interface-reservation-link-repository.php',
			'includes/contracts/interface-availability-repository.php',
			'includes/contracts/interface-availability-store.php',
			'includes/contracts/interface-phase-repository.php',
			'includes/contracts/interface-resource-lock-manager.php',
			'includes/contracts/interface-service-definition-lock-manager.php',
			'includes/contracts/interface-transaction-manager.php',
			'includes/contracts/interface-clock.php',
			'includes/contracts/interface-calendar-projection-provider.php',
			'includes/contracts/interface-calendar-detail-provider.php',
			'includes/contracts/interface-calendar-reservation-context-provider.php',
			'includes/contracts/interface-calendar-ui-presenter.php',
			'includes/public/calendar/interface-module-calendar-presenter.php',
			'includes/core/class-idempotency-key.php',
			'includes/core/reservations/class-reservation.php',
			'includes/core/reservations/class-reservation-phase.php',
			'includes/core/reservations/class-reservation-contact.php',
			'includes/core/reservations/class-reservation-link.php',
			'includes/core/reservations/class-phase-resource-requirement.php',
			'includes/core/reservations/class-reservation-allocation-planner.php',
			'includes/core/reservations/class-create-reservation-result.php',
			'includes/core/reservations/class-reservation-preflight-result.php',
			'includes/core/resources/class-resource.php',
			'includes/core/services/class-service-definition.php',
			'includes/core/services/class-service-phase-template.php',
			'includes/core/services/class-service-requirement-template.php',
			'includes/core/services/class-reservation-template-materializer.php',
			'includes/core/services/class-delete-service-definition-result.php',
			'includes/core/calendar/class-calendar-query.php',
			'includes/core/calendar/class-calendar-resource.php',
			'includes/core/calendar/class-calendar-resource-group.php',
			'includes/core/calendar/class-calendar-event.php',
			'includes/core/calendar/class-calendar-availability-day.php',
			'includes/core/calendar/class-calendar-projection.php',
			'includes/core/calendar/class-calendar-detail.php',
			'includes/core/calendar/class-calendar-ui-config.php',
			'includes/core/occupancy/class-allocation-source-identity.php',
			'includes/core/occupancy/class-resource-allocation.php',
			'includes/core/occupancy/class-capacity-result.php',
			'includes/core/occupancy/class-capacity-service.php',
			'includes/core/occupancy/class-allocation-operation-result.php',
			'includes/core/availability/class-time-interval.php',
			'includes/core/availability/class-interval-set.php',
			'includes/core/availability/interface-resource-schedule.php',
			'includes/core/availability/class-weekly-schedule.php',
			'includes/core/availability/class-fortnightly-schedule.php',
			'includes/core/availability/class-schedule-period.php',
			'includes/core/availability/class-periodic-schedule.php',
			'includes/core/availability/class-general-opening-hours.php',
			'includes/core/availability/class-availability-exception.php',
			'includes/core/availability/class-availability-result.php',
			'includes/core/availability/class-resource-schedule-factory.php',
			'includes/core/availability/class-availability-resolver.php',
			'includes/core/availability/class-resource-availability-service.php',
			'includes/infrastructure/wordpress/class-database-schema.php',
			'includes/infrastructure/wordpress/class-data-removal.php',
			'includes/infrastructure/wordpress/class-wordpress-clock.php',
			'includes/infrastructure/wordpress/class-wpdb-transaction-manager.php',
			'includes/infrastructure/wordpress/class-wpdb-resource-lock-manager.php',
			'includes/infrastructure/wordpress/class-wpdb-service-definition-lock-manager.php',
			'includes/infrastructure/wordpress/class-native-resource-repository.php',
			'includes/infrastructure/wordpress/class-native-resource-allocation-repository.php',
			'includes/infrastructure/wordpress/class-native-reservation-repository.php',
			'includes/infrastructure/wordpress/class-native-reservation-contact-repository.php',
			'includes/infrastructure/wordpress/class-native-reservation-link-repository.php',
			'includes/infrastructure/wordpress/class-native-reservation-meta-repository.php',
			'includes/infrastructure/wordpress/class-native-mail-log-repository.php',
			'includes/infrastructure/wordpress/class-native-customer-repository.php',
			'includes/infrastructure/wordpress/class-native-phase-repository.php',
			'includes/infrastructure/wordpress/class-native-service-definition-repository.php',
			'includes/infrastructure/wordpress/class-native-availability-repository.php',
			'includes/application/occupancy/class-atomic-allocation-service.php',
			'includes/application/reservations/class-create-reservation-service.php',
			'includes/application/reservations/class-cancel-reservation-service.php',
			'includes/application/reservations/class-reschedule-reservation-service.php',
			'includes/application/services/class-create-reservation-from-definition-service.php',
			'includes/application/services/class-delete-service-definition-service.php',
			'includes/application/availability/class-day-snapshot-repositories.php',
			'includes/application/availability/class-slot-finder-service.php',
			'includes/application/calendar/class-calendar-projection-service.php',
			'includes/application/calendar/class-calendar-detail-service.php',
			'includes/admin/calendar/class-calendar-ui-state.php',
			'includes/admin/calendar/class-default-calendar-presenter.php',
			'includes/admin/calendar/class-calendar-renderer.php',
			'includes/public/calendar/class-calendar-ui-mount.php',
			'includes/public/calendar/class-scoped-projection-provider.php',
			'includes/admin/calendar/class-calendar-admin-controller.php',
			'includes/admin/availability/class-availability-input.php',
			'includes/admin/availability/class-availability-month-summary.php',
			'includes/admin/availability/class-availability-renderer.php',
			'includes/public/availability/class-availability-ui-mount.php',
			'includes/infrastructure/wordpress/class-installer.php',
			'includes/infrastructure/wordpress/class-native-service-factory.php',
			'includes/infrastructure/wordpress/class-privacy-tools.php',
			'includes/public/class-result.php',
			'includes/public/class-payload.php',
			'includes/public/class-resources-api.php',
			'includes/public/class-availability-api.php',
			'includes/public/class-service-definitions-api.php',
			'includes/public/class-reservations-api.php',
			'includes/public/class-calendar-api.php',
			'includes/public/class-module-registry.php',
			'includes/public/class-admin-shell.php',
			'includes/public/class-calendar-ui-api.php',
			'includes/public/class-availability-ui-api.php',
			'includes/public/class-booking-form-api.php',
			'includes/public/class-customers-api.php',
			'includes/public/class-public-api.php',
			'includes/frontend/class-form-settings.php',
			'includes/frontend/class-company-details.php',
			'includes/frontend/class-booking-form.php',
			'includes/frontend/class-booking-search.php',
			'includes/frontend/class-booking-mailer.php',
			'includes/simple/class-simple-module.php',
			'includes/simple/class-simple-calendar-presenter.php',
			'includes/admin/mail-log/class-mail-log-screen.php',
			'includes/admin/customers/class-customers-screen.php',
			'includes/simple/class-simple-admin.php',
		);

		foreach ( $files as $file ) {
			require_once CNWSBOOKING_PLUGIN_DIR . $file;
		}
	}

	/** Build the native schema installer for the active site prefix. */
	private static function installer() {
		global $wpdb;

		return new \CNWSBooking\Infrastructure\WordPress\Installer( $wpdb );
	}

	/** Build the lazy, read-only Calendar preview controller. */
	private static function calendar_admin() {
		if ( null === self::$calendar_admin ) {
			self::$calendar_admin = new \CNWSBooking\Admin\Calendar\CalendarAdminController();
		}

		return self::$calendar_admin;
	}
}
