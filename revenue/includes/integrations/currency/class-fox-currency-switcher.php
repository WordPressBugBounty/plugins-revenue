<?php
/**
 * FOX / WOOCS Currency Switcher Integration.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Integrations\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Class Fox_Currency_Switcher
 */
class Fox_Currency_Switcher extends Abstract_Currency_Switcher {

	/**
	 * Check if WOOCS is active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return class_exists( 'WOOCS' );
	}

	/**
	 * Convert price using WOOCS exchange value method.
	 *
	 * @param float $price Price in store base currency.
	 * @return float Converted price.
	 */
	public function convert_price( float $price ): float {
		global $WOOCS;
		if ( is_object( $WOOCS ) && method_exists( $WOOCS, 'woocs_exchange_value' ) ) {
			return (float) $WOOCS->woocs_exchange_value( $price );
		}
		return $price;
	}
}
