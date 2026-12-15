<?php
/**
 * Database Installation and Migrations.
 *
 * @package Revenue
 */

namespace Revenue\Includes\DB;

defined( 'ABSPATH' ) || exit;

/**
 * Install class
 */
class Install {

	/**
	 * Get DB version option key.
	 */
	const DB_VERSION_KEY = 'revenue_db_version';

	/**
	 * Fixed statements for the column definitions used by migrations.
	 *
	 * The definition selects a statement. Only the table and column names are substituted.
	 */
	private const ADD_COLUMN_STATEMENTS = array(
		'varchar(20) DEFAULT NULL'                 => 'ALTER TABLE %i ADD COLUMN %i varchar(20) DEFAULT NULL',
		'varchar(50) DEFAULT NULL'                 => 'ALTER TABLE %i ADD COLUMN %i varchar(50) DEFAULT NULL',
		'varchar(100) DEFAULT NULL'                => 'ALTER TABLE %i ADD COLUMN %i varchar(100) DEFAULT NULL',
		"varchar(50) NOT NULL default 'cross_sell'" => "ALTER TABLE %i ADD COLUMN %i varchar(50) NOT NULL default 'cross_sell'",
		"varchar(50) NOT NULL default 'manual'"     => "ALTER TABLE %i ADD COLUMN %i varchar(50) NOT NULL default 'manual'",
		'longtext DEFAULT NULL'                    => 'ALTER TABLE %i ADD COLUMN %i longtext DEFAULT NULL',
		'tinyint(1) NOT NULL DEFAULT 0'             => 'ALTER TABLE %i ADD COLUMN %i tinyint(1) NOT NULL DEFAULT 0',
		'smallint(5) unsigned NOT NULL DEFAULT 0'  => 'ALTER TABLE %i ADD COLUMN %i smallint(5) unsigned NOT NULL DEFAULT 0',
		'bigint(20) unsigned DEFAULT NULL'         => 'ALTER TABLE %i ADD COLUMN %i bigint(20) unsigned DEFAULT NULL',
	);

	/**
	 * Install callbacks.
	 *
	 * @var array
	 */
	private static $install_callbacks = array(
		'3.0.0' => 'migrate_to_v3',
		'3.0.1' => 'migrate_to_v3_0_1',
		// maybe_install() picks the latest version via array_key_last(), so append new entries in version order.
		'3.1.0' => 'migrate_to_v3_1_0',
		'3.1.1' => 'migrate_to_v3_1_1',
		'3.1.2' => 'migrate_to_v3_1_2',
		'3.2.0' => 'migrate_to_v3_2_0',
		'3.2.1' => 'migrate_to_v3_2_1',
		'3.2.2' => 'migrate_to_v3_2_2',
		'3.3.0' => 'migrate_to_v3_3_0',
		'3.3.1' => 'migrate_to_v3_3_1',
		'3.3.2' => 'migrate_to_v3_3_2',
		'3.3.3' => 'migrate_to_v3_3_3',
		'3.3.4' => 'migrate_to_v3_3_4',
		'3.3.5' => 'migrate_to_v3_3_5',
	);

	/**
	 * Get current DB version.
	 *
	 * @return string
	 */
	public static function get_db_version() {
		return get_option( self::DB_VERSION_KEY, '0.0.0' );
	}

	/**
	 * Set current DB version.
	 *
	 * @param string $version Version string.
	 * @return bool
	 */
	public static function set_db_version( $version ) {
		return update_option( self::DB_VERSION_KEY, $version );
	}

	/**
	 * Maybe perform installation/migration.
	 *
	 * @return void
	 */
	public static function maybe_install() {
		$current_version = self::get_db_version();
		$latest_version  = array_key_last( self::$install_callbacks );

		if ( version_compare( $current_version, $latest_version, '<' ) ) {
			self::install();
		}
	}

	/**
	 * Perform Installation/Migration.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		$show_errors = $wpdb->hide_errors();
		try {
			$current_version = self::get_db_version();
			$callbacks       = self::$install_callbacks;

			// Preserve surviving V2 history before the existing schema callbacks run.
			// This cannot recreate counters removed by an earlier V3 installation.
			if ( ! self::preserve_legacy_analytics_order_counts() ) {
				return;
			}

			uksort( $callbacks, 'version_compare' );

			foreach ( $callbacks as $version => $callback ) {
				if ( version_compare( $current_version, $version, '<' ) ) {
					if ( method_exists( __CLASS__, $callback ) ) {
						$ok = self::$callback();
						if ( false === $ok ) {
							break;
						}
						self::set_db_version( $version );
						$current_version = $version;
					}
				}
			}

			self::set_installed_time();
		} finally {
			$wpdb->show_errors( $show_errors );
		}
	}

	/**
	 * Archive the retired V2 order counter without rewriting prior migrations.
	 *
	 * The old analytics column is removed by the existing V3 schema migration.
	 * Keep nonzero values in campaign-owned metadata, keyed by original row ID.
	 * Batches bound memory use; repeated or interrupted upgrades update the same
	 * keys. An archive failure stops installation before destructive callbacks.
	 *
	 * @return bool Whether archiving completed or the old column is absent.
	 */
	public static function preserve_legacy_analytics_order_counts() {
		global $wpdb;
		$table = $wpdb->prefix . 'revenue_campaign_analytics';
		$meta  = $wpdb->prefix . 'revenue_campaign_meta';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- upgrade preflight reads/writes only plugin-owned tables; persistent caches must not hide incomplete writes.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return empty( $wpdb->last_error );
		}
		$column = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'order_count' ) );
		if ( null === $column ) {
			return empty( $wpdb->last_error );
		}
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $meta ) ) ) !== $meta ) {
			return false;
		}

		$after = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, campaign_id, `date`, order_count FROM %i WHERE id > %d AND order_count <> 0 ORDER BY id LIMIT 500', $table, $after ), ARRAY_A );
			if ( ! empty( $wpdb->last_error ) ) {
				return false;
			}
			$row_count = count( $rows );
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				$key   = '_legacy_order_count_' . $after;
				$value = maybe_serialize( array( 'row_id' => $row['id'], 'date' => $row['date'], 'order_count' => $row['order_count'] ) );
				$id    = $wpdb->get_var( $wpdb->prepare( 'SELECT meta_id FROM %i WHERE campaign_id = %d AND meta_key = %s LIMIT 1', $meta, $row['campaign_id'], $key ) );
				if ( ! empty( $wpdb->last_error ) ) {
					return false;
				}
				$written = null === $id
					? $wpdb->insert( $meta, array( 'campaign_id' => $row['campaign_id'], 'meta_key' => $key, 'meta_value' => $value ) ) // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- bounded lookup, meta query required.
					: $wpdb->update( $meta, array( 'meta_value' => $value ), array( 'meta_id' => $id ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- bounded lookup, meta query required.
				if ( false === $written ) {
					return false;
				}
			}
		} while ( 500 === $row_count );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return true;
	}

	/**
	 * Migration to V3.
	 *
	 * @return bool
	 */
	public static function migrate_to_v3() {
		if ( ! self::create_tables() ) {
			return false;
		}

		return self::create_offer_items_table();
	}



	/**
	 * Ensure v3 additive schema pieces exist.
	 *
	 * @return void
	 */
	private static function ensure_v3_schema() {
		global $wpdb;

		$campaigns_table = $wpdb->prefix . 'revenue_campaigns';
			$ok          = self::add_missing_columns(
				$campaigns_table,
				array(
					'template_id'        => 'varchar(100) DEFAULT NULL',
					'campaign_version'   => 'varchar(20) DEFAULT NULL',
					'placement_settings' => 'longtext DEFAULT NULL',
					'design_settings'    => 'longtext DEFAULT NULL',
					'campaign_settings'  => 'longtext DEFAULT NULL',
					'text_settings'      => 'longtext DEFAULT NULL',
					'countdown_settings' => 'longtext DEFAULT NULL',
				)
			);
		if ( ! $ok ) {
			return false;
		}
			$campaign_indexes = array(
				'campaign_type'   => array( 'campaign_type' ),
				'campaign_status' => array( 'campaign_status' ),
				'date_created'    => array( 'date_created' ),
			);
			if ( ! self::add_missing_indexes( $campaigns_table, $campaign_indexes ) ) {
				return false;
			}

			$meta_table = $wpdb->prefix . 'revenue_campaign_meta';
			if ( ! self::add_missing_indexes(
				$meta_table,
				array(
					'meta_key' => array( array( 'meta_key', 191 ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- index definition on a custom table, not a query
				)
			) ) {
				return false;
			}

			$triggers_table = $wpdb->prefix . 'revenue_campaign_triggers';
			if ( ! self::add_missing_columns(
				$triggers_table,
				array(
					'item_role'       => 'varchar(50) DEFAULT NULL',
					'item_quantity'   => 'varchar(50) DEFAULT NULL',
					'discount_value'  => 'varchar(50) DEFAULT NULL',
					'discount_type'   => 'varchar(50) DEFAULT NULL',
					'parent_wildcard' => 'tinyint(1) NOT NULL DEFAULT 0',
				)
			) ) {
				return false;
			}
			if ( ! self::convert_trigger_item_id_to_int( $triggers_table ) ) {
				return false;
			}
			if ( ! self::add_missing_indexes(
				$triggers_table,
				array(
					'item_lookup' => array( 'item_id', 'trigger_type' ),
				)
			) ) {
				return false;
			}

			$offer_table = $wpdb->prefix . 'revenue_campaign_offer_items';
			if ( ! self::add_missing_columns(
				$offer_table,
				array(
					'sort_order'  => 'smallint(5) unsigned NOT NULL DEFAULT 0',
					'is_required' => 'tinyint(1) NOT NULL DEFAULT 0',
					'extra_data'  => 'longtext DEFAULT NULL',
				)
			) ) {
				return false;
			}
			if ( ! self::add_missing_indexes(
				$offer_table,
				array(
					'product_id'       => array( 'product_id' ),
					'variation_id'     => array( 'variation_id' ),
					'campaign_product' => array( 'campaign_id', 'product_id' ),
					'type_campaign'    => array( 'item_type', 'campaign_id' ),
				)
			) ) {
				return false;
			}
			return true;
	}

	/**
	 * Add missing columns to a table.
	 *
	 * @param string $table Table name.
	 * @param array  $columns Column definitions.
	 */
	private static function add_missing_columns( $table, $columns ) {
		global $wpdb;

		$statements = self::ADD_COLUMN_STATEMENTS;
		$existing   = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), 0 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
		foreach ( $columns as $column => $definition ) {
			if ( in_array( $column, (array) $existing, true ) ) {
				continue;
			}
			if ( ! is_string( $definition ) || ! isset( $statements[ $definition ] ) ) {
				return false;
			}
			$result = $wpdb->query( $wpdb->prepare( $statements[ $definition ], $table, $column ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- fixed migration statement selected above, with identifiers bound by %i.
			if ( false === $result ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Add missing indexes to a table.
	 *
	 * @param string $table   Table name.
	 * @param array  $indexes Index name => column names; a column may be array( name, prefix length ).
	 * @param bool   $unique  Whether to add the indexes as UNIQUE.
	 */
	private static function add_missing_indexes( $table, $indexes, $unique = false ) {
		global $wpdb;

		foreach ( $indexes as $index => $columns ) {
			$found = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			if ( ! empty( $found ) ) {
				continue;
			}

			$sql = $unique
				? $wpdb->prepare( 'ALTER TABLE %i ADD UNIQUE INDEX %i (', $table, $index )
				: $wpdb->prepare( 'ALTER TABLE %i ADD INDEX %i (', $table, $index );
			$key_parts = array();
			foreach ( $columns as $column ) {
				if ( is_array( $column ) ) {
					$key_parts[] = $wpdb->prepare( '%i(%d)', (string) $column[0], (int) $column[1] );
					continue;
				}
				$key_parts[] = $wpdb->prepare( '%i', (string) $column );
			}

			$result = $wpdb->query( $sql . implode( ', ', $key_parts ) . ')' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- the index and key parts are prepared above.
			if ( false === $result ) {
				return false;
			}
		}
		return true;
	}



	/**
	 * Set installed time.
	 *
	 * @return void
	 */
	public static function set_installed_time() {
		if ( empty( get_option( 'revenue_installed_time' ) ) ) {
			update_option( 'revenue_installed_time', time() );
		}
	}

	/**
	 * Create Required Tables.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether every required base schema is complete.
	 */
	public static function create_tables() {
		global $wpdb;

		$show_errors = $wpdb->hide_errors();
		try {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';

			return self::create_campaigns_table()
				&& self::create_campaign_meta_table()
				&& self::create_campaign_triggers_table()
				&& self::create_campaign_analytics_table();
		} finally {
			$wpdb->show_errors( $show_errors );
		}
	}

	/**
	 * Create campaigns table if not exist.
	 *
	 * @since 1.0.0
	 * @return bool Whether the required schema is complete.
	 */
	public static function create_campaigns_table() {
		global $wpdb;

		$sql = "CREATE TABLE {$wpdb->prefix}revenue_campaigns (
            `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            `campaign_name` text NOT NULL,
            `campaign_author` bigint(20) unsigned NOT NULL default '0',
            `campaign_status` varchar(50) NOT NULL default 'publish',
            `campaign_type` varchar(50) NOT NULL,
            `product_id` bigint(20) unsigned DEFAULT NULL,
            `campaign_placement` varchar(50) NOT NULL,
            `campaign_inpage_position` varchar(50),
            `campaign_display_style` varchar(50),
            `template_id` varchar(100) DEFAULT NULL,
            `campaign_version` varchar(20) DEFAULT NULL,
            `placement_settings` longtext DEFAULT NULL,
            `campaign_settings` longtext DEFAULT NULL,
            `text_settings` longtext DEFAULT NULL,
            `design_settings` longtext DEFAULT NULL,
            `countdown_settings` longtext DEFAULT NULL,
            `campaign_trigger_type` varchar(100) NOT NULL,
            `campaign_trigger_relation` varchar(10) NOT NULL,
            `campaign_start_date_time` datetime DEFAULT NULL,
            `campaign_end_date_time` datetime DEFAULT NULL,
            `date_created` datetime NOT NULL default '0000-00-00 00:00:00',
            `date_created_gmt` datetime NOT NULL default '0000-00-00 00:00:00',
            `date_modified` datetime NOT NULL default '0000-00-00 00:00:00',
            `date_modified_gmt` datetime NOT NULL default '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            UNIQUE KEY product_id (product_id)
        ) {$wpdb->get_charset_collate()};";

		dbDelta( $sql );

		// Do not advance migrations while a required base schema change is pending.
		return empty( dbDelta( $sql, false ) );
	}

	/**
	 * Create campaigns meta table if not exist.
	 *
	 * @since 1.0.0
	 * @return bool Whether the required schema is complete.
	 */
	public static function create_campaign_meta_table() {
		global $wpdb;

		$sql = "CREATE TABLE {$wpdb->prefix}revenue_campaign_meta (
            `meta_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            `campaign_id` bigint(20) unsigned NOT NULL default '0',
            `meta_key` varchar(255) default NULL,
            `meta_value` longtext,
            PRIMARY KEY  (meta_id),
            KEY campaign_id (campaign_id)
       ) {$wpdb->get_charset_collate()};";

		dbDelta( $sql );

		// Do not advance migrations while a required base schema change is pending.
		return empty( dbDelta( $sql, false ) );
	}

	/**
	 * Create campaigns triggers table if not exist.
	 *
	 * @since 1.0.0
	 * @return bool Whether the required schema is complete.
	 */
	public static function create_campaign_triggers_table() {
		global $wpdb;

		$sql = "CREATE TABLE {$wpdb->prefix}revenue_campaign_triggers (
            `trigger_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            `campaign_id` bigint(20) unsigned NOT NULL default '0',
            `trigger_action` varchar(50) NOT NULL,
            `trigger_type` varchar(50) NOT NULL,
            `item_id` bigint(20) unsigned NOT NULL default '0',
            `item_role` varchar(50) DEFAULT NULL,
            `item_quantity` varchar(50) DEFAULT NULL,
            `discount_value` varchar(50) DEFAULT NULL,
            `discount_type` varchar(50) DEFAULT NULL,
            `parent_wildcard` tinyint(1) NOT NULL default '0',
            PRIMARY KEY  (trigger_id),
            KEY campaign_id (campaign_id)
       ) {$wpdb->get_charset_collate()};";

		dbDelta( $sql );

		$table = $wpdb->prefix . 'revenue_campaign_triggers';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verify custom table creation before repair.
			return false;
		}
		// Legacy text IDs and prefix indexes can prevent dbDelta's type change.
		// Preserve the existing numeric-ID cleanup before checking the final schema.
		if ( ! self::convert_trigger_item_id_to_int( $table ) ) {
			return false;
		}

		// Do not advance migrations while a required base schema change is pending.
		return empty( dbDelta( $sql, false ) );
	}

	/**
	 * Create campaign analytics table if not exist.
	 *
	 * @since 1.0.0
	 * @return bool Whether the required schema is complete.
	 */
	public static function create_campaign_analytics_table() {
		global $wpdb;

		$sql = "CREATE TABLE {$wpdb->prefix}revenue_campaign_analytics (
            `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            `campaign_id` bigint(20) unsigned NOT NULL,
            `date` date NOT NULL,
            `add_to_cart_count` int(10) unsigned NOT NULL default '0',
            `checkout_count` int(10) unsigned NOT NULL default '0',
            `impression_count` int(10) unsigned NOT NULL default '0',
            `rejection_count` int(10) unsigned NOT NULL default '0',
            PRIMARY KEY  (id),
            UNIQUE KEY campaign_date (campaign_id, date),
            KEY date_campaign_totals (date, campaign_id, add_to_cart_count, checkout_count, impression_count)
        ) {$wpdb->get_charset_collate()};";

		dbDelta( $sql );

		$table = $wpdb->prefix . 'revenue_campaign_analytics';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verify custom table creation before repair.
			return false;
		}
		// dbDelta cannot replace the old, same-named nonunique campaign_date key.
		// Keep the existing duplicate merge/index repair ahead of final verification.
		if ( ! self::ensure_analytics_schema() ) {
			return false;
		}

		return empty( dbDelta( $sql, false ) );
	}

	/**
	 * Migration to V3.0.1.
	 *
	 * @return bool
	 */
	public static function migrate_to_v3_0_1() {
		return self::ensure_analytics_schema();
	}

	/**
	 * Bring the analytics table to its intended shape.
	 *
	 * Idempotent: every step checks the current schema, so a half-applied migration heals on re-run.
	 *
	 * @return bool True if the table matches the intended shape when we are done.
	 */
	private static function ensure_analytics_schema() {
		global $wpdb;

		$table = $wpdb->prefix . 'revenue_campaign_analytics';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			return self::create_campaign_analytics_table();
		}

		if ( ! self::fix_analytics_columns( $table ) ) {
			return false;
		}

		if ( ! self::fix_analytics_unique_key( $table ) ) {
			return false;
		}

		return self::ensure_analytics_date_index( $table );
	}

	/**
	 * Keep one covering date index on the analytics table, replacing the old `date_campaign`.
	 *
	 * @param string $table Analytics table name.
	 * @return bool
	 */
	private static function ensure_analytics_date_index( $table ) {
		global $wpdb;

		$has_new = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'date_campaign_totals' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
		$has_old = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'date_campaign' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input

		// Combine the prepared clauses so the table is rebuilt once.
		$changes = array();
		if ( ! empty( $has_old ) ) {
			$changes[] = $wpdb->prepare( 'DROP INDEX %i', 'date_campaign' );
		}
		if ( empty( $has_new ) ) {
			$changes[] = $wpdb->prepare(
				'ADD INDEX %i (%i, %i, %i, %i, %i)',
				'date_campaign_totals',
				'date',
				'campaign_id',
				'add_to_cart_count',
				'checkout_count',
				'impression_count'
			);
		}
		if ( empty( $changes ) ) {
			return true;
		}

		return false !== $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ', $table ) . implode( ', ', $changes ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- all ALTER clauses are prepared above.
	}

	/**
	 * Drop the obsolete order counter and keep legacy rejection counts.
	 *
	 * @param string $table Analytics table name.
	 * @return bool
	 */
	private static function fix_analytics_columns( $table ) {
		global $wpdb;

		$columns = $wpdb->get_results( $wpdb->prepare( 'DESCRIBE %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
		if ( empty( $columns ) ) {
			return false;
		}

		$types = array();
		foreach ( $columns as $column ) {
			$types[ $column->Field ] = strtolower( $column->Type ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL SHOW COLUMNS field names
		}

		// Combine the prepared clauses so the table is rebuilt once.
		$alters = array();

		foreach ( array( 'add_to_cart_count', 'checkout_count', 'impression_count', 'rejection_count' ) as $counter ) {
			if ( ! isset( $types[ $counter ] ) ) {
				$alters[] = $wpdb->prepare( 'ADD COLUMN %i int(10) unsigned NOT NULL DEFAULT 0', $counter );
				continue;
			}
			// MySQL 8 reports `int unsigned`, older versions `int(10) unsigned` -- compare without the width.
			if ( 'int unsigned' !== preg_replace( '/\(\d+\)/', '', $types[ $counter ] ) ) {
				$alters[] = $wpdb->prepare( 'MODIFY COLUMN %i int(10) unsigned NOT NULL DEFAULT 0', $counter );
			}
		}

		if ( isset( $types['order_count'] ) ) {
			$alters[] = $wpdb->prepare( 'DROP COLUMN %i', 'order_count' );
		}

		if ( empty( $alters ) ) {
			return true;
		}

		$result = $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ', $table ) . implode( ', ', $alters ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- all ALTER clauses are prepared above.

		return false !== $result;
	}

	/**
	 * Replace the non-unique campaign_date key with a UNIQUE one, merging duplicates first.
	 *
	 * @param string $table Analytics table name.
	 * @return bool
	 */
	private static function fix_analytics_unique_key( $table ) {
		global $wpdb;

		$indexes = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'campaign_date' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input

		if ( ! empty( $indexes ) ) {
			$is_unique = isset( $indexes[0]->Non_unique ) && '0' === (string) $indexes[0]->Non_unique; // MySQL SHOW INDEX field name.
			if ( $is_unique ) {
				return true;
			}

			$dropped = $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX %i', $table, 'campaign_date' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- migration DDL, every name bound by %i
			if ( false === $dropped ) {
				return false;
			}
		}

		if ( ! self::merge_analytics_duplicates( $table ) ) {
			return false;
		}

		$added = $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD UNIQUE KEY %i (%i, %i)', $table, 'campaign_date', 'campaign_id', 'date' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- migration DDL, every name bound by %i

		return false !== $added;
	}

	/**
	 * Collapse duplicate (campaign_id, date) rows into the lowest id, summing the counters.
	 *
	 * @param string $table Analytics table name.
	 * @return bool
	 */
	private static function merge_analytics_duplicates( $table ) {
		global $wpdb;

		$duplicates = $wpdb->get_results( $wpdb->prepare( 'SELECT campaign_id, `date`, COUNT(*) AS total FROM %i GROUP BY campaign_id, `date` HAVING total > 1', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input

		if ( null === $duplicates ) {
			return false;
		}

		foreach ( $duplicates as $duplicate ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
				$wpdb->prepare(
					'SELECT id, add_to_cart_count, checkout_count, impression_count, rejection_count FROM %i WHERE campaign_id = %d AND `date` = %s ORDER BY id ASC',
					$table,
					$duplicate->campaign_id,
					$duplicate->date
				)
			);

			if ( count( (array) $rows ) < 2 ) {
				continue;
			}

			$primary = array_shift( $rows );
			$totals  = array(
				'add_to_cart_count' => (int) $primary->add_to_cart_count,
				'checkout_count'    => (int) $primary->checkout_count,
				'impression_count'  => (int) $primary->impression_count,
				'rejection_count'   => (int) $primary->rejection_count,
			);

			$ids_to_delete = array();
			foreach ( $rows as $row ) {
				$totals['add_to_cart_count'] += (int) $row->add_to_cart_count;
				$totals['checkout_count']    += (int) $row->checkout_count;
				$totals['impression_count']  += (int) $row->impression_count;
				$totals['rejection_count']   += (int) $row->rejection_count;
				$ids_to_delete[]              = (int) $row->id;
			}

			if ( false === $wpdb->update( $table, $totals, array( 'id' => (int) $primary->id ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
				return false;
			}

			$placeholders = implode( ',', array_fill( 0, count( $ids_to_delete ), '%d' ) );
			$delete_args  = array_merge( array( $table ), $ids_to_delete );
			$deleted      = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ($placeholders)", $delete_args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table, no user input
			if ( false === $deleted ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Migration to V3.1.0.
	 *
	 * Adds the Wow Bundle product link column. Nullable on purpose (UNIQUE permits many NULLs); the `product_type` term registers later at `init`, so it is not created here.
	 *
	 * @return bool
	 */
	public static function migrate_to_v3_1_0() {
		global $wpdb;

		$campaigns_table = $wpdb->prefix . 'revenue_campaigns';

		if ( ! self::add_missing_columns(
			$campaigns_table,
			array(
				'product_id' => 'bigint(20) unsigned DEFAULT NULL',
			)
		) ) {
			return false;
		}

		return self::add_missing_indexes(
			$campaigns_table,
			array(
				'product_id' => array( 'product_id' ),
			),
			true
		);
	}

	/**
	 * Migration to V3.1.1.
	 *
	 * One-off sweep for analytics rows whose campaign was deleted before `delete_campaign()` removed them; nothing else prunes them.
	 *
	 * @return bool
	 */
	public static function migrate_to_v3_1_1() {
		global $wpdb;

		$analytics_table = $wpdb->prefix . 'revenue_campaign_analytics';
		$campaigns_table = $wpdb->prefix . 'revenue_campaigns';

		$result = $wpdb->query( $wpdb->prepare( 'DELETE a FROM %i a LEFT JOIN %i c ON a.campaign_id = c.id WHERE c.id IS NULL', $analytics_table, $campaigns_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input

		return false !== $result;
	}

	/**
	 * Migration to V3.1.2.
	 *
	 * Repair pass: the 3.0.1 migration reported success even when its ALTERs failed, so this re-asserts the schema.
	 *
	 * @return bool
	 */
	public static function migrate_to_v3_1_2() {
		return self::ensure_analytics_schema();
	}

	/**
	 * Migration to V3.2.0.
	 *
	 * Schema cleanup: drops columns and indexes nothing reads, and indexes covered by a wider one.
	 *
	 * @return bool
	 */
	public static function migrate_to_v3_2_0() {
		global $wpdb;

		$campaigns_table = $wpdb->prefix . 'revenue_campaigns';
		$offer_table     = $wpdb->prefix . 'revenue_campaign_offer_items';

		// item_order and sort_order should match; heal any drifted row before dropping the loser.
		$has_item_order = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $offer_table, 'item_order' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
		if ( ! empty( $has_item_order ) ) {
			$synced = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET sort_order = item_order WHERE sort_order = 0 AND item_order <> 0', $offer_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			if ( false === $synced ) {
				return false;
			}
		}

		if ( ! self::drop_indexes( $offer_table, array( 'campaign_group', 'campaign_id' ) ) ) {
			return false;
		}
		if ( ! self::drop_columns( $offer_table, array( 'item_order', 'group_index' ) ) ) {
			return false;
		}

		if ( ! self::drop_indexes( $campaigns_table, array( 'campaign_author', 'campaign_priority' ) ) ) {
			return false;
		}

		return self::drop_columns(
			$campaigns_table,
			array( 'feature_flags', 'campaign_priority' )
		);
	}

	/**
	 * Delete v2 leftover options. Nothing has written these since v3.
	 *
	 * @return bool
	 */
	public static function migrate_to_v3_2_1() {
		// Preserved for legacy V2 compatibility.
		return true;
	}

	/**
	 * Delete v2 campaign meta that nothing in v3 reads.
	 *
	 * @return bool
	 */
	public static function migrate_to_v3_2_2() {
		// Preserved for legacy V2 compatibility.
		return true;
	}

	/**
	 * Extensions seed their own singleton campaigns on this hook.
	 *
	 * @return bool
	 */
	public static function migrate_to_v3_3_0() {
		do_action( 'revenue_migrate_v3_3_0' );

		foreach ( array( 'revenue_campaigns', 'revenue_campaign_data', 'revenue_campaigns_list' ) as $group ) {
			wp_cache_flush_group( $group );
		}

		return true;
	}

	/** Restore the legacy popup rejection counter on upgraded databases. */
	public static function migrate_to_v3_3_1() {
		return self::ensure_analytics_schema();
	}

	/**
	 * Repair pass for sites that already ran the old (pre-fix) 3.2.0/3.2.1 migrations.
	 *
	 * The old 3.2.0/3.2.1 migrations dropped `campaign_behavior` / `campaign_recommendation` and deleted `revenue_bundle_parent_product_id`, which legacy V2 code still expects.
	 *
	 * @return bool
	 */
	public static function migrate_to_v3_3_2() {
		global $wpdb;

		$campaigns_table = $wpdb->prefix . 'revenue_campaigns';

		if ( ! self::add_missing_columns(
			$campaigns_table,
			array(
				'campaign_behavior'       => "varchar(50) NOT NULL default 'cross_sell'",
				'campaign_recommendation' => "varchar(50) NOT NULL default 'manual'",
			)
		) ) {
			return false;
		}

		if ( ! get_option( 'revenue_bundle_parent_product_id', false ) ) {
			$existing_product_id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
				$wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1", '_sku', 'revenue_bundle_product' )
			);

			if ( $existing_product_id ) {
				update_option( 'revenue_bundle_parent_product_id', (int) $existing_product_id );
			}
		}

		return true;
	}

	/** Store trigger item_id as bigint and index it for the storefront trigger match. */
	public static function migrate_to_v3_3_3() {
		return self::ensure_v3_schema();
	}

	/** Swap analytics `date_campaign` for the covering `date_campaign_totals` so date range sums read the index only. */
	public static function migrate_to_v3_3_4() {
		return self::ensure_analytics_schema();
	}

	/**
	 * Reprice every Wow Bundle once.
	 *
	 * Under one shared offer, sibling variations whose stored discounts differ now count as one
	 * product instead of two, so a bundle saved that way had its stored price (what the cart charges)
	 * summed over both. Migrations run before `init`, where Action Scheduler does not take jobs yet.
	 *
	 * @return bool
	 */
	public static function migrate_to_v3_3_5() {
		$queue = array( \Revenue\Includes\Services\Wow_Bundle_Price_Sync::class, 'queue_resync_all' );

		if ( did_action( 'init' ) ) {
			call_user_func( $queue );
		} else {
			add_action( 'init', $queue, 20 );
		}

		return true;
	}

	/**
	 * Convert triggers.item_id from varchar to bigint. Re-runnable.
	 *
	 * A varchar compared with a number is cast per row and skips every index, and quoting
	 * the number instead misses rows like '0123'. Rows are cleaned first so the ALTER also
	 * passes in strict mode, keeping the id the old numeric comparison matched.
	 *
	 * @param string $table Triggers table name.
	 * @return bool
	 */
	private static function convert_trigger_item_id_to_int( $table ) {
		global $wpdb;

		$column = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'item_id' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
		if ( empty( $column['Type'] ) ) {
			return false;
		}
		if ( false !== stripos( $column['Type'], 'int' ) ) {
			return true;
		}

		$dirty    = $wpdb->get_results( $wpdb->prepare( 'SELECT trigger_id, item_id FROM %i WHERE item_id NOT REGEXP %s', $table, '^(0|[1-9][0-9]{0,18})$' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
		$by_value = array();
		foreach ( (array) $dirty as $row ) {
			// ' 123', '0123' and '123abc' compared equal to 123 before, so they keep it. '', 'abc' and '-5' become 0.
			$value = preg_match( '/^\s*\+?(\d+)/', (string) $row['item_id'], $m ) ? ltrim( $m[1], '0' ) : '';
			$value = ( '' === $value || strlen( $value ) > 19 ) ? '0' : $value;

			$by_value[ $value ][] = (int) $row['trigger_id'];
		}
		foreach ( $by_value as $value => $ids ) {
			foreach ( array_chunk( $ids, 500 ) as $chunk ) {
				$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$result       = $wpdb->query( $wpdb->prepare( "UPDATE %i SET item_id = %s WHERE trigger_id IN ({$placeholders})", array_merge( array( $table, (string) $value ), $chunk ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are %d only
				if ( false === $result ) {
					return false;
				}
			}
		}

		// Prefix lengths are not allowed on an integer key part, so those indexes go in the same ALTER.
		$prefix_indexes = $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Column_name = %s AND Sub_part IS NOT NULL', $table, 'item_id' ), 2 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
		$parts          = array();
		foreach ( array_unique( (array) $prefix_indexes ) as $index ) {
			$parts[] = $wpdb->prepare( 'DROP INDEX %i', (string) $index );
		}
		$parts[] = $wpdb->prepare( "MODIFY %i bigint(20) unsigned NOT NULL DEFAULT '0'", 'item_id' );

		return false !== $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ', $table ) . implode( ', ', $parts ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- all ALTER clauses are prepared above.
	}

	/**
	 * Drop columns that exist, in one ALTER. Missing ones are skipped, so this is re-runnable.
	 *
	 * @param string $table   Table name.
	 * @param array  $columns Column names.
	 * @return bool
	 */
	private static function drop_columns( $table, $columns ) {
		global $wpdb;

		$existing = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), 0 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
		$drops    = array();
		foreach ( $columns as $column ) {
			if ( in_array( $column, $existing, true ) ) {
				$drops[] = $wpdb->prepare( 'DROP COLUMN %i', $column );
			}
		}

		if ( empty( $drops ) ) {
			return true;
		}

		return false !== $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ', $table ) . implode( ', ', $drops ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- all ALTER clauses are prepared above.
	}

	/**
	 * Drop indexes that exist. Missing ones are skipped, so this is re-runnable.
	 *
	 * @param string $table   Table name.
	 * @param array  $indexes Index names.
	 * @return bool
	 */
	private static function drop_indexes( $table, $indexes ) {
		global $wpdb;

		foreach ( $indexes as $index ) {
			$found = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no user input
			if ( empty( $found ) ) {
				continue;
			}
			if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX %i', $table, $index ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- migration DDL, every name bound by %i
				return false;
			}
		}
		return true;
	}

	/**
	 * Create offer items table.
	 *
	 * @since 2.2.0
	 * @return bool Whether the required schema is complete.
	 */
	public static function create_offer_items_table() {
		global $wpdb;

		$sql = "CREATE TABLE {$wpdb->prefix}revenue_campaign_offer_items (
            `item_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            `campaign_id` bigint(20) unsigned NOT NULL,
            `item_type` varchar(50) NOT NULL default 'offer',
            `sort_order` smallint(5) unsigned NOT NULL default '0',
            `product_id` bigint(20) unsigned NOT NULL default '0',
            `variation_id` bigint(20) unsigned NOT NULL default '0',
            `quantity` smallint(5) unsigned NOT NULL default '1',
            `discount_type` varchar(50) DEFAULT NULL,
            `discount_value` decimal(20,6) DEFAULT NULL,
            `is_required` tinyint(1) NOT NULL default '0',
            `item_data` longtext DEFAULT NULL,
            `extra_data` longtext DEFAULT NULL,
            PRIMARY KEY  (item_id),
            KEY product_id (product_id),
            KEY variation_id (variation_id),
            KEY campaign_product (campaign_id, product_id),
            KEY type_campaign (item_type, campaign_id)
        ) {$wpdb->get_charset_collate()};";

		dbDelta( $sql );
		if ( ! empty( dbDelta( $sql, false ) ) ) {
			return false;
		}

		return self::ensure_v3_schema();
	}
}
