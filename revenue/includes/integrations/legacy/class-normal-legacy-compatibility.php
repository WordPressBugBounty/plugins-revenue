<?php
/**
 * Normal legacy compatibility integration.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Integrations\Legacy;

use Revenue\Includes\Utils\Legacy\Campaign_Compatibility;
use Revenue\Includes\Utils\Legacy\Placement_Compatibility;
use Revenue\Includes\Utils\Legacy\Template_Compatibility;
use Revenue\Includes\Utils\Legacy\Campaign_Meta_Mapper;

defined( 'ABSPATH' ) || exit;


class Normal_Legacy_Compatibility {
	/**
	 * Hydrate legacy campaign settings (v2) into v3 canonical shapes.
	 *
	 * @param array $set_props Campaign properties.
	 * @return array
	 */
	public static function hydrate_campaign_data( array $set_props ): array {
		if ( self::is_already_canonical( $set_props ) ) {
			return $set_props;
		}

		$campaign_id = (int) ( $set_props['id'] ?? 0 );
		if ( ! $campaign_id ) {
			return $set_props;
		}

		$db   = \Revenue\Includes\DB\Campaigns_DB::instance();
		$meta = $db->get_campaign_meta( $campaign_id );
		if ( ! is_array( $meta ) ) {
			$meta = array();
		}

		$offers = Campaign_Compatibility::get_meta_single( $meta, 'offers', array() );
		if ( ! is_array( $offers ) ) {
			$offers = array();
		}

		$products = self::hydrate_products_from_offers( $offers );

		$trigger_ids = array();
		foreach ( (array) ( $set_props['campaign_trigger_items'] ?? array() ) as $trig ) {
			if ( ! empty( $trig['item_id'] ) ) {
				$trigger_ids[] = (int) $trig['item_id'];
			}
		}

		$exclude_ids = array();
		foreach ( (array) ( $set_props['campaign_trigger_exclude_items'] ?? array() ) as $trig ) {
			if ( ! empty( $trig['item_id'] ) ) {
				$exclude_ids[] = (int) $trig['item_id'];
			}
		}

		$legacy_trigger_type = $set_props['campaign_trigger_type'] ?? '';
		$trigger_type        = 'all_products';
		if ( 'category' === $legacy_trigger_type ) {
			$trigger_type = 'product_categories';
		} elseif ( 'products' === $legacy_trigger_type ) {
			$trigger_type = ! empty( $trigger_ids ) ? 'specific_products' : 'all_products';
		}

		$trigger_settings = array(
			'trigger_type'                => $trigger_type,
			'trigger_ids'                 => $trigger_ids,
			'trigger_exclude_product_ids' => $exclude_ids,
		);

		$animation_enabled = 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'animated_add_to_cart_enabled', 'no' );
		$animation_type    = $animation_enabled ? Campaign_Compatibility::get_meta_single( $meta, 'add_to_cart_animation_type', 'none' ) : 'none';
		$animation_delay   = (int) Campaign_Compatibility::get_meta_single( $meta, 'add_to_cart_animation_start_delay', 0 );

		$promotion_offers = self::build_promotion_offers_from_legacy_offers( $offers );
		$helper           = \Revenue\Includes\Campaigns\Campaign_Data_Helper::instance();
		$offer_all_fields = $helper->normalize_discount_fields(
			(string) Campaign_Compatibility::get_meta_single( $meta, 'offer_all_type', 'percentage' ),
			Campaign_Compatibility::get_meta_single( $meta, 'offer_all_value', 0 )
		);

		$set_props['campaign_settings'] = array(
			'pricing_basis'                  => \Revenue\Includes\Utils\Campaign_Pricing_Util::PRICE_BASIS_REGULAR_PRICE,
			'products'                       => $products,
			'promotion_offers'               => $promotion_offers,
			'offer_on'                       => empty( $products ) ? 'all_product' : 'specific_product',
			'offer_all'                      => array(
				'offer_value' => $offer_all_fields['value'],
				'offer_type'  => $offer_all_fields['type'],
			),
			'extra_products'                 => array(),
			'extra_products_type'            => 'none',
			'free_shipping_enabled'          => 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'free_shipping_enabled', 'no' ),
			'skip_add_to_cart'               => 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'skip_add_to_cart', 'no' ),
			'quantity_selector_enabled'      => 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'quantity_selector_enabled', 'no' ),
			'offered_product_on_cart_action' => Campaign_Compatibility::get_meta_single( $meta, 'offered_product_on_cart_action', 'do_nothing' ),
			//  offered_product_click_action is for compatibility with v2. our new key is product_click_action.
			'product_click_action'           => Campaign_Compatibility::get_meta_single( $meta, 'offered_product_click_action', 'go_to_product_page' ),
			'add_to_cart_animation_type'     => $animation_type,
			'animation_loop_delay'           => $animation_delay,
			'disable_coupon_field'           => 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'disable_coupon_field', 'no' ),
			'css_class'                      => '',
			'css_id'                         => '',
			'trigger_settings'               => $trigger_settings,
		);

		$set_props['text_settings'] = array(
			'heading'               => Campaign_Compatibility::get_meta_single( $meta, 'banner_heading', __( 'Buy this and save more', 'revenue' ) ),
			'subheading'            => Campaign_Compatibility::get_meta_single( $meta, 'banner_subheading', __( 'Grab them before the offer ends!', 'revenue' ) ),
			'button_text'           => Campaign_Compatibility::get_meta_single( $meta, 'add_to_cart_btn_text', __( 'Add to Cart', 'revenue' ) ),
			'badge_text'            => Campaign_Compatibility::get_meta_single( $meta, 'normal_label_badge', '' ),
			'checkout_btn_text'     => Campaign_Compatibility::get_meta_single( $meta, 'checkout_btn_text', '' ),
			'no_thanks_button_text' => Campaign_Compatibility::get_meta_single( $meta, 'no_thanks_button_text', '' ),
			'product_tag_text'      => Campaign_Compatibility::get_meta_single( $meta, 'product_tag_text', '' ),
			'countdown_title'       => Campaign_Compatibility::get_meta_single( $meta, 'countdown_timer_prefix', '' ),
			'free_shipping_message' => Campaign_Compatibility::get_meta_single( $meta, 'free_shipping_label', __( 'Free shipping included', 'revenue' ) ),
		);

		$set_props['design_settings'] = array(
			'template_id'   => 'normal_discount_classic',
			'template_type' => 'light',
			'theme_colors'  => '#e64e35',
			'template_size' => 'medium',
		);

		$set_props['countdown_settings'] = Campaign_Meta_Mapper::hydrate_countdown_settings( $meta );

		$set_props['placement_settings'] = Placement_Compatibility::hydrate_placement_settings( $campaign_id, $set_props, $meta, $db );

		if ( empty( $set_props['offer_items'] ) ) {
			$set_props['offer_items'] = self::hydrate_offer_items( $products, $campaign_id );
		}

		$legacy_template = sanitize_key( (string) ( $set_props['template_id'] ?? '' ) );
		if ( '' === $legacy_template || 'normal_discount' === $legacy_template || 'template1' === $legacy_template ) {
			$set_props['template_id'] = 'normal_discount_classic';
		}

		$set_props['is_legacy'] = true;

		return $set_props;
	}

	/**
	 * Adjusts the normal discount template view model for legacy compatibility.
	 *
	 * @param array $model    Built view model.
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	public static function adjust_normal_view_model( array $model, array $campaign ): array {
		if ( empty( $campaign['is_legacy'] ) ) {
			return $model;
		}

		if ( ! empty( $model['products'] ) && is_array( $model['products'] ) ) {
			$model['products'] = self::normalize_legacy_model_products( $model['products'] );
		}

		$badge_text = (string) ( $campaign['text_settings']['badge_text'] ?? '' );
		if ( '' !== $badge_text && ! empty( $model['products'] ) ) {
			foreach ( $model['products'] as &$product ) {
				if ( empty( $product['badge'] ) ) {
					$product['badge'] = $badge_text;
				}
			}
			unset( $product );
		}

		return $model;
	}

	/**
	 * Determine whether campaign data is already in v3 canonical form.
	 *
	 * @param array $set_props Campaign properties.
	 * @return bool
	 */
	private static function is_already_canonical( array $set_props ): bool {
		if ( empty( $set_props['campaign_version'] ) || version_compare( (string) $set_props['campaign_version'], '3.0.0', '<' ) ) {
			return false;
		}

		$settings = is_array( $set_props['campaign_settings'] ?? null ) ? $set_props['campaign_settings'] : array();
		if ( ! empty( $settings['products'] ) && is_array( $settings['products'] ) ) {
			return true;
		}

		$offer_all = is_array( $settings['offer_all'] ?? null ) ? $settings['offer_all'] : array();
		if ( ! empty( $offer_all['offer_value'] ) || ! empty( $offer_all['offer_type'] ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Build grouped promotion offers from legacy offer rows.
	 *
	 * @param array $offers Legacy offers.
	 * @return array
	 */
	public static function build_promotion_offers_from_legacy_offers( array $offers ): array {
		$promotion_offers = array();
		$offer_id         = 1;
		$helper           = \Revenue\Includes\Campaigns\Campaign_Data_Helper::instance();

		foreach ( $offers as $offer ) {
			if ( ! is_array( $offer ) ) {
				continue;
			}

			$offer_products = array();
			foreach ( (array) ( $offer['products'] ?? array() ) as $prod_id ) {
				$prod_id      = (int) $prod_id;
				$variation_id = 0;
				$parent_id    = $prod_id;

				if ( function_exists( 'wc_get_product' ) ) {
					$product_obj = wc_get_product( $prod_id );
					if ( $product_obj && $product_obj->is_type( 'variation' ) ) {
						$parent_id    = (int) $product_obj->get_parent_id();
						$variation_id = $prod_id;
					}
				}

				$offer_products[] = array(
					'id'           => $parent_id,
					'product_id'   => $parent_id,
					'variation_id' => $variation_id,
				);
			}

			$discount_fields = $helper->normalize_discount_fields(
				(string) ( $offer['type'] ?? 'percentage' ),
				$offer['value'] ?? 0
			);

			$promotion_offers[] = array(
				'id'             => $offer_id,
				'products'       => $offer_products,
				'quantity'       => max( 1, (int) ( $offer['quantity'] ?? 1 ) ),
				'discount_type'  => $discount_fields['type'],
				'discount_value' => $discount_fields['value'],
				'badge'          => (string) ( $offer['tags'] ?? '' ),
			);
			++$offer_id;
		}

		return $promotion_offers;
	}

	/**
	 * Hydrate promotion offer groups for API/builder consumers.
	 *
	 * @param array $promotion_offers Offer groups.
	 * @return array
	 */
	public static function hydrate_promotion_offers_for_response( array $promotion_offers ): array {
		$helper   = \Revenue\Includes\Campaigns\Campaign_Data_Helper::instance();
		$hydrated = array();

		foreach ( array_values( $promotion_offers ) as $index => $offer ) {
			if ( ! is_array( $offer ) ) {
				continue;
			}

			$discount_fields = $helper->normalize_discount_fields(
				(string) ( $offer['discount_type'] ?? $offer['type'] ?? 'percentage' ),
				$offer['discount_value'] ?? $offer['value'] ?? 0
			);

			$hydrated[] = array(
				'id'             => (int) ( $offer['id'] ?? ( $index + 1 ) ),
				'products'       => $helper->hydrate_product_rows( (array) ( $offer['products'] ?? array() ), false ),
				'quantity'       => max( 1, (int) ( $offer['quantity'] ?? 1 ) ),
				'discount_type'  => $discount_fields['type'],
				'discount_value' => $discount_fields['value'],
				'badge'          => (string) ( $offer['badge'] ?? '' ),
			);
		}

		return $hydrated;
	}

	/**
	 * Flatten hydrated promotion offers into canonical product rows.
	 *
	 * @param array $promotion_offers Hydrated offer groups.
	 * @return array
	 */
	public static function flatten_promotion_offers_to_products( array $promotion_offers ): array {
		$products = array();

		foreach ( array_values( $promotion_offers ) as $offer_index => $offer ) {
			if ( ! is_array( $offer ) ) {
				continue;
			}

			foreach ( (array) ( $offer['products'] ?? array() ) as $product ) {
				if ( ! is_array( $product ) ) {
					continue;
				}

				$products[] = array_merge(
					$product,
					array(
						'quantity'       => max( 1, (int) ( $offer['quantity'] ?? 1 ) ),
						'discount_type'  => sanitize_key( (string) ( $offer['discount_type'] ?? 'percentage' ) ),
						'discount_value' => (float) ( $offer['discount_value'] ?? 0 ),
						'badge'          => (string) ( $offer['badge'] ?? '' ),
						'sort_order'     => (int) $offer_index,
					)
				);
			}
		}

		return $products;
	}

	/**
	 * Convert legacy offer rows into v3 product rows.
	 *
	 * @param array $offers Legacy offers.
	 * @return array
	 */
	private static function hydrate_products_from_offers( array $offers ): array {
		$products = array();
		$helper   = \Revenue\Includes\Campaigns\Campaign_Data_Helper::instance();

		foreach ( $offers as $offer ) {
			if ( ! is_array( $offer ) ) {
				continue;
			}

			$offered_products = (array) ( $offer['products'] ?? array() );
			foreach ( $offered_products as $prod_id ) {
				$prod_id      = (int) $prod_id;
				$variation_id = 0;
				$parent_id    = $prod_id;

				if ( function_exists( 'wc_get_product' ) ) {
					$product_obj = wc_get_product( $prod_id );
					if ( $product_obj && $product_obj->is_type( 'variation' ) ) {
						$parent_id    = (int) $product_obj->get_parent_id();
						$variation_id = $prod_id;
					}
				}

				$discount_fields = $helper->normalize_discount_fields(
					(string) ( $offer['type'] ?? 'percentage' ),
					$offer['value'] ?? 0
				);

				$products[] = array(
					'id'             => $parent_id,
					'product_id'     => $parent_id,
					'variation_id'   => $variation_id,
					'quantity'       => max( 1, (int) ( $offer['quantity'] ?? 1 ) ),
					'discount_type'  => $discount_fields['type'],
					'discount_value' => $discount_fields['value'],
					'badge'          => (string) ( $offer['tags'] ?? '' ),
					'sort_order'     => count( $products ),
				);
			}
		}

		return $products;
	}

	/**
	 * Hydrate offer item rows from legacy product settings.
	 *
	 * @param array $products    Hydrated products.
	 * @param int   $campaign_id Campaign ID.
	 * @return array
	 */
	private static function hydrate_offer_items( array $products, int $campaign_id ): array {
		$offer_items = array();
		$item_id     = 1;

		foreach ( $products as $prod ) {
			$offer_items[] = array(
				'id'             => $item_id,
				'item_id'        => $item_id,
				'campaign_id'    => $campaign_id,
				'item_type'      => 'offer',
				'item_order'     => $prod['sort_order'],
				'sort_order'     => $prod['sort_order'],
				'product_id'     => $prod['product_id'],
				'variation_id'   => $prod['variation_id'],
				'quantity'       => $prod['quantity'],
				'discount_type'  => $prod['discount_type'],
				'discount_value' => $prod['discount_value'],
				'group_index'    => 0,
				'is_required'    => 0,
				'item_data'      => null,
				'extra_data'     => array(),
			);
			++$item_id;
		}

		return $offer_items;
	}

	/**
	 * Normalize legacy model product rows so variation IDs map to parent products.
	 *
	 * @param array $items Model rows.
	 * @return array
	 */
	private static function normalize_legacy_model_products( array $items ): array {
		foreach ( $items as &$item ) {
			$product_id = (int) ( $item['id'] ?? $item['product_id'] ?? 0 );
			if ( $product_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
				continue;
			}

			$product = wc_get_product( $product_id );
			if ( ! $product || ! $product->is_type( 'variation' ) || ! $product->get_parent_id() ) {
				continue;
			}

			$parent_id      = (int) $product->get_parent_id();
			$parent_product = wc_get_product( $parent_id );
			if ( ! $parent_product ) {
				continue;
			}

			$item['id']   = $parent_id;
			$item['name'] = (string) $parent_product->get_name();
		}
		unset( $item );

		return $items;
	}
}
