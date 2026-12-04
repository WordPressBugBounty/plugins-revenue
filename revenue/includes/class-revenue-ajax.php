<?php
/**
 * Revenue Ajax
 *
 * @package Revenue
 */

namespace Revenue\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Revenue\Includes\Services\Campaign_Add_To_Cart_Service;
use Revenue\Includes\Utils\Campaign_Cart_Request;
use WC_AJAX;
use WC_Data_Store;
use WP_Query;

/**
 * Revenue Campaign
 *
 * @hooked on init
 */
class Revenue_Ajax {

	/**
	 * Constructor
	 */
	public function __construct() {
		add_filter( 'woocommerce_add_to_cart_fragments', array( $this, 'purestart_header_cart_fragment' ) );
		add_action( 'wp_ajax_revenue_add_to_cart', array( $this, 'add_to_cart' ) );
		add_action( 'wc_ajax_revenue_add_to_cart', array( $this, 'add_to_cart' ) );
		add_action( 'wp_ajax_nopriv_revenue_add_to_cart', array( $this, 'add_to_cart' ) );
		add_action( 'wp_ajax_revenue_add_bundle_to_cart', array( $this, 'add_bundle_to_cart' ) );
		add_action( 'wp_ajax_nopriv_revenue_add_bundle_to_cart', array( $this, 'add_bundle_to_cart' ) );
		add_action( 'wp_ajax_revenue_close_popup', array( $this, 'close_popup' ) );
		add_action( 'wp_ajax_nopriv_revenue_close_popup', array( $this, 'close_popup' ) );

		add_action( 'wp_ajax_revenue_get_cart_total', array( $this, 'get_cart_total' ) );
		add_action( 'wp_ajax_nopriv_revenue_get_cart_total', array( $this, 'get_cart_total' ) );

		add_action( 'wp_ajax_revenue_prepare_live_preview_cart', array( $this, 'prepare_live_preview_cart' ) );

		add_action( 'wp_ajax_revenue_get_campaign_html', array( $this, 'get_campaign_html' ) );
		add_action( 'wp_ajax_nopriv_revenue_get_campaign_html', array( $this, 'get_campaign_html' ) );

		// Single-owner shared AJAX handler routed by campaign runtime
		add_action( 'wp_ajax_revenue_update_product_views', array( $this, 'update_product_views' ) );
		add_action( 'wp_ajax_nopriv_revenue_update_product_views', array( $this, 'update_product_views' ) );
	}

	/**
	 * Refresh the Pure Start theme's header cart after AJAX cart changes.
	 *
	 * @param array $fragments WooCommerce cart fragments.
	 * @return array
	 */
	public function purestart_header_cart_fragment( $fragments ) {
		if (
			'pe-purestart' !== get_template()
			|| ! WC()->cart
		) {
			return $fragments;
		}

		$count = WC()->cart->get_cart_contents_count();

		$revenue_ajax_buffer_level = ob_get_level();
		ob_start();
		try {
			?>
		<a href="<?php echo esc_url( wc_get_cart_url() ); ?>" class="main-header__cart">
			<span class="icon icon--20 icon-lg--32">
				<svg viewBox="0 0 32 32">
					<use xlink:href="#icon-add_to_cart"></use>
				</svg>
			</span>
			<?php if ( $count > 0 ) : ?>
				<span class="badge badge--white"><?php echo esc_html( $count ); ?></span>
			<?php endif; ?>
		</a>
		<?php

			if ( ob_get_level() <= $revenue_ajax_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			$fragments['a.main-header__cart'] = ob_get_clean();
		} finally {
			while ( ob_get_level() > $revenue_ajax_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				ob_end_clean();
			}
		}

		return $fragments;
	}

	/**
	 * Get campaign HTML via AJAX for legacy V2 and native V3.
	 *
	 * @return void
	 */
	public function get_campaign_html() {
		check_ajax_referer( 'revenue-add-to-cart', 'security' );

		$campaign_id = isset( $_GET['campaign_id'] ) ? absint( $_GET['campaign_id'] ) : ( isset( $_GET['campaignId'] ) ? absint( $_GET['campaignId'] ) : 0 );
		if ( ! $campaign_id ) {
			// V2 Cart and Checkout Blocks request campaign markup by position.
			if ( isset( $_GET['position'] ) && class_exists( '\\Revenue\\Revenue_Campaign' ) ) {
				( new \Revenue\Revenue_Campaign() )->get_campaign_html();
				return;
			}
			wp_send_json_error( array( 'message' => __( 'Missing campaign ID.', 'revenue' ) ), 400 );
			return;
		}

		$runtime = \Revenue\Includes\Legacy_V2\Legacy_V2_Router::get_runtime_for_campaign_id( $campaign_id );

		if ( 'v2' === $runtime ) {
			if ( class_exists( '\\Revenue\\Revenue_Campaign' ) ) {
				$campaign_instance = new \Revenue\Revenue_Campaign();
				$campaign_instance->get_campaign_html();
				exit;
			}
		}

		wp_send_json_error( array( 'message' => __( 'Invalid campaign or runtime.', 'revenue' ) ), 400 );
	}

	/**
	 * Single-owner router for revenue_update_product_views.
	 */
	public function update_product_views() {
		check_ajax_referer( 'revenue-add-to-cart', 'security' );

		$campaign_id = isset( $_REQUEST['campaignId'] ) ? absint( $_REQUEST['campaignId'] ) : ( isset( $_REQUEST['campaign_id'] ) ? absint( $_REQUEST['campaign_id'] ) : 0 );
		if ( ! $campaign_id ) {
			wp_send_json_error( array( 'message' => __( 'Missing campaign ID.', 'revenue' ) ), 400 );
		}
		$runtime = \Revenue\Includes\Legacy_V2\Legacy_V2_Router::get_runtime_for_campaign_id( $campaign_id );

		if ( 'v2' === $runtime ) {
			if ( class_exists( '\\Revenue\\Revenue_Stock_Scarcity' ) ) {
				\Revenue\Revenue_Stock_Scarcity::instance()->update_product_views_ajax();
				exit;
			}
		} elseif ( 'v3' === $runtime ) {
			if ( has_action( 'revenue_ajax_update_product_views' ) ) {
				do_action( 'revenue_ajax_update_product_views' );
				exit;
			}
		}

		wp_send_json_error( array( 'message' => __( 'Stock Scarcity handler unavailable.', 'revenue' ) ), 400 );
	}

	/**
	 * Prepare the current cart for admin live preview.
	 *
	 * @return void
	 */
	public function prepare_live_preview_cart() {
		check_ajax_referer( 'revenue-dashboard', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'You are not allowed to preview this cart.', 'revenue' ),
				),
				403
			);
		}

		$product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;

		if ( function_exists( 'wc_load_cart' ) && function_exists( 'WC' ) && ! WC()->cart ) {
			wc_load_cart();
		}

		if ( ! $product_id || ! function_exists( 'WC' ) || ! WC()->cart ) {
			wp_send_json_error(
				array(
					'message' => __( 'Unable to prepare preview cart.', 'revenue' ),
				),
				400
			);
		}

		WC()->cart->empty_cart();

		$cart_item_key = WC()->cart->add_to_cart( $product_id );

		if ( ! $cart_item_key ) {
			wp_send_json_error(
				array(
					'message' => __( 'Unable to add product to preview cart.', 'revenue' ),
				),
				400
			);
		}

		WC()->cart->calculate_totals();
		WC()->cart->set_session();

		wp_send_json_success(
			array(
				'cart_item_key' => $cart_item_key,
			)
		);
	}

	public function get_cart_total() {
		check_ajax_referer( 'revenue-add-to-cart', false );

		$cart               = WC()->cart;
		$cart_items_before  = $cart ? array_keys( $cart->get_cart() ) : array();
		$removed_cart_items = array();

		if ( $cart ) {
			// Recalculate totals before getting the cart total.
			$cart->calculate_totals();
			$removed_cart_items = array_values(
				array_diff( $cart_items_before, array_keys( $cart->get_cart() ) )
			);

			if ( ! empty( $removed_cart_items ) ) {
				$cart->set_session();
			}
		}

		$cart_total    = 0;
		$cart_subtotal = 0;

		if ( $cart && $cart->display_prices_including_tax() ) {
			$cart_total = $cart->get_cart_contents_total() + $cart->get_cart_contents_tax();
		} elseif ( $cart ) {
			$cart_total = $cart->get_cart_contents_total();
		}

		if ( $cart && $cart->display_prices_including_tax() ) {
			$cart_subtotal = $cart->get_subtotal() + $cart->get_subtotal_tax();

		} elseif ( $cart ) {
			$cart_subtotal = $cart->get_subtotal();
		}

		$response_data = array(
			'cart_total'         => $cart_total,
			'subtotal'           => $cart_subtotal,
			'items_count'        => $cart ? $cart->get_cart_contents_count() : 0,
			'removed_cart_items' => $removed_cart_items,
		);

		if ( $cart && ! empty( $removed_cart_items ) ) {
			$response_data = $this->with_cart_fragments( $response_data );
		}

		wp_send_json_success( $response_data );
	}

	/**
	 * Include the current mini-cart fragments in an AJAX response.
	 *
	 * @param array $response_data Response data.
	 * @return array
	 */
	private function with_cart_fragments( array $response_data ): array {
		$mini_cart = \Revenue\Includes\Templates\Template_Engine::capture( 'woocommerce_mini_cart' );

		$response_data['fragments'] = apply_filters(
			'woocommerce_add_to_cart_fragments',
			array(
				'div.widget_shopping_cart_content' => '<div class="widget_shopping_cart_content">' . $mini_cart . '</div>',
			)
		);
		$response_data['cart_hash'] = WC()->cart->get_cart_hash();

		return $response_data;
	}
	/**
	 * Reveneux Add to cart
	 *
	 * @return mixed
	 */
	public function add_to_cart() {

		check_ajax_referer( 'revenue-add-to-cart', false );

		$request = Campaign_Cart_Request::from_post();
		$result  = is_wp_error( $request ) ? $request : Campaign_Add_To_Cart_Service::instance()->add_to_cart( $request );
		if ( is_wp_error( $result ) ) {
			$error_data = (array) $result->get_error_data();
			wp_send_json_error(
				array(
					'message' => $result->get_error_message(),
				),
				(int) ( $error_data['status'] ?? 400 )
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * Reveneux Add Bundle to cart
	 *
	 * @return mixed
	 */
	public function add_bundle_to_cart() {

		check_ajax_referer( 'revenue-add-to-cart', false );

		$request = Campaign_Cart_Request::from_post( true );
		$result  = is_wp_error( $request ) ? $request : Campaign_Add_To_Cart_Service::instance()->add_bundle_to_cart( $request );
		if ( is_wp_error( $result ) ) {
			$error_data = (array) $result->get_error_data();
			wp_send_json_error(
				array(
					'message' => $result->get_error_message(),
				),
				(int) ( $error_data['status'] ?? 400 )
			);
		}

		wp_send_json_success( $result );
	}



	/** Record a V2 popup or floating campaign rejection. */
	public function close_popup() {
		check_ajax_referer( 'revenue-add-to-cart', false );

		$campaign_id = isset( $_POST['campaignId'] ) ? absint( $_POST['campaignId'] ) : 0;
		if ( ! $campaign_id || ! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid legacy campaign.', 'revenue' ) ), 400 );
		}

		if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->session ) {
			wp_send_json_error( array( 'message' => __( 'WooCommerce session is unavailable.', 'revenue' ) ), 400 );
		}

		$cart_data = WC()->session->get( 'revenue_cart_data' );
		if ( ! ( is_array( $cart_data ) && isset( $cart_data[ $campaign_id ] ) ) ) {
			\Revenue\Includes\Revenue_Analytics::instance()->update_campaign_stat( $campaign_id, 'rejection_count' );
			WC()->session->set( 'revx_should_check_order_for_campaign', true );
		}

		wp_send_json_success( array( 'rejection_updated' => true ) );
	}
}
