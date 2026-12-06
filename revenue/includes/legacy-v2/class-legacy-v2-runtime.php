<?php
/**
 * Controlled Runtime Wrapper for Legacy V2 Campaign Hooks.
 *
 * @package Revenue\Includes\Legacy_V2
 */

namespace Revenue\Includes\Legacy_V2;

use Revenue\Revenue_Campaign;
use Revenue\Includes\Traits\SingletonTrait;

defined( 'ABSPATH' ) || exit;

class Legacy_V2_Runtime {
	use SingletonTrait;

	/**
	 * Frozen Revenue_Campaign implementation instance.
	 *
	 * @var Revenue_Campaign
	 */
	public $implementation;

	/**
	 * Constructor.
	 */
	protected function __construct() {
		$this->implementation = new Revenue_Campaign();
	}

	/**
	 * Register all legacy V2 hooks with strict runtime ownership guards.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		// Register internal V2 campaign callbacks for campaign pricing and cart item manipulation
		if ( class_exists( '\\Revenue\\Revenue_Normal_Discount' ) ) {
			add_action( 'revenue_legacy_campaign_normal_discount_before_calculate_cart_totals', array( \Revenue\Revenue_Normal_Discount::instance(), 'set_price_on_cart' ), 10, 2 );
			add_filter( 'revenue_legacy_campaign_normal_discount_cart_item_price', array( \Revenue\Revenue_Normal_Discount::instance(), 'cart_item_price' ), 9999, 2 );
			add_filter( 'revenue_legacy_campaign_normal_discount_cart_item_subtotal', array( \Revenue\Revenue_Normal_Discount::instance(), 'cart_item_subtotal' ), 10, 2 );
		}
		if ( class_exists( '\\Revenue\\Revenue_Bundle_Discount' ) ) {
			$bundle_handler = \Revenue\Revenue_Bundle_Discount::instance();
			add_filter( 'woocommerce_is_purchasable', array( $bundle_handler, 'make_parent_product_purchasable' ), 10, 2 );
			add_filter( 'revenue_legacy_campaign_bundle_discount_cart_item_remove_link', array( $bundle_handler, 'cart_item_remove_link' ), 10, 2 );
			add_filter( 'revenue_legacy_campaign_bundle_discount_cart_item_quantity', array( $bundle_handler, 'cart_item_quantity' ), 10, 2 );
			add_filter( 'revenue_legacy_campaign_bundle_discount_cart_item_class', array( $bundle_handler, 'cart_item_class' ), 10, 2 );
			add_filter( 'revenue_legacy_campaign_bundle_discount_cart_item_subtotal', array( $bundle_handler, 'cart_item_subtotal' ), 10, 2 );
			add_filter( 'revenue_legacy_campaign_bundle_discount_cart_item_price', array( $bundle_handler, 'cart_item_price' ), 9999, 2 );
			add_filter( 'revenue_legacy_campaign_bundle_discount_cart_item_data', array( $bundle_handler, 'cart_item_data' ), 10, 2 );
			add_action( 'revenue_legacy_campaign_bundle_discount_remove_cart_item', array( $bundle_handler, 'remove_cart_item' ), 10, 2 );
			add_action( 'revenue_legacy_campaign_bundle_discount_restore_cart_item', array( $bundle_handler, 'restore_cart_item' ), 10, 2 );
			add_action( 'revenue_legacy_campaign_bundle_discount_added_to_cart', array( $bundle_handler, 'after_bundle_parent_added_to_cart' ), 10, 4 );
			add_action( 'revenue_legacy_campaign_bundle_discount_after_item_quantity_updated', array( $bundle_handler, 'after_item_quantity_update' ), 10, 3 );
			add_action( 'revenue_legacy_campaign_bundle_discount_before_calculate_cart_totals', array( $bundle_handler, 'before_calculate_cart_totals' ), 10, 3 );
			add_action( 'revenue_check_cart_items', array( $bundle_handler, 'validate_bundle_items' ) );
			add_filter( 'revenue_legacy_campaign_bundle_discount_store_api_product_quantity_minimum', array( $bundle_handler, 'cart_item_quantity' ), 10, 2 );
			add_filter( 'revenue_legacy_campaign_bundle_discount_store_api_product_quantity_maximum', array( $bundle_handler, 'cart_item_quantity' ), 10, 2 );
		}
		if ( class_exists( '\\Revenue\\Revenue_Volume_Discount' ) ) {
			add_action( 'revenue_legacy_campaign_volume_discount_before_calculate_cart_totals', array( \Revenue\Revenue_Volume_Discount::instance(), 'set_price_on_cart' ), 10, 2 );
			add_filter( 'revenue_legacy_campaign_volume_discount_cart_item_price', array( \Revenue\Revenue_Volume_Discount::instance(), 'cart_item_price' ), 9999, 2 );
			add_filter( 'revenue_legacy_campaign_volume_discount_cart_item_subtotal', array( \Revenue\Revenue_Volume_Discount::instance(), 'cart_item_subtotal' ), 10, 2 );
		}
		if ( class_exists( '\\Revenue\\Revenue_Buy_X_Get_Y' ) ) {
			$bxgy_handler = \Revenue\Revenue_Buy_X_Get_Y::instance();
			add_action( 'revenue_legacy_campaign_buy_x_get_y_before_calculate_cart_totals', array( $bxgy_handler, 'set_price_on_cart' ), 10, 2 );
			add_action( 'revenue_legacy_campaign_buy_x_get_y_added_to_cart', array( $bxgy_handler, 'after_trigger_product_added_to_cart' ), 10, 4 );
			add_action( 'revenue_legacy_campaign_buy_x_get_y_remove_cart_item', array( $bxgy_handler, 'remove_cart_item' ), 10, 3 );
			add_filter( 'revenue_legacy_campaign_buy_x_get_y_cart_item_price', array( $bxgy_handler, 'cart_item_price' ), 9999, 2 );
			add_filter( 'revenue_legacy_campaign_buy_x_get_y_cart_item_subtotal', array( $bxgy_handler, 'cart_item_subtotal' ), 10, 2 );
			add_filter( 'revenue_legacy_campaign_buy_x_get_y_cart_item_quantity', array( $bxgy_handler, 'set_cart_item_quantity' ), 10, 2 );
			add_filter( 'revenue_legacy_campaign_buy_x_get_y_store_api_product_quantity_minimum', array( $bxgy_handler, 'set_cart_item_quantity' ), 10, 2 );
			add_filter( 'revenue_legacy_campaign_buy_x_get_y_store_api_product_quantity_maximum', array( $bxgy_handler, 'set_cart_item_quantity' ), 10, 2 );
		}
		if ( class_exists( '\\Revenue\\Revenue_Free_Shipping_Bar' ) ) {
			$fsb_handler = \Revenue\Revenue_Free_Shipping_Bar::instance();
			add_action( 'revenue_legacy_campaign_free_shipping_bar_before_calculate_cart_totals', array( $fsb_handler, 'apply_upsell_product_discount' ), 10, 2 );
			add_filter( 'revenue_legacy_campaign_free_shipping_bar_cart_item_price', array( $fsb_handler, 'cart_item_price' ), 99999, 3 );
		}
		if ( class_exists( '\\Revenue\\Revenue_Next_Order_Coupon' ) ) {
			$noc_handler = \Revenue\Revenue_Next_Order_Coupon::instance();
			foreach ( array( 'customer_processing_order', 'customer_completed_order', 'customer_on_hold_order', 'customer_refunded_order', 'customer_invoice', 'customer_note' ) as $email_type ) {
				add_filter( 'woocommerce_email_additional_content_' . $email_type, array( $noc_handler, 'revx_process_email_additional_content' ), 9, 2 );
			}
			add_filter( 'woocommerce_coupon_is_valid', array( $this, 'filter_coupon_is_valid' ), 10, 3 );
			add_action( 'woocommerce_order_status_completed', array( $this, 'on_order_status_changed' ), 20 );
			add_action( 'woocommerce_order_status_on-hold', array( $this, 'on_order_status_changed' ), 20 );
			add_action( 'woocommerce_order_status_processing', array( $this, 'on_order_status_changed' ), 20 );
			add_filter( 'woocommerce_add_cart_item_data', array( $this, 'filter_add_cart_item_data_next_order' ), 9, 2 );
			add_action( 'template_redirect', array( $this, 'on_next_order_template_redirect' ) );
			add_action( 'woocommerce_before_cart_table', array( $this, 'on_next_order_before_cart_table' ) );
			$noc_handler->is_campaign_applicable();
		}
		if ( class_exists( '\\Revenue\\Revenue_Stock_Scarcity' ) ) {
			$ss_handler = \Revenue\Revenue_Stock_Scarcity::instance();
			add_action( 'wp', array( $ss_handler, 'wsx_get_product_id_after_everything_loaded' ) );
			add_filter( 'woocommerce_add_cart_item_data', array( $ss_handler, 'wsx_store_campaign_data_for_cart' ), 10, 2 );
			add_action( 'wp_footer', array( $ss_handler, 'rvex_add_hidden_page_type_field' ) );
		}
		if ( class_exists( '\\Revenue\\Revenue_Countdown_Timer' ) ) {
			$ct_handler = \Revenue\Revenue_Countdown_Timer::instance();
			add_filter( 'woocommerce_add_cart_item_data', array( $ct_handler, 'wsx_store_campaign_data_for_cart' ), 10, 2 );
			add_action( 'wp_footer', array( $ct_handler, 'rvex_add_hidden_page_type_field' ) );
		}

		// Bundle session, store API & order formatting hooks
		add_filter( 'woocommerce_store_api_cart_item_is_removable', array( $this, 'filter_store_api_cart_item_is_removable' ), 10, 2 );
		add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'on_cart_loaded_from_session' ), 99 );
		add_filter( 'woocommerce_order_formatted_line_subtotal', array( $this, 'filter_order_formatted_line_subtotal' ), 10, 3 );

		// Item-added/removed actions
		add_action( 'revenue_item_added_to_cart', array( $this, 'on_revenue_item_added_to_cart' ), 10, 3 );
		add_action( 'woocommerce_remove_cart_item', array( $this, 'on_woocommerce_remove_cart_item' ), 10, 2 );
		add_action( 'woocommerce_cart_item_restored', array( $this, 'on_woocommerce_cart_item_restored' ), 10, 2 );
		add_action( 'woocommerce_cart_emptied', array( $this, 'on_woocommerce_cart_emptied' ) );
		add_action( 'woocommerce_add_to_cart', array( $this, 'on_woocommerce_add_to_cart' ), 10, 6 );

		// Cart item display and metadata filters
		add_filter( 'woocommerce_cart_item_remove_link', array( $this, 'filter_cart_item_remove_link' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_quantity', array( $this, 'filter_cart_item_quantity' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_class', array( $this, 'filter_cart_item_class' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_subtotal', array( $this, 'filter_cart_item_subtotal' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_price', array( $this, 'filter_cart_item_price' ), 10, 2 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'filter_get_item_data' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_name', array( $this, 'filter_cart_item_name' ), 10, 2 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( $this, 'on_after_cart_item_quantity_update' ), 10, 2 );
		add_filter( 'woocommerce_store_api_product_quantity_minimum', array( $this, 'filter_store_api_quantity_minimum' ), 10, 3 );
		add_filter( 'woocommerce_store_api_product_quantity_maximum', array( $this, 'filter_store_api_quantity_maximum' ), 10, 3 );

		// Cart-wide calculations
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'on_before_calculate_totals' ) );
		add_action( 'woocommerce_check_cart_items', array( $this, 'on_check_cart_items' ) );
		add_filter( 'woocommerce_package_rates', array( $this, 'filter_package_rates' ), 10, 2 );
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'on_cart_calculate_fees' ), 99 );
		add_filter( 'woocommerce_add_to_cart_fragments', array( $this, 'filter_cart_fragments' ) );

		// Checkout & order creation
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_checkout_order_processed' ), 10 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_checkout_order_processed' ), 10 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'on_checkout_create_order_line_item' ), 10, 4 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'filter_hidden_order_itemmeta' ) );

		// Render & assets
		add_action( 'wp', array( $this, 'on_wp_init' ) );
		add_action( 'wp_print_scripts', array( $this, 'on_wp_print_scripts' ) );
		add_action( 'revenue_campaign_before_header', array( $this, 'on_campaign_before_header' ), 10, 1 );
		add_action( 'revenue_before_campaign_render', array( $this, 'on_before_campaign_render' ) );

		// Blocks & Variations
		add_filter( 'woocommerce_blocks_checkout_block_registration', array( $this, 'filter_checkout_block_registration' ) );
		add_filter( 'render_block', array( $this, 'filter_render_block' ), 9999, 3 );
		add_filter( 'revenue_cart_block_item_html', array( $this, 'filter_cart_block_item_html' ), 10, 2 );
		add_filter( 'woocommerce_available_variation', array( $this, 'filter_available_variation' ), 10, 1 );

		// Dynamic V2 revenue_block_* filters
		$block_filters = array(
			'revenue_block_checkout_before_order_review',
			'revenue_block_add_text_after_billing_form',
			'revenue_block_before_checkout_billing_form',
			'revenue_block_before_checkout_form',
			'revenue_block_review_order_before_payment',
			'revenue_block_review_order_after_payment',
			'revenue_block_after_checkout_form',
			'revenue_block_before_cart_table',
			'revenue_block_after_cart_table',
			'revenue_block_before_cart_form',
			'revenue_block_after_cart_form',
			'revenue_block_before_cart_totals',
			'revenue_block_after_cart_totals',
			'revenue_block_proceed_to_checkout',
		);
		foreach ( $block_filters as $b_filter ) {
			add_filter( $b_filter, array( $this->implementation, 'revenue_block_handler' ) );
		}

		// Subscription plugin integration
		add_filter( 'ywsbs_subscription_recurring_price', array( $this, 'filter_subscription_recurring_price' ), 10, 3 );

		// Store API endpoint data extension
		if ( function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			woocommerce_store_api_register_endpoint_data(
				array(
					'endpoint'        => 'cart-item',
					'namespace'       => 'revenue_legacy_v2',
					'data_callback'   => array( $this, 'register_store_api_cart_item_data' ),
					'schema_callback' => array( $this, 'register_store_api_cart_item_schema' ),
				)
			);
		}
	}

	/* --- ITEM HOOK IMPLEMENTATIONS --- */

	public function filter_store_api_cart_item_is_removable( $is_removable, $cart_item ) {
		if (
			! $cart_item
			|| ! Legacy_V2_Router::is_legacy_cart_item( $cart_item )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $cart_item
			)
		) {
			return $is_removable;
		}
		if ( class_exists( '\\Revenue\\Revenue_Bundle_Discount' ) ) {
			return \Revenue\Revenue_Bundle_Discount::instance()->cart_item_is_removable( $is_removable, $cart_item );
		}
		return $is_removable;
	}

	public function on_cart_loaded_from_session( $cart ) {
		if ( ! $cart || empty( $cart->cart_contents ) ) {
			return;
		}
		$bundle_parents  = array();
		$bundle_children = array();
		foreach ( $cart->cart_contents as $key => $item ) {
			if ( ! Legacy_V2_Router::is_legacy_cart_item( $item ) ) {
				continue;
			}
			$bid = $item['revx_bundle_id'] ?? '';
			if ( ! $bid ) {
				continue;
			}
			if ( class_exists( '\\Revenue\\Revenue_Bundle_Discount' ) && \Revenue\Revenue_Bundle_Discount::is_bundle_parent_item( $item ) ) {
				$bundle_parents[ $bid ] = $key;
			} elseif ( class_exists( '\\Revenue\\Revenue_Bundle_Discount' ) && \Revenue\Revenue_Bundle_Discount::is_bundle_child_item( $item ) ) {
				$bundle_children[ $bid ][] = $key;
			}
		}
		if ( empty( $bundle_parents ) && empty( $bundle_children ) ) {
			return;
		}
		foreach ( $cart->cart_contents as $key => &$item ) {
			if ( ! Legacy_V2_Router::is_legacy_cart_item( $item ) ) {
				continue;
			}
			$bid = $item['revx_bundle_id'] ?? '';
			if ( ! $bid ) {
				continue;
			}
			if ( class_exists( '\\Revenue\\Revenue_Bundle_Discount' ) && \Revenue\Revenue_Bundle_Discount::is_bundle_parent_item( $item ) ) {
				$item['revx_bundled_items'] = $bundle_children[ $bid ] ?? array();
			} elseif ( class_exists( '\\Revenue\\Revenue_Bundle_Discount' ) && \Revenue\Revenue_Bundle_Discount::is_bundle_child_item( $item ) ) {
				$item['revx_bundled_by'] = $bundle_parents[ $bid ] ?? '';
			}
		}
		unset( $item );
	}

	public function filter_order_formatted_line_subtotal( $subtotal, $item, $order ) {
		if ( ! class_exists( '\\Revenue\\Revenue_Bundle_Discount' ) ) {
			return $subtotal;
		}
		if ( 'v2' !== Legacy_V2_Router::get_order_item_runtime( $item ) ) {
			return $subtotal;
		}
		return \Revenue\Revenue_Bundle_Discount::instance()->order_formatted_line_subtotal( $subtotal, $item, $order );
	}

	public function on_revenue_item_added_to_cart( $cart_item_key, $product_id, $quantity ) {
		$cart_item = ( function_exists( 'WC' ) && WC()->cart ) ? WC()->cart->get_cart_item( $cart_item_key ) : null;
		if (
			! $cart_item
			|| ! Legacy_V2_Router::is_legacy_cart_item( $cart_item )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $cart_item
			)
		) {
			return;
		}
		$this->implementation->after_add_to_cart( $cart_item_key, $product_id, $quantity );
	}

	public function on_woocommerce_remove_cart_item( $cart_item_key, $cart ) {
		$cart_item = $cart ? $cart->get_cart_item( $cart_item_key ) : null;
		if (
			! $cart_item
			|| ! Legacy_V2_Router::is_legacy_cart_item( $cart_item )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $cart_item
			)
		) {
			return;
		}
		$this->implementation->after_remove_cart_item( $cart_item_key, $cart );
	}

	public function on_woocommerce_cart_item_restored( $cart_item_key, $cart ) {
		$cart_item = $cart ? $cart->get_cart_item( $cart_item_key ) : null;
		if (
			! $cart_item
			|| ! Legacy_V2_Router::is_legacy_cart_item( $cart_item )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $cart_item
			)
		) {
			return;
		}
		$this->implementation->after_cart_item_restored( $cart_item_key, $cart );
	}

	public function on_woocommerce_cart_emptied() {
		if ( function_exists( 'WC' ) && WC() && WC()->session ) {
			$this->implementation->after_cart_emptied();
		}
	}

	public function on_woocommerce_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data ) {
		$cart_item = ( function_exists( 'WC' ) && WC()->cart ) ? WC()->cart->get_cart_item( $cart_item_key ) : null;
		if (
			! $cart_item
			|| ! Legacy_V2_Router::is_legacy_cart_item( $cart_item )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $cart_item
			)
		) {
			return;
		}
		$this->implementation->woocommerce_after_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data );
	}

	public function filter_cart_item_remove_link( $link, $cart_item_key ) {
		$cart_item = ( function_exists( 'WC' ) && WC()->cart ) ? WC()->cart->get_cart_item( $cart_item_key ) : null;
		if (
			! $cart_item
			|| ! Legacy_V2_Router::is_legacy_cart_item( $cart_item )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $cart_item
			)
		) {
			return $link;
		}
		return $this->implementation->woocommerce_cart_item_remove_link( $link, $cart_item_key );
	}

	public function filter_cart_item_quantity( $product_quantity, $cart_item_key ) {
		$cart_item = ( function_exists( 'WC' ) && WC()->cart ) ? WC()->cart->get_cart_item( $cart_item_key ) : null;
		if (
			! $cart_item
			|| ! Legacy_V2_Router::is_legacy_cart_item( $cart_item )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $cart_item
			)
		) {
			return $product_quantity;
		}
		return $this->implementation->woocommerce_cart_item_quantity( $product_quantity, $cart_item_key );
	}

	public function filter_cart_item_class( $class, $cart_item ) {
		if (
			! Legacy_V2_Router::is_legacy_cart_item( $cart_item )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $cart_item
			)
		) {
			return $class;
		}
		return $this->implementation->woocommerce_cart_item_class( $class, $cart_item );
	}

	public function filter_cart_item_subtotal( $subtotal, $cart_item ) {
		if (
			! Legacy_V2_Router::is_legacy_cart_item( $cart_item )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $cart_item
			)
		) {
			return $subtotal;
		}
		return $this->implementation->woocommerce_cart_item_subtotal( $subtotal, $cart_item );
	}

	public function filter_cart_item_price( $price, $cart_item ) {
		if (
			! Legacy_V2_Router::is_legacy_cart_item( $cart_item )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $cart_item
			)
		) {
			return $price;
		}
		return $this->implementation->woocommerce_cart_item_price( $price, $cart_item );
	}

	public function filter_get_item_data( $item_data, $cart_item ) {
		if (
			! Legacy_V2_Router::is_legacy_cart_item( $cart_item )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $cart_item
			)
		) {
			return $item_data;
		}
		return $this->implementation->woocommerce_get_item_data( $item_data, $cart_item );
	}

	public function filter_cart_item_name( $item_name, $cart_item ) {
		if (
			! Legacy_V2_Router::is_legacy_cart_item( $cart_item )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $cart_item
			)
		) {
			return $item_name;
		}
		return $this->implementation->woocommerce_cart_item_name( $item_name, $cart_item );
	}

	public function on_after_cart_item_quantity_update( $cart_item_key, $quantity ) {
		$cart_item = ( function_exists( 'WC' ) && WC()->cart ) ? WC()->cart->get_cart_item( $cart_item_key ) : null;
		if (
			! $cart_item
			|| ! Legacy_V2_Router::is_legacy_cart_item( $cart_item )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $cart_item
			)
		) {
			return;
		}
		$this->implementation->woocommerce_after_cart_item_quantity_update( $cart_item_key, $quantity );
	}

	public function filter_store_api_quantity_minimum( $limit, $product, $cart_item ) {
		if (
			! $cart_item
			|| ! Legacy_V2_Router::is_legacy_cart_item( $cart_item )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $cart_item
			)
		) {
			return $limit;
		}
		return $this->implementation->woocommerce_store_api_product_quantity_minimum( $limit, $product, $cart_item );
	}

	public function filter_store_api_quantity_maximum( $limit, $product, $cart_item ) {
		if (
			! $cart_item
			|| ! Legacy_V2_Router::is_legacy_cart_item( $cart_item )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $cart_item
			)
		) {
			return $limit;
		}
		return $this->implementation->woocommerce_store_api_product_quantity_maximum( $limit, $product, $cart_item );
	}

	/* --- CART-WIDE HOOK IMPLEMENTATIONS --- */

	private function cart_has_legacy_items( $cart ) {
		if ( ! $cart || empty( $cart->cart_contents ) ) {
			return false;
		}
		foreach ( $cart->cart_contents as $cart_item ) {
			if ( Legacy_V2_Router::is_legacy_cart_item( $cart_item ) ) {
				return true;
			}
		}
		return false;
	}

	public function on_before_calculate_totals( $cart ) {
		if ( ! $this->cart_has_legacy_items( $cart ) ) {
			return;
		}
		$this->implementation->woocommerce_before_calculate_totals( $cart );
	}

	public function on_check_cart_items() {
		$cart = ( function_exists( 'WC' ) && WC()->cart ) ? WC()->cart : null;
		if ( ! $this->cart_has_legacy_items( $cart ) ) {
			return;
		}
		$this->implementation->woocommerce_check_cart_items();
	}

	public function filter_package_rates( $rates, $package ) {
		if ( empty( $package['contents'] ) ) {
			return $rates;
		}
		$active_fsb = Legacy_V2_Repository::get_legacy_campaigns_by_type( 'free_shipping_bar' );
		if ( ! empty( $active_fsb ) && class_exists( '\\Revenue\\Revenue_Free_Shipping_Bar' ) ) {
			return \Revenue\Revenue_Free_Shipping_Bar::instance()->modify_shipping_rates( $rates, $package );
		}
		$has_v2_item = false;
		foreach ( $package['contents'] as $cart_item ) {
			if ( Legacy_V2_Router::is_legacy_cart_item( $cart_item ) ) {
				$has_v2_item = true;
				break;
			}
		}
		if ( ! $has_v2_item ) {
			return $rates;
		}
		return $this->implementation->handle_free_shipping( $rates, $package );
	}

	public function on_cart_calculate_fees() {
		if ( ! Legacy_V2_Router::request_has_legacy_campaigns() ) {
			return;
		}
		$this->implementation->recalculate_fees();
	}

	public function filter_cart_fragments( $fragments ) {
		if ( ! Legacy_V2_Router::request_has_legacy_campaigns() ) {
			return $fragments;
		}
		return $this->implementation->cart_fragment( $fragments );
	}

	/* --- CHECKOUT & ORDER HOOK IMPLEMENTATIONS --- */

	public function on_checkout_order_processed( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order || ! method_exists( $order, 'get_items' ) ) {
			return;
		}
		$has_v2_line = false;
		$has_v3_line = false;
		foreach ( $order->get_items() as $item ) {
			$rt = Legacy_V2_Router::get_order_item_runtime( $item );
			if ( 'v2' === $rt ) {
				$has_v2_line = true;
			} elseif ( 'v3' === $rt ) {
				$has_v3_line = true;
			}
		}
		if ( ! $has_v2_line ) {
			return;
		}
		if ( ! $has_v3_line ) {
			$order->update_meta_data( '_revenue_runtime', 'v2' );
		} else {
			$order->update_meta_data( '_revenue_runtime', 'mixed' );
		}
		$order->save();
		$this->implementation->woocommerce_checkout_create_order( $order_id );
	}

	public function on_checkout_create_order_line_item( $item, $cart_item_key, $values, $order ) {
		if (
			! Legacy_V2_Router::is_legacy_cart_item( $values )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $values
			)
		) {
			return;
		}
		$item->add_meta_data( '_revenue_runtime', 'v2', true );
		if ( isset( $values['revenue_campaign_id'] ) ) {
			$item->add_meta_data( '_revenue_campaign_id', $values['revenue_campaign_id'], true );
		}
		if ( class_exists( '\\Revenue\\Revenue_Next_Order_Coupon' ) ) {
			\Revenue\Revenue_Next_Order_Coupon::instance()->add_campaign_data_to_order_items( $item, $cart_item_key, $values, $order );
		}
		$this->implementation->woocommerce_checkout_create_order_line_item( $item, $cart_item_key, $values, $order );
	}

	public function filter_hidden_order_itemmeta( $hidden_meta ) {
		$hidden_meta   = $this->implementation->woocommerce_hidden_order_itemmeta( $hidden_meta );
		$hidden_meta[] = '_revenue_runtime';
		$hidden_meta[] = '_revenue_campaign_id';
		return array_unique( $hidden_meta );
	}

	/* --- RENDER & ASSET HOOK IMPLEMENTATIONS --- */

	public function filter_cart_block_item_html( $html, $cart_item ) {
		if ( empty( Legacy_V2_Repository::get_active_legacy_campaigns() ) ) {
			return $html;
		}
		return $html . $this->implementation->get_cart_block_item_html( (array) $cart_item );
	}

	public function on_wp_init() {
		if ( empty( Legacy_V2_Repository::get_active_legacy_campaigns() ) ) {
			return;
		}
		$this->implementation->run_all_page_campaigns();
	}

	public function on_wp_print_scripts() {
		if ( empty( Legacy_V2_Repository::get_active_legacy_campaigns() ) && ! Legacy_V2_Router::request_has_legacy_campaigns() ) {
			return;
		}
		$this->implementation->localize_script();
	}

	public function on_campaign_before_header( $campaign_id ) {
		$campaign_id = absint( $campaign_id );
		if ( ! $campaign_id || ! Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$url = admin_url( 'admin.php?page=' . \revenue()->get_admin_menu_slug() . '#/legacy_campaigns' );
		echo '<a class="revx-admin-edit" target="_blank" rel="noopener noreferrer" href="' . esc_url( $url ) . '">' . esc_html__( 'View Legacy Campaign', 'revenue' ) . '</a>';
	}

	public function on_before_campaign_render( $campaign ) {
		$campaign_id = is_array( $campaign ) ? ( $campaign['id'] ?? 0 ) : (int) $campaign;
		if ( ! Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ) {
			return;
		}
		$this->implementation->add_campaign_css( $campaign );
	}

	public function filter_checkout_block_registration( $integration ) {
		return $this->implementation->custom_checkout_text_injection( $integration );
	}

	public function filter_render_block( $block_content, $block, $instance ) {
		if ( empty( Legacy_V2_Repository::get_active_legacy_campaigns() ) ) {
			return $block_content;
		}
		return $this->implementation->render_block( $block_content, $block, $instance );
	}

	public function filter_available_variation( $variation_data ) {
		if ( empty( Legacy_V2_Repository::get_active_legacy_campaigns() ) ) {
			return $variation_data;
		}
		return $this->implementation->set_variation_stock_scarity( $variation_data );
	}

	public function filter_subscription_recurring_price( $recurring_price, $product, $subscription_info ) {
		if ( ! Legacy_V2_Router::request_has_legacy_campaigns() ) {
			return $recurring_price;
		}
		return $this->implementation->yith_subscription_recurring_price( $recurring_price, $product, $subscription_info );
	}

	/* --- NEXT ORDER COUPON HOOK IMPLEMENTATIONS --- */

	public function filter_coupon_is_valid( $valid, $coupon, $discounter ) {
		if ( ! class_exists( '\\Revenue\\Revenue_Next_Order_Coupon' ) ) {
			return $valid;
		}
		if ( ! Legacy_V2_Router::is_legacy_coupon( $coupon ) ) {
			return $valid;
		}
		return \Revenue\Revenue_Next_Order_Coupon::instance()->revx_validate_coupon_eligibility( $valid, $coupon, $discounter );
	}

	public function on_order_status_changed( $order_id ) {
		if ( ! class_exists( '\\Revenue\\Revenue_Next_Order_Coupon' ) ) {
			return;
		}
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order || ! method_exists( $order, 'get_items' ) ) {
			return;
		}
		$has_noc_line = false;
		foreach ( $order->get_items() as $item ) {
			if ( 'v2' === Legacy_V2_Router::get_order_item_runtime( $item ) ) {
				$c_id     = $item->get_meta( '_revx_campaign_next_id' ) ?: $item->get_meta( '_revenue_campaign_id' );
				$campaign = $c_id ? Legacy_V2_Repository::get_campaign( (int) $c_id ) : false;
				if ( $campaign && 'next_order_coupon' === ( $campaign['campaign_type'] ?? '' ) ) {
					$has_noc_line = true;
					break;
				}
			}
		}
		if ( $has_noc_line ) {
			\Revenue\Revenue_Next_Order_Coupon::instance()->update_user_coupon_eligibility( $order_id );
		}
	}

	public function filter_add_cart_item_data_next_order( $cart_item_data, $product_id ) {
		if ( ! class_exists( '\\Revenue\\Revenue_Next_Order_Coupon' ) ) {
			return $cart_item_data;
		}
		// A previously selected native campaign owns this cart line.
		$selected_id = absint( $cart_item_data['_revx_campaign_next_id'] ?? 0 );
		if ( $selected_id && Legacy_V2_Router::is_native_v3_campaign_id( $selected_id ) ) {
			return $cart_item_data;
		}
		return \Revenue\Revenue_Next_Order_Coupon::instance()->revx_store_campaign_data_for_cart_next_order( $cart_item_data, $product_id );
	}

	public function on_next_order_template_redirect() {
		if ( ! class_exists( '\\Revenue\\Revenue_Next_Order_Coupon' ) || ! $this->has_legacy_next_order_coupon() ) {
			return;
		}
		\Revenue\Revenue_Next_Order_Coupon::instance()->revx_auto_apply_coupon_and_show_notice();
	}

	public function on_next_order_before_cart_table() {
		if ( ! class_exists( '\\Revenue\\Revenue_Next_Order_Coupon' ) || ! $this->has_legacy_next_order_coupon() ) {
			return;
		}
		\Revenue\Revenue_Next_Order_Coupon::instance()->revx_show_next_order_coupon_message();
	}

	/**
	 * Identify a coupon earned from V2 without relying on current cart items.
	 *
	 * @return bool
	 */
	private function has_legacy_next_order_coupon() {
		$user_id = get_current_user_id();
		if ( $user_id ) {
			$coupon_id   = absint( get_user_meta( $user_id, '_revx_next_order_coupon_id', true ) );
			$campaign_id = $coupon_id ? absint( get_user_meta( $user_id, '_revx_next_order_campaign_id_' . $coupon_id, true ) ) : 0;
		} elseif ( function_exists( 'WC' ) && WC() && WC()->session ) {
			$coupon_id   = absint( WC()->session->get( '_revx_next_order_coupon_id' ) );
			$campaign_id = $coupon_id ? absint( WC()->session->get( '_revx_next_order_campaign_id_' . $coupon_id ) ) : 0;
		} else {
			return false;
		}

		return $coupon_id && $campaign_id
			&& Legacy_V2_Router::is_legacy_campaign_id( $campaign_id )
			&& Legacy_V2_Router::is_legacy_coupon( $coupon_id );
	}

	/* --- STORE API EXTENSION DATA CALLBACKS --- */

	public function register_store_api_cart_item_data( $cart_item ) {
		if (
			! Legacy_V2_Router::is_legacy_cart_item( $cart_item )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_cart_item_eligible(
				(array) $cart_item
			)
		) {
			return array();
		}
		$is_parent = class_exists( '\\Revenue\\Revenue_Bundle_Discount' ) && \Revenue\Revenue_Bundle_Discount::is_bundle_parent_item( $cart_item );
		$is_child  = class_exists( '\\Revenue\\Revenue_Bundle_Discount' ) && \Revenue\Revenue_Bundle_Discount::is_bundle_child_item( $cart_item );
		$data      = array(
			'runtime'          => 'v2',
			'is_bundle_parent' => $is_parent,
			'is_bundle_child'  => $is_child,
			'bundle_id'        => $cart_item['revx_bundle_id'] ?? '',
			'bundled_items'    => $cart_item['revx_bundled_items'] ?? array(),
			'bundled_by'       => $cart_item['revx_bundled_by'] ?? '',
		);
		if ( $is_parent ) {
			$bundle_data = \Revenue\Revenue_Bundle_Discount::instance()->get_cart_item_endpoint_data( $cart_item );
			$data        = array_merge( $data, $bundle_data );
		}
		return $data;
	}

	public function register_store_api_cart_item_schema() {
		return array(
			'runtime'             => array( 'type' => 'string', 'context' => array( 'view', 'edit' ) ),
			'is_bundle_parent'    => array( 'type' => 'boolean', 'context' => array( 'view', 'edit' ) ),
			'is_bundle_child'     => array( 'type' => 'boolean', 'context' => array( 'view', 'edit' ) ),
			'bundle_id'           => array( 'type' => 'string', 'context' => array( 'view', 'edit' ) ),
			'bundled_items'       => array( 'type' => 'array', 'context' => array( 'view', 'edit' ) ),
			'bundled_by'          => array( 'type' => 'string', 'context' => array( 'view', 'edit' ) ),
			'line_total_price'    => array( 'type' => 'number', 'context' => array( 'view', 'edit' ) ),
			'line_subtotal_price' => array( 'type' => 'number', 'context' => array( 'view', 'edit' ) ),
		);
	}
}
