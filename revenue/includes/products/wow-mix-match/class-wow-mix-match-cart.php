<?php
/**
 * Wow Mix Match cart model.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Products\Wow_Mix_Match;

use Revenue\Includes\Products\Product_Type_Registrar;
use Revenue\Includes\Products\Wow_Bundle\Wow_Bundle_Cart;
use Revenue\Includes\Products\Wow_Bundle\Wow_Bundle_Cart_Display;
use Revenue\Includes\Templates\Template_Data\Mix_Match_Product_Template_Data;

defined( 'ABSPATH' ) || exit;

/**
 * A Wow Mix Match in the cart: one parent row plus one zero-priced child row per chosen item.
 *
 * Same model as Wow_Bundle_Cart: the parent carries the whole price, children are forced to zero.
 * Constants alias the bundle's so shared integrity hooks (registered by `Product_Types_Bootstrap`)
 * already cover these rows; only `cascade_children()` is type-gated here.
 *
 * @see docs/campaigns/mix-match-product/README.md
 */
class Wow_Mix_Match_Cart {

	/**
	 * Parent row key listing its children's cart keys.
	 *
	 * @var string
	 */
	const CHILDREN_KEY = Wow_Bundle_Cart::CHILDREN_KEY;

	/**
	 * Child row key pointing back at its parent's cart key.
	 *
	 * @var string
	 */
	const PARENT_KEY = Wow_Bundle_Cart::PARENT_KEY;

	/**
	 * Per-parent quantity of a child line, so quantity cascades survive a parent quantity change.
	 *
	 * @var string
	 */
	const ITEM_QTY_KEY = Wow_Bundle_Cart::ITEM_QTY_KEY;

	/**
	 * Child role, used by the display layer to label gift and upsell rows differently.
	 *
	 * @var string
	 */
	const ITEM_TYPE_KEY = Wow_Bundle_Cart::ITEM_TYPE_KEY;

	/**
	 * The shopper's chosen products and quantities, stamped on the parent row.
	 *
	 * @var string
	 */
	const SELECTION_KEY = Wow_Bundle_Cart::SELECTION_KEY;

	/**
	 * Per-section item counts; `collapse_selection()` drops sections but `per_section` gifts need them.
	 *
	 * @var string
	 */
	const SECTION_QTY_KEY = 'revx_mix_match_section_quantities';

	/** Server-priced amounts before the selection is collapsed across sections. */
	const SECTION_AMOUNT_KEY = 'revx_mix_match_section_amounts';

	/**
	 * Cart item data key carrying the variation the shopper picked on each gift row.
	 *
	 * @var string
	 */
	const GIFT_CHOICE_KEY = 'revx_mix_match_gift_choices';

	/**
	 * The role every mix match child carries.
	 *
	 * @var string
	 */
	const ITEM_TYPE = 'mix_match_item';

	/**
	 * Order-again cart item data key marking a past mix match line, `parent` or `child`.
	 *
	 * Order again rebuilds the cart without `add_to_cart()`, so the mix cannot be rebuilt from it.
	 *
	 * @var string
	 */
	const ORDER_AGAIN_KEY = 'revx_mix_match_order_again';

	/**
	 * Re-entrancy guard: each child `add_to_cart()` re-raises `woocommerce_add_to_cart`.
	 *
	 * @var bool
	 */
	private static $cascading = false;

	/**
	 * Register the hooks (`cascade_children()` at priority 9 to match the bundle).
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'woocommerce_add_cart_item_data', array( __CLASS__, 'stamp_parent_cart_item_data' ), 10, 2 );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validate_add_to_cart' ), 10, 6 );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'cascade_children' ), 9, 6 );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'count_campaign_add' ), 100 );
		add_filter( 'woocommerce_order_again_cart_item_data', array( __CLASS__, 'mark_order_again_item' ), 10, 2 );
		add_filter( 'wc_ppcp_is_product_section_disabled', array( __CLASS__, 'disable_paypal_product_buttons' ), 10, 2 );
	}

	/**
	 * Stamp the campaign attribution onto the parent row.
	 *
	 * @param array $cart_item_data Cart item data.
	 * @param int   $product_id     Product being added.
	 * @return array
	 */
	public static function stamp_parent_cart_item_data( $cart_item_data, $product_id ) {

		$product = wc_get_product( $product_id );

		if ( ! $product instanceof \WC_Product || ! $product->is_type( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE ) ) {
			return $cart_item_data;
		}

		$view_model  = Mix_Match_Product_Template_Data::build_for_product( (int) $product->get_id() );
		$campaign_id = is_array( $view_model ) ? (int) ( $view_model['campaign_id'] ?? 0 ) : 0;

		if ( $campaign_id ) {
			$cart_item_data['revx_campaign_id']   = $campaign_id;
			$cart_item_data['revx_campaign_type'] = 'mix_match_product';

			$cart_item_data = (array) apply_filters(
				'revenue_wow_mix_match_parent_cart_item_data',
				$cart_item_data,
				$view_model
			);
		}

		return $cart_item_data;
	}

	/**
	 * Resolve a stamped selection into addable child lines.
	 *
	 * Untrusted: keys are looked up in the campaign's current pool, so a tampered session cannot add an unoffered product.
	 *
	 * @param int                      $product_id Wow Mix Match product ID.
	 * @param array<string, int|array> $selection  Stamped selection, item key => quantity or entry.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_mix_match_lines( $product_id, $selection = array() ) {

		if ( empty( $selection ) || ! is_array( $selection ) ) {
			return array();
		}

		$view_model = Mix_Match_Product_Template_Data::build_for_product( (int) $product_id );

		if ( ! is_array( $view_model ) ) {
			return array();
		}

		$pool  = self::build_pool( $view_model );
		$lines = array();

		foreach ( $selection as $key => $entry ) {

			$chosen   = self::normalize_selection_entry( $entry );
			$item     = $pool[ self::pool_key( (string) $key ) ] ?? null;
			$quantity = (int) $chosen['quantity'];

			if ( ! is_array( $item ) || $quantity < 1 ) {
				continue;
			}

			$line = self::build_line( self::apply_chosen_variation( $item, $chosen ), $quantity );

			if ( $line ) {
				$lines[] = $line;
			}
		}

		return $lines;
	}

	/**
	 * The candidate pool a stamped selection resolves against.
	 *
	 * Flat pool plus section lists (the flat `items` can be a subset); the flat entry wins a collision.
	 *
	 * @param array $view_model Mix match view model.
	 * @return array<string, array<string, mixed>>
	 */
	public static function build_pool( array $view_model ): array {

		$pool = array();

		foreach ( (array) ( $view_model['items'] ?? array() ) as $item ) {
			if ( is_array( $item ) ) {
				$pool[ Wow_Mix_Match_Frontend::item_key( $item ) ] = $item;
			}
		}

		foreach ( (array) ( $view_model['sections'] ?? array() ) as $section ) {
			foreach ( (array) ( $section['products'] ?? array() ) as $item ) {

				if ( ! is_array( $item ) ) {
					continue;
				}

				$key = Wow_Mix_Match_Frontend::item_key( $item );

				if ( ! isset( $pool[ $key ] ) ) {
					$pool[ $key ] = $item;
				}
			}
		}

		return $pool;
	}

	/**
	 * What the stamped selection would have cost undiscounted.
	 *
	 * Re-totalled because the product's `regular_price` is the cheapest qualifying mix, not this one.
	 *
	 * @param int                      $product_id Wow Mix Match product ID.
	 * @param array<string, int|array> $selection  Stamped selection.
	 * @return float
	 */
	public static function get_regular_total( $product_id, $selection = array() ): float {

		if ( empty( $selection ) || ! is_array( $selection ) ) {
			return 0.0;
		}

		$view_model = Mix_Match_Product_Template_Data::build_for_product( (int) $product_id );

		if ( ! is_array( $view_model ) ) {
			return 0.0;
		}

		$pool  = self::build_pool( $view_model );
		$total = 0.0;

		foreach ( $selection as $key => $entry ) {

			$chosen = self::normalize_selection_entry( $entry );
			$item   = $pool[ self::pool_key( (string) $key ) ] ?? null;

			if ( ! is_array( $item ) || $chosen['quantity'] < 1 ) {
				continue;
			}

			$item   = self::apply_chosen_variation( $item, $chosen );
			$total += (float) ( $item['unit_regular'] ?? 0 ) * $chosen['quantity'];
		}

		return $total;
	}

	/**
	 * Resolve additional gift lines through registered extensions.
	 *
	 * @param int   $product_id         Wow Mix Match product ID.
	 * @param array $selection          Stamped selection.
	 * @param array $section_quantities Per-section item counts.
	 * @param array $gift_choices       Posted variation choices.
	 * @param array $section_amounts    Pre-discount spend per section.
	 * @return array
	 */
	public static function get_gift_lines( $product_id, $selection = array(), $section_quantities = array(), $gift_choices = array(), $section_amounts = array() ) {

		return (array) apply_filters(
			'revenue_wow_mix_match_gift_lines',
			array(),
			$product_id,
			$selection,
			$section_quantities,
			$gift_choices,
			$section_amounts
		);
	}


	/**
	 * The pool key a stamped selection key resolves against.
	 *
	 * A chosen row is stored as `<pool key>@<variation>`; the suffix is never trusted, only stripped.
	 *
	 * @param string $key Stamped selection key.
	 * @return string
	 */
	public static function pool_key( string $key ): string {

		$at = strpos( $key, '@' );

		return false === $at ? $key : substr( $key, 0, $at );
	}

	/**
	 * Read one stamped selection entry into a quantity and, if there is one, a chosen variation.
	 *
	 * A plain integer is a simple candidate; an array carries the variation and dropdown values (an "Any" axis needs them).
	 *
	 * @param mixed $entry Stamped entry.
	 * @return array{quantity: int, variation_id: int, attributes: array<string, string>}
	 */
	public static function normalize_selection_entry( $entry ): array {

		if ( ! is_array( $entry ) ) {
			return array(
				'quantity'     => max( 0, (int) $entry ),
				'variation_id' => 0,
				'attributes'   => array(),
			);
		}

		$attributes = array();

		foreach ( (array) ( $entry['attributes'] ?? array() ) as $slug => $value ) {
			$slug = sanitize_title( (string) $slug );

			if ( '' !== $slug && '' !== (string) $value ) {
				$attributes[ $slug ] = sanitize_text_field( (string) $value );
			}
		}

		return array(
			'quantity'     => max( 0, (int) ( $entry['quantity'] ?? 0 ) ),
			'variation_id' => max( 0, (int) ( $entry['variation_id'] ?? 0 ) ),
			'attributes'   => $attributes,
		);
	}

	/**
	 * Settle a pool candidate onto the variation the customer chose.
	 *
	 * Honoured only if still in the candidate's selector variations, so a hand-edited form cannot
	 * reach an unoffered variation; a stale choice falls back to the default.
	 *
	 * @param array $item   Pool candidate, from the view model.
	 * @param array $chosen Normalized entry, from `normalize_selection_entry()`.
	 * @return array
	 */
	public static function apply_chosen_variation( array $item, array $chosen ): array {

		$variation_id = (int) ( $chosen['variation_id'] ?? 0 );

		if ( ! $variation_id ) {
			return $item;
		}

		$selector = is_array( $item['variation_selector'] ?? null ) ? $item['variation_selector'] : array();
		$matched  = null;

		foreach ( (array) ( $selector['variations'] ?? array() ) as $variation ) {
			if ( is_array( $variation ) && (int) ( $variation['id'] ?? 0 ) === $variation_id ) {
				$matched = $variation;
				break;
			}
		}

		if ( null === $matched ) {
			return $item;
		}

		$item['variation_id'] = $variation_id;
		$item['unit_regular'] = (float) ( $matched['unit_regular'] ?? $item['unit_regular'] ?? 0 );
		$item['unit_offered'] = (float) ( $matched['unit_offered'] ?? $item['unit_offered'] ?? 0 );

		$selector['default_id'] = $variation_id;

		// Customer's own values: an "Any" axis stores nothing on the variation.
		$attributes = (array) ( $chosen['attributes'] ?? array() );

		foreach ( (array) ( $selector['attributes'] ?? array() ) as $index => $axis ) {

			$slug = is_array( $axis ) ? (string) ( $axis['slug'] ?? '' ) : '';

			if ( '' !== $slug && '' !== (string) ( $attributes[ $slug ] ?? '' ) ) {
				$selector['attributes'][ $index ]['value'] = (string) $attributes[ $slug ];
			}
		}

		$item['variation_selector'] = $selector;

		return $item;
	}

	/**
	 * The variation a pool candidate resolves to, or 0 when it is not a variable candidate.
	 *
	 * The row's `variation_id` is only the merchant's pin; pricing uses the selector's `default_id`,
	 * so the cart must too or variable candidates become uncartable while the parent still charges.
	 *
	 * @param array $item Pool candidate, from the view model.
	 * @return int
	 */
	public static function resolve_variation_id( array $item ): int {

		$pinned = (int) ( $item['variation_id'] ?? 0 );

		if ( $pinned ) {
			return $pinned;
		}

		$selector = is_array( $item['variation_selector'] ?? null ) ? $item['variation_selector'] : array();

		return empty( $selector['variations'] ) ? 0 : (int) ( $selector['default_id'] ?? 0 );
	}

	/**
	 * Can this pool candidate become a cart row at all?
	 *
	 * False for a variable candidate with no variation; a quietly dropped row would be an overcharge.
	 *
	 * @param array $item Pool candidate, from the view model.
	 * @return bool
	 */
	public static function is_addable( array $item ): bool {

		$variation_id = self::resolve_variation_id( $item );

		if ( $variation_id ) {
			return null !== self::resolve_variation_attributes( $item, $variation_id );
		}

		$product = wc_get_product( (int) ( $item['product_id'] ?? 0 ) );

		return $product instanceof \WC_Product && ! $product instanceof \WC_Product_Variable;
	}

	/**
	 * The attribute set a variation has to be added with, or null when an axis is still open.
	 *
	 * An `any` axis is filled from the selector when it has a single option; otherwise null, so
	 * `is_addable()` refuses at validation instead of the row failing while the parent charges.
	 *
	 * @param array $item         Pool candidate, from the view model.
	 * @param int   $variation_id Resolved variation.
	 * @return array<string, string>|null
	 */
	private static function resolve_variation_attributes( array $item, int $variation_id ) {

		$attributes = (array) wc_get_product_variation_attributes( $variation_id );
		$selector   = is_array( $item['variation_selector'] ?? null ) ? $item['variation_selector'] : array();
		$settled    = array();

		foreach ( (array) ( $selector['attributes'] ?? array() ) as $axis ) {
			if ( is_array( $axis ) && '' !== (string) ( $axis['value'] ?? '' ) ) {
				$settled[ (string) ( $axis['name'] ?? '' ) ] = (string) $axis['value'];
			}
		}

		foreach ( $attributes as $name => $value ) {

			if ( '' !== (string) $value ) {
				continue;
			}

			if ( '' === (string) ( $settled[ $name ] ?? '' ) ) {
				return null;
			}

			$attributes[ $name ] = $settled[ $name ];
		}

		return $attributes;
	}

	/**
	 * Assemble one addable cart line from a pool candidate.
	 *
	 * Null when the candidate resolves to no purchasable line.
	 *
	 * @param array $item     Pool candidate, from the view model.
	 * @param int   $quantity Units per mix.
	 * @return array<string, mixed>|null
	 */
	public static function build_line( array $item, int $quantity ) {

		$product_id   = (int) ( $item['product_id'] ?? 0 );
		$variation_id = self::resolve_variation_id( $item );
		$product      = wc_get_product( $variation_id ? $variation_id : $product_id );

		if ( ! $product instanceof \WC_Product || $product instanceof \WC_Product_Variable ) {
			return null;
		}

		$variation = $variation_id ? self::resolve_variation_attributes( $item, $variation_id ) : array();

		if ( null === $variation ) {
			return null;
		}

		return array(
			'product'      => $product,
			'product_id'   => $product_id ? $product_id : (int) $product->get_id(),
			'variation_id' => $variation_id,
			'variation'    => $variation,
			'quantity'     => max( 1, $quantity ),
			'item_type'    => self::ITEM_TYPE,
		);
	}

	/**
	 * Refuse a mix with no chosen items, or one whose chosen item cannot be supplied in the quantity asked for.
	 *
	 * Only the product page form stamps a selection, so a request with none (Store API, AJAX add to cart,
	 * express payment buttons) would sell an empty mix at full price. A past order's mix match lines are
	 * refused on order again, see `mark_order_again_item()`. Otherwise children fail in `cascade_children()`
	 * after the parent was added at full price. Gifts are not validated: an unsupplied gift costs the customer nothing.
	 *
	 * @param bool  $passed         Whether validation has passed so far.
	 * @param int   $product_id     Product being added.
	 * @param int   $quantity       Quantity being added.
	 * @param int   $variation_id   Variation ID.
	 * @param array $variation      Variation attributes.
	 * @param array $cart_item_data Cart item data, carrying the stamped selection.
	 * @return bool
	 */
	public static function validate_add_to_cart( $passed, $product_id, $quantity, $variation_id = 0, $variation = array(), $cart_item_data = array() ) {

		if ( ! $passed ) {
			return $passed;
		}

		$order_again = is_array( $cart_item_data ) ? (string) ( $cart_item_data[ self::ORDER_AGAIN_KEY ] ?? '' ) : '';

		// A chosen item of a past mix: re-added alone it would be charged at full price.
		if ( 'child' === $order_again ) {
			return false;
		}

		$product = wc_get_product( $product_id );

		if ( ! $product instanceof \WC_Product || ! $product->is_type( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE ) ) {
			return $passed;
		}

		$lines = 'parent' === $order_again ? array() : self::get_mix_match_lines(
			(int) $product->get_id(),
			(array) ( $cart_item_data[ self::SELECTION_KEY ] ?? array() )
		);

		if ( empty( $lines ) ) {
			self::add_choose_items_notice( $product );

			return false;
		}

		$parent_quantity = max( 1, (int) $quantity );
		$needed          = array();

		// Aggregated: one product picked flat and under a section would pass line by line while the mix oversells.
		foreach ( $lines as $line ) {

			$child = $line['product'];
			$key   = (int) $child->get_id();

			$needed[ $key ]['product']   = $child;
			$needed[ $key ]['quantity']  = (int) ( $needed[ $key ]['quantity'] ?? 0 );
			$needed[ $key ]['quantity'] += self::child_quantity( $child, (int) $line['quantity'], $parent_quantity );
		}

		$in_cart = WC()->cart ? WC()->cart->get_cart_item_quantities() : array();

		foreach ( $needed as $entry ) {

			$child    = $entry['product'];
			$required = (int) $entry['quantity'];

			// Count what the cart already holds of this stock pool, like core's add_to_cart().
			if ( $child->managing_stock() ) {
				$required += (int) ( $in_cart[ $child->get_stock_managed_by_id() ] ?? 0 );
			}

			if ( ! self::is_trashed( $child ) && $child->is_purchasable() && $child->is_in_stock() && $child->has_enough_stock( $required ) ) {
				continue;
			}

			wc_add_notice(
				sprintf(
					/* translators: 1: mix match product name, 2: chosen product name. */
					__( '&quot;%1$s&quot; cannot be added to your cart because &quot;%2$s&quot; is unavailable in the quantity you chose.', 'revenue' ),
					$product->get_name(),
					$child->get_name()
				),
				'error'
			);

			return false;
		}

		return $passed;
	}

	/**
	 * Whether a product, or a variation's parent, is in the trash.
	 *
	 * Duplicated from `Wow_Bundle_Cart::is_trashed()`, which is private.
	 *
	 * @param \WC_Product $product Product to check.
	 * @return bool
	 */
	private static function is_trashed( \WC_Product $product ): bool {
		if ( 'trash' === $product->get_status() ) {
			return true;
		}

		return $product->is_type( 'variation' ) && 'trash' === get_post_status( $product->get_parent_id() );
	}

	/**
	 * Add one zero-priced child row per chosen item, and link the two directions.
	 *
	 * The `CHILDREN_KEY` guard stops a merged re-add from duplicating children. A paid child that fails rolls back the whole mix.
	 *
	 * @param string $cart_item_key  Cart item key of the row just added.
	 * @param int    $product_id     Product ID.
	 * @param int    $quantity       Quantity added.
	 * @param int    $variation_id   Variation ID.
	 * @param array  $variation      Variation attributes.
	 * @param array  $cart_item_data Cart item data.
	 * @return void
	 */
	public static function cascade_children( $cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature fixed by the WooCommerce hook

		if ( self::$cascading ) {
			return;
		}

		$cart = self::cart();

		if ( ! $cart || ! isset( $cart->cart_contents[ $cart_item_key ] ) ) {
			return;
		}

		$parent  = $cart->cart_contents[ $cart_item_key ];
		$product = $parent['data'] ?? null;

		if ( ! $product instanceof \WC_Product || ! $product->is_type( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE ) ) {
			return;
		}

		if ( ! empty( $parent[ self::CHILDREN_KEY ] ) ) {
			return;
		}

		$selection = (array) ( $parent[ self::SELECTION_KEY ] ?? array() );
		$lines     = self::get_mix_match_lines( (int) $product->get_id(), $selection );

		// Callers of `add_to_cart()` that skip the validation filter (express payment buttons) send no selection.
		if ( empty( $lines ) ) {
			self::withdraw_empty_mix( $cart, $cart_item_key, $quantity, $product );

			return;
		}

		$lines = array_merge(
			$lines,
			self::get_gift_lines(
				(int) $product->get_id(),
				$selection,
				(array) ( $parent[ self::SECTION_QTY_KEY ] ?? array() ),
				(array) ( $parent[ self::GIFT_CHOICE_KEY ] ?? array() ),
				(array) ( $parent[ self::SECTION_AMOUNT_KEY ] ?? array() )
			)
		);

		$parent_quantity = max( 1, (int) ( $parent['quantity'] ?? 1 ) );
		$campaign_id     = (int) ( $parent['revx_campaign_id'] ?? 0 );
		$child_keys      = array();

		$failed          = false;
		self::$cascading = true;

		try {
			foreach ( $lines as $line ) {

				$child_data = array(
					self::PARENT_KEY     => $cart_item_key,
					self::ITEM_QTY_KEY   => (int) $line['quantity'],
					self::ITEM_TYPE_KEY  => (string) $line['item_type'],
					'revx_campaign_id'   => $campaign_id,
					'revx_campaign_type' => 'mix_match_product',
				);

				$child_data = (array) apply_filters(
					'revenue_wow_mix_match_child_cart_item_data',
					$child_data,
					$line,
					$parent
				);

				$child_key = $cart->add_to_cart(
					$line['product_id'],
					self::child_quantity( $line['product'], (int) $line['quantity'], $parent_quantity ),
					$line['variation_id'],
					$line['variation'],
					$child_data
				);

				if ( ! $child_key ) {
					if ( self::ITEM_TYPE === $line['item_type'] ) {
						$failed = true;
						break;
					}

					// A failed gift is zero-priced, so it is tolerated.
					continue;
				}

				if ( ! in_array( $child_key, $child_keys, true ) ) {
					$child_keys[] = $child_key;
				}
			}

			if ( $failed ) {
				foreach ( $child_keys as $added_key ) {
					$cart->remove_cart_item( $added_key );
					unset( $cart->removed_cart_contents[ $added_key ] );
				}

				$cart->remove_cart_item( $cart_item_key );
				unset( $cart->removed_cart_contents[ $cart_item_key ] );

				wc_add_notice(
					sprintf(
						/* translators: %s: mix match product name. */
						__( '&quot;%s&quot; cannot be added to your cart because one of its products is unavailable.', 'revenue' ),
						$product->get_name()
					),
					'error'
				);

				return;
			}
		} finally {
			self::$cascading = false;
		}

		// Written after the loop: `add_to_cart()` re-assigns `cart_contents` wholesale, so an earlier write may not survive.
		$cart->cart_contents[ $cart_item_key ][ self::CHILDREN_KEY ] = $child_keys;
	}

	/**
	 * Count one campaign Add to Cart per mix match parent that survived cascade_children().
	 *
	 * @param string $cart_item_key Cart item key of the row just added.
	 * @return void
	 */
	public static function count_campaign_add( $cart_item_key ) {
		$cart   = self::cart();
		$parent = $cart ? ( $cart->cart_contents[ $cart_item_key ] ?? null ) : null;

		if ( ! is_array( $parent ) || ! empty( $parent[ self::PARENT_KEY ] ) || empty( $parent['revx_campaign_id'] ) ) {
			return;
		}

		$product = $parent['data'] ?? null;

		if ( $product instanceof \WC_Product && $product->is_type( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE ) ) {
			revenue()->increment_campaign_add_to_cart_count( (int) $parent['revx_campaign_id'] );
		}
	}

	/**
	 * Take back a mix match that reached the cart with no chosen items.
	 *
	 * Only the quantity this request added is taken back, so a row that was already in the cart keeps its quantity.
	 *
	 * @param \WC_Cart    $cart          Cart.
	 * @param string      $cart_item_key Cart item key of the row just added.
	 * @param int|float   $quantity      Quantity this request added.
	 * @param \WC_Product $product       Wow Mix Match product.
	 * @return void
	 */
	private static function withdraw_empty_mix( \WC_Cart $cart, string $cart_item_key, $quantity, \WC_Product $product ) {

		$remaining = wc_stock_amount( $cart->cart_contents[ $cart_item_key ]['quantity'] ?? 0 ) - wc_stock_amount( $quantity );

		if ( $remaining > 0 ) {
			$cart->cart_contents[ $cart_item_key ]['quantity'] = $remaining;
		} else {
			$cart->remove_cart_item( $cart_item_key );
			unset( $cart->removed_cart_contents[ $cart_item_key ] );
		}

		self::add_choose_items_notice( $product );
	}

	/**
	 * Ask the shopper to choose their items on the product page, worded like core's variable product notice.
	 *
	 * @param \WC_Product $product Wow Mix Match product.
	 * @return void
	 */
	private static function add_choose_items_notice( \WC_Product $product ) {

		wc_add_notice(
			sprintf(
				/* translators: 1: mix match product URL, 2: mix match product name. */
				__( 'Please choose your items by visiting <a href="%1$s" title="%2$s">%2$s</a>.', 'revenue' ),
				esc_url( $product->get_permalink() ),
				esc_html( $product->get_name() )
			),
			'error'
		);
	}

	/**
	 * Mark a past order's mix match lines so order again refuses them.
	 *
	 * Order again writes the cart directly, without `add_to_cart()`, and the order keeps no selection. The
	 * parent would come back empty at full price and each chosen item as a full-price product of its own,
	 * so `validate_add_to_cart()` refuses both and asks the shopper to choose the items again.
	 *
	 * @param array          $cart_item_data Cart item data.
	 * @param \WC_Order_Item $order_item     Order line item.
	 * @return array
	 */
	public static function mark_order_again_item( $cart_item_data, $order_item ) {

		if ( ! $order_item instanceof \WC_Order_Item_Product ) {
			return $cart_item_data;
		}

		$product = $order_item->get_product();

		if ( $product instanceof \WC_Product && $product->is_type( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE ) ) {
			$cart_item_data                          = (array) $cart_item_data;
			$cart_item_data[ self::ORDER_AGAIN_KEY ] = 'parent';

			return $cart_item_data;
		}

		$container = Wow_Bundle_Cart_Display::get_order_item_container( $order_item, $order_item->get_order() );
		$parent    = $container instanceof \WC_Order_Item_Product ? $container->get_product() : null;

		if ( $parent instanceof \WC_Product && $parent->is_type( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE ) ) {
			$cart_item_data                          = (array) $cart_item_data;
			$cart_item_data[ self::ORDER_AGAIN_KEY ] = 'child';
		}

		return $cart_item_data;
	}

	/**
	 * Hide PayPal for WooCommerce (Payment Plugins) buttons on a Wow Mix Match product page.
	 *
	 * Those buttons add the product without the chosen items, so they cannot buy a mix.
	 * Cart and checkout buttons are unaffected: they pay for a cart the product page already built.
	 *
	 * @param bool                          $disabled Whether the product page buttons are disabled.
	 * @param int|string|\WC_Product|object $product  Product, or its ID.
	 * @return bool
	 */
	public static function disable_paypal_product_buttons( $disabled, $product ) {

		if ( $disabled || ! function_exists( 'wc_get_product' ) ) {
			return $disabled;
		}

		$product = wc_get_product( $product );

		return $product instanceof \WC_Product && $product->is_type( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE );
	}

	/**
	 * How many units of a chosen item belong in the cart.
	 *
	 * `parent_qty x per_mix_qty`, `sold_individually` pinned to 1. Must agree with `Wow_Bundle_Cart::child_quantity()`.
	 *
	 * @param \WC_Product $product         Chosen product.
	 * @param int         $per_mix         Units per mix.
	 * @param int         $parent_quantity Parent row quantity.
	 * @return int
	 */
	private static function child_quantity( \WC_Product $product, int $per_mix, int $parent_quantity ): int {

		if ( $product->is_sold_individually() ) {
			return 1;
		}

		return max( 1, $per_mix ) * max( 1, $parent_quantity );
	}

	/**
	 * Is this cart item a mix match's constituent row?
	 *
	 * Delegates to the bundle's check (shared keys).
	 *
	 * @param mixed $cart_item Cart item.
	 * @return bool
	 */
	public static function is_child( $cart_item ): bool {
		return Wow_Bundle_Cart::is_child( $cart_item );
	}

	/**
	 * Is this cart item a mix match's parent row?
	 *
	 * @param mixed $cart_item Cart item.
	 * @return bool
	 */
	public static function is_parent( $cart_item ): bool {
		return Wow_Bundle_Cart::is_parent( $cart_item );
	}

	/**
	 * The container cart item for a child row, or null.
	 *
	 * @param mixed $cart_item Cart item.
	 * @return array|null
	 */
	public static function get_container( $cart_item ) {
		return Wow_Bundle_Cart::get_container( $cart_item );
	}

	/**
	 * The cart, when there is one (REST, WP-CLI and cron can reach these hooks without one).
	 *
	 * @return \WC_Cart|null
	 */
	private static function cart() {

		if ( ! function_exists( 'WC' ) ) {
			return null;
		}

		$cart = WC()->cart;

		return $cart instanceof \WC_Cart ? $cart : null;
	}
}
