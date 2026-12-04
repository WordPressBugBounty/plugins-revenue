<?php
/**
 * Bootstrap and Entry Point for Legacy V2 Campaign Runtime.
 *
 * @package Revenue\Includes\Legacy_V2
 */

namespace Revenue\Includes\Legacy_V2;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Compatibility runtime for campaign records saved before V3.
 *
 * Executes saved V2 settings and their storefront, cart and order integrations.
 * The additive editor registry and REST adapter manage raw V2 records without
 * passing them through the native V3 campaign schema or singleton services.
 * Campaign version selects the runtime independently of support licensing,
 * installation date, campaign count or account history.
 */
class Campaign_Runtime_Bootstrap {

	/**
	 * Instance of Campaign_Runtime_Bootstrap.
	 *
	 * @var Campaign_Runtime_Bootstrap|null
	 */
	private static $instance = null;

	/**
	 * Legacy Revenue_Functions instance.
	 *
	 * @var \Revenue\Revenue_Functions|null
	 */
	private static $legacy_functions = null;

	/**
	 * Legacy Revenue_Campaign instance.
	 *
	 * @var \Revenue\Revenue_Campaign|null
	 */
	private static $legacy_campaign_runtime = null;

	/**
	 * Get singleton instance.
	 *
	 * @return Campaign_Runtime_Bootstrap
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Initialize legacy V2 subsystem.
	 */
	public static function init() {
		self::instance()->bootstrap();
	}

	/**
	 * Get legacy functions instance.
	 *
	 * @return \Revenue\Revenue_Functions
	 */
	public static function get_legacy_functions() {
		if ( null === self::$legacy_functions ) {
			self::instance()->load_files();
			if ( class_exists( '\\Revenue\\Revenue_Functions' ) ) {
				self::$legacy_functions = new \Revenue\Revenue_Functions();
			}
		}
		return self::$legacy_functions;
	}

	/**
	 * Bootstrap legacy core runtime.
	 */
	public function bootstrap() {
		$this->load_files();
		add_action( 'init', array( Editor_Registry::class, 'init' ), 9 );
		$this->register_assets();
		$this->register_ajax();

		add_action( 'init', array( $this, 'on_init' ), 20 );
	}

	/**
	 * Load legacy V2 PHP files.
	 */
	public function load_files() {
		$base_dir = REVENUE_PATH . 'includes/legacy-v2/';

		if ( file_exists( $base_dir . 'traits/trait-singleton-v2.php' ) ) {
			require_once $base_dir . 'traits/trait-singleton-v2.php';
		}

		require_once $base_dir . 'class-router.php';
		require_once $base_dir . 'class-repository.php';
		if ( ! defined( 'REVENUE_LEGACY_DATA_VERSION' ) ) { define( 'REVENUE_LEGACY_DATA_VERSION', '2.3.2' ); }
		foreach ( array( 'fields', 'schema', 'registry', 'repository', 'serializer', 'service', 'resources', 'settings' ) as $editor_file ) { require_once $base_dir . 'class-editor-' . $editor_file . '.php'; }

		if ( file_exists( $base_dir . 'class-analytics-adapter.php' ) ) {
			require_once $base_dir . 'class-analytics-adapter.php';
		}

		if ( file_exists( $base_dir . 'class-converter.php' ) ) {
			require_once $base_dir . 'class-converter.php';
		}

		if ( file_exists( $base_dir . 'services/class-revenue-product-context.php' ) ) {
			require_once $base_dir . 'services/class-revenue-product-context.php';
		}

		if ( ! class_exists( '\\Revenue\\Revenue_Functions' ) && file_exists( $base_dir . 'class-revenue-functions.php' ) ) {
			require_once $base_dir . 'class-revenue-functions.php';
		}

		if ( ! class_exists( '\\Revenue\\Revenue_Template_Utils' ) && file_exists( $base_dir . 'class-revenue-template-utils.php' ) ) {
			require_once $base_dir . 'class-revenue-template-utils.php';
		}

		if ( file_exists( $base_dir . 'class-legacy-v2-runtime.php' ) ) {
			require_once $base_dir . 'class-legacy-v2-runtime.php';
		}

		if ( ! class_exists( '\\Revenue\\Revenue_Campaign' ) && file_exists( $base_dir . 'class-revenue-campaign.php' ) ) {
			require_once $base_dir . 'class-revenue-campaign.php';
		}

		// Load campaign type handlers
		$campaign_files = array(
			'class-revenue-normal-discount.php',
			'class-revenue-bundle-discount.php',
			'class-revenue-volume-discount.php',
			'class-revenue-buy-x-get-y.php',
			'class-revenue-free-shipping-bar.php',
			'class-revenue-countdown-timer.php',
			'class-revenue-stock-scarcity.php',
			'class-revenue-next-order-coupon.php',
		);

		foreach ( $campaign_files as $file ) {
			if ( file_exists( $base_dir . 'campaigns/' . $file ) ) {
				require_once $base_dir . 'campaigns/' . $file;
			}
		}
	}

	/**
	 * Initialize legacy campaign runtime on init.
	 */
	public function on_init() {
		// Legacy runtime hooks call WC()/WC()->session directly (e.g. next-order-coupon
		// applicability checks run eagerly here). Without WooCommerce active those calls
		// fatal on every front-end request, so the whole runtime stays off until it's there.
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		if ( class_exists( '\\Revenue\\Includes\\Legacy_V2\\Legacy_V2_Runtime' ) && null === self::$legacy_campaign_runtime ) {
			Legacy_V2_Runtime::instance()->register_hooks();
			self::$legacy_campaign_runtime = Legacy_V2_Runtime::instance()->implementation;
		}
	}

	/**
	 * Enqueue isolated legacy V2 assets.
	 */
	public function register_assets() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ), 20 );
	}

	/**
	 * Enqueue legacy V2 CSS and JS scripts when legacy campaigns are present.
	 */
	public function enqueue_frontend_assets() {
		$active_legacy = Legacy_V2_Repository::get_active_legacy_campaigns();
		if ( empty( $active_legacy ) && ! Legacy_V2_Router::request_has_legacy_campaigns() ) {
			return;
		}

		$asset_url = REVENUE_URL . 'assets/legacy-v2/';

		// CSS Assets
		wp_enqueue_style( 'revenue-legacy-v2-campaign', $asset_url . 'css/frontend/campaign.css', array(), REVENUE_VER );
		wp_enqueue_style( 'revenue-legacy-v2-responsive', $asset_url . 'css/frontend/responsive.css', array(), REVENUE_VER );
		wp_enqueue_style( 'revenue-legacy-v2-utility', $asset_url . 'css/frontend/utility.css', array(), REVENUE_VER );

		// JS Assets
		wp_enqueue_script( 'revenue-legacy-v2-add-to-cart', $asset_url . 'js/frontend/add-to-cart.js', array( 'jquery' ), REVENUE_VER, true );
		wp_enqueue_script( 'revenue-legacy-v2-campaign', $asset_url . 'js/frontend/campaign.js', array( 'jquery', 'revenue-legacy-v2-add-to-cart' ), REVENUE_VER, true );
		wp_enqueue_script( 'revenue-legacy-v2-variation', $asset_url . 'js/frontend/variation-product-selection.js', array( 'jquery' ), REVENUE_VER, true );
		wp_enqueue_script( 'revenue-legacy-v2-checkbox', $asset_url . 'js/frontend/checkbox-handler.js', array( 'jquery' ), REVENUE_VER, true );
		wp_enqueue_script( 'revenue-legacy-v2-popup', $asset_url . 'js/frontend/popup.js', array( 'jquery' ), REVENUE_VER, true );
		wp_enqueue_script( 'revenue-legacy-v2-floating', $asset_url . 'js/frontend/floating.js', array( 'jquery' ), REVENUE_VER, true );
		wp_enqueue_script( 'revenue-legacy-v2-free-shipping', $asset_url . 'js/frontend/free-shipping-bar.js', array( 'jquery' ), REVENUE_VER, true );
		wp_enqueue_script( 'revenue-legacy-v2-countdown', $asset_url . 'js/frontend/countdown-timer.js', array( 'jquery' ), REVENUE_VER, true );
		wp_enqueue_script( 'revenue-legacy-v2-stock', $asset_url . 'js/frontend/stock-scarcity.js', array( 'jquery' ), REVENUE_VER, true );

		// Register Blocks integration JS. The legacy block renderer enqueues it
		// only when a Cart or Checkout block is actually rendered.
		if ( file_exists( REVENUE_PATH . 'assets/legacy-v2/js/frontend/block-integration.js' ) ) {
			wp_register_script( 'revenue-legacy-v2-block-integration', $asset_url . 'js/frontend/block-integration.js', array( 'jquery', 'revenue-legacy-v2-add-to-cart' ), REVENUE_VER, true );
		}
		if ( file_exists( REVENUE_PATH . 'assets/legacy-v2/js/frontend/checkout-block-integration.js' ) ) {
			wp_register_script( 'revenue-legacy-v2-checkout-block', $asset_url . 'js/frontend/checkout-block-integration.js', array( 'jquery', 'revenue-legacy-v2-add-to-cart' ), REVENUE_VER, true );
		}

		// Register legacy handles as aliases for backwards compatibility
		$legacy_style_aliases    = array(
			'revenue-campaign'                => $asset_url . 'css/frontend/campaign.css',
			'revx-campaign'                   => $asset_url . 'css/common/revenue-campaign.css',
			'revenue-responsive'              => $asset_url . 'css/frontend/responsive.css',
			'revenue-utility'                 => $asset_url . 'css/frontend/utility.css',
			'revenue-animation'               => $asset_url . 'css/common/revenue-animation.css',
			'revx-animation'                  => $asset_url . 'css/common/revenue-animation.css',
			'revenue-countdown-timer'         => $asset_url . 'css/frontend/countdown-timer.css',
			'revenue-countdown'               => $asset_url . 'css/frontend/countdown.css',
			'revenue-floating'                => $asset_url . 'css/frontend/floating.css',
			'revenue-popup'                   => $asset_url . 'css/frontend/popup.css',
			'revenue-stock-scarcity'          => $asset_url . 'css/frontend/stock-scarcity.css',
			'revenue-stock'                   => $asset_url . 'css/frontend/stock-scarcity.css',
			'revenue-campaign-stock-scarcity' => $asset_url . 'css/frontend/stock-scarcity.css',
			'revenue-animated-add-to-cart'    => $asset_url . 'css/frontend/utility.css',
			'revenue-campaign-buyx_gety'      => $asset_url . 'css/frontend/campaign/buyx_gety.css',
			'revenue-campaign-countdown'      => $asset_url . 'css/frontend/countdown-timer.css',
			'revenue-campaign-fsb'            => $asset_url . 'css/frontend/campaign/free_shipping_bar.css',
			'revenue-campaign-volume'         => $asset_url . 'css/frontend/campaign/volume.css',
		);
		$canonical_style_sources = array(
			$asset_url . 'css/frontend/campaign.css'       => 'revenue-legacy-v2-campaign',
			$asset_url . 'css/frontend/responsive.css'     => 'revenue-legacy-v2-responsive',
			$asset_url . 'css/frontend/utility.css'        => 'revenue-legacy-v2-utility',
			$asset_url . 'css/common/revenue-animation.css' => 'revx-animation',
			$asset_url . 'css/frontend/countdown-timer.css' => 'revenue-campaign-countdown',
			$asset_url . 'css/frontend/stock-scarcity.css' => 'revenue-campaign-stock-scarcity',
		);
		foreach ( $legacy_style_aliases as $alias => $src ) {
			if ( ! wp_style_is( $alias, 'registered' ) ) {
				$canonical = $canonical_style_sources[ $src ] ?? null;
				if ( $canonical === $alias ) {
					$canonical = null;
				}
				wp_register_style( $alias, $canonical ? false : $src, $canonical ? array( $canonical ) : array(), REVENUE_VER );
			}
		}

		// Campaign markup can render after wp_head. Load every legacy layout stylesheet
		// now so product, cart, banner, popup and Pro layouts keep their V2 rules.
		foreach ( array(
			'revx-campaign',
			'revx-animation',
			'revenue-popup',
			'revenue-campaign-buyx_gety',
			'revenue-campaign-volume',
			'revenue-campaign-fsb',
			'revenue-campaign-countdown',
			'revenue-countdown',
			'revenue-campaign-stock-scarcity',
		) as $handle ) {
			wp_enqueue_style( $handle );
		}

		$legacy_script_aliases    = array(
			'revenue-add-to-cart'                 => $asset_url . 'js/frontend/add-to-cart.js',
			'revenue-animated-atc'                => $asset_url . 'js/frontend/animated-atc.js',
			'revenue-animated-add-to-cart'        => $asset_url . 'js/frontend/animated-atc.js',
			'revenue-block-integration'           => $asset_url . 'js/frontend/block-integration.js',
			'revenue-campaign-total'              => $asset_url . 'js/frontend/campaign-total.js',
			'revenue-campaign'                    => $asset_url . 'js/frontend/campaign.js',
			'revenue-campaign-volume'             => $asset_url . 'js/frontend/campaign.js',
			'revenue-campaign-buyx_gety'          => $asset_url . 'js/frontend/campaign.js',
			'revenue-checkbox-handler'            => $asset_url . 'js/frontend/checkbox-handler.js',
			'revenue-checkout-block-integration'  => $asset_url . 'js/frontend/checkout-block-integration.js',
			'revenue-countdown-timer'             => $asset_url . 'js/frontend/countdown-timer.js',
			'revenue-campaign-countdown'          => $asset_url . 'js/frontend/countdown-timer.js',
			'revenue-countdown'                   => $asset_url . 'js/frontend/countdown.js',
			'revenue-floating'                    => $asset_url . 'js/frontend/floating.js',
			'revenue-free-shipping-bar'           => $asset_url . 'js/frontend/free-shipping-bar.js',
			'revenue-campaign-fsb'                => $asset_url . 'js/frontend/free-shipping-bar.js',
			'revenue-popup'                       => $asset_url . 'js/frontend/popup.js',
			'revenue-slider'                      => $asset_url . 'js/frontend/slider.js',
			'revenue-upsell-slider'               => $asset_url . 'js/frontend/upsell-slider.js',
			'revenue-stock-scarcity'              => $asset_url . 'js/frontend/stock-scarcity.js',
			'revenue-campaign-stock-scarcity'     => $asset_url . 'js/frontend/stock-scarcity.js',
			'revenue-stock'                      => $asset_url . 'js/frontend/stock-scarcity.js',
			'revenue-utils'                       => $asset_url . 'js/frontend/utils.js',
			'revenue-variation-product-selection' => $asset_url . 'js/frontend/variation-product-selection.js',
		);
		$canonical_script_sources = array(
			$asset_url . 'js/frontend/add-to-cart.js'      => 'revenue-legacy-v2-add-to-cart',
			$asset_url . 'js/frontend/campaign.js'         => 'revenue-legacy-v2-campaign',
			$asset_url . 'js/frontend/variation-product-selection.js' => 'revenue-legacy-v2-variation',
			$asset_url . 'js/frontend/checkbox-handler.js' => 'revenue-legacy-v2-checkbox',
			$asset_url . 'js/frontend/popup.js'            => 'revenue-legacy-v2-popup',
			$asset_url . 'js/frontend/floating.js'         => 'revenue-legacy-v2-floating',
			$asset_url . 'js/frontend/free-shipping-bar.js' => 'revenue-legacy-v2-free-shipping',
			$asset_url . 'js/frontend/countdown-timer.js'  => 'revenue-legacy-v2-countdown',
			$asset_url . 'js/frontend/stock-scarcity.js'   => 'revenue-legacy-v2-stock',
			$asset_url . 'js/frontend/block-integration.js' => 'revenue-legacy-v2-block-integration',
			$asset_url . 'js/frontend/checkout-block-integration.js' => 'revenue-legacy-v2-checkout-block',
		);
		foreach ( $legacy_script_aliases as $alias => $src ) {
			if ( ! wp_script_is( $alias, 'registered' ) ) {
				$canonical = $canonical_script_sources[ $src ] ?? null;
				wp_register_script( $alias, $canonical ? false : $src, $canonical ? array( $canonical ) : array( 'jquery' ), REVENUE_VER, true );
			}
		}

		// Localize isolated JS data object `revenue_legacy_v2`
		$js_data = array(
			'ajax'                         => admin_url( 'admin-ajax.php' ),
			'nonce'                        => wp_create_nonce( 'revenue-add-to-cart' ),
			'revenue_nonce'                => wp_create_nonce( 'revenue_nonce' ),
			'user'                         => get_current_user_id(),
			'currency_format_num_decimals' => function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2,
			'currency_format_symbol'       => function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '$',
			'currency_format_decimal_sep'  => function_exists( 'wc_get_price_decimal_separator' ) ? wc_get_price_decimal_separator() : '.',
			'currency_format_thousand_sep' => function_exists( 'wc_get_price_thousand_separator' ) ? wc_get_price_thousand_separator() : ',',
			'currency_format'              => function_exists( 'get_woocommerce_price_format' ) ? get_woocommerce_price_format() : '%1$s%2$s',
			'checkout_page_url'            => function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : '',
			'added_to_cart'                => __( 'Added to Cart', 'revenue' ),
			'adding'                       => __( 'Adding...', 'revenue' ),
			'free_gift_added_to_cart'      => __( 'Free gift added to cart', 'revenue' ),
			'free_gifts_added_to_cart'     => __( 'Free gifts added to cart', 'revenue' ),
			'select_all_attributes'        => __( 'Please select all required attributes', 'revenue' ),
			'free_gift_removed'            => __( 'Free gift removed', 'revenue' ),
			'required_product_missing'     => __( 'Error adding to cart, A required product is missing!', 'revenue' ),
			'required_products_missing'    => __( 'Error adding to cart, Some required products are missing!', 'revenue' ),
			'select_items_first'           => __( 'Please select the item(s) first', 'revenue' ),
			'error_adding_to_cart'         => __( 'Error adding to cart', 'revenue' ),
			'select_at_least_one_product'  => __( 'Please select at least one product to add', 'revenue' ),
		);

		$js_data = apply_filters( 'revenue_campaign_localize_data', $js_data );
		$js_data = apply_filters( 'revenue_legacy_v2_js_data', $js_data );

		wp_localize_script( 'revenue-legacy-v2-add-to-cart', 'revenue_legacy_v2', $js_data );
		wp_localize_script( 'revenue-legacy-v2-campaign', 'revenue_legacy_v2', $js_data );
		// Do NOT localize the block-integration handle here: it prints after the campaign handle and would overwrite
		// revenue_legacy_v2 with a copy that lacks the per-campaign `data` map (slider/countdown settings) that
		// Legacy_V2 Revenue_Campaign::localize_script() adds at print time. V2 localized this object only once.
	}

	/**
	 * Register legacy AJAX dispatcher.
	 */
	public function register_ajax() {
		// Legacy AJAX handlers will be routed via dispatcher
	}
}

namespace Revenue;

if ( ! function_exists( 'Revenue\\revenue' ) ) {
	/**
	 * Helper function inside namespace Revenue to redirect relative calls to legacy functions.
	 *
	 * @return \Revenue\Revenue_Functions
	 */
	function revenue() {
		return \Revenue\Includes\Legacy_V2\Campaign_Runtime_Bootstrap::get_legacy_functions();
	}
}
