<?php
/**
 * Store overview tool.
 *
 * @package Revenue
 * @since   3.2.0
 */

namespace Revenue\Includes\MCP\Abilities;

use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\MCP\Access;
use Revenue\Includes\MCP\Campaign_Types;
use Revenue\Includes\MCP\Pro_Features;
use Revenue\Includes\MCP\Schema;
use Revenue\Includes\MCP\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Gives an AI assistant the store context it needs before making changes.
 */
final class Store_Abilities {

	/**
	 * Return the tool definitions.
	 *
	 * @return array<string, array>
	 */
	public static function definitions(): array {
		return array(
			'revenue/get-store-overview' => array(
				'label'        => __( 'Get the WowRevenue store overview', 'revenue' ),
				'description'  => __( 'Returns the store currency, today\'s date in the store timezone, how many campaigns exist and are live, and every campaign type this store can use with its pages, positions, show_on values, templates and discount types. Includes current Pro status, an informational Pro feature catalogue and support guidance for features WowRevenue does not include. Call this first to understand the store, and again when asked about feature availability.', 'revenue' ) . ' ' . Pro_Features::instructions() . ' ' . Support::instructions(),
				'operation'    => Access::READ,
				'input_schema' => Schema::no_input(),
				'callback'     => array( __CLASS__, 'overview' ),
			),
		);
	}

	/**
	 * Build the overview.
	 *
	 * @return array
	 */
	public static function overview(): array {
		$types = array();
		foreach ( Campaign_Types::of_group( Campaign_Types::GROUP_CAMPAIGN ) as $type => $definition ) {
			$types[] = self::describe_type( $type, $definition ) + array(
				'campaigns'      => self::count( $type, '' ),
				'live_campaigns' => self::count( $type, 'publish' ),
			);
		}

		$overview = array(
			'store_name'      => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
			'revenue_version' => REVENUE_VER,
			'currency'        => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'currency_symbol' => function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) : '',
			'timezone'        => wp_timezone_string(),
			'today'           => wp_date( 'Y-m-d' ),
			'ai_access_level' => Access::level(),
			'discount_types'  => Campaign_Types::discount_types(),
			'campaign_types'  => $types,
			'pro'             => Pro_Features::overview(),
			'support'         => Support::overview(),
		);

		/**
		 * Filters the store overview the AI tools return.
		 *
		 * Extensions add a summary of what their tools manage.
		 *
		 * @since 3.2.0
		 *
		 * @param array $overview Overview.
		 */
		return (array) apply_filters( 'revenue_mcp_store_overview', $overview );
	}

	/**
	 * Describe one campaign type.
	 *
	 * @param string $type       Campaign type.
	 * @param array  $definition Type definition.
	 * @return array
	 */
	public static function describe_type( string $type, array $definition ): array {
		$out = array(
			'type'        => $type,
			'label'       => (string) $definition['label'],
			'description' => (string) $definition['description'],
			'own_product' => ! empty( $definition['product_backed'] ),
			'settings'    => array_keys( (array) $definition['fields'] ),
			'templates'   => Campaign_Types::templates( $type ),
		);
		if ( ! empty( $definition['placements'] ) ) {
			$out['pages'] = Campaign_Types::surfaces( $type );
		}
		if ( ! empty( $definition['targets'] ) ) {
			$out['show_on'] = Campaign_Types::trigger_descriptions( $type );
		}
		return $out;
	}

	/**
	 * Count v3 campaigns of a type.
	 *
	 * @param string $type   Campaign type.
	 * @param string $status Status, or empty for any.
	 * @return int
	 */
	private static function count( string $type, string $status ): int {
		$where = ' WHERE c.campaign_type = %s AND NOT ' . \Revenue\Includes\Legacy_V2\Legacy_V2_Router::legacy_version_sql( 'c.campaign_version' );
		$args  = array( $type );
		if ( '' !== $status ) {
			$where .= ' AND c.campaign_status = %s';
			$args[] = $status;
		}
		return Campaigns_DB::instance()->count_campaigns_by_where( $where, $args );
	}
}
