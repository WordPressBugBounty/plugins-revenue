<?php
/**
 * Volume tier pricing — qty resolution, line totals, and display prices.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils;

use Revenue\Includes\Campaigns\Campaign_Data_Helper;
use Revenue\Includes\Extensions\Volume_Offer_Types\Offers;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for volume tier price math on the server.
 */
class Volume_Tier_Pricing {

	/**
	 * Resolve campaign offer type for a tier.
	 *
	 * @param string $selected_offer_type Campaign selectedOfferType value.
	 * @param array  $tier              Tier payload.
	 * @return string
	 */
	public static function resolve_offer_type( string $selected_offer_type, array $tier ): string {
		return Offers::resolve_tier_type( $selected_offer_type, $tier );
	}

	/**
	 * Normalize a discount type.
	 *
	 * @param string $discount_type Discount type to normalize.
	 * @return string
	 */
	public static function normalize_discount_type( string $discount_type ): string {
		return Campaign_Data_Helper::instance()->normalize_discount_type( $discount_type );
	}

	/**
	 * Whether tier is buy-x-get-y under the current offer type.
	 *
	 * @param array  $tier              Tier payload.
	 * @param string $selected_offer_type Campaign offer type.
	 * @return bool
	 */
	public static function is_tier_buy_x_get_y( array $tier, string $selected_offer_type ): bool {
		return Offers::is_buy_x_get_y( self::resolve_offer_type( $selected_offer_type, $tier ) );
	}

	/**
	 * Free units a buy_x_get_y tier grants for a paid quantity.
	 *
	 * The tier is a ratio, not a one-shot reward: "buy 10 get 2" gives 4 at 20 paid units,
	 * 6 at 30, and so on. Anything left over below the next whole multiple grants nothing.
	 *
	 * @param array  $tier                Tier payload.
	 * @param string $selected_offer_type Campaign offer type.
	 * @param int    $paid_qty            Paid (non-gift) quantity in the cart.
	 * @return int
	 */
	public static function resolve_free_quantity( array $tier, string $selected_offer_type, int $paid_qty ): int {

		/**
		 * Resolve free units supplied by an offer extension.
		 *
		 * @param int    $quantity            Default free quantity.
		 * @param array  $tier                Tier payload.
		 * @param string $selected_offer_type Campaign offer type.
		 * @param int    $paid_qty            Paid quantity.
		 */
		return (int) apply_filters(
			'revenue_volume_tier_free_quantity',
			0,
			$tier,
			$selected_offer_type,
			$paid_qty
		);
	}

	/**
	 * Tier min/max quantity bounds.
	 *
	 * @param array  $tier              Tier payload.
	 * @param string $selected_offer_type Campaign selectedOfferType value, used to detect buy_x_get_y tiers.
	 * @param bool   $is_last_tier           Whether this is the last tier.
	 * @return array{min:int,max:int|float}
	 */
	public static function get_tier_qty_bounds( array $tier, string $selected_offer_type = '', bool $is_last_tier = false ): array {
		/**
		 * Resolve quantity bounds supplied by an offer extension.
		 *
		 * @param array|null $bounds              Extension bounds.
		 * @param array      $tier                Tier payload.
		 * @param string     $selected_offer_type Campaign offer type.
		 */
		$extension_bounds = apply_filters(
			'revenue_volume_tier_quantity_bounds',
			null,
			$tier,
			$selected_offer_type
		);

		if ( null !== $extension_bounds ) {
			return $extension_bounds;
		}

		$raw_min = (int) ( $tier['quantityMin'] ?? $tier['min_quantity'] ?? 0 );
		$raw_max = (int) ( $tier['quantityMax'] ?? $tier['max_quantity'] ?? 0 );
		$has_min = $raw_min > 0;
		$has_max = $raw_max > 0;

		$min              = $has_min ? $raw_min : ( $has_max ? $raw_max : 1 );
		$is_unlimited_max = $is_last_tier
			&& Offers::is_range( self::resolve_offer_type( $selected_offer_type, $tier ) )
			&& '' === ( $tier['quantityMax'] ?? $tier['max_quantity'] ?? null );

		$max = $is_unlimited_max ? INF : ( $has_max ? $raw_max : $min );

		return array(
			'min' => max( 1, $min ),
			'max' => max( max( 1, $min ), $max ),
		);
	}

	/**
	 * Quantity used for line/display pricing on initial render.
	 *
	 * @param array  $tier              Tier payload.
	 * @param string $selected_offer_type Campaign offer type.
	 * @param int    $selected_qty      Optional runtime qty (range stepper).
	 * @return int
	 */
	public static function resolve_tier_qty( array $tier, string $selected_offer_type, int $selected_qty = 0, bool $is_last_tier = false ): int {
		$bounds     = self::get_tier_qty_bounds( $tier, $selected_offer_type, $is_last_tier );
		$offer_type = self::resolve_offer_type( $selected_offer_type, $tier );
		$is_range   = 'range' === $offer_type && $bounds['max'] > $bounds['min'];

		if ( $is_range ) {
			if ( $selected_qty > 0 ) {
				return max( $bounds['min'], min( $bounds['max'], $selected_qty ) );
			}
			return $bounds['min'];
		}

		// Fixed tier: collapsed min equals max in normalized tiers.
		return $bounds['max'];
	}

	/**
	 * Resolve the active tier for aggregated cart quantity (auto-upgrade ladder).
	 *
	 * Walks tiers in order and keeps the last tier whose minimum quantity is met, so
	 * tier order decides the winner when several match. Sorting them is the store owner's job.
	 * When quantity exceeds a non-last tier's maximum, that tier's discount still applies
	 * until a later tier's minimum is reached. Above the last tier's maximum, the last
	 * tier discount always applies (canBuyExtraItems is template-only for qty selector).
	 *
	 * @param array  $tiers               Tier payloads.
	 * @param string $selected_offer_type Campaign selectedOfferType.
	 * @param int    $aggregated_qty      Aggregated main-line quantity.
	 * @return array{index:int,tier:array}|null
	 */
	public static function resolve_cart_tier_for_quantity( array $tiers, string $selected_offer_type, int $aggregated_qty ): ?array {
		if ( $aggregated_qty < 1 || empty( $tiers ) ) {
			return null;
		}

		$matched = null;

		foreach ( $tiers as $index => $tier ) {
			if ( ! is_array( $tier ) ) {
				continue;
			}

			$bounds = self::get_tier_qty_bounds( $tier, $selected_offer_type );
			if ( $aggregated_qty < $bounds['min'] ) {
				continue;
			}

			$matched = array(
				'index' => (int) $index,
				'tier'  => $tier,
			);
		}

		if ( null === $matched ) {
			return null;
		}

		return $matched;
	}

	/**
	 * Compute line regular and offered totals.
	 *
	 * @param float  $unit_price     Unit base price.
	 * @param int    $qty            Tier quantity.
	 * @param string $discount_type  Discount type.
	 * @param float  $discount_value Discount value.
	 * @return array{line_regular:float,line_offered:float,unit_regular:float,unit_offered:float}
	 */
	public static function compute_line_prices( float $unit_price, int $qty, string $discount_type, float $discount_value ): array {
		$qty          = max( 1, $qty );
		$type         = Campaign_Data_Helper::instance()->normalize_discount_type( $discount_type ?: 'percentage' );
		$line_regular = max( 0.0, $unit_price * $qty );
		$line_offered = Campaign_Pricing_Util::calculate_discounted_price( $line_regular, $type, $discount_value );
		$divisor      = $qty > 0 ? $qty : 1;

		return array(
			'line_regular' => (float) $line_regular,
			'line_offered' => (float) $line_offered,
			'unit_regular' => (float) ( $line_regular / $divisor ),
			'unit_offered' => (float) ( $line_offered / $divisor ),
		);
	}

	/**
	 * Per-unit offer price after discount (for offer_price field).
	 *
	 * @param float  $unit_price     Unit base price.
	 * @param string $discount_type  Discount type.
	 * @param float  $discount_value Discount value.
	 * @return float
	 */
	public static function compute_unit_offer_price( float $unit_price, string $discount_type, float $discount_value ): float {
		$prices = self::compute_line_prices( $unit_price, 1, $discount_type, $discount_value );
		return (float) $prices['unit_offered'];
	}

	/**
	 * Display prices for tier card (line or per-unit).
	 *
	 * @param float $line_regular        Line regular total.
	 * @param float $line_offered        Line offered total.
	 * @param int   $qty                 Tier quantity divisor.
	 * @param bool  $show_price_per_product Show /each suffix and per-unit amounts.
	 * @return array{display_offered:float,display_regular:float,show_per_unit:bool,price_suffix:string}
	 */
	public static function compute_display_prices( float $line_regular, float $line_offered, int $qty, bool $show_price_per_product ): array {
		$qty = max( 1, $qty );

		if ( $show_price_per_product ) {
			return array(
				'display_offered' => (float) ( $line_offered / $qty ),
				'display_regular' => (float) ( $line_regular / $qty ),
				'show_per_unit'   => true,
				'price_suffix'    => '/' . __( 'each', 'revenue' ),
			);
		}

		return array(
			'display_offered' => (float) $line_offered,
			'display_regular' => (float) $line_regular,
			'show_per_unit'   => false,
			'price_suffix'    => '',
		);
	}

	/**
	 * Full tier price payload for templates.
	 *
	 * @param float  $unit_price             Unit base price.
	 * @param array  $tier                   Tier payload.
	 * @param string $selected_offer_type    Campaign offer type.
	 * @param bool   $show_price_per_product Display per-unit prices.
	 * @param int    $selected_qty           Optional runtime qty.
	 * @param bool   $is_last_tier           Whether this is the last tier.
	 * @return array
	 */
	public static function build_tier_price_payload(
		float $unit_price,
		array $tier,
		string $selected_offer_type,
		bool $show_price_per_product,
		int $selected_qty = 0,
		bool $is_last_tier = false
	): array {
		/**
		 * Resolve a complete price payload supplied by an offer extension.
		 *
		 * @param array|null $payload                Extension payload.
		 * @param float      $unit_price             Unit base price.
		 * @param array      $tier                   Tier payload.
		 * @param string     $selected_offer_type    Campaign offer type.
		 * @param bool       $show_price_per_product Per-unit display setting.
		 * @param int        $selected_qty           Runtime quantity.
		 * @param bool       $is_last_tier           Whether this is the last tier.
		 */
		$extension_payload = apply_filters(
			'revenue_volume_tier_price_payload',
			null,
			$unit_price,
			$tier,
			$selected_offer_type,
			$show_price_per_product,
			$selected_qty,
			$is_last_tier
		);

		if ( null !== $extension_payload ) {
			return $extension_payload;
		}

		$discount_type  = Campaign_Data_Helper::instance()->normalize_discount_type( (string) ( $tier['discount_type'] ?? 'percentage' ) );
		$discount_value = (float) ( $tier['discount_value'] ?? 0 );
		$qty            = self::resolve_tier_qty( $tier, $selected_offer_type, $selected_qty, $is_last_tier );
		$line_prices = self::compute_line_prices( $unit_price, $qty, $discount_type, $discount_value );
		$display = self::compute_display_prices(
			$line_prices['line_regular'],
			$line_prices['line_offered'],
			$qty,
			$show_price_per_product
		);

		return array_merge(
			$line_prices,
			$display,
			array(
				'tier_quantity'  => $qty,
				'discount_type'  => $discount_type,
				'discount_value' => $discount_value,
				'offer_price'    => self::compute_unit_offer_price( $unit_price, $discount_type, $discount_value ),
			)
		);
	}
}
