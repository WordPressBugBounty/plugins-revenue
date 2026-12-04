<?php

namespace Revenue\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Revenue\Includes\Traits\SingletonTrait;

use Revenue\Includes\Utils\External_Urls;
use Revenue\Includes\Utils\Product_Utility;
use Revenue\Includes\Utils\Stats;
use Revenue\Includes\Utils\Campaign_HTML;

/**
 * Contains Common Functions - Facade for Revenue Services
 */
class Revenue_Functions {

	/**
	 * Product Utility
	 *
	 * @var Product_Utility
	 */
	private $product_utility;

	/**
	 * Stats Tracker
	 *
	 * @var Stats
	 */
	private $stats;



	/**
	 * Analytics Report Service.
	 *
	 * @var \Revenue\Includes\Services\Analytics_Report_Service
	 */
	public $analytics_report;

	/**
	 * Campaign Service.
	 *
	 * @var \Revenue\Includes\Campaigns\Campaign_Service
	 */
	public $campaign_service;

	/**
	 * Options DB Handler.
	 *
	 * @var \Revenue\Includes\DB\Options_DB
	 */
	public $db;

	public function __construct() {
		$this->product_utility  = Product_Utility::instance();
		$this->db               = \Revenue\Includes\DB\Options_DB::get_instance();
		$this->stats            = Stats::instance();
		$this->analytics_report = \Revenue\Includes\Services\Analytics_Report_Service::instance();
		$this->campaign_service = \Revenue\Includes\Services\Campaign_Service::instance();

		$this->register_hooks();
	}

	/**
	 * Register hooks
	 */
	public function register_hooks() {
		Campaign_HTML::register_style_hooks();
		$this->register_position_anchors();

		add_action(
			'woocommerce_account_content',
			function () {
				do_action( 'rvex_above_my_account' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- public extension hook, prefix kept for backward compatibility.
			},
			5
		);
		add_action(
			'woocommerce_account_content',
			function () {
				do_action( 'rvex_below_my_account' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- public extension hook, prefix kept for backward compatibility.
			},
			25
		);
	}

	/**
	 * Fire the plugin's own position anchors from whatever the active theme actually uses.
	 *
	 * Themes and blockified templates move the title, price and loop card off the hooks core
	 * puts them on, so positions bind to these `rvex_*` actions instead of raw Woo hooks. The
	 * runtime renders each position only once per request, so it is safe to fire an anchor from
	 * more than one source: the first one that fires wins.
	 *
	 * @return void
	 */
	private function register_position_anchors() {
		$template = get_option( 'template' );

		if ( 'astra' === $template ) {
			$this->add_anchor( 'astra_woo_single_title_after', 'rvex_below_the_product_title', 11 );
			$this->add_anchor( 'astra_woo_single_price_after', 'rvex_below_the_product_price', 11 );

			// Astra empties both loop-title hooks and reprints the title inside its own
			// summary wrap, so the Woo hooks would land above the image on every card.
			$this->add_anchor( 'astra_woo_shop_title_before', 'rvex_shop_before_product_title' );
			$this->add_anchor( 'astra_woo_shop_title_after', 'rvex_shop_after_product_title' );
		} elseif ( 'blocksy' === $template ) {
			// Blocksy re-routes summary callbacks by priority band, so 6 lands after the title
			// and 11 after the price on its own layout.
			$this->add_anchor( 'woocommerce_single_product_summary', 'rvex_below_the_product_title', 6 );
			$this->add_anchor( 'woocommerce_single_product_summary', 'rvex_below_the_product_price', 11 );

			// Blocksy builds the whole card inside woocommerce_before_shop_loop_item_title, so
			// the other loop hooks all fire after the add to cart button.
			$this->add_anchor( 'blocksy:woocommerce:product-card:title:before', 'rvex_shop_before_product_title' );
			$this->add_anchor( 'blocksy:woocommerce:product-card:title:after', 'rvex_shop_after_product_title' );
		} else {
			// Core prints the title at 5 and the price at 10, so 6 lands under the title.
			$this->add_anchor( 'woocommerce_single_product_summary', 'rvex_below_the_product_title', 6 );
			$this->add_anchor( 'woocommerce_single_product_summary', 'rvex_below_the_product_price', 11 );

			// The loop thumbnail prints at 10 on the first hook and the title at 10 on the
			// second, so 99 on each lands just above and just below the title. Blockified
			// archives fire the same two hooks around the post-title block.
			$this->add_anchor( 'woocommerce_before_shop_loop_item_title', 'rvex_shop_before_product_title', 99 );
			$this->add_anchor( 'woocommerce_shop_loop_item_title', 'rvex_shop_after_product_title', 99 );
		}

		$this->register_block_position_anchors();
	}

	/**
	 * Fire the single product anchors off the blocks themselves.
	 *
	 * A blockified product template replays every woocommerce_single_product_summary callback
	 * in one lump before the summary block, which would collapse "after title" and "after
	 * price" onto the same spot. The blocks render before that lump, so these win.
	 *
	 * @return void
	 */
	private function register_block_position_anchors() {
		add_filter(
			'render_block',
			function ( $content, $block ) {
				$anchors = array(
					'core/post-title'           => 'rvex_below_the_product_title',
					'woocommerce/product-title' => 'rvex_below_the_product_title',
					'woocommerce/product-price' => 'rvex_below_the_product_price',
				);

				$block_name = isset( $block['blockName'] ) ? $block['blockName'] : '';
				if ( ! isset( $anchors[ $block_name ] ) || ! function_exists( 'is_product' ) || ! is_product() ) {
					return $content;
				}

				$anchor_markup = \Revenue\Includes\Templates\Template_Engine::capture(
					function () use ( $anchors, $block_name ) {
						do_action( $anchors[ $block_name ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- fixed rvex_ anchor map
					}
				);

				return $content . $anchor_markup;
			},
			10,
			2
		);
	}

	/**
	 * Fire one `rvex_*` anchor from a theme hook.
	 *
	 * @param string $hook     Hook to listen on.
	 * @param string $anchor   Anchor action to fire.
	 * @param int    $priority Hook priority.
	 * @return void
	 */
	private function add_anchor( $hook, $anchor, $priority = 10 ) {
		add_action(
			$hook,
			function () use ( $anchor ) {
				do_action( $anchor ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- fixed rvex_ anchor names passed by add_anchor() callers
			},
			$priority
		);
	}

	/**
	 * Get Options DB instance.
	 *
	 * @return \Revenue\Includes\DB\Options_DB
	 */
	public function db() {
		return $this->db;
	}

	// Delegation Methods

	public function get_campaign_shortcode_tag() {
		return \Revenue\Includes\Campaigns\Campaign_Handler_Manager::get_campaign_shortcode_tag();
	}

	public function get_campaign_data( $campaign_id, $key = '', $force = false ) {
		return $this->campaign_service->get_campaign_data( $campaign_id );
	}

	public function get_campaign_meta( $campaign_id, $key = '', $single = true ) {
		return \Revenue\Includes\DB\Campaigns_DB::instance()->get_campaign_meta( $campaign_id, $key, $single );
	}

	public function update_campaign_impression( $campaign_id, $product_id = false ) {
		$this->stats->update_campaign_impression( $campaign_id, $product_id );
	}

	public function get_placement_settings( $campaign_id, $placement = '', $key = '' ) {
		if ( empty( $placement ) ) {
			$placement = $this->get_current_page();
		}

		$campaign = $this->get_campaign_data( $campaign_id );
		if ( ! is_array( $campaign ) ) {
			return ! empty( $key ) ? '' : array();
		}

		$placement_settings = isset( $campaign['placement_settings'] ) && is_array( $campaign['placement_settings'] )
			? $campaign['placement_settings']
			: array();

		if ( ! empty( $placement ) ) {
			$settings = $placement_settings[ $placement ] ?? array();
			if ( empty( $settings ) && isset( $placement_settings['all_page']['status'] ) && 'yes' === $placement_settings['all_page']['status'] ) {
				$settings = $placement_settings['all_page'];
			}
			return ! empty( $key ) ? ( $settings[ $key ] ?? '' ) : $settings;
		}

		return ! empty( $key ) ? '' : $placement_settings;
	}

	public function is_campaign_eligible( $campaign_id, $product_id, $device = '' ) {
		$campaign = $this->campaign_service->get_campaign_data( $campaign_id );
		return $this->campaign_service->is_campaign_eligible( $campaign );
	}

	public function get_available_campaigns( $product_id, $page, $view_type, $position, $force = false, $campaign_id = false, $campaign_type = '' ) {
		return $this->campaign_service->get_available_campaigns( $product_id, $page, $view_type, $position, false, false, $campaign_type );
	}

	public function get_campaign_position_default_values( $page = '' ) {
		return array();
	}

	public function get_current_page() {
		return $this->campaign_service->get_current_page();
	}


	public function calculate_campaign_offered_price( $offer_type, $offer_value, $discount_base_price, $with_save_data = false, $offer_qty = 1, $campaign_type = '', $save_text = '', $regular_price = 0.0 ) {
		$save_text = '' === $save_text || 'Save {discount_value}' === $save_text ? __( 'Save {discount_value}', 'revenue' ) : $save_text;
		return $this->product_utility->calculate_campaign_offered_price( $offer_type, $offer_value, $discount_base_price, $with_save_data, $offer_qty, $campaign_type, $save_text, $regular_price );
	}

	public function calculate_discount_percentage( $regular_price, $sale_price ) {
		return $this->product_utility->calculate_discount_percentage( $regular_price, $sale_price );
	}

	public function get_cart_product_ids( $contain_parent_id = false ) {
		return $this->product_utility->get_cart_product_ids( $contain_parent_id );
	}

	public function get_product_category_ids( $product_id ) {
		return $this->product_utility->get_product_category_ids( $product_id );
	}

	public function get_offer_products_data( $data ) {
		return $this->product_utility->get_offer_products_data( $data );
	}


	public function get_item_ids_from_triggers( $triggers ) {
		return $this->product_utility->get_item_ids_from_triggers( $triggers );
	}

	public function get_trigger_products_data( $triggers, $relation = 'or', $trigger_product_id = '', $is_current_product = '' ) {
		return $this->product_utility->get_trigger_products_data( $triggers, $relation, $trigger_product_id, $is_current_product );
	}

	public function calculate_percentage_difference( $old_price, $new_price ) {
		return $this->product_utility->calculate_percentage_difference( $old_price, $new_price );
	}

	public function get_price_data( $offer_type, $offer_value, $offer_qty ) {
		return $this->product_utility->get_price_data( $offer_type, $offer_value, $offer_qty );
	}

	public function calculate_sale_price( $type, $value, $regular_price, $quantity = 1 ) {
		return $this->product_utility->calculate_sale_price( $type, $value, $regular_price, $quantity );
	}

	public function is_block_based_cart_page() {
		return $this->product_utility->is_block_based_cart_page();
	}

	public function is_block_based_checkout_page() {
		return $this->product_utility->is_block_based_checkout_page();
	}

	public function is_product_in_cart( $campaign_id, $product_id ) {
		return $this->product_utility->is_product_in_cart( $campaign_id, $product_id );
	}

	public function is_hide_campaign( $campaign_id, $campaign_type = '' ) {
		return $this->product_utility->is_hide_campaign( $campaign_id, $campaign_type );
	}

	public function is_hide_product( $campaign_id, $product_id ) {
		return $this->product_utility->is_hide_product( $campaign_id, $product_id );
	}

	public function is_campaign_on_cart( $campaign_id ) {
		return $this->product_utility->is_campaign_on_cart( $campaign_id );
	}

	public function is_custom_orders_table_usages_enabled() {
		return $this->product_utility->is_custom_orders_table_usages_enabled();
	}

	public function sanitize_posted_attributes( $data ) {
		return $this->product_utility->sanitize_posted_attributes( $data );
	}

	public function get_admin_menu_slug() {
		return apply_filters( 'revenue_admin_menu_slug', 'revenue' );
	}

	public function get_pricing_page_url() {
		return apply_filters( 'revenue_pricing_page_url', External_Urls::pricing() );
	}

	public function get_svg_icons() {
		return array();
	}

	public function campaign_style_generator( $view_type, $campaign ) {
		return array();
	}

	public function get_style( $styles, $class ) {
		return '';
	}

	public function tag_wrapper( $campaign, $styles, $class, $content, $custom_class = '' ) {
		return $content;
	}

	public function get_modified_text( $text, $modified_text = '', $force = false ) {
		return $text;
	}

	public function wrap_hex_to_color( $hex_color ) {
		return $hex_color;
	}

	public function kses_campaign_view( $message ) {
		return $message;
	}

	public function get_allowed_tag() {
		return Campaign_HTML::allowed_tags();
	}

	public function allow_display_in_kses( $styles ) {
		return Campaign_HTML::allowed_styles( $styles );
	}

	public function get_template_part( $name, $args = array() ) {
		return '';
	}

	public function get_template( $template_name, $args = array(), $template_path = '', $default_path = '' ) {
		return '';
	}

	public function is_rtl() {
		return is_rtl();
	}

	public function increment_campaign_impression_count( $campaign_id ) {
		return $this->stats->update_campaign_impression( $campaign_id );
	}

	public function increment_campaign_conversion_count( $campaign_id, $revenue = 0 ) {
		return $this->stats->increment_campaign_conversion_count( $campaign_id, $revenue );
	}

	public function increment_campaign_add_to_cart_count( $campaign_id ) {
		return $this->stats->increment_campaign_add_to_cart_count( $campaign_id );
	}

	public function is_bundle_item( $cart_item ) {
		return self::is_part_of_bundle( $cart_item );
	}

	private static function is_part_of_bundle( $item ) {
		if ( is_array( $item ) ) {
			return ! empty( $item['revx_bundle_id'] );
		}

		return is_a( $item, '\WC_Order_Item' ) && (bool) $item->get_meta( '_revx_bundle_id' );
	}

	public function is_bundle_container_cart_item( $cart_item ) {
		return false;
	}

	public function is_bundle_trigger_product( $cart_item ) {
		return false;
	}

	public function get_bundled_cart_items( $cart_item, $cart_contents = false, $return_ids = false ) {
		if ( ! self::is_part_of_bundle( $cart_item ) ) {
			return $return_ids ? array() : array();
		}

		if ( ! $cart_contents ) {
			$cart_contents = WC()->cart->cart_contents ?? array();
		}

		$bundle_id = $cart_item['revx_bundle_id'] ?? '';
		$found     = array();
		foreach ( $cart_contents as $key => $item ) {
			if ( isset( $item['revx_bundle_id'] ) && $item['revx_bundle_id'] === $bundle_id ) {
				$found[ $key ] = $item;
			}
		}

		return $return_ids ? array_keys( $found ) : $found;
	}

	public function is_bundle_container_order_item( $order_item ) {
		return false;
	}

	public function get_bundled_order_items( $order_item, $order = false, $return_ids = false ) {
		if ( ! self::is_part_of_bundle( $order_item ) ) {
			return $return_ids ? array() : array();
		}

		$bundle_id = is_a( $order_item, '\WC_Order_Item' )
			? (string) $order_item->get_meta( '_revx_bundle_id' )
			: (string) ( $order_item['revx_bundle_id'] ?? '' );

		if ( '' === $bundle_id ) {
			return $return_ids ? array() : array();
		}

		if ( ! $order && is_callable( array( $order_item, 'get_order' ) ) ) {
			$order = $order_item->get_order();
		}

		$found = array();
		foreach ( $order ? $order->get_items() : array() as $id => $item ) {
			$item_bundle_id = is_a( $item, '\WC_Order_Item' )
				? (string) $item->get_meta( '_revx_bundle_id' )
				: (string) ( $item['revx_bundle_id'] ?? '' );
			if ( $item_bundle_id === $bundle_id ) {
				$found[ $id ] = $item;
			}
		}

		return $return_ids ? array_keys( $found ) : $found;
	}

	public function is_show_bundle_with_trigger_product() {
		return false;
	}

	public function retrieve_from_cache( $cache_key, $group = 'revenue' ) {
		return wp_cache_get( $cache_key, $group );
	}

	public function store_in_cache( $cache_key, $data, $group = 'revenue', $expiration = 3600 ) {
		wp_cache_set( $cache_key, $data, $group, $expiration );
		return true;
	}

	public function get_admin_menu_position() {
		return apply_filters( 'revenue_admin_menu_position', '55.5' );
	}

	public function get_admin_menu_title() {
		$title = _x( 'WowRevenue', 'Admin Menu Title', 'revenue' );
		return apply_filters( 'revenue_admin_menu_title', $title );
	}

	public function is_user_allowed_to_revenue_dashboard() {
		$capability = apply_filters( 'revenue_admin_menu_capability', 'manage_woocommerce' );
		return current_user_can( $capability ) || current_user_can( 'manage_options' );
	}

	/** Report access is separate from campaign management for custom store roles. */
	public function is_user_allowed_to_revenue_analytics(): bool {
		return is_user_logged_in() && ( current_user_can( 'view_woocommerce_reports' ) || current_user_can( 'manage_options' ) );
	}

	public function is_whitelabel_enabled() {
		return apply_filters( 'revenue_is_whitelabel_enabled', false );
	}

	public static function sanitize_array( $array ) {
		foreach ( $array as $key => &$value ) {
			if ( is_array( $value ) ) {
				$value = self::sanitize_array( $value );
			} else {
				$value = sanitize_text_field( $value );
			}
		}
		return $array;
	}



	public function get_campaign_counts() {
		return $this->stats->get_campaign_counts();
	}

	/**
	 * Calculate growth between current and previous values.
	 *
	 * @param array $current Current period data.
	 * @param array $previous Previous period data.
	 * @param array $keys Keys to calculate growth for.
	 * @return array
	 */
	public function calculate_growth( $current, $previous, $keys ) {
		$growth = array();
		foreach ( $keys as $key ) {
			$curr_val = $current[ $key ] ?? 0;
			$prev_val = $previous[ $key ] ?? 0;

			if ( 0 == $prev_val ) {
				$growth[ $key ] = $curr_val > 0 ? 100 : 0;
			} else {
				$growth[ $key ] = round( ( ( $curr_val - $prev_val ) / $prev_val ) * 100, 2 );
			}
		}

		return $growth;
	}

	/**
	 * Localize script
	 *
	 * @return void
	 */
	public function localize_script() {
		\Revenue\Includes\Utils\Frontend_Scripts::localize_script();
	}

	/**
	 * Add campaign CSS styles
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return void
	 */
	public function add_campaign_css( $campaign_id ) {
		return;
	}
}
