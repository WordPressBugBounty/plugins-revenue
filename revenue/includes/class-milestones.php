<?php
/**
 * Local campaign milestones. Counts never enter the Durbin payload.
 *
 * @package Revenue
 */

namespace Revenue\Includes;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Revenue\Includes\DB\Analytics_DB;
use Revenue\Includes\DB\Campaigns_DB;

defined( 'ABSPATH' ) || exit;

/** Use the same order-level campaign marker as Revenue analytics. */
final class Milestones {
	/** Prefer a real order over the number of campaigns configured. */
	public static function notice(): array {
		$headline = null;
		if ( self::campaign_orders( true ) ) {
			$title    = __( 'Your store is taking orders with WowRevenue', 'revenue' );
			$headline = array( self::class, 'headline' );
		} else {
			$count = Campaigns_DB::instance()->count_campaigns_by_where( ' WHERE c.campaign_status IN (%s, %s)', array( 'publish', 'draft' ) );
			if ( $count < 3 ) {
				return array();
			}
			/* translators: %s: Number of campaigns. Keep the number inside the span. */
			$title = sprintf( _n( '<span>%s</span> campaign in WowRevenue!', '<span>%s</span> campaigns in WowRevenue!', $count, 'revenue' ), number_format_i18n( $count ) );
		}
		return array(
			'title'    => $title,
			'headline' => $headline,
			'text'     => __( 'Get important WowRevenue updates by email, including new campaign options and fixes. We’ll send the occasional offer too.', 'revenue' ),
			'image'    => REVENUE_URL . 'includes/durbin/assets/campaign.svg',
		);
	}

	/** Banner heading with the review popup’s count, or empty when every order is still on hold. */
	public static function headline(): string {
		$count = self::campaign_orders();
		if ( ! $count ) {
			return '';
		}
		/* translators: %s: Number of paid orders with a WowRevenue campaign. Keep the number inside the span. */
		return sprintf( _n( '<span>%s</span> order with WowRevenue!', '<span>%s</span> orders with WowRevenue!', $count, 'revenue' ), number_format_i18n( $count ) );
	}

	/**
	 * Count each order once, even when more than one campaign applied.
	 *
	 * @param bool $first Stop at the first qualifying order for the banner.
	 */
	public static function campaign_orders( bool $first = false ): int {
		global $wpdb;
		$hpos = OrderUtil::custom_orders_table_usage_is_enabled();
		// Choosing the banner only needs existence. The count runs when it is shown, and on eligible Overview requests.
		$meta   = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
		$orders = $hpos ? $wpdb->prefix . 'wc_orders' : $wpdb->posts;
		$id     = $hpos ? 'order_id' : 'post_id';
		$type   = $hpos ? 'type' : 'post_type';
		$status = $hpos ? 'status' : 'post_status';

		if ( $first ) {
			return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only check across both WooCommerce order storages; runs for administrator prompts only.
				$wpdb->prepare(
					"SELECT 1 FROM %i meta INNER JOIN %i orders ON orders.id = meta.%i
					WHERE meta.meta_key = %s AND meta.meta_value REGEXP '^[1-9][0-9]*$'
					AND orders.%i = 'shop_order' AND orders.%i IN ('wc-processing', 'wc-completed', 'wc-on-hold') LIMIT 1",
					$meta,
					$orders,
					$id,
					Analytics_DB::ORDER_CAMPAIGN_META_KEY,
					$type,
					$status
				)
			);
		}
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce has no API to count distinct orders by this marker; the prompt must show the current total.
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT orders.id) FROM %i meta INNER JOIN %i orders ON orders.id = meta.%i
				WHERE meta.meta_key = %s AND meta.meta_value REGEXP '^[1-9][0-9]*$'
				AND orders.%i = 'shop_order' AND orders.%i IN ('wc-processing', 'wc-completed')",
				$meta,
				$orders,
				$id,
				Analytics_DB::ORDER_CAMPAIGN_META_KEY,
				$type,
				$status
			)
		);
	}
}
