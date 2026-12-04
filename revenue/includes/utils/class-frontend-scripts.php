<?php
/**
 * Handle frontend scripts
 *
 * @package Revenue
 * @version 1.0.0
 */

namespace Revenue\Includes\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Frontend scripts class.
 */
class Frontend_Scripts {

	/**
	 * Contains an array of script handles registered by Revenue
	 *
	 * @var array
	 */
	private static $scripts = array();

	/**
	 * Contains an array of script handles registered by Revenue
	 *
	 * @var array
	 */
	private static $styles = array();

	/**
	 * Return asset URL.
	 *
	 * @param string $path Assets path.
	 * @return string
	 */
	private static function get_asset_url( $path ) {
		return apply_filters( 'revenue_get_asset_url', plugins_url( $path, REVENUE_FILE ), $path );
	}

	/**
	 * Resolve first existing frontend css asset path.
	 *
	 * @return string
	 */
	private static function resolve_frontend_css_asset_path() {
		$candidates = array(
			'assets/css/frontend/revenue-frontend.css',
			'assets/css/frontend/style-revenue-frontend.css',
		);

		foreach ( $candidates as $path ) {
			$absolute = REVENUE_PATH . $path;
			if ( file_exists( $absolute ) ) {
				return $path;
			}
		}

		return 'assets/css/frontend/revenue-frontend.css';
	}

	/**
	 * Register a script for use.
	 *
	 * @uses   wp_register_script()
	 * @param  string   $handle    Name of the script. Should be unique.
	 * @param  string   $path      Full URL of the script, or path of the script relative to the WordPress root directory.
	 * @param  string[] $deps      An array of registered script handles this script depends on.
	 * @param  string   $version   String specifying script version number, if it has one, which is added to the URL as a query string for cache busting purposes. If version is set to false, a version number is automatically added equal to current installed WordPress version. If set to null, no version is added.
	 * @param  boolean  $in_footer Whether to enqueue the script before </body> instead of in the <head>. Default 'false'.
	 */
	private static function register_script( $handle, $path, $deps = array( 'jquery' ), $version = REVENUE_VER, $in_footer = array( 'strategy' => 'defer' ) ) {
		self::$scripts[] = $handle;
		wp_register_script( $handle, $path, $deps, $version, $in_footer );
	}

	/**
	 * Register and enqueue a script for use.
	 *
	 * @uses   wp_enqueue_script()
	 * @param  string   $handle    Name of the script. Should be unique.
	 * @param  string   $path      Full URL of the script, or path of the script relative to the WordPress root directory.
	 * @param  string[] $deps      An array of registered script handles this script depends on.
	 * @param  string   $version   String specifying script version number, if it has one, which is added to the URL as a query string for cache busting purposes. If version is set to false, a version number is automatically added equal to current installed WordPress version. If set to null, no version is added.
	 * @param  boolean  $in_footer Whether to enqueue the script before </body> instead of in the <head>. Default 'false'.
	 */
	private static function enqueue_script( $handle, $path = '', $deps = array( 'jquery' ), $version = REVENUE_VER, $in_footer = array( 'strategy' => 'defer' ) ) {
		if ( ! in_array( $handle, self::$scripts, true ) && $path ) {
			self::register_script( $handle, $path, $deps, $version, $in_footer );
		}
		wp_enqueue_script( $handle );
	}

	/**
	 * Register a style for use.
	 *
	 * @uses   wp_register_style()
	 * @param  string   $handle  Name of the stylesheet. Should be unique.
	 * @param  string   $path    Full URL of the stylesheet, or path of the stylesheet relative to the WordPress root directory.
	 * @param  string[] $deps    An array of registered stylesheet handles this stylesheet depends on.
	 * @param  string   $version String specifying stylesheet version number, if it has one, which is added to the URL as a query string for cache busting purposes. If version is set to false, a version number is automatically added equal to current installed WordPress version. If set to null, no version is added.
	 * @param  string   $media   The media for which this stylesheet has been defined. Accepts media types like 'all', 'print' and 'screen', or media queries like '(orientation: portrait)' and '(max-width: 640px)'.
	 * @param  boolean  $has_rtl If has RTL version to load too.
	 */
	private static function register_style( $handle, $path, $deps = array(), $version = REVENUE_VER, $media = 'all', $has_rtl = false ) {
		self::$styles[] = $handle;
		wp_register_style( $handle, $path, $deps, $version, $media );

		if ( $has_rtl ) {
			wp_style_add_data( $handle, 'rtl', 'replace' );
		}
	}

	/**
	 * Register and enqueue a styles for use.
	 *
	 * @uses   wp_enqueue_style()
	 * @param  string   $handle  Name of the stylesheet. Should be unique.
	 * @param  string   $path    Full URL of the stylesheet, or path of the stylesheet relative to the WordPress root directory.
	 * @param  string[] $deps    An array of registered stylesheet handles this stylesheet depends on.
	 * @param  string   $version String specifying stylesheet version number, if it has one, which is added to the URL as a query string for cache busting purposes. If version is set to false, a version number is automatically added equal to current installed WordPress version. If set to null, no version is added.
	 * @param  string   $media   The media for which this stylesheet has been defined. Accepts media types like 'all', 'print' and 'screen', or media queries like '(orientation: portrait)' and '(max-width: 640px)'.
	 * @param  boolean  $has_rtl If has RTL version to load too.
	 */
	private static function enqueue_style( $handle, $path = '', $deps = array(), $version = REVENUE_VER, $media = 'all', $has_rtl = false ) {
		if ( ! in_array( $handle, self::$styles, true ) && $path ) {
			self::register_style( $handle, $path, $deps, $version, $media, $has_rtl );
		}
		wp_enqueue_style( $handle );
	}

	/**
	 * Register/queue frontend scripts.
	 */
	public static function load_scripts() {
		if ( ! did_action( 'revenue_before_init' ) ) {
			return;
		}

		$version  = REVENUE_VER;
		$css_path = self::resolve_frontend_css_asset_path();
		$css_abs  = REVENUE_PATH . $css_path;
		$css_ver  = file_exists( $css_abs ) ? (string) filemtime( $css_abs ) : $version;
		$js_path  = 'assets/js/frontend/revenue-frontend.js';
		$js_abs   = REVENUE_PATH . $js_path;
		$js_ver   = file_exists( $js_abs ) ? (string) filemtime( $js_abs ) : $version;

		/*
		 * Use the dependency manifest generated for the frontend entry. Besides
		 * keeping WordPress package imports in sync, this is required by
		 * `npm run dev`, where the entry imports wp-react-refresh-runtime.
		 * Omitting that generated dependency aborts the whole storefront bundle
		 * before campaign controllers (including Mix & Match) can initialize.
		 */
		$frontend_deps       = array( 'jquery', 'wp-i18n' );
		$frontend_asset_path = REVENUE_PATH . 'assets/js/frontend/revenue-frontend.asset.php';
		if ( file_exists( $frontend_asset_path ) ) {
			$frontend_asset = include $frontend_asset_path;
			if ( is_array( $frontend_asset ) && ! empty( $frontend_asset['dependencies'] ) ) {
				$frontend_deps = array_values(
					array_unique(
						array_merge( $frontend_deps, (array) $frontend_asset['dependencies'] )
					)
				);
			}
			if ( is_array( $frontend_asset ) && ! empty( $frontend_asset['version'] ) ) {
				$js_ver = (string) $frontend_asset['version'];
			}
		}

		// Dev only: the shared webpack runtime chunk emitted by
		// `npm run dev` (runtimeChunk: 'single') must load before the
		// entry or it is inert. The file does not exist in production builds.
		$runtime_abs = REVENUE_PATH . 'assets/js/backend/runtime.js';
		if ( file_exists( $runtime_abs ) ) {
			wp_register_script(
				'revenue-runtime',
				self::get_asset_url( 'assets/js/backend/runtime.js' ),
				array(),
				(string) filemtime( $runtime_abs ),
				array( 'strategy' => 'defer' )
			);
			$frontend_deps[] = 'revenue-runtime';
		}
		if ( class_exists( Dev_Server::class ) ) {
			Dev_Server::register_react_refresh( $frontend_deps );
		}

		if ( wp_script_is( 'wc-blocks-checkout', 'registered' ) ) {
			$frontend_deps[] = 'wc-blocks-checkout';
		}

		wp_register_script(
			'revenue-frontend',
			self::get_asset_url( $js_path ),
			array_values( array_unique( $frontend_deps ) ),
			$js_ver,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_register_style(
			'revenue-frontend',
			self::get_asset_url( $css_path ),
			array(),
			$css_ver
		);
		// Same as WooCommerce: swap in the -rtl twin for RTL locales. Plain dev builds skip the twin.
		if ( file_exists( REVENUE_PATH . str_replace( '.css', '-rtl.css', $css_path ) ) ) {
			wp_style_add_data( 'revenue-frontend', 'rtl', 'replace' );
		}

		// Set up translations for frontend scripts
		wp_set_script_translations( 'revenue-frontend', 'revenue', REVENUE_PATH . '/languages' );

		self::localize_script();

		if ( self::page_needs_assets() ) {
			self::enqueue_assets();
		} else {
			// Campaigns found after the head (widgets, builders) still get the files, printed in the footer.
			add_action( 'revenue_campaign_type_rendered', array( __CLASS__, 'enqueue_assets' ) );
		}
	}

	/**
	 * Queue the registered storefront bundle.
	 *
	 * @return void
	 */
	public static function enqueue_assets() {
		wp_enqueue_script( 'revenue-frontend' );
		wp_enqueue_style( 'revenue-frontend' );
	}

	/**
	 * Whether this page can show a campaign or campaign cart items.
	 *
	 * @return bool
	 */
	private static function page_needs_assets() {
		$needs = self::cart_has_revenue_items()
			|| self::is_revenue_product_page()
			|| self::has_campaign_shortcode()
			|| self::has_renderable_campaign();

		return (bool) apply_filters( 'revenue_load_frontend_assets', $needs );
	}

	/**
	 * Campaign and bundle cart items carry revx_ / rev_ keys, and mini-carts show them on any page.
	 *
	 * @return bool
	 */
	private static function cart_has_revenue_items() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}

		foreach ( WC()->cart->get_cart() as $item ) {
			foreach ( array_keys( (array) $item ) as $key ) {
				if ( 0 === strpos( (string) $key, 'revx_' ) || 0 === strpos( (string) $key, 'rev_' ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Bundle and mix-match product pages.
	 *
	 * @return bool
	 */
	private static function is_revenue_product_page() {
		if ( ! is_product() ) {
			return false;
		}

		$product = wc_get_product( get_queried_object_id() );

		return $product && $product->is_type(
			array(
				\Revenue\Includes\Products\Product_Type_Registrar::PRODUCT_TYPE,
				\Revenue\Includes\Products\Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE,
			)
		);
	}

	/**
	 * Campaign shortcode in the queried post.
	 *
	 * @return bool
	 */
	private static function has_campaign_shortcode() {
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		return has_shortcode( $post->post_content, \Revenue\Includes\Campaigns\Campaign_Handler_Manager::get_campaign_shortcode_tag() )
			|| has_shortcode( $post->post_content, 'revenue_offer' );
	}

	/**
	 * Same contexts pro's asset loader checks, so its lookups hit the resolver cache.
	 *
	 * @return bool
	 */
	private static function has_renderable_campaign() {
		$runtime = \Revenue\Includes\Runtime\Frontend_Runtime::instance();
		if ( ! $runtime->is_enabled() ) {
			return true;
		}

		$surface    = $runtime->get_current_surface();
		$surfaces   = array_filter( array_unique( array( 'all_page', $surface ) ) );
		$product_id = is_product() ? (int) get_queried_object_id() : 0;

		foreach ( $surfaces as $candidate_surface ) {
			foreach ( array( 'inpage', 'popup', 'drawer' ) as $mode ) {
				if ( $runtime->get_renderable_campaigns( $runtime->make_context( $candidate_surface, '', $product_id, $mode ) ) ) {
					return true;
				}
			}
		}

		// Shop loop hooks render with each product as their context.
		if ( 'shop_page' === $surface ) {
			global $wp_query;
			foreach ( (array) ( $wp_query->posts ?? array() ) as $post ) {
				if ( ! $post instanceof \WP_Post || 'product' !== $post->post_type ) {
					continue;
				}
				foreach ( $surfaces as $candidate_surface ) {
					if ( $runtime->get_renderable_campaigns( $runtime->make_context( $candidate_surface, '', (int) $post->ID ) ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Localize the frontend script with runtime config.
	 *
	 * @return void
	 */
	public static function localize_script() {
		if ( ! wp_script_is( 'revenue-frontend', 'registered' ) ) {
			return;
		}

		$campaign_localize_data = array(
			'ajax'                         => admin_url( 'admin-ajax.php' ),
			'nonce'                        => wp_create_nonce( 'revenue-add-to-cart' ),
			'user'                         => get_current_user_id(),
			'currency_format_num_decimals' => wc_get_price_decimals(),
			'currency_format_symbol'       => get_woocommerce_currency_symbol(),
			'currency_format_decimal_sep'  => wc_get_price_decimal_separator(),
			'currency_format_thousand_sep' => wc_get_price_thousand_separator(),
			'currency_format'              => get_woocommerce_price_format(),
			'checkout_page_url'            => wc_get_checkout_url(),
			'added_to_cart'                => __( 'Added to Cart', 'revenue' ),
			'add_to_cart_failed'           => __( 'Could not add to cart', 'revenue' ),
			'add_to_cart_error'            => __( 'Something went wrong. Please try again.', 'revenue' ),
			'nothing_added_to_cart'        => __( 'Nothing was added to the cart', 'revenue' ),
			'gift_added_to_cart'           => __( 'Free gift added to cart', 'revenue' ),
			'gift_removed_from_cart'       => __( 'Free gift removed from cart', 'revenue' ),
			'free_text'                    => __( 'Free', 'revenue' ),
			'save_badge_text'              => __( 'Save {discount_value}', 'revenue' ),
			'discount_off_text'            => __( '{discount_value} OFF', 'revenue' ),
			'choose_option_text'           => __( '— Select —', 'revenue' ),
			'free_gift_text'               => __( 'Free Gift', 'revenue' ),
			'gift_unlocked'                => __( 'Free gift unlocked', 'revenue' ),
		);

		$campaign_localize_data = apply_filters( 'revenue_campaign_localize_data', $campaign_localize_data );

		wp_localize_script( 'revenue-frontend', 'revenue_campaign', $campaign_localize_data );
	}
}
