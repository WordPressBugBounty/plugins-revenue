<?php
/**
 * FBT builder preview REST API.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Rest;

use WP_Error;
use WP_REST_Controller;
use WP_REST_Server;
use Revenue\Includes\Services\Campaign_Service;
use Revenue\Includes\Templates\Template_Data\Frequently_Bought_Together_Template_Data;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves FBT preview items for the campaign builder using the storefront view model.
 */
class Fbt_Preview_Rest extends WP_REST_Controller {

	/**
	 * Endpoint namespace.
	 *
	 * @var string
	 */
	protected $namespace = 'revenue/v1';

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'fbt';

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/preview-items',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview_items' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'context_product_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
							'validate_callback' => static function ( $value ) {
								return (int) $value > 0;
							},
						),
						'campaign_id'        => array(
							'type'              => 'integer',
							'required'          => false,
							'sanitize_callback' => 'absint',
						),
						'campaign'           => $this->campaign_argument(),
					),
				),
			)
		);
	}

	/**
	 * Describe the Free editor's preview input, including incomplete drafts.
	 *
	 * @return array
	 */
	private function campaign_argument(): array {
		if ( 'revenue/v1' !== $this->namespace ) {
			return array( 'type' => 'object' );
		}

		$argument                      = $this->campaign_schema( true );
		$argument['validate_callback'] = 'rest_validate_request_arg';
		$argument['sanitize_callback'] = function ( $value ) {
			return rest_sanitize_value_from_schema( $value, $this->campaign_schema( false ), 'campaign' );
		};
		return $argument;
	}

	/**
	 * The picker also sends display fields. Validate preview inputs and strip
	 * display-only fields from the draft before PHP combines it with saved data.
	 *
	 * @param bool $allow_extra Whether to tolerate additional picker fields.
	 * @return array
	 */
	private function campaign_schema( bool $allow_extra ): array {
		$object = static function ( array $properties ) use ( $allow_extra ): array {
			return array(
				'type'                 => 'object',
				'additionalProperties' => $allow_extra,
				'properties'           => $properties,
			);
		};
		$list = static function ( array $item ): array {
			return array(
				'type'     => 'array',
				'maxItems' => 1000,
				'items'    => $item,
			);
		};
		$integer = array( 'type' => 'integer', 'minimum' => 0 );
		$number  = array( 'type' => 'number', 'minimum' => 0 );
		$key     = array( 'type' => 'string', 'pattern' => '^[a-z0-9_-]*$', 'maxLength' => 80 );
		$flag    = array( 'type' => 'boolean' );
		$discount = array(
			'discount_type'  => $key,
			'discount_value' => $number,
		);
		$product = $object(
			$discount + array(
				'id'                    => $integer,
				'product_id'            => $integer,
				'variation_id'          => $integer,
				'quantity'              => $integer,
				'sort_order'            => $integer,
				'is_checked'            => $flag,
				'is_context_product'    => $flag,
				'is_suggested'          => $flag,
				'allowed_variation_ids' => $list( $integer ),
			)
		);
		$suggestions = $list(
			$object(
				array(
					'id'                     => $integer,
					'suggested_product_type' => $key,
					'suggested_product_list' => $list( $product ),
					'min_co_orders'          => $integer,
					'limit'                  => $integer,
					'sort_order'             => $integer,
				)
			)
		);
		$settings = $object(
			array(
				'products'                       => $list( $product ),
				'extra_products'                 => $list( $product ),
				'suggested_items'                => $suggestions,
				'trigger_settings'               => $object( array( 'trigger_ids' => $list( $integer ) ) ),
				'offer_all'                      => $object( array( 'offer_type' => $key, 'offer_value' => $number ) ),
				'offer_on_main_products_enabled' => $flag,
				'main_products_required_enabled' => $flag,
				'gift_qualifying_min_quantity'    => $integer,
				'allow_quantity'                 => $flag,
				'pricing_basis'                  => array( 'type' => 'string', 'enum' => array( 'active_price', 'regular_price' ) ),
				'fbt_default_selection'          => array( 'type' => 'string', 'enum' => array( 'all', 'single' ) ),
			)
		);

		return $object(
			array(
				'campaign_settings'         => $settings,
				'campaign_trigger_relation' => $key,
				'campaign_trigger_type'     => $key,
				'campaign_trigger_items'    => $list(
					$object(
						array(
							'id'            => $integer,
							'trigger_id'    => $integer,
							'item_id'       => $integer,
							'item_quantity' => $integer,
							'item_type'     => $key,
						)
					)
				),
			)
		);
	}

	/**
	 * Permission check for preview resolution.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_not_logged_in',
				__( 'You must be logged in to perform this action.', 'revenue' ),
				array( 'status' => 401 )
			);
		}

		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to perform this action.', 'revenue' ),
				array( 'status' => 403 )
			);
		}

		$nonce = $request->get_param( 'security' ) ?: $request->get_header( 'X-Revenue-Nonce' );
		if ( $nonce && ! wp_verify_nonce( $nonce, 'revenue-dashboard' ) ) {
			return new WP_Error(
				'rest_nonce_invalid',
				__( 'Invalid security token. Please refresh the page.', 'revenue' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Resolve preview items for the builder.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview_items( $request ) {
		$context_product_id = (int) $request->get_param( 'context_product_id' );
		if ( $context_product_id <= 0 ) {
			return new WP_Error(
				'revenue_fbt_invalid_context',
				__( 'A valid context product is required.', 'revenue' ),
				array( 'status' => 400 )
			);
		}

		if ( ! function_exists( 'wc_get_product' ) ) {
			return new WP_Error(
				'revenue_fbt_wc_missing',
				__( 'WooCommerce is not available.', 'revenue' ),
				array( 'status' => 500 )
			);
		}

		$context_product = wc_get_product( $context_product_id );
		if ( ! ( $context_product instanceof \WC_Product ) ) {
			return new WP_Error(
				'revenue_fbt_invalid_product',
				__( 'Context product could not be loaded.', 'revenue' ),
				array( 'status' => 404 )
			);
		}

		$campaign = $this->resolve_campaign_payload( $request );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}

		$model = Frequently_Bought_Together_Template_Data::build_for_context(
			$campaign,
			$context_product_id
		);

		$settings = is_array( $model['campaign_settings'] ?? null ) ? $model['campaign_settings'] : array();

		$with_preselected = function ( $item ) {
			if ( is_array( $item ) && ! isset( $item['preselected'] ) && isset( $item['is_checked'] ) ) {
				$item['preselected'] = (bool) $item['is_checked'];
			}
			return $item;
		};

		return rest_ensure_response(
			array(
				'context_product_id' => $context_product_id,
				'items'              => array_values( array_map( $with_preselected, (array) ( $settings['items'] ?? array() ) ) ),
				'extras'             => array_values( array_map( $with_preselected, (array) ( $settings['extras'] ?? array() ) ) ),
			)
		);
	}

	/**
	 * Clamp the payload to free capabilities.
	 *
	 * Extensions can override this to resolve their own sources.
	 *
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	protected function clamp_for_free( array $campaign ): array {
		return $campaign;
	}

	/**
	 * Load campaign payload from ID and/or inline draft body.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return array|\WP_Error
	 */
	protected function resolve_campaign_payload( $request ) {
		$campaign_id = (int) $request->get_param( 'campaign_id' );
		$inline      = $request->get_param( 'campaign' );
		$inline      = is_array( $inline ) ? $inline : array();

		$campaign = array();

		if ( $campaign_id > 0 ) {
			$loaded = Campaign_Service::instance()->get_campaign_data( $campaign_id );
			if ( empty( $loaded ) || ! is_array( $loaded ) ) {
				return new WP_Error(
					'revenue_fbt_campaign_not_found',
					__( 'Bundle could not be loaded.', 'revenue' ),
					array( 'status' => 404 )
				);
			}
			$campaign = $loaded;
		}

		if ( ! empty( $inline ) ) {
			if ( ! empty( $inline['campaign_settings'] ) && is_array( $inline['campaign_settings'] ) ) {
				// Explicitly handle products/suggested_items/extra_products as arrays
				// even when empty (array_replace_recursive doesn't replace with empty array)
				// Also handle when key is present but explicitly empty (all products removed)
				$inline_settings = $inline['campaign_settings'];
				$saved_settings  = (array) ( $campaign['campaign_settings'] ?? array() );

				foreach ( array( 'products', 'suggested_items', 'extra_products' ) as $key ) {
					if ( array_key_exists( $key, $inline_settings ) ) {
						// Key exists in inline - replace with inline value (even if empty array)
						$saved_settings[ $key ] = array_values( (array) $inline_settings[ $key ] );
					}
				}

				// For other settings, use array_replace_recursive
				$other_inline = $inline_settings;
				foreach ( array( 'products', 'suggested_items', 'extra_products' ) as $key ) {
					unset( $other_inline[ $key ] );
				}
				$campaign['campaign_settings'] = array_replace_recursive( $saved_settings, $other_inline );
			}

			foreach ( array( 'campaign_trigger_relation', 'campaign_trigger_items', 'campaign_trigger_type' ) as $key ) {
				if ( isset( $inline[ $key ] ) ) {
					$campaign[ $key ] = $inline[ $key ];
				}
			}

			if ( empty( $campaign['campaign_type'] ) ) {
				$campaign['campaign_type'] = 'frequently_bought_together';
			}
		}

		$campaign = $this->clamp_for_free( $campaign );

		if ( empty( $campaign['campaign_settings'] ) || ! is_array( $campaign['campaign_settings'] ) ) {
			return new WP_Error(
				'revenue_fbt_missing_settings',
				__( 'Bundle settings are required for preview.', 'revenue' ),
				array( 'status' => 400 )
			);
		}

		if ( empty( $campaign['id'] ) && $campaign_id > 0 ) {
			$campaign['id'] = $campaign_id;
		}

		return $campaign;
	}
}
