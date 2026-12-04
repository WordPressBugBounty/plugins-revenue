<?php
/**
 * Deactivation logic.
 *
 * @package Revenue
 */

namespace Revenue\Includes;

defined( 'ABSPATH' ) || exit;

/**
 * Deactivation class
 */
class Deactivation {

	/**
	 * Deactivate plugin
	 *
	 * @return void
	 */
	public static function deactivate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			$offset = 0;
			do {
				$sites = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $offset ) );
				foreach ( $sites as $site_id ) {
					switch_to_blog( (int) $site_id );
					try {
						self::clear_jobs();
					} finally {
						restore_current_blog();
					}
				}
				$offset += count( $sites );
			} while ( 100 === count( $sites ) );
			return;
		}
		self::clear_jobs();
	}

	private static function clear_jobs(): void {
		foreach ( array(
			Services\Analytics_Cron_Service::FLUSH_CRON_HOOK,
			Services\Analytics_Cron_Service::CLEANUP_CRON_HOOK,
			Services\Analytics_Cron_Service::LEGACY_ROLLUP_CRON_HOOK,
			Services\Wow_Mix_Match_Price_Sync::RESYNC_HOOK,
			Services\Wow_Mix_Match_Price_Sync::BATCH_HOOK,
			Services\Wow_Bundle_Price_Sync::RESYNC_HOOK,
			Services\Wow_Bundle_Price_Sync::BATCH_HOOK,
		) as $hook ) {
			wp_unschedule_hook( $hook );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, null, 'revenue' );
			}
		}
	}
}
