<?php
/**
 * Wow Bundle cart mechanics.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Products\Wow_Bundle;

use Revenue\Includes\Extensions\Extra_Product_Types\Extras;
use Revenue\Includes\Integrations\Currency\Currency_Switcher_Manager;
use Revenue\Includes\Products\Product_Type_Registrar;
use Revenue\Includes\Templates\Template_Data\Bundle_Product_Template_Data;
use Revenue\Includes\Utils\Campaign_Pricing_Util;
use Revenue\Includes\Utils\Variation_Selector_Builder;

defined( 'ABSPATH' ) || exit;

/**
 * Turns one Wow Bundle cart row into a parent row plus one zero-priced child row per constituent.
 *
 * Money comes from the parent's rolled-up price (D-002); children are real cart items so stock and
 * reporting see individual SKUs (D-016). Parent and children link both ways, so no cart scan is needed.
 * Optional upsells are the only priced children. Not covered: Blocks / Store API.
 *
 * @see docs/decisions.md D-016.
 * @see docs/campaigns/bundle-product/README.md Phase 6.
 */
class Wow_Bundle_Cart {

	/**
	 * Parent cart-item key: the ordered list of its children's cart keys.
	 */
	const CHILDREN_KEY = 'revx_bundle_children';

	/**
	 * Child cart-item key: the parent's cart key.
	 */
	const PARENT_KEY = 'revx_bundled_by';

	/**
	 * Child cart-item key: how many of this constituent one bundle contains.
	 */
	const ITEM_QTY_KEY = 'revx_bundle_item_qty';

	/**
	 * Child cart-item key: `bundle_item`, `free_gift` or `upsell`.
	 */
	const ITEM_TYPE_KEY = 'revx_bundle_item_type';

	/**
	 * Child cart-item key: the raw per-unit price an upsell row is charged at.
	 *
	 * Cart item data, so it survives a session reload and keeps differently-priced upsells apart.
	 */
	const UNIT_PRICE_KEY = 'revx_bundle_unit_price';

	/**
	 * Child cart-item key: the raw per-unit compare-at price an upsell row was discounted from.
	 */
	const UNIT_REGULAR_KEY = 'revx_bundle_unit_regular';

	/**
	 * Parent cart-item key: the customer's per-unit variation choices.
	 *
	 * Shape: `{ scope: { row_index: { unit_index: { variation_id, attributes } } } }`, `scope` is `item` or `extra`.
	 * Cart item data so differently configured bundles get separate rows (one price per row).
	 */
	const SELECTION_KEY = 'revx_bundle_selection';

	/**
	 * Configurations the current add-to-cart request is about to add.
	 *
	 * The validation filter only gets an ID and quantity, so the handler sets this around it.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private static $pending_configurations = null;

	/**
	 * Re-entrancy guard: each cascade drives the cart API, which re-fires the action that started it.
	 *
	 * @var bool
	 */
	private static $cascading = false;

	/**
	 * Prices the rollup persisted, per parent row. `woocommerce_before_calculate_totals` fires repeatedly,
	 * so deltas apply to these, not to the previous pass.
	 *
	 * @var array<string, array<string, string>>
	 */
	private static $selection_price_base = array();

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validate_add_to_cart' ), 10, 3 );
		add_filter( 'woocommerce_add_cart_item_data', array( __CLASS__, 'stamp_parent_cart_item_data' ), 10, 2 );

		// Priority 9: a third party on `woocommerce_add_to_cart` sees a complete bundle (same as Product Bundles).
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'cascade_children' ), 9, 6 );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'count_campaign_add' ), 100 );

		add_filter( 'woocommerce_add_cart_item', array( __CLASS__, 'child_price' ), 10, 2 );
		add_filter( 'woocommerce_get_cart_item_from_session', array( __CLASS__, 'child_price_from_session' ), 10, 3 );

		// D-016 invariant asserted late: `restore_cart_item()` and `woocommerce_cart_item_product` filters can
		// bypass the two filters above. Priority 1000 runs after `Cart_Campaign_Runtime`'s pricing.
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'enforce_child_prices' ), 1000 );

		// Same priority, registered after: parent price settles in the same pass as its children.
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'apply_selection_price' ), 1000 );

		add_action( 'woocommerce_cart_loaded_from_session', array( __CLASS__, 'prune_orphaned_children' ) );

		// Priority 1: the child quantities must follow before anything else reads the cart.
		add_action( 'woocommerce_after_cart_item_quantity_update', array( __CLASS__, 'sync_child_quantities' ), 1, 2 );

		add_action( 'woocommerce_remove_cart_item', array( __CLASS__, 'cascade_removal' ), 10, 2 );
		add_action( 'woocommerce_restore_cart_item', array( __CLASS__, 'cascade_restore' ), 10, 2 );
	}

	/**
	 * Resolve a Wow Bundle product into the concrete cart lines its children are built from.
	 *
	 * Reads the view model so the cart matches the rows the product page listed.
	 *
	 * @param int   $product_id Wow Bundle product ID.
	 * @param array $selection  Optional per-unit variation choices, see `SELECTION_KEY`.
	 * @return array<int, array<string, mixed>> Cart lines, or an empty array.
	 */
	public static function get_bundle_lines( $product_id, $selection = array() ) {

		$view_model = Bundle_Product_Template_Data::build_for_product( $product_id );

		if ( ! is_array( $view_model ) ) {
			return array();
		}

		$basis = Campaign_Pricing_Util::normalize_price_basis(
			(string) ( $view_model['pricing']['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE )
		);

		$selection = is_array( $selection ) ? $selection : array();
		$lines     = array();

		/**
		 * Filter the row scopes included in a Wow Bundle.
		 *
		 * @param array $item_types Cart item type keyed by selection scope.
		 * @param array $view_model Storefront view model.
		 */
		$item_types = apply_filters(
			'revenue_wow_bundle_cart_item_types',
			array( 'item' => 'bundle_item' ),
			$view_model
		);

		foreach ( $item_types as $scope => $item_type ) {

			$rows   = array_values( (array) ( $view_model[ 'item' === $scope ? 'items' : 'extras' ] ?? array() ) );
			$chosen = is_array( $selection[ $scope ] ?? null ) ? $selection[ $scope ] : array();

			foreach ( $rows as $index => $row ) {
				// Preserve the configured quantity before extensions prepare the row.
				$configured = max( 1, (int) ( $row['quantity'] ?? 1 ) );

				if ( Extras::is_optional( $item_type ) ) {
					/**
					 * Prepare an optional cart row, or return null to omit it.
					 *
					 * @param array $row       View-model row.
					 * @param int   $index     Row index.
					 * @param array $selection Customer selections.
					 */
					$row = apply_filters(
						'revenue_wow_bundle_optional_cart_row',
						$row,
						$index,
						$selection
					);

					if ( null === $row ) {
						continue;
					}
				}

				$row_lines = self::resolve_lines( $row, $basis, $item_type, (array) ( $chosen[ $index ] ?? array() ) );

				// A constituent with nothing left to sell (e.g. its variable parent is trashed) makes the
				// whole bundle unavailable, rather than letting it sell at full price without that item.
				if ( 'bundle_item' === $item_type && empty( $row_lines ) ) {
					return array();
				}

				if ( Extras::is_optional( $item_type ) ) {
					$row_lines = self::price_upsell_lines( $row_lines, (array) $row, $configured );
				}

				foreach ( $row_lines as $line ) {
					$lines[] = $line;
				}
			}
		}

		/**
		 * Filter the cart lines a Wow Bundle expands into.
		 *
		 * @param array $lines      Resolved cart lines.
		 * @param int   $product_id Wow Bundle product ID.
		 * @param array $view_model The storefront view model the lines were read from.
		 * @param array $selection  The customer's per-unit variation choices.
		 */
		return apply_filters( 'revenue_wow_bundle_cart_lines', $lines, $product_id, $view_model, $selection );
	}

	/**
	 * Resolve one view-model row into the cart lines it contributes.
	 *
	 * One line, except where units chose different variations.
	 *
	 * @param mixed  $row       View-model item row.
	 * @param string $basis     Campaign pricing basis.
	 * @param string $item_type `bundle_item`, `free_gift` or `upsell`.
	 * @param array  $chosen    Per-unit variation IDs for this row, keyed by unit index.
	 * @return array<int, array<string, mixed>>
	 */
	private static function resolve_lines( $row, $basis, $item_type, $chosen = array() ) {

		if ( ! is_array( $row ) || ! function_exists( 'wc_get_product' ) ) {
			return array();
		}

		$product_id   = absint( $row['product_id'] ?? 0 );
		$variation_id = absint( $row['variation_id'] ?? 0 );
		$quantity     = max( 1, (int) ( $row['quantity'] ?? 1 ) );
		$product      = wc_get_product( $variation_id ? $variation_id : $product_id );

		if ( ! $product instanceof \WC_Product ) {
			return array();
		}

		// A pinned variation takes the same path: an "Any size" axis still needs the customer's answer, or
		// core refuses the line with "Size is a required field".
		$variable = Variation_Selector_Builder::get_variable_product_context( $product )['variable_product'];

		if ( $variable instanceof \WC_Product_Variable ) {

			// The selector's own list is authoritative (allowed, purchasable, offered), so a hand-edited form
			// cannot add a variation the merchant excluded.
			$allowed = array_values(
				array_filter(
					array_map(
						static function ( $variation ) {
							return absint( $variation['id'] ?? 0 );
						},
						(array) ( $row['variation_selector']['variations'] ?? array() )
					)
				)
			);

			$groups = self::group_chosen_variations( $variable, $chosen, $quantity, $basis, $variation_id, $allowed );

			if ( empty( $groups ) ) {
				return array();
			}

			$lines = array();

			foreach ( $groups as $group ) {
				$variation = wc_get_product( (int) $group['variation_id'] );

				if ( ! $variation instanceof \WC_Product ) {
					continue;
				}

				$lines[] = self::build_line(
					$variation,
					(int) $variation->get_parent_id(),
					(int) $group['variation_id'],
					(int) $group['quantity'],
					$item_type,
					(array) $group['attributes']
				);
			}

			return $lines;
		}

		if ( ! $product_id ) {
			$product_id = (int) $product->get_id();
		}

		return array( self::build_line( $product, $product_id, $variation_id, $quantity, $item_type ) );
	}

	/**
	 * Count how many units of a variable constituent go to each variation.
	 *
	 * No valid choice falls back to the cheapest variation (what the rollup priced). Units merge only if
	 * variation and chosen attributes both match, so an "Any Size" variation stays honest.
	 *
	 * @param \WC_Product_Variable $variable Variable constituent.
	 * @param array                $chosen    Per-unit `{variation_id, attributes}`, keyed by unit index.
	 * @param int                  $quantity  Units per bundle.
	 * @param string               $basis     Campaign pricing basis.
	 * @param int                  $pinned_id Variation the campaign pinned, or 0 for a free choice.
	 * @return array<int, array{variation_id: int, attributes: array, quantity: int}>
	 */
	private static function group_chosen_variations( \WC_Product_Variable $variable, array $chosen, int $quantity, string $basis, int $pinned_id = 0, array $allowed = array() ): array {

		$children = array_map( 'intval', (array) $variable->get_children() );

		// Narrowed to the campaign's allow-list, so "belongs to this product" is not "was offered".
		$allowed = array_values( array_intersect( $children, array_map( 'intval', $allowed ) ) );

		if ( $allowed ) {
			$children = $allowed;
		}

		// A pinned variation is its own fallback, so a failed choice never swaps red for blue.
		if ( $pinned_id > 0 && in_array( $pinned_id, $children, true ) ) {
			$default_id = $pinned_id;
		} else {
			// Over `$children` (the allow-list if any): the page opened on the cheapest allowed variation,
			// so anything else charges one price and ships another.
			$default    = self::resolve_default_variation( $variable, $basis, $children );
			$default_id = $default instanceof \WC_Product ? (int) $default->get_id() : 0;
		}

		$groups = array();

		for ( $unit = 0; $unit < $quantity; $unit++ ) {

			$entry        = is_array( $chosen[ $unit ] ?? null ) ? $chosen[ $unit ] : array();
			$variation_id = absint( $entry['variation_id'] ?? 0 );
			$attributes   = (array) ( $entry['attributes'] ?? array() );

			// Re-checked against the parent's children: the selection comes from a form post.
			if ( ! $variation_id || ! in_array( $variation_id, $children, true ) ) {
				$variation_id = $default_id;
				$attributes   = array();
			}

			if ( ! $variation_id ) {
				continue;
			}

			$key = $variation_id . '|' . wp_json_encode( $attributes );

			if ( isset( $groups[ $key ] ) ) {
				++$groups[ $key ]['quantity'];
				continue;
			}

			$groups[ $key ] = array(
				'variation_id' => $variation_id,
				'attributes'   => $attributes,
				'quantity'     => 1,
			);
		}

		return array_values( $groups );
	}

	/**
	 * Assemble one addable cart line.
	 *
	 * @param \WC_Product $product      Product or variation to add.
	 * @param int         $product_id   Parent product ID.
	 * @param int         $variation_id Variation ID, or 0.
	 * @param int         $quantity     Units per bundle.
	 * @param string      $item_type    `bundle_item`, `free_gift` or `upsell`.
	 * @param array       $chosen       Attribute values the customer picked, keyed by attribute slug.
	 * @return array<string, mixed>
	 */
	private static function build_line( \WC_Product $product, int $product_id, int $variation_id, int $quantity, string $item_type, array $chosen = array() ): array {

		// Pass the variation's own attributes: an 'any' attribute would otherwise read as a missing required field.
		$variation = $variation_id ? (array) wc_get_product_variation_attributes( $variation_id ) : array();

		// Where the variation stores 'any', the customer's choice fills it (it ends up on the order and packing slip).
		foreach ( $chosen as $slug => $value ) {
			$key = 'attribute_' . sanitize_title( (string) $slug );

			if ( array_key_exists( $key, $variation ) && '' === (string) $variation[ $key ] ) {
				$variation[ $key ] = (string) $value;
			}
		}

		return array(
			'product'      => $product,
			'product_id'   => $product_id ? $product_id : (int) $product->get_id(),
			'variation_id' => $variation_id,
			'variation'    => $variation,
			'quantity'     => max( 1, $quantity ),
			'item_type'    => $item_type,
		);
	}

	/**
	 * Put the campaign's price on the cart lines one ticked upsell row expands into.
	 *
	 * The discount is applied to the row's whole regular total and shared across lines by value. Figures
	 * come from the view model, never the request.
	 *
	 * @param array $lines      Cart lines this row expanded into.
	 * @param array $extra      Extra row from the view model.
	 * @param int   $configured Units the campaign priced the row at; 0 to read it off the row.
	 * @return array<int, array<string, mixed>>
	 */
	private static function price_upsell_lines( array $lines, array $extra, int $configured = 0 ): array {

		/**
		 * Filter the prices of a resolved Wow Bundle extra row.
		 *
		 * @param array $lines      Resolved cart lines.
		 * @param array $extra      Extra row from the view model.
		 * @param int   $configured Units the campaign priced the row at.
		 */
		return apply_filters(
			'revenue_wow_bundle_upsell_cart_lines',
			$lines,
			$extra,
			$configured
		);
	}

	/**
	 * The variation a variable constituent contributes when none is pinned.
	 *
	 * The cheapest purchasable one, matching `Wow_Bundle_Price_Sync::resolve_unit_range()`'s `min` leg.
	 *
	 * @param \WC_Product_Variable $variable   Variable constituent.
	 * @param string               $basis      Campaign pricing basis.
	 * @param int[]                $candidates Variations to choose among; empty for every child.
	 * @return \WC_Product|null
	 */
	private static function resolve_default_variation( \WC_Product_Variable $variable, string $basis, array $candidates = array() ) {

		$cheapest = null;
		$lowest   = null;

		foreach ( ( $candidates ? $candidates : (array) $variable->get_children() ) as $child_id ) {
			$variation = wc_get_product( $child_id );

			if ( ! $variation instanceof \WC_Product || ! $variation->is_purchasable() ) {
				continue;
			}

			$price = Campaign_Pricing_Util::resolve_campaign_base_price( $variation, $basis );

			if ( null === $lowest || $price < $lowest ) {
				$lowest   = $price;
				$cheapest = $variation;
			}
		}

		return $cheapest;
	}

	/**
	 * Refuse the whole bundle when any constituent cannot be supplied.
	 *
	 * Otherwise a child can fail alone, leaving a priced bundle with a constituent missing.
	 *
	 * @param bool $passed     Whether validation has passed so far.
	 * @param int  $product_id Product being added.
	 * @param int  $quantity   Quantity being added.
	 * @return bool
	 */
	public static function validate_add_to_cart( $passed, $product_id, $quantity ) {

		if ( ! $passed ) {
			return $passed;
		}

		$product = wc_get_product( $product_id );

		if ( ! $product instanceof \WC_Product || ! $product->is_type( Product_Type_Registrar::PRODUCT_TYPE ) ) {
			return $passed;
		}

		// Aggregated across every configuration: separate bundles still draw on one stock pool.
		$needed = array();

		foreach ( self::configurations_for_validation( $quantity ) as $configuration ) {

			$lines = self::get_bundle_lines( (int) $product->get_id(), (array) ( $configuration['selection'] ?? array() ) );

			if ( empty( $lines ) ) {
				wc_add_notice(
					sprintf(
						/* translators: %s: bundle name. */
						__( '&quot;%s&quot; cannot be purchased right now because its contents are unavailable.', 'revenue' ),
						$product->get_name()
					),
					'error'
				);

				return false;
			}

			$bundle_quantity = max( 1, (int) ( $configuration['quantity'] ?? 1 ) );

			foreach ( $lines as $line ) {

				// `add_to_cart()` also refuses bad variation attributes, after the parent is already in the cart;
				// catch it here first.
				if ( ! self::variation_selection_is_valid( $line ) ) {
					wc_add_notice(
						sprintf(
							/* translators: 1: bundle name, 2: constituent product name. */
							__( '&quot;%1$s&quot; cannot be added to your cart because the selected options for &quot;%2$s&quot; are not valid.', 'revenue' ),
							$product->get_name(),
							$line['product']->get_name()
						),
						'error'
					);

					return false;
				}

				$key = (int) $line['product']->get_id();

				$needed[ $key ]['product']   = $line['product'];
				$needed[ $key ]['quantity']  = (int) ( $needed[ $key ]['quantity'] ?? 0 );
				$needed[ $key ]['quantity'] += self::child_quantity( $line['product'], (int) $line['quantity'], $bundle_quantity );
			}
		}

		foreach ( $needed as $entry ) {
			$child = $entry['product'];

			// `is_purchasable()` stays true for a trashed product when an admin views it, but `add_to_cart()`
			// refuses it, so the child add would fail after the parent is in.
			if ( ! self::is_trashed( $child ) && $child->is_purchasable() && $child->is_in_stock() && $child->has_enough_stock( (int) $entry['quantity'] ) ) {
				continue;
			}

			wc_add_notice(
				sprintf(
					/* translators: 1: bundle name, 2: constituent product name. */
					__( '&quot;%1$s&quot; cannot be added to your cart because &quot;%2$s&quot; is unavailable in the required quantity.', 'revenue' ),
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
	 * Would `WC()->cart->add_to_cart()` accept this line's variation attributes?
	 *
	 * Mirrors core's check so a bad choice is caught before the parent bundle is added.
	 *
	 * @param array $line One line from `get_bundle_lines()`.
	 * @return bool
	 */
	private static function variation_selection_is_valid( array $line ): bool {

		$variation_id = (int) ( $line['variation_id'] ?? 0 );

		if ( ! $variation_id ) {
			return true;
		}

		$variation = wc_get_product( $variation_id );

		if ( ! $variation instanceof \WC_Product_Variation ) {
			return false;
		}

		$parent = wc_get_product( $variation->get_parent_id() );

		if ( ! $parent instanceof \WC_Product ) {
			return false;
		}

		$posted       = (array) ( $line['variation'] ?? array() );
		$valid_values = wc_get_product_variation_attributes( $variation_id );

		foreach ( $parent->get_attributes() as $attribute ) {

			if ( ! $attribute['is_variation'] ) {
				continue;
			}

			$key         = 'attribute_' . sanitize_title( $attribute['name'] );
			$valid_value = (string) ( $valid_values[ $key ] ?? '' );
			$value       = isset( $posted[ $key ] ) ? (string) $posted[ $key ] : '';

			if ( $value === $valid_value ) {
				continue;
			}

			// A variation that stores 'any' for this axis accepts any of the attribute's own values.
			if ( '' === $valid_value && '' !== $value && in_array( $value, $attribute->get_slugs(), true ) ) {
				continue;
			}

			return false;
		}

		return true;
	}

	/**
	 * The configurations this validation pass should cover.
	 *
	 * @param int $quantity Quantity being added.
	 * @return array<int, array<string, mixed>>
	 */
	private static function configurations_for_validation( $quantity ): array {

		if ( is_array( self::$pending_configurations ) && ! empty( self::$pending_configurations ) ) {
			return self::$pending_configurations;
		}

		return array(
			array(
				'quantity'  => max( 1, (int) $quantity ),
				'selection' => array(),
			),
		);
	}

	/**
	 * Announce the configurations about to be added, so validation can see them.
	 *
	 * @param array $configurations Configurations, each `{ quantity, selection }`.
	 * @return void
	 */
	public static function set_pending_configurations( array $configurations ) {
		self::$pending_configurations = $configurations;
	}

	/**
	 * Forget the announced configurations.
	 *
	 * @return void
	 */
	public static function clear_pending_configurations() {
		self::$pending_configurations = null;
	}

	/**
	 * Stamp the campaign attribution onto the parent row.
	 *
	 * `Checkout_Campaign_Runtime` copies these keys to order line items for analytics.
	 *
	 * @param array $cart_item_data Cart item data.
	 * @param int   $product_id     Product being added.
	 * @return array
	 */
	public static function stamp_parent_cart_item_data( $cart_item_data, $product_id ) {

		$product = wc_get_product( $product_id );

		if ( ! $product instanceof \WC_Product || ! $product->is_type( Product_Type_Registrar::PRODUCT_TYPE ) ) {
			return $cart_item_data;
		}

		$view_model  = Bundle_Product_Template_Data::build_for_product( (int) $product->get_id() );
		$campaign_id = is_array( $view_model ) ? (int) ( $view_model['campaign_id'] ?? 0 ) : 0;

		if ( $campaign_id ) {
			$cart_item_data['revx_campaign_id']   = $campaign_id;
			$cart_item_data['revx_campaign_type'] = 'bundle_product';

			/**
			 * Filter the attributed bundle parent's cart data.
			 *
			 * @param array $cart_item_data Parent cart item data.
			 * @param array $view_model     Storefront view model.
			 */
			$cart_item_data = apply_filters(
				'revenue_wow_bundle_parent_cart_item_data',
				$cart_item_data,
				$view_model
			);
		}

		return $cart_item_data;
	}

	/**
	 * Add one zero-priced child row per constituent, and link the two directions.
	 *
	 * Re-adding the same bundle merges into the parent row; the `CHILDREN_KEY` guard avoids duplicate children.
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

		if ( ! $product instanceof \WC_Product || ! $product->is_type( Product_Type_Registrar::PRODUCT_TYPE ) ) {
			return;
		}

		if ( ! empty( $parent[ self::CHILDREN_KEY ] ) ) {
			return;
		}

		$lines = self::get_bundle_lines( (int) $product->get_id(), (array) ( $parent[ self::SELECTION_KEY ] ?? array() ) );

		if ( empty( $lines ) ) {
			return;
		}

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
					'revx_campaign_type' => 'bundle_product',
				);

				/**
				 * Filter the data attached to a resolved bundle child.
				 *
				 * @param array $child_data Child cart item data.
				 * @param array $line       Resolved cart line.
				 * @param array $parent     Parent cart item.
				 */
				$child_data = apply_filters(
					'revenue_wow_bundle_child_cart_item_data',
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
					$failed = true;
					break;
				}

				if ( ! in_array( $child_key, $child_keys, true ) ) {
					$child_keys[] = $child_key;
				}
			}

			// Safety net for a child core refuses after validation passed: never keep a fully
			// priced parent that is missing a required constituent.
			if ( $failed ) {
				foreach ( $child_keys as $child_key ) {
					$cart->remove_cart_item( $child_key );
					unset( $cart->removed_cart_contents[ $child_key ] );
				}

				// Also dropped from the undo list, so a restore can't bring back a parent with no children.
				$cart->remove_cart_item( $cart_item_key );
				unset( $cart->removed_cart_contents[ $cart_item_key ] );

				wc_add_notice(
					sprintf(
						/* translators: %s: bundle name. */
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
	 * Count one campaign Add to Cart per bundle parent that survived cascade_children().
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

		if ( $product instanceof \WC_Product && $product->is_type( Product_Type_Registrar::PRODUCT_TYPE ) ) {
			revenue()->increment_campaign_add_to_cart_count( (int) $parent['revx_campaign_id'] );
		}
	}

	/**
	 * Whether a product, or the parent of a variation, is in the trash.
	 *
	 * @param \WC_Product $product Constituent product.
	 * @return bool
	 */
	private static function is_trashed( \WC_Product $product ): bool {
		if ( 'trash' === $product->get_status() ) {
			return true;
		}

		return $product->is_type( 'variation' ) && 'trash' === get_post_status( $product->get_parent_id() );
	}

	/**
	 * How many units of a constituent belong in the cart.
	 *
	 * `parent_qty x per_bundle_qty`; a `sold_individually` constituent is pinned to 1.
	 *
	 * @param \WC_Product $product         Constituent product.
	 * @param int         $per_bundle      Units per bundle.
	 * @param int         $parent_quantity Parent row quantity.
	 * @return int
	 */
	private static function child_quantity( \WC_Product $product, int $per_bundle, int $parent_quantity ): int {

		if ( $product->is_sold_individually() ) {
			return 1;
		}

		return max( 1, $per_bundle ) * max( 1, $parent_quantity );
	}

	/**
	 * Settle a child row's price as it enters the cart.
	 *
	 * @param array  $cart_item Cart item.
	 * @param string $cart_key  Cart item key.
	 * @return array
	 */
	public static function child_price( $cart_item, $cart_key ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature fixed by the WooCommerce hook
		return self::apply_child_price( $cart_item );
	}

	/**
	 * Settle a child row's price when the cart is rebuilt from the session.
	 *
	 * @param array  $cart_item         Cart item.
	 * @param array  $cart_session_item Stored session item.
	 * @param string $cart_item_key     Cart item key.
	 * @return array
	 */
	public static function child_price_from_session( $cart_item, $cart_session_item, $cart_item_key ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature fixed by the WooCommerce hook

		// Carts from an older build or a merged saved cart can lack the link keys, and a child without
		// `revx_bundled_by` becomes an ordinary free product.
		/**
		 * Filter the bundle data keys restored from the cart session.
		 *
		 * @param array $keys Cart item data keys.
		 */
		$carried = apply_filters(
			'revenue_wow_bundle_session_keys',
			array(
				self::PARENT_KEY,
				self::ITEM_QTY_KEY,
				self::ITEM_TYPE_KEY,
				self::CHILDREN_KEY,
				self::SELECTION_KEY,
			)
		);

		foreach ( $carried as $key ) {
			if ( ! isset( $cart_item[ $key ] ) && isset( $cart_session_item[ $key ] ) ) {
				$cart_item[ $key ] = $cart_session_item[ $key ];
			}
		}

		return self::apply_child_price( $cart_item );
	}

	/**
	 * Re-assert every child row's price before totals are calculated.
	 *
	 * @param \WC_Cart|null $cart Cart object.
	 * @return void
	 */
	public static function enforce_child_prices( $cart = null ) {

		$cart = $cart instanceof \WC_Cart ? $cart : self::cart();

		if ( ! $cart ) {
			return;
		}

		foreach ( $cart->cart_contents as $cart_item_key => $cart_item ) {
			if ( self::is_child( $cart_item ) ) {
				$cart->cart_contents[ $cart_item_key ] = self::apply_child_price( $cart_item );
			}
		}
	}

	/**
	 * Charge a reconfigured bundle for what the customer actually chose.
	 *
	 * `_price` is the rollup's `min` leg (D-008), so an upgraded variation adds the difference. Applied as a
	 * delta to the persisted price so an untouched bundle cannot drift. Upsells are excluded.
	 *
	 * @param \WC_Cart|null $cart Cart object.
	 * @return void
	 */
	public static function apply_selection_price( $cart = null ) {

		$cart = $cart instanceof \WC_Cart ? $cart : self::cart();

		if ( ! $cart ) {
			return;
		}

		foreach ( $cart->cart_contents as $cart_key => $cart_item ) {

			$selection = $cart_item[ self::SELECTION_KEY ] ?? array();

			if ( ! is_array( $selection ) || empty( $selection ) ) {
				continue;
			}

			$product = $cart_item['data'] ?? null;

			if ( ! $product instanceof \WC_Product || ! $product->is_type( Product_Type_Registrar::PRODUCT_TYPE ) ) {
				continue;
			}

			$view_model = Bundle_Product_Template_Data::build_for_product( (int) $product->get_id() );

			if ( ! is_array( $view_model ) ) {
				continue;
			}

			// Captured on the first pass, before the price moves; see `$selection_price_base`.
			if ( ! isset( self::$selection_price_base[ $cart_key ] ) ) {
				// Edit context with a switcher: filtered getters return a converted price that set_price() converts again.
				$context = Currency_Switcher_Manager::get_active_switcher() ? 'edit' : 'view';

				self::$selection_price_base[ $cart_key ] = array(
					'regular' => (string) $product->get_regular_price( $context ),
					'price'   => (string) $product->get_price( $context ),
					'sale'    => (string) $product->get_sale_price( $context ),
				);
			}

			$base  = self::$selection_price_base[ $cart_key ];
			$delta = Bundle_Product_Template_Data::compute_selection_delta( $view_model, $selection );

			// The view model prices in the active currency, the stored price is base currency.
			$delta['regular'] = Currency_Switcher_Manager::to_base_price( (float) $delta['regular'] );
			$delta['offered'] = Currency_Switcher_Manager::to_base_price( (float) $delta['offered'] );

			$product->set_regular_price( max( 0.0, (float) $base['regular'] + (float) $delta['regular'] ) );
			$product->set_price( max( 0.0, (float) $base['price'] + (float) $delta['offered'] ) );

			// Only when there is one to move. An undiscounted bundle has no `_sale_price`, and writing
			// one here would make it render as a sale against its own price.
			if ( '' !== (string) $base['sale'] ) {
				$product->set_sale_price( max( 0.0, (float) $base['sale'] + (float) $delta['offered'] ) );
			}
		}
	}

	/**
	 * Settle a child cart item's product prices, leaving anything else untouched.
	 *
	 * An upsell carries its quoted price; other children are zero. Undiscounted paths use
	 * `set_sale_price( '' )`, not `0`, to avoid a struck-through duplicate.
	 *
	 * @param mixed $cart_item Cart item.
	 * @return mixed
	 */
	private static function apply_child_price( $cart_item ) {

		if ( ! self::is_child( $cart_item ) ) {
			return $cart_item;
		}

		$product = $cart_item['data'] ?? null;

		if ( ! $product instanceof \WC_Product ) {
			return $cart_item;
		}

		/**
		 * Filter a bundle child's prices.
		 *
		 * @param array $prices    Regular, sale, and current prices.
		 * @param array $cart_item Resolved child cart item.
		 */
		$prices = apply_filters(
			'revenue_wow_bundle_child_prices',
			array(
				'regular' => 0,
				'sale'    => '',
				'price'   => 0,
			),
			$cart_item
		);

		$product->set_regular_price( $prices['regular'] );
		$product->set_sale_price( $prices['sale'] );
		$product->set_price( $prices['price'] );

		return $cart_item;
	}

	/**
	 * Most parent units the bundle's stock-tracked children can cover, or -1 when unlimited.
	 *
	 * Stock held by other cart lines of the same product counts against it. Upsells keep their own quantity.
	 *
	 * @param string $cart_item_key Parent cart item key.
	 * @return int
	 */
	public static function max_parent_quantity( $cart_item_key ): int {

		$cart = self::cart();

		if ( ! $cart || ! isset( $cart->cart_contents[ $cart_item_key ] ) || ! self::is_parent( $cart->cart_contents[ $cart_item_key ] ) ) {
			return -1;
		}

		$held = $cart->get_cart_item_quantities();
		$max  = -1;

		foreach ( (array) $cart->cart_contents[ $cart_item_key ][ self::CHILDREN_KEY ] as $child_key ) {
			$child   = $cart->cart_contents[ $child_key ] ?? null;
			$product = $child['data'] ?? null;

			if ( ! $product instanceof \WC_Product || $product->is_sold_individually()
				|| ! $product->managing_stock() || $product->backorders_allowed() ) {
				continue;
			}

			/**
			 * Whether a child quantity follows its parent bundle.
			 *
			 * @param bool  $follows_parent Whether the child follows its parent.
			 * @param array $child          Child cart item.
			 */
			if ( ! apply_filters( 'revenue_wow_bundle_child_follows_parent', true, $child ) ) {
				continue;
			}

			$elsewhere = (int) ( $held[ $product->get_stock_managed_by_id() ] ?? 0 ) - (int) $child['quantity'];
			$fits      = max( 0, intdiv( (int) $product->get_stock_quantity() - $elsewhere, max( 1, (int) ( $child[ self::ITEM_QTY_KEY ] ?? 1 ) ) ) );
			$max       = $max < 0 ? $fits : min( $max, $fits );
		}

		return $max;
	}

	/**
	 * Propagate a parent's new quantity to its children.
	 *
	 * Upsells are skipped. `set_quantity()` skips the totals refresh because the caller recalculates.
	 *
	 * @param string $cart_item_key Cart item key whose quantity changed.
	 * @param int    $quantity      New quantity.
	 * @return void
	 */
	public static function sync_child_quantities( $cart_item_key, $quantity = 0 ) {

		if ( self::$cascading ) {
			return;
		}

		$cart = self::cart();

		if ( ! $cart || ! isset( $cart->cart_contents[ $cart_item_key ] ) ) {
			return;
		}

		$parent = $cart->cart_contents[ $cart_item_key ];

		if ( empty( $parent[ self::CHILDREN_KEY ] ) ) {
			return;
		}

		$quantity = max( 1, (int) $quantity );

		self::$cascading = true;

		try {
			foreach ( (array) $parent[ self::CHILDREN_KEY ] as $child_key ) {
				if ( ! isset( $cart->cart_contents[ $child_key ] ) ) {
					continue;
				}

				$child   = $cart->cart_contents[ $child_key ];
				$product = $child['data'] ?? null;

				if ( ! $product instanceof \WC_Product ) {
					continue;
				}

				if ( ! apply_filters( 'revenue_wow_bundle_child_follows_parent', true, $child ) ) {
					continue;
				}

				$cart->set_quantity(
					$child_key,
					self::child_quantity( $product, (int) ( $child[ self::ITEM_QTY_KEY ] ?? 1 ), $quantity ),
					false
				);
			}
		} finally {
			self::$cascading = false;
		}
	}

	/**
	 * Cascade a removal across the whole bundle.
	 *
	 * Removing an upsell removes only that row; removing any other child removes the whole bundle.
	 * Core fires the hook after moving the row to `removed_cart_contents` but before unsetting it from
	 * `cart_contents`: read the row from the former, its relatives from the latter.
	 *
	 * @param string   $cart_item_key Cart item key being removed.
	 * @param \WC_Cart $cart          Cart object.
	 * @return void
	 */
	public static function cascade_removal( $cart_item_key, $cart ) {

		if ( self::$cascading || ! $cart instanceof \WC_Cart ) {
			return;
		}

		$removed = $cart->removed_cart_contents[ $cart_item_key ] ?? null;

		// Legacy V2 bundle children also carry revx_bundled_by. Only native
		// Wow Bundle rows have our item-type marker or children list.
		if ( ! self::is_parent( $removed ) && ! self::is_child( $removed ) ) {
			return;
		}

		self::$cascading = true;

		try {
			if ( ! empty( $removed[ self::CHILDREN_KEY ] ) ) {
				foreach ( (array) $removed[ self::CHILDREN_KEY ] as $child_key ) {
					if ( isset( $cart->cart_contents[ $child_key ] ) ) {
						$cart->remove_cart_item( $child_key );
					}
				}

				return;
			}

			$parent_key = (string) ( $removed[ self::PARENT_KEY ] ?? '' );

			if ( '' === $parent_key || ! isset( $cart->cart_contents[ $parent_key ] ) ) {
				return;
			}

			$children = (array) ( $cart->cart_contents[ $parent_key ][ self::CHILDREN_KEY ] ?? array() );

			/**
			 * Allow an extension to handle a child's removal independently.
			 *
			 * @param bool     $handled       Whether removal was handled.
			 * @param array    $removed       Removed child cart item.
			 * @param string   $cart_item_key Removed cart item key.
			 * @param \WC_Cart $cart          Cart object.
			 */
			$handled = apply_filters(
				'revenue_wow_bundle_child_removal_handled',
				false,
				$removed,
				$cart_item_key,
				$cart
			);

			if ( $handled ) {
				return;
			}

			foreach ( $children as $sibling_key ) {
				if ( $sibling_key !== $cart_item_key && isset( $cart->cart_contents[ $sibling_key ] ) ) {
					$cart->remove_cart_item( $sibling_key );
				}
			}

			$cart->remove_cart_item( $parent_key );
		} finally {
			self::$cascading = false;
		}
	}

	/**
	 * Restore a parent's children alongside it.
	 *
	 * @param string   $cart_item_key Cart item key being restored.
	 * @param \WC_Cart $cart          Cart object.
	 * @return void
	 */
	public static function cascade_restore( $cart_item_key, $cart ) {

		if ( self::$cascading || ! $cart instanceof \WC_Cart ) {
			return;
		}

		$restored = $cart->cart_contents[ $cart_item_key ] ?? null;

		if ( ! is_array( $restored ) || empty( $restored[ self::CHILDREN_KEY ] ) ) {
			return;
		}

		self::$cascading = true;

		try {
			foreach ( (array) $restored[ self::CHILDREN_KEY ] as $child_key ) {
				if ( isset( $cart->removed_cart_contents[ $child_key ] ) ) {
					$cart->restore_cart_item( $child_key );
				}
			}
		} finally {
			self::$cascading = false;
		}
	}

	/**
	 * Drop child rows whose parent is gone, and forget child keys that no longer resolve.
	 *
	 * Core's session load can skip a parent (deleted product, `data_hash` mismatch) without a cascade,
	 * leaving a zero-priced ordinary product.
	 *
	 * @param \WC_Cart $cart Cart object.
	 * @return void
	 */
	public static function prune_orphaned_children( $cart ) {

		if ( ! $cart instanceof \WC_Cart || empty( $cart->cart_contents ) ) {
			return;
		}

		foreach ( $cart->cart_contents as $cart_item_key => $cart_item ) {

			if ( self::is_child( $cart_item ) ) {
				$parent_key = (string) $cart_item[ self::PARENT_KEY ];

				if ( ! isset( $cart->cart_contents[ $parent_key ] ) ) {
					unset( $cart->cart_contents[ $cart_item_key ] );
				}

				continue;
			}

			if ( empty( $cart_item[ self::CHILDREN_KEY ] ) ) {
				continue;
			}

			$live = array_values(
				array_filter(
					(array) $cart_item[ self::CHILDREN_KEY ],
					static function ( $child_key ) use ( $cart ) {
						return isset( $cart->cart_contents[ $child_key ] );
					}
				)
			);

			$cart->cart_contents[ $cart_item_key ][ self::CHILDREN_KEY ] = $live;
		}
	}

	/**
	 * Is this cart item a bundle's constituent row?
	 *
	 * @param mixed $cart_item Cart item.
	 * @return bool
	 */
	public static function is_child( $cart_item ): bool {
		// Legacy V2 campaign bundles also use revx_bundled_by, but their child rows
		// carry a price of their own. Only native Wow Bundle children have this marker.
		return is_array( $cart_item )
			&& ! empty( $cart_item[ self::PARENT_KEY ] )
			&& isset( $cart_item[ self::ITEM_TYPE_KEY ] );
	}

	/**
	 * Is this cart item an upsell the customer opted into?
	 *
	 * @param mixed $cart_item Cart item.
	 * @return bool
	 */
	public static function is_upsell( $cart_item ): bool {
		return self::is_child( $cart_item ) && Extras::is_optional( $cart_item[ self::ITEM_TYPE_KEY ] ?? '' );
	}

	/**
	 * Is this cart item a bundle's parent row?
	 *
	 * Keyed on the children list, not product type.
	 *
	 * @param mixed $cart_item Cart item.
	 * @return bool
	 */
	public static function is_parent( $cart_item ): bool {
		return is_array( $cart_item ) && ! empty( $cart_item[ self::CHILDREN_KEY ] );
	}

	/**
	 * The container cart item for a child row, or null.
	 *
	 * @param mixed $cart_item Cart item.
	 * @return array|null
	 */
	public static function get_container( $cart_item ) {

		if ( ! self::is_child( $cart_item ) ) {
			return null;
		}

		$cart = self::cart();

		if ( ! $cart ) {
			return null;
		}

		$container = $cart->cart_contents[ $cart_item[ self::PARENT_KEY ] ] ?? null;

		return is_array( $container ) ? $container : null;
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
