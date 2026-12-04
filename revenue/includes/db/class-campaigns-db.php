<?php

/**
 * Campaign DB gateway.
 *
 * @package Revenue
 */

namespace Revenue\Includes\DB;

use Revenue\Includes\Extensions\Extensions;
use Revenue\Includes\Traits\SingletonTrait;

use Revenue\Includes\Utils\Sanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Campaigns table data-access helpers.
 */
class Campaigns_DB {

	/**
	 * Trigger cache groups. Each reader has its own: the shapes differ, so sharing a group would hand one reader the other's rows.
	 */
	const TRIGGER_CACHE                = 'revenue_v3_trigger_items';
	const TRIGGER_EXCLUDE_CACHE        = 'revenue_v3_trigger_exclude_items';
	const LEGACY_TRIGGER_CACHE         = 'revenue_legacy_trigger_items';
	const LEGACY_TRIGGER_EXCLUDE_CACHE = 'revenue_legacy_trigger_exclude_items';

	/**
	 * Stored campaign trigger actions and candidate-result keys; not WP_Query parameters.
	 */
	const TRIGGER_ACTION_INCLUDE = 'include';
	const TRIGGER_ACTION_EXCLUDE = 'exclude';

	use SingletonTrait;

	/**
	 * Request-level cache for matching campaigns.
	 *
	 * @var array
	 */
	private static $matching_campaigns_cache = array();

	/**
	 * Register the request-scoped cache groups.
	 */
	protected function __construct() {
		// Non-persistent: request scoped even with Redis, so no cross-request invalidation needed.
		wp_cache_add_non_persistent_groups( array( 'revenue_published_ids' ) );
	}

	/**
	 * Get campaigns table name.
	 *
	 * @return string
	 */
	public function campaigns_table() {
		global $wpdb;

		return $wpdb->prefix . 'revenue_campaigns';
	}

	/**
	 * Get campaign meta table name.
	 *
	 * @return string
	 */
	public function campaign_meta_table() {
		global $wpdb;

		return $wpdb->prefix . 'revenue_campaign_meta';
	}

	/**
	 * Get campaign triggers table name.
	 *
	 * @return string
	 */
	public function campaign_triggers_table() {
		global $wpdb;

		return $wpdb->prefix . 'revenue_campaign_triggers';
	}

	/**
	 * Read campaign row by ID.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return object|null
	 */
	public function get_campaign_row( $campaign_id ) {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', $this->campaigns_table(), absint( $campaign_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input

		return $row;
	}

	/**
	 * Read campaign meta rows for campaign IDs.
	 *
	 * @param int[] $campaign_ids Campaign IDs.
	 * @return array
	 */
	public function get_campaign_meta_rows( $campaign_ids ) {
		global $wpdb;

		$campaign_ids = array_filter( array_map( 'absint', (array) $campaign_ids ) );
		if ( empty( $campaign_ids ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $campaign_ids ), '%d' ) );
		$query_args   = array_merge( array( $this->campaign_meta_table() ), array_values( $campaign_ids ) );
		$rows         = $wpdb->get_results( $wpdb->prepare( "SELECT campaign_id, meta_key, meta_value FROM %i WHERE campaign_id IN ({$placeholders}) ORDER BY meta_id ASC", $query_args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders are %d only

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Read trigger rows for campaign.
	 *
	 * @param int  $campaign_id Campaign ID.
	 * @param bool $exclude     Whether to read exclude rows only.
	 * @return array
	 */
	public function get_campaign_trigger_rows( $campaign_id, $exclude = false ) {
		global $wpdb;

		if ( $exclude ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE campaign_id = %d AND trigger_action = 'exclude'", $this->campaign_triggers_table(), absint( $campaign_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE campaign_id = %d AND trigger_action != 'exclude'", $this->campaign_triggers_table(), absint( $campaign_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Read all trigger rows for a campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array
	 */
	public function get_all_campaign_trigger_rows( $campaign_id ) {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare(
				'SELECT trigger_action, trigger_type, item_id FROM %i WHERE campaign_id = %d',
				$this->campaign_triggers_table(),
				absint( $campaign_id )
			)
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Read published campaign IDs filtered by trigger type and optional campaign type.
	 *
	 * @param string $trigger_type Trigger type.
	 * @param array  $exclude_ids  Excluded campaign IDs.
	 * @param string $campaign_type Campaign type.
	 * @return array
	 */
	public function get_published_campaign_ids_by_trigger( $trigger_type, $exclude_ids = array(), $campaign_type = '' ) {
		global $wpdb;

		$exclude_ids = array_values( array_filter( array_map( 'absint', (array) $exclude_ids ) ) );
		$sql         = 'SELECT id FROM ' . $this->campaigns_table() . " WHERE campaign_trigger_type = %s AND campaign_status = 'publish'";
		$args        = array( $trigger_type );

		if ( $campaign_type ) {
			$sql   .= ' AND campaign_type = %s';
			$args[] = $campaign_type;
		}

		if ( ! empty( $exclude_ids ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $exclude_ids ), '%d' ) );
			$sql         .= " AND id NOT IN ({$placeholders})";
			$args         = array_merge( $args, $exclude_ids );
		}

		$rows = $wpdb->get_results( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL built from prefixed table names and fixed fragments, no user input
			$wpdb->prepare( $sql, ...$args ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL built from prefixed table names and fixed fragments, no user input
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count campaigns using a WHERE fragment and prepared args.
	 *
	 * @param string $where_sql  SQL fragment starting with WHERE or empty.
	 * @param array  $where_args Prepared statement args.
	 * @return int
	 */
	public function count_campaigns_by_where( $where_sql = '', $where_args = array() ) {
		global $wpdb;

		// Aliased `c`: callers build $where_sql with `c.`-qualified columns, reused by get_campaign_ids_by_query().
		// The table is bound first, so the query is always prepared.
		$sql  = 'SELECT COUNT(*) FROM %i c' . $where_sql;
		$args = array_merge( array( $this->campaigns_table() ), (array) $where_args );

		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- WHERE holds placeholders only, every value bound by prepare()
	}

	/**
	 * Columns the campaign list may be sorted by, mapped to their SQL expressions.
	 *
	 * Interpolated unescaped into ORDER BY, so keep this a strict allowlist.
	 * `conversion_rate` does not round in SQL: MySQL rounds half-to-even, PHP half-away-from-zero.
	 *
	 * @return array<string, array{expr: string, needs_analytics: bool, needs_orders: bool}>
	 */
	public static function get_sortable_columns() {
		$column = function ( $expr, $needs_analytics = false, $needs_orders = false ) {
			return array(
				'expr'            => $expr,
				'needs_analytics' => $needs_analytics,
				'needs_orders'    => $needs_orders,
			);
		};

		return array(
			'id'                => $column( 'c.id' ),
			'campaign_name'     => $column( 'c.campaign_name' ),
			'campaign_status'   => $column( 'c.campaign_status' ),
			'campaign_type'     => $column( 'c.campaign_type' ),
			'date_created'      => $column( 'c.date_created' ),
			'date_modified'     => $column( 'c.date_modified' ),

			'total_impressions' => $column( 'COALESCE(a.impression_count, 0)', true ),
			'total_add_to_cart' => $column( 'COALESCE(a.add_to_cart_count, 0)', true ),
			'total_checkout'    => $column( 'COALESCE(a.checkout_count, 0)', true ),

			'total_orders'      => $column( 'COALESCE(o.orders_count, 0)', false, true ),
			'total_sales'       => $column( 'COALESCE(o.total_sales, 0)', false, true ),
			'conversion_rate'   => $column(
				'CASE WHEN COALESCE(a.impression_count, 0) > 0
					THEN COALESCE(o.orders_count, 0) / a.impression_count
					ELSE 0 END',
				true,
				true
			),
		);
	}

	/**
	 * Resolve one ordered page of campaign IDs.
	 *
	 * Separate from hydration so analytics aggregates can order before LIMIT; joined sub-selects are pre-grouped, so row count matches count_campaigns_by_where().
	 *
	 * @param string $where_sql  SQL fragment starting with WHERE or empty, `c.`-qualified.
	 * @param array  $where_args Prepared statement args for $where_sql.
	 * @param string $order_by   Requested sort key; unknown keys fall back to `id`.
	 * @param string $order_sql  Sort direction (ASC|DESC).
	 * @param int    $per_page   Page size.
	 * @param int    $offset     Result offset.
	 * @return int[] Campaign IDs in sort order.
	 */
	public function get_campaign_ids_by_query( $where_sql, $where_args, $order_by, $order_sql, $per_page, $offset ) {
		global $wpdb;

		$columns = self::get_sortable_columns();
		$sort    = isset( $columns[ $order_by ] ) ? $columns[ $order_by ] : $columns['id'];

		$order_sql = 'ASC' === strtoupper( (string) $order_sql ) ? 'ASC' : 'DESC';

		$analytics_db = Analytics_DB::instance();

		// Without WooCommerce's stats table, fall back rather than fail: the list shows those columns as zeros.
		if ( $sort['needs_orders'] && ! $analytics_db->order_stats_table_exists() ) {
			$sort = $columns['id'];
		}

		$joins     = '';
		$join_args = array();

		if ( $sort['needs_analytics'] ) {
			$subquery  = $analytics_db->build_analytics_totals_subquery();
			$joins    .= " LEFT JOIN ( {$subquery['sql']} ) a ON a.campaign_id = c.id";
			$join_args = array_merge( $join_args, $subquery['args'] );
		}

		if ( $sort['needs_orders'] ) {
			$subquery  = $analytics_db->build_orders_totals_subquery();
			$joins    .= " LEFT JOIN ( {$subquery['sql']} ) o ON o.campaign_id = c.id";
			$join_args = array_merge( $join_args, $subquery['args'] );
		}

		// Aggregates tie constantly (campaigns without traffic are 0), so the primary key breaks ties for stable OFFSET pagination.
		$tiebreaker = 'c.id' === $sort['expr'] ? '' : ', c.id DESC';

		$sql = 'SELECT c.id FROM ' . $this->campaigns_table() . ' c' . $joins . $where_sql
			. " ORDER BY {$sort['expr']} {$order_sql}{$tiebreaker} LIMIT %d OFFSET %d";

		// Placeholder order follows the SQL text: joins, then WHERE, then LIMIT/OFFSET.
		$args = array_merge( $join_args, (array) $where_args, array( (int) $per_page, (int) $offset ) );

		$ids = $wpdb->get_col( $wpdb->prepare( $sql, ...$args ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- WHERE uses placeholders, sort expr and direction whitelisted

		return array_values( array_filter( array_map( 'absint', (array) $ids ) ) );
	}

	/**
	 * Read minimal campaign rows for a set of IDs, preserving the given order.
	 *
	 * @param array $ids    Campaign IDs, in the order they should be returned.
	 * @param array $fields Optional list of columns to select.
	 * @return array[] Associative array of rows.
	 */
	public function get_campaign_rows_by_ids( array $ids, $fields = array() ) {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$allowed = array( 'id', 'campaign_name', 'campaign_type', 'campaign_status', 'date_created', 'date_modified', 'campaign_placement', 'campaign_trigger_type', 'product_id' );

		if ( empty( $fields ) ) {
			$fields = $allowed;
		} else {
			// Only allow known safe columns to avoid SQL injection.
			$fields = array_values( array_intersect( $allowed, $fields ) );
			if ( empty( $fields ) ) {
				$fields = $allowed;
			}
		}

		// `id` keys the reordering below, so it always has to come back.
		if ( ! in_array( 'id', $fields, true ) ) {
			array_unshift( $fields, 'id' );
		}

		$cols         = implode( ', ', $fields );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		$sql  = 'SELECT ' . $cols . ' FROM ' . $this->campaigns_table() . " WHERE id IN ({$placeholders})";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$ids ), ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- columns whitelisted, IDs bound as %d

		if ( ! is_array( $rows ) ) {
			return array();
		}

		// IN() carries no ordering guarantee, so restore the caller's sort order.
		$by_id = array();
		foreach ( $rows as $row ) {
			$by_id[ (int) $row['id'] ] = $row;
		}

		$ordered = array();
		foreach ( $ids as $id ) {
			if ( isset( $by_id[ $id ] ) ) {
				$ordered[] = $by_id[ $id ];
			}
		}

		return $ordered;
	}

	/**
	 * Read campaign IDs by type and status.
	 *
	 * @param string $campaign_type Campaign type.
	 * @param string $campaign_status Campaign status.
	 * @return array
	 */
	public function get_campaign_ids_by_type_status( $campaign_type, $campaign_status = 'publish' ) {
		global $wpdb;

		if ( 'publish' === $campaign_status ) {
			$by_type = $this->get_published_campaign_rows_by_type();
			return $by_type[ $campaign_type ] ?? array();
		}

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare(
				'SELECT id FROM %i WHERE campaign_type = %s AND campaign_status = %s',
				$this->campaigns_table(),
				$campaign_type,
				$campaign_status
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Read published campaign id rows for every type with one query, grouped by type.
	 *
	 * @return array Type => list of array( 'id' => string ).
	 */
	private function get_published_campaign_rows_by_type() {
		global $wpdb;

		$by_type = wp_cache_get( 'by_type', 'revenue_published_ids' );
		if ( is_array( $by_type ) ) {
			return $by_type;
		}

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no user input
			$wpdb->prepare(
				'SELECT id, campaign_type FROM %i WHERE campaign_status = %s ORDER BY id',
				$this->campaigns_table(),
				'publish'
			),
			ARRAY_A
		);

		$by_type = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$by_type[ (string) $row['campaign_type'] ][] = array( 'id' => $row['id'] );
		}

		wp_cache_set( 'by_type', $by_type, 'revenue_published_ids' );
		return $by_type;
	}

	/**
	 * Drop the request cache of published ids after a campaign row changes.
	 *
	 * @return void
	 */
	public function clear_published_ids_cache() {
		wp_cache_delete( 'by_type', 'revenue_published_ids' );
	}

	/**
	 * Read campaign type counts summary.
	 *
	 * @return object|null
	 */
	public function get_campaign_counts_summary() {
		global $wpdb;

		// Group in SQL and pivot in PHP, so the query has no per-type fragments to build.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, every value bound by prepare()
			$wpdb->prepare( 'SELECT campaign_type, COUNT(*) AS total FROM %i GROUP BY campaign_type', $this->campaigns_table() ),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return null;
		}

		$total   = 0;
		$by_type = array();
		foreach ( $rows as $row ) {
			$total += (int) $row['total'];
			if ( null !== $row['campaign_type'] ) {
				$by_type[ (string) $row['campaign_type'] ] = (int) $row['total'];
			}
		}

		$summary = array( 'total_campaigns' => (string) $total );
		foreach ( array_keys( \Revenue\Includes\Campaigns\Campaign_Module_Map::all() ) as $type ) {
			$type = sanitize_key( $type );
			if ( '' === $type ) {
				continue;
			}
			$summary[ $type ] = (string) ( $by_type[ $type ] ?? 0 );
		}

		// Same shape as the get_row() object this replaced: numeric strings keyed by type.
		return (object) $summary;
	}

	/**
	 * Read distinct published campaign types.
	 *
	 * @return array
	 */
	public function get_distinct_published_campaign_types() {
		global $wpdb;

		$results = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare(
				"SELECT DISTINCT campaign_type FROM %i WHERE campaign_status = %s AND campaign_version IS NOT NULL AND campaign_version <> '' AND CAST(SUBSTRING_INDEX(campaign_version, '.', 1) AS UNSIGNED) >= 3",
				$this->campaigns_table(),
				'publish'
			)
		);

		return is_array( $results ) ? array_filter( $results ) : array();
	}

	/**
	 * Get published campaign IDs that match a given product and its categories.
	 *
	 * @param int   $product_id   The product (or variation) being viewed.
	 * @param int[] $product_ids  All product IDs to match (parent + variations for variable products).
	 * @param int[] $category_ids All category IDs including ancestors.
	 * @return array{ include: int[], exclude: int[] }
	 */
	public function get_matching_campaign_ids( int $product_id, array $product_ids, array $category_ids ): array {
		$keys = $this->prime_matching_campaign_ids( array( array( $product_id, $product_ids, $category_ids ) ) );

		return self::$matching_campaigns_cache[ $keys[0] ];
	}

	/**
	 * Resolve matching campaign IDs for many products with one trigger query, and cache each.
	 *
	 * @param array $contexts List of array( product_id, product_ids, category_ids ), as get_matching_campaign_ids() takes.
	 * @return string[] Cache key for each context, in the same order.
	 */
	public function prime_matching_campaign_ids( array $contexts ): array {
		$keys    = array();
		$pending = array();

		foreach ( array_values( $contexts ) as $index => $context ) {
			$product_id   = absint( $context[0] ?? 0 );
			$product_ids  = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $context[1] ?? array() ) ) ) ) );
			$category_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $context[2] ?? array() ) ) ) ) );
			$cache_key    = $product_id . ':' . implode( ',', $product_ids ) . ':' . implode( ',', $category_ids );

			$keys[ $index ] = $cache_key;
			if ( ! isset( self::$matching_campaigns_cache[ $cache_key ] ) ) {
				$pending[ $cache_key ] = array( $product_id, $product_ids, $category_ids );
			}
		}

		if ( empty( $pending ) ) {
			return $keys;
		}

		global $wpdb;

		$campaigns_table = $this->campaigns_table();

		$all_product_ids  = array();
		foreach ( $pending as $context ) {
			// The context product also covers parent wildcard rows, which store the variable parent.
			$all_product_ids  = array_merge( $all_product_ids, $context[1], $context[0] > 0 ? array( $context[0] ) : array() );
		}
		$all_product_ids  = array_values( array_unique( $all_product_ids ) );

		$where_clauses = array();
		$item_args     = array();

		if ( ! empty( $all_product_ids ) ) {
			$product_placeholders = implode( ', ', array_fill( 0, count( $all_product_ids ), '%d' ) );
			$where_clauses[]      = "t.trigger_type = 'products' AND t.item_id IN ({$product_placeholders})";
			$item_args            = array_merge( $item_args, $all_product_ids );
		}

		$rows = array();
		if ( ! empty( $where_clauses ) && Extensions::registry( 'trigger_types' )->ids() ) {
			$item_sql = implode(
				' OR ',
				array_map(
					static function ( $clause ) {
						return '(' . $clause . ')';
					},
					$where_clauses
				)
			);

			$trigger_types = Extensions::registry( 'trigger_types' )->ids();
			$type_placeholders = implode( ', ', array_fill( 0, count( $trigger_types ), '%s' ) );
			$query_args = array_merge( array( $this->campaign_triggers_table(), $campaigns_table ), $trigger_types, $item_args );
			$rows       = (array) $wpdb->get_results( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL built from prefixed table names and fixed fragments, no user input
				$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- SQL built from prefixed table names and fixed fragments, no user input
					"SELECT DISTINCT t.campaign_id, t.trigger_action, t.trigger_type, t.item_id, t.parent_wildcard
					FROM %i t
					INNER JOIN %i c ON c.id = t.campaign_id AND c.campaign_status = 'publish'
					WHERE c.campaign_trigger_type IN ({$type_placeholders}) AND ({$item_sql})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- item_sql holds only placeholders and fixed clauses
					$query_args
				),
				ARRAY_A
			);
		}

		$matches = array();

		foreach ( $pending as $cache_key => $context ) {
			list( $product_id, $product_ids, $category_ids ) = $context;

			$product_set  = array_fill_keys( $product_ids, true );
			$result       = array( self::TRIGGER_ACTION_INCLUDE => array(), self::TRIGGER_ACTION_EXCLUDE => array() );

			foreach ( $rows as $row ) {
				$action = $row['trigger_action'];
				if ( self::TRIGGER_ACTION_INCLUDE !== $action && self::TRIGGER_ACTION_EXCLUDE !== $action ) {
					continue;
				}

				$item_id = (int) $row['item_id'];
				$type    = strtolower( (string) $row['trigger_type'] );
				if ( 'products' === $type ) {
					$hit = isset( $product_set[ $item_id ] ) || ( $product_id > 0 && $item_id === $product_id && 1 === (int) $row['parent_wildcard'] );
				} else {
					$hit = false;
				}

				if ( $hit ) {
					$result[ $action ][] = (int) $row['campaign_id'];
				}
			}

			$result[ self::TRIGGER_ACTION_INCLUDE ] = array_values( array_unique( array_map( 'absint', $result[ self::TRIGGER_ACTION_INCLUDE ] ) ) );
			$result[ self::TRIGGER_ACTION_EXCLUDE ] = array_values( array_unique( array_map( 'absint', $result[ self::TRIGGER_ACTION_EXCLUDE ] ) ) );

			$matches[ $cache_key ] = $result;
		}

		// Extensions own any additional candidate-discovery behavior.
		$matches = (array) apply_filters( 'revenue_campaign_candidate_matches', $matches, $pending, $this );
		foreach ( $pending as $cache_key => $context ) {
			self::$matching_campaigns_cache[ $cache_key ] = $matches[ $cache_key ] ?? array( self::TRIGGER_ACTION_INCLUDE => array(), self::TRIGGER_ACTION_EXCLUDE => array() );
		}

		return $keys;
	}

	/**
	 * Read published campaign IDs.
	 *
	 * @return int[]
	 */
	public function get_published_campaign_ids() {
		global $wpdb;

		$results = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare(
				'SELECT id FROM %i WHERE campaign_status = %s',
				$this->campaigns_table(),
				'publish'
			)
		);

		return array_map( 'intval', is_array( $results ) ? $results : array() );
	}

	/**
	 * Sync structured trigger rows for a campaign.
	 *
	 * Replaces all trigger rows; variable-product items get parent_wildcard = 1 so any variation also matches get_matching_campaign_ids().
	 *
	 * @param int    $campaign_id   Campaign ID.
	 * @param string $trigger_type  Trigger type slug (e.g. 'products', 'category', 'all_products').
	 * @param array  $include_items Array of items, each with 'item_id' key.
	 * @param array  $exclude_items Array of items, each with 'item_id' key.
	 * @return void
	 */
	public function sync_trigger_rows( int $campaign_id, string $trigger_type, array $include_items, array $exclude_items ): void {
		global $wpdb;

		$table             = $this->campaign_triggers_table();
		$available_columns = $this->get_table_columns( $table );

		$wpdb->delete( $table, array( 'campaign_id' => $campaign_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no user input

		$entry = Extensions::registry( 'trigger_types' )->get( $trigger_type );
		if ( ! $entry || $entry->stores_include_rows() ) {
			foreach ( $include_items as $item ) {
				$item_id        = absint( $item['item_id'] ?? 0 );
				$row_type       = sanitize_text_field( $item['item_type'] ?? $trigger_type );
				$item_role      = sanitize_text_field( $item['role'] ?? '' );
				$item_quantity  = sanitize_text_field( $item['quantity'] ?? '' );
				$discount_value = sanitize_text_field( $item['discount_value'] ?? '' );
				$discount_type  = sanitize_text_field( $item['discount_type'] ?? '' );

				if ( ! $item_id ) {
					continue;
				}
				$parent_wildcard = 0;
				if ( 'products' === $row_type ) {
					$product = wc_get_product( $item_id );
					if ( $product && $product->is_type( 'variable' ) ) {
						$parent_wildcard = 1;
					}
				}
				$row = array(
					'campaign_id'     => $campaign_id,
					'trigger_action'  => 'include',
					'trigger_type'    => $row_type,
					'item_id'         => $item_id,
					'item_role'       => $item_role,
					'item_quantity'   => $item_quantity,
					'discount_value'  => $discount_value,
					'discount_type'   => $discount_type,
					'parent_wildcard' => $parent_wildcard,
				);
				$this->insert_available_columns( $table, $row, $available_columns );
			}
		}

		foreach ( $exclude_items as $item ) {
			$item_id = absint( $item['item_id'] ?? 0 );
			if ( ! $item_id ) {
				continue;
			}
			$row = array(
				'campaign_id'     => $campaign_id,
				'trigger_action'  => 'exclude',
				// Exclusions are always product IDs regardless of trigger mode.
				'trigger_type'    => 'products',
				'item_quantity'   => '',
				'item_id'         => $item_id,
				'parent_wildcard' => 0,
			);
			$this->insert_available_columns( $table, $row, $available_columns );
		}

		wp_cache_flush_group( 'revenue_campaign_lookup' );
		$this->clear_trigger_caches( $campaign_id );
	}

	/**
	 * Drop every trigger cache for a campaign, v3 and legacy.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return void
	 */
	public function clear_trigger_caches( $campaign_id ) {
		foreach ( array( self::TRIGGER_CACHE, self::TRIGGER_EXCLUDE_CACHE, self::LEGACY_TRIGGER_CACHE, self::LEGACY_TRIGGER_EXCLUDE_CACHE ) as $group ) {
			wp_cache_delete( $campaign_id, $group );
		}
	}

	/**
	 * Get table columns with a short cache.
	 *
	 * @param string $table Table name.
	 * @return string[]
	 */
	public function get_table_columns( string $table ): array {
		global $wpdb;

		$cache_key = 'columns_' . md5( $table );
		$columns   = wp_cache_get( $cache_key, 'revenue_db_schema' );
		if ( false !== $columns ) {
			return (array) $columns;
		}

		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), 0 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no user input
		$columns = is_array( $columns ) ? $columns : array();
		wp_cache_set( $cache_key, $columns, 'revenue_db_schema', 60 );

		return $columns;
	}

	/**
	 * Insert only columns available in the current DB table.
	 *
	 * @param string $table             Table name.
	 * @param array  $row               Row data.
	 * @param array  $available_columns Available columns.
	 * @return int|false
	 */
	private function insert_available_columns( string $table, array $row, array $available_columns ) {
		global $wpdb;

		$row = array_intersect_key( $row, array_flip( $available_columns ) );
		if ( empty( $row ) ) {
			return false;
		}

		return $wpdb->insert( $table, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no user input
	}

	/**
	 * Update campaign row by ID.
	 *
	 * @param int   $campaign_id   Campaign ID.
	 * @param array $campaign_data Campaign data.
	 * @return int|false
	 */
	public function update_campaign_row_by_id( $campaign_id, $campaign_data ) {
		global $wpdb;

		$campaign_data                      = (array) $campaign_data;
		$campaign_data['date_modified']     = current_time( 'mysql' );
		$campaign_data['date_modified_gmt'] = current_time( 'mysql', 1 );

		$this->clear_published_ids_cache();
		return $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$this->campaigns_table(),
			$campaign_data,
			array( 'id' => absint( $campaign_id ) )
		);
	}

	/**
	 * Insert campaign row.
	 *
	 * @param array $campaign_data Campaign data.
	 * @return int|false
	 */
	public function insert_campaign_row( $campaign_data ) {
		global $wpdb;

		$campaign_data                      = (array) $campaign_data;
		$campaign_data['date_created']      = current_time( 'mysql' );
		$campaign_data['date_modified']     = current_time( 'mysql' );
		$campaign_data['date_created_gmt']  = current_time( 'mysql', 1 );
		$campaign_data['date_modified_gmt'] = current_time( 'mysql', 1 );

		$result = $wpdb->insert( $this->campaigns_table(), $campaign_data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no user input
		$this->clear_published_ids_cache();
		if ( false === $result ) {
			return false;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Get trigger IDs attached to a campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return int[]
	 */
	public function get_trigger_ids_by_campaign( $campaign_id ) {
		global $wpdb;

		$results = $wpdb->get_col( $wpdb->prepare( 'SELECT trigger_id FROM %i WHERE campaign_id = %d', $this->campaign_triggers_table(), absint( $campaign_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input

		return array_map( 'intval', is_array( $results ) ? $results : array() );
	}

	/**
	 * Delete all campaign meta rows for a campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool
	 */
	public function delete_campaign_meta( $campaign_id ) {
		global $wpdb;

		return (bool) $wpdb->delete( $this->campaign_meta_table(), array( 'campaign_id' => absint( $campaign_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
	}

	/**
	 * Find campaign meta IDs by key and optional filters.
	 *
	 * @param string     $meta_key   Meta key.
	 * @param int|string $campaign_id Campaign ID.
	 * @param mixed      $meta_value Optional meta value.
	 * @param bool       $delete_all Ignore campaign ID filter.
	 * @return int[]
	 */
	public function find_campaign_meta_ids( $meta_key, $campaign_id = 0, $meta_value = '', $delete_all = false ) {
		global $wpdb;

		$params = array( $meta_key );
		$query  = 'SELECT meta_id FROM ' . $this->campaign_meta_table() . ' WHERE meta_key = %s';

		if ( ! $delete_all ) {
			$query   .= ' AND campaign_id = %d';
			$params[] = absint( $campaign_id );
		}

		if ( '' !== $meta_value && null !== $meta_value && false !== $meta_value ) {
			$query   .= ' AND meta_value = %s';
			$params[] = $meta_value;
		}

		$meta_ids = $wpdb->get_col( $wpdb->prepare( $query, ...$params ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- SQL built from prefixed table names and fixed fragments, no user input

		return array_map( 'intval', is_array( $meta_ids ) ? $meta_ids : array() );
	}

	/**
	 * Delete campaign meta rows by meta IDs.
	 *
	 * @param int[] $meta_ids Meta IDs.
	 * @return bool
	 */
	public function delete_campaign_meta_by_ids( $meta_ids ) {
		global $wpdb;

		$meta_ids = array_filter( array_map( 'absint', (array) $meta_ids ) );
		if ( empty( $meta_ids ) ) {
			return false;
		}

		$placeholders = implode( ',', array_fill( 0, count( $meta_ids ), '%d' ) );
		$query_args   = array_merge( array( $this->campaign_meta_table() ), array_values( $meta_ids ) );
		$deleted      = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE meta_id IN ({$placeholders})", $query_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are %d only

		return false !== $deleted;
	}

	/**
	 * Sync offer items for a campaign.
	 *
	 * @param int   $campaign_id Campaign ID.
	 * @param array $offer_items Array of items, each with product_id, item_type, etc.
	 */
	public function sync_offer_items( int $campaign_id, array $offer_items ): void {
		global $wpdb;

		$table = $this->offer_items_table();

		$wpdb->delete( $table, array( 'campaign_id' => $campaign_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no user input

		foreach ( $offer_items as $index => $item ) {
			$product_id = absint( $item['product_id'] ?? 0 );
			if ( ! $product_id ) {
				continue;
			}
			$sort_order = (int) ( $item['sort_order'] ?? ( $item['item_order'] ?? $index ) );
			$extra_data = $item['extra_data'] ?? ( $item['item_data'] ?? null );

			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no user input
				$table,
				array(
					'campaign_id'    => $campaign_id,
					'item_type'      => sanitize_text_field( $item['item_type'] ?? 'offer' ),
					'sort_order'     => $sort_order,
					'product_id'     => $product_id,
					'variation_id'   => absint( $item['variation_id'] ?? 0 ),
					'quantity'       => absint( $item['quantity'] ?? 1 ),
					'discount_type'  => sanitize_text_field( $item['discount_type'] ?? '' ),
					'discount_value' => floatval( $item['discount_value'] ?? 0 ),
					'is_required'    => ! empty( $item['is_required'] ) ? 1 : 0,
					'item_data'      => isset( $extra_data ) ? ( is_array( $extra_data ) ? wp_json_encode( $extra_data ) : $extra_data ) : null,
					'extra_data'     => isset( $extra_data ) ? ( is_array( $extra_data ) ? wp_json_encode( $extra_data ) : $extra_data ) : null,
				),
				array( '%d', '%s', '%d', '%d', '%d', '%d', '%s', '%f', '%d', '%s', '%s' )
			);
		}

		wp_cache_delete( $campaign_id, 'revenue_campaign_offer_items' );
	}

	/**
	 * Update campaign meta value.
	 *
	 * @param int    $campaign_id      Campaign ID.
	 * @param string $meta_key         Meta key.
	 * @param mixed  $serialized_value Serialized value.
	 * @param mixed  $prev_value       Optional previous serialized value.
	 * @return int|false
	 */
	public function update_campaign_meta_value( $campaign_id, $meta_key, $serialized_value, $prev_value = '' ) {
		global $wpdb;

		$where = array(
			'campaign_id' => absint( $campaign_id ),
			'meta_key'    => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- column of our own campaign meta table, not postmeta
		);

		if ( '' !== $prev_value ) {
			$where['meta_value'] = $prev_value; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- column of our own campaign meta table, not postmeta
		}

		return $wpdb->update( $this->campaign_meta_table(), array( 'meta_value' => $serialized_value ), $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- column of our own campaign meta table, not postmeta
	}

	/**
	 * Insert campaign meta row.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $meta_key    Meta key.
	 * @param mixed  $meta_value  Serialized meta value.
	 * @return int|false
	 */
	public function insert_campaign_meta( $campaign_id, $meta_key, $meta_value ) {
		global $wpdb;

		$result = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no user input
			$this->campaign_meta_table(),
			array(
				'campaign_id' => absint( $campaign_id ),
				'meta_key'    => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- column of our own campaign meta table, not postmeta
				'meta_value'  => $meta_value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- column of our own campaign meta table, not postmeta
			)
		);

		if ( ! $result ) {
			return false;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Delete campaign row by ID.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool
	 */
	public function delete_campaign( $campaign_id ) {
		global $wpdb;

		$this->clear_published_ids_cache();
		return (bool) $wpdb->delete( $this->campaigns_table(), array( 'id' => absint( $campaign_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
	}

	/**
	 * Update a single campaign column by ID.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $key         Column key.
	 * @param mixed  $value       Column value.
	 * @return int|false
	 */
	public function update_campaign_field( $campaign_id, $key, $value ) {
		global $wpdb;

		$this->clear_published_ids_cache();
		return $wpdb->update( $this->campaigns_table(), array( $key => $value ), array( 'id' => absint( $campaign_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
	}

	/**
	 * Reverse-resolve the `bundle_product` campaign linked to a product.
	 *
	 * Reads `campaigns.product_id`, not the postmeta cache. Not filtered by campaign_type, so the orphan sweep finds a mislabelled row.
	 *
	 * @since 3.0.0
	 * @param int $product_id Product post ID.
	 * @return int Campaign ID, or 0 when the product is not linked.
	 */
	public function get_campaign_id_by_product_id( $product_id ) {
		global $wpdb;

		$product_id = absint( $product_id );

		if ( ! $product_id ) {
			return 0;
		}

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare( 'SELECT id FROM %i WHERE product_id = %d LIMIT 1', $this->campaigns_table(), $product_id )
		);
	}

	/**
	 * Release a campaign's product link.
	 *
	 * Must write SQL `NULL`, never `0`: the UNIQUE index allows many NULLs but one per value.
	 *
	 * @since 3.0.0
	 * @param int $campaign_id Campaign ID.
	 * @return bool
	 */
	public function clear_campaign_product_link( $campaign_id ) {
		global $wpdb;

		$campaign_id = absint( $campaign_id );

		if ( ! $campaign_id ) {
			return false;
		}

		return false !== $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare( 'UPDATE %i SET product_id = NULL WHERE id = %d', $this->campaigns_table(), $campaign_id )
		);
	}

	/**
	 * Every `bundle_product` campaign with its linked post, for the orphan sweep.
	 *
	 * LEFT JOIN so campaigns with `product_id IS NULL` come back too; `Wow_Bundle_Link_Service` decides what is broken.
	 *
	 * @since 3.0.0
	 * @return array<int, array<string, mixed>>
	 */
	public function get_bundle_product_link_rows() {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare(
				"SELECT c.id AS campaign_id, c.campaign_name, c.campaign_status, c.product_id, p.ID AS post_id, p.post_type, p.post_status FROM %i c LEFT JOIN {$wpdb->posts} p ON p.ID = c.product_id WHERE c.campaign_type = 'bundle_product'",
				$this->campaigns_table()
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Which `bundle_product` campaigns contain any of these products as a constituent.
	 *
	 * Matches both `product_id` and `variation_id`. Campaign type is a parameter because Wow Mix Match projects into the same table.
	 *
	 * @since 3.0.0
	 * @param int[]  $product_ids   Product and/or variation IDs.
	 * @param string $campaign_type Campaign type to restrict to.
	 * @return int[] Distinct campaign IDs.
	 */
	public function get_bundle_campaign_ids_by_offer_product( array $product_ids, $campaign_type = 'bundle_product' ) {
		global $wpdb;

		$product_ids = array_values( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) );

		if ( empty( $product_ids ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $product_ids ), '%d' ) );

		$query_args = array_merge( array( $this->offer_items_table(), $this->campaigns_table(), (string) $campaign_type ), $product_ids, $product_ids );

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- SQL built from prefixed table names and fixed fragments, no user input
				"SELECT DISTINCT o.campaign_id FROM %i o INNER JOIN %i c ON c.id = o.campaign_id WHERE c.campaign_type = %s AND ( o.product_id IN ({$placeholders}) OR o.variation_id IN ({$placeholders}) )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders are %d only
				$query_args
			)
		);

		return array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
	}

	/**
	 * Every campaign ID of one product-backed type, for a full price resync.
	 *
	 * @since 3.0.0
	 * @param string $campaign_type Campaign type to list.
	 * @return int[]
	 */
	public function get_bundle_product_campaign_ids( $campaign_type = 'bundle_product' ) {
		global $wpdb;

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare( 'SELECT id FROM %i WHERE campaign_type = %s', $this->campaigns_table(), (string) $campaign_type )
		);

		return array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
	}

	/**
	 * Delete campaign trigger row by trigger ID.
	 *
	 * @param int $trigger_id Trigger ID.
	 * @return bool
	 */
	public function delete_campaign_trigger( $trigger_id ) {
		global $wpdb;

		return (bool) $wpdb->delete( $this->campaign_triggers_table(), array( 'trigger_id' => absint( $trigger_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
	}

	/**
	 * Delete all trigger rows and offer_item rows referencing a specific product ID.
	 *
	 * @param int $product_id WC product or variation post ID.
	 * @return void
	 */
	public function delete_trigger_items_for_product( int $product_id ): void {
		global $wpdb;

		$campaign_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare(
				"SELECT campaign_id FROM %i WHERE item_id = %d AND trigger_type <> 'category' UNION SELECT campaign_id FROM %i WHERE product_id = %d OR variation_id = %d",
				$this->campaign_triggers_table(),
				$product_id,
				$this->offer_items_table(),
				$product_id,
				$product_id
			)
		);

		// Category rows hold term ids in the same column, so a product id can collide with one.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE item_id = %d AND trigger_type <> 'category'", $this->campaign_triggers_table(), $product_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
		$wpdb->delete( $this->offer_items_table(), array( 'product_id' => $product_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
		$wpdb->delete( $this->offer_items_table(), array( 'variation_id' => $product_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input

		$this->clear_runtime_caches_for( $campaign_ids );
	}

	/**
	 * Clear runtime caches for campaigns whose rows were removed behind their back.
	 *
	 * @param array $campaign_ids Campaign IDs.
	 * @return void
	 */
	private function clear_runtime_caches_for( array $campaign_ids ): void {
		foreach ( array_unique( array_filter( array_map( 'absint', $campaign_ids ) ) ) as $campaign_id ) {
			$this->clear_campaign_runtime_cache( $campaign_id );
		}
	}

	/**
	 * Register hooks that keep trigger/offer rows consistent with catalog data.
	 *
	 * @return void
	 */
	public function register_integrity_hooks(): void {
		add_action( 'before_delete_post', array( $this, 'handle_product_deleted' ), 10, 1 );
		add_action( 'delete_term', array( $this, 'handle_category_deleted' ), 10, 3 );
	}

	/**
	 * Remove trigger and offer rows when a product is permanently deleted.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function handle_product_deleted( $post_id ): void {
		if ( in_array( get_post_type( $post_id ), array( 'product', 'product_variation' ), true ) ) {
			$this->delete_trigger_items_for_product( (int) $post_id );
		}
	}

	/**
	 * Remove trigger rows when a product category is permanently deleted.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @return void
	 */
	public function handle_category_deleted( $term_id, $tt_id, $taxonomy ): void {
		unset( $tt_id );

		if ( 'product_cat' === $taxonomy ) {
			$this->delete_trigger_items_for_category( (int) $term_id );
		}
	}

	/**
	 * Delete all trigger rows referencing a specific product category term ID.
	 *
	 * @param int $term_id Category term ID.
	 * @return void
	 */
	public function delete_trigger_items_for_category( int $term_id ): void {
		global $wpdb;

		$campaign_ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT campaign_id FROM %i WHERE item_id = %d AND trigger_type = 'category'", $this->campaign_triggers_table(), $term_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input

		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$this->campaign_triggers_table(),
			array(
				'trigger_type' => 'category',
				'item_id'      => $term_id,
			)
		);

		$this->clear_runtime_caches_for( $campaign_ids );
	}

	/**
	 * Get product post ID by SKU.
	 *
	 * @param string $sku SKU.
	 * @return int|false
	 */
	public function get_product_post_id_by_sku( $sku ) {
		global $wpdb;

		$product_id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_sku' AND meta_value=%s LIMIT 1",
				$sku
			)
		);

		return $product_id ? intval( $product_id ) : false;
	}

	/**
	 * Get distinct customer count from WooCommerce order product lookup.
	 *
	 * @param int $product_id Product ID.
	 * @return int
	 */
	public function get_distinct_customer_count_by_product( $product_id ) {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT customer_id) FROM %i WHERE product_id = %d AND customer_id IS NOT NULL',
				$wpdb->prefix . 'wc_order_product_lookup',
				intval( $product_id )
			)
		);
	}

	/**
	 * Get total units sold from WooCommerce order product lookup.
	 *
	 * @param int $product_id Product ID.
	 * @return int
	 */
	public function get_units_sold_by_product( $product_id ) {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			$wpdb->prepare(
				'SELECT COALESCE(SUM(product_qty), 0) FROM %i WHERE product_id = %d',
				$wpdb->prefix . 'wc_order_product_lookup',
				intval( $product_id )
			)
		);
	}

	/**
	 * Get next campaign ID value.
	 *
	 * @return int
	 */
	public function get_next_campaign_id_value() {
		global $wpdb;

		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(id), 0) + 1 FROM %i', $this->campaigns_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input

		return (int) $result;
	}

	/**
	 * Get campaign meta value(s) with WP object cache.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $meta_key    Optional meta key.
	 * @param bool   $single      Return single value.
	 * @return mixed
	 */
	public function get_campaign_meta( $campaign_id, $meta_key = '', $single = false ) {
		if ( ! $campaign_id || ! is_numeric( $campaign_id ) ) {
			return null;
		}

		$meta_cache = wp_cache_get( $campaign_id, 'revenue_campaign_meta' );

		if ( false === $meta_cache ) {
			$meta_list  = $this->get_campaign_meta_rows( array( (int) $campaign_id ) );
			$meta_cache = array();
			foreach ( $meta_list as $metarow ) {
				$meta_cache[ $metarow['meta_key'] ][] = $metarow['meta_value'];
			}
			wp_cache_set( $campaign_id, $meta_cache, 'revenue_campaign_meta' );
		}

		if ( ! $meta_key ) {
			return $meta_cache;
		}

		if ( isset( $meta_cache[ $meta_key ] ) ) {
			return $single ? maybe_unserialize( $meta_cache[ $meta_key ][0] ) : array_map( 'maybe_unserialize', $meta_cache[ $meta_key ] );
		}

		return null;
	}

	/**
	 * Add a new campaign meta row.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $meta_key    Meta key.
	 * @param mixed  $meta_value  Meta value (will be serialized).
	 * @return int|false
	 */
	public function add_campaign_meta( $campaign_id, $meta_key, $meta_value ) {
		$meta_key   = sanitize_key( $meta_key );
		$meta_value = maybe_serialize( Sanitizer::sanitize_campaign_meta_value( $meta_key, $meta_value ) );
		$result     = $this->insert_campaign_meta( $campaign_id, $meta_key, $meta_value );

		if ( $result ) {
			wp_cache_delete( $campaign_id, 'revenue_campaign_meta' );
			return (int) $result;
		}
		return false;
	}

	/**
	 * Update campaign meta. Inserts if meta does not exist yet.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $meta_key    Meta key.
	 * @param mixed  $meta_value  Meta value.
	 * @param string $prev_value  Optional: only update a row that currently has this value.
	 * @return bool
	 */
	public function update_campaign_meta( $campaign_id, $meta_key, $meta_value, $prev_value = '' ) {
		$meta_key   = wp_unslash( $meta_key );
		$meta_value = Sanitizer::sanitize_campaign_meta_value( $meta_key, $meta_value );

		$existing = $this->get_campaign_meta( $campaign_id, $meta_key, false );
		if ( empty( $existing ) ) {
			return (bool) $this->add_campaign_meta( $campaign_id, $meta_key, $meta_value );
		}

		$serialized_value = maybe_serialize( $meta_value );
		$prev_serialized  = ! empty( $prev_value ) ? maybe_serialize( $prev_value ) : '';
		$result           = $this->update_campaign_meta_value( $campaign_id, $meta_key, $serialized_value, $prev_serialized );
		wp_cache_delete( $campaign_id, 'revenue_campaign_meta' );

		return (bool) $result;
	}

	/**
	 * Delete a campaign meta entry by key.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $meta_key    Meta key.
	 * @param mixed  $meta_value  Optional meta value filter.
	 * @param bool   $delete_all  Ignore campaign ID; delete all matching keys.
	 * @return bool
	 */
	public function delete_campaign_meta_entry( $campaign_id, $meta_key, $meta_value = '', $delete_all = false ) {
		if ( ! $meta_key || ( ! is_numeric( $campaign_id ) && ! $delete_all ) ) {
			return false;
		}

		$meta_ids = $this->find_campaign_meta_ids(
			wp_unslash( $meta_key ),
			$campaign_id,
			maybe_serialize( wp_unslash( $meta_value ) ),
			$delete_all
		);

		if ( ! count( $meta_ids ) ) {
			return false;
		}

		$this->delete_campaign_meta_by_ids( $meta_ids );
		wp_cache_delete( $campaign_id, 'revenue_campaign_meta' );

		return true;
	}

	/**
	 * Get campaign row from DB with WP object cache.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return object|false
	 */
	public function get_raw_campaign( $campaign_id ) {
		$campaign_id = (int) $campaign_id;
		if ( ! $campaign_id ) {
			return false;
		}

		$campaign = wp_cache_get( $campaign_id, 'revenue_campaigns' );
		if ( false === $campaign ) {
			$campaign = $this->get_campaign_row( $campaign_id );
			if ( ! $campaign ) {
				return false;
			}
			$campaign = Sanitizer::sanitize_campaign_row( $campaign );
			wp_cache_set( $campaign_id, $campaign, 'revenue_campaigns' );
		}

		return $campaign;
	}

	/**
	 * Raw campaign rows for many ids, one query for the cache misses.
	 *
	 * @param int[] $ids Campaign IDs.
	 * @return array<int,mixed> Rows keyed by id, same shape as get_raw_campaign().
	 */
	public function get_raw_campaigns_by_ids( array $ids ) {
		global $wpdb;

		$ids  = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		$out  = array();
		$miss = array();
		foreach ( $ids as $id ) {
			$cached = wp_cache_get( $id, 'revenue_campaigns' );
			if ( false === $cached ) {
				$miss[] = $id;
			} else {
				$out[ $id ] = $cached;
			}
		}

		if ( $miss ) {
			$placeholders = implode( ',', array_fill( 0, count( $miss ), '%d' ) );
			$sql          = 'SELECT * FROM ' . $this->campaigns_table() . " WHERE id IN ({$placeholders})";
			$rows         = $wpdb->get_results( $wpdb->prepare( $sql, ...$miss ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Cache misses only; cache_raw_campaign_rows below writes results per ID
			$out         += $this->cache_raw_campaign_rows( (array) $rows );
		}

		return $out;
	}

	/**
	 * Put full campaign rows (SELECT *) already read elsewhere into the get_raw_campaign() cache.
	 *
	 * @param array $rows Rows as objects or ARRAY_A arrays.
	 * @return array<int,object> Cached rows keyed by id.
	 */
	public function cache_raw_campaign_rows( array $rows ) {
		$out = array();
		foreach ( $rows as $row ) {
			$row                   = Sanitizer::sanitize_campaign_row( (object) $row );
			$out[ (int) $row->id ] = $row;
			wp_cache_set( (int) $row->id, $row, 'revenue_campaigns' );
		}

		return $out;
	}

	/**
	 * Fill the get_campaign_meta() cache for many campaigns with one query.
	 *
	 * @param int[] $campaign_ids Campaign IDs.
	 * @return void
	 */
	public function prime_campaign_meta( array $campaign_ids ) {
		$miss = array();
		foreach ( array_unique( array_filter( array_map( 'absint', $campaign_ids ) ) ) as $campaign_id ) {
			if ( false === wp_cache_get( $campaign_id, 'revenue_campaign_meta' ) ) {
				$miss[ $campaign_id ] = array();
			}
		}
		if ( empty( $miss ) ) {
			return;
		}

		foreach ( $this->get_campaign_meta_rows( array_keys( $miss ) ) as $metarow ) {
			$miss[ (int) $metarow['campaign_id'] ][ $metarow['meta_key'] ][] = $metarow['meta_value'];
		}

		foreach ( $miss as $campaign_id => $meta_cache ) {
			wp_cache_set( $campaign_id, $meta_cache, 'revenue_campaign_meta' );
		}
	}

	/**
	 * Get trigger rows for a campaign with WP object cache.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $context     Optional context.
	 * @param bool   $exclude     Flag for exclude rows.
	 * @return array|false
	 */
	public function get_raw_campaign_triggers( $campaign_id, $context = '', $exclude = false ) {
		$campaign_id = (int) $campaign_id;
		if ( ! $campaign_id ) {
			return false;
		}

		$cache_key = $exclude ? self::TRIGGER_EXCLUDE_CACHE : self::TRIGGER_CACHE;
		$triggers  = wp_cache_get( $campaign_id, $cache_key );

		if ( false === $triggers ) {
			// Empty is cached too, as the primer does, so a campaign without triggers is read once.
			$triggers = $this->format_raw_trigger_rows( $this->get_campaign_trigger_rows( $campaign_id, $exclude ) );
			wp_cache_set( $campaign_id, $triggers, $cache_key );
		}

		return $triggers;
	}

	/**
	 * Fill the get_raw_campaign_triggers() caches for many campaigns with one query.
	 *
	 * @param int[] $campaign_ids Campaign IDs.
	 * @return void
	 */
	public function prime_raw_campaign_triggers( array $campaign_ids ) {
		global $wpdb;

		$campaign_ids = array_values( array_unique( array_filter( array_map( 'absint', $campaign_ids ) ) ) );
		if ( empty( $campaign_ids ) ) {
			return;
		}

		$placeholders = implode( ',', array_fill( 0, count( $campaign_ids ), '%d' ) );
		$query_args   = array_merge( array( $this->campaign_triggers_table() ), $campaign_ids );
		$rows         = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE campaign_id IN ({$placeholders}) ORDER BY campaign_id, trigger_id ASC", $query_args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders are %d only, results object-cached per ID

		$grouped = array();
		foreach ( (array) $rows as $row ) {
			$group = 'exclude' === $row['trigger_action'] ? self::TRIGGER_EXCLUDE_CACHE : self::TRIGGER_CACHE;

			$grouped[ $group ][ (int) $row['campaign_id'] ][] = $row;
		}

		foreach ( array( self::TRIGGER_CACHE, self::TRIGGER_EXCLUDE_CACHE ) as $group ) {
			foreach ( $campaign_ids as $campaign_id ) {
				wp_cache_set( $campaign_id, $this->format_raw_trigger_rows( $grouped[ $group ][ $campaign_id ] ?? array() ), $group );
			}
		}
	}

	/**
	 * Shape trigger rows the way get_raw_campaign_triggers() returns them.
	 *
	 * @param array $rows Trigger rows.
	 * @return array
	 */
	private function format_raw_trigger_rows( array $rows ) {
		$triggers = array();
		foreach ( $rows as $trigger ) {
			$trigger_attr = array(
				'id'              => (int) $trigger['trigger_id'],
				'item_id'         => (int) $trigger['item_id'],
				'item_type'       => $trigger['trigger_type'],
				'role'            => $trigger['item_role'] ?? '',
				'quantity'        => $trigger['item_quantity'] ?? '',
				'discount_value'  => $trigger['discount_value'] ?? '',
				'discount_type'   => $trigger['discount_type'] ?? '',
				'parent_wildcard' => (int) $trigger['parent_wildcard'],
			);

			if ( 'category' === $trigger['trigger_type'] ) {
				// A deleted term gives a WP_Error, which must not land in a url string.
				$link                = get_term_link( (int) $trigger['item_id'], 'product_cat' );
				$trigger_attr['url'] = is_wp_error( $link ) ? '' : $link;
			} else {
				$trigger_attr['url'] = get_permalink( $trigger['item_id'] );
			}
			$triggers[] = $trigger_attr;
		}

		return $triggers;
	}

	/**
	 * Bulk-load the posts, meta, terms and images the trigger enrichment loop reads one by one.
	 *
	 * @param array $rows Trigger rows.
	 */
	private function prime_trigger_caches( array $rows ) {
		$post_ids = array();
		$term_ids = array();
		foreach ( $rows as $trigger ) {
			if ( 'category' === $trigger['trigger_type'] ) {
				$term_ids[] = (int) $trigger['item_id'];
			} else {
				$post_ids[] = (int) $trigger['item_id'];
			}
		}

		if ( $term_ids ) {
			_prime_term_caches( array_unique( $term_ids ) );
		}

		$this->prime_product_caches( $post_ids );
	}

	/**
	 * Bulk-load products with their meta, terms, variation parents and thumbnails.
	 *
	 * @param int[] $post_ids Product or variation IDs.
	 */
	public function prime_product_caches( array $post_ids ) {
		$post_ids = array_unique( array_filter( array_map( 'absint', $post_ids ) ) );
		if ( ! $post_ids ) {
			return;
		}

		_prime_post_caches( $post_ids, true, true );

		// Variations render through their parent, so the parents are needed too.
		$parent_ids = array();
		foreach ( $post_ids as $post_id ) {
			$post = get_post( $post_id );
			if ( $post && 'product_variation' === $post->post_type && $post->post_parent ) {
				$parent_ids[] = (int) $post->post_parent;
			}
		}
		$parent_ids = array_diff( array_unique( $parent_ids ), $post_ids );
		if ( $parent_ids ) {
			_prime_post_caches( $parent_ids, true, true );
		}

		// Thumbnails: the image posts and their meta.
		$thumb_ids = array();
		foreach ( array_merge( $post_ids, $parent_ids ) as $post_id ) {
			$thumb_id = (int) get_post_meta( $post_id, '_thumbnail_id', true );
			if ( $thumb_id ) {
				$thumb_ids[] = $thumb_id;
			}
		}
		if ( $thumb_ids ) {
			_prime_post_caches( array_unique( $thumb_ids ), false, true );
		}
	}

	/**
	 * Read trigger rows for multiple campaigns in a single query and group by campaign_id.
	 *
	 * @param int[] $campaign_ids Campaign IDs.
	 * @param bool  $exclude      Whether to return exclude rows only.
	 * @return array Map campaign_id => array of trigger rows.
	 */
	public function get_triggers_for_campaign_ids( $campaign_ids, $exclude = false ) {
		global $wpdb;

		$campaign_ids = array_filter( array_map( 'absint', (array) $campaign_ids ) );
		if ( empty( $campaign_ids ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $campaign_ids ), '%d' ) );
		$action_cond  = $exclude ? "trigger_action = 'exclude'" : "trigger_action != 'exclude'";

		$query_args = array_merge( array( $this->campaign_triggers_table() ), array_values( $campaign_ids ) );

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE campaign_id IN ({$placeholders}) AND {$action_cond} ORDER BY campaign_id, trigger_id ASC", $query_args ), ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders are %d only, condition is a fixed fragment

		$this->prime_trigger_caches( (array) $rows );

		$map = array();
		foreach ( (array) $rows as $trigger ) {
			$cid = (int) $trigger['campaign_id'];

			// Enrich url and display fields inline so the list UI needs no extra hydration pass.
			if ( 'category' === $trigger['trigger_type'] ) {
				$term                 = get_term( $trigger['item_id'], 'product_cat' );
				$is_term              = $term && ! is_wp_error( $term );
				$trigger['url']       = $is_term ? get_term_link( $term ) : '';
				$trigger['item_name'] = $is_term ? $term->name : '';
				$trigger['thumbnail'] = '';
			} else {
				$product      = wc_get_product( $trigger['item_id'] );
				$display_item = $product;
				$product_id   = $product ? (int) $product->get_id() : (int) $trigger['item_id'];
				$variation_id = 0;

				if ( $product && $product->is_type( 'variation' ) ) {
					$variation_id = (int) $product->get_id();
					$parent_id    = (int) $product->get_parent_id();
					$parent       = $parent_id ? wc_get_product( $parent_id ) : null;
					if ( $parent ) {
						$display_item = $parent;
						$product_id   = $parent_id;
					}
				}

				$trigger['id']           = $variation_id ?: $product_id;
				$trigger['product_id']   = $product_id;
				$trigger['variation_id'] = $variation_id;
				$trigger['url']          = $display_item ? get_permalink( $display_item->get_id() ) : get_permalink( $trigger['item_id'] );
				$trigger['item_name']    = $display_item ? wp_strip_all_tags( $display_item->get_name() ) : '';
				$trigger['thumbnail']    = $display_item
					? \Revenue\Includes\Campaigns\Campaign_Data_Helper::instance()->get_product_thumbnail_url( $display_item )
					: '';
			}

			// Aliases consumed by the shared item-popup-list / avatar components.
			$trigger['name']      = $trigger['item_name'];
			$trigger['imgSrc']    = $trigger['thumbnail'];
			$trigger['permalink'] = $trigger['url'];

			if ( ! isset( $map[ $cid ] ) ) {
				$map[ $cid ] = array();
			}
			$map[ $cid ][] = $trigger;
		}

		return $map;
	}

	/**
	 * Get placement settings for a campaign.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $placement   Placement key.
	 * @return array
	 */
	public function get_placement_settings( $campaign_id, $placement ) {
		$settings = $this->get_campaign_meta( $campaign_id, 'placement_settings', true );
		return isset( $settings[ $placement ] ) ? $settings[ $placement ] : array();
	}

	/**
	 * Get campaign status labels.
	 *
	 * @return array
	 */
	public function get_campaign_statuses() {
		return apply_filters(
			'revenue_campaign_statuses',
			array(
				'draft'   => _x( 'Draft', 'Campaign Statuses', 'revenue' ),
				'publish' => _x( 'Publish', 'Campaign Statuses', 'revenue' ),
			)
		);
	}

	/**
	 * Clear all WP object caches for a campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return void
	 */
	public function clear_campaign_runtime_cache( $campaign_id ) {
		self::$matching_campaigns_cache  = array();
		$this->clear_published_ids_cache();

		$this->clear_trigger_caches( $campaign_id );
		wp_cache_delete( $campaign_id, 'revenue_campaign_meta' );
		wp_cache_delete( $campaign_id, 'revenue_campaigns' );
		wp_cache_delete( $campaign_id, 'revenue_campaign_data' );
		wp_cache_delete( $campaign_id, 'revenue_campaign_offer_items' );
	}

	/**
	 * Get the offer items table name.
	 *
	 * @return string
	 */
	public function offer_items_table() {
		global $wpdb;
		return $wpdb->prefix . 'revenue_campaign_offer_items';
	}

	/**
	 * Get offer items for a campaign.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $item_type   Optional item_type filter.
	 * @return array
	 */
	public function get_offer_items( $campaign_id, $item_type = '' ) {
		global $wpdb;

		$campaign_id = absint( $campaign_id );
		$cache_key   = $item_type ? "{$campaign_id}_{$item_type}" : $campaign_id;
		$cached      = wp_cache_get( $cache_key, 'revenue_campaign_offer_items' );
		if ( false !== $cached ) {
			return $cached;
		}

		$table = $this->offer_items_table();
		// Ties on sort_order break on product_id, item_id, same as prime_offer_items(), so the order never depends on the plan.
		if ( $item_type ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no user input
				$wpdb->prepare(
					'SELECT * FROM %i WHERE campaign_id = %d AND item_type = %s ORDER BY sort_order, product_id, item_id ASC',
					$table,
					$campaign_id,
					$item_type
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no user input
				$wpdb->prepare(
					'SELECT * FROM %i WHERE campaign_id = %d ORDER BY sort_order, product_id, item_id ASC',
					$table,
					$campaign_id
				),
				ARRAY_A
			);
		}

		$rows = $this->normalize_offer_item_rows( is_array( $rows ) ? $rows : array() );
		wp_cache_set( $cache_key, $rows, 'revenue_campaign_offer_items' );
		return $rows;
	}

	/**
	 * Fill the unfiltered get_offer_items() cache for many campaigns with one query.
	 *
	 * @param int[] $campaign_ids Campaign IDs.
	 * @return void
	 */
	public function prime_offer_items( array $campaign_ids ) {
		global $wpdb;

		$campaign_ids = array_values( array_unique( array_filter( array_map( 'absint', $campaign_ids ) ) ) );
		if ( empty( $campaign_ids ) ) {
			return;
		}

		$placeholders = implode( ',', array_fill( 0, count( $campaign_ids ), '%d' ) );
		$query_args   = array_merge( array( $this->offer_items_table() ), $campaign_ids );
		// Same tiebreak as get_offer_items(), so primed and cold reads return one order.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE campaign_id IN ({$placeholders}) ORDER BY campaign_id, sort_order, product_id, item_id ASC", $query_args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders are %d only, results object-cached per ID

		$grouped = array();
		foreach ( (array) $rows as $row ) {
			$grouped[ (int) $row['campaign_id'] ][] = $row;
		}

		foreach ( $campaign_ids as $campaign_id ) {
			wp_cache_set( $campaign_id, $this->normalize_offer_item_rows( $grouped[ $campaign_id ] ?? array() ), 'revenue_campaign_offer_items' );
		}
	}

	/**
	 * Cast and decode offer item rows the way get_offer_items() returns them.
	 *
	 * @param array $rows Offer item rows.
	 * @return array
	 */
	private function normalize_offer_item_rows( array $rows ) {
		foreach ( $rows as &$row ) {
			$row['id']          = isset( $row['item_id'] ) ? (int) $row['item_id'] : (int) ( $row['id'] ?? 0 );
			$row['sort_order']  = isset( $row['sort_order'] ) ? (int) $row['sort_order'] : (int) ( $row['item_order'] ?? 0 );
			$row['group_index'] = isset( $row['group_index'] ) ? (int) $row['group_index'] : 0;
			$row['is_required'] = isset( $row['is_required'] ) ? (int) $row['is_required'] : 0;
			$row['extra_data']  = isset( $row['extra_data'] ) && null !== $row['extra_data'] ? maybe_unserialize( $row['extra_data'] ) : ( $row['item_data'] ?? null );
			if ( is_string( $row['extra_data'] ) ) {
				$decoded           = json_decode( $row['extra_data'], true );
				$row['extra_data'] = is_array( $decoded ) ? $decoded : $row['extra_data'];
			}
		}
		unset( $row );

		return $rows;
	}

	/**
	 * Replace all offer items for a campaign (delete + re-insert).
	 *
	 * @param int   $campaign_id Campaign ID.
	 * @param array $items       Array of item row arrays.
	 * @return bool
	 */
	public function replace_offer_items( $campaign_id, $items ) {
		global $wpdb;

		$campaign_id = absint( $campaign_id );
		$table       = $this->offer_items_table();

		$wpdb->delete( $table, array( 'campaign_id' => $campaign_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no user input

		foreach ( $items as $order => $item ) {
			$sort_order = (int) ( $item['sort_order'] ?? ( $item['item_order'] ?? $order ) );
			$extra_data = $item['extra_data'] ?? ( $item['item_data'] ?? null );
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no user input
				$table,
				array(
					'campaign_id'    => $campaign_id,
					'item_type'      => sanitize_key( $item['item_type'] ?? 'offer' ),
					'sort_order'     => $sort_order,
					'product_id'     => absint( $item['product_id'] ?? 0 ),
					'variation_id'   => absint( $item['variation_id'] ?? 0 ),
					'quantity'       => absint( $item['quantity'] ?? 1 ),
					'discount_type'  => sanitize_key( $item['discount_type'] ?? '' ) ?: null,
					'discount_value' => isset( $item['discount_value'] ) ? (float) $item['discount_value'] : null,
					'is_required'    => ! empty( $item['is_required'] ) ? 1 : 0,
					'item_data'      => isset( $extra_data ) ? ( is_array( $extra_data ) ? wp_json_encode( $extra_data ) : $extra_data ) : null,
					'extra_data'     => isset( $extra_data ) ? ( is_array( $extra_data ) ? wp_json_encode( $extra_data ) : $extra_data ) : null,
				),
				array( '%d', '%s', '%d', '%d', '%d', '%d', '%s', '%f', '%d', '%s', '%s' )
			);
		}

		wp_cache_delete( $campaign_id, 'revenue_campaign_offer_items' );
		return true;
	}
}
