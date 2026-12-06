<?php
/**
 * Buy X Get Y Campaign
 *
 * @package Revenue
 */

namespace Revenue;

defined( 'ABSPATH' ) || exit;

/**
 * WowRevenue Campaign: Buy X Get Y
 *
 * @hooked on init
 */
class Revenue_Buy_X_Get_Y {

	use SingletonTrait;

	/**
	 * Stores the campaigns to be rendered on the page.
	 *
	 * @var array|null $campaigns Campaign data keyed by view type, or null.
	 */
	public $campaigns = array();

	/**
	 * Keeps track of the current position for rendering in-page campaigns.
	 *
	 * @var string $current_position Empty when no position is set.
	 */
	public $current_position = '';

	/**
	 * Defines the type of campaign being handled.
	 *
	 * @var string $campaign_type Defaults to 'bundle_discount'.
	 */
	public $campaign_type = 'buy_x_get_y';

	/**
	 * Tracks whether cart items are being removed to prevent infinite recursion.
	 *
	 * @var bool $is_removing_cart_items True while removing items.
	 */
	protected $is_removing_cart_items = false;



	/**
	 * Initializes actions and filters for the Buy X Get Y campaign.
	 *
	 * @return void
	 */
	public function init() {
		// Set Discounted Price on Cart Before Calculate Totals.
		add_action( "revenue_legacy_campaign_{$this->campaign_type}_before_calculate_cart_totals", array( $this, 'set_price_on_cart' ), 10, 2 );
		add_action( "revenue_legacy_campaign_{$this->campaign_type}_added_to_cart", array( $this, 'after_trigger_product_added_to_cart' ), 10, 4 );
		add_action( "revenue_legacy_campaign_{$this->campaign_type}_remove_cart_item", array( $this, 'remove_cart_item' ), 10, 3 );

		add_filter( "revenue_legacy_campaign_{$this->campaign_type}_cart_item_price", array( $this, 'cart_item_price' ), 9999, 2 );
		add_filter( "revenue_legacy_campaign_{$this->campaign_type}_cart_item_subtotal", array( $this, 'cart_item_subtotal' ), 10, 2 );
		add_filter( "revenue_legacy_campaign_{$this->campaign_type}_cart_item_quantity", array( $this, 'set_cart_item_quantity' ), 10, 2 );
		add_filter( "revenue_legacy_campaign_{$this->campaign_type}_store_api_product_quantity_minimum", array( $this, 'set_cart_item_quantity' ), 10, 2 );
		add_filter( "revenue_legacy_campaign_{$this->campaign_type}_store_api_product_quantity_maximum", array( $this, 'set_cart_item_quantity' ), 10, 2 );
	}

	/**
	 * Adds a bundled product to the cart without updating session, recalculating totals or recursing
	 * into 'woocommerce_add_to_cart' (see https://core.trac.wordpress.org/ticket/17817).
	 *
	 * @param  mixed $product Product Object.
	 * @param  int   $quantity Quantity.
	 * @param  int   $variation_id Variation ID.
	 * @param  array $variation Variation Array.
	 * @param  array $cart_item_data Cart item Data.
	 * @return boolean
	 */
	private function add_to_cart( $product, $quantity = 1, $variation_id = '', $variation = array(), $cart_item_data = array() ) {

		if ( $quantity <= 0 ) {
			return false;
		}

		// Get the product / ID.
		if ( is_a( $product, 'WC_Product' ) ) {

			$product_id   = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
			$variation_id = $product->is_type( 'variation' ) ? $product->get_id() : $variation_id;
			$product_data = $product->is_type( 'variation' ) ? $product : wc_get_product( $variation_id ? $variation_id : $product_id );
		} else {

			$product_id   = absint( $product );
			$product_data = wc_get_product( $product_id );

			if ( $product_data->is_type( 'variation' ) ) {
				$product_id   = $product_data->get_parent_id();
				$variation_id = $product_data->get_id();
			} else {
				$product_data = wc_get_product( $variation_id ? $variation_id : $product_id );
			}
		}

		if ( ! $product_data ) {
			return false;
		}

		// Load cart item data when adding to cart.
		$cart_item_data = (array) apply_filters( 'woocommerce_add_cart_item_data', $cart_item_data, $product_id, $variation_id, $quantity ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core WooCommerce hook, intentionally unprefixed.

		// Generate a ID based on product ID, variation ID, variation data, and other cart item data.
		$cart_id = WC()->cart->generate_cart_id( $product_id, $variation_id, $variation, $cart_item_data );

		// See if this product and its options is already in the cart.
		$cart_item_key = WC()->cart->find_product_in_cart( $cart_id );

		// If cart_item_key is set, the item is already in the cart and its quantity will be handled by 'update_quantity_in_cart()'.
		if ( ! $cart_item_key ) {
			// if product is not in cart set cart_item_key.
			$cart_item_key = $cart_id;
		} else {
			// if product is in cart  update the quantity to = reqruied_qyt + current_qty.
			$current_qty = WC()->cart->cart_contents[ $cart_item_key ]['quantity'];
			$quantity    = $this->set_cart_item_quantity( $current_qty + $quantity, $cart_item_data );
		}
		// Add item after merging with $cart_item_data - allow plugins and 'add_cart_item_filter()' to modify cart item.
		$cart_item_data = array_merge(
			$cart_item_data,
			array(
				'key'          => $cart_item_key,
				'product_id'   => absint( $product_id ),
				'variation_id' => absint( $variation_id ),
				'variation'    => $variation,
				'quantity'     => $quantity,
				'data'         => $product_data,
			)
		);

		WC()->cart->cart_contents[ $cart_item_key ] = apply_filters(
			'woocommerce_add_cart_item', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.
			$cart_item_data,
			$cart_item_key
		);

		/**
		 * 'revenue_bundled_add_to_cart' action.
		 *
		 * @see 'woocommerce_add_to_cart' action.
		 *
		 * @param  string  $cart_item_key
		 * @param  mixed   $bundled_product_id
		 * @param  int     $quantity
		 * @param  mixed   $variation_id
		 * @param  array   $variation_data
		 * @param  array   $cart_item_data
		 * @param  mixed   $bundle_id
		 */
		do_action( 'revenue_bundled_add_to_cart', $cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data, $cart_item_data['revx_campaign_id'] );

		return $cart_item_key;
	}

	/**
	 * Remove a cart item from the cart when the "Buy X Get Y" trigger item is removed.
	 *
	 * @param string $cart_item_key The cart item key.
	 * @param array  $cart_item The cart item data.
	 * @param int    $campaign_id The campaign ID.
	 *
	 * @return void
	 */
	public function remove_cart_item( $cart_item_key, $cart_item, $campaign_id ) {

		if ( ! isset( $cart_item['revx_bxgy_all_triggers_key'], $cart_item['revx_bxgy_items'] ) ) {
			return;
		}

		$trigger_keys = (array) $cart_item['revx_bxgy_all_triggers_key'];
		$item_keys    = (array) $cart_item['revx_bxgy_items'];

		if ( empty( $trigger_keys ) && empty( $item_keys ) ) {
			return;
		}

		// Prevent recursion.
		if ( $this->is_removing_cart_items ) {
			return;
		}
		$this->is_removing_cart_items = true;

		remove_action( 'revenue_legacy_campaign_' . $this->campaign_type . '_remove_cart_item', array( $this, 'remove_cart_item' ), 10 );

		$cart_contents  = WC()->cart->cart_contents;
		$keys_to_remove = array_merge( $trigger_keys, $item_keys );

		// Only remove keys that exist in the cart.
		foreach ( $keys_to_remove as $key ) {
			if ( isset( $cart_contents[ $key ] ) ) {
				// unset over remove_cart_item function
				// to prevent infinite recursion
				// and to avoid action calls on removed items.
				unset( WC()->cart->cart_contents[ $key ] );
			}
		}

		// Recalculate totals and refresh cart once
		// manually set session as we used unset to remove items from cart.
		WC()->cart->set_session();
		WC()->cart->calculate_totals();

		add_action( 'revenue_legacy_campaign_' . $this->campaign_type . '_remove_cart_item', array( $this, 'remove_cart_item' ), 10 );

		$this->is_removing_cart_items = false;
	}

	/**
	 * Handles a trigger product being added: updates its trigger keys and adds the offer products.
	 *
	 * @param string $cart_item_key The unique key for the cart item being processed.
	 * @param array  $cart_item_data The data associated with the cart item.
	 * @param int    $product_id The ID of the product being processed.
	 * @param int    $bundle_quantity The quantity of the product being processed.
	 *
	 * @return void
	 */
	public function after_trigger_product_added_to_cart( $cart_item_key, $cart_item_data, $product_id, $bundle_quantity ) {

		if ( isset( $cart_item_data['revx_bxgy_last_trigger'], $cart_item_data['revx_offer_data'] ) ) {

			$trigger_keys   = $cart_item_data['revx_bxgy_all_triggers_key'];
			$trigger_keys[] = $cart_item_key;

			foreach ( $trigger_keys as $key ) {
				WC()->cart->cart_contents[ $key ]['revx_bxgy_all_triggers_key'] = $trigger_keys;
			}

			// Older cart payloads may not contain an explicit reward selection.
			$y_products = $cart_item_data['revx_y_products'] ?? array();
			$y_products = is_array( $y_products ) ? $y_products : array();

			foreach ( $y_products as $offer_product_id => $_p ) {
				$qty           = isset( $_p['quantity'] ) ? $_p['quantity'] : 1;
				$item_quantity = $qty;
				$variation_id  = $_p['variation_id'] ?? '';
				$variations    = $_p['selected_attributes'] ?? array();

				$bundle_cart_data = array(
					'revx_campaign_id'     => $cart_item_data['revx_campaign_id'],
					'revx_bxgy_offer_qty'  => $item_quantity,
					'revx_campaign_type'   => $cart_item_data['revx_campaign_type'],
					'revx_bxgy_parents_id' => $cart_item_data['revx_bxgy_trigger_products'],
					'revx_offer_data'      => $cart_item_data['revx_offer_data'],
					'revx_bxgy_by'         => $trigger_keys,
					// check for settings if multiple y product allowed. Currently checking addon plugin.
					'revx_quantity_type'   => apply_filters( 'revenue_multi_gift_for_bxgy', 'fixed' ),
					'rev_is_free_shipping' => $cart_item_data['rev_is_free_shipping'],
				);

				$product    = wc_get_product( $offer_product_id );
				if ( ! $product ) {
					continue;
				}
				$product_id = $product->get_id();

				if ( $product->is_type( array( 'simple', 'subscription' ) ) ) {
					$variation_id = '';
					$variations   = array();
				}

				/**
				 * 'revenue_bundled_item_before_add_to_cart' action.
				 *
				 * @param  int    $product_id
				 * @param  int    $item_quantity
				 * @param  int    $variation_id
				 * @param  array  $variations
				 * @param  array  $bundled_item_cart_data
				 */
				do_action( 'revenue_bxgy_item_before_add_to_cart', $product_id, $item_quantity, $variation_id, $variations, $cart_item_data );

				// Add to cart.
				$bundled_item_cart_key = $this->add_to_cart( $product, $item_quantity, $variation_id, $variations, $bundle_cart_data );

				foreach ( $trigger_keys as $key ) {
					if ( $bundled_item_cart_key && ! in_array( $bundled_item_cart_key, WC()->cart->cart_contents[ $key ]['revx_bxgy_items'], true ) ) {
						WC()->cart->cart_contents[ $key ]['revx_bxgy_items'][] = $bundled_item_cart_key;
					}
				}

				/**
				 * 'revenue_bundled_item_after_add_to_cart' action.
				 *
				 * @param  int    $product_id
				 * @param  int    $quantity
				 * @param  int    $variation_id
				 * @param  array  $variations
				 * @param  array  $bundled_item_cart_data
				 */
				do_action( 'revenue_bxgy_item_after_add_to_cart', $product_id, $item_quantity, $variation_id, $variations, $bundle_cart_data );
			}
		}
	}

	/**
	 * Determines if a cart item is eligible for a discount based on parent items.
	 *
	 * Eligible when all parent items meet the required quantity in the cart.
	 *
	 * @param array $cart_item The data associated with the cart item being checked.
	 *
	 * @return bool True if the cart item is eligible for a discount, false otherwise.
	 */
	public function is_eligible_for_discount( $cart_item ) {

		$parents = isset( $cart_item['revx_bxgy_by'] ) ? $cart_item['revx_bxgy_by'] : array();

		// For Parent item.
		if ( isset( $cart_item['revx_required_qty'] ) && $cart_item['quantity'] >= $cart_item['revx_required_qty'] ) {
			return true;
		}

		if ( ! is_array( $parents ) ) {
			return false;
		}

		// Now check for parent exist and fulfill the conditions.

		$status = true;

		foreach ( $parents as $parent_key ) {
			// A by-reference lookup recreates a removed trigger as a null cart row.
			// WooCommerce's mini-cart shipping calculation reads those raw rows.
			$parent_item = WC()->cart->cart_contents[ $parent_key ] ?? null;

			if ( ! ( $parent_item && isset( $parent_item['revx_required_qty'] ) && $parent_item['quantity'] >= $parent_item['revx_required_qty'] ) ) {
				$status = false;
				break;
			}
		}

		return $status;
	}


	/**
	 * Set Price on Cart
	 *
	 * @param array $cart_item Cart Item.
	 * @param int   $campaign_id Campaign ID.
	 * @return void
	 */
	public function set_price_on_cart( $cart_item, $campaign_id ) {

		$offered_price = $this->get_y_item_price( $cart_item );
		$cart_item['data']->set_price( $offered_price );
	}

	/**
	 * Cart Item Price
	 *
	 * @param string $subtotal Subtotal.
	 * @param array  $cart_item Cart Item.
	 * @return string
	 */
	public function cart_item_price( $subtotal, $cart_item ) {

		if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$subtotal = $this->get_y_item_price( $cart_item );

			if ( $cart_item['data']->get_regular_price() != $subtotal ) {
				return wp_kses( '<del>' . wc_price( $cart_item['data']->get_regular_price() ) . '</del> ' . wc_price( $subtotal ), \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() );
			}
			return wp_kses( wc_price( $subtotal ), \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() );
		}

		return $subtotal;
	}

	/**
	 * Cart Item Subtotal
	 *
	 * WooCommerce builds the row subtotal from the product's price, which set_price_on_cart()
	 * only sets while totals are calculated. Cart templates that render without recalculating
	 * (XStore's Elementor cart widget) would otherwise show a reward item at full price while
	 * the cart totals already include the offer.
	 *
	 * @param string $subtotal Subtotal.
	 * @param array  $cart_item Cart Item.
	 * @return string
	 */
	public function cart_item_subtotal( $subtotal, $cart_item ) {

		// Only reward items carry an offer price; trigger items keep WooCommerce's subtotal.
		if ( ! isset( $cart_item['revx_bxgy_by'], $cart_item['data'], $cart_item['quantity'] ) || ! $cart_item['data'] instanceof \WC_Product || ! WC()->cart ) {
			return $subtotal;
		}

		// Price a copy so rendering the row does not change the cart's product.
		$product = clone $cart_item['data'];
		$product->set_price( $this->get_y_item_price( $cart_item ) );

		return WC()->cart->get_product_subtotal( $product, $cart_item['quantity'] );
	}

	/**
	 * Get Y Item Price
	 *
	 * @param array $cart_item Cart Item.
	 * @return string|float
	 */
	public function get_y_item_price( $cart_item ) {

		$campaign_id   = intval( $cart_item['revx_campaign_id'] );
		$offers        = revenue()->get_campaign_meta( $campaign_id, 'offers', true );
		$product_id    = $cart_item['variation_id'] ? $cart_item['variation_id'] : $cart_item['product_id'];
		$variation_id  = $cart_item['variation_id'];
		$cart_quantity = $cart_item['quantity'];

		$regular_price = $cart_item['data']->get_regular_price( 'edit' );
		$sale_price    = $cart_item['data']->get_sale_price( 'edit' );

		// x product base price is sale price. removed filter for extension.
		$offered_price = $sale_price ? $sale_price : $regular_price;

		if ( isset( $cart_item['revx_bxgy_by'] ) && $this->is_eligible_for_discount( $cart_item ) ) {
			// Extension Filter: Sale Price Addon.
			// for y products use regular price for calculation.
			$filtered_price = apply_filters( 'revenue_base_price_for_discount_filter', $regular_price, $sale_price );

			$cart_item['revx_eligibility_status'] = 'yes';
			// for y product base price is regular price. and later offer calculated based on filtered price.
			$offered_price = $filtered_price;

			if ( is_array( $offers ) ) {
				foreach ( $offers as $offer ) {
					$offer_type  = '';
					$offer_value = '';
					$offer_qty   = apply_filters( 'revenue_bxgy_eligible_offer_qty', $offer['quantity'], $cart_item );

					$offered_products = array_map( 'absint', (array) $offer['products'] );

					if ( in_array( $product_id, $offered_products, true ) && $offer_qty >= $cart_quantity ) {
						$offer_type  = $offer['type'];
						$offer_value = $offer['value'];
					} else {
						continue;
					}

					if ( 'free' === $offer['type'] ) {
						if ( $offer_qty >= $cart_quantity ) {
							$offer_type  = $offer['type'];
							$offer_value = $offer['value'];
						} else {
							$offer_type  = '';
							$offer_value = '';
						}
					}
					if ( $offer_type && ( $offer_value || 'free' === $offer_type ) ) {
						$offered_price = revenue()->calculate_campaign_offered_price(
							$offer_type,
							$offer_value,
							$filtered_price
						);
					}
				}
			}
		}

		return apply_filters( 'revenue_campaign_buy_x_get_y_price', $offered_price, $product_id );
	}


	/**
	 * Sets the quantity of a cart item based on its type and offer quantity.
	 *
	 * A 'fixed' quantity type is set to 'revx_bxgy_offer_qty'.
	 *
	 * @param int   $quantity   The current quantity of the cart item.
	 * @param array $cart_item The data associated with the cart item.
	 *
	 * @return int The adjusted quantity of the cart item.
	 */
	public function set_cart_item_quantity( $quantity, $cart_item ) {
		if ( ! isset( $cart_item['revx_quantity_type'], $cart_item['revx_bxgy_offer_qty'] ) ) {
			return $quantity;
		}

		if ( 'fixed' === $cart_item['revx_quantity_type'] ) {
			$quantity = $cart_item['revx_bxgy_offer_qty'];
		} else {
			$base_offer_qty     = $cart_item['revx_bxgy_offer_qty'];
			$eligible_offer_qty = apply_filters( 'revenue_bxgy_eligible_offer_qty', $base_offer_qty, $cart_item );
			$quantity           = $eligible_offer_qty >= $quantity ? $quantity : $eligible_offer_qty;
		}

		return $quantity;
	}



	// ======================= Render Section ======================= //

	/**
	 * Outputs in-page views for a list of campaigns.
	 *
	 * @param array $campaigns An array of campaigns to be displayed.
	 * @param array $data Additional data to be passed to the view.
	 *
	 * @return void
	 */
	public function output_inpage_views( $campaigns, $data = array() ) {
		foreach ( $campaigns as $campaign ) {
			$this->campaigns['inpage'][ $data['position'] ][] = $campaign;
		}
		$this->current_position = $data['position'];
		$this->render_views( $data );
	}

	/**
	 * Outputs popup views for a list of campaigns.
	 *
	 * @param array $campaigns An array of campaigns to be displayed.
	 * @param array $data Additional data to be passed to the view.
	 *
	 * @return void
	 */
	public function output_popup_views( $campaigns, $data = array() ) {
		foreach ( $campaigns as $campaign ) {
			$this->campaigns['popup'][] = $campaign;
		}
		$this->render_views( $data );
	}
	/**
	 * Outputs floating views for a list of campaigns.
	 *
	 * @param array $campaigns An array of campaigns to be displayed.
	 * @param array $data Additional data to be passed to the view.
	 *
	 * @return void
	 */
	public function output_floating_views( $campaigns, $data = array() ) {
		foreach ( $campaigns as $campaign ) {
			$this->campaigns['floating'][] = $campaign;
		}
		$this->render_views( $data );
	}
	/**
	 * Renders and outputs views for the campaigns.
	 *
	 * Covers in-page, popup and floating views.
	 *
	 * @param array $data Additional data to be passed to the view.
	 *
	 * @return void
	 */
	public function render_views( $data = array() ) {
		if ( ! empty( $this->campaigns['inpage'][ $this->current_position ] ) ) {
			// used inside fie.
			$output    = '';
			$campaigns = $this->campaigns['inpage'][ $this->current_position ];
			foreach ( $campaigns as $campaign ) {

				revenue()->update_campaign_impression( $campaign['id'] );

				$file_path = revenue()->get_campaign_path( $campaign, 'inpage', 'buy-x-get-y' );

				$file_path = apply_filters( 'revenue_campaign_view_path', $file_path, 'buy_x_get_y', 'inpage', $campaign );

				if ( file_exists( $file_path ) ) {
					do_action( 'revenue_before_campaign_render', $campaign['id'], $campaign );

					// Template vars supplied by the caller (no extract()).
					$display_type = $data['display_type'] ?? '';
					$placement    = $data['placement'] ?? '';
					$position     = $data['position'] ?? '';
					include $file_path;
				}
			}
		}

		if ( ! empty( $this->campaigns['popup'] ) ) {

			// used inside fie.
			$output    = '';
			$campaigns = $this->campaigns['popup'];
			foreach ( $campaigns as $campaign ) {

				revenue()->update_campaign_impression( $campaign['id'] );

				revenue()->load_popup_assets();

				$file_path = revenue()->get_campaign_path( $campaign, 'popup', 'buy-x-get-y' );

				$file_path = apply_filters( 'revenue_campaign_view_path', $file_path, 'buy_x_get_y', 'popup', $campaign );

				if ( file_exists( $file_path ) ) {
					do_action( 'revenue_before_campaign_render', $campaign['id'], $campaign );

					// Template vars supplied by the caller (no extract()).
					$display_type = $data['display_type'] ?? '';
					$placement    = $data['placement'] ?? '';
					$position     = $data['position'] ?? '';
					include $file_path;
				}
			}
		}
		if ( ! empty( $this->campaigns['floating'] ) ) {

			// used inside fie.
			$output    = '';
			$campaigns = $this->campaigns['floating'];
			foreach ( $campaigns as $campaign ) {

				revenue()->load_floating_assets();

				revenue()->update_campaign_impression( $campaign['id'] );

				$file_path = revenue()->get_campaign_path( $campaign, 'floating', 'buy-x-get-y' );

				$file_path = apply_filters( 'revenue_campaign_view_path', $file_path, 'buy_x_get_y', 'floating', $campaign );

				if ( file_exists( $file_path ) ) {
					do_action( 'revenue_before_campaign_render', $campaign['id'], $campaign );

					// Template vars supplied by the caller (no extract()).
					$display_type = $data['display_type'] ?? '';
					$placement    = $data['placement'] ?? '';
					$position     = $data['position'] ?? '';
					include $file_path;
				}
			}
		}
	}
}
