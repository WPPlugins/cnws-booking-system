<?php
/** Search bar that sends visitors to the booking form. @package CNWSBooking */

namespace CNWSBooking\Frontend;

use CNWSBooking\PublicApi\BookingFormApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A small form for the front page or a sidebar: service, date and "Find a time". It is plain HTML that submits to the
 * booking page, so it works without JavaScript and on cached pages; the form there opens at the chosen service and date.
 * Without a booking page, or with `open="here"`, the form opens under the bar on the page it stands on.
 *
 * Layouts: `bar` (service, date and button on one line, stacked on a phone) and `compact` (service and button). Modules add
 * layouts with `cnwsbooking_search_layouts`; such a layout gets the bar's fields, and the module changes the markup with
 * `cnwsbooking_search_html`, for example to open the form in a popup.
 */
final class BookingSearch {
	public const SHORTCODE    = 'cnwsbooking_search';
	public const CORE_LAYOUTS = array( 'bar', 'compact' );
	public const SERVICE_ARG  = 'cnwsbooking_service';
	public const DATE_ARG     = 'cnwsbooking_date';
	private const MAX_BUTTON  = 40;

	/** @var BookingFormApi */ private $form;

	public function __construct( BookingFormApi $form ) {
		$this->form = $form;
	}

	public function register(): void {
		add_action( 'init', array( $this, 'register_block' ) );
		add_shortcode( self::SHORTCODE, array( $this, 'render_shortcode' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'editor_layouts' ) );
	}

	/**
	 * Layout => label: Core's two and those a module adds (API 1.1, 0.6.0).
	 *
	 * @return array<string,string>
	 */
	public static function layouts(): array {
		$core = array(
			'bar'     => __( 'Bar: service, date and button', 'cnws-booking-system' ),
			'compact' => __( 'Compact: service and button', 'cnws-booking-system' ),
		);
		/**
		 * Filters the search bar layouts, layout => label. A module adds its own; Core's two always stay.
		 *
		 * @param array<string,string> $layouts Layout key (lowercase letters, digits, - and _) => label.
		 */
		$layouts = apply_filters( 'cnwsbooking_search_layouts', $core );
		$clean   = $core;
		foreach ( is_array( $layouts ) ? $layouts : array() as $key => $label ) {
			if ( is_string( $key ) && 1 === preg_match( '/^[a-z][a-z0-9_-]{0,31}$/', $key ) && is_string( $label ) && '' !== trim( $label ) && ! isset( $clean[ $key ] ) ) {
				$clean[ $key ] = $label;
			}
		}

		return $clean;
	}

	/** The block's layout list follows the filter, so a module's layouts can be chosen in the editor. */
	public function editor_layouts(): void {
		$options = array();
		foreach ( self::layouts() as $value => $label ) {
			$options[] = array(
				'value' => $value,
				'label' => $label,
			);
		}
		wp_localize_script( 'cnwsbooking-search-editor', 'cnwsbookingSearchLayouts', array( 'options' => $options ) );
	}

	public function register_block(): void {
		$url = plugins_url( '', CNWSBOOKING_PLUGIN_FILE );
		wp_register_script( 'cnwsbooking-search-editor', $url . '/assets/js/booking-search-block.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-server-side-render' ), cnwsbooking_asset_version( 'assets/js/booking-search-block.js' ), true );
		wp_set_script_translations( 'cnwsbooking-search-editor', 'cnws-booking-system' );
		if ( function_exists( 'register_block_type' ) ) {
			register_block_type( CNWSBOOKING_PLUGIN_DIR . 'assets/blocks/booking-search', array( 'render_callback' => array( $this, 'render' ) ) );
		}
	}

	public function render_shortcode( $attributes = array() ): string {
		$defaults = array(
			'layout'    => 'bar',
			'button'    => '',
			'open'      => '',
			'providers' => '',
		);

		return $this->render( shortcode_atts( $defaults, is_array( $attributes ) ? $attributes : array(), self::SHORTCODE ) );
	}

	/** The search bar, or nothing when there is nothing to book. */
	public function render( $attributes = array() ): string {
		$attributes = is_array( $attributes ) ? $attributes : array();
		$layouts    = self::layouts();
		$layout     = is_string( $attributes['layout'] ?? null ) && isset( $layouts[ $attributes['layout'] ] ) ? $attributes['layout'] : 'bar';
		$button     = mb_substr( trim( sanitize_text_field( (string) ( $attributes['button'] ?? '' ) ) ), 0, self::MAX_BUTTON );
		$providers  = BookingFormApi::provider_list( $attributes['providers'] ?? '' );
		$services   = $this->form->catalog();
		if ( $providers ) {
			$services = array_values( array_filter( $services, static fn( array $service ): bool => in_array( strtok( (string) $service['key'], ':' ), $providers, true ) ) );
		}
		$action = FormSettings::booking_page_url();
		$here   = '' === $action || 'here' === ( $attributes['open'] ?? '' );
		if ( empty( $services ) ) {
			return '';
		}
		if ( '' === $action ) {
			$permalink = get_permalink();
			$action    = is_string( $permalink ) && '' !== $permalink ? $permalink : home_url( '/' );
		}
		wp_enqueue_style( BookingForm::HANDLE );
		$id   = wp_unique_id( 'cnwsbooking-search-' );
		$html = '<form class="cnwsbooking-search cnwsbooking-search--' . esc_attr( $layout ) . '" method="get" action="' . esc_url( strtok( $action, '?' ) ) . '" role="search" aria-label="' . esc_attr__( 'Find a free time', 'cnws-booking-system' ) . '" data-cnwsbooking-search="' . esc_attr( $layout ) . '">';
		// A GET form drops the query of its action, so a page reached by ?page_id= keeps it as hidden fields.
		wp_parse_str( (string) wp_parse_url( $action, PHP_URL_QUERY ), $query );
		foreach ( $query as $name => $value ) {
			if ( is_scalar( $value ) ) {
				$html .= '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '">';
			}
		}
		$html .= '<p class="cnwsbooking-search__field cnwsbooking-search__field--service"><label for="' . esc_attr( $id ) . '-service">' . esc_html__( 'Service', 'cnws-booking-system' ) . '</label>';
		$html .= '<select id="' . esc_attr( $id ) . '-service" name="' . esc_attr( self::SERVICE_ARG ) . '"><option value="">' . esc_html__( 'All services', 'cnws-booking-system' ) . '</option>' . $this->options( $services ) . '</select></p>';
		if ( 'compact' !== $layout ) {
			$html .= '<p class="cnwsbooking-search__field cnwsbooking-search__field--date"><label for="' . esc_attr( $id ) . '-date">' . esc_html__( 'Date', 'cnws-booking-system' ) . '</label>';
			$html .= '<input id="' . esc_attr( $id ) . '-date" type="date" name="' . esc_attr( self::DATE_ARG ) . '" min="' . esc_attr( wp_date( 'Y-m-d' ) ) . '"></p>';
		}
		$html .= '<p class="cnwsbooking-search__submit"><button type="submit" class="cnwsbooking-search__button">' . esc_html( '' !== $button ? $button : __( 'Find a time', 'cnws-booking-system' ) ) . '</button></p></form>';
		if ( in_array( $layout, self::CORE_LAYOUTS, true ) ) {
			return $here ? $this->with_form_here( $html, $providers ) : $html;
		}

		/**
		 * Filters the markup of a module's search bar layout (API 1.1, 0.6.0). Core's own layouts are not filtered.
		 *
		 * The module gets the bar as Core draws it and may add to it, for example a popup with
		 * `booking_form()->render_form( true )`, or replace it. The result passes through wp_kses() with the tags of
		 * self::allowed_html(): post content tags plus form fields and dialog; data-* and the usual aria attributes are kept.
		 *
		 * @param string $html       The bar's form.
		 * @param string $layout     The module's layout key.
		 * @param array  $attributes layout and button (already checked), as given to the block or shortcode.
		 */
		$filtered = apply_filters(
			'cnwsbooking_search_html',
			$html,
			$layout,
			array(
				'layout'    => $layout,
				'button'    => $button,
				'providers' => $providers,
			)
		);

		return wp_kses( is_string( $filtered ) ? $filtered : $html, self::allowed_html() );
	}

	/**
	 * Markup a module's search bar layout may return: post content tags, the search bar's form fields and a dialog.
	 *
	 * @return array<string,array<string,bool>>
	 */
	public static function allowed_html(): array {
		$allowed = wp_kses_allowed_html( 'post' );
		$fields  = array(
			'form'     => array( 'action', 'method', 'role', 'novalidate' ),
			'input'    => array( 'type', 'name', 'value', 'min', 'max', 'step', 'placeholder', 'required', 'disabled', 'checked', 'autocomplete' ),
			'select'   => array( 'name', 'required', 'disabled', 'multiple' ),
			'option'   => array( 'value', 'selected', 'disabled' ),
			'optgroup' => array( 'label', 'disabled' ),
			'label'    => array( 'for' ),
			'button'   => array( 'type', 'name', 'value', 'disabled' ),
			'dialog'   => array( 'open' ),
			'noscript' => array(),
		);
		// wp_kses() takes data-* as a wildcard, but every aria attribute must be named.
		$aria   = array( 'aria-label', 'aria-labelledby', 'aria-describedby', 'aria-hidden', 'aria-live', 'aria-expanded', 'aria-controls', 'aria-modal', 'aria-current', 'aria-invalid', 'aria-required' );
		$global = array_merge( array( 'class', 'id', 'hidden', 'role', 'title', 'style', 'tabindex', 'data-*' ), $aria );
		foreach ( $fields as $tag => $attributes ) {
			$allowed[ $tag ] = array_fill_keys( array_merge( array_keys( $allowed[ $tag ] ?? array() ), $attributes, $global ), true );
		}
		foreach ( array( 'div', 'span', 'p', 'a' ) as $tag ) {
			$allowed[ $tag ] = array_merge( $allowed[ $tag ] ?? array(), array_fill_keys( array_merge( array( 'hidden', 'role', 'tabindex', 'data-*' ), $aria ), true ) );
		}

		return $allowed;
	}

	/** The bar with a form that waits under it until a search starts it. */
	private function with_form_here( string $html, array $providers = array() ): string {
		$form = (string) $this->form->render_form( true, $providers );

		return '' === $form ? $html : '<div class="cnwsbooking-search-here cnwsbooking-tokens" data-cnwsbooking-search-here>' . $html . '<div class="cnwsbooking-search-here__form" hidden>' . $form . '</div></div>';
	}

	/** The services as options, under their category when there is more than one. */
	private function options( array $services ): string {
		$groups = array();
		foreach ( $services as $service ) {
			$category = (string) ( $service['category'] ?? '' );
			if ( ! isset( $groups[ $category ] ) ) {
				$groups[ $category ] = array(
					'order'    => (int) ( $service['category_order'] ?? 0 ),
					'services' => array(),
				);
			}
			$groups[ $category ]['services'][] = $service;
		}
		uksort(
			$groups,
			static function ( $left, $right ) use ( $groups ): int {
				// Named categories by their order and name; services without one come last, as on the form.
				if ( '' === (string) $left || '' === (string) $right ) {
					return '' === (string) $left ? ( '' === (string) $right ? 0 : 1 ) : -1;
				}
				return array( $groups[ $left ]['order'], (string) $left ) <=> array( $groups[ $right ]['order'], (string) $right );
			}
		);
		$html = '';
		foreach ( $groups as $category => $group ) {
			$options = '';
			foreach ( $group['services'] as $service ) {
				$options .= '<option value="' . esc_attr( (string) $service['key'] ) . '">' . esc_html( (string) $service['name'] ) . '</option>';
			}
			$html .= count( $groups ) > 1 ? '<optgroup label="' . esc_attr( '' !== (string) $category ? (string) $category : __( 'Other services', 'cnws-booking-system' ) ) . '">' . $options . '</optgroup>' : $options;
		}

		return $html;
	}
}
