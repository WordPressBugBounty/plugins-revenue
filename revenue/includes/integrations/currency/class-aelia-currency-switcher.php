<?php
/**
 * Aelia Currency Switcher Integration.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Integrations\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Class Aelia_Currency_Switcher
 */
class Aelia_Currency_Switcher extends Abstract_Currency_Switcher {

	/**
	 * Check if Aelia Currency Switcher is active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return class_exists( 'WC_Aelia_CurrencySwitcher' );
	}

	/**
	 * Convert price using Aelia's convert method.
	 *
	 * @param float $price Price in store base currency.
	 * @return float Converted price.
	 */
	public function convert_price( float $price ): float {
		if ( class_exists( 'WC_Aelia_CurrencySwitcher' ) ) {
			$aelia = \WC_Aelia_CurrencySwitcher::instance();
			if ( is_object( $aelia ) && method_exists( $aelia, 'convert' ) ) {
				return (float) $aelia->convert( $price, $this->get_base_currency_code(), $this->get_active_currency_code() );
			}
		}
		return $price;
	}
}
