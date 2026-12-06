<?php
/**
 * @package Revenue
 */

namespace Revenue;

use Revenue\Includes\Legacy_V2\Volume_Discount_Eligibility;

defined( 'ABSPATH' ) || exit;

/**
 * WowRevenue Campaign: Volume Discount
 *
 * @hooked on init
 */
class Revenue_Volume_Discount {
	use SingletonTrait;

	/**
	 * Stores the campaigns to be rendered on the page.
	 *
	 * @var array|null
	 */
	public $campaigns = array();

	/**
	 * Current position for rendering in-page campaigns.
	 *
	 * @var string
	 */
	public $current_position = '';

	/**
	 * Type of campaign being handled.
	 *
	 * @var string
	 */
	public $campaign_type = 'volume_discount';


	/**
	 * Initializes the class by setting up necessary hooks.
	 *
	 * @return void
	 */
	public function init() {

		// Set Discounted Price on Cart Before Calculate Totals.
		add_action( "revenue_legacy_campaign_{$this->campaign_type}_before_calculate_cart_totals", array( $this, 'set_price_on_cart' ), 10, 2 );
		add_filter( "revenue_legacy_campaign_{$this->campaign_type}_cart_item_price", array( $this, 'cart_item_price' ), 9999, 2 );
		add_filter( "revenue_legacy_campaign_{$this->campaign_type}_cart_item_subtotal", array( $this, 'cart_item_subtotal' ), 10, 2 );
	}


	/**
	 * Sets the discounted price for a cart item based on the active campaign.
	 *
	 * @param array $cart_item    The cart item data.
	 * @param int   $campaign_id  The ID of the campaign applied to the cart item.
	 *
	 * @return void
	 */
	public function set_price_on_cart( $cart_item, $campaign_id ) {

		$campaign = Volume_Discount_Eligibility::get_campaign( (int) ( $cart_item['revx_campaign_id'] ?? 0 ) );
		if ( ! Volume_Discount_Eligibility::is_eligible( $campaign, $cart_item['product_id'] ?? 0, $cart_item['variation_id'] ?? 0 ) ) {
			return Volume_Discount_Eligibility::restore_price( $cart_item );
		}
		$campaign_id   = intval( $cart_item['revx_campaign_id'] );
		$offers        = revenue()->get_campaign_meta( $campaign_id, 'offers', true );
		$product_id    = $cart_item['variation_id'] ? $cart_item['variation_id'] : $cart_item['product_id'];
		$parent_id     = $cart_item['product_id'];
		$variation_id  = $cart_item['variation_id'];
		$cart_quantity = $cart_item['quantity'];

		$regular_price = $cart_item['data']->get_regular_price( 'edit' );
		$sale_price    = $cart_item['data']->get_sale_price( 'edit' );

		// Extension Filter: Sale Price Addon.
		$filtered_price = apply_filters( 'revenue_base_price_for_discount_filter', $regular_price, $sale_price );
		// based on extension filter use sale price or regular price for calculation.
		$offered_price = $filtered_price;

		$offer_type  = '';
		$offer_value = 0;
		$offer_qty   = 0;

		$is_multiple_variation = 'yes' === ( $cart_item['revx_multiple_variation'] ?? 'no' );
		if ( is_array( $offers ) ) {

			if ( $is_multiple_variation ) {
				$cart_quantity = $this->get_cart_quantity_of_product( $campaign_id, $parent_id, $campaign );
			}
			foreach ( $offers as $offer ) {

				if ( $offer['quantity'] <= $cart_quantity ) {
					$offer_type  = $offer['type'];
					$offer_value = isset( $offer['value'] ) ? $offer['value'] : null;
					$offer_qty   = intval( $offer['quantity'] );
				}
			}
		}

			// @todo if 'free' is never possible remove this codition.
		if ( $offer_type && ( 'free' === $offer_type || $offer_value ) ) {

			if ( 'fixed_total_price' === $offer_type ) {
				if ( $offer_qty <= $cart_quantity ) {
					$offered_price = revenue()->calculate_campaign_offered_price(
						$offer_type,
						$offer_value,
						$filtered_price,
						false,
						1,
						'volume_discount'
					);
					$offered_price = $offered_price / $offer_qty;
				}
			} else {
				$offered_price = revenue()->calculate_campaign_offered_price(
					$offer_type,
					$offer_value,
					$filtered_price
				);
			}
		}

		$offered_price = apply_filters( 'revenue_campaign_volume_discount_price', $offered_price, $product_id );

		$cart_item['data']->set_price( $offered_price );
	}

	/**
	 * Get Discounted Price
	 *
	 * @param array $cart_item Cart Item.
	 *
	 * @return float
	 */
	public function get_discounted_price( $cart_item ) {
		$campaign = Volume_Discount_Eligibility::get_campaign( (int) ( $cart_item['revx_campaign_id'] ?? 0 ) );
		if ( ! Volume_Discount_Eligibility::is_eligible( $campaign, $cart_item['product_id'] ?? 0, $cart_item['variation_id'] ?? 0 ) ) {
			$price = Volume_Discount_Eligibility::restore_price( $cart_item );
			return 'incl' === get_option( 'woocommerce_tax_display_cart', 'incl' )
				? wc_get_price_including_tax( $cart_item['data'], array( 'price' => $price ) )
				: wc_get_price_excluding_tax( $cart_item['data'], array( 'price' => $price ) );
		}
		$campaign_id   = intval( $cart_item['revx_campaign_id'] );
		$offers        = revenue()->get_campaign_meta( $campaign_id, 'offers', true );
		$product_id    = $cart_item['variation_id'] ? $cart_item['variation_id'] : $cart_item['product_id'];
		$parent_id     = $cart_item['product_id'];
		$variation_id  = $cart_item['variation_id'];
		$cart_quantity = $cart_item['quantity'];
		$offer_qty     = '';

		$regular_price = $cart_item['data']->get_regular_price( 'edit' );
		$sale_price    = $cart_item['data']->get_sale_price( 'edit' );

		// Extension Filter: Sale Price Addon.
		$filtered_price = apply_filters( 'revenue_base_price_for_discount_filter', $regular_price, $sale_price );
		// based on extension filter use sale price or regular price for calculation.
		$offered_price = $filtered_price;

		$product = $cart_item['data'];

		// Get WooCommerce tax display setting.
		$tax_display = get_option( 'woocommerce_tax_display_cart', 'incl' );

		// Adjust base offered price based on tax setting.
		if ( 'incl' === $tax_display ) {
			$offered_price = wc_get_price_including_tax( $product, array( 'price' => $offered_price ) );
		} else {
			$offered_price = wc_get_price_excluding_tax( $product, array( 'price' => $offered_price ) );
		}

		if ( is_array( $offers ) ) {
			$offer_type  = '';
			$offer_value = '';

			$is_multiple_variation = 'yes' === ( $cart_item['revx_multiple_variation'] ?? 'no' );
			if ( $is_multiple_variation ) {
				$cart_quantity = $this->get_cart_quantity_of_product( $campaign_id, $parent_id, $campaign );
			}
			foreach ( $offers as $offer ) {
				if ( $offer['quantity'] <= $cart_quantity ) {
					$offer_type  = $offer['type'];
					$offer_value = $offer['value'];
					$offer_qty   = intval( $offer['quantity'] );
				}
			}

			if ( $offer_type && ( 'free' === $offer_type || $offer_value ) ) {

				if ( 'fixed_total_price' === $offer_type ) {
					if ( $offer_qty <= $cart_quantity ) {
						$offered_price = revenue()->calculate_campaign_offered_price(
							$offer_type,
							$offer_value,
							$filtered_price,
							false,
							$offer_qty,
							'volume_discount'
						);
						// Ignoring particular case which results in round up for corner case like 17.999 = 18.00
						// where quantity is 10 and total price is 179.99 . If modification needed, handle with care.
						$offered_price = floor( $offered_price * pow( 10, wc_get_price_decimals() ) ) / pow( 10, wc_get_price_decimals() );
					}
				} else {
					$offered_price = revenue()->calculate_campaign_offered_price(
						$offer_type,
						$offer_value,
						$filtered_price
					);
				}

				// Apply tax to final offered price based on WooCommerce setting.
				if ( 'incl' === $tax_display ) {
					$offered_price = wc_get_price_including_tax( $product, array( 'price' => $offered_price ) );
				} else {
					$offered_price = wc_get_price_excluding_tax( $product, array( 'price' => $offered_price ) );
				}
			}

			$offered_price = apply_filters( 'revenue_campaign_volume_discount_price', $offered_price, $product_id );
			return $offered_price;
		}
	}

	/**
	 * Filters the cart item price to display the discounted price.
	 *
	 * @param string $subtotal   The cart item price.
	 * @param array  $cart_item  The cart item data.
	 *
	 * @return string
	 */
	public function cart_item_price( $subtotal, $cart_item ) {
		if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$subtotal      = $this->get_discounted_price( $cart_item );
			$tax_display   = get_option( 'woocommerce_tax_display_cart', 'incl' );
			$regular_price = 'incl' === $tax_display ? wc_get_price_including_tax( $cart_item['data'], array( 'price' => $cart_item['data']->get_regular_price() ) ) : $cart_item['data']->get_regular_price();

			if ( $regular_price != $subtotal ) {
				return wp_kses( '<del>' . wc_price( $regular_price ) . '</del> ' . wc_price( $subtotal ), \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() );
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
	 * (XStore's Elementor cart widget) would otherwise show the row at full price while the
	 * cart totals already include the discount.
	 *
	 * @param string $subtotal   The cart item subtotal.
	 * @param array  $cart_item  The cart item data.
	 *
	 * @return string
	 */
	public function cart_item_subtotal( $subtotal, $cart_item ) {

		if ( ! isset( $cart_item['revx_campaign_id'], $cart_item['data'], $cart_item['quantity'] ) || ! $cart_item['data'] instanceof \WC_Product || ! WC()->cart ) {
			return $subtotal;
		}

		// Price a copy with the totals' own pricing so rendering the row does not change the cart's product.
		$cart_item['data'] = clone $cart_item['data'];
		$this->set_price_on_cart( $cart_item, $cart_item['revx_campaign_id'] );

		return WC()->cart->get_product_subtotal( $cart_item['data'], $cart_item['quantity'] );
	}

	/**
	 * Get the total quantity of a specific product(including different variations) in the cart
	 * that is associated with the given campaign.
	 *
	 * @param int $campaign_id The campaign ID to match against the cart item meta.
	 * @param int   $parent_id The parent product ID to match against the cart item product ID.
	 * @param array $campaign Authoritative campaign targeting data.
	 *
	 * @return int The total quantity of the matched product for the given campaign in the cart.
	 */
	private function get_cart_quantity_of_product( $campaign_id, $parent_id, array $campaign ) {
		$cart_quantity = 0;
		foreach ( WC()->cart->get_cart() as $cart_item ) {
			$is_same_product  = absint( $cart_item['product_id'] ) === absint( $parent_id );
			$is_same_campaign = isset( $cart_item['revx_campaign_id'] ) &&
				absint( $cart_item['revx_campaign_id'] ) === absint( $campaign_id );

			if ( $is_same_product && $is_same_campaign
				&& Volume_Discount_Eligibility::is_eligible( $campaign, $cart_item['product_id'], $cart_item['variation_id'] ?? 0 ) ) {
				$cart_quantity += $cart_item['quantity'];
			}
		}
		return $cart_quantity;
	}

	/**
	 * Outputs in-page views for the provided campaigns.
	 *
	 * @param array $campaigns An array of campaigns to be displayed.
	 * @param array $data      An array of data to be passed to the view.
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
	 * Outputs popup views for the provided campaigns.
	 *
	 * @param array $campaigns An array of campaigns to be displayed.
	 * @param array $data      An array of data to be passed to the view.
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
	 * Outputs floating views for the provided campaigns.
	 *
	 * @param array $campaigns An array of campaigns to be displayed.
	 * @param array $data      An array of data to be passed to the view.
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
	 * @param array $data An array of data to be passed to the view.
	 *
	 * @return void
	 */
	public function render_views( $data = array() ) {
		if ( ! empty( $this->campaigns['inpage'][ $this->current_position ] ) ) {

			$campaigns = $this->campaigns['inpage'][ $this->current_position ];
			foreach ( $campaigns as $campaign ) {

				$output = '';
				revenue()->update_campaign_impression( $campaign['id'] );

				$file_path = revenue()->get_campaign_path( $campaign, 'inpage', 'volume-discount' );

				$file_path = apply_filters( 'revenue_campaign_view_path', $file_path, 'volume_discount', 'inpage', $campaign );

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

			$output_popups = '';
			$campaigns     = $this->campaigns['popup'];
			foreach ( $campaigns as $campaign ) {
				$current_campaign = $campaign;
				$output           = '';

				revenue()->update_campaign_impression( $campaign['id'] );

				revenue()->load_popup_assets();

				$file_path = revenue()->get_campaign_path( $campaign, 'popup', 'volume-discount' );

				$file_path = apply_filters( 'revenue_campaign_view_path', $file_path, 'volume_discount', 'popup', $campaign );
				do_action( 'revenue_before_campaign_render', $campaign['id'], $campaign );
				$revenue_volume_discount_buffer_level = ob_get_level();
				ob_start();
				try {
					if ( file_exists( $file_path ) ) {
						// Template vars supplied by the caller (no extract()).
						$display_type = $data['display_type'] ?? '';
						$placement    = $data['placement'] ?? '';
						$position     = $data['position'] ?? '';
						include $file_path;
					}

					if ( ob_get_level() <= $revenue_volume_discount_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
						throw new \RuntimeException( 'Could not close the campaign output buffer.' );
					}
					$output_popups .= ob_get_clean();
				} finally {
					while ( ob_get_level() > $revenue_volume_discount_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
						ob_end_clean();
					}
				}
			}

			if ( $output_popups ) {
				echo wp_kses( $output_popups, revenue()->get_allowed_tag() );
				$output_popups = '';
			}
		}
		if ( ! empty( $this->campaigns['floating'] ) ) {

			$output_floatings = '';
			$campaigns        = $this->campaigns['floating'];
			foreach ( $campaigns as $campaign ) {

				revenue()->load_floating_assets();

				revenue()->update_campaign_impression( $campaign['id'] );

				$file_path = revenue()->get_campaign_path( $campaign, 'floating', 'volume-discount' );

				$file_path = apply_filters( 'revenue_campaign_view_path', $file_path, 'volume_discount', 'floating', $campaign );

				do_action( 'revenue_before_campaign_render', $campaign['id'], $campaign );
				$revenue_volume_discount_buffer_level = ob_get_level();
				ob_start();
				try {
					if ( file_exists( $file_path ) ) {
						// Template vars supplied by the caller (no extract()).
						$display_type = $data['display_type'] ?? '';
						$placement    = $data['placement'] ?? '';
						$position     = $data['position'] ?? '';
						include $file_path;
					}

					if ( ob_get_level() <= $revenue_volume_discount_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
						throw new \RuntimeException( 'Could not close the campaign output buffer.' );
					}
					$output_floatings .= ob_get_clean();
				} finally {
					while ( ob_get_level() > $revenue_volume_discount_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
						ob_end_clean();
					}
				}
			}

			if ( $output_floatings ) {
				echo wp_kses( $output_floatings, revenue()->get_allowed_tag() );
				$output_floatings = '';
			}
		}
	}
}
