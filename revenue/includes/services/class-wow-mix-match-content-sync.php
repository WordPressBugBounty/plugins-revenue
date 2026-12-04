<?php
/**
 * Wow Mix Match content write-through.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Services;

use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Products\Product_Type_Registrar;

defined( 'ABSPATH' ) || exit;

/**
 * Mirrors the builder's title, short description and main image onto the linked `wow_mix_match`
 * product post.
 *
 * Unlike the price sync, content does not differ between product types, so this forwards into
 * {@see Wow_Bundle_Content_Sync::sync_linked_content()} with its own campaign type, product type and
 * `..._content_synced` action (D-M04). An empty builder field means "not specified", never "clear it"
 * (D-015). The read-back is `Wow_Bundle_Content_Sync::read_product_content()`, shared too.
 *
 * @see docs/campaigns/mix-match-product/README.md
 * @see \Revenue\Includes\Services\Wow_Bundle_Content_Sync
 */
class Wow_Mix_Match_Content_Sync {

	/**
	 * Register the hooks.
	 *
	 * One listener on the shared `revenue_wow_bundle_attached`. The bundle's listener on it is a no-op
	 * for a mix match campaign, so there is no ordering constraint.
	 *
	 * @return void
	 */
	public static function init() {

		add_action( 'revenue_wow_bundle_attached', array( __CLASS__, 'on_mix_match_attached' ) );
	}

	/**
	 * Mirror the campaign's content fields onto the linked product post.
	 *
	 * Called unconditionally on every campaign save; other types and unlinked campaigns return false.
	 *
	 * @param int        $campaign_id Campaign ID.
	 * @param array|null $args        Campaign payload, when the caller already has it.
	 * @return bool Whether anything was written.
	 */
	public static function sync_campaign( $campaign_id, $args = null ) {

		return Wow_Bundle_Content_Sync::sync_linked_content(
			$campaign_id,
			$args,
			'mix_match_product',
			Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE,
			'revenue_wow_mix_match_content_synced'
		);
	}

	/**
	 * `revenue_wow_bundle_attached`: seed the product's content the moment it gains a campaign.
	 *
	 * Not type-filtered: a product belongs to one campaign, and `sync_campaign()` rejects any that is
	 * not a `mix_match_product`.
	 *
	 * @param int $product_id Product that was linked.
	 * @return void
	 */
	public static function on_mix_match_attached( $product_id ) {

		$campaign_id = Campaigns_DB::instance()->get_campaign_id_by_product_id( $product_id );

		if ( $campaign_id ) {
			self::sync_campaign( $campaign_id );
		}
	}
}
