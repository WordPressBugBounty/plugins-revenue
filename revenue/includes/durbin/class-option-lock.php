<?php
/**
 * Per-site consent shared by all Durbin copies.
 *
 * @package Durbin
 */

namespace Revenue\Includes\Durbin;

defined( 'ABSPATH' ) || exit;

/** Serialize option writes across tabs and compatible WPXPO plugins. */
final class Option_Lock {
	/**
	 * Run a local mutation with fresh option caches. Never hold this lock during HTTP.
	 *
	 * @param string   $option Option name.
	 * @param callable $callback Local write.
	 */
	public static function run( $option, callable $callback ) {
		global $wpdb;
		// Derive the same connection-scoped lock in every host, including multisite.
		$lock = hash( 'sha256', DB_NAME . '|' . $wpdb->options . '|' . $option );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory locks must use the current database connection.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $lock ) ) ) {
			return new \WP_Error( 'durbin_busy', __( 'Another choice is being saved. Please retry.', 'revenue' ), array( 'status' => 503 ) );
		}
		try {
			// A request may have loaded alloptions before another copy committed.
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( $option, 'options' );
			return $callback();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release even on a rejected write.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}
}
