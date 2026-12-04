<?php
/**
 * WooCommerce Product Price Based on Country (WCPBC) Integration.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Integrations\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Class Wcpbc_Currency_Switcher
 */
class Wcpbc_Currency_Switcher extends Abstract_Currency_Switcher {

	/**
	 * Check if WCPBC is active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return function_exists( 'wcpbc_the_zone' );
	}

	/**
	 * Convert price using the current zone exchange rate.
	 *
	 * @param float $price Price in store base currency.
	 * @return float Converted price.
	 */
	public function convert_price( float $price ): float {
		$zone = wcpbc_the_zone();
		if ( is_object( $zone ) && method_exists( $zone, 'get_exchange_rate_price' ) ) {
			return (float) $zone->get_exchange_rate_price( $price );
		}
		return $price;
	}

	/**
	 * Get the zone's unrounded exchange rate.
	 *
	 * @return float
	 */
	public function get_rate(): float {
		$zone = wcpbc_the_zone();
		if ( is_object( $zone ) && method_exists( $zone, 'get_exchange_rate' ) ) {
			$rate = (float) $zone->get_exchange_rate();
			if ( $rate > 0 ) {
				return $rate;
			}
		}
		return parent::get_rate();
	}
}
