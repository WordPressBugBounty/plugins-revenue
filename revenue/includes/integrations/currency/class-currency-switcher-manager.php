<?php
/**
 * Currency Switcher Manager.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Integrations\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Class Currency_Switcher_Manager
 */
class Currency_Switcher_Manager {

	/**
	 * Cached active currency switcher instance.
	 *
	 * @var Abstract_Currency_Switcher|null
	 */
	private static $active_switcher = null;

	/**
	 * Flag to check if we have already looked up the active switcher.
	 *
	 * @var bool
	 */
	private static $has_looked_up = false;

	/**
	 * Depth of open in_base_domain() scopes.
	 *
	 * @var int
	 */
	private static $base_domain_depth = 0;

	/**
	 * Run a callback with convert_price() as a no-op.
	 *
	 * For pricing done on base currency amounts: the switcher converts the cart product's price
	 * itself on read, so converting fixed amounts here as well would apply the rate twice.
	 *
	 * @param callable $callback Callback to run.
	 * @return mixed Callback result.
	 */
	public static function in_base_domain( callable $callback ) {
		++self::$base_domain_depth;
		try {
			return $callback();
		} finally {
			--self::$base_domain_depth;
		}
	}

	/**
	 * Get all registered currency switcher integrations.
	 *
	 * @return array<Abstract_Currency_Switcher>
	 */
	public static function get_switchers(): array {
		return array(
			new Fox_Currency_Switcher(),
			new Yaycurrency_Switcher(),
			new Wcpbc_Currency_Switcher(),
			new Curcy_Currency_Switcher(),
			new Yith_Currency_Switcher(),
			new Aelia_Currency_Switcher(),
			new Wcml_Currency_Switcher(),
		);
	}

	/**
	 * Get the currently active currency switcher.
	 *
	 * @return Abstract_Currency_Switcher|null
	 */
	public static function get_active_switcher(): ?Abstract_Currency_Switcher {
		if ( self::$has_looked_up ) {
			return self::$active_switcher;
		}

		self::$has_looked_up = true;
		foreach ( self::get_switchers() as $switcher ) {
			if ( $switcher->is_active() ) {
				self::$active_switcher = $switcher;
				break;
			}
		}

		return self::$active_switcher;
	}

	/**
	 * Convert a price from base currency to active currency.
	 *
	 * @param float $price Price in store base currency.
	 * @return float Converted price.
	 */
	public static function convert_price( float $price ): float {
		if ( $price <= 0 ) {
			return 0.0;
		}

		if ( self::$base_domain_depth > 0 ) {
			return $price;
		}

		$switcher = self::get_active_switcher();
		if ( $switcher ) {
			return $switcher->convert_price( $price );
		}

		return $price;
	}

	/**
	 * Get the base to active currency rate. 1 inside a base domain or with no switcher.
	 *
	 * @return float
	 */
	public static function get_rate(): float {
		if ( self::$base_domain_depth > 0 ) {
			return 1.0;
		}

		$switcher = self::get_active_switcher();

		return $switcher ? $switcher->get_rate() : 1.0;
	}

	/**
	 * Turn an amount priced in the active currency back into store base currency.
	 *
	 * @param float $price Amount in the active currency (may be negative, e.g. a delta).
	 * @return float Amount in store base currency.
	 */
	public static function to_base_price( float $price ): float {
		$rate = self::get_rate();

		if ( $rate <= 0 || 1.0 === $rate ) {
			return $price;
		}

		return round( $price / $rate, 6 );
	}
}
