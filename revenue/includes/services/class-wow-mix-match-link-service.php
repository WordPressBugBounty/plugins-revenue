<?php
/**
 * Wow Mix Match product <-> campaign link service.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Services;

use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Products\Product_Type_Registrar;
use Revenue\Includes\Products\Wow_Mix_Match\WC_Product_Wow_Mix_Match;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the `mix_match_product`-specific half of the product <-> campaign link.
 *
 * Lifecycle listeners and detach live on `Wow_Bundle_Link_Service` and cover this type too.
 *
 * @see \Revenue\Includes\Services\Wow_Bundle_Link_Service
 */
class Wow_Mix_Match_Link_Service {

	/**
	 * Link origin: the product was created by the builder.
	 *
	 * @var string
	 */
	const ORIGIN_CREATED = Wow_Bundle_Link_Service::ORIGIN_CREATED;

	/**
	 * Link origin: an existing product was linked.
	 *
	 * @var string
	 */
	const ORIGIN_LINKED = Wow_Bundle_Link_Service::ORIGIN_LINKED;

	/**
	 * Register the hooks.
	 *
	 * Intentionally empty: `Wow_Bundle_Link_Service::init()` owns the lifecycle hooks for both types.
	 *
	 * @return void
	 */
	public static function init() {
	}

	/**
	 * Create a brand-new `wow_mix_match` product for a campaign and link the two.
	 *
	 * Created with no price; `Wow_Mix_Match_Price_Sync` fills it in on `revenue_wow_bundle_attached`.
	 *
	 * @param int   $campaign_id Campaign to attach to.
	 * @param array $args        Optional overrides: `name`, `status`.
	 * @return int|WP_Error New product ID, or an error.
	 */
	public static function create_and_attach( $campaign_id, array $args = array() ) {

		$permission = Wow_Bundle_Link_Service::authorize_product_mutation();
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		$campaign = self::get_campaign( $campaign_id );

		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}

		$existing = (int) $campaign->product_id;

		if ( $existing ) {
			return new WP_Error(
				'revenue_mix_match_already_linked',
				__( 'This bundle is already linked to a product.', 'revenue' ),
				array( 'product_id' => $existing )
			);
		}

		$name = isset( $args['name'] ) ? trim( (string) $args['name'] ) : '';

		if ( '' === $name ) {
			/* translators: %d: campaign ID. */
			$name = sprintf( __( 'Mix Match Product #%d', 'revenue' ), (int) $campaign->id );
		}

		$status     = isset( $args['status'] ) ? (string) $args['status'] : self::project_post_status( $campaign->campaign_status );
		$permission = Wow_Bundle_Link_Service::authorize_product_mutation( 0, 'publish' === $status );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		$product = new WC_Product_Wow_Mix_Match();
		$product->set_name( $name );
		$product->set_status( $status );
		$product->set_catalog_visibility( 'visible' );

		$product_id = $product->save();

		if ( ! $product_id ) {
			return new WP_Error( 'revenue_mix_match_product_not_created', __( 'The Wow Mix Match product could not be created.', 'revenue' ) );
		}

		return self::write_link( (int) $campaign->id, (int) $product_id, self::ORIGIN_CREATED );
	}

	/**
	 * Convert an existing product into a `wow_mix_match` and link it to a campaign.
	 *
	 * Simple products only. `_revx_pre_bundle_price` is captured before the type flip so detach can restore it.
	 *
	 * @param int $campaign_id Campaign to attach to.
	 * @param int $product_id  Existing product to convert.
	 * @return true|WP_Error
	 */
	public static function attach_existing( $campaign_id, $product_id ) {

		$campaign = self::get_campaign( $campaign_id );

		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}

		$product_id = absint( $product_id );
		$permission = Wow_Bundle_Link_Service::authorize_product_mutation( $product_id );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		$product = $product_id ? wc_get_product( $product_id ) : null;

		if ( ! $product ) {
			return new WP_Error( 'revenue_mix_match_product_missing', __( 'That product does not exist.', 'revenue' ) );
		}

		$current_type = $product->get_type();

		if ( 'simple' !== $current_type && Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE !== $current_type ) {
			return new WP_Error(
				'revenue_mix_match_unsupported_product_type',
				__( 'Wow Mix Match only supports converting simple products.', 'revenue' )
			);
		}

		$holder = Campaigns_DB::instance()->get_campaign_id_by_product_id( $product_id );

		if ( $holder && $holder !== (int) $campaign->id ) {
			return new WP_Error(
				'revenue_mix_match_product_taken',
				__( 'That product is already linked to another bundle.', 'revenue' ),
				array( 'campaign_id' => $holder )
			);
		}

		$linked_product = (int) $campaign->product_id;

		if ( $linked_product && $linked_product !== $product_id ) {
			return new WP_Error(
				'revenue_mix_match_already_linked',
				__( 'This bundle is already linked to a different product. Detach it first.', 'revenue' ),
				array( 'product_id' => $linked_product )
			);
		}

		if ( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE !== $current_type ) {
			// Raw postmeta: a half-converted product's data store may return a derived value.
			$pre_price = get_post_meta( $product_id, '_regular_price', true );

			if ( '' !== $pre_price && null !== $pre_price ) {
				update_post_meta( $product_id, '_revx_pre_bundle_price', $pre_price );
			}

			$mix_match = new WC_Product_Wow_Mix_Match( $product_id );
			$mix_match->save();
		}

		$result = self::write_link( (int) $campaign->id, $product_id, self::ORIGIN_LINKED );

		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Write both sides of the link.
	 *
	 * Same order as `Wow_Bundle_Link_Service::write_link()`; fires the shared attach action.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param int    $product_id  Product ID.
	 * @param string $origin      One of the ORIGIN_* constants.
	 * @return int|WP_Error Product ID on success.
	 */
	private static function write_link( $campaign_id, $product_id, $origin ) {

		$updated = Campaigns_DB::instance()->update_campaign_field( $campaign_id, 'product_id', $product_id );

		if ( false === $updated ) {
			return new WP_Error( 'revenue_mix_match_link_failed', __( 'The bundle could not be linked to the product.', 'revenue' ) );
		}

		update_post_meta( $product_id, '_revx_campaign_id', $campaign_id );
		update_post_meta( $product_id, '_revx_link_origin', $origin );

		Campaigns_DB::instance()->clear_campaign_runtime_cache( $campaign_id );

		/** This action is documented in Wow_Bundle_Link_Service::write_link(). */
		do_action( 'revenue_wow_bundle_attached', $product_id, $campaign_id, $origin );

		return $product_id;
	}

	/**
	 * Break a campaign's link and hand the product back as a plain simple product.
	 *
	 * Forwards to `Wow_Bundle_Link_Service::detach()`, which is type-agnostic.
	 *
	 * @param int $campaign_id Campaign to detach.
	 * @return true|WP_Error
	 */
	public static function detach( $campaign_id ) {
		return Wow_Bundle_Link_Service::detach( $campaign_id );
	}

	/**
	 * Load a campaign row, or explain why it cannot be used.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return object|WP_Error
	 */
	private static function get_campaign( $campaign_id ) {

		$campaign_id = absint( $campaign_id );
		$row         = $campaign_id ? Campaigns_DB::instance()->get_campaign_row( $campaign_id ) : null;

		if ( ! $row ) {
			return new WP_Error( 'revenue_mix_match_invalid_campaign', __( 'Bundle not found.', 'revenue' ) );
		}

		if ( 'mix_match_product' !== $row->campaign_type ) {
			return new WP_Error(
				'revenue_mix_match_wrong_campaign_type',
				__( 'Only a Wow Mix Match can be linked to a product.', 'revenue' )
			);
		}

		return $row;
	}

	/**
	 * Project a campaign status onto a post status: anything but `publish` becomes `draft`.
	 *
	 * @param string $campaign_status Campaign status.
	 * @return string
	 */
	private static function project_post_status( $campaign_status ) {
		return 'publish' === $campaign_status ? 'publish' : 'draft';
	}
}
