<?php
/**
 * First campaign setup and optional admin prompts.
 *
 * @package Revenue
 */

namespace Revenue\Includes;

use Revenue\Includes\Durbin\Durbin;
use Revenue\Includes\Durbin\State;

defined( 'ABSPATH' ) || exit;

/** Keep setup completion independent of the optional sharing decision. */
final class Onboarding {
	private const COMPLETE = 'revenue_onboarding_complete';

	/** Bind the prompts after extensions have registered dashboard filters. */
	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) || revenue()->is_whitelabel_enabled() ) {
			return;
		}
		Review_Popup::initialize();
		Durbin::init(
			array(
				'slug'           => 'revenue',
				'basename'       => plugin_basename( REVENUE_FILE ),
				'name'           => 'WowRevenue',
				'milestone'      => array( Milestones::class, 'notice' ),
				'dashboard_page' => revenue()->get_admin_menu_slug(),
				'rest_namespace' => 'revenue/v1',
				'assets_url'     => REVENUE_URL . 'includes/durbin/assets/',
				'icon_url'       => REVENUE_URL . 'assets/img/icons/wowrevenue_logo_sm.svg',
				'version'        => REVENUE_VER,
			)
		);
		add_action( 'rest_api_init', array( Review_Popup::class, 'register_routes' ) );
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	/** Only new stores enter setup automatically. Existing stores can start it from Quick Access. */
	public static function settings() {
		if ( ! class_exists( 'WooCommerce' ) || revenue()->is_whitelabel_enabled() || ! current_user_can( 'manage_options' ) ) {
			return null;
		}
		$complete = (bool) get_option( self::COMPLETE );
		// A completed guide can be reopened manually to resolve an interrupted opt-in.
		$recover = $complete && State::recovery_key( State::read()['plugins']['revenue'] ?? array() );
		// Group B is asked when the builder tour ends, so a reload during the tour must keep the choice open.
		$touring = '1' === sanitize_text_field( wp_unslash( $_GET['revenue_tour'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tour state; saving a choice checks its own nonce.
		return array(
			'start'    => ! $complete && ! DB\Campaigns_DB::instance()->count_campaigns_by_where(),
			'complete' => $complete,
			'durbin'   => $complete && ! $recover && ! $touring ? null : Durbin::summary(),
		);
	}

	/** Finish or skip without creating a campaign or implying consent. */
	public static function register_routes() {
		register_rest_route(
			'revenue/v1',
			'/onboarding/complete',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function ( $request ) {
					return current_user_can( 'manage_options' ) && wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ) ?? '', 'wp_rest' );
				},
				'callback'            => static function () {
					if ( ! get_option( self::COMPLETE ) && ! update_option( self::COMPLETE, 1, false ) && ! get_option( self::COMPLETE ) ) {
						return new \WP_Error( 'revenue_setup_save', __( 'Could not save setup progress.', 'revenue' ), array( 'status' => 500 ) );
					}
					return array( 'saved' => true );
				},
			)
		);
	}
}
