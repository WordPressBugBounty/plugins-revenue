<?php
/**
 * Wow Bundle product-link REST API.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Rest;

use WP_REST_Controller;
use WP_REST_Server;
use WP_Error;
use Revenue\Includes\Traits\SingletonTrait;
use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Products\Product_Type_Registrar;
use Revenue\Includes\Services\Wow_Bundle_Content_Sync;
use Revenue\Includes\Services\Wow_Bundle_Link_Service;

defined( 'ABSPATH' ) || exit;

/**
 * The builder's door onto `Wow_Bundle_Link_Service` (docs/campaigns/bundle-product/README.md Part F).
 *
 * `product_id` is stripped from campaign payloads ({@see Campaign_Rest::strip_managed_fields()}),
 * so it is writable only here. One route: POST attaches, DELETE detaches, GET reports.
 */
class Wow_Bundle_Rest extends WP_REST_Controller {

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
	 * Register the routes.
	 */
	public function register_routes() {
		// /revenue/v1/campaigns/{id}/bundle-product - GET (status), POST (attach), DELETE (detach)
		register_rest_route(
			$this->namespace,
			'/' . $this->base . '/(?P<id>[\d]+)/bundle-product',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_link' ),
					'permission_callback' => array( $this, 'read_permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'attach' ),
					'args'                => array(
						'mode' => array(
							'description'       => __( '"create" makes a replacement product, "restore" brings a trashed one back. The builder no longer links existing products.', 'revenue' ),
							'type'              => 'string',
							'required'          => true,
							'enum'              => array( 'create', 'restore' ),
							'sanitize_callback' => 'sanitize_key',
						),
						'name' => array(
							'description'       => __( 'Name for the newly created product. Defaults to the bundle name.', 'revenue' ),
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
					'permission_callback' => array( $this, 'write_permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'detach' ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
				),
			)
		);
	}

	/**
	 * Read permission check.
	 *
	 * Same capability pair as `Campaign_Rest`; `manage_options` keeps admins on customised roles from being locked out.
	 *
	 * @return bool
	 */
	public function read_permissions_check() {
		return current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
	}

	/**
	 * Write permission check.
	 *
	 * Stricter than read: attach and detach change a real product's type, so the caller must edit products.
	 *
	 * @return bool
	 */
	public function write_permissions_check() {
		return ( current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' ) )
			&& current_user_can( 'edit_products' );
	}

	/**
	 * GET - report the current link.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public function get_link( $request ) {

		$campaign_id = (int) $request['id'];
		$campaign    = $this->get_bundle_campaign( $campaign_id );

		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}

		return rest_ensure_response( $this->prepare_link_response( $campaign_id ) );
	}

	/**
	 * POST -- recover the campaign's bundle product.
	 *
	 * Recovery path: `mode` `restore` untrashes the product, `create` replaces one deleted outright.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public function attach( $request ) {

		$campaign_id = (int) $request['id'];
		$campaign    = $this->get_bundle_campaign( $campaign_id );

		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}

		$result = 'restore' === (string) $request['mode']
			? Wow_Bundle_Link_Service::restore_trashed_product( $campaign_id )
			: Wow_Bundle_Link_Service::create_and_attach(
				$campaign_id,
				array_filter( array( 'name' => (string) $request['name'] ) )
			);

		if ( is_wp_error( $result ) ) {
			return $this->with_status( $result );
		}

		$response = rest_ensure_response( $this->prepare_link_response( $campaign_id ) );
		$response->set_status( 'restore' === (string) $request['mode'] ? 200 : 201 );

		return $response;
	}

	/**
	 * DELETE - break the link and hand the product back as a simple product.
	 *
	 * Not a hard delete: `detach()` restores the price and type, keeping reviews, SEO and order history.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public function detach( $request ) {

		$campaign_id = (int) $request['id'];
		$campaign    = $this->get_bundle_campaign( $campaign_id );

		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}

		$result = Wow_Bundle_Link_Service::detach( $campaign_id );

		if ( is_wp_error( $result ) ) {
			return $this->with_status( $result );
		}

		return rest_ensure_response( $this->prepare_link_response( $campaign_id ) );
	}

	/**
	 * Load a campaign row and assert it is a `bundle_product` one.
	 *
	 * Otherwise `attach_existing()` would link a product to any campaign type.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return object|WP_Error
	 */
	private function get_bundle_campaign( $campaign_id ) {

		$row = $campaign_id ? Campaigns_DB::instance()->get_campaign_row( $campaign_id ) : null;

		if ( ! $row ) {
			return new WP_Error(
				'rest_campaign_not_found',
				__( 'Bundle not found.', 'revenue' ),
				array( 'status' => 404 )
			);
		}

		if ( 'bundle_product' !== $row->campaign_type ) {
			return new WP_Error(
				'revenue_bundle_wrong_campaign_type',
				__( 'Only Wow Bundles can be linked to a product.', 'revenue' ),
				array( 'status' => 400 )
			);
		}

		return $row;
	}

	/**
	 * Everything the builder needs to render the link, read back from the product itself.
	 *
	 * Price is read, not recomputed (`Wow_Bundle_Price_Sync` writes it); `max_price` is postmeta, off `WC_Data`.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array<string, mixed>
	 */
	private function prepare_link_response( $campaign_id ) {

		$row        = Campaigns_DB::instance()->get_campaign_row( $campaign_id );
		$product_id = $row ? absint( $row->product_id ) : 0;
		$product    = $product_id && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;

		// The builder blocks publishing on this, so every response that can change the link carries it.
		$state = Wow_Bundle_Link_Service::get_product_link_state( $campaign_id );

		if ( ! $product || ! $product->is_type( Product_Type_Registrar::PRODUCT_TYPE ) ) {
			return array(
				'linked'     => false,
				'product_id' => 0,
				'state'      => $state,
			);
		}

		return array(
			'linked'      => true,
			'product_id'  => $product_id,
			'state'       => $state,
			'origin'      => (string) get_post_meta( $product_id, '_revx_link_origin', true ),
			'name'        => $product->get_name(),
			'status'      => $product->get_status(),
			'permalink'   => get_permalink( $product_id ),
			'edit_url'    => get_edit_post_link( $product_id, 'raw' ),
			// The same is_purchasable() the storefront gates add-to-cart on.
			'purchasable' => $product->is_purchasable(),
			'price'       => array(
				'regular_price'     => $product->get_regular_price(),
				'sale_price'        => $product->get_sale_price(),
				'price'             => $product->get_price(),
				'max_regular_price' => (string) get_post_meta( $product_id, '_revx_max_regular_price', true ),
				'max_price'         => (string) get_post_meta( $product_id, '_revx_max_price', true ),
			),
			'content'     => Wow_Bundle_Content_Sync::read_product_content( $product_id ),
		);
	}

	/**
	 * Give a link-service error an HTTP status.
	 *
	 * The service returns bare `WP_Error`s (hooks and CLI call it too). Default 400; 409 for a request that lost a race.
	 *
	 * @param WP_Error $error Error from the link service.
	 * @return WP_Error
	 */
	private function with_status( WP_Error $error ) {

		$conflicts = array( 'revenue_bundle_already_linked', 'revenue_bundle_product_taken' );
		$data      = (array) $error->get_error_data();

		$data['status'] = isset( $data['status'] ) ? (int) $data['status'] : ( in_array( $error->get_error_code(), $conflicts, true ) ? 409 : 400 );

		$error->add_data( $data, $error->get_error_code() );

		return $error;
	}
}
