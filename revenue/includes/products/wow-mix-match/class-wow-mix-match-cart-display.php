<?php
/**
 * Wow Mix Match cart, checkout and order presentation.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Products\Wow_Mix_Match;

use Revenue\Includes\Products\Product_Type_Registrar;
use Revenue\Includes\Products\Wow_Bundle\Wow_Bundle_Cart_Display;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a Wow Mix Match and its chosen items as one group across cart, checkout, mini cart,
 * order details, admin order screens and order emails.
 *
 * Registers almost nothing on purpose: every Wow_Bundle_Cart_Display hook dispatches on
 * `Wow_Bundle_Cart::is_child()` / `is_parent()`, which read shared row keys, so mix match rows are
 * already handled. Order meta keys and row classes are aliased from that class. This class is where
 * mix-match-specific presentation differences go, e.g. `compare_at()`.
 *
 * @see docs/campaigns/mix-match-product/README.md
 */
class Wow_Mix_Match_Cart_Display {

	/**
	 * Order item meta: the cart key this line was created from.
	 *
	 * @var string
	 */
	const ORDER_CART_KEY_META = Wow_Bundle_Cart_Display::ORDER_CART_KEY_META;

	/**
	 * Order item meta: the parent line's cart key.
	 *
	 * @var string
	 */
	const ORDER_PARENT_META = Wow_Bundle_Cart_Display::ORDER_PARENT_META;

	/**
	 * Order item meta: the child lines' cart keys.
	 *
	 * @var string
	 */
	const ORDER_CHILDREN_META = Wow_Bundle_Cart_Display::ORDER_CHILDREN_META;

	/**
	 * Order item meta: per-parent quantity of this child line.
	 *
	 * @var string
	 */
	const ORDER_ITEM_QTY_META = Wow_Bundle_Cart_Display::ORDER_ITEM_QTY_META;

	/**
	 * Order item meta: the child's role.
	 *
	 * @var string
	 */
	const ORDER_ITEM_TYPE_META = Wow_Bundle_Cart_Display::ORDER_ITEM_TYPE_META;

	/**
	 * Row class marking a parent line.
	 *
	 * @var string
	 */
	const PARENT_CLASS = Wow_Bundle_Cart_Display::PARENT_CLASS;

	/**
	 * Row class marking a child line.
	 *
	 * @var string
	 */
	const CHILD_CLASS = Wow_Bundle_Cart_Display::CHILD_CLASS;

	/**
	 * Register the hooks.
	 *
	 * Only the places a mix match renders differently from a bundle, see the class docblock.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'revenue_custom_product_cart_compare_at', array( __CLASS__, 'compare_at' ), 10, 2 );
	}

	/**
	 * The per-unit amount struck through on a mix match's cart row.
	 *
	 * A bundle answers this with its own `regular_price`; a mix match cannot. `Wow_Mix_Match_Price_Sync`
	 * sets that to the cheapest qualifying mix, which is the range floor and not the mix in this row,
	 * so the figure is re-totalled from the stamped selection instead.
	 *
	 * @param float $compare_at Amount the bundle default arrived at.
	 * @param array $cart_item  Cart item.
	 * @return float
	 */
	public static function compare_at( $compare_at, $cart_item ) {

		$product = is_array( $cart_item ) ? ( $cart_item['data'] ?? null ) : null;

		if ( ! $product instanceof \WC_Product || ! $product->is_type( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE ) ) {
			return $compare_at;
		}

		return Wow_Mix_Match_Cart::get_regular_total(
			(int) $product->get_id(),
			(array) ( $cart_item[ Wow_Mix_Match_Cart::SELECTION_KEY ] ?? array() )
		);
	}
}
