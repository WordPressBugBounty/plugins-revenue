<?php
/**
 * Per-user DataViews view preferences: visible columns, rows per page, sort and density.
 *
 * Stored in user meta, not localStorage, which is scoped to the browser rather than the WordPress user.
 *
 * @package Revenue
 * @since 3.0.0
 */

namespace Revenue\Includes\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Per-user DataViews view preferences.
 */
class View_Preferences {

	/**
	 * User meta key holding every view's preferences, keyed by view id.
	 *
	 * @var string
	 */
	const META_KEY = 'revx_dataview_preferences';

	/**
	 * View ids we accept. Anything else is rejected so a stray request cannot grow
	 * this meta row without bound.
	 *
	 * @var array
	 */
	const ALLOWED_VIEWS = array( 'campaign_list' );

	/**
	 * Rows-per-page values a client may store.
	 *
	 * A superset of what the UI offers. `sanitize()` drops anything else, so add a size here when a
	 * screen starts offering it.
	 *
	 * @var array
	 */
	const ALLOWED_PER_PAGE = array( 10, 20, 50, 100 );

	/**
	 * Most columns a single view may store.
	 *
	 * @var int
	 */
	const MAX_FIELDS = 50;

	/**
	 * Densities a client may store.
	 *
	 * @var array
	 */
	const ALLOWED_DENSITY = array( 'compact', 'balanced', 'comfortable' );

	/**
	 * Read every stored view preference for a user.
	 *
	 * @param int $user_id User id. Defaults to the current user.
	 * @return array Map of view id => preferences. Empty when nothing is stored.
	 */
	public static function get_all( $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();

		if ( ! $user_id ) {
			return array();
		}

		$stored = get_user_meta( $user_id, self::META_KEY, true );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Read one view's preferences.
	 *
	 * @param string $view_id View id.
	 * @param int    $user_id User id. Defaults to the current user.
	 * @return array Preferences, or an empty array when nothing is stored.
	 */
	public static function get( $view_id, $user_id = 0 ) {
		$all = self::get_all( $user_id );

		return isset( $all[ $view_id ] ) && is_array( $all[ $view_id ] ) ? $all[ $view_id ] : array();
	}

	/**
	 * Store one view's preferences, replacing whatever was there.
	 *
	 * @param string $view_id     View id.
	 * @param array  $preferences Raw preferences from the client.
	 * @param int    $user_id     User id. Defaults to the current user.
	 * @return array|false The sanitized preferences that were stored, or false when the
	 *                     view id is unknown or there is no user to store them against.
	 */
	public static function save( $view_id, $preferences, $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();

		if ( ! $user_id || ! in_array( $view_id, self::ALLOWED_VIEWS, true ) ) {
			return false;
		}

		$sanitized = self::sanitize( $preferences );

		$all             = self::get_all( $user_id );
		$all[ $view_id ] = $sanitized;

		update_user_meta( $user_id, self::META_KEY, $all );

		return $sanitized;
	}

	/**
	 * Reduce arbitrary client input to the keys we recognise.
	 *
	 * Unknown keys are dropped rather than stored, so this meta row can only ever hold
	 * the shape below.
	 *
	 * @param mixed $preferences Raw preferences.
	 * @return array Sanitized preferences.
	 */
	public static function sanitize( $preferences ) {
		if ( ! is_array( $preferences ) ) {
			return array();
		}

		$clean = array();

		if ( isset( $preferences['fields'] ) && is_array( $preferences['fields'] ) ) {
			$fields = array_slice( $preferences['fields'], 0, self::MAX_FIELDS );
			$fields = array_map( 'sanitize_key', array_filter( $fields, 'is_string' ) );

			$clean['fields'] = array_values( array_filter( $fields ) );
		}

		if ( isset( $preferences['perPage'] ) ) {
			$per_page = (int) $preferences['perPage'];

			if ( in_array( $per_page, self::ALLOWED_PER_PAGE, true ) ) {
				$clean['perPage'] = $per_page;
			}
		}

		if ( isset( $preferences['sort'] ) && is_array( $preferences['sort'] ) ) {
			$sort = array();

			if ( ! empty( $preferences['sort']['field'] ) && is_string( $preferences['sort']['field'] ) ) {
				$sort['field'] = sanitize_key( $preferences['sort']['field'] );
			}

			if ( ! empty( $preferences['sort']['direction'] ) ) {
				$direction = strtolower( (string) $preferences['sort']['direction'] );

				if ( in_array( $direction, array( 'asc', 'desc' ), true ) ) {
					$sort['direction'] = $direction;
				}
			}

			if ( $sort ) {
				$clean['sort'] = $sort;
			}
		}

		if ( isset( $preferences['density'] ) && is_string( $preferences['density'] ) ) {
			$density = strtolower( $preferences['density'] );

			if ( in_array( $density, self::ALLOWED_DENSITY, true ) ) {
				$clean['density'] = $density;
			}
		}

		return $clean;
	}
}
