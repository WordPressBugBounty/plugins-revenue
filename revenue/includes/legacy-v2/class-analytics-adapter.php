<?php
/**
 * Analytics Adapter for Legacy V2 Events.
 *
 * @package Revenue\Includes\Legacy_V2
 */

namespace Revenue\Includes\Legacy_V2;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Revenue\Includes\DB\Analytics_DB;
use Revenue\Includes\Traits\SingletonTrait;

class Legacy_V2_Analytics_Adapter {
	use SingletonTrait;

	/**
	 * Increment and record a legacy campaign impression event.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool
	 */
	public function increment_impression( $campaign_id ) {
		$campaign_id = (int) $campaign_id;
		if ( ! $campaign_id ) {
			return false;
		}

		if ( class_exists( '\\Revenue\\Includes\\Revenue_Analytics' ) ) {
			\Revenue\Includes\Revenue_Analytics::instance()->update_campaign_stat( $campaign_id, 'impression_count' );
		}

		return true;
	}

	/**
	 * Record a legacy campaign impression event.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool
	 */
	public static function record_impression( $campaign_id ) {
		return self::instance()->increment_impression( $campaign_id );
	}

	/**
	 * Record a legacy campaign conversion/order event.
	 *
	 * @param int   $campaign_id Campaign ID.
	 * @param float $revenue Revenue amount generated.
	 * @return bool
	 */
	public static function record_conversion( $campaign_id, $revenue = 0.0 ) {
		$campaign_id = (int) $campaign_id;
		if ( ! $campaign_id ) {
			return false;
		}

		if ( class_exists( '\\Revenue\\Includes\\Revenue_Analytics' ) ) {
			\Revenue\Includes\Revenue_Analytics::instance()->update_campaign_stat( $campaign_id, 'order_count' );
		}

		return true;
	}
}
