<?php
/**
 * Resolve campaigns that are renderable for a frontend context.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Runtime;

use Revenue\Includes\Campaigns\Campaign_Data_Helper;
use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Traits\SingletonTrait;
use Revenue\Includes\Campaigns\Campaign_Module_Map;
use Revenue\Includes\Services\Campaign_Service;
use Revenue\Includes\Utils\Campaign_Placement;
use Revenue\Includes\Utils\Buy_X_Get_Y_Native_Atc;
use Revenue\Includes\Utils\Legacy\Campaign_Compatibility;
use Revenue\Includes\Products\Product_Type_Registrar;
use Revenue\Includes\Campaigns\Campaign_Handler_Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Frontend campaign resolver.
 */
class Frontend_Campaign_Resolver {
	use SingletonTrait;

	/**
	 * Request-level published campaign ID cache.
	 *
	 * @var array
	 */
	private $published_campaign_ids = array();

	/**
	 * Request-level renderable campaign cache.
	 *
	 * @var array
	 */
	private $renderable_campaigns = array();

	/**
	 * Get renderable campaigns for a context.
	 *
	 * @param array $context Runtime context.
	 * @return array
	 */
	public function get_renderable_campaigns( array $context ): array {
		$cache_key = $this->get_context_cache_key( $context );
		if ( isset( $this->renderable_campaigns[ $cache_key ] ) ) {
			return $this->renderable_campaigns[ $cache_key ];
		}

		$campaigns        = array();
		$indexed_ids      = $this->get_indexed_candidate_ids( $context );
		$surface          = (string) ( $context['surface'] ?? '' );
		$position         = (string) ( $context['position'] ?? '' );
		$candidate_id_set = array_fill_keys( array_map( 'intval', $indexed_ids ), true );
		$campaign_types   = $this->get_owned_campaign_types( $surface );

		$published_ids = array();
		foreach ( $campaign_types as $campaign_type ) {
			$published_ids = array_merge( $published_ids, $this->get_published_campaign_ids( $campaign_type ) );
		}
		Campaign_Service::instance()->prime_campaign_data( $published_ids );

		foreach ( $campaign_types as $campaign_type ) {
			foreach ( $this->get_published_campaign_ids( $campaign_type ) as $campaign_id ) {
				if ( \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ) {
					continue;
				}
				$campaign = Campaign_Service::instance()->get_campaign_view_data( $campaign_id, 'frontend' );
				if ( ! is_array( $campaign ) ) {
					continue;
				}

				$in_db_index              = ! empty( $candidate_id_set ) && isset( $candidate_id_set[ (int) $campaign_id ] );
				$trigger_already_verified = false;

				// A campaign type can opt out of the generic trigger check and verify itself.
				if ( apply_filters( 'revenue_campaign_trigger_pre_verified', false, $campaign, $surface ) ) {
					$trigger_already_verified = true;
				} elseif ( ! $in_db_index ) {
					if ( ! Campaign_Data_Helper::instance()->campaign_matches_display_trigger_context( $campaign, $context ) ) {
						continue;
					}
					$trigger_already_verified = true;
				}

				if ( ! $this->campaign_is_renderable_for_context( $campaign, $surface, $position, $context, $trigger_already_verified ) ) {
					continue;
				}

				if ( apply_filters( 'revenue_campaign_placements_in_settings', false, (string) ( $campaign['campaign_type'] ?? '' ) ) ) {
					$campaign['campaign_placement'] = $surface;
				}
				$campaigns[] = $campaign;
			}
		}

		if ( count( $campaigns ) > 1 ) {
			$indexed_campaigns = array();
			foreach ( $campaigns as $idx => $camp ) {
				$indexed_campaigns[] = array(
					'index'    => $idx,
					'priority' => Campaign_Handler_Manager::get_campaign_priority( $camp['campaign_type'] ?? '' ),
					'id'       => (int) ( $camp['id'] ?? 0 ),
					'camp'     => $camp,
				);
			}

			usort(
				$indexed_campaigns,
				function ( $a, $b ) {
					if ( $b['priority'] !== $a['priority'] ) {
						return $b['priority'] <=> $a['priority'];
					}
					if ( $a['id'] !== $b['id'] ) {
						return $a['id'] <=> $b['id'];
					}
					return $a['index'] <=> $b['index'];
				}
			);

			$campaigns = array_map(
				function ( $item ) {
					return $item['camp'];
				},
				$indexed_campaigns
			);
		}

		$this->renderable_campaigns[ $cache_key ] = $campaigns;
		return $campaigns;
	}

	/**
	 * Get campaign types owned by frontend runtime.
	 *
	 * @param string $surface Surface key.
	 * @return string[]
	 */
	public function get_owned_campaign_types( string $surface = '' ): array {
		$types_by_surface = $this->get_owned_campaign_types_by_surface();
		if ( '' !== $surface ) {
			$types = $types_by_surface[ $surface ] ?? array();
		} else {
			$types = array();
			foreach ( $types_by_surface as $surface_types ) {
				$types = array_merge( $types, (array) $surface_types );
			}
		}
		return array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $types ) ) ) );
	}

	/**
	 * Whether the runtime owns a campaign type.
	 *
	 * @param string $campaign_type Campaign type.
	 * @return bool
	 */
	public function owns_campaign_type( string $campaign_type ): bool {
		return in_array( sanitize_key( $campaign_type ), $this->get_owned_campaign_types(), true );
	}

	/**
	 * Whether the runtime owns a campaign context.
	 *
	 * @param string $campaign_type Campaign type.
	 * @param string $surface       Surface key.
	 * @param string $mode          Display mode.
	 * @return bool
	 */
	public function owns_campaign_context( string $campaign_type, string $surface, string $mode ): bool {
		return $this->owns_campaign_type( $campaign_type )
			&& in_array( sanitize_key( $campaign_type ), $this->get_owned_campaign_types( $surface ), true )
			&& in_array( $mode, Campaign_Placement::RENDER_MODES, true );
	}

	/**
	 * Clear request-level resolver caches.
	 *
	 * @return void
	 */
	public function flush_cache(): void {
		$this->published_campaign_ids = array();
		$this->renderable_campaigns   = array();
	}

	private function get_owned_campaign_types_by_surface(): array {
		$types_by_surface = array();
		foreach ( Campaign_Module_Map::surface_positions() as $surface => $positions ) {
			$types_by_surface[ $surface ] = Campaign_Module_Map::campaign_types_for_surface( (string) $surface );
		}

		return apply_filters( 'revenue_frontend_runtime_v2_campaign_types_by_surface', $types_by_surface );
	}

	private function get_published_campaign_ids( string $campaign_type ): array {
		if ( isset( $this->published_campaign_ids[ $campaign_type ] ) ) {
			return $this->published_campaign_ids[ $campaign_type ];
		}

		$ids = array();
		foreach ( Campaigns_DB::instance()->get_campaign_ids_by_type_status( $campaign_type, 'publish' ) as $row ) {
			$campaign_id = (int) ( $row['id'] ?? 0 );
			if ( $campaign_id ) {
				$ids[] = $campaign_id;
			}
		}

		$this->published_campaign_ids[ $campaign_type ] = array_values( array_unique( $ids ) );
		return $this->published_campaign_ids[ $campaign_type ];
	}

	private function get_context_cache_key( array $context ): string {
		return implode(
			':',
			array(
				(string) ( $context['surface'] ?? '' ),
				(string) ( $context['mode'] ?? '' ),
				(string) ( $context['position'] ?? '' ),
				(int) ( $context['product_id'] ?? 0 ),
				md5( wp_json_encode( array_values( array_map( 'intval', (array) ( $context['product_ids'] ?? array() ) ) ) ) ),
				md5( wp_json_encode( array_values( array_map( 'intval', (array) ( $context['category_ids'] ?? array() ) ) ) ) ),
			)
		);
	}

	private function get_indexed_candidate_ids( array $context ): array {
		$product_id   = (int) ( $context['product_id'] ?? 0 );
		$product_ids  = array_map( 'intval', (array) ( $context['product_ids'] ?? array() ) );
		$category_ids = array_map( 'intval', (array) ( $context['category_ids'] ?? array() ) );

		if ( empty( $product_ids ) ) {
			return array();
		}

		$match = Campaigns_DB::instance()->get_matching_campaign_ids( $product_id, $product_ids, $category_ids );
		return array_values( array_unique( array_map( 'intval', array_diff( $match['include'] ?? array(), $match['exclude'] ?? array() ) ) ) );
	}

	/**
	 * Whether a campaign can render for the supplied frontend context.
	 *
	 * @param array  $campaign Campaign data.
	 * @param string $surface Surface key.
	 * @param string $position Position key.
	 * @param array  $context Full runtime context.
	 * @param bool   $skip_trigger_check Whether display trigger matching was already verified.
	 * @return bool
	 */
	private function campaign_is_renderable_for_context( array $campaign, string $surface, string $position, array $context, bool $skip_trigger_check = false ): bool {
		if ( ! Campaign_Service::instance()->is_campaign_eligible( $campaign ) ) {
			return false;
		}

		if (
			$this->is_revenue_owned_product_page_context( $context )
			&& ! ( 'buy_x_get_y' === ( $campaign['campaign_type'] ?? '' ) && Buy_X_Get_Y_Native_Atc::is_native_atc( $campaign ) )
		) {
			return false;
		}
		if ( $this->campaign_is_hidden_by_cart( $campaign ) ) {
			return false;
		}
		if ( $this->campaign_excludes_context_products( $campaign, (array) ( $context['product_ids'] ?? array() ) ) ) {
			return false;
		}
		if ( $this->campaign_excludes_current_page( $campaign, $context ) ) {
			return false;
		}
		if ( ! $skip_trigger_check && ! $this->campaign_matches_include_context( $campaign, $context ) ) {
			return false;
		}

		$placement_settings = isset( $campaign['placement_settings'] ) && is_array( $campaign['placement_settings'] )
			? $campaign['placement_settings']
			: array();

		$campaign_type = sanitize_key( (string) ( $campaign['campaign_type'] ?? '' ) );
		if (
			(
				'volume_discount' === $campaign_type
				&& Campaign_Compatibility::is_native_v3_campaign( $campaign )
			)
			|| ( 'buy_x_get_y' === $campaign_type && Buy_X_Get_Y_Native_Atc::is_native_atc( $campaign ) )
		) {
			$placement_settings['product_page'] = array();
			$campaign['campaign_placement']     = 'product_page';
		}

		$has_active_placement = isset( $placement_settings[ $surface ] );

		$campaign_surface = sanitize_key( (string) ( $campaign['campaign_placement'] ?? '' ) );
		if ( ! $has_active_placement && '' !== $campaign_surface && $campaign_surface !== sanitize_key( $surface ) ) {
			return false;
		}

		if ( ! isset( $placement_settings[ $surface ] ) || ! is_array( $placement_settings[ $surface ] ) ) {
			return false;
		}

		$settings = $placement_settings[ $surface ];
		if ( isset( $settings['status'] ) && 'yes' !== (string) $settings['status'] ) {
			return false;
		}

		$mode      = (string) ( $context['mode'] ?? 'inpage' );
		$placement = Campaign_Placement::resolve( $campaign, $surface );

		if ( $mode !== $placement['render_mode'] ) {
			return false;
		}

		// Position only narrows in-page renders. Popups and drawers position
		// themselves and are dispatched from a single footer pass.
		if ( 'inpage' === $mode ) {
			$configured_position = $placement['inpage_position'];
			if ( '' !== $position && '' !== $configured_position && $configured_position !== $position ) {
				return false;
			}
		}

		$handler = \Revenue\Includes\Campaigns\Campaign_Handler_Manager::resolve_handler( (string) ( $campaign['campaign_type'] ?? '' ) );
		if ( $handler && method_exists( $handler, 'matches_frontend_context' ) ) {
			$matched = (bool) $handler->matches_frontend_context( $campaign, $context );
			if ( ! $matched ) {
				return false;
			}
		}

		return true;
	}

	private function is_revenue_owned_product_page_context( array $context ): bool {
		if ( 'product_page' !== (string) ( $context['surface'] ?? '' ) ) {
			return false;
		}

		$product_id = (int) ( $context['product_id'] ?? 0 );
		if ( ! $product_id ) {
			return false;
		}

		$product = wc_get_product( $product_id );

		return $product instanceof \WC_Product
			&& $product->is_type(
				array(
					Product_Type_Registrar::PRODUCT_TYPE,
					Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE,
				)
			);
	}

	/**
	 * Whether the campaign opted into hiding itself once its own offer is in the cart.
	 *
	 * Render-time only, so a campaign the customer just used stays on screen until the
	 * next page load, and reappears on its own once its product leaves the cart.
	 *
	 * @param array $campaign Campaign data.
	 * @return bool
	 */
	private function campaign_is_hidden_by_cart( array $campaign ): bool {
		$campaign_id = (int) ( $campaign['id'] ?? 0 );
		if ( ! $campaign_id ) {
			return false;
		}

		return (bool) revenue()->is_hide_campaign(
			$campaign_id,
			sanitize_key( (string) ( $campaign['campaign_type'] ?? '' ) )
		);
	}

	/**
	 * Enforce include-side trigger matching from campaign payload as a runtime guard.
	 *
	 * This protects against stale DB trigger rows/table-level trigger_type drift.
	 *
	 * @param array $campaign Campaign payload.
	 * @param array $context Runtime context.
	 * @return bool
	 */
	private function campaign_matches_include_context( array $campaign, array $context ): bool {
		return Campaign_Data_Helper::instance()->campaign_matches_display_trigger_context( $campaign, $context );
	}

	/**
	 * Determine whether campaign settings exclude any context product IDs.
	 *
	 * @param array $campaign Campaign payload.
	 * @param array $product_ids Context product IDs.
	 * @return bool
	 */
	private function campaign_excludes_context_products( array $campaign, array $product_ids ): bool {
		$context_ids = array_values( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) );
		if ( empty( $context_ids ) ) {
			return false;
		}

		$trigger_settings = isset( $campaign['campaign_settings']['trigger_settings'] ) && is_array( $campaign['campaign_settings']['trigger_settings'] )
			? $campaign['campaign_settings']['trigger_settings']
			: array();
		$excluded_ids     = array_map( 'absint', (array) ( $trigger_settings['trigger_exclude_product_ids'] ?? array() ) );

		// Safety fallback when normalized settings are absent from this payload.
		foreach ( (array) ( $campaign['campaign_trigger_exclude_items'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$excluded_ids[] = absint( $row['item_id'] ?? 0 );
		}

		$excluded_ids = array_values( array_unique( array_filter( $excluded_ids ) ) );
		if ( empty( $excluded_ids ) ) {
			return false;
		}

		return ! empty( array_intersect( $context_ids, $excluded_ids ) );
	}

	/**
	 * Determine whether campaign settings exclude the current page.
	 *
	 * @param array $campaign Campaign payload.
	 * @param array $context Runtime context.
	 * @return bool
	 */
	private function campaign_excludes_current_page( array $campaign, array $context ): bool {
		$trigger_settings  = isset( $campaign['campaign_settings']['trigger_settings'] ) && is_array( $campaign['campaign_settings']['trigger_settings'] )
			? $campaign['campaign_settings']['trigger_settings']
			: array();
		$excluded_page_ids = array_map( 'absint', (array) ( $trigger_settings['trigger_exclude_page_ids'] ?? array() ) );
		if ( empty( $excluded_page_ids ) ) {
			return false;
		}
		$current_page_id = (int) ( $context['page_id'] ?? 0 );
		return in_array( $current_page_id, $excluded_page_ids, true );
	}
}
