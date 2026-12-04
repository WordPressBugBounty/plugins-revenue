<?php
/**
 * File-scope bootstrap for the Wow Bundle and Wow Mix Match product types.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Products;

use Revenue\Includes\Products\Wow_Bundle\Wow_Bundle_Frontend;
use Revenue\Includes\Products\Wow_Bundle\Wow_Bundle_Cart;
use Revenue\Includes\Products\Wow_Bundle\Wow_Bundle_Cart_Display;
use Revenue\Includes\Products\Wow_Mix_Match\Wow_Mix_Match_Frontend;
use Revenue\Includes\Products\Wow_Mix_Match\Wow_Mix_Match_Cart;
use Revenue\Includes\Products\Wow_Mix_Match\Wow_Mix_Match_Cart_Display;
use Revenue\Includes\Services\Wow_Bundle_Link_Service;
use Revenue\Includes\Services\Wow_Bundle_Price_Sync;
use Revenue\Includes\Services\Wow_Bundle_Content_Sync;
use Revenue\Includes\Services\Wow_Mix_Match_Link_Service;
use Revenue\Includes\Services\Wow_Mix_Match_Price_Sync;
use Revenue\Includes\Services\Wow_Mix_Match_Content_Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Registers everything the two bundle product types need before `Init::init_classes()` runs.
 *
 * `init()` runs from revenue.php at file scope, not from `Init::init_classes()` (init priority 11).
 * A product loaded before the `woocommerce_product_class` filter exists comes back as
 * `WC_Product_Simple`, and saving it rewrites the derived price meta.
 *
 * Order: the class alias autoloader first, then the registrar and admin panels (both must beat the
 * first `wc_get_product()`). The link and price sync listen to hooks fired from product saves, which
 * can happen before init 11, so they must also register here. Wow Mix Match mirrors the bundle block;
 * its frontend, cart and cart display classes are still skeletons whose `init()` registers nothing.
 *
 * @see docs/campaigns/mix-match-product/README.md
 */
class Product_Types_Bootstrap {

	/**
	 * Run every file-scope registration the two bundle product types need.
	 *
	 * @return void
	 */
	public static function init() {

		spl_autoload_register( array( __CLASS__, 'alias_product_classes' ) );

		Product_Type_Registrar::init();
		Product_Admin_Panels::init();

		Wow_Bundle_Frontend::init();
		Wow_Bundle_Cart::init();
		Wow_Bundle_Cart_Display::init();
		Wow_Bundle_Link_Service::init();
		Wow_Bundle_Price_Sync::init();
		Wow_Bundle_Content_Sync::init();

		Wow_Mix_Match_Frontend::init();
		Wow_Mix_Match_Cart::init();
		Wow_Mix_Match_Cart_Display::init();
		Wow_Mix_Match_Link_Service::init();
		Wow_Mix_Match_Price_Sync::init();
		Wow_Mix_Match_Content_Sync::init();
	}

	/**
	 * Exposes Revenue product classes under the global class names WooCommerce expects.
	 *
	 * The Products REST controllers skip the `woocommerce_product_class` filter when the payload has a
	 * `type`: they `class_exists()` the name from `get_classname_from_product_type()` and fall back to
	 * `WC_Product_Simple`, clobbering the derived price meta. That method splits on hyphens, so
	 * `wow_bundle` becomes `WC_Product_Wow_bundle`; class names are case-insensitive, so one alias covers
	 * every casing.
	 *
	 * Must stay lazy: a file-scope `class_alias()` would load a `WC_Product` subclass before WooCommerce
	 * exists. `revenue_autoloader()` ignores global names, hence this separate autoloader.
	 *
	 * @param string $class_name Class name being autoloaded.
	 * @return void
	 */
	public static function alias_product_classes( $class_name ) {

		// Keys are lowercase because the lookup is case-insensitive; the alias is always created
		// under the canonical spelling, derived from the namespaced name so the two cannot drift.
		$global_product_classes = array(
			'wc_product_wow_bundle'    => 'Revenue\\Includes\\Products\\Wow_Bundle\\WC_Product_Wow_Bundle',
			'wc_product_wow_mix_match' => 'Revenue\\Includes\\Products\\Wow_Mix_Match\\WC_Product_Wow_Mix_Match',
		);

		$key = strtolower( $class_name );

		if ( ! isset( $global_product_classes[ $key ] ) ) {
			return;
		}

		// Without WooCommerce there is no parent class to extend. Returning leaves the name
		// undefined, so callers take their existing not-found path instead of fataling.
		if ( ! class_exists( 'WC_Product' ) ) {
			return;
		}

		$namespaced_class = $global_product_classes[ $key ];

		if ( ! class_exists( $namespaced_class ) ) {
			return;
		}

		class_alias( $namespaced_class, substr( strrchr( $namespaced_class, '\\' ), 1 ) );
	}
}
