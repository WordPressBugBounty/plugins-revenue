<?php
/**
 * Per-product discount.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Extensions\Pricing;

defined( 'ABSPATH' ) || exit;

/**
 * Free prices a campaign's whole offer at one shared rate. Pricing each product on its own is
 * a capability an extension claims for a campaign type on `revenue_per_product_discount_campaign_types`.
 * A stored per-product campaign nobody claimed is price-moving, so `Registry_Validator` takes it off.
 */
final class Per_Product_Discount {

	/**
	 * Campaign types that have a per-product mode.
	 *
	 * @var string[]
	 */
	private const CAMPAIGN_TYPES = array( 'bundle_product', 'buy_x_get_y' );

	/**
	 * Campaign types that have a per-product mode and something claimed it.
	 *
	 * @return string[]
	 */
	public static function available(): array {
		$types = array_intersect( self::CAMPAIGN_TYPES, (array) apply_filters( 'revenue_per_product_discount_campaign_types', array() ) );
		$hooks = array(
			'bundle_product' => array( 'revenue_wow_bundle_main_offered_range', 'revenue_bundle_selection_delta', 'revenue_bundle_variation_price_deltas', 'revenue_bundle_template_items' ),
			'buy_x_get_y'    => array( 'revenue_bxgy_row_discount', 'revenue_bxgy_native_item_price', 'revenue_bxgy_offer_unit_price', 'revenue_bxgy_template_product_discount', 'revenue_bxgy_template_offer_rows', 'revenue_bxgy_template_variation_price' ),
		);

		// An older add-on may advertise an option without providing the API 2 handlers.
		// Keep its saved campaigns unavailable rather than charging a different price.
		return array_values(
			array_filter(
				$types,
				static function ( $type ) use ( $hooks ) {
					foreach ( $hooks[ $type ] as $hook ) {
						if ( ! has_filter( $hook ) ) {
							return false;
						}
					}
					return true;
				}
			)
		);
	}

	/**
	 * Is the per-product discount available for a campaign type.
	 *
	 * @param string $campaign_type Campaign type slug.
	 * @return bool
	 */
	public static function is_available( string $campaign_type ): bool {
		return in_array( $campaign_type, self::available(), true );
	}

	/**
	 * Does the campaign type have a per-product mode.
	 *
	 * @param string $campaign_type Campaign type slug.
	 * @return bool
	 */
	public static function has_mode( string $campaign_type ): bool {
		return in_array( $campaign_type, self::CAMPAIGN_TYPES, true );
	}

	/**
	 * Does the campaign apply one shared offer to all its products.
	 *
	 * @param mixed  $offer_on      Stored `offer_on` value, empty means `all_product`.
	 * @param string $campaign_type Campaign type slug.
	 * @return bool
	 */
	public static function is_global( $offer_on, string $campaign_type ): bool {
		return in_array( (string) $offer_on, array( '', 'all_product' ), true ) || ! self::is_available( $campaign_type );
	}
}
