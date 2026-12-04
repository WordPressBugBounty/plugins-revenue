<?php
/**
 * REST API for settings.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_REST_Controller;
use WP_REST_Server;
use WP_Error;

/**
 * REST API for settings.
 */
class Settings_Rest extends WP_REST_Controller {

	/**
	 * Endpoint namespace
	 *
	 * @since 1.0.0
	 * @var   string
	 */
	protected $namespace = 'revenue/v1';

	/**
	 * Route name
	 *
	 * @since 1.0.0
	 * @var   string
	 */
	protected $base = 'settings';

	/**
	 * Database service.
	 *
	 * @var \Revenue\Includes\DB\Options_DB
	 */
	protected $db;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->db = \Revenue\Includes\DB\Options_DB::get_instance();
	}

	/**
	 * Register all routes related with settings.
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
					'callback'            => array( $this, 'api_get_settings' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'api_update_settings' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'data' => array(
							'required' => false,
							'type'     => 'object',
						),
						'key'  => array(
							'required' => false,
							'type'     => 'string',
						),
					),
				),
			)
		);
	}

	/**
	 * Check permission for API access.
	 *
	 * @return bool
	 */
	public function check_permission() {
		return current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
	}

	/**
	 * Get settings.
	 *
	 * @return \WP_REST_Response
	 */
	public function api_get_settings() {
		return rest_ensure_response(
			array(
				'success' => true,
				'data'    => $this->db->get_settings(),
			)
		);
	}

	/**
	 * Update settings.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function api_update_settings( $request ) {
		$data  = $request->get_param( 'data' );
		$key   = $request->get_param( 'key' );

		if ( empty( $data ) && is_string( $key ) && '' !== $key ) {
			$data = array( $key => $request->get_param( 'value' ) );
		}

		if ( ! is_array( $data ) || ! $data ) {
			return new WP_Error( 'invalid_data', __( 'No settings data provided.', 'revenue' ), array( 'status' => 400 ) );
		}

		$schema = $this->settings_schema();
		$valid  = rest_validate_value_from_schema( $data, $schema, 'data' );
		if ( is_wp_error( $valid ) ) {
			$valid->add_data( array( 'status' => 400 ) );
			return $valid;
		}

		$data = rest_sanitize_value_from_schema( $data, $schema, 'data' );
		if ( is_wp_error( $data ) ) {
			$data->add_data( array( 'status' => 400 ) );
			return $data;
		}

		if ( $this->db->update_settings( $data ) ) {
			return rest_ensure_response(
				array(
					'success' => true,
					'message' => __( 'Settings updated successfully.', 'revenue' ),
				)
			);
		}

		return new WP_Error( 'update_failed', __( 'Failed to update settings.', 'revenue' ), array( 'status' => 500 ) );
	}

	/**
	 * Describe settings writable through this REST endpoint.
	 *
	 * @return array
	 */
	private function settings_schema(): array {
		$toggle     = array(
			'type' => 'string',
			'enum' => array( 'yes', 'no' ),
		);
		$separator  = array(
			'type'      => 'string',
			'maxLength' => 4,
			'pattern'   => "^[.,·'’٬٫\\x{0020}\\x{00A0}\\x{202F}]*$",
		);
		$properties = array(
			'enable_campaigns'         => $toggle,
			'enable_analytics'         => $toggle,
			'delete_data_on_uninstall' => $toggle,
			'global_design_settings'   => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'template_type' => array(
						'type' => 'string',
						'enum' => array( 'light', 'dark' ),
					),
					'theme_colors'  => array(
						'type'    => 'string',
						'pattern' => '^#(?:[a-fA-F0-9]{3}|[a-fA-F0-9]{6})$',
					),
					'template_size' => array(
						'type' => 'string',
						'enum' => array( 'small', 'medium', 'large' ),
					),
				),
			),
			'currency_position'        => array(
				'type' => 'string',
				'enum' => array( 'left', 'right', 'left_space', 'right_space' ),
			),
			'thousand_separator'       => $separator,
			'decimal_separator'        => $separator,
			'number_of_decimals'       => array(
				'type'    => 'integer',
				'minimum' => 0,
				'maximum' => 20,
			),
		);

		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => $properties + (array) apply_filters( 'revenue_rest_settings_properties', array() ),
		);
	}
}
