<?php
/**
 * Analytics DB gateway.
 *
 * @package Revenue
 */

namespace Revenue\Includes\DB;

use Revenue\Includes\Traits\SingletonTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Campaign analytics table data-access helpers.
 */
class Analytics_DB {
	use SingletonTrait;

	/**
	 * Get analytics table name.
	 *
	 * @return string
	 */
	public function analytics_table() {
		global $wpdb;

		return $wpdb->prefix . 'revenue_campaign_analytics';
	}

	/**
	 * Meta key that attributes a WooCommerce order to a campaign.
	 *
	 * @var string
	 */
	const ORDER_CAMPAIGN_META_KEY = '_revx_campaign_id';

	/**
	 * Whether WooCommerce's order stats table is available.
	 *
	 * Callers must degrade to zeros when it is missing (stores without WC Analytics).
	 *
	 * @return bool
	 */
	public function order_stats_table_exists() {
		$cache_key = 'revx_wc_order_stats_exists';
		$cached    = wp_cache_get( $cache_key, 'revenue' );

		// Cached as a string: `wp_cache_get()` returns false for both "not cached" and a cached `false`.
		if ( is_string( $cached ) ) {
			return 'yes' === $cached;
		}

		global $wpdb;

		$table  = $wpdb->prefix . 'wc_order_stats';
		$exists = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- table existence check has no WP API, result is object-cached

		wp_cache_set( $cache_key, $exists ? 'yes' : 'no', 'revenue', 3600 );

		return $exists;
	}

	/**
	 * SQL condition that drops orders WooCommerce Analytics does not report on.
	 *
	 * Follows the store's excluded statuses setting so revenue matches WooCommerce Analytics.
	 *
	 * @param string $alias Alias of the wc_order_stats table in the query.
	 * @return array{sql: string, args: array} Condition without a leading AND, and its ordered placeholder args.
	 */
	public function build_reportable_status_condition( $alias ) {
		$excluded = (array) get_option( 'woocommerce_excluded_report_order_statuses', array( 'pending', 'failed', 'cancelled' ) );
		$excluded = array_merge( $excluded, array( 'trash', 'auto-draft' ) );

		$statuses = array();
		foreach ( array_filter( array_map( 'sanitize_key', $excluded ) ) as $status ) {
			$statuses[] = 'wc-' . preg_replace( '/^wc-/', '', $status );
		}
		$statuses = array_values( array_unique( $statuses ) );

		// Never empty: 'trash' and 'auto-draft' are always excluded.
		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );

		return array(
			'sql'  => "%i.status NOT IN ({$placeholders})",
			'args' => array_merge( array( $alias ), $statuses ),
		);
	}

	/**
	 * Derived table of refunded amounts per parent order (refund rows are negative).
	 *
	 * @return string Sub-select exposing `parent_id`, `refunded_sales` and `refunded_net`.
	 */
	public function build_refund_totals_select() {
		global $wpdb;

		return "SELECT parent_id,
				SUM(total_sales) AS refunded_sales,
				SUM(net_total) AS refunded_net
			FROM {$wpdb->prefix}wc_order_stats
			WHERE parent_id > 0
			GROUP BY parent_id";
	}

	/**
	 * Build the per-campaign analytics aggregate as a grouped sub-select.
	 *
	 * Grouped by `campaign_id`, so it can be LEFT JOINed without changing the campaigns row count.
	 *
	 * @param array $campaign_ids Restrict to these campaigns; empty means every campaign.
	 * @return array{sql: string, args: array} SQL fragment and its ordered placeholder args.
	 */
	public function build_analytics_totals_subquery( array $campaign_ids = array() ) {
		$campaign_ids = array_values( array_filter( array_map( 'absint', $campaign_ids ) ) );

		$where = '';
		$args  = array();

		if ( ! empty( $campaign_ids ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $campaign_ids ), '%d' ) );
			$where        = " WHERE campaign_id IN ({$placeholders})";
			$args         = $campaign_ids;
		}

		$sql = "SELECT campaign_id,
				SUM(add_to_cart_count) AS add_to_cart_count,
				SUM(checkout_count) AS checkout_count,
				SUM(impression_count) AS impression_count
			FROM {$this->analytics_table()}{$where}
			GROUP BY campaign_id";

		return array(
			'sql'  => $sql,
			'args' => $args,
		);
	}

	/**
	 * Build the per-campaign order/revenue aggregate as a grouped sub-select.
	 *
	 * The attribution meta is an unnormalised string ('5' and '05'), so it is CAST to UNSIGNED to merge them; `SELECT DISTINCT` stops a doubled meta row summing twice.
	 *
	 * Callers must check `order_stats_table_exists()` first.
	 *
	 * @param array $campaign_ids Restrict to these campaigns; empty means every campaign.
	 * @return array{sql: string, args: array} SQL fragment and its ordered placeholder args.
	 */
	public function build_orders_totals_subquery( array $campaign_ids = array() ) {
		global $wpdb;

		$map = $this->build_order_campaign_map_select( $campaign_ids );

		$status = $this->build_reportable_status_condition( 'wcos' );
		$refund = $this->build_refund_totals_select();

		$sql = "SELECT pm.campaign_id,
				COUNT(*) AS orders_count,
				SUM(wcos.total_sales + COALESCE(rf.refunded_sales, 0)) AS total_sales
			FROM ( {$map['sql']} ) pm
			INNER JOIN {$wpdb->prefix}wc_order_stats wcos ON wcos.order_id = pm.order_id AND {$status['sql']}
			LEFT JOIN ( {$refund} ) rf ON rf.parent_id = wcos.order_id
			GROUP BY pm.campaign_id";

		// Placeholder order follows the SQL text: the map sub-select, then the status condition.
		return array(
			'sql'  => $sql,
			'args' => array_merge( $map['args'], $status['args'] ),
		);
	}

	/**
	 * Build the canonicalised order-to-campaign mapping as a sub-select.
	 *
	 * One row per (order, campaign) pair; see `build_orders_totals_subquery()` for why the CAST and DISTINCT matter.
	 *
	 * @param array $campaign_ids Restrict to these campaigns; empty means every campaign.
	 * @return array{sql: string, args: array} SQL fragment and its ordered placeholder args.
	 */
	public function build_order_campaign_map_select( array $campaign_ids = array() ) {
		global $wpdb;

		$campaign_ids = array_values( array_filter( array_map( 'absint', $campaign_ids ) ) );

		$use_hpos     = revenue()->is_custom_orders_table_usages_enabled();
		$meta_table   = $use_hpos ? "{$wpdb->prefix}wc_orders_meta" : "{$wpdb->prefix}postmeta";
		$order_id_col = $use_hpos ? 'order_id' : 'post_id';

		$where = '';
		$args  = array( $order_id_col, $meta_table, self::ORDER_CAMPAIGN_META_KEY );

		if ( ! empty( $campaign_ids ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $campaign_ids ), '%d' ) );
			$where        = " AND CAST(meta_value AS UNSIGNED) IN ({$placeholders})";
			$args         = array_merge( $args, $campaign_ids );
		}

		// No literal `%` below: these fragments go through $wpdb->prepare(), so one would need doubling.
		$sql = "SELECT DISTINCT %i AS order_id,
				CAST(meta_value AS UNSIGNED) AS campaign_id
			FROM %i
			WHERE meta_key = %s
				AND meta_value REGEXP '^[0-9]+$'{$where}";

		return array(
			'sql'  => $sql,
			'args' => $args,
		);
	}

	/**
	 * Delete analytics rows for a campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool
	 */
	public function delete_campaign_analytics( $campaign_id ) {
		global $wpdb;

		return (bool) $wpdb->delete( $this->analytics_table(), array( 'campaign_id' => absint( $campaign_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
	}

	/**
	 * Read analytics rows for a campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array
	 */
	public function get_campaign_analytics( $campaign_id ) {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE campaign_id = %d', $this->analytics_table(), absint( $campaign_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Read campaign stat row for a date and dynamic stat column.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $date        Date (Y-m-d).
	 * @param string $stat_column Validated stat column.
	 * @return array|null
	 */
	public function get_campaign_stat_row( $campaign_id, $date ) {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare(
				'SELECT * FROM %i WHERE campaign_id = %d AND date = %s',
				$this->analytics_table(),
				absint( $campaign_id ),
				$date
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Update a single stat column on analytics row.
	 *
	 * @param int    $row_id      Row ID.
	 * @param string $stat_column Validated stat column.
	 * @param int    $value       New value.
	 * @return int|false
	 */
	public function update_campaign_stat_value( $row_id, $stat_column, $value ) {
		global $wpdb;

		return $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$this->analytics_table(),
			array( $stat_column => (int) $value ),
			array( 'id' => absint( $row_id ) ),
			array( '%d' ),
			array( '%d' )
		);
	}

	/**
	 * Insert campaign stat row.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $date        Date (Y-m-d).
	 * @param string $stat_column Validated stat column.
	 * @param int    $value       Stat value.
	 * @return int|false
	 */
	public function insert_campaign_stat_row( $campaign_id, $date, $stat_column, $value ) {
		global $wpdb;

		$result = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no user input
			$this->analytics_table(),
			array(
				'campaign_id' => absint( $campaign_id ),
				'date'        => $date,
				$stat_column  => (int) $value,
			),
			array( '%d', '%s', '%d' )
		);

		if ( false === $result ) {
			return false;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Atomically increment a stat for an existing campaign.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $date        Date (Y-m-d).
	 * @param string $stat_column Validated column name.
	 * @param int    $value       Increment value.
	 * @return int|false Zero if the campaign has been deleted. False on database failure.
	 */
	public function upsert_campaign_stat( $campaign_id, $date, $stat_column, $value = 1 ) {
		global $wpdb;

		$allowed_columns = array( 'add_to_cart_count', 'checkout_count', 'impression_count', 'rejection_count' );
		if ( ! in_array( $stat_column, $allowed_columns, true ) ) {
			return false;
		}

		$value = (int) $value;

		return $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare(
				'INSERT INTO %i (campaign_id, date, %i)
				 SELECT id, %s, %d FROM %i WHERE id = %d LOCK IN SHARE MODE
				 ON DUPLICATE KEY UPDATE %i = %i + %d',
				$this->analytics_table(),
				$stat_column,
				$date,
				$value,
				Campaigns_DB::instance()->campaigns_table(),
				absint( $campaign_id ),
				$stat_column,
				$stat_column,
				$value
			)
		);
	}

	/**
	 * Delete campaign analytics rows outside the retained calendar-day window.
	 *
	 * @param int $days Number of exact daily analytics dates to retain, including today.
	 * @return int|false Number of deleted rows, or false on failure.
	 */
	public function delete_analytics_older_than( $days = 365 ) {
		global $wpdb;

		$days = absint( $days );
		if ( 0 === $days ) {
			return false;
		}

		$table       = $this->analytics_table();
		$today       = new \DateTimeImmutable( current_time( 'Y-m-d' ), wp_timezone() );
		$cutoff_date = $today->modify( '-' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' );

		return $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare(
				'DELETE FROM %i WHERE date < %s',
				$table,
				$cutoff_date
			)
		);
	}

	/**
	 * Rollup daily rows older than $days into monthly aggregated rows.
	 *
	 * @param int $days Cutoff days (default 90 days).
	 * @return bool
	 */
	public function rollup_older_stats( $days = 90 ) {
		global $wpdb;

		$days  = absint( $days );
		$table = $this->analytics_table();

		$cutoff_date = gmdate( 'Y-m-d', strtotime( "-{$days} days" ) );

		// We will group stats older than cutoff date by campaign_id and first day of month (YYYY-MM-01)
		$rollups = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare(
				"SELECT 
					campaign_id, 
					DATE_FORMAT(date, '%%Y-%%m-01') AS month_date, 
					SUM(add_to_cart_count) AS total_add_to_cart, 
					SUM(checkout_count) AS total_checkout, 
					SUM(impression_count) AS total_impression
				 FROM %i 
				 WHERE date < %s 
				 GROUP BY campaign_id, DATE_FORMAT(date, '%%Y-%%m-01')",
				$table,
				$cutoff_date
			)
		);

		if ( empty( $rollups ) ) {
			return true;
		}

		foreach ( $rollups as $rollup ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
				$wpdb->prepare(
					'INSERT INTO %i (campaign_id, date, add_to_cart_count, checkout_count, impression_count)
					 VALUES (%d, %s, %d, %d, %d)
					 ON DUPLICATE KEY UPDATE 
					 	add_to_cart_count = %d,
					 	checkout_count = %d,
					 	impression_count = %d',
					$table,
					absint( $rollup->campaign_id ),
					$rollup->month_date,
					(int) $rollup->total_add_to_cart,
					(int) $rollup->total_checkout,
					(int) $rollup->total_impression,
					(int) $rollup->total_add_to_cart,
					(int) $rollup->total_checkout,
					(int) $rollup->total_impression
				)
			);
		}

		// Delete raw daily rows older than cutoff date (except rollup rows themselves, which have date YYYY-MM-01)
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare(
				"DELETE FROM %i 
				 WHERE date < %s AND DATE_FORMAT(date, '%%d') != '01'",
				$table,
				$cutoff_date
			)
		);

		return true;
	}

	/**
	 * Read recent order stats joined with campaigns.
	 *
	 * @param int  $per_page  Items per page.
	 * @param int  $offset    Query offset.
	 * @param bool $use_hpos  Whether HPOS metadata table is enabled.
	 * @return array
	 */
	public function get_recent_order_stats_rows( $per_page, $offset, $use_hpos = false ) {
		global $wpdb;

		$order_meta_select = $use_hpos
			? "SELECT order_id, meta_value AS campaign_id FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key = '_revx_campaign_id'"
			: "SELECT post_id AS order_id, meta_value AS campaign_id FROM {$wpdb->prefix}postmeta WHERE meta_key = '_revx_campaign_id'";

		$query = "
			SELECT
				wcos.order_id as order_id,
				rc.campaign_name as campaign_name,
				MIN(wcos.date_created) as order_date,
				wcos.status as status,
				SUM(COALESCE(wcos.total_sales, 0)) AS total
			FROM
				{$wpdb->prefix}revenue_campaigns rc
			INNER JOIN ($order_meta_select) co ON rc.id = co.campaign_id
			LEFT JOIN {$wpdb->prefix}wc_order_stats wcos ON co.order_id = wcos.order_id
			GROUP BY rc.id, wcos.status, wcos.order_id
			ORDER BY order_date DESC
			LIMIT %d OFFSET %d
		";

		$results = $wpdb->get_results( $wpdb->prepare( $query, (int) $per_page, (int) $offset ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- SQL built from prefixed table names and fixed fragments, no user input

		return is_array( $results ) ? $results : array();
	}

	/**
	 * Read recent order stats count.
	 *
	 * @param bool $use_hpos Whether HPOS metadata table is enabled.
	 * @return int
	 */
	public function get_recent_order_stats_count( $use_hpos = false ) {
		global $wpdb;

		$meta_table   = $use_hpos ? "{$wpdb->prefix}wc_orders_meta" : "{$wpdb->prefix}postmeta";
		$order_id_col = $use_hpos ? 'order_id' : 'post_id';

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, every value bound by prepare()
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT wcos.order_id)
				FROM {$wpdb->prefix}revenue_campaigns rc
				INNER JOIN ( SELECT %i AS order_id, meta_value AS campaign_id FROM %i WHERE meta_key = %s ) co ON rc.id = co.campaign_id
				LEFT JOIN {$wpdb->prefix}wc_order_stats wcos ON co.order_id = wcos.order_id",
				$order_id_col,
				$meta_table,
				self::ORDER_CAMPAIGN_META_KEY
			)
		);
	}

	/**
	 * Read campaign analytics sums grouped by date.
	 *
	 * @param int    $campaign_id Campaign ID filter.
	 * @param string $start_date  Start date (Y-m-d).
	 * @param string $end_date    End date (Y-m-d).
	 * @return array
	 */
	public function get_campaign_analytics_sums_by_date( $campaign_id = 0, $start_date = '', $end_date = '' ) {
		global $wpdb;

		$where_clauses = array();
		// The table is bound first, so the query is always prepared.
		$params = array( $this->analytics_table() );

		if ( $campaign_id ) {
			$where_clauses[] = 'campaign_id = %d';
			$params[]        = absint( $campaign_id );
		}

		if ( $start_date && $end_date ) {
			$where_clauses[] = 'date BETWEEN %s AND %s';
			$params[]        = $start_date;
			$params[]        = $end_date;
		}

		$where_sql = ! empty( $where_clauses ) ? 'WHERE ' . implode( ' AND ', $where_clauses ) : '';

		$query = "SELECT date,
				SUM(add_to_cart_count) as add_to_cart_count,
				SUM(checkout_count) as checkout_count,
				SUM(impression_count) as impression_count
			FROM %i
			{$where_sql}
			GROUP BY date";

		$results = $wpdb->get_results( $wpdb->prepare( $query, $params ), ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- WHERE holds placeholders only, every value bound by prepare()

		return is_array( $results ) ? $results : array();
	}

	/**
	 * Read order stats grouped by date.
	 *
	 * @param int    $campaign_id Campaign ID filter.
	 * @param string $start_date  Start datetime (Y-m-d H:i:s).
	 * @param string $end_date    End datetime (Y-m-d H:i:s).
	 * @param bool   $use_hpos    Whether HPOS metadata table is enabled.
	 * @return array
	 */
	public function get_order_stats_grouped_by_date( $campaign_id = 0, $start_date = '', $end_date = '', $use_hpos = false ) {
		global $wpdb;

		// Placeholder order follows the SQL text: meta sub-select, its WHERE, status condition, date range.
		$params = array(
			$use_hpos ? 'order_id' : 'post_id',
			$use_hpos ? "{$wpdb->prefix}wc_orders_meta" : "{$wpdb->prefix}postmeta",
			self::ORDER_CAMPAIGN_META_KEY,
		);

		$where_clauses = array(
			'meta_key = %s',
			'meta_value IS NOT NULL',
		);

		if ( $campaign_id ) {
			$where_clauses[] = 'meta_value = %s';
			$params[]        = (string) absint( $campaign_id );
		}

		$where_sql = 'WHERE ' . implode( ' AND ', $where_clauses );

		$status = $this->build_reportable_status_condition( 'order_stats' );
		$params = array_merge( $params, $status['args'] );

		$query_sql = "
			SELECT
				DATE(order_stats.date_created) as date,
				SUM(order_stats.total_sales + COALESCE(rf.refunded_sales, 0)) as total_sales,
				COUNT(order_stats.order_id) as orders_count,
				SUM(order_stats.net_total + COALESCE(rf.refunded_net, 0)) as net_total,
				AVG(order_stats.total_sales + COALESCE(rf.refunded_sales, 0)) as average_order_value
			FROM {$wpdb->prefix}wc_order_stats as order_stats
			INNER JOIN (
				SELECT %i AS order_id, meta_value AS campaign_id FROM %i
				{$where_sql}
			) as campaign_orders ON order_stats.order_id = campaign_orders.order_id
			LEFT JOIN ( {$this->build_refund_totals_select()} ) rf ON rf.parent_id = order_stats.order_id
			WHERE {$status['sql']}";

		if ( $start_date && $end_date ) {
			$query_sql .= ' AND order_stats.date_created BETWEEN %s AND %s';
			$params[]   = $start_date;
			$params[]   = $end_date;
		}

		$query_sql .= ' GROUP BY DATE(order_stats.date_created)';

		$results = $wpdb->get_results( $wpdb->prepare( $query_sql, $params ), ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- fragments hold placeholders only, every value bound by prepare()

		return is_array( $results ) ? $results : array();
	}

	/**
	 * Read most-performing campaign rows.
	 *
	 * @param int  $per_page Items per page.
	 * @param int  $offset   Offset.
	 * @param bool $use_hpos Unused; the HPOS branch is resolved by the shared sub-select.
	 * @return array
	 */
	public function get_most_performing_campaign_rows( $per_page, $offset, $use_hpos = false ) {
		global $wpdb;

		$orders = $this->build_order_campaign_map_select();
		$status = $this->build_reportable_status_condition( 'order_stats' );

		$sql = "
			SELECT
				DATE(order_stats.date_created) AS date,
				campaigns.id AS campaign_id,
				campaigns.campaign_name AS campaign_name,
				campaigns.campaign_placement AS page,
				COUNT(DISTINCT order_stats.order_id) AS orders_count,
				SUM(COALESCE(order_stats.total_sales, 0) + COALESCE(rf.refunded_sales, 0)) AS total_sales
			FROM {$wpdb->prefix}revenue_campaigns AS campaigns
			LEFT JOIN ( {$orders['sql']} ) AS orders ON campaigns.id = orders.campaign_id
			LEFT JOIN {$wpdb->prefix}wc_order_stats AS order_stats ON order_stats.order_id = orders.order_id AND {$status['sql']}
			LEFT JOIN ( {$this->build_refund_totals_select()} ) rf ON rf.parent_id = order_stats.order_id
			GROUP BY campaigns.id, DATE(order_stats.date_created)
			ORDER BY total_sales DESC
			LIMIT %d OFFSET %d";

		// Placeholder order follows the SQL text: map sub-select, status condition, LIMIT/OFFSET.
		$args = array_merge( $orders['args'], $status['args'], array( (int) $per_page, (int) $offset ) );

		$results = $wpdb->get_results( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- fragments hold placeholders only, every value bound by prepare()

		return is_array( $results ) ? $results : array();
	}

	/**
	 * Read total count of most-performing campaign rows for pagination.
	 *
	 * @param bool $use_hpos Unused; the HPOS branch is resolved by the shared sub-select.
	 * @return int
	 */
	public function get_most_performing_campaign_rows_count( $use_hpos = false ) {
		global $wpdb;

		$orders = $this->build_order_campaign_map_select();
		$status = $this->build_reportable_status_condition( 'order_stats' );

		$sql = "
			SELECT COUNT(DISTINCT campaigns.id, DATE(order_stats.date_created))
			FROM {$wpdb->prefix}revenue_campaigns AS campaigns
			LEFT JOIN ( {$orders['sql']} ) AS orders ON campaigns.id = orders.campaign_id
			LEFT JOIN {$wpdb->prefix}wc_order_stats AS order_stats ON order_stats.order_id = orders.order_id AND {$status['sql']}";

		// Placeholder order follows the SQL text: map sub-select, then status condition.
		$args = array_merge( $orders['args'], $status['args'] );

		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- fragments hold placeholders only, every value bound by prepare()
	}

	/**
	 * Read all-time totals for a set of campaigns.
	 *
	 * Two separate queries, not a UNION: unrelated tables, and the orders half is skipped without the stats table.
	 *
	 * @param array $campaign_ids Campaign IDs.
	 * @return array Map of campaign ID => totals.
	 */
	public function get_totals_for_campaign_ids( $campaign_ids ) {
		global $wpdb;

		$campaign_ids = array_values( array_filter( array_map( 'absint', (array) $campaign_ids ) ) );
		if ( empty( $campaign_ids ) ) {
			return array();
		}

		$map = array();

		$analytics = $this->build_analytics_totals_subquery( $campaign_ids );
		$rows      = $wpdb->get_results( $wpdb->prepare( $analytics['sql'], ...$analytics['args'] ), ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- builder SQL with %d placeholders for absint campaign IDs

		foreach ( (array) $rows as $row ) {
			$cid = (int) $row['campaign_id'];

			$map[ $cid ] = array(
				'total_add_to_cart' => isset( $row['add_to_cart_count'] ) ? (int) $row['add_to_cart_count'] : 0,
				'total_checkout'    => isset( $row['checkout_count'] ) ? (int) $row['checkout_count'] : 0,
				'total_impressions' => isset( $row['impression_count'] ) ? (int) $row['impression_count'] : 0,
				'total_orders'      => 0,
				'total_sales'       => 0.0,
			);
		}

		if ( ! $this->order_stats_table_exists() ) {
			return $map;
		}

		$orders = $this->build_orders_totals_subquery( $campaign_ids );
		$rows   = $wpdb->get_results( $wpdb->prepare( $orders['sql'], ...$orders['args'] ), ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- builder SQL with %d placeholders for absint campaign IDs

		foreach ( (array) $rows as $row ) {
			$cid = (int) $row['campaign_id'];

			if ( ! isset( $map[ $cid ] ) ) {
				$map[ $cid ] = array(
					'total_add_to_cart' => 0,
					'total_checkout'    => 0,
					'total_impressions' => 0,
					'total_orders'      => 0,
					'total_sales'       => 0.0,
				);
			}

			$map[ $cid ]['total_orders'] = isset( $row['orders_count'] ) ? (int) $row['orders_count'] : 0;
			$map[ $cid ]['total_sales']  = isset( $row['total_sales'] ) ? (float) $row['total_sales'] : 0.0;
		}

		return $map;
	}
}
