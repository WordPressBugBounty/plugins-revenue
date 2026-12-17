<?php
/**
 * Wow Mix Match price write-through.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Services;

use Revenue\Includes\Campaigns\Types\Mix_Match_Product_Campaign;
use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Extensions\Mix_Match_Rules\Rules;
use Revenue\Includes\Products\Product_Type_Registrar;
use Revenue\Includes\Products\Wow_Mix_Match\WC_Product_Wow_Mix_Match;
use Revenue\Includes\Integrations\Currency\Currency_Switcher_Manager;
use Revenue\Includes\Utils\Campaign_Pricing_Util;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the derived price range onto a linked `wow_mix_match` product, and invalidates it when a
 * product in the campaign's pool changes price.
 *
 * `_price` / `_regular_price` hold the cheapest qualifying mix and `_revx_max_*` the dearest. The
 * charged price is computed at add-to-cart from the posted selection, never from these.
 *
 * The cheapest mix is N copies of the cheapest pool item, not N distinct items: the quantity rule
 * is a threshold and the same product can be picked more than once.
 *
 * @see \Revenue\Includes\Services\Wow_Bundle_Price_Sync
 */
class Wow_Mix_Match_Price_Sync {

	/**
	 * Campaign type this class prices.
	 *
	 * @var string
	 */
	const CAMPAIGN_TYPE = 'mix_match_product';

	/**
	 * Single-campaign resync cron hook.
	 *
	 * @var string
	 */
	const RESYNC_HOOK = 'revenue_resync_mix_match_price';

	/**
	 * Batched resync cron hook.
	 *
	 * @var string
	 */
	const BATCH_HOOK = 'revenue_resync_mix_match_prices_batch';

	/**
	 * Above this many affected campaigns, queue one batch job instead of N single jobs.
	 *
	 * @var int
	 */
	const BATCH_THRESHOLD = 25;

	/**
	 * Stand-in for an unbounded upper bound.
	 *
	 * Shared with the bundle so both types sort against the same number.
	 *
	 * @var float
	 */
	const MAX_PRICE_SENTINEL = Wow_Bundle_Price_Sync::MAX_PRICE_SENTINEL;

	/**
	 * Product props whose change invalidates a range.
	 *
	 * Stock is deliberately absent, so checkout stock writes never enter this path.
	 *
	 * @var string[]
	 */
	const PRICE_PROPS = Wow_Bundle_Price_Sync::PRICE_PROPS;

	/**
	 * Mix match product IDs currently being written, keyed by ID.
	 *
	 * Stops a sync's own product save from queueing a resync of itself.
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

		// Shared with the bundle; sync_campaign() bails on the wrong campaign type.
		add_action( 'revenue_wow_bundle_attached', array( __CLASS__, 'on_product_attached' ) );
	}

	/**
	 * Recompute and persist a mix match's advertised price range from its campaign.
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

		if ( ! $row || self::CAMPAIGN_TYPE !== $row->campaign_type ) {
			return false;
		}

		$product_id = absint( $row->product_id );

		if ( ! $product_id || isset( self::$syncing[ $product_id ] ) ) {
			return false;
		}

		$product = wc_get_product( $product_id );

		if ( ! $product || ! $product->is_type( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE ) ) {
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
			$mix_match = new WC_Product_Wow_Mix_Match( $product_id );

			if ( $totals['line_count'] < 1 ) {
				// Empty pool is unpriced, not free: 0.00 would pass the purchasability guard.
				self::clear_price( $mix_match, $product_id );
				return true;
			}

			// A price-setting stage ("any 3 for 25") can put the offer above the catalog total, so the
			// higher offered figure becomes the price outright, with no compare-at.
			$is_discounted = $totals['min_offered'] < $totals['min_regular'];

			$mix_match->set_regular_price( wc_format_decimal( $is_discounted ? $totals['min_regular'] : $totals['min_offered'] ) );
			// Empty sale price stays '', never mirrors regular_price, or the price renders struck through twice.
			$mix_match->set_sale_price( $is_discounted ? wc_format_decimal( $totals['min_offered'] ) : '' );
			$mix_match->set_tax_status( $totals['tax_status'] );
			$mix_match->set_tax_class( $totals['tax_class'] );

			$mix_match->save();

			// Plain postmeta, written after save(). Compare-at never sits below the price at the ceiling.
			update_post_meta( $product_id, '_revx_max_regular_price', wc_format_decimal( max( $totals['max_regular'], $totals['max_offered'] ) ) );
			update_post_meta( $product_id, '_revx_max_price', wc_format_decimal( $totals['max_offered'] ) );

			// _revx_max_price is not a prop, so a ceiling-only change leaves wc_product_meta_lookup stale.
			self::refresh_lookup_row( $mix_match );
		} finally {
			unset( self::$syncing[ $product_id ] );
		}

		/**
		 * A Wow Mix Match's persisted price range was recomputed.
		 *
		 * @param int   $product_id  The mix match product.
		 * @param int   $campaign_id The campaign it was derived from.
		 * @param array $totals      The computed figures.
		 */
		do_action( 'revenue_wow_mix_match_price_synced', $product_id, $campaign_id, $totals );

		return true;
	}

	/**
	 * `revenue_wow_bundle_attached`: price a mix match the moment it gains a product.
	 *
	 * New products are created unpriced; this makes them buyable.
	 *
	 * @param int $product_id Product that was linked.
	 * @return void
	 */
	public static function on_product_attached( $product_id ) {

		$campaign_id = Campaigns_DB::instance()->get_campaign_id_by_product_id( $product_id );

		if ( $campaign_id ) {
			self::sync_campaign( $campaign_id );
		}
	}

	/**
	 * Compute a mix match's four price figures plus its tax treatment.
	 *
	 * `min_*` is the cheapest qualifying mix and `max_*` the dearest (see the class docblock).
	 *
	 * @param array $settings Campaign settings.
	 * @return array<string, mixed>
	 */
	public static function compute_totals( array $settings ) {

		$basis     = Campaign_Pricing_Util::normalize_price_basis( $settings['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE );
		$per_line  = 'specific_product' === ( $settings['offer_on'] ?? 'all_product' );
		$rule      = Mix_Match_Product_Campaign::normalize_quantity_rule( $settings['quantity_rule'] ?? array() );
		$discount  = self::resolve_discount_rule( $settings );
		$sections  = self::resolve_sections( $settings );
		$pool      = self::resolve_lines( Mix_Match_Product_Campaign::pool_rows( $settings ), $basis, $per_line );
		$sectioned = Mix_Match_Product_Campaign::uses_sections( $settings ) && ! empty( $sections );

		// Read the pool by layout: the flat key alone is empty for a sectioned campaign.
		if ( empty( $pool ) ) {
			return self::empty_totals();
		}

		$tax_ids = wp_list_pluck( $pool, 'tax_id' );

		// Other sectioned pools take the global ladder branch below.
		$section_pricing = Rules::section_pricing( $discount['type'] );

		if ( $sectioned && null !== $section_pricing ) {
			$floor   = $section_pricing->section_leg( $sections, $basis, $per_line, 'min' );
			$ceiling = $section_pricing->section_leg( $sections, $basis, $per_line, 'max' );
			$tax_ids = array_merge( $tax_ids, $floor['tax_ids'], $ceiling['tax_ids'] );
		} else {
			$cheapest = self::pick_line( $pool, true );
			$dearest  = self::pick_line( $pool, false );

			$floor = array(
				'regular' => $cheapest['regular'] * $rule['min'],
				'offered' => $cheapest['offered'] * $rule['min'],
			);

			$ceiling = array(
				'regular' => $dearest['regular'] * $rule['max'],
				'offered' => $dearest['offered'] * $rule['max'],
			);

			// The ladder applies to the total, not per line; fixed-amount stages make that observable.
			if ( ! $per_line ) {
				$floor['offered']   = self::apply_tier( $floor['offered'], $rule['min'], $discount, self::display_total( $cheapest, $rule['min'] ) );
				$ceiling['offered'] = self::apply_tier( $ceiling['offered'], $rule['max'], $discount, self::display_total( $dearest, $rule['max'] ) );
			}
		}

		// `free_gift` extras contribute to neither end; anything else raises the ceiling only.
		$extras = self::resolve_extras( $settings, $basis );

		$tax = Wow_Bundle_Price_Sync::resolve_tax( array_merge( $tax_ids, $extras['tax_ids'] ) );

		return array(
			'line_count'  => count( $pool ),
			'min_regular' => self::clamp( $floor['regular'] ),
			'min_offered' => self::clamp( $floor['offered'] ),
			'max_regular' => self::clamp( $ceiling['regular'] + $extras['regular'] ),
			'max_offered' => self::clamp( $ceiling['offered'] + $extras['offered'] ),
			'tax_status'  => $tax['status'],
			'tax_class'   => $tax['class'],
		);
	}

	/**
	 * Resolve pool rows into per-unit line contributions.
	 *
	 * Unit prices, not line totals; one row is one candidate. An unpinned variable parent feeds its
	 * cheapest variation to the floor and its dearest to the ceiling.
	 *
	 * @param array  $rows     Normalized product rows.
	 * @param string $basis    Pricing basis.
	 * @param bool   $per_line Whether the row's own discount applies.
	 * @return array<int, array<string, mixed>>
	 */
	public static function resolve_lines( array $rows, $basis, $per_line ) {

		$lines = array();

		foreach ( $rows as $row ) {

			if ( ! is_array( $row ) ) {
				continue;
			}

			$variation_id = absint( $row['variation_id'] ?? 0 );
			$product_id   = absint( $row['product_id'] ?? 0 );
			$target_id    = $variation_id ? $variation_id : $product_id;

			if ( ! $target_id ) {
				continue;
			}

			$product = wc_get_product( $target_id );

			if ( ! $product ) {
				continue;
			}

			$unit = Wow_Bundle_Price_Sync::resolve_unit_range( $product, $basis, (array) ( $row['allowed_variation_ids'] ?? array() ) );

			$discount_type  = (string) ( $row['discount_type'] ?? 'no_discount' );
			$discount_value = (float) ( $row['discount_value'] ?? 0 );

			// Both ends are carried, or an unpinned variable parent would narrow the range.
			$lines[] = array(
				'regular_min' => $unit['min'],
				'regular_max' => $unit['max'],
				'offered_min' => $per_line ? Campaign_Pricing_Util::calculate_discounted_price( $unit['min'], $discount_type, $discount_value ) : $unit['min'],
				'offered_max' => $per_line ? Campaign_Pricing_Util::calculate_discounted_price( $unit['max'], $discount_type, $discount_value ) : $unit['max'],
				'tax_id'      => $target_id,
			);
		}

		return $lines;
	}

	/**
	 * The cheapest or dearest line, chosen on its *offered* price.
	 *
	 * The regular leg comes from the same line, so the struck-through price matches the quoted item.
	 *
	 * @param array $lines    Resolved lines.
	 * @param bool  $cheapest Whether to take the cheapest.
	 * @return array{regular: float, offered: float, tax_id: int}
	 */
	public static function pick_line( array $lines, $cheapest ) {

		$key    = $cheapest ? 'offered_min' : 'offered_max';
		$winner = null;

		foreach ( $lines as $line ) {

			if ( null === $winner
				|| ( $cheapest && $line[ $key ] < $winner[ $key ] )
				|| ( ! $cheapest && $line[ $key ] > $winner[ $key ] ) ) {
				$winner = $line;
			}
		}

		if ( null === $winner ) {
			return array(
				'regular' => 0.0,
				'offered' => 0.0,
				'tax_id'  => 0,
			);
		}

		return array(
			'regular' => (float) $winner[ $cheapest ? 'regular_min' : 'regular_max' ],
			'offered' => (float) $winner[ $key ],
			'tax_id'  => (int) $winner['tax_id'],
		);
	}

	/**
	 * Apply the discount rule's matched stage to a candidate mix.
	 *
	 * The stage is the highest whose threshold the mix has reached, as `matchedTierIndex` does in the
	 * preview. Money thresholds are compared against the pre-discount total.
	 *
	 * @param float $total    Candidate mix total, before the ladder.
	 * @param int   $quantity Item count in the candidate mix.
	 * @param array $rule     Resolved discount rule.
	 * @param float $shown    Same mix on the shop display tax basis, for money thresholds.
	 * @return float
	 */
	private static function apply_tier( $total, $quantity, array $rule, $shown ) {

		if ( empty( $rule['tiers'] ) ) {
			return (float) $total;
		}

		$value   = self::is_amount_based( $rule['based_on'] ) ? (float) $shown : (float) $quantity;
		$matched = null;

		foreach ( $rule['tiers'] as $tier ) {

			if ( Mix_Match_Product_Campaign::threshold_met( $value, (float) ( $tier['min'] ?? 0 ), (string) $rule['based_on'] ) ) {
				$matched = $tier;
			}
		}

		if ( null === $matched ) {
			return (float) $total;
		}

		return Campaign_Pricing_Util::calculate_discounted_price(
			(float) $total,
			(string) ( $matched['discount_type'] ?? 'no_discount' ),
			(float) ( $matched['discount_value'] ?? 0 )
		);
	}

	/**
	 * A picked line's pre-discount price on the shop display tax basis, for money thresholds.
	 *
	 * @param array $line     Line from `pick_line()`.
	 * @param int   $quantity Item count.
	 * @return float
	 */
	public static function display_total( array $line, $quantity ) {

		$product = wc_tax_enabled() ? wc_get_product( (int) $line['tax_id'] ) : null;

		if ( ! $product instanceof \WC_Product ) {
			return (float) $line['regular'] * $quantity;
		}

		return round( (float) wc_get_price_to_display( $product, array( 'price' => (float) $line['regular'], 'qty' => $quantity ) ), wc_get_price_decimals() );
	}

	/**
	 * Whether a `based_on` measures money rather than item count.
	 *
	 * Server-side twin of `isAmountBasedOn()` in `use-mix-match-product-settings.js`.
	 *
	 * @param string $based_on Rule unit.
	 * @return bool
	 */
	private static function is_amount_based( $based_on ) {
		return 'minimum_amount' === (string) $based_on;
	}

	/**
	 * Read the discount rule off the settings.
	 *
	 * Normalized so older rows and hand-built REST payloads match builder-written ones.
	 *
	 * @param array $settings Campaign settings.
	 * @return array{type: string, based_on: string, tiers: array<int, array<string, mixed>>}
	 */
	private static function resolve_discount_rule( array $settings ) {
		return Mix_Match_Product_Campaign::normalize_discount_rule( $settings['discount_rule'] ?? array() );
	}

	/**
	 * Read the pool sections off the settings.
	 *
	 * Empty sections are dropped, or they would add a zero leg to the floor.
	 *
	 * @param array $settings Campaign settings.
	 * @return array<int, array<string, mixed>>
	 */
	private static function resolve_sections( array $settings ) {

		$sections = array();

		foreach ( Mix_Match_Product_Campaign::normalize_sections( $settings['sections'] ?? array(), $settings['discount_rule']['based_on'] ?? '' ) as $section ) {

			if ( ! empty( $section['products'] ) ) {
				$section['based_on'] = $settings['discount_rule']['based_on'] ?? '';
				$sections[]          = $section;
			}
		}

		return $sections;
	}

	/**
	 * What the optional extras add to the ceiling.
	 *
	 * @param array  $settings Campaign settings.
	 * @param string $basis    Pricing basis.
	 * @return array{regular: float, offered: float, tax_ids: int[]}
	 */
	private static function resolve_extras( array $settings, $basis ) {

		return (array) apply_filters(
			'revenue_wow_mix_match_extra_price_contributions',
			array(
				'regular' => 0.0,
				'offered' => 0.0,
				'tax_ids' => array(),
			),
			$settings,
			$basis
		);
	}

	/**
	 * The figures for a mix match with nothing in its pool.
	 *
	 * @return array<string, mixed>
	 */
	private static function empty_totals() {

		return array(
			'line_count'  => 0,
			'min_regular' => 0.0,
			'min_offered' => 0.0,
			'max_regular' => 0.0,
			'max_offered' => 0.0,
			'tax_status'  => 'none',
			'tax_class'   => '',
		);
	}

	/**
	 * `woocommerce_product_object_updated_props`: a product changed; queue anything it invalidates.
	 *
	 * Fires on every product save site-wide, so bail cheapest first. A variation and its parent are
	 * both looked up, since a pool row may name either.
	 *
	 * @param \WC_Product $product       Product that was saved.
	 * @param string[]    $updated_props Props that changed.
	 * @return void
	 */
	public static function on_product_props_updated( $product, $updated_props ) {

		if ( defined( 'REVENUE_UPDATING' ) && REVENUE_UPDATING ) {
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

		$campaign_ids = Campaigns_DB::instance()->get_bundle_campaign_ids_by_offer_product( $ids, self::CAMPAIGN_TYPE );

		if ( empty( $campaign_ids ) ) {
			return;
		}

		self::enqueue( $campaign_ids );
	}

	/**
	 * Queue resyncs, batching above the threshold.
	 *
	 * Never inline, since one product can sit in many pools. Runs inline only when Action Scheduler is
	 * unavailable: correct-but-slow beats stale.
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
	 * Resync every Wow Mix Match.
	 *
	 * Under `REVENUE_UPDATING` (migration, CSV import, bulk edit) nothing is queued; call this once afterwards.
	 *
	 * @return int Number of campaigns resynced.
	 */
	public static function resync_all() {

		$count = 0;

		foreach ( Campaigns_DB::instance()->get_bundle_product_campaign_ids( self::CAMPAIGN_TYPE ) as $campaign_id ) {

			if ( self::sync_campaign( $campaign_id ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Load the settings the recompute reads.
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
	 * Strip a mix match back to unpriced.
	 *
	 * Deletes the max-price meta rather than zeroing it, so the lookup row is not widened to zero.
	 *
	 * @param \WC_Product $product    Mix match product.
	 * @param int         $product_id Product ID.
	 * @return void
	 */
	private static function clear_price( $product, $product_id ) {

		$product->set_regular_price( '' );
		$product->set_sale_price( '' );
		$product->save();

		delete_post_meta( $product_id, '_revx_max_price' );
		delete_post_meta( $product_id, '_revx_max_regular_price' );

		self::refresh_lookup_row( $product );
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
	 * Goes through the data store because core's `update_lookup_table()` is protected.
	 *
	 * @param \WC_Product $product Saved product.
	 * @return void
	 */
	private static function refresh_lookup_row( $product ) {

		$data_store = $product->get_data_store();

		if ( is_callable( array( $data_store, 'refresh_lookup_row' ) ) ) {
			$data_store->refresh_lookup_row( $product->get_id() );
		}
	}
}
