<?php
/**
 * Single source of truth for resolving where and how a campaign renders.
 *
 * Sibling of Campaign_Module_Map, which answers what a campaign *type* supports; this answers where
 * an *instance* renders.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils;

use Revenue\Includes\Extensions\Display_Styles\Styles;
use Revenue\Includes\Utils\Legacy\Campaign_Compatibility;

defined( 'ABSPATH' ) || exit;

/**
 * Resolve the active placement for a campaign.
 */
class Campaign_Placement {

	/**
	 * The only drawer corners the stylesheet has rules for.
	 *
	 * @var string[]
	 */
	const DRAWER_POSITIONS = array( 'top-left', 'top-right', 'bottom-left', 'bottom-right' );

	/**
	 * Corner used when a campaign stores a missing or unknown drawer position.
	 *
	 * @var string
	 */
	const DEFAULT_DRAWER_POSITION = 'top-left';

	/**
	 * Canonical render modes. A campaign renders only when the runtime mode matches.
	 *
	 * @var string[]
	 */
	const RENDER_MODES = array( 'inpage', 'popup', 'drawer' );

	/**
	 * Resolve the active placement for a campaign.
	 *
	 * @param array  $campaign          Campaign payload.
	 * @param string $preferred_surface Surface the caller is rendering for. When the campaign
	 *                                  has settings for it, it always wins.
	 * @return array{
	 *     surface:string,
	 *     settings:array,
	 *     display_style:string,
	 *     render_mode:string,
	 *     inpage_position:string,
	 *     drawer_position:string,
	 *     popup_trigger:string
	 * }
	 */
	public static function resolve( array $campaign, string $preferred_surface = '' ): array {
		$campaign_type = sanitize_key( (string) ( $campaign['campaign_type'] ?? '' ) );

		if (
			(
				'volume_discount' === $campaign_type
				&& Campaign_Compatibility::is_native_v3_campaign( $campaign )
			)
			|| ( 'buy_x_get_y' === $campaign_type && Buy_X_Get_Y_Native_Atc::is_native_atc( $campaign ) )
		) {
			return array(
				'surface'         => 'product_page',
				'settings'        => array(),
				'display_style'   => 'inpage',
				'render_mode'     => 'inpage',
				'inpage_position' => self::volume_discount_inpage_position(),
				'drawer_position' => self::DEFAULT_DRAWER_POSITION,
				'popup_trigger'   => '',
			);
		}

		$surface  = self::resolve_surface( $campaign, $preferred_surface );
		$all      = self::placement_settings( $campaign );
		$settings = isset( $all[ $surface ] ) && is_array( $all[ $surface ] ) ? $all[ $surface ] : array();

		$display_style = self::resolve_display_style( $campaign, $surface, $settings );

		return array(
			'surface'         => $surface,
			'settings'        => $settings,
			'display_style'   => $display_style,
			'render_mode'     => self::normalize_render_mode( $display_style ),
			'inpage_position' => self::resolve_inpage_position( $settings, $display_style ),
			'drawer_position' => self::normalize_drawer_position( (string) ( $settings['drawer_position'] ?? '' ) ),
			'popup_trigger'   => self::resolve_popup_trigger( $settings ),
		);
	}

	/**
	 * In-page position for a volume discount campaign.
	 *
	 * Stands in for the native quantity input, so it sits there. Grouped products fire that hook per
	 * row and external ones never do, so both fall back.
	 *
	 * @return string
	 */
	private static function volume_discount_inpage_position(): string {
		$product = isset( $GLOBALS['product'] ) && $GLOBALS['product'] instanceof \WC_Product
			? $GLOBALS['product']
			: null;

		if ( ! $product instanceof \WC_Product && is_singular( 'product' ) ) {
			$product = wc_get_product( get_the_ID() );
		}

		if ( $product instanceof \WC_Product && ! $product->is_type( array( 'grouped', 'external' ) ) ) {
			return 'before_add_to_cart_quantity';
		}

		return 'before_add_to_cart_form';
	}

	/**
	 * Render mode for a campaign on a given surface.
	 *
	 * @param array  $campaign          Campaign payload.
	 * @param string $preferred_surface Surface the caller is rendering for.
	 * @return string One of self::RENDER_MODES.
	 */
	public static function render_mode( array $campaign, string $preferred_surface = '' ): string {
		return self::resolve( $campaign, $preferred_surface )['render_mode'];
	}

	/**
	 * Determine which surface key holds the campaign's active placement.
	 *
	 * Order: requested surface, `campaign_placement`, first entry with `status => yes` (legacy),
	 * first entry, then `product_page`.
	 *
	 * @param array  $campaign          Campaign payload.
	 * @param string $preferred_surface Surface the caller is rendering for.
	 * @return string
	 */
	public static function resolve_surface( array $campaign, string $preferred_surface = '' ): string {
		$all              = self::placement_settings( $campaign );
		$campaign_surface = sanitize_key( (string) ( $campaign['campaign_placement'] ?? '' ) );

		if ( '' !== $preferred_surface && isset( $all[ $preferred_surface ] ) ) {
			return $preferred_surface;
		}

		if ( '' !== $campaign_surface && isset( $all[ $campaign_surface ] ) ) {
			return $campaign_surface;
		}

		foreach ( $all as $surface => $settings ) {
			if ( is_array( $settings ) && isset( $settings['status'] ) && 'yes' === (string) $settings['status'] ) {
				return (string) $surface;
			}
		}

		foreach ( array_keys( $all ) as $surface ) {
			return (string) $surface;
		}

		return '' !== $campaign_surface ? $campaign_surface : 'product_page';
	}

	/**
	 * Layout component that renders a given display style.
	 *
	 * @param string $display_style Normalized display style.
	 * @return string Component name, resolved against the campaign's template folder.
	 */
	public static function layout_name( string $display_style ): string {

		/**
		 * Filter the layout component supplied by an extension.
		 *
		 * @param string $layout_name   Default component name.
		 * @param string $display_style Normalized display style.
		 */
		return (string) apply_filters(
			'revenue_campaign_placement_layout_name',
			'layout-inpage',
			$display_style
		);
	}

	/**
	 * Shared `rev-threshold-*` classes describing how a threshold campaign is anchored.
	 *
	 * Campaign-specific `revx-*` classes stay with the campaign's own view model.
	 *
	 * @param string $display_style   Normalized display style.
	 * @param string $drawer_position Normalized drawer position.
	 * @return string[]
	 */
	public static function anchor_classes( string $display_style, string $drawer_position ): array {

		/**
		 * Filter the anchor classes supplied by an extension.
		 *
		 * @param array  $classes         Default classes.
		 * @param string $display_style   Normalized display style.
		 * @param string $drawer_position Normalized drawer position.
		 */
		return (array) apply_filters(
			'revenue_campaign_placement_anchor_classes',
			array(),
			$display_style,
			$drawer_position
		);
	}

	/**
	 * Fold storage-level aliases into the styles the layouts branch on.
	 *
	 * `grid` is an in-page template variant. `floating` is the pre-2.x name for `popup`. `top` and
	 * `bottom` survive in legacy rows that stored the banner position here.
	 *
	 * @param string $display_style Raw stored display style.
	 * @return string
	 */
	public static function normalize_display_style( string $display_style ): string {
		return Styles::normalize( $display_style );
	}

	/**
	 * Resolve the effective display style used by templates.
	 *
	 * Threshold builders store top/bottom banners as `display_style: inpage` plus `position`, but
	 * templates expect the style itself to be `top` or `bottom`.
	 *
	 * @param array  $campaign Campaign payload.
	 * @param string $surface  Active campaign surface.
	 * @param array  $settings Placement settings for the active surface.
	 * @return string
	 */
	private static function resolve_display_style( array $campaign, string $surface, array $settings ): string {
		$display_style = self::normalize_display_style( (string) ( $settings['display_style'] ?? '' ) );

		return (string) apply_filters( 'revenue_campaign_display_style', $display_style, $campaign, $surface, $settings );
	}

	/**
	 * Map a display style onto the render mode the runtime dispatches on.
	 *
	 * Anything not a popup or drawer renders in-page, so an unrecognised style stays visible.
	 *
	 * @param string $display_style Display style, already normalized or raw.
	 * @return string One of self::RENDER_MODES.
	 */
	public static function normalize_render_mode( string $display_style ): string {
		return Styles::render_mode( $display_style );
	}

	/**
	 * Clamp a stored drawer position to a corner the stylesheet supports.
	 *
	 * @param string $position Raw stored drawer position.
	 * @return string One of self::DRAWER_POSITIONS.
	 */
	public static function normalize_drawer_position( string $position ): string {
		$position = str_replace( '_', '-', strtolower( trim( $position ) ) );

		return in_array( $position, self::DRAWER_POSITIONS, true )
			? $position
			: self::DEFAULT_DRAWER_POSITION;
	}

	/**
	 * Resolve the in-page position, tolerating the keys that have held it.
	 *
	 * @param array  $settings      Placement settings for one surface.
	 * @param string $display_style Normalized display style.
	 * @return string
	 */
	private static function resolve_inpage_position( array $settings, string $display_style ): string {
		$position = (string) ( $settings['inpage_position'] ?? $settings['position'] ?? '' );

		// Legacy rows stored the banner position in `display_style` itself.
		if ( '' === $position && in_array( $display_style, array( 'top', 'bottom' ), true ) ) {
			return $display_style;
		}

		return $position;
	}

	/**
	 * Resolve the popup trigger across canonical and legacy storage keys.
	 *
	 * Older payloads stored the trigger in `position`; that fallback only applies to recognized popup
	 * values so an in-page position is never mistaken for a trigger.
	 *
	 * @param array $settings Placement settings for one surface.
	 * @return string
	 */
	private static function resolve_popup_trigger( array $settings ): string {
		$trigger = sanitize_key( (string) ( $settings['popup_trigger'] ?? '' ) );
		if ( '' !== $trigger ) {
			return $trigger;
		}

		$legacy_position = sanitize_key( (string) ( $settings['position'] ?? '' ) );
		return in_array( $legacy_position, array( 'after_click_add_to_cart', 'after_x_time' ), true )
			? $legacy_position
			: '';
	}

	/**
	 * Placement settings array for a campaign, defensively typed.
	 *
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	private static function placement_settings( array $campaign ): array {
		return isset( $campaign['placement_settings'] ) && is_array( $campaign['placement_settings'] )
			? $campaign['placement_settings']
			: array();
	}
}
