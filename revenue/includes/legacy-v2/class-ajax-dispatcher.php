<?php
/**
 * Central AJAX Dispatcher for Legacy V2 vs Native V3.
 *
 * @package Revenue\Includes\Legacy_V2
 */

namespace Revenue\Includes\Legacy_V2;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;
use Revenue\Includes\Utils\Campaign_Cart_Request;

class Legacy_V2_Ajax_Dispatcher {

	/**
	 * Singleton instance.
	 *
	 * @var Legacy_V2_Ajax_Dispatcher|null
	 */
	private static $instance = null;

	/**
	 * Get instance.
	 *
	 * @return Legacy_V2_Ajax_Dispatcher
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Initialize dispatcher hooks.
	 * Note: Revenue_Ajax is the single owner callback for WordPress AJAX hooks.
	 */
	public function init() {
		// Single owner callback pattern: Revenue_Ajax routes to this dispatcher.
	}

	/**
	 * Dispatch legacy V2 add_to_cart programmatically.
	 *
	 * @param array $request Unslashed request payload.
	 * @return array|WP_Error
	 */
	public function dispatch_legacy_add_to_cart( array $request ) {
		$request = Campaign_Cart_Request::sanitize( $request );
		if ( is_wp_error( $request ) ) {
			return $request;
		}

		$product_id   = isset( $request['productId'] ) ? (int) $request['productId'] : ( isset( $request['product_id'] ) ? (int) $request['product_id'] : 0 );
		$campaign_id  = isset( $request['campaignId'] ) ? (int) $request['campaignId'] : ( isset( $request['campaign_id'] ) ? (int) $request['campaign_id'] : 0 );
		$quantity     = isset( $request['quantity'] ) ? max( 1, (int) $request['quantity'] ) : 1;
		$variation_id = isset( $request['variationId'] ) ? (int) $request['variationId'] : ( isset( $request['variation_id'] ) ? (int) $request['variation_id'] : 0 );
		$attributes   = $request['selectedAttr'] ?? $request['selected_attributes'] ?? array();

		if ( ! $campaign_id ) {
			return new WP_Error( 'invalid_campaign_id', __( 'Invalid campaign ID.', 'revenue' ), array( 'status' => 400 ) );
		}

		if (
			! \Revenue\Includes\Campaigns\Campaign_Runnable::is_id_eligible( $campaign_id )
		) {
			return new WP_Error(
				'campaign_unavailable',
				__( 'This offer is not available right now.', 'revenue' ),
				array( 'status' => 400 )
			);
		}

		$raw_campaign  = Legacy_V2_Repository::get_campaign( $campaign_id );
		$campaign_meta = Legacy_V2_Repository::get_campaign_meta( $campaign_id );
		$campaign      = is_array( $raw_campaign ) ? array_merge( $raw_campaign, $campaign_meta ) : array();
		if ( $campaign ) {
			// V2 stores include/exclude products in a separate table, not campaign meta.
			$campaign['campaign_trigger_items']         = Legacy_V2_Repository::get_campaign_triggers( $campaign_id );
			$campaign['campaign_trigger_exclude_items'] = Legacy_V2_Repository::get_campaign_trigger_excludes( $campaign_id );
		}

		$campaign_type             = $campaign['campaign_type'] ?? '';
		$has_free_shipping_enabled = $campaign['free_shipping_enabled'] ?? 'no';
		$offers                    = $campaign['offers'] ?? array();
		$offer_index               = $request['offer_index'] ?? $request['index'] ?? $request['offerIndex'] ?? '';
		$tier_index                = isset( $request['tier_index'] ) ? (int) $request['tier_index'] : 0;

		$cart_item_data = array(
			'_revenue_runtime'     => 'v2',
			'_revenue_campaign_id' => $campaign_id,
			'rev_is_free_shipping' => $has_free_shipping_enabled,
			'revx_campaign_id'     => $campaign_id,
			'revx_campaign_type'   => $campaign_type,
			'revx_offer_index'     => $offer_index,
			'revx_tier_index'      => $tier_index,
		);

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return new WP_Error( 'woocommerce_missing', __( 'WooCommerce cart is unavailable.', 'revenue' ), array( 'status' => 400 ) );
		}

		// Validate every volume row before any provider or cart callback can mutate the cart.
		if ( 'volume_discount' === $campaign_type ) {
			$volume_campaign = Volume_Discount_Eligibility::get_campaign( $campaign_id );
			$rows            = ! empty( $request['products'] ) ? $request['products'] : array(
				array( 'product_id' => $product_id, 'variation_id' => $variation_id, 'quantity' => $quantity ),
			);
			if ( ! is_array( $rows ) || ! $rows ) {
				return new WP_Error( 'legacy_invalid_selection', __( 'This product is not available in this offer.', 'revenue' ), array( 'status' => 400 ) );
			}
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) || (int) ( $row['quantity'] ?? $quantity ) <= 0
					|| ! Volume_Discount_Eligibility::is_eligible( $volume_campaign, $row['product_id'] ?? 0, $row['variation_id'] ?? 0 ) ) {
					return new WP_Error( 'legacy_invalid_selection', __( 'This product is not available in this offer.', 'revenue' ), array( 'status' => 400 ) );
				}
			}
		}

		// Pro campaign provider dispatch filter (e.g. FBT, Mix & Match, Spending Goal)
		$provider_status = apply_filters(
			'revenue_campaign_add_to_cart_dispatch',
			null,
			$campaign,
			array(
				'product_id'                => $product_id,
				'campaign_id'               => $campaign_id,
				'quantity'                  => $quantity,
				'variation_id'              => $variation_id,
				'attributes'                => $attributes,
				'offers'                    => $offers,
				'cart_item_data'            => $cart_item_data,
				'has_free_shipping_enabled' => $has_free_shipping_enabled,
				'request'                   => $request,
			)
		);

		if ( null !== $provider_status ) {
			if ( is_wp_error( $provider_status ) ) {
				return $provider_status;
			}
			if ( ! $provider_status ) {
				return new WP_Error( 'legacy_add_to_cart_failed', __( 'Could not add legacy item to cart.', 'revenue' ), array( 'status' => 400 ) );
			}
			return $this->add_to_cart_response( $provider_status, $campaign, $request );
		}

		$is_new_version = isset( $request['products'] ) && ! empty( $request['products'] );
		$status         = false;

		if ( 'buy_x_get_y' === $campaign_type ) {
			$bxgy_data         = isset( $request['bxgy_data'] ) ? array_map( 'sanitize_text_field', (array) $request['bxgy_data'] ) : array();
			$bxgy_trigger_data = isset( $request['bxgy_trigger_data'] ) ? array_map( 'sanitize_text_field', (array) $request['bxgy_trigger_data'] ) : array();
			$bxgy_offer_data   = isset( $request['bxgy_offer_data'] ) ? array_map( 'sanitize_text_field', (array) $request['bxgy_offer_data'] ) : array();

			$trigger_product_relation = $campaign['campaign_trigger_relation'] ?? 'or';
			if ( empty( $trigger_product_relation ) ) {
				$trigger_product_relation = 'or';
			}

			$is_category   = ( 'category' === ( $campaign['campaign_trigger_type'] ?? '' ) ) || ( 'all_products' === ( $campaign['campaign_trigger_type'] ?? '' ) );
			$trigger_items = Campaign_Runtime_Bootstrap::get_legacy_functions()->getTriggerProductsData( $campaign['campaign_trigger_items'] ?? array(), $trigger_product_relation, $product_id, $is_category );

			$trigger_product_ids = array();
			$trigger_product_qty = array();
			foreach ( $trigger_items as $titem ) {
				$trigger_product_ids[ $titem['item_id'] ] = $bxgy_trigger_data[ $titem['item_id'] ] ?? 1;
				$trigger_product_qty[ $titem['item_id'] ] = $titem['quantity'];
			}

			$x_products = array();
			$y_products = array();
			$offered_product_ids = array();
			foreach ( (array) $offers as $offer ) {
				$offered_product_ids = array_merge( $offered_product_ids, array_map( 'absint', (array) ( $offer['products'] ?? array() ) ) );
			}

			if ( $is_new_version && is_array( $request['products'] ) ) {
				foreach ( $request['products'] as $raw_p_data ) {
					if ( ! is_array( $raw_p_data ) || ! isset( $raw_p_data['product_id'] ) ) {
						continue;
					}
					$p_item = array(
						'product_id'          => absint( $raw_p_data['product_id'] ),
						'is_x_product'        => isset( $raw_p_data['is_x_product'] ) ? sanitize_text_field( $raw_p_data['is_x_product'] ) : 'no',
						'quantity'            => isset( $raw_p_data['quantity'] ) ? absint( $raw_p_data['quantity'] ) : 1,
						'variation_id'        => isset( $raw_p_data['variation_id'] ) ? absint( $raw_p_data['variation_id'] ) : 0,
						'selected_attributes' => $raw_p_data['selected_attributes'] ?? array(),
					);
					$product = wc_get_product( $p_item['product_id'] );
					$variation = $p_item['variation_id'] ? wc_get_product( $p_item['variation_id'] ) : null;
					$is_trigger = 'yes' === $p_item['is_x_product'];
					$is_offered = in_array( $p_item['variation_id'] ?: $p_item['product_id'], $offered_product_ids, true );
					if ( ! $is_offered && ! $p_item['variation_id'] && $product && $product->is_type( 'variation' ) ) {
						$is_offered = in_array( $product->get_parent_id(), $offered_product_ids, true );
					}
					if ( $p_item['variation_id'] && $variation && (int) $variation->get_parent_id() === $p_item['product_id'] ) {
						$is_offered = $is_offered || in_array( $p_item['product_id'], $offered_product_ids, true );
					}
					if (
						! $product || ! $p_item['quantity']
						|| ( $p_item['variation_id'] && ( ! $variation || ! $variation->is_type( 'variation' ) || (int) $variation->get_parent_id() !== $p_item['product_id'] ) )
						|| ( $is_trigger ? ! isset( $trigger_product_ids[ $p_item['product_id'] ] ) : ! $is_offered )
					) {
						// Validate every posted row before adding any trigger or its linked offers.
						return new WP_Error( 'legacy_invalid_selection', __( 'This product is not available in this offer.', 'revenue' ), array( 'status' => 400 ) );
					}

					if ( $is_trigger ) {
						$trigger_product_ids[ $p_item['product_id'] ] = max( $trigger_product_ids[ $p_item['product_id'] ], $p_item['quantity'] );
						foreach ( $trigger_items as $titem ) {
							if ( $titem['item_id'] == $p_item['product_id'] ) {
								$bxgy_trigger_data[ $titem['item_id'] ] = max( $bxgy_trigger_data[ $titem['item_id'] ] ?? 1, $p_item['quantity'] );
								break;
							}
						}
						$x_products[ $p_item['product_id'] ] = $p_item;
					} else {
						$y_products[ $p_item['product_id'] ] = $p_item;
					}
				}
			}

			$parent_keys    = array();
			$cart_item_data = array_merge(
				$cart_item_data,
				array(
					'revx_bxgy_trigger_products' => $bxgy_trigger_data,
					'revx_bxgy_items'            => array(),
					'revx_offer_data'            => $offers,
					'revx_offer_products'        => $bxgy_offer_data,
					'revx_bxgy_all_triggers_key' => array(),
					'revx_required_qty'          => 1,
				)
			);

			if ( $is_new_version ) {
				$cart_item_data['revx_y_products'] = $y_products;
			}

			$all_passed = true;
			$i          = 0;
			foreach ( $trigger_product_ids as $id => $qty ) {
				++$i;
				$cart_item_data['revx_required_qty'] = $trigger_product_qty[ $id ] ?? 1;
				$current_variation_id                = 0;
				$current_attributes                  = array();

				if ( $is_new_version && isset( $x_products[ $id ] ) ) {
					$t_product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
					if ( $t_product && $t_product->is_type( 'variable' ) ) {
						$current_variation_id = $x_products[ $id ]['variation_id'];
						$current_attributes   = $x_products[ $id ]['selected_attributes'] ?? array();
					}
				}

				if ( count( $trigger_product_ids ) === $i ) {
					$cart_item_data['revx_bxgy_last_trigger']     = true;
					$cart_item_data['revx_bxgy_all_triggers_key'] = $parent_keys;
				}

				$added_key = WC()->cart->add_to_cart( $id, $qty, $current_variation_id, $current_attributes, $cart_item_data );
				if ( $added_key ) {
					$parent_keys[] = $added_key;
					$status        = $added_key;
					do_action( 'revenue_item_added_to_cart', $added_key, $id, $campaign_id );
				} else {
					$all_passed = false;
				}
			}

			if ( $all_passed ) {
				do_action( 'revenue_campaign_buy_x_get_y_after_added_trigger_products', $parent_keys, $cart_item_data, $trigger_product_ids );
			} else {
				$status = false;
			}

			Campaign_Runtime_Bootstrap::get_legacy_functions()->increment_campaign_add_to_cart_count( $campaign_id, $product_id );
		} elseif ( 'free_shipping_bar' === $campaign_type ) {
			$cart_item_data['revx_free_shipping_bar_upsell'] = 'yes';
			$status = WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $attributes, $cart_item_data );
			if ( $status ) {
				Campaign_Runtime_Bootstrap::get_legacy_functions()->increment_campaign_add_to_cart_count( $campaign_id, $product_id );
				do_action( 'revenue_item_added_to_cart', $status, $product_id, $campaign_id );
			}
		} elseif ( 'volume_discount' === $campaign_type ) {
			if ( ! empty( $offer_index ) ) {
				$cart_item_data['revx_offer_index'] = absint( $offer_index );
			}
			if ( $is_new_version && is_array( $request['products'] ) ) {
				$cart_item_data['revx_multiple_variation'] = 'yes';
				foreach ( $request['products'] as $p_data ) {
					$pid    = isset( $p_data['product_id'] ) ? absint( $p_data['product_id'] ) : 0;
					$qty    = isset( $p_data['quantity'] ) ? absint( $p_data['quantity'] ) : $quantity;
					$var_id = isset( $p_data['variation_id'] ) ? absint( $p_data['variation_id'] ) : 0;
					$attrs  = $p_data['selected_attributes'] ?? array();
					$status = WC()->cart->add_to_cart( $pid, $qty, $var_id, $attrs, $cart_item_data );
				}
			} else {
				// V2 uses the requested quantity for a single-product volume add.
				$status = WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $attributes, $cart_item_data );
			}
			if ( $status ) {
				Campaign_Runtime_Bootstrap::get_legacy_functions()->increment_campaign_add_to_cart_count( $campaign_id, $product_id );
				do_action( 'revenue_item_added_to_cart', $status, $product_id, $campaign_id );
			}
		} elseif ( 'normal_discount' === $campaign_type ) {
			// Preserve V2's per-offer add attempts and quantity semantics.
			foreach ( (array) $offers as $offer ) {
				$offer_qty = isset( $offer['quantity'] ) ? (int) $offer['quantity'] : 1;
				foreach ( (array) ( $offer['products'] ?? array() ) as $offered_product_id ) {
					$offered_product_id = (int) $offered_product_id;
					$offered_product    = wc_get_product( $offered_product_id );
					if ( ! $offered_product ) {
						continue;
					}
					$is_qty_on = 'yes' === ( $campaign['quantity_selector_enabled'] ?? 'no' );
					$final_qty = $is_qty_on ? max( $quantity, $offer_qty ) : $offer_qty;
					if ( $offered_product->get_parent_id() && $offered_product_id === $variation_id ) {
						$status = WC()->cart->add_to_cart( $product_id, $final_qty, $variation_id, $attributes, $cart_item_data );
					} elseif ( $product_id === $offered_product_id ) {
						$status = WC()->cart->add_to_cart( $product_id, $final_qty, 0, array(), $cart_item_data );
					} else {
						continue;
					}
					Campaign_Runtime_Bootstrap::get_legacy_functions()->increment_campaign_add_to_cart_count( $campaign_id );
				}
			}
			if ( $status ) {
				do_action( 'revenue_item_added_to_cart', $status, $product_id, $campaign_id );
			}
		} else {
			// Generic legacy campaign fallback.
			$matched_offer = array();
			foreach ( (array) $offers as $offer ) {
				foreach ( (array) ( $offer['products'] ?? array() ) as $offered_product_id ) {
					$offered_product_id = (int) $offered_product_id;
					if ( ( $variation_id && $offered_product_id === $variation_id ) || ( ! $variation_id && $offered_product_id === $product_id ) ) {
						$matched_offer = $offer;
						break 2;
					}
				}
			}
			$offer_qty = isset( $matched_offer['quantity'] ) ? (int) $matched_offer['quantity'] : 1;
			if ( $offer_qty <= 0 ) {
				$offer_qty = 1;
			}
			$is_qty_on = ( $campaign['quantity_selector_enabled'] ?? 'no' ) === 'yes';
			$final_qty = $is_qty_on ? max( $quantity, $offer_qty ) : $offer_qty;

			if ( $matched_offer ) {
				$status = WC()->cart->add_to_cart( $product_id, $final_qty, $variation_id, $attributes, $cart_item_data );
			}
			if ( $status ) {
				Campaign_Runtime_Bootstrap::get_legacy_functions()->increment_campaign_add_to_cart_count( $campaign_id, $product_id );
				do_action( 'revenue_item_added_to_cart', $status, $product_id, $campaign_id );
			}
		}

		if ( $status ) {
			return $this->add_to_cart_response( $status, $campaign, $request );
		}

		return new WP_Error( 'legacy_add_to_cart_failed', __( 'Could not add legacy item to cart.', 'revenue' ), array( 'status' => 400 ) );
	}

	/**
	 * Dispatch legacy V2 add_bundle_to_cart programmatically.
	 *
	 * @param array $request Unslashed request payload.
	 * @return array|WP_Error
	 */
	public function dispatch_legacy_add_bundle_to_cart( array $request ) {
		$request = Campaign_Cart_Request::sanitize( $request );
		if ( is_wp_error( $request ) ) {
			return $request;
		}

		$campaign_id = isset( $request['campaignId'] ) ? (int) $request['campaignId'] : ( isset( $request['campaign_id'] ) ? (int) $request['campaign_id'] : 0 );
		$quantity    = isset( $request['quantity'] ) ? max( 1, (int) $request['quantity'] ) : 1;

		if ( ! $campaign_id ) {
			return new WP_Error( 'invalid_campaign_id', __( 'Invalid campaign ID.', 'revenue' ), array( 'status' => 400 ) );
		}

		if (
			! \Revenue\Includes\Campaigns\Campaign_Runnable::is_id_eligible( $campaign_id )
		) {
			return new WP_Error(
				'campaign_unavailable',
				__( 'This offer is not available right now.', 'revenue' ),
				array( 'status' => 400 )
			);
		}

		$raw_campaign  = Legacy_V2_Repository::get_campaign( $campaign_id );
		$campaign_meta = Legacy_V2_Repository::get_campaign_meta( $campaign_id );
		$campaign      = is_array( $raw_campaign ) ? array_merge( $campaign_meta, $raw_campaign ) : array();
		if ( 'bundle_discount' !== ( $campaign['campaign_type'] ?? '' ) ) {
			return new WP_Error( 'campaign_unavailable', __( 'This offer is not available right now.', 'revenue' ), array( 'status' => 400 ) );
		}

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return new WP_Error( 'woocommerce_missing', __( 'WooCommerce cart is unavailable.', 'revenue' ), array( 'status' => 400 ) );
		}

		foreach ( array( 'campaign_start_date_time', 'campaign_end_date_time' ) as $date_field ) {
			if ( empty( $campaign[ $date_field ] ) ) {
				unset( $campaign[ $date_field ] );
			}
		}
		$legacy_functions = Campaign_Runtime_Bootstrap::get_legacy_functions();
		try {
			$eligible = $legacy_functions->is_campaign_eligible( $campaign );
		} catch ( \Exception $exception ) {
			$eligible = false;
		}
		if ( ! $eligible ) {
			return new WP_Error( 'campaign_unavailable', __( 'This offer is not available right now.', 'revenue' ), array( 'status' => 400 ) );
		}

		$campaign['campaign_trigger_items']         = Legacy_V2_Repository::get_campaign_triggers( $campaign_id );
		$campaign['campaign_trigger_exclude_items'] = Legacy_V2_Repository::get_campaign_trigger_excludes( $campaign_id );
		$selection                                  = Bundle_Discount_Selection::resolve( $campaign, $request );
		if ( null === $selection ) {
			return new WP_Error( 'legacy_invalid_selection', __( 'This product is not available in this offer.', 'revenue' ), array( 'status' => 400 ) );
		}

		$is_qty_enabled = $campaign['quantity_selector_enabled'] ?? 'no';
		if ( 'yes' !== $is_qty_enabled ) {
			$quantity = 1;
		}
		foreach ( $selection['products'] as $product ) {
			if ( $product['quantity'] > intdiv( PHP_INT_MAX, $quantity ) ) {
				return new WP_Error( 'legacy_invalid_selection', __( 'Invalid quantity for this offer.', 'revenue' ), array( 'status' => 400 ) );
			}
		}

		// Older v3 builds deleted this option, so relink or recreate the parent instead of adding product 0.
		$bundle_product_id = class_exists( '\\Revenue\\Revenue_Bundle_Discount' )
			? (int) \Revenue\Revenue_Bundle_Discount::instance()->create_bundle_parent_product_if_not_created()
			: (int) get_option( 'revenue_bundle_parent_product_id', 0 );

		if ( ! $bundle_product_id ) {
			return new WP_Error( 'legacy_bundle_parent_missing', __( 'Could not add legacy bundle to cart.', 'revenue' ), array( 'status' => 400 ) );
		}

		$has_free_shipping_enabled = $campaign['free_shipping_enabled'] ?? 'no';
		$offers                    = $campaign['offers'] ?? array();

		$bundle_id = $campaign_id . '_' . wp_rand( 1, 9999999 );

		$bundle_data = array(
			'_revenue_runtime'                 => 'v2',
			'_revenue_campaign_id'             => $campaign_id,
			'revx_campaign_id'                 => $campaign_id,
			'revx_bundle_id'                   => $bundle_id,
			'revx_bundle_data'                 => $offers,
			'revx_bundle_type'                 => 'trigger',
			'revx_bundled_items'               => array(),
			'revx_campaign_type'               => 'bundle_discount',
			'rev_is_free_shipping'             => $has_free_shipping_enabled,
			'quantity_selector_enabled'        => $is_qty_enabled,
			'revx_bundle_products'             => $selection['products'],
			'revx_bundle_trigger_product_data' => $selection['trigger_products'],
		);

		$trigger_product = end( $selection['trigger_products'] );
		if ( $trigger_product ) {
			$bundle_data['revx_bundle_with_trigger'] = 'yes';
			$bundle_data['revx_trigger_product_id']  = $trigger_product['product_id'];
			$bundle_data['revx_min_qty']             = 1;
		}

		$status = WC()->cart->add_to_cart( $bundle_product_id, $quantity, 0, array(), $bundle_data );
		if ( ! $status || is_wp_error( $status ) ) {
			return is_wp_error( $status ) ? $status : new WP_Error( 'bundle_add_failed', __( 'Failed to add bundle to cart.', 'revenue' ), array( 'status' => 400 ) );
		}

		$legacy_functions->increment_campaign_add_to_cart_count( $campaign_id, $bundle_product_id );
		return $this->add_to_cart_response( $status, $campaign, $request );
	}

	/**
	 * Finish a successful V2 add-to-cart response, including Pro providers.
	 *
	 * @param string $status Cart item key.
	 * @param array  $campaign V2 campaign data.
	 * @param array  $request AJAX request data.
	 * @return array
	 */
	private function add_to_cart_response( $status, array $campaign, array $request ): array {
		WC()->cart->calculate_totals();
		$source_page    = $request['campaignSourcePage'] ?? $request['campaignSrcPage'] ?? $request['campaign_source_page'] ?? '';
		$on_cart_action = $campaign['offered_product_on_cart_action'] ?? '';
		$is_reload      = in_array( $source_page, array( 'cart_page', 'checkout_page' ), true ) || 'reload_page' === $on_cart_action;

		return $this->with_cart_fragments(
			array(
				'cart_item_key'  => $status,
				'add_to_cart'    => $status,
				'on_cart_action' => $on_cart_action,
				'is_reload'      => $is_reload,
				'runtime'        => 'v2',
				'success'        => true,
			)
		);
	}

	/**
	 * Append cart fragments and cart hash to response array.
	 *
	 * @param array $response_data
	 * @return array
	 */
	private function with_cart_fragments( array $response_data ): array {
		if ( function_exists( 'woocommerce_mini_cart' ) && function_exists( 'WC' ) && WC()->cart ) {
			$revenue_legacy_ajax_buffer_level = ob_get_level();
			ob_start();
			try {
				woocommerce_mini_cart();
				if ( ob_get_level() <= $revenue_legacy_ajax_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					throw new \RuntimeException( 'Could not close the campaign output buffer.' );
				}
				$mini_cart = ob_get_clean();
			} finally {
				while ( ob_get_level() > $revenue_legacy_ajax_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					ob_end_clean();
				}
			}

			$response_data['fragments'] = apply_filters(
				'woocommerce_add_to_cart_fragments',
				array(
					'div.widget_shopping_cart_content' => '<div class="widget_shopping_cart_content">' . $mini_cart . '</div>',
				)
			);
			$response_data['cart_hash'] = WC()->cart->get_cart_hash();
		}
		return $response_data;
	}
}
