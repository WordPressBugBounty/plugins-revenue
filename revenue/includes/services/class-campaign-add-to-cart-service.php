<?php
/**
 * Campaign add-to-cart service.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Services;

use Revenue\Includes\Campaigns\Campaign_Handler_Manager;
use Revenue\Includes\Campaigns\Interfaces\Cart_Add_To_Cart_Handler;
use Revenue\Includes\Campaigns\Interfaces\Extra_Product_Allowlist_Provider;
use Revenue\Includes\Traits\SingletonTrait;
use Revenue\Includes\Utils\Campaign_Cart_Rules_Util;
use Revenue\Includes\Utils\Campaign_Cart_Request;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Builds campaign-specific WooCommerce cart payloads.
 */
class Campaign_Add_To_Cart_Service {
	use SingletonTrait;

	/**
	 * Constructor.
	 */
	protected function __construct() {
	}

	/**
	 * Add a campaign offer to the cart.
	 *
	 * @param array $request Unslashed request payload.
	 * @return array|WP_Error
	 */
	public function add_to_cart( array $request ) {
		$request = Campaign_Cart_Request::sanitize( $request );
		if ( is_wp_error( $request ) ) {
			return $request;
		}

		$product_id = isset( $request['product_id'] ) ? absint( $request['product_id'] ) : ( isset( $request['productId'] ) ? absint( $request['productId'] ) : 0 );
		// absint, not sanitize_text_field: this id is written to order meta as
		// `_revx_campaign_id` and every revenue figure groups on it, so '05' and '5' must
		// not become two different campaigns.
		$campaign_id  = isset( $request['campaign_id'] ) ? absint( $request['campaign_id'] ) : ( isset( $request['campaignId'] ) ? absint( $request['campaignId'] ) : 0 );
		$quantity     = isset( $request['quantity'] ) ? max( 1, absint( $request['quantity'] ) ) : 1;
		$tier_index   = isset( $request['tier_index'] ) ? absint( $request['tier_index'] ) : 0;
		$index        = $request['offer_index'] ?? $request['index'] ?? '';
		$variation_id = isset( $request['variation_id'] ) ? absint( $request['variation_id'] ) : ( isset( $request['variationId'] ) ? absint( $request['variationId'] ) : 0 );
		$attributes   = $request['selected_attributes'] ?? $request['selectedAttr'] ?? array();
		// Classify runtime BEFORE any V3 hydration
		$runtime = \Revenue\Includes\Legacy_V2\Legacy_V2_Router::get_runtime_for_campaign_id( $campaign_id );

		if ( 'v2' === $runtime ) {
			return \Revenue\Includes\Legacy_V2\Legacy_V2_Ajax_Dispatcher::instance()->dispatch_legacy_add_to_cart( $request );
		}

		if ( 'v3' !== $runtime ) {
			return new WP_Error( 'revenue_unknown_runtime', __( 'Unable to determine campaign runtime.', 'revenue' ), array( 'status' => 400 ) );
		}

		/**
		 * Add normalized extension products to the campaign request.
		 *
		 * @param array    $products  Normalized main products.
		 * @param array    $request   Request payload.
		 * @param callable $normalize Shared product normalizer.
		 */
		$posted_products = apply_filters(
			'revenue_campaign_posted_products',
			$this->normalize_posted_products( $request['products'] ?? array() ),
			$request,
			function ( $products, string $extra_type = '' ): array {
				return $this->normalize_posted_products( $products, $extra_type );
			}
		);

		$campaign      = (array) Campaign_Service::instance()->get_native_v3_campaign_data( $campaign_id );
		$campaign_type = $campaign['campaign_type'] ?? '';
		if ( empty( $campaign_id ) || empty( $campaign_type ) ) {
			return new WP_Error( 'invalid_campaign', __( 'Campaign is missing or invalid.', 'revenue' ), array( 'status' => 400 ) );
		}

		if (
			! \Revenue\Includes\Campaigns\Campaign_Runnable::is_id_eligible( $campaign_id )
		) {
			return new WP_Error( 'campaign_unavailable', __( 'This offer is not available right now.', 'revenue' ), array( 'status' => 400 ) );
		}

		$has_free_shipping_enabled = $this->resolve_cart_free_shipping( $campaign, $campaign_type, $tier_index );
		$status                    = false;
		$has_posted_products       = ! empty( $posted_products );

		$runtime = \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ? 'v2' : 'v3';

		$cart_item_data = array(
			'rev_is_free_shipping' => $has_free_shipping_enabled,
			'revx_campaign_id'     => $campaign_id,
			'revx_campaign_type'   => $campaign_type,
			'_revenue_runtime'     => $runtime,
		);

		$handler = Campaign_Handler_Manager::resolve_campaign_handler( $campaign );
		if ( ! $handler instanceof Cart_Add_To_Cart_Handler ) {
			return new WP_Error( 'campaign_cart_handler_missing', __( 'Campaign add-to-cart handler is not available.', 'revenue' ), array( 'status' => 400 ) );
		}

		if ( $handler instanceof Extra_Product_Allowlist_Provider ) {
			$posted_products     = Campaign_Cart_Rules_Util::filter_products_against_allowlist(
				$handler,
				$campaign,
				$posted_products,
				array(
					'tier_index'      => $tier_index,
					'product_id'      => $product_id,
					'posted_products' => $posted_products,
				)
			);
			$has_posted_products = ! empty( $posted_products );
		}

		$bxgy_snapshot         = null;
		$bxgy_removed_snapshot = null;
		$bxgy_error_count      = wc_notice_count( 'error' );

		if ( ! empty( $request['revx_bxgy'] ) ) {
			$bxgy_snapshot = array_map(
				static function ( $item ) {
					$item['data'] = clone $item['data'];
					return $item;
				},
				WC()->cart->cart_contents
			);

			$bxgy_removed_snapshot = WC()->cart->removed_cart_contents;
		}

		$status = $handler->add_campaign_to_cart(
			array(
				'request'             => $request,
				'campaign'            => $campaign,
				'campaign_id'         => $campaign_id,
				'campaign_type'       => $campaign_type,
				'product_id'          => $product_id,
				'quantity'            => $quantity,
				'tier_index'          => $tier_index,
				'index'               => $index,
				'variation_id'        => $variation_id,
				'attributes'          => $attributes,
				'posted_products'     => $posted_products,
				'has_posted_products' => $has_posted_products,
				'cart_item_data'      => $cart_item_data,
			)
		);

		if (
			null !== $bxgy_snapshot
			&& (
				is_wp_error( $status )
				|| ! $status
				|| wc_notice_count( 'error' ) > $bxgy_error_count
			)
		) {
			WC()->cart->cart_contents         = $bxgy_snapshot;
			WC()->cart->removed_cart_contents = $bxgy_removed_snapshot;

			// WC already saved the session and persistent cart while adding.
			do_action( 'woocommerce_cart_item_removed', '', WC()->cart );
			WC()->cart->calculate_totals();

			return is_wp_error( $status )
				? $status
				: new WP_Error(
					'bxgy_add_failed',
					__(
						'The purchase could not be completed. Please check the offered product options and stock.',
						'revenue'
					),
					array( 'status' => 400 )
				);
		}

		if ( is_wp_error( $status ) ) {
			return $status;
		}

		$on_cart_action = Campaign_Cart_Rules_Util::get_in_cart_behavior( $campaign );
		if ( $this->campaign_setting_enabled( $campaign, 'skip_add_to_cart', false ) ) {
			$on_cart_action = 'redirect_to_checkout';
		}

		$response_data = array(
			'add_to_cart'    => $status,
			'on_cart_action' => $on_cart_action,
		);

		$campaign_source_page = $request['campaign_source_page'] ?? $request['campaignSourcePage'] ?? '';
		$response_data        = $this->apply_reload_response( $response_data, $campaign_source_page );

		return $this->with_cart_fragments( $response_data );
	}

	/**
	 * Add a bundle campaign offer to the cart.
	 *
	 * @param array $request Unslashed request payload.
	 * @return array|WP_Error
	 */
	public function add_bundle_to_cart( array $request ) {
		$request = Campaign_Cart_Request::sanitize( $request );
		if ( is_wp_error( $request ) ) {
			return $request;
		}

		// absint for the same reason as add_to_cart() — this reaches order meta.
		$campaign_id = isset( $request['campaignId'] ) ? absint( $request['campaignId'] ) : ( isset( $request['campaign_id'] ) ? absint( $request['campaign_id'] ) : 0 );
		$quantity    = isset( $request['quantity'] ) ? max( 1, absint( $request['quantity'] ) ) : 1;
		// Classify runtime BEFORE any V3 hydration
		$runtime = \Revenue\Includes\Legacy_V2\Legacy_V2_Router::get_runtime_for_campaign_id( $campaign_id );
		if ( 'v2' === $runtime ) {
			return \Revenue\Includes\Legacy_V2\Legacy_V2_Ajax_Dispatcher::instance()->dispatch_legacy_add_bundle_to_cart( $request );
		}

		if ( 'v3' !== $runtime ) {
			return new WP_Error( 'revenue_unknown_runtime', __( 'Unable to determine campaign runtime.', 'revenue' ), array( 'status' => 400 ) );
		}

		$campaign = (array) Campaign_Service::instance()->get_native_v3_campaign_data( $campaign_id );
		if ( empty( $campaign_id ) || empty( $campaign['campaign_type'] ) ) {
			return new WP_Error( 'invalid_campaign', __( 'Campaign is missing or invalid.', 'revenue' ), array( 'status' => 400 ) );
		}

		if (
			! \Revenue\Includes\Campaigns\Campaign_Runnable::is_id_eligible( $campaign_id )
		) {
			return new WP_Error( 'campaign_unavailable', __( 'This offer is not available right now.', 'revenue' ), array( 'status' => 400 ) );
		}

		$handler = Campaign_Handler_Manager::resolve_campaign_handler( $campaign );
		if ( ! $handler || ! method_exists( $handler, 'add_campaign_bundle_to_cart' ) ) {
			return new WP_Error( 'campaign_cart_handler_missing', __( 'Campaign bundle add-to-cart handler is not available.', 'revenue' ), array( 'status' => 400 ) );
		}

		$bundle_product_id = isset( $campaign['product_id'] ) ? (int) $campaign['product_id'] : (int) get_option( 'revenue_bundle_parent_product_id', 0 );

		$status = $handler->add_campaign_bundle_to_cart(
			array(
				'request'           => $request,
				'campaign'          => $campaign,
				'campaign_id'       => $campaign_id,
				'quantity'          => $quantity,
				'bundle_product_id' => $bundle_product_id,
			)
		);

		if ( is_wp_error( $status ) ) {
			return $status;
		}

		$campaign_source_page = $request['campaignSrcPage'] ?? $request['campaignSourcePage'] ?? '';

		$on_cart_action = Campaign_Cart_Rules_Util::get_in_cart_behavior( $campaign );
		if ( $this->campaign_setting_enabled( $campaign, 'skip_add_to_cart', false ) ) {
			$on_cart_action = 'redirect_to_checkout';
		}

		$response_data = $this->apply_reload_response(
			array(
				'add_to_cart'    => $status,
				'on_cart_action' => $on_cart_action,
			),
			$campaign_source_page
		);

		return $this->with_cart_fragments( $response_data );
	}

	/**
	 * Normalize nested product data posted by campaign templates.
	 *
	 * @param mixed  $products   Posted products.
	 * @param string $extra_type Extra product type.
	 * @return array
	 */
	private function normalize_posted_products( $products, string $extra_type = '' ): array {
		if ( ! is_array( $products ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $products as $product ) {
			if ( ! is_array( $product ) ) {
				continue;
			}

			$product_id = isset( $product['product_id'] ) ? absint( $product['product_id'] ) : 0;
			if ( ! $product_id ) {
				continue;
			}

			$normalized[] = array(
				'product_id'          => $product_id,
				'quantity'            => isset( $product['quantity'] ) ? max( 1, absint( $product['quantity'] ) ) : 1,
				'variation_id'        => isset( $product['variation_id'] ) ? absint( $product['variation_id'] ) : 0,
				'selected_attributes' => Campaign_Cart_Request::sanitize_attributes( $product['selected_attributes'] ?? array() ),
				'is_x_product'        => isset( $product['is_x_product'] ) ? sanitize_text_field( $product['is_x_product'] ) : '',
				'is_trigger'          => isset( $product['is_trigger'] ) ? sanitize_text_field( $product['is_trigger'] ) : '',
				'revx_extra_type'     => ! empty( $product['revx_extra_type'] ) ? sanitize_key( $product['revx_extra_type'] ) : $extra_type,
			);
		}

		return $normalized;
	}

	/**
	 * Add cart fragments to response.
	 *
	 * @param array $response_data Response data.
	 * @return array
	 */
	private function with_cart_fragments( array $response_data ): array {
		WC()->cart->calculate_totals();

		$mini_cart = \Revenue\Includes\Templates\Template_Engine::capture( 'woocommerce_mini_cart' );

		return array_merge(
			$response_data,
			array(
				'fragments' => apply_filters(
					'woocommerce_add_to_cart_fragments',
					array(
						'div.widget_shopping_cart_content' => '<div class="widget_shopping_cart_content">' . $mini_cart . '</div>',
					)
				),
				'cart_hash' => WC()->cart->get_cart_hash(),
			)
		);
	}

	/**
	 * Add reload marker for cart and checkout source pages.
	 *
	 * @param array  $response_data Response data.
	 * @param string $campaign_source_page Campaign source page.
	 * @return array
	 */
	private function apply_reload_response( array $response_data, string $campaign_source_page ): array {
		if ( in_array( $campaign_source_page, array( 'cart_page', 'checkout_page' ), true ) ) {
			$response_data['is_reload'] = true;
		}

		return $response_data;
	}

	/**
	 * Read a campaign setting, preferring JSON campaign settings.
	 *
	 * @param array  $campaign Campaign data.
	 * @param string $key Setting key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	private function get_campaign_setting( array $campaign, string $key, $default = null ) {
		$settings = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] )
			? $campaign['campaign_settings']
			: array();

		if ( array_key_exists( $key, $settings ) ) {
			return $settings[ $key ];
		}

		return array_key_exists( $key, $campaign ) ? $campaign[ $key ] : $default;
	}

	/**
	 * Read a boolean campaign setting.
	 *
	 * Accepts modern booleans and legacy yes/no style flags.
	 *
	 * @param array  $campaign Campaign data.
	 * @param string $key Setting key.
	 * @param bool   $default Default value.
	 * @return bool
	 */
	private function campaign_setting_enabled( array $campaign, string $key, bool $default = false ): bool {
		$value = $this->get_campaign_setting( $campaign, $key, $default );

		return true === $value || 'yes' === $value || '1' === $value || 1 === $value;
	}

	/**
	 * Whether cart lines for this add-to-cart should receive free shipping.
	 *
	 * Volume uses per-tier isFreeShipping; other campaigns use campaign_settings.free_shipping_enabled.
	 *
	 * @param array  $campaign      Campaign data.
	 * @param string $campaign_type Campaign type slug.
	 * @param int    $tier_index    Selected tier index (volume).
	 * @return bool
	 */
	private function resolve_cart_free_shipping( array $campaign, string $campaign_type, int $tier_index ): bool {

		/**
		 * Resolve an extension's free-shipping eligibility.
		 *
		 * @param bool   $enabled       Default eligibility.
		 * @param array  $campaign      Campaign data.
		 * @param string $campaign_type Campaign type.
		 * @param int    $tier_index    Selected tier index.
		 */
		return (bool) apply_filters(
			'revenue_campaign_cart_free_shipping',
			false,
			$campaign,
			$campaign_type,
			$tier_index
		);
	}
}
