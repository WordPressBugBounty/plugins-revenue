<?php
/**
 * Wow Bundle price rollup and invalidation.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Services;

use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Products\Product_Type_Registrar;
use Revenue\Includes\Products\Wow_Bundle\WC_Product_Wow_Bundle;
use Revenue\Includes\Templates\Template_Data\Bundle_Product_Template_Data;
use Revenue\Includes\Integrations\Currency\Currency_Switcher_Manager;
use Revenue\Includes\Utils\Campaign_Pricing_Util;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a Wow Bundle product's persisted price in step with its campaign.
 *
 * `sync_campaign()` is the only writer of the price props; `on_product_props_updated()` only queues
 * a resync via Action Scheduler when a constituent's price changes.
 *
 * {@see compute_totals()} ports `computeBundleTotals()` (src/pages/campaign-builder/utils/helper.js);
 * change one, change the other.
 */
class Wow_Bundle_Price_Sync {

	/**
	 * Action Scheduler hook for a single-campaign resync.
	 *
	 * @var string
	 */
	const RESYNC_HOOK = 'revenue_resync_bundle_price';

	/**
	 * Action Scheduler hook for a batched resync.
	 *
	 * @var string
	 */
	const BATCH_HOOK = 'revenue_resync_bundle_prices_batch';

	/**
	 * Above this many affected campaigns, queue one batch job instead of N single jobs.
	 *
	 * @var int
	 */
	const BATCH_THRESHOLD = 25;

	/**
	 * Stand-in for an unbounded upper bound: `INF` cannot go in a `decimal` column.
	 *
	 * @var float
	 */
	const MAX_PRICE_SENTINEL = 9999999999.0;

	/**
	 * Product props whose change invalidates a rollup.
	 *
	 * Stock is deliberately absent, so checkout stock writes never enter this path.
	 *
	 * @var string[]
	 */
	const PRICE_PROPS = array( 'regular_price', 'sale_price', 'price', 'date_on_sale_from', 'date_on_sale_to' );

	/**
	 * Bundle product IDs currently being written, keyed by ID.
	 *
	 * Stops a rollup's own save from queueing a resync of itself.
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

		add_action( 'woocommerce_product_object_updated_props', array( __CLASS__, 'on_product_props_updated' ), 10, 2 );
		add_action( self::RESYNC_HOOK, array( __CLASS__, 'sync_campaign' ) );
		add_action( self::BATCH_HOOK, array( __CLASS__, 'run_batch' ) );

		// A freshly attached bundle is unpriced; this makes it buyable.
		add_action( 'revenue_wow_bundle_attached', array( __CLASS__, 'on_bundle_attached' ) );
	}

	/**
	 * Recompute and persist a bundle's price from its campaign.
	 *
	 * A no-op for any other campaign type or an unlinked campaign.
	 *
	 * @param int        $campaign_id Campaign ID.
	 * @param array|null $args        Campaign payload, re-read from the database if null.
	 * @return bool Whether a price was written.
	 */
	public static function sync_campaign( $campaign_id, $args = null ) {

		$campaign_id = absint( $campaign_id );

		if ( ! $campaign_id || ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		$row = Campaigns_DB::instance()->get_campaign_row( $campaign_id );

		if ( ! $row || 'bundle_product' !== $row->campaign_type ) {
			return false;
		}

		$product_id = absint( $row->product_id );

		if ( ! $product_id || isset( self::$syncing[ $product_id ] ) ) {
			return false;
		}

		$product = wc_get_product( $product_id );

		if ( ! $product || ! $product->is_type( Product_Type_Registrar::PRODUCT_TYPE ) ) {
			return false;
		}

		// Skip while the campaign can't run, so stored prices aren't rewritten with the fallback path.
		$campaign                  = (array) revenue()->get_campaign_data( $campaign_id );
		$campaign['campaign_type'] = $row->campaign_type;
		if ( is_array( $args ) && isset( $args['campaign_settings'] ) && is_array( $args['campaign_settings'] ) ) {
			$campaign['campaign_settings'] = $args['campaign_settings'];
		}
		unset( $campaign['date_modified'] );
		if ( ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_runnable( $campaign ) ) {
			return false;
		}

		$settings = self::resolve_settings( $campaign_id, $args );
		// Stored prices are base currency, so fixed offers must not be converted by a currency switcher.
		$totals = Currency_Switcher_Manager::in_base_domain(
			static function () use ( $settings ) {
				return self::compute_totals( $settings );
			}
		);

		self::$syncing[ $product_id ] = true;

		try {
			$bundle = new WC_Product_Wow_Bundle( $product_id );

			if ( $totals['line_count'] < 1 ) {
				// Empty bundle is unpriced, not free: 0.00 would pass the purchasability guard.
				self::clear_price( $bundle, $product_id );
				return true;
			}

			$bundle->set_regular_price( wc_format_decimal( $totals['min_regular'] ) );
			// Empty sale price stays '', never mirrors regular_price, or the price renders struck through twice.
			$bundle->set_sale_price( $totals['min_offered'] < $totals['min_regular'] ? wc_format_decimal( $totals['min_offered'] ) : '' );
			$bundle->set_tax_status( $totals['tax_status'] );
			$bundle->set_tax_class( $totals['tax_class'] );

			$bundle->save();

			// Plain postmeta, written after save() so it cannot be clobbered.
			update_post_meta( $product_id, '_revx_max_regular_price', wc_format_decimal( $totals['max_regular'] ) );
			update_post_meta( $product_id, '_revx_max_price', wc_format_decimal( $totals['max_offered'] ) );

			// The lookup row refreshes from $updated_props and _revx_max_price is not a prop, so re-derive it directly.
			self::refresh_lookup_row( $bundle );
		} finally {
			unset( self::$syncing[ $product_id ] );
		}

		/**
		 * A Wow Bundle's persisted price was recomputed.
		 *
		 * @param int   $product_id  The bundle product.
		 * @param int   $campaign_id The campaign it was derived from.
		 * @param array $totals      The computed figures.
		 */
		do_action( 'revenue_wow_bundle_price_synced', $product_id, $campaign_id, $totals );

		return true;
	}

	/**
	 * `revenue_wow_bundle_attached`: price a bundle the moment it gains a product.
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
	 * Compute a bundle's four price figures plus its tax treatment.
	 *
	 * Unpinned variable lines feed cheapest to the floor and dearest to the ceiling; optional upsells
	 * add only to the ceiling; free gifts to neither. Discount order follows the builder: summed
	 * then discounted for `all_product`, discounted then summed for `specific_product`.
	 *
	 * @param array $settings Campaign settings.
	 * @return array<string, mixed>
	 */
	public static function compute_totals( array $settings ) {

		$basis = Campaign_Pricing_Util::normalize_price_basis(
			$settings['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE
		);

		$offer_type  = (string) ( $settings['offer_all']['offer_type'] ?? 'percentage' );
		$offer_value = (float) ( $settings['offer_all']['offer_value'] ?? 0 );

		$main_regular_min = 0.0;
		$main_regular_max = 0.0;
		$main_lines       = array();
		$line_count       = 0;
		$tax_ids          = array();

		foreach ( Bundle_Product_Template_Data::group_variation_rows( (array) ( $settings['products'] ?? array() ), Bundle_Product_Template_Data::discount_prices_rows( $settings ) ) as $row ) {
			$line = self::resolve_line( $row, $basis );

			if ( ! $line ) {
				continue;
			}

			++$line_count;
			$tax_ids[]         = $line['tax_id'];
			$main_lines[]      = $line;
			$main_regular_min += $line['min'];
			$main_regular_max += $line['max'];
		}

		/**
		 * Resolve an extension's offered range, or retain shared-offer pricing.
		 *
		 * @param array|null $offered  Offered minimum and maximum.
		 * @param array      $settings Campaign settings.
		 * @param array      $lines    Resolved main product lines.
		 */
		$offered = apply_filters(
			'revenue_wow_bundle_main_offered_range',
			null,
			$settings,
			$main_lines
		);

		if ( null === $offered ) {
			$offered = array(
				'min' => Campaign_Pricing_Util::calculate_discounted_price( $main_regular_min, $offer_type, $offer_value ),
				'max' => Campaign_Pricing_Util::calculate_discounted_price( $main_regular_max, $offer_type, $offer_value ),
			);
		}

		/**
		 * Resolve additional contributions to the bundle price range.
		 *
		 * @param array    $contributions Additional amounts, line count, and tax IDs.
		 * @param array    $settings      Campaign settings.
		 * @param callable $resolve_line  Shared product-line resolver.
		 */
		$additional = apply_filters(
			'revenue_wow_bundle_additional_price_contributions',
			array(
				'regular'    => 0.0,
				'offered'    => 0.0,
				'line_count' => 0,
				'tax_ids'    => array(),
			),
			$settings,
			static function ( $row ) use ( $basis ) {
				return self::resolve_line( $row, $basis );
			}
		);

		$tax = self::resolve_tax(
			array_merge( $tax_ids, $additional['tax_ids'] )
		);

		return array(
			'line_count'  => $line_count + $additional['line_count'],
			'min_regular' => self::clamp( $main_regular_min ),
			'min_offered' => self::clamp( $offered['min'] ),
			'max_regular' => self::clamp( $main_regular_max + $additional['regular'] ),
			'max_offered' => self::clamp( $offered['max'] + $additional['offered'] ),
			'tax_status'  => $tax['status'],
			'tax_class'   => $tax['class'],
		);
	}

	/**
	 * Resolve one constituent row into its line contribution.
	 *
	 * `min` and `max` are line totals (unit price x quantity), matching the builder's `line_regular`.
	 *
	 * @param mixed  $row   Normalized constituent row.
	 * @param string $basis Pricing basis.
	 * @return array<string, mixed>|null
	 */
	private static function resolve_line( $row, $basis ) {

		if ( ! is_array( $row ) ) {
			return null;
		}

		$variation_id = absint( $row['variation_id'] ?? 0 );
		$product_id   = absint( $row['product_id'] ?? 0 );
		$target_id    = $variation_id ? $variation_id : $product_id;

		if ( ! $target_id ) {
			return null;
		}

		$product = wc_get_product( $target_id );

		if ( ! $product ) {
			return null;
		}

		$quantity = max( 1, (int) ( $row['quantity'] ?? 1 ) );
		$unit     = self::resolve_unit_range( $product, $basis, (array) ( $row['allowed_variation_ids'] ?? array() ) );

		return array(
			'min'            => $unit['min'] * $quantity,
			'max'            => $unit['max'] * $quantity,
			'tax_id'         => $target_id,
			'discount_type'  => (string) ( $row['discount_type'] ?? 'no_discount' ),
			'discount_value' => (float) ( $row['discount_value'] ?? 0 ),
		);
	}

	/**
	 * The cheapest and dearest unit price a product can contribute.
	 *
	 * Children are read in edit context so currency filters can't leak in. Shared with
	 * `Wow_Mix_Match_Price_Sync`.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @param string      $basis   Pricing basis.
	 * @return array{min: float, max: float}
	 */
	public static function resolve_unit_range( $product, $basis, array $allowed_variation_ids = array() ) {

		$use_regular = Campaign_Pricing_Util::PRICE_BASIS_REGULAR_PRICE === $basis;

		if ( $product instanceof \WC_Product_Variable ) {

			$allowed = array_values( array_filter( array_map( 'absint', $allowed_variation_ids ) ) );

			// A narrowed constituent is priced over its allowed variations only, not the whole catalog.
			if ( ! empty( $allowed ) ) {
				return self::resolve_allowed_range( $allowed, $use_regular );
			}

			// Read each child's stored price: the parent's cached range runs through currency filters.
			return self::resolve_allowed_range( array_map( 'absint', $product->get_visible_children() ), $use_regular );
		}

		// 'edit' context skips the price filters, so a currency switcher can't leak converted amounts into stored base prices.
		$price = $use_regular ? $product->get_regular_price( 'edit' ) : $product->get_price( 'edit' );

		// No regular price must still contribute, or the bundle rolls up to zero.
		if ( $use_regular && ( '' === $price || null === $price ) ) {
			$price = $product->get_price( 'edit' );
		}

		$price = max( 0.0, (float) $price );

		return array(
			'min' => $price,
			'max' => $price,
		);
	}

	/**
	 * The cheapest and dearest unit price a narrowed set of variations can contribute.
	 *
	 * An allow-list that resolves to nothing gives zero, not the parent's range.
	 *
	 * @param int[] $allowed     Allowed variation IDs.
	 * @param bool  $use_regular Whether the campaign prices off regular price.
	 * @return array{min: float, max: float}
	 */
	private static function resolve_allowed_range( array $allowed, $use_regular ) {

		$prices = array();

		// One query each for posts and meta, so the per-variation loads below hit the cache.
		if ( count( $allowed ) > 1 ) {
			_prime_post_caches( $allowed, false, true );
		}

		foreach ( $allowed as $variation_id ) {

			$variation = wc_get_product( $variation_id );

			if ( ! $variation instanceof \WC_Product ) {
				continue;
			}

			$price = $use_regular ? $variation->get_regular_price( 'edit' ) : $variation->get_price( 'edit' );

			// Same fallback as the simple-product branch.
			if ( $use_regular && ( '' === $price || null === $price ) ) {
				$price = $variation->get_price( 'edit' );
			}

			$prices[] = max( 0.0, (float) $price );
		}

		if ( empty( $prices ) ) {
			return array(
				'min' => 0.0,
				'max' => 0.0,
			);
		}

		return array(
			'min' => (float) min( $prices ),
			'max' => (float) max( $prices ),
		);
	}

	/**
	 * Resolve the bundle's single tax status and class from its constituents.
	 *
	 * The bundle is one line item, so highest rate wins (never under-collect), compared across every
	 * rate row since there is no customer address at save time. Ties keep the first class.
	 * Shared with `Wow_Mix_Match_Price_Sync`.
	 *
	 * @param int[] $product_ids Constituent product/variation IDs.
	 * @return array{status: string, class: string}
	 */
	public static function resolve_tax( array $product_ids ) {

		$classes  = array();
		$taxable  = false;
		$fallback = array(
			'status' => 'none',
			'class'  => '',
		);

		foreach ( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) as $product_id ) {

			$product = wc_get_product( $product_id );

			if ( ! $product || 'taxable' !== $product->get_tax_status() ) {
				continue;
			}

			$taxable                              = true;
			$classes[ $product->get_tax_class() ] = true;
		}

		if ( ! $taxable ) {
			return $fallback;
		}

		$classes = array_keys( $classes );

		if ( 1 === count( $classes ) ) {
			return array(
				'status' => 'taxable',
				'class'  => (string) $classes[0],
			);
		}

		$winner    = (string) $classes[0];
		$best_rate = -1.0;

		foreach ( $classes as $tax_class ) {

			$rate = self::highest_rate_for_class( (string) $tax_class );

			if ( $rate > $best_rate ) {
				$best_rate = $rate;
				$winner    = (string) $tax_class;
			}
		}

		return array(
			'status' => 'taxable',
			'class'  => $winner,
		);
	}

	/**
	 * The highest configured rate for a tax class, across every rate row.
	 *
	 * @param string $tax_class Tax class slug ('' is standard).
	 * @return float
	 */
	public static function highest_rate_for_class( $tax_class ) {

		if ( ! class_exists( '\WC_Tax' ) ) {
			return 0.0;
		}

		$highest = 0.0;

		foreach ( (array) \WC_Tax::get_rates_for_tax_class( $tax_class ) as $rate ) {

			$value = isset( $rate->tax_rate ) ? (float) $rate->tax_rate : 0.0;

			if ( $value > $highest ) {
				$highest = $value;
			}
		}

		return $highest;
	}

	/**
	 * `woocommerce_product_object_updated_props`: a product changed; queue anything it invalidates.
	 *
	 * Fires on every product save site-wide, so bail cheapest first. A variation and its parent are
	 * both looked up, since a constituent row may name either.
	 *
	 * @param \WC_Product $product       Product that was saved.
	 * @param string[]    $updated_props Props that changed.
	 * @return void
	 */
	public static function on_product_props_updated( $product, $updated_props ) {

		if ( self::is_suppressed() ) {
			return;
		}

		if ( ! $product instanceof \WC_Product || ! array_intersect( (array) $updated_props, self::PRICE_PROPS ) ) {
			return;
		}

		$product_id = $product->get_id();

		if ( ! $product_id || isset( self::$syncing[ $product_id ] ) ) {
			return;
		}

		$ids = array( $product_id );

		if ( $product instanceof \WC_Product_Variation ) {
			$ids[] = $product->get_parent_id();
		}

		$campaign_ids = Campaigns_DB::instance()->get_bundle_campaign_ids_by_offer_product( $ids );

		if ( empty( $campaign_ids ) ) {
			return;
		}

		self::enqueue( $campaign_ids );
	}

	/**
	 * Queue resyncs, batching above the threshold.
	 *
	 * Runs inline only when Action Scheduler is unavailable: correct-but-slow beats stale.
	 *
	 * @param int[] $campaign_ids Campaigns to resync.
	 * @return void
	 */
	private static function enqueue( array $campaign_ids ) {

		$campaign_ids = array_values( array_unique( array_filter( array_map( 'absint', $campaign_ids ) ) ) );

		if ( empty( $campaign_ids ) ) {
			return;
		}

		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			foreach ( $campaign_ids as $campaign_id ) {
				self::sync_campaign( $campaign_id );
			}
			return;
		}

		if ( count( $campaign_ids ) > self::BATCH_THRESHOLD ) {
			as_enqueue_async_action( self::BATCH_HOOK, array( $campaign_ids ), 'revenue' );
			return;
		}

		foreach ( $campaign_ids as $campaign_id ) {

			$args = array( $campaign_id );

			// Dedupe repeated edits of one product's price.
			if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::RESYNC_HOOK, $args, 'revenue' ) ) {
				continue;
			}

			as_enqueue_async_action( self::RESYNC_HOOK, $args, 'revenue' );
		}
	}

	/**
	 * Batch job handler.
	 *
	 * @param array $campaign_ids Campaign IDs.
	 * @return void
	 */
	public static function run_batch( $campaign_ids ) {

		foreach ( (array) $campaign_ids as $campaign_id ) {
			self::sync_campaign( $campaign_id );
		}
	}

	/**
	 * Resync every Wow Bundle.
	 *
	 * Under `REVENUE_UPDATING` (migration, CSV import, bulk edit) nothing is queued; call this once afterwards.
	 *
	 * @return int Number of campaigns resynced.
	 */
	public static function resync_all() {

		$campaign_ids = Campaigns_DB::instance()->get_bundle_product_campaign_ids();
		$count        = 0;

		foreach ( $campaign_ids as $campaign_id ) {
			if ( self::sync_campaign( $campaign_id ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Queue a resync of every Wow Bundle, for when the price rules themselves change.
	 *
	 * Queued rather than run inline (see `enqueue()`), so a store with many bundles is not repriced
	 * inside one request. Action Scheduler only takes jobs once `init` has run.
	 *
	 * @return void
	 */
	public static function queue_resync_all() {
		self::enqueue( Campaigns_DB::instance()->get_bundle_product_campaign_ids() );
	}

	/**
	 * Whether invalidation is currently switched off.
	 *
	 * @return bool
	 */
	private static function is_suppressed() {
		return defined( 'REVENUE_UPDATING' ) && REVENUE_UPDATING;
	}

	/**
	 * Load the settings the rollup reads.
	 *
	 * @param int        $campaign_id Campaign ID.
	 * @param array|null $args        Payload the caller already holds, if any.
	 * @return array
	 */
	private static function resolve_settings( $campaign_id, $args ) {

		if ( is_array( $args ) && isset( $args['campaign_settings'] ) && is_array( $args['campaign_settings'] ) ) {
			return $args['campaign_settings'];
		}

		$campaign = revenue()->get_campaign_data( $campaign_id );
		$campaign = is_array( $campaign ) ? $campaign : (array) $campaign;

		$settings = $campaign['campaign_settings'] ?? array();

		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Strip a bundle back to unpriced.
	 *
	 * Deletes the max-price meta rather than zeroing it, so the lookup row is not widened to zero.
	 *
	 * @param \WC_Product $bundle     Bundle product.
	 * @param int         $product_id Product ID.
	 * @return void
	 */
	private static function clear_price( $bundle, $product_id ) {

		$bundle->set_regular_price( '' );
		$bundle->set_sale_price( '' );
		$bundle->save();

		delete_post_meta( $product_id, '_revx_max_price' );
		delete_post_meta( $product_id, '_revx_max_regular_price' );

		self::refresh_lookup_row( $bundle );
	}

	/**
	 * Keep a figure inside the representable range.
	 *
	 * @param float $value Raw figure.
	 * @return float
	 */
	private static function clamp( $value ) {
		return min( self::MAX_PRICE_SENTINEL, max( 0.0, (float) $value ) );
	}

	/**
	 * Re-derive the product's `wc_product_meta_lookup` row.
	 *
	 * Core refreshes the lookup from `$updated_props`, so a save that only changes `_revx_max_price`
	 * leaves `max_price` stale. Goes through the data store because core's `update_lookup_table()` is protected.
	 *
	 * @param \WC_Product $product Saved bundle.
	 * @return void
	 */
	private static function refresh_lookup_row( $product ) {

		$data_store = $product->get_data_store();

		if ( is_callable( array( $data_store, 'refresh_lookup_row' ) ) ) {
			$data_store->refresh_lookup_row( $product->get_id() );
		}
	}
}
