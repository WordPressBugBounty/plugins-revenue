<?php

/**
 * Campaign module map for cohesion and maintenance.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Campaigns;

use Revenue\Includes\Extensions\Extensions;
use Revenue\Includes\Extensions\Template_Presets\Presets;

defined( 'ABSPATH' ) || exit;

/**
 * Central map describing campaign module wiring.
 */
class Campaign_Module_Map {


	/**
	 * Request-level cache for the built module map.
	 *
	 * @var array<string,array<string,mixed>>|null
	 */
	private static ?array $map_cache = null;

	/**
	 * Standard in-page cart positions exposed in the campaign builder.
	 *
	 * @return string[]
	 */
	public static function default_cart_page_positions(): array {
		return array(
			'before_cart_table',
			'after_cart_table',
			'before_cart',
			'after_cart',
			'before_cart_totals',
			'after_cart_totals',
			'proceed_to_checkout',
		);
	}

	/**
	 * Flush the static map cache (for test isolation).
	 *
	 * @return void
	 */
	public static function flush_cache(): void {
		self::$map_cache = null;
	}

	/**
	 * Register free's own campaign types into the `campaign_types` registry.
	 * Called once, from `init_classes()`, before `revenue_register_extensions` fires.
	 *
	 * @return void
	 */
	public static function register_builtin_campaign_types(): void {
		$registry = Extensions::registry( 'campaign_types' );

		foreach ( self::builtin_definitions() as $campaign_type => $definition ) {
			if ( $registry->has( $campaign_type ) ) {
				continue;
			}

			$registry->register( $campaign_type, new Campaign_Type_Definition( $campaign_type, $definition ) );
		}
	}

	/**
	 * Free's built-in campaign type definitions, keyed by type.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function builtin_definitions(): array {
		return array(
			'volume_discount'            => array(
				'label'                             => _x( 'Volume Discount', 'Campaign Types', 'revenue' ),
				'type'                              => '\Revenue\Includes\Campaigns\Types\Volume_Discount_Campaign',
				'folder'                            => 'volume-discount',
				'templates'                         => array( 'template1' ),
				'trigger_types'                     => array(
					'specific_products',
				),
				'missing_trigger_ids_error_code'    => 'volume_trigger_ids_required',
				'missing_trigger_ids_error_message' => __(
					'Select at least one product before publishing this volume discount campaign.',
					'revenue'
				),
				'surfaces'                          => array(
					'product_page' => array(
						'before_add_to_cart_quantity',
						'before_add_to_cart_form',
						'after_add_to_cart_form',
						'before_single_product',
						'after_single_product',
						'before_single_product_summary',
						'after_single_product_summary',
						'rvex_below_the_product_price',
					),
				),
			),
			'buy_x_get_y'                => array(
				'label'                         => _x( 'Buy X Get Y Discount', 'Campaign Types', 'revenue' ),
				'type'                          => '\Revenue\Includes\Campaigns\Types\Buy_X_Get_Y_Campaign',
				'folder'                        => 'buy-x-get-y',
				'templates'                     => array( 'template1' ),
				'trigger_types'                 => array(
					'only_campaign_products',
					'campaign_plus_specific_products',
					'specific_products',
				),
				'trigger_option_key'            => __( 'X', 'revenue' ),
				'trigger_item_role'             => 'bxgy_x',
				// One X plus one Y is a valid offer, so only the combined quantity has to reach two.
				'campaign_product_requirements' => array(
					array(
						'mode'         => 'quantity_sum',
						'paths'        => array(
							array( 'campaign_settings', 'y_products' ),
						),
						'minimum'      => 1,
						'minimum_each' => 1,
						'error_code'   => 'bxgy_products_required',
						'message'      => __( 'Add at least one Customer Gets Y product before publishing.', 'revenue' ),
						'each_message' => __( 'Add at least one Customer Gets Y product before publishing.', 'revenue' ),
					),
				),
				'surfaces'                      => array(
					'product_page'  => array(
						'before_add_to_cart_form',
						'after_add_to_cart_form',
						'before_single_product',
						'after_single_product',
						'before_single_product_summary',
						'after_single_product_summary',
						'rvex_below_the_product_price',
					),
					'cart_page'     => self::default_cart_page_positions(),
					'checkout_page' => array(
						'before_checkout_form',
						'checkout_before_order_review',
						'review_order_before_payment',
						'review_order_after_payment',
						'after_checkout_form',
					),
					'thankyou_page' => array( 'before_thankyou', 'thankyou' ),
				),
			),
			'normal_discount'            => array(
				'label'                         => _x( 'Normal Discount', 'Campaign Types', 'revenue' ),
				'type'                          => '\Revenue\Includes\Campaigns\Types\Normal_Discount_Campaign',
				'folder'                        => 'normal-discount',
				'templates'                     => array( 'template1' ),
				'trigger_types'                 => array(
					'only_campaign_products',
					'campaign_plus_specific_products',
					'specific_products',
				),
				'trigger_option_key'            => __( 'Promotion', 'revenue' ),
				'campaign_product_requirements' => array(
					array(
						'path'       => array( 'campaign_settings', 'promotion_offers' ),
						'item_path'  => array( 'products' ),
						'mode'       => 'flatten',
						'minimum'    => 2,
						'error_code' => 'normal_discount_products_required',
						'message'    => __( 'Normal Discount requires at least two products in total before publishing.', 'revenue' ),
					),
				),
				'surfaces'                      => array(
					'product_page'  => array(
						'before_add_to_cart_form',
						'after_add_to_cart_form',
						'before_single_product',
						'after_single_product',
						'before_single_product_summary',
						'after_single_product_summary',
						'rvex_below_the_product_price',
					),
					'cart_page'     => self::default_cart_page_positions(),
					'checkout_page' => array(
						'before_checkout_form',
						'checkout_before_order_review',
						'review_order_before_payment',
						'review_order_after_payment',
						'after_checkout_form',
					),
					'thankyou_page' => array( 'before_thankyou', 'thankyou' ),
				),
			),
			'frequently_bought_together' => array(
				'label'                         => _x( 'Frequently Bought Together', 'Campaign Types', 'revenue' ),
				'type'                          => '\Revenue\Includes\Campaigns\Types\Frequently_Bought_Together_Campaign',
				'folder'                        => 'frequently-bought-together',
				'templates'                     => array( 'template1' ),
				'trigger_types'                 => array(
					'specific_products',
				),
				'campaign_product_requirements' => array(
					array(
						'path'              => array( 'campaign_settings', 'suggested_items' ),
						'item_path'         => array( 'suggested_product_list' ),
						'mode'              => 'configured_rows',
						'minimum'           => 1,
						'error_code'        => 'fbt_suggested_products_required',
						'message'           => __( 'Frequently Bought Together requires at least one suggested product before publishing.', 'revenue' ),
						// Only manual rows need a product picked; the other types pull theirs at runtime.
						'item_required_for' => array(
							'suggested_product_type' => 'specific_products',
						),
					),
				),
				'surfaces'                      => array(
					'product_page'  => array(
						'before_add_to_cart_form',
						'after_add_to_cart_form',
						'before_single_product',
						'after_single_product',
						'before_single_product_summary',
						'after_single_product_summary',
						'rvex_below_the_product_price',
					),
					'cart_page'     => self::default_cart_page_positions(),
					'checkout_page' => array(
						'before_checkout_form',
						'checkout_before_order_review',
						'review_order_before_payment',
						'review_order_after_payment',
						'after_checkout_form',
						'review_order_before_submit',
					),
					'thankyou_page' => array( 'before_thankyou', 'thankyou' ),
				),
			),
			// No `trigger_types`: this type isn't matched through the trigger/overlay pipeline, so nothing to validate.
			'bundle_product'             => array(
				'label'                         => _x( 'Bundle Product', 'Campaign Types', 'revenue' ),
				'type'                          => '\Revenue\Includes\Campaigns\Types\Bundle_Product_Campaign',
				'folder'                        => 'bundle-product',
				'default_surface'               => 'own_product_page',
				'trigger_item_role'             => 'bundle_product',
				'campaign_product_requirements' => array(
					array(
						'path'       => array( 'campaign_settings', 'products' ),
						'minimum'    => 2,
						'error_code' => 'bundle_product_products_required',
						'message'    => __( 'Bundle Product requires at least two bundle products before publishing.', 'revenue' ),
					),
					array(
						'mode'     => 'linked_product',
						'messages' => array(
							'none'    => array( 'bundle_product_product_required', __( 'This Bundle Product has no product yet. Save the bundle to create it, then publish.', 'revenue' ) ),
							'trashed' => array( 'bundle_product_product_trashed', __( 'This Bundle Product\'s product is in the trash. Restore it before publishing.', 'revenue' ) ),
							'deleted' => array( 'bundle_product_product_deleted', __( 'This Bundle Product\'s product was deleted. Create a new one before publishing.', 'revenue' ) ),
						),
					),
				),
				'surfaces'                      => array(
					'own_product_page' => array( 'own_product_page' ),
				),
			),
			// No `trigger_types`, same as `bundle_product`.
			'mix_match_product'          => array(
				'label'                         => _x( 'Mix Match Product', 'Campaign Types', 'revenue' ),
				'type'                          => '\Revenue\Includes\Campaigns\Types\Mix_Match_Product_Campaign',
				'folder'                        => 'mix-match-product',
				'default_surface'               => 'own_product_page',
				'trigger_item_role'             => 'mix_match_product',
				'campaign_product_requirements' => array(
					array(
						'mode'     => 'linked_product',
						'messages' => array(
							'none'    => array( 'mix_match_product_product_required', __( 'This Mix Match Product has no product yet. Save the bundle to create it, then publish.', 'revenue' ) ),
							'trashed' => array( 'mix_match_product_product_trashed', __( 'This Mix Match Product\'s product is in the trash. Restore it before publishing.', 'revenue' ) ),
							'deleted' => array( 'mix_match_product_product_deleted', __( 'This Mix Match Product\'s product was deleted. Create a new one before publishing.', 'revenue' ) ),
						),
					),
				),
				'surfaces'                      => array(
					'own_product_page' => array( 'own_product_page' ),
				),
			),
		);
	}

	/**
	 * Return canonical campaign module map.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function all(): array {

		if ( null !== self::$map_cache ) {
			return self::$map_cache;
		}

		// Some consumers run on `init` before our priority-11 registration; registering here too (idempotent) keeps the registry populated.
		self::register_builtin_campaign_types();
		Presets::register_builtin();

		$map = array();
		foreach ( Extensions::registry( 'campaign_types' )->all() as $campaign_type => $entry ) {
			$map[ $campaign_type ] = $entry->definition();
		}

		foreach ( $map as $campaign_type => $definition ) {
			$folder             = (string) ( $definition['folder'] ?? str_replace( '_', '-', $campaign_type ) );
			$physical_templates = array_values( array_filter( array_map( 'sanitize_key', (array) ( $definition['templates'] ?? array( 'template1' ) ) ) ) );
			$preset_ids         = array_values( array_unique( array_filter( array_map( 'sanitize_key', array_merge( Presets::ids_for_type( $campaign_type ), (array) ( $definition['template_presets'] ?? array() ) ) ) ) ) );

			if ( empty( $physical_templates ) ) {
				$physical_templates = array( 'template1' );
			}
			if ( empty( $preset_ids ) ) {
				$preset_ids = $physical_templates;
			}

			$map[ $campaign_type ]['templates']        = $physical_templates;
			$map[ $campaign_type ]['template_presets'] = $preset_ids;
			$map[ $campaign_type ]['template']         = REVENUE_PATH . 'includes/templates/campaigns/' . $folder . '/' . $physical_templates[0] . '.php';
		}

		self::$map_cache = apply_filters( 'revenue_campaign_module_map', $map );
		return self::$map_cache;
	}

	public static function get( string $campaign_type ): array {
		$campaign_type = sanitize_key( $campaign_type );
		$map           = self::all();
		return is_array( $map[ $campaign_type ] ?? null ) ? $map[ $campaign_type ] : array();
	}

	public static function handler_map(): array {
		$handlers = array();
		foreach ( self::all() as $campaign_type => $definition ) {
			$handlers[ $campaign_type ] = (string) ( $definition['type'] ?? '' );
		}
		return array_filter( $handlers );
	}

	public static function campaign_types_for_surface( string $surface ): array {
		$surface = sanitize_key( $surface );
		$types   = array();
		foreach ( self::all() as $campaign_type => $definition ) {
			if ( isset( $definition['surfaces'][ $surface ] ) ) {
				$types[] = $campaign_type;
			}
		}
		return $types;
	}

	public static function surface_positions(): array {
		$positions = array(
			'product_page'  => array(),
			'cart_page'     => array(),
			'checkout_page' => array(),
			'thankyou_page' => array(),
		);

		foreach ( self::all() as $definition ) {
			foreach ( (array) ( $definition['surfaces'] ?? array() ) as $surface => $surface_positions ) {
				$positions[ $surface ] = array_values(
					array_unique(
						array_merge(
							(array) ( $positions[ $surface ] ?? array() ),
							(array) $surface_positions
						)
					)
				);
			}
		}

		return array_filter( $positions );
	}

	public static function template_folder( string $campaign_type ): string {
		$definition = self::get( $campaign_type );
		return (string) ( $definition['folder'] ?? str_replace( '_', '-', sanitize_key( $campaign_type ) ) );
	}

	public static function resolve_template_id( array $campaign ): string {
		$campaign_type = sanitize_key( (string) ( $campaign['campaign_type'] ?? '' ) );
		$definition    = self::get( $campaign_type );
		$supported     = array_map( 'sanitize_key', (array) ( $definition['template_presets'] ?? $definition['templates'] ?? array( 'template1' ) ) );
		$template_id   = sanitize_key( (string) ( $campaign['template_id'] ?? '' ) );

		if ( in_array( $template_id, $supported, true ) ) {
			return $template_id;
		}

		return (string) ( $supported[0] ?? 'template1' );
	}

	public static function resolve_template_file_id( array $campaign ): string {
		$campaign_type = sanitize_key( (string) ( $campaign['campaign_type'] ?? '' ) );
		$definition    = self::get( $campaign_type );
		$supported     = array_map( 'sanitize_key', (array) ( $definition['templates'] ?? array( 'template1' ) ) );
		$template_file = sanitize_key( (string) ( $campaign['template_file'] ?? '' ) );
		$template_id   = self::resolve_template_id( $campaign );

		// Respect explicit physical template file when supplied.
		if ( in_array( $template_file, $supported, true ) ) {
			return $template_file;
		}

		$template_file_map = is_array( $definition['template_file_map'] ?? null ) ? $definition['template_file_map'] : array();
		$mapped_file       = sanitize_key( (string) ( $template_file_map[ $template_id ] ?? '' ) );
		if ( in_array( $mapped_file, $supported, true ) ) {
			return $mapped_file;
		}

		// Allow legacy payloads where template_id is already a physical template id.
		if ( in_array( $template_id, $supported, true ) ) {
			return $template_id;
		}

		// Heuristic fallback: "grid" presets map to template2 when available.
		if ( in_array( 'template2', $supported, true ) && false !== strpos( $template_id, 'grid' ) ) {
			return 'template2';
		}

		return (string) ( $supported[0] ?? 'template1' );
	}
}
