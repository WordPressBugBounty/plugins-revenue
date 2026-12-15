<?php
/**
 * Initialize this version of the REST API.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Rest;

use Revenue\Includes\Traits\SingletonTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Class responsible for loading the REST API and all REST API namespaces.
 */
class Rest {
	use SingletonTrait;

	/**
	 * REST API namespaces and endpoints.
	 *
	 * @var array
	 */
	protected $controllers = array();

	/**
	 * Hook into WordPress ready to init the REST API as needed.
	 */
	public function init() {
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ), 10 );
		add_filter( 'woocommerce_rest_product_object_query', array( $this, 'filter_selectable_stock' ), 10, 2 );
		add_filter( 'woocommerce_rest_product_variation_object_query', array( $this, 'filter_selectable_stock' ), 10, 2 );
	}

	/**
	 * Include in-stock and backordered items in the campaign picker before pagination.
	 *
	 * @param array            $args    WooCommerce collection query arguments.
	 * @param \WP_REST_Request $request WooCommerce collection request.
	 * @return array
	 */
	public function filter_selectable_stock( array $args, \WP_REST_Request $request ): array {
		if ( '1' !== $request->get_param( 'revenue_selectable_stock' ) ) {
			return $args;
		}

		$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Matches WooCommerce's stock-status filter before pagination.
			'relation' => 'AND',
			$args['meta_query'] ?? array(),
			array(
				'key'     => '_stock_status',
				'value'   => array( 'instock', 'onbackorder' ),
				'compare' => 'IN',
			),
		);

		return $args;
	}

	/**
	 * Register REST API routes.
	 */
	public function register_rest_routes() {
		$namespace   = 'revenue/v1';
		$controllers = array(
			'campaigns'        => \Revenue\Includes\Rest\Campaign_Rest::class,
			'legacy_campaigns' => \Revenue\Includes\Rest\Legacy_Campaign_Rest::class,
			'wow_bundle'       => \Revenue\Includes\Rest\Wow_Bundle_Rest::class,
			'wow_mix_match'    => \Revenue\Includes\Rest\Wow_Mix_Match_Rest::class,
			'analytics'        => \Revenue\Includes\Rest\Analytics_Rest::class,
			'settings'         => \Revenue\Includes\Rest\Settings_Rest::class,
			'fbt_preview'      => \Revenue\Includes\Rest\Fbt_Preview_Rest::class,
			'view_preferences' => \Revenue\Includes\Rest\View_Preferences_Rest::class,
			'hello_bar'        => \Revenue\Includes\Rest\Hello_Bar_Rest::class,
		);

		foreach ( $controllers as $key => $controller_class ) {
			if ( ! isset( $this->controllers[ $namespace ][ $key ] ) ) {
				$this->controllers[ $namespace ][ $key ] = $this->get_controller_instance( $controller_class );
			}

			if ( method_exists( $this->controllers[ $namespace ][ $key ], 'register_routes' ) ) {
				$this->controllers[ $namespace ][ $key ]->register_routes();
			}
		}
	}

	/**
	 * Get controller instance.
	 *
	 * @param string $controller_class Controller class name.
	 * @return object
	 */
	protected function get_controller_instance( $controller_class ) {
		if ( method_exists( $controller_class, 'instance' ) ) {
			return $controller_class::instance();
		}
		return new $controller_class();
	}
}
