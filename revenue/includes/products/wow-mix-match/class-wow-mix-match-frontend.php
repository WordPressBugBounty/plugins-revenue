<?php
/**
 * Wow Mix Match single-product frontend.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Products\Wow_Mix_Match;

use Revenue\Includes\Products\Product_Type_Registrar;
use Revenue\Includes\Templates\Template_Locator;
use Revenue\Includes\Templates\Template_Data\Mix_Match_Product_Template_Data;
use Revenue\Includes\Campaigns\Types\Mix_Match_Product_Campaign;
use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Services\Campaign_Service;
use Revenue\Includes\Extensions\Mix_Match_Rules\Rules;
use Revenue\Includes\Integrations\Currency\Currency_Switcher_Manager;
use Revenue\Includes\Utils\Campaign_Pricing_Util;
use Revenue\Includes\Utils\Variation_Selector_Builder;
use Revenue\Includes\Utils\Campaign_HTML;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Wow Mix Match purchase area (the chooser) and owns its add-to-cart handler.
 *
 * Opens the add-to-cart `<form>` itself (the checkbox and quantity inputs are the selection) so a
 * submit works without JavaScript. A posted price is never trusted: it is rebuilt server-side and
 * stamped on the parent line; `Wow_Mix_Match_Cart` owns the child rows.
 *
 * @see docs/campaigns/mix-match-product/README.md
 */
class Wow_Mix_Match_Frontend {

	/**
	 * Checkbox field `[<item-key>]`: authoritative over the quantity field, so an unticked row never enters the selection.
	 */
	const SELECTED_FIELD = 'revx_mix_match_selected';

	/**
	 * Quantity field `[<item-key>]`.
	 */
	const QTY_FIELD = 'revx_mix_match_qty';

	/**
	 * Variation field `[<item-key>][<unit>][<attribute-slug>]`, keyed with the section prefix so
	 * two sections pooling one candidate can differ.
	 */
	const VARIATION_FIELD = 'revx_mix_match_variation';

	/**
	 * Posted variation pick for a gift row: `[<product>-<variation>][<unit>][<axis>] => value`.
	 */
	const GIFT_VARIATION_FIELD = 'revx_mix_match_gift_variation';

	/**
	 * Hidden hash of the pool the form was rendered against. Not enforced: a stale form still buys at today's price.
	 */
	const POOL_HASH_FIELD = 'revx_mix_match_pool_hash';

	/**
	 * Cart item data key carrying the server-computed line price, re-stamped every totals pass.
	 */
	const PRICE_META_KEY = 'revx_mix_match_computed_price';

	/**
	 * Cart item data key carrying the mix's pre-discount total (the product's `regular_price` is only the floor).
	 */
	const REGULAR_META_KEY = 'revx_mix_match_computed_regular';

	/**
	 * Cart item data key carrying the shopper's resolved selection.
	 */
	const SELECTION_DATA_KEY = Wow_Mix_Match_Cart::SELECTION_KEY;

	/**
	 * Cart item data key carrying how many items came from each section.
	 */
	const SECTION_QTY_DATA_KEY = Wow_Mix_Match_Cart::SECTION_QTY_KEY;

	/**
	 * Cart item data key carrying the picks made on gift rows.
	 */
	const GIFT_CHOICE_DATA_KEY = Wow_Mix_Match_Cart::GIFT_CHOICE_KEY;

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_' . Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE . '_add_to_cart', array( __CLASS__, 'render_add_to_cart' ), 30 );
		add_action( 'woocommerce_before_add_to_cart_button', array( __CLASS__, 'render_chooser' ), 10 );
		add_action( 'woocommerce_before_add_to_cart_button', array( __CLASS__, 'render_selection_fields' ), 20 );

		add_action( 'woocommerce_add_to_cart_handler_' . Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE, array( __CLASS__, 'handle_add_to_cart' ) );
		add_filter( 'woocommerce_product_single_add_to_cart_text', array( __CLASS__, 'single_add_to_cart_text' ), 10, 2 );
		add_filter( 'woocommerce_get_price_html', array( __CLASS__, 'price_html_range' ), 10, 2 );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'apply_computed_price' ), 20 );
		add_action( 'wp_ajax_revenue_mix_match_price_preview', array( __CLASS__, 'ajax_price_preview' ) );
		add_action( 'wp_ajax_nopriv_revenue_mix_match_price_preview', array( __CLASS__, 'ajax_price_preview' ) );
		add_filter( 'wooaa_ignore_classes', array( __CLASS__, 'skip_wpc_ajax_add_to_cart' ) );
	}

	/**
	 * Open the add-to-cart form and render the pool chooser inside it.
	 *
	 * `render_add_to_cart()` closes the form.
	 *
	 * @return void
	 */
	public static function render_chooser() {

		global $product;

		if ( ! ( $product instanceof \WC_Product ) || ! $product->is_type( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE ) ) {
			return;
		}

		$view_model = Mix_Match_Product_Template_Data::build_for_product( $product->get_id() );

		// Union, not the flat key: a sectioned campaign with empty flat `products` still has a pool.
		$pool = is_array( $view_model ) ? self::build_pool( $view_model ) : array();

		if ( ! $product->is_purchasable() || empty( $pool ) ) {

			echo wp_kses( wc_get_stock_html( $product ), Campaign_HTML::allowed_tags() );

			echo '<p class="wow-mix-match-unavailable">' . esc_html__( 'This mix and match is not available for purchase yet.', 'revenue' ) . '</p>';

			if ( current_user_can( 'manage_woocommerce' ) ) {
				echo '<p class="wow-mix-match-unavailable-reason">' . esc_html__( 'Visible to store managers only: this mix and match has no price yet because it is not linked to a bundle, has an empty pool, or the bundle has not synced its price.', 'revenue' ) . '</p>';
			}

			return;
		}

		if ( ! $product->is_in_stock() ) {
			echo wp_kses( wc_get_stock_html( $product ), Campaign_HTML::allowed_tags() );
			return;
		}

		$campaign = array(
			'campaign_type' => 'mix_match_product',
			'id'            => (int) ( $view_model['campaign_id'] ?? 0 ),
			'placement'     => 'own_product_page',
		);

		$file_path = Template_Locator::get_campaign_path( $campaign, 'inpage', 'mix-match-product' );

		if ( is_string( $file_path ) && file_exists( $file_path ) ) {
			do_action( 'revenue_campaign_type_rendered', 'mix_match_product', $campaign, array() );
			include $file_path;
		}
	}

	/**
	 * Print the hidden pool signature inside the native add-to-cart form.
	 *
	 * @return void
	 */
	public static function render_selection_fields() {

		global $product;

		if ( ! ( $product instanceof \WC_Product ) || ! $product->is_type( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE ) ) {
			return;
		}

		$view_model = Mix_Match_Product_Template_Data::build_for_product( $product->get_id() );

		if ( ! is_array( $view_model ) ) {
			return;
		}

		printf(
			'<input type="hidden" name="%1$s" value="%2$s" />',
			esc_attr( self::POOL_HASH_FIELD ),
			esc_attr( self::pool_hash( $view_model ) )
		);
	}

	/**
	 * Close the add-to-cart form with the quantity-rule-gated button.
	 *
	 * No "how many mixes" input: each submit adds one mix.
	 *
	 * @return void
	 */
	public static function render_add_to_cart() {

		global $product;

		if ( ! ( $product instanceof \WC_Product ) || ! $product->is_type( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE ) ) {
			return;
		}

		$view_model = Mix_Match_Product_Template_Data::build_for_product( $product->get_id() );
		$pool       = is_array( $view_model ) ? self::build_pool( $view_model ) : array();

		if ( ! $product->is_purchasable() || empty( $pool ) ) {
			echo wp_kses( wc_get_stock_html( $product ), Campaign_HTML::allowed_tags() );
			echo '<p class="wow-mix-match-unavailable">' . esc_html__( 'This mix and match is not available for purchase yet.', 'revenue' ) . '</p>';

			if ( current_user_can( 'manage_woocommerce' ) ) {
				echo '<p class="wow-mix-match-unavailable-reason">' . esc_html__( 'Visible to store managers only: this mix and match has no price yet because it is not linked to a bundle, has an empty pool, or the bundle has not synced its price.', 'revenue' ) . '</p>';
			}

			return;
		}

		if ( ! $product->is_in_stock() ) {
			echo wp_kses( wc_get_stock_html( $product ), Campaign_HTML::allowed_tags() );
			return;
		}

		wc_get_template( 'single-product/add-to-cart/simple.php' );
	}

	/**
	 * A short signature of the pool a form was rendered against.
	 *
	 * @param array $view_model View model.
	 * @return string
	 */
	private static function pool_hash( array $view_model ): string {

		$keys = array();

		foreach ( array_values( (array) ( $view_model['items'] ?? array() ) ) as $item ) {
			$keys[] = self::item_key( $item );
		}

		return md5( (string) ( $view_model['campaign_id'] ?? 0 ) . '|' . implode( ',', $keys ) );
	}

	/**
	 * Stable key for one pool candidate, shared by the row partial and the add-to-cart handler.
	 *
	 * `<product-id>-<variation-id>`, not the array index: one candidate rendered flat and in a section must share a key.
	 *
	 * @param array $item Pool candidate.
	 * @return string
	 */
	public static function item_key( array $item ): string {
		return (int) ( $item['product_id'] ?? 0 ) . '-' . (int) ( $item['variation_id'] ?? 0 );
	}

	/**
	 * Apply the campaign's configured button label to the single-product button.
	 *
	 * @param string      $text    Default label.
	 * @param \WC_Product $product Product being rendered.
	 * @return string
	 */
	public static function single_add_to_cart_text( $text, $product = null ) {

		if ( ! ( $product instanceof \WC_Product ) || ! $product->is_type( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE ) ) {
			return $text;
		}

		$view_model = Mix_Match_Product_Template_Data::build_for_product( $product->get_id() );
		$configured = is_array( $view_model ) ? trim( (string) ( $view_model['text_settings']['button_text'] ?? '' ) ) : '';

		return '' !== $configured ? $configured : $text;
	}

	/**
	 * Replace the native price markup on the mix match's own product page only (not tiles, carousels, admin).
	 *
	 * @param string           $price_html Rendered price markup.
	 * @param \WC_Product|null $product    Product being rendered.
	 * @return string
	 */
	public static function price_html_range( $price_html, $product = null ) {

		if ( ! ( $product instanceof \WC_Product ) || ! $product->is_type( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE ) ) {
			return $price_html;
		}

		if ( ! function_exists( 'is_product' ) || ! is_product() || (int) $product->get_id() !== (int) get_queried_object_id() ) {
			return $price_html;
		}

		return '';
	}

	/**
	 * Keep WPC AJAX Add to Cart off the mix match button.
	 *
	 * Its request never reaches `handle_add_to_cart()`, so the chosen items would be lost. Matched by the
	 * pool field, because a custom product template may not print the product type class.
	 *
	 * @param array $selectors Button selectors that plugin ignores.
	 * @return array
	 */
	public static function skip_wpc_ajax_add_to_cart( $selectors ) {

		$selectors   = (array) $selectors;
		$selectors[] = 'form.cart:has([name="' . self::POOL_HASH_FIELD . '"]) .single_add_to_cart_button';

		return $selectors;
	}

	/**
	 * Handle the add-to-cart form POST.
	 *
	 * @param string|bool $url Redirect URL, or false.
	 * @return void
	 */
	public static function handle_add_to_cart( $url = false ) {

		if ( ! isset( $_REQUEST['add-to-cart'] ) || ! is_numeric( sanitize_text_field( wp_unslash( $_REQUEST['add-to-cart'] ) ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce add-to-cart link has no nonce; id cast with absint or checked numeric
			return;
		}

		$product_id = absint( wp_unslash( $_REQUEST['add-to-cart'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce add-to-cart link has no nonce; id cast with absint or checked numeric

		$view_model = Mix_Match_Product_Template_Data::build_for_product( $product_id );

		if ( ! is_array( $view_model ) ) {
			return;
		}

		$pool = self::build_pool( $view_model );

		if ( empty( $pool ) ) {
			return;
		}

		$selected = self::read_posted_selection( $pool, $view_model );

		if ( is_wp_error( $selected ) ) {
			wc_add_notice( esc_html( $selected->get_error_message() ), 'error' );
			return;
		}

		if ( ! self::validate_selection( $selected, $view_model ) ) {
			return;
		}

		$pricing = self::price_selection( $selected, $product_id, $view_model );

		if ( null === $pricing ) {
			return;
		}

		// The view model prices in the active currency, but the cart price is set in store base currency
		// and the switcher converts it again on read.
		$pricing['total_offered'] = Currency_Switcher_Manager::to_base_price( $pricing['total_offered'] );
		$pricing['total_regular'] = Currency_Switcher_Manager::to_base_price( $pricing['total_regular'] );

		$cart_item_data = array(
			self::SELECTION_DATA_KEY => self::collapse_selection( $selected ),
			self::PRICE_META_KEY     => $pricing['total_offered'],
			self::REGULAR_META_KEY   => $pricing['total_regular'],
		);

		$cart_item_data = (array) apply_filters(
			'revenue_wow_mix_match_cart_item_data',
			$cart_item_data,
			static function ( array $attributes ): array {
				return self::sanitize_posted_attributes( $attributes );
			}
		);

		$section_quantities = self::collapse_section_quantities( $selected );

		if ( ! empty( $pricing['section_amounts'] ) ) {
			$cart_item_data[ Wow_Mix_Match_Cart::SECTION_AMOUNT_KEY ] = $pricing['section_amounts'];
		}

		if ( ! empty( $section_quantities ) ) {
			$cart_item_data[ self::SECTION_QTY_DATA_KEY ] = $section_quantities;
		}

		// `add_to_cart()` never raises this filter itself; raise it for the stock check in the cart class.
		if ( ! apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1, 0, array(), $cart_item_data ) ) {
			return;
		}

		$key = WC()->cart->add_to_cart( $product_id, 1, 0, array(), $cart_item_data );

		// Core returns the key even when cascade_children() pulled the parent back out.
		if ( false === $key || ! isset( WC()->cart->cart_contents[ $key ] ) ) {
			return;
		}

		wc_add_to_cart_message( array( $product_id => 1 ), true );

		if ( 0 !== wc_notice_count( 'error' ) ) {
			return;
		}

		$url = apply_filters( 'woocommerce_add_to_cart_redirect', $url, wc_get_product( $product_id ) );

		if ( $url ) {
			wp_safe_redirect( $url );
			exit;
		}

		if ( 'yes' === get_option( 'woocommerce_cart_redirect_after_add' ) ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}
	}

	/**
	 * AJAX: price whatever is currently checked, for the "See all" sheet and the summary bar.
	 *
	 * `validate_selection()` is skipped on purpose: an incomplete mix should show its cost so far, not notices.
	 *
	 * @return void
	 */
	public static function ajax_price_preview() {

		check_ajax_referer( 'revenue-add-to-cart', false );

		$product_id = isset( $_POST['product_id'] ) && is_scalar( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0; // nonce checked by check_ajax_referer() above.
		$product    = $product_id ? wc_get_product( $product_id ) : null;

		// A storefront nonce permits public quotes, not access to unpublished offers.
		// Catalog-hidden products remain valid by direct URL, matching WooCommerce's product page.
		if ( ! $product instanceof \WC_Product || ! $product->is_type( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE )
			|| 'publish' !== $product->get_status() || post_password_required( $product_id ) || ! $product->is_purchasable() ) {
			wp_send_json_error( array( 'message' => __( 'This offer is not available.', 'revenue' ) ), 404 );
		}

		$campaign_id = Campaigns_DB::instance()->get_campaign_id_by_product_id( $product_id );
		$campaign    = $campaign_id ? revenue()->get_campaign_data( $campaign_id ) : null;
		if ( ! is_array( $campaign ) || 'mix_match_product' !== ( $campaign['campaign_type'] ?? '' )
			|| ! Campaign_Service::instance()->is_campaign_eligible( $campaign ) ) {
			wp_send_json_error( array( 'message' => __( 'This offer is not available.', 'revenue' ) ), 404 );
		}

		$view_model = Mix_Match_Product_Template_Data::build_for_product( $product_id );

		if ( ! is_array( $view_model ) ) {
			wp_send_json_error();
		}

		$pool     = self::build_pool( $view_model );
		$selected = self::read_posted_selection( $pool, $view_model );
		if ( is_wp_error( $selected ) ) {
			wp_send_json_error( array( 'message' => $selected->get_error_message() ), 400 );
		}
		$pricing = self::price_selection( $selected, $product_id, $view_model );

		if ( null === $pricing ) {
			wp_send_json_success(
				array(
					'total_regular'         => 0,
					'total_offered'         => 0,
					'total_regular_display' => 0,
					'total_offered_display' => 0,
					'total_threshold'       => 0,
					'quantity'              => 0,
				)
			);
		}

		$product        = wc_get_product( $product_id );
		$display_prices = $product instanceof \WC_Product
			? array(
				'total_regular_display' => (float) wc_get_price_to_display( $product, array( 'price' => $pricing['total_regular'] ) ),
				'total_offered_display' => (float) wc_get_price_to_display( $product, array( 'price' => $pricing['total_offered'] ) ),
			)
			: array(
				'total_regular_display' => (float) $pricing['total_regular'],
				'total_offered_display' => (float) $pricing['total_offered'],
			);

		$preview = array_merge(
			$pricing,
			$display_prices,
			array( 'quantity' => array_sum( wp_list_pluck( $selected, 'quantity' ) ) )
		);

		// Let product integrations quote the same server-priced selection.
		wp_send_json_success( apply_filters( 'revenue_wow_mix_match_price_preview', $preview, $product_id ) );
	}

	/**
	 * Every candidate a posted key can resolve to, keyed by `item_key()`.
	 *
	 * Flat pool plus section lists (the flat key can be a subset); the flat entry wins a collision.
	 *
	 * @param array $view_model Storefront view model.
	 * @return array<string, array> Candidates by key.
	 */
	private static function build_pool( array $view_model ): array {

		$pool = array();

		foreach ( array_values( (array) ( $view_model['items'] ?? array() ) ) as $item ) {
			if ( is_array( $item ) ) {
				$pool[ self::item_key( $item ) ] = $item;
			}
		}

		foreach ( array_values( (array) ( $view_model['sections'] ?? array() ) ) as $section ) {
			foreach ( array_values( (array) ( $section['products'] ?? array() ) ) as $item ) {

				if ( ! is_array( $item ) ) {
					continue;
				}

				$key = self::item_key( $item );

				if ( ! isset( $pool[ $key ] ) ) {
					$pool[ $key ] = $item;
				}
			}
		}

		return $pool;
	}

	/**
	 * Resolve checked rows, validating whole quantities before variation work or pricing.
	 *
	 * @param array $pool Candidates keyed by item_key().
	 * @param array $view_model Current campaign constraints; minima do not block incomplete quotes.
	 * @return array|\WP_Error Resolved selection or invalid quantities.
	 */
	private static function read_posted_selection( array $pool, array $view_model = array() ) {
		// WooCommerce's public add-to-cart form has no nonce; all values resolve against the pool.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Shared parser also serves the nonce-checked public preview.
		if ( ( isset( $_POST[ self::SELECTED_FIELD ] ) && ! is_array( $_POST[ self::SELECTED_FIELD ] ) )
			|| ( isset( $_POST[ self::QTY_FIELD ] ) && ! is_array( $_POST[ self::QTY_FIELD ] ) ) ) {
			return self::invalid_selection_quantity();
		}
		$selected_raw = isset( $_POST[ self::SELECTED_FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::SELECTED_FIELD ] ), 'sanitize_text_field' ) : array();
		$qty_raw      = isset( $_POST[ self::QTY_FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::QTY_FIELD ] ), 'sanitize_text_field' ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$selected      = array();
		$total         = 0;
		$counts        = array();
		$chosen_counts = array();
		foreach ( $selected_raw as $raw_key => $flag ) {
			if ( ! is_scalar( $flag ) ) {
				return self::invalid_selection_quantity();
			}
			if ( ! $flag || '0' === (string) $flag ) {
				continue;
			}
			$key        = self::normalize_posted_key( (string) $raw_key );
			$section_id = self::posted_section_id( (string) $raw_key );
			if ( ! isset( $pool[ $key ] ) ) {
				continue;
			}
			$quantity = self::parse_posted_quantity( $qty_raw[ $raw_key ] ?? 0 );
			if ( null === $quantity ) {
				return self::invalid_selection_quantity();
			}
			$quantity = self::parse_posted_quantity( wc_stock_amount( $quantity ) );
			if ( null === $quantity || $quantity > PHP_INT_MAX - $total ) {
				return self::invalid_selection_quantity();
			}
			if ( 0 === $quantity ) {
				continue;
			}
			$total                += $quantity;
			$item                  = $pool[ $key ];
			$product_id            = ! empty( $item['variation_id'] ) ? (int) $item['variation_id'] : (int) ( $item['product_id'] ?? 0 );
			$counts[ $product_id ] = ( $counts[ $product_id ] ?? 0 ) + $quantity;
			if ( ! self::product_quantity_is_allowed( $product_id, $counts[ $product_id ] ) ) {
				return self::invalid_selection_quantity();
			}
			foreach ( self::group_posted_variations( (string) $raw_key, $item, $quantity ) as $group ) {
				$chosen     = is_array( $group['chosen'] ?? null ) ? $group['chosen'] : null;
				$group_item = is_array( $chosen ) ? Wow_Mix_Match_Cart::apply_chosen_variation( $item, $chosen ) : $item;
				// Fixed variation rows and chooser rows can name the same variation.
				// Count each resolved group once across both representations.
				$variation_id = is_array( $chosen ) ? (int) ( $chosen['variation_id'] ?? 0 ) : (int) ( $item['variation_id'] ?? 0 );
				if ( $variation_id > 0 ) {
					$chosen_counts[ $variation_id ] = ( $chosen_counts[ $variation_id ] ?? 0 ) + (int) $group['quantity'];
					if ( ! self::product_quantity_is_allowed( $variation_id, $chosen_counts[ $variation_id ] ) ) {
						return self::invalid_selection_quantity();
					}
				}
				$selected[] = array(
					'key'        => $key,
					'item'       => $group_item,
					'quantity'   => (int) $group['quantity'],
					'section_id' => $section_id,
					'chosen'     => $chosen,
				);
			}
		}
		if ( ! empty( $view_model ) && self::exceeds_range_ceiling( $selected, $total, $view_model ) ) {
			return self::invalid_selection_quantity();
		}
		return $selected;
	}

	/**
	 * Parse a representable whole-unit count without float overflow or silent truncation.
	 *
	 * @param mixed $value Posted or Woo-filtered quantity.
	 * @return int|null
	 */
	private static function parse_posted_quantity( $value ): ?int {
		if ( is_float( $value ) ) {
			if ( ! is_finite( $value ) || $value < 0 || floor( $value ) !== $value || $value >= (float) PHP_INT_MAX ) {
				return null;
			}
			$value = sprintf( '%.0f', $value );
		}
		if ( ! is_int( $value ) && ! is_string( $value ) ) {
			return null;
		}
		$value = trim( (string) $value );
		if ( ! preg_match( '/^[0-9]+(?:\.0+)?$/D', $value ) ) {
			return null;
		}
		$value = ltrim( explode( '.', $value, 2 )[0], '0' );
		$value = '' === $value ? '0' : $value;
		$max   = (string) PHP_INT_MAX;
		if ( strlen( $value ) > strlen( $max ) || ( strlen( $value ) === strlen( $max ) && strcmp( $value, $max ) > 0 ) ) {
			return null;
		}
		return (int) $value;
	}

	/**
	 * Respect WooCommerce stock/sold-individually limits without imposing a plugin quota.
	 *
	 * @param int $product_id Pool product or chosen variation.
	 * @param int $quantity Selected units.
	 * @return bool
	 */
	private static function product_quantity_is_allowed( int $product_id, int $quantity ): bool {
		$product = $product_id ? wc_get_product( $product_id ) : null;
		$maximum = $product instanceof \WC_Product ? $product->get_max_purchase_quantity() : -1;
		return $maximum < 0 || $quantity <= $maximum;
	}

	/**
	 * Report invalid input instead of silently pricing a truncated quantity.
	 *
	 * @return \WP_Error
	 */
	private static function invalid_selection_quantity(): \WP_Error {
		return new \WP_Error( 'revenue_mix_match_invalid_quantity', __( 'Choose valid product quantities for this mix.', 'revenue' ), array( 'status' => 400 ) );
	}

	/**
	 * Group chosen variations; work is proportional to submitted choices, not numeric quantity.
	 *
	 * @param string $raw_key Posted pool key.
	 * @param array  $item Pool candidate.
	 * @param int    $quantity Requested units, already validated.
	 * @return array
	 */
	private static function group_posted_variations( string $raw_key, array $item, int $quantity ): array {
		$selector = is_array( $item['variation_selector'] ?? null ) ? $item['variation_selector'] : array();
		if ( empty( $selector['variations'] ) ) {
			return array(
				array(
					'quantity' => $quantity,
					'chosen'   => null,
				),
			);
		}
		$groups = array();
		foreach ( self::posted_variation_rows( $raw_key, $quantity ) as $row ) {
			$chosen = self::resolve_posted_variation( $item, $row['attributes'] );
			$key    = is_array( $chosen ) ? 'v' . (int) $chosen['variation_id'] . '|' . self::attributes_hash( (array) ( $chosen['attributes'] ?? array() ) ) : 'none';
			if ( isset( $groups[ $key ] ) ) {
				$groups[ $key ]['quantity'] += $row['quantity'];
			} else {
				$groups[ $key ] = array(
					'quantity' => $row['quantity'],
					'chosen'   => $chosen,
				);
			}
		}
		return array_values( $groups );
	}

	/**
	 * Compress repeated flat answers and unanswered units; keep actual per-unit rows only.
	 *
	 * @param string $raw_key Posted pool key.
	 * @param int    $quantity Requested units.
	 * @return array Attribute maps with their multiplicity.
	 */
	private static function posted_variation_rows( string $raw_key, int $quantity ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Shared parser; only this pool key is read and sanitized.
		$posted      = isset( $_POST[ self::VARIATION_FIELD ][ $raw_key ] ) && is_array( $_POST[ self::VARIATION_FIELD ][ $raw_key ] ) ? map_deep( wp_unslash( $_POST[ self::VARIATION_FIELD ][ $raw_key ] ), 'sanitize_text_field' ) : array();
		$is_per_unit = false;
		foreach ( $posted as $value ) {
			if ( is_array( $value ) ) {
				$is_per_unit = true;
				break;
			}
		}
		if ( ! $is_per_unit ) {
			return array(
				array(
					'quantity'   => $quantity,
					'attributes' => self::sanitize_posted_attributes( $posted ),
				),
			);
		}
		$rows = array();
		foreach ( $posted as $index => $attributes ) {
			$index = filter_var(
				$index,
				FILTER_VALIDATE_INT,
				array(
					'options' => array(
						'min_range' => 0,
						'max_range' => $quantity - 1,
					),
				)
			);
			if ( false !== $index && is_array( $attributes ) ) {
				$rows[ $index ] = array(
					'quantity'   => 1,
					'attributes' => self::sanitize_posted_attributes( $attributes ),
				);
			}
		}
		ksort( $rows, SORT_NUMERIC );
		$missing = $quantity - count( $rows );
		if ( $missing > 0 ) {
			$rows[] = array(
				'quantity'   => $missing,
				'attributes' => array(),
			);
		}
		return array_values( $rows );
	}

	/**
	 * Sanitize one unit's posted attribute map, dropping empty answers.
	 *
	 * @param array $posted Raw `slug => value` pairs.
	 * @return array<string, string>
	 */
	private static function sanitize_posted_attributes( array $posted ): array {

		$attributes = array();

		foreach ( $posted as $slug => $value ) {

			if ( is_array( $value ) ) {
				continue;
			}

			$slug = sanitize_title( (string) $slug );

			if ( '' !== $slug && '' !== (string) $value ) {
				$attributes[ $slug ] = sanitize_text_field( (string) $value );
			}
		}

		return $attributes;
	}

	/**
	 * The variation one unit's dropdown values name, or null when it chose nothing.
	 *
	 * Resolved against the candidate's own selector list, so an unoffered variation cannot be reached by editing the form.
	 *
	 * @param array $item       Pool candidate.
	 * @param array $attributes Sanitized `slug => value` pairs for one unit.
	 * @return array{variation_id: int, attributes: array<string, string>}|null
	 */
	public static function resolve_posted_variation( array $item, array $attributes ) {

		$selector = is_array( $item['variation_selector'] ?? null ) ? $item['variation_selector'] : array();

		if ( empty( $selector['variations'] ) || empty( $attributes ) ) {
			return null;
		}

		// Every open axis or none: a half-answered unit would silently match on the answered axis.
		foreach ( self::open_axes( $item ) as $axis ) {
			if ( '' === (string) ( $attributes[ (string) ( $axis['slug'] ?? '' ) ] ?? '' ) ) {
				return null;
			}
		}

		return Variation_Selector_Builder::match_variation( (array) $selector['variations'], $attributes );
	}

	/**
	 * The axes of a pool candidate that the shopper is the one to settle.
	 *
	 * Open means the selector left it unfixed; the row partial uses the same test.
	 *
	 * @param array $item Pool candidate.
	 * @return array<int, array<string, mixed>>
	 */
	public static function open_axes( array $item ): array {

		$selector = is_array( $item['variation_selector'] ?? null ) ? $item['variation_selector'] : array();

		if ( empty( $selector['variations'] ) ) {
			return array();
		}

		return array_values(
			array_filter(
				(array) ( $selector['attributes'] ?? array() ),
				static function ( $axis ): bool {
					return is_array( $axis ) && empty( $axis['is_fixed'] );
				}
			)
		);
	}

	/**
	 * Strip an optional section prefix off a posted item key.
	 *
	 * @param string $key Posted key, `<product>-<variation>` or `s<section>-<product>-<variation>`.
	 * @return string
	 */
	private static function normalize_posted_key( string $key ): string {

		if ( 0 === strpos( $key, 's' ) && preg_match( '/^s\d+-(\d+-\d+)$/', $key, $matches ) ) {
			return $matches[1];
		}

		return $key;
	}

	/**
	 * The section a posted key was rendered inside, or 0 for a flat-pool row.
	 *
	 * @param string $key Posted key, `<product>-<variation>` or `s<section>-<product>-<variation>`.
	 * @return int
	 */
	private static function posted_section_id( string $key ): int {

		if ( 0 === strpos( $key, 's' ) && preg_match( '/^s(\d+)-\d+-\d+$/', $key, $matches ) ) {
			return (int) $matches[1];
		}

		return 0;
	}

	/**
	 * Collapse a selection to one quantity per pool candidate.
	 *
	 * One candidate posted from two sections becomes one line with summed quantities. A chosen
	 * variation is stamped as `<pool key>@<variation>`; a row with nothing chosen stays a plain integer.
	 *
	 * @param array $selected Resolved selection.
	 * @return array<string, int|array{quantity: int, variation_id: int, attributes: array<string, string>}>
	 */
	private static function collapse_selection( array $selected ): array {

		$collapsed = array();

		foreach ( $selected as $row ) {

			$chosen   = is_array( $row['chosen'] ?? null ) ? $row['chosen'] : array();
			$quantity = (int) $row['quantity'];
			$key      = (string) $row['key'];

			// A chosen row's key always carries the suffix, so the two shapes never collide.
			if ( empty( $chosen['variation_id'] ) ) {
				$collapsed[ $key ] = (int) ( $collapsed[ $key ] ?? 0 ) + $quantity;
				continue;
			}

			// The suffix includes the chosen attributes (the "Any" axis case); `pool_key()` strips from the `@`.
			$key .= '@' . (int) $chosen['variation_id'] . '-' . self::attributes_hash( (array) ( $chosen['attributes'] ?? array() ) );

			if ( isset( $collapsed[ $key ] ) && is_array( $collapsed[ $key ] ) ) {
				$collapsed[ $key ]['quantity'] += $quantity;
				continue;
			}

			$collapsed[ $key ] = array(
				'quantity'     => $quantity,
				'variation_id' => (int) $chosen['variation_id'],
				'attributes'   => (array) ( $chosen['attributes'] ?? array() ),
			);
		}

		return $collapsed;
	}

	/**
	 * Sum the selection into one item count per section.
	 *
	 * The collapsed selection loses this figure, which `per_section` gifts need. Flat-pool rows count toward no section.
	 *
	 * @param array $selected Resolved selection.
	 * @return array<int, int>
	 */
	private static function collapse_section_quantities( array $selected ): array {

		$quantities = array();

		foreach ( $selected as $row ) {

			$section_id = (int) ( $row['section_id'] ?? 0 );

			if ( $section_id < 1 ) {
				continue;
			}

			$quantities[ $section_id ] = (int) ( $quantities[ $section_id ] ?? 0 ) + (int) $row['quantity'];
		}

		return $quantities;
	}

	/**
	 * A short, order-independent fingerprint of one unit's chosen attribute values.
	 *
	 * @param array $attributes `slug => value` pairs.
	 * @return string
	 */
	private static function attributes_hash( array $attributes ): string {

		if ( empty( $attributes ) ) {
			return 'none';
		}

		ksort( $attributes );

		return substr( md5( (string) wp_json_encode( $attributes ) ), 0, 8 );
	}

	/**
	 * Refuse an add that meets none of the campaign's thresholds, or picks an out-of-stock item.
	 *
	 * @param array $selected   Resolved selection, from read_posted_selection().
	 * @param array $view_model Mix match view model.
	 * @return bool False when refused, and a notice has been added.
	 */
	private static function validate_selection( array $selected, array $view_model ): bool {

		foreach ( $selected as $row ) {

			// Open axis unanswered: refuse by name, as the no-JavaScript path has no client check.
			$open_axes = self::open_axes( (array) $row['item'] );

			if ( ! empty( $open_axes ) && empty( $row['chosen'] ) ) {

				$labels = array();

				foreach ( $open_axes as $axis ) {
					$labels[] = (string) ( $axis['label'] ?? $axis['slug'] ?? '' );
				}

				wc_add_notice(
					sprintf(
						/* translators: 1: comma-separated attribute names, e.g. "Size, Colour". 2: product name. */
						esc_html__( 'Choose %1$s for %2$s before adding this mix.', 'revenue' ),
						esc_html( implode( ', ', $labels ) ),
						esc_html( (string) ( $row['item']['name'] ?? '' ) )
					),
					'error'
				);
				return false;
			}

			// Refuse here, not drop at expansion: the price already includes this row.
			if ( ! Wow_Mix_Match_Cart::is_addable( (array) $row['item'] ) ) {
				wc_add_notice(
					sprintf(
						/* translators: %s: product name. */
						esc_html__( '%s is not available to add right now.', 'revenue' ),
						esc_html( (string) ( $row['item']['name'] ?? '' ) )
					),
					'error'
				);
				return false;
			}

			if ( empty( $row['item']['is_in_stock'] ) ) {
				wc_add_notice(
					sprintf(
						/* translators: %s: product name. */
						esc_html__( '%s is currently out of stock and cannot be added.', 'revenue' ),
						esc_html( (string) ( $row['item']['name'] ?? '' ) )
					),
					'error'
				);
				return false;
			}
		}

		$total = array_sum( wp_list_pluck( $selected, 'quantity' ) );

		if ( $total < 1 ) {
			wc_add_notice( esc_html__( 'Choose at least one product to build this mix.', 'revenue' ), 'error' );
			return false;
		}

		// One met threshold is enough (rule, ladder stage, or section minimum); the JS unlocks the button the same way.
		if ( self::meets_any_threshold( $selected, $total, $view_model ) ) {
			return true;
		}

		// Over-ceiling fails the other way, so quoting the floor would mislead. Only a global ceiling has one number.
		if ( self::exceeds_range_ceiling( $selected, $total, $view_model ) ) {

			$ceiling = self::range_ceiling( $view_model );

			wc_add_notice(
				$ceiling > 0
					? sprintf(
						/* translators: %d: maximum item count. */
						esc_html__( 'Choose at most %d items to build this mix.', 'revenue' ),
						$ceiling
					)
					: esc_html__( 'One of your sections holds more items than it allows. Remove a few and try again.', 'revenue' ),
				'error'
			);

			return false;
		}

		$is_fixed = 'fixed_quantity' === (string) ( self::discount_rule( $view_model )['based_on'] ?? '' );

		wc_add_notice(
			sprintf(
				$is_fixed
					/* translators: %d: exact item count. */
					? esc_html__( 'Choose exactly %d items to build this mix.', 'revenue' )
					/* translators: %d: minimum item count. */
					: esc_html__( 'Choose at least %d items to build this mix.', 'revenue' ),
				self::lowest_threshold( $view_model )
			),
			'error'
		);

		return false;
	}

	/**
	 * The count a `quantity_range` rule caps the whole mix at, 0 when nothing caps it.
	 *
	 * A ladder is exempt and `per_section` caps each section instead. Mirrored by `$quantity_cap` in `template1.php`.
	 *
	 * @param array $view_model Mix match view model.
	 * @return int
	 */
	private static function range_ceiling( array $view_model ): int {

		$rule = self::discount_rule( $view_model );

		if ( 'quantity_range' !== (string) ( $rule['based_on'] ?? '' )
			|| ! Rules::has_range_ceiling_type( (string) ( $rule['type'] ?? '' ) ) ) {
			return 0;
		}

		return max( 0, (int) ( $rule['tiers'][0]['max'] ?? 0 ) );
	}

	/**
	 * Whether a selection has walked past the ceiling its rule describes.
	 *
	 * The chooser JS blocks this first; this refuses a hand-posted one.
	 *
	 * @param array $selected   Resolved selection.
	 * @param int   $total      Total items selected.
	 * @param array $view_model Mix match view model.
	 * @return bool
	 */
	private static function exceeds_range_ceiling( array $selected, int $total, array $view_model ): bool {

		$rule = self::discount_rule( $view_model );

		if ( 'quantity_range' !== (string) ( $rule['based_on'] ?? '' ) ) {
			return false;
		}

		$ceiling = self::range_ceiling( $view_model );

		if ( $ceiling > 0 ) {
			return $total > $ceiling;
		}

		if ( ! Rules::is_per_section_type( (string) ( $rule['type'] ?? '' ) ) ) {
			return false;
		}

		$counts = self::collapse_section_quantities( $selected );

		foreach ( (array) ( $view_model['sections'] ?? array() ) as $section ) {

			$section_ceiling = (int) ( $section['max'] ?? 0 );
			$id              = (int) ( $section['id'] ?? 0 );

			if ( $section_ceiling > 0 && (int) ( $counts[ $id ] ?? 0 ) > $section_ceiling ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a selection has met at least one of the campaign's thresholds.
	 *
	 * @param array $selected   Resolved selection.
	 * @param int   $total      Total items selected.
	 * @param array $view_model Mix match view model.
	 * @return bool
	 */
	private static function meets_any_threshold( array $selected, int $total, array $view_model ): bool {

		$rule = is_array( $view_model['quantity_rule'] ?? null )
			? $view_model['quantity_rule']
			: Mix_Match_Product_Campaign::normalize_quantity_rule( array() );

		$discount_rule = self::discount_rule( $view_model );
		$based_on      = (string) ( $discount_rule['based_on'] ?? '' );
		$thresholds    = self::tier_thresholds( $view_model );

		// A `fixed_quantity` rule with its own stage is the whole gate; the floor and sections are no alternate way in.
		$is_fixed_global = 'fixed_quantity' === $based_on && ! empty( $thresholds );

		// A range's top is a ceiling too, so nothing below may wave through an overshoot.
		if ( self::exceeds_range_ceiling( $selected, $total, $view_model ) ) {
			return false;
		}

		// `min` is a floor, not a ceiling: adding past it is fine.
		if ( ! $is_fixed_global && $total >= max( 1, (int) ( $rule['min'] ?? 1 ) ) ) {
			return true;
		}

		foreach ( $thresholds as $threshold ) {
			if ( Mix_Match_Product_Campaign::threshold_met( $total, $threshold, $based_on ) ) {
				return true;
			}
		}

		if ( $is_fixed_global ) {
			return false;
		}

		// A money ladder is weighed against the pre-discount cost.
		$regular = self::threshold_total( $selected );

		foreach ( self::amount_thresholds( $view_model ) as $threshold ) {
			if ( Mix_Match_Product_Campaign::threshold_met( $regular, $threshold, 'minimum_amount' ) ) {
				return true;
			}
		}

		$is_amount = 'minimum_amount' === $based_on;
		if ( $is_amount && null === Rules::section_pricing( (string) ( $discount_rule['type'] ?? '' ) ) ) {
			return false;
		}

		$values = $is_amount ? self::section_amounts( $selected ) : self::collapse_section_quantities( $selected );

		foreach ( (array) ( $view_model['sections'] ?? array() ) as $section ) {

			$min = (float) ( $section['min'] ?? 0 );
			$id  = (int) ( $section['id'] ?? 0 );

			if ( Mix_Match_Product_Campaign::threshold_met( $values[ $id ] ?? 0, $min, $based_on ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Ladder stage thresholds, in items; empty when the ladder is measured in money.
	 *
	 * @param array $view_model Mix match view model.
	 * @return array<int, int>
	 */
	private static function tier_thresholds( array $view_model ): array {

		$rule = self::discount_rule( $view_model );

		if ( self::is_amount_based( $rule ) ) {
			return array();
		}

		$thresholds = array();

		foreach ( (array) ( $rule['tiers'] ?? array() ) as $tier ) {

			$min = (int) ( $tier['min'] ?? 0 );

			if ( $min > 0 ) {
				$thresholds[] = $min;
			}
		}

		return $thresholds;
	}

	/**
	 * Ladder stage thresholds, in money -- empty when the ladder is measured in items.
	 *
	 * @param array $view_model Mix match view model.
	 * @return array<int, float>
	 */
	private static function amount_thresholds( array $view_model ): array {

		$rule = self::discount_rule( $view_model );

		if ( ! self::is_amount_based( $rule ) ) {
			return array();
		}

		$thresholds = array();

		foreach ( (array) ( $rule['tiers'] ?? array() ) as $tier ) {

			$min = (float) ( $tier['min'] ?? 0 );

			if ( $min > 0 ) {
				$thresholds[] = $min;
			}
		}

		return $thresholds;
	}

	/**
	 * The campaign's discount rule, normalized.
	 *
	 * The fallback covers a product priced outside the template-data path.
	 *
	 * @param array $view_model Mix match view model.
	 * @return array
	 */
	private static function discount_rule( array $view_model ): array {

		return is_array( $view_model['discount_rule'] ?? null )
			? $view_model['discount_rule']
			: Mix_Match_Product_Campaign::normalize_discount_rule( array() );
	}

	/**
	 * Whether a discount rule measures its stages in money rather than in items.
	 *
	 * @param array $rule Normalized discount rule.
	 * @return bool
	 */
	private static function is_amount_based( array $rule ): bool {
		return 'minimum_amount' === (string) ( $rule['based_on'] ?? '' );
	}

	/**
	 * What a selection costs before the campaign discounted it.
	 *
	 * Money thresholds read this, not the offered total, or a qualifying mix could fall under its own target.
	 *
	 * @param array $selected Resolved selection.
	 * @return float
	 */
	private static function regular_total( array $selected ): float {

		$total = 0.0;

		foreach ( $selected as $row ) {
			$total += (float) ( $row['item']['unit_regular'] ?? 0 ) * (int) $row['quantity'];
		}

		return $total;
	}

	/**
	 * What a selection costs on the tax basis the shopper sees, for money thresholds.
	 *
	 * The shop display setting decides the basis. Without tax this equals `regular_total()`.
	 *
	 * @param array $selected Resolved selection.
	 * @return float
	 */
	private static function threshold_total( array $selected ): float {

		$total = 0.0;

		foreach ( $selected as $row ) {
			$total += self::display_line_regular( (array) $row['item'], (int) $row['quantity'] );
		}

		return round( $total, wc_get_price_decimals() );
	}

	/**
	 * Sum displayed prices before discounts, while section and variation IDs are still available.
	 *
	 * @param array $selected Resolved selection.
	 * @return array<int, float>
	 */
	public static function section_amounts( array $selected ): array {
		$amounts = array();
		foreach ( $selected as $row ) {
			$id = (int) ( $row['section_id'] ?? 0 );
			if ( $id > 0 ) {
				$amounts[ $id ] = ( $amounts[ $id ] ?? 0.0 ) + self::display_line_regular( $row['item'], (int) $row['quantity'] );
			}
		}
		foreach ( $amounts as $id => $amount ) {
			$amounts[ $id ] = round( $amount, wc_get_price_decimals() );
		}
		return $amounts;
	}

	/**
	 * One line's pre-discount price on the displayed tax basis.
	 *
	 * Priced as a whole line, not unit by unit, so per-unit rounding (12.384 to 12.38) never leaks into the sum.
	 *
	 * @param array $item Pool item (view model row).
	 * @param int   $qty  Line quantity.
	 * @return float
	 */
	public static function display_line_regular( array $item, int $qty ): float {

		$unit = (float) ( $item['unit_regular'] ?? 0 );

		if ( ! wc_tax_enabled() ) {
			return $unit * $qty;
		}

		$id = (int) ( $item['variation_id'] ?? 0 );

		if ( ! $id ) {
			$id = (int) ( $item['variation_selector']['default_id'] ?? 0 );
		}

		$product = wc_get_product( $id ? $id : (int) ( $item['product_id'] ?? 0 ) );

		if ( ! $product instanceof \WC_Product ) {
			return $unit * $qty;
		}

		return (float) wc_get_price_to_display(
			$product,
			array(
				'price' => $unit,
				'qty'   => $qty,
			)
		);
	}

	/**
	 * The smallest count that would have qualified, for the refusal notice.
	 *
	 * @param array $view_model Mix match view model.
	 * @return int
	 */
	private static function lowest_threshold( array $view_model ): int {

		$rule = is_array( $view_model['quantity_rule'] ?? null )
			? $view_model['quantity_rule']
			: Mix_Match_Product_Campaign::normalize_quantity_rule( array() );

		$thresholds = self::tier_thresholds( $view_model );

		// Under a `fixed_quantity` stage there is no lower number to quote.
		if ( 'fixed_quantity' === (string) ( self::discount_rule( $view_model )['based_on'] ?? '' ) && ! empty( $thresholds ) ) {
			return max( 1, (int) min( $thresholds ) );
		}

		$candidates = array_merge(
			array( max( 1, (int) ( $rule['min'] ?? 1 ) ) ),
			$thresholds
		);

		if ( self::is_amount_based( self::discount_rule( $view_model ) ) ) {
			return max( 1, (int) min( $candidates ) );
		}

		foreach ( (array) ( $view_model['sections'] ?? array() ) as $section ) {

			$min = (int) ( $section['min'] ?? 0 );

			if ( $min > 0 ) {
				$candidates[] = $min;
			}
		}

		return max( 1, (int) min( $candidates ) );
	}

	/**
	 * Price a validated selection server-side.
	 *
	 * Unit prices come from the view model, never the POST. The ladder applies only when not pricing per line
	 * (that discount is already in `unit_offered`); section pricing assembles the total per section.
	 *
	 * @param array $selected   Resolved selection.
	 * @param int   $product_id Product ID, to resolve the campaign's own settings.
	 * @param array $view_model Mix match view model.
	 * @return array{total_regular: float, total_offered: float, total_threshold: float, section_amounts: array}|null Null when nothing was selected.
	 */
	private static function price_selection( array $selected, int $product_id, array $view_model ) {

		if ( empty( $selected ) ) {
			return null;
		}

		$total_regular = 0.0;
		$total_offered = 0.0;
		$quantity      = 0;

		foreach ( $selected as $row ) {
			$item           = $row['item'];
			$row_quantity   = (int) $row['quantity'];
			$quantity      += $row_quantity;
			$total_regular += (float) ( $item['unit_regular'] ?? 0 ) * $row_quantity;
			$total_offered += (float) ( $item['unit_offered'] ?? 0 ) * $row_quantity;
		}

		$discount_rule = is_array( $view_model['discount_rule'] ?? null )
			? $view_model['discount_rule']
			: Mix_Match_Product_Campaign::normalize_discount_rule( array() );

		$sections = array_values( (array) ( $view_model['sections'] ?? array() ) );

		$section_pricing = Rules::section_pricing( (string) ( $discount_rule['type'] ?? 'no_discount' ) );
		$total_threshold = self::threshold_total( $selected );

		if ( null !== $section_pricing ) {

			if ( ! empty( $sections ) ) {
				$total_offered = $section_pricing->selection_total( $selected, $sections, (string) ( $discount_rule['based_on'] ?? '' ) );
			}
		} elseif ( self::is_global_ladder( $product_id ) ) {
			// Tier decided on the basis the product page showed.
			$total_offered = self::apply_discount_ladder( $total_offered, $quantity, $discount_rule, $total_threshold );
		}

		return array(
			'total_regular'   => max( 0.0, $total_regular ),
			'total_offered'   => max( 0.0, $total_offered ),
			'total_threshold' => max( 0.0, $total_threshold ),
			'section_amounts' => null !== $section_pricing && self::is_amount_based( $discount_rule ) ? self::section_amounts( $selected ) : array(),
		);
	}

	/**
	 * Whether the ladder applies to the mix total (`all_product`) rather than per line (`specific_product`).
	 *
	 * Read from `offer_on`; inferring it from unit price equality breaks when a discount value is zero.
	 *
	 * @param int $product_id Wow Mix Match product ID.
	 * @return bool
	 */
	private static function is_global_ladder( int $product_id ): bool {

		$campaign_id = Campaigns_DB::instance()->get_campaign_id_by_product_id( $product_id );

		if ( ! $campaign_id ) {
			return false;
		}

		$campaign = revenue()->get_campaign_data( $campaign_id );
		$settings = is_array( $campaign['campaign_settings'] ?? null ) ? $campaign['campaign_settings'] : array();

		return 'specific_product' !== (string) ( $settings['offer_on'] ?? 'all_product' );
	}

	/**
	 * Apply the discount rule's matched stage to a total.
	 *
	 * Deliberate duplicate of `Wow_Mix_Match_Price_Sync::apply_tier()`; keep them in lockstep.
	 *
	 * @param float $total    Candidate total, before the ladder.
	 * @param int   $quantity Item count in the candidate mix.
	 * @param array $rule     Normalized discount rule.
	 * @param float $regular  Pre-discount total, what a money threshold is read against.
	 * @return float
	 */
	private static function apply_discount_ladder( float $total, int $quantity, array $rule, float $regular ): float {

		$tiers = (array) ( $rule['tiers'] ?? array() );

		if ( empty( $tiers ) ) {
			return $total;
		}

		$value   = self::is_amount_based( $rule ) ? $regular : (float) $quantity;
		$matched = null;

		foreach ( $tiers as $tier ) {

			if ( Mix_Match_Product_Campaign::threshold_met( $value, (float) ( $tier['min'] ?? 0 ), (string) ( $rule['based_on'] ?? '' ) ) ) {
				$matched = $tier;
			}
		}

		if ( null === $matched ) {
			return $total;
		}

		return Campaign_Pricing_Util::calculate_discounted_price(
			$total,
			(string) ( $matched['discount_type'] ?? 'no_discount' ),
			(float) ( $matched['discount_value'] ?? 0 )
		);
	}

	/**
	 * Stamp the server-computed price onto its cart line, every totals pass.
	 *
	 * `WC_Cart` re-derives line prices on every `before_calculate_totals`. Priority 20: after core's recompute.
	 *
	 * @param \WC_Cart $cart Cart instance.
	 * @return void
	 */
	public static function apply_computed_price( $cart ) {

		if ( ! ( $cart instanceof \WC_Cart ) ) {
			return;
		}

		foreach ( $cart->get_cart() as $cart_item ) {

			if ( ! isset( $cart_item[ self::PRICE_META_KEY ] ) || ! ( $cart_item['data'] instanceof \WC_Product ) ) {
				continue;
			}

			$price = (float) $cart_item[ self::PRICE_META_KEY ];

			// Lines added before the regular total was stored keep the synced baseline.
			if ( isset( $cart_item[ self::REGULAR_META_KEY ] ) ) {
				$regular = max( $price, (float) $cart_item[ self::REGULAR_META_KEY ] );

				$cart_item['data']->set_regular_price( $regular );
				$cart_item['data']->set_sale_price( $regular > $price ? $price : '' );
			}

			$cart_item['data']->set_price( $price );
		}
	}
}
