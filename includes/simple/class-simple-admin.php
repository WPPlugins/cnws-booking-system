<?php
/** Admin screens of the simple booking module. @package CNWSBooking */

namespace CNWSBooking\Simple;

use DateTimeInterface;
use DateTimeImmutable;
use CNWSBooking\Admin\Customers\CustomersScreen;
use CNWSBooking\Admin\MailLog\MailLogScreen;
use CNWSBooking\Frontend\CompanyDetails;
use CNWSBooking\Frontend\FormSettings;
use CNWSBooking\Infrastructure\WordPress\DataRemoval;
use CNWSBooking\Infrastructure\WordPress\NativeMailLogRepository;
use CNWSBooking\PublicApi\Result;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The top-level Booking menu: Calendar, Customers, the modules' pages and Setup (services, opening hours, settings,
 * email log). Booking is its own product area like Hotel, so it does not use the shared CN WebStyle menu.
 */
final class SimpleAdmin {
	public const SETUP_PAGE     = 'cnwsbooking-online';
	public const BOOKINGS_PAGE  = 'cnwsbooking-bookings';
	public const CUSTOMERS_PAGE = 'cnwsbooking-customers';
	public const NOTICE         = 'cnwsbooking_notice';
	private const ACTIONS       = array( 'save_service', 'delete_service', 'save_settings', 'save_calendar', 'save_company', 'save_data', 'cancel', 'reschedule' );
	private const PRODUCTS_URL  = 'https://web-style.dk/vare-kategori/plugin/bookingsystem/';
	private const ABOUT_URL     = 'https://web-style.dk/bookingsystem/';

	/** @var SimpleModule */ private $module;
	/** @var NativeMailLogRepository */ private $log_repository;
	/** @var CustomersScreen|null */ private $customers;
	/** @var string */ private $setup_hook     = '';
	/** @var string */ private $customers_hook = '';

	/** The mail log and the customer cards are Core's own records; the page only shows them as tabs. */
	public function __construct( SimpleModule $module, NativeMailLogRepository $log_repository, ?CustomersScreen $customers = null ) {
		$this->module         = $module;
		$this->log_repository = $log_repository;
		$this->customers      = $customers;
	}

	/** Register the shared screens and the admin hooks; nothing runs outside the admin. */
	public function register(): void {
		$api = $this->module->api();
		$api->availability_ui()->register_availability(
			array(
				'module_id'       => SimpleModule::MODULE_ID,
				'page_slug'       => self::SETUP_PAGE,
				'capability'      => SimpleModule::CAPABILITY,
				'scope'           => SimpleModule::SCOPE,
				'base_args'       => array( 'tab' => 'hours' ),
				'resource_groups' => array(
					'calendar' => array(
						'label' => static function (): string {
											return __( 'Calendar', 'cnws-booking-system' ); },
						'types' => array( SimpleModule::RESOURCE_TYPE ),
					),
				),
				'on_duty_group'   => 'calendar',
			)
		);
		$api->ui()->register_calendar(
			array(
				'module_id'          => SimpleModule::MODULE_ID,
				'page_slug'          => self::BOOKINGS_PAGE,
				'capability'         => SimpleModule::CAPABILITY,
				'availability_scope' => SimpleModule::SCOPE,
				'resource_types'     => array( SimpleModule::RESOURCE_TYPE ),
				'presenter'          => new SimpleCalendarPresenter( array( $this, 'drawer_actions' ) ),
			)
		);
		// The menu and its first pages come before the modules' pages (priority 10); Setup comes after them.
		add_action( 'admin_menu', array( $this, 'register_menu' ), 5 );
		add_action( 'admin_menu', array( $this, 'register_setup_menu' ), 20 );
		add_action( 'admin_init', array( $this, 'redirect_old_customers_tab' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_cnwsbooking_simple_' . $action, array( $this, 'handle_' . $action ) );
		}
		add_action( 'wp_ajax_cnwsbooking_simple_preflight', array( $this, 'ajax_preflight' ) );
		if ( null !== $this->customers ) {
			$this->customers->register();
		}
	}

	/**
	 * Put the pages in the Booking navigation. The simple calendar, services and opening hours step aside when a
	 * module such as Treatments runs the business, unless simple services are in use as well.
	 */
	private function register_navigation(): void {
		$ui     = $this->module->api()->ui();
		$module = $this->module;
		$in_use = static function () use ( $module ): bool {
			return ! empty( $module->all_services() );
		};
		$api    = $this->module->api();
		// Beside a module's own services, such as Booking Pro's, the simple ones are named apart so the menu has no twins.
		$name  = static function () use ( $api ): string {
			return array() !== array_diff( $api->booking_form()->provider_ids(), array( SimpleModule::MODULE_ID ) ) ? __( 'Simple services', 'cnws-booking-system' ) : __( 'Services', 'cnws-booking-system' );
		};
		$items = array(
			array( 'simple_calendar', 'calendar', $name, self::BOOKINGS_PAGE, array(), 50, true ),
			array( 'customers', 'customers', __( 'Customers', 'cnws-booking-system' ), self::CUSTOMERS_PAGE, array(), 10, false ),
			array( 'simple_services', 'catalog', $name, self::SETUP_PAGE, array( 'tab' => 'services' ), 50, true ),
			// Under Opening hours the simple calendar has its own tab, beside the modules' own.
			array( 'simple_hours', 'settings', $name, self::SETUP_PAGE, array( 'tab' => 'hours' ), 40, true ),
			array( 'form_settings', 'settings', __( 'Booking form', 'cnws-booking-system' ), self::SETUP_PAGE, array( 'tab' => 'settings' ), 10, false ),
			array( 'company', 'settings', __( 'Company details', 'cnws-booking-system' ), self::SETUP_PAGE, array( 'tab' => 'company' ), 5, false ),
			array( 'mail_log', 'settings', __( 'Email log', 'cnws-booking-system' ), self::SETUP_PAGE, array( 'tab' => 'log' ), 90, false ),
			array( 'data', 'settings', __( 'Data', 'cnws-booking-system' ), self::SETUP_PAGE, array( 'tab' => 'data' ), 95, false ),
		);
		$groups = array(
			'simple_hours'  => 'booking',
			'form_settings' => 'online',
			'company'       => 'business',
			'mail_log'      => 'mails',
			'data'          => 'system',
		);
		foreach ( $items as $item ) {
			$ui->register_navigation(
				array(
					'module_id' => SimpleModule::MODULE_ID,
					'key'       => $item[0],
					'area'      => $item[1],
					'group'     => $groups[ $item[0] ] ?? '',
					'label'     => $item[2],
					'page'      => $item[3],
					'args'      => $item[4],
					'position'  => $item[5],
					'fallback'  => $item[6],
					'in_use'    => $item[6] ? $in_use : null,
					'section'   => 'simple_hours' === $item[0] ? 'hours' : '',
				)
			);
		}
	}

	/** The pages below the Booking menu; the shell hides them from the WordPress menu. */
	public function register_menu(): void {
		$this->register_navigation();
		$parent        = $this->module->api()->ui()->menu_parent();
		$bookings_hook = (string) add_submenu_page( $parent, __( 'Calendar', 'cnws-booking-system' ), __( 'Calendar', 'cnws-booking-system' ), SimpleModule::CAPABILITY, self::BOOKINGS_PAGE, array( $this, 'render_bookings' ) );
		$mount         = $this->module->api()->ui()->mount( SimpleModule::MODULE_ID );
		if ( null !== $mount ) {
			$mount->set_page_hook( $bookings_hook );
		}
		if ( null !== $this->customers ) {
			$this->customers_hook = (string) add_submenu_page( $parent, __( 'Customers', 'cnws-booking-system' ), __( 'Customers', 'cnws-booking-system' ), SimpleModule::CAPABILITY, self::CUSTOMERS_PAGE, array( $this, 'render_customers' ) );
		}
	}

	public function register_setup_menu(): void {
		$this->setup_hook = (string) add_submenu_page( $this->module->api()->ui()->menu_parent(), __( 'Setup', 'cnws-booking-system' ), __( 'Setup', 'cnws-booking-system' ), SimpleModule::CAPABILITY, self::SETUP_PAGE, array( $this, 'render_setup' ) );
		$availability     = $this->module->api()->availability_ui()->mount( SimpleModule::MODULE_ID );
		if ( null !== $availability ) {
			$availability->set_page_hook( $this->setup_hook );
		}
	}

	/** Customers used to be a tab of Setup; links to it open the Customers page. */
	public function redirect_old_customers_tab(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
		if ( ! isset( $_GET['page'], $_GET['tab'] ) || self::SETUP_PAGE !== sanitize_key( wp_unslash( $_GET['page'] ) ) || 'customers' !== sanitize_key( wp_unslash( $_GET['tab'] ) ) ) {
			return;
		}
		$args = array( 'page' => self::CUSTOMERS_PAGE );
		foreach ( array( 'customer', 'customer_search', CustomersScreen::NOTICE ) as $key ) {
			if ( isset( $_GET[ $key ] ) ) {
				$args[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public function render_customers(): void {
		if ( null === $this->customers || ! current_user_can( SimpleModule::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'cnws-booking-system' ) );
		}
		echo '<div class="wrap cnwsbooking-admin">' . $this->module->api()->ui()->render_navigation( 'customers' ) . '<h1 class="screen-reader-text">' . esc_html__( 'Customers', 'cnws-booking-system' ) . '</h1>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The shell escapes its markup.
		$this->customers->render( add_query_arg( 'page', self::CUSTOMERS_PAGE, admin_url( 'admin.php' ) ) );
		echo '</div>';
	}

	public function enqueue_assets( string $hook_suffix ): void {
		if ( in_array( $hook_suffix, array_filter( array( $this->setup_hook, $this->customers_hook ) ), true ) ) {
			wp_enqueue_style( 'cnwsbooking-admin-booking', plugins_url( 'assets/css/admin-booking.css', CNWSBOOKING_PLUGIN_FILE ), array(), cnwsbooking_asset_version( 'assets/css/admin-booking.css' ) );
			wp_enqueue_style( 'wp-color-picker' );
			wp_enqueue_script( 'cnwsbooking-admin-booking', plugins_url( 'assets/js/admin-booking.js', CNWSBOOKING_PLUGIN_FILE ), array( 'wp-color-picker' ), cnwsbooking_asset_version( 'assets/js/admin-booking.js' ), true );
		}
	}

	public function render_bookings(): void {
		$mount = $this->module->api()->ui()->mount( SimpleModule::MODULE_ID );
		if ( null === $mount || ! current_user_can( SimpleModule::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'cnws-booking-system' ) );
		}
		echo '<div class="wrap cnwsbooking-shell-wrap">' . $this->module->api()->ui()->render_navigation( 'simple_calendar' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The shell escapes its markup.
		$this->notice();
		$mount->render_page();
	}

	public function render_setup(): void {
		if ( ! current_user_can( SimpleModule::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'cnws-booking-system' ) );
		}
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'services'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab choice.
		$tabs = array(
			'services' => array( 'simple_services', __( 'Services', 'cnws-booking-system' ) ),
			'hours'    => array( 'simple_hours', __( 'Opening hours', 'cnws-booking-system' ) ),
			'settings' => array( 'form_settings', __( 'Booking form', 'cnws-booking-system' ) ),
			'company'  => array( 'company', __( 'Company details', 'cnws-booking-system' ) ),
			'log'      => array( 'mail_log', __( 'Email log', 'cnws-booking-system' ) ),
			'data'     => array( 'data', __( 'Data', 'cnws-booking-system' ) ),
		);
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'services';
		echo '<div class="wrap cnwsbooking-admin">' . $this->module->api()->ui()->render_navigation( $tabs[ $tab ][0] ) . '<h1 class="screen-reader-text">' . esc_html( $tabs[ $tab ][1] ) . '</h1>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The shell escapes its markup.
		$this->notice();
		if ( 'services' === $tab ) {
			$this->standing_aside_notice();
		}
		echo '<div class="cnwsbooking-admin-layout"><div class="cnwsbooking-admin-main">';
		if ( 'hours' === $tab ) {
			$this->render_hours();
		} elseif ( 'settings' === $tab ) {
			$this->render_settings();
		} elseif ( 'company' === $tab ) {
			$this->render_company();
		} elseif ( 'data' === $tab ) {
			$this->render_data();
		} elseif ( 'log' === $tab ) {
			( new MailLogScreen( $this->log_repository ) )->render( $this->url( array( 'tab' => 'log' ) ) );
		} else {
			$this->render_services();
		}
		echo '</div>';
		if ( ! in_array( $tab, array( 'log', 'company', 'data' ), true ) ) {
			$this->render_upsell();
		}
		echo '</div></div>';
	}

	private function render_services(): void {
		$services = $this->module->all_services();
		$editing  = isset( $_GET['service'] ) ? absint( wp_unslash( $_GET['service'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only selection.
		$current  = array(
			'definition_id'    => 0,
			'name'             => '',
			'duration_minutes' => 60,
			'description'      => '',
			'category'         => '',
			'active'           => true,
		);
		foreach ( $services as $service ) {
			$current = $service['definition_id'] === $editing ? $service : $current;
		}
		echo '<p>' . esc_html__( 'Customers choose a service, a free time and enter their contact details. Place the booking form on a page with the block “Booking form” or the shortcode [cnwsbooking_form].', 'cnws-booking-system' ) . '</p>';
		$this->render_calendar_card();
		if ( ! empty( $services ) ) {
			echo '<table class="widefat striped cnwsbooking-admin-table"><thead><tr><th>' . esc_html__( 'Service', 'cnws-booking-system' ) . '</th><th>' . esc_html__( 'Duration', 'cnws-booking-system' ) . '</th><th>' . esc_html__( 'Status', 'cnws-booking-system' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Actions', 'cnws-booking-system' ) . '</span></th></tr></thead><tbody>';
			foreach ( $services as $service ) {
				echo '<tr><td>' . ( '' !== $service['category'] ? '<span class="cnwsbooking-service-category">' . esc_html( $service['category'] ) . ' ›</span> ' : '' ) . '<strong>' . esc_html( $service['name'] ) . '</strong>' . ( '' !== $service['description'] ? '<br><span class="description">' . esc_html( $service['description'] ) . '</span>' : '' ) . '</td>';
				/* translators: %d: duration in minutes. */
				echo '<td>' . esc_html( sprintf( __( '%d min', 'cnws-booking-system' ), $service['duration_minutes'] ) ) . '</td>';
				echo '<td>' . esc_html( $service['active'] ? __( 'Bookable online', 'cnws-booking-system' ) : __( 'Hidden', 'cnws-booking-system' ) ) . '</td><td class="cnwsbooking-admin-row-actions">';
				echo '<a class="button button-small" href="' . esc_url( $this->url( array( 'service' => $service['definition_id'] ) ) ) . '">' . esc_html__( 'Edit', 'cnws-booking-system' ) . '</a> ';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-cnwsbooking-confirm="' . esc_attr__( 'Delete this service? A service with bookings is hidden instead.', 'cnws-booking-system' ) . '">';
				$this->hidden_action( 'delete_service' );
				echo '<input type="hidden" name="definition_id" value="' . esc_attr( (string) $service['definition_id'] ) . '"><button type="submit" class="button button-small button-link-delete">' . esc_html__( 'Delete', 'cnws-booking-system' ) . '</button></form></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '<h2>' . esc_html( $current['definition_id'] > 0 ? __( 'Edit service', 'cnws-booking-system' ) : __( 'New service', 'cnws-booking-system' ) ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden_action( 'save_service' );
		echo '<input type="hidden" name="definition_id" value="' . esc_attr( (string) $current['definition_id'] ) . '"><table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="cnwsbooking-service-name">' . esc_html__( 'Name', 'cnws-booking-system' ) . '</label></th><td><input id="cnwsbooking-service-name" class="regular-text" name="name" maxlength="191" required value="' . esc_attr( $current['name'] ) . '"></td></tr>';
		$categories = array_values( array_unique( array_filter( array_column( $services, 'category' ) ) ) );
		echo '<tr><th scope="row"><label for="cnwsbooking-service-category">' . esc_html__( 'Category', 'cnws-booking-system' ) . '</label></th><td><input id="cnwsbooking-service-category" class="regular-text" name="category" maxlength="100" list="cnwsbooking-service-categories" value="' . esc_attr( $current['category'] ) . '"><datalist id="cnwsbooking-service-categories">';
		foreach ( $categories as $category ) {
			echo '<option value="' . esc_attr( $category ) . '">';
		}
		echo '</datalist><p class="description">' . esc_html__( 'Optional. The booking form groups services under their category, for example Haircut › with wash, without wash.', 'cnws-booking-system' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="cnwsbooking-service-duration">' . esc_html__( 'Duration (minutes)', 'cnws-booking-system' ) . '</label></th><td><input id="cnwsbooking-service-duration" type="number" min="5" max="720" step="5" name="duration_minutes" required value="' . esc_attr( (string) $current['duration_minutes'] ) . '"></td></tr>';
		echo '<tr><th scope="row"><label for="cnwsbooking-service-description">' . esc_html__( 'Short description', 'cnws-booking-system' ) . '</label></th><td><textarea id="cnwsbooking-service-description" class="large-text" rows="2" name="description" maxlength="500">' . esc_textarea( $current['description'] ) . '</textarea></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Online', 'cnws-booking-system' ) . '</th><td><label><input type="checkbox" name="active" value="1" ' . checked( $current['active'], true, false ) . '> ' . esc_html__( 'Customers can book this service', 'cnws-booking-system' ) . '</label></td></tr>';
		echo '</table><p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Save service', 'cnws-booking-system' ) . '</button>';
		if ( $current['definition_id'] > 0 ) {
			echo ' <a class="button" href="' . esc_url( $this->url() ) . '">' . esc_html__( 'Cancel', 'cnws-booking-system' ) . '</a>';
		}
		echo '</p></form>';
	}

	private function render_hours(): void {
		if ( null === $this->module->resource() ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Create your first service, then set the opening hours.', 'cnws-booking-system' ) . '</p></div>';
			return;
		}
		echo '<p>' . esc_html__( 'Customers can only book inside the opening hours. Use Periods for holidays and changed hours, and Exceptions to block single days or hours.', 'cnws-booking-system' ) . '</p>';
		$mount = $this->module->api()->availability_ui()->mount( SimpleModule::MODULE_ID );
		echo null === $mount ? '' : $mount->render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The shared renderer escapes its output.
	}

	/** The simple calendar the services are booked in: its name, how many fit at once and the largest party online. */
	private function render_calendar_card(): void {
		$resource = $this->module->resource();
		$state    = SimpleModule::state();
		echo '<section class="cnwsbooking-card"><h2>' . esc_html__( 'Calendar', 'cnws-booking-system' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden_action( 'save_calendar' );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="cnwsbooking-calendar-name">' . esc_html__( 'Name', 'cnws-booking-system' ) . '</label></th><td><input id="cnwsbooking-calendar-name" class="regular-text" name="calendar_name" maxlength="191" value="' . esc_attr( null === $resource ? __( 'Calendar', 'cnws-booking-system' ) : (string) $resource['name'] ) . '"></td></tr>';
		echo '<tr><th scope="row"><label for="cnwsbooking-capacity">' . esc_html__( 'Bookings at the same time', 'cnws-booking-system' ) . '</label></th><td><input id="cnwsbooking-capacity" type="number" min="1" max="9999" name="capacity" value="' . esc_attr( (string) ( null === $resource ? 1 : (int) $resource['capacity'] ) ) . '"><p class="description">' . esc_html__( 'Keep 1 for one practitioner. A restaurant can enter its number of tables: each booking takes one table, and a time closes when all are booked.', 'cnws-booking-system' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="cnwsbooking-max-party">' . esc_html__( 'Largest party online', 'cnws-booking-system' ) . '</label></th><td><input id="cnwsbooking-max-party" type="number" min="1" max="' . esc_attr( (string) SimpleModule::MAX_PARTY ) . '" name="max_party" value="' . esc_attr( (string) $state['max_party'] ) . '"><p class="description">' . esc_html__( 'Asked only when more than one booking fits at the same time. The number of people is shown with the booking.', 'cnws-booking-system' ) . '</p></td></tr>';
		echo '</table><p><button type="submit" class="button">' . esc_html__( 'Save calendar', 'cnws-booking-system' ) . '</button></p></form></section>';
	}

	/**
	 * The booking form on the website, in cards: the booking page, the codes to place, the business's emails and, when
	 * no module designs the form, its two colours. A module adds its own codes with cnwsbooking_form_codes, takes over
	 * the colours with cnwsbooking_form_design_url and the payment with cnwsbooking_payment_settings_url.
	 */
	private function render_settings(): void {
		$settings   = FormSettings::get();
		$design_url = (string) apply_filters( 'cnwsbooking_form_design_url', '' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="cnwsbooking-cards">';
		$this->hidden_action( 'save_settings' );
		$found = FormSettings::find_booking_page();
		echo '<section class="cnwsbooking-card"><h2>' . esc_html__( 'Booking page', 'cnws-booking-system' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'The page with the booking form. The search bar sends visitors there. Found automatically: the first page with the Booking form block or shortcode.', 'cnws-booking-system' ) . '</p><p>';
		echo wp_dropdown_pages( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress escapes the page list.
			array(
				'name'              => 'booking_page',
				'id'                => 'cnwsbooking-booking-page',
				'selected'          => (int) $settings['booking_page'],
				'show_option_none'  => esc_html__( 'Find automatically', 'cnws-booking-system' ),
				'option_none_value' => '0',
				'echo'              => 0,
			)
		);
		/* translators: %s: page title. */
		echo '</p><p class="description">' . esc_html( $found > 0 ? sprintf( __( 'Found automatically: %s', 'cnws-booking-system' ), get_the_title( $found ) ) : __( 'No page with the booking form yet.', 'cnws-booking-system' ) ) . '</p></section>';
		$codes = array(
			array( __( 'Booking form', 'cnws-booking-system' ), '[cnwsbooking_form]' ),
			array( __( 'Search bar', 'cnws-booking-system' ), '[cnwsbooking_search]' ),
		);
		/**
		 * Filters the codes listed under On your website, such as one booking form per trade.
		 *
		 * @param array[] $codes Each a label and a shortcode.
		 */
		$codes = (array) apply_filters( 'cnwsbooking_form_codes', $codes );
		echo '<section class="cnwsbooking-card"><h2>' . esc_html__( 'On your website', 'cnws-booking-system' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Edit a page, add a Shortcode block and paste a code. The search bar opens the form below it when the page has no form of its own.', 'cnws-booking-system' ) . '</p>';
		echo '<table class="widefat striped cnwsbooking-codes"><tbody>';
		foreach ( $codes as $code ) {
			if ( is_array( $code ) && isset( $code[0], $code[1] ) ) {
				echo '<tr><th scope="row">' . esc_html( (string) $code[0] ) . '</th><td><code>' . esc_html( (string) $code[1] ) . '</code></td></tr>';
			}
		}
		echo '</tbody></table></section>';
		echo '<section class="cnwsbooking-card"><h2>' . esc_html__( 'Emails to the business', 'cnws-booking-system' ) . '</h2>';
		echo '<p><label for="cnwsbooking-email">' . esc_html__( 'Email for new bookings', 'cnws-booking-system' ) . '</label><br><input id="cnwsbooking-email" type="email" class="regular-text" name="notification_email" value="' . esc_attr( $settings['notification_email'] ) . '" placeholder="' . esc_attr( (string) get_option( 'admin_email', '' ) ) . '"></p><p class="description">' . esc_html__( 'Leave empty to use the site administrator email.', 'cnws-booking-system' ) . '</p>';
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Emails to the business', 'cnws-booking-system' ) . '</legend>';
		echo '<input type="hidden" name="business_new_mail" value="0"><label><input type="checkbox" name="business_new_mail" value="1" ' . checked( (bool) $settings['business_new_mail'], true, false ) . '> ' . esc_html__( 'New online bookings', 'cnws-booking-system' ) . '</label><br>';
		echo '<input type="hidden" name="business_change_mail" value="0"><label><input type="checkbox" name="business_change_mail" value="1" ' . checked( (bool) $settings['business_change_mail'], true, false ) . '> ' . esc_html__( 'Moved and cancelled bookings', 'cnws-booking-system' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Customers always get their emails. Emails the business does not receive are still kept in the Email log.', 'cnws-booking-system' ) . '</p></fieldset></section>';
		echo '<section class="cnwsbooking-card"><h2>' . esc_html__( 'Colours', 'cnws-booking-system' ) . '</h2>';
		if ( '' !== $design_url ) {
			echo '<p>' . esc_html__( 'The colours and the layout of the form are set under Form design.', 'cnws-booking-system' ) . ' <a href="' . esc_url( $design_url ) . '">' . esc_html__( 'Open Form design', 'cnws-booking-system' ) . '</a></p>';
		} else {
			echo '<p><label for="cnwsbooking-primary">' . esc_html__( 'Primary colour', 'cnws-booking-system' ) . '</label><br><input id="cnwsbooking-primary" class="cnwsbooking-color" name="primary_color" value="' . esc_attr( $settings['primary_color'] ) . '" data-default-color="' . esc_attr( FormSettings::defaults()['primary_color'] ) . '"></p>';
			echo '<p><label for="cnwsbooking-accent">' . esc_html__( 'Accent colour', 'cnws-booking-system' ) . '</label><br><input id="cnwsbooking-accent" class="cnwsbooking-color" name="accent_color" value="' . esc_attr( $settings['accent_color'] ) . '" data-default-color="' . esc_attr( FormSettings::defaults()['accent_color'] ) . '"></p>';
		}
		echo '</section>';
		if ( '' === (string) apply_filters( 'cnwsbooking_payment_settings_url', '' ) ) {
			echo '<section class="cnwsbooking-card"><h2>' . esc_html__( 'Payment', 'cnws-booking-system' ) . '</h2><p>' . esc_html__( 'Customers pay on arrival. Mark a booking as settled in Bookings.', 'cnws-booking-system' ) . '</p></section>';
		}
		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Save settings', 'cnws-booking-system' ) . '</button></p></form>';
	}

	/** The business's own details for the signature of emails and for the modules' documents. */
	private function render_company(): void {
		$details = CompanyDetails::get();
		$fields  = array(
			'name'         => array( __( 'Company name', 'cnws-booking-system' ), 'text', 'organization', (string) get_bloginfo( 'name' ) ),
			'address'      => array( __( 'Address', 'cnws-booking-system' ), 'text', 'street-address', '' ),
			'postcode'     => array( __( 'Postcode', 'cnws-booking-system' ), 'text', 'postal-code', '' ),
			'city'         => array( __( 'City', 'cnws-booking-system' ), 'text', 'address-level2', '' ),
			'country'      => array( __( 'Country', 'cnws-booking-system' ), 'text', 'country-name', '' ),
			'vat_number'   => array( __( 'Company reg. no. (VAT)', 'cnws-booking-system' ), 'text', 'off', '' ),
			'phone'        => array( __( 'Phone', 'cnws-booking-system' ), 'tel', 'tel', '' ),
			'email'        => array( __( 'Email', 'cnws-booking-system' ), 'email', 'email', '' ),
			'website'      => array( __( 'Website', 'cnws-booking-system' ), 'text', 'url', home_url( '/' ) ),
			'bank_account' => array( __( 'Bank account', 'cnws-booking-system' ), 'text', 'off', '' ),
		);
		echo '<p>' . esc_html__( 'These details sign every booking email, and add-on modules can use them on their documents. Leave a field empty to leave it out.', 'cnws-booking-system' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden_action( 'save_company' );
		echo '<table class="form-table" role="presentation">';
		foreach ( $fields as $key => $field ) {
			$id = 'cnwsbooking-company-' . str_replace( '_', '-', $key );
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $field[0] ) . '</label></th><td><input id="' . esc_attr( $id ) . '" class="regular-text" type="' . esc_attr( $field[1] ) . '" name="' . esc_attr( $key ) . '" autocomplete="' . esc_attr( $field[2] ) . '" value="' . esc_attr( $details[ $key ] ) . '" placeholder="' . esc_attr( $field[3] ) . '">';
			if ( 'name' === $key ) {
				echo '<p class="description">' . esc_html__( 'Leave empty to use the site title.', 'cnws-booking-system' ) . '</p>';
			} elseif ( 'bank_account' === $key ) {
				echo '<p class="description">' . esc_html__( 'Only used on documents that ask for payment, not in booking emails.', 'cnws-booking-system' ) . '</p>';
			}
			echo '</td></tr>';
		}
		echo '</table><h2>' . esc_html__( 'Signature in emails', 'cnws-booking-system' ) . '</h2><pre class="cnwsbooking-company-preview">' . esc_html( "--\n" . implode( "\n", CompanyDetails::lines() ) ) . '</pre>';
		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Save company details', 'cnws-booking-system' ) . '</button></p></form>';
	}

	/** Whether deleting a plugin also deletes its data: Core's choice and every module's, in one place. */
	private function render_data(): void {
		echo '<p>' . esc_html__( 'Choose for each plugin whether its data is deleted when you delete the plugin under Plugins. All are off by default, so the data stays if you delete a plugin and install it again. Deactivating a plugin never deletes anything.', 'cnws-booking-system' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden_action( 'save_data' );
		echo '<table class="form-table" role="presentation">';
		foreach ( DataRemoval::choices() as $key => $choice ) {
			$id = 'cnwsbooking-data-' . $key;
			echo '<tr><th scope="row">' . esc_html__( 'When the plugin is deleted', 'cnws-booking-system' ) . '</th><td><label for="' . esc_attr( $id ) . '"><input id="' . esc_attr( $id ) . '" type="checkbox" name="delete_on_uninstall[]" value="' . esc_attr( $key ) . '"' . checked( DataRemoval::chosen( $choice['option'] ), true, false ) . '> ' . esc_html( $choice['label'] ) . '</label>';
			echo '' !== $choice['description'] ? '<p class="description">' . esc_html( $choice['description'] ) . '</p>' : '';
			echo '</td></tr>';
		}
		echo '</table><p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Save settings', 'cnws-booking-system' ) . '</button></p></form>';
	}

	/** One box about the paid modules beside Services and Opening hours, only on this page. */
	private function render_upsell(): void {
		// A site that already runs a paid module does not need to hear about them.
		if ( array() !== array_diff( $this->module->api()->booking_form()->provider_ids(), array( SimpleModule::MODULE_ID ) ) ) {
			return;
		}
		$new_tab  = '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'cnws-booking-system' ) . '</span>';
		$features = array(
			__( 'Built-in till with MobilePay, invoice, cash and day closing', 'cnws-booking-system' ),
			__( 'Staff customers can choose, each with their own calendar', 'cnws-booking-system' ),
			__( 'Customer cards with visits, notes and sales', 'cnws-booking-system' ),
			__( 'Deposits and online payment when customers book', 'cnws-booking-system' ),
			__( 'Rooms, equipment and competencies', 'cnws-booking-system' ),
			__( 'Add-on: court booking for tennis and padel', 'cnws-booking-system' ),
		);
		echo '<aside class="cnwsbooking-admin-upsell" aria-labelledby="cnwsbooking-upsell-title"><p class="cnwsbooking-admin-upsell__eyebrow">' . esc_html__( 'Booking Pro', 'cnws-booking-system' ) . '</p>';
		echo '<h2 id="cnwsbooking-upsell-title">' . esc_html__( 'Bookings and till in one place', 'cnws-booking-system' ) . '</h2>';
		echo '<p>' . esc_html__( 'Let customers choose their favourite, take payment at the till and keep every customer\'s history together.', 'cnws-booking-system' ) . '</p><ul>';
		foreach ( $features as $feature ) {
			echo '<li>' . esc_html( $feature ) . '</li>';
		}
		echo '</ul><p class="cnwsbooking-admin-upsell__trial"><strong>' . esc_html__( 'Try it free for 14 days', 'cnws-booking-system' ) . '</strong> ' . esc_html__( 'Your services and bookings carry over, so there is nothing to set up again.', 'cnws-booking-system' ) . '</p>';
		echo '<p class="cnwsbooking-admin-upsell__actions"><a class="cnwsbooking-admin-upsell__primary" href="' . esc_url( self::PRODUCTS_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Start your free trial', 'cnws-booking-system' ) . $new_tab . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $new_tab is escaped above.
		echo '<a class="cnwsbooking-admin-upsell__secondary" href="' . esc_url( self::ABOUT_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Read more', 'cnws-booking-system' ) . $new_tab . '</a></p></aside>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $new_tab is escaped above.
	}

	/** Explain when a paid module's services fill the booking form instead of this calendar. */
	private function standing_aside_notice(): void {
		$form = $this->module->api()->booking_form();
		if ( count( $form->provider_ids() ) > 1 && ! $form->is_shown( SimpleModule::MODULE_ID ) && ! empty( $form->catalog() ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Another booking module now provides the services on the booking form. The services below are kept but not shown to customers.', 'cnws-booking-system' ) . '</p></div>';
		}
	}

	/** Cancel and move commands for the Bookings drawer. */
	public function drawer_actions( array $detail ): array {
		$id     = (int) ( $detail['reservation_id'] ?? $detail['id'] ?? 0 );
		$status = (string) ( $detail['status'] ?? '' );
		$start  = $detail['starts_at'] ?? null;
		if ( $id < 1 || ! in_array( $status, array( 'pending', 'confirmed' ), true ) ) {
			return array();
		}
		$start = $start instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface( $start ) : new DateTimeImmutable( (string) $start );
		$start = $start->setTimezone( wp_timezone() );
		$nonce = wp_create_nonce( 'cnwsbooking_simple_booking' );

		return array(
			array(
				'kind'             => 'reschedule',
				'label'            => __( 'Move booking', 'cnws-booking-system' ),
				'post_action'      => 'cnwsbooking_simple_reschedule',
				'preflight_action' => 'cnwsbooking_simple_preflight',
				'nonce'            => $nonce,
				'fields'           => array( 'reservation_id' => $id ),
				'date'             => $start->format( 'Y-m-d' ),
				'time'             => $start->format( 'H:i' ),
				'submit'           => __( 'Move', 'cnws-booking-system' ),
				'texts'            => array(
					'date'     => __( 'New date', 'cnws-booking-system' ),
					'time'     => __( 'New time', 'cnws-booking-system' ),
					'checking' => __( 'Checking the time…', 'cnws-booking-system' ),
					'choose'   => __( 'Choose a new date or time.', 'cnws-booking-system' ),
					'error'    => __( 'The time could not be checked.', 'cnws-booking-system' ),
				),
			),
			array(
				'kind'        => 'post',
				'label'       => __( 'Cancel booking', 'cnws-booking-system' ),
				'post_action' => 'cnwsbooking_simple_cancel',
				'nonce'       => $nonce,
				'fields'      => array( 'reservation_id' => $id ),
				'submit'      => __( 'Cancel booking', 'cnws-booking-system' ),
				'confirm'     => __( 'Cancel this booking? The customer receives an email.', 'cnws-booking-system' ),
			),
		);
	}

	public function ajax_preflight(): void {
		check_ajax_referer( 'cnwsbooking_simple_booking' );
		if ( ! current_user_can( SimpleModule::CAPABILITY ) ) {
			wp_send_json_error(
				array(
					'code'    => 'forbidden',
					'message' => __( 'You are not allowed to change bookings.', 'cnws-booking-system' ),
				),
				403
			);
		}
		$id     = isset( $_POST['reservation_id'] ) ? absint( wp_unslash( $_POST['reservation_id'] ) ) : 0;
		$result = $this->own_reservation( $id ) ? $this->module->api()->reservations()->preflight_reschedule( $id, $this->posted_start(), array( 'availability_scope' => SimpleModule::SCOPE ) ) : null;
		if ( null !== $result && $result->is_success() ) {
			wp_send_json_success(
				array(
					'code'    => $result->code(),
					'message' => __( 'The time is free.', 'cnws-booking-system' ),
				)
			);
		}
		wp_send_json_error(
			array(
				'code'    => null === $result ? 'reservation_not_found' : $result->code(),
				'message' => null === $result ? __( 'The booking could not be found.', 'cnws-booking-system' ) : __( 'The time is not free.', 'cnws-booking-system' ),
			)
		);
	}

	public function handle_reschedule(): void {
		$this->verify( 'cnwsbooking_simple_booking' );
		$id     = isset( $_POST['reservation_id'] ) ? absint( wp_unslash( $_POST['reservation_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify().
		$result = $this->own_reservation( $id ) ? $this->module->api()->reservations()->reschedule( $id, $this->posted_start(), array( 'availability_scope' => SimpleModule::SCOPE ) ) : null;
		$this->back( null !== $result && $result->is_success() ? 'moved' : 'move_failed', true );
	}

	public function handle_cancel(): void {
		$this->verify( 'cnwsbooking_simple_booking' );
		$id     = isset( $_POST['reservation_id'] ) ? absint( wp_unslash( $_POST['reservation_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify().
		$result = $this->own_reservation( $id ) ? $this->module->api()->reservations()->cancel( $id ) : null;
		$this->back( null !== $result && $result->is_success() ? 'cancelled' : 'cancel_failed', true );
	}

	public function handle_save_service(): void {
		$this->verify( 'cnwsbooking_simple_save_service' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in verify().
		$result = $this->module->save_service(
			array(
				'id'               => isset( $_POST['definition_id'] ) ? absint( wp_unslash( $_POST['definition_id'] ) ) : 0,
				'name'             => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
				'duration_minutes' => isset( $_POST['duration_minutes'] ) ? absint( wp_unslash( $_POST['duration_minutes'] ) ) : 0,
				'description'      => isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['description'] ) ) : '',
				'category'         => isset( $_POST['category'] ) ? sanitize_text_field( wp_unslash( $_POST['category'] ) ) : '',
				'active'           => ! empty( $_POST['active'] ),
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$this->back( $result->is_success() ? 'service_saved' : ( 'invalid_service' === $result->code() ? 'invalid_service' : 'service_failed' ) );
	}

	public function handle_delete_service(): void {
		$this->verify( 'cnwsbooking_simple_delete_service' );
		$id     = isset( $_POST['definition_id'] ) ? absint( wp_unslash( $_POST['definition_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify().
		$result = $this->module->delete_service( $id );
		$this->back( 'service_deleted' === $result->code() ? 'service_deleted' : ( $result->is_success() ? 'service_hidden' : 'service_failed' ) );
	}

	public function handle_save_settings(): void {
		$this->verify( 'cnwsbooking_simple_save_settings' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in verify().
		$current = FormSettings::get();
		// The colours are kept as they are when Form design sets them and the page has no colour fields.
		$post = array(
			'primary_color'        => isset( $_POST['primary_color'] ) ? sanitize_text_field( wp_unslash( $_POST['primary_color'] ) ) : $current['primary_color'],
			'accent_color'         => isset( $_POST['accent_color'] ) ? sanitize_text_field( wp_unslash( $_POST['accent_color'] ) ) : $current['accent_color'],
			'notification_email'   => isset( $_POST['notification_email'] ) ? sanitize_email( wp_unslash( $_POST['notification_email'] ) ) : '',
			'business_new_mail'    => isset( $_POST['business_new_mail'] ) && '1' === sanitize_key( wp_unslash( $_POST['business_new_mail'] ) ),
			'business_change_mail' => isset( $_POST['business_change_mail'] ) && '1' === sanitize_key( wp_unslash( $_POST['business_change_mail'] ) ),
			'booking_page'         => isset( $_POST['booking_page'] ) ? absint( wp_unslash( $_POST['booking_page'] ) ) : 0,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		FormSettings::save( $post );
		$this->back( 'settings_saved', false, array( 'tab' => 'settings' ) );
	}

	/** The simple calendar's name and capacity, saved from the Services page. */
	public function handle_save_calendar(): void {
		$this->verify( 'cnwsbooking_simple_save_calendar' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in verify().
		$name      = isset( $_POST['calendar_name'] ) ? sanitize_text_field( wp_unslash( $_POST['calendar_name'] ) ) : '';
		$capacity  = isset( $_POST['capacity'] ) ? absint( wp_unslash( $_POST['capacity'] ) ) : 1;
		$max_party = isset( $_POST['max_party'] ) ? absint( wp_unslash( $_POST['max_party'] ) ) : 20;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$result = $this->module->save_calendar( $name, $capacity, $max_party );
		$this->back( $result->is_success() ? 'settings_saved' : 'settings_failed', false, array( 'tab' => 'services' ) );
	}

	public function handle_save_company(): void {
		$this->verify( 'cnwsbooking_simple_save_company' );
		$post = array();
		foreach ( array_keys( CompanyDetails::defaults() ) as $key ) {
			$post[ $key ] = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify().
		}
		CompanyDetails::save( $post );
		$this->back( 'company_saved', false, array( 'tab' => 'company' ) );
	}

	public function handle_save_data(): void {
		$this->verify( 'cnwsbooking_simple_save_data' );
		$ticked = isset( $_POST['delete_on_uninstall'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['delete_on_uninstall'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify().
		DataRemoval::save( $ticked );
		$this->back( 'settings_saved', false, array( 'tab' => 'data' ) );
	}


	/** Only this module's bookings may be changed from its screens. */
	private function own_reservation( int $reservation_id ): bool {
		$resource = SimpleModule::state()['resource_id'];
		$detail   = $reservation_id > 0 && $resource > 0 ? $this->module->api()->reservations()->detail( $reservation_id ) : null;
		if ( null === $detail || ! $detail->is_success() ) {
			return false;
		}
		foreach ( (array) ( $detail->data()['resources'] ?? array() ) as $item ) {
			if ( (int) ( $item['id'] ?? $item['resource_id'] ?? 0 ) === $resource ) {
				return true;
			}
		}

		return false;
	}

	private function posted_start(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Callers verify the nonce first.
		$date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '';
		$time = isset( $_POST['time'] ) ? sanitize_text_field( wp_unslash( $_POST['time'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$start = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $date . ' ' . $time, wp_timezone() );

		return false === $start ? '' : $start->format( 'Y-m-d H:i:s' );
	}

	/** Capability first, then the nonce of the form that posted to this handler. */
	private function verify( string $nonce_action ): void {
		if ( ! current_user_can( SimpleModule::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'cnws-booking-system' ), 403 );
		}
		check_admin_referer( $nonce_action );
	}

	private function hidden_action( string $action ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( 'cnwsbooking_simple_' . $action ) . '">';
		wp_nonce_field( 'cnwsbooking_simple_' . $action );
	}

	private function back( string $notice, bool $to_bookings = false, array $args = array() ): void {
		$fallback = $to_bookings ? admin_url( 'admin.php?page=' . self::BOOKINGS_PAGE ) : $this->url( $args );
		$target   = $fallback;
		$outcome  = array();
		if ( $to_bookings && isset( $_POST['return_to'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify().
			$target  = wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['return_to'] ) ), $fallback ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify().
			$outcome = $this->host_outcome( $notice );
		}
		wp_safe_redirect( '' === $notice ? $target : add_query_arg( array( self::NOTICE => $notice ) + $outcome, $target ) );
		exit;
	}

	/** The outcome a host calendar reads after a post: a result code and a message it shows as it is. */
	private function host_outcome( string $notice ): array {
		$results = array(
			'moved'     => 'reservation_rescheduled',
			'cancelled' => 'reservation_cancelled',
		);

		return array(
			'host_result'  => $results[ $notice ] ?? $notice,
			'host_message' => rawurlencode( $this->messages()[ $notice ][1] ?? '' ),
		);
	}

	private function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SETUP_PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	private function notice(): void {
		$code     = isset( $_GET[ self::NOTICE ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice code.
		$messages = $this->messages();
		if ( isset( $messages[ $code ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $messages[ $code ][0] ) . ' is-dismissible"><p>' . esc_html( $messages[ $code ][1] ) . '</p></div>';
		}
	}

	/** @return array<string,array{0:string,1:string}> Notice type and text per notice code. */
	private function messages(): array {
		return array(
			'service_saved'   => array( 'success', __( 'The service was saved.', 'cnws-booking-system' ) ),
			'service_deleted' => array( 'success', __( 'The service was deleted.', 'cnws-booking-system' ) ),
			'service_hidden'  => array( 'warning', __( 'The service has bookings, so it was hidden instead of deleted.', 'cnws-booking-system' ) ),
			'invalid_service' => array( 'error', __( 'Enter a name and a duration between 5 and 720 minutes.', 'cnws-booking-system' ) ),
			'service_failed'  => array( 'error', __( 'The service could not be saved.', 'cnws-booking-system' ) ),
			'settings_saved'  => array( 'success', __( 'The settings were saved.', 'cnws-booking-system' ) ),
			'settings_failed' => array( 'error', __( 'The calendar could not be saved.', 'cnws-booking-system' ) ),
			'company_saved'   => array( 'success', __( 'The company details were saved.', 'cnws-booking-system' ) ),
			'moved'           => array( 'success', __( 'The booking was moved.', 'cnws-booking-system' ) ),
			'move_failed'     => array( 'error', __( 'The booking could not be moved to that time.', 'cnws-booking-system' ) ),
			'cancelled'       => array( 'success', __( 'The booking was cancelled.', 'cnws-booking-system' ) ),
			'cancel_failed'   => array( 'error', __( 'The booking could not be cancelled.', 'cnws-booking-system' ) ),
		);
	}
}
