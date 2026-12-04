<?php
/**
 * REST API for per-user DataViews view preferences.
 *
 * @package Revenue
 * @since 3.0.0
 */

namespace Revenue\Includes\Rest;

use Revenue\Includes\Utils\View_Preferences;
use WP_REST_Controller;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * REST API for per-user DataViews view preferences.
 */
class View_Preferences_Rest extends WP_REST_Controller {

	/**
	 * Endpoint namespace.
	 *
	 * @var string
	 */
	protected $namespace = 'revenue/v1';

	/**
	 * Route name.
	 *
	 * @var string
	 */
	protected $base = 'view-preferences';

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'api_get_preferences' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'api_update_preferences' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'view'        => array(
							'required' => true,
							'type'     => 'string',
						),
						'preferences' => array(
							'required' => true,
							'type'     => 'object',
						),
					),
				),
			)
		);
	}

	/**
	 * Check permission for API access.
	 *
	 * Matches Settings_Rest — the dashboard is open to administrators and shop managers.
	 *
	 * @return bool
	 */
	public function check_permission() {
		return current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
	}

	/**
	 * Read the current user's stored view preferences.
	 *
	 * @return \WP_REST_Response
	 */
	public function api_get_preferences() {
		return rest_ensure_response(
			array(
				'success' => true,
				'data'    => View_Preferences::get_all(),
			)
		);
	}

	/**
	 * Store one view's preferences for the current user.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function api_update_preferences( $request ) {
		$view        = (string) $request->get_param( 'view' );
		$preferences = $request->get_param( 'preferences' );

		$saved = View_Preferences::save( $view, $preferences );

		if ( false === $saved ) {
			return new \WP_Error(
				'revx_invalid_view',
				__( 'Unknown view.', 'revenue' ),
				array( 'status' => 400 )
			);
		}

		// Echo back what was actually stored — the client keeps whatever survived
		// sanitization rather than assuming its own payload was accepted verbatim.
		return rest_ensure_response(
			array(
				'success' => true,
				'data'    => $saved,
			)
		);
	}
}
