<?php
/** Authenticated raw V2 editor API. */
namespace Revenue\Includes\Rest;

use WP_REST_Controller;

use WP_REST_Server;

use WP_Error;

use Revenue\Includes\Traits\SingletonTrait;

use Revenue\Includes\Legacy_V2\Editor_Service;

use Revenue\Includes\Legacy_V2\Editor_Repository;

use Revenue\Includes\Legacy_V2\Editor_Resources;

use Revenue\Includes\Legacy_V2\Editor_Schema;

use Revenue\Includes\Legacy_V2\Editor_Settings;

use Revenue\Includes\Legacy_V2\Legacy_V2_Router;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Legacy_Campaign_Rest extends WP_REST_Controller {
	use SingletonTrait;

	protected $namespace = 'revenue/v1';

	protected $base = 'legacy-campaigns';

	public function register_routes() {
		$routes = array(
			''                     => array(
				'GET'  => 'get_items',
				'POST' => 'create_item',
			),
			'/(?P<id>\d+)'         => array(
				'GET'            => 'get_item',
				'POST,PUT,PATCH' => 'update_item',
				'DELETE'         => 'delete_item',
			),
			'/(?P<id>\d+)/status'  => array( 'POST' => 'update_status' ),
			'/(?P<id>\d+)/clone'   => array( 'POST' => 'clone_item' ),
			'/bulk-delete'         => array( 'POST' => 'bulk_delete' ),
			'/bulk-status'         => array( 'POST' => 'bulk_status' ),
			'/settings'            => array(
				'GET'  => 'get_settings',
				'POST' => 'save_settings',
			),
			'/editor-config'       => array( 'GET' => 'editor_config' ),
			'/items'               => array( 'GET' => 'resource_items' ),
			'/coupons'             => array(
				'GET'  => 'coupons',
				'POST' => 'save_coupon',
			),
			'/coupons/(?P<id>\d+)' => array( 'POST' => 'save_coupon' ),
		);

		foreach ( $routes as $path => $methods ) {
			$endpoints = array();

			foreach ( $methods as $method => $callback ) {
				$endpoints[] = array(
					'methods'             => $method,
					'callback'            => array( $this, $callback ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
				);
			}

			register_rest_route( $this->namespace, '/' . $this->base . $path, $endpoints );
		}
	}

	public function write_permissions_check( $request ) {
		if ( ! is_user_logged_in() || ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) ) {
			return new WP_Error( 'rest_forbidden', 'Campaign administration permission required.', array( 'status' => rest_authorization_required_code() ) );
		}

		// Core validates REST cookie nonces before dispatch; application passwords use core authentication.
		// Any explicitly supplied dashboard nonce must additionally verify.
		$nonce = $request->get_param( 'security' ) ? $request->get_param( 'security' ) : $request->get_header( 'X-Revenue-Nonce' );

		if ( $nonce && ( ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, 'revenue-dashboard' ) ) ) {
			return new WP_Error( 'rest_nonce_invalid', 'Invalid security token.', array( 'status' => 403 ) );
		}

		return true;
	}

	private function revision( $request ): string {
		$value = $request->get_param( 'expected_revision' );

		return is_string( $value ) ? $value : '';
	}

	private function service() {
		return new Editor_Service();
	}

	private function payload( $request ) {
		$data = $request->get_param( 'data' );

		if ( is_array( $data ) ) {
			return $data;
		}

		$data = (array) $request->get_json_params();

		if ( ! $data ) {
			$data = $request->get_body_params();
		}

		unset( $data['expected_revision'], $data['security'] );

		return $data;
	}

	public function get_items( $request ) {
		global $wpdb;

		$page = max( 1, absint( $request['page'] ?? 1 ) );

		$limit = min( 100, max( 1, absint( $request['per_page'] ?? 20 ) ) );

		$where = Legacy_V2_Router::legacy_version_sql();

		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . $where, Editor_Repository::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Router supplies a static validated version predicate; table and pagination use placeholders.

		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE ' . $where . ' ORDER BY id DESC LIMIT %d OFFSET %d', Editor_Repository::table(), $limit, ( $page - 1 ) * $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Router supplies a static validated version predicate; table and pagination use placeholders.

		$campaigns = array();

		$repo = new Editor_Repository();

		foreach ( $ids as $id ) {
			$campaigns[] = $repo->snapshot( (int) $id );
		}

		return rest_ensure_response(
			array(
				'campaigns'  => $campaigns,
				'pagination' => array(
					'page'        => $page,
					'per_page'    => $limit,
					'total'       => $total,
					'total_pages' => (int) ceil( $total / $limit ),
				),
			)
		);
	}

	public function get_item( $request ) {
		return rest_ensure_response( $this->service()->get( (int) $request['id'] ) );
	}

	public function create_item( $request ) {
		$result = $this->service()->create( $this->payload( $request ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$response = rest_ensure_response( $result );

		$response->set_status( 201 );

		return $response;
	}

	public function update_item( $request ) {
		return rest_ensure_response( $this->service()->update( (int) $request['id'], $this->payload( $request ), $this->revision( $request ) ) );
	}

	public function clone_item( $request ) {
		$result = $this->service()->clone_campaign( (int) $request['id'], $this->revision( $request ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$response = rest_ensure_response( $result );

		$response->set_status( 201 );

		return $response;
	}

	public function update_status( $request ) {
		return rest_ensure_response( $this->service()->set_status( (int) $request['id'], ( is_string( $request['status'] ) ? $request['status'] : '' ), $this->revision( $request ) ) );
	}

	public function delete_item( $request ) {
		$result = $this->service()->delete( (int) $request['id'], $this->revision( $request ) );

		return is_wp_error( $result ) ? $result : rest_ensure_response(
			array(
				'id'      => (int) $request['id'],
				'success' => true,
			)
		);
	}

	public function bulk_delete( $request ) {
		return $this->batch( $request, 'delete' );
	}

	public function bulk_status( $request ) {
		return $this->batch( $request, 'status' );
	}

	private function batch( $request, $action ) {
		$items = $request['items'];

		if ( ! is_array( $items ) ) {
			return Editor_Schema::error( 'Batch items with revisions are required.' );
		}

		$result = $this->service()->bulk( $items, $action, ( is_string( $request['status'] ) ? $request['status'] : 'draft' ) );

		return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'success' => true ) );
	}

	public function editor_config( $request ) {
		return rest_ensure_response( Editor_Resources::config() );
	}

	public function resource_items( $request ) {
		return rest_ensure_response( ( new Editor_Resources() )->items( $request->get_params() ) );
	}

	private function coupon_permissions() {
		return current_user_can( 'edit_shop_coupons' ) ? true : Editor_Schema::error( 'Coupon permission required.', 403 );
	}

	public function coupons( $request ) {
		$permission = $this->coupon_permissions();

		return is_wp_error( $permission ) ? $permission : rest_ensure_response( ( new Editor_Resources() )->coupons( $request->get_params() ) );
	}

	public function save_coupon( $request ) {
		$payload = $this->payload( $request );

		if ( $request['id'] ) {
			$payload['id'] = (int) $request['id'];
		}

		return rest_ensure_response( ( new Editor_Resources() )->save_coupon( $payload ) );
	}

	public function get_settings( $request ) {
		return rest_ensure_response( Editor_Settings::snapshot() );
	}

	public function save_settings( $request ) {
		$key = $request->get_param( 'key' );

		$revision = $request->get_param( 'expected_revision' );

		if ( ! is_string( $key ) || ! is_string( $revision ) ) {
			return Editor_Schema::error( 'Setting key and expected revision are required.' );
		}

		return rest_ensure_response( Editor_Settings::save( $key, $request->get_param( 'value' ), $revision ) );
	}
}
