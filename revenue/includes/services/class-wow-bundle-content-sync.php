<?php
/**
 * Wow Bundle content sync.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Services;

use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Products\Product_Type_Registrar;

defined( 'ABSPATH' ) || exit;

/**
 * Mirrors the builder's title, short description and main image onto the linked `wow_bundle` post.
 *
 * Last writer wins, but an empty builder field is skipped, never treated as "clear it".
 */
class Wow_Bundle_Content_Sync {

	/**
	 * Product IDs currently being written, keyed by ID.
	 *
	 * @var array<int, bool>
	 */
	private static $syncing = array();

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public static function init() {

		add_action( 'revenue_wow_bundle_attached', array( __CLASS__, 'on_bundle_attached' ) );
	}

	/**
	 * Push the campaign's product-content fields onto its linked product.
	 *
	 * Safe for any campaign: non-bundle and unlinked ones are a no-op.
	 *
	 * @param int        $campaign_id Campaign ID.
	 * @param array|null $args        Campaign payload, re-read from the database if null.
	 * @return bool Whether anything was written.
	 */
	public static function sync_campaign( $campaign_id, $args = null ) {

		return self::sync_linked_content(
			$campaign_id,
			$args,
			'bundle_product',
			Product_Type_Registrar::PRODUCT_TYPE,
			'revenue_wow_bundle_content_synced'
		);
	}

	/**
	 * The write-through itself, shared with `Wow_Mix_Match_Content_Sync`.
	 *
	 * @param int         $campaign_id   Campaign ID.
	 * @param array|null  $args          Campaign payload, when the caller already has it.
	 * @param string      $campaign_type The campaign type this writer owns.
	 * @param string      $product_type  The WooCommerce product type it may write to.
	 * @param string      $synced_hook   Action fired after a successful write.
	 * @return bool Whether anything was written.
	 */
	public static function sync_linked_content( $campaign_id, $args, $campaign_type, $product_type, $synced_hook ) {

		$campaign_id = absint( $campaign_id );

		if ( ! $campaign_id || ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		$row = Campaigns_DB::instance()->get_campaign_row( $campaign_id );

		if ( ! $row || $campaign_type !== $row->campaign_type ) {
			return false;
		}

		$product_id = absint( $row->product_id );

		if ( ! $product_id || isset( self::$syncing[ $product_id ] ) ) {
			return false;
		}

		$product = wc_get_product( $product_id );

		if ( ! $product || ! $product->is_type( $product_type ) ) {
			return false;
		}

		$content = self::resolve_content( $campaign_id, $args );
		$post    = array();

		if ( '' !== $content['title'] && get_post_field( 'post_title', $product_id ) !== $content['title'] ) {
			$post['post_title'] = $content['title'];
		}

		if ( '' !== $content['short_description'] && get_post_field( 'post_excerpt', $product_id ) !== $content['short_description'] ) {
			$post['post_excerpt'] = $content['short_description'];
		}

		$thumbnail_id = self::resolve_attachment_id( $content );
		$written      = false;

		self::$syncing[ $product_id ] = true;

		try {
			if ( ! empty( $post ) ) {
				$post['ID'] = $product_id;
				// wp_update_post(), not a WC_Product save, so price and type are not re-written.
				wp_update_post( $post );
				$written = true;
			}

			if ( $thumbnail_id && (int) get_post_thumbnail_id( $product_id ) !== $thumbnail_id ) {
				set_post_thumbnail( $product_id, $thumbnail_id );
				$written = true;
			} elseif ( $content['remove_main_image'] && get_post_thumbnail_id( $product_id ) ) {
				delete_post_thumbnail( $product_id );
				$written = true;
			}
		} finally {
			unset( self::$syncing[ $product_id ] );
		}

		if ( $written ) {
			/**
			 * A linked product's content was mirrored onto its post.
			 *
			 * @param int   $product_id  The linked product.
			 * @param int   $campaign_id The campaign it was derived from.
			 * @param array $content     The resolved content fields.
			 */
			do_action( $synced_hook, $product_id, $campaign_id, $content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- plugin hook name from caller
		}

		return $written;
	}

	/**
	 * `revenue_wow_bundle_attached`: seed the product's content the moment it gains a campaign.
	 *
	 * @param int $product_id Product that was linked.
	 * @return void
	 */
	public static function on_bundle_attached( $product_id ) {

		$campaign_id = Campaigns_DB::instance()->get_campaign_id_by_product_id( $product_id );

		if ( $campaign_id ) {
			self::sync_campaign( $campaign_id );
		}
	}

	/**
	 * Read the current content values off a linked product, for the builder to pre-fill from.
	 *
	 * Returns the image as both ID and URL: the uploader renders a URL, the write path needs the ID.
	 *
	 * @param int $product_id Product ID.
	 * @return array<string, mixed>
	 */
	public static function read_product_content( $product_id ) {

		$product_id   = absint( $product_id );
		$thumbnail_id = $product_id ? (int) get_post_thumbnail_id( $product_id ) : 0;

		return array(
			'title'             => $product_id ? (string) get_post_field( 'post_title', $product_id ) : '',
			'short_description' => $product_id ? (string) get_post_field( 'post_excerpt', $product_id ) : '',
			'main_image'        => $thumbnail_id ? (string) wp_get_attachment_url( $thumbnail_id ) : '',
			'main_image_id'     => $thumbnail_id,
		);
	}

	/**
	 * Pull `campaign_settings.product_content` out of a payload or the database.
	 *
	 * @param int        $campaign_id Campaign ID.
	 * @param array|null $args        Campaign payload, when available.
	 * @return array<string, mixed>
	 */
	private static function resolve_content( $campaign_id, $args ) {

		if ( is_array( $args ) && isset( $args['campaign_settings'] ) && is_array( $args['campaign_settings'] ) ) {
			$settings = $args['campaign_settings'];
		} else {
			$campaign = revenue()->get_campaign_data( $campaign_id );
			$campaign = is_array( $campaign ) ? $campaign : (array) $campaign;
			$settings = is_array( $campaign['campaign_settings'] ?? null ) ? $campaign['campaign_settings'] : array();
		}

		$content = is_array( $settings['product_content'] ?? null ) ? $settings['product_content'] : array();

		return array(
			// post_title is only slashed by wp_update_post(), so strip markup here.
			'title'             => sanitize_text_field( (string) ( $content['title'] ?? '' ) ),
			'short_description' => wp_kses_post( (string) ( $content['short_description'] ?? '' ) ),
			'main_image'        => esc_url_raw( (string) ( $content['main_image'] ?? '' ) ),
			'main_image_id'     => absint( $content['main_image_id'] ?? 0 ),
			'remove_main_image' => array_key_exists( 'main_image', $content ) && empty( $content['main_image'] ) && 0 === absint( $content['main_image_id'] ?? 0 ),
		);
	}

	/**
	 * Resolve the featured-image attachment ID from whichever of the two the builder sent.
	 *
	 * The ID wins; the URL fallback covers older campaigns saved with a bare URL.
	 *
	 * @param array $content Resolved content fields.
	 * @return int Attachment ID, or 0.
	 */
	private static function resolve_attachment_id( array $content ) {

		if ( $content['main_image_id'] ) {
			return $content['main_image_id'];
		}

		if ( '' === $content['main_image'] ) {
			return 0;
		}

		return (int) attachment_url_to_postid( $content['main_image'] );
	}
}
