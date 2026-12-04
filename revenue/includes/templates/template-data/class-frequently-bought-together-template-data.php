<?php
/**
 * Frequently Bought Together campaign view model data.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Templates\Template_Data;

use Revenue\Includes\Campaigns\Campaign_Data_Helper;
use Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry;
use Revenue\Includes\Extensions\Pricing\Fbt_Main_Products;
use Revenue\Includes\Utils\Campaign_Pricing_Util;

defined( 'ABSPATH' ) || exit;

/**
 * Builds frequently bought together specific template data.
 */
class Frequently_Bought_Together_Template_Data {

	/**
	 * When set (>0), overrides storefront context detection for builder preview.
	 *
	 * @var int
	 */
	protected static $forced_context_product_id = 0;

	/**
	 * Build frequently bought together discount data.
	 *
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	public static function build( array $campaign ): array {
		$resolved = apply_filters( 'revenue_fbt_template_data', null, $campaign );
		if ( null !== $resolved ) {
			return $resolved;
		}

		$settings       = self::strip_main_product_discounts( self::array_value( $campaign, 'campaign_settings' ) );
		$text           = self::array_value( $campaign, 'text_settings' );
		$design         = self::array_value( $campaign, 'design_settings' );
		$countdown      = self::array_value( $campaign, 'countdown_settings' );
		$products       = self::resolve_main_product_rows( $settings, $campaign );
		$extra_products = (array) apply_filters(
			'revenue_fbt_template_extra_rows',
			array(),
			$settings
		);
		self::prime_product_caches( $products, $extra_products );

		$regular_total = 0.0;
		$offered_total = 0.0;
		$items         = array();
		$extras        = array();

		$pricing_basis = (string) ( $settings['pricing_basis'] ?? 'active_price' );

		$offer_all             = is_array( $settings['offer_all'] ?? null ) ? $settings['offer_all'] : array();
		$global_discount_type  = sanitize_key( (string) ( $offer_all['offer_type'] ?? 'percentage' ) );
		$global_discount_value = max( 0.0, (float) ( $offer_all['offer_value'] ?? 0 ) );
		$is_global_fixed       = Campaign_Pricing_Entry::is_fixed( $global_discount_type ) && ! Campaign_Pricing_Entry::sets_price( $global_discount_type );
		$global_on             = Fbt_Main_Products::is_on( $settings, Fbt_Main_Products::DISCOUNTED );

		$global_discount_factor = 1.0;

		foreach ( $products as $row ) {
			$item = self::build_fbt_item_row(
				$row,
				$pricing_basis,
				$global_discount_factor,
				$is_global_fixed,
				$global_on,
				$global_discount_type,
				$global_discount_value
			);
			if ( null === $item ) {
				continue;
			}
			$regular_total += ( $item['regular'] * $item['quantity'] );
			$offered_total += ( $item['offered'] * $item['quantity'] );
			$items[]        = apply_filters( 'revenue_fbt_template_item', $item, $campaign, $row );
		}

		foreach ( $extra_products as $row ) {
			$item = apply_filters(
				'revenue_fbt_template_extra_item_data',
				null,
				$row,
				$pricing_basis
			);
			if ( null === $item ) {
				continue;
			}
			$extras[] = apply_filters( 'revenue_fbt_template_extra_item', $item, $campaign, $row );
		}

		// Resolve and merge dynamic suggested products into the items list.
		$suggested_items = self::resolve_suggested_items( $settings, $items, $global_discount_factor, $is_global_fixed, $campaign );

		foreach ( $suggested_items as $item ) {
			$regular_total += ( $item['regular'] * $item['quantity'] );
			$offered_total += ( $item['offered'] * $item['quantity'] );
			$items[]        = apply_filters( 'revenue_fbt_template_suggested_item', $item, $campaign );
		}

		$savings_amount  = max( 0.0, $regular_total - $offered_total );
		$savings_percent = $regular_total > 0 ? round( ( $savings_amount / $regular_total ) * 100 ) : 0;
		$countdown_msg   = (string) ( $countdown['message'] ?? '' );
		$show_quantity   = ! array_key_exists( 'allow_quantity', $settings ) || false !== $settings['allow_quantity'];
		$shipping_msg    = (string) ( $text['free_shipping_message'] ?? '' );

		$model = array(
			'campaign_id'        => (int) ( $campaign['id'] ?? 0 ),
			'campaign_type'      => 'frequently_bought_together',
			'template_id'        => self::resolve_template_id( $campaign, $design ),
			'design_settings'    => array(
				'template_id'   => self::resolve_template_id( $campaign, $design ),
				'theme_color'   => (string) ( $design['theme_colors'] ?? '#111827' ),
				'template_type' => (string) ( $design['template_type'] ?? 'light' ),
				'template_size' => (string) ( $design['template_size'] ?? 'medium' ),
			),
			'campaign_settings'  => array(
				'show_quantity'                  => $show_quantity,
				'allow_quantity'                 => $show_quantity,
				'pricing_basis'                  => 'regular_price' === $pricing_basis ? 'regular_price' : 'active_price',
				'free_shipping_enabled'          => false,
				'gift_qualifying_min_quantity'   => 1,
				'main_products_required_enabled' => false,
				'product_click_action'           => sanitize_key( (string) ( $settings['product_click_action'] ?? 'go_to_product_page' ) ),
				'animation_type'                 => sanitize_key( (string) ( $settings['animation_type'] ?? 'none' ) ),
				'animation_loop_delay'           => max( 0, (int) ( $settings['animation_loop_delay'] ?? 0 ) ),
				'items'                          => array_values( $items ),
				'extras'                         => array_values( $extras ),
				'global_discount_type'           => $global_discount_type,
				'global_discount_value'          => $global_discount_value,
				'global_discount_raw_value'      => $global_discount_value,
				'offer_on_main_products_enabled' => $global_on ? 1 : 0,
			),
			'countdown_settings' => array(
				'show_countdown'    => ! empty( $countdown['enabled'] ),
				'countdown_message' => $countdown_msg ?: __( 'Hurry up! Offer ends in:', 'revenue' ),
				'duration_minutes'  => (int) ( $countdown['duration_minutes'] ?? 0 ),
			),
			'text_settings'      => array(
				'title'                      => (string) ( $text['heading'] ?? '' ),
				'subtitle'                   => (string) ( $text['subheading'] ?? '' ),
				'button_text'                => (string) ( $text['button_text'] ?? '' ),
				'badge_text'                 => (string) ( $text['badge_text'] ?? '' ),
				'total_price_title'          => (string) ( $text['total_price_title'] ?? __( 'Total Price', 'revenue' ) ),
				'free_gift_message'          => (string) ( $text['free_gift_message'] ?? '' ),
				'free_gift_unlocked_message' => (string) ( $text['free_gift_unlocked_message'] ?? '' ),
				'fbt_empty_message'          => (string) ( $text['fbt_empty_message'] ?? '' ),
				'free_shipping_message'      => $shipping_msg,
			),
			'pricing_settings'   => array(
				'regular_total'   => (float) $regular_total,
				'offered_total'   => (float) $offered_total,
				'savings_amount'  => (float) $savings_amount,
				'savings_percent' => (int) $savings_percent,
			),
		);

		return apply_filters( 'revenue_fbt_template_view_model', $model, $campaign );
	}

	/**
	 * Build the FBT view model for a forced context product (admin preview).
	 *
	 * @param array $campaign            Campaign payload.
	 * @param int   $context_product_id  Preview / PDP product ID.
	 * @return array
	 */
	public static function build_for_context( array $campaign, int $context_product_id ): array {
		self::$forced_context_product_id = max( 0, $context_product_id );

		try {
			return self::build( $campaign );
		} finally {
			self::$forced_context_product_id = 0;
		}
	}

	protected static function array_value( array $array, string $key ): array {
		return is_array( $array[ $key ] ?? null ) ? $array[ $key ] : array();
	}

	/**
	 * Drop per-row discounts from the FBT main product rows.
	 *
	 * Main products are discounted only by offer_all while "Apply discounts to main products" is on;
	 * older saves seeded products[] from offer_all and would discount with the toggle off.
	 *
	 * @param array $settings Campaign settings.
	 * @return array
	 */
	public static function strip_main_product_discounts( array $settings ): array {
		if ( empty( $settings['products'] ) || ! is_array( $settings['products'] ) ) {
			return $settings;
		}

		foreach ( $settings['products'] as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$row['discount_type']  = 'no_discount';
			$row['discount_value'] = 0;
			if ( isset( $row['variation_discounts'] ) ) {
				$row['variation_discounts'] = array();
			}

			$settings['products'][ $index ] = $row;
		}

		return $settings;
	}

	/**
	 * Campaign payload with FBT main product row discounts stripped.
	 *
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	public static function without_main_product_discounts( array $campaign ): array {
		if ( ! is_array( $campaign['campaign_settings'] ?? null ) ) {
			return $campaign;
		}

		$campaign['campaign_settings'] = self::strip_main_product_discounts( $campaign['campaign_settings'] );

		return $campaign;
	}

	protected static function is_configured_discount( string $discount_type, float $discount_value ): bool {
		return Campaign_Pricing_Util::is_discount_active( $discount_type, $discount_value );
	}

	/**
	 * Resolve the FBT template id from campaign / design settings.
	 *
	 * Any stored id passes through unchanged; only an empty id falls back to `classic_fbt`.
	 *
	 * @param array $campaign Campaign payload.
	 * @param array $design   Design settings payload.
	 * @return string
	 */
	protected static function resolve_template_id( array $campaign, array $design ): string {
		$raw = (string) (
			$design['template_id']
			?? $campaign['template_id']
			?? ''
		);

		$raw = sanitize_key( $raw );

		if ( '' === $raw ) {
			return 'classic_fbt';
		}

		return $raw;
	}

	private static function build_fbt_item_row(
		array $row,
		string $pricing_basis = 'active_price',
		float $global_discount_factor = 1.0,
		bool $is_global_fixed = false,
		bool $global_on = false,
		string $global_discount_type = 'percentage',
		float $global_discount_value = 0.0
	) {

		$product = self::resolve_product( $row );
		if ( ! $product ) {
			return null;
		}

		$quantity      = max( 1, (int) ( $row['quantity'] ?? 1 ) );
		$discount_raw  = max( 0.0, (float) ( $row['discount_value'] ?? 0 ) );
		$discount_type = sanitize_key( (string) ( $row['discount_type'] ?? 'percentage' ) );
		$base_price    = self::resolve_base_price( $product, $pricing_basis );

		$has_specific_rule = self::is_configured_discount( $discount_type, $discount_raw );
		$is_context        = ! empty( $row['is_context_product'] );
		$is_suggested      = ! empty( $row['is_suggested'] );
		$is_checked        = array_key_exists( 'is_checked', $row ) ? (bool) $row['is_checked'] : ! $is_suggested;
		$qualifies         = $is_context ? $global_on : ! $has_specific_rule;

		$has_global_offer = self::is_configured_discount( $global_discount_type, $global_discount_value );
		if ( $has_global_offer && $qualifies ) {
			$offered_price      = Campaign_Pricing_Util::calculate_unit_price_after_discount(
				$base_price,
				$quantity,
				$quantity,
				$global_discount_type,
				$global_discount_value
			);
			$row_discount_type  = $global_discount_type;
			$row_discount_value = $global_discount_value;
		} else {
			$offered_price      = Campaign_Pricing_Util::calculate_unit_price_after_discount(
				$base_price,
				$quantity,
				$quantity,
				$discount_type,
				$discount_raw
			);
			$row_discount_type  = $discount_type;
			$row_discount_value = $discount_raw;
		}
		$display_prices = Campaign_Pricing_Util::display_price_pair( $product, $base_price, $offered_price );

		return array(
			'product_id'                => (int) $product->get_id(),
			'variation_id'              => (int) ( $product->is_type( 'variation' ) ? $product->get_id() : ( $row['variation_id'] ?? 0 ) ),
			'title'                     => self::resolve_item_title( $product, $row ),
			'name'                      => self::resolve_item_title( $product, $row ),
			'thumbnail'                 => self::resolve_product_image( $product ),
			'image'                     => self::resolve_product_image( $product ),
			'url'                       => (string) $product->get_permalink(),
			'regular'                   => (float) $display_prices['display_base_price'],
			'regular_price'             => (float) $display_prices['display_base_price'],
			'offered'                   => (float) $display_prices['display_offered_price'],
			'price'                     => (float) $display_prices['display_offered_price'],
			'offered_price'             => (float) $display_prices['display_offered_price'],
			'raw_regular_price'         => (float) $base_price,
			'raw_offered_price'         => (float) $offered_price,
			'discount_type'             => $row_discount_type,
			'discount_value'            => $row_discount_value,
			'variation_discounts'       => (array) ( $row['variation_discounts'] ?? array() ),
			'quantity'                  => $quantity,
			'is_variable'               => $product->is_type( 'variable' ) || $product->is_type( 'variation' ),
			'is_context_product'        => $is_context,
			'is_suggested'              => $is_suggested,
			'is_checked'                => $is_checked,
			'global_discount_qualifies' => $is_global_fixed && $qualifies,
			'options'                   => self::resolve_display_options( $product ),
			'variation_selector'        => self::build_selector_data(
				$product,
				array(
					'allowed_variation_ids' => (array) ( $row['allowed_variation_ids'] ?? array() ),
					'offered_price'         => (float) $offered_price,
					'price_mode'            => ! empty( $row['variation_discounts'] ) ? 'discount_map' : 'static_offered',
					'variation_discounts'   => (array) ( $row['variation_discounts'] ?? array() ),
					'discount_type'         => $row_discount_type,
					'discount_value'        => $row_discount_value,
					'pricing_basis'         => $pricing_basis,
					'quantity'              => $quantity,
				)
			),
		);
	}

	/**
	 * Resolve parent/variation IDs for a configured row.
	 *
	 * @param \WC_Product $product Resolved WooCommerce product.
	 * @param array       $row     Configured row.
	 * @return array{product_id:int,variation_id:int}
	 */
	public static function resolve_row_product_identity( \WC_Product $product, array $row ): array {
		$parent_id    = (int) ( $row['product_id'] ?? 0 );
		$variation_id = (int) ( $row['variation_id'] ?? 0 );

		if ( $product->is_type( 'variation' ) ) {
			return array(
				'product_id'   => $parent_id > 0 ? $parent_id : (int) $product->get_parent_id(),
				'variation_id' => $variation_id > 0 ? $variation_id : (int) $product->get_id(),
			);
		}

		if ( $product->is_type( 'variable' ) ) {
			return array(
				'product_id'   => (int) $product->get_id(),
				'variation_id' => $variation_id,
			);
		}

		return array(
			'product_id'   => (int) $product->get_id(),
			'variation_id' => 0,
		);
	}

	public static function resolve_product( array $row ) {
		$product_id = (int) ( $row['variation_id'] ?? 0 );
		$product_id = $product_id > 0 ? $product_id : (int) ( $row['product_id'] ?? $row['id'] ?? 0 );
		if ( $product_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		return wc_get_product( $product_id );
	}

	protected static function prime_product_caches( array $products, array $extras ): void {
		$product_ids = array();
		foreach ( array_merge( $products, $extras ) as $row ) {
			$parent_id    = (int) ( $row['product_id'] ?? $row['id'] ?? 0 );
			$variation_id = (int) ( $row['variation_id'] ?? 0 );

			if ( $parent_id > 0 ) {
				$product_ids[] = $parent_id;
			}
			if ( $variation_id > 0 ) {
				$product_ids[] = $variation_id;
			}
		}

		$product_ids = array_values( array_unique( $product_ids ) );
		if ( empty( $product_ids ) ) {
			return;
		}

		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $product_ids, false, true );
		}
	}

	public static function resolve_base_price( \WC_Product $product, string $pricing_basis = 'active_price' ): float {
		if ( 'regular_price' === $pricing_basis ) {
			$regular = (float) ( '' !== (string) $product->get_regular_price() ? $product->get_regular_price() : $product->get_price() );
			return $regular;
		}
		return (float) $product->get_price();
	}

	public static function resolve_product_image( \WC_Product $product ): string {
		return wp_get_attachment_image_url( $product->get_image_id(), 'full' ) ?: wc_placeholder_img_src();
	}

	public static function resolve_item_title( \WC_Product $product, array $row = array() ): string {
		$title = (string) $product->get_name();

		if ( ! empty( $row['allowed_variation_ids'] ) && $product->is_type( 'variation' ) ) {
			$parent_product = wc_get_product( $product->get_parent_id() );
			if ( $parent_product instanceof \WC_Product ) {
				$title = (string) $parent_product->get_name();
			}
		}

		return (string) apply_filters(
			'revenue_campaign_product_title',
			$title,
			array(
				'product' => $product,
				'row'     => $row,
				'context' => 'frequently_bought_together',
			)
		);
	}

	public static function resolve_display_options( \WC_Product $product ): array {
		if ( ! $product->is_type( 'variation' ) ) {
			return array();
		}

		$options = array();
		foreach ( (array) $product->get_attributes() as $name => $value ) {
			$options[] = array(
				'label' => (string) wc_attribute_label( str_replace( 'attribute_', '', (string) $name ) ),
				'value' => (string) $value,
			);
		}

		return $options;
	}

	public static function group_rows_by_parent( array $rows ): array {
		$grouped = array();
		$result  = array();

		foreach ( $rows as $row ) {
			$variation_id = (int) ( $row['variation_id'] ?? 0 );
			$parent_id    = (int) ( $row['product_id'] ?? 0 );
			if ( $variation_id <= 0 || $parent_id <= 0 ) {
				$result[] = $row;
				continue;
			}

			$key = 'parent_' . $parent_id;
			if ( ! isset( $grouped[ $key ] ) ) {
				$grouped[ $key ] = array(
					'base' => $row,
					'rows' => array(),
				);
			}

			$grouped[ $key ]['rows'][] = $row;
		}

		foreach ( $grouped as $group ) {
			$rows_in_group = $group['rows'];

			usort(
				$rows_in_group,
				static function ( array $a, array $b ): int {
					return (int) ( $a['sort_order'] ?? 0 ) <=> (int) ( $b['sort_order'] ?? 0 );
				}
			);

			$base_row            = $group['base'];
			$allowed             = array();
			$variation_discounts = array();
			foreach ( $rows_in_group as $entry ) {
				$variation_id = (int) ( $entry['variation_id'] ?? 0 );
				if ( $variation_id > 0 ) {
					$allowed[]                            = $variation_id;
					$variation_discounts[ $variation_id ] = array(
						'discount_type'  => sanitize_key( (string) ( $entry['discount_type'] ?? 'percentage' ) ),
						'discount_value' => max( 0.0, (float) ( $entry['discount_value'] ?? 0 ) ),
					);
				}
			}

			$base_row['variation_id']          = (int) ( $allowed[0] ?? 0 );
			$base_row['allowed_variation_ids'] = array_values( array_unique( $allowed ) );
			$base_row['variation_discounts']   = $variation_discounts;
			$base_row['quantity']              = max( 1, (int) ( $base_row['quantity'] ?? 1 ) );
			$result[]                          = $base_row;
		}

		usort(
			$result,
			static function ( array $a, array $b ): int {
				return (int) ( $a['sort_order'] ?? 0 ) <=> (int) ( $b['sort_order'] ?? 0 );
			}
		);

		return $result;
	}

	/**
	 * Resolve main rows for template rendering.
	 *
	 * Configured products supply the main rows; extensions may replace or add rows.
	 *
	 * @param array $settings Campaign settings array.
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	private static function resolve_main_product_rows( array $settings, array $campaign = array() ): array {
		$rows = array_values( (array) ( $settings['products'] ?? array() ) );

		$current_product_id = self::get_current_product_id( $settings, $campaign );
		$is_forced_context  = self::$forced_context_product_id > 0;

		if ( empty( $rows ) && $is_forced_context ) {
			// No builder products: fall back to the forced context product (preview toolbar).
			$seed = self::resolve_discount_seed_for_product( $rows, $current_product_id, $settings );
			$rows = array(
				array(
					'product_id'         => $current_product_id,
					'variation_id'       => 0,
					'quantity'           => max( 1, (int) ( $seed['quantity'] ?? 1 ) ),
					'discount_type'      => sanitize_key( (string) ( $seed['discount_type'] ?? 'percentage' ) ),
					'discount_value'     => max( 0.0, (float) ( $seed['discount_value'] ?? 0 ) ),
					'sort_order'         => 0,
					'is_context_product' => true,
				),
			);
		} elseif ( ! empty( $rows ) ) {
			// Builder products are used as-is; the first is marked as the context product.
			$rows[0]['is_context_product'] = true;
		}

		$rows = (array) apply_filters(
			'revenue_fbt_template_main_rows',
			$rows,
			$settings,
			$campaign,
			$current_product_id
		);

		$rows = (array) apply_filters(
			'revenue_fbt_template_required_rows',
			$rows,
			$settings,
			$campaign,
			$current_product_id
		);

		return self::group_rows_by_parent( $rows );
	}

	/**
	 * Resolve discount/qty seed for a context product from products[] or offer_all.
	 *
	 * @param array $rows               Configured discount rows.
	 * @param int   $context_product_id Context product ID.
	 * @param array $settings           Campaign settings.
	 * @return array
	 */
	private static function resolve_discount_seed_for_product( array $rows, int $context_product_id, array $settings ): array {
		return (array) apply_filters(
			'revenue_fbt_template_context_seed',
			array(
				'quantity'       => 1,
				'discount_type'  => 'no_discount',
				'discount_value' => 0.0,
			),
			$settings
		);
	}

	public static function build_selector_data( \WC_Product $product, array $args = array() ): array {
		$variable_product = null;
		$default_values   = array();

		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent instanceof \WC_Product && $parent->is_type( 'variable' ) ) {
				$variable_product = $parent;
				foreach ( (array) $product->get_attributes() as $key => $val ) {
					$normalized_key = self::normalize_variation_attribute_key( (string) $key );
					if ( '' === $normalized_key ) {
						continue;
					}
					$default_values[ $normalized_key ] = (string) $val;
				}
			}
		} elseif ( $product->is_type( 'variable' ) ) {
			$variable_product = $product;
		}

		if ( ! ( $variable_product instanceof \WC_Product ) ) {
			return array();
		}

		$allowed_ids = array_map( 'intval', (array) ( $args['allowed_variation_ids'] ?? array() ) );
		if ( empty( $allowed_ids ) && $product->is_type( 'variation' ) ) {
			$allowed_ids = array( (int) $product->get_id() );
		}
		$allow_all      = empty( $allowed_ids );
		$offered        = (float) ( $args['offered_price'] ?? 0.0 );
		$price_mode     = sanitize_key( (string) ( $args['price_mode'] ?? 'static_offered' ) );
		$price_map      = is_array( $args['variation_discounts'] ?? null ) ? $args['variation_discounts'] : array();
		$discount_type  = sanitize_key( (string) ( $args['discount_type'] ?? 'percentage' ) );
		$discount_value = (float) ( $args['discount_value'] ?? 0.0 );

		$attributes = array();
		$axis_keys  = array();
		$variations = array();

		foreach ( (array) $variable_product->get_variation_attributes() as $attr_name => $values ) {
			$key = self::normalize_variation_attribute_key( (string) $attr_name );
			if ( '' === $key ) {
				continue;
			}
			$attributes[ $key ] = array(
				'slug'    => $key,
				'name'    => 'attribute_' . $key,
				'label'   => wc_attribute_label( $attr_name ),
				'options' => self::build_attribute_options( $key, (array) $values, $variable_product ),
				'value'   => (string) ( $default_values[ $key ] ?? '' ),
			);
			$axis_keys[ $key ]  = true;
		}

		foreach ( (array) $variable_product->get_available_variations() as $variation ) {
			$variation_id = (int) ( $variation['variation_id'] ?? 0 );
			if ( ! $allow_all && ! in_array( $variation_id, $allowed_ids, true ) ) {
				continue;
			}

			$attrs = array();
			foreach ( (array) ( $variation['attributes'] ?? array() ) as $name => $value ) {
				$key = self::normalize_variation_attribute_key( (string) $name );
				if ( '' === $key || ! isset( $axis_keys[ $key ] ) ) {
					continue;
				}
				$attrs[ $key ] = (string) $value;
			}

			$pricing_basis     = sanitize_key( (string) ( $args['pricing_basis'] ?? 'active_price' ) );
			$variation_product = wc_get_product( $variation_id );
			if ( ! $variation_product instanceof \WC_Product ) {
				continue;
			}
			$regular_price = self::resolve_base_price( $variation_product, $pricing_basis );
			$offered_price = self::resolve_offered_price(
				$regular_price,
				$variation_id,
				$price_mode,
				$offered,
				$price_map,
				$discount_type,
				$discount_value,
				max( 1, (int) ( $args['quantity'] ?? 1 ) )
			);

			$is_free        = (float) $offered_price <= 0.0;
			$display_prices = Campaign_Pricing_Util::display_price_pair( $variation_product, $regular_price, $offered_price );
			$variations[]   = array(
				'id'                => $variation_id,
				'raw_regular_price' => $regular_price,
				'raw_offered_price' => ( $offered_price > 0.0 || $is_free ) ? $offered_price : $regular_price,
				'regular_price'     => (float) $display_prices['display_base_price'],
				'offered_price'     => (float) $display_prices['display_offered_price'],
				'image_url'         => (string) ( $variation['image']['src'] ?? '' ),
				'attributes'        => $attrs,
			);
		}

		// Start on a real variation (Woo default, else the first one), so the JS never blanks an invalid mix.
		if ( empty( $default_values ) ) {
			foreach ( (array) $variable_product->get_default_attributes() as $name => $value ) {
				$key = self::normalize_variation_attribute_key( (string) $name );
				if ( '' !== $key && '' !== (string) $value ) {
					$default_values[ $key ] = (string) $value;
				}
			}
		}
		$default_variation = null;
		foreach ( $variations as $variation ) {
			$matches = true;
			foreach ( $default_values as $key => $value ) {
				$actual = (string) ( $variation['attributes'][ $key ] ?? '' );
				if ( '' !== $actual && $actual !== $value ) {
					$matches = false;
					break;
				}
			}
			if ( $matches ) {
				$default_variation = $variation;
				break;
			}
		}
		if ( null === $default_variation && ! empty( $variations ) ) {
			$default_variation = $variations[0];
		}
		foreach ( (array) ( $default_variation['attributes'] ?? array() ) as $key => $value ) {
			if ( isset( $attributes[ $key ] ) && '' !== $value ) {
				$attributes[ $key ]['value'] = (string) $value;
			}
		}

		foreach ( $attributes as $key => $attribute ) {
			$allowed_values = array();
			foreach ( $variations as $variation ) {
				$value = (string) ( $variation['attributes'][ $key ] ?? '' );
				if ( '' !== $value ) {
					$allowed_values[ $value ] = true;
				}
			}

			if ( empty( $allowed_values ) ) {
				continue;
			}

			$options = array_values(
				array_filter(
					(array) ( $attribute['options'] ?? array() ),
					static function ( $option ) use ( $allowed_values ): bool {
						$value = is_array( $option ) ? (string) ( $option['value'] ?? '' ) : (string) $option;
						return '' !== $value && isset( $allowed_values[ $value ] );
					}
				)
			);

			$attributes[ $key ]['options'] = $options;
			$option_values                 = array_values(
				array_filter(
					array_map(
						static function ( $option ): string {
							return is_array( $option ) ? (string) ( $option['value'] ?? '' ) : (string) $option;
						},
						$options
					)
				)
			);

			if ( ! in_array( (string) ( $attributes[ $key ]['value'] ?? '' ), $option_values, true ) ) {
				$attributes[ $key ]['value'] = (string) ( $option_values[0] ?? '' );
			}
		}

		return array(
			'attributes' => array_values( $attributes ),
			'variations' => $variations,
		);
	}

	private static function normalize_variation_attribute_key( string $raw_key ): string {
		$key = sanitize_title( str_replace( 'attribute_', '', $raw_key ) );
		return is_string( $key ) ? trim( $key ) : '';
	}

	private static function build_attribute_options( string $attribute_key, array $values, \WC_Product $variable_product ): array {
		$clean_values = array_values(
			array_filter(
				array_map( 'strval', $values ),
				static function ( string $value ): bool {
					return '' !== $value;
				}
			)
		);

		if ( empty( $clean_values ) ) {
			return array();
		}

		$options = array();
		if ( taxonomy_exists( $attribute_key ) ) {
			$terms = wc_get_product_terms(
				$variable_product->get_id(),
				$attribute_key,
				array( 'fields' => 'all' )
			);
			foreach ( (array) $terms as $term ) {
				$slug = (string) ( $term->slug ?? '' );
				if ( '' === $slug || ! in_array( $slug, $clean_values, true ) ) {
					continue;
				}
				$options[] = array(
					'value' => $slug,
					'label' => (string) apply_filters( 'woocommerce_variation_option_name', (string) ( $term->name ?? '' ), $term, $attribute_key, $variable_product ),
				);
			}
			return $options;
		}

		foreach ( $clean_values as $value ) {
			$options[] = array(
				'value' => $value,
				'label' => (string) apply_filters( 'woocommerce_variation_option_name', $value, null, $attribute_key, $variable_product ),
			);
		}

		return $options;
	}

	private static function resolve_offered_price( float $regular_price, int $variation_id, string $price_mode, float $default_offered, array $price_map, string $discount_type = 'percentage', float $discount_value = 0.0, int $quantity = 1 ): float {
		if ( 'discount_map' !== $price_mode ) {
			if ( Campaign_Pricing_Entry::sets_price( $discount_type ) ) {
				return $default_offered;
			}
			return Campaign_Pricing_Util::calculate_unit_price_after_discount(
				$regular_price,
				$quantity,
				$quantity,
				$discount_type,
				$discount_value
			);
		}

		$mapped      = is_array( $price_map[ $variation_id ] ?? null ) ? (array) $price_map[ $variation_id ] : array();
		$mapped_type = sanitize_key( (string) ( $mapped['discount_type'] ?? '' ) );
		$mapped_val  = max( 0.0, (float) ( $mapped['discount_value'] ?? 0 ) );

		if ( '' === $mapped_type ) {
			if ( Campaign_Pricing_Entry::sets_price( $discount_type ) ) {
				return $default_offered;
			}
			return Campaign_Pricing_Util::calculate_unit_price_after_discount(
				$regular_price,
				$quantity,
				$quantity,
				$discount_type,
				$discount_value
			);
		}

		return Campaign_Pricing_Util::calculate_unit_price_after_discount(
			$regular_price,
			$quantity,
			$quantity,
			$mapped_type,
			$mapped_val
		);
	}

	/**
	 * Resolve dynamic suggested items for the current product page context into FBT item rows.
	 *
	 * Resolution is delegated to Fbt_Suggested_Items_Service.
	 *
	 * @param array $settings       Campaign settings array.
	 * @param array $existing_items Already-built main FBT item rows (used for dedup).
	 * @param float $global_discount_factor Shared discount factor.
	 * @param bool  $is_global_fixed Whether the shared discount is fixed.
	 * @param array $campaign Campaign payload.
	 * @return array Ready-to-render FBT item rows.
	 */
	protected static function resolve_suggested_items(
		array $settings,
		array $existing_items,
		float $global_discount_factor = 1.0,
		bool $is_global_fixed = false,
		array $campaign = array()
	): array {
		$suggested_config = array_values( (array) ( $settings['suggested_items'] ?? array() ) );
		if ( empty( $suggested_config ) || ! function_exists( 'wc_get_product' ) ) {
			return array();
		}

		$context_product_id = self::get_current_product_id( $settings, $campaign );
		$context_product_id = (int) apply_filters( 'revenue_fbt_context_product_id', $context_product_id, $settings );

		if ( $context_product_id <= 0 ) {
			return array();
		}

		$context_product = wc_get_product( $context_product_id );
		if ( ! ( $context_product instanceof \WC_Product ) ) {
			return array();
		}

		$excluded_ids = array();
		foreach ( $existing_items as $existing ) {
			$pid = (int) ( $existing['product_id'] ?? 0 );
			if ( $pid > 0 ) {
				$excluded_ids[] = $pid;
			}
		}
		foreach ( (array) ( $settings['extra_products'] ?? array() ) as $extra ) {
			$pid = (int) ( $extra['product_id'] ?? $extra['id'] ?? 0 );
			if ( $pid > 0 ) {
				$excluded_ids[] = $pid;
			}
		}

		$service     = new \Revenue\Includes\Services\Fbt_Suggested_Items_Service();
		$product_ids = $service->resolve( $settings, $excluded_ids, $context_product );
		if ( empty( $product_ids ) ) {
			return array();
		}

		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $product_ids, false, true );
		}

		$specific_discounts = self::resolve_specific_suggested_item_discounts( $suggested_config );

		// Hydrate each resolved product ID into a FBT item row.
		$items       = array();
		$sort_offset = count( $existing_items );

		foreach ( $product_ids as $product_id ) {
			$row = array(
				'product_id'   => (int) $product_id,
				'variation_id' => 0,
				'quantity'     => 1,
				'sort_order'   => $sort_offset++,
				'is_suggested' => true,
			);
			if ( isset( $specific_discounts[ (int) $product_id ] ) ) {
				$row = array_merge( $row, $specific_discounts[ (int) $product_id ] );
			}

			$item = self::build_suggested_item_row(
				$row,
				$settings,
				$global_discount_factor,
				$is_global_fixed
			);
			if ( null !== $item ) {
				$items[] = $item;
			}
		}

		return $items;
	}

	/**
	 * Build a product_id => {discount_type, discount_value} lookup from `specific_products` rules.
	 * Dynamic suggestion types have no per-product discount and are skipped.
	 *
	 * @param array $suggested_config Raw `settings['suggested_items']` rules.
	 * @return array<int, array{discount_type: string, discount_value: float}>
	 */
	private static function resolve_specific_suggested_item_discounts( array $suggested_config ): array {
		$lookup = array();

		foreach ( $suggested_config as $rule ) {
			if ( ! is_array( $rule ) || 'specific_products' !== sanitize_key( (string) ( $rule['suggested_product_type'] ?? '' ) ) ) {
				continue;
			}

			foreach ( (array) ( $rule['suggested_product_list'] ?? array() ) as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}

				$product_id     = (int) ( $entry['product_id'] ?? $entry['id'] ?? 0 );
				$discount_type  = sanitize_key( (string) ( $entry['discount_type'] ?? 'no_discount' ) );
				$discount_value = (float) ( $entry['discount_value'] ?? 0 );
				if ( $product_id <= 0 || ! self::is_configured_discount( $discount_type, $discount_value ) ) {
					continue;
				}

				$lookup[ $product_id ] = array(
					'discount_type'  => $discount_type,
					'discount_value' => $discount_value,
				);
			}
		}

		return $lookup;
	}

	/**
	 * The current single-product ID, or a fallback (request, cart, first configured product) on shortcode, cart or checkout pages.
	 *
	 * @param array $settings Campaign settings array.
	 * @param array $campaign Campaign payload.
	 * @return int
	 */
	protected static function get_current_product_id( array $settings = array(), array $campaign = array() ): int {
		if ( self::$forced_context_product_id > 0 ) {
			return self::$forced_context_product_id;
		}

		// Extensions may resolve additional contexts; forced preview always takes precedence.
		$resolved = apply_filters( 'revenue_fbt_template_context_product_id', null, $settings, $campaign );
		if ( null !== $resolved ) {
			return max( 0, (int) $resolved );
		}

		$campaign_product_ids = array();
		$campaign_products    = array_values( (array) ( $settings['products'] ?? array() ) );
		foreach ( $campaign_products as $row ) {
			$pid = (int) ( $row['product_id'] ?? $row['id'] ?? 0 );
			if ( $pid > 0 ) {
				$campaign_product_ids[ $pid ] = true;
			}
		}

		$trigger_settings = is_array( $settings['trigger_settings'] ?? null ) ? $settings['trigger_settings'] : array();
		$trigger_ids      = array_values( (array) ( $trigger_settings['trigger_ids'] ?? array() ) );
		foreach ( $trigger_ids as $trigger_id ) {
			$trigger_id = (int) $trigger_id;
			if ( $trigger_id > 0 ) {
				$campaign_product_ids[ $trigger_id ] = true;
			}
		}

		if ( empty( $campaign_product_ids ) ) {
			return 0;
		}

		// Fallback 1: check explicit request parameters (perfect for shortcode attributes passed in AJAX or query string).
		if ( isset( $_REQUEST['product_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only product lookup, value is cast to int
			$req_id = (int) $_REQUEST['product_id']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only product lookup, value is cast to int
			if ( $req_id > 0 && isset( $campaign_product_ids[ $req_id ] ) ) {
				return $req_id;
			}
		}

		// Fallback 2: check single product page context.
		if ( function_exists( 'is_product' ) && is_product() ) {
			$queried_id = (int) get_queried_object_id();
			if ( $queried_id > 0 && isset( $campaign_product_ids[ $queried_id ] ) ) {
				return $queried_id;
			}
		}

		// Fallback 3: check global $post during template rendering.
		global $post;
		if ( $post instanceof \WP_Post && 'product' === $post->post_type ) {
			$post_id = (int) $post->ID;
			if ( $post_id > 0 && isset( $campaign_product_ids[ $post_id ] ) ) {
				return $post_id;
			}
		}

		// Fallback 4: check global $product object.
		global $product;
		if ( $product instanceof \WC_Product ) {
			$prod_id = (int) $product->get_id();
			if ( $prod_id > 0 && isset( $campaign_product_ids[ $prod_id ] ) ) {
				return $prod_id;
			}
		}

		// The thank-you page uses the authorized order after checkout empties the cart.
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			foreach ( \Revenue\Includes\Runtime\Frontend_Runtime::instance()->get_order_context_product_ids() as $order_product_id ) {
				if ( isset( $campaign_product_ids[ $order_product_id ] ) ) {
					return (int) $order_product_id;
				}
			}
			return 0;
		}

		// Fallback 5: check Cart items (highly useful for Cart / Checkout placements).
		if ( function_exists( 'WC' ) && WC()->cart ) {
			$cart = WC()->cart;
			if ( ! $cart->is_empty() ) {
				$highest_price = -1.0;
				$target_id     = 0;
				foreach ( $cart->get_cart() as $cart_item ) {
					$cart_prod = $cart_item['data'] ?? null;
					if ( $cart_prod instanceof \WC_Product ) {
						$product_id = (int) $cart_prod->get_id();

						// Seed MUST be one of the campaign's main products.
						if ( ! isset( $campaign_product_ids[ $product_id ] ) ) {
							continue;
						}

						$price = (float) $cart_prod->get_price();
						if ( $price > $highest_price ) {
							$highest_price = $price;
							$target_id     = $product_id;
						}
					}
				}
				if ( $target_id > 0 ) {
					return $target_id;
				}
			}
		}

		// Fallback 6: check Campaign's own configured main products (default to the first one).
		$first_row = is_array( $campaign_products[0] ?? null ) ? $campaign_products[0] : array();
		$first_id  = (int) ( $first_row['product_id'] ?? $first_row['id'] ?? 0 );
		if ( $first_id > 0 ) {
			return $first_id;
		}

		return 0;
	}

	/**
	 * Build a single FBT item row for a dynamically-resolved suggested product.
	 *
	 * Gets the global `offer_all` discount; initial checked state follows `fbt_default_selection`.
	 *
	 * @param array $row      Minimal row with product_id, quantity, is_suggested.
	 * @param array $settings Campaign settings.
	 * @return array|null
	 */
	private static function build_suggested_item_row(
		array $row,
		array $settings = array(),
		float $global_discount_factor = 1.0,
		bool $is_global_fixed = false
	) {
		$product = self::resolve_product( $row );
		if ( ! $product ) {
			return null;
		}

		// Skip variable products that expose no purchasable variations.
		if ( $product->is_type( 'variable' ) && empty( $product->get_children() ) ) {
			return null;
		}

		// Only purchasable, in-stock, published, visible products are suggested.
		if ( ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return null;
		}
		if ( 'publish' !== $product->get_status() || 'hidden' === $product->get_catalog_visibility() ) {
			return null;
		}

		$pricing_basis     = (string) ( $settings['pricing_basis'] ?? 'active_price' );
		$quantity          = max( 1, (int) ( $row['quantity'] ?? 1 ) );
		$base_price        = self::resolve_base_price( $product, $pricing_basis );
		$row_discount_type = sanitize_key( (string) ( $row['discount_type'] ?? 'no_discount' ) );
		$has_row_discount  = self::is_configured_discount( $row_discount_type, (float) ( $row['discount_value'] ?? 0 ) );

		if ( $has_row_discount ) {
			$discount_type    = $row_discount_type;
			$discount_value   = (float) $row['discount_value'];
			$has_global_offer = false;
		} else {
			$offer_all        = is_array( $settings['offer_all'] ?? null ) ? $settings['offer_all'] : array();
			$discount_fields  = Campaign_Data_Helper::instance()->normalize_discount_fields(
				(string) ( $offer_all['offer_type'] ?? 'percentage' ),
				$offer_all['offer_value'] ?? 0
			);
			$discount_type    = $discount_fields['type'];
			$discount_value   = $discount_fields['value'];
			$has_global_offer = self::is_configured_discount( $discount_type, $discount_value );
		}

		$has_offer      = $has_row_discount || $has_global_offer;
		$offered_price  = $has_offer
			? Campaign_Pricing_Util::calculate_discounted_price( $base_price, $discount_type, $discount_value )
			: (float) $base_price;
		$display_prices = Campaign_Pricing_Util::display_price_pair( $product, $base_price, $offered_price );
		$is_preselected = 'single' !== sanitize_key( (string) ( $settings['fbt_default_selection'] ?? 'all' ) );

		return array(
			'product_id'                => (int) $product->get_id(),
			'variation_id'              => 0,
			'title'                     => (string) $product->get_name(),
			'name'                      => (string) $product->get_name(),
			'thumbnail'                 => self::resolve_product_image( $product ),
			'image'                     => self::resolve_product_image( $product ),
			'url'                       => (string) $product->get_permalink(),
			'regular'                   => (float) $display_prices['display_base_price'],
			'regular_price'             => (float) $display_prices['display_base_price'],
			'offered'                   => (float) $display_prices['display_offered_price'],
			'price'                     => (float) $display_prices['display_offered_price'],
			'offered_price'             => (float) $display_prices['display_offered_price'],
			'raw_regular_price'         => (float) $base_price,
			'raw_offered_price'         => (float) $offered_price,
			'discount_type'             => $has_offer ? $discount_type : 'no_discount',
			'discount_value'            => $has_offer ? $discount_value : 0.0,
			'quantity'                  => $quantity,
			'is_variable'               => $product->is_type( 'variable' ),
			'is_suggested'              => true,
			'preselected'               => $is_preselected,
			'is_checked'                => $is_preselected,
			'global_discount_qualifies' => $is_global_fixed && $has_global_offer,
			'options'                   => array(),
			'variation_selector'        => self::build_selector_data(
				$product,
				array(
					'allowed_variation_ids' => array(),
					'offered_price'         => (float) $offered_price,
					'price_mode'            => $has_offer ? 'discount_map' : 'static_offered',
					'discount_type'         => $discount_type,
					'discount_value'        => $discount_value,
					'pricing_basis'         => $pricing_basis,
				)
			),
		);
	}
}
