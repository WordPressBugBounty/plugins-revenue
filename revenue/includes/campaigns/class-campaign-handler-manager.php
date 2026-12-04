<?php

/**
 * Campaign handler manager.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Campaigns;

use Revenue\Includes\Campaigns\Campaign_Module_Map;

defined( 'ABSPATH' ) || exit;

/**
 * Manager for campaign handlers.
 * Consolidates resolution, mapping, orchestration, and schema configuration.
 */
class Campaign_Handler_Manager {


	/**
	 * Get type-to-handler map.
	 *
	 * @return array
	 */
	public static function get_type_map() {
		return Campaign_Module_Map::handler_map();
	}

	/**
	 * Get all campaign type labels.
	 *
	 * @return array
	 */
	public static function get_campaign_types() {
		$types = array();
		foreach ( Campaign_Module_Map::all() as $campaign_type => $definition ) {
			$types[ $campaign_type ] = (string) ( $definition['label'] ?? $campaign_type );
		}
		return apply_filters( 'revenue_campaign_types', $types );
	}

	/**
	 * Get campaign type display name by key.
	 *
	 * @param string $campaign_key Campaign type key.
	 * @return string|null
	 */
	public static function get_campaign_type_name( $campaign_key ) {
		$types = self::get_campaign_types();
		return isset( $types[ $campaign_key ] ) ? $types[ $campaign_key ] : null;
	}

	/**
	 * Get the default placement for a given campaign type.
	 *
	 * @param string|false $campaign_type Campaign type key, or false for all.
	 * @return array|string
	 */
	public static function get_campaign_default_placement( $campaign_type = false ) {
		$data = array();
		foreach ( Campaign_Module_Map::all() as $type => $definition ) {
			$surfaces      = array_keys( (array) ( $definition['surfaces'] ?? array() ) );
			$data[ $type ] = (string) ( $definition['default_surface'] ?? $surfaces[0] ?? 'product_page' );
		}

		$data = apply_filters( 'revenue_get_campaign_default_placement', $data );
		return $campaign_type ? ( $data[ $campaign_type ] ?? 'product_page' ) : $data;
	}


	/**
	 * Resolve which campaign wins when two land in the same anchor slot.
	 *
	 * Higher resolves first. Fixed per type, so it lives here, not on the campaign row.
	 *
	 * @param string|false $campaign_type Campaign type key, or false for the whole map.
	 * @return array|int
	 */
	public static function get_campaign_priority( $campaign_type = false ) {
		$data = array(
			// Offer builders. The shopper acts on these at the add to cart button.
			'mix_match_product'          => 30,
			'bundle_product'             => 30,
			'frequently_bought_together' => 30,

			// Incentives that change what the shopper buys.
			'volume_discount'            => 20,
			'buy_x_get_y'                => 20,
			'normal_discount'            => 20,
		);

		$data = apply_filters( 'revenue_get_campaign_priority', $data );
		return $campaign_type ? (int) ( $data[ $campaign_type ] ?? 0 ) : $data;
	}


	/**
	 * Resolve type handler instance.
	 *
	 * @param string $type Campaign type.
	 * @return Abstract_Campaign|null
	 */
	public static function resolve_handler( $type ) {
		$map = self::get_type_map();

		if ( ! isset( $map[ $type ] ) ) {
			return null;
		}

		$handler_class = $map[ $type ];

		if ( ! class_exists( $handler_class ) ) {
			return null;
		}

		return method_exists( $handler_class, 'instance' ) ? $handler_class::instance() : new $handler_class();
	}


	/**
	 * Resolve campaign handler from campaign data.
	 *
	 * @param array|object $campaign Campaign data.
	 * @return Abstract_Campaign|null
	 */
	public static function resolve_campaign_handler( $campaign ) {
		$type = '';

		if ( is_array( $campaign ) && isset( $campaign['campaign_type'] ) ) {
			$type = $campaign['campaign_type'];
		} elseif ( is_object( $campaign ) && isset( $campaign->campaign_type ) ) {
			$type = $campaign->campaign_type;
		}

		return self::resolve_handler( $type );
	}

	/**
	 * Boot runtime hooks for all supported campaign types.
	 *
	 * @return void
	 */
	public static function bootstrap_runtime_handlers() {
		$active_types = \Revenue\Includes\Services\Campaign_Service::instance()->get_active_campaign_types();

		foreach ( $active_types as $type ) {
			try {
				$handler = self::resolve_handler( $type );
				if ( $handler ) {
					$handler->register_runtime_hooks();
				}
			} catch ( \Exception $e ) {
				continue;
			}
		}
	}


	/**
	 * Get campaign shortcode tag.
	 *
	 * @return string
	 */
	public static function get_campaign_shortcode_tag() {
		return apply_filters( 'revenue_get_campaign_shortcode_tag', 'revenue_campaign' );
	}
}
