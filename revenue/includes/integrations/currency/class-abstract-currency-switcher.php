<?php
/**
 * Abstract Currency Switcher Integration.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Integrations\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Class Abstract_Currency_Switcher
 */
abstract class Abstract_Currency_Switcher {

	/**
	 * Check if the currency switcher plugin is active and initialized.
	 *
	 * @return bool
	 */
	abstract public function is_active(): bool;

	/**
	 * Convert a price from store's base currency to active currency.
	 *
	 * @param float $price Price in store base currency.
	 * @return float
	 */
	abstract public function convert_price( float $price ): float;

	/**
	 * Get the exchange rate from store base currency to the active currency.
	 *
	 * Probes with a large amount so a switcher that rounds converted prices still gives a usable rate.
	 *
	 * @return float
	 */
	public function get_rate(): float {
		$probe = 1000000.0;

		return $this->convert_price( $probe ) / $probe;
	}

	/**
	 * Get the currently active currency code.
	 *
	 * @return string
	 */
	public function get_active_currency_code(): string {
		return get_woocommerce_currency();
	}

	/**
	 * Get WooCommerce default store currency code.
	 *
	 * @return string
	 */
	public function get_base_currency_code(): string {
		if ( function_exists( 'get_option' ) ) {
			return get_option( 'woocommerce_currency' );
		}
		return 'USD';
	}
}
