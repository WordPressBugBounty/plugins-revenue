<?php
/**
 * Local, per-store review prompt eligibility and preferences.
 *
 * @package Revenue
 */

namespace Revenue\Includes;

use Revenue\Includes\Durbin\Option_Lock;

defined( 'ABSPATH' ) || exit;

/** Local eligibility and site-wide review preferences. */
final class Review_Popup {
	private const ACTIVATED = 'revenue_review_activated_at';
	private const SNOOZED   = 'revenue_review_snoozed_until';
	private const DISMISSED = 'revenue_review_dismissed';
	private const MINIMUM   = 10;

	/**
	 * Only explicit activation starts a fresh clock. Preserve existing opt-outs.
	 *
	 * @param bool $network_wide Whether the plugin was activated for the network.
	 */
	public static function activate( $network_wide = false ) {
		if ( $network_wide ) {
			update_site_option( self::ACTIVATED, time() );
		} else {
			update_option( self::ACTIVATED, time(), true );
		}
	}

	/** Existing installs get one baseline on first load after updating. */
	public static function initialize() {
		if ( false !== get_option( self::ACTIVATED ) ) {
			return;
		}
		$start = time();
		if ( is_multisite() ) {
			$network_start = (int) get_site_option( self::ACTIVATED );
			if ( ! $network_start && isset( get_site_option( 'active_sitewide_plugins', array() )[ plugin_basename( REVENUE_FILE ) ] ) ) {
				// Upgrades do not fire activation hooks. Share the first upgrade baseline.
				add_site_option( self::ACTIVATED, $start );
				$network_start = (int) get_site_option( self::ACTIVATED );
			}
			if ( $network_start ) {
				// A dormant site's first request can be weeks after network activation.
				$site  = get_site();
				$start = max( $network_start, (int) strtotime( $site->registered . ' UTC' ) );
			}
		}
		add_option( self::ACTIVATED, $start, '', true );
	}

	/** Check both store report access and the dashboard nonce. */
	public static function can_access( \WP_REST_Request $request ) {
		return revenue()->is_user_allowed_to_revenue_analytics()
			&& revenue()->is_user_allowed_to_revenue_dashboard()
			&& wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ) ?? '', 'wp_rest' );
	}

	/** WordPress REST cookie authentication checks the dashboard nonce. */
	public static function register_routes() {
		register_rest_route(
			'revenue/v1',
			'/review-popup',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => array( self::class, 'can_access' ),
					'callback'            => array( self::class, 'status' ),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => array( self::class, 'can_access' ),
					'callback'            => array( self::class, 'dismiss' ),
					'args'                => array(
						'choice' => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => array( 'later', 'close', 'never' ),
						),
					),
				),
			)
		);
	}

	/** Check cheap gates before counting orders, and only on an Overview request. */
	public static function status() {
		$hidden = array( 'count' => 0 );
		$now    = time();
		$start  = (int) get_option( self::ACTIVATED );
		if ( is_multisite() ) {
			$start = max( $start, (int) get_site_option( self::ACTIVATED ) );
		}
		if ( ! $start || $now < $start + 15 * DAY_IN_SECONDS || get_option( self::DISMISSED ) || (int) get_option( self::SNOOZED ) > $now ) {
			return $hidden;
		}
		if ( ! DB\Campaigns_DB::instance()->count_campaigns_by_where( ' WHERE c.campaign_status = %s', array( 'publish' ) ) ) {
			return $hidden;
		}
		$count = Milestones::campaign_orders();
		return $count >= self::MINIMUM ? array( 'count' => $count ) : $hidden;
	}

	/**
	 * Store only suppression state. A review click and an opt-out are indistinguishable.
	 *
	 * @param \WP_REST_Request $request Validated suppression choice.
	 */
	public static function dismiss( \WP_REST_Request $request ) {
		$choice = $request['choice'];
		return Option_Lock::run(
			self::SNOOZED,
			static function () use ( $choice ) {
				// Other dashboard tabs may have saved a longer cooldown while this one was open.
				wp_cache_delete( self::DISMISSED, 'options' );
				if ( get_option( self::DISMISSED ) ) {
					return array( 'saved' => true );
				}
				if ( 'never' === $choice ) {
					$saved = update_option( self::DISMISSED, 1, false );
				} else {
					$until = time() + ( 'later' === $choice ? 30 : 60 ) * DAY_IN_SECONDS;
					$saved = (int) get_option( self::SNOOZED ) >= $until || update_option( self::SNOOZED, $until, false );
				}
				if ( ! $saved ) {
					return new \WP_Error( 'revenue_review_save', __( 'Could not save the review preference.', 'revenue' ), array( 'status' => 500 ) );
				}
				return array( 'saved' => true );
			}
		);
	}

	/** Remove only this site's popup state. */
	public static function uninstall() {
		delete_option( self::ACTIVATED );
		delete_option( self::SNOOZED );
		delete_option( self::DISMISSED );
	}
}
