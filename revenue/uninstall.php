<?php
/**
 * Revenue Uninstall
 *
 * Fired when the plugin is uninstalled.
 *
 * @package Revenue
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/durbin/class-option-lock.php';
require_once __DIR__ . '/includes/durbin/class-state.php';
require_once __DIR__ . '/includes/class-review-popup.php';

/**
 * Determine whether this site has enabled cleanup on uninstall.
 *
 * @return bool
 */
function revenue_should_cleanup_on_uninstall() {
	$settings = get_option( 'revenue_settings', array() );

	if ( ! is_array( $settings ) ) {
		return false;
	}

	$settings = wp_parse_args(
		$settings,
		array(
			'delete_data_on_uninstall' => 'no',
		)
	);

	return 'yes' === $settings['delete_data_on_uninstall'];
}

/**
 * Remove the AI tools access level, activity and app connections.
 *
 * Runs whatever the cleanup setting says: a later reinstall must start with
 * the tools off and no app still holding a token.
 *
 * @return void
 */
function revenue_remove_ai_tools_data() {
	delete_option( 'revenue_mcp_settings' );
	delete_option( 'revenue_mcp_activity' );
	delete_option( 'revenue_mcp_oauth_clients' );
	delete_option( 'revenue_mcp_oauth_grants' );
	// Reject pending authorization codes even when transients live in an external object cache.
	delete_option( 'revenue_mcp_oauth_code_generation' );
}

/**
 * Cleanup plugin data for the current blog.
 *
 * @return bool True if cleanup ran.
 */
function revenue_cleanup_current_blog() {
	revenue_remove_ai_tools_data();
	\Revenue\Includes\Durbin\State::uninstall( 'revenue' );
	\Revenue\Includes\Review_Popup::uninstall();
	delete_option( 'revenue_onboarding_complete' );

	if ( ! revenue_should_cleanup_on_uninstall() ) {
		return false;
	}

	global $wpdb;

	// Core plugin options.
	delete_option( 'revenue_db_version' );
	delete_option( 'revenue_settings' );
	delete_option( 'revenue_legacy_editor_settings' );
	delete_option( 'revenue_installed_time' );
	delete_option( 'revenue_pro_installed_time' );
	delete_option( 'revenue_wow_bundle_term_ready' );
	delete_option( 'revenue_wow_mix_match_term_ready' );

	// v2 leftovers, no longer written by any build.
	delete_option( '_revenue_campaign_index_map' );
	delete_option( 'revenue_bundle_parent_product_id' );

	// Drop custom database tables.
	$tables = array(
		'revenue_campaigns',
		'revenue_campaign_meta',
		'revenue_campaign_triggers',
		'revenue_campaign_analytics',
		'revenue_campaign_offer_items',
	);

	foreach ( $tables as $table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall drops own tables
	}

	// Remove any cached transients created by the plugin (direct DB to support wildcard).
	$patterns = array(
		'_transient_revenue_%',
		'_transient_timeout_revenue_%',
		'_site_transient_revenue_%',
		'_site_transient_timeout_revenue_%',
	);

	foreach ( $patterns as $pattern ) {
		$like = $wpdb->esc_like( rtrim( $pattern, '%' ) ) . '%';
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- wildcard transient cleanup on uninstall has no WP API, nothing to cache
			$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like )
		);
	}

	// Clear scheduled events that belong to this plugin (best-effort).
	$crons = _get_cron_array();
	if ( is_array( $crons ) ) {
		foreach ( $crons as $timestamp => $hooks ) {
			if ( ! is_array( $hooks ) ) {
				continue;
			}
			foreach ( $hooks as $hook => $events ) {
				if ( 0 !== strpos( (string) $hook, 'revenue_' ) ) {
					continue;
				}
				wp_unschedule_hook( $hook );
			}
		}
	}

	return true;
}

/**
 * Run the uninstall cleanup for the whole install.
 *
 * @return void
 */
function revenue_run_uninstall() {
	$did_any_cleanup = false;

	if ( is_multisite() && function_exists( 'get_sites' ) ) {
		$offset = 0;
		do {
			$sites = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $offset ) );
			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				try {
					$did_any_cleanup = revenue_cleanup_current_blog() || $did_any_cleanup;
				} finally {
					restore_current_blog();
				}
			}
			$site_count = count( $sites );
			$offset    += $site_count;
		} while ( 100 === $site_count );

		delete_site_option( 'revenue_review_activated_at' );

		// If we cleaned any site, also remove network-level transients for the same prefix.
		if ( $did_any_cleanup ) {
			global $wpdb;
			if ( ! empty( $wpdb->sitemeta ) ) {
				$site_patterns = array(
					'_site_transient_revenue_%',
					'_site_transient_timeout_revenue_%',
				);

				foreach ( $site_patterns as $pattern ) {
					$like = $wpdb->esc_like( rtrim( $pattern, '%' ) ) . '%';
					$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- wildcard site transient cleanup on uninstall has no WP API, nothing to cache
						$wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $like )
					);
				}
			}
		}
	} else {
		$did_any_cleanup = revenue_cleanup_current_blog();
	}
}

revenue_run_uninstall();
