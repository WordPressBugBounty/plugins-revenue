<?php
/**
 * VillaTheme WooCommerce Multi Currency (CURCY) Integration.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Integrations\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Class Curcy_Currency_Switcher
 */
class Curcy_Currency_Switcher extends Abstract_Currency_Switcher {

	/**
	 * Check if CURCY is active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return function_exists( 'wmc_get_price' );
	}

	/**
	 * Convert price using wmc_get_price helper.
	 *
	 * @param float $price Price in store base currency.
	 * @return float Converted price.
	 */
	public function convert_price( float $price ): float {
		return (float) wmc_get_price( $price );
	}
}
