<?php
/**
 * Revenue Menu Admin Class
 *
 * @package    Revenue
 * @since      1.0.0
 * @version    1.0.0
 */

namespace Revenue\Includes\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Revenue\Includes\Xpo;
use Revenue\Includes\Traits\SingletonTrait;
use Revenue\Includes\Extensions\Extensions;
use Revenue\Includes\Rest\Registry_Validator;
use Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry;
use Revenue\Includes\Extensions\Pricing\Fbt_Main_Products;
use Revenue\Includes\Extensions\Pricing\Per_Product_Discount;

/**
 * Revenue Options: admin menu items and admin app script/style setup.
 *
 * @package    Revenue
 * @subpackage Admin
 * @since      1.0.0
 */
class Revenue_Options {

	use SingletonTrait;

	/**
	 * Constructor.
	 */
	public function __construct() {

		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'woocommerce_json_search_found_products', array( $this, 'modify_woocommerce_product_search_response' ) );
		add_filter( 'woocommerce_json_search_found_categories', array( $this, 'modify_woocommerce_category_search_response' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
		// Runs just before admin_notices, so every notice callback is already registered.
		add_action( 'in_admin_header', array( $this, 'clear_interface' ) );
	}



	/**
	 * Enqueue scripts
	 *
	 * @param string $page Page.
	 * @return void
	 */
	public function enqueue_admin_scripts( $page ) {
		$hash = REVENUE_VER;

		/* This is for the admin menu. If the plugin is not it's own admin screen it, it will work */
		$admin_menu_css = '
			#adminmenu .revenue-admin-menu .wp-menu-image img {
				max-width: 24px;
				padding-block-start: 6px;
			}
		';
		wp_add_inline_style( 'wp-admin', $admin_menu_css );

		if ( 'toplevel_page_revenue' === $page ) {
			// Needed by @wordpress/components; named here so our overrides load after it.
			wp_enqueue_style( 'wp-components' );

			// Webpack entry CSS. In dev it may not exist: dev startup deletes stale production copies.
			if ( file_exists( REVENUE_PATH . 'assets/css/backend/revenue-admin.css' ) ) {
				wp_enqueue_style( 'revenue-backend', REVENUE_URL . 'assets/css/backend/revenue-admin.css', array( 'wp-components' ), $hash );
				// Plain dev builds skip the -rtl twin, and a missing one would 404 the whole sheet.
				if ( file_exists( REVENUE_PATH . 'assets/css/backend/revenue-admin-rtl.css' ) ) {
					wp_style_add_data( 'revenue-backend', 'rtl', 'replace' );
				}
			}
			remove_action( 'admin_print_styles', 'print_emoji_styles' );
			remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
			remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
			remove_action( 'wp_print_styles', 'print_emoji_styles' );

			// Dev only (see Dev_Server): gulp builds its own stylesheet so BrowserSync can inject edits live.
			if ( class_exists( Dev_Server::class ) && Dev_Server::has_tailwind_sheet() ) {
				wp_enqueue_style( 'revenue-backend-tailwind', REVENUE_URL . Dev_Server::TAILWIND_SHEET, array( 'wp-components' ), $hash );
				global $wp_styles;
				if ( isset( $wp_styles->registered['revenue-backend'] ) ) {
					$wp_styles->registered['revenue-backend']->deps[] = 'revenue-backend-tailwind';
				}
			}

			// Live reload while you browse the normal site URL.
			$bs_url = class_exists( Dev_Server::class ) ? Dev_Server::browsersync_url() : '';
			if ( $bs_url ) {
				wp_enqueue_script( 'revenue-browser-sync', trailingslashit( $bs_url ) . 'browser-sync/browser-sync-client.js', array(), REVENUE_VER, true );
			}
		}
	}

	/**
	 * Remove admin notices from the full-screen Revenue dashboard. Other admin screens keep them.
	 *
	 * Revenue's own notices print on `revenue_before_dashboard` instead.
	 *
	 * @return void
	 */
	public function clear_interface() {
		$screen = get_current_screen();
		if ( ! $screen || 'toplevel_page_revenue' !== $screen->id ) {
			return;
		}

		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );
		remove_all_actions( 'in_admin_header' );
	}

	/**
	 * Add revenue admin menu
	 *
	 * @since  1.0.0
	 * @return void
	 */
	public function add_admin_menu() {
		global $menu, $submenu;

		$menu_position = revenue()->get_admin_menu_position();
		$menu_title    = revenue()->get_admin_menu_title();

		$slug = revenue()->get_admin_menu_slug();
		// 'import' is held by admins and shop managers; the output callback narrows it to manage_options or manage_woocommerce.
		$capability = 'import';

		$menu_icon = REVENUE_URL . 'assets/img/icons/wowrevenue_logo_sm.svg'; // Use the plugin logo for the admin menu.

		$dashboard_hook = add_menu_page( $menu_title, $menu_title, $capability, $slug, array( $this, 'dashboard' ), $menu_icon, $menu_position );
		foreach ( $menu as $menu_key => $menu_item ) {
			if ( $slug === $menu_item[2] ) {
				$menu[ $menu_key ][4] .= ' revenue-admin-menu'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- add our menu CSS class; WordPress has no menu-class API.
				break;
			}
		}

		if ( revenue()->is_user_allowed_to_revenue_dashboard() ) {
			$submenu[ $slug ][] = array( __( 'Overview', 'revenue' ), $capability, 'admin.php?page=' . $slug . '#/' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- order only our plugin submenu entries; no core ordering API exists.
			$submenu[ $slug ][] = array( __( 'Bundles', 'revenue' ), $capability, 'admin.php?page=' . $slug . '#/bundles' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- order only our plugin submenu entries; no core ordering API exists.
			if ( revenue()->is_user_allowed_to_revenue_analytics() ) {
				$report_capability  = current_user_can( 'manage_options' ) ? 'manage_options' : 'view_woocommerce_reports';
				$submenu[ $slug ][] = array( __( 'Analytics', 'revenue' ), $report_capability, 'admin.php?page=' . $slug . '#/analytics' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- order only our plugin submenu entries; no core ordering API exists.
			}
			$submenu[ $slug ][] = array( __( 'Legacy Campaigns', 'revenue' ), $capability, 'admin.php?page=' . $slug . '#/legacy_campaigns' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- order only our plugin submenu entries; no core ordering API exists.

			if ( current_user_can( \Revenue\Includes\MCP\Access::CAPABILITY ) ) {
				$submenu[ $slug ][] = array( __( 'Mcp Tools', 'revenue' ), \Revenue\Includes\MCP\Access::CAPABILITY, 'admin.php?page=' . $slug . '#/mcp' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- add our own hash-route submenu entry; WordPress has no hash-route registration API.
			}

			$submenu[ $slug ][] = array( __( 'Support', 'revenue' ), $capability, 'admin.php?page=' . $slug . '#/support' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- add our own hash-route submenu entry; WordPress has no hash-route registration API.

			$submenu[ $slug ] = apply_filters( 'revenue_submenu_slugs', $submenu[ $slug ], $slug ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- order only our plugin submenu entries; no core ordering API exists.

			add_action( $dashboard_hook, array( $this, 'dashboard_scripts' ) );
		}
	}

	/**
	 * Registered ids per extension registry, plus discount types. Call after `revenue_register_extensions`.
	 *
	 * @return array<string, array>
	 */
	public static function extensions_for_localize(): array {
		$out = array();
		foreach ( array( 'campaign_types', 'extra_product_types', 'fbt_sources', 'volume_offer_types', 'mix_match_rules', 'mix_match_pool_displays', 'trigger_types', 'template_presets', 'display_styles', 'cart_effects', 'cosmetic_controls' ) as $name ) {
			$out[ $name ] = array_map( 'strval', Extensions::registry( $name )->ids() );
		}
		$out['discount_types']           = array_map( 'strval', array_keys( Campaign_Pricing_Entry::get_discount_types() ) );
		$out['fbt_main_product_options'] = Fbt_Main_Products::available();
		$out['per_product_discount']     = Per_Product_Discount::available();

		$out['passthrough']    = Registry_Validator::passthrough_for_localize();
		$out['template_locks'] = \Revenue\Includes\Extensions\Template_Presets\Presets::PRO_TEMPLATE_LOCKS;

		return $out;
	}

	/**
	 * Dashboard scripts and styles
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function dashboard_scripts() {
		$current_user = wp_get_current_user();
		wp_enqueue_media();

		$admin_js_path = REVENUE_PATH . 'assets/js/backend/revenue-admin.js';
		$admin_js_ver  = REVENUE_VER;
		if ( file_exists( $admin_js_path ) ) {
			$admin_js_ver = filemtime( $admin_js_path );
		}

		// Deps come from the webpack asset file so they match the @wordpress/* imports.
		$admin_deps       = array( 'react', 'react-dom', 'wp-api-fetch', 'wp-url', 'wp-i18n', 'lodash' );
		$admin_asset_path = REVENUE_PATH . 'assets/js/backend/revenue-admin.asset.php';
		if ( file_exists( $admin_asset_path ) ) {
			$admin_asset = include $admin_asset_path;
			if ( ! empty( $admin_asset['dependencies'] ) ) {
				// Keep 'lodash' explicitly: it is used as a global, not imported.
				$admin_deps = array_values( array_unique( array_merge( $admin_asset['dependencies'], array( 'lodash' ) ) ) );
			}
			if ( ! empty( $admin_asset['version'] ) ) {
				$admin_js_ver = $admin_asset['version'];
			}
		}

		// Dev only: the shared runtime chunk (React Fast Refresh); without it the entry is inert.
		$runtime_path = REVENUE_PATH . 'assets/js/backend/runtime.js';
		if ( file_exists( $runtime_path ) ) {
			wp_enqueue_script( 'revenue-runtime', REVENUE_URL . 'assets/js/backend/runtime.js', array(), (string) filemtime( $runtime_path ), true );
			$admin_deps[] = 'revenue-runtime';
		}

		$admin_deps = apply_filters( 'revenue_admin_script_dependencies', $admin_deps );
		if ( class_exists( Dev_Server::class ) ) {
			Dev_Server::register_react_refresh( $admin_deps );
		}

		wp_enqueue_script( 'revenue-admin', REVENUE_URL . 'assets/js/backend/revenue-admin.js', $admin_deps, $admin_js_ver, true );
		wp_set_script_translations( 'revenue-admin', 'revenue', REVENUE_PATH . 'languages' );

		$user_info = get_userdata( get_current_user_id() );

		$localize_data = array(
			'reviewPopup'                      => ! revenue()->is_whitelabel_enabled(),
			'onboarding'                       => \Revenue\Includes\Onboarding::settings(),
			'mcp'                              => array(
				'canManage' => current_user_can( \Revenue\Includes\MCP\Access::CAPABILITY ),
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => current_user_can( \Revenue\Includes\MCP\Access::CAPABILITY ) ? wp_create_nonce( 'revenue_mcp_screen' ) : '',
				'feedback'  => \Revenue\Includes\MCP\Admin_Page::feedback(),
			),
			'url'                              => REVENUE_URL,
			'version'                          => REVENUE_VER,
			// Used by useAdminMenuSync to find our own sidebar node (`toplevel_page_{slug}`).
			'admin_menu_slug'                  => revenue()->get_admin_menu_slug(),
			'permissions'                      => array(
				'view_analytics' => revenue()->is_user_allowed_to_revenue_analytics(),
			),
			'ajax'                             => admin_url( 'admin-ajax.php' ),
			'plugins_url'                      => admin_url( 'plugins.php' ),
			'store_urls'                       => array(
				'shop'     => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : '',
				'cart'     => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '',
				'checkout' => function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : '',
			),
			'product_search_nonce'             => wp_create_nonce( 'search-products' ),
			'category_search_nonce'            => wp_create_nonce( 'search-categories' ),
			'taxonomy_search_nonce'            => wp_create_nonce( 'search-taxonomy-terms' ),
			'campaign_position_default_values' => revenue()->get_campaign_position_default_values(),
			'placeholder_image_url'            => function_exists( 'wc_placeholder_img_src' ) ? wc_placeholder_img_src() : '',
			'display_name'                     => $current_user->display_name,
			'nonce'                            => wp_create_nonce( 'revenue-dashboard' ),
			'currency_format_num_decimals'     => function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : '2',
			'currency_format_symbol'           => function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '$',
			'currency_format_decimal_sep'      => function_exists( 'wc_get_price_decimal_separator' ) ? wc_get_price_decimal_separator() : '.',
			'currency_format_thousand_sep'     => function_exists( 'wc_get_price_thousand_separator' ) ? wc_get_price_thousand_separator() : ',',
			'currency_format'                  => function_exists( 'get_woocommerce_price_format' ) ? get_woocommerce_price_format() : '%1$s%2$s',
			'tax_display_shop'                 => get_option( 'woocommerce_tax_display_shop', 'excl' ),
			'tax_display_cart'                 => get_option( 'woocommerce_tax_display_cart', 'incl' ),
			'prices_include_tax'               => function_exists( 'wc_prices_include_tax' ) ? wc_prices_include_tax() : false,
			'tax_rate'                         => ( function () {
				$base_tax_rates = class_exists( '\WC_Tax' )
					? \WC_Tax::get_base_tax_rates()
					: array();

				$base_tax_amounts = ! empty( $base_tax_rates )
					? \WC_Tax::calc_tax( 100, $base_tax_rates, false )
					: array();

				$base_tax_rate = array_sum(
					array_map( 'floatval', $base_tax_amounts )
				);

				if ( $base_tax_rate > 0 ) {
					return $base_tax_rate;
				}

				global $wpdb;
				$rate = $wpdb->get_var( "SELECT tax_rate FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate IS NOT NULL AND tax_rate > 0 ORDER BY tax_rate_id ASC LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- static query on prefixed WC table, no user input
				return $rate ? (float) $rate : 0;
			} )(),
			// Prefills the ticket form on the Support page. Nothing is sent until the form is submitted.
			'support'                          => array(
				'canSubmit' => current_user_can( 'manage_options' ),
				'name'      => $current_user->display_name,
				'email'     => $current_user->user_email,
			),
			'pro'                              => array(
				'upgradeUrl' => External_Urls::pricing(),
			),
			'extensions'                       => self::extensions_for_localize(),
			'is_woo_ready'                     => class_exists( 'WooCommerce' ) ? true : false,
			'is_woo_installed'                 => file_exists( WP_PLUGIN_DIR . '/woocommerce/woocommerce.php' ) ? true : false,
			'woo_logo'                         => esc_url( REVENUE_URL . 'assets/img/woocommerce_logo.png' ),
			// Preloaded so the campaign list's first request uses the saved sort/per-page.
			'view_preferences'                 => View_Preferences::get_all(),
			// Informational count; creation is always available.
			'legacy_campaigns_count'           => \Revenue\Includes\Legacy_V2\Legacy_V2_Router::count_legacy_campaigns(),
			// Off-site URLs from External_Urls, so the React app (src/utils/urls.js) never hardcodes a host.
			'urls'                             => External_Urls::for_localize(),
			// Live sale hello bar and Overview sidebar artwork, or nulls (see Promo_Campaigns).
			'promo'                            => Promo_Campaigns::for_localize(),
			'current_locale'                   => get_locale(),
			'userInfo'                         => array(
				'name'  => $user_info->first_name ? $user_info->first_name . ( $user_info->last_name ? ' ' . $user_info->last_name : '' ) : $user_info->user_login,
				'email' => $user_info->user_email,
			),

		);

		$localize_data = apply_filters( 'revenue_admin_localize_data', $localize_data );
		wp_localize_script(
			apply_filters(
				'revenue_admin_localization_handle',
				'revenue-admin'
			),
			'revenue',
			array_merge(
				$localize_data,
				Xpo::get_wow_products_details()
			)
		);

		// The submenu highlight is synced by the admin app (src/hooks/use-admin-menu-sync.js).
		$legacy      = \Revenue\Includes\Legacy_V2\Campaign_Runtime_Bootstrap::get_legacy_functions();
		$legacy_data = array(
			'apiVersion'                                   => 1,
			'url'                                          => REVENUE_URL,
			'nonce'                                        => wp_create_nonce( 'wp_rest' ),
			'placeholder_image_url'                        => wc_placeholder_img_src(),
			'currency_format'                              => get_woocommerce_price_format(),
			'currency_format_symbol'                       => get_woocommerce_currency_symbol(),
			'currency_format_decimal_sep'                  => wc_get_price_decimal_separator(),
			'currency_format_thousand_sep'                 => wc_get_price_thousand_separator(),
			'currency_format_num_decimals'                 => wc_get_price_decimals(),
			'inpage_positions'                             => $legacy->get_campaign_inpage_positions(),
			'popup_animations'                             => $legacy->get_campaign_popup_animation_types(),
			'atc_animations'                               => $legacy->get_campaign_animated_add_to_cart_animation_types(),
			'display_types'                                => $legacy->get_campaign_display_types(),
			'campaign_placements'                          => $legacy->get_campaign_placements(),
			'floating_positions'                           => $legacy->get_campaign_floating_positions(),
			'campaign_trigger_types'                       => $legacy->get_campaign_trigger_types(),
			'campaign_default_placement'                   => $legacy->get_campaign_default_placement(),
			'campaign_enabled_quantity_selector'           => $legacy->show_quantity_selector_on_campaigns(),
			'trigger_placeholder_messages'                 => $legacy->get_trigger_placeholder_message(),
			'offered_item_types'                           => $legacy->get_offered_items_type(),
			'selected_trigger_item_suffix'                 => $legacy->get_selected_trigger_item_suffix(),
			'selected_offer_item_suffix'                   => $legacy->get_selected_offer_item_suffix(),
			'item_not_found_messages'                      => $legacy->get_item_not_found_messages(),
			'is_show_bundle_with_trigger_product'          => $legacy->is_show_bundle_with_trigger_product(),
			'bxgy_required_qty_get_allowed_trigger_types'  => $legacy->get_buyx_gety_individual_product_quantity_trigger_types(),
			'mix_match_required_product_get_trigger_types' => $legacy->get_mix_match_required_product_trigger_types(),
		);
		wp_localize_script( 'revenue-admin', 'revenueLegacyEditor', $legacy_data );

		do_action( 'revenue_enqueue_admin_dashboard_scripts' );
	}

	/**
	 * Load Dashboard
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function dashboard() {

		if ( ! revenue()->is_user_allowed_to_revenue_dashboard() ) {
			die( 'Sorry, you are not allowed to access WowRevenue.' );
		}

		// The app moves these notices below its header, outside the WordPress notice stack.
		do_action( 'revenue_before_dashboard' );
		?>


<div id="revenue-root"> </div>
		<?php
	}


	/**
	 * Modify the WooCommerce product search response for internal requests.
	 *
	 * Adds thumbnail, regular price and child products for the 'revenue_internal' source only.
	 *
	 * @param array $products Original products from the search response, product ID => name.
	 *
	 * @return array Modified products, or the original array when not from 'revenue_internal'.
	 */
	public function modify_woocommerce_product_search_response( $products ) {
		if ( isset( $_GET['request_from'] ) && 'revenue_internal' === sanitize_text_field( wp_unslash( $_GET['request_from'] ) ) ) {
			check_ajax_referer( 'search-products', 'security' );

			$source = isset( $_GET['source'] ) ? sanitize_text_field( wp_unslash( $_GET['source'] ) ) : '';

			$campaign_type = isset( $_GET['campaign_type'] ) ? sanitize_text_field( wp_unslash( $_GET['campaign_type'] ) ) : '';
			$data          = array();

			foreach ( $products as $product_id => $name ) {
				$product = wc_get_product( $product_id );
				if ( $product ) {

					$chilren      = $product->get_children();
					$child_data   = array();
					$product_link = get_permalink( $product_id );
					if ( is_array( $chilren ) ) {
						foreach ( $chilren as $child_id ) {
							$child = wc_get_product( $child_id );
							if ( ! $child ) {
								continue;
							}

							$child_data[] = array(
								'item_id'        => $child_id,
								'item_name'      => rawurldecode( wp_strip_all_tags( $child->get_name() ) ),
								'thumbnail'      => wp_get_attachment_url( $child->get_image_id() ),
								'regular_price'  => $child->get_regular_price(),
								'sale_price'     => $child->get_sale_price(),
								'parent_id'      => $product_id,
								'url'            => $product_link,
								'show_attribute' => 'variable' === $product->get_type(),
							);
						}
					}

					if ( 'trigger' === $source ) {

						$product_data = array(
							'item_id'        => $product->get_id(),
							'url'            => $product_link,
							'item_name'      => rawurldecode( wp_strip_all_tags( $product->get_name() ) ),
							'thumbnail'      => wp_get_attachment_url( $product->get_image_id() ),
							'regular_price'  => $product->get_regular_price(),
							'sale_price'     => $product->get_sale_price(),
							'children'       => array(),
							'show_attribute' => 'variable' === $product->get_type(),
						);

						if ( apply_filters( 'revenue_product_search_include_variations', false, $campaign_type ) ) {
							if ( 'variable' === $product->get_type() ) {
								$data = array_merge( $data, $child_data );
							} else {
								$data[] = $product_data;
							}
						} else {

							$data[] = $product_data;
						}
					} elseif ( ! empty( $child_data ) ) {
							$data = array_merge( $data, $child_data );
					} else {

						$data[] = array(
							'item_id'        => $product_id,
							'url'            => $product_link,
							'item_name'      => rawurldecode( wp_strip_all_tags( $product->get_name() ) ),
							'thumbnail'      => wp_get_attachment_url( $product->get_image_id() ),
							'regular_price'  => $product->get_regular_price(),
							'sale_price'     => $product->get_sale_price(),
							'children'       => array(),
							'show_attribute' => 'variable' === $product->get_type(),
						);
					}
				}
			}

			return $data;
		}
		return $products;
	}

	/**
	 * Modify the WooCommerce category search response for internal requests.
	 *
	 * Adds the category thumbnail, only when the request comes from the 'revenue_internal' source.
	 *
	 * @param array $categories Original categories from the search response.
	 *
	 * @return array Modified categories, or the original array when not from 'revenue_internal'.
	 */
	public function modify_woocommerce_category_search_response( $categories ) {
		if ( isset( $_GET['request_from'] ) && 'revenue_internal' === sanitize_text_field( wp_unslash( $_GET['request_from'] ) ) ) {
			check_ajax_referer( 'search-categories', 'security' );

			$data = array();

			foreach ( $categories as $category ) {
				$thumbnail_id = get_term_meta( $category->term_id, 'thumbnail_id', true );
				$image_url    = wp_get_attachment_url( $thumbnail_id );

				if ( ! $image_url ) {
					$image_url = wc_placeholder_img_src();
				}

				$data[] = array(
					'item_id'   => $category->term_id,
					'item_name' => rawurldecode( wp_strip_all_tags( $category->name ) ),
					'thumbnail' => $image_url,
					'url'       => get_term_link( $category ),
				);
			}

			if ( ! empty( $data ) ) {
				return $data;
			}
		}

		return $categories;
	}
}
