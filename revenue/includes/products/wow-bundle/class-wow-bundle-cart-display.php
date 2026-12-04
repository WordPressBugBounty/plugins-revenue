<?php
/**
 * Wow Bundle cart, checkout and order rendering.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Products\Wow_Bundle;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a Wow Bundle's parent row and its constituent rows as one visual group.
 *
 * Hooks WooCommerce's own filters, not `Cart_Campaign_Runtime` dispatchers, which only reach the cart page.
 *
 * @see docs/decisions.md D-016.
 * @see docs/campaigns/bundle-product/README.md Phase 6.
 */
class Wow_Bundle_Cart_Display {

	/**
	 * Order-item meta: the cart key the line item was created from.
	 */
	const ORDER_CART_KEY_META = '_revx_bundle_cart_key';

	/**
	 * Order-item meta on a child: its container's cart key.
	 */
	const ORDER_PARENT_META = '_revx_bundled_by';

	/**
	 * Order-item meta on a parent: the cart keys of its children.
	 */
	const ORDER_CHILDREN_META = '_revx_bundled_items';

	/**
	 * Order-item meta on a child: how many of it one bundle contains.
	 */
	const ORDER_ITEM_QTY_META = '_revx_bundle_item_qty';

	/**
	 * Order-item meta on a child: `bundle_item`, `free_gift` or `upsell`.
	 */
	const ORDER_ITEM_TYPE_META = '_revx_bundle_item_type';

	/**
	 * Row class on a bundle's parent row.
	 */
	const PARENT_CLASS = 'rev-custom-product-parent';

	/**
	 * Row class on a bundle's constituent row.
	 */
	const CHILD_CLASS = 'rev-custom-product-child';

	/**
	 * Row class on an opted-in upsell row. Not a `CHILD_CLASS` modifier: no grouped-child styling.
	 */
	const UPSELL_CLASS = 'rev-custom-product-upsell';

	/**
	 * Per-order map of cart key => order item ID, built once to avoid a quadratic meta scan.
	 *
	 * @var array<int, array<string, int>>
	 */
	private static $order_maps = array();

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public static function init() {

		// Cart and checkout. `review-order.php` reuses `woocommerce_cart_item_class` and
		// `woocommerce_cart_item_subtotal`, so both surfaces are covered by one registration.
		add_filter( 'woocommerce_cart_item_class', array( __CLASS__, 'cart_item_class' ), 10, 3 );
		add_filter( 'woocommerce_cart_item_quantity', array( __CLASS__, 'cart_item_quantity' ), 10, 3 );
		add_filter( 'woocommerce_cart_item_remove_link', array( __CLASS__, 'cart_item_remove_link' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_price', array( __CLASS__, 'cart_item_price' ), 10, 3 );
		add_filter( 'woocommerce_cart_item_subtotal', array( __CLASS__, 'cart_item_subtotal' ), 10, 3 );
		add_filter( 'woocommerce_cart_contents_count', array( __CLASS__, 'cart_contents_count' ) );
		add_filter( 'woocommerce_store_api_product_quantity_minimum', array( __CLASS__, 'store_api_child_quantity_lock' ), 10, 3 );
		add_filter( 'woocommerce_store_api_product_quantity_maximum', array( __CLASS__, 'store_api_child_quantity_lock' ), 10, 3 );
		add_filter( 'woocommerce_store_api_product_quantity_editable', array( __CLASS__, 'store_api_child_quantity_editable' ), 10, 3 );
		add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_store_api_cart_item_data' ) );

		// Mini cart / cart widget.
		add_filter( 'woocommerce_mini_cart_item_class', array( __CLASS__, 'mini_cart_item_class' ), 10, 2 );
		add_filter( 'woocommerce_widget_cart_item_quantity', array( __CLASS__, 'widget_cart_item_quantity' ), 10, 3 );

		// Orders: persist the link, then read it back on every order surface.
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'add_order_item_meta' ), 10, 3 );
		add_filter( 'revenue_hidden_order_item_meta', array( __CLASS__, 'hidden_order_item_meta' ) );
		add_filter( 'woocommerce_order_item_class', array( __CLASS__, 'order_item_class' ), 10, 3 );
		add_filter( 'woocommerce_order_formatted_line_subtotal', array( __CLASS__, 'order_item_subtotal' ), 10, 3 );
		add_filter( 'woocommerce_get_item_count', array( __CLASS__, 'order_item_count' ), 10, 3 );

		if ( is_admin() ) {
			add_filter( 'woocommerce_admin_html_order_item_class', array( __CLASS__, 'order_item_class' ), 10, 3 );
			add_filter( 'woocommerce_admin_html_order_preview_item_class', array( __CLASS__, 'order_item_class' ), 10, 3 );
		}

		// Emails carry no stylesheet of their own — WooCommerce inlines whatever this filter returns.
		add_filter( 'woocommerce_email_styles', array( __CLASS__, 'email_styles' ) );
	}

	/**
	 * Register Wow Bundle metadata for WooCommerce Cart/Checkout blocks.
	 *
	 * Cart Blocks render from the Store API, not `woocommerce_cart_item_class`.
	 *
	 * @return void
	 */
	public static function register_store_api_cart_item_data() {

		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'cart-item',
				'namespace'       => 'revenue',
				'schema_callback' => array( __CLASS__, 'store_api_cart_item_schema' ),
				'data_callback'   => array( __CLASS__, 'store_api_cart_item_data' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * Store API schema for Wow Bundle cart item display metadata.
	 *
	 * @return array
	 */
	public static function store_api_cart_item_schema(): array {
		return array(
			'bundle_class'   => array(
				'description' => __( 'Wow Bundle cart item CSS class.', 'revenue' ),
				'type'        => 'string',
				'readonly'    => true,
			),
			'is_child'       => array(
				'description' => __( 'Whether this cart item is a Wow Bundle child.', 'revenue' ),
				'type'        => 'boolean',
				'readonly'    => true,
			),
			'is_parent'      => array(
				'description' => __( 'Whether this cart item is a Wow Bundle parent.', 'revenue' ),
				'type'        => 'boolean',
				'readonly'    => true,
			),
			'is_gift'        => array(
				'description' => __( 'Whether this Wow Bundle child is a free gift.', 'revenue' ),
				'type'        => 'boolean',
				'readonly'    => true,
			),
			'is_upsell'      => array(
				'description' => __( 'Whether this Wow Bundle child is a purchased upsell.', 'revenue' ),
				'type'        => 'boolean',
				'readonly'    => true,
			),
			'gift_label'     => array(
				'description' => __( 'Wow Bundle gift label.', 'revenue' ),
				'type'        => 'string',
				'readonly'    => true,
			),
			'quantity_label' => array(
				'description' => __( 'Wow Bundle child quantity label.', 'revenue' ),
				'type'        => 'string',
				'readonly'    => true,
			),
		);
	}

	/**
	 * Store API data for Wow Bundle cart item display metadata.
	 *
	 * @param array $cart_item Cart item.
	 * @return array
	 */
	public static function store_api_cart_item_data( $cart_item ): array {

		$is_child  = Wow_Bundle_Cart::is_child( $cart_item );
		$is_parent = Wow_Bundle_Cart::is_parent( $cart_item );
		$classes   = array();

		if ( $is_child ) {
			$classes[] = self::CHILD_CLASS;
		} elseif ( $is_parent ) {
			$classes[] = self::PARENT_CLASS;
		}

		$data = array(
			'bundle_class'   => implode( ' ', $classes ),
			'is_child'       => $is_child,
			'is_parent'      => $is_parent,
			'is_gift'        => false,
			'is_upsell'      => false,
			'gift_label'     => '',
			'quantity_label' => $is_child ? sprintf( '× %d', (int) ( $cart_item['quantity'] ?? 1 ) ) : '',
		);

		/**
		 * Filters the block cart's grouping data for one row.
		 *
		 * The Store API allows one `revenue` namespace, so other campaigns fill their grouping in here.
		 *
		 * @param array $data      Grouping data.
		 * @param array $cart_item Cart item.
		 */
		return (array) apply_filters( 'revenue_custom_product_store_api_cart_item_data', $data, $cart_item );
	}

	/**
	 * Lock child quantities in WooCommerce Cart Block.
	 *
	 * Parent quantity changes still propagate through Wow_Bundle_Cart::sync_child_quantities().
	 *
	 * @param int   $value     Current quantity limit.
	 * @param mixed $product   Product.
	 * @param array $cart_item Cart item.
	 * @return int
	 */
	public static function store_api_child_quantity_lock( $value, $product, $cart_item ) {

		/**
		 * Whether a bundle child's quantity control is locked.
		 *
		 * @param bool  $locked    Whether the quantity is locked.
		 * @param array $cart_item Cart item.
		 */
		$locked = apply_filters(
			'revenue_wow_bundle_child_quantity_locked',
			Wow_Bundle_Cart::is_child( $cart_item ),
			$cart_item
		);

		return $locked ? (int) ( $cart_item['quantity'] ?? $value ) : $value;
	}

	/**
	 * Mark child quantities as non-editable in WooCommerce Cart Block.
	 *
	 * @param bool  $editable  Whether quantity is editable.
	 * @param mixed $product   Product.
	 * @param array $cart_item Cart item.
	 * @return bool
	 */
	public static function store_api_child_quantity_editable( $editable, $product, $cart_item ) {

		$locked = apply_filters(
			'revenue_wow_bundle_child_quantity_locked',
			Wow_Bundle_Cart::is_child( $cart_item ),
			$cart_item
		);

		return $locked ? false : $editable;
	}

	/**
	 * Tag the parent and child rows so the stylesheet can join them.
	 *
	 * @param string $classname     Row classes.
	 * @param array  $cart_item     Cart item.
	 * @param string $cart_item_key Cart item key.
	 * @return string
	 */
	public static function cart_item_class( $classname, $cart_item, $cart_item_key = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature fixed by the WooCommerce hook

		if ( Wow_Bundle_Cart::is_child( $cart_item ) ) {
			$classname .= ' ' . self::CHILD_CLASS;
		} elseif ( Wow_Bundle_Cart::is_parent( $cart_item ) ) {
			$classname .= ' ' . self::PARENT_CLASS;
		}

		/**
		 * Filter a bundle cart row's display classes.
		 *
		 * @param string $classname Row classes.
		 * @param array  $cart_item Cart item.
		 */
		return apply_filters(
			'revenue_wow_bundle_cart_row_class',
			$classname,
			$cart_item
		);
	}

	/**
	 * Replace a child's quantity input with plain text.
	 *
	 * @param string $quantity      Rendered quantity control.
	 * @param string $cart_item_key Cart item key.
	 * @param array  $cart_item     Cart item.
	 * @return string
	 */
	public static function cart_item_quantity( $quantity, $cart_item_key, $cart_item = array() ) {

		$cart_item = self::resolve_cart_item( $cart_item, $cart_item_key );

		$locked = apply_filters(
			'revenue_wow_bundle_child_quantity_locked',
			Wow_Bundle_Cart::is_child( $cart_item ),
			$cart_item
		);

		if ( ! $locked ) {
			return $quantity;
		}

		return '<span class="rev-custom-product-child__qty">' . esc_html( sprintf( '× %d', (int) ( $cart_item['quantity'] ?? 1 ) ) ) . '</span>';
	}

	/**
	 * Drop a child's remove link, except on an upsell.
	 *
	 * `Wow_Bundle_Cart::cascade_removal()` still handles a hand-built remove URL.
	 *
	 * @param string $link          Rendered remove link.
	 * @param string $cart_item_key Cart item key.
	 * @return string
	 */
	public static function cart_item_remove_link( $link, $cart_item_key ) {

		$cart_item = self::resolve_cart_item( array(), $cart_item_key );

		return self::is_grouped_cart_child( $cart_item ) ? '' : $link;
	}

	/**
	 * Blank the price and subtotal columns on a child row.
	 *
	 * Not on an upsell: it is charged, so it must show an amount.
	 *
	 * @param string $value         Rendered amount.
	 * @param array  $cart_item     Cart item.
	 * @param string $cart_item_key Cart item key.
	 * @return string
	 */
	public static function blank_for_child( $value, $cart_item, $cart_item_key = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature fixed by the WooCommerce hook
		return self::is_grouped_cart_child( $cart_item ) ? '' : $value;
	}

	/**
	 * The price column: blank on a constituent, struck-through on a parent.
	 *
	 * `mini-cart.php` runs this same filter, so the mini cart is covered.
	 *
	 * @param string $value         Rendered amount.
	 * @param array  $cart_item     Cart item.
	 * @param string $cart_item_key Cart item key.
	 * @return string
	 */
	public static function cart_item_price( $value, $cart_item, $cart_item_key = '' ) {
		return self::with_compare_at( self::blank_for_child( $value, $cart_item, $cart_item_key ), $cart_item, 1 );
	}

	/**
	 * The subtotal column, same two jobs over the whole row rather than one unit.
	 *
	 * @param string $value         Rendered amount.
	 * @param array  $cart_item     Cart item.
	 * @param string $cart_item_key Cart item key.
	 * @return string
	 */
	public static function cart_item_subtotal( $value, $cart_item, $cart_item_key = '' ) {

		$quantity = is_array( $cart_item ) ? (int) ( $cart_item['quantity'] ?? 1 ) : 1;

		return self::with_compare_at( self::blank_for_child( $value, $cart_item, $cart_item_key ), $cart_item, max( 1, $quantity ) );
	}

	/**
	 * Put the pre-discount amount, struck through, in front of what the row is charged.
	 *
	 * Runs on the billed rows only (parent, ticked upsell). Display only.
	 *
	 * @param string $value     Rendered amount.
	 * @param array  $cart_item Cart item.
	 * @param int    $quantity  Units covered: 1 for a unit price, the row quantity for a subtotal.
	 * @return string
	 */
	private static function with_compare_at( $value, $cart_item, int $quantity ) {

		if ( '' === (string) $value ) {
			return $value;
		}

		$product = $cart_item['data'] ?? null;

		/**
		 * Filter the per-unit compare-at amount for a bundle row.
		 *
		 * @param float $compare_at Compare-at amount.
		 * @param array $cart_item  Cart item.
		 */
		$compare = apply_filters(
			'revenue_wow_bundle_row_compare_at',
			Wow_Bundle_Cart::is_parent( $cart_item )
				? self::parent_compare_at( $cart_item )
				: 0.0,
			$cart_item
		);

		$compare *= $quantity;

		if ( ! $product instanceof \WC_Product || $compare <= 0 ) {
			return $value;
		}

		// Same basis `WC_Cart::get_product_price()` rendered `$value` on, or the two amounts are not
		// comparable and the strike-through is a different figure than the one beside it.
		$incl    = 'incl' === get_option( 'woocommerce_tax_display_cart', 'incl' );
		$compare = $incl
			? wc_get_price_including_tax( $product, array( 'price' => $compare ) )
			: wc_get_price_excluding_tax( $product, array( 'price' => $compare ) );
		$charged = ( $incl ? wc_get_price_including_tax( $product ) : wc_get_price_excluding_tax( $product ) ) * $quantity;

		// Rounded to what is printed: a campaign that does not actually lower the price, or lowers it
		// by less than a displayed decimal, has nothing worth striking.
		$decimals = wc_get_price_decimals();

		if ( round( $compare, $decimals ) <= round( $charged, $decimals ) ) {
			return $value;
		}

		// Constrain filtered price HTML while preserving Woo's RTL bdi and currency markup.
		return wp_kses( '<del class="rev-custom-product-parent__was">' . wc_price( $compare ) . '</del> ' . $value, \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() );
	}

	/**
	 * The per-unit amount to strike through on a parent row, or 0 when there is none.
	 *
	 * Uses the rolled-up `regular_price`; other types override via `revenue_custom_product_cart_compare_at`.
	 *
	 * @param array $cart_item Cart item.
	 * @return float
	 */
	private static function parent_compare_at( $cart_item ): float {

		$product = $cart_item['data'] ?? null;

		if ( ! $product instanceof \WC_Product ) {
			return 0.0;
		}

		/**
		 * Filters the per-unit pre-discount amount struck through on a container row.
		 *
		 * @param float $compare_at Amount, or 0 for no strike-through.
		 * @param array $cart_item  Cart item.
		 */
		$compare_at = apply_filters(
			'revenue_custom_product_cart_compare_at',
			max( 0.0, (float) $product->get_regular_price() ),
			$cart_item
		);

		return max( 0.0, (float) $compare_at );
	}

	/**
	 * Keep the cart badge counting bundles, not bundles plus their contents.
	 *
	 * @param int $count Cart contents count.
	 * @return int
	 */
	public static function cart_contents_count( $count ) {

		if ( ! function_exists( 'WC' ) || ! WC()->cart instanceof \WC_Cart ) {
			return $count;
		}

		$subtract = 0;

		foreach ( WC()->cart->get_cart() as $cart_item ) {
			// Grouped children are already counted by their parent bundle.
			if ( self::is_grouped_cart_child( $cart_item ) ) {
				$subtract += (int) ( $cart_item['quantity'] ?? 0 );
			}
		}

		return max( 0, (int) $count - $subtract );
	}

	/**
	 * Tag mini-cart rows the same way the cart table's rows are tagged.
	 *
	 * @param string $classname Row classes.
	 * @param array  $cart_item Cart item.
	 * @return string
	 */
	public static function mini_cart_item_class( $classname, $cart_item ) {
		return self::cart_item_class( $classname, $cart_item );
	}

	/**
	 * Drop the price from a child's mini-cart quantity line (default is `2 × $0.00`).
	 *
	 * @param string $html          Rendered quantity line.
	 * @param array  $cart_item     Cart item.
	 * @param string $cart_item_key Cart item key.
	 * @return string
	 */
	public static function widget_cart_item_quantity( $html, $cart_item, $cart_item_key = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature fixed by the WooCommerce hook

		if ( ! self::is_grouped_cart_child( $cart_item ) ) {
			return $html;
		}

		return '<span class="quantity rev-custom-product-child__qty">' . esc_html( sprintf( '× %d', (int) ( $cart_item['quantity'] ?? 1 ) ) ) . '</span>';
	}

	/**
	 * Persist the container link onto the order line items.
	 *
	 * Cart keys are the join: the children's items don't exist yet when the parent's is created.
	 *
	 * @param \WC_Order_Item_Product $order_item    Order line item.
	 * @param string                 $cart_item_key Cart item key.
	 * @param array                  $cart_item     Cart item.
	 * @return void
	 */
	public static function add_order_item_meta( $order_item, $cart_item_key, $cart_item ) {

		if ( ! $order_item instanceof \WC_Order_Item_Product ) {
			return;
		}

		if ( Wow_Bundle_Cart::is_child( $cart_item ) ) {
			$order_item->add_meta_data( self::ORDER_CART_KEY_META, $cart_item_key, true );
			$order_item->add_meta_data( self::ORDER_PARENT_META, (string) $cart_item[ Wow_Bundle_Cart::PARENT_KEY ], true );
			$order_item->add_meta_data( self::ORDER_ITEM_QTY_META, (int) ( $cart_item[ Wow_Bundle_Cart::ITEM_QTY_KEY ] ?? 1 ), true );
			$order_item->add_meta_data( self::ORDER_ITEM_TYPE_META, (string) ( $cart_item[ Wow_Bundle_Cart::ITEM_TYPE_KEY ] ?? 'bundle_item' ), true );

			return;
		}

		if ( Wow_Bundle_Cart::is_parent( $cart_item ) ) {
			$order_item->add_meta_data( self::ORDER_CART_KEY_META, $cart_item_key, true );
			$order_item->add_meta_data( self::ORDER_CHILDREN_META, (array) $cart_item[ Wow_Bundle_Cart::CHILDREN_KEY ], true );
		}
	}

	/**
	 * Keep the bundle plumbing out of the admin order screen's editable meta list.
	 *
	 * @param array $hidden_meta Hidden meta keys.
	 * @return array
	 */
	public static function hidden_order_item_meta( $hidden_meta ) {

		return array_merge(
			(array) $hidden_meta,
			array(
				self::ORDER_CART_KEY_META,
				self::ORDER_PARENT_META,
				self::ORDER_CHILDREN_META,
				self::ORDER_ITEM_QTY_META,
				self::ORDER_ITEM_TYPE_META,
			)
		);
	}

	/**
	 * Tag order rows so the same grouping shows on the thank-you page, My Account, and emails.
	 *
	 * @param string        $classname  Row classes.
	 * @param mixed         $order_item Order line item.
	 * @param \WC_Order|int $order      Order or order ID.
	 * @return string
	 */
	public static function order_item_class( $classname, $order_item, $order = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature fixed by the WooCommerce hook

		if ( ! $order_item instanceof \WC_Order_Item ) {
			return $classname;
		}

		if ( '' !== (string) $order_item->get_meta( self::ORDER_PARENT_META ) ) {
			$classname .= ' ' . self::CHILD_CLASS;
		} elseif ( ! empty( $order_item->get_meta( self::ORDER_CHILDREN_META ) ) ) {
			$classname .= ' ' . self::PARENT_CLASS;
		}

		/**
		 * Filter a bundle order row's display classes.
		 *
		 * @param string         $classname  Row classes.
		 * @param \WC_Order_Item $order_item Order line item.
		 */
		return apply_filters(
			'revenue_wow_bundle_order_row_class',
			$classname,
			$order_item
		);
	}

	/**
	 * Blank a child's line subtotal in order views, for the same reason the cart's is blanked.
	 *
	 * @param string           $formatted  Formatted line subtotal.
	 * @param \WC_Order_Item   $order_item Order line item.
	 * @param \WC_Order        $order      Order.
	 * @return string
	 */
	public static function order_item_subtotal( $formatted, $order_item, $order = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature fixed by the WooCommerce hook

		if ( ! $order_item instanceof \WC_Order_Item ) {
			return $formatted;
		}

		return self::is_grouped_order_child( $order_item ) ? '' : $formatted;
	}

	/**
	 * Report a bundle as one item in the customer's order list.
	 *
	 * Scoped to account pages: `get_item_count()` is also used by gateways and reports.
	 *
	 * @param int            $count Item count.
	 * @param string         $type  Item type.
	 * @param \WC_Order|null $order Order.
	 * @return int
	 */
	public static function order_item_count( $count, $type, $order = null ) {

		if ( ! $order instanceof \WC_Order || ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
			return $count;
		}

		$subtract = 0;

		foreach ( $order->get_items() as $order_item ) {
			if ( self::is_grouped_order_child( $order_item ) ) {
				$subtract += (int) $order_item->get_quantity();
			}
		}

		return max( 0, (int) $count - $subtract );
	}

	/**
	 * The bundle's container line item for a child order item, or null.
	 *
	 * @param \WC_Order_Item $order_item Order line item.
	 * @param \WC_Order      $order      Order.
	 * @return \WC_Order_Item|null
	 */
	public static function get_order_item_container( $order_item, $order ) {

		if ( ! $order_item instanceof \WC_Order_Item || ! $order instanceof \WC_Order ) {
			return null;
		}

		$parent_key = (string) $order_item->get_meta( self::ORDER_PARENT_META );

		if ( '' === $parent_key ) {
			return null;
		}

		$map = self::order_container_map( $order );

		return isset( $map[ $parent_key ] ) ? $order->get_item( $map[ $parent_key ] ) : null;
	}

	/**
	 * Cart key => order item ID, for one order.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string, int>
	 */
	private static function order_container_map( \WC_Order $order ): array {

		$order_id = (int) $order->get_id();

		if ( isset( self::$order_maps[ $order_id ] ) ) {
			return self::$order_maps[ $order_id ];
		}

		$map = array();

		foreach ( $order->get_items() as $item_id => $order_item ) {
			$cart_key = (string) $order_item->get_meta( self::ORDER_CART_KEY_META );

			if ( '' !== $cart_key ) {
				$map[ $cart_key ] = (int) $item_id;
			}
		}

		self::$order_maps[ $order_id ] = $map;

		return $map;
	}

	/**
	 * Indent the constituent rows in order emails.
	 *
	 * Padding and colour only: mail clients drop most other CSS and the storefront stylesheet is not loaded.
	 *
	 * @param string $css Email CSS.
	 * @return string
	 */
	public static function email_styles( $css ) {

		return $css . '
			.' . self::CHILD_CLASS . ' td {
				padding-left: 24px;
				font-size: 13px;
				color: #666666;
				border-top: none;
			}
			.' . self::PARENT_CLASS . ' td {
				border-bottom: none;
			}
		';
	}

	/**
	 * Whether a cart child uses ordinary bundle grouping.
	 *
	 * @param array $cart_item Cart item.
	 * @return bool
	 */
	private static function is_grouped_cart_child( $cart_item ): bool {

		return (bool) apply_filters(
			'revenue_wow_bundle_cart_child_grouped',
			Wow_Bundle_Cart::is_child( $cart_item ),
			$cart_item
		);
	}

	/**
	 * Whether an order child uses ordinary bundle grouping.
	 *
	 * @param \WC_Order_Item $order_item Order line item.
	 * @return bool
	 */
	private static function is_grouped_order_child( \WC_Order_Item $order_item ): bool {

		return (bool) apply_filters(
			'revenue_wow_bundle_order_child_grouped',
			'' !== (string) $order_item->get_meta( self::ORDER_PARENT_META ),
			$order_item
		);
	}


	/**
	 * Resolve a cart item from whichever of the two the caller was given.
	 *
	 * Some themes re-apply the filters with the old two-argument form, so fall back to the cart.
	 *
	 * @param mixed  $cart_item     Cart item, possibly empty.
	 * @param string $cart_item_key Cart item key.
	 * @return array
	 */
	private static function resolve_cart_item( $cart_item, $cart_item_key ) {

		if ( is_array( $cart_item ) && ! empty( $cart_item ) ) {
			return $cart_item;
		}

		if ( ! $cart_item_key || ! function_exists( 'WC' ) || ! WC()->cart instanceof \WC_Cart ) {
			return array();
		}

		$resolved = WC()->cart->cart_contents[ $cart_item_key ] ?? array();

		return is_array( $resolved ) ? $resolved : array();
	}
}
