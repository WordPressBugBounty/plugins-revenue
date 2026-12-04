<?php
/**
 * YayCurrency Switcher Integration.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Integrations\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Class Yaycurrency_Switcher
 */
class Yaycurrency_Switcher extends Abstract_Currency_Switcher {

	/**
	 * Check if YayCurrency is active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return has_filter( 'yay_currency_convert_price' );
	}

	/**
	 * Convert price using yay_currency_convert_price filter.
	 *
	 * @param float $price Price in store base currency.
	 * @return float Converted price.
	 */
	public function convert_price( float $price ): float {
		return (float) apply_filters( 'yay_currency_convert_price', $price ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- YayCurrency hook
	}
}
