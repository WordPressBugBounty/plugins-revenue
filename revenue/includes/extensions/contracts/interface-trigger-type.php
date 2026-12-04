<?php

namespace Revenue\Includes\Extensions\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A `trigger_types` registry entry: how one trigger scope matches products and
 * whether it writes the campaign's own products into trigger rows.
 */
interface Trigger_Type extends Extension_Entry {

	/**
	 * Whether the current product and category context falls inside this trigger scope.
	 *
	 * @param int[] $product_context_ids  Active product IDs.
	 * @param int[] $category_context_ids Active category IDs.
	 * @param int[] $selected_ids         Selected trigger IDs.
	 * @param int[] $owned_product_ids    Campaign-owned product IDs.
	 */
	public function matches( array $product_context_ids, array $category_context_ids, array $selected_ids, array $owned_product_ids ): bool;

	/**
	 * Whether campaign-owned products are written into trigger rows for this scope.
	 *
	 * @param int[]  $selected_ids  Selected trigger IDs.
	 * @param string $campaign_type Campaign type.
	 */
	public function includes_owned_products( array $selected_ids, string $campaign_type ): bool;

	/**
	 * Whether selected IDs are written as include rows in the trigger table.
	 */
	public function stores_include_rows(): bool;

	/**
	 * Item type ('products' or 'category') of the display target rows built from the
	 * selected IDs, or '' when this scope builds none.
	 */
	public function row_item_type(): string;

	/**
	 * Which selected-ID group ('products' or 'categories') display hydration lists when the
	 * caller passes no type lists of its own, or '' for none.
	 */
	public function default_selection(): string;
}
