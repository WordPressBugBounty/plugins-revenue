<?php
/**
 * Dated sale promotions in the Revenue admin.
 *
 * @package Revenue
 * @since 3.2.1
 */

namespace Revenue\Includes\Utils;

use Revenue\Includes\Xpo;

defined( 'ABSPATH' ) || exit;

/**
 * Every dated sale WowRevenue shows: the header hello bar, the Overview sidebar artwork and the
 * Plugins-list upgrade link. This is the only file to edit for a new sale.
 *
 * - Use a new hello bar `id` for every sale. Reusing one brings back a dismissal the user made last time.
 * - Write dates as 'YYYY-MM-DD HH:MM:SS Asia/Dhaka'. Start at 00:00:00, end at 23:59:59.
 * - Each list is read top to bottom and the first live entry wins. Outside every window nothing changes.
 * - Nothing here shows once Pro is licensed: the React app checks `revenue.pro_ready`, and Pro removes the
 *   Plugins-list upgrade link.
 *
 * Past sales can stay here. They have ended, so they never display.
 */
class Promo_Campaigns {

	// Regular sale, 14 to 21 December 2026. Dhaka time, so the last day runs through 23:59:59.
	const REGULAR_SALE_KEY   = 'revx_helloBar_regular_sale_2026_december';
	const REGULAR_SALE_START = '2026-12-14 00:00:00 Asia/Dhaka';
	const REGULAR_SALE_END   = '2026-12-21 23:59:59 Asia/Dhaka';

	// Holiday sale, 22 December 2026 to 17 January 2027. Dhaka time, so the last day runs through 23:59:59.
	const HOLIDAY_SALE_KEY   = 'revx_helloBar_holiday_sale_2026';
	const HOLIDAY_SALE_START = '2026-12-22 00:00:00 Asia/Dhaka';
	const HOLIDAY_SALE_END   = '2027-01-17 23:59:59 Asia/Dhaka';

	/**
	 * Header hello bars.
	 *
	 * @return array[]
	 */
	public static function hellobars() {
		return array(
			array(
				'id'         => self::HOLIDAY_SALE_KEY,
				'start'      => self::HOLIDAY_SALE_START,
				'end'        => self::HOLIDAY_SALE_END,
				'heading'    => __( 'WowRevenue', 'revenue' ),
				'text'       => __( '– Unlock All Premium Features & Save Up to', 'revenue' ),
				'highlight'  => __( '50% Off', 'revenue' ),
				'buttonText' => __( 'Upgrade Now', 'revenue' ),
				'url'        => self::pricing_url( 'holiday-hellobar' ),
			),
			array(
				'id'         => self::REGULAR_SALE_KEY,
				'start'      => self::REGULAR_SALE_START,
				'end'        => self::REGULAR_SALE_END,
				'heading'    => __( 'WowRevenue', 'revenue' ),
				'text'       => __( '– Unlock All Premium Features & Save Up to', 'revenue' ),
				'highlight'  => __( '40% Off', 'revenue' ),
				'buttonText' => __( 'Upgrade Now', 'revenue' ),
				'url'        => self::pricing_url( 'hellobar' ),
			),
		);
	}

	/**
	 * Hello bar ids the dismissal endpoint accepts.
	 *
	 * @return string[]
	 */
	public static function hellobar_keys() {
		return array_column( self::hellobars(), 'id' );
	}

	/**
	 * Overview sidebar artwork. While one is live it replaces the "Upgrade to Pro" card with the picture
	 * alone, linked to its `url`. Put the file in assets/img/banner/.
	 *
	 * @return array[]
	 */
	public static function sidebar_offers() {
		return array(
			array(
				'start' => self::HOLIDAY_SALE_START,
				'end'   => self::HOLIDAY_SALE_END,
				'image' => REVENUE_URL . 'assets/img/banner/Pro_banner_holiday.png',
				'alt'   => __( 'Holiday Sales: Upgrade to WowRevenue Pro and save up to 50% off', 'revenue' ),
				'url'   => self::pricing_url( 'holiday-plugin-sidebar' ),
			),
		);
	}

	/**
	 * Sales for the "Upgrade" link on the Plugins list. The first live one replaces the link's text and
	 * destination; outside them it reads "Upgrade".
	 *
	 * @return array[]
	 */
	public static function plugin_link_offers() {
		return array(
			array(
				'start' => self::HOLIDAY_SALE_START,
				'end'   => self::HOLIDAY_SALE_END,
				'text'  => __( 'Upgrade to Pro - Up to 50% Off', 'revenue' ),
				'url'   => self::pricing_url( 'holiday-plugin-meta' ),
			),
			array(
				'start' => self::REGULAR_SALE_START,
				'end'   => self::REGULAR_SALE_END,
				'text'  => __( 'Upgrade to Pro - Up to 40% Off', 'revenue' ),
				'url'   => self::pricing_url( 'plugin-meta' ),
			),
		);
	}

	/**
	 * The live hello bar for the current administrator, or null when none is live or it was dismissed.
	 *
	 * @return array|null
	 */
	public static function get_hellobar() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return null;
		}
		foreach ( self::hellobars() as $hellobar ) {
			if ( self::is_live( $hellobar ) && 'hide' !== Xpo::get_transient_without_cache( $hellobar['id'] ) ) {
				unset( $hellobar['start'], $hellobar['end'] );
				return $hellobar;
			}
		}
		return null;
	}

	/**
	 * The live sidebar artwork, without its dates, or null.
	 *
	 * @return array|null
	 */
	public static function get_sidebar_offer() {
		return self::first_live( self::sidebar_offers() );
	}

	/**
	 * The live Plugins-list link offer, without its dates, or null.
	 *
	 * @return array|null
	 */
	public static function get_plugin_link_offer() {
		return self::first_live( self::plugin_link_offers() );
	}

	/**
	 * Hide one hello bar for every administrator until its sale ends.
	 *
	 * @param string $id Hello bar id from hellobar_keys().
	 * @return bool False for an unknown id.
	 */
	public static function dismiss_hellobar( $id ) {
		foreach ( self::hellobars() as $hellobar ) {
			if ( $hellobar['id'] !== $id ) {
				continue;
			}
			// Expire with the sale, so the stored dismissal does not outlive it.
			$expiration = max( (int) strtotime( $hellobar['end'] ) - time(), DAY_IN_SECONDS );
			Xpo::set_transient_without_cache( $id, 'hide', $expiration );
			return true;
		}
		return false;
	}

	/**
	 * What the admin app needs, from Revenue_Options' localize data.
	 *
	 * @return array
	 */
	public static function for_localize() {
		return array(
			'helloBar'     => self::get_hellobar(),
			'sidebarOffer' => self::get_sidebar_offer(),
		);
	}

	/**
	 * The first entry whose dates include now, without its dates.
	 *
	 * @param array[] $offers Offers with `start` and `end`.
	 * @return array|null
	 */
	private static function first_live( $offers ) {
		foreach ( $offers as $offer ) {
			if ( self::is_live( $offer ) ) {
				unset( $offer['start'], $offer['end'] );
				return $offer;
			}
		}
		return null;
	}

	/**
	 * Whether now falls inside an entry's dates. Malformed dates count as not live.
	 *
	 * @param array $offer Entry with `start` and `end`.
	 * @return bool
	 */
	private static function is_live( $offer ) {
		$start = strtotime( $offer['start'] );
		$end   = strtotime( $offer['end'] );
		$now   = time();
		return false !== $start && false !== $end && $now >= $start && $now <= $end;
	}

	/**
	 * The pricing page with the sale's tracking parameters.
	 *
	 * @param string $medium The utm_medium value marketing gave for this placement.
	 * @return string
	 */
	private static function pricing_url( $medium ) {
		return add_query_arg(
			array(
				'utm_source'   => 'db-wowrevenue',
				'utm_medium'   => $medium,
				'utm_campaign' => 'wowrevenue-dashboard',
			),
			External_Urls::pricing()
		);
	}
}
