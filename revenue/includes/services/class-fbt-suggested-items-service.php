<?php
/**
 * FBT Suggested Items Service.
 *
 * Resolves suggested products for Frequently Bought Together campaigns.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Services;

use Revenue\Includes\Extensions\Extensions;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves suggested products for FBT campaigns.
 */
class Fbt_Suggested_Items_Service {

	/**
	 * Transient cache group prefix.
	 *
	 * @var string
	 */
	const CACHE_PREFIX = 'revx_fbt_sug_';

	/**
	 * Data transient TTL, long so stale data is always available.
	 *
	 * @var int 24 hours
	 */
	const CACHE_TTL = 86400;

	/**
	 * Freshness marker TTL: on expiry a background refresh runs (stale-while-revalidate).
	 *
	 * @var int 12 hours
	 */
	const FRESH_TTL = 43200;

	/**
	 * Default maximum number of suggested products per rule.
	 *
	 * @var int
	 */
	const DEFAULT_LIMIT = 1;

	/**
	 * Default minimum co-purchase count for order-intelligence types.
	 *
	 * @var int
	 */
	const DEFAULT_MIN_CO_ORDERS = 2;

	/**
	 * Default number of months of order history to scan.
	 *
	 * Limits the date window to avoid full table scans. Filter: `revenue_fbt_suggested_scan_months`.
	 *
	 * @var int
	 */
	const DEFAULT_SCAN_MONTHS = 12;

	/**
	 * Default max rows sampled from the driving side of the query.
	 *
	 * Caps query cost on large stores. Filter: `revenue_fbt_suggested_max_sample_rows`.
	 *
	 * @var int
	 */
	const DEFAULT_MAX_SAMPLE_ROWS = 2000;

	/**
	 * Register free's built-in FBT sources, skipping ids already registered.
	 *
	 * Free owns only the manual source; extensions register the smart sources.
	 *
	 * @return void
	 */
	public static function register_builtin_fbt_sources(): void {
		$registry = Extensions::registry( 'fbt_sources' );

		$entries = array(
			new \Revenue\Includes\Extensions\Fbt_Sources\Specific_Products_Source(),
		);

		foreach ( $entries as $entry ) {
			if ( ! $registry->has( $entry->id() ) ) {
				$registry->register( $entry->id(), $entry );
			}
		}
	}

	/**
	 * Resolve ordered, deduplicated suggested product IDs for the viewed product.
	 *
	 * @param array       $settings       Campaign settings array (contains `suggested_items`).
	 * @param int[]       $excluded_ids   Product IDs already in the main FBT items (excluded from suggestions).
	 * @param \WC_Product $context_product The product currently displayed in the storefront.
	 * @return int[]
	 */
	public function resolve( array $settings, array $excluded_ids, \WC_Product $context_product ): array {
		$suggested_config = array_values( (array) ( $settings['suggested_items'] ?? array() ) );
		if ( empty( $suggested_config ) ) {
			return array();
		}

		// Seed the dedup set with the main product + already-used IDs, including variation parents.
		$seen = array();
		foreach ( $excluded_ids as $eid ) {
			$eid          = (int) $eid;
			$seen[ $eid ] = true;
			$prod         = wc_get_product( $eid );
			if ( $prod && $prod->is_type( 'variation' ) ) {
				$seen[ (int) $prod->get_parent_id() ] = true;
			}
		}

		$ctx_id          = (int) $context_product->get_id();
		$seen[ $ctx_id ] = true;
		if ( $context_product->is_type( 'variation' ) ) {
			$seen[ (int) $context_product->get_parent_id() ] = true;
		}

		$resolved = array();

		foreach ( $suggested_config as $rule ) {
			$type   = sanitize_key( (string) ( $rule['suggested_product_type'] ?? '' ) );
			$limit  = self::DEFAULT_LIMIT;
			$min_co = max( 1, (int) ( $rule['min_co_orders'] ?? self::DEFAULT_MIN_CO_ORDERS ) );

			if ( '' === $type ) {
				continue;
			}

			$candidate_limit = 'specific_products' === $type
				? $limit
				: max( $limit * 5, $limit + count( $seen ) );
			$added_for_rule  = 0;
			$ids             = $this->fetch_ids( $type, $context_product, $rule, $candidate_limit, $min_co );
			foreach ( $ids as $pid ) {
				$pid = (int) $pid;
				if ( $pid <= 0 || isset( $seen[ $pid ] ) ) {
					continue;
				}

				$rec_prod = wc_get_product( $pid );
				if ( ! $rec_prod ) {
					continue;
				}

				if ( $rec_prod->is_type( 'variation' ) && isset( $seen[ (int) $rec_prod->get_parent_id() ] ) ) {
					continue;
				}

				if ( $rec_prod->get_parent_id() > 0 && isset( $seen[ (int) $rec_prod->get_parent_id() ] ) ) {
					continue;
				}

				$seen[ $pid ] = true;
				if ( $rec_prod->is_type( 'variation' ) ) {
					$seen[ (int) $rec_prod->get_parent_id() ] = true;
				}

				$resolved[] = $pid;
				++$added_for_rule;

				if ( $added_for_rule >= $limit && 'specific_products' !== $type ) {
					break;
				}
			}
		}

		return $resolved;
	}

	/**
	 * Dispatch to the appropriate resolver based on type slug via the registry.
	 *
	 * @param string      $type            Suggested product type slug.
	 * @param \WC_Product $product         Context product.
	 * @param array       $rule            Raw rule config entry.
	 * @param int         $limit           Max products to return.
	 * @param int         $min_co          Min co-purchase count (order types only).
	 * @return int[]
	 */
	private function fetch_ids( string $type, \WC_Product $product, array $rule, int $limit, int $min_co ): array {
		$source = Extensions::registry( 'fbt_sources' )->get( $type );

		if ( ! $source ) {
			return array();
		}

		return $source->get_products( $product, $rule, $limit, $min_co );
	}
}
