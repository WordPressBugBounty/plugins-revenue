<?php
/**
 * REST API for dismissing a sale hello bar.
 *
 * @package Revenue
 * @since 3.2.1
 */

namespace Revenue\Includes\Rest;

use Revenue\Includes\Utils\Promo_Campaigns;
use WP_REST_Controller;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * REST API for dismissing a sale hello bar.
 */
class Hello_Bar_Rest extends WP_REST_Controller {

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
	protected $base = 'hello-bar';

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
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'api_dismiss' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'id' => array(
							'required' => true,
							'type'     => 'string',
							'enum'     => Promo_Campaigns::hellobar_keys(),
						),
					),
				),
			)
		);
	}

	/**
	 * Only administrators see the hello bar, so only they may dismiss it.
	 *
	 * @return bool
	 */
	public function check_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Hide one hello bar until its sale ends.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function api_dismiss( $request ) {
		if ( ! Promo_Campaigns::dismiss_hellobar( (string) $request->get_param( 'id' ) ) ) {
			return new \WP_Error(
				'revx_invalid_hello_bar',
				__( 'Unknown hello bar.', 'revenue' ),
				array( 'status' => 400 )
			);
		}

		return rest_ensure_response( array( 'success' => true ) );
	}
}
