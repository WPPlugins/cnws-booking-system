<?php
/** Booking admin shell: one menu item, a top navigation by area and tabs per area. @package CNWSBooking */

namespace CNWSBooking\PublicApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Booking is run like Hotel: one "Booking" item in the WordPress menu opens the day's calendar, and every other page
 * is reached from the top navigation (Calendar, Customers, Services, Sales, Settings) and the tabs of its area.
 *
 * Core and the modules register their pages as navigation items. The pages stay ordinary admin pages registered below
 * admin.php, so their hooks, assets and URLs keep working without a WordPress submenu, and the Booking item stays
 * highlighted on every one of them.
 */
final class AdminShell {
	public const MENU_SLUG = 'cnwsbooking';
	/** Parent of the pages: like Hotel's, they are registered but not listed, so WordPress still allows them. */
	public const PAGE_PARENT = 'admin.php';
	public const AREAS       = array( 'calendar', 'customers', 'catalog', 'sales', 'settings', 'help' );
	/** Settings pages that share one menu item, such as every module's opening hours, shown as tabs on the page. */
	public const SECTIONS = array( 'hours' => 'hours' );

	/** @var array<string,array> Navigation items by key. */ private $items = array();
	/** @var bool */ private $registered                                    = false;

	/**
	 * Add one page to the navigation.
	 *
	 * Keys: module_id, key, area (calendar|customers|catalog|sales|settings|help), label (string or callable), page (admin
	 * page slug), args (extra query arguments), position (lower first), primary (the calendar the menu opens) and
	 * fallback (shown only when no other module has a page in the area, unless in_use returns true). In Settings a page
	 * may name its group (business, booking, online, mails, sales, system; design is read as mails): the menu shows each
	 * group as one coloured block; a page without one comes last. A page may also name its section, such as hours: the
	 * menu then shows the section once, and the section's pages are tabs at the top of each of them.
	 */
	public function register( array $item ): Result {
		$key  = (string) ( $item['key'] ?? '' );
		$area = (string) ( $item['area'] ?? '' );
		$page = (string) ( $item['page'] ?? '' );
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $key ) || ! in_array( $area, self::AREAS, true ) || '' === $page || sanitize_key( $page ) !== $page || ( ! is_string( $item['label'] ?? null ) && ! is_callable( $item['label'] ?? null ) ) ) {
			return Result::error( 'invalid_navigation_item', __( 'The navigation item is invalid.', 'cnws-booking-system' ), array( 'key' => $key ) );
		}
		$this->items[ $key ] = array(
			'module_id' => (string) ( $item['module_id'] ?? '' ),
			'key'       => $key,
			'area'      => $area,
			'group'     => sanitize_key( (string) ( $item['group'] ?? '' ) ),
			'label'     => $item['label'],
			'page'      => $page,
			'args'      => array_map( 'strval', array_filter( (array) ( $item['args'] ?? array() ), 'is_scalar' ) ),
			'position'  => (int) ( $item['position'] ?? 50 ),
			'primary'   => ! empty( $item['primary'] ),
			'fallback'  => ! empty( $item['fallback'] ),
			'in_use'    => is_callable( $item['in_use'] ?? null ) ? $item['in_use'] : null,
			'visible'   => is_callable( $item['visible'] ?? null ) ? $item['visible'] : null,
			'section'   => isset( self::SECTIONS[ (string) ( $item['section'] ?? '' ) ] ) ? (string) $item['section'] : '',
		);
		return Result::success( 'navigation_registered', array( 'key' => $key ) );
	}

	/** The visible items of one area, in order. */
	public function items( string $area ): array {
		$all     = array_filter(
			$this->items,
			static function ( array $item ) use ( $area ): bool {
				return $item['area'] === $area;
			}
		);
		$others  = array_filter(
			$all,
			static function ( array $item ): bool {
				return ! $item['fallback'];
			}
		);
		$visible = array_filter(
			$all,
			static function ( array $item ) use ( $others ): bool {
				return ! $item['fallback'] || empty( $others ) || ( null !== $item['in_use'] && (bool) call_user_func( $item['in_use'] ) );
			}
		);
		// Pages are for administrators unless the item says who else may see it, such as staff their own sales.
		$visible = array_filter(
			$visible,
			static function ( array $item ): bool {
				return null === $item['visible'] ? current_user_can( 'manage_options' ) : (bool) call_user_func( $item['visible'] );
			}
		);
		uasort(
			$visible,
			static function ( array $a, array $b ): int {
				return array( $a['primary'] ? 0 : 1, $a['position'], $a['key'] ) <=> array( $b['primary'] ? 0 : 1, $b['position'], $b['key'] );
			}
		);

		return array_values( $visible );
	}

	public function url( array $item ): string {
		return add_query_arg( array_merge( array( 'page' => $item['page'] ), $item['args'] ), admin_url( 'admin.php' ) );
	}

	/** Where the Booking menu item leads: the primary calendar, otherwise the first page there is. */
	public function home_url(): string {
		$url = $this->home_url_or_empty();

		return '' !== $url ? $url : admin_url();
	}

	private function home_url_or_empty(): string {
		foreach ( self::AREAS as $area ) {
			$items = $this->items( $area );
			if ( ! empty( $items ) ) {
				return $this->url( $items[0] );
			}
		}

		return '';
	}

	/** The top navigation and the tabs of the current item's area; modules echo it at the top of their page. */
	public function render( string $current ): string {
		$item  = $this->items[ $current ] ?? null;
		$area  = null === $item ? '' : $item['area'];
		$names = array(
			'calendar'  => __( 'Calendar', 'cnws-booking-system' ),
			'customers' => __( 'Customers', 'cnws-booking-system' ),
			'catalog'   => __( 'Services', 'cnws-booking-system' ),
			'sales'     => __( 'Sales', 'cnws-booking-system' ),
			'settings'  => __( 'Settings', 'cnws-booking-system' ),
			'help'      => __( 'Help', 'cnws-booking-system' ),
		);
		// Settings list their pages as a menu in the left side, like Hotel's settings.
		$html  = '<div class="cnwsbooking-shell' . ( 'settings' === $area ? ' is-side' : '' ) . '"><div class="cnwsbooking-shell__bar"><div class="cnwsbooking-shell__brand">' . esc_html__( 'Booking', 'cnws-booking-system' ) . '<span>' . esc_html__( 'CNWS Appointment Booking', 'cnws-booking-system' ) . '</span></div>';
		$html .= '<nav class="cnwsbooking-shell__nav" aria-label="' . esc_attr__( 'Booking navigation', 'cnws-booking-system' ) . '">';
		foreach ( $names as $key => $name ) {
			$items = $this->items( $key );
			if ( ! empty( $items ) ) {
				$html .= '<a href="' . esc_url( $this->url( $items[0] ) ) . '"' . ( $key === $area ? ' class="is-active" aria-current="page"' : '' ) . '>' . esc_html( $name ) . '</a>';
			}
		}
		$html .= '</nav></div>';
		$tabs  = '' === $area ? array() : $this->items( $area );
		if ( count( $tabs ) > 1 ) {
			$html .= '<nav class="cnwsbooking-shell__tabs" aria-label="' . esc_attr( $names[ $area ] ) . '">';
			$tabs  = 'settings' === $area ? $this->in_groups( $tabs ) : $tabs;
			$group = '';
			$shown = array();
			foreach ( $tabs as $tab ) {
				// Each settings group is one block in its colour, heading and pages together, like Hotel's settings.
				if ( 'settings' === $area && $tab['group_key'] !== $group ) {
					$html .= '' !== $group ? '</div>' : '';
					$group = $tab['group_key'];
					$html .= '<div class="cnwsbooking-shell__block is-' . esc_attr( $group ) . '"><span class="cnwsbooking-shell__group">' . esc_html( $tab['group_name'] ) . '</span>';
				}
				$section = $tab['section'];
				if ( '' !== $section ) {
					// A section is one menu item, leading to its first page and active on all of them.
					if ( isset( $shown[ $section ] ) ) {
						continue;
					}
					$shown[ $section ] = true;
					$html             .= '<a href="' . esc_url( $this->url( $tab ) ) . '"' . ( null !== $item && $item['section'] === $section ? ' class="is-active" aria-current="page"' : '' ) . '>' . esc_html( $this->section_name( $section ) ) . '</a>';
					continue;
				}
				$html .= '<a href="' . esc_url( $this->url( $tab ) ) . '"' . ( $tab['key'] === $current ? ' class="is-active" aria-current="page"' : '' ) . '>' . esc_html( $this->label( $tab ) ) . '</a>';
			}
			$html .= ( '' !== $group ? '</div>' : '' ) . '</nav>';
		}
		$html .= null === $item || '' === $item['section'] ? '' : $this->section_tabs( $item, $current );

		return $html . '</div>';
	}

	/** The tabs of the open page's section, such as Hairdresser, Courts and Services under Opening hours. */
	private function section_tabs( array $item, string $current ): string {
		$pages = array_values(
			array_filter(
				$this->items( $item['area'] ),
				static fn( array $page ): bool => $page['section'] === $item['section']
			)
		);
		if ( count( $pages ) < 2 ) {
			return '';
		}
		$html = '<nav class="cnwsbooking-shell__subtabs" aria-label="' . esc_attr( $this->section_name( $item['section'] ) ) . '">';
		foreach ( $pages as $page ) {
			$html .= '<a href="' . esc_url( $this->url( $page ) ) . '"' . ( $page['key'] === $current ? ' class="is-active" aria-current="page"' : '' ) . '>' . esc_html( $this->label( $page ) ) . '</a>';
		}

		return $html . '</nav>';
	}

	private function section_name( string $section ): string {
		$names = array( 'hours' => __( 'Opening hours', 'cnws-booking-system' ) );

		return $names[ $section ] ?? $section;
	}

	private function label( array $item ): string {
		return is_callable( $item['label'] ) ? (string) call_user_func( $item['label'] ) : (string) $item['label'];
	}

	/** The settings pages in their groups' order, each with the group's key and name. */
	private function in_groups( array $tabs ): array {
		$groups = array(
			'business' => __( 'Your business', 'cnws-booking-system' ),
			'booking'  => __( 'Booking', 'cnws-booking-system' ),
			'online'   => __( 'Online booking', 'cnws-booking-system' ),
			'mails'    => __( 'Emails', 'cnws-booking-system' ),
			'sales'    => __( 'Sales and till', 'cnws-booking-system' ),
			'system'   => __( 'System', 'cnws-booking-system' ),
			'other'    => __( 'Other', 'cnws-booking-system' ),
		);
		$order  = array_flip( array_keys( $groups ) );
		foreach ( $tabs as $index => $tab ) {
			// Design and emails was one group before the booking form's design moved to Online booking.
			$tab['group']                 = 'design' === $tab['group'] ? 'mails' : $tab['group'];
			$key                          = isset( $groups[ $tab['group'] ] ) ? $tab['group'] : 'other';
			$tabs[ $index ]['group_key']  = $key;
			$tabs[ $index ]['group_name'] = $groups[ $key ];
			$tabs[ $index ]['group_rank'] = $order[ $key ];
			$tabs[ $index ]['rank']       = $index;
		}
		usort(
			$tabs,
			static function ( array $a, array $b ): int {
				return array( $a['group_rank'], $a['rank'] ) <=> array( $b['group_rank'], $b['rank'] );
			}
		);

		return $tabs;
	}

	/** The pages that belong to the shell. */
	public function pages(): array {
		return array_values( array_unique( array_merge( array( self::MENU_SLUG ), array_column( $this->items, 'page' ) ) ) );
	}

	/**
	 * Hook the menu in before admin_menu runs: the pages register their navigation during admin_menu, after the
	 * Booking item must already exist.
	 */
	public function register_hooks(): void {
		if ( $this->registered || ! function_exists( 'add_action' ) ) {
			return;
		}
		$this->registered = true;
		add_action( 'admin_menu', array( $this, 'register_menu' ), 1 );
		add_action( 'admin_menu', array( $this, 'hide_empty_menu' ), 999 );
		add_filter( 'parent_file', array( $this, 'parent_file' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/** One menu item just below Hotel Booking; opening it goes to the home page. */
	public function register_menu(): void {
		// The pages register after this, so other users get the item now and lose it in hide_empty_menu() when no page is theirs.
		$capability = current_user_can( 'manage_options' ) ? 'manage_options' : 'read';
		$hook       = add_menu_page( __( 'CNWS Appointment Booking', 'cnws-booking-system' ), __( 'Booking', 'cnws-booking-system' ), $capability, self::MENU_SLUG, array( $this, 'render_home' ), 'dashicons-calendar-alt', 27 );
		if ( is_string( $hook ) && '' !== $hook ) {
			add_action( 'load-' . $hook, array( $this, 'redirect_home' ) );
		}
	}

	/** A user who may see no Booking page, such as a staff member without a linked resource, has no Booking item. */
	public function hide_empty_menu(): void {
		if ( ! current_user_can( 'manage_options' ) && '' === $this->home_url_or_empty() ) {
			remove_menu_page( self::MENU_SLUG );
		}
	}

	public function redirect_home(): void {
		wp_safe_redirect( $this->home_url() );
		exit;
	}

	/** Shown only if the redirect could not run. */
	public function render_home(): void {
		echo '<div class="wrap"><p><a href="' . esc_url( $this->home_url() ) . '">' . esc_html__( 'Open the calendar', 'cnws-booking-system' ) . '</a></p></div>';
	}

	/** Keep the Booking item highlighted on every page of the shell. */
	public function parent_file( $parent_file ) {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only menu highlight.

		return in_array( $page, $this->pages(), true ) ? self::MENU_SLUG : $parent_file;
	}

	public function enqueue_assets(): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only asset scope.
		if ( in_array( $page, $this->pages(), true ) ) {
			wp_enqueue_style( 'cnwsbooking-admin-shell', plugins_url( 'assets/css/admin-shell.css', CNWSBOOKING_PLUGIN_FILE ), array(), cnwsbooking_asset_version( 'assets/css/admin-shell.css' ) );
		}
	}
}
