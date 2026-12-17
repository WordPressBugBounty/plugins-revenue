<?php
/**
 * Wow Bundle frontend / add-to-cart.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Products\Wow_Bundle;

use Revenue\Includes\Products\Product_Type_Registrar;
use Revenue\Includes\Templates\Template_Locator;
use Revenue\Includes\Templates\Template_Data\Bundle_Product_Template_Data;
use Revenue\Includes\Utils\Variation_Selector_Builder;
use Revenue\Includes\Utils\Campaign_HTML;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the single-product purchase area and the add-to-cart POST handler for `wow_bundle`.
 *
 * Core fires `woocommerce_{type}_add_to_cart` with no fallback, so an unregistered type renders no
 * purchase area. The own handler keeps the server-side price recompute (D-008) on an explicit seam.
 *
 * @see docs/campaigns/bundle-product/README.md Part E, step 1.6.
 */
class Wow_Bundle_Frontend {

	/**
	 * Form field carrying which optional upsells the customer ticked.
	 *
	 * `revx_bundle_extra_optin[extra][<row index>]`, `1` or `0`. Separate from the variation field
	 * because a declined upsell can still have a variation chosen.
	 */
	const OPT_IN_FIELD = 'revx_bundle_extra_optin';

	/**
	 * Form field carrying how many units of each upsell the customer asked for.
	 *
	 * `revx_bundle_extra_qty[extra][<row index>]`, units per bundle. Separate from the opt-in field
	 * because a row can be raised then unticked. Clamped to the campaign's quantity as a floor.
	 */
	const EXTRA_QTY_FIELD = 'revx_bundle_extra_qty';

	/**
	 * Most units of one upsell a single bundle may carry.
	 *
	 * Matches the quantity-selector component's default `max`.
	 */
	const EXTRA_QTY_MAX = 999;

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_' . Product_Type_Registrar::PRODUCT_TYPE . '_add_to_cart', array( __CLASS__, 'render_bundle_contents' ), 25 );
		add_action( 'woocommerce_' . Product_Type_Registrar::PRODUCT_TYPE . '_add_to_cart', array( __CLASS__, 'render_add_to_cart' ), 30 );
		add_action( 'woocommerce_before_add_to_cart_button', array( __CLASS__, 'render_selection_fields' ) );
		add_action( 'woocommerce_add_to_cart_handler_' . Product_Type_Registrar::PRODUCT_TYPE, array( __CLASS__, 'handle_add_to_cart' ) );
		add_filter( 'wooaa_ignore_classes', array( __CLASS__, 'skip_wpc_ajax_add_to_cart' ) );
		add_filter( 'woocommerce_product_single_add_to_cart_text', array( __CLASS__, 'single_add_to_cart_text' ), 10, 2 );
		add_filter( 'woocommerce_product_is_in_stock', array( __CLASS__, 'filter_is_in_stock' ), 10, 2 );
	}

	/**
	 * Memoized constituent stock verdict, keyed by bundle product ID.
	 *
	 * @var array<int, bool>
	 */
	private static $constituent_stock = array();

	/**
	 * A bundle is only as available as the rows it always adds.
	 *
	 * Reported through `is_in_stock()` so core prints the stock message and skips the form.
	 *
	 * @param bool      $in_stock Stock verdict so far.
	 * @param \WC_Product $product Product being asked about.
	 * @return bool
	 */
	public static function filter_is_in_stock( $in_stock, $product ) {

		if ( ! $in_stock || ! ( $product instanceof \WC_Product ) || ! $product->is_type( Product_Type_Registrar::PRODUCT_TYPE ) ) {
			return $in_stock;
		}

		return self::constituents_in_stock( (int) $product->get_id() );
	}

	/**
	 * Whether every constituent of a bundle can still be supplied.
	 *
	 * Only the bundle's own products count; an exhausted gift or upsell is dropped from the view model.
	 *
	 * @param int $product_id Wow Bundle product ID.
	 * @return bool
	 */
	private static function constituents_in_stock( $product_id ) {

		$product_id = absint( $product_id );

		if ( isset( self::$constituent_stock[ $product_id ] ) ) {
			return self::$constituent_stock[ $product_id ];
		}

		// Seeded first: building the view model reads stock, and must not re-ask this filter for the same bundle.
		self::$constituent_stock[ $product_id ] = true;

		$view_model = Bundle_Product_Template_Data::build_for_product( $product_id );

		if ( ! is_array( $view_model ) ) {
			return true;
		}

		$rows = array_values( (array) ( $view_model['items'] ?? array() ) );

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			if ( empty( $row['is_in_stock'] ) ) {
				self::$constituent_stock[ $product_id ] = false;
				break;
			}
		}

		return self::$constituent_stock[ $product_id ];
	}

	/**
	 * Carry the customer's variation choices into the add-to-cart POST.
	 *
	 * The selects render outside the form (priority 25 vs 30); these hidden fields are the inside half,
	 * kept in sync by `bundle-product.js`. `revx_bundle_row_product` detects a campaign edited between
	 * render and submit.
	 *
	 * @return void
	 */
	public static function render_selection_fields() {

		global $product;

		if ( ! ( $product instanceof \WC_Product ) || ! $product->is_type( Product_Type_Registrar::PRODUCT_TYPE ) ) {
			return;
		}

		$view_model = Bundle_Product_Template_Data::build_for_product( $product->get_id() );

		if ( ! is_array( $view_model ) ) {
			return;
		}

		$scopes = array(
			'item'  => array_values( (array) ( $view_model['items'] ?? array() ) ),
			'extra' => array_values( (array) ( $view_model['extras'] ?? array() ) ),
		);

		echo '<div class="rev-bp-selection-fields" data-revx-role="bundle-selection-fields">';

		foreach ( $scopes as $scope => $rows ) {
			foreach ( $rows as $row_index => $row ) {

				/**
				 * Render extension fields for a bundle selection row.
				 *
				 * @param string $scope     Selection scope.
				 * @param int    $row_index Row index.
				 * @param array  $row       View-model row.
				 */
				do_action(
					'revenue_wow_bundle_selection_row_fields',
					$scope,
					(int) $row_index,
					$row
				);

				$default = (int) ( $row['variation_selector']['default_id'] ?? 0 );

				if ( ! $default ) {
					continue;
				}

				printf(
					'<input type="hidden" name="revx_bundle_row_product[%1$s][%2$s]" value="%3$s" />',
					esc_attr( $scope ),
					esc_attr( (string) (int) $row_index ),
					esc_attr( (string) (int) ( $row['product_id'] ?? 0 ) )
				);

				$quantity = max( 1, (int) ( $row['quantity'] ?? 1 ) );
				$axes     = (array) ( $row['variation_selector']['attributes'] ?? array() );

				for ( $unit = 0; $unit < $quantity; $unit++ ) {
					foreach ( $axes as $axis ) {

						$slug = (string) ( $axis['slug'] ?? '' );

						if ( '' === $slug ) {
							continue;
						}

						printf(
							'<input type="hidden" data-revx-role="bundle-selection-field" data-scope="%1$s" data-row-index="%2$s" data-unit-index="%3$s" data-attribute-slug="%4$s" name="revx_bundle_variation[%1$s][%2$s][%3$s][%4$s]" value="%5$s" />',
							esc_attr( $scope ),
							esc_attr( (string) (int) $row_index ),
							esc_attr( (string) (int) $unit ),
							esc_attr( $slug ),
							esc_attr( (string) ( $axis['value'] ?? '' ) )
						);
					}
				}
			}
		}

		echo '</div>';
	}

	/**
	 * Apply the campaign's configured button label to the single-product button.
	 *
	 * A filter, not a product override: campaign-owned settings stay off the product object (Part B).
	 *
	 * @param string       $text    Default label.
	 * @param \WC_Product  $product Product being rendered.
	 * @return string
	 */
	public static function single_add_to_cart_text( $text, $product = null ) {

		if ( ! ( $product instanceof \WC_Product ) || ! $product->is_type( Product_Type_Registrar::PRODUCT_TYPE ) ) {
			return $text;
		}

		$view_model = Bundle_Product_Template_Data::build_for_product( $product->get_id() );
		$configured = is_array( $view_model ) ? trim( (string) ( $view_model['text_settings']['button_text'] ?? '' ) ) : '';

		return '' !== $configured ? $configured : $text;
	}

	/**
	 * Render the "what's in this bundle" list.
	 *
	 * Separate callback so a theme can reorder it. Rendered even when not purchasable, so contents stay visible.
	 *
	 * @return void
	 */
	public static function render_bundle_contents() {

		global $product;

		if ( ! ( $product instanceof \WC_Product ) || ! $product->is_type( Product_Type_Registrar::PRODUCT_TYPE ) ) {
			return;
		}

		$view_model = Bundle_Product_Template_Data::build_for_product( $product->get_id() );

		if ( ! is_array( $view_model ) ) {
			return;
		}

		$campaign = array(
			'campaign_type' => 'bundle_product',
			'id'            => (int) ( $view_model['campaign_id'] ?? 0 ),
			'placement'     => 'own_product_page',
		);

		$file_path = Template_Locator::get_campaign_path( $campaign, 'inpage', 'bundle-product' );

		if ( ! is_string( $file_path ) || ! file_exists( $file_path ) ) {
			return;
		}

		do_action( 'revenue_campaign_type_rendered', 'bundle_product', $campaign, array() );

		include $file_path;
	}

	/**
	 * Render the single-product purchase area.
	 *
	 * @return void
	 */
	public static function render_add_to_cart() {

		global $product;

		if ( ! ( $product instanceof \WC_Product ) ) {
			return;
		}

		if ( $product->is_purchasable() ) {
			// Core's generic template, reused on purpose (see the class docblock).
			wc_get_template( 'single-product/add-to-cart/simple.php' );
			return;
		}

		// Every Wow Bundle is in this state until the price rollup writes a price (`is_purchasable()` is false on an empty _price).
		echo wp_kses( wc_get_stock_html( $product ), Campaign_HTML::allowed_tags() );

		echo '<p class="wow-bundle-unavailable">' . esc_html__( 'This bundle is not available for purchase yet.', 'revenue' ) . '</p>';

		// Tell the store manager why, rather than leaving a blank area.
		if ( current_user_can( 'manage_woocommerce' ) ) {
			echo '<p class="wow-bundle-unavailable-reason">' . esc_html__( 'Visible to store managers only: this product has no price yet because it is not linked to a bundle, or the bundle has not synced its price.', 'revenue' ) . '</p>';
		}
	}

	/**
	 * Keep WPC AJAX Add to Cart off the bundle button.
	 *
	 * Its request never reaches `handle_add_to_cart()`, so the chosen variations would be lost. Matched by the
	 * selection fields, because a custom product template may not print the product type class.
	 *
	 * @param array $selectors Button selectors that plugin ignores.
	 * @return array
	 */
	public static function skip_wpc_ajax_add_to_cart( $selectors ) {

		$selectors   = (array) $selectors;
		$selectors[] = 'form.cart:has([data-revx-role="bundle-selection-fields"]) .single_add_to_cart_button';

		return $selectors;
	}

	/**
	 * Handle the add-to-cart form POST.
	 *
	 * Mirrors `WC_Form_Handler::add_to_cart_handler_simple()`, plus the redirect/message handling core
	 * skips for a custom handler. The product id is read from `$_REQUEST` as core does.
	 *
	 * Bypassed on the AJAX path; inert only because `supports('ajax_add_to_cart')` is false in
	 * WC_Product_Wow_Bundle, so the two must change together.
	 *
	 * @param string|bool $url Redirect URL, or false.
	 * @return void
	 */
	public static function handle_add_to_cart( $url = false ) {

		if ( ! isset( $_REQUEST['add-to-cart'] ) || ! is_numeric( sanitize_text_field( wp_unslash( $_REQUEST['add-to-cart'] ) ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce add-to-cart link has no nonce; id cast with absint or checked numeric
			return;
		}

		$product_id = absint( wp_unslash( $_REQUEST['add-to-cart'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce add-to-cart link has no nonce; id cast with absint or checked numeric
		$quantity   = empty( $_REQUEST['quantity'] ) ? 1 : wc_stock_amount( sanitize_text_field( wp_unslash( $_REQUEST['quantity'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce add-to-cart link has no nonce; id cast with absint or checked numeric

		if ( ! self::validate_posted_selection( $product_id ) ) {
			return;
		}

		$configurations = self::read_posted_configurations( $product_id, (int) $quantity );

		Wow_Bundle_Cart::set_pending_configurations( $configurations );

		$passed_validation = apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, $quantity );

		Wow_Bundle_Cart::clear_pending_configurations();

		if ( ! $passed_validation ) {
			return;
		}

		// One add per distinct configuration: `generate_cart_id()` hashes the item data, so each gets its own row and price.
		$added = 0;

		foreach ( $configurations as $configuration ) {

			$configuration_quantity = max( 1, (int) ( $configuration['quantity'] ?? 1 ) );

			$key = WC()->cart->add_to_cart(
				$product_id,
				$configuration_quantity,
				0,
				array(),
				empty( $configuration['selection'] )
					? array()
					: array( Wow_Bundle_Cart::SELECTION_KEY => $configuration['selection'] )
			);

			// Core returns the key even when `cascade_children()` pulled the parent back out.
			if ( false !== $key && isset( WC()->cart->cart_contents[ $key ] ) ) {
				$added += $configuration_quantity;
			}
		}

		if ( ! $added ) {
			return;
		}

		$quantity = $added;

		wc_add_to_cart_message( array( $product_id => $quantity ), true );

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
	 * Refuse an add that leaves one of the customer's choices unanswered.
	 *
	 * An unanswered "Any size" axis must not be defaulted (a warehouse guess). Campaign-pinned axes
	 * (`is_fixed`) are skipped. `bundle-product.js` checks first; this is the second line of defence.
	 * Checks one bundle's worth of units: every bundle being added shares the same choices.
	 *
	 * @param int $product_id Wow Bundle product ID.
	 * @return bool False when something was left unanswered, and a notice has been added.
	 */
	private static function validate_posted_selection( $product_id ) {

		$view_model = Bundle_Product_Template_Data::build_for_product( $product_id );

		if ( ! is_array( $view_model ) ) {
			return true;
		}

		$posted = isset( $_POST['revx_bundle_variation'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce add-to-cart form has no nonce; values are cast and resolved against the campaign
			? (array) map_deep( wp_unslash( $_POST['revx_bundle_variation'] ), 'sanitize_text_field' ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce add-to-cart form has no nonce; values are cast and resolved against the campaign
			: array();

		$scopes = array(
			'item'  => array_values( (array) ( $view_model['items'] ?? array() ) ),
			'extra' => array_values( (array) ( $view_model['extras'] ?? array() ) ),
		);

		$opted      = self::read_posted_opt_ins();
		$quantities = self::read_posted_extra_quantities();
		$missing    = array();

		foreach ( $scopes as $scope => $rows ) {
			foreach ( $rows as $row_index => $row ) {

				if ( empty( $row['variation_selector']['variations'] ) ) {
					continue;
				}

				/**
				 * Whether a bundle row participates in the posted selection.
				 *
				 * @param bool   $selected  Whether the row participates.
				 * @param array  $row       View-model row.
				 * @param string $scope     Selection scope.
				 * @param int    $row_index Row index.
				 * @param array  $opted     Posted selections.
				 */
				if ( ! apply_filters(
					'revenue_wow_bundle_row_selected',
					true,
					$row,
					$scope,
					(int) $row_index,
					$opted
				) ) {
					continue;
				}

				$open = array();

				foreach ( (array) ( $row['variation_selector']['attributes'] ?? array() ) as $axis ) {
					if ( empty( $axis['is_fixed'] ) && '' !== (string) ( $axis['slug'] ?? '' ) ) {
						$open[] = (string) $axis['slug'];
					}
				}

				if ( empty( $open ) ) {
					continue;
				}

				$units = self::resolve_extra_quantity( $quantities, $scope, (int) $row_index, (array) $row );

				// Named by settled axes too: a bundle can hold the same product twice on different ones.
				$name   = (string) ( $row['name'] ?? '' );
				$values = array_column( (array) ( $row['attributes'] ?? array() ), 'value' );

				if ( $values ) {
					$name .= ' (' . implode( ', ', $values ) . ')';
				}

				for ( $unit = 0; $unit < $units; $unit++ ) {
					foreach ( $open as $slug ) {
						if ( '' === (string) ( $posted[ $scope ][ $row_index ][ $unit ][ $slug ] ?? '' ) ) {
							$missing[ $name ] = true;
							continue 3;
						}
					}
				}
			}
		}

		if ( empty( $missing ) ) {
			return true;
		}

		wc_add_notice(
			sprintf(
				/* translators: %s: comma-separated product names. */
				esc_html__( 'Choose an option for every item in this bundle: %s.', 'revenue' ),
				esc_html( implode( ', ', array_keys( $missing ) ) )
			),
			'error'
		);

		return false;
	}

	/**
	 * Read the posted variation choices into the one configuration every bundle being added shares.
	 *
	 * The form posts one bundle's worth of units, so the whole quantity lands on a single cart row.
	 * Nothing posted is trusted beyond its shape: `Wow_Bundle_Cart::group_chosen_variations()` re-checks
	 * each ID against the product's children. A failure falls back to the default variation.
	 *
	 * @param int $product_id Wow Bundle product ID.
	 * @param int $quantity   Number of bundles being added.
	 * @return array<int, array{quantity: int, selection: array}>
	 */
	private static function read_posted_configurations( $product_id, $quantity ) {

		$quantity = max( 1, (int) $quantity );
		$fallback = array(
			array(
				'quantity'  => $quantity,
				'selection' => array(),
			),
		);

		$view_model = Bundle_Product_Template_Data::build_for_product( $product_id );

		if ( ! is_array( $view_model ) ) {
			return $fallback;
		}

		$opted      = self::read_posted_opt_ins();
		$quantities = self::read_posted_extra_quantities();

		if ( empty( $_POST['revx_bundle_variation'] ) && empty( $opted ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce add-to-cart form has no nonce; values are cast and resolved against the campaign
			return $fallback;
		}

		$posted = isset( $_POST['revx_bundle_variation'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce add-to-cart form has no nonce; values are cast and resolved against the campaign
			? (array) map_deep( wp_unslash( $_POST['revx_bundle_variation'] ), 'sanitize_text_field' ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce add-to-cart form has no nonce; values are cast and resolved against the campaign
			: array();
		$owners = isset( $_POST['revx_bundle_row_product'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce add-to-cart form has no nonce; values are cast and resolved against the campaign
			? (array) map_deep( wp_unslash( $_POST['revx_bundle_row_product'] ), 'sanitize_text_field' ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce add-to-cart form has no nonce; values are cast and resolved against the campaign
			: array();

		$scopes = array(
			'item'  => array_values( (array) ( $view_model['items'] ?? array() ) ),
			'extra' => array_values( (array) ( $view_model['extras'] ?? array() ) ),
		);

		$selection = array();

		foreach ( $scopes as $scope => $rows ) {
			foreach ( $rows as $row_index => $row ) {

				if ( ! apply_filters(
					'revenue_wow_bundle_row_selected',
					true,
					$row,
					$scope,
					(int) $row_index,
					$opted
				) ) {
					continue;
				}

				$row_quantity = self::resolve_extra_quantity( $quantities, $scope, (int) $row_index, (array) $row );

				/**
				 * Add extension data to a selected bundle row's configuration.
				 *
				 * @param array $selection    Current configuration.
				 * @param array $row          View-model row.
				 * @param int   $row_index    Row index.
				 * @param int   $row_quantity Resolved row quantity.
				 */
				$selection = apply_filters(
					'revenue_wow_bundle_row_configuration',
					$selection,
					$row,
					(int) $row_index,
					$row_quantity
				);

				if ( empty( $row['variation_selector']['variations'] ) ) {
					continue;
				}

				$owner = absint( $owners[ $scope ][ $row_index ] ?? 0 );

				if ( (int) ( $row['product_id'] ?? 0 ) !== $owner ) {
					continue;
				}

				$variations = (array) $row['variation_selector']['variations'];
				$units      = array();

				for ( $unit = 0; $unit < $row_quantity; $unit++ ) {

					$chosen = $posted[ $scope ][ $row_index ][ $unit ] ?? null;

					if ( ! is_array( $chosen ) ) {
						continue;
					}

					$attributes = array();

					foreach ( $chosen as $slug => $value ) {
						$slug = sanitize_title( (string) $slug );

						if ( '' !== $slug && '' !== (string) $value ) {
							$attributes[ $slug ] = sanitize_text_field( (string) $value );
						}
					}

					$matched = self::match_variation( $variations, $attributes );

					if ( $matched ) {
						$units[ $unit ] = $matched;
					}
				}

				if ( $units ) {
					$selection[ $scope ][ $row_index ] = $units;
				}
			}
		}

		return array(
			array(
				'quantity'  => $quantity,
				'selection' => $selection,
			),
		);
	}

	/**
	 * How many units of each upsell the form says the customer asked for.
	 *
	 * Bare integers, clamped by `resolve_extra_quantity()`.
	 *
	 * @return array<string, array<int, int>> `{ scope: { row_index: quantity } }`.
	 */
	private static function read_posted_extra_quantities(): array {
		/**
		 * Filter the posted quantities supplied by bundle extensions.
		 *
		 * @param array $quantities Quantities keyed by scope and row index.
		 */
		return apply_filters( 'revenue_wow_bundle_posted_extra_quantities', array() );
	}

	/**
	 * How many units of one row to build, given what the form asked for.
	 *
	 * The campaign's quantity is the floor (what the row was priced at). Only optional rows can be raised.
	 *
	 * @param array  $quantities Posted quantities, see `read_posted_extra_quantities()`.
	 * @param string $scope      `item` or `extra`.
	 * @param int    $row_index  Row index within the scope.
	 * @param array  $row        View-model row.
	 * @return int Units per bundle.
	 */
	private static function resolve_extra_quantity( array $quantities, string $scope, int $row_index, array $row ): int {

		$configured = max( 1, (int) ( $row['quantity'] ?? 1 ) );

		/**
		 * Filter the quantity used to resolve a bundle row.
		 *
		 * @param int    $configured Configured row quantity.
		 * @param array  $quantities Posted row quantities.
		 * @param string $scope      Selection scope.
		 * @param int    $row_index  Row index.
		 * @param array  $row        View-model row.
		 */
		return apply_filters(
			'revenue_wow_bundle_resolved_row_quantity',
			$configured,
			$quantities,
			$scope,
			$row_index,
			$row
		);
	}

	/**
	 * Which optional upsells the form says the customer ticked.
	 *
	 * Booleans only, so a hand-edited form can only ask for an upsell the page offered.
	 *
	 * @return array<string, array<int, bool>> `{ scope: { row_index: true } }`, ticked rows only.
	 */
	private static function read_posted_opt_ins(): array {

		/**
		 * Filter the posted selections supplied by bundle extensions.
		 *
		 * @param array $opted Selected rows keyed by scope and row index.
		 */
		return apply_filters( 'revenue_wow_bundle_posted_opt_ins', array() );
	}

	/**
	 * Resolve one unit's chosen attribute values to a variation.
	 *
	 * Matched against the selector's own list so an unshown variation can't be reached by editing the form.
	 * `Variation_Selector_Builder::match_variation()` mirrors `findMatchingVariation()` in `core/variation-group.js`.
	 *
	 * @param array $variations Selector variation rows.
	 * @param array $attributes Chosen attribute values, keyed by attribute slug.
	 * @return array{variation_id: int, attributes: array<string, string>}|null
	 */
	private static function match_variation( array $variations, array $attributes ) {
		return Variation_Selector_Builder::match_variation( $variations, $attributes );
	}
}
