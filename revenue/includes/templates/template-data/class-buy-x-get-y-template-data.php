<?php
/**
 * Buy X Get Y campaign view model data.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Templates\Template_Data;

use Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry;
use Revenue\Includes\Extensions\Template_Presets\Presets;
use Revenue\Includes\Utils\Buy_X_Get_Y_Native_Atc;
use Revenue\Includes\Integrations\Currency\Currency_Switcher_Manager;
use Revenue\Includes\Utils\Campaign_Pricing_Util;
use Revenue\Includes\Utils\Variation_Selector_Builder;

defined( 'ABSPATH' ) || exit;

/**
 * Builds BXGY-specific template data.
 */
class Buy_X_Get_Y_Template_Data {
	/**
	 * Smart tag for the minimum required X quantity.
	 */
	private const QTY_X_TOKEN = '{qty-x}';

	/**
	 * Smart tag for the number of grouped Y products.
	 */
	private const QTY_Y_TOKEN = '{qty-y}';

	/**
	 * Replace Buy X Get Y title smart tags.
	 *
	 * @param string $title              Campaign title.
	 * @param int    $minimum_x_quantity Minimum required X quantity.
	 * @param int    $y_product_count    Number of grouped Y products.
	 * @return string
	 */
	private static function resolve_title_smart_tags(
		string $title,
		int $minimum_x_quantity,
		int $y_product_count
	): string {
		return str_ireplace(
			array(
				self::QTY_X_TOKEN,
				self::QTY_Y_TOKEN,
			),
			array(
				(string) max( 1, $minimum_x_quantity ),
				(string) max( 0, $y_product_count ),
			),
			$title
		);
	}

	/**
	 * Build BXGY template view model.
	 *
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	public static function build( array $campaign ): array {
		$text      = is_array( $campaign['text_settings'] ?? null ) ? $campaign['text_settings'] : array();
		$design    = is_array( $campaign['design_settings'] ?? null ) ? $campaign['design_settings'] : array();
		$settings  = is_array( $campaign['campaign_settings'] ?? null ) ? $campaign['campaign_settings'] : array();
		$countdown = is_array( $campaign['countdown_settings'] ?? null ) ? $campaign['countdown_settings'] : array();

		$is_native           = Buy_X_Get_Y_Native_Atc::is_native_atc( $campaign );
		$trigger_rules       = is_array( $settings['trigger_settings'] ?? null ) ? $settings['trigger_settings'] : array();
		$price_basis         = Campaign_Pricing_Util::pricing_basis_from_campaign( $campaign );
		$badge_text_template = ! empty( $text['badge_text'] ) ? (string) $text['badge_text'] : '';
		$x_products          = is_array( $settings['x_products'] ?? null ) ? $settings['x_products'] : array();
		$y_products          = is_array( $settings['y_products'] ?? null ) ? $settings['y_products'] : array();
		$trigger_rows        = $is_native ? array() : self::build_rows_from_products( $x_products, 'bxgy_x', Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE );
		$offer_rows          = self::build_rows_from_products( $y_products, 'bxgy_y', $price_basis, $badge_text_template );

		// Backward-safe fallback: older payloads may only expose campaign_trigger_items.
		if ( empty( $trigger_rows ) && empty( $offer_rows ) ) {
			$trigger_rows = self::build_rows_by_role( (array) ( $campaign['campaign_trigger_items'] ?? array() ), 'bxgy_x', Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE );
			$offer_rows   = self::build_rows_by_role( (array) ( $campaign['campaign_trigger_items'] ?? array() ), 'bxgy_y', $price_basis, $badge_text_template );
		}

		$minimum_x_quantity = max(
			1,
			(int) ( $settings['minimum_x_quantity'] ?? 1 )
		);

		$y_product_count = count( $offer_rows );

		$title = self::resolve_title_smart_tags(
			(string) ( $text['heading'] ?? '' ),
			$minimum_x_quantity,
			$y_product_count
		);

		$show_free_shipping    = false;
		$free_shipping_message = (string) ( $text['free_shipping_message'] ?? '' );
		$show_countdown    = ! empty( $countdown['enabled'] );
		$countdown_message = (string) ( $countdown['message'] ?? '' );
		if ( '' === $countdown_message ) {
			$countdown_message = __( 'Hurry up! Offer ends in:', 'revenue' );
		}
		$countdown_seconds = max( 0, (int) ( $countdown['duration_minutes'] ?? 0 ) ) * MINUTE_IN_SECONDS;

		$offer_on  = sanitize_key( (string) ( $settings['offer_on'] ?? 'all_product' ) );
		$offer_on  = \Revenue\Includes\Extensions\Pricing\Per_Product_Discount::is_global( $offer_on, 'buy_x_get_y' ) ? 'all_product' : $offer_on;
		$offer_all = is_array( $settings['offer_all'] ?? null ) ? $settings['offer_all'] : array();

		$resolved_offer_rows = apply_filters(
			'revenue_bxgy_template_offer_rows',
			null,
			$offer_rows,
			$offer_on
		);

		$offer_rows = is_array( $resolved_offer_rows )
			? $resolved_offer_rows
			: self::apply_global_offer_to_rows( $offer_rows, $offer_all );

		$x_regular = 0.0;
		foreach ( $trigger_rows as $row ) {
			$x_regular += (float) ( $row['regular_price'] ?? 0 ) * max( 1, (int) ( $row['quantity'] ?? 1 ) );
		}

		// Native ATC has no explicit trigger rows: the X product is the page's own
		// product, buy-quantity taken from the required minimum at render time.
		if ( $is_native && empty( $trigger_rows ) ) {
			$main_product_id = (int) ( $campaign['product_id'] ?? 0 );
			$main_product    = $main_product_id ? wc_get_product( $main_product_id ) : null;
			$x_regular       = $main_product
				? (float) wc_get_price_to_display( $main_product ) * $minimum_x_quantity
				: 0.0;
		}

		$y_regular = 0.0;
		$y_offered = 0.0;
		foreach ( $offer_rows as $row ) {
			$qty        = max( 1, (int) ( $row['quantity'] ?? 1 ) );
			$line_reg   = (float) ( $row['regular_price'] ?? 0 ) * $qty;
			$y_regular += $line_reg;

			$y_offered += (float) apply_filters(
				'revenue_bxgy_template_line_offered',
				(float) ( $row['offer_price'] ?? 0 ) * $qty,
				$row,
				$offer_on
			);
		}

		$footer_regular = $x_regular + $y_regular;
		$footer_offered = $x_regular + $y_offered;
		$y_savings      = max( 0.0, $y_regular - $y_offered );

		$get_header_label = self::get_header_label_from_offer_all(
			$offer_all,
			(string) ( $text['buy_x_get_y_combine_title'] ?? '' )
		);

		$model = array(
			'campaign_id'        => (int) ( $campaign['id'] ?? 0 ),
			'product_id'         => (int) ( $campaign['product_id'] ?? 0 ),
			'template_id'        => self::resolve_template_id( $campaign, $design ),
			'campaign_type'      => 'buy_x_get_y',
			'is_native'          => $is_native,
			'text_settings'      => array(
				'title'                 => $title,
				'subtitle'              => (string) ( $text['subheading'] ?? '' ),
				'button_text'           => (string) ( $text['button_text'] ?? '' ),
				'total_price_title'     => (string) ( $text['total_price_title'] ?? '' ),
				'buy_badge_text'        => (string) ( $text['buy_badge_text'] ?? __( 'Buy {qty}', 'revenue' ) ),
				'badge_text'            => $badge_text_template,
				'free_shipping_message' => $free_shipping_message,
				'countdown_message'     => $countdown_message,
			),
			'design_settings'    => array(
				'template_id'   => self::resolve_template_id( $campaign, $design ),
				'theme_color'   => (string) ( $design['theme_colors'] ?? '#111827' ),
				'template_type' => (string) ( $design['template_type'] ?? 'light' ),
				'template_size' => (string) ( $design['template_size'] ?? 'medium' ),
			),
			'campaign_settings'  => array(
				'trigger_products'     => $trigger_rows,
				'offer_products'       => $offer_rows,
				'trigger_rules'        => $trigger_rules,
				'offer_on'             => $offer_on,
				'offer_all'            => $offer_all,
				'y_product_optional'   => ! empty( $settings['y_product_optional'] ),
				'summary_total'        => $footer_offered,
				'allow_quantity'       => ! empty( $settings['allow_quantity'] ),
				'minimum_x_quantity'   => $minimum_x_quantity,
				'repeat_y_for_every_x' => ! isset( $settings['repeat_y_for_every_x'] ) || ! empty( $settings['repeat_y_for_every_x'] ),
				'show_free_shipping'   => (bool) $show_free_shipping,
				'product_click_action' => sanitize_key( (string) ( $settings['product_click_action'] ?? 'go_to_product_page' ) ),
				'animation_type'       => sanitize_key( (string) ( $settings['animation_type'] ?? 'none' ) ),
				'animation_loop_delay' => max( 0, (int) ( $settings['animation_loop_delay'] ?? 0 ) ),
			),
			'display_settings'   => array(
				'discount_mode'    => 'all_product',
				'get_header_label' => $get_header_label,
				'show_get_ribbon'  => false,
			),
			'pricing_settings'   => array(
				'x_regular'       => (float) $x_regular,
				'y_regular'       => (float) $y_regular,
				'y_offered'       => (float) $y_offered,
				'y_savings'       => (float) $y_savings,
				'footer_regular'  => (float) $footer_regular,
				'footer_offered'  => (float) $footer_offered,
				'offer_on'        => $offer_on,
				'offer_type'      => sanitize_key( (string) ( $offer_all['offer_type'] ?? 'percentage' ) ),
				'offer_value'     => (float) ( $offer_all['offer_value'] ?? 0 ),
				// The storefront script subtracts this from active-currency prices.
				'raw_offer_value' => Campaign_Pricing_Entry::is_fixed( sanitize_key( (string) ( $offer_all['offer_type'] ?? 'percentage' ) ) )
					? (float) Currency_Switcher_Manager::convert_price( (float) ( $offer_all['offer_value'] ?? 0 ) )
					: (float) ( $offer_all['offer_value'] ?? 0 ),
			),
			'countdown_settings' => array(
				'show_countdown'    => (bool) $show_countdown,
				'countdown_message' => $countdown_message,
				'countdown_seconds' => (int) $countdown_seconds,
			),
		);

		return apply_filters( 'revenue_bxgy_template_view_model', $model, $campaign );
	}

	private static function resolve_template_id( array $campaign, array $design ): string {
		$raw = sanitize_key(
			(string) (
				$design['template_id']
				?? $campaign['template_id']
				?? ''
			)
		);

		if ( '' === $raw || 'buy_x_get_y' === $raw || 'template1' === $raw ) {
			return 'bxgy_list_layout';
		}

		return Presets::type_has( 'buy_x_get_y', $raw ) ? $raw : 'bxgy_list_layout';
	}

	/**
	 * Build rows from normalized product rows (campaign_settings x/y products).
	 *
	 * @param array  $products Product rows.
	 * @param string $role        Role label.
	 * @param string $price_basis Campaign pricing basis.
	 * @param string $badge_text_template Badge text template.
	 * @return array
	 */
	private static function build_rows_from_products( array $products, string $role, string $price_basis, string $badge_text_template = '' ): array {
		$products = self::group_rows_by_parent( $products );
		$rows     = array();
		foreach ( $products as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$product_id = (int) ( $item['product_id'] ?? $item['item_id'] ?? $item['id'] ?? 0 );
			if ( $product_id <= 0 ) {
				continue;
			}

			$variation_id = (int) ( $item['variation_id'] ?? 0 );
			$product      = function_exists( 'wc_get_product' ) ? wc_get_product( $variation_id > 0 ? $variation_id : $product_id ) : null;
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}

			$quantity = max( 1, (int) ( $item['quantity'] ?? 1 ) );
			if ( 'bxgy_x' === $role ) {
				$regular_price  = Campaign_Pricing_Util::resolve_campaign_base_price( $product, Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE );
				$offer_price    = $regular_price;
				$discount_type  = 'percentage';
				$discount_value = 0.0;
			} else {
				$regular_price = Campaign_Pricing_Util::resolve_campaign_base_price( $product, $price_basis );

				$discount       = apply_filters(
					'revenue_bxgy_template_product_discount',
					array( 'type' => 'percentage', 'value' => 0.0, 'price' => $regular_price ),
					$item,
					$regular_price,
					$quantity
				);
				$discount_type  = $discount['type'];
				$discount_value = (float) $discount['value'];
				$offer_price    = (float) $discount['price'];
			}

			$variation_selector = is_array( $item['variation_selector'] ?? null ) ? $item['variation_selector'] : array();
			$variation_selector = self::build_selector_data(
				$product,
				$variation_selector,
				array(
					'allowed_variation_ids' => (array) ( $item['allowed_variation_ids'] ?? array() ),
					'variation_discounts'   => (array) ( $item['variation_discounts'] ?? array() ),
					'discount_type'         => $discount_type,
					'discount_value'        => $discount_value,
					'quantity'              => max( 1, (int) ( $item['quantity'] ?? 1 ) ),
					'is_x'                  => 'bxgy_x' === $role,
				)
			);
			$display_prices     = Campaign_Pricing_Util::display_price_pair( $product, $regular_price, $offer_price );
			$raw_regular        = $regular_price;
			$raw_offered        = $offer_price;
			$regular_price      = (float) $display_prices['display_base_price'];
			$offer_price        = (float) $display_prices['display_offered_price'];
			$selected_options   = is_array( $item['selected_options'] ?? null )
				? $item['selected_options']
				: ( is_array( $item['selectedOptions'] ?? null ) ? $item['selectedOptions'] : array() );
			$selector_rows      = self::build_selector_rows( $product, $variation_selector, $selected_options );

			$line_regular = $regular_price * $quantity;
			$line_offered = Campaign_Pricing_Entry::sets_price( $discount_type ) ? $offer_price : $offer_price * $quantity;

			$rows[] = array(
				'role'                => $role,
				'product_id'          => $product_id,
				'variation_id'        => $variation_id,
				'name'                => self::resolve_item_title( $product, $item ),
				'quantity'            => $quantity,
				'image'               => (string) ( $item['imgSrc'] ?? $item['thumbnail'] ?? wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' ) ),
				'regular_price'       => $regular_price,
				'regular_price_html'  => $regular_price > 0 ? wp_strip_all_tags( wc_price( $regular_price ) ) : '',
				'offer_price'         => $offer_price,
				'raw_regular_price'   => $raw_regular,
				'raw_offer_price'     => $raw_offered,
				'offer_price_html'    => $offer_price > 0 ? wp_strip_all_tags( wc_price( $offer_price ) ) : '',
				'discount_type'       => $discount_type,
				'discount_value'      => $discount_value,
				'discount_label'      => self::discount_label( $discount_type, $discount_value, $line_regular, $line_offered, $badge_text_template ),
				'badge_text_template' => self::discount_label_template( $discount_type, $badge_text_template ),
				'variation_selector'  => $variation_selector,
				'selected_options'    => $selected_options,
				'selector_rows'       => $selector_rows,
			);
		}

		return array_values( $rows );
	}
	/**
	 * Build rows from campaign trigger items, keeping only the ones in the given role.
	 *
	 * @param array  $items Trigger items.
	 * @param string $role        Item role.
	 * @param string $price_basis Campaign pricing basis.
	 * @param string $badge_text_template Badge text template.
	 * @return array
	 */
	private static function build_rows_by_role( array $items, string $role, string $price_basis, string $badge_text_template = '' ): array {
		$matching = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			// Filter before grouping, the grouper keys on the parent id alone and would merge an X row into a Y group.
			if ( sanitize_key( (string) ( $item['role'] ?? $item['item_role'] ?? '' ) ) !== $role ) {
				continue;
			}

			// Legacy rows carry item_quantity, the shared builder reads quantity.
			if ( ! isset( $item['quantity'] ) && isset( $item['item_quantity'] ) ) {
				$item['quantity'] = (int) $item['item_quantity'];
			}

			$matching[] = $item;
		}

		return self::build_rows_from_products( $matching, $role, $price_basis, $badge_text_template );
	}

	/**
	 * Resolve the display title for a row, preferring the parent product's
	 * name over the variation's own name when the row exposes a variation
	 * selector (a variable product with a resolved variation).
	 *
	 * Only `is_name_custom` rows keep their stored name. A row's `name` /
	 * `item_name` is otherwise just the product name snapshotted when the
	 * product was picked, so reading it back would pin the card to a name
	 * WooCommerce may since have changed.
	 *
	 * @param \WC_Product $product Resolved row product (may be a variation).
	 * @param array       $item    Campaign product row.
	 * @return string
	 */
	private static function resolve_item_title( \WC_Product $product, array $item = array() ): string {
		return (string) apply_filters(
			'revenue_campaign_product_title',
			self::resolve_default_item_title( $product, $item ),
			array(
				'product' => $product,
				'row'     => $item,
				'context' => 'buy_x_get_y',
			)
		);
	}

	private static function resolve_default_item_title( \WC_Product $product, array $item ): string {
		if ( ! empty( $item['allowed_variation_ids'] ) && $product->is_type( 'variation' ) ) {
			$parent_product = wc_get_product( $product->get_parent_id() );
			if ( $parent_product instanceof \WC_Product ) {
				return (string) $parent_product->get_name();
			}
		}

		return (string) $product->get_name();
	}

	/**
	 * Calculate discounted price.
	 *
	 * @param float  $price Base price.
	 * @param string $discount_type Discount type.
	 * @param float  $discount_value Discount value.
	 * @return float
	 */
	private static function discounted_price( float $price, string $discount_type, float $discount_value ): float {
		return Campaign_Pricing_Entry::calculate( $price, $discount_type, $discount_value );
	}

	/**
	 * Get discount label.
	 *
	 * @param string $discount_type Discount type.
	 * @param float  $discount_value Configured discount value.
	 * @param float  $line_regular Line price before discount.
	 * @param float  $line_offered Line price after discount.
	 * @param string $badge_text_template Badge text template.
	 *
	 * @return string
	 */
	private static function discount_label( string $discount_type, float $discount_value, float $line_regular = 0.0, float $line_offered = 0.0, string $badge_text_template = '' ): string {
		$discount_type = strtolower( $discount_type );
		if ( $discount_value <= 0 && ! Campaign_Pricing_Entry::sets_price( $discount_type ) && 'free' !== $discount_type ) {
			return '';
		}

		$has_custom_badge_text = '' !== trim( $badge_text_template );
		$is_free_offer         = $line_regular > 0 && $line_offered <= 0;

		if ( $is_free_offer && ! $has_custom_badge_text ) {
			return __( 'Free', 'revenue' );
		}

		if ( 'free' === $discount_type ) {
			$badge_text_template = trim( $badge_text_template );

			if (
				'' === $badge_text_template ||
				false !== strpos( $badge_text_template, '{discount_value}' )
			) {
				return __( 'Free', 'revenue' );
			}

			return $badge_text_template;
		}

		if ( Campaign_Pricing_Util::is_free_percentage_discount( $discount_type, $discount_value ) ) {
			if ( '' === trim( $badge_text_template ) ) {
				return __( 'Free', 'revenue' );
			}

			$replacement_value = self::format_discount_value(
				$discount_type,
				$discount_value
			);

			return '' !== $replacement_value
				? str_replace(
					'{discount_value}',
					$replacement_value,
					self::discount_label_template(
						$discount_type,
						$badge_text_template
					)
				)
				: __( 'Free', 'revenue' );
		}

		if ( Campaign_Pricing_Entry::sets_price( $discount_type ) ) {
			$savings = max( 0.0, $line_regular - $line_offered );
			if ( $savings <= 0 ) {
				return '';
			}

			return str_replace(
				'{discount_value}',
				self::format_discount_value( $discount_type, $savings, false ),
				self::discount_label_template( $discount_type, $badge_text_template )
			);
		}

		$formatted_value = self::format_discount_value( $discount_type, $discount_value );

		return '' !== $formatted_value
			? str_replace( '{discount_value}', $formatted_value, self::discount_label_template( $discount_type, $badge_text_template ) )
			: '';
	}

	/**
	 * Resolve the BXGY ribbon label template.
	 *
	 * @param string $discount_type Discount type.
	 * @param string $badge_text_template Campaign text setting.
	 * @return string
	 */
	private static function discount_label_template( string $discount_type, string $badge_text_template = '' ): string {
		$badge_text_template = trim( $badge_text_template );
		if ( '' !== $badge_text_template ) {
			return $badge_text_template;
		}

		return Campaign_Pricing_Entry::sets_price( sanitize_key( $discount_type ) )
			? __( 'Save {discount_value}', 'revenue' )
			: __( '{discount_value} OFF', 'revenue' );
	}

	/**
	 * Format the value inserted into preview-compatible discount text.
	 *
	 * @param string $discount_type Discount type.
	 * @param float  $discount_value Discount value.
	 * @param bool   $convert_currency Whether a fixed amount still needs currency conversion.
	 * @return string
	 */
	private static function format_discount_value( string $discount_type, float $discount_value, bool $convert_currency = true ): string {
		$discount_type = sanitize_key( $discount_type );

		if ( $discount_value <= 0 ) {
			return '';
		}

		if ( 'percentage' === $discount_type ) {
			return wc_format_decimal( $discount_value, 0 ) . '%';
		}

		if ( ! Campaign_Pricing_Entry::is_fixed( $discount_type ) && 'free' !== $discount_type ) {
			return '';
		}

		$amount = $convert_currency
			? Currency_Switcher_Manager::convert_price( $discount_value )
			: $discount_value;
		$amount = wc_format_decimal(
			$amount,
			floor( $amount ) === $amount ? 0 : wc_get_price_decimals()
		);

		return get_woocommerce_currency_symbol() . $amount;
	}

	/**
	 * Distribute global offer_all discount across Y rows for display.
	 *
	 * @param array $offer_rows Offer rows.
	 * @param array $offer_all Global offer config.
	 * @return array
	 */
	private static function apply_global_offer_to_rows( array $offer_rows, array $offer_all ): array {
		$discount_type  = sanitize_key( (string) ( $offer_all['offer_type'] ?? 'percentage' ) );
		$discount_value = (float) ( $offer_all['offer_value'] ?? 0 );
		$y_regular      = 0.0;

		foreach ( $offer_rows as $row ) {
			$qty        = max( 1, (int) ( $row['quantity'] ?? 1 ) );
			$y_regular += (float) ( $row['raw_regular_price'] ?? $row['regular_price'] ?? 0 ) * $qty;
		}

		if ( $y_regular <= 0 ) {
			return $offer_rows;
		}

		$y_offered_total = self::discounted_price( $y_regular, $discount_type, $discount_value );
		$ratio           = $y_offered_total / $y_regular;

		foreach ( $offer_rows as $index => $row ) {
			$regular_price = (float) ( $row['regular_price'] ?? 0 );
			$raw_regular   = (float) ( $row['raw_regular_price'] ?? $regular_price );
			$offer_price   = $regular_price * $ratio;

			$offer_rows[ $index ]['discount_type']    = $discount_type;
			$offer_rows[ $index ]['discount_value']   = $discount_value;
			$offer_rows[ $index ]['discount_label']   = '';
			$offer_rows[ $index ]['offer_price']      = $offer_price;
			$offer_rows[ $index ]['raw_offer_price']  = $raw_regular * $ratio;
			$offer_rows[ $index ]['offer_price_html'] = $offer_price > 0
				? wp_strip_all_tags( wc_price( $offer_price ) )
				: '';

			$variations = (array) ( $offer_rows[ $index ]['variation_selector']['variations'] ?? array() );
			foreach ( $variations as $variation_index => $variation ) {
				$variation_regular                                   = (float) ( $variation['regular_price'] ?? 0 );
				$variation_raw                                       = (float) ( $variation['raw_regular_price'] ?? $variation_regular );
				$variations[ $variation_index ]['offered_price']     = $variation_regular * $ratio;
				$variations[ $variation_index ]['price']             = $variation_regular * $ratio;
				$variations[ $variation_index ]['raw_offered_price'] = $variation_raw * $ratio;
			}
			$offer_rows[ $index ]['variation_selector']['variations'] = $variations;
		}

		return $offer_rows;
	}

	/**
	 * Resolve the combined-mode header template.
	 *
	 * A fixed price is what the offer costs, not what it saves, so the default
	 * "OFF" wording reads wrong for it. A title the merchant typed is left alone.
	 *
	 * @param string $discount_type Global offer type.
	 * @param string $label_template Combined title text setting.
	 * @return string
	 */
	private static function combined_header_template( string $discount_type, string $label_template ): string {
		$default        = __( 'Get {discount_value} OFF', 'revenue' );
		$label_template = trim( $label_template );

		if ( '' !== $label_template && $default !== $label_template ) {
			return $label_template;
		}

		return Campaign_Pricing_Entry::sets_price( $discount_type )
			? __( 'Get All for {discount_value}', 'revenue' )
			: $default;
	}

	/**
	 * Build combined-mode get header label from offer_all.
	 *
	 * @param array  $offer_all Global offer config.
	 * @param string $label_template Combined title template.
	 * @return string
	 */
	private static function get_header_label_from_offer_all( array $offer_all, string $label_template ): string {
		$discount_type  = sanitize_key( (string) ( $offer_all['offer_type'] ?? 'percentage' ) );
		$discount_value = (float) ( $offer_all['offer_value'] ?? 0 );
		$label_template = self::combined_header_template( $discount_type, $label_template );

		if ( ( $discount_value <= 0 && ! Campaign_Pricing_Entry::sets_price( $discount_type ) && 'free' !== $discount_type ) || 'no_discount' === $discount_type ) {
			return '';
		}

		if ( Campaign_Pricing_Util::is_free_discount( $discount_type, $discount_value ) ) {
			return str_replace( '{discount_value}', __( 'Free', 'revenue' ), $label_template );
		}

		$formatted_value = self::format_discount_value( $discount_type, $discount_value );

		return '' !== $formatted_value
			? str_replace( '{discount_value}', $formatted_value, $label_template )
			: '';
	}

	/**
	 * Build template-ready variation selector metadata.
	 *
	 * @param \WC_Product $product Product.
	 * @param array       $variation_selector Editor selector payload.
	 * @param array       $selected_options Selected options.
	 * @return array
	 */
	private static function build_selector_rows( \WC_Product $product, array $variation_selector, array $selected_options ): array {
		$rows = array();

		$attributes = is_array( $variation_selector['attributes'] ?? null ) ? $variation_selector['attributes'] : array();
		if ( empty( $attributes ) && $product->is_type( 'variable' ) ) {
			foreach ( (array) $product->get_variation_attributes() as $taxonomy => $values ) {
				$taxonomy_key = str_replace( 'attribute_', '', (string) $taxonomy );
				$options      = array();
				foreach ( array_values( array_filter( array_map( 'strval', (array) $values ) ) ) as $value ) {
					$label = $value;
					if ( taxonomy_exists( $taxonomy_key ) ) {
						$term = get_term_by( 'slug', $value, $taxonomy_key );
						if ( $term && ! is_wp_error( $term ) ) {
							$label = (string) $term->name;
						}
					}
					$options[] = array(
						'value' => $value,
						'label' => $label,
					);
				}
				$attributes[] = array(
					'name'    => 'attribute_' . sanitize_title( $taxonomy_key ),
					'label'   => wc_attribute_label( $taxonomy_key ),
					'options' => $options,
				);
			}
		}

		if ( empty( $attributes ) ) {
			return $rows;
		}

		$selected_map = array();
		foreach ( $selected_options as $option ) {
			if ( ! is_array( $option ) ) {
				continue;
			}
			$slug = sanitize_title( (string) ( $option['slug'] ?? '' ) );
			$name = (string) ( $option['name'] ?? '' );
			$key  = '';
			if ( '' !== $name ) {
				$key = sanitize_title( str_replace( 'attribute_', '', $name ) );
			} elseif ( '' !== $slug ) {
				$key = $slug;
			}
			if ( '' !== $key ) {
				$selected_map[ 'attribute_' . $key ] = (string) ( $option['value'] ?? '' );
			}
		}

		foreach ( $attributes as $attribute ) {
			if ( ! is_array( $attribute ) ) {
				continue;
			}
			$attr_name    = (string) ( $attribute['name'] ?? '' );
			$attr_label   = (string) ( $attribute['label'] ?? '' );
			$attr_options = is_array( $attribute['options'] ?? null ) ? $attribute['options'] : array();
			if ( '' === $attr_name || empty( $attr_options ) ) {
				continue;
			}

			$normalized_options = array();
			foreach ( $attr_options as $option ) {
				if ( is_array( $option ) ) {
					$value = (string) ( $option['value'] ?? '' );
					$label = (string) ( $option['label'] ?? $value );
				} else {
					$value = (string) $option;
					$label = (string) $option;
				}
				if ( '' === $value ) {
					continue;
				}
				$normalized_options[] = array(
					'value' => $value,
					'label' => $label,
				);
			}
			if ( empty( $normalized_options ) ) {
				continue;
			}

			$rows[] = array(
				'name'    => $attr_name,
				'label'   => '' !== $attr_label ? $attr_label : wc_attribute_label( str_replace( 'attribute_', '', $attr_name ) ),
				'value'   => (string) ( $selected_map[ $attr_name ] ?? '' ),
				'options' => $normalized_options,
			);
		}

		return $rows;
	}

	/**
	 * Dynamically hydrate the variation selector for a variable or variation product.
	 *
	 * @param \WC_Product $product            WooCommerce product.
	 * @param array       $variation_selector Pre-existing variation selector data.
	 * @return array
	 */
	/**
	 * Group product rows by their parent product ID.
	 *
	 * @param array $rows Product rows.
	 * @return array
	 */
	private static function group_rows_by_parent( array $rows ): array {
		$grouped = array();
		$order   = array();
		$result  = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$variation_id = (int) ( $row['variation_id'] ?? 0 );
			$parent_id    = (int) ( $row['product_id'] ?? $row['id'] ?? $row['item_id'] ?? 0 );

			if ( $variation_id <= 0 || $parent_id <= 0 ) {
				$order[] = array( 'type' => 'row', 'row' => $row );
				continue;
			}

			$key = 'parent_' . $parent_id;
			if ( ! isset( $grouped[ $key ] ) ) {
				$grouped[ $key ] = array(
					'base' => $row,
					'rows' => array(),
				);
				$order[]         = array( 'type' => 'group', 'key' => $key );
			}

			$grouped[ $key ]['rows'][] = $row;
		}

		foreach ( $order as $entry ) {
			if ( 'row' === $entry['type'] ) {
				$result[] = $entry['row'];
				continue;
			}

			$group         = $grouped[ $entry['key'] ];
			$rows_in_group = $group['rows'];

			$base_row            = $group['base'];
			$allowed             = array();
			$variation_discounts = array();
			$total_qty           = max( 1, (int) ( $base_row['quantity'] ?? 1 ) );
			foreach ( $rows_in_group as $entry_row ) {
				$variation_id = (int) ( $entry_row['variation_id'] ?? 0 );
				$total_qty    = max( $total_qty, max( 1, (int) ( $entry_row['quantity'] ?? 1 ) ) );
				if ( $variation_id > 0 ) {
					$allowed[]                            = $variation_id;
					$variation_discounts[ $variation_id ] = array(
						'discount_type'  => sanitize_key( (string) ( $entry_row['discount_type'] ?? 'percentage' ) ),
						'discount_value' => max( 0.0, (float) ( $entry_row['discount_value'] ?? 0 ) ),
					);
				}
			}

			$base_row['variation_id']          = (int) ( $allowed[0] ?? 0 );
			$base_row['allowed_variation_ids'] = array_values( array_unique( $allowed ) );
			$base_row['variation_discounts']   = $variation_discounts;
			$base_row['quantity']              = $total_qty;

			$base_row = (array) apply_filters( 'revenue_bxgy_grouped_product_row', $base_row, $rows_in_group );

			$result[] = $base_row;
		}

		return $result;
	}

	/**
	 * Dynamically hydrate the variation selector for a variable or variation product.
	 *
	 * @param \WC_Product $product            WooCommerce product.
	 * @param array       $variation_selector Pre-existing variation selector data.
	 * @param array       $args               Selection and filtering configuration.
	 * @return array
	 */
	private static function build_selector_data( \WC_Product $product, array $variation_selector, array $args = array() ): array {
		$context          = Variation_Selector_Builder::get_variable_product_context( $product );
		$variable_product = $context['variable_product'];
		$default_values   = $context['default_values'];

		if ( ! ( $variable_product instanceof \WC_Product ) ) {
			return $variation_selector;
		}

		$allowed_ids = array_map( 'intval', (array) ( $args['allowed_variation_ids'] ?? array() ) );
		if ( empty( $allowed_ids ) && $product->is_type( 'variation' ) ) {
			$allowed_ids = array( (int) $product->get_id() );
		}
		$allow_all = empty( $allowed_ids );
		$is_x      = ! empty( $args['is_x'] );

		$attributes = array();
		$axis_keys  = array();
		$variations = array();

		foreach ( (array) $variable_product->get_variation_attributes() as $attr_name => $values ) {
			$key = Variation_Selector_Builder::normalize_attribute_slug( (string) $attr_name );
			if ( '' === $key ) {
				continue;
			}

			$attributes[ $key ] = array(
				'slug'    => $key,
				'name'    => 'attribute_' . $key,
				'label'   => wc_attribute_label( $attr_name ),
				'options' => Variation_Selector_Builder::build_attribute_options( $key, (array) $values, $variable_product ),
				'value'   => (string) ( $default_values[ $key ] ?? '' ),
			);
			$axis_keys[ $key ]  = true;
		}

		foreach ( (array) $variable_product->get_available_variations() as $variation ) {
			$variation_id = (int) ( $variation['variation_id'] ?? 0 );
			if ( $variation_id <= 0 ) {
				continue;
			}

			if ( ! $allow_all && ! in_array( $variation_id, $allowed_ids, true ) ) {
				continue;
			}

			$attrs = array();
			foreach ( (array) ( $variation['attributes'] ?? array() ) as $name => $value ) {
				$key = Variation_Selector_Builder::normalize_attribute_slug( (string) $name );
				if ( '' === $key || ! isset( $axis_keys[ $key ] ) ) {
					continue;
				}
				$attrs[ $key ] = (string) $value;
			}

			$var_product = wc_get_product( $variation_id );
			if ( ! $var_product ) {
				continue;
			}

			$var_reg_price = $is_x
				? (float) $var_product->get_price()
				: (float) $var_product->get_regular_price();
			if ( $var_reg_price <= 0 ) {
				$var_reg_price = (float) $var_product->get_price();
			}

			$var_price      = (float) apply_filters( 'revenue_bxgy_template_variation_price', $var_reg_price, $variation_id, $args );
			$display_prices = Campaign_Pricing_Util::display_price_pair( $var_product, $var_reg_price, $var_price );

			$var_image_id  = $var_product->get_image_id();
			$var_image_url = $var_image_id ? wp_get_attachment_image_url( $var_image_id, 'woocommerce_thumbnail' ) : '';

			$variations[] = array(
				'id'                => $variation_id,
				'raw_regular_price' => $var_reg_price,
				'raw_offered_price' => $var_price,
				'regular_price'     => (float) $display_prices['display_base_price'],
				'price'             => (float) $display_prices['display_offered_price'],
				'offered_price'     => (float) $display_prices['display_offered_price'],
				'image_url'         => $var_image_url ?: (string) ( $variation['image']['src'] ?? '' ),
				'attributes'        => $attrs,
				// Kept in the list so its options still show; the storefront greys out what only it offers.
				'is_available'      => Variation_Selector_Builder::is_variation_available( $var_product ),
			);
		}

		$attributes = Variation_Selector_Builder::filter_attributes_by_variations( $attributes, $variations );
		$attributes = Variation_Selector_Builder::apply_initial_selection( $variable_product, $attributes, $variations );

		return array(
			'attributes' => array_values( $attributes ),
			'variations' => $variations,
		);
	}
}
