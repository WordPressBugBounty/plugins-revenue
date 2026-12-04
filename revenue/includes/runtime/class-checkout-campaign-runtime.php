<?php
/**
 * Checkout campaign runtime.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Runtime;

use Revenue\Includes\Traits\SingletonTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Owns checkout and order attribution hooks.
 */
class Checkout_Campaign_Runtime {
	use SingletonTrait;

	/**
	 * Register WooCommerce checkout lifecycle hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'woocommerce_checkout_create_order_line_item' ), 10, 4 );
		add_action( 'woocommerce_hidden_order_itemmeta', array( $this, 'woocommerce_hidden_order_itemmeta' ) );

		add_action( 'woocommerce_checkout_order_processed', array( $this, 'execute_checkout_pipeline' ), 20 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'execute_checkout_pipeline' ), 20 );
	}

	public function woocommerce_checkout_create_order_line_item( $item, $cart_item_key, $cart_item, $order ): void {
		if ( ! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_native_v3_cart_item( $cart_item ) ) {
			return;
		}

		if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$campaign_id   = $cart_item['revx_campaign_id'];
			$campaign_type = $cart_item['revx_campaign_type'];

			$item->add_meta_data( '_revenue_runtime', 'v3', true );
			$item->add_meta_data( '_revenue_campaign_id', $campaign_id, true );
			$item->add_meta_data( '_revx_campaign_id', $campaign_id, true );
			$item->add_meta_data( '_revx_campaign_type', $campaign_type, true );
			do_action( "revenue_campaign_{$campaign_type}_create_order_line_item", $item, $cart_item_key, $cart_item, $campaign_id, $order );
		}
	}

	public function woocommerce_hidden_order_itemmeta( $hidden_meta ) {
		$hidden_meta[] = '_revenue_runtime';
		$hidden_meta[] = '_revenue_campaign_id';
		$hidden_meta[] = '_revx_campaign_id';
		$hidden_meta[] = '_revx_campaign_type';
		$hidden_meta[] = '_revx_bundle_id';
		$hidden_meta[] = '_revx_bundle_type';
		$hidden_meta[] = '_revx_bundle_item_type';
		$hidden_meta[] = '_revx_bundle_data';
		$hidden_meta[] = '_revx_cart_key';
		$hidden_meta[] = 'revx_bundle_id';
		$hidden_meta[] = 'revx_bundle_type';
		$hidden_meta[] = 'revx_bundle_item_type';
		$hidden_meta[] = 'revx_bundle_data';
		$hidden_meta[] = 'revx_cart_key';
		return apply_filters( 'revenue_hidden_order_item_meta', $hidden_meta );
	}

	public function woocommerce_checkout_create_order( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$data = array();
		foreach ( $order->get_items() as $item ) {
			if ( 'v3' !== \Revenue\Includes\Legacy_V2\Legacy_V2_Router::get_order_item_runtime( $item ) ) {
				continue;
			}
			$campaign_id = $item->get_meta( '_revenue_campaign_id' ) ?: $item->get_meta( '_revx_campaign_id' );
			if ( $campaign_id ) {
				$order->update_meta_data( '_revx_campaign_id', $campaign_id );
				$data[] = array( 'item_id' => $item->get_product_id(), 'campaign_id' => $campaign_id );
			}
		}

		if ( ! empty( $data ) ) {
			$order->save();
			do_action( 'revenue_campaign_order_created', $data, $order );
		}
	}

	public function execute_checkout_pipeline( $order_id = 0 ): void {
		$order = $order_id instanceof \WC_Order ? $order_id : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$attribution_data = array();

		foreach ( $order->get_items() as $item ) {
			if ( 'v3' !== \Revenue\Includes\Legacy_V2\Legacy_V2_Router::get_order_item_runtime( $item ) ) {
				continue;
			}

			$campaign_id   = $item->get_meta( '_revenue_campaign_id' ) ?: $item->get_meta( '_revx_campaign_id' );
			$campaign_type = $item->get_meta( '_revx_campaign_type' );

			if ( ! $campaign_id || ! $campaign_type ) {
				continue;
			}

			if ( ! $order->get_meta( '_revx_campaign_id' ) ) {
				$order->update_meta_data( '_revx_campaign_id', $campaign_id );
			}

			$attribution_data[] = array(
				'item_id'       => $item->get_product_id(),
				'campaign_id'   => $campaign_id,
				'campaign_type' => $campaign_type,
			);
		}

		if ( ! empty( $attribution_data ) ) {
			$order->save();
			do_action( 'revenue_campaign_order_created', $attribution_data, $order );
		}
	}
}
