<?php
/**
 * Volume campaign view model data.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Templates\Template_Data;

use Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry;
use Revenue\Includes\Extensions\Volume_Offer_Types\Offers;
use Revenue\Includes\Integrations\Currency\Currency_Switcher_Manager;
use Revenue\Includes\Utils\Campaign_Pricing_Util;
use Revenue\Includes\Utils\Variation_Selector_Builder;
use Revenue\Includes\Campaigns\Types\Volume_Discount_Campaign;
use Revenue\Includes\Utils\Volume_Tier_Pricing;

defined( 'ABSPATH' ) || exit;

/**
 * Builds volume-specific template data.
 */
class Volume_Discount_Template_Data {
	/**
	 * Build volume discount data.
	 *
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	public static function build( array $campaign ): array {

		$override = apply_filters(
			'revenue_volume_discount_template_data_override',
			null,
			$campaign
		);

		if ( is_array( $override ) ) {
			return $override;
		}

		$settings           = is_array( $campaign['campaign_settings'] ?? null ) ? $campaign['campaign_settings'] : array();
		$text               = is_array( $campaign['text_settings'] ?? null ) ? $campaign['text_settings'] : array();
		$design             = is_array( $campaign['design_settings'] ?? null ) ? $campaign['design_settings'] : array();
		$countdown          = is_array( $campaign['countdown_settings'] ?? null ) ? $campaign['countdown_settings'] : array();
		$tiers              = array_values( (array) ( $settings['tiers'] ?? array() ) );
		$products           = isset( $settings['products'] ) && is_array( $settings['products'] ) ? $settings['products'] : array();
		$first_product      = self::resolve_campaign_product_row( $products );
		$campaign_id        = (int) ( $campaign['id'] ?? 0 );
		$template_id        = sanitize_key( (string) ( $design['template_id'] ?? '' ) );
		$show_variation_img = false !== strpos( $template_id, 'image' );

		$product_context        = self::resolve_product_context( $campaign, $settings, $first_product );
		$base_price             = $product_context['base_price'];
		$trigger_variation_ids  = $product_context['trigger_variation_ids'];
		$trigger_variation_rows = $product_context['trigger_variation_rows'];
		$show_free_shipping     = false;
		$free_shipping_message  = (string) ( $text['free_shipping_message'] ?? '' );
		$show_countdown         = ! empty( $countdown['is_enabled'] ) || ! empty( $countdown['enabled'] ) || ! empty( $countdown['show'] );
		$countdown_message      = (string) ( $countdown['message'] ?? __( 'Offer expires in', 'revenue' ) );
		$countdown_seconds      = max( 0, (int) ( $countdown['duration_minutes'] ?? 0 ) ) * MINUTE_IN_SECONDS;
		$show_price_per_product = ! empty( $settings['show_price_per_product'] );
		$selected_offer_type    = self::resolve_selected_offer_type( $settings, $campaign );
		$normalized_tiers       = self::build_normalized_tiers(
			$tiers,
			$settings,
			$campaign_id,
			$base_price,
			$text,
			$selected_offer_type,
			$show_price_per_product,
			$product_context['resolved_product'] ?? null
		);

		$default_tier_index = self::resolve_default_tier_index( $tiers );

		$model = array(
			'campaign_id'        => $campaign_id,
			'campaign_type'      => 'volume_discount',
			'text_settings'      => array(
				'title'                     => (string) ( $text['heading'] ?? __( 'Buy More, Save More', 'revenue' ) ),
				'subtitle'                  => (string) ( $text['subheading'] ?? '' ),
				'button_text'               => (string) ( $text['button_text'] ?? __( 'Add to Cart', 'revenue' ) ),
				'badge_text'                => (string) ( $text['badge_text'] ?? '' ),
				'free_gift_heading'         => (string) ( $text['free_gift_heading'] ?? '' ),
				'free_shipping_message'     => $free_shipping_message,
				'free_shipping_badge_label' => $free_shipping_message,
				'price_per_product_suffix'  => sanitize_text_field(
					(string) ( $text['price_per_product_suffix'] ?? __( '/each', 'revenue' ) )
				),
			),
			'design_settings'    => array(
				'theme_color'          => (string) ( $design['theme_colors'] ?? '#111827' ),
				'template_type'        => (string) ( $design['template_type'] ?? 'light' ),
				'template_size'        => (string) ( $design['template_size'] ?? 'medium' ),
				'show_variation_image' => (bool) $show_variation_img,
			),
			'campaign_settings'  => array(
				'product_context'        => array(
					'product_id'                  => (int) $product_context['product_id'],
					'variation_id'                => (int) $product_context['variation_id'],
					'is_variable_product'         => (bool) $product_context['is_variable_product'],
					'image_src'                   => (string) ( $product_context['image_src'] ?? '' ),
					'pricing_basis'               => Campaign_Pricing_Util::normalize_price_basis( (string) ( $settings['pricing_basis'] ?? '' ) ),
					'trigger_variation_ids_json'  => ! empty( $trigger_variation_ids ) ? wp_json_encode( array_values( $trigger_variation_ids ) ) : '[]',
					'trigger_variation_rows_json' => ! empty( $trigger_variation_rows ) ? wp_json_encode( array_values( $trigger_variation_rows ) ) : '[]',
				),
				'show_free_shipping'     => (bool) $show_free_shipping,
				'default_tier_index'     => $default_tier_index,
				'show_price_per_product' => (bool) $show_price_per_product,
				'layout_mode'            => sanitize_key( (string) ( $settings['layout_mode'] ?? 'card' ) ),
				'volume_gift_timer'      => 0,
				'tiers'                  => $normalized_tiers,
			),
			'countdown_settings' => array(
				'show_countdown'    => (bool) $show_countdown,
				'countdown_seconds' => (int) $countdown_seconds,
				'countdown_message' => $countdown_message,
			),
		);

		return apply_filters( 'revenue_volume_discount_template_view_model', $model, $campaign );
	}

	/**
	 * The campaign product the card should price.
	 *
	 * A campaign can target several products, and each one carries its own prices, so the card
	 * follows the product being viewed. The first row is only a fallback, for placements with no
	 * product of their own such as the cart or the shop page.
	 *
	 * @param array $products Campaign product rows.
	 * @return array
	 */
	private static function resolve_campaign_product_row( array $products ): array {
		$rows = array_values( array_filter( $products, 'is_array' ) );

		if ( empty( $rows ) ) {
			return array();
		}

		$current_id = function_exists( 'get_the_ID' ) ? (int) get_the_ID() : 0;

		if ( $current_id > 0 ) {
			foreach ( $rows as $row ) {
				if ( (int) ( $row['product_id'] ?? $row['id'] ?? 0 ) === $current_id ) {
					return $row;
				}
			}
		}

		return $rows[0];
	}

	private static function resolve_product_context( array $campaign, array $settings, array $first_product ): array {
		$trigger_settings       = is_array( $settings['trigger_settings'] ?? null ) ? $settings['trigger_settings'] : array();
		$trigger_ids            = array_values( array_filter( array_map( 'absint', (array) ( $trigger_settings['trigger_ids'] ?? array() ) ) ) );
		$campaign_trigger_items = is_array( $campaign['campaign_trigger_items'] ?? null ) ? $campaign['campaign_trigger_items'] : array();
		$current_product        = function_exists( 'wc_get_product' ) ? wc_get_product( get_the_ID() ) : null;
		$first_product_id       = (int) ( $first_product['product_id'] ?? $first_product['id'] ?? 0 );
		$first_variation_id     = (int) ( $first_product['variation_id'] ?? 0 );
		$resolved_product       = null;

		// On a product page the card prices the product being viewed, even if the saved row names another one.
		if ( $first_product_id > 0 && $current_product instanceof \WC_Product && function_exists( 'is_product' ) && is_product() && (int) $current_product->get_id() !== $first_product_id ) {
			$first_product_id   = (int) $current_product->get_id();
			$first_variation_id = 0;
			$first_product      = array();
			$resolved_product   = $current_product;
		}
		if ( $first_product_id <= 0 && $current_product instanceof \WC_Product ) {
			$first_product_id = (int) $current_product->get_id();
			$resolved_product = $current_product;
		}
		if ( $first_product_id <= 0 && function_exists( 'WC' ) && WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $cart_item ) {
				$cart_prod_id = (int) $cart_item['product_id'];
				if ( empty( $trigger_ids ) || in_array( $cart_prod_id, $trigger_ids, true ) ) {
					$first_product_id   = $cart_prod_id;
					$first_variation_id = (int) $cart_item['variation_id'];
					break;
				}
			}
		}
		if ( ! $resolved_product && $first_product_id > 0 ) {
			$resolved_product = wc_get_product( $first_product_id );
		}

		$trigger_variation_ids = array();
		foreach ( $trigger_ids as $trigger_id ) {
			if ( 'product_variation' === get_post_type( $trigger_id ) ) {
				$trigger_variation_ids[] = $trigger_id;
			}
		}
		foreach ( $campaign_trigger_items as $trigger_item ) {
			if ( ! is_array( $trigger_item ) ) {
				continue;
			}
			$trigger_item_id = absint( $trigger_item['item_id'] ?? 0 );
			if ( $trigger_item_id > 0 && 'product_variation' === get_post_type( $trigger_item_id ) ) {
				$trigger_variation_ids[] = $trigger_item_id;
			}
		}
		$trigger_variation_ids  = array_values( array_unique( $trigger_variation_ids ) );
		$trigger_variation_rows = array();
		if ( $current_product instanceof \WC_Product && $current_product->is_type( 'variable' ) && ! empty( $trigger_variation_ids ) ) {
			$trigger_variation_rows = Variation_Selector_Builder::build_variation_selector(
				$current_product,
				array( 'allowed_variation_ids' => $trigger_variation_ids )
			)['variations'];
		}

		$price_basis = Campaign_Pricing_Util::normalize_price_basis( (string) ( $settings['pricing_basis'] ?? '' ) );
		$base_price  = 0.0;
		if ( $resolved_product instanceof \WC_Product ) {
			$base_price = Campaign_Pricing_Util::resolve_campaign_base_price( $resolved_product, $price_basis );
		}
		if ( $base_price <= 0 ) {
			$base_price = (float) ( $first_product['regular_price'] ?? $first_product['price'] ?? 0 );
		}

		$image_src = '';
		if ( $resolved_product instanceof \WC_Product ) {
			$image_id = $resolved_product->get_image_id();
			if ( $image_id ) {
				$image_src = (string) wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' );
			}
		}

		return array(
			'product_id'             => $first_product_id,
			'variation_id'           => $first_variation_id,
			'resolved_product'       => $resolved_product,
			'is_variable_product'    => $resolved_product instanceof \WC_Product ? $resolved_product->is_type( 'variable' ) : false,
			'trigger_variation_ids'  => $trigger_variation_ids,
			'trigger_variation_rows' => $trigger_variation_rows,
			'base_price'             => $base_price,
			'image_src'              => $image_src,
		);
	}

	/**
	 * Index of the tier marked as default in the campaign editor.
	 *
	 * @param array $tiers Raw campaign tiers.
	 * @return int
	 */
	private static function resolve_default_tier_index( array $tiers ): int {
		$tiers = array_values( $tiers );

		foreach ( $tiers as $index => $tier ) {
			if ( ! empty( $tier['isDefault'] ) ) {
				return (int) $index;
			}
		}

		return ! empty( $tiers ) ? 0 : -1;
	}

	private static function resolve_selected_offer_type( array $settings, array $campaign ): string {
		return Volume_Discount_Campaign::resolve_campaign_offer_type( $campaign, $settings );
	}


	private static function build_normalized_tiers(
		array $tiers,
		array $settings,
		int $campaign_id,
		float $base_price,
		array $text,
		string $selected_offer_type,
		bool $show_price_per_product,
		$variable_product = null
	): array {
		$normalized = array();
		$tier_count = count( $tiers );
		foreach ( array_values( $tiers ) as $index => $tier ) {
			$is_last_tier     = (int) $index === ( $tier_count - 1 );
			$bounds           = Volume_Tier_Pricing::get_tier_qty_bounds( $tier, $selected_offer_type, $is_last_tier );
			$min_quantity     = $bounds['min'];
			$max_quantity     = $bounds['max'];
			$offer_type       = Volume_Tier_Pricing::resolve_offer_type( $selected_offer_type, $tier );
			$is_range_tier    = Offers::is_range( $offer_type ) && $max_quantity > $min_quantity;
			$is_unlimited_max = is_infinite( (float) $max_quantity );
			// canBuyExtraItems is the builder's key for "last tier is open ended", it
			// shows the qty selector. It is not about buying extra products.
			$can_buy_extra = $is_last_tier
				&& 'classic' === $offer_type
				&& ! empty( $tier['canBuyExtraItems'] );
			if ( ! $is_range_tier ) {
				$min_quantity = $max_quantity;
			}

			$tier_attr_options = Variation_Selector_Builder::build_tier_attribute_options(
				$variable_product
			);

			$price_payload = Volume_Tier_Pricing::build_tier_price_payload(
				$base_price,
				$tier,
				$selected_offer_type,
				$show_price_per_product,
				0,
				$is_last_tier
			);

			$discount_type  = $price_payload['discount_type'];
			$discount_value = $price_payload['discount_value'];
			$line_regular   = $price_payload['line_regular'];
			$line_offered   = $price_payload['line_offered'];
			$qty            = $price_payload['tier_quantity'];
			$display_base   = $base_price;
			$display_value  = $discount_value;
			if ( $variable_product instanceof \WC_Product ) {
				$display_line = Campaign_Pricing_Util::display_price_pair( $variable_product, $line_regular, $line_offered );
				$display_base = (float) wc_get_price_to_display( $variable_product, array( 'price' => $base_price ) );
				$line_regular = (float) $display_line['display_base_price'];
				$line_offered = (float) $display_line['display_offered_price'];
				if ( Campaign_Pricing_Entry::is_fixed( $discount_type ) ) {
					$converted_value = max( 0.0, Currency_Switcher_Manager::convert_price( $discount_value ) );
					$display_value   = (float) wc_get_price_to_display( $variable_product, array( 'price' => $converted_value ) );
				}
			}

			$title = trim( (string) ( $tier['title'] ?? '' ) );

			// A range tier reads "Buy 1 - 3", not the stepper's current quantity.
			$qty_label = $is_range_tier
				? ( $is_unlimited_max
					? $min_quantity . '+'
					: $min_quantity . ' - ' . $max_quantity )
				: (string) $qty;

			if ( '' !== $title ) {
				$buy_qty_label = str_ireplace(
					'{qty}',
					$qty_label,
					$title
				);
			} elseif ( $max_quantity > $min_quantity ) {
				$buy_qty_label = $is_unlimited_max
					? sprintf(
						/* translators: %d: minimum quantity */
						__( 'Buy %d+', 'revenue' ),
						$min_quantity
					)
					: sprintf(
						/* translators: 1: minimum quantity, 2: maximum quantity. */
						__( 'Buy %1$d-%2$d', 'revenue' ),
						$min_quantity,
						$max_quantity
					);
			} else {
				$buy_qty_label = sprintf(
					/* translators: %d: quantity */
					__( 'Buy %d', 'revenue' ),
					$min_quantity
				);
			}

			$ribbon_label = trim( (string) ( $tier['badge'] ?? '' ) );
			$save_label = self::format_save_badge_label(
				$text,
				$discount_type,
				$discount_value,
				$line_regular,
				$line_offered
			);
			$tier_image = $tier['image'] ?? '';
			if ( is_array( $tier_image ) ) {
				$tier_image = $tier_image['url'] ?? $tier_image['src'] ?? '';
			}

			$normalized[] = array(
				'min_quantity'              => $min_quantity,
				'max_quantity'              => $is_unlimited_max ? '' : $max_quantity,
				'tier_quantity'             => $qty,
				'discount_type'             => $discount_type,
				'discount_value'            => $discount_value,
				'display_discount_value'    => $display_value,
				'ribbon_label'              => $ribbon_label,
				// is_popular only means the tier has a ribbon label, no popularity signal.
				'is_popular'                => '' !== $ribbon_label,
				'buy_qty_label'             => (string) $buy_qty_label,
				'title_template'            => $title,
				'title_qty_label'           => $is_range_tier ? (string) $qty_label : '',
				'subtitle'                  => (string) ( $tier['subtitle'] ?? '' ),
				'is_display_image'          => ! empty( $tier['isDisplayImage'] ),
				'image_src'                 => (string) $tier_image,
				'is_default'                => ! empty( $tier['isDefault'] ),
				'is_free_shipping'          => false,
				'save_label'                => (string) $save_label,
				'show_qty_selector'         => ( $is_range_tier && $max_quantity > $min_quantity ) || $can_buy_extra,
				'can_buy_extra_items'       => $can_buy_extra,
				'qty_selector_max'          => $is_unlimited_max ? '' : ( $can_buy_extra ? max( 999, $min_quantity ) : $max_quantity ),
				'base_price'                => (float) $display_base,
				'raw_base_price'            => (float) $base_price,
				'offer_price'               => (float) $price_payload['offer_price'],
				'line_regular'              => (float) $line_regular,
				'line_offered'              => (float) $line_offered,
				'unit_line_regular'         => (float) ( $line_regular / max( 1, $qty ) ),
				'unit_line_offered'         => (float) ( $line_offered / max( 1, $qty ) ),
				'display_offered'           => (float) ( $price_payload['show_per_unit'] ? $line_offered / max( 1, $qty ) : $line_offered ),
				'display_regular'           => (float) ( $price_payload['show_per_unit'] ? $line_regular / max( 1, $qty ) : $line_regular ),
				'show_per_unit'             => (bool) $price_payload['show_per_unit'],
				'price_suffix'              => (string) $price_payload['price_suffix'],
				'is_buy_x_get_y'            => false,
				'buy_x_qty'                 => 1,
				'get_y_qty'                 => 0,
				'volume_gift_timer'         => 0,
				'volume_gift_timer_message' => '',
				'tier_attr_options_json'    => $tier_attr_options,
				'grouped_extras'            => array(),
				'extra_products_type'       => '',
			);
		}
		return $normalized;
	}

	/**
	 * Save pill label from text_settings.badge_text and {discount_value}.
	 *
	 * @param array  $text           Text settings.
	 * @param string $discount_type  Tier discount type.
	 * @param float  $discount_value Tier discount value.
	 * @param float  $line_regular   Line regular total.
	 * @param float  $line_offered   Line discounted total.
	 * @return string
	 */
	private static function format_save_badge_label( array $text, string $discount_type, float $discount_value, float $line_regular, float $line_offered ): string {
		if ( $line_offered >= $line_regular || ( $discount_value <= 0 && ! Campaign_Pricing_Entry::sets_price( $discount_type ) ) ) {
			return '';
		}

		$has_custom_badge_text = ! empty( $text['badge_text'] );
		$template              = $has_custom_badge_text
			? (string) $text['badge_text']
			: __( 'Save {discount_value}', 'revenue' );

		if ( Campaign_Pricing_Entry::is_fixed( $discount_type ) ) {
			$discount_formatted = Campaign_Pricing_Util::format_badge_currency_amount(
				max( 0, $line_regular - $line_offered )
			);
		} else {
			$discount_formatted = (string) $discount_value . '%';
		}

		return Campaign_Pricing_Util::format_discount_badge_text(
			$template,
			$discount_type,
			$discount_value,
			$discount_formatted,
			$has_custom_badge_text
		);
	}
}
