<?php
/**
 * Frequently Bought Together legacy compatibility integration.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Integrations\Legacy;

use Revenue\Includes\Utils\Legacy\Campaign_Compatibility;
use Revenue\Includes\Utils\Legacy\Placement_Compatibility;
use Revenue\Includes\Utils\Legacy\Template_Compatibility;
use Revenue\Includes\Utils\Legacy\Campaign_Meta_Mapper;

defined( 'ABSPATH' ) || exit;


class Frequently_Bought_Together_Legacy_Compatibility {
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

		$helper = \Revenue\Includes\Campaigns\Campaign_Data_Helper::instance();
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
		$trigger_type        = 'specific_products';
		if ( 'all_products' === $legacy_trigger_type ) {
			$trigger_type = 'all_products';
		} elseif ( 'category' === $legacy_trigger_type ) {
			$trigger_type = 'product_categories';
		} elseif ( 'products' === $legacy_trigger_type ) {
			$trigger_type = ! empty( $trigger_ids ) ? 'specific_products' : 'all_products';
		}

		$offer_all_fields = $helper->normalize_discount_fields(
			(string) Campaign_Compatibility::get_meta_single( $meta, 'offer_all_type', 'percentage' ),
			Campaign_Compatibility::get_meta_single( $meta, 'offer_all_value', 0 )
		);
		$offer_all        = array(
			'offer_value' => $offer_all_fields['value'],
			'offer_type'  => $offer_all_fields['type'],
		);

		$set_props['campaign_settings'] = array(
			'pricing_basis'                  => \Revenue\Includes\Utils\Campaign_Pricing_Util::PRICE_BASIS_REGULAR_PRICE,
			'products'                       => $products,
			'extra_products'                 => array(),
			'suggested_items'                => self::bootstrap_suggested_items( $products ),
			'trigger_settings'               => array(
				'trigger_type'                => $trigger_type,
				'trigger_ids'                 => $trigger_ids,
				'trigger_exclude_product_ids' => $exclude_ids,
			),
			'main_products_required_enabled' => 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'fbt_is_trigger_product_required', 'no' ),
			'offer_on_main_products_enabled' => self::detect_offer_on_main_products_enabled( $products ),
			'offer_all'                      => $offer_all,
			'gift_qualifying_min_quantity'   => max( 1, (int) Campaign_Compatibility::get_meta_single( $meta, 'gift_qualifying_min_quantity', 1 ) ),
			'free_shipping_enabled'          => 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'free_shipping_enabled', 'no' ),
			'allow_quantity'                 => 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'quantity_selector_enabled', 'no' ),
			'skip_add_to_cart'               => 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'skip_add_to_cart', 'no' ),
		);

		$set_props['text_settings'] = Campaign_Compatibility::drop_untranslated_text(
			array(
				'heading'     => Campaign_Compatibility::get_meta_single( $meta, 'banner_heading', __( 'Frequently Bought Together', 'revenue' ) ),
				'subheading'  => Campaign_Compatibility::get_meta_single( $meta, 'banner_subheading', '' ),
				'button_text' => Campaign_Compatibility::get_meta_single( $meta, 'add_to_cart_btn_text', __( 'Add to Cart', 'revenue' ) ),
			)
		);

		$template_id                  = self::resolve_template_id( $set_props, $meta );
		$set_props['design_settings'] = array(
			'template_id'   => $template_id,
			'template_type' => 'light',
			'theme_colors'  => '#111827',
			'template_size' => 'medium',
		);

		$set_props['countdown_settings']        = array_merge(
			Campaign_Meta_Mapper::hydrate_countdown_settings( $meta ),
			array( 'message' => Campaign_Compatibility::get_meta_single( $meta, 'countdown_timer_prefix', '' ) )
		);
		$set_props['placement_settings']        = Placement_Compatibility::hydrate_placement_settings( $campaign_id, $set_props, $meta, $db );
		$set_props['campaign_trigger_relation'] = Buy_X_Get_Y_Legacy_Compatibility::sanitize_trigger_relation( $set_props['campaign_trigger_relation'] ?? 'or' );
		$set_props['offer_items']               = self::hydrate_offer_items_from_products( $products, $campaign_id );
		$set_props['template_id']               = $template_id;
		$set_props['is_legacy']                 = true;

		return $set_props;
	}

	/**
	 * Determine whether campaign data is already in v3 canonical form.
	 *
	 * @param array $set_props Campaign properties.
	 * @return bool
	 */
	private static function is_already_canonical( array $set_props ): bool {
		if ( Campaign_Compatibility::is_native_v3_campaign( $set_props ) ) {
			return true;
		}

		$settings = is_array( $set_props['campaign_settings'] ?? null ) ? $set_props['campaign_settings'] : array();

		return ! empty( $settings['products'] ) && is_array( $settings['products'] );
	}

	/**
	 * Filter FBT template trigger rows by campaign_trigger_relation on the storefront.
	 *
	 * @param array $model    Built view model.
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	public static function filter_fbt_view_model_trigger_relation( array $model, array $campaign ): array {
		return Buy_X_Get_Y_Legacy_Compatibility::filter_bxgy_view_model_trigger_relation( $model, $campaign );
	}

	/**
	 * Build bundle product rows from legacy offers meta.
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

			$discount_fields = $helper->normalize_discount_fields(
				(string) ( $offer['type'] ?? 'percentage' ),
				$offer['value'] ?? 0
			);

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

				$products[] = array(
					'id'             => $parent_id,
					'product_id'     => $parent_id,
					'variation_id'   => $variation_id,
					'quantity'       => max( 1, (int) ( $offer['quantity'] ?? 1 ) ),
					'discount_type'  => $discount_fields['type'],
					'discount_value' => $discount_fields['value'],
					'sort_order'     => count( $products ),
				);
			}
		}

		return $helper->normalize_product_rows( $products );
	}

	/**
	 * Bootstrap a specific_products suggestion rule from legacy bundle rows.
	 *
	 * Stores product_id stubs at hydration time; prepare_response() fully hydrates
	 * suggested_product_list for the builder SelectionToken.
	 *
	 * @param array $products Normalized main product rows from offers[].
	 * @return array
	 */
	private static function bootstrap_suggested_items( array $products ): array {
		$list = array();

		foreach ( $products as $index => $product ) {
			$product_id   = (int) ( $product['product_id'] ?? 0 );
			$variation_id = (int) ( $product['variation_id'] ?? 0 );
			if ( $product_id <= 0 && $variation_id <= 0 ) {
				continue;
			}

			$list[] = array(
				'id'             => $variation_id ?: $product_id,
				'product_id'     => $product_id,
				'variation_id'   => $variation_id,
				'quantity'       => max( 1, (int) ( $product['quantity'] ?? 1 ) ),
				'sort_order'     => (int) ( $product['sort_order'] ?? $index ),
				'discount_type'  => (string) ( $product['discount_type'] ?? 'no_discount' ),
				'discount_value' => $product['discount_value'] ?? 0,
			);
		}

		if ( empty( $list ) ) {
			return array();
		}

		return array(
			array(
				'id'                     => 1,
				'suggested_product_type' => 'specific_products',
				'limit'                  => 1,
				'min_co_orders'          => 2,
				'suggested_product_list' => $list,
			),
		);
	}

	/**
	 * Whether a v2 bundle discounted its main products.
	 *
	 * v3 has no per-main-product discount, so any priced main row maps to the
	 * "apply discounts to main products" toggle being on.
	 *
	 * @param array $products Product rows.
	 * @return bool
	 */
	private static function detect_offer_on_main_products_enabled( array $products ): bool {
		foreach ( $products as $product ) {
			$type  = sanitize_key( (string) ( $product['discount_type'] ?? 'no_discount' ) );
			$value = (float) ( $product['discount_value'] ?? 0 );
			if ( \Revenue\Includes\Utils\Campaign_Pricing_Util::is_discount_active( $type, $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Hydrate offer item rows from FBT products.
	 *
	 * @param array $products    Product rows.
	 * @param int   $campaign_id Campaign ID.
	 * @return array
	 */
	private static function hydrate_offer_items_from_products( array $products, int $campaign_id ): array {
		$offer_items = array();
		$item_id     = 1;

		foreach ( $products as $index => $product ) {
			$product_id = (int) ( $product['product_id'] ?? 0 );
			if ( $product_id <= 0 ) {
				continue;
			}

			$offer_items[] = array(
				'id'             => $item_id,
				'item_id'        => $item_id,
				'campaign_id'    => $campaign_id,
				'item_type'      => 'fbt_product',
				'item_order'     => (int) ( $product['sort_order'] ?? $index ),
				'sort_order'     => (int) ( $product['sort_order'] ?? $index ),
				'product_id'     => $product_id,
				'variation_id'   => (int) ( $product['variation_id'] ?? 0 ),
				'quantity'       => max( 1, (int) ( $product['quantity'] ?? 1 ) ),
				'discount_type'  => $product['discount_type'] ?? 'percentage',
				'discount_value' => (float) ( $product['discount_value'] ?? 0 ),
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
	 * Resolve legacy template IDs to v3 presets.
	 *
	 * @param array $set_props Campaign properties.
	 * @param array $meta      Bulk meta array.
	 * @return string
	 */
	private static function resolve_template_id( array $set_props, array $meta ): string {
		$legacy_template = sanitize_key( (string) ( $set_props['template_id'] ?? '' ) );

		$map = array(
			'frequently_bought_together' => 'classic_fbt',
			'template1'                  => 'classic_fbt',
			'template2'                  => 'fbt_classic_layout',
		);

		if ( isset( $map[ $legacy_template ] ) ) {
			return $map[ $legacy_template ];
		}

		if ( '' === $legacy_template ) {
			return 'classic_fbt';
		}

		return $legacy_template;
	}
}
