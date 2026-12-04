<?php
/**
 * Native product-edit-screen guard for the Revenue product types.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Products;

use Revenue\Includes\DB\Campaigns_DB;

defined( 'ABSPATH' ) || exit;

/**
 * Makes the native WooCommerce product editor a safe, read-only window onto a Revenue product.
 *
 * Blocks hidden pricing/tax fields from overwriting the derived rollup, reacts to type switches, and shows a summary instead of editable contents.
 * Loops over `Product_Type_Registrar::registered_types()`.
 *
 * `init()` runs right after `Product_Type_Registrar::init()` so the save guard is registered before anything can save.
 */
class Product_Admin_Panels {

	/**
	 * Postmeta keys owned by the link between a Revenue product and its campaign.
	 *
	 * @var string[]
	 */
	const LINK_META_KEYS = array(
		'_revx_campaign_id',
		'_revx_max_price',
		'_revx_max_regular_price',
		'_revx_link_origin',
		'_revx_pre_bundle_price',
	);

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public static function init() {

		// Global: a type switch away from one of ours also arrives via WC REST v3 and WP-CLI (is_admin() false); this save hook fires in every context.
		add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'maybe_detach' ) );

		if ( ! is_admin() ) {
			return;
		}

		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'filter_product_data_tabs' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'render_panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'guard_admin_save' ), 99 );
		add_filter( 'woocommerce_duplicate_product_exclude_meta', array( __CLASS__, 'filter_duplicate_exclude_meta' ) );
		add_action( 'woocommerce_product_duplicate', array( __CLASS__, 'scrub_duplicate' ) );
	}

	/**
	 * Add one tab per Revenue product type.
	 *
	 * Also appends our types to core's `inventory` tab classes, or SKU and stock are unreachable.
	 *
	 * @param array $tabs Product data tabs, keyed by slug.
	 * @return array
	 */
	public static function filter_product_data_tabs( $tabs ) {

		$priority = 15;

		foreach ( Product_Type_Registrar::type_labels() as $slug => $label ) {

			$tabs[ $slug ] = array(
				'label'    => $label,
				'target'   => $slug . '_product_data',
				'class'    => array( 'show_if_' . $slug ),
				'priority' => $priority,
			);

			$tabs['inventory']['class'][] = 'show_if_' . $slug;

			++$priority;
		}

		return $tabs;
	}

	/**
	 * Render one read-only panel per Revenue product type.
	 *
	 * Emitted for every product regardless of type, so it must not call methods that exist on only one product class.
	 *
	 * @return void
	 */
	public static function render_panel() {

		global $product_object;

		$product_id  = $product_object ? $product_object->get_id() : 0;
		$campaign_id = $product_id ? get_post_meta( $product_id, '_revx_campaign_id', true ) : '';
		$campaign    = $campaign_id ? Campaigns_DB::instance()->get_campaign_row( $campaign_id ) : null;

		foreach ( Product_Type_Registrar::registered_types() as $slug ) {
			?>
			<div id="<?php echo esc_attr( $slug . '_product_data' ); ?>" class="panel woocommerce_options_panel">
				<?php self::render_panel_body( $campaign, (int) $campaign_id ); ?>
			</div>
			<?php
		}
	}

	/**
	 * The read-only summary shared by every Revenue product type's panel.
	 *
	 * Keeps one `options_group` child without show_if/hide_if: WooCommerce hides a tab whose groups are all display:none. No inputs, so no nonce.
	 *
	 * @param object|null $campaign    Campaign row, or null when the product is unlinked.
	 * @param int         $campaign_id Campaign ID from the read cache.
	 * @return void
	 */
	private static function render_panel_body( $campaign, $campaign_id ) {
		?>
		<div class="options_group">
			<?php if ( $campaign ) : ?>
				<p class="form-field">
					<?php
					/* translators: %s: bundle name. */
					echo wp_kses_post( sprintf( esc_html__( 'Linked to the %s bundle.', 'revenue' ), '<strong>' . esc_html( $campaign->campaign_name ) . '</strong>' ) );
					?>
					<br />
					<?php
					/* translators: %s: bundle status. */
					printf( esc_html__( 'Status: %s', 'revenue' ), esc_html( $campaign->campaign_status ) );
					?>
				</p>
				<p class="form-field">
					<?php esc_html_e( 'Contents, pricing and design are edited in the WowRevenue bundle builder, not on this screen.', 'revenue' ); ?>
				</p>
				<?php if ( revenue()->is_user_allowed_to_revenue_dashboard() ) : ?>
					<p class="form-field">
						<a
							class="button button-primary"
							href="<?php echo esc_url( admin_url( 'admin.php?page=' . revenue()->get_admin_menu_slug() . '#/bundles/' . absint( $campaign_id ) ) ); ?>"
						>
							<?php esc_html_e( 'Edit in WowRevenue', 'revenue' ); ?>
						</a>
					</p>
				<?php endif; ?>
			<?php else : ?>
				<p class="form-field">
					<?php esc_html_e( 'This product is not linked to a WowRevenue bundle yet.', 'revenue' ); ?>
				</p>
				<?php if ( revenue()->is_user_allowed_to_revenue_dashboard() ) : ?>
					<p class="form-field">
						<a
							class="button"
							href="<?php echo esc_url( admin_url( 'admin.php?page=' . revenue()->get_admin_menu_slug() . '#/bundles' ) ); ?>"
						>
							<?php esc_html_e( 'Go to WowRevenue Bundles', 'revenue' ); ?>
						</a>
					</p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Keep the native save from ever winning over the derived rollup, and veto unsupported
	 * type conversions.
	 *
	 * Fires at priority 99, before `$product->save()`, so the stored product-type term is still the old one.
	 *
	 * @param \WC_Product $product Product object built from the POST.
	 * @return void
	 */
	public static function guard_admin_save( $product ) {

		$product_id = $product->get_id();
		$stored     = $product_id ? \WC_Product_Factory::get_product_type( $product_id ) : '';
		$now        = $product->get_type();

		if ( ! in_array( $now, Product_Type_Registrar::registered_types(), true ) ) {
			return;
		}

		if ( empty( $stored ) || 'simple' === $stored || $now === $stored ) {
			self::reassert_derived_props( $product );
			return;
		}

		$labels = Product_Type_Registrar::type_labels();
		$label  = isset( $labels[ $now ] ) ? $labels[ $now ] : $now;

		// Only simple products are allowed. do_action() cannot stop the save() below, so arm the product class's self-identity guard.
		\WC_Admin_Meta_Boxes::add_error(
			sprintf(
				/* translators: %s: product type label, e.g. "Wow Bundle". */
				esc_html__( '%s only supports converting simple products. The product type change was not saved; other field changes were.', 'revenue' ),
				esc_html( $label )
			)
		);

		if ( is_callable( array( $product, 'block_save' ) ) ) {
			$product->block_save( $stored );
		}
	}

	/**
	 * Restore the persisted derived values over whatever the POST carried.
	 *
	 * Restores from postmeta: the campaign-save rollup is the only writer. All four props are POSTed together, so all are re-asserted.
	 *
	 * @param \WC_Product $product Product object built from the POST.
	 * @return void
	 */
	private static function reassert_derived_props( $product ) {

		$product_id = $product->get_id();

		if ( ! $product_id ) {
			// Brand-new post: nothing persisted yet to restore from.
			return;
		}

		$product->set_regular_price( get_post_meta( $product_id, '_regular_price', true ) );
		// An empty sale price must stay '': core deletes _sale_price on an empty string and treats a same-value save as churn.
		$product->set_sale_price( get_post_meta( $product_id, '_sale_price', true ) );
		$product->set_tax_status( get_post_meta( $product_id, '_tax_status', true ) );
		$product->set_tax_class( get_post_meta( $product_id, '_tax_class', true ) );
	}

	/**
	 * Clean up when a product stops being the Revenue type it was, in any save context.
	 *
	 * Runs on every product save, so the postmeta read comes first. Comparing stored vs new type catches Bundle to Mix Match over REST; an empty stored type is a new post.
	 *
	 * @param \WC_Product $product Product about to be saved.
	 * @return void
	 */
	public static function maybe_detach( $product ) {

		$product_id = $product->get_id();

		if ( ! $product_id ) {
			return;
		}

		$campaign_id = get_post_meta( $product_id, '_revx_campaign_id', true );

		if ( '' === $campaign_id ) {
			return;
		}

		$now    = $product->get_type();
		$stored = \WC_Product_Factory::get_product_type( $product_id );

		if ( '' === $stored || false === $stored || $now === $stored ) {
			return;
		}

		$pre_bundle_price = get_post_meta( $product_id, '_revx_pre_bundle_price', true );

		if ( '' !== $pre_bundle_price ) {
			$product->set_regular_price( $pre_bundle_price );
			$product->set_sale_price( '' );
		}

		foreach ( self::LINK_META_KEYS as $meta_key ) {
			delete_post_meta( $product_id, $meta_key );
		}

		/**
		 * A product just stopped being the Revenue product type it was.
		 *
		 * Type-agnostic: the only listener never branches on type; `$previous_type` is passed for those that need it.
		 *
		 * @param int    $product_id    The product that was detached.
		 * @param int    $campaign_id   The campaign it was linked to.
		 * @param string $previous_type The Revenue product type it is leaving.
		 */
		do_action( 'revenue_wow_product_detached', $product_id, (int) $campaign_id, $stored );
	}

	/**
	 * Strip the link meta from a WooCommerce admin duplicate.
	 *
	 * Inert for a live Revenue product; covers a detached ex-bundle where core lists _revx_* as regular meta.
	 *
	 * @param array $exclude Meta keys to exclude from the duplicate.
	 * @return array
	 */
	public static function filter_duplicate_exclude_meta( $exclude ) {
		return array_merge( $exclude, self::LINK_META_KEYS );
	}

	/**
	 * Belt-and-braces cleanup on the new duplicate.
	 *
	 * @param \WC_Product $duplicate The newly created duplicate.
	 * @return void
	 */
	public static function scrub_duplicate( $duplicate ) {

		$duplicate_id = $duplicate->get_id();

		if ( ! $duplicate_id ) {
			return;
		}

		foreach ( self::LINK_META_KEYS as $meta_key ) {
			delete_post_meta( $duplicate_id, $meta_key );
		}
	}
}
