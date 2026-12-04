<?php
/**
 * Non-destructive converter from Legacy V2 campaign to Native V3 campaign.
 *
 * @package Revenue\Includes\Legacy_V2
 */

namespace Revenue\Includes\Legacy_V2;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Integrations\Legacy\Legacy_Compatibility_Registry;
use WP_Error;

class Legacy_V2_Converter {

	/**
	 * Convert a legacy V2 campaign into a NEW native V3 draft campaign.
	 * The original legacy V2 campaign is never mutated or deleted.
	 *
	 * @param int $legacy_campaign_id Legacy V2 campaign ID.
	 * @return int|WP_Error New V3 campaign ID or WP_Error.
	 */
	public static function convert_to_v3( $legacy_campaign_id ) {
		$legacy_campaign_id = (int) $legacy_campaign_id;

		if ( ! Legacy_V2_Router::is_legacy_campaign_id( $legacy_campaign_id ) ) {
			return new WP_Error( 'not_legacy_campaign', __( 'Campaign is already a native V3 campaign.', 'revenue' ) );
		}

		$raw_campaign = Legacy_V2_Repository::get_campaign( $legacy_campaign_id );
		if ( ! $raw_campaign ) {
			return new WP_Error( 'campaign_not_found', __( 'Legacy campaign not found.', 'revenue' ) );
		}

		$meta             = Legacy_V2_Repository::get_campaign_meta( $legacy_campaign_id );
		$triggers         = Legacy_V2_Repository::get_campaign_triggers( $legacy_campaign_id );
		$trigger_excludes = Legacy_V2_Repository::get_campaign_trigger_excludes( $legacy_campaign_id );

		$combined_data                                   = array_merge( $raw_campaign, $meta );
		$combined_data['campaign_trigger_items']         = $triggers;
		$combined_data['campaign_trigger_exclude_items'] = $trigger_excludes;
		$combined_data['triggers']                       = $triggers;
		$combined_data['trigger_excludes']               = $trigger_excludes;

		// Hydrate V2 campaign payload to V3 structure
		$v3_props = Legacy_Compatibility_Registry::hydrate( $combined_data );

		// Set new V3 properties
		unset( $v3_props['id'] );
		$v3_props['campaign_name']    = ( $raw_campaign['campaign_name'] ?? 'Converted Campaign' ) . ' (V3)';
		$v3_props['campaign_status']  = 'draft';
		$v3_props['campaign_version'] = REVENUE_VER;

		// Save complete V3 campaign via Campaign_Service
		$service         = \Revenue\Includes\Services\Campaign_Service::instance();
		$new_campaign_id = $service->save_campaign( $v3_props );

		if ( is_wp_error( $new_campaign_id ) || ! $new_campaign_id ) {
			return is_wp_error( $new_campaign_id ) ? $new_campaign_id : new WP_Error( 'conversion_failed', __( 'Failed to create new V3 converted campaign.', 'revenue' ) );
		}

		return (int) $new_campaign_id;
	}
}
