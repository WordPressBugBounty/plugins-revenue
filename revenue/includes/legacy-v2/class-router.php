<?php
/**
 * Authoritative Router and Classifier for Legacy V2 Campaigns vs Native V3 Campaigns.
 *
 * @package Revenue\Includes\Legacy_V2
 */

namespace Revenue\Includes\Legacy_V2;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Select a runtime from each campaign's stored data version.
 *
 * This is a record-format distinction, not an installation cohort: an older
 * site can create V3 campaigns, and its existing V2 records use the V2 runtime.
 * This router does not grant or revoke features based on site installation time.
 */
class Legacy_V2_Router {

	/**
	 * Cache for campaign versions.
	 *
	 * @var array
	 */
	private static $version_cache = array();

	/**
	 * Get runtime string for a campaign record or ID.
	 *
	 * @param int|array|object $campaign Campaign ID or row data.
	 * @return string 'v2'|'v3'|'unknown'
	 */
	public static function get_runtime_for_campaign( $campaign ) {
		$version = self::get_campaign_version( $campaign );
		if ( false === $version ) {
			return 'unknown';
		}

		// Empty/NULL version string represents legacy V2
		if ( '' === (string) $version ) {
			return 'v2';
		}

		// Malformed non-numeric versions (e.g. 'beta', 'unknown', 'legacy') fail safe as unknown
		if ( ! preg_match( '/^[0-9]+(?:\.[0-9]+){0,2}$/', $version ) ) {
			return 'unknown';
		}

		if ( version_compare( $version, '3.0.0', '<' ) ) {
			return 'v2';
		}

		return version_compare( $version, '4.0.0', '<' ) ? 'v3' : 'unknown';
	}

	/**
	 * Get runtime string for a campaign ID.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return string 'v2'|'v3'|'unknown'
	 */
	public static function get_runtime_for_campaign_id( $campaign_id ) {
		return self::get_runtime_for_campaign( $campaign_id );
	}

	/**
	 * Check if a campaign record or ID is a Legacy V2 campaign.
	 *
	 * Rule: empty campaign_version or campaign_version < '3.0.0'
	 *
	 * @param int|array|object $campaign Campaign ID or row data.
	 * @return bool
	 */
	public static function is_legacy_campaign( $campaign ) {
		return 'v2' === self::get_runtime_for_campaign( $campaign );
	}

	/**
	 * Check if a campaign ID is a Legacy V2 campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool
	 */
	public static function is_legacy_campaign_id( $campaign_id ) {
		return self::is_legacy_campaign( $campaign_id );
	}

	/**
	 * SQL form of is_legacy_campaign(): empty version or a numeric major below 3.
	 *
	 * @param string $column Version column, e.g. 'c.campaign_version'.
	 * @return string
	 */
	public static function legacy_version_sql( $column = 'campaign_version' ) {
		if ( ! preg_match( '/^[a-zA-Z_][a-zA-Z0-9_]*(?:\.[a-zA-Z_][a-zA-Z0-9_]*)?$/', $column ) ) { throw new \InvalidArgumentException( 'Invalid version column.' ); }
		return "( {$column} IS NULL OR LENGTH({$column}) = 0 OR ( {$column} REGEXP '^[0-9]+([.][0-9]+){0,2}$' AND CAST(SUBSTRING_INDEX({$column}, '.', 1) AS UNSIGNED) < 3 ) )";
	}

	/**
	 * Number of Legacy V2 campaign rows.
	 *
	 * @return int
	 */
	public static function count_legacy_campaigns() {
		global $wpdb;
		$table = $wpdb->prefix . 'revenue_campaigns';

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . self::legacy_version_sql(), $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table, static version SQL fragment, no user input
	}

	/**
	 * Check if a campaign record or ID is a Native V3 campaign.
	 *
	 * @param int|array|object $campaign Campaign ID or row data.
	 * @return bool
	 */
	public static function is_native_v3_campaign( $campaign ) {
		return 'v3' === self::get_runtime_for_campaign( $campaign );
	}

	/**
	 * Check if a campaign ID is a Native V3 campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool
	 */
	public static function is_native_v3_campaign_id( $campaign_id ) {
		return self::is_native_v3_campaign( $campaign_id );
	}

	/**
	 * Extract or query the raw campaign_version field for a campaign.
	 *
	 * @param int|array|object $campaign Campaign ID or row data.
	 * @return string|false Version string or false if not found.
	 */
	public static function get_campaign_version( $campaign ) {
		if ( is_array( $campaign ) ) {
			if ( array_key_exists( 'campaign_version', $campaign ) ) {
				return null === $campaign['campaign_version'] ? '' : (string) $campaign['campaign_version'];
			}
			if ( isset( $campaign['id'] ) || isset( $campaign['campaign_id'] ) ) {
				$id = isset( $campaign['id'] ) ? $campaign['id'] : $campaign['campaign_id'];
				return self::get_campaign_version_by_id( (int) $id );
			}
		}

		if ( is_object( $campaign ) ) {
			if ( property_exists( $campaign, 'campaign_version' ) ) {
				return null === $campaign->campaign_version ? '' : (string) $campaign->campaign_version;
			}
			if ( isset( $campaign->id ) || isset( $campaign->campaign_id ) ) {
				$id = isset( $campaign->id ) ? $campaign->id : $campaign->campaign_id;
				return self::get_campaign_version_by_id( (int) $id );
			}
		}

		if ( is_numeric( $campaign ) && (int) $campaign > 0 ) {
			return self::get_campaign_version_by_id( (int) $campaign );
		}

		return false;
	}

	/**
	 * Get raw campaign_version by campaign ID from DB or cache.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return string|false
	 */
	public static function get_campaign_version_by_id( $campaign_id ) {
		$campaign_id = (int) $campaign_id;
		if ( $campaign_id <= 0 ) {
			return false;
		}

		if ( isset( self::$version_cache[ $campaign_id ] ) ) {
			return self::$version_cache[ $campaign_id ];
		}

		global $wpdb;
		$table = $wpdb->prefix . 'revenue_campaigns';
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, table name is $wpdb->prefix based
			$wpdb->prepare( 'SELECT campaign_version FROM %i WHERE id = %d', $table, $campaign_id )
		);

		// get_var() returns null for both a missing row and a NULL/empty version.
		// Fetch the row so existing V2 campaigns remain distinguishable.
		if ( null === $row ) {
			return false;
		}

		$version_str                         = null === $row->campaign_version ? '' : (string) $row->campaign_version;
		self::$version_cache[ $campaign_id ] = $version_str;

		return $version_str;
	}

	/**
	 * Load campaign_version for many campaigns in one query and warm the cache.
	 *
	 * @param int[] $campaign_ids Campaign IDs.
	 */
	public static function prime_campaign_versions( array $campaign_ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $campaign_ids ) ) ) );
		$ids = array_values( array_diff( $ids, array_keys( self::$version_cache ) ) );
		if ( empty( $ids ) ) {
			return;
		}

		global $wpdb;
		$table        = $wpdb->prefix . 'revenue_campaigns';
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table
			$wpdb->prepare( "SELECT id, campaign_version FROM %i WHERE id IN ({$placeholders})", array_merge( array( $table ), $ids ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders are %d only
		);

		foreach ( (array) $rows as $row ) {
			self::$version_cache[ (int) $row->id ] = null === $row->campaign_version ? '' : (string) $row->campaign_version;
		}
	}

	/**
	 * Determine runtime string for a cart item array.
	 *
	 * @param array $cart_item WooCommerce cart item array.
	 * @return string 'v2'|'v3'|'unknown'
	 */
	public static function get_cart_item_runtime( $cart_item ) {
		if ( ! is_array( $cart_item ) ) {
			return 'unknown';
		}

		if ( isset( $cart_item['_revenue_runtime'] ) ) {
			$rt = (string) $cart_item['_revenue_runtime'];
			if ( 'v2' === $rt || 'v3' === $rt ) {
				return $rt;
			}
		}

		// Fallback check for pre-upgrade cart sessions using legacy keys
		$campaign_id = 0;
		if ( ! empty( $cart_item['revx_campaign_id'] ) ) {
			$campaign_id = (int) $cart_item['revx_campaign_id'];
		} elseif ( ! empty( $cart_item['revenue_campaign_id'] ) ) {
			$campaign_id = (int) $cart_item['revenue_campaign_id'];
		} elseif ( ! empty( $cart_item['_revenue_campaign_id'] ) ) {
			$campaign_id = (int) $cart_item['_revenue_campaign_id'];
		}

		if ( $campaign_id > 0 ) {
			return self::get_runtime_for_campaign_id( $campaign_id );
		}

		return 'unknown';
	}

	/**
	 * Determine if a cart item belongs to a Legacy V2 campaign.
	 *
	 * @param array $cart_item WooCommerce cart item array.
	 * @return bool
	 */
	public static function is_legacy_cart_item( $cart_item ) {
		return 'v2' === self::get_cart_item_runtime( $cart_item );
	}

	/**
	 * Determine if a cart item belongs to a Native V3 campaign.
	 *
	 * @param array $cart_item WooCommerce cart item array.
	 * @return bool
	 */
	public static function is_native_v3_cart_item( $cart_item ) {
		return 'v3' === self::get_cart_item_runtime( $cart_item );
	}

	/**
	 * Get runtime for an order line item object or meta array.
	 *
	 * @param \WC_Order_Item_Product|array $item Order item object or meta array.
	 * @return string 'v2'|'v3'|'unknown'
	 */
	public static function get_order_item_runtime( $item ) {
		if ( is_object( $item ) && method_exists( $item, 'get_meta' ) ) {
			// 1. _revenue_runtime meta exists
			$runtime = $item->get_meta( '_revenue_runtime' );
			if ( 'v2' === $runtime || 'v3' === $runtime ) {
				return $runtime;
			}

			// 2. _revenue_campaign_id meta exists
			$campaign_id = $item->get_meta( '_revenue_campaign_id' );

			// 3. Historical revx_campaign_id or order item meta exists
			if ( empty( $campaign_id ) ) {
				$campaign_id = $item->get_meta( '_revx_campaign_id' );
			}
			if ( empty( $campaign_id ) ) {
				$campaign_id = $item->get_meta( 'revx_campaign_id' );
			}
			if ( empty( $campaign_id ) ) {
				$campaign_id = $item->get_meta( 'revenue_campaign_id' );
			}
			if ( empty( $campaign_id ) ) {
				$campaign_id = $item->get_meta( '_revx_campaign_next_id' );
			}

			if ( ! empty( $campaign_id ) ) {
				return self::get_runtime_for_campaign_id( (int) $campaign_id );
			}
		} elseif ( is_array( $item ) ) {
			if ( isset( $item['_revenue_runtime'] ) ) {
				$rt = (string) $item['_revenue_runtime'];
				if ( 'v2' === $rt || 'v3' === $rt ) {
					return $rt;
				}
			}
			$campaign_id = $item['_revenue_campaign_id'] ?? $item['_revx_campaign_id'] ?? $item['revx_campaign_id'] ?? $item['revenue_campaign_id'] ?? $item['_revx_campaign_next_id'] ?? 0;
			if ( $campaign_id ) {
				return self::get_runtime_for_campaign_id( (int) $campaign_id );
			}
		}

		// 4. Otherwise -> unknown (never treat unknown old orders as V3)
		return 'unknown';
	}

	/**
	 * Determine if an order line item belongs to a Legacy V2 campaign.
	 *
	 * @param mixed $item Order line item object or meta array.
	 * @return bool
	 */
	public static function is_legacy_order_item( $item ) {
		return 'v2' === self::get_order_item_runtime( $item );
	}

	/**
	 * Determine if an order line item belongs to a Native V3 campaign.
	 *
	 * @param mixed $item Order line item object or meta array.
	 * @return bool
	 */
	public static function is_native_v3_order_item( $item ) {
		return 'v3' === self::get_order_item_runtime( $item );
	}

	/**
	 * Check if a coupon is a Legacy V2 campaign coupon.
	 *
	 * @param mixed $coupon Coupon object, ID, or code.
	 * @return bool
	 */
	public static function is_legacy_coupon( $coupon ) {
		$coupon_id   = 0;
		$coupon_code = '';

		if ( is_object( $coupon ) && method_exists( $coupon, 'get_id' ) ) {
			$coupon_id   = $coupon->get_id();
			$coupon_code = method_exists( $coupon, 'get_code' ) ? (string) $coupon->get_code() : '';
		} elseif ( is_numeric( $coupon ) ) {
			$coupon_id = (int) $coupon;
		} elseif ( is_string( $coupon ) ) {
			$coupon_code = $coupon;
			if ( function_exists( 'wc_get_coupon_id_by_code' ) ) {
				$coupon_id = wc_get_coupon_id_by_code( $coupon_code );
			}
		}

		if ( $coupon_id > 0 ) {
			$runtime = get_post_meta( $coupon_id, '_revenue_runtime', true );
			if ( 'v2' === $runtime ) {
				return true;
			}
			if ( 'v3' === $runtime ) {
				return false;
			}

			$campaign_id = get_post_meta( $coupon_id, '_revenue_campaign_id', true );
			if ( empty( $campaign_id ) ) {
				$campaign_id = get_post_meta( $coupon_id, '_revx_next_order_campaign_id', true );
			}
			if ( empty( $campaign_id ) ) {
				$campaign_id = get_post_meta( $coupon_id, '_revx_campaign_id', true );
			}
			if ( empty( $campaign_id ) ) {
				$campaign_id = get_post_meta( $coupon_id, '_revx_next_order_coupon_campaign_id', true );
			}

			if ( $campaign_id ) {
				return self::is_legacy_campaign_id( (int) $campaign_id );
			}
		}

		$campaign_id = self::get_next_order_campaign_id_for_coupon( $coupon_id );
		if ( $campaign_id ) {
			return self::is_legacy_campaign_id( $campaign_id );
		}
		return $coupon_id > 0 && 'v2' === self::get_selected_coupon_runtime( $coupon_id );
	}

	/**
	 * Check if a coupon is a Native V3 campaign coupon.
	 *
	 * @param mixed $coupon Coupon object, ID, or code.
	 * @return bool
	 */
	public static function is_native_v3_coupon( $coupon ) {
		$coupon_id   = 0;
		$coupon_code = '';

		if ( is_object( $coupon ) && method_exists( $coupon, 'get_id' ) ) {
			$coupon_id   = $coupon->get_id();
			$coupon_code = method_exists( $coupon, 'get_code' ) ? (string) $coupon->get_code() : '';
		} elseif ( is_numeric( $coupon ) ) {
			$coupon_id = (int) $coupon;
		} elseif ( is_string( $coupon ) ) {
			$coupon_code = $coupon;
			if ( function_exists( 'wc_get_coupon_id_by_code' ) ) {
				$coupon_id = wc_get_coupon_id_by_code( $coupon_code );
			}
		}

		if ( $coupon_id > 0 ) {
			$runtime = get_post_meta( $coupon_id, '_revenue_runtime', true );
			if ( 'v3' === $runtime ) {
				return true;
			}
			if ( 'v2' === $runtime ) {
				return false;
			}

			$campaign_id = get_post_meta( $coupon_id, '_revenue_campaign_id', true );
			if ( empty( $campaign_id ) ) {
				$campaign_id = get_post_meta( $coupon_id, '_revx_next_order_campaign_id', true );
			}
			if ( empty( $campaign_id ) ) {
				$campaign_id = get_post_meta( $coupon_id, '_revx_campaign_id', true );
			}

			if ( $campaign_id ) {
				return self::is_native_v3_campaign_id( (int) $campaign_id );
			}
		}

		$campaign_id = self::get_next_order_campaign_id_for_coupon( $coupon_id );
		if ( $campaign_id ) {
			return self::is_native_v3_campaign_id( $campaign_id );
		}
		return $coupon_id > 0 && 'v3' === self::get_selected_coupon_runtime( $coupon_id );
	}

	/**
	 * Resolve the campaign chosen for a merchant coupon in V2/V3 customer storage.
	 *
	 * Both runtimes store the coupon ID and a coupon-specific campaign ID in
	 * user meta, or in the WooCommerce session for guests.
	 *
	 * @param int $coupon_id WooCommerce coupon ID.
	 * @return int Campaign ID, or zero when no customer mapping exists.
	 */
	private static function get_next_order_campaign_id_for_coupon( $coupon_id ) {
		$coupon_id = (int) $coupon_id;
		if ( $coupon_id <= 0 ) {
			return 0;
		}

		$user_id = get_current_user_id();
		if ( $user_id ) {
			$stored_coupon_id = (int) get_user_meta( $user_id, '_revx_next_order_coupon_id', true );
			if ( $stored_coupon_id !== $coupon_id ) {
				return 0;
			}
			return (int) get_user_meta( $user_id, '_revx_next_order_campaign_id_' . $coupon_id, true );
		}

		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return 0;
		}
		$stored_coupon_id = (int) WC()->session->get( '_revx_next_order_coupon_id' );
		if ( $stored_coupon_id !== $coupon_id ) {
			return 0;
		}
		return (int) WC()->session->get( '_revx_next_order_campaign_id_' . $coupon_id );
	}

	/**
	 * Find the active campaign that selected this coupon, even before a
	 * customer has earned it. Shared selections are ambiguous without customer
	 * metadata and must not be assigned to either runtime.
	 *
	 * @param int $coupon_id Coupon ID.
	 * @return string 'v2', 'v3', or 'unknown'.
	 */
	private static function get_selected_coupon_runtime( $coupon_id ) {
		static $cache = array();
		if ( isset( $cache[ $coupon_id ] ) ) {
			return $cache[ $coupon_id ];
		}

		global $wpdb;
		$table = $wpdb->prefix . 'revenue_campaigns';
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, table name is $wpdb->prefix based
			$wpdb->prepare(
				'SELECT id, campaign_version, campaign_settings FROM %i WHERE campaign_type = %s AND campaign_status = %s',
				$table,
				'next_order_coupon',
				'publish'
			),
			ARRAY_A
		);
		$owner = 'unknown';
		foreach ( (array) $rows as $row ) {
			$meta          = Legacy_V2_Repository::get_campaign_meta( (int) $row['id'] );
			$row_settings  = is_string( $row['campaign_settings'] ?? null ) ? json_decode( $row['campaign_settings'], true ) : ( $row['campaign_settings'] ?? array() );
			$settings      = is_array( $row_settings ) ? $row_settings : array();
			$meta_settings = is_array( $meta['campaign_settings'] ?? null ) ? $meta['campaign_settings'] : array();
			$legacy        = is_array( $meta['revx_next_order_coupon'] ?? null ) ? $meta['revx_next_order_coupon'] : array();
			$selected      = (int) ( $settings['selected_coupon'] ?? $meta_settings['selected_coupon'] ?? $legacy['choose_next_order_coupon'] ?? 0 );
			if ( $selected !== (int) $coupon_id ) {
				continue;
			}
			$runtime = self::get_runtime_for_campaign( $row );
			if ( 'unknown' === $runtime ) {
				continue;
			}
			if ( 'unknown' !== $owner && $owner !== $runtime ) {
				$owner = 'unknown';
				break;
			}
			$owner = $runtime;
		}
		$cache[ $coupon_id ] = $owner;
		return $owner;
	}

	/**
	 * Check if an order is a Legacy V2 order.
	 *
	 * @param mixed $order Order object or ID.
	 * @return bool
	 */
	public static function is_legacy_order( $order ) {
		$order_obj = is_numeric( $order ) && function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order ) : $order;
		if ( ! is_object( $order_obj ) || ! method_exists( $order_obj, 'get_items' ) ) {
			return false;
		}

		if ( method_exists( $order_obj, 'get_meta' ) ) {
			$runtime = $order_obj->get_meta( '_revenue_runtime' );
			if ( 'v2' === $runtime ) {
				return true;
			}
		}

		foreach ( $order_obj->get_items() as $item ) {
			if ( self::is_legacy_order_item( $item ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if an order is a Native V3 order.
	 *
	 * @param mixed $order Order object or ID.
	 * @return bool
	 */
	public static function is_native_v3_order( $order ) {
		$order_obj = is_numeric( $order ) && function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order ) : $order;
		if ( ! is_object( $order_obj ) || ! method_exists( $order_obj, 'get_items' ) ) {
			return false;
		}

		if ( method_exists( $order_obj, 'get_meta' ) ) {
			$runtime = $order_obj->get_meta( '_revenue_runtime' );
			if ( 'v3' === $runtime ) {
				return true;
			}
			if ( 'v2' === $runtime ) {
				return false;
			}
		}

		foreach ( $order_obj->get_items() as $item ) {
			if ( self::is_native_v3_order_item( $item ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Filter list of campaign IDs to return only Legacy V2 campaign IDs.
	 *
	 * @param array $ids List of campaign IDs.
	 * @return array Legacy V2 campaign IDs.
	 */
	public static function filter_legacy_campaign_ids( array $ids ) {
		return array_values( array_filter( array_map( 'intval', $ids ), array( __CLASS__, 'is_legacy_campaign_id' ) ) );
	}

	/**
	 * Filter list of campaign IDs to return only Native V3 campaign IDs.
	 *
	 * @param array $ids List of campaign IDs.
	 * @return array Native V3 campaign IDs.
	 */
	public static function filter_native_v3_campaign_ids( array $ids ) {
		return array_values( array_filter( array_map( 'intval', $ids ), array( __CLASS__, 'is_native_v3_campaign_id' ) ) );
	}

	/**
	 * Check if the current request or cart contains active legacy campaigns.
	 *
	 * @return bool
	 */
	public static function request_has_legacy_campaigns() {
		return self::cart_has_legacy_items();
	}

	/**
	 * Check if a cart contains any legacy V2 cart items.
	 *
	 * @param mixed $cart WC_Cart instance or null.
	 * @return bool
	 */
	public static function cart_has_legacy_items( $cart = null ) {
		$target_cart = $cart;
		if ( ! $target_cart && function_exists( 'WC' ) && WC() && WC()->cart ) {
			$target_cart = WC()->cart;
		}

		if ( $target_cart && method_exists( $target_cart, 'get_cart' ) ) {
			foreach ( $target_cart->get_cart() as $cart_item ) {
				if ( self::is_legacy_cart_item( $cart_item ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Reset in-memory version cache.
	 */
	public static function reset_cache() {
		self::$version_cache = array();
	}
}
