<?php
/**
 * Campaign Service.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Services;

use WP_Error;
use Revenue\Includes\Traits\SingletonTrait;
use Revenue\Includes\Campaigns\Campaign_Handler_Manager;
use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\DB\Analytics_DB;
use Revenue\Includes\Utils\Campaign_Date_Util;
use Revenue\Includes\Utils\Campaign_JSON_Util;
use Revenue\Includes\Utils\Campaign_Placement;
use Revenue\Includes\Utils\Sanitizer;
use Revenue\Includes\Templates\Campaign_Template_Data;
use Revenue\Includes\Campaigns\Campaign_Module_Map;
use Revenue\Includes\Utils\Legacy\Campaign_Compatibility;

defined( 'ABSPATH' ) || exit;

/**
 * Service class for managing campaigns.
 */
class Campaign_Service {

	use SingletonTrait;

	/**
	 * Transient payload key: the raw request carried settings (a real edit, not a status-only PATCH).
	 * Dropped by prepare_campaign_for_save(), never saved.
	 */
	const SAVE_CARRIES_SETTINGS = '_revenue_save_carries_settings';

	/**
	 * Transient payload key: the stored `campaign_version`, since the builder stamps '3.0.0' on every
	 * save. Dropped by prepare_campaign_for_save().
	 */
	const STORED_CAMPAIGN_VERSION = '_revenue_stored_campaign_version';

	/**
	 * Constructor.
	 */
	protected function __construct() {
	}

	/**
	 * Decode campaign names for API/UI responses.
	 *
	 * @param mixed $name Campaign name.
	 * @return string
	 */
	private function decode_campaign_name( $name ): string {
		return wp_specialchars_decode( (string) $name, ENT_QUOTES );
	}

	/**
	 * Let extensions adjust the campaign name on read and write.
	 *
	 * @param array $campaign Campaign data.
	 * @return array
	 */
	private function normalize_campaign_name( array $campaign ): array {
		$normalized = apply_filters( 'revenue_campaign_name_normalize', $campaign );
		return is_array( $normalized ) ? $normalized : $campaign;
	}

	/**
	 * Saves a campaign to the database.
	 *
	 * @param  array $request  Full details about the request.
	 * @return int|\WP_Error
	 */
	public function save_campaign( $request ) {
		if ( ! empty( $request['id'] ) ) {
			return new WP_Error( 'invalid_create_payload', __( 'Create payload must not include an ID.', 'revenue' ) );
		}

		return $this->save_or_update_campaign( $request );
	}

	/**
	 * Update a campaign in the database.
	 *
	 * @param  array $request Full details about the request.
	 * @return int|\WP_Error
	 */
	public function update_campaign( $request ) {
		$id = isset( $request['id'] ) ? absint( $request['id'] ) : 0;

		if ( $id <= 0 ) {
			return new WP_Error( 'missing_campaign_id', __( 'Bundle ID is required for update.', 'revenue' ) );
		}

		$request['id'] = $id;
		$this->ensure_product_backed_campaign_has_product( $id );

		return $this->save_or_update_campaign( $request );
	}

	/**
	 * A product-backed campaign always owns a product; create one here if it does not.
	 *
	 * Update path only. Runs before the save because the publish gate and syncs need `product_id` on
	 * this same save. A failure is not fatal: the publish gate blocks going live meanwhile.
	 *
	 * @param int $campaign_id Campaign being updated.
	 * @return void
	 */
	private function ensure_product_backed_campaign_has_product( int $campaign_id ): void {
		$row = Campaigns_DB::instance()->get_campaign_row( $campaign_id );

		if ( ! $row || absint( $row->product_id ?? 0 ) ) {
			return;
		}

		// Don't silently replace a deleted product (new ID, lost history); the builder offers it instead.
		if ( is_array( Campaigns_DB::instance()->get_campaign_meta( $campaign_id, Wow_Bundle_Link_Service::DELETED_PRODUCT_META, true ) ) ) {
			return;
		}

		if ( 'bundle_product' === $row->campaign_type ) {
			Wow_Bundle_Link_Service::create_and_attach( $campaign_id );
		} elseif ( 'mix_match_product' === $row->campaign_type ) {
			Wow_Mix_Match_Link_Service::create_and_attach( $campaign_id );
		}
	}

	/**
	 * Shared save/update flow.
	 *
	 * @param array $request Campaign payload.
	 * @return int|\WP_Error
	 */
	private function save_or_update_campaign( array $request ) {
		$prepared = $this->prepare_campaign_for_save( $request );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		$data             = $prepared['args'];
		$campaign_handler = $prepared['handler'];
		$campaign_id      = $this->insert_update_campaign( $data );
		if ( is_wp_error( $campaign_id ) ) {
			return $campaign_id;
		}

		if ( $campaign_id ) {
			$this->reconcile_campaign_trigger_projection( (int) $campaign_id, $data );
			$this->update_campaign_triggers( $campaign_id, $data );
			// Price sync runs after update_campaign_triggers() so the offer-item projection is current.
			// Each sync is a no-op for other campaign types.
			Wow_Bundle_Price_Sync::sync_campaign( (int) $campaign_id, $data );
			Wow_Bundle_Content_Sync::sync_campaign( (int) $campaign_id, $data );
			Wow_Mix_Match_Price_Sync::sync_campaign( (int) $campaign_id, $data );
			Wow_Mix_Match_Content_Sync::sync_campaign( (int) $campaign_id, $data );
			// Reads the stored row: a status-only update from the list posts a partial payload.
			Wow_Bundle_Link_Service::sync_product_status( (int) $campaign_id );
			$this->clear_campaign_caches( $campaign_id );
		}

		return $campaign_id;
	}

	/**
	 * Normalize, set defaults, and validate campaign payload before save.
	 *
	 * @param array $args Campaign payload.
	 * @return array|\WP_Error
	 */
	private function prepare_campaign_for_save( array $args ) {
		$data = $args;

		if ( isset( $args['id'] ) ) {
			$data['id'] = absint( $args['id'] );
		}

		$args           = apply_filters( 'revenue_rest_pre_insert_campaign', $data, $args );
		$effective_args = $args;

		if ( isset( $args['id'] ) && ! empty( $args['id'] ) ) {
			// For update operations, load existing campaign data to evaluate effective payload for normalization/validation.
			$existing = $this->get_campaign_data( (int) $args['id'] );
			if ( ! is_array( $existing ) ) {
				return new WP_Error( 'invalid_campaign', __( 'Invalid bundle ID.', 'revenue' ), array( 'status' => 404 ) );
			}

			// For patch updates, evaluate normalize/validate using effective payload.
			$effective_args = array_replace( $existing, $args );

			// Stash before the merge hides whether this campaign was legacy.
			$effective_args[ self::STORED_CAMPAIGN_VERSION ] = $existing['campaign_version'] ?? '';
		}

		$campaign_handler = Campaign_Handler_Manager::resolve_campaign_handler( $effective_args ); // Hold campaign class instance.

		if ( ! $campaign_handler ) {
			return new WP_Error( 'invalid_type', __( 'Invalid bundle type.', 'revenue' ) );
		}

		$is_update = isset( $effective_args['id'] ) && ! empty( $effective_args['id'] );

		// normalize_args() only sees the merged payload, so flag here whether this save edits the campaign.
		$effective_args[ self::SAVE_CARRIES_SETTINGS ] = isset( $args['campaign_settings'] ) || isset( $args['placement_settings'] );

		$preserve_legacy_placement = $is_update
			&& ! $effective_args[ self::SAVE_CARRIES_SETTINGS ]
			&& ! Campaign_Compatibility::is_native_v3_campaign(
				array(
					'campaign_version' => $effective_args[ self::STORED_CAMPAIGN_VERSION ] ?? '',
				)
			);

		$args = $campaign_handler->normalize_args( $effective_args, $is_update );
		unset( $args[ self::SAVE_CARRIES_SETTINGS ], $args[ self::STORED_CAMPAIGN_VERSION ] );

		if ( $is_update ) {
			$raw = Campaigns_DB::instance()->get_raw_campaign( (int) $effective_args['id'] );
			if ( $raw ) {
				$stored_raw = Campaign_JSON_Util::decode_campaign_json_columns( is_object( $raw ) ? get_object_vars( $raw ) : (array) $raw );
				$args = \Revenue\Includes\Rest\Registry_Validator::keep_unavailable_title_names( $args, $stored_raw );
				if ( empty( $effective_args[ self::SAVE_CARRIES_SETTINGS ] ) ) {
					$args = \Revenue\Includes\Rest\Registry_Validator::keep_stored_unavailable( $args, $stored_raw );
				}
			}
		}

		if ( $preserve_legacy_placement ) {
			foreach (
				array(
					'campaign_placement',
					'campaign_placements',
					'campaign_inpage_position',
					'campaign_display_style',
					'placement_settings',
					'is_legacy',
				) as $key
			) {
				if ( array_key_exists( $key, $effective_args ) ) {
					$args[ $key ] = $effective_args[ $key ];
				} else {
					unset( $args[ $key ] );
				}
			}

			$stored_version = $effective_args[ self::STORED_CAMPAIGN_VERSION ] ?? '';

			if ( '' !== (string) $stored_version ) {
				$args['campaign_version'] = $stored_version;
			} else {
				unset( $args['campaign_version'] );
			}
		}

		$args = $campaign_handler->normalize_default_text( $args );
		$args = $this->normalize_campaign_name( $args );

		$validation = $campaign_handler->validate_args( $args );

		if ( is_wp_error( $validation ) ) {
			return $validation;
		}

		return array(
			'args'      => $args,
			'handler'   => $campaign_handler,
			'is_update' => $is_update,
		);
	}

	/**
	 * Insert or update campaign in the database.
	 *
	 * @param array $args     Campaign args.
	 * @param bool  $wp_error Return WP_Error on failure.
	 * @return int|\WP_Error
	 */
	public function insert_update_campaign( array $args, bool $wp_error = true ) {
		$user_id     = get_current_user_id();
		$update      = $this->is_update_operation( $args );
		$campaign_id = $update ? (int) $args['id'] : 0;

		if ( $update && ! $this->is_existing_campaign( $campaign_id ) ) {
			return $wp_error ? new WP_Error( 'invalid_campaign', __( 'Invalid bundle ID.', 'revenue' ) ) : 0;
		}

		$campaign_table_data = Sanitizer::sanitize_table_row( $args, $update, $user_id );
		$campaign_table_data = wp_unslash( $campaign_table_data );
		$campaign_db         = Campaigns_DB::instance();

		$json_columns_data   = Campaign_JSON_Util::prepare_table_json_columns(
			$args,
			$campaign_db->get_table_columns( $campaign_db->campaigns_table() )
		);
		$campaign_table_data = array_merge( $campaign_table_data, $json_columns_data );

		if ( $update ) {
			if ( false === $campaign_db->update_campaign_row_by_id( $campaign_id, $campaign_table_data ) ) {
				return $wp_error ? new WP_Error( 'db_update_error', __( 'Could not update bundle into the database.', 'revenue' ) ) : 0;
			}
		} else {
			$inserted_id = $campaign_db->insert_campaign_row( $campaign_table_data );
			if ( false === $inserted_id ) {
				return $wp_error ? new WP_Error( 'db_insert_error', __( 'Could not insert bundle into the database.', 'revenue' ) ) : 0;
			}
			$campaign_id = (int) $inserted_id;
		}

		do_action( 'revenue_campaign_inserted' );
		// Flush per-campaign caches atomically
		$campaign_db->clear_campaign_runtime_cache( $campaign_id );
		$this->clear_campaign_caches( $campaign_id );

		return $campaign_id;
	}

	/**
	 * Delete a campaign and everything it owns.
	 *
	 * Hard delete. A linked Wow Bundle or Mix & Match product is handed back unlinked and drafted.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool
	 */
	public function delete_campaign( $campaign_id ) {
		$campaign_id = (int) $campaign_id;
		if ( ! $campaign_id ) {
			return false;
		}

		$db = Campaigns_DB::instance();
		$db->delete_campaign_meta( $campaign_id );
		$db->sync_trigger_rows( $campaign_id, 'products', array(), array() );
		$db->sync_trigger_rows( $campaign_id, 'category', array(), array() );
		$db->replace_offer_items( $campaign_id, array() );

		$res = $db->delete_campaign( $campaign_id );
		if ( $res ) {
			// Return value ignored on purpose: zero rows deleted is still a success.
			Analytics_DB::instance()->delete_campaign_analytics( $campaign_id );
			Analytics_Cron_Service::discard_campaign_buffers( $campaign_id );
			$this->clear_campaign_caches( $campaign_id );
			do_action( 'revenue_campaign_deleted', $campaign_id );
		}
		return $res;
	}

	/**
	 * Determine if current payload is an update.
	 *
	 * @param array $args Campaign payload.
	 * @return bool
	 */
	private function is_update_operation( array $args ): bool {
		return isset( $args['id'] ) && ! empty( $args['id'] );
	}

	/**
	 * Verify that campaign exists before update.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool
	 */
	private function is_existing_campaign( int $campaign_id ): bool {
		return ! is_null( $this->get_campaign_data( $campaign_id ) );
	}

	/**
	 * Sync campaign trigger and offer-item rows.
	 *
	 * @param  string|int $campaign_id Campaign ID.
	 * @param  array      $args        Args.
	 * @return void
	 */
	public function update_campaign_triggers( $campaign_id, $args ) {
		$db   = Campaigns_DB::instance();
		$args = (array) $args;
		// Sync structured trigger rows to the DB table
		$trigger_type = $this->resolve_effective_trigger_type( $args );
		if ( '' !== $trigger_type ) {
			$include_items = isset( $args['campaign_trigger_items'] ) ? (array) $args['campaign_trigger_items'] : array();
			$exclude_items = isset( $args['campaign_trigger_exclude_items'] ) ? (array) $args['campaign_trigger_exclude_items'] : array();
			$db->sync_trigger_rows( (int) $campaign_id, $trigger_type, $include_items, $exclude_items );
		}

		// Sync offer items for searchability (v3.0 goal).
		$campaign_handler = Campaign_Handler_Manager::resolve_campaign_handler( $args );
		if ( $campaign_handler ) {
			$db->sync_offer_items( (int) $campaign_id, $campaign_handler->get_offer_item_rows( $args ) );
			return;
		}

		$db->sync_offer_items( (int) $campaign_id, array() );
	}

	/**
	 * Keep campaigns table trigger projection aligned with canonical trigger settings.
	 *
	 * @param int   $campaign_id Campaign ID.
	 * @param array $args Normalized campaign args.
	 * @return void
	 */
	private function reconcile_campaign_trigger_projection( int $campaign_id, array $args ): void {
		$trigger_type = $this->resolve_effective_trigger_type( $args );
		if ( '' === $trigger_type ) {
			return;
		}

		Campaigns_DB::instance()->update_campaign_row_by_id(
			$campaign_id,
			array( 'campaign_trigger_type' => $trigger_type )
		);
	}

	/**
	 * Resolve effective trigger type from canonical settings, with safe fallback.
	 *
	 * @param array $args Campaign args.
	 * @return string
	 */
	private function resolve_effective_trigger_type( array $args ): string {
		$from_settings = sanitize_key(
			(string) ( $args['campaign_settings']['trigger_settings']['trigger_type'] ?? '' )
		);
		if ( '' !== $from_settings ) {
			return $from_settings;
		}

		return sanitize_key( (string) ( $args['campaign_trigger_type'] ?? '' ) );
	}


	/**
	 * Prepare a single campaign output for response.
	 *
	 * @param int|string $campaign_id Campaign ID.
	 * @param mixed      $request Request object.
	 * @return array|null
	 */
	public function prepare_item_for_response( $campaign_id, $request ) {
		unset( $request );
		$data = $this->get_campaign_view_data( $campaign_id, 'api' );
		if ( ! is_array( $data ) ) {
			return null;
		}

		$is_legacy         = \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $campaign_id );
		$data['is_legacy'] = $is_legacy;
		$data['runtime']   = $is_legacy ? 'v2' : 'v3';

		return apply_filters( 'revenue_rest_before_prepare_campaign', $data, $campaign_id );
	}

	/**
	 * Get campaign data in a specific view context (raw/edit, api/frontend, template).
	 *
	 * @param int|string|array $campaign_or_id Campaign ID or prepared campaign array.
	 * @param string           $context View context.
	 * @return array|null
	 */
	public function get_campaign_view_data( $campaign_or_id, string $context = 'api' ) {
		$data = is_array( $campaign_or_id ) ? $campaign_or_id : $this->get_campaign_data( $campaign_or_id );
		if ( ! is_array( $data ) ) {
			return null;
		}

		$context = sanitize_key( $context );
		if ( in_array( $context, array( 'raw', 'edit' ), true ) ) {
			return $data;
		}

		$campaign_type = $data['campaign_type'] ?? '';

		if ( 'template' === $context ) {
			$campaign_type = sanitize_key( (string) $campaign_type );
			$view_data     = Campaign_Template_Data::build( $data );
			$view_data     = $this->normalize_template_view_data( $view_data, $campaign_type );
			return apply_filters( 'revenue_campaign_view_data', $view_data, is_array( $campaign_or_id ) ? (int) ( $data['id'] ?? 0 ) : (int) $campaign_or_id, $context );
		}

				$legacy_placements = null;

		if (
			! Campaign_Compatibility::is_native_v3_campaign( $data )
			&& is_array( $data['placement_settings'] ?? null )
		) {
			$legacy_placements = $data['placement_settings'];
		}

		$handler = Campaign_Handler_Manager::resolve_handler( (string) $campaign_type );
		if ( $handler ) {
			$data = $handler->prepare_response( $data );
			$data = $handler->normalize_default_text( $data );
		}

		if ( null !== $legacy_placements ) {
			$data['placement_settings'] = $legacy_placements;
		}

		$data = $this->normalize_campaign_name( $data );

		/**
		 * Filter campaign view data by context after campaign-level preparation.
		 *
		 * @param array  $data Campaign data.
		 * @param int    $campaign_id Campaign id.
		 * @param string $context View context.
		 */
		return apply_filters( 'revenue_campaign_view_data', $data, is_array( $campaign_or_id ) ? (int) ( $data['id'] ?? 0 ) : (int) $campaign_or_id, $context );
	}

	/**
	 * Normalize template payload per campaign type.
	 *
	 * @param array  $view_data Built template payload.
	 * @param string $campaign_type Campaign type.
	 * @return array
	 */
	private function normalize_template_view_data( array $view_data, string $campaign_type ): array {
		$view_data['view_contract'] = $campaign_type ? "{$campaign_type}/v1" : 'campaign/v1';

		if ( 'volume_discount' !== $campaign_type ) {
			return $view_data;
		}

		$required_keys = array(
			'campaign_id',
			'campaign_type',
			'text_settings',
			'design_settings',
			'campaign_settings',
			'countdown_settings',
		);
		foreach ( $required_keys as $key ) {
			if ( ! array_key_exists( $key, $view_data ) ) {
				return $this->empty_volume_template_view_data( (int) ( $view_data['campaign_id'] ?? 0 ) );
			}
		}

		return $view_data;
	}

	/**
	 * Fallback safe volume render payload.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array
	 */
	private function empty_volume_template_view_data( int $campaign_id ): array {
		return array(
			'view_contract'      => 'volume_discount/v1',
			'campaign_id'        => $campaign_id,
			'campaign_type'      => 'volume_discount',
			'text_settings'      => array(
				'title'                 => __( 'Buy More, Save More', 'revenue' ),
				'subtitle'              => '',
				'button_text'           => __( 'Add to Cart', 'revenue' ),
				'free_shipping_message' => __( 'Free Shipping', 'revenue' ),
				'countdown_message'     => __( 'Offer expires in', 'revenue' ),
			),
			'design_settings'    => array(
				'theme_color'          => '#111827',
				'template_type'        => 'light',
				'template_size'        => 'medium',
				'show_variation_image' => false,
			),
			'campaign_settings'  => array(
				'product_context'    => array(
					'product_id'                  => 0,
					'variation_id'                => 0,
					'is_variable_product'         => false,
					'trigger_variation_ids_json'  => '[]',
					'trigger_variation_rows_json' => '[]',
				),
				'show_free_shipping' => false,
				'tiers'              => array(),
			),
			'countdown_settings' => array(
				'show_countdown'    => false,
				'countdown_seconds' => 0,
			),
		);
	}

	/**
	 * Get array of published campaign types.
	 *
	 * @return array
	 */
	public function get_active_campaign_types() {
		$types = wp_cache_get( 'revenue_active_campaign_types', 'revenue' );

		if ( false === $types ) {
			$types = \Revenue\Includes\DB\Campaigns_DB::instance()->get_distinct_published_campaign_types();

			wp_cache_set( 'revenue_active_campaign_types', $types, 'revenue' );
		}

		return $types;
	}

	/**
	 * Clear campaign caches after insert/update/delete.
	 *
	 * @return void
	 */
	public function clear_campaign_caches( $campaign_id = 0 ) {
		$campaign_id = (int) $campaign_id;
		wp_cache_delete( 'revenue_active_campaign_types', 'revenue' );
		Campaigns_DB::instance()->clear_published_ids_cache();
		if ( $campaign_id ) {
			wp_cache_delete( $campaign_id, 'revenue_campaign_data' );
			Campaigns_DB::instance()->clear_trigger_caches( $campaign_id );
			wp_cache_delete( $campaign_id, 'revenue_campaign_offer_items' );
			wp_cache_delete( $campaign_id, 'revenue_campaign_meta' );
			wp_cache_delete( $campaign_id, 'revenue_campaigns' );
		}
	}

	/**
	 * Get native V3 campaign data strictly.
	 * Returns null if campaign is a Legacy V2 campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array|null Native V3 campaign array, or null if legacy or not found.
	 */
	public function get_native_v3_campaign_data( $campaign_id ) {
		$campaign_id = (int) $campaign_id;
		if ( ! $campaign_id || ! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_native_v3_campaign_id( $campaign_id ) ) {
			return null;
		}

		return $this->get_campaign_data( $campaign_id );
	}

	/**
	 * Get full campaign data by ID, hydrating table row + all meta + triggers.
	 *
	 * Cached per campaign ID in the 'revenue_campaign_data' group.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array|null Campaign data array, or null if not found.
	 */
	public function get_campaign_data( $campaign_id ) {
		$campaign_id = (int) $campaign_id;
		if ( ! $campaign_id || ! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_native_v3_campaign_id( $campaign_id ) ) {
			return null;
		}

		$cached = wp_cache_get( $campaign_id, 'revenue_campaign_data' );
		if ( false !== $cached ) {
			return $cached;
		}

		$db       = Campaigns_DB::instance();
		$campaign = $db->get_raw_campaign( $campaign_id );

		if ( ! $campaign || empty( $campaign->id ?? $campaign['id'] ?? 0 ) ) {
			return null;
		}

		$set_props = array();
		foreach ( array_keys( is_object( $campaign ) ? get_object_vars( $campaign ) : $campaign ) as $field ) {
			$set_props[ $field ] = is_object( $campaign ) ? $campaign->$field : $campaign[ $field ];
		}

		$set_props = Campaign_JSON_Util::decode_campaign_json_columns( $set_props );

		if ( isset( $set_props['campaign_name'] ) ) {
			$set_props['campaign_name'] = $this->decode_campaign_name( $set_props['campaign_name'] );
		}

		$set_props['campaign_trigger_items']         = $db->get_raw_campaign_triggers( $campaign_id );
		$set_props['campaign_trigger_exclude_items'] = $db->get_raw_campaign_triggers( $campaign_id, '', true );
		$set_props['offer_items']                    = $db->get_offer_items( $campaign_id );

		// Legacy compatibility shim (read-time v2 → v3 hydration).
		$set_props = \Revenue\Includes\Integrations\Legacy\Legacy_Compatibility_Registry::hydrate( $set_props );

		wp_cache_set( $campaign_id, $set_props, 'revenue_campaign_data' );

		return $set_props;
	}

	/**
	 * Warm get_campaign_data() for many campaigns: one query per table instead of five per campaign.
	 *
	 * @param int[] $campaign_ids Campaign IDs.
	 * @return void
	 */
	public function prime_campaign_data( array $campaign_ids ) {
		$ids = array();
		foreach ( array_unique( array_filter( array_map( 'absint', $campaign_ids ) ) ) as $campaign_id ) {
			if ( false === wp_cache_get( $campaign_id, 'revenue_campaign_data' ) ) {
				$ids[] = $campaign_id;
			}
		}
		if ( empty( $ids ) ) {
			return;
		}

		\Revenue\Includes\Legacy_V2\Legacy_V2_Router::prime_campaign_versions( $ids );
		$ids = array_values( array_filter( $ids, array( \Revenue\Includes\Legacy_V2\Legacy_V2_Router::class, 'is_native_v3_campaign_id' ) ) );
		if ( empty( $ids ) ) {
			return;
		}

		$db = Campaigns_DB::instance();
		$db->get_raw_campaigns_by_ids( $ids );
		$db->prime_raw_campaign_triggers( $ids );
		$db->prime_offer_items( $ids );

		foreach ( $ids as $campaign_id ) {
			$this->get_campaign_data( $campaign_id );
		}
	}

	/**
	 * Lightweight list retrieval for list views, without heavy enrichment.
	 *
	 * @param string $where_sql
	 * @param array  $where_args
	 * @param string $order_by
	 * @param string $order_sql
	 * @param int    $per_page
	 * @param int    $offset
	 * @return array[]
	 */
	public function get_campaign_list_by_query( $where_sql, $where_args, $order_by, $order_sql, $per_page, $offset ) {
		$campaign_db = Campaigns_DB::instance();

		// Cache key for identical list queries (short TTL).
		$cache_key = 'campaign_list_' . md5( serialize( array( $where_sql, $where_args, $order_by, $order_sql, (int) $per_page, (int) $offset ) ) );
		$cached    = wp_cache_get( $cache_key, 'revenue_campaigns_list' );
		if ( false !== $cached ) {
			return $cached;
		}

		// IDs first: sorting by an analytics metric needs the aggregates joined before LIMIT.
		$ordered_ids = $campaign_db->get_campaign_ids_by_query( $where_sql, $where_args, $order_by, $order_sql, $per_page, $offset );
		$rows        = $campaign_db->get_campaign_rows_by_ids( $ordered_ids );

		\Revenue\Includes\Legacy_V2\Legacy_V2_Router::prime_campaign_versions( wp_list_pluck( $rows, 'id' ) );

		// Own-product campaigns read their product below, so load those in bulk.
		$own_product_ids = array();
		foreach ( $rows as $row ) {
			if ( 'own_product' === ( $row['campaign_trigger_type'] ?? '' ) && ! empty( $row['product_id'] ) ) {
				$own_product_ids[] = (int) $row['product_id'];
			}
		}
		$campaign_db->prime_product_caches( $own_product_ids );

		$items = array();
		$ids   = array();
		foreach ( $rows as $row ) {
			$cid = isset( $row['id'] ) ? (int) $row['id'] : 0;
			if ( $cid ) {
				$ids[] = $cid;
			}
			$is_legacy     = \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign( $row );
			$items[ $cid ] = array(
				'id'                    => $cid,
				'campaign_version'      => $row['campaign_version'] ?? '',
				'is_legacy'             => $is_legacy,
				'runtime'               => $is_legacy ? 'v2' : 'v3',
				'product_id'            => isset( $row['product_id'] ) ? (int) $row['product_id'] : 0,
				'campaign_name'         => $is_legacy
					? ( $row['campaign_name'] ?? '' )
					: $this->normalize_campaign_name(
						array(
							'campaign_name' => $row['campaign_name'] ?? '',
							'campaign_type' => $row['campaign_type'] ?? '',
						)
					)['campaign_name'],
				'campaign_type'         => $row['campaign_type'] ?? '',
				'campaign_placement'    => $row['campaign_placement'] ?? '',
				'campaign_status'       => $row['campaign_status'] ?? '',
				'campaign_priority'     => Campaign_Handler_Manager::get_campaign_priority( $row['campaign_type'] ?? '' ),
				'campaign_trigger_type' => $row['campaign_trigger_type'] ?? '',
				'product_id'            => isset( $row['product_id'] ) ? (int) $row['product_id'] : 0,
				'date_created'          => $row['date_created'] ?? null,
				'date_modified'         => $row['date_modified'] ?? null,
				// placeholders for analytics/triggers filled below
				'triggers'              => array(),
				'total_impressions'     => 0,
				'total_add_to_cart'     => 0,
				'total_checkout'        => 0,
				'conversion_rate'       => 0,
				'total_orders'          => 0,
				'total_sales'           => '0',
			);
		}

		// Batch fetch analytics/order totals and merge.
		if ( ! empty( $ids ) ) {
			$analytics_map = \Revenue\Includes\DB\Analytics_DB::instance()->get_totals_for_campaign_ids( $ids );
			foreach ( $ids as $cid ) {
				if ( isset( $analytics_map[ $cid ] ) ) {
					$a                                  = $analytics_map[ $cid ];
					$items[ $cid ]['total_add_to_cart'] = isset( $a['total_add_to_cart'] ) ? (int) $a['total_add_to_cart'] : 0;
					$items[ $cid ]['total_checkout']    = isset( $a['total_checkout'] ) ? (int) $a['total_checkout'] : 0;
					$items[ $cid ]['total_orders']      = isset( $a['total_orders'] ) ? (int) $a['total_orders'] : 0;
					$items[ $cid ]['total_impressions'] = isset( $a['total_impressions'] ) ? (int) $a['total_impressions'] : 0;
					$items[ $cid ]['total_sales']       = isset( $a['total_sales'] ) ? (string) $a['total_sales'] : '0';
					$items[ $cid ]['conversion_rate']   = $items[ $cid ]['total_impressions'] > 0 ? round( ( $items[ $cid ]['total_orders'] / max( 1, $items[ $cid ]['total_impressions'] ) ) * 100, 2 ) : 0;
				}
			}

			// Triggers: batch fetch triggers for all IDs in one query.
			$triggers_map = Campaigns_DB::instance()->get_triggers_for_campaign_ids( $ids );
			foreach ( $ids as $cid ) {
				$items[ $cid ]['triggers'] = isset( $triggers_map[ $cid ] ) ? array_values( $triggers_map[ $cid ] ) : array();

				// Filter BXGY triggers: only show X (buy/trigger) products, not Y (get/free) products
				if ( 'buy_x_get_y' === $items[ $cid ]['campaign_type'] && ! empty( $items[ $cid ]['triggers'] ) ) {
					$items[ $cid ]['triggers'] = array_filter(
						$items[ $cid ]['triggers'],
						function ( $trigger ) {
							return ( $trigger['item_role'] ?? $trigger['role'] ?? '' ) !== 'bxgy_y';
						}
					);
					$items[ $cid ]['triggers'] = array_values( $items[ $cid ]['triggers'] );
				}

				// Bundle/mix-match campaigns write no trigger rows (the campaign is the product); use campaigns.product_id.
				if ( empty( $items[ $cid ]['triggers'] ) && 'own_product' === $items[ $cid ]['campaign_trigger_type'] && ! empty( $items[ $cid ]['product_id'] ) ) {
					$product = wc_get_product( $items[ $cid ]['product_id'] );
					if ( $product ) {
						$items[ $cid ]['triggers'] = array(
							array(
								'id'           => $product->get_id(),
								'product_id'   => $product->get_id(),
								'variation_id' => 0,
								'trigger_type' => 'products',
								'item_name'    => wp_strip_all_tags( $product->get_name() ),
								'name'         => wp_strip_all_tags( $product->get_name() ),
								'thumbnail'    => \Revenue\Includes\Campaigns\Campaign_Data_Helper::instance()->get_product_thumbnail_url( $product ),
								'imgSrc'       => \Revenue\Includes\Campaigns\Campaign_Data_Helper::instance()->get_product_thumbnail_url( $product ),
								'url'          => get_permalink( $product->get_id() ),
								'permalink'    => get_permalink( $product->get_id() ),
							),
						);
					}
				}
			}
		}

		// Return numeric-indexed array and cache for short TTL.
		$items = array_values( $items );
		wp_cache_set( $cache_key, $items, 'revenue_campaigns_list', 30 );

		return $items;
	}

	public function get_campaigns( $args ) {
		$campaign_db = Campaigns_DB::instance();

		$args = wp_parse_args(
			$args,
			array(
				'page'          => 'product_page',
				'product_id'    => '',
				'exclude'       => array(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- campaign trigger array key, not a post query
				'trigger_type'  => 'all_products',
				'campaign_type' => '',
			)
		);

		if ( ! is_array( $args['exclude'] ) ) {
			$args['exclude'] = array(); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- campaign trigger array key, not a post query
		}

		$trigger_type = $args['trigger_type'];
		$exclude      = $args['exclude'];

		$cache_key = 'revenue_campaigns_' . md5( serialize( $args ) );
		$res       = wp_cache_get( $cache_key, 'revenue_campaigns' );

		if ( false === $res ) {
			$res = $campaign_db->get_published_campaign_ids_by_trigger( $trigger_type, $exclude, $args['campaign_type'] );

			wp_cache_set( $cache_key, $res, 'revenue_campaigns', 3600 );
		}

		return $res;
	}

	/**
	 * Check whether publishing a fixed campaign would stack under another one.
	 *
	 * @param array $candidate Campaign payload, optionally partial when `id` is present.
	 * @return array
	 */
	public function get_all_page_banner_publish_conflict( array $candidate ): array {
		$campaign_id = isset( $candidate['id'] ) ? absint( $candidate['id'] ) : 0;
		$existing    = $campaign_id ? $this->get_campaign_data( $campaign_id ) : array();

		if ( $campaign_id && ! is_array( $existing ) ) {
			return array(
				'has_conflict' => false,
				'kind'         => '',
				'surface'      => '',
				'position'     => '',
				'campaigns'    => array(),
			);
		}

		$effective = is_array( $existing ) ? array_replace_recursive( $existing, $candidate ) : $candidate;
		$status    = sanitize_key( (string) ( $effective['campaign_status'] ?? '' ) );
		$targets   = $this->resolve_fixed_stack_targets( $effective );
		$target    = $targets[0] ?? array(
			'kind'     => '',
			'surface'  => '',
			'position' => '',
		);

		if ( 'publish' !== $status || empty( $targets ) ) {
			return array(
				'has_conflict' => false,
				'kind'         => $target['kind'] ?? '',
				'surface'      => $target['surface'] ?? '',
				'position'     => $target['position'] ?? '',
				'campaigns'    => array(),
			);
		}

		$conflicts = array();
		foreach ( array_keys( Campaign_Module_Map::all() ) as $campaign_type ) {
			foreach ( Campaigns_DB::instance()->get_campaign_ids_by_type_status( $campaign_type, 'publish' ) as $row ) {
				$existing_id = absint( $row['id'] ?? 0 );
				if ( ! $existing_id || $existing_id === $campaign_id ) {
					continue;
				}

				$published = $this->get_campaign_data( $existing_id );
				if ( ! is_array( $published ) ) {
					continue;
				}

				$published_targets = $this->resolve_fixed_stack_targets( $published );
				$matched_target    = null;
				foreach ( $targets as $candidate_target ) {
					foreach ( $published_targets as $published_target ) {
						if ( $this->fixed_stack_targets_conflict( $candidate_target, $published_target ) ) {
							$matched_target = $candidate_target;
							break 2;
						}
					}
				}

				if ( ! $matched_target ) {
					continue;
				}

				if ( empty( $conflicts ) ) {
					$target = $matched_target;
				} elseif (
					( $target['kind'] ?? '' ) !== ( $matched_target['kind'] ?? '' ) ||
					( $target['surface'] ?? '' ) !== ( $matched_target['surface'] ?? '' ) ||
					( $target['position'] ?? '' ) !== ( $matched_target['position'] ?? '' )
				) {
					continue;
				}

				$published = $this->normalize_campaign_name( $published );

				$conflicts[] = array(
					'id'            => $existing_id,
					'campaign_name' => (string) ( $published['campaign_name'] ?? '' ),
					'campaign_type' => (string) ( $published['campaign_type'] ?? '' ),
				);
			}
		}

		usort(
			$conflicts,
			function ( $a, $b ) {
				return (int) $a['id'] <=> (int) $b['id'];
			}
		);

		return array(
			'has_conflict' => ! empty( $conflicts ),
			'kind'         => $target['kind'] ?? '',
			'surface'      => $target['surface'] ?? '',
			'position'     => $target['position'] ?? '',
			'campaigns'    => $conflicts,
		);
	}

	/**
	 * Determine whether two fixed campaign placements can stack in the same place.
	 *
	 * @param array $left  First stack target.
	 * @param array $right Second stack target.
	 * @return bool
	 */
	private function fixed_stack_targets_conflict( array $left, array $right ): bool {
		if (
			empty( $left['kind'] ) ||
			empty( $right['kind'] ) ||
			$left['kind'] !== $right['kind'] ||
			( $left['position'] ?? '' ) !== ( $right['position'] ?? '' )
		) {
			return false;
		}

		if ( 'banner' === $left['kind'] ) {
			return 'all_page' === ( $left['surface'] ?? '' ) && 'all_page' === ( $right['surface'] ?? '' );
		}

		return $this->surfaces_can_overlap( (string) ( $left['surface'] ?? '' ), (string) ( $right['surface'] ?? '' ) );
	}

	/**
	 * Resolve a campaign placement that should warn before stacking.
	 *
	 * @param array $campaign Campaign payload.
	 * @return array<int,array{kind:string,surface:string,position:string}>
	 */
	private function resolve_fixed_stack_targets( array $campaign ): array {
		$surfaces = $this->resolve_fixed_stack_surfaces( $campaign );
		$targets  = array();

		foreach ( $surfaces as $surface ) {
			$target = $this->resolve_fixed_stack_target_for_surface( $campaign, $surface );
			if ( ! empty( $target['position'] ) ) {
				$targets[] = $target;
			}
		}

		return $targets;
	}

	/**
	 * Resolve the active surfaces that should be checked for stacking conflicts.
	 *
	 * @param array $campaign Campaign payload.
	 * @return string[]
	 */
	private function resolve_fixed_stack_surfaces( array $campaign ): array {
		$surfaces = array();

		if ( isset( $campaign['campaign_placements'] ) && is_array( $campaign['campaign_placements'] ) ) {
			$surfaces = $campaign['campaign_placements'];
		} elseif ( isset( $campaign['campaign_settings']['active_pages'] ) && is_array( $campaign['campaign_settings']['active_pages'] ) ) {
			$surfaces = $campaign['campaign_settings']['active_pages'];
		}

		$surfaces = array_values(
			array_unique(
				array_filter(
					array_map(
						static function ( $surface ) {
							return sanitize_key( (string) $surface );
						},
						$surfaces
					)
				)
			)
		);

		if ( in_array( 'all_page', $surfaces, true ) ) {
			return array( 'all_page' );
		}

		if ( ! empty( $surfaces ) ) {
			return $surfaces;
		}

		$campaign_surface = sanitize_key( (string) ( $campaign['campaign_placement'] ?? '' ) );

		return '' !== $campaign_surface ? array( $campaign_surface ) : array();
	}

	/**
	 * Resolve a campaign placement that should warn before stacking.
	 *
	 * @param array  $campaign Campaign payload.
	 * @param string $surface  Placement surface.
	 * @return array{kind:string,surface:string,position:string}
	 */
	private function resolve_fixed_stack_target_for_surface( array $campaign, string $surface ): array {
		$surface   = sanitize_key( $surface );
		$placement = Campaign_Placement::resolve( $campaign, $surface );
		$surface   = (string) ( $placement['surface'] ?? '' );
		$mode      = (string) ( $placement['render_mode'] ?? '' );

		if ( 'drawer' === $mode ) {
			return array(
				'kind'     => 'drawer',
				'surface'  => $surface,
				'position' => (string) ( $placement['drawer_position'] ?? '' ),
			);
		}

		if ( 'all_page' === $surface && 'inpage' === $mode ) {
			$position = sanitize_key( (string) ( $placement['inpage_position'] ?? '' ) );

			return array(
				'kind'     => 'banner',
				'surface'  => 'all_page',
				'position' => in_array( $position, array( 'top', 'bottom' ), true ) ? $position : '',
			);
		}

		return array(
			'kind'     => '',
			'surface'  => '',
			'position' => '',
		);
	}

	/**
	 * Whether two placement surfaces can render together on the same storefront request.
	 *
	 * @param string $left  First surface.
	 * @param string $right Second surface.
	 * @return bool
	 */
	private function surfaces_can_overlap( string $left, string $right ): bool {
		return '' !== $left && '' !== $right && ( $left === $right || 'all_page' === $left || 'all_page' === $right );
	}

	public function get_available_campaigns(
		$product_id,
		$placement,
		$display_type = '',
		$position = '',
		$with_ids = false,
		$is_cart = false,
		$campaign_type = ''
	) {
		$product_id = (int) $product_id;

		// If placement is empty (e.g., cart runtime checking for active Spending Goal or Free Shipping Bar),
		// query all published campaigns of that type directly to bypass surface hook checks.
		if ( empty( $placement ) ) {
			$ids   = array();
			$types = $campaign_type ? array( $campaign_type ) : array_keys( Campaign_Module_Map::all() );
			foreach ( $types as $type ) {
				foreach ( \Revenue\Includes\DB\Campaigns_DB::instance()->get_campaign_ids_by_type_status( $type, 'publish' ) as $row ) {
					if ( ! empty( $row['id'] ) ) {
						$ids[] = (int) $row['id'];
					}
				}
			}

			$this->prime_campaign_data( $ids );

			$result = array();
			foreach ( array_unique( $ids ) as $camp_id ) {
				$campaign = $this->get_campaign_view_data( $camp_id, 'frontend' );
				if ( ! $campaign || ! $this->is_campaign_eligible( $campaign ) ) {
					continue;
				}
				// This branch bypasses the resolver, so repeat its in-cart hide check here.
				if ( revenue()->is_hide_campaign( $camp_id, sanitize_key( (string) ( $campaign['campaign_type'] ?? '' ) ) ) ) {
					continue;
				}
				$result[ $camp_id ] = $campaign;
			}

			if ( $with_ids ) {
				return array(
					'campaigns' => $result,
					'ids'       => array_keys( $result ),
				);
			}
			return $result;
		}

		// Otherwise, translate positional arguments to the unified V2 resolver context.
		$product_ids = array();
		if ( $product_id ) {
			$product_ids[] = (int) $product_id;
			$product       = wc_get_product( $product_id );
			if ( $product ) {
				if ( $product->is_type( 'variation' ) ) {
					$product_ids[] = (int) $product->get_parent_id();
				} elseif ( $product->is_type( 'variable' ) ) {
					$product_ids = array_merge( $product_ids, array_map( 'intval', $product->get_children() ) );
				}
			}
		} elseif ( 'thankyou_page' === $placement ) {
			// The cart is emptied at checkout; the order items are the only product context.
			$product_ids = \Revenue\Includes\Runtime\Frontend_Runtime::instance()->get_order_context_product_ids();
		} elseif ( $is_cart ) {
			$product_ids = \Revenue\Includes\Runtime\Frontend_Runtime::instance()->get_cart_context_product_ids();
		}
		$product_ids = array_values( array_unique( array_filter( array_map( 'intval', $product_ids ) ) ) );

		$category_ids = array();
		foreach ( $product_ids as $p_id ) {
			if ( $p_id ) {
				$category_ids = array_merge( $category_ids, revenue()->get_product_category_ids( $p_id ) );
			}
		}
		$category_ids = array_values( array_unique( array_filter( array_map( 'intval', $category_ids ) ) ) );

		$context = array(
			'surface'      => $placement,
			'mode'         => $display_type ?: 'inpage',
			'position'     => $position,
			'product_id'   => $product_id,
			'product_ids'  => $product_ids,
			'category_ids' => $category_ids,
		);

		$campaigns = \Revenue\Includes\Runtime\Frontend_Campaign_Resolver::instance()->get_renderable_campaigns( $context );

		if ( $campaign_type ) {
			$campaigns = array_filter(
				$campaigns,
				function ( $campaign ) use ( $campaign_type ) {
					return isset( $campaign['campaign_type'] ) && $campaign['campaign_type'] === $campaign_type;
				}
			);
		}

		$result = array();
		foreach ( $campaigns as $campaign ) {
			$result[ $campaign['id'] ] = $campaign;
		}

		if ( $with_ids ) {
			return array(
				'campaigns' => $result,
				'ids'       => array_keys( $result ),
			);
		}

		return $result;
	}

	public function is_campaign_eligible( array $campaign ) {
		return in_array(
			$campaign['campaign_status'] ?? 'publish',
			array( 'publish', 'active' ),
			true
		)
			&& \Revenue\Includes\Campaigns\Campaign_Runnable::is_runnable( $campaign )
			&& Campaign_Date_Util::is_campaign_eligible( $campaign );
	}

	/**
	 * Return frontend in-page positions grouped by page.
	 *
	 * @return array
	 */
	public function get_campaign_inpage_positions(): array {
		return array(
			'product_page'  => array(
				'before_add_to_cart_button'     => __( 'Before add to cart button', 'revenue' ),
				'after_add_to_cart_button'      => __( 'After add to cart button', 'revenue' ),
				'before_add_to_cart_quantity'   => __( 'Before add to cart quantity', 'revenue' ),
				'after_add_to_cart_quantity'    => __( 'After add to cart quantity', 'revenue' ),
				'rvex_below_the_product_title'  => __( 'After product title', 'revenue' ),
				'rvex_below_the_product_price'  => __( 'After product price', 'revenue' ),
				'before_add_to_cart_form'       => __( 'Before add to cart form', 'revenue' ),
				'after_add_to_cart_form'        => __( 'After add to cart form', 'revenue' ),
				'before_single_product_summary' => __( 'Before single product summary', 'revenue' ),
				'after_single_product_summary'  => __( 'After Product Description', 'revenue' ),
				'before_single_product'         => __( 'Before single product', 'revenue' ),
				'after_single_product'          => __( 'After single product', 'revenue' ),
			),
			'shop_page'     => array(
				'shop_loop_item_title'       => __( 'Before product title', 'revenue' ),
				'after_shop_loop_item_title' => __( 'After product title', 'revenue' ),
			),
			'cart_page'     => array(
				'before_cart_table'    => __( 'Before cart table', 'revenue' ),
				'after_cart_table'     => __( 'After cart table', 'revenue' ),
				'before_cart'          => __( 'Before cart', 'revenue' ),
				'after_cart'           => __( 'After cart', 'revenue' ),
				'before_cart_totals'   => __( 'Before cart totals', 'revenue' ),
				'after_cart_totals'    => __( 'After cart totals', 'revenue' ),
				'proceed_to_checkout'  => __( 'After proceed to checkout', 'revenue' ),
				'cart_item_name'       => __( 'Cart item name', 'revenue' ),
				'after_cart_item_name' => __( 'After product title', 'revenue' ),
				'cart_item_price'      => __( 'After cart item price', 'revenue' ),
			),
			'thankyou_page' => array(
				'before_thankyou' => __( 'Before thank you message', 'revenue' ),
				'thankyou'        => __( 'After thank you message', 'revenue' ),
			),
		);
	}

	/**
	 * Flush the per-product trigger lookup cache when a product's categories change (Quick Edit, bulk edit).
	 *
	 * @param int    $object_id  The product (post) ID.
	 * @param array  $terms      Array of term IDs/slugs set.
	 * @param array  $tt_ids     Array of term taxonomy IDs.
	 * @param string $taxonomy   The taxonomy name.
	 * @param bool   $append     Whether terms were appended.
	 * @param array  $old_tt_ids Previous term taxonomy IDs.
	 * @return void
	 */
	public function flush_product_lookup_cache_on_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ): void {
		if ( 'product_cat' !== $taxonomy ) {
			return;
		}
		// Only flush if categories actually changed.
		if ( array_diff( $tt_ids, $old_tt_ids ) || array_diff( $old_tt_ids, $tt_ids ) ) {
			wp_cache_delete( 'lookup_' . (int) $object_id, 'revenue_campaign_lookup' );
		}
	}

	public function get_current_page() {
		$which_page = '';
		if ( is_product() ) {
			$which_page = 'product_page';
		} elseif ( is_cart() ) {
			$which_page = 'cart_page';
		} elseif ( is_shop() ) {
			$which_page = 'shop_page';
		} elseif ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			$which_page = 'thankyou_page';
		} elseif ( is_account_page() ) {
			$which_page = 'my_account';
		} elseif ( is_checkout() ) {
			$which_page = 'checkout_page';
		}

		return $which_page;
	}

	// === FRONTEND HOOKS & CUSTOM FILTERS ===

	/**
	 * Register campaign service WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'revenue_campaign_before_header', array( $this, 'add_edit_campaign_link' ) );
		add_action( 'set_object_terms', array( $this, 'flush_product_lookup_cache_on_terms' ), 10, 6 );
	}

	public function add_edit_campaign_link( $campaign_id ) {
		$has_permission = current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
		if ( ! $has_permission ) {
			return;
		}

		$campaign_id = absint( $campaign_id );
		if ( ! $campaign_id || ( class_exists( \Revenue\Includes\Legacy_V2\Legacy_V2_Router::class ) && \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ) ) {
			return;
		}

		$slug          = apply_filters( 'revenue_menu_slug', 'revenue' );
		$campaign      = $this->get_campaign_data( $campaign_id );
		$campaign_type = is_array( $campaign ) ? sanitize_key( (string) ( $campaign['campaign_type'] ?? '' ) ) : '';

		$route = (string) apply_filters( 'revenue_campaign_admin_route', 'bundles/' . $campaign_id, $campaign_type, $campaign_id );

		$url = add_query_arg( 'page', $slug, admin_url( 'admin.php' ) ) . '#/' . $route;

		printf(
			'<a class="rev-admin-edit" data-revx-role="admin-edit" target="_blank" rel="noopener noreferrer" href="%1$s" aria-label="%2$s" title="%2$s"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
			<path d="M13 21H21" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
			<path d="M20.0651 7.39423L7.09967 20.4114C6.72438 20.7882 6.21446 21 5.68265 21H4.00383C3.44943 21 3 20.5466 3 19.9922V18.2987C3 17.7696 3.20962 17.2621 3.58297 16.8873L16.5517 3.86681C19.5632 1.34721 22.5747 4.87462 20.0651 7.39423Z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
			<path d="M15.3097 5.30981L18.7274 8.72755" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
		</svg><span class="rev-admin-edit__label">%3$s</span></a>',
			esc_url( $url ),
			esc_attr__( 'Edit', 'revenue' ),
			esc_html__( 'Edit', 'revenue' )
		);
	}

	public function checkout_common_position_callback( $position = '', $which_page = 'checkout_page' ) {
		// Obsolete: Campaigns are dynamically injected via Frontend_Runtime within Gutenberg blocks.
	}
}
