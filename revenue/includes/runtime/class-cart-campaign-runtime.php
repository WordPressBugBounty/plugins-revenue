<?php
/**
 * Cart campaign runtime.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Runtime;

use Revenue\Includes\Campaigns\Campaign_Handler_Manager;
use Revenue\Includes\Campaigns\Campaign_Runnable;
use Revenue\Includes\Extensions\Extensions;
use Revenue\Includes\Services\Campaign_Service;
use Revenue\Includes\Traits\SingletonTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Owns cart campaign attribution, mutation, and cart item display hooks.
 */
class Cart_Campaign_Runtime {
	use SingletonTrait;

	/**
	 * Prevent nested totals calculations from restarting cleanup.
	 *
	 * @var bool
	 */
	private $cleaning_unavailable_items = false;

	/**
	 * Register WooCommerce cart lifecycle hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'shipping_packages' ), PHP_INT_MAX );
		add_action( 'revenue_item_added_to_cart', array( $this, 'after_add_to_cart' ), 10, 3 );
		add_action( 'woocommerce_remove_cart_item', array( $this, 'after_remove_cart_item' ), 10, 2 );
		add_action( 'woocommerce_cart_item_restored', array( $this, 'after_cart_item_restored' ), 10, 2 );
		add_action( 'woocommerce_cart_emptied', array( $this, 'after_cart_emptied' ) );
		add_action( 'woocommerce_add_to_cart', array( $this, 'woocommerce_after_add_to_cart' ), 10, 6 );

		add_action(
			'woocommerce_cart_loaded_from_session',
			array( $this, 'refresh_cart_availability' ),
			100
		);

		add_action(
			'woocommerce_before_calculate_totals',
			array( $this, 'remove_unavailable_cart_items' ),
			1
		);

		add_action(
			'woocommerce_check_cart_items',
			array( $this, 'check_cart_availability' ),
			0
		);

		add_action(
			'woocommerce_cart_item_restored',
			array( $this, 'remove_unavailable_restored_item' ),
			1,
			2
		);

		add_filter(
			'woocommerce_coupon_is_valid',
			array( $this, 'validate_campaign_coupon' ),
			9999,
			3
		);

		add_action( 'woocommerce_before_calculate_totals', array( $this, 'execute_cart_pipeline' ) );
		add_action( 'woocommerce_check_cart_items', array( $this, 'woocommerce_check_cart_items' ) );
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'execute_fee_pipeline' ), 99 );

		add_action( 'woocommerce_cart_item_remove_link', array( $this, 'woocommerce_cart_item_remove_link' ), 10, 2 );
		add_action( 'woocommerce_cart_item_quantity', array( $this, 'woocommerce_cart_item_quantity' ), 10, 2 );
		add_action( 'woocommerce_cart_item_class', array( $this, 'woocommerce_cart_item_class' ), 10, 2 );
		add_action( 'woocommerce_cart_item_subtotal', array( $this, 'woocommerce_cart_item_subtotal' ), 10, 2 );
		add_action( 'woocommerce_cart_item_price', array( $this, 'woocommerce_cart_item_price' ), 10, 2 );
		add_action( 'woocommerce_get_item_data', array( $this, 'woocommerce_get_item_data' ), 10, 2 );
		add_action( 'woocommerce_cart_item_name', array( $this, 'woocommerce_cart_item_name' ), 10, 2 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( $this, 'woocommerce_after_cart_item_quantity_update' ), 10, 4 );
		add_filter( 'woocommerce_store_api_product_quantity_minimum', array( $this, 'woocommerce_store_api_product_quantity_minimum' ), 10, 3 );
		add_filter( 'woocommerce_store_api_product_quantity_maximum', array( $this, 'woocommerce_store_api_product_quantity_maximum' ), 10, 3 );
		add_filter( 'woocommerce_add_to_cart_fragments', array( $this, 'cart_fragment' ) );

		// Needs every campaign type registered, extensions' included.
		if ( did_action( 'revenue_extensions_registered' ) ) {
			$this->register_campaign_cart_item_attribution();
		} else {
			add_action( 'revenue_extensions_registered', array( $this, 'register_campaign_cart_item_attribution' ) );
		}

		if ( did_action( 'revenue_extensions_registered' ) ) {
			$this->register_cart_effects();
		} else {
			add_action( 'revenue_extensions_registered', array( $this, 'register_cart_effects' ) );
		}
	}

	/** Include available capabilities in WooCommerce's persisted shipping-rate cache key. */
	public function shipping_packages( array $packages ): array {
		$signature = Extensions::runtime_signature();
		foreach ( $packages as &$package ) {
			$package['revenue_runtime_signature'] = $signature;
		}
		unset( $package );
		return $packages;
	}

	public function refresh_cart_availability( $cart ): void {
		if (
			! $cart
			|| ! did_action( 'revenue_extensions_registered' )
		) {
			return;
		}

		$this->remove_unavailable_cart_items( $cart );
		$cart->calculate_totals();
	}

	public function remove_unavailable_cart_items( $cart ): void {
		if (
			! $cart
			|| $this->cleaning_unavailable_items
			|| ! did_action( 'revenue_extensions_registered' )
		) {
			return;
		}

		$this->cleaning_unavailable_items = true;
		$removed                          = array();

		try {
			foreach ( $cart->get_cart() as $key => $item ) {
				// An existing parent/child removal callback may remove another row.
				if ( ! isset( $cart->cart_contents[ $key ] ) ) {
					continue;
				}

				$id = Campaign_Runnable::cart_campaign_id( $item );

				if ( $id && ! Campaign_Runnable::is_id_eligible( $id ) ) {
					$removed[ $id ] = true;
					$cart->remove_cart_item( $key );
					continue;
				}

				// Native BXGY trigger products are ordinary shopper products.
				$bxgy_id = (int) (
					$item['revx_native_bxgy']['campaign_id'] ?? 0
				);

				if (
					$bxgy_id
					&& ! Campaign_Runnable::is_id_eligible( $bxgy_id )
				) {
					$removed[ $bxgy_id ] = true;

					foreach (
						array(
							'revx_native_bxgy',
							'revx_bxgy_items',
							'revx_required_qty',
							'rev_is_free_shipping',
						) as $field
					) {
						unset( $cart->cart_contents[ $key ][ $field ] );
					}
				}

				foreach (
					array( 'stock_scarcity', 'countdown_timer' )
					as $type
				) {
					$attached = (int) (
						$item[ 'revx_campaign_id_' . $type ] ?? 0
					);

					if (
						$attached
						&& ! Campaign_Runnable::is_id_eligible( $attached )
					) {
						unset(
							$cart->cart_contents[ $key ][ 'revx_campaign_id_' . $type ],
							$cart->cart_contents[ $key ][ 'revx_campaign_type_' . $type ]
						);
					}
				}

				$next = (int) ( $item['_revx_campaign_next_id'] ?? 0 );

				if (
					$next
					&& ! Campaign_Runnable::is_id_eligible( $next )
				) {
					unset(
						$cart->cart_contents[ $key ]['_revx_campaign_next_id'],
						$cart->cart_contents[ $key ]['_revx_campaign_next_type']
					);
				}
			}

			foreach ( $cart->get_applied_coupons() as $code ) {
				$coupon = new \WC_Coupon( $code );

				if ( ! $this->campaign_coupon_is_available( $coupon ) ) {
					$cart->remove_coupon( $code );
				}
			}

			if (
				$removed
				&& function_exists( 'WC' )
				&& WC()->session
			) {
				$data = WC()->session->get( 'revenue_cart_data' ) ?: array();

				foreach ( array_keys( $removed ) as $id ) {
					unset( $data[ $id ] );
				}

				WC()->session->set( 'revenue_cart_data', $data );
			}
		} finally {
			$this->cleaning_unavailable_items = false;
		}
	}

	public function check_cart_availability(): void {
		if ( function_exists( 'WC' ) && WC()->cart ) {
			$this->remove_unavailable_cart_items( WC()->cart );
		}
	}

	public function remove_unavailable_restored_item( $key, $cart ): void {
		$this->remove_unavailable_cart_items( $cart );
	}

	private function campaign_coupon_is_available( $coupon ): bool {
		if (
			'yes' !== get_post_meta(
				$coupon->get_id(),
				'_revx_next_order_coupon_enable',
				true
			)
		) {
			return true;
		}

		$key  = '_revx_next_order_campaign_id_' . $coupon->get_id();
		$user = get_current_user_id();
		$id   = $user ? (int) get_user_meta( $user, $key, true ) : 0;

		if ( ! $id && function_exists( 'WC' ) && WC()->session ) {
			$id = (int) WC()->session->get( $key );
		}

		if ( ! $id ) {
			return false;
		}

		$campaign = Campaign_Runnable::get_stored_campaign( $id );

		// Preserve earned coupons' existing expiry and validity rules.
		return null === $campaign
			|| Campaign_Runnable::is_runnable( $campaign );
	}

	public function validate_campaign_coupon( $valid, $coupon, $discounter ) {
		return $this->campaign_coupon_is_available( $coupon )
			? $valid
			: false;
	}

	public function register_cart_effects(): void {
		foreach ( Extensions::registry( 'cart_effects' )->all() as $effect ) {
			add_filter( $effect->hook(), array( $effect, 'apply' ), 10, $effect->accepted_args() );
		}
	}

	public function execute_cart_pipeline( $cart ): void {
		foreach ( $this->get_active_campaign_ids_from_cart( $cart ) as $campaign_id ) {
			$campaign = Campaign_Service::instance()->get_campaign_data( $campaign_id );
			if ( ! $campaign || ! Campaign_Service::instance()->is_campaign_eligible( $campaign ) ) {
				continue;
			}

			$handler = Campaign_Handler_Manager::resolve_handler( $campaign['campaign_type'] );
			if ( $handler ) {
				$handler->apply_cart_rules( $cart, $campaign );
			}
		}
	}

	public function execute_fee_pipeline( $cart ): void {
		foreach ( $this->get_active_campaign_ids_from_cart( $cart ) as $campaign_id ) {
			$campaign = Campaign_Service::instance()->get_campaign_data( $campaign_id );
			if ( ! $campaign || ! Campaign_Service::instance()->is_campaign_eligible( $campaign ) ) {
				continue;
			}

			$handler = Campaign_Handler_Manager::resolve_handler( $campaign['campaign_type'] );
			if ( $handler ) {
				$handler->apply_fee_rules( $cart, $campaign );
			}
		}
	}

	public function cart_fragment( $fragment ) {
		if ( ! WC()->cart ) {
			return $fragment;
		}
		WC()->cart->calculate_totals();
		$fragment['subtotal'] = WC()->cart->display_prices_including_tax() ? ( WC()->cart->get_subtotal() + WC()->cart->get_subtotal_tax() ) : WC()->cart->get_subtotal();
		$fragment['total']    = WC()->cart->display_prices_including_tax() ? ( WC()->cart->get_cart_contents_total() + WC()->cart->get_cart_contents_tax() ) : WC()->cart->get_cart_contents_total();
		return $fragment;
	}

	public function woocommerce_check_cart_items(): void {
		$cart_hash = sanitize_text_field( wp_unslash( $_COOKIE['woocommerce_cart_hash'] ?? '' ) );
		if ( $cart_hash !== sanitize_text_field( wp_unslash( $_COOKIE['revenue_cart_checked_hash'] ?? '' ) ) ) {
			do_action( 'revenue_check_cart_items', WC()->cart );
			if ( ! headers_sent() ) {
				setcookie( 'revenue_cart_checked_hash', $cart_hash, time() + ( 86400 * 30 ), '/' );
			}
		}
	}

	public function after_add_to_cart( $key, $product_id, $campaign_id ): void {
		if ( ! Campaign_Runnable::is_id_eligible( (int) $campaign_id ) ) {
			return;
		}

		$cart_data = WC()->session->get( 'revenue_cart_data' ) ?: array();
		if ( ! isset( $cart_data[ $campaign_id ][ $product_id ] ) ) {
			$cart_data[ $campaign_id ][ $product_id ] = $key;
			WC()->session->set( 'revenue_cart_data', $cart_data );
		}
	}

	public function after_remove_cart_item( $key, $cart ): void {
		$cart_item = $cart->removed_cart_contents[ $key ] ?? null;
		if ( $cart_item && isset( $cart_item['revx_campaign_id'] ) ) {
			$cart_data = WC()->session->get( 'revenue_cart_data' ) ?: array();
			unset( $cart_data[ $cart_item['revx_campaign_id'] ][ $cart_item['product_id'] ] );
			WC()->session->set( 'revenue_cart_data', $cart_data );
			if (
			\Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_native_v3_cart_item( $cart_item )
			&& Campaign_Runnable::is_cart_item_eligible( $cart_item )
			) {
				do_action( "revenue_campaign_{$cart_item['revx_campaign_type']}_remove_cart_item", $key, $cart_item, $cart_item['revx_campaign_id'] );
			}
		}
	}

	public function after_cart_item_restored( $key, $cart ): void {
		$cart_item = $cart->cart_contents[ $key ] ?? null;
		if (
			$cart_item
			&& isset( $cart_item['revx_campaign_id'] )
			&& \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_native_v3_cart_item( $cart_item )
			&& Campaign_Runnable::is_cart_item_eligible( $cart_item )
		) {
			$this->after_add_to_cart( $key, $cart_item['product_id'], $cart_item['revx_campaign_id'] );
			do_action( "revenue_campaign_{$cart_item['revx_campaign_type']}_restore_cart_item", $key, $cart_item, $cart_item['revx_campaign_id'] );
		}
	}

	public function after_cart_emptied(): void {
		WC()->session->set( 'revenue_cart_data', null );
	}

	public function woocommerce_after_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data ): void {
		// Legacy V2 items are handled by Legacy_V2_Runtime::on_woocommerce_add_to_cart(), which fires the same
		// `revenue_campaign_{type}_added_to_cart` action. Firing it here too would run V2 listeners twice
		// (e.g. a V2 bundle would get its children added twice and be charged double).
		$cart_item = ( function_exists( 'WC' ) && WC()->cart ) ? WC()->cart->get_cart_item( $cart_item_key ) : null;
		if ( \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_cart_item( $cart_item ? $cart_item : (array) $cart_item_data ) ) {
			return;
		}

		if (
			did_action( 'woocommerce_cart_loaded_from_session' )
			&& isset( $cart_item_data['revx_campaign_type'] )
			&& Campaign_Runnable::is_cart_item_eligible( $cart_item_data )
		) {
			do_action( "revenue_campaign_{$cart_item_data['revx_campaign_type']}_added_to_cart", $cart_item_key, $cart_item_data, $product_id, $quantity );
		}
	}

	public function woocommerce_cart_item_remove_link( $link, $cart_item_key ) {
		$item = WC()->cart->cart_contents[ $cart_item_key ] ?? null;
		if (
			! $item
			|| ! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_native_v3_cart_item( $item )
			|| ! Campaign_Runnable::is_cart_item_eligible( $item )
		) {
			return $link;
		}
		return isset( $item['revx_campaign_type'] ) ? apply_filters( "revenue_campaign_{$item['revx_campaign_type']}_cart_item_remove_link", $link, $item, $item['revx_campaign_id'] ) : $link;
	}

	public function woocommerce_cart_item_quantity( $quantity, $cart_item_key ) {
		$item = WC()->cart->cart_contents[ $cart_item_key ] ?? null;
		if (
			! $item
			|| ! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_native_v3_cart_item( $item )
			|| ! Campaign_Runnable::is_cart_item_eligible( $item )
		) {
			return $quantity;
		}
		return isset( $item['revx_campaign_type'] ) ? apply_filters( "revenue_campaign_{$item['revx_campaign_type']}_cart_item_quantity", $quantity, $item, $item['revx_campaign_id'] ) : $quantity;
	}

	public function woocommerce_cart_item_class( $classname, $cart_item ) {
		if (
			! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_native_v3_cart_item( $cart_item )
			|| ! Campaign_Runnable::is_cart_item_eligible( $cart_item )
		) {
			return $classname;
		}
		return isset( $cart_item['revx_campaign_type'] ) ? apply_filters( "revenue_campaign_{$cart_item['revx_campaign_type']}_cart_item_class", $classname, $cart_item, $cart_item['revx_campaign_id'] ) : $classname;
	}

	public function woocommerce_cart_item_subtotal( $subtotal, $cart_item ) {
		if (
			! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_native_v3_cart_item( $cart_item )
			|| ! Campaign_Runnable::is_cart_item_eligible( $cart_item )
		) {
			return $subtotal;
		}
		return isset( $cart_item['revx_campaign_type'] ) ? apply_filters( "revenue_campaign_{$cart_item['revx_campaign_type']}_cart_item_subtotal", $subtotal, $cart_item, $cart_item['revx_campaign_id'] ) : $subtotal;
	}

	public function woocommerce_cart_item_name( $item_name, $cart_item ) {
		if (
			! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_native_v3_cart_item( $cart_item )
			|| ! Campaign_Runnable::is_cart_item_eligible( $cart_item )
		) {
			return $item_name;
		}

		if ( isset( $cart_item['revx_campaign_type'] ) ) {
			$item_name = apply_filters( "revenue_campaign_{$cart_item['revx_campaign_type']}_cart_item_name", $item_name, $cart_item, $cart_item['revx_campaign_id'] );
		}

		$product       = $cart_item['data'] ?? null;
		$has_permalink = $product && method_exists( $product, 'is_visible' ) && $product->is_visible();
		if ( $has_permalink && false === strpos( $item_name, '<a' ) ) {
			return $item_name;
		}

		$product_id = ! empty( $cart_item['variation_id'] ) ? (int) $cart_item['variation_id'] : (int) $cart_item['product_id'];
		if ( $product_id ) {
			foreach ( array( 'cart_item_name', 'after_cart_item_name' ) as $position ) {
				$revenue_cart_campaign_runtime_buffer_level = ob_get_level();
				ob_start();
				try {
					Frontend_Runtime::instance()->render_position( 'cart_page', $position, $product_id, 'inpage' );
					if ( ob_get_level() <= $revenue_cart_campaign_runtime_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
						throw new \RuntimeException( 'Could not close the campaign output buffer.' );
					}
					$html = ob_get_clean();
				} finally {
					while ( ob_get_level() > $revenue_cart_campaign_runtime_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
						ob_end_clean();
					}
				}
				if ( ! empty( $html ) ) {
					$item_name .= $html;
				}
			}
		}

		return $item_name;
	}

	public function woocommerce_cart_item_price( $price, $cart_item ) {
		if (
			! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_native_v3_cart_item( $cart_item )
			|| ! Campaign_Runnable::is_cart_item_eligible( $cart_item )
		) {
			return $price;
		}

		if ( isset( $cart_item['revx_campaign_type'] ) ) {
			$price = apply_filters( "revenue_campaign_{$cart_item['revx_campaign_type']}_cart_item_price", $price, $cart_item, $cart_item['revx_campaign_id'] );
		}

		$product_id = ! empty( $cart_item['variation_id'] ) ? (int) $cart_item['variation_id'] : (int) $cart_item['product_id'];
		if ( $product_id ) {
			foreach ( array( 'cart_item_price' ) as $position ) {
				$revenue_cart_campaign_runtime_buffer_level = ob_get_level();
				ob_start();
				try {
					Frontend_Runtime::instance()->render_position( 'cart_page', $position, $product_id, 'inpage' );
					if ( ob_get_level() <= $revenue_cart_campaign_runtime_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
						throw new \RuntimeException( 'Could not close the campaign output buffer.' );
					}
					$html = ob_get_clean();
				} finally {
					while ( ob_get_level() > $revenue_cart_campaign_runtime_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
						ob_end_clean();
					}
				}
				if ( ! empty( $html ) ) {
					$price .= $html;
				}
			}
		}

		return $price;
	}

	public function woocommerce_get_item_data( $data, $cart_item ) {
		if (
			! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_native_v3_cart_item( $cart_item )
			|| ! Campaign_Runnable::is_cart_item_eligible( $cart_item )
		) {
			return $data;
		}
		return isset( $cart_item['revx_campaign_type'] ) ? apply_filters( "revenue_campaign_{$cart_item['revx_campaign_type']}_cart_item_data", $data, $cart_item, $cart_item['revx_campaign_id'] ) : $data;
	}

	public function woocommerce_store_api_product_quantity_minimum( $value, $product, $cart_item ) {
		return $this->filter_store_api_product_quantity( $value, $cart_item, 'minimum' );
	}

	public function woocommerce_store_api_product_quantity_maximum( $value, $product, $cart_item ) {
		return $this->filter_store_api_product_quantity( $value, $cart_item, 'maximum' );
	}

	/**
	 * Handle cart item quantity updates for campaign items.
	 *
	 * @param string   $cart_item_key Cart item key.
	 * @param int      $quantity New quantity.
	 * @param int      $old_quantity Previous quantity.
	 * @param \WC_Cart $cart Cart instance.
	 * @return void
	 */
	public function woocommerce_after_cart_item_quantity_update( $cart_item_key, $quantity, $old_quantity, $cart ): void {
		if ( ! $cart || ! isset( $cart->cart_contents[ $cart_item_key ] ) ) {
			return;
		}

		$cart_item = $cart->cart_contents[ $cart_item_key ];
		if (
			! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_native_v3_cart_item( $cart_item )
			|| ! Campaign_Runnable::is_cart_item_eligible( $cart_item )
		) {
			return;
		}

		if ( ! isset( $cart_item['revx_campaign_type'], $cart_item['revx_campaign_id'] ) ) {
			return;
		}

		do_action(
			'revenue_campaign_' . $cart_item['revx_campaign_type'] . '_after_cart_item_quantity_update',
			$cart_item_key,
			(int) $quantity,
			(int) $old_quantity,
			$cart_item,
			$cart
		);
	}

	private function get_active_campaign_ids_from_cart( $cart ): array {
		$active_campaign_ids = array();
		if ( ! $cart || ! is_callable( array( $cart, 'get_cart' ) ) ) {
			return array();
		}

		foreach ( $cart->get_cart() as $cart_item ) {
			if ( isset( $cart_item['revx_campaign_id'] ) ) {
				$campaign_id = (int) $cart_item['revx_campaign_id'];
				if (
					! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_native_v3_cart_item( $cart_item )
					|| ! Campaign_Runnable::is_cart_item_eligible( $cart_item )
				) {
					continue;
				}
				$active_campaign_ids[ $campaign_id ] = true;
			}
		}

		return array_keys( $active_campaign_ids );
	}

	private function filter_store_api_product_quantity( $value, $cart_item, string $limit_type ) {
		if (
			! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_native_v3_cart_item( $cart_item )
			|| ! Campaign_Runnable::is_cart_item_eligible( $cart_item )
		) {
			return $value;
		}
		if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$campaign_id   = $cart_item['revx_campaign_id'];
			$campaign_type = $cart_item['revx_campaign_type'];
			$value         = apply_filters( "revenue_campaign_{$campaign_type}_store_api_product_quantity_{$limit_type}", $value, $cart_item, $campaign_id );
		}
		return $value;
	}

	public function register_campaign_cart_item_attribution(): void {
		$active_types = Campaign_Service::instance()->get_active_campaign_types();
		foreach ( $active_types as $campaign_type ) {
			$handler = Campaign_Handler_Manager::resolve_handler( $campaign_type );
			if ( $handler && method_exists( $handler, 'wsx_store_campaign_data_for_cart' ) ) {
				add_filter( 'woocommerce_add_cart_item_data', array( $handler, 'wsx_store_campaign_data_for_cart' ), 10, 2 );
			}
		}
	}
}
