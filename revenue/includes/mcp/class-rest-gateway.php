<?php
/**
 * Internal REST dispatch for the WowRevenue AI tools.
 *
 * @package Revenue
 * @since   3.2.0
 */

namespace Revenue\Includes\MCP;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the AI tools' reads and writes through the `revenue/v1` REST routes.
 *
 * The React admin saves campaigns and settings through those routes, and the
 * routes hold the rules that keep stored data valid: the extension registry
 * check (`Registry_Validator`), the write guards that protect linked bundle
 * products and extension campaigns, the managed-field stripping and the publish
 * validation. Dispatching internally with `rest_do_request()` applies all of
 * them to the AI tools too, without an HTTP round trip. The routes run their
 * own permission callbacks for the current user, who is already an
 * administrator at this point.
 */
final class Rest_Gateway {

	/**
	 * Namespace of the WowRevenue admin routes.
	 *
	 * @var string
	 */
	const ROUTE_NAMESPACE = 'revenue/v1';

	/**
	 * Dispatch one request and return its data.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  Route below the namespace, for example "campaigns/12".
	 * @param array  $params Request parameters. GET requests send them as query
	 *                       parameters, other methods as a JSON body.
	 * @return mixed|\WP_Error Response data, or the route's error.
	 */
	public static function request( string $method, string $route, array $params = array() ) {
		$request = new \WP_REST_Request( strtoupper( $method ), '/' . self::ROUTE_NAMESPACE . '/' . ltrim( $route, '/' ) );
		if ( 'GET' === $request->get_method() ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
			$request->set_body_params( array() );
		}

		$response = rest_do_request( $request );
		if ( $response->is_error() ) {
			return self::to_error( $response );
		}
		return $response->get_data();
	}

	/**
	 * Turn an error response into a WP_Error with a message for the assistant.
	 *
	 * @param \WP_REST_Response $response Error response.
	 * @return \WP_Error
	 */
	private static function to_error( \WP_REST_Response $response ): \WP_Error {
		$error = $response->as_error();
		$data  = $error->get_error_data();
		$code  = (string) $error->get_error_code();

		// A route that refuses the request outright is a programming error on our side, not bad input.
		if ( in_array( $code, array( 'rest_no_route', 'rest_forbidden', 'rest_not_logged_in' ), true ) ) {
			return new \WP_Error( 'revenue_mcp_failed', __( 'The WowRevenue tool could not reach the campaign service.', 'revenue' ), array( 'status' => 500 ) );
		}

		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : $response->get_status();
		$out    = array( 'status' => $status );
		if ( is_array( $data ) && isset( $data['field'] ) && is_string( $data['field'] ) ) {
			$out['field'] = $data['field'];
		}
		return new \WP_Error( $code, wp_strip_all_tags( $error->get_error_message() ), $out );
	}
}
