<?php
/**
 * Revenue Analytics
 *
 * @package Revenue
 */

namespace Revenue\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Revenue\Includes\Traits\SingletonTrait;
use Revenue\Includes\Services\Analytics_Cron_Service;


/**
 * Revenue Analytics
 *
 * @hooked on init
 */
class Revenue_Analytics {
	use SingletonTrait;

	/**
	 * Init
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'template_redirect', array( $this, 'track_checkout_page_view' ) );
		add_action( 'template_redirect', array( $this, 'clear_retired_analytics_cookies' ) );
		add_action( 'admin_init', array( $this, 'suggest_privacy_policy_text' ) );
	}

	/** Remove old checkout measurement cookies using the path that created them. */
	public function clear_retired_analytics_cookies(): void {
		if ( headers_sent() ) {
			return;
		}
		foreach ( array( 'revenue_cart_hash', 'revenue_cart_stats' ) as $cookie ) {
			if ( isset( $_COOKIE[ $cookie ] ) ) {
				setcookie( $cookie, '', time() - HOUR_IN_SECONDS, '/' );
			}
		}
	}

	/** Explain local data processing to site privacy policy authors. */
	public function suggest_privacy_policy_text(): void {
		wp_add_privacy_policy_content(
			'WowRevenue',
			wpautop( esc_html__( 'WowRevenue records campaign views, cart activity and checkout visits as aggregate counts on this site. It uses the WooCommerce session to avoid counting repeat checkout visits for the same cart during a shopping session. Campaign sales reports use WooCommerce order data. WowRevenue does not send these measurements to an external service.', 'revenue' ) )
		);
	}

	/**
	 * Track checkout page view and update campaign checkout counts.
	 */
	public function track_checkout_page_view() {
		if ( is_order_received_page()
			|| ( ! is_checkout() && ! has_block( 'woocommerce/checkout' ) )
			|| ! WC()->cart || ! WC()->session || WC()->cart->is_empty() ) {
			return;
		}

		$cart_hash = WC()->cart->get_cart_hash();
		if ( WC()->session->get( 'revenue_measured_checkout_cart' ) === $cart_hash ) {
			return;
		}

		$campaign_ids = array();
		foreach ( WC()->cart->get_cart() as $cart_item ) {
			if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
				$campaign_ids[ $cart_item['revx_campaign_id'] ] = true;
			}
		}
		if ( ! $campaign_ids ) {
			return;
		}

		foreach ( array_keys( $campaign_ids ) as $campaign_id ) {
			$this->increment_campaign_checkout_count( $campaign_id );
		}
		WC()->session->set( 'revenue_measured_checkout_cart', $cart_hash );
	}

	/**
	 * Increment the checkout count for a campaign and item.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @param int $item_id Item ID.
	 */
	public function increment_campaign_checkout_count( $campaign_id, $item_id = false ) {
		$this->update_campaign_stat( $campaign_id, 'checkout_count' );
	}

	/**
	 * Update a specific campaign statistic for a campaign on the current date.
	 *
	 * @param int         $campaign_id Campaign ID.
	 * @param string      $stat_type Statistic type (e.g., add_to_cart_count, checkout_count).
	 * @param int|null    $count Optional. Count to update (default is increment by 1).
	 * @param string|null $date Optional. Date to update (default is current date).
	 */
	public function update_campaign_stat( $campaign_id, $stat_type, $count = null, $date = null ) {
		if ( is_null( $date ) ) {
			$date = current_time( 'Y-m-d' );
		}

		$allowed_columns = array(
			'add_to_cart_count',
			'checkout_count',
			'impression_count',
			'rejection_count',
		);

		$campaign_id = (int) $campaign_id;
		if ( $campaign_id < 1 || ! in_array( $stat_type, $allowed_columns, true ) ) {
			return;
		}

		$increment = is_null( $count ) ? 1 : (int) $count;

		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache()
			&& Analytics_Cron_Service::buffer_campaign_stat( $campaign_id, $date, $stat_type, $increment ) ) {
			return;
		}

		// Use the atomic upsert when the persistent cache is unavailable or busy.
		\Revenue\Includes\DB\Analytics_DB::instance()->upsert_campaign_stat( $campaign_id, $date, $stat_type, $increment );
	}
}
