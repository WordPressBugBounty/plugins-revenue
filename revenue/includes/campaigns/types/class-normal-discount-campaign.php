<?php
/**
 * Normal discount campaign adapter.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Campaigns\Types;

defined( 'ABSPATH' ) || exit;

use Revenue\Includes\Integrations\Legacy\Normal_Legacy_Compatibility;
use Revenue\Includes\Traits\SingletonTrait;
use Revenue\Includes\Campaigns\Campaign_Data_Helper;
use Revenue\Includes\Utils\Campaign_Pricing_Util;
use Revenue\Includes\Services\Campaign_Service;
use Revenue\Includes\Campaigns\Abstract_Campaign;
use Revenue\Includes\Campaigns\Interfaces\Cart_Add_To_Cart_Handler;

class Normal_Discount_Campaign extends Abstract_Campaign implements Cart_Add_To_Cart_Handler {
	use SingletonTrait;

	public function get_create_defaults( array $args = array() ): array {
		$template_id                           = (string) ( $args['template_id'] ?? '' );
		$defaults                              = parent::get_create_defaults( $args );
				$defaults['campaign_settings'] = array(
					'products'              => array(),
					// One empty offer row, matching the seed use-normal-discount-settings.js falls back to.
					// Non-empty because that hook tests `.length`.
					'promotion_offers'      => array(
						array(
							'id'             => 1,
							'products'       => array(),
							'quantity'       => 1,
							'discount_type'  => 'percentage',
							'discount_value' => 0,
							'badge'          => '',
						),
					),
					'offer_on'              => 'all_product',
					'offer_all'             => array(
						'offer_value' => 0,
						'offer_type'  => 'percentage',
					),
					'extra_products'        => array(),
					'extra_products_type'   => 'none',
					'free_shipping_enabled' => false,
					'skip_add_to_cart'      => false,
					'allow_quantity'        => false,
					'in_cart_behavior'      => 'do_nothing',
					'product_click_action'  => 'go_to_product_page',
					'animation_type'        => 'none',
					'animation_loop_delay'  => 0,
					'disable_coupon_field'  => false,
					'pricing_basis'         => Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE,
					'trigger_settings'      => array(
						'trigger_type'                => 'only_campaign_products',
						'trigger_ids'                 => array(),
						'trigger_exclude_product_ids' => array(),
					),
					'css_class'             => '',
					'css_id'                => '',
				);
				$defaults['text_settings']      = array(
					'heading'               => __( 'Special Offer', 'revenue' ),
					'subheading'            => '',
					'button_text'           => __( 'Add to Cart', 'revenue' ),
					'badge_text'            => __( 'Save {discount_value}', 'revenue' ),
					'free_shipping_message' => __( 'Free Shipping', 'revenue' ),
				);
				$defaults['countdown_settings'] = array(
					'enabled'          => false,
					'duration_minutes' => 0,
					'message'          => __( 'Hurry up! Offer ends in:', 'revenue' ),
				);

				return $defaults;
	}

	public function normalize_args( $args, $is_update = false ) {
		$args     = parent::normalize_args( $args, $is_update );
		$defaults = $this->get_create_defaults( $args );
		$args     = $this->merge_default_groups( $args, $defaults, array( 'campaign_settings', 'design_settings', 'text_settings', 'countdown_settings' ) );

		$args['campaign_settings']['pricing_basis'] = Campaign_Pricing_Util::normalize_price_basis(
			(string) ( $args['campaign_settings']['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE )
		);

		return $args;
	}

	public function prepare_response( array $campaign ): array {
		$campaign = parent::prepare_response( $campaign );
		$defaults = $this->get_create_defaults( $campaign );

		$campaign = $this->merge_default_groups(
			$campaign,
			$defaults,
			array( 'campaign_settings', 'design_settings', 'text_settings', 'countdown_settings' )
		);

		$settings = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] )
			? $campaign['campaign_settings']
			: array();

		$helper = $this->campaign_data_helper();

		$trigger_defaults             = is_array( $defaults['campaign_settings']['trigger_settings'] ?? null )
			? $defaults['campaign_settings']['trigger_settings']
			: array();
		$settings['trigger_settings'] = Campaign_Data_Helper::instance()->normalize_trigger_settings(
			is_array( $settings['trigger_settings'] ?? null ) ? $settings['trigger_settings'] : array(),
			$trigger_defaults,
			'specific_products'
		);

		$promotion_offers = is_array( $settings['promotion_offers'] ?? null ) ? $settings['promotion_offers'] : array();

		// Test for offers that actually carry products, not just a non-empty array: get_create_defaults()
		// seeds one empty offer row, and the flatten below would overwrite $settings['products'] with it.
		$has_populated_offers = false;
		foreach ( $promotion_offers as $offer ) {
			if ( is_array( $offer ) && ! empty( $offer['products'] ) ) {
				$has_populated_offers = true;
				break;
			}
		}

		if ( ! $has_populated_offers && ! empty( $settings['products'] ) ) {
			$promotion_offers = array();
			$offer_id         = 1;
			foreach ( (array) $settings['products'] as $product ) {
				if ( ! is_array( $product ) ) {
					continue;
				}

				$product_id   = (int) ( $product['product_id'] ?? $product['id'] ?? 0 );
				$variation_id = (int) ( $product['variation_id'] ?? 0 );
				if ( ! $product_id && ! $variation_id ) {
					continue;
				}

				$promotion_offers[] = array(
					'id'             => $offer_id,
					'products'       => array(
						array(
							'id'           => $product_id ?: $variation_id,
							'product_id'   => $product_id,
							'variation_id' => $variation_id,
						),
					),
					'quantity'       => max( 1, (int) ( $product['quantity'] ?? 1 ) ),
					'discount_type'  => $product['discount_type'] ?? 'percentage',
					'discount_value' => (float) ( $product['discount_value'] ?? 0 ),
					'badge'          => (string) ( $product['badge'] ?? '' ),
				);
				++$offer_id;
			}
		}

		$settings['promotion_offers'] = Normal_Legacy_Compatibility::hydrate_promotion_offers_for_response( $promotion_offers );
		$settings['products']         = Normal_Legacy_Compatibility::flatten_promotion_offers_to_products( $settings['promotion_offers'] );

		if ( empty( $settings['products'] ) ) {
			$settings['products'] = $helper->hydrate_product_rows( (array) ( $settings['products'] ?? array() ), true );
		}

		if ( ! empty( $settings['offer_all'] ) && is_array( $settings['offer_all'] ) ) {
			$offer_all_fields      = $helper->normalize_discount_fields(
				(string) ( $settings['offer_all']['offer_type'] ?? $settings['offer_all']['discount_type'] ?? 'percentage' ),
				$settings['offer_all']['offer_value'] ?? $settings['offer_all']['discount_value'] ?? 0
			);
			$settings['offer_all'] = array(
				'offer_type'  => $offer_all_fields['type'],
				'offer_value' => $offer_all_fields['value'],
			);
		}

		$campaign['campaign_settings'] = $settings;

		$design_settings = is_array( $campaign['design_settings'] ?? null ) ? $campaign['design_settings'] : array();
		if ( empty( $design_settings['template_id'] ) && ! empty( $campaign['template_id'] ) ) {
			$design_settings['template_id'] = sanitize_key( (string) $campaign['template_id'] );
		}
		$campaign['design_settings'] = $design_settings;

		$campaign['display_in_items'] = $helper->hydrate_display_in_items(
			$settings['trigger_settings']
		);

		if ( empty( $campaign['campaign_trigger_items'] ) && ! empty( $settings['trigger_settings']['trigger_ids'] ) ) {
			$campaign['campaign_trigger_items'] = Campaign_Data_Helper::instance()->build_db_trigger_rows( $settings['trigger_settings'] );
		}

		return $campaign;
	}

	public function get_owned_display_product_rows( array $campaign ): array {
		$settings = is_array( $campaign['campaign_settings'] ?? null )
			? $campaign['campaign_settings']
			: array();

		$products = (array) ( $settings['products'] ?? array() );

		if ( empty( $products ) ) {
			$products = Normal_Legacy_Compatibility::flatten_promotion_offers_to_products(
				(array) ( $settings['promotion_offers'] ?? array() )
			);
		}

		return $products;
	}

	private function campaign_data_helper(): Campaign_Data_Helper {
		return Campaign_Data_Helper::instance();
	}



	public function apply_cart_rules( \WC_Cart $cart, array $campaign ) {
		foreach ( $cart->get_cart() as $key => $cart_item ) {
			if ( isset( $cart_item['revx_campaign_id'] ) && (int) $cart_item['revx_campaign_id'] === (int) $campaign['id'] ) {
				$cart_item = Campaign_Pricing_Util::save_pre_discount_prices( $cart, $key, $cart_item );
				$this->set_price_on_cart( $cart->cart_contents[ $key ], $cart_item['revx_campaign_id'], $campaign );
			}
		}
	}


	public function get_type() {
		return 'normal_discount';
	}

	/**
	 * Initializes the class.
	 */
	public function init() {
		// Set Discounted Price on Cart Before Calculate Totals.
		add_action( 'revenue_campaign_normal_discount_before_calculate_cart_totals', array( $this, 'set_price_on_cart' ), 10, 2 );
		add_filter( 'revenue_campaign_normal_discount_cart_item_price', array( $this, 'cart_item_price' ), 9999, 2 );
		add_filter( 'revenue_normal_discount_template_view_model', array( Normal_Legacy_Compatibility::class, 'adjust_normal_view_model' ), 10, 2 );
	}

	/**
	 * Retrieves the offer products for a given campaign.
	 *
	 * @param int $campaign_id The ID of the campaign.
	 * @return array An array of offer product data.
	 */
	public function get_offer_products( $campaign_id ) {
		$offer_data = array();
		$offers     = $this->get_discount_rules( (int) $campaign_id );

		foreach ( $offers as $offer ) {
			$offered_product_ids = $offer['products'] ?? array();
			$offer_qty           = $offer['quantity'] ?? '';
			$offer_value         = $offer['value'] ?? '';
			$offer_type          = $offer['type'] ?? '';

			foreach ( $offered_product_ids as $offer_product_id ) {
				$offered_product = wc_get_product( $offer_product_id );
				if ( ! $offered_product || ! $offered_product->is_in_stock() ) {
					continue;
				}
				if ( revenue()->is_hide_product( $campaign_id, $offer_product_id ) ) {
					continue;
				}

				$image = wp_get_attachment_image_src( get_post_thumbnail_id( $offered_product->get_id() ), 'single-post-thumbnail' ) ?: array( wc_placeholder_img_src() );

				$offer_data[] = array(
					'title'          => $offered_product->get_title(),
					'thumbnail'      => $image[0],
					'regular_price'  => $offered_product->get_regular_price(),
					'sale_price'     => $offered_product->get_sale_price(),
					'min_qty'        => $offer_qty,
					'discount_type'  => $offer_type,
					'discount_value' => $offer_value,
				);
			}
		}

		return $offer_data;
	}

	/**
	 * Set Price on Cart
	 *
	 * @param array $cart_item Cart Item.
	 * @param int   $campaign_id Campaign ID.
	 * @return void
	 */
	public function set_price_on_cart( $cart_item, $campaign_id, $campaign = null ) {
		$prices        = $this->resolve_cart_unit_prices( $cart_item, $campaign );
		$offered_price = apply_filters( 'revenue_campaign_normal_discount_price', $prices['offered'], $prices['product_id'] );
		Campaign_Pricing_Util::apply_cart_product_prices( $cart_item['data'], $offered_price, $prices['compare_at'] );
	}

	/**
	 * Resolve pre-tax compare-at and offered unit prices for a cart line.
	 *
	 * @param array      $cart_item Cart item.
	 * @param array|null $campaign  Optional campaign payload.
	 * @return array{compare_at:float,offered:float,product_id:int}
	 */
	private function resolve_cart_unit_prices( array $cart_item, $campaign = null ): array {
		$campaign_id = intval( $cart_item['revx_campaign_id'] );
		$offers      = $this->get_discount_rules( $campaign_id );
		$product_id  = $cart_item['variation_id'] ? $cart_item['variation_id'] : $cart_item['product_id'];

		if ( ! is_array( $campaign ) ) {
			$campaign = revenue()->get_campaign_data( $campaign_id );
		}
		$price_basis    = is_array( $campaign )
			? Campaign_Pricing_Util::pricing_basis_from_campaign( $campaign )
			: Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE;
		$filtered_price = Campaign_Pricing_Util::resolve_campaign_base_price( $cart_item, $price_basis );
		$offered_price  = $filtered_price;

		if ( is_array( $offers ) ) {
			$offer_type  = '';
			$offer_value = '';

			// Flat per-product discount: a rule's "quantity" is the row's default add-to-cart quantity,
			// not a threshold, so it must not gate whether the offer applies.
			foreach ( $offers as $offer ) {
				if ( $this->discount_rule_applies_to_cart_item( $offer, $cart_item ) ) {
					$offer_type  = isset( $offer['type'] ) ? $offer['type'] : '';
					$offer_value = isset( $offer['value'] ) ? $offer['value'] : '';
				}
			}

			if ( $offer_type && ( 'free' === $offer_type || \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::sets_price( $offer_type ) || $offer_value ) ) {
				$offered_price = revenue()->calculate_campaign_offered_price(
					$offer_type,
					$offer_value,
					$filtered_price
				);
			}
		}

		return array(
			'compare_at' => $filtered_price,
			'offered'    => $offered_price,
			'product_id' => (int) $product_id,
		);
	}

	/**
	 * Get Discounted Price
	 *
	 * @param array $cart_item Cart Item.
	 * @return float
	 */
	public function get_discounted_price( $cart_item ) {
		$prices        = $this->resolve_cart_unit_prices( $cart_item );
		$offered_price = apply_filters( 'revenue_campaign_normal_discount_price', $prices['offered'], $prices['product_id'] );
		$product       = $cart_item['data'];
		$tax_display   = get_option( 'woocommerce_tax_display_cart', 'incl' );

		if ( 'incl' === $tax_display ) {
			$offered_price = wc_get_price_including_tax( $product, array( 'price' => $offered_price ) );
		} else {
			$offered_price = wc_get_price_excluding_tax( $product, array( 'price' => $offered_price ) );
		}

		return $offered_price;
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
			$campaign = revenue()->get_campaign_data( (int) $cart_item['revx_campaign_id'] );
			if ( is_array( $campaign ) && ! Campaign_Service::instance()->is_campaign_eligible( $campaign ) ) {
				return $subtotal;
			}
			$prices  = $this->resolve_cart_unit_prices( $cart_item );
			$offered = apply_filters( 'revenue_campaign_normal_discount_price', $prices['offered'], $prices['product_id'] );

			return Campaign_Pricing_Util::format_cart_item_price_html(
				$cart_item['data'],
				$prices['compare_at'],
				$offered
			);
		}

		return $subtotal;
	}

	private function get_discount_rules( int $campaign_id ): array {
		$campaign = revenue()->get_campaign_data( $campaign_id );
		if ( ! is_array( $campaign ) ) {
			return array();
		}

		return $this->cart_get_campaign_discount_rules( $campaign );
	}

	protected function cart_get_campaign_discount_rules( array $campaign ): array {
		return \Revenue\Includes\Utils\Campaign_Cart_Rules_Util::get_discount_rules_from_campaign( $campaign );
	}

	private function discount_rule_applies_to_cart_item( array $rule, array $cart_item ): bool {
		return \Revenue\Includes\Utils\Campaign_Cart_Rules_Util::discount_rule_applies_to_product(
			$rule,
			(int) ( $cart_item['product_id'] ?? 0 ),
			(int) ( $cart_item['variation_id'] ?? 0 )
		);
	}

	/**
	 * Add normal discount product to the cart.
	 *
	 * @param array $context Normalized add-to-cart context.
	 * @return mixed
	 */
	public function add_campaign_to_cart( array $context ) {
		$campaign                   = (array) ( $context['campaign'] ?? array() );
		$campaign_id                = (string) ( $context['campaign_id'] ?? '' );
		$product_id                 = (int) ( $context['product_id'] ?? 0 );
		$quantity                   = (int) ( $context['quantity'] ?? 1 );
		$variation_id               = (int) ( $context['variation_id'] ?? 0 );
		$attributes                 = (array) ( $context['attributes'] ?? array() );
		$cart_item_data             = (array) ( $context['cart_item_data'] ?? array() );
		$posted_products            = (array) ( $context['posted_products'] ?? array() );
		$status                     = false;
		$normalized_posted_products = $this->validate_and_normalize_posted_products( $posted_products, $campaign );

		if ( is_wp_error( $normalized_posted_products ) ) {
			return $normalized_posted_products;
		}

		$normalized_posted_products = is_array( $normalized_posted_products ) ? $normalized_posted_products : array();
		$offers                     = \Revenue\Includes\Utils\Campaign_Cart_Rules_Util::get_campaign_discount_rules( $campaign );

		if ( ! empty( $normalized_posted_products ) ) {
			// Each posted row is scoped to its own single-variation rule and matched independently;
			// matching one "leading" offer would drop every other row.
			$added_any = false;
			foreach ( $normalized_posted_products as $posted_product ) {
				$p_id = (int) ( $posted_product['product_id'] ?? 0 );
				if ( $p_id <= 0 ) {
					continue;
				}

				$p_qty  = max( 1, (int) ( $posted_product['quantity'] ?? 1 ) );
				$p_vid  = (int) ( $posted_product['variation_id'] ?? 0 );
				$p_attr = (array) ( $posted_product['selected_attributes'] ?? array() );

				$row_matches = false;
				foreach ( $offers as $offer ) {
					if ( \Revenue\Includes\Utils\Campaign_Cart_Rules_Util::discount_rule_applies_to_product( $offer, $p_id, $p_vid ) ) {
						$row_matches = true;
						break;
					}
				}
				if ( ! $row_matches ) {
					continue;
				}

				$row_status = WC()->cart->add_to_cart( $p_id, $p_qty, $p_vid, $p_attr, $cart_item_data );
				if ( $row_status ) {
					$status    = $row_status;
					$added_any = true;
				}
			}

			if ( $added_any ) {
				revenue()->increment_campaign_add_to_cart_count( $campaign_id );
			}
		} else {
			foreach ( $offers as $offer ) {
				if ( ! \Revenue\Includes\Utils\Campaign_Cart_Rules_Util::discount_rule_applies_to_product( $offer, $product_id, $variation_id ) ) {
					continue;
				}

				$offer_qty = (int) ( $offer['quantity'] ?? 1 );
				$offer_qty = max( 1, (int) apply_filters( 'revenue_campaign_offer_quantity', $offer_qty, $quantity, $campaign ) );

				$status = WC()->cart->add_to_cart( $product_id, $offer_qty, $variation_id, $attributes, $cart_item_data );
				revenue()->increment_campaign_add_to_cart_count( $campaign_id );
				break;
			}
		}

		if ( $status ) {
			do_action( 'revenue_item_added_to_cart', $status, $product_id, $campaign_id );
		}

		return $status;
	}

	/**
	 * Validate and normalize posted products payload for secure multi-row add-to-cart.
	 *
	 * @param array $posted_products Raw posted products.
	 * @param array $campaign Campaign context.
	 * @return array|\WP_Error
	 */
	private function validate_and_normalize_posted_products( array $posted_products, array $campaign ) {
		if ( empty( $posted_products ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $posted_products as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$p_id   = absint( $row['product_id'] ?? 0 );
			$p_qty  = max( 1, absint( $row['quantity'] ?? 1 ) );
			$p_vid  = absint( $row['variation_id'] ?? 0 );
			$p_attr = isset( $row['selected_attributes'] ) ? (array) $row['selected_attributes'] : array();

			if ( $p_id <= 0 ) {
				continue;
			}

			if ( $p_vid > 0 ) {
				$variation = wc_get_product( $p_vid );
				if ( ! $variation || ! $variation->is_type( 'variation' ) ) {
					return new \WP_Error( 'invalid_variation', __( 'Invalid variation in request.', 'revenue' ) );
				}

				$parent_id = (int) $variation->get_parent_id();
				if ( $parent_id <= 0 || $parent_id !== $p_id ) {
					return new \WP_Error( 'invalid_variation_parent', __( 'Variation does not belong to the selected product.', 'revenue' ) );
				}
			}

			$normalized[] = array(
				'product_id'          => $p_id,
				'quantity'            => $p_qty,
				'variation_id'        => $p_vid,
				'selected_attributes' => revenue()->sanitize_posted_attributes( $p_attr ),
			);
		}

		if ( empty( $normalized ) ) {
			return new \WP_Error( 'invalid_products', __( 'No valid products found in request.', 'revenue' ) );
		}

		$rules = \Revenue\Includes\Utils\Campaign_Cart_Rules_Util::get_campaign_discount_rules( $campaign );
		foreach ( $normalized as $row ) {
			$matches_rule = false;
			foreach ( $rules as $rule ) {
				if ( \Revenue\Includes\Utils\Campaign_Cart_Rules_Util::discount_rule_applies_to_product( $rule, (int) $row['product_id'], (int) $row['variation_id'] ) ) {
					$matches_rule = true;
					break;
				}
			}

			if ( ! $matches_rule ) {
				return new \WP_Error( 'product_out_of_scope', __( 'Posted product is not eligible for this bundle.', 'revenue' ) );
			}
		}

		return $normalized;
	}
}
