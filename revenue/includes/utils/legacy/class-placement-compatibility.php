<?php
/**
 * Shared legacy placement settings compatibility.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils\Legacy;

defined( 'ABSPATH' ) || exit;

/**
 * Normalizes v2 placement settings for v3 runtime consumption.
 */
class Placement_Compatibility {
	/**
	 * Read a single meta value from bulk-loaded campaign meta.
	 *
	 * @param array  $meta    Bulk loaded meta.
	 * @param string $key     Meta key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	public static function get_meta_single( array $meta, string $key, $default = '' ) {
		if ( isset( $meta[ $key ][0] ) ) {
			return maybe_unserialize( $meta[ $key ][0] );
		}

		return $default;
	}

	/**
	 * Hydrate and normalize placement settings for legacy campaigns.
	 *
	 * @param int   $campaign_id Campaign ID.
	 * @param array $set_props   Campaign properties.
	 * @param array $meta        Bulk meta array.
	 * @param mixed $db          Campaigns DB instance.
	 * @return array
	 */
	public static function hydrate_placement_settings( int $campaign_id, array $set_props, array $meta, $db ): array {
		$placement_settings = $set_props['placement_settings'] ?? null;
		if ( empty( $placement_settings ) || ! is_array( $placement_settings ) ) {
			$meta_placement = $db->get_campaign_meta( $campaign_id, 'placement_settings', true );
			if ( is_array( $meta_placement ) && ! empty( $meta_placement ) ) {
				$placement_settings = $meta_placement;
			}
		}

		if ( empty( $placement_settings ) || ! is_array( $placement_settings ) ) {
			$placement_settings = self::build_fallback_placement_settings( $set_props, $meta );
		}

		return self::normalize_placement_settings( $placement_settings, $meta );
	}

	/**
	 * Build single-page fallback placement settings from legacy table columns.
	 *
	 * @param array $set_props Campaign properties.
	 * @param array $meta      Bulk meta array.
	 * @return array
	 */
	private static function build_fallback_placement_settings( array $set_props, array $meta ): array {
		$campaign_placement       = sanitize_key( (string) ( $set_props['campaign_placement'] ?? 'product_page' ) );
		$campaign_inpage_position = sanitize_key( (string) ( $set_props['campaign_inpage_position'] ?? 'after_add_to_cart_form' ) );
		$campaign_display_style   = sanitize_key( (string) ( $set_props['campaign_display_style'] ?? 'inpage' ) );
		$norm_position            = self::normalize_inpage_position( $campaign_inpage_position );
		$display_style            = $campaign_display_style ? $campaign_display_style : 'inpage';

		if ( 'multiple' === $display_style ) {
			$display_style = 'inpage';
		}

		$popup_trigger = '';
		$delay_seconds = 0;
		if ( 'popup' === $display_style || 'floating' === $display_style ) {
			$display_style = 'popup';
			$popup_trigger = 'after_x_time';
			if ( 'floating' === $campaign_display_style ) {
				$delay_seconds = (int) self::get_meta_single( $meta, 'campaign_floating_animation_delay', 0 );
			} else {
				$delay_seconds = (int) self::get_meta_single( $meta, 'campaign_popup_animation_delay', 0 );
			}
		}

		$page_key = 'multiple' === $campaign_placement ? 'product_page' : $campaign_placement;

		return array(
			$page_key => array(
				'status'          => 'yes',
				'display_style'   => $display_style,
				'inpage_position' => $norm_position,
				'popup_trigger'   => $popup_trigger,
				'delay_seconds'   => $delay_seconds,
			),
		);
	}

	/**
	 * Normalize each page entry (popup/floating mapping, positions, delays).
	 *
	 * @param array $placement_settings Placement settings.
	 * @param array $meta               Bulk meta array.
	 * @return array
	 */
	public static function normalize_placement_settings( array $placement_settings, array $meta ): array {
		foreach ( $placement_settings as $page => &$settings ) {
			if ( ! is_array( $settings ) ) {
				continue;
			}

			if ( ! empty( $settings['inpage_position'] ) ) {
				$settings['inpage_position'] = self::normalize_inpage_position( (string) $settings['inpage_position'] );
			} elseif ( ! empty( $settings['position'] ) ) {
				$settings['inpage_position'] = self::normalize_inpage_position( (string) $settings['position'] );
			}

			$style = sanitize_key( (string) ( $settings['display_style'] ?? 'inpage' ) );
			if ( 'floating' === $style || 'popup' === $style ) {
				$settings['display_style'] = 'popup';
				if ( empty( $settings['popup_trigger'] ) ) {
					$legacy_trigger            = sanitize_key( (string) ( $settings['position'] ?? '' ) );
					$settings['popup_trigger'] = in_array( $legacy_trigger, array( 'after_click_add_to_cart', 'after_x_time' ), true )
						? $legacy_trigger
						: 'after_x_time';
				}
				if ( ! isset( $settings['delay_seconds'] ) || 0 === (int) $settings['delay_seconds'] ) {
					$delay = 0;
					if ( isset( $settings['popup_animation_delay'] ) && null !== $settings['popup_animation_delay'] && '' !== $settings['popup_animation_delay'] ) {
						$delay = (int) $settings['popup_animation_delay'];
					} elseif ( isset( $settings['floating_animation_delay'] ) && null !== $settings['floating_animation_delay'] && '' !== $settings['floating_animation_delay'] ) {
						$delay = (int) $settings['floating_animation_delay'];
					} else {
						$delay = (int) self::get_meta_single( $meta, 'campaign_popup_animation_delay', 0 );
						if ( 0 === $delay ) {
							$delay = (int) self::get_meta_single( $meta, 'campaign_floating_animation_delay', 0 );
						}
					}
					$settings['delay_seconds'] = $delay;
				}
			}
		}
		unset( $settings );

		return $placement_settings;
	}

	/**
	 * Map legacy in-page position aliases to v3 hook keys.
	 *
	 * @param string $position Legacy position key.
	 * @return string
	 */
	public static function normalize_inpage_position( string $position ): string {
		$position = sanitize_key( $position );
		if ( '' === $position || 'multiple' === $position ) {
			return 'after_add_to_cart_form';
		}

		$pos_map = array(
			'before_add_to_cart'           => 'before_add_to_cart_form',
			'after_add_to_cart'            => 'after_add_to_cart_form',
			'before-add-cart'              => 'before_add_to_cart_form',
			'after-add-cart'               => 'after_add_to_cart_form',
			'before-single-product'        => 'before_single_product',
			'after-single-product'         => 'after_single_product',
			'after-single-product-summary' => 'after_single_product_summary',
			'before_content'               => 'before_cart',
		);

		return $pos_map[ $position ] ?? $position;
	}
}
