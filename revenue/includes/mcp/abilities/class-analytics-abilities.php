<?php
/**
 * Campaign performance tools.
 *
 * @package Revenue
 * @since   3.2.0
 */

namespace Revenue\Includes\MCP\Abilities;

use Revenue\Includes\MCP\Access;
use Revenue\Includes\MCP\Fields;
use Revenue\Includes\MCP\Rest_Gateway;
use Revenue\Includes\MCP\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Reports how campaigns perform, with the numbers the Analytics screen shows.
 *
 * Both tools read through the `revenue/v1/analytics` routes, so the figures
 * match the screen: impressions, add to cart and checkout counts from the
 * campaign analytics, orders and sales from WooCommerce orders that carry a
 * campaign.
 */
final class Analytics_Abilities {

	/**
	 * Report periods, as the Analytics screen offers them.
	 *
	 * @var string[]
	 */
	const PERIODS = array( 'today', 'yesterday', 'last_week', 'last_month', 'last_year', 'custom' );

	/**
	 * Return the tool definitions.
	 *
	 * @return array<string, array>
	 */
	public static function definitions(): array {
		return array(
			'revenue/get-campaign-performance' => array(
				'label'        => __( 'Get campaign performance', 'revenue' ),
				'description'  => __( 'Returns impressions, add to cart and checkout counts, orders, sales and average order value for one period, for all campaigns or one campaign, with the previous period of the same length and the growth between them. Money uses the store currency.', 'revenue' ),
				'operation'    => Access::READ,
				'input_schema' => Schema::object(
					array(
						'period'      => Schema::enum( __( 'Report period. last_week is the last 7 days and last_month the last 30 days, both including today. custom uses from and to. Defaults to last_month.', 'revenue' ), self::PERIODS ),
						'from'        => Schema::date( __( 'First day for the custom period, YYYY-MM-DD.', 'revenue' ) ),
						'to'          => Schema::date( __( 'Last day for the custom period, YYYY-MM-DD.', 'revenue' ) ),
						'campaign_id' => Schema::integer( __( 'Only this campaign. Leave out for every campaign.', 'revenue' ), 1 ),
					)
				),
				'callback'     => array( __CLASS__, 'performance' ),
			),
			'revenue/list-top-campaigns'       => array(
				'label'        => __( 'List top campaigns', 'revenue' ),
				'description'  => __( 'Lists campaigns by the sales they brought, highest first, with their order count, sales, daily sales of the last 7 days and whether sales are going up or down.', 'revenue' ),
				'operation'    => Access::READ,
				'input_schema' => Schema::object(
					array(
						'limit' => Schema::integer( __( 'Maximum number of campaigns. Defaults to 10.', 'revenue' ), 1, 50 ),
						'page'  => Schema::integer( __( 'Page of results, starting at 1.', 'revenue' ), 1, 1000 ),
					)
				),
				'callback'     => array( __CLASS__, 'top_campaigns' ),
			),
		);
	}

	/**
	 * Performance for one period.
	 *
	 * @param array $input Tool input.
	 * @return array|\WP_Error
	 */
	public static function performance( array $input ) {
		$period = (string) ( $input['period'] ?? 'last_month' );
		$range  = array( 'preset' => $period );
		if ( 'custom' === $period ) {
			$from = (string) ( $input['from'] ?? '' );
			$to   = (string) ( $input['to'] ?? '' );
			if ( '' === $from || '' === $to ) {
				return Fields::invalid( __( 'The custom period needs both from and to.', 'revenue' ) );
			}
			if ( $from > $to ) {
				return Fields::invalid( __( 'from must be on or before to.', 'revenue' ) );
			}
			$range['from'] = $from . ' 00:00:00';
			$range['to']   = $to . ' 23:59:59';
		}

		$params = array( 'range_query' => $range );
		if ( ! empty( $input['campaign_id'] ) ) {
			$params['campaign_id'] = (int) $input['campaign_id'];
		}

		$data = Rest_Gateway::request( 'GET', 'analytics/total', $params );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		return array(
			'period'      => $period,
			'campaign_id' => (int) ( $input['campaign_id'] ?? 0 ),
			'currency'    => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'current'     => (array) ( $data['current'] ?? array() ),
			'previous'    => (array) ( $data['previous'] ?? array() ),
			'growth'      => (array) ( $data['growth'] ?? array() ),
		);
	}

	/**
	 * Campaigns by sales.
	 *
	 * @param array $input Tool input.
	 * @return array|\WP_Error
	 */
	public static function top_campaigns( array $input ) {
		$data = Rest_Gateway::request(
			'GET',
			'analytics/most-performing',
			array(
				'per_page' => (int) ( $input['limit'] ?? 10 ),
				'paged'    => (int) ( $input['page'] ?? 1 ),
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$campaigns = array();
		foreach ( (array) ( $data['data'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$campaigns[] = array(
				'campaign_id' => (int) ( $row['campaign_id'] ?? 0 ),
				'name'        => wp_specialchars_decode( (string) ( $row['campaign_name'] ?? '' ), ENT_QUOTES ),
				'page'        => (string) ( $row['page'] ?? '' ),
				'orders'      => (int) ( $row['orders_count'] ?? 0 ),
				'sales'       => (float) ( $row['total_sales'] ?? 0 ),
				'daily_sales' => (array) ( $row['graph'] ?? array() ),
				'trend'       => (string) ( $row['trend'] ?? '' ),
			);
		}

		return array(
			'total'     => (int) ( $data['pagination']['total'] ?? count( $campaigns ) ),
			'currency'  => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'campaigns' => $campaigns,
		);
	}
}
