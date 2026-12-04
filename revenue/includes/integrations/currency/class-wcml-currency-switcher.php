<?php
/**
 * WooCommerce Multilingual & Multicurrency (WPML) Integration.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Integrations\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Class Wcml_Currency_Switcher
 */
class Wcml_Currency_Switcher extends Abstract_Currency_Switcher {

	/**
	 * Check if WPML/WCML is active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return class_exists( 'woocommerce_wpml' ) || has_filter( 'wcml_raw_price_amount' );
	}

	/**
	 * Convert price using wcml_raw_price_amount filter.
	 *
	 * @param float $price Price in store base currency.
	 * @return float Converted price.
	 */
	public function convert_price( float $price ): float {
		return (float) apply_filters( 'wcml_raw_price_amount', $price, $this->get_active_currency_code() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WCML hook
	}
}
