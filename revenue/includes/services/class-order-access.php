<?php
/**
 * Shared authorization for order-derived storefront targeting.
 *
 * @package Revenue
 */
namespace Revenue\Includes\Services;

use Automattic\WooCommerce\Internal\Utilities\Users;

defined( 'ABSPATH' ) || exit;

class Order_Access {
	/**
	 * Resolve Woo's thank-you endpoint, with the old shortcode query argument as an optional fallback.
	 *
	 * @param bool $legacy_query Whether to support the historical ?order=ID shortcode URL.
	 * @return int
	 */
	public static function get_thankyou_order_id( $legacy_query = false ) {
		global $wp;
		$order_id = isset( $wp->query_vars['order-received'] ) ? absint( $wp->query_vars['order-received'] ) : 0;
		if ( ! $order_id ) {
			$order_id = absint( get_query_var( 'order-received' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Bearer key and order access are validated before items are read.
		if ( ! $order_id && $legacy_query && isset( $_GET['order'] ) && is_scalar( $_GET['order'] ) ) {
			$order_id = absint( $_GET['order'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Bearer key and order access are validated before items are read.
		}
		return absint( apply_filters( 'woocommerce_thankyou_order_id', $order_id ) );
	}

	/**
	 * Return an order only after the same key and shopper checks used by Woo's thank-you flow.
	 *
	 * A numeric ID or knowledge of an account's email never grants access. Manager access must
	 * also authorize the concrete order; guest email verification follows Woo's session/grace rules.
	 *
	 * @param int $order_id Requested order.
	 * @return \WC_Order|false
	 */
	public static function get_authorized_order( $order_id ) {
		if ( ! $order_id || ! function_exists( 'wc_get_order' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Woo emailed thank-you links use an order bearer key.
		$key = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$key = apply_filters( 'woocommerce_thankyou_order_key', $key );
		if ( ! is_string( $key ) || '' === $key ) {
			return false;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! hash_equals( $order->get_order_key(), $key ) ) {
			return false;
		}

		$user_id = get_current_user_id();
		$owner   = (int) $order->get_customer_id();
		$manager = $user_id && ( current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' ) )
			&& current_user_can( 'edit_shop_order', $order->get_id() );
		if ( $manager ) {
			return $order;
		}
		if ( $owner ) {
			return $user_id === $owner && current_user_can( 'view_order', $order->get_id() ) ? $order : false;
		}

		// This public Woo utility handles fresh checkout, matching customer sessions and email challenges.
		if ( is_callable( array( Users::class, 'should_user_verify_order_email' ) ) ) {
			$email = null;
			if ( isset( $_POST['check_submission'] ) && is_string( $_POST['check_submission'] )
				&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['check_submission'] ) ), 'wc_verify_email' )
				&& isset( $_POST['email'] ) && is_string( $_POST['email'] ) ) {
				$email = sanitize_email( wp_unslash( $_POST['email'] ) );
			}
			if ( Users::should_user_verify_order_email( $order->get_id(), $email, 'order-received' ) ) {
				return false;
			}
		}
		return $order;
	}
}
