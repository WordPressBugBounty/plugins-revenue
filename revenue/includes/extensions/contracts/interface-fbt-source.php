<?php

namespace Revenue\Includes\Extensions\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A `fbt_sources` registry entry: resolves suggested product IDs for FBT campaigns.
 */
interface Fbt_Source extends Extension_Entry {

	/**
	 * Returns product IDs for the given context product and rule configuration.
	 *
	 * @param \WC_Product $context_product The currently viewed product.
	 * @param array       $rule            Raw rule config entry.
	 * @param int         $limit           Max products to return.
	 * @param int         $min_co          Min co-purchase count (order types only).
	 * @return int[]
	 */
	public function get_products( \WC_Product $context_product, array $rule, int $limit, int $min_co ): array;
}
