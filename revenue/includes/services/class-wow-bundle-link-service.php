<?php
/**
 * Wow Bundle product <-> campaign link service.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Services;

use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Products\Product_Admin_Panels;
use Revenue\Includes\Products\Product_Type_Registrar;
use Revenue\Includes\Products\Wow_Bundle\WC_Product_Wow_Bundle;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the link between a `bundle_product` campaign row and its `wow_bundle` product post.
 *
 * `wp_revenue_campaigns.product_id` is canonical; the product's `_revx_campaign_id` postmeta is a
 * rebuildable read cache.
 *
 * Detach is a save as `WC_Product_Simple`; `Product_Admin_Panels::maybe_detach()` does the rest and
 * fires `revenue_wow_product_detached`.
 */
class Wow_Bundle_Link_Service {

	/**
	 * Authorize an explicit builder mutation before any product or link writes.
	 *
	 * Lifecycle synchronizers run separately; a merchant-initiated attach, detach or restore
	 * must respect WordPress's object capabilities even for custom Woo manager roles.
	 *
	 * @param int  $product_id Existing product, or zero when creating one.
	 * @param bool $publish Whether this operation publishes a product.
	 * @return true|WP_Error
	 */
	public static function authorize_product_mutation( $product_id = 0, $publish = false ) {
		if ( ! ( current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' ) )
			|| ! current_user_can( 'edit_products' )
			|| ( $publish && ! current_user_can( 'publish_products' ) )
			|| ( $product_id && ! current_user_can( 'edit_post', absint( $product_id ) ) ) ) {
			return new WP_Error(
				'revenue_bundle_product_forbidden',
				__( 'You are not allowed to edit this product.', 'revenue' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * `_revx_link_origin` value for a product this service created for its campaign.
	 *
	 * @var string
	 */
	const ORIGIN_CREATED = 'created';

	/**
	 * `_revx_link_origin` value for a pre-existing product converted into a bundle.
	 *
	 * @var string
	 */
	const ORIGIN_LINKED = 'linked';

	/**
	 * Campaign meta key holding the campaign status a trash demotion overwrote.
	 *
	 * Campaign meta, not postmeta, so it outlives the product.
	 *
	 * @var string
	 */
	const PRE_TRASH_STATUS_META = '_revx_pre_trash_status';

	/**
	 * Campaign meta key remembering a product that was permanently deleted.
	 *
	 * Holds `id` and `title`; `product_id` is NULL after deletion, same as "never created".
	 *
	 * @var string
	 */
	const DELETED_PRODUCT_META = '_revx_deleted_product';

	/**
	 * The states {@see get_product_link_state()} reports.
	 */
	const STATE_LINKED  = 'linked';
	const STATE_TRASHED = 'trashed';
	const STATE_DELETED = 'deleted';
	const STATE_NONE    = 'none';

	/**
	 * Register the lifecycle hooks.
	 *
	 * Called at file scope: a product save can fire `revenue_wow_product_detached` before `init` 11.
	 *
	 * @return void
	 */
	public static function init() {

		add_action( 'revenue_wow_product_detached', array( __CLASS__, 'on_product_detached' ), 10, 2 );
		add_action( 'revenue_wow_bundle_attached', array( __CLASS__, 'on_product_attached' ), 10, 2 );
		add_action( 'revenue_campaign_deleted', array( __CLASS__, 'on_campaign_deleted' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'on_product_before_delete' ) );
		add_action( 'trashed_post', array( __CLASS__, 'on_product_trashed' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'on_product_untrashed' ) );
		add_filter( 'woocommerce_add_cart_item_data', array( __CLASS__, 'stamp_cart_item_campaign' ), 10, 3 );
	}

	/**
	 * Create a brand-new `wow_bundle` product for a campaign and link the two.
	 *
	 * Created with no price, so it is not purchasable until the price rollup runs.
	 *
	 * @param int   $campaign_id Campaign to attach to.
	 * @param array $args        Optional overrides: `name`, `status`.
	 * @return int|WP_Error New product ID, or an error.
	 */
	public static function create_and_attach( $campaign_id, array $args = array() ) {

		$permission = self::authorize_product_mutation();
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
				'revenue_bundle_already_linked',
				__( 'This bundle is already linked to a product.', 'revenue' ),
				array( 'product_id' => $existing )
			);
		}

		$name = isset( $args['name'] ) ? trim( (string) $args['name'] ) : '';

		if ( '' === $name ) {
			// Not the campaign name (usually still "New Bundle"); content sync overwrites this.
			/* translators: %d: campaign ID. */
			$name = sprintf( __( 'Bundle Product #%d', 'revenue' ), (int) $campaign->id );
		}

		$status     = isset( $args['status'] ) ? (string) $args['status'] : self::project_post_status( $campaign->campaign_status );
		$permission = self::authorize_product_mutation( 0, 'publish' === $status );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		$product = new WC_Product_Wow_Bundle();
		$product->set_name( $name );
		$product->set_status( $status );
		$product->set_catalog_visibility( 'visible' );

		$product_id = $product->save();

		if ( ! $product_id ) {
			return new WP_Error( 'revenue_bundle_product_not_created', __( 'The Wow Bundle product could not be created.', 'revenue' ) );
		}

		return self::write_link( (int) $campaign->id, (int) $product_id, self::ORIGIN_CREATED );
	}

	/**
	 * Convert an existing product into a `wow_bundle` and link it to a campaign.
	 *
	 * Simple products only; the native-screen guard in `Product_Admin_Panels` does not see this path.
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
		$permission = self::authorize_product_mutation( $product_id );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		$product = $product_id ? wc_get_product( $product_id ) : null;

		if ( ! $product ) {
			return new WP_Error( 'revenue_bundle_product_missing', __( 'That product does not exist.', 'revenue' ) );
		}

		$current_type = $product->get_type();

		if ( 'simple' !== $current_type && Product_Type_Registrar::PRODUCT_TYPE !== $current_type ) {
			return new WP_Error(
				'revenue_bundle_unsupported_product_type',
				__( 'Wow Bundle only supports converting simple products.', 'revenue' )
			);
		}

		// Friendlier than a raw DB error from the UNIQUE index on product_id.
		$holder = Campaigns_DB::instance()->get_campaign_id_by_product_id( $product_id );

		if ( $holder && $holder !== (int) $campaign->id ) {
			return new WP_Error(
				'revenue_bundle_product_taken',
				__( 'That product is already linked to another Wow Bundle.', 'revenue' ),
				array( 'campaign_id' => $holder )
			);
		}

		$linked_product = (int) $campaign->product_id;

		if ( $linked_product && $linked_product !== $product_id ) {
			return new WP_Error(
				'revenue_bundle_already_linked',
				__( 'This bundle is already linked to a different product. Detach it first.', 'revenue' ),
				array( 'product_id' => $linked_product )
			);
		}

		if ( Product_Type_Registrar::PRODUCT_TYPE !== $current_type ) {
			// Raw postmeta: a half-converted product may read through the bundle data store.
			$pre_bundle_price = get_post_meta( $product_id, '_regular_price', true );

			if ( '' !== $pre_bundle_price && null !== $pre_bundle_price ) {
				update_post_meta( $product_id, '_revx_pre_bundle_price', $pre_bundle_price );
			}

			// A save with nothing dirty still runs update_version_and_type(), which flips the type term.
			$bundle = new WC_Product_Wow_Bundle( $product_id );
			$bundle->save();
		}

		$result = self::write_link( (int) $campaign->id, $product_id, self::ORIGIN_LINKED );

		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Write both sides of the link.
	 *
	 * Canonical column first, so a failed write never leaves a cache pointing at nothing.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param int    $product_id  Product ID.
	 * @param string $origin      One of the ORIGIN_* constants.
	 * @return int|WP_Error Product ID on success.
	 */
	private static function write_link( $campaign_id, $product_id, $origin ) {

		$updated = Campaigns_DB::instance()->update_campaign_field( $campaign_id, 'product_id', $product_id );

		if ( false === $updated ) {
			return new WP_Error( 'revenue_bundle_link_failed', __( 'The bundle could not be linked to the product.', 'revenue' ) );
		}

		update_post_meta( $product_id, '_revx_campaign_id', $campaign_id );
		update_post_meta( $product_id, '_revx_link_origin', $origin );

		Campaigns_DB::instance()->clear_campaign_runtime_cache( $campaign_id );

		/**
		 * A product was linked to a Wow Bundle campaign.
		 *
		 * @param int    $product_id  The linked product.
		 * @param int    $campaign_id The campaign it was linked to.
		 * @param string $origin      One of the ORIGIN_* constants.
		 */
		do_action( 'revenue_wow_bundle_attached', $product_id, $campaign_id, $origin );

		return $product_id;
	}

	/**
	 * Break a campaign's link and hand the product back as a plain simple product.
	 *
	 * Only the relationship is cut; unlike {@see on_campaign_deleted()} the product keeps its status.
	 *
	 * @param int $campaign_id Campaign to detach.
	 * @return true|WP_Error
	 */
	public static function detach( $campaign_id ) {

		$permission = self::authorize_product_mutation();
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		$campaign_id = absint( $campaign_id );

		if ( ! $campaign_id ) {
			return new WP_Error( 'revenue_bundle_invalid_campaign', __( 'Invalid bundle.', 'revenue' ) );
		}

		$row        = Campaigns_DB::instance()->get_campaign_row( $campaign_id );
		$product_id = $row ? (int) $row->product_id : 0;
		$permission = self::authorize_product_mutation( $product_id );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		if ( ! $product_id ) {
			// Clearing anyway keeps this idempotent and repairs a dangling pointer.
			Campaigns_DB::instance()->clear_campaign_product_link( $campaign_id );
			return true;
		}

		$product = wc_get_product( $product_id );

		if ( ! $product ) {
			Campaigns_DB::instance()->clear_campaign_product_link( $campaign_id );
			return true;
		}

		$simple = new \WC_Product_Simple( $product_id );
		$simple->save();

		// A product with no link meta would otherwise leave the canonical column set.
		Campaigns_DB::instance()->clear_campaign_product_link( $campaign_id );
		Campaigns_DB::instance()->clear_campaign_runtime_cache( $campaign_id );

		return true;
	}

	/**
	 * `revenue_wow_product_detached`: a product stopped being the Revenue product type it was.
	 *
	 * The product side is done; this clears the canonical column, for both Revenue product types.
	 *
	 * @param int $product_id  Product that was detached.
	 * @param int $campaign_id Campaign it was linked to, per the now-deleted read cache.
	 * @return void
	 */
	public static function on_product_detached( $product_id, $campaign_id ) {

		$campaign_id = absint( $campaign_id );
		$db          = Campaigns_DB::instance();

		if ( ! $campaign_id ) {
			// The cache was already gone; fall back to the canonical side.
			$campaign_id = $db->get_campaign_id_by_product_id( $product_id );
		}

		if ( ! $campaign_id ) {
			return;
		}

		$db->clear_campaign_product_link( $campaign_id );
		$db->clear_campaign_runtime_cache( $campaign_id );
	}

	/**
	 * `before_delete_post`: the product is about to be permanently deleted.
	 *
	 * Resolved through the canonical column, since `wp_delete_post()` removes meta first. The campaign
	 * is demoted to draft so it is not left live with nothing to render.
	 *
	 * @param int $post_id Post being deleted.
	 * @return void
	 */
	public static function on_product_before_delete( $post_id ) {

		if ( 'product' !== get_post_type( $post_id ) ) {
			return;
		}

		$db          = Campaigns_DB::instance();
		$campaign_id = $db->get_campaign_id_by_product_id( $post_id );

		if ( ! $campaign_id ) {
			return;
		}

		// Stash before the link is cleared; the builder needs the title to offer a replacement.
		$db->update_campaign_meta(
			$campaign_id,
			self::DELETED_PRODUCT_META,
			array(
				'id'    => (int) $post_id,
				'title' => (string) get_the_title( $post_id ),
			)
		);

		$db->clear_campaign_product_link( $campaign_id );
		self::demote_campaign( $campaign_id );
		$db->delete_campaign_meta_entry( $campaign_id, self::PRE_TRASH_STATUS_META );
		$db->clear_campaign_runtime_cache( $campaign_id );
	}

	/**
	 * `revenue_wow_bundle_attached`: a campaign has a product again, so forget the deleted one.
	 *
	 * @param int $product_id  Newly attached product.
	 * @param int $campaign_id Campaign it was attached to.
	 * @return void
	 */
	public static function on_product_attached( $product_id, $campaign_id ) {

		unset( $product_id );

		$db = Campaigns_DB::instance();

		$db->delete_campaign_meta_entry( absint( $campaign_id ), self::DELETED_PRODUCT_META );
		$db->clear_campaign_runtime_cache( absint( $campaign_id ) );
	}

	/**
	 * `trashed_post` — a trashed product must not leave its campaign advertised as live.
	 *
	 * The previous status is stashed so an untrash cannot promote a campaign that was only a draft.
	 *
	 * @param int $post_id Post that was trashed.
	 * @return void
	 */
	public static function on_product_trashed( $post_id ) {

		if ( 'product' !== get_post_type( $post_id ) ) {
			return;
		}

		$db          = Campaigns_DB::instance();
		$campaign_id = $db->get_campaign_id_by_product_id( $post_id );

		if ( ! $campaign_id ) {
			return;
		}

		$row = $db->get_campaign_row( $campaign_id );

		if ( ! $row || 'publish' !== $row->campaign_status ) {
			return;
		}

		$db->update_campaign_meta( $campaign_id, self::PRE_TRASH_STATUS_META, $row->campaign_status );
		self::demote_campaign( $campaign_id );
		$db->clear_campaign_runtime_cache( $campaign_id );
	}

	/**
	 * `untrashed_post` — restore the status the trash demoted, and only that.
	 *
	 * No stash means the campaign was not published when trashed: a no-op.
	 *
	 * @param int $post_id Post that was restored.
	 * @return void
	 */
	public static function on_product_untrashed( $post_id ) {

		if ( 'product' !== get_post_type( $post_id ) ) {
			return;
		}

		$db          = Campaigns_DB::instance();
		$campaign_id = $db->get_campaign_id_by_product_id( $post_id );

		if ( ! $campaign_id ) {
			return;
		}

		$stashed = $db->get_campaign_meta( $campaign_id, self::PRE_TRASH_STATUS_META, true );

		if ( ! $stashed ) {
			return;
		}

		$db->update_campaign_field( $campaign_id, 'campaign_status', sanitize_key( $stashed ) );
		$db->delete_campaign_meta_entry( $campaign_id, self::PRE_TRASH_STATUS_META );
		$db->clear_campaign_runtime_cache( $campaign_id );
	}

	/**
	 * Bring a trashed product back, for the builder's recovery button.
	 *
	 * `untrashed_post` restores the campaign status, then `sync_product_status()` projects it back.
	 *
	 * @param int $campaign_id Campaign whose product should be restored.
	 * @return true|WP_Error
	 */
	public static function restore_trashed_product( $campaign_id ) {

		$permission = self::authorize_product_mutation();
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		// Not `get_campaign()`: its bundle type guard would block `mix_match_product`.
		$campaign_id = absint( $campaign_id );
		$campaign    = $campaign_id ? Campaigns_DB::instance()->get_campaign_row( $campaign_id ) : null;

		if ( ! $campaign ) {
			return new WP_Error( 'revenue_bundle_invalid_campaign', __( 'Bundle not found.', 'revenue' ) );
		}

		$product_id = absint( $campaign->product_id );
		$status     = self::project_post_status( $campaign->campaign_status ?? '' );
		$permission = self::authorize_product_mutation( $product_id, 'publish' === $status );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		$post = $product_id ? get_post( $product_id ) : null;

		if ( ! $post ) {
			return new WP_Error(
				'revenue_bundle_product_deleted',
				__( 'This bundle has no product to restore. Create a new one instead.', 'revenue' )
			);
		}

		if ( 'trash' !== $post->post_status ) {
			return new WP_Error(
				'revenue_bundle_product_not_trashed',
				__( 'This product is not in the trash.', 'revenue' )
			);
		}

		if ( ! wp_untrash_post( $product_id ) ) {
			return new WP_Error(
				'revenue_bundle_restore_failed',
				__( 'The product could not be restored from the trash.', 'revenue' )
			);
		}

		self::sync_product_status( $campaign_id );
		Campaigns_DB::instance()->clear_campaign_runtime_cache( $campaign_id );

		return true;
	}

	/**
	 * What state the campaign's product is in, for the builder and the publish gate.
	 *
	 * `deleted` and `none` both have `product_id` NULL; only {@see DELETED_PRODUCT_META} tells them apart.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array<string, mixed> `state`, `product_id`, `title`, `edit_url`.
	 */
	public static function get_product_link_state( $campaign_id ) {

		$campaign_id = absint( $campaign_id );
		$db          = Campaigns_DB::instance();
		$row         = $campaign_id ? $db->get_campaign_row( $campaign_id ) : null;
		$product_id  = $row ? absint( $row->product_id ?? 0 ) : 0;
		$state       = array(
			'state'           => self::STATE_NONE,
			'product_id'      => 0,
			'title'           => '',
			'edit_url'        => '',
			// Lets the builder refresh status after a recovery action without discarding unsaved edits.
			'campaign_status' => $row ? (string) $row->campaign_status : '',
		);

		$post = $product_id ? get_post( $product_id ) : null;

		if ( $post ) {
			$state['state']      = 'trash' === $post->post_status ? self::STATE_TRASHED : self::STATE_LINKED;
			$state['product_id'] = $product_id;
			$state['title']      = (string) $post->post_title;
			$state['edit_url']   = (string) get_edit_post_link( $product_id, 'raw' );

			return $state;
		}

		$deleted = $campaign_id ? $db->get_campaign_meta( $campaign_id, self::DELETED_PRODUCT_META, true ) : null;

		if ( is_array( $deleted ) ) {
			$state['state']      = self::STATE_DELETED;
			$state['product_id'] = absint( $deleted['id'] ?? 0 );
			$state['title']      = (string) ( $deleted['title'] ?? '' );
		}

		return $state;
	}

	/**
	 * `revenue_campaign_deleted`: unlink the product the campaign owned and draft it.
	 *
	 * Drafted, not trashed, so a merchant's pre-existing `linked` product is not binned. Detach runs
	 * first because `WC_Product::save()` would overwrite the draft status. Found by meta query, since
	 * only the read cache still points at the product.
	 *
	 * @param int $campaign_id Campaign that was deleted.
	 * @return void
	 */
	public static function on_campaign_deleted( $campaign_id ) {

		$product_id = self::get_campaign_deletion_product_id( $campaign_id );

		if ( ! $product_id ) {
			return;
		}

		$post = get_post( $product_id );

		if ( ! $post ) {
			return;
		}

		self::detach_product( $product_id );

		if ( ! in_array( $post->post_status, array( 'trash', 'draft' ), true ) ) {
			wp_update_post(
				array(
					'ID'          => $product_id,
					'post_status' => 'draft',
				)
			);
		}
	}

	/**
	 * Stamp the campaign onto a Wow Bundle cart item so the sale is attributable.
	 *
	 * Without this, bundle sales report zero attributed revenue. Reads the cache, not the canonical
	 * column: hot path, and a stale cache only misattributes a line.
	 *
	 * @param array $cart_item_data Cart item data.
	 * @param int   $product_id     Product being added.
	 * @param int   $variation_id   Variation being added, if any.
	 * @return array
	 */
	public static function stamp_cart_item_campaign( $cart_item_data, $product_id, $variation_id ) {

		if ( isset( $cart_item_data['revx_campaign_id'] ) ) {
			return $cart_item_data;
		}

		$product = wc_get_product( $variation_id ? $variation_id : $product_id );

		if ( ! $product || ! $product->is_type( Product_Type_Registrar::PRODUCT_TYPE ) ) {
			return $cart_item_data;
		}

		$campaign_id = absint( get_post_meta( $product->get_id(), '_revx_campaign_id', true ) );

		if ( ! $campaign_id ) {
			return $cart_item_data;
		}

		$cart_item_data['revx_campaign_id']   = $campaign_id;
		$cart_item_data['revx_campaign_type'] = 'bundle_product';

		return $cart_item_data;
	}

	/**
	 * Every way a Wow Bundle link can currently be broken, classified.
	 *
	 * Diagnosis only, nothing is written.
	 *
	 * @return array<int, array<string, mixed>> Issues, each with `reason`, `campaign_id`,
	 *                                          `product_id` and `repairable`.
	 */
	public static function find_broken_links() {

		$db     = Campaigns_DB::instance();
		$issues = array();
		$seen   = array();

		foreach ( $db->get_bundle_product_link_rows() as $row ) {

			$campaign_id = (int) $row['campaign_id'];
			$product_id  = (int) $row['product_id'];

			if ( $product_id ) {
				$seen[ $product_id ] = $campaign_id;
			}

			if ( ! $product_id ) {
				$issues[] = self::issue( 'missing_link', $campaign_id, 0, false );
				continue;
			}

			if ( empty( $row['post_id'] ) || 'product' !== $row['post_type'] ) {
				$issues[] = self::issue( 'dangling_link', $campaign_id, $product_id, true );
				continue;
			}

			if ( Product_Type_Registrar::PRODUCT_TYPE !== \WC_Product_Factory::get_product_type( $product_id ) ) {
				$issues[] = self::issue( 'wrong_product_type', $campaign_id, $product_id, true );
				continue;
			}

			if ( absint( get_post_meta( $product_id, '_revx_campaign_id', true ) ) !== $campaign_id ) {
				$issues[] = self::issue( 'stale_read_cache', $campaign_id, $product_id, true );
			}
		}

		foreach ( self::find_products_with_cached_campaign_id() as $product_id => $cached_campaign_id ) {

			if ( isset( $seen[ $product_id ] ) ) {
				// Already reported from the campaign side.
				continue;
			}

			$issues[] = self::issue( 'orphan_product', $cached_campaign_id, $product_id, true );
		}

		return $issues;
	}

	/**
	 * Repair everything {@see find_broken_links()} classifies as repairable.
	 *
	 * The campaigns table wins. An `orphan_product` is reverted via {@see detach_product()} whatever
	 * its origin. Must converge in one pass: each branch leaves both sides consistent.
	 *
	 * @return array{repaired: array, unrepairable: array}
	 */
	public static function repair() {

		$db           = Campaigns_DB::instance();
		$repaired     = array();
		$unrepairable = array();

		foreach ( self::find_broken_links() as $issue ) {

			if ( ! $issue['repairable'] ) {
				$unrepairable[] = $issue;
				continue;
			}

			switch ( $issue['reason'] ) {

				case 'dangling_link':
				case 'wrong_product_type':
					$db->clear_campaign_product_link( $issue['campaign_id'] );
					self::demote_campaign( $issue['campaign_id'] );
					$db->clear_campaign_runtime_cache( $issue['campaign_id'] );
					// Release the product side too, or it becomes an `orphan_product` needing a second sweep.
					self::detach_product( $issue['product_id'] );
					$repaired[] = $issue;
					break;

				case 'stale_read_cache':
					update_post_meta( $issue['product_id'], '_revx_campaign_id', $issue['campaign_id'] );
					$repaired[] = $issue;
					break;

				case 'orphan_product':
					self::detach_product( $issue['product_id'] );
					$repaired[] = $issue;
					break;
			}
		}

		return array(
			'repaired'     => $repaired,
			'unrepairable' => $unrepairable,
		);
	}

	/**
	 * Hand a product back to WooCommerce as a plain simple product.
	 *
	 * Product-side counterpart to {@see detach()}. The meta strip runs even if the product fails to
	 * load: stray `_revx_campaign_id` rows can outlive their post and would reappear on every sweep.
	 *
	 * @param int $product_id Product to revert.
	 * @return void
	 */
	private static function detach_product( $product_id ) {

		$product_id = absint( $product_id );

		if ( ! $product_id ) {
			return;
		}

		if ( wc_get_product( $product_id ) ) {
			$simple = new \WC_Product_Simple( $product_id );
			$simple->save();
		}

		// Partly-removed link meta would not trip the seam's guard.
		foreach ( Product_Admin_Panels::LINK_META_KEYS as $meta_key ) {
			delete_post_meta( $product_id, $meta_key );
		}
	}

	/**
	 * Build one issue record.
	 *
	 * @param string $reason      Machine-readable reason slug.
	 * @param int    $campaign_id Campaign ID.
	 * @param int    $product_id  Product ID.
	 * @param bool   $repairable  Whether {@see repair()} can fix it unattended.
	 * @return array<string, mixed>
	 */
	private static function issue( $reason, $campaign_id, $product_id, $repairable ) {
		return array(
			'reason'      => $reason,
			'campaign_id' => (int) $campaign_id,
			'product_id'  => (int) $product_id,
			'repairable'  => (bool) $repairable,
		);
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
			return new WP_Error( 'revenue_bundle_invalid_campaign', __( 'Bundle not found.', 'revenue' ) );
		}

		if ( 'bundle_product' !== $row->campaign_type ) {
			return new WP_Error(
				'revenue_bundle_wrong_campaign_type',
				__( 'Only a Wow Bundle can be linked to a product.', 'revenue' )
			);
		}

		return $row;
	}

	/**
	 * Project a campaign status onto a post status.
	 *
	 * Anything but `publish` becomes a draft, so an unfinished campaign leaves no purchasable product.
	 *
	 * @param string $campaign_status Campaign status.
	 * @return string
	 */
	private static function project_post_status( $campaign_status ) {
		return 'publish' === $campaign_status ? 'publish' : 'draft';
	}

	/**
	 * Re-project `campaign_status` onto the linked product on every campaign save.
	 *
	 * Link time always sees a draft campaign. Only moves between publish and draft; a merchant-set
	 * `pending`, `private` or `trash` is left alone.
	 *
	 * @param int $campaign_id Campaign that was saved.
	 * @return bool Whether the product's status was changed.
	 */
	public static function sync_product_status( $campaign_id ) {

		$campaign_id = absint( $campaign_id );
		$row         = $campaign_id ? Campaigns_DB::instance()->get_campaign_row( $campaign_id ) : null;

		if ( ! $row || ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		$product_id = absint( $row->product_id ?? 0 );

		if ( ! $product_id ) {
			return false;
		}

		$product = wc_get_product( $product_id );

		if ( ! $product || ! in_array( $product->get_type(), Product_Type_Registrar::registered_types(), true ) ) {
			return false;
		}

		$current = (string) $product->get_status();
		$target  = self::project_post_status( $row->campaign_status );

		if ( $current === $target || ! in_array( $current, array( 'publish', 'draft' ), true ) ) {
			return false;
		}

		// WC_Product save, not wp_update_post(), to keep wc_product_meta_lookup and caches coherent.
		$product->set_status( $target );
		$product->save();

		return true;
	}

	/**
	 * Force a campaign to draft, if it is not already.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return void
	 */
	private static function demote_campaign( $campaign_id ) {

		$db  = Campaigns_DB::instance();
		$row = $db->get_campaign_row( $campaign_id );

		if ( $row && 'draft' !== $row->campaign_status ) {
			$db->update_campaign_field( $campaign_id, 'campaign_status', 'draft' );
		}
	}

	/**
	 * Resolve the product the campaign-deletion lifecycle hook will mutate.
	 *
	 * Administrative callers must authorize this exact target before deleting a campaign.
	 * The campaign row may have a missing or stale product ID.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return int Product ID, or 0.
	 */
	public static function get_campaign_deletion_product_id( $campaign_id ) {

		global $wpdb;

		$campaign_id = absint( $campaign_id );

		if ( ! $campaign_id ) {
			return 0;
		}

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- postmeta lookup by campaign id
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_revx_campaign_id' AND meta_value = %s ORDER BY post_id ASC LIMIT 1",
				(string) $campaign_id
			)
		);
	}

	/**
	 * Every product carrying a `_revx_campaign_id`, keyed by product ID.
	 *
	 * @return array<int, int>
	 */
	private static function find_products_with_cached_campaign_id() {

		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- postmeta lookup by campaign id
			"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_revx_campaign_id'",
			ARRAY_A
		);

		$map = array();

		foreach ( (array) $rows as $row ) {
			$map[ (int) $row['post_id'] ] = absint( $row['meta_value'] );
		}

		return $map;
	}
}
