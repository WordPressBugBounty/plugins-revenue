<?php
/**
 * REST API: Revenue_Analytics_REST_Controller class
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
 * Controller for Revenue Analytics REST API endpoints.
 */
class Analytics_Rest extends WP_REST_Controller {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->namespace = 'revenue/v1';
		$this->rest_base = 'analytics';
	}

	/**
	 * Register the routes for the objects of the controller.
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/total',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_total_stats' ),
					'permission_callback' => array( $this, 'get_analytics_permissions_check' ),
					'args'                => $this->range_args() + array(
						'data_keys' => array(
							'type'     => 'array',
							'maxItems' => 12,
							'items'    => array(
								'type'      => 'string',
								'maxLength' => 64,
							),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/sales-data-stats',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_sales_data_stats' ),
					'permission_callback' => array( $this, 'get_analytics_permissions_check' ),
					'args'                => $this->range_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/most-performing',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_most_performing_stats' ),
					'permission_callback' => array( $this, 'get_analytics_permissions_check' ),
					'args'                => $this->pagination_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/recent-orders',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_recent_order_stats' ),
					'permission_callback' => array( $this, 'get_analytics_permissions_check' ),
					'args'                => $this->pagination_args(),
				),
			)
		);
	}

	private function range_args(): array {
		$date = array(
			'type'    => 'string',
			'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$',
		);
		return array(
			'campaign_id' => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'range_query' => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'preset' => array(
						'type' => 'string',
						'enum' => array( 'today', 'yesterday', 'last_week', 'last_month', 'last_year', 'custom' ),
					),
					'from'   => $date,
					'to'     => $date,
				),
			),
		);
	}

	private function pagination_args(): array {
		return array(
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
			),
			'paged'    => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => intdiv( PHP_INT_MAX, 100 ),
			),
		);
	}

	public function get_analytics_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_not_logged_in', __( 'You must be logged in to view analytics.', 'revenue' ), array( 'status' => 401 ) );
		}
		if ( ! revenue()->is_user_allowed_to_revenue_analytics() ) {
			return new WP_Error( 'rest_forbidden', __( 'You do not have permission to view analytics.', 'revenue' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Retrieves total statistics.
	 */
	public function get_total_stats( $request ) {
		$results = revenue()->analytics_report->get_total_stats_data( $request );
		return rest_ensure_response( $results );
	}

	/**
	 * Retrieves sales and data statistics (datewise sales and order count).
	 */
	public function get_sales_data_stats( $request ) {
		$date_range = revenue()->analytics_report->get_date_range_from_request( $request );
		if ( is_wp_error( $date_range ) ) {
			return $date_range;
		}
		$data_keys  = array( 'total_sales', 'orders_count' );

		$results = revenue()->analytics_report->fetch_and_process_data(
			$request,
			$date_range['start'],
			$date_range['end'],
			$data_keys,
			true,  // $have_order_stats_keys
			false, // $have_campaign_stats_keys
			true   // $is_datewise
		);

		// Format the response to strictly contain only date, total_sales, and orders_count
		$filtered_results = array();
		foreach ( (array) $results as $row ) {
			$filtered_results[] = array(
				'date'         => $row['date'] ?? '',
				'total_sales'  => floatval( $row['total_sales'] ?? 0 ),
				'orders_count' => intval( $row['orders_count'] ?? 0 ),
			);
		}

		return rest_ensure_response( $filtered_results );
	}

	/**
	 * Retrieves most performing stats.
	 */
	public function get_most_performing_stats( $request ) {
		$results = revenue()->analytics_report->get_most_performing_stats_data( $request );
		return rest_ensure_response( $results );
	}

	/**
	 * Retrieves recent order stats.
	 */
	public function get_recent_order_stats( $request ) {
		$per_page     = isset( $request['per_page'] ) ? intval( $request['per_page'] ) : 10;
		$current_page = isset( $request['paged'] ) ? absint( $request['paged'] ) : 1;
		$offset       = ( $current_page - 1 ) * $per_page;
		$use_hpos     = revenue()->is_custom_orders_table_usages_enabled();

		$results = \Revenue\Includes\DB\Analytics_DB::instance()->get_recent_order_stats_rows(
			$per_page,
			$offset,
			$use_hpos
		);

		foreach ( $results as $key => $item ) {
			$order = wc_get_order( $item->order_id );
			if ( $order && current_user_can( 'edit_shop_order', $order->get_id() ) ) {
				$results[ $key ]->edit_order_url = $order->get_edit_order_url();
			}
		}

		$total = \Revenue\Includes\DB\Analytics_DB::instance()->get_recent_order_stats_count( $use_hpos );

		$response = array(
			'data'       => $results,
			'pagination' => array(
				'total'    => $total,
				'per_page' => $per_page,
				'paged'    => $current_page,
			),
		);
		return rest_ensure_response( $response );
	}
}
