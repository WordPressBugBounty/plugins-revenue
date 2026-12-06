<?php

/**
 * Plugin Name: WowRevenue - Product Bundles & Bulk Discounts
 * Plugin URI: https://www.wowrevenue.com/
 * Description: WowRevenue is a product bundles plugin with various discount campaigns, allowing you to create enticing offers and encourage shoppers to make more purchases. As a result, your average order value and overall revenue will be increased.
 * Version: 3.2.0
 * Author: WowRevenue
 * Author URI: https://www.wowrevenue.com/
 * License: GPLv3
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: revenue
 * Domain Path: /languages
 * Requires at least: 6.8
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 *
 * @package          Revenue
 */

// If the file is called directly, abort it.

defined( 'ABSPATH' ) || exit;
if ( ! defined( 'REVENUE_FILE' ) ) {
	define( 'REVENUE_FILE', __FILE__ );
}

if ( ! defined( 'REVENUE_PATH' ) ) {
	define( 'REVENUE_PATH', plugin_dir_path( __FILE__ ) );
}

if ( ! defined( 'REVENUE_URL' ) ) {
	define( 'REVENUE_URL', plugin_dir_url( __FILE__ ) );
}

if ( ! defined( 'REVENUE_VER' ) ) {
	define( 'REVENUE_VER', '3.2.0' );
}

if ( ! defined( 'REVENUE_INTEGRATION_API' ) ) {
	define( 'REVENUE_INTEGRATION_API', 1 );
}

// // Auto-generate translation files from .po files
// require_once REVENUE_PATH . 'language-tools/auto-generate-translations.php';

// Include the main Init class.
if ( ! class_exists( 'Revenue\Includes\Init', false ) ) {
	include_once REVENUE_PATH . 'includes/class-init.php';
}

if ( ! function_exists( 'revenue_autoloader' ) ) {
	/**
	 * Autoloader function
	 *
	 * @param string $class_name class name.
	 * @return void
	 */
	function revenue_autoloader( $class_name ) {
		$prefix = 'Revenue\\Includes\\';
		$len    = strlen( $prefix );

		if ( strncmp( $prefix, $class_name, $len ) !== 0 ) {
			return; // Not our namespace
		}

		$relative_class = substr( $class_name, $len );
		$segments       = explode( '\\', $relative_class );
		$file_name      = array_pop( $segments );
		$subfolder      = str_replace( '_', '-', strtolower( implode( '/', $segments ) ) );

		$is_trait     = ( 'traits' === $subfolder || strpos( $subfolder, 'traits' ) !== false );
		$is_interface = ( 'contracts' === $subfolder || strpos( $subfolder, 'contracts' ) !== false
			|| 'interface' === $subfolder || strpos( $subfolder, 'interface' ) !== false );
		$prefix_type  = $is_trait ? 'trait-' : ( $is_interface ? 'interface-' : 'class-' );

		$file_name = strtolower(
			str_replace( '_', '-', preg_replace( '/([a-z])([A-Z])/', '$1-$2', $file_name ) )
		);

		if ( $is_trait ) {
			$file_name = str_replace( '-trait', '', $file_name );
		}

		$file = REVENUE_PATH . 'includes/' . ( $subfolder ? $subfolder . '/' : '' ) . $prefix_type . $file_name . '.php';

		if ( file_exists( $file ) ) {
			require_once $file;
			return;
		}
	}
}

spl_autoload_register( 'revenue_autoloader' );

// Register the Wow Bundle and Wow Mix Match product types, and everything else that must be in
// place before `Init::init_classes()` fires on `init` priority 11 -- product class aliasing,
// admin-screen guards, cart/frontend registration, and the link/price/content sync services. See
// Product_Types_Bootstrap's docblock for why each piece has to run this early.
\Revenue\Includes\Products\Product_Types_Bootstrap::init();

if ( ! function_exists( 'revenue' ) ) {

	/**
	 * Get Revenue Functions
	 *
	 * @return \Revenue\Includes\Revenue_Functions
	 */
	function revenue() {

		if ( ! isset( $GLOBALS['revenue_functions'] ) ) {

			$GLOBALS['revenue_functions'] = new \Revenue\Includes\Revenue_Functions(); // Using runtime cache.
		}

		return $GLOBALS['revenue_functions'];
	}
}


/**
 * Loads Revenue
 *
 * @since 1.0.0
 */
if ( ! function_exists( 'revenue_run' ) ) {

	/**
	 * Undocumented function
	 *
	 * @return \Revenue\Includes\Init Instance of Init.
	 */
	function revenue_run() {
		return \Revenue\Includes\Init::init();
	}
}

// Register the neutral integration protocol before WooCommerce initializes.
\Revenue\Includes\Integrations\Integration_API::init();

// AI tools (MCP): off until an administrator turns them on in WowRevenue > AI Tools.
\Revenue\Includes\MCP\MCP::init();

// Kick off.
revenue_run();

// Initialize Legacy V2 runtime compatibility layer.
if ( file_exists( REVENUE_PATH . 'includes/legacy-v2/class-campaign-runtime-bootstrap.php' ) ) {
	require_once REVENUE_PATH . 'includes/legacy-v2/class-campaign-runtime-bootstrap.php';
	\Revenue\Includes\Legacy_V2\Campaign_Runtime_Bootstrap::init();

	if ( file_exists( REVENUE_PATH . 'includes/legacy-v2/class-ajax-dispatcher.php' ) ) {
		require_once REVENUE_PATH . 'includes/legacy-v2/class-ajax-dispatcher.php';
		\Revenue\Includes\Legacy_V2\Legacy_V2_Ajax_Dispatcher::instance()->init();
	}

	if ( file_exists( REVENUE_PATH . 'includes/legacy-v2/class-shortcode-dispatcher.php' ) ) {
		require_once REVENUE_PATH . 'includes/legacy-v2/class-shortcode-dispatcher.php';
		\Revenue\Includes\Legacy_V2\Legacy_V2_Shortcode_Dispatcher::init();
	}

	if ( file_exists( REVENUE_PATH . 'includes/legacy-v2/class-cart-order-ownership.php' ) ) {
		require_once REVENUE_PATH . 'includes/legacy-v2/class-cart-order-ownership.php';
		\Revenue\Includes\Legacy_V2\Legacy_V2_Cart_Order_Ownership::init();
	}
}
