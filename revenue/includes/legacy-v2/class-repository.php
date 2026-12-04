<?php
/**
 * Raw Repository for Legacy V2 Campaign Data Access.
 * Retrieves untouched database records for V2 campaigns without V3 hydration.
 *
 * @package Revenue\Includes\Legacy_V2
 */

namespace Revenue\Includes\Legacy_V2;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Legacy_V2_Repository {
	/** Clear only this runtime's list caches after an owned editor mutation. */
	public static function reset_cache(): void {
		self::$cache_by_type = array();
		self::$cache_active = null;
	}


	/**
	 * Per-request static cache for get_legacy_campaigns_by_type().
	 */
	private static $cache_by_type = array();

	/**
	 * Per-request static cache for get_active_legacy_campaigns().
	 */
	private static $cache_active = null;

	/**
	 * Get raw campaign row by ID.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array|false Raw associative array or false.
	 */
	public static function get_campaign( $campaign_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'revenue_campaigns';
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, table name is $wpdb->prefix based
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, (int) $campaign_id ),
			ARRAY_A
		);

		return $row && Legacy_V2_Router::is_legacy_campaign( $row ) ? $row : false;
	}

	/**
	 * Get all raw campaign meta for a given campaign ID.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array Associative array of meta_key => meta_value.
	 */
	public static function get_campaign_meta( $campaign_id ) {
		global $wpdb;
		$table   = $wpdb->prefix . 'revenue_campaign_meta';
		$results = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, table name is $wpdb->prefix based
			$wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE campaign_id = %d', $table, (int) $campaign_id ),
			ARRAY_A
		);

		$meta = array();
		if ( $results ) {
			foreach ( $results as $row ) {
				$meta[ $row['meta_key'] ] = maybe_unserialize( $row['meta_value'] );
			}
		}

		return $meta;
	}

	/**
	 * Get specific meta value for a campaign ID.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $meta_key    Meta key name.
	 * @param mixed  $default     Default value if not found.
	 * @return mixed
	 */
	public static function get_campaign_meta_value( $campaign_id, $meta_key, $default = false ) {
		global $wpdb;
		$table = $wpdb->prefix . 'revenue_campaign_meta';
		$val   = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, table name is $wpdb->prefix based
			$wpdb->prepare( 'SELECT meta_value FROM %i WHERE campaign_id = %d AND meta_key = %s', $table, (int) $campaign_id, $meta_key )
		);

		return ( null !== $val ) ? maybe_unserialize( $val ) : $default;
	}

	/**
	 * Get campaign triggers (includes only).
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array Array of trigger rows.
	 */
	public static function get_campaign_triggers( $campaign_id ) {
		global $wpdb;
		$table   = $wpdb->prefix . 'revenue_campaign_triggers';
		$results = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, table name is $wpdb->prefix based
			$wpdb->prepare(
				"SELECT * FROM %i WHERE campaign_id = %d AND (trigger_action IS NULL OR trigger_action = '' OR trigger_action = 'include')",
				$table,
				(int) $campaign_id
			),
			ARRAY_A
		);

		return $results ? $results : array();
	}

	/**
	 * Get campaign trigger excludes.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array Array of trigger exclude rows.
	 */
	public static function get_campaign_trigger_excludes( $campaign_id ) {
		global $wpdb;
		$table   = $wpdb->prefix . 'revenue_campaign_triggers';
		$results = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, table name is $wpdb->prefix based
			$wpdb->prepare(
				"SELECT * FROM %i WHERE campaign_id = %d AND trigger_action = 'exclude'",
				$table,
				(int) $campaign_id
			),
			ARRAY_A
		);

		return $results ? $results : array();
	}

	/**
	 * Get active legacy V2 campaigns filtered by campaign type.
	 *
	 * @param string $type Campaign type.
	 * @return array List of raw campaign arrays.
	 */
	public static function get_legacy_campaigns_by_type( $type ) {
		if ( isset( self::$cache_by_type[ $type ] ) ) {
			return self::$cache_by_type[ $type ];
		}

		global $wpdb;
		$table   = $wpdb->prefix . 'revenue_campaigns';
		$results = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, table name is $wpdb->prefix based
			$wpdb->prepare(
				"SELECT * FROM %i WHERE campaign_type = %s AND campaign_status = 'publish' AND (campaign_version IS NULL OR campaign_version = '' OR CAST(SUBSTRING_INDEX(campaign_version, '.', 1) AS UNSIGNED) < 3)",
				$table,
				sanitize_key( $type )
			),
			ARRAY_A
		);

		if ( ! is_array( $results ) ) {
			self::$cache_by_type[ $type ] = array();
			return array();
		}

		self::prime_eligibility( $results );

		$filtered = array_values(
			array_filter(
				$results,
				static function ( $row ) {
					return Legacy_V2_Router::is_legacy_campaign( $row )
						&& \Revenue\Includes\Campaigns\Campaign_Runnable::is_id_eligible(
							(int) $row['id']
						);
				}
			)
		);

		self::$cache_by_type[ $type ] = $filtered;
		return $filtered;
	}

	/**
	 * Get all active legacy V2 campaigns from the database.
	 *
	 * @return array List of raw campaign arrays.
	 */
	public static function get_active_legacy_campaigns() {
		if ( null !== self::$cache_active ) {
			return self::$cache_active;
		}

		global $wpdb;
		$table   = $wpdb->prefix . 'revenue_campaigns';
		$results = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, table name is $wpdb->prefix based
			$wpdb->prepare(
				"SELECT * FROM %i WHERE campaign_status = 'publish' AND (campaign_version IS NULL OR campaign_version = '' OR CAST(SUBSTRING_INDEX(campaign_version, '.', 1) AS UNSIGNED) < 3)",
				$table
			),
			ARRAY_A
		);

		if ( ! is_array( $results ) ) {
			self::$cache_active = array();
			return array();
		}

		self::prime_eligibility( $results );

		$filtered = array_values(
			array_filter(
				$results,
				static function ( $row ) {
					return Legacy_V2_Router::is_legacy_campaign( $row )
						&& \Revenue\Includes\Campaigns\Campaign_Runnable::is_id_eligible(
							(int) $row['id']
						);
				}
			)
		);

		self::$cache_active = $filtered;
		return $filtered;
	}

	/**
	 * Warm the row and meta caches is_id_eligible() reads, so the filter below costs one query, not two per row.
	 *
	 * @param array $rows Full campaign rows.
	 * @return void
	 */
	private static function prime_eligibility( array $rows ) {
		$db = \Revenue\Includes\DB\Campaigns_DB::instance();
		$db->cache_raw_campaign_rows( $rows );
		$db->prime_campaign_meta( wp_list_pluck( $rows, 'id' ) );
	}
}
