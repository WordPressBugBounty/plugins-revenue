<?php

/**
 * Campaign Statistics Tracker Service
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils;

use Revenue\Includes\Traits\SingletonTrait;
use Revenue\Includes\Revenue_Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * Class Revenue_Stats_Tracker
 * Handles tracking and reporting of campaign performance statistics.
 * Stats Tracker class.
 */
class Stats {

	use SingletonTrait;

	/**
	 * Get Instance.
	 *
	 * @return Stats
	 */
	public static function instance() {
		return self::get_instance();
	}

	/**
	 * Increment Campaign Add to cart count
	 *
	 * @param int $campaign_id Campaign.
	 * @param int $product_id Product id.
	 * @return void
	 */
	public function increment_campaign_add_to_cart_count( $campaign_id, $product_id = false ) {
		$campaign = revenue()->get_campaign_data( $campaign_id );
		if ( ! $campaign || empty( $campaign ) ) {
			return;
		}

		Revenue_Analytics::instance()->update_campaign_stat( $campaign_id, 'add_to_cart_count' );
	}

	/**
	 * Increment Campaign checkout page count
	 *
	 * @param int $campaign_id Campaign.
	 * @param int $product_id Product id.
	 * @return void
	 */
	public function increment_campaign_checkout_count( $campaign_id, $product_id = false ) {
		$campaign = revenue()->get_campaign_data( $campaign_id );
		if ( ! $campaign || empty( $campaign ) ) {
			return;
		}

		Revenue_Analytics::instance()->update_campaign_stat( $campaign_id, 'checkout_count' );
	}

	/**
	 * Increment Campaign count
	 *
	 * @param int $campaign_id Campaign.
	 * @param int $order_id Order id.
	 * @return void
	 * @deprecated 3.0.1 Unbounded post meta is no longer tracked.
	 */
	public function track_campaign_order_ids( $campaign_id, $order_id ) {
		// Deprecated.
	}

	/**
	 * Update campaign impression
	 *
	 * @param int $campaign_id Campaign id.
	 * @param int $product_id Product id.
	 * @return void
	 */
	public function update_campaign_impression( $campaign_id, $product_id = false ) {
		$campaign = revenue()->get_campaign_data( $campaign_id );
		if ( ! $campaign || empty( $campaign ) ) {
			return;
		}

		Revenue_Analytics::instance()->update_campaign_stat( $campaign_id, 'impression_count' );
	}

	/**
	 * Get campaign counts
	 *
	 * @return mixed
	 */
	public function get_campaign_counts() {
		return \Revenue\Includes\DB\Campaigns_DB::instance()->get_campaign_counts_summary();
	}
}
