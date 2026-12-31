<?php
/**
 * Local onboarding endpoints.
 *
 * @package Durbin
 */

namespace Revenue\Includes\Durbin;

defined( 'ABSPATH' ) || exit;

/** Local onboarding endpoints. */
final class Rest {
	/**
	 * Host settings.
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Bind this handler to its host.
	 *
	 * @param array $config Host settings.
	 */
	public function __construct( $config ) {
		$this->config = $config;
	}

	/**
	 * Register local endpoints under the host namespace.
	 */
	public function register() {
		register_rest_route(
			$this->config['rest_namespace'],
			'/durbin',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( $this, 'permitted' ),
				'callback'            => function () {
					return State::summary( $this->config['slug'] ) ?? State::unavailable();
				},
			)
		);
		register_rest_route(
			$this->config['rest_namespace'],
			'/durbin/consent',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( $this, 'permitted' ),
				'args'                => array(
					'decision' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'allow', 'decline' ),
					),
					'retry'    => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'callback'            => function ( $request ) {
					return ( new Client( $this->config ) )->consent( $request['decision'], 'onboarding', null, $request['retry'] );
				},
			)
		);
	}

	/**
	 * Require an administrator and a valid REST nonce.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 */
	public function permitted( $request ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		if ( ! wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ) ?? '', 'wp_rest' ) ) {
			return false;
		}
		return true;
	}
}
