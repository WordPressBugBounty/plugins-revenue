<?php
/**
 * Buy X Get Y legacy compatibility integration.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Integrations\Legacy;

use Revenue\Includes\Campaigns\Campaign_Module_Map;
use Revenue\Includes\Utils\Legacy\Campaign_Compatibility;
use Revenue\Includes\Utils\Legacy\Placement_Compatibility;
use Revenue\Includes\Utils\Legacy\Template_Compatibility;
use Revenue\Includes\Utils\Legacy\Campaign_Meta_Mapper;

defined( 'ABSPATH' ) || exit;


class Buy_X_Get_Y_Legacy_Compatibility {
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

		$x_products = self::hydrate_x_products_from_triggers( (array) ( $set_props['campaign_trigger_items'] ?? array() ) );
		$y_products = self::hydrate_y_products_from_offers( $offers );

		if ( empty( $y_products ) ) {
			$y_products = self::hydrate_y_products_from_triggers( (array) ( $set_props['campaign_trigger_items'] ?? array() ) );
		}

		$x_ids      = self::collect_product_ids( $x_products );
		$y_products = self::dedupe_products_against_ids( $y_products, $x_ids );

		$offer_all_fields = $helper->normalize_discount_fields(
			(string) Campaign_Compatibility::get_meta_single( $meta, 'offer_all_type', 'percentage' ),
			Campaign_Compatibility::get_meta_single( $meta, 'offer_all_value', 0 )
		);
		$offer_all        = array(
			'offer_value' => $offer_all_fields['value'],
			'offer_type'  => $offer_all_fields['type'],
		);

		$trigger_ids = array();
		foreach ( $x_products as $product ) {
			$id = (int) ( $product['product_id'] ?? 0 );
			if ( $id > 0 ) {
				$trigger_ids[] = $id;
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
			$trigger_type = ! empty( $trigger_ids ) ? 'campaign_plus_specific_products' : 'specific_products';
		}

		$animation_enabled = 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'animated_add_to_cart_enabled', 'no' );
		$animation_type    = $animation_enabled ? Campaign_Compatibility::get_meta_single( $meta, 'add_to_cart_animation_type', 'none' ) : 'none';
		$animation_delay   = (int) Campaign_Compatibility::get_meta_single( $meta, 'add_to_cart_animation_start_delay', 0 );

		$set_props['campaign_settings'] = array(
			'pricing_basis'                  => \Revenue\Includes\Utils\Campaign_Pricing_Util::PRICE_BASIS_REGULAR_PRICE,
			'x_products'                     => $x_products,
			'y_products'                     => $y_products,
			'offer_on'                       => self::detect_offer_on( $y_products, $offer_all ),
			'offer_all'                      => $offer_all,
			'trigger_settings'               => array(
				'trigger_type'                => $trigger_type,
				'trigger_ids'                 => $trigger_ids,
				'trigger_exclude_product_ids' => $exclude_ids,
			),
			'free_shipping_enabled'          => 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'free_shipping_enabled', 'no' ),
			'allow_quantity'                 => 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'quantity_selector_enabled', 'no' ),
			'skip_add_to_cart'               => 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'skip_add_to_cart', 'no' ),
			'disable_coupon_field'           => 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'disable_coupon_field', 'no' ),
			// Shadowed on this path by the canonical in_cart_behavior below, kept for types that only write the v2 alias.
			'offered_product_on_cart_action' => Campaign_Compatibility::get_meta_single( $meta, 'offered_product_on_cart_action', 'do_nothing' ),
			//  offered_product_click_action is for compatibility with v2. our new key is product_click_action.
			'product_click_action'           => Campaign_Compatibility::get_meta_single( $meta, 'offered_product_click_action', 'go_to_product_page' ),
			'animation_type'                 => $animation_type,
			'animation_loop_delay'           => $animation_delay,
			// Default is do_nothing like every other campaign type; hide_campaign here was an outlier.
			'in_cart_behavior'               => Campaign_Compatibility::get_meta_single( $meta, 'in_cart_behavior', 'do_nothing' ),
		);

		$set_props['text_settings'] = Campaign_Compatibility::drop_untranslated_text(
			array(
				'heading'               => Campaign_Compatibility::get_meta_single( $meta, 'banner_heading', __( 'Buy X Get Y', 'revenue' ) ),
				'subheading'            => Campaign_Compatibility::get_meta_single( $meta, 'banner_subheading', '' ),
				'button_text'           => Campaign_Compatibility::get_meta_single( $meta, 'add_to_cart_btn_text', __( 'Add to Cart', 'revenue' ) ),
				// Legacy meta key is free_shipping_label, but we are using free_shipping_message in v3 canonical form.
				// so we convert the db meta of free_shipping_label to free_shipping_message here.
				'free_shipping_message' => Campaign_Compatibility::get_meta_single( $meta, 'free_shipping_label', __( 'Free Shipping', 'revenue' ) ),
			)
		);

		$template_id                  = self::resolve_template_id( $set_props, $meta );
		$set_props['design_settings'] = array(
			'template_id'   => $template_id,
			'template_type' => 'light',
			'theme_colors'  => '#e64e35',
			'template_size' => 'medium',
		);

		$set_props['countdown_settings']        = array_merge(
			Campaign_Meta_Mapper::hydrate_countdown_settings( $meta ),
			array( 'message' => Campaign_Compatibility::get_meta_single( $meta, 'countdown_timer_prefix', '' ) )
		);
		$set_props['placement_settings']        = Placement_Compatibility::hydrate_placement_settings( $campaign_id, $set_props, $meta, $db );
		$set_props['campaign_trigger_relation'] = self::sanitize_trigger_relation( $set_props['campaign_trigger_relation'] ?? 'or' );
		$set_props['campaign_trigger_items']    = self::build_trigger_items_from_xy( $x_products, $y_products );
		$set_props['offer_items']               = self::hydrate_offer_items_from_y_products( $y_products, $campaign_id, $offer_all );
		$set_props['template_id']               = $template_id;
		$set_props['is_legacy']                 = true;

		return $set_props;
	}

	/**
	 * Filter BXGY template trigger rows by campaign_trigger_relation on the storefront.
	 *
	 * @param array $model    Built view model.
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	public static function filter_bxgy_view_model_trigger_relation( array $model, array $campaign ): array {
		$settings            = is_array( $campaign['campaign_settings'] ?? null ) ? $campaign['campaign_settings'] : array();
		$trigger_settings    = is_array( $settings['trigger_settings'] ?? null ) ? $settings['trigger_settings'] : array();
		$legacy_trigger_type = sanitize_key( (string) ( $campaign['campaign_trigger_type'] ?? '' ) );
		$trigger_type        = sanitize_key( (string) ( $trigger_settings['trigger_type'] ?? '' ) );

		$is_category = in_array( $legacy_trigger_type, array( 'category', 'all_products' ), true )
			|| in_array( $trigger_type, array( 'all_products', 'product_categories', 'category', 'campaign_plus_product_categories' ), true );

		if ( $is_category ) {
			return $model;
		}

		$relation = self::sanitize_trigger_relation( $campaign['campaign_trigger_relation'] ?? 'or' );
		if ( 'and' === $relation ) {
			return $model;
		}

		$trigger_products = (array) ( $model['campaign_settings']['trigger_products'] ?? array() );
		if ( count( $trigger_products ) <= 1 ) {
			return $model;
		}

		$current_product_id = self::resolve_current_product_id();
		if ( $current_product_id <= 0 ) {
			return $model;
		}

		$trigger_items = (array) ( $campaign['campaign_trigger_items'] ?? array() );
		if ( empty( $trigger_items ) ) {
			return $model;
		}

		$filtered     = \Revenue\Includes\Utils\Product_Utility::instance()->getTriggerProductsData(
			$trigger_items,
			$relation,
			$current_product_id,
			false
		);
		$filtered_ids = array_map(
			static function ( $row ) {
				return (int) ( $row['item_id'] ?? 0 );
			},
			$filtered
		);
		$filtered_ids = array_values( array_filter( $filtered_ids ) );
		if ( empty( $filtered_ids ) ) {
			$model['campaign_settings']['trigger_products'] = array();
			return $model;
		}

		$model['campaign_settings']['trigger_products'] = array_values(
			array_filter(
				$trigger_products,
				static function ( $row ) use ( $filtered_ids ) {
					$product_id = (int) ( $row['product_id'] ?? $row['item_id'] ?? 0 );
					return in_array( $product_id, $filtered_ids, true );
				}
			)
		);

		return $model;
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
		return ! empty( $settings['x_products'] ) && ! empty( $settings['y_products'] );
	}

	/**
	 * Normalize trigger relation to and|or.
	 *
	 * @param mixed $relation Raw relation.
	 * @return string
	 */
	public static function sanitize_trigger_relation( $relation ): string {
		$relation = strtolower( sanitize_text_field( (string) $relation ) );
		return in_array( $relation, array( 'and', 'or' ), true ) ? $relation : 'or';
	}

	/**
	 * Build X-side product rows from legacy trigger items.
	 *
	 * @param array $triggers Trigger rows.
	 * @return array
	 */
	private static function hydrate_x_products_from_triggers( array $triggers ): array {
		$products = array();
		$helper   = \Revenue\Includes\Campaigns\Campaign_Data_Helper::instance();

		foreach ( $triggers as $trigger ) {
			if ( ! is_array( $trigger ) ) {
				continue;
			}

			$role = sanitize_key( (string) ( $trigger['item_role'] ?? $trigger['role'] ?? '' ) );
			if ( 'bxgy_y' === $role ) {
				continue;
			}

			$item_id = (int) ( $trigger['item_id'] ?? 0 );
			if ( $item_id <= 0 ) {
				continue;
			}

			$variation_id = 0;
			$parent_id    = $item_id;
			if ( function_exists( 'wc_get_product' ) ) {
				$product_obj = wc_get_product( $item_id );
				if ( $product_obj && $product_obj->is_type( 'variation' ) ) {
					$parent_id    = (int) $product_obj->get_parent_id();
					$variation_id = $item_id;
				}
			}

			$products[] = array(
				'id'             => $parent_id,
				'product_id'     => $parent_id,
				'variation_id'   => $variation_id,
				'quantity'       => max( 1, (int) ( $trigger['item_quantity'] ?? $trigger['quantity'] ?? 1 ) ),
				'discount_type'  => 'percentage',
				'discount_value' => 0,
				'sort_order'     => count( $products ),
			);
		}

		return $helper->normalize_product_rows( $products );
	}

	/**
	 * Build Y-side product rows from legacy offers meta.
	 *
	 * @param array $offers Legacy offers.
	 * @return array
	 */
	private static function hydrate_y_products_from_offers( array $offers ): array {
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
	 * Fallback Y rows from trigger items with bxgy_y role.
	 *
	 * @param array $triggers Trigger rows.
	 * @return array
	 */
	private static function hydrate_y_products_from_triggers( array $triggers ): array {
		$products = array();
		$helper   = \Revenue\Includes\Campaigns\Campaign_Data_Helper::instance();

		foreach ( $triggers as $trigger ) {
			if ( ! is_array( $trigger ) ) {
				continue;
			}

			$role = sanitize_key( (string) ( $trigger['item_role'] ?? $trigger['role'] ?? '' ) );
			if ( 'bxgy_y' !== $role ) {
				continue;
			}

			$item_id = (int) ( $trigger['item_id'] ?? 0 );
			if ( $item_id <= 0 ) {
				continue;
			}

			$discount_fields = $helper->normalize_discount_fields(
				(string) ( $trigger['discount_type'] ?? $trigger['type'] ?? 'percentage' ),
				$trigger['discount_value'] ?? $trigger['value'] ?? 0
			);

			$products[] = array(
				'product_id'     => $item_id,
				'variation_id'   => (int) ( $trigger['variation_id'] ?? 0 ),
				'quantity'       => max( 1, (int) ( $trigger['item_quantity'] ?? $trigger['quantity'] ?? 1 ) ),
				'discount_type'  => $discount_fields['type'],
				'discount_value' => $discount_fields['value'],
				'sort_order'     => count( $products ),
			);
		}

		return $helper->normalize_product_rows( $products );
	}

	/**
	 * Collect parent product IDs from normalized rows.
	 *
	 * @param array $products Product rows.
	 * @return array<int, bool>
	 */
	private static function collect_product_ids( array $products ): array {
		$ids = array();
		foreach ( $products as $product ) {
			$id = (int) ( $product['product_id'] ?? 0 );
			if ( $id > 0 ) {
				$ids[ $id ] = true;
			}
		}
		return $ids;
	}

	/**
	 * Remove rows whose parent ID is in the exclusion set.
	 *
	 * @param array              $products Product rows.
	 * @param array<int, bool>   $exclude_ids IDs to exclude.
	 * @return array
	 */
	private static function dedupe_products_against_ids( array $products, array $exclude_ids ): array {
		if ( empty( $exclude_ids ) ) {
			return $products;
		}

		return array_values(
			array_filter(
				$products,
				static function ( $product ) use ( $exclude_ids ) {
					$id = (int) ( $product['product_id'] ?? 0 );
					return $id > 0 && ! isset( $exclude_ids[ $id ] );
				}
			)
		);
	}

	/**
	 * Detect whether Y discounts are per-product or global.
	 *
	 * @param array $y_products Y rows.
	 * @param array $offer_all  Global offer.
	 * @return string
	 */
	private static function detect_offer_on( array $y_products, array $offer_all ): string {
		if ( empty( $y_products ) ) {
			return 'all_product';
		}

		$all_type  = sanitize_key( (string) ( $offer_all['offer_type'] ?? 'percentage' ) );
		$all_value = (float) ( $offer_all['offer_value'] ?? 0 );

		foreach ( $y_products as $product ) {
			$type  = sanitize_key( (string) ( $product['discount_type'] ?? 'percentage' ) );
			$value = (float) ( $product['discount_value'] ?? 0 );
			if ( $type !== $all_type || $value !== $all_value ) {
				return 'specific_product';
			}
		}

		return 'all_product';
	}

	/**
	 * Build campaign_trigger_items with bxgy_x / bxgy_y roles.
	 *
	 * @param array $x_products X rows.
	 * @param array $y_products Y rows.
	 * @return array
	 */
	private static function build_trigger_items_from_xy( array $x_products, array $y_products ): array {
		$rows = array();

		foreach ( $x_products as $index => $product ) {
			$item_id = (int) ( $product['product_id'] ?? 0 );
			if ( $item_id <= 0 ) {
				continue;
			}
			$rows[] = array(
				'item_id'        => $item_id,
				'item_type'      => 'products',
				'variation_id'   => (int) ( $product['variation_id'] ?? 0 ),
				'item_quantity'  => (string) max( 1, (int) ( $product['quantity'] ?? 1 ) ),
				'quantity'       => max( 1, (int) ( $product['quantity'] ?? 1 ) ),
				'discount_type'  => $product['discount_type'] ?? 'percentage',
				'discount_value' => (float) ( $product['discount_value'] ?? 0 ),
				'item_role'      => 'bxgy_x',
				'role'           => 'bxgy_x',
				'sort_order'     => (int) ( $product['sort_order'] ?? $index ),
			);
		}

		foreach ( $y_products as $index => $product ) {
			$item_id = (int) ( $product['product_id'] ?? 0 );
			if ( $item_id <= 0 ) {
				continue;
			}
			$rows[] = array(
				'item_id'        => $item_id,
				'item_type'      => 'products',
				'variation_id'   => (int) ( $product['variation_id'] ?? 0 ),
				'item_quantity'  => (string) max( 1, (int) ( $product['quantity'] ?? 1 ) ),
				'quantity'       => max( 1, (int) ( $product['quantity'] ?? 1 ) ),
				'discount_type'  => $product['discount_type'] ?? 'percentage',
				'discount_value' => (float) ( $product['discount_value'] ?? 0 ),
				'item_role'      => 'bxgy_y',
				'role'           => 'bxgy_y',
				'sort_order'     => (int) ( $product['sort_order'] ?? $index ),
			);
		}

		return $rows;
	}

	/**
	 * Hydrate offer item rows from Y products.
	 *
	 * @param array $y_products  Y rows.
	 * @param int   $campaign_id Campaign ID.
	 * @param array $offer_all   Global offer defaults.
	 * @return array
	 */
	private static function hydrate_offer_items_from_y_products( array $y_products, int $campaign_id, array $offer_all ): array {
		$offer_items = array();
		$item_id     = 1;

		foreach ( $y_products as $index => $product ) {
			$product_id = (int) ( $product['product_id'] ?? 0 );
			if ( $product_id <= 0 ) {
				continue;
			}

			$offer_items[] = array(
				'id'             => $item_id,
				'item_id'        => $item_id,
				'campaign_id'    => $campaign_id,
				'item_type'      => 'bxgy_y',
				'item_order'     => (int) ( $product['sort_order'] ?? $index ),
				'sort_order'     => (int) ( $product['sort_order'] ?? $index ),
				'product_id'     => $product_id,
				'variation_id'   => (int) ( $product['variation_id'] ?? 0 ),
				'quantity'       => max( 1, (int) ( $product['quantity'] ?? 1 ) ),
				'discount_type'  => $product['discount_type'] ?? ( $offer_all['offer_type'] ?? 'percentage' ),
				'discount_value' => (float) ( $product['discount_value'] ?? ( $offer_all['offer_value'] ?? 0 ) ),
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
		$builder_view    = sanitize_key( (string) Campaign_Compatibility::get_meta_single( $meta, 'campaign_builder_view', '' ) );

		if ( 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'free_shipping_enabled', 'no' ) && ( '' === $legacy_template || 'template1' === $legacy_template ) ) {
			return 'bxgy_with_free_shipping';
		}

		$map = array(
			'buy_x_get_y' => 'bxgy_list_layout',
			'template1'   => 'bxgy_list_layout',
			'template2'   => 'bxgy_combine_product_discount',
		);

		if ( isset( $map[ $legacy_template ] ) ) {
			return $map[ $legacy_template ];
		}

		// 'grid' was a v2 builder view, not a template id, so fall through to the default preset.
		if ( 'grid' === $builder_view ) {
			$legacy_template = '';
		}

		return Campaign_Module_Map::resolve_template_id(
			array(
				'campaign_type' => 'buy_x_get_y',
				'template_id'   => $legacy_template,
			)
		);
	}

	/**
	 * Resolve current storefront product ID for relation filtering.
	 *
	 * @return int
	 */
	private static function resolve_current_product_id(): int {
		if ( function_exists( 'is_product' ) && is_product() ) {
			return (int) get_queried_object_id();
		}

		return 0;
	}
}
