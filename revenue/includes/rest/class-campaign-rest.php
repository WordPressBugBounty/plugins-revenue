<?php
/**
 * Campaign REST API.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Rest;

use WP_REST_Controller;
use WP_REST_Server;
use WP_Error;
use Revenue\Includes\Traits\SingletonTrait;
use Revenue\Includes\Services\Campaign_Service;
use Revenue\Includes\Services\Wow_Bundle_Link_Service;
use Revenue\Includes\Campaigns\Campaign_Handler_Manager;
use Revenue\Includes\Campaigns\Campaign_Module_Map;
use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Utils\Sanitizer;


defined( 'ABSPATH' ) || exit;

/**
 * REST API controller for managing revenue campaigns.
 */
class Campaign_Rest extends WP_REST_Controller {

	use SingletonTrait;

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
	protected $base = 'campaigns';

	/**
	 * Register the routes for the objects of the controller.
	 */
	public function register_routes() {
		// /revenue/v1/campaigns/ - GET (list), POST (create)
		register_rest_route(
			$this->namespace,
			'/' . $this->base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'args'                => $this->get_collection_params(),
					'permission_callback' => array( $this, 'get_campaign_permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'args'                => array(
						'campaign_type' => array(
							'description'       => __( 'Bundle type.', 'revenue' ),
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_key',
							'validate_callback' => function ( $value ) {
								return is_string( $value ) && '' !== sanitize_key( $value );
							},
						),
						'campaign_name' => array(
							'description'       => __( 'Bundle name.', 'revenue' ),
							'type'              => 'string',
							'sanitize_callback' => 'wp_filter_post_kses',
						),
					),
					'permission_callback' => array( $this, 'create_campaign_permissions_check' ),
				),
			)
		);
		// /revenue/v1/campaigns/bulk-delete - DELETE (bulk delete)
		register_rest_route(
			$this->namespace,
			'/' . $this->base . '/bulk-delete',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_items' ),
				'permission_callback' => array( $this, 'delete_campaign_permissions_check' ),
				'args'                => array(
					'ids' => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
						'required' => true,
					),
				),
			)
		);
		// /revenue/v1/campaigns/{id} - GET (single), POST (update), DELETE (delete)
		register_rest_route(
			$this->namespace,
			'/' . $this->base . '/(?P<id>[\d]+)/',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_single_campaign_permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'args'                => $this->get_update_item_params(),
					'permission_callback' => array( $this, 'update_campaign_permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_campaign_permissions_check' ),
				),
			)
		);
		// /revenue/v1/campaigns/{id}/clone - POST (clone)
		register_rest_route(
			$this->namespace,
			'/' . $this->base . '/(?P<id>[\d]+)/clone',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'clone_item' ),
					'permission_callback' => array( $this, 'clone_item_permissions_check' ),
				),
			)
		);
		// /revenue/v1/campaigns/{id}/convert - POST (convert V2 to V3)
		register_rest_route(
			$this->namespace,
			'/' . $this->base . '/(?P<id>[\d]+)/convert',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'convert_item' ),
					'permission_callback' => array( $this, 'update_campaign_permissions_check' ),
				),
			)
		);
		// /revenue/v1/campaigns/all-page-stack-conflict - POST (pre-publish warning)
		register_rest_route(
			$this->namespace,
			'/' . $this->base . '/all-page-stack-conflict',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'check_all_page_stack_conflict' ),
					'permission_callback' => array( $this, 'update_campaign_permissions_check' ),
				),
			)
		);
	}

	/**
	 * Permissions checks.
	 */
	public function get_campaign_permissions_check( $request = false ) {
		return current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
	}

	public function create_campaign_permissions_check( $request = false ) {
		return $this->write_permissions_check( $request );
	}

	public function get_single_campaign_permissions_check( $request = false ) {
		return $this->get_campaign_permissions_check( $request );
	}

	public function update_campaign_permissions_check( $request = false ) {
		return $this->write_permissions_check( $request );
	}

	public function delete_campaign_permissions_check( $request = false ) {
		return $this->write_permissions_check( $request );
	}

	public function clone_item_permissions_check( $request = false ) {
		return $this->write_permissions_check( $request );
	}

	/**
	 * Permission check for all write operations (create, update, delete, clone).
	 *
	 * Verifies capability + the `security` nonce sent by the React admin UI.
	 * wp.apiFetch also sends X-WP-Nonce which WP core verifies separately;
	 * this is a belt-and-suspenders check on the explicit `security` param.
	 *
	 * @param \WP_REST_Request|false $request Request object.
	 * @return bool|\WP_Error
	 */
	protected function write_permissions_check( $request = false ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_not_logged_in', __( 'You must be logged in to perform this action.', 'revenue' ), array( 'status' => 401 ) );
		}

		if ( ! $this->get_campaign_permissions_check( $request ) ) {
			return new WP_Error( 'rest_forbidden', __( 'You do not have permission to perform this action.', 'revenue' ), array( 'status' => 403 ) );
		}

		if ( $request ) {
			$nonce = $request->get_param( 'security' ) ?: $request->get_header( 'X-Revenue-Nonce' );
			if ( $nonce && ! wp_verify_nonce( $nonce, 'revenue-dashboard' ) ) {
				return new WP_Error( 'rest_nonce_invalid', __( 'Invalid security token. Please refresh the page.', 'revenue' ), array( 'status' => 403 ) );
			}
		}

		return true;
	}

	/**
	 * Remove fields this endpoint is not allowed to write.
	 *
	 * Currently `product_id`, the Wow Bundle link. It is writable only through `Wow_Bundle_Rest`:
	 * attaching is a multi-step operation (type flip, pre-bundle price capture, rollup), and a raw
	 * column write would leave an unconverted, unpriced product. Applied to create, update and clone.
	 *
	 * @param array $data Incoming campaign payload.
	 * @return array
	 */
	private static function strip_managed_fields( array $data ) {
		unset( $data['product_id'], $data['campaign_version'] );

		return $data;
	}

	/**
	 * CRUD operations.
	 */
	public function get_items( $request ) {
		global $wpdb;

		$per_page = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : 10;
		$per_page = $per_page > 0 ? $per_page : 10;

		$paged = isset( $request['paged'] ) ? absint( $request['paged'] ) : absint( $request['page'] );
		$paged = $paged > 0 ? $paged : 1;

		$order_by = isset( $request['order_by'] ) ? sanitize_key( $request['order_by'] ) : sanitize_key( $request['orderby'] );
		$order_by = ! empty( $order_by ) ? $order_by : 'id';

		$order     = isset( $request['order'] ) ? strtolower( sanitize_text_field( $request['order'] ) ) : 'desc';
		$order_sql = 'asc' === $order ? 'ASC' : 'DESC';

		// Sortable columns — including the analytics aggregates — are declared once on the
		// DB gateway, which also owns the SQL expression each key maps to.
		if ( ! array_key_exists( $order_by, \Revenue\Includes\DB\Campaigns_DB::get_sortable_columns() ) ) {
			$order_by = 'id';
		}

		$where_clauses = array();
		$where_args    = array();

		$search = '';
		if ( isset( $request['s'] ) ) {
			$search = sanitize_text_field( wp_unslash( $request['s'] ) );
		} elseif ( isset( $request['search'] ) ) {
			$search = sanitize_text_field( wp_unslash( $request['search'] ) );
		}

		// Fragments are `c.`-qualified: they are reused verbatim by both the count query
		// and the ID query, and the latter joins the analytics aggregates.
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			if ( is_numeric( $search ) ) {
				$where_clauses[] = '(c.campaign_name LIKE %s OR c.id = %d)';
				$where_args[]    = $like;
				$where_args[]    = (int) $search;
			} else {
				$where_clauses[] = 'c.campaign_name LIKE %s';
				$where_args[]    = $like;
			}
		}

		if ( ! empty( $request['campaign_type'] ) ) {
			$campaign_type = sanitize_text_field( wp_unslash( $request['campaign_type'] ) );

			if ( in_array( $campaign_type, array_keys( Campaign_Handler_Manager::get_campaign_types() ), true ) ) {
				$where_clauses[] = 'c.campaign_type = %s';
				$where_args[]    = $campaign_type;
			}
		}

		// V2 rows live on their own Legacy Campaigns screen. Unset keeps both, for older callers.
		$runtime = isset( $request['runtime'] ) ? sanitize_key( $request['runtime'] ) : '';
		if ( 'v2' === $runtime ) {
			$where_clauses[] = \Revenue\Includes\Legacy_V2\Legacy_V2_Router::legacy_version_sql( 'c.campaign_version' );
		} elseif ( 'v3' === $runtime ) {
			$where_clauses[] = 'NOT ' . \Revenue\Includes\Legacy_V2\Legacy_V2_Router::legacy_version_sql( 'c.campaign_version' );
		}

		// List only registered types, minus any an extension shows on its own screen.
		// V2 rows are listed as they are.
		if ( 'v2' !== $runtime ) {
			$excluded = (array) apply_filters( 'revenue_campaign_list_excluded_types', array() );
			$listable = array_values( array_diff( array_keys( Campaign_Module_Map::all() ), $excluded ) );
			if ( $listable ) {
				$where_clauses[] = 'c.campaign_type IN (' . implode( ', ', array_fill( 0, count( $listable ), '%s' ) ) . ')';
				array_push( $where_args, ...$listable );
			} else {
				$where_clauses[] = '1 = 0';
			}
		}

		if ( ! empty( $request['campaign_status'] ) ) {
			$campaign_status = sanitize_text_field( wp_unslash( $request['campaign_status'] ) );

			// Alias `active` to the stored `publish` status for friendlier client URLs.
			if ( 'active' === $campaign_status ) {
				$campaign_status = 'publish';
			}

			if ( in_array( $campaign_status, array_keys( \Revenue\Includes\DB\Campaigns_DB::instance()->get_campaign_statuses() ), true ) ) {
				$where_clauses[] = 'c.campaign_status = %s';
				$where_args[]    = $campaign_status;
			}
		}

		$where_sql = '';
		if ( ! empty( $where_clauses ) ) {
			$where_sql = ' WHERE ' . implode( ' AND ', $where_clauses );
		}

		$campaign_db = \Revenue\Includes\DB\Campaigns_DB::instance();
		$total       = $campaign_db->count_campaigns_by_where( $where_sql, $where_args );

		$offset = ( $paged - 1 ) * $per_page;
		// Use a lightweight list response to avoid full campaign hydration per item.
		$items = Campaign_Service::instance()->get_campaign_list_by_query( $where_sql, $where_args, $order_by, $order_sql, $per_page, $offset );

		$ids = array();
		foreach ( $items as $item ) {
			if ( empty( $item['is_legacy'] ) ) {
				$ids[] = (int) $item['id'];
			}
		}
		$raw_rows = $campaign_db->get_raw_campaigns_by_ids( $ids );
		foreach ( $items as $i => $item ) {
			$raw = $raw_rows[ (int) $item['id'] ] ?? null;
			if ( $raw ) {
				$raw = \Revenue\Includes\Utils\Campaign_JSON_Util::decode_campaign_json_columns( is_object( $raw ) ? get_object_vars( $raw ) : (array) $raw );
			}
			$items[ $i ]['unavailable_features'] = $raw ? Registry_Validator::unavailable_features( $raw ) : array();
		}

		$response = array(
			'pagination' => array(
				'total'    => (int) $total,
				'per_page' => (int) $per_page,
				'paged'    => (int) $paged,
			),
			'campaigns'  => $items,
		);

		return rest_ensure_response( $response );
	}

	/**
	 * Lets an extension veto a write. Return a WP_Error to block it.
	 *
	 * @param  string $context create, clone, update, delete or bulk_delete.
	 * @param  array  $args    Context data.
	 * @return \WP_Error|null
	 */
	protected function write_guard( $context, array $args = array() ) {
		$ids = isset( $args['ids'] ) ? (array) $args['ids'] : array( $args['id'] ?? 0 );
		foreach ( $ids as $id ) {
			if ( $id && Campaigns_DB::instance()->get_raw_campaign( (int) $id ) && ! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_native_v3_campaign_id( (int) $id ) ) {
				return new WP_Error( 'campaign_runtime_conflict', 'Manage this campaign in Legacy Campaigns. Unknown record formats cannot be edited.', array( 'status' => 409 ) );
			}
		}
		// These requests synchronize or detach linked products after the campaign write. Check the
		// entire batch first, so a later forbidden product cannot leave earlier campaigns deleted.
		if ( in_array( $context, array( 'update', 'delete', 'bulk_delete' ), true ) ) {
			foreach ( $ids as $id ) {
				if ( 'update' !== $context ) {
					// The deletion hook resolves its target through product metadata after the row is gone.
					// Authorize that same target, including dangling links on other campaign types.
					$product_id = Wow_Bundle_Link_Service::get_campaign_deletion_product_id( $id );
					$allowed    = $product_id ? Wow_Bundle_Link_Service::authorize_product_mutation( $product_id ) : true;
					if ( is_wp_error( $allowed ) ) {
						return $allowed;
					}
					continue;
				}
				$row = $id ? Campaigns_DB::instance()->get_campaign_row( (int) $id ) : null;
				if ( ! $row || ! in_array( $row->campaign_type, array( 'bundle_product', 'mix_match_product' ), true ) ) {
					continue;
				}
				$product_id = absint( $row->product_id ?? 0 );
				if ( ! $product_id && is_array( Campaigns_DB::instance()->get_campaign_meta( (int) $id, Wow_Bundle_Link_Service::DELETED_PRODUCT_META, true ) ) ) {
					// Deleted products are replaced only by the explicit recovery route.
					continue;
				}
				$status  = $args['campaign_status'] ?? $row->campaign_status;
				$publish = 'update' === $context && 'publish' === $status
					&& ( ! $product_id || 'publish' !== get_post_status( $product_id ) );
				$allowed = Wow_Bundle_Link_Service::authorize_product_mutation( $product_id, $publish );
				if ( is_wp_error( $allowed ) ) {
					return $allowed;
				}
			}
		}
		$result = apply_filters( 'revenue_campaign_write_guard', null, $context, $args );

		return is_wp_error( $result ) ? $result : null;
	}

	public function create_item( $request ) {
		if ( null !== $request->get_param( 'campaign_version' ) && 'v3' !== \Revenue\Includes\Legacy_V2\Legacy_V2_Router::get_runtime_for_campaign( array( 'campaign_version' => $request->get_param( 'campaign_version' ) ) ) ) {
			return new WP_Error( 'campaign_version_managed', 'Campaign version is managed by the server.', array( 'status' => 400 ) );
		}

		$data = self::strip_managed_fields( (array) $request->get_params() );

		$guard = $this->write_guard( 'create', array( 'campaign_type' => $data['campaign_type'] ?? '' ) );
		if ( $guard ) {
			return $guard;
		}

		$invalid = Registry_Validator::validate( $data );
		if ( $invalid ) {
			return $invalid;
		}

		$id = Campaign_Service::instance()->save_campaign( $data );

		if ( is_wp_error( $id ) ) {
			return $id;
		}
		if ( ! $id ) {
			return new WP_Error( 'create_failed', __( 'Could not create bundle.', 'revenue' ) );
		}

		$response = rest_ensure_response( Campaign_Service::instance()->prepare_item_for_response( $id, $request ) );
		$response->set_status( 201 );
		$response->header( 'Location', rest_url( sprintf( '/%s/%s/%d', $this->namespace, $this->base, $id ) ) );
		$this->add_unavailable_to_response( $response, $id );

		return $response;
	}

	/**
	 * The row as saved. this check needs the stored values as they are.
	 *
	 * @param int $campaign_id Campaign id.
	 * @return array|null
	 */
	private function raw_stored_campaign( $campaign_id ) {
		$row = Campaigns_DB::instance()->get_raw_campaign( (int) $campaign_id );
		if ( ! $row ) {
			return null;
		}

		return \Revenue\Includes\Utils\Campaign_JSON_Util::decode_campaign_json_columns( is_object( $row ) ? get_object_vars( $row ) : (array) $row );
	}

	/**
	 * Adds `unavailable_features` to a campaign response, read from the raw row.
	 *
	 * @param \WP_REST_Response $response    Response being returned.
	 * @param int               $campaign_id Campaign id.
	 * @return void
	 */
	private function add_unavailable_to_response( $response, $campaign_id ) {
		$raw  = $this->raw_stored_campaign( $campaign_id );
		$data = $response->get_data();

		$data['unavailable_features'] = $raw ? Registry_Validator::unavailable_features( $raw ) : array();
		$response->set_data( $data );
	}

	public function update_item( $request ) {
		$boundary = $this->write_guard(
			'update',
			array(
				'id'              => (int) $request['id'],
				'campaign_status' => $request->get_param( 'campaign_status' ),
			)
		);
		if ( $boundary ) {
			return $boundary;
		}
		if ( null !== $request->get_param( 'campaign_version' ) && 'v3' !== \Revenue\Includes\Legacy_V2\Legacy_V2_Router::get_runtime_for_campaign( array( 'campaign_version' => $request->get_param( 'campaign_version' ) ) ) ) {
			return new WP_Error( 'campaign_version_managed', 'Campaign version is managed by the server.', array( 'status' => 400 ) );
		}
		$data = self::strip_managed_fields( (array) $request->get_params() );
		$id   = absint( $data['id'] ?? 0 );

		$guard = $this->write_guard(
			'update',
			array(
				'id'              => $data['id'] ?? 0,
				'campaign_type'   => $data['campaign_type'] ?? '',
				'campaign_status' => $data['campaign_status'] ?? null,
			)
		);
		if ( $guard ) {
			return $guard;
		}

		// A missing campaign is the service's 404 to give.
		$stored = $id ? Campaign_Service::instance()->get_campaign_data( $id ) : null;
		if ( is_array( $stored ) ) {
			$invalid = Registry_Validator::validate( $data, $this->raw_stored_campaign( $id ) ?? $stored );
			if ( $invalid ) {
				return $invalid;
			}
		}

		$updated_id = Campaign_Service::instance()->update_campaign( $data );

		if ( is_wp_error( $updated_id ) ) {
			return $updated_id;
		}
		if ( ! $updated_id ) {
			return new WP_Error( 'rest_campaign_update_failed', __( 'Could not update bundle.', 'revenue' ), array( 'status' => 500 ) );
		}

		// Re-fetch to ensure we return the fresh state.
		$data     = Campaign_Service::instance()->prepare_item_for_response( $updated_id, $request );
		$response = rest_ensure_response( $data );
		$this->add_unavailable_to_response( $response, $updated_id );
		return $response;
	}

	public function get_item( $request ) {
		$id   = (int) $request['id'];
		$data = Campaign_Service::instance()->prepare_item_for_response( $id, $request );

		// Explicitly check if the campaign still exists (prepare_item might return empty defaults).
		if ( ! $data || ( empty( $data['id'] ) && empty( $data['campaign_name'] ) ) ) {
			return new WP_Error( 'rest_campaign_not_found', __( 'Bundle not found.', 'revenue' ), array( 'status' => 404 ) );
		}

		$response = rest_ensure_response( $data );
		$this->add_unavailable_to_response( $response, $id );

		return $response;
	}

	public function delete_item( $request ) {
		$id    = (int) $request['id'];
		$guard = $this->write_guard( 'delete', array( 'id' => $id ) );
		if ( $guard ) {
			return $guard;
		}
		if ( ! Campaign_Service::instance()->get_campaign_data( $id ) ) {
			return new WP_Error( 'rest_campaign_not_found', __( 'Bundle not found.', 'revenue' ), array( 'status' => 404 ) );
		}
		$res = Campaign_Service::instance()->delete_campaign( $id );
		return rest_ensure_response( array( 'success' => (bool) $res ) );
	}

	public function delete_items( $request ) {
		$ids = (array) $request['ids'];
		if ( empty( $ids ) ) {
			return new WP_Error( 'rest_invalid_param', __( 'Missing ids parameter.', 'revenue' ), array( 'status' => 400 ) );
		}

		$guard = $this->write_guard( 'bulk_delete', array( 'ids' => array_map( 'intval', $ids ) ) );
		if ( $guard ) {
			return $guard;
		}

		$deleted = array();
		foreach ( $ids as $id ) {
			if ( Campaign_Service::instance()->get_campaign_data( (int) $id ) ) {
				if ( Campaign_Service::instance()->delete_campaign( (int) $id ) ) {
					$deleted[] = (int) $id;
				}
			}
		}

		if ( empty( $deleted ) ) {
			return new WP_Error( 'rest_campaign_not_found', __( 'No valid bundles found to delete.', 'revenue' ), array( 'status' => 404 ) );
		}

		return rest_ensure_response(
			array(
				'deleted' => $deleted,
				'success' => true,
			)
		);
	}

	public function clone_item( $request ) {
		$id = (int) $request['id'];

		$boundary = $this->write_guard( 'clone', array( 'id' => $id ) );
		if ( $boundary ) {
			return $boundary;
		}

		$old_data = Campaign_Service::instance()->get_campaign_data( $id );

		if ( ! $old_data ) {
			return new WP_Error( 'invalid_campaign', __( 'Bundle not found.', 'revenue' ), array( 'status' => 404 ) );
		}

		$guard = $this->write_guard( 'clone', array( 'campaign_type' => $old_data['campaign_type'] ?? '' ) );
		if ( $guard ) {
			return $guard;
		}

		unset( $old_data['id'] );
		$old_data['campaign_name'] .= ' (Copy)';

		// A clone must never inherit the product link: the UNIQUE index would fail the INSERT.
		// The clone comes out unlinked, like any new bundle_product campaign.
		$old_data = self::strip_managed_fields( $old_data );

		// The clone has no product yet (it's created on first save in the builder), so a
		// product-backed clone can't pass publish validation; force it to draft.
		if ( in_array( $old_data['campaign_type'] ?? '', array( 'bundle_product', 'mix_match_product' ), true ) ) {
			$old_data['campaign_status'] = 'draft';
		}

		$new_id = Campaign_Service::instance()->save_campaign( $old_data );

		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}

		if ( ! $new_id ) {
			return new WP_Error( 'clone_failed', __( 'Could not clone bundle.', 'revenue' ), array( 'status' => 500 ) );
		}

		try {
			$item = Campaign_Service::instance()->prepare_item_for_response( $new_id, $request );
		} catch ( \Throwable $e ) {
			return rest_ensure_response( array( 'id' => $new_id ) );
		}

		$response = rest_ensure_response( $item );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Check whether publishing a campaign should warn about all-page banner stacking.
	 *
	 * @param \WP_REST_Request $request REST API request.
	 * @return \WP_REST_Response
	 */
	public function check_all_page_stack_conflict( $request ) {
		$data = (array) $request->get_params();

		return rest_ensure_response(
			Campaign_Service::instance()->get_all_page_banner_publish_conflict( $data )
		);
	}

	/**
	 * Args schema for the update (PUT/PATCH) endpoint.
	 *
	 * Using additionalProperties allows any campaign key to pass through to the
	 * service layer, which owns sanitisation. Capability check in
	 * update_campaign_permissions_check() ensures only authorised users reach here.
	 *
	 * @return array
	 */
	public function get_update_item_params() {
		return array(
			'campaign_name'       => array(
				'description'       => __( 'Bundle name.', 'revenue' ),
				'type'              => 'string',
				'sanitize_callback' => 'wp_filter_post_kses',
			),
			'campaign_status'     => array(
				'description'       => __( 'Bundle status.', 'revenue' ),
				'type'              => 'string',
				'enum'              => array( 'draft', 'publish' ),
				'sanitize_callback' => 'sanitize_key',
			),
			'campaign_type'       => array(
				'description'       => __( 'Bundle type.', 'revenue' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_key',
			),
			'template_id'         => array(
				'description'       => __( 'Template identifier.', 'revenue' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_key',
			),
			'placement_settings'  => array(
				'description' => __( 'Placement configuration per page.', 'revenue' ),
				'type'        => 'object',
			),
			'campaign_placements' => array(
				'description' => __( 'Active bundle placement pages.', 'revenue' ),
				'type'        => 'array',
				'items'       => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_key',
				),
			),
			'design_settings'     => array(
				'description' => __( 'Design / template appearance settings.', 'revenue' ),
				'type'        => 'object',
			),
			'campaign_settings'   => array(
				'description' => __( 'Type-specific behavioural settings.', 'revenue' ),
				'type'        => 'object',
			),
			'text_settings'       => array(
				'description' => __( 'Button and label text overrides.', 'revenue' ),
				'type'        => 'object',
			),
			'countdown_settings'  => array(
				'description' => __( 'Countdown timer settings.', 'revenue' ),
				'type'        => 'object',
			),
		);
	}

	/**
	 * Convert a legacy V2 campaign into a native V3 draft campaign via REST API.
	 *
	 * @param \WP_REST_Request $request REST API request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function convert_item( $request ) {
		$id = isset( $request['id'] ) ? absint( $request['id'] ) : 0;
		if ( ! $id ) {
			return new WP_Error( 'rest_invalid_id', __( 'Invalid campaign ID for conversion.', 'revenue' ), array( 'status' => 400 ) );
		}

		$converted_id = \Revenue\Includes\Legacy_V2\Legacy_V2_Converter::convert_to_v3( $id );
		if ( is_wp_error( $converted_id ) ) {
			return $converted_id;
		}

		$data     = Campaign_Service::instance()->prepare_item_for_response( $converted_id, $request );
		$response = rest_ensure_response( $data );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * Collection parameters for the listing endpoint.
	 */
	public function get_collection_params() {
		$params                        = parent::get_collection_params();
		$params['per_page']['minimum'] = 0;
		return $params;
	}
}
