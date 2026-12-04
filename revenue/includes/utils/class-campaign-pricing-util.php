<?php
/**
 * Campaign Pricing Utility.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils;

use Revenue\Includes\Integrations\Currency\Currency_Switcher_Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Utility functions for campaign-related pricing, basis normalization, and product resolution.
 */
class Campaign_Pricing_Util {

	public const PRICE_BASIS_ACTIVE_PRICE  = 'active_price';
	public const PRICE_BASIS_REGULAR_PRICE = 'regular_price';

	/**
	 * Normalize pricing basis to allowed values.
	 *
	 * @param string $basis Raw basis.
	 * @return string
	 */
	public static function normalize_price_basis( string $basis ): string {
		$normalized = sanitize_key( $basis );
		if ( in_array( $normalized, array( self::PRICE_BASIS_ACTIVE_PRICE, self::PRICE_BASIS_REGULAR_PRICE ), true ) ) {
			return $normalized;
		}

		return self::PRICE_BASIS_ACTIVE_PRICE;
	}

	/**
	 * Read normalized pricing basis from campaign settings.
	 *
	 * @param array $campaign Campaign payload.
	 * @return string
	 */
	public static function pricing_basis_from_campaign( array $campaign ): string {
		$settings = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] )
			? $campaign['campaign_settings']
			: array();

		return self::normalize_price_basis(
			(string) ( $settings['pricing_basis'] ?? self::PRICE_BASIS_ACTIVE_PRICE )
		);
	}

	/**
	 * Product's raw sale price for the `revenue_base_price_for_discount_filter` filter.
	 *
	 * V2 passed the raw sale price (not the product) as the filter argument; kept for extension back-compat.
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $context Price context, 'view' or 'edit'.
	 * @return float
	 */
	public static function sale_price_for_filter( \WC_Product $product, string $context = 'view' ): float {
		return (float) $product->get_sale_price( $context );
	}

	/**
	 * Save original pre-discount prices onto a cart item (idempotent).
	 *
	 * The totals hook fires repeatedly and get_price() then returns the discounted price, so the
	 * originals are captured on the first pass and never overwritten.
	 *
	 * @param \WC_Cart $cart Cart instance (mutated in place).
	 * @param string   $key  Cart item key.
	 * @param array    $item Cart item data.
	 * @param bool     $base_currency Keep the baseline in store base currency, for campaigns that price in it.
	 * @return array Updated cart item data with revx_base_active_price and revx_base_regular_price.
	 */
	public static function save_pre_discount_prices( \WC_Cart $cart, string $key, array $item, bool $base_currency = false ): array {
		if ( ! isset( $item['data'] ) || ! $item['data'] instanceof \WC_Product ) {
			return $item;
		}

		// Base currency baseline: a currency switcher converts again whenever the cart product's price
		// is read, so a converted baseline would be converted twice. Edit context also skips other price filters.
		$context = $base_currency && Currency_Switcher_Manager::get_active_switcher() ? 'edit' : 'view';

		if ( ! isset( $item['revx_base_active_price'] ) ) {
			$item['revx_base_active_price'] = (float) apply_filters(
				'revenue_base_price_for_discount_filter',
				(float) $item['data']->get_price( $context ),
				self::sale_price_for_filter( $item['data'], $context )
			);
		}

		if ( ! isset( $item['revx_base_regular_price'] ) ) {
			$item['revx_base_regular_price'] = (float) $item['data']->get_regular_price( $context );
		}

		if ( isset( $cart->cart_contents[ $key ] ) ) {
			$cart->cart_contents[ $key ]['revx_base_active_price']  = (float) $item['revx_base_active_price'];
			$cart->cart_contents[ $key ]['revx_base_regular_price'] = (float) $item['revx_base_regular_price'];
		}

		return $item;
	}

	/**
	 * Apply offered and compare-at prices on a cart product (classic + block cart).
	 *
	 * @param \WC_Product $product       Cart product instance.
	 * @param float       $offered_price Discounted unit price.
	 * @param float       $compare_at    Strike/compare-at unit price from pricing basis.
	 * @return void
	 */
	public static function apply_cart_product_prices( \WC_Product $product, float $offered_price, float $compare_at ): void {
		$product->set_price( $offered_price );
		if ( $compare_at > 0 ) {
			$product->set_regular_price( $compare_at );
		}
	}

	/**
	 * Format cart line unit price HTML with optional strike-through.
	 *
	 * @param \WC_Product $product    Cart product instance.
	 * @param float       $compare_at Compare-at unit price.
	 * @param float       $offered    Offered unit price.
	 * @return string
	 */
	public static function format_cart_item_price_html( \WC_Product $product, float $compare_at, float $offered ): string {
		$tax_display = get_option( 'woocommerce_tax_display_cart', 'incl' );

		$display_compare = 'incl' === $tax_display
			? wc_get_price_including_tax( $product, array( 'price' => $compare_at ) )
			: wc_get_price_excluding_tax( $product, array( 'price' => $compare_at ) );

		$display_offered = 'incl' === $tax_display
			? wc_get_price_including_tax( $product, array( 'price' => $offered ) )
			: wc_get_price_excluding_tax( $product, array( 'price' => $offered ) );

		// Strike through only when the offered price is a real reduction (matches the frontend builders).
		if ( $display_offered < $display_compare ) {
			return wp_kses( '<del>' . wc_price( $display_compare ) . '</del> ' . self::format_discounted_price_html( $display_offered, $display_compare ), Campaign_HTML::allowed_tags() );
		}

		return wp_kses( wc_price( $display_offered ), Campaign_HTML::allowed_tags() );
	}

	/**
	 * Whether a discount represents a free offer.
	 *
	 * @param string $discount_type  Discount type.
	 * @param float  $discount_value Discount value.
	 * @return bool
	 */
	public static function is_free_discount( string $discount_type, float $discount_value ): bool {
		$type = sanitize_key( $discount_type );

		return 'free' === $type
			|| ( 'percentage' === $type && $discount_value >= 100.0 )
			|| ( \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::sets_price( $type ) && $discount_value <= 0.0 );
	}

	/**
	 * Whether a percentage discount represents a free offer.
	 *
	 * @param string $discount_type  Discount type.
	 * @param float  $discount_value Discount value.
	 * @return bool
	 */
	public static function is_free_percentage_discount( string $discount_type, float $discount_value ): bool {
		return 'percentage' === sanitize_key( $discount_type ) && $discount_value >= 100.0;
	}

	/**
	 * Format a campaign offer price, using "Free" for a discounted zero value.
	 *
	 * @param float $offered Offered price.
	 * @param float $regular Compare-at price.
	 * @return string
	 */
	public static function format_discounted_price_html( float $offered, float $regular = 0.0 ): string {
		if ( $regular > 0 && $offered <= 0 ) {
			return esc_html__( 'Free', 'revenue' );
		}

		return wp_kses( wc_price( $offered ), Campaign_HTML::allowed_tags() );
	}

	/**
	 * Replace a badge placeholder, preserving the classic "Free" fallback only for default free badges.
	 *
	 * Fixed discounts and prices show their saved amount; only 100% offers and the free type say Free.
	 *
	 * @param string $template           Badge text template.
	 * @param string $discount_type      Discount type.
	 * @param float  $discount_value     Discount value.
	 * @param string $formatted_discount Normal formatted discount value.
	 * @param bool   $has_custom_template Whether the template came from user-entered badge text.
	 * @return string
	 */
	public static function format_discount_badge_text( string $template, string $discount_type, float $discount_value, string $formatted_discount, bool $has_custom_template = false ): string {
		$template        = trim( $template );
		$is_default_text = ! $has_custom_template;

		if ( self::is_free_percentage_discount( $discount_type, $discount_value ) || 'free' === sanitize_key( $discount_type ) ) {
			if ( $is_default_text ) {
				return __( 'Free', 'revenue' );
			}
		}

		return str_replace( '{discount_value}', $formatted_discount, '' !== $template ? $template : '{discount_value}' );
	}

	/**
	 * Format monetary badge amounts without hiding meaningful decimals.
	 *
	 * @param float $amount Monetary amount.
	 * @return string
	 */
	public static function format_badge_currency_amount( float $amount ): string {
		$decimals = abs( $amount - round( $amount ) ) > 0.000001
			? wc_get_price_decimals()
			: 0;

		return html_entity_decode(
			wp_strip_all_tags(
				wc_price(
					$amount,
					array(
						'decimals' => $decimals,
					)
				)
			),
			ENT_QUOTES,
			get_bloginfo( 'charset' )
		);
	}

	/**
	 * The value a condition label's `{discount_value}` tag stands for.
	 *
	 * Mirrors `formatSmartTagDiscount()` in the builder. Empty when there is no discount yet, so the tag
	 * disappears instead of promising "0%".
	 *
	 * @param string $discount_type  Discount type.
	 * @param float  $discount_value Discount value.
	 * @return string
	 */
	public static function format_smart_tag_discount( string $discount_type, float $discount_value ): string {
		$type = sanitize_key( $discount_type );

		if ( '' === $type || 'no_discount' === $type ) {
			return '';
		}

		if ( self::is_free_discount( $type, $discount_value ) ) {
			return __( 'Free', 'revenue' );
		}

		if ( $discount_value <= 0 ) {
			return '';
		}

		return 'percentage' === $type
			? $discount_value . '%'
			: self::format_badge_currency_amount( $discount_value );
	}

	/**
	 * Resolve campaign base price from product/cart item and selected pricing basis.
	 *
	 * @param \WC_Product|array $item         WC_Product object or cart item array.
	 * @param string            $price_basis  Price basis.
	 * @return float
	 */
	public static function resolve_campaign_base_price( $item, string $price_basis ): float {
		$product            = null;
		$base_active_price  = null;
		$base_regular_price = null;

		if ( $item instanceof \WC_Product ) {
			$product = $item;
		} elseif ( is_array( $item ) ) {
			$product            = $item['data'] ?? null;
			$base_active_price  = isset( $item['revx_base_active_price'] ) ? (float) $item['revx_base_active_price'] : null;
			$base_regular_price = isset( $item['revx_base_regular_price'] ) ? (float) $item['revx_base_regular_price'] : null;
		}

		if ( ! $product instanceof \WC_Product ) {
			return 0.0;
		}

		if ( self::PRICE_BASIS_REGULAR_PRICE === $price_basis ) {
			$regular_price = null !== $base_regular_price ? $base_regular_price : (float) $product->get_regular_price();
			if ( $regular_price > 0 ) {
				return (float) apply_filters( 'revenue_base_price_for_discount_filter', $regular_price, self::sale_price_for_filter( $product ) );
			}
			if ( null !== $base_active_price && $base_active_price > 0 ) {
				return $base_active_price;
			}
		}

		if ( null !== $base_active_price && $base_active_price > 0 ) {
			return $base_active_price;
		}

		return (float) apply_filters( 'revenue_base_price_for_discount_filter', (float) $product->get_price(), self::sale_price_for_filter( $product ) );
	}

	/**
	 * The price worth striking through for a line.
	 *
	 * On `active_price` the base is the sale price, which would hide the store's own markdown. The
	 * compare-at is the higher of base and regular, so the shopper sees the full drop.
	 *
	 * @param \WC_Product|array $item        WC_Product object or cart item array.
	 * @param string            $price_basis Price basis.
	 * @return float
	 */
	public static function resolve_compare_at_price( $item, string $price_basis ): float {
		$base = self::resolve_campaign_base_price( $item, $price_basis );

		if ( $item instanceof \WC_Product ) {
			$product = $item;
			$regular = (float) $item->get_regular_price();
		} elseif ( is_array( $item ) ) {
			$product = $item['data'] ?? null;
			$regular = isset( $item['revx_base_regular_price'] )
				? (float) $item['revx_base_regular_price']
				: ( $product instanceof \WC_Product ? (float) $product->get_regular_price() : 0.0 );
		} else {
			return $base;
		}

		if ( ! $product instanceof \WC_Product || $regular <= 0 ) {
			return $base;
		}

		return max( $base, (float) apply_filters( 'revenue_base_price_for_discount_filter', $regular, self::sale_price_for_filter( $product ) ) );
	}

	/**
	 * Whether a discount type and value will actually reduce the price.
	 *
	 * False for 'no_discount' or a zero value.
	 *
	 * @param string $discount_type  Registered discount type.
	 * @param float  $discount_value Discount value.
	 * @return bool True if the discount will change the price.
	 */
	public static function is_discount_active( string $discount_type, float $discount_value ): bool {
		$type = sanitize_key( $discount_type );

		if ( '' === $type || 'no_discount' === $type ) {
			return false;
		}

		if ( 'free' === $type ) {
			return true;
		}

		if ( \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::sets_price( $type ) ) {
			return $discount_value >= 0;
		}

		return $discount_value > 0;
	}

	/**
	 * Calculate the offered price after applying a campaign discount to a base price.
	 *
	 * Single source of truth for campaign discount math. Free types are calculated by the entry point.
	 *
	 * @param float  $base_price     The starting price before discount is applied.
	 * @param string $discount_type  Registered discount type.
	 * @param float  $discount_value Discount magnitude.
	 * @return float The offered price after discount, always >= 0.
	 */
	public static function calculate_discounted_price( float $base_price, string $discount_type, float $discount_value ): float {
		return \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::calculate( $base_price, $discount_type, $discount_value );
	}

	/**
	 * Convert an already-calculated raw base/offered pair for storefront display.
	 *
	 * Apply discounts first so fixed amounts are never subtracted from tax-inclusive prices.
	 *
	 * @param \WC_Product $product      Product used for tax display rules.
	 * @param float       $raw_base     Raw compare-at price.
	 * @param float       $raw_offered  Raw campaign price.
	 * @return array{display_base_price:float,display_offered_price:float}
	 */
	public static function display_price_pair( \WC_Product $product, float $raw_base, float $raw_offered ): array {
		return array(
			'display_base_price'    => (float) wc_get_price_to_display(
				$product,
				array( 'price' => max( 0.0, $raw_base ) )
			),
			'display_offered_price' => (float) wc_get_price_to_display(
				$product,
				array( 'price' => max( 0.0, $raw_offered ) )
			),
		);
	}

	/**
	 * Resolve, discount, then display one product price using the canonical order.
	 *
	 * @param \WC_Product $product        Product or variation.
	 * @param string      $pricing_basis  Campaign pricing basis.
	 * @param string      $discount_type  Discount type.
	 * @param float       $discount_value Discount value.
	 * @param bool        $is_free        Force a zero offered price.
	 * @return array{raw_base_price:float,raw_offered_price:float,display_base_price:float,display_offered_price:float}
	 */
	public static function product_display_price_pair( \WC_Product $product, string $pricing_basis, string $discount_type, float $discount_value, bool $is_free = false ): array {
		$raw_base    = self::resolve_campaign_base_price( $product, self::normalize_price_basis( $pricing_basis ) );
		$raw_offered = $raw_base;

		if ( $is_free ) {
			$raw_offered = 0.0;
		} elseif ( self::is_discount_active( $discount_type, $discount_value ) ) {
			$raw_offered = self::calculate_discounted_price( $raw_base, $discount_type, $discount_value );
		}

		return array_merge(
			array(
				'raw_base_price'    => $raw_base,
				'raw_offered_price' => $raw_offered,
			),
			self::display_price_pair( $product, $raw_base, $raw_offered )
		);
	}

	/**
	 * Calculate the per-unit offered price when a campaign discount is applied to a line.
	 *
	 * Percentages are quantity-independent. Fixed amounts are defined at the configured line quantity and
	 * scale with cart quantity (row qty 2, $10 off: cart qty 4 gives $20, so $5 per unit).
	 *
	 * @param float  $unit_regular           Per-unit base price before discount.
	 * @param int    $cart_quantity          Actual quantity in the cart line.
	 * @param int    $campaign_line_quantity Configured quantity in the campaign row.
	 * @param string $discount_type          Registered discount type.
	 * @param float  $discount_value         Configured discount value.
	 * @return float Per-unit offered price after discount.
	 */
	public static function calculate_unit_price_after_discount(
		float $unit_regular,
		int $cart_quantity,
		int $campaign_line_quantity,
		string $discount_type,
		float $discount_value
	): float {
		$cart_quantity          = max( 1, $cart_quantity );
		$campaign_line_quantity = max( 1, $campaign_line_quantity );
		$line_regular           = $unit_regular * $cart_quantity;
		$type                   = sanitize_key( $discount_type );
		$value                  = max( 0.0, $discount_value );

		if ( \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::is_fixed( $type ) ) {
			$value *= $cart_quantity / $campaign_line_quantity;
		}

		$line_offered = self::calculate_discounted_price( $line_regular, $type, $value );

		return $line_offered / $cart_quantity;
	}

	/**
	 * Format per-line badge display amount for product rows.
	 *
	 * Percentage badges use the configured value; fixed types use actual line savings.
	 *
	 * @param string $discount_type  Canonical discount type.
	 * @param float  $discount_value Configured discount value.
	 * @param float  $line_regular   Line regular total.
	 * @param float  $line_offered   Line offered total.
	 * @return array{amount:float,is_percent:bool}
	 */
	public static function format_line_badge_amount( string $discount_type, float $discount_value, float $line_regular, float $line_offered ): array {
		$type = sanitize_key( $discount_type );

		if ( 'percentage' === $type ) {
			return array(
				'amount'     => max( 0.0, $discount_value ),
				'is_percent' => true,
			);
		}

		return array(
			'amount'     => max( 0.0, $line_regular - $line_offered ),
			'is_percent' => false,
		);
	}
}
