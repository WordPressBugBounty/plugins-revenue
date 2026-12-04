<?php
/**
 * Volume legacy compatibility integration.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Integrations\Legacy;

use Revenue\Includes\Utils\Legacy\Campaign_Compatibility;
use Revenue\Includes\Utils\Legacy\Placement_Compatibility;
use Revenue\Includes\Utils\Legacy\Template_Compatibility;
use Revenue\Includes\Utils\Legacy\Campaign_Meta_Mapper;

defined( 'ABSPATH' ) || exit;


class Volume_Legacy_Compatibility {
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
		if ( 'category' === $legacy_trigger_type ) {
			$trigger_type = 'product_categories';
		} elseif ( 'all_products' === $legacy_trigger_type ) {
			$trigger_type = 'all_products';
		}

		$trigger_settings = array(
			'trigger_type'                => $trigger_type,
			'trigger_ids'                 => $trigger_ids,
			'trigger_exclude_product_ids' => $exclude_ids,
		);

		$legacy_free_shipping = 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'free_shipping_enabled', 'no' );
		$tiers                = self::hydrate_tiers_from_offers( $offers, $legacy_free_shipping );
		$extra_products_type  = 'none';
		$extra_products       = array();
		$upsell_products      = array();

		if ( 'free_gift' === Campaign_Compatibility::get_meta_single( $meta, 'reward_type', '' ) ) {
			$extra_products_type = 'free_gift';
		}

		if ( 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'upsell_products_status', 'no' ) ) {
			$upsell_products = self::hydrate_upsell_products( Campaign_Compatibility::get_meta_single( $meta, 'upsell_products', array() ) );
		}

		$set_props['campaign_settings'] = array(
			'pricing_basis'                     => \Revenue\Includes\Utils\Campaign_Pricing_Util::PRICE_BASIS_REGULAR_PRICE,
			'products'                          => array(),
			'trigger_settings'                  => $trigger_settings,
			'tiers'                             => $tiers,
			'extra_products_type'               => $extra_products_type,
			'extra_products'                    => $extra_products,
			'upsell_products'                   => $upsell_products,
			'free_shipping_enabled'             => $legacy_free_shipping,
			'allow_more_than_required_quantity' => 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'allow_more_than_required_quantity', 'no' ),
			'skip_add_to_cart'                  => 'yes' === Campaign_Compatibility::get_meta_single( $meta, 'skip_add_to_cart', 'no' ),
		);

		$set_props['text_settings'] = Campaign_Compatibility::drop_untranslated_text(
			array(
				'heading'               => Campaign_Compatibility::get_meta_single( $meta, 'banner_heading', __( 'Buy More, Save More', 'revenue' ) ),
				'subheading'            => Campaign_Compatibility::get_meta_single( $meta, 'banner_subheading', '' ),
				'button_text'           => Campaign_Compatibility::get_meta_single( $meta, 'add_to_cart_btn_text', __( 'Add to Cart', 'revenue' ) ),
				'badge_text'            => Campaign_Compatibility::get_meta_single( $meta, 'volume_label_badge', '' ),
				'checkout_btn_text'     => Campaign_Compatibility::get_meta_single( $meta, 'checkout_btn_text', '' ),
				'no_thanks_button_text' => Campaign_Compatibility::get_meta_single( $meta, 'no_thanks_button_text', '' ),
				'product_tag_text'      => Campaign_Compatibility::get_meta_single( $meta, 'product_tag_text', '' ),
				'countdown_title'       => Campaign_Compatibility::get_meta_single( $meta, 'countdown_timer_prefix', '' ),
				'free_shipping_message' => Campaign_Compatibility::get_meta_single( $meta, 'free_shipping_label', __( 'Free shipping included', 'revenue' ) ),
			)
		);

		$set_props['design_settings'] = array(
			'template_type' => 'light',
			'theme_colors'  => '#e64e35',
			'template_size' => 'medium',
		);

		$set_props['countdown_settings'] = Campaign_Meta_Mapper::hydrate_countdown_settings( $meta );
		$set_props['placement_settings'] = Placement_Compatibility::hydrate_placement_settings( $campaign_id, $set_props, $meta, $db );

		if ( empty( $set_props['offer_items'] ) ) {
			$set_props['offer_items'] = self::hydrate_offer_items_from_tiers( $tiers, $campaign_id );
		}

		$set_props['template_id'] = self::resolve_template_id( $set_props, $meta );
		$set_props['is_legacy']   = true;

		return $set_props;
	}

	/**
	 * Adjusts the volume discount template view model for legacy compatibility.
	 *
	 * @param array $model    Built view model.
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	public static function adjust_volume_view_model( array $model, array $campaign ): array {
		if ( empty( $campaign['is_legacy'] ) ) {
			return $model;
		}

		if ( empty( $model['campaign_settings']['tiers'] ) || ! is_array( $model['campaign_settings']['tiers'] ) ) {
			return $model;
		}

		$settings     = is_array( $campaign['campaign_settings'] ?? null ) ? $campaign['campaign_settings'] : array();
		$source_tiers = is_array( $settings['tiers'] ?? null ) ? $settings['tiers'] : array();

		foreach ( $model['campaign_settings']['tiers'] as $index => &$tier ) {
			$source = $source_tiers[ $index ] ?? array();
			if ( ! empty( $source['is_popular'] ) ) {
				$tier['is_popular'] = true;
			}
		}
		unset( $tier );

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
		return ! empty( $settings['tiers'] ) && is_array( $settings['tiers'] );
	}

	/**
	 * Convert legacy offer rows into v3 tier rows.
	 *
	 * @param array $offers        Legacy offers.
	 * @param bool  $free_shipping V2 campaign-wide free shipping, now carried per tier.
	 * @return array
	 */
	private static function hydrate_tiers_from_offers( array $offers, bool $free_shipping = false ): array {
		$tiers   = array();
		$tier_id = 1;
		$helper  = \Revenue\Includes\Campaigns\Campaign_Data_Helper::instance();

		foreach ( $offers as $offer ) {
			if ( ! is_array( $offer ) ) {
				continue;
			}

			$quantity        = max( 1, (int) ( $offer['quantity'] ?? 1 ) );
			$quantity_max    = max( $quantity, (int) ( $offer['quantity_max'] ?? $offer['max_quantity'] ?? $quantity ) );
			$discount_fields = $helper->normalize_discount_fields(
				(string) ( $offer['type'] ?? 'percentage' ),
				$offer['value'] ?? 0
			);

			$tier = array(
				'id'             => $tier_id,
				'sort_order'     => $tier_id - 1,
				'quantityMin'    => $quantity,
				'quantityMax'    => $quantity_max,
				'discount_type'  => $discount_fields['type'],
				'discount_value' => $discount_fields['value'],
				'title'          => (string) ( $offer['tags'] ?? '' ),
				'description'    => (string) ( $offer['desc'] ?? '' ),
				'isFreeShipping' => $free_shipping,
			);

			$tags = strtolower( trim( (string) ( $offer['tags'] ?? '' ) ) );
			if ( false !== strpos( $tags, 'popular' ) ) {
				$tier['is_popular'] = true;
			}

			if ( ! empty( $offer['add_gift_product_id'] ) ) {
				$tier['extra_products_type'] = 'free_gift';
				$tier['extra_products']      = array(
					array(
						'product_id' => (int) $offer['add_gift_product_id'],
						'quantity'   => 1,
					),
				);
			}

			$tiers[] = $tier;
			++$tier_id;
		}

		if ( empty( $tiers ) ) {
			$tiers[] = array(
				'id'             => 1,
				'sort_order'     => 0,
				'discount_type'  => 'percentage',
				'discount_value' => 0,
				'quantityMin'    => 1,
				'quantityMax'    => 1,
				'title'          => '',
				'isFreeShipping' => $free_shipping,
			);
		}

		return $tiers;
	}

	/**
	 * Map legacy upsell product rows.
	 *
	 * @param mixed $upsell_rows Legacy upsell rows.
	 * @return array
	 */
	private static function hydrate_upsell_products( $upsell_rows ): array {
		if ( ! is_array( $upsell_rows ) ) {
			return array();
		}

		$helper = \Revenue\Includes\Campaigns\Campaign_Data_Helper::instance();
		$mapped = array();
		foreach ( $upsell_rows as $upsell ) {
			if ( ! is_array( $upsell ) ) {
				continue;
			}

			$product_ids = (array) ( $upsell['products'] ?? array() );
			foreach ( $product_ids as $product_id ) {
				$product_id = (int) $product_id;
				if ( $product_id <= 0 ) {
					continue;
				}

				$discount_fields = $helper->normalize_discount_fields(
					(string) ( $upsell['type'] ?? 'percentage' ),
					$upsell['value'] ?? 0
				);

				$mapped[] = array(
					'product_id'     => $product_id,
					'quantity'       => max( 1, (int) ( $upsell['quantity'] ?? 1 ) ),
					'discount_type'  => $discount_fields['type'],
					'discount_value' => $discount_fields['value'],
				);
			}
		}

		return $mapped;
	}

	/**
	 * Hydrate offer item rows from tier extras.
	 *
	 * @param array $tiers       Hydrated tiers.
	 * @param int   $campaign_id Campaign ID.
	 * @return array
	 */
	private static function hydrate_offer_items_from_tiers( array $tiers, int $campaign_id ): array {
		$offer_items = array();
		$item_id     = 1;

		foreach ( $tiers as $tier_index => $tier ) {
			$tier_extra_type = $tier['extra_products_type'] ?? 'none';
			if ( 'none' === $tier_extra_type || empty( $tier['extra_products'] ) || ! is_array( $tier['extra_products'] ) ) {
				continue;
			}

			foreach ( $tier['extra_products'] as $product ) {
				$product_id = is_array( $product ) ? (int) ( $product['product_id'] ?? 0 ) : (int) $product;
				if ( $product_id <= 0 ) {
					continue;
				}

				$offer_items[] = array(
					'id'          => $item_id,
					'item_id'     => $item_id,
					'campaign_id' => $campaign_id,
					'item_type'   => $tier_extra_type,
					'item_order'  => (int) $tier_index,
					'sort_order'  => (int) $tier_index,
					'product_id'  => $product_id,
					'quantity'    => is_array( $product ) ? max( 1, (int) ( $product['quantity'] ?? 1 ) ) : 1,
					'group_index' => 0,
					'is_required' => 0,
					'item_data'   => null,
					'extra_data'  => array(),
				);
				++$item_id;
			}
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

		$map = array(
			'volume_discount'      => 'classic_volume_discount',
			'template1'            => 'classic_volume_discount',
			'template2'            => 'classic_volume_grid_layout',
			'volume_discount_grid' => 'classic_volume_grid_layout',
		);

		if ( isset( $map[ $legacy_template ] ) ) {
			return $map[ $legacy_template ];
		}

		if ( 'grid' === $builder_view ) {
			return 'classic_volume_grid_layout';
		}

		if ( '' === $legacy_template || 'volume_discount' === $legacy_template ) {
			return 'classic_volume_discount';
		}

		return $legacy_template;
	}
}
