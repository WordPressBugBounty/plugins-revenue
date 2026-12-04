<?php
/**
 * Analytics Report Service
 *
 * @package Revenue
 */

namespace Revenue\Includes\Services;

use DateTime;
use Revenue\Includes\Traits\SingletonTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Class Analytics_Report_Service
 * Handles complex reporting and statistical calculations for the REST API and dashboard.
 */
class Analytics_Report_Service {
	use SingletonTrait;

	/**
	 * Get Instance.
	 *
	 * @return Analytics_Report_Service
	 */
	public static function instance() {
		return self::get_instance();
	}

	/**
	 * Fetches and processes analytics and order data based on the provided parameters.
	 */
	public function fetch_and_process_data( $request, $start_date, $end_date, $data_keys, $have_order_stats_keys, $have_campaign_stats_keys, $is_datewise ) {
		$results        = array();
		$campaign_stats = array();
		$order_stats    = array();

		if ( $have_campaign_stats_keys ) {
			$campaign_stats = $this->get_campaign_analytics_data( $request, $start_date, $end_date );
		}

		if ( $have_order_stats_keys ) {
			$order_stats = $this->get_order_stats_data( $request, $start_date, $end_date );
		}

		if ( $is_datewise ) {
			$results = $this->get_datewise_analytics_data( $request, $start_date, $end_date, $campaign_stats, $order_stats, $data_keys );
		} else {
			$results = $this->get_aggregated_analytics_data( $request, $campaign_stats, $order_stats );
		}

		return $results;
	}

	/**
	 * Retrieves campaign analytics data.
	 */
	public function get_campaign_analytics_data( $request, $start = false, $end = false ) {
		$campaign_id = isset( $request['campaign_id'] ) ? absint( $request['campaign_id'] ) : 0;

		$start_date = ( $start && $end ) ? $start->format( 'Y-m-d' ) : '';
		$end_date   = ( $start && $end ) ? $end->format( 'Y-m-d' ) : '';

		return \Revenue\Includes\DB\Analytics_DB::instance()->get_campaign_analytics_sums_by_date( $campaign_id, $start_date, $end_date );
	}

	/**
	 * Retrieves order statistics data.
	 */
	public function get_order_stats_data( $request, $start = false, $end = false ) {
		$campaign_id = isset( $request['campaign_id'] ) ? absint( $request['campaign_id'] ) : 0;

		$start_date = ( $start && $end ) ? $start->format( 'Y-m-d 00:00:00' ) : '';
		$end_date   = ( $start && $end ) ? $end->format( 'Y-m-d 23:59:59' ) : '';

		return \Revenue\Includes\DB\Analytics_DB::instance()->get_order_stats_grouped_by_date(
			$campaign_id,
			$start_date,
			$end_date,
			revenue()->is_custom_orders_table_usages_enabled()
		);
	}

	/**
	 * Aggregates analytics data date-wise.
	 */
	public function get_datewise_analytics_data( $request, $start_date, $end_date, $campaign_stats, $order_stats, $data_keys = array() ) {
		$results = array();
		$dates   = array();

		// Seed every requested metric with 0 so the response shape is uniform
		// across the full date range (charts get zeros instead of gaps).
		$zero_keys = array();
		if ( is_array( $data_keys ) ) {
			foreach ( $data_keys as $key ) {
				if ( 'date' === $key ) {
					continue;
				}
				$zero_keys[ $key ] = 0;
			}
		}

		$current = clone $start_date;
		while ( $current <= $end_date ) {
			$date_str           = $current->format( 'Y-m-d' );
			$dates[ $date_str ] = array_merge(
				array( 'date' => $date_str ),
				$zero_keys
			);
			$current->modify( '+1 day' );
		}

		foreach ( $campaign_stats as $stat ) {
			if ( isset( $dates[ $stat['date'] ] ) ) {
				$dates[ $stat['date'] ] = array_merge( $dates[ $stat['date'] ], $stat );
			}
		}

		foreach ( $order_stats as $stat ) {
			if ( isset( $dates[ $stat['date'] ] ) ) {
				$dates[ $stat['date'] ] = array_merge( $dates[ $stat['date'] ], $stat );
			}
		}

		return array_values( $dates );
	}

	/**
	 * Aggregates all data into a total.
	 */
	public function get_aggregated_analytics_data( $request, $campaign_stats, $order_stats ) {
		$total = array(
			'add_to_cart_count'   => 0,
			'checkout_count'      => 0,
			'impression_count'    => 0,
			'total_sales'         => 0,
			'orders_count'        => 0, // This is from wc_order_stats
			'average_order_value' => 0,
		);

		foreach ( $campaign_stats as $stat ) {
			foreach ( $stat as $key => $value ) {
				if ( $key === 'date' ) {
					continue;
				}
				$total[ $key ] = ( $total[ $key ] ?? 0 ) + $value;
			}
		}

		foreach ( $order_stats as $stat ) {
			foreach ( $stat as $key => $value ) {
				if ( $key === 'date' ) {
					continue;
				}
				if ( $key === 'average_order_value' ) {
					continue; // Handle later
				}
				$total[ $key ] = ( $total[ $key ] ?? 0 ) + $value;
			}
		}

		if ( isset( $total['total_sales'], $total['orders_count'] ) && $total['orders_count'] > 0 ) {
			$total['average_order_value'] = $total['total_sales'] / $total['orders_count'];
		}

		$total['total_revenue'] = $total['total_sales'] ?? 0;

		return array( 'total' => $total );
	}

	/**
	 * Get last N days graph data.
	 */
	public function get_last_n_days_graph_data( $days = 7, $def_val = 0 ) {
		$dates    = array();
		$cur_date = new DateTime();

		for ( $i = 0; $i < $days; $i++ ) {
			$dates[ $cur_date->format( 'Y-m-d' ) ] = $def_val;
			$cur_date->modify( '-1 day' );
		}

		return $dates;
	}

	/**
	 * Calculate trend.
	 */
	public function calculate_campaign_trend( $data ) {
		$cur_val  = null;
		$prev_sum = 0;

		foreach ( $data as $date => $value ) {
			if ( null === $cur_val ) {
				$cur_val = $value;
			} else {
				$prev_sum += $value;
			}
		}

		return $cur_val > $prev_sum ? 'up' : 'down';
	}

	/**
	 * Retrieves and processes the most performing statistics for campaigns.
	 */
	public function get_most_performing_stats_data( $request ) {
		$per_page     = isset( $request['per_page'] ) ? intval( $request['per_page'] ) : 10;
		$current_page = isset( $request['paged'] ) ? absint( $request['paged'] ) : 1;
		$offset       = ( $current_page - 1 ) * $per_page;

		$analytics_db = \Revenue\Includes\DB\Analytics_DB::instance();
		$use_hpos     = revenue()->is_custom_orders_table_usages_enabled();

		$results = $analytics_db->get_most_performing_campaign_rows(
			$per_page,
			$offset,
			$use_hpos
		);

		$total_count = $analytics_db->get_most_performing_campaign_rows_count( $use_hpos );

		// Prime campaign data caches in bulk to avoid N+1 queries during loop hydration
		$campaign_ids = array_unique( array_map( 'intval', wp_list_pluck( $results, 'campaign_id' ) ) );
		if ( ! empty( $campaign_ids ) ) {
			$uncached_ids = array();
			foreach ( $campaign_ids as $cid ) {
				if ( false === wp_cache_get( $cid, 'revenue_campaign_data' ) ) {
					$uncached_ids[] = $cid;
				}
			}

			if ( ! empty( $uncached_ids ) ) {
				global $wpdb;
				$placeholders  = implode( ',', array_fill( 0, count( $uncached_ids ), '%d' ) );
				$table         = \Revenue\Includes\DB\Campaigns_DB::instance()->campaigns_table();
				$query_args    = array_merge( array( $table ), $uncached_ids );
				$raw_campaigns = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table
					$wpdb->prepare( "SELECT * FROM %i WHERE id IN ($placeholders)", $query_args ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders are %d only
					ARRAY_A
				);

				if ( is_array( $raw_campaigns ) ) {
					$campaign_rows_map = array();
					foreach ( $raw_campaigns as $row ) {
						$campaign_rows_map[ (int) $row['id'] ] = $row;
					}

					$triggers_map = \Revenue\Includes\DB\Campaigns_DB::instance()->get_triggers_for_campaign_ids( $uncached_ids );

					foreach ( $uncached_ids as $cid ) {
						if ( isset( $campaign_rows_map[ $cid ] ) ) {
							$row       = $campaign_rows_map[ $cid ];
							$set_props = \Revenue\Includes\Utils\Campaign_JSON_Util::decode_campaign_json_columns( $row );

							$set_props['campaign_trigger_items']         = isset( $triggers_map[ $cid ] ) ? array_values( $triggers_map[ $cid ] ) : array();
							$set_props['campaign_trigger_exclude_items'] = \Revenue\Includes\DB\Campaigns_DB::instance()->get_raw_campaign_triggers( $cid, '', true );
							$set_props['offer_items']                    = \Revenue\Includes\DB\Campaigns_DB::instance()->get_offer_items( $cid );

							$set_props = \Revenue\Includes\Integrations\Legacy\Legacy_Compatibility_Registry::hydrate( $set_props );

							wp_cache_set( $cid, $set_props, 'revenue_campaign_data' );
						}
					}
				}
			}
		}

		$data = array();
		foreach ( $results as $item ) {
			$cid = $item->campaign_id;
			if ( ! isset( $data[ $cid ] ) ) {
				$data[ $cid ] = array(
					'campaign_id'   => $cid,
					'campaign_name' => wp_specialchars_decode( (string) $item->campaign_name, ENT_QUOTES ),
					'page'          => $item->page,
					'orders_count'  => 0,
					'total_sales'   => 0,
					'graph'         => $this->get_last_n_days_graph_data( 7 ),
				);
			}

			$data[ $cid ]['orders_count'] += $item->orders_count;
			$data[ $cid ]['total_sales']  += $item->total_sales;

			if ( isset( $data[ $cid ]['graph'][ $item->date ] ) ) {
				$data[ $cid ]['graph'][ $item->date ] += $item->total_sales;
			}

			// Add triggers (this part still needs get_campaign_data which is in Revenue_Functions)
			$campaign_data                         = revenue()->get_campaign_data( $cid );
			$data[ $cid ]['campaign_trigger_type'] = $campaign_data['campaign_trigger_type'] ?? '';
			$data[ $cid ]['triggers']              = $campaign_data['campaign_trigger_items'] ?? array();
		}

		foreach ( $data as $id => $stat ) {
			$data[ $id ]['trend'] = $this->calculate_campaign_trend( $stat['graph'] );
		}

		return array(
			'data'       => array_values( $data ),
			'pagination' => array(
				'per_page' => $per_page,
				'paged'    => $current_page,
				'total'    => (int) $total_count,
			),
		);
	}



	/**
	 * Retrieves and processes total statistics.
	 */
	public function get_total_stats_data( $request ) {
		$date_range = $this->get_date_range_from_request( $request );
		if ( is_wp_error( $date_range ) ) {
			return $date_range;
		}
		$start_date = $date_range['start'];
		$end_date   = $date_range['end'];
		$data_keys  = $request['data_keys'] ?? array( 'total_sales', 'orders_count', 'average_order_value' );

		$current_results = $this->fetch_and_process_data( $request, $start_date, $end_date, $data_keys, true, true, false );

		// Calculate growth by comparing with previous period
		$days       = 1 + $start_date->diff( $end_date )->days;
		$prev_start = clone $start_date;
		$prev_start->modify( '-' . $days . ' days' );
		$prev_end = clone $start_date;
		$prev_end->modify( '-1 second' );

		$previous_results = $this->fetch_and_process_data( $request, $prev_start, $prev_end, $data_keys, true, true, false );

		$growth = revenue()->calculate_growth( $current_results['total'], $previous_results['total'], $data_keys );

		return array(
			'current'  => $current_results['total'],
			'previous' => $previous_results['total'],
			'growth'   => $growth,
		);
	}



	/**
	 * Helper to get date range from request.
	 */
	public function get_date_range_from_request( $request ) {
		$preset = $request['range_query']['preset'] ?? 'last_week';

		if ( 'custom' === $preset ) {
			$from  = $this->parse_report_date( $request['range_query']['from'] ?? '' );
			$until = $this->parse_report_date( $request['range_query']['to'] ?? '' );
			if ( ! $from || ! $until || $from > $until || $from->diff( $until )->days >= 366 ) {
				return new \WP_Error( 'revenue_invalid_date_range', __( 'Select a valid date range of up to 366 days.', 'revenue' ), array( 'status' => 400 ) );
			}
			return array(
				'start' => $from,
				'end'   => $until->setTime( 23, 59, 59 ),
			);
		}

		return $this->get_date_range_from_preset( $preset );
	}

	private function parse_report_date( $value ): ?DateTime {
		if ( ! is_string( $value ) || ! preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value ) ) {
			return null;
		}
		$date = DateTime::createFromFormat( '!Y-m-d', $value, wp_timezone() );
		return $date && $date->format( 'Y-m-d' ) === $value ? $date : null;
	}

	/**
	 * Get date range from preset value.
	 */
	public function get_date_range_from_preset( $preset ) {
		$date_start = new DateTime( 'now', wp_timezone() );
		$date_end   = clone $date_start;

		switch ( $preset ) {
			case 'today':
				$date_start->setTime( 0, 0, 0 );
				$date_end->setTime( 23, 59, 59 );
				break;
			case 'yesterday':
				$date_start->modify( '-1 day' )->setTime( 0, 0, 0 );
				$date_end->modify( '-1 day' )->setTime( 23, 59, 59 );
				break;
			case 'last_week':
				// Today counts as a day, so 6 days back gives 7 days.
				$date_start->modify( '-6 days' )->setTime( 0, 0, 0 );
				$date_end->setTime( 23, 59, 59 );
				break;
			case 'last_month':
				// Today counts as a day, so 29 days back gives 30 days.
				$date_start->modify( '-29 days' )->setTime( 0, 0, 0 );
				$date_end->setTime( 23, 59, 59 );
				break;
			case 'last_year':
				$date_start->modify( '-1 year' )->setTime( 0, 0, 0 );
				$date_end->setTime( 23, 59, 59 );
				break;
			default:
				// Today counts as a day, so 6 days back gives 7 days.
				$date_start->modify( '-6 days' )->setTime( 0, 0, 0 );
				$date_end->setTime( 23, 59, 59 );
				break;
		}

		return array(
			'start' => $date_start,
			'end'   => $date_end,
		);
	}
}
