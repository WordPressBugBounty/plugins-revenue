<?php
/**
 * YITH WooCommerce Multi Currency Integration.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Integrations\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Class Yith_Currency_Switcher
 */
class Yith_Currency_Switcher extends Abstract_Currency_Switcher {

	/**
	 * Check if YITH Multi Currency is active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return class_exists( 'YITH_WCMS' ) || class_exists( 'YITH_WC_Multi_Currency' );
	}

	/**
	 * Convert price using YITH convert_price method.
	 *
	 * @param float $price Price in store base currency.
	 * @return float Converted price.
	 */
	public function convert_price( float $price ): float {
		if ( class_exists( 'YITH_WCMS' ) ) {
			if ( function_exists( 'YITH_WCMS' ) ) {
				$yith_wcms = YITH_WCMS();
				if ( is_object( $yith_wcms ) && method_exists( $yith_wcms, 'convert_price' ) ) {
					return (float) $yith_wcms->convert_price( $price, $this->get_active_currency_code() );
				}
			}
		}

		if ( class_exists( 'YITH_WC_Multi_Currency' ) ) {
			if ( function_exists( 'YITH_WC_Multi_Currency' ) ) {
				$yith_mc = YITH_WC_Multi_Currency();
				if ( is_object( $yith_mc ) && method_exists( $yith_mc, 'convert_price' ) ) {
					return (float) $yith_mc->convert_price( $price, $this->get_active_currency_code() );
				}
			}
		}

		return $price;
	}
}
