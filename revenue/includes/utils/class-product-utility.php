<?php
/**
 * Product and Cart Utility Service
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Class Product_Utility
 * Handles product, cart, and pricing related utility functions.
 */
class Product_Utility {

	/**
	 * Singleton Instance
	 *
	 * @var Product_Utility
	 */
	private static $instance = null;

	/**
	 * Store the cart product IDs.
	 *
	 * @var array|null
	 */
	private static $cart_product_ids = null;

	/**
	 * Get Instance
	 *
	 * @return Product_Utility
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Calculates the offered price based on the specified offer type and value.
	 *
	 * @param string  $offer_type          Offer type.
	 * @param float   $offer_value         Offer value.
	 * @param float   $discount_base_price Base price.
	 * @param bool    $with_save_data      Whether to include save data.
	 * @param int     $offer_qty           Offer quantity.
	 * @param string  $campaign_type       Campaign type.
	 * @param string  $save_text           Save text template.
	 * @param float   $regular_price       Regular price.
	 * @return array|float
	 */
	public function calculate_campaign_offered_price(
		$offer_type,
		$offer_value,
		$discount_base_price,
		$with_save_data = false,
		$offer_qty = 1,
		$campaign_type = '',
		$save_text = '',
		$regular_price = 0.0
	) {
		$type          = sanitize_key( (string) $offer_type );
		$save_text     = '' === $save_text || 'Save {discount_value}' === $save_text ? __( 'Save {discount_value}', 'revenue' ) : $save_text;
		$offered_price = (float) Campaign_Pricing_Util::calculate_discounted_price(
			(float) $discount_base_price,
			$type,
			(float) $offer_value
		);
		$save_data     = \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::save_text( $type, $offer_value, $discount_base_price, $save_text );

		if ( $with_save_data ) {
			return array(
				'offered_price' => $offered_price,
				'save_data'     => $save_data,
			);
		}

		return $offered_price;
	}

	/**
	 * Calculate discount percentage, from regular and sale price
	 *
	 * @param string|float $regular_price Regular Price.
	 * @param string|float $sale_price Sale price.
	 * @return float|int
	 */
	public function calculate_discount_percentage( $regular_price, $sale_price ) {
		if ( $regular_price > 0 ) {
			$discount_amount = floatval( $regular_price ) - floatval( $sale_price );
			$dis_per         = ( $discount_amount / $regular_price ) * 100;
			return $dis_per;
		} else {
			return 0;
		}
	}

	/**
	 * Get cart product ids.
	 *
	 * @param bool $contain_parent_id Whether to return parent ID for variations.
	 * @return array
	 */
	public function get_cart_product_ids( $contain_parent_id = false ) {
		if ( ! isset( WC()->cart ) ) {
			return array();
		}

		$product_ids = array();
		foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
			if ( $contain_parent_id ) {
				$product_ids[] = $cart_item['product_id'];
			} else {
				$product_ids[] = $cart_item['variation_id'] ? $cart_item['variation_id'] : $cart_item['product_id'];
			}
		}

		return $product_ids;
	}

	/**
	 * Product name with every variation attribute value, e.g. "V-neck - Blue, Small".
	 *
	 * @param \WC_Product $product        Product or variation.
	 * @param array       $cart_variation Chosen attributes from a cart item, wins over the variation's own.
	 * @return string
	 */
	public function get_full_product_name( $product, $cart_variation = array() ) {
		if ( ! $product instanceof \WC_Product ) {
			return '';
		}

		if ( ! $product->is_type( 'variation' ) ) {
			return $product->get_name();
		}

		$parent = wc_get_product( $product->get_parent_id() );
		$base   = $parent ? $parent->get_name() : $product->get_name();
		$attrs  = wc_get_formatted_variation( ! empty( $cart_variation ) ? (array) $cart_variation : $product, true, false );

		return '' === $attrs ? $base : $base . ' - ' . $attrs;
	}

	/**
	 * Get Product Category ids.
	 *
	 * @param string $product_id Product id.
	 * @return array
	 */
	public function get_product_category_ids( $product_id ) {
		$terms = get_the_terms( $product_id, 'product_cat' );
		if ( ! $terms || is_wp_error( $terms ) ) {
			return array();
		}

		$category_ids = array();
		foreach ( $terms as $term ) {
			$category_ids[] = $term->term_id;
			// Include all ancestor categories so campaigns targeting a parent
			// category also fire on products assigned to a child category.
			$ancestors = get_ancestors( $term->term_id, 'product_cat', 'taxonomy' );
			if ( ! empty( $ancestors ) ) {
				$category_ids = array_merge( $category_ids, $ancestors );
			}
		}

		return array_unique( $category_ids );
	}

	/**
	 * Get Offer Products Data.
	 *
	 * @param array $data Data.
	 * @return array
	 */
	public function getOfferProductsData( $data ) {
		$result = array();

		foreach ( $data as $order ) {
			if ( ! isset( $order['products'] ) || ! is_array( $order['products'] ) ) {
				continue;
			}

			foreach ( $order['products'] as $product_id ) {
				if ( ! $product_id ) {
					continue;
				}

				$product = wc_get_product( $product_id );

				if ( ! $product ) {
					continue;
				}

				$regular_price    = (float) $product->get_regular_price( 'edit' );
				$quantity         = isset( $order['quantity'] ) ? (int) $order['quantity'] : 0;
				$discounted_price = $regular_price;
				$discount_amount  = isset( $order['value'] ) ? (float) $order['value'] : 0;

				if ( isset( $order['type'] ) ) {
					$type = (string) $order['type'];

					if ( 'percentage' === $type ) {
						$discount_value   = $discount_amount;
						$discount_amount  = number_format( ( floatval( $regular_price ) * floatval( $discount_value ) ) / 100, 2 );
						$discounted_price = number_format( floatval( $regular_price ) - floatval( $discount_amount ), 2 );
					} elseif ( \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::is_fixed( $type ) && ! \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::sets_price( $type ) ) {
						$discount_amount  = number_format( $discount_amount, 2 );
						$discounted_price = number_format( floatval( $regular_price ) - floatval( $discount_amount ), 2 );
					} elseif ( 'free' === $type ) {
						$discounted_price = '0.00';
						$discount_amount  = '100%';
					} elseif ( 'no_discount' === $type ) {
						$discount_amount  = '0';
						$discounted_price = number_format( $regular_price, 2 );
					}
				}

				$result[] = array(
					'item_id'       => $product_id,
					'item_name'     => $product->get_name(),
					'thumbnail'     => wp_get_attachment_url( $product->get_image_id() ),
					'regular_price' => number_format( $regular_price, 2 ),
					'sale_price'    => $discounted_price,
					'save'          => ( 'percentage' === $order['type'] ? ( isset( $order['value'] ) ? $order['value'] : '' ) . '%' : $discount_amount ),
					'quantity'      => $quantity,
					'type'          => $order['type'],
					'value'         => isset( $order['value'] ) ? $order['value'] : '',
					'isEnableTag'   => isset( $order['isEnableTag'] ) ? $order['isEnableTag'] : 'no',
				);
			}
		}

		return $result;
	}


	/**
	 * Get item IDs from triggers.
	 *
	 * @param array $triggers Triggers.
	 * @return array
	 */
	public function get_item_ids_from_triggers( $triggers ) {
		$item_ids = array();

		if ( isset( $triggers['triggers'] ) && is_array( $triggers['triggers'] ) ) {
			foreach ( $triggers['triggers'] as $trigger ) {
				if ( isset( $trigger['items'] ) && is_array( $trigger['items'] ) ) {
					foreach ( $trigger['items'] as $item ) {
						if ( isset( $item['item_id'] ) ) {
							$item_ids[] = $item['item_id'];
						}
					}
				}
			}
		}

		return $item_ids;
	}

	/**
	 * Get trigger products data.
	 *
	 * @param array  $triggers           Triggers Data.
	 * @param string $relation           Relation.
	 * @param string $trigger_product_id Trigger product id.
	 * @param string $is_current_product Is current product.
	 * @return array
	 */
	public function getTriggerProductsData( $triggers, $relation = 'or', $trigger_product_id = '', $is_current_product = '' ) {
		$result = array();
		if ( $is_current_product ) {
			if ( empty( $trigger_product_id ) ) {
				return $result;
			}
			$_product = wc_get_product( $trigger_product_id );
			if ( ! $_product instanceof \WC_Product ) {
				return $result;
			}
			$regular_price    = (float) $_product->get_regular_price();
			$discounted_price = $regular_price;
			$discount_amount  = '0';
			$quantity         = 1;
			$result[]         = array(
				'item_id'       => $trigger_product_id,
				'item_name'     => $_product->get_name(),
				'thumbnail'     => wp_get_attachment_url( $_product->get_image_id() ),
				'regular_price' => number_format( $regular_price, 2 ),
				'sale_price'    => number_format( $discounted_price, 2 ),
				'save'          => $discount_amount,
				'quantity'      => $quantity,
				'type'          => 'percentage',
				'parent_id'     => $_product->get_parent_id(),
				'value'         => '0',
				'isEnableTag'   => 'no',
				'trigger'       => true,
			);

			return $result;
		}
		if ( ! is_array( $triggers ) ) {
			return $result;
		}

		foreach ( $triggers as $trigger ) {
			if ( 'or' === $relation ) {
				if ( $trigger_product_id && self::trigger_item_matches_context_product( (int) ( $trigger['item_id'] ?? 0 ), (int) $trigger_product_id ) ) {
					$product_id = isset( $trigger['item_id'] ) ? (int) $trigger['item_id'] : 0;
					$quantity   = isset( $trigger['quantity'] ) ? (int) $trigger['quantity'] : ( isset( $trigger['item_quantity'] ) ? (int) $trigger['item_quantity'] : 1 );

					$product = wc_get_product( $product_id );

					if ( ! $product ) {
						continue;
					}

					$regular_price    = (float) $product->get_regular_price();
					$sale_price       = (float) $product->get_sale_price();
					$discounted_price = 0.0 === $sale_price ? $regular_price : $sale_price;
					$discount_amount  = '0';

					$result = array();

					$result[] = array(
						'item_id'       => $product_id,
						'parent_id'     => $product->get_parent_id(),
						'item_name'     => $product->get_name(),
						'thumbnail'     => wp_get_attachment_url( $product->get_image_id() ),
						'regular_price' => number_format( $regular_price, 2 ),
						'sale_price'    => number_format( $discounted_price, 2 ),
						'save'          => $discount_amount,
						'quantity'      => $quantity,
						'type'          => 'percentage',
						'value'         => '0',
						'isEnableTag'   => 'no',
						'trigger'       => true,
					);

					return $result;
				}
			}
			$product_id = isset( $trigger['item_id'] ) ? (int) $trigger['item_id'] : 0;
			$quantity   = isset( $trigger['quantity'] ) ? (int) $trigger['quantity'] : ( isset( $trigger['item_quantity'] ) ? (int) $trigger['item_quantity'] : 1 );

			$_product = wc_get_product( $product_id );

			if ( ! $_product ) {
				continue;
			}

			$regular_price    = (float) $_product->get_regular_price();
			$sale_price       = (float) $_product->get_sale_price();
			$discounted_price = 0.0 === $sale_price ? $regular_price : $sale_price;
			$discount_amount  = '0';

			$result[] = array(
				'item_id'       => $product_id,
				'item_name'     => $_product->get_name(),
				'thumbnail'     => wp_get_attachment_url( $_product->get_image_id() ),
				'regular_price' => number_format( $regular_price, 2 ),
				'sale_price'    => number_format( $discounted_price, 2 ),
				'save'          => $discount_amount,
				'quantity'      => $quantity,
				'type'          => 'percentage',
				'value'         => '0',
				'isEnableTag'   => 'no',
				'parent_id'     => $_product->get_parent_id(),
				'trigger'       => true,
			);
		}

		return $result;
	}

	/**
	 * Match trigger item ID against current product context (parent/variation aware).
	 *
	 * @param int $trigger_item_id   Trigger row product ID.
	 * @param int $context_product_id Current PDP product ID.
	 * @return bool
	 */
	private static function trigger_item_matches_context_product( int $trigger_item_id, int $context_product_id ): bool {
		if ( $trigger_item_id <= 0 || $context_product_id <= 0 ) {
			return false;
		}

		if ( $trigger_item_id === $context_product_id ) {
			return true;
		}

		if ( ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		$context_product = wc_get_product( $context_product_id );
		if ( $context_product && $context_product->is_type( 'variation' ) && (int) $context_product->get_parent_id() === $trigger_item_id ) {
			return true;
		}

		$trigger_product = wc_get_product( $trigger_item_id );
		if ( $trigger_product && $trigger_product->is_type( 'variation' ) && (int) $trigger_product->get_parent_id() === $context_product_id ) {
			return true;
		}

		return false;
	}

	/**
	 * Calculate percentage difference.
	 *
	 * @param float|string $old_price Old Price.
	 * @param float|string $new_price New Price.
	 * @return float|string
	 */
	public function calculate_percentage_difference( $old_price, $new_price ) {
		if ( 0 == $old_price ) {
			return 0;
		}
		$difference = $old_price - $new_price;
		$per_diff   = ( $difference / $old_price ) * 100;
		return number_format( $per_diff, 2 );
	}

	/**
	 * Get price data.
	 *
	 * @param string       $offer_type  Offer type.
	 * @param string|float $offer_value Offer value.
	 * @param int|string   $offer_qty   Offer qty.
	 * @return string
	 */
	public function get_price_data( $offer_type, $offer_value, $offer_qty ) {
		$save_data = '';

		if ( \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::is_fixed( (string) $offer_type ) ) {
			return \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::sets_price( (string) $offer_type )
				? wc_price( intval( $offer_qty ) * floatval( $offer_value ) )
				/* translators: %s: discount amount */
				: sprintf( __( 'Save $%s', 'revenue' ), $offer_value );
		}

		switch ( $offer_type ) {
			case 'percentage':
				$save_data = sprintf(
					/* translators: %s: discount percentage value */
					__( 'Save %s%%', 'revenue' ),
					$offer_value
				);
				break;
			case 'amount':
				$save_data = wc_price( intval( $offer_qty ) * floatval( $offer_value ) );
				break;
			case 'no_discount':
				break;
			case 'free':
				$save_data = __( 'Free', 'revenue' );
				break;
			default:
				$save_data = '';
		}
		return $save_data;
	}

	/**
	 * Calculate sale price.
	 *
	 * @param string  $type Type.
	 * @param string  $value Value.
	 * @param string  $regular_price Regular price.
	 * @param integer $quantity Quantity.
	 * @return array
	 */
	public function calculateSalePrice( $type, $value, $regular_price, $quantity = 1 ) {
		$value           = floatval( $value );
		$save            = array(
			'type'    => '',
			'value'   => 0,
			'content' => '',
		);
		$currency_symbol = get_woocommerce_currency_symbol();

		if ( \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::is_fixed( (string) $type ) ) {
			if ( \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::sets_price( (string) $type ) ) {
				return array(
					'type'    => 'amount',
					'value'   => abs( $regular_price - $value ),
					/* translators: 1: currency symbol, 2: amount saved */
					'content' => sprintf( __( 'Save %1$s%2$s', 'revenue' ), $currency_symbol, number_format( abs( $regular_price - $value ) * $quantity, 2 ) ),
				);
			}

			return array(
				'type'    => 'amount',
				'value'   => $value,
				/* translators: 1: currency symbol, 2: amount saved */
				'content' => sprintf( __( 'Save %1$s%2$s', 'revenue' ), $currency_symbol, number_format( $value * $quantity, 2 ) ),
			);
		}

		switch ( $type ) {
			case 'percentage':
				$save = array(
					'type'    => 'percentage',
					'value'   => $value,
					/* translators: %s: discount percentage */
					'content' => sprintf( __( 'Save %s%%', 'revenue' ), $value ),
				);
				break;
			case 'no_discount':
				break;
			case 'free':
				$save = array(
					'type'    => 'free',
					'value'   => 100,
					'content' => __( 'Free', 'revenue' ),
				);
				break;
		}

		return $save;
	}

	/**
	 * Is block based cart page.
	 *
	 * @return boolean
	 */
	public function is_block_based_cart_page() {
		return has_block( 'woocommerce/cart', intval( get_option( 'woocommerce_cart_page_id' ) ) );
	}

	/**
	 * Is block based checkout page.
	 *
	 * @return boolean
	 */
	public function is_block_based_checkout_page() {
		return has_block( 'woocommerce/checkout', intval( get_option( 'woocommerce_checkout_page_id' ) ) );
	}

	/**
	 * Check if a specific product ID exists in the WooCommerce cart.
	 *
	 * @param int $campaign_id The campaign id.
	 * @param int $product_id  The product ID to check.
	 * @return bool True if the product is in the cart, false otherwise.
	 */
	public function is_product_in_cart( $campaign_id, $product_id ) {
		if ( is_null( self::$cart_product_ids ) ) {
			$this->load_cart_product_ids();
		}

		return isset( self::$cart_product_ids[ $campaign_id ][ $product_id ] );
	}

	/**
	 * Load product IDs from the cart.
	 */
	private function load_cart_product_ids() {
		// Bail without caching if the cart isn't up yet, otherwise the empty snapshot
		// sticks for the rest of the request and nothing ever reads as "in cart".
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}

		$cart_items             = WC()->cart->get_cart();
		self::$cart_product_ids = array();

		foreach ( $cart_items as $cart_item ) {
			if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
				self::$cart_product_ids[ $cart_item['revx_campaign_id'] ][ $cart_item['product_id'] ] = true;
			}
		}
	}

	/**
	 * Is hide campaign.
	 *
	 * @param int|string $campaign_id   Campaign id.
	 * @param string     $campaign_type Campaign type.
	 * @return boolean
	 */
	public function is_hide_campaign( $campaign_id, $campaign_type = '' ) {
		$is_hide = 'hide_campaign' === $this->get_in_cart_behavior_by_id( $campaign_id );

		$is_hidden_appicable = false;
		switch ( $campaign_type ) {
			case 'normal_discount':
			case 'buy_x_get_y':
			case 'volume_discount':
			case 'frequently_bought_together':
				$is_hidden_appicable = true;
				break;
		}
		return $is_hide && $this->is_campaign_on_cart( $campaign_id ) && $is_hidden_appicable;
	}

	/**
	 * Is Hide product.
	 *
	 * @param int|string $campaign_id Campaign ID.
	 * @param int|string $product_id  Product ID.
	 * @return boolean
	 */
	public function is_hide_product( $campaign_id, $product_id ) {
		$is_hide = 'hide_products' === $this->get_in_cart_behavior_by_id( $campaign_id );
		return $is_hide && $this->is_product_in_cart( $campaign_id, $product_id );
	}

	/**
	 * Look up the "offer product is already in the cart" behavior from a campaign ID.
	 *
	 * Callers here only hold an ID, so this fetches the campaign and hands it to
	 * Campaign_Cart_Rules_Util::get_in_cart_behavior(), which owns the key-resolution
	 * rule itself.
	 *
	 * @param int|string $campaign_id Campaign ID.
	 * @return string
	 */
	private function get_in_cart_behavior_by_id( $campaign_id ): string {
		$campaign = revenue()->get_campaign_data( $campaign_id );

		return is_array( $campaign )
			? Campaign_Cart_Rules_Util::get_in_cart_behavior( $campaign )
			: 'do_nothing';
	}

	private function get_campaign_setting( $campaign_id, string $key, $default = null ) {
		$campaign = revenue()->get_campaign_data( $campaign_id );
		if ( ! is_array( $campaign ) ) {
			return $default;
		}

		$settings = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] )
			? $campaign['campaign_settings']
			: array();

		if ( array_key_exists( $key, $settings ) ) {
			return $settings[ $key ];
		}

		return array_key_exists( $key, $campaign ) ? $campaign[ $key ] : $default;
	}

	/**
	 * Is campaign or cart.
	 *
	 * @param string|int $campaign_id Campaign id.
	 * @return boolean
	 */
	public function is_campaign_on_cart( $campaign_id ) {
		if ( is_null( self::$cart_product_ids ) ) {
			$this->load_cart_product_ids();
		}
		return isset( self::$cart_product_ids[ $campaign_id ] ) && ! empty( self::$cart_product_ids[ $campaign_id ] );
	}



	/**
	 * Is Custom order table usages enabled or not
	 *
	 * @return boolean
	 */
	public function is_custom_orders_table_usages_enabled() {
		return \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	public function sanitize_posted_attributes( $data ) {
		$data = wp_unslash( $data );
		if ( is_string( $data ) ) {
			$data = json_decode( $data, true );
		}
		if ( ! is_array( $data ) ) {
			return array();
		}
		$sanitized = array();
		foreach ( $data as $key => $value ) {
			$key               = sanitize_text_field( $key );
			$value             = sanitize_text_field( $value );
			$sanitized[ $key ] = $value;
		}
		return $sanitized;
	}
}
