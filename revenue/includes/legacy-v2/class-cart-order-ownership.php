<?php
/**
 * Cart & Order Ownership Handler for Legacy V2 vs Native V3.
 *
 * @package Revenue\Includes\Legacy_V2
 */

namespace Revenue\Includes\Legacy_V2;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Legacy_V2_Cart_Order_Ownership {

	/**
	 * Register hooks for cart and order item ownership persistence.
	 */
	public static function init() {
		// Ensure cart item data includes _revenue_runtime
		add_filter( 'woocommerce_add_cart_item_data', array( __CLASS__, 'tag_cart_item_ownership' ), 20, 3 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'persist_order_item_ownership' ), 20, 4 );
	}

	/**
	 * Tag cart item with explicit runtime ownership metadata.
	 *
	 * @param array $cart_item_data Cart item metadata.
	 * @param int   $product_id Product ID.
	 * @param int   $variation_id Variation ID.
	 * @return array
	 */
	public static function tag_cart_item_ownership( $cart_item_data, $product_id, $variation_id ) {
		$campaign_id = 0;
		if ( ! empty( $cart_item_data['revx_campaign_id'] ) ) {
			$campaign_id = (int) $cart_item_data['revx_campaign_id'];
		} elseif ( ! empty( $cart_item_data['revenue_campaign_id'] ) ) {
			$campaign_id = (int) $cart_item_data['revenue_campaign_id'];
		} elseif ( ! empty( $cart_item_data['_revenue_campaign_id'] ) ) {
			$campaign_id = (int) $cart_item_data['_revenue_campaign_id'];
		}

		if ( $campaign_id > 0 ) {
			$runtime                                = Legacy_V2_Router::get_runtime_for_campaign_id( $campaign_id );
			$cart_item_data['_revenue_runtime']     = $runtime;
			$cart_item_data['_revenue_campaign_id'] = $campaign_id;
		}

		return $cart_item_data;
	}

	/**
	 * Persist ownership metadata to WooCommerce order item meta.
	 *
	 * @param \WC_Order_Item_Product $item Order item.
	 * @param string                 $cart_item_key Cart item key.
	 * @param array                  $values Cart item values.
	 * @param \WC_Order              $order Order object.
	 */
	public static function persist_order_item_ownership( $item, $cart_item_key, $values, $order ) {
		$runtime = Legacy_V2_Router::get_cart_item_runtime( $values );
		if ( 'v2' === $runtime || 'v3' === $runtime ) {
			$item->add_meta_data( '_revenue_runtime', $runtime, true );
		}

		$campaign_id = $values['_revenue_campaign_id'] ?? $values['revx_campaign_id'] ?? 0;
		if ( $campaign_id ) {
			$item->add_meta_data( '_revenue_campaign_id', (int) $campaign_id, true );
		}
	}
}
