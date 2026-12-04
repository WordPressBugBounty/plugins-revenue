<?php
/**
 * Analytics Cron and Write-Buffer Flushing Service.
 *
 * Handles flushing buffered analytics counts to the database,
 * and pruning analytics rows outside the retention window.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Services;

use Revenue\Includes\DB\Analytics_DB;

defined( 'ABSPATH' ) || exit;

/**
 * Class Analytics_Cron_Service
 */
class Analytics_Cron_Service {

	/**
	 * Shared object-cache group for campaign analytics buffers.
	 */
	const CACHE_GROUP = 'revenue_campaign_analytics';

	/**
	 * Previous group, accessed only to drain/delete this plugin's prefixed buffers on upgrades.
	 * New analytics are never written here.
	 */
	private const LEGACY_CACHE_GROUP = 'campaign_analytics';

	private const BUFFER_LOCK_KEY = 'revx_buffer_lock';

	/**
	 * WP-Cron hook name for flushing buffers.
	 */
	const FLUSH_CRON_HOOK = 'revenue_analytics_flush_buffer';

	/**
	 * WP-Cron hook name for weekly retention cleanup.
	 */
	const CLEANUP_CRON_HOOK = 'revenue_analytics_cleanup';

	/**
	 * Previous WP-Cron hook name for monthly rollups.
	 */
	const LEGACY_ROLLUP_CRON_HOOK = 'revenue_analytics_rollup';

	/**
	 * Number of exact daily analytics days to retain.
	 */
	const RETENTION_DAYS = 365;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		$instance = new self();
		add_action( self::FLUSH_CRON_HOOK, array( $instance, 'flush_buffers' ) );
		add_action( self::CLEANUP_CRON_HOOK, array( $instance, 'perform_cleanup' ) );
		// Called on `init` priority 11, so hooking `init` again here would already be too late.
		$instance->maybe_schedule_jobs();
	}

	/**
	 * Schedule the cron jobs if they are not already scheduled.
	 *
	 * @return void
	 */
	public function maybe_schedule_jobs() {
		if ( ! wp_next_scheduled( self::FLUSH_CRON_HOOK ) ) {
			wp_schedule_event( time(), 'hourly', self::FLUSH_CRON_HOOK );
		}

		if ( wp_next_scheduled( self::LEGACY_ROLLUP_CRON_HOOK ) ) {
			wp_clear_scheduled_hook( self::LEGACY_ROLLUP_CRON_HOOK );
		}

		if ( ! wp_next_scheduled( self::CLEANUP_CRON_HOOK ) ) {
			wp_schedule_event( time(), 'weekly', self::CLEANUP_CRON_HOOK );
		}
	}

	/**
	 * Queue a count only when both the counter and its pending index can be updated.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $date Stat date.
	 * @param string $stat_column Validated stat column.
	 * @param int    $increment Count to add.
	 * @return bool Whether the increment was queued.
	 */
	public static function buffer_campaign_stat( int $campaign_id, string $date, string $stat_column, int $increment ): bool {
		return self::with_buffer_lock(
			static function () use ( $campaign_id, $date, $stat_column, $increment ): bool {
				$buffer_key   = "revx_buf_{$campaign_id}_{$date}_{$stat_column}";
				$tracking_key = "{$campaign_id}|{$date}|{$stat_column}";
				$pending_keys = wp_cache_get( 'revx_pending_buffers', self::CACHE_GROUP, true );
				$pending_keys = is_array( $pending_keys ) ? $pending_keys : array();
				if ( ! in_array( $tracking_key, $pending_keys, true ) ) {
					$pending_keys[] = $tracking_key;
					if ( ! wp_cache_set( 'revx_pending_buffers', $pending_keys, self::CACHE_GROUP, DAY_IN_SECONDS ) ) {
						return false;
					}
				}
				return false !== wp_cache_incr( $buffer_key, $increment, self::CACHE_GROUP )
					|| wp_cache_add( $buffer_key, $increment, self::CACHE_GROUP, DAY_IN_SECONDS );
			}
		);
	}

	/**
	 * Serialize cache mutations across storefront requests and cron.
	 *
	 * @param callable $operation Cache operation that returns its success status.
	 * @return bool
	 */
	private static function with_buffer_lock( callable $operation ): bool {
		$owner = wp_generate_uuid4();
		if ( ! wp_cache_add( self::BUFFER_LOCK_KEY, $owner, self::CACHE_GROUP, 5 * MINUTE_IN_SECONDS ) ) {
			return false;
		}

		try {
			return $operation();
		} finally {
			if ( $owner === wp_cache_get( self::BUFFER_LOCK_KEY, self::CACHE_GROUP, true ) ) {
				wp_cache_delete( self::BUFFER_LOCK_KEY, self::CACHE_GROUP );
			}
		}
	}

	/**
	 * Drop a deleted campaign's buffered counts.
	 *
	 * The cron also skips deleted campaigns when it already holds the buffer lock.
	 *
	 * @param int $campaign_id Campaign that was deleted.
	 * @return void
	 */
	public static function discard_campaign_buffers( $campaign_id ) {
		if ( ! function_exists( 'wp_using_ext_object_cache' ) || ! wp_using_ext_object_cache() ) {
			return;
		}

		self::with_buffer_lock(
			static function () use ( $campaign_id ): bool {
				foreach ( array( self::CACHE_GROUP, self::LEGACY_CACHE_GROUP ) as $cache_group ) {
					self::discard_campaign_group_buffers( absint( $campaign_id ), $cache_group );
				}
				return true;
			}
		);
	}

	/**
	 * Discard one campaign's known buffers without touching unrelated cache entries.
	 *
	 * @param int    $campaign_id Deleted campaign ID.
	 * @param string $cache_group Current or legacy analytics group.
	 * @return void
	 */
	private static function discard_campaign_group_buffers( int $campaign_id, string $cache_group ): void {
		$pending_keys = wp_cache_get( 'revx_pending_buffers', $cache_group, true );

		if ( empty( $pending_keys ) || ! is_array( $pending_keys ) ) {
			return;
		}

		$remaining = array();

		foreach ( $pending_keys as $tracking_key ) {
			$parts = self::parse_tracking_key( $tracking_key );

			// Anything malformed is left for flush_buffers() to skip, as it already does.
			if ( ! $parts || absint( $parts[0] ) !== $campaign_id ) {
				$remaining[] = $tracking_key;
				continue;
			}

			wp_cache_delete( "revx_buf_{$parts[0]}_{$parts[1]}_{$parts[2]}", $cache_group );
		}

		if ( empty( $remaining ) ) {
			wp_cache_delete( 'revx_pending_buffers', $cache_group );
			return;
		}

		if ( $remaining !== $pending_keys ) {
			wp_cache_set( 'revx_pending_buffers', $remaining, $cache_group, DAY_IN_SECONDS );
		}
	}

	/**
	 * Flush pending buffered analytics counts from object cache to the DB.
	 *
	 * @return void
	 */
	public function flush_buffers() {
		if ( ! function_exists( 'wp_using_ext_object_cache' ) || ! wp_using_ext_object_cache() ) {
			return;
		}

		self::with_buffer_lock(
			function (): bool {
				foreach ( array( self::CACHE_GROUP, self::LEGACY_CACHE_GROUP ) as $cache_group ) {
					$this->flush_cache_group( $cache_group );
				}
				return true;
			}
		);
	}

	/**
	 * Drain known Revenue buffers, including pending counters from the previous group.
	 *
	 * @param string $cache_group Current or legacy analytics group.
	 * @return void
	 */
	private function flush_cache_group( string $cache_group ): void {
		$pending_keys = wp_cache_get( 'revx_pending_buffers', $cache_group, true );
		if ( empty( $pending_keys ) || ! is_array( $pending_keys ) ) {
			return;
		}

		$analytics_db = Analytics_DB::instance();
		$remaining    = array();
		$seen         = array();

		foreach ( $pending_keys as $tracking_key ) {
			$parts = self::parse_tracking_key( $tracking_key );
			if ( ! $parts ) {
				$remaining[] = $tracking_key;
				continue;
			}
			if ( isset( $seen[ $tracking_key ] ) ) {
				continue;
			}
			$seen[ $tracking_key ] = true;

			list( $campaign_id, $date, $stat_column ) = $parts;
			$buffer_key                               = "revx_buf_{$campaign_id}_{$date}_{$stat_column}";
			$count                                    = (int) wp_cache_get( $buffer_key, $cache_group, true );
			if ( $count > 0 && false === $analytics_db->upsert_campaign_stat( (int) $campaign_id, $date, $stat_column, $count ) ) {
				$remaining[] = $tracking_key;
				continue;
			}
			wp_cache_delete( $buffer_key, $cache_group );
		}

		// Leave unrelated/malformed entries in the previous shared group untouched.
		if ( empty( $remaining ) ) {
			wp_cache_delete( 'revx_pending_buffers', $cache_group );
		} elseif ( $remaining !== $pending_keys ) {
			wp_cache_set( 'revx_pending_buffers', $remaining, $cache_group, DAY_IN_SECONDS );
		}
	}

	/**
	 * Recognize only this plugin's analytics tracking keys in a potentially shared cache.
	 *
	 * @param mixed $tracking_key Cached tracking key.
	 * @return array
	 */
	private static function parse_tracking_key( $tracking_key ): array {
		if ( ! is_string( $tracking_key ) || ! preg_match( '/^0*[1-9][0-9]*\|[0-9]{4}-[0-9]{2}-[0-9]{2}\|(?:add_to_cart_count|checkout_count|impression_count|rejection_count)$/D', $tracking_key ) ) {
			return array();
		}
		$parts = explode( '|', $tracking_key );
		$date  = explode( '-', $parts[1] );
		return checkdate( (int) $date[1], (int) $date[2], (int) $date[0] ) ? $parts : array();
	}

	/**
	 * Perform weekly analytics retention cleanup.
	 *
	 * @return void
	 */
	public function perform_cleanup() {
		Analytics_DB::instance()->delete_analytics_older_than( self::RETENTION_DAYS );
	}
}
