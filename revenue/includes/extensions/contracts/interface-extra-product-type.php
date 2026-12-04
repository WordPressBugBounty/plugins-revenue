<?php

namespace Revenue\Includes\Extensions\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An `extra_product_types` registry entry: one kind of extra line (free gift, upsell)
 * a campaign adds next to its main products. The id is the stored `extra_products_type`
 * / `revx_extra_type` value.
 */
interface Extra_Product_Type extends Extension_Entry {

	/**
	 * Added at zero price, quantity fixed by the campaign, shopper cannot opt out.
	 */
	public function is_free(): bool;

	/**
	 * Shopper opts in, and the line can go back to full price when the offer lapses.
	 */
	public function is_optional(): bool;

	/**
	 * BEM modifier for the cart and order line markup, e.g. `--gift`.
	 */
	public function css_modifier(): string;
}
