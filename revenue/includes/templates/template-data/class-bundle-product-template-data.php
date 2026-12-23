<?php
/**
 * Wow Bundle (`bundle_product`) campaign view model data.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Templates\Template_Data;

use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Extensions\Pricing\Per_Product_Discount;
use Revenue\Includes\Products\Product_Type_Registrar;
use Revenue\Includes\Utils\Campaign_Pricing_Util;
use Revenue\Includes\Utils\Variation_Selector_Builder;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the "what's in this bundle" view model for a `bundle_product` campaign.
 *
 * Line prices are informational, resolved as Wow_Bundle_Price_Sync does so the parts add up to the persisted total.
 *
 * @see docs/campaigns/bundle-product/README.md
 */
class Bundle_Product_Template_Data {

	/**
	 * Selection sub-key holding which optional upsells the customer ticked.
	 *
	 * Keyed by extra row index: `{ extra_optin: { 0: true } }`. Cart and form handler read it from here.
	 */
	const OPT_IN_KEY = 'extra_optin';

	/**
	 * Selection sub-key holding how many units of each upsell the customer asked for.
	 *
	 * Keyed like `OPT_IN_KEY`; only raises a row above its configured quantity.
	 */
	const EXTRA_QTY_KEY = 'extra_quantity';

	/**
	 * Build the view model from a campaign payload.
	 *
	 * @param array $campaign Campaign payload, as returned by `revenue()->get_campaign_data()`.
	 * @return array
	 */
	public static function build( array $campaign ): array {

		$override = apply_filters(
			'revenue_bundle_product_template_data_override',
			null,
			$campaign
		);

		if ( is_array( $override ) ) {
			return $override;
		}

		$settings  = self::array_value( $campaign, 'campaign_settings' );
		$text      = self::array_value( $campaign, 'text_settings' );
		$design    = self::array_value( $campaign, 'design_settings' );
		$countdown = self::array_value( $campaign, 'countdown_settings' );

		$basis = Campaign_Pricing_Util::normalize_price_basis(
			(string) ( $settings['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE )
		);

		self::prime_product_caches( $settings );

		$items         = array();
		$regular_total = 0.0;
		// Sibling variations of one parent are one constituent with a choice (see group_variation_rows()).
		$rows = self::group_variation_rows( (array) ( $settings['products'] ?? array() ), self::discount_prices_rows( $settings ) );

		foreach ( $rows as $index => $row ) {
			$item = self::build_item_row( $row, $index, $basis );

			if ( null === $item ) {
				continue;
			}

			$regular_total += $item['line_regular'];
			$items[]        = $item;
		}

		self::apply_variation_price_deltas(
			$items,
			$settings,
			(float) $regular_total,
			(int) ( $campaign['product_id'] ?? 0 )
		);

		$extras        = array();
		$extras_type   = '';
		$free_shipping = false;

		$model = array(
			'campaign_id'        => (int) ( $campaign['id'] ?? 0 ),
			'campaign_type'      => 'bundle_product',
			'product_id'         => (int) ( $campaign['product_id'] ?? 0 ),
			'items'              => $items,
			'extras'             => $extras,
			'extras_type'        => $extras_type,
			'campaign_settings'  => array(
				// Only advertise it when the Pro effect that grants it is registered.
				'show_free_shipping'    => $free_shipping,
				'free_shipping_enabled' => $free_shipping,
			),
			'countdown_settings' => array(
				'show_countdown'    => ! empty( $countdown['enabled'] ),
				'countdown_seconds' => max( 0, (int) ( $countdown['duration_minutes'] ?? 0 ) ) * 60,
				'countdown_message' => (string) ( $countdown['message'] ?? __( 'Hurry up! Offer ends in:', 'revenue' ) ),
			),
			'text_settings'      => array(
				// `heading` doubles as the constituent list caption (as bundle-product-preview.js renders it).
				'heading'               => (string) ( $text['heading'] ?? '' ),
				'subheading'            => (string) ( $text['subheading'] ?? '' ),
				'button_text'           => (string) ( $text['button_text'] ?? '' ),
				'free_shipping_message' => (string) ( $text['free_shipping_message'] ?? '' ),
				'free_gift_heading'     => (string) ( $text['free_gift_heading'] ?? '' ),
				'upsell_heading'        => (string) ( $text['upsell_heading'] ?? '' ),
			),
			'design_settings'    => array(
				'theme_color'   => (string) ( $design['theme_colors'] ?? '#111827' ),
				'template_type' => (string) ( $design['template_type'] ?? 'light' ),
				'template_size' => sanitize_key( (string) ( $design['template_size'] ?? 'medium' ) ),
			),
			'pricing'            => array_merge(
				array(
					// Sum of the informational line prices, not the bundle's own price (core renders that).
					'items_regular_total' => (float) $regular_total,
					'pricing_basis'       => $basis,
					// Carried so the deltas below and `compute_selection_delta()` read one copy of the discount shape.
					'offer_on'            => 'all_product',
					'offer_type'          => (string) ( $settings['offer_all']['offer_type'] ?? 'percentage' ),
					'offer_value'         => (float) ( $settings['offer_all']['offer_value'] ?? 0 ),
				),
				// The bundle's own displayed prices, read off the product: the storefront adds variation deltas to exactly these.
				self::resolve_display_prices( (int) ( $campaign['product_id'] ?? 0 ) )
			),
			'save_badge'         => self::build_save_badge( $campaign, $settings, $text ),
		);

		/**
		 * Filter the Wow Bundle storefront view model.
		 *
		 * @param array $model    View model.
		 * @param array $campaign Campaign payload.
		 */
		return apply_filters( 'revenue_bundle_product_template_view_model', $model, $campaign );
	}


	/**
	 * Collapse sibling variation rows of one parent into a single constituent.
	 *
	 * Merged row keeps quantity; `allowed_variation_ids` is the union and `variation_id` is cleared.
	 * Rows with differing discounts stay apart only while each row is priced by its own discount;
	 * under one shared offer the row discount prices nothing, and the builder shows the siblings as
	 * one product. `Wow_Bundle_Price_Sync::compute_totals()` shares this grouping.
	 *
	 * @param array $rows              Raw constituent rows from campaign settings.
	 * @param bool  $split_by_discount Whether a row's own discount prices it (see `discount_prices_rows()`).
	 * @return array<int, array<string, mixed>> Rows in `sort_order`, siblings merged.
	 */
	public static function group_variation_rows( array $rows, bool $split_by_discount = true ): array {

		$loose   = array();
		$grouped = array();

		foreach ( array_values( $rows ) as $index => $row ) {

			if ( ! is_array( $row ) ) {
				continue;
			}

			$row['sort_order'] = (int) ( $row['sort_order'] ?? $index );
			$row['quantity']   = max( 1, (int) ( $row['quantity'] ?? 1 ) );

			$parent_id    = absint( $row['product_id'] ?? 0 );
			$variation_id = absint( $row['variation_id'] ?? 0 );

			if ( ! $parent_id || ! $variation_id ) {
				$loose[] = $row;
				continue;
			}

			// The discount is part of the key rather than something the merge resolves, so rows that
			// price differently can never end up sharing a line.
			$key = $split_by_discount
				? $parent_id . '|' . sanitize_key( (string) ( $row['discount_type'] ?? 'no_discount' ) ) . '|' . (float) ( $row['discount_value'] ?? 0 )
				: (string) $parent_id;

			if ( ! isset( $grouped[ $key ] ) ) {
				$grouped[ $key ] = array(
					'base'    => $row,
					'members' => array(),
				);
			}

			$grouped[ $key ]['members'][] = $row;
		}

		$result = $loose;

		foreach ( $grouped as $group ) {

			$members = $group['members'];

			if ( count( $members ) < 2 ) {
				$result[] = $group['base'];
				continue;
			}

			$allowed  = array();
			$quantity = 0;

			foreach ( $members as $member ) {

				// The builder writes the row's quantity onto every sibling it pins, so the group's
				// quantity is that one figure -- summing it would ask for one unit per variation.
				$quantity = max( $quantity, (int) ( $member['quantity'] ?? 1 ) );

				// A row can already carry an allow-list of its own (a variable constituent narrowed in
				// the builder); its pinned ID is only the fallback for one that does not.
				$member_allowed = array_map( 'absint', (array) ( $member['allowed_variation_ids'] ?? array() ) );

				if ( empty( array_filter( $member_allowed ) ) ) {
					$member_allowed = array( absint( $member['variation_id'] ?? 0 ) );
				}

				foreach ( $member_allowed as $allowed_id ) {
					if ( $allowed_id > 0 ) {
						$allowed[ $allowed_id ] = true;
					}
				}
			}

			$merged                          = $group['base'];
			$merged['variation_id']          = 0;
			$merged['quantity']              = max( 1, $quantity );
			$merged['allowed_variation_ids'] = array_keys( $allowed );
			$merged['sort_order']            = min( array_column( $members, 'sort_order' ) );

			$result[] = $merged;
		}

		usort(
			$result,
			static function ( array $a, array $b ): int {
				return (int) ( $a['sort_order'] ?? 0 ) <=> (int) ( $b['sort_order'] ?? 0 );
			}
		);

		return array_values( $result );
	}

	/**
	 * Whether each constituent row is priced by its own discount.
	 *
	 * Only in per-product mode, and only while an extension provides that mode; otherwise one shared
	 * offer prices the whole bundle and a row's stored discount prices nothing.
	 *
	 * @param array $settings Campaign settings.
	 * @return bool
	 */
	public static function discount_prices_rows( array $settings ): bool {
		return ! Per_Product_Discount::is_global( $settings['offer_on'] ?? '', 'bundle_product' );
	}

	/**
	 * The bundle's own compare-at and offered price, in the basis they are displayed in.
	 *
	 * @param int $product_id Linked `wow_bundle` product ID.
	 * @return array{display_regular: float, display_offered: float}
	 */
	private static function resolve_display_prices( int $product_id ): array {

		$product = $product_id && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;

		if ( ! $product instanceof \WC_Product ) {
			return array(
				'display_regular' => 0.0,
				'display_offered' => 0.0,
			);
		}

		return array(
			'display_regular' => (float) wc_get_price_to_display( $product, array( 'price' => $product->get_regular_price() ) ),
			'display_offered' => (float) wc_get_price_to_display( $product ),
		);
	}

	/**
	 * The savings pill that sits beside the bundle's own price.
	 *
	 * Only in `all_product` mode. Measured off the product, not the rollup, so it matches core's struck-through price.
	 *
	 * @param array $campaign Campaign payload.
	 * @param array $settings Campaign settings.
	 * @param array $text     Text settings.
	 * @return array<string, mixed>
	 */
	private static function build_save_badge( array $campaign, array $settings, array $text ): array {

		$disabled = array(
			'enabled'         => false,
			'text'            => '',
			'text_template'   => '',
			'type'            => '',
			'savings_amount'  => 0.0,
			'savings_percent' => 0,
		);

		$product_id = (int) ( $campaign['product_id'] ?? 0 );

		if ( ! $product_id || ! function_exists( 'wc_get_product' ) ) {
			return $disabled;
		}

		$product = wc_get_product( $product_id );

		if ( ! $product instanceof \WC_Product ) {
			return $disabled;
		}

		$regular = (float) wc_get_price_to_display( $product, array( 'price' => $product->get_regular_price() ) );
		$offered = (float) wc_get_price_to_display( $product );
		$savings = max( 0.0, $regular - $offered );

		if ( $regular <= 0 || $savings <= 0 ) {
			return $disabled;
		}

		$percent  = (int) round( ( $savings / $regular ) * 100 );
		$type     = (string) ( $settings['offer_all']['offer_type'] ?? 'percentage' );
		$value    = (float) ( $settings['offer_all']['offer_value'] ?? 0 );
		$template = ! empty( $text['badge_text'] ) ? (string) $text['badge_text'] : __( 'Save {discount_value}', 'revenue' );

		// Percentage is recomputed from the money, so a fixed offer can read as a percent and rounding stays honest.
		$formatted = 'percentage' === $type
			? $percent . '%'
			: Campaign_Pricing_Util::format_badge_currency_amount( $savings );

		return array(
			'enabled'         => true,
			'text'            => Campaign_Pricing_Util::format_discount_badge_text( $template, $type, $value, $formatted ),
			'text_template'   => $template,
			'type'            => $type,
			'savings_amount'  => $savings,
			'savings_percent' => $percent,
		);
	}

	/**
	 * What one customer's variation choices do to a bundle's raw price.
	 *
	 * Raw-space server half of `apply_variation_price_deltas()`; a delta, so an unreconfigured bundle pays exactly `_price`.
	 *
	 * @param array $view_model View model for the bundle.
	 * @param array $selection  `{ item|extra: { row_index: { unit_index: { variation_id, attributes } } },
	 *                          extra_optin: { row_index: bool } }`.
	 * @return array{regular: float, offered: float} Raw deltas, zero when nothing was reconfigured.
	 */
	public static function compute_selection_delta( array $view_model, array $selection ): array {

		$override = apply_filters(
			'revenue_bundle_product_selection_delta_override',
			null,
			$view_model,
			$selection
		);

		if ( is_array( $override ) ) {
			return $override;
		}

		$items  = array_values( (array) ( $view_model['items'] ?? array() ) );
		$chosen = is_array( $selection['item'] ?? null ) ? $selection['item'] : array();

		if ( empty( $items ) || empty( $chosen ) ) {
			return array(
				'regular' => 0.0,
				'offered' => 0.0,
			);
		}

		$pricing     = is_array( $view_model['pricing'] ?? null ) ? $view_model['pricing'] : array();
		$offer_type  = (string) ( $pricing['offer_type'] ?? 'percentage' );
		$offer_value = (float) ( $pricing['offer_value'] ?? 0 );

		$regular_base = 0.0;
		$regular_new  = 0.0;

		foreach ( $items as $index => $item ) {
			$quantity     = max( 1, (int) ( $item['quantity'] ?? 1 ) );
			$line_regular = (float) ( $item['line_regular'] ?? 0 );
			$line_new     = $line_regular;
			$units        = is_array( $chosen[ $index ] ?? null ) ? $chosen[ $index ] : array();

			if ( $units && ! empty( $item['variation_selector']['variations'] ) ) {
				$prices = array();

				foreach ( (array) $item['variation_selector']['variations'] as $variation ) {
					$prices[ (int) $variation['id'] ] = (float) $variation['unit_regular'];
				}

				$baseline = (float) ( $item['unit_regular'] ?? 0 );

				for ( $unit = 0; $unit < $quantity; $unit++ ) {
					$variation_id = (int) ( $units[ $unit ]['variation_id'] ?? 0 );
					$line_new    += ( $prices[ $variation_id ] ?? $baseline ) - $baseline;
				}
			}

			$regular_base += $line_regular;
			$regular_new  += $line_new;
		}

		$offered_base = Campaign_Pricing_Util::calculate_discounted_price(
			$regular_base,
			$offer_type,
			$offer_value
		);

		$offered_new = Campaign_Pricing_Util::calculate_discounted_price(
			$regular_new,
			$offer_type,
			$offer_value
		);

		return array(
			'regular' => (float) ( $regular_new - $regular_base ),
			'offered' => (float) ( $offered_new - $offered_base ),
		);
	}

	/**
	 * Request-level memo, keyed by product ID.
	 *
	 * The ID lookup is uncached. `null` is a valid cached answer; key absence means "not looked up".
	 *
	 * @var array<int, array|null>
	 */
	private static $resolved = array();

	/**
	 * Build the view model for a `wow_bundle` product, resolving its campaign first.
	 *
	 * Reads `campaigns.product_id`, not the `_revx_campaign_id` postmeta cache.
	 *
	 * @param int $product_id Linked `wow_bundle` product ID.
	 * @return array|null View model, or null when the product has no usable campaign.
	 */
	public static function build_for_product( $product_id ) {

		$product_id = absint( $product_id );

		if ( ! $product_id ) {
			return null;
		}

		if ( array_key_exists( $product_id, self::$resolved ) ) {
			return self::$resolved[ $product_id ];
		}

		self::$resolved[ $product_id ] = null;

		$campaign_id = Campaigns_DB::instance()->get_campaign_id_by_product_id( $product_id );

		if ( ! $campaign_id ) {
			return null;
		}

		$campaign = revenue()->get_campaign_data( $campaign_id );

		if ( ! is_array( $campaign ) || 'bundle_product' !== ( $campaign['campaign_type'] ?? '' ) ) {
			return null;
		}

		self::$resolved[ $product_id ] = Variation_Selector_Builder::for_campaign(
			$campaign,
			static function () use ( $campaign ) {
				return self::build( $campaign );
			}
		);

		return self::$resolved[ $product_id ];
	}

	/**
	 * Resolve one constituent row into a renderable item.
	 *
	 * @param mixed  $row   Normalized constituent row.
	 * @param int    $index Position, used as the sort-order fallback.
	 * @param string $basis Pricing basis.
	 * @return array<string, mixed>|null
	 */
	private static function build_item_row( $row, $index, $basis ) {

		if ( ! is_array( $row ) ) {
			return null;
		}

		$variation_id = absint( $row['variation_id'] ?? 0 );
		$parent_id    = absint( $row['product_id'] ?? 0 );
		$target_id    = $variation_id ? $variation_id : $parent_id;

		if ( ! $target_id || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}

		$product = wc_get_product( $target_id );

		if ( ! $product instanceof \WC_Product ) {
			return null;
		}

		// Bundle in bundle is blocked at the picker; this covers a type switched after picking.
		if ( $product->is_type( Product_Type_Registrar::PRODUCT_TYPE ) ) {
			return null;
		}

		$quantity  = max( 1, (int) ( $row['quantity'] ?? 1 ) );
		$unit      = self::resolve_unit_price( $product, $basis );
		$permalink = $product->is_type( 'variation' ) ? get_permalink( $product->get_parent_id() ) : $product->get_permalink();
		$permalink = is_string( $permalink ) ? $permalink : '';

		// A variable parent becomes a chooser. A pin can leave an axis open ("Any size"), and an unasked axis makes the bundle unaddable.
		$variable = Variation_Selector_Builder::get_variable_product_context( $product )['variable_product'];

		$selector = $variable instanceof \WC_Product_Variable
			? self::build_variation_selector( $variable, $row, $basis, $variation_id )
			: array();

		if ( ! empty( $selector['variations'] ) ) {
			$unit = (float) $selector['default_unit_regular'];
		}

		$unit_display = (float) wc_get_price_to_display( $product, array( 'price' => $unit ) );

		return array(
			'product_id'         => $parent_id ? $parent_id : (int) $product->get_id(),
			'variation_id'       => $variation_id,
			'name'               => self::resolve_name( $product, $row ),
			'title'              => self::resolve_name( $product, $row ),
			'permalink'          => $permalink,
			'url'                => $permalink,
			'thumbnail'          => self::resolve_image( $product ),
			'image'              => self::resolve_image( $product ),
			'quantity'           => $quantity,
			'unit_regular'       => (float) $unit,
			'unit_display'       => $unit_display,
			'line_regular'       => (float) ( $unit * $quantity ),
			'line_display'       => (float) ( $unit_display * $quantity ),
			'regular'            => (float) $unit,
			'bundle'             => (float) $unit,
			'raw_regular'        => (float) $unit,
			'raw_bundle'         => (float) $unit,
			'show_strike'        => false,
			// Fixed axes with a selector, else the pinned variation's attributes. Never both.
			'attributes'         => empty( $selector['variations'] )
				? self::resolve_attributes( $product )
				: self::fixed_attributes( $selector ),
			// True only for a variable constituent with no selector; anything with one shows the exact price.
			'is_price_from'      => $product instanceof \WC_Product_Variable && empty( $selector['variations'] ),
			'is_in_stock'        => (bool) $product->is_in_stock(),
			'is_free'            => false,
			'sort_order'         => (int) ( $row['sort_order'] ?? $index ),
			'discount_type'      => (string) ( $row['discount_type'] ?? 'no_discount' ),
			'discount_value'     => (float) ( $row['discount_value'] ?? 0 ),
			'variation_selector' => $selector,
		);
	}

	/**
	 * Build the per-unit variation chooser for a variable constituent.
	 *
	 * Same shape as `Bundle_Discount_Template_Data::build_selector_data()` (shared JS); deltas are added later.
	 *
	 * @param \WC_Product_Variable $variable  Variable parent of the constituent.
	 * @param array                $row       Normalized constituent row.
	 * @param string               $basis     Pricing basis.
	 * @param int                  $pinned_id Variation the campaign pinned, or 0 for a free choice.
	 * @return array<string, mixed>
	 */
	private static function build_variation_selector( \WC_Product_Variable $variable, array $row, string $basis, int $pinned_id = 0 ): array {

		$empty = array(
			'attributes'           => array(),
			'variations'           => array(),
			'default_id'           => 0,
			'default_unit_regular' => 0.0,
			'has_choices'          => false,
		);

		$allowed = array_values( array_filter( array_map( 'absint', (array) ( $row['allowed_variation_ids'] ?? array() ) ) ) );

		// A pinned variation is an allow-list of one (same narrowing as `build_selector_data()`).
		if ( empty( $allowed ) && $pinned_id > 0 ) {
			$allowed = array( $pinned_id );
		}

		$attributes = array();
		$axis_keys  = array();

		foreach ( (array) $variable->get_variation_attributes() as $attribute_name => $values ) {
			$slug = Variation_Selector_Builder::normalize_attribute_slug( (string) $attribute_name );

			if ( '' === $slug ) {
				continue;
			}

			$attributes[ $slug ] = array(
				'slug'    => $slug,
				'name'    => 'attribute_' . $slug,
				'label'   => (string) wc_attribute_label( (string) $attribute_name ),
				'options' => Variation_Selector_Builder::build_attribute_options( $slug, (array) $values, $variable ),
				'value'   => '',
			);

			$axis_keys[ $slug ] = true;
		}

		if ( empty( $attributes ) ) {
			return $empty;
		}

		$variations   = array();
		$default_id   = 0;
		$default_unit = null;

		foreach ( (array) $variable->get_available_variations() as $available ) {
			$variation_id = (int) ( $available['variation_id'] ?? 0 );

			if ( ! $variation_id || ( $allowed && ! in_array( $variation_id, $allowed, true ) ) ) {
				continue;
			}

			$variation = wc_get_product( $variation_id );

			// `get_available_variations()` does not filter to purchasable; an unpurchasable one would fail at add-to-cart.
			if ( ! $variation instanceof \WC_Product || ! $variation->is_purchasable() ) {
				continue;
			}

			$attrs = array();

			foreach ( (array) ( $available['attributes'] ?? array() ) as $name => $value ) {
				$slug = Variation_Selector_Builder::normalize_attribute_slug( (string) $name );

				if ( '' !== $slug && isset( $axis_keys[ $slug ] ) ) {
					$attrs[ $slug ] = (string) $value;
				}
			}

			$unit = max( 0.0, Campaign_Pricing_Util::resolve_campaign_base_price( $variation, $basis ) );

			// Same tie-break as `Wow_Bundle_Cart::resolve_default_variation()`: the page price then matches `_price`.
			if ( null === $default_unit || $unit < $default_unit ) {
				$default_unit = $unit;
				$default_id   = $variation_id;
			}

			$variations[] = array(
				'id'            => $variation_id,
				'attributes'    => $attrs,
				'image_url'     => (string) ( $available['image']['src'] ?? '' ),
				'unit_regular'  => $unit,
				'delta_regular' => 0.0,
				'delta_offered' => 0.0,
				// Kept in the list so its options still show; the storefront greys out what only it offers.
				'is_available'  => Variation_Selector_Builder::is_variation_available( $variation ),
			);
		}

		if ( empty( $variations ) ) {
			return $empty;
		}

		$attributes = Variation_Selector_Builder::filter_attributes_by_variations( $attributes, $variations );

		$has_choices = false;

		foreach ( $attributes as $slug => $attribute ) {

			$options = array_values( (array) ( $attribute['options'] ?? array() ) );

			// One option left is a fact, not a choice: no dropdown.
			$is_fixed = count( $options ) < 2;

			// An open axis is filled below from `initial_selection()`: the product default when buyable,
			// else the first buyable variation. `default_id` (cheapest) only prices the bundle.
			$value = $is_fixed ? (string) ( $options[0]['value'] ?? '' ) : '';

			$attributes[ $slug ]['options']  = $options;
			$attributes[ $slug ]['value']    = $value;
			$attributes[ $slug ]['is_fixed'] = $is_fixed;

			$attributes[ $slug ]['placeholder'] = $is_fixed ? '' : __( '— Select —', 'revenue' );

			if ( ! $is_fixed ) {
				$has_choices = true;
			}
		}

		$attributes = Variation_Selector_Builder::apply_initial_selection( $variable, $attributes, $variations );

		return array(
			'attributes'           => array_values( $attributes ),
			'variations'           => $variations,
			'default_id'           => $default_id,
			'default_unit_regular' => (float) $default_unit,
			// False for a fully pinned variation: the cart still resolves through the selector, but no dropdowns print.
			'has_choices'          => $has_choices,
		);
	}

	/**
	 * The axes a selector has already settled, as label/value pairs for display.
	 *
	 * Uses the option's label, not its stored slug (`blue` becomes "Blue").
	 *
	 * @param array $selector Selector payload from build_variation_selector().
	 * @return array<int, array{label: string, value: string}>
	 */
	private static function fixed_attributes( array $selector ): array {

		$fixed = array();

		foreach ( (array) ( $selector['attributes'] ?? array() ) as $attribute ) {

			if ( empty( $attribute['is_fixed'] ) ) {
				continue;
			}

			$value = (string) ( $attribute['value'] ?? '' );

			if ( '' === $value ) {
				continue;
			}

			foreach ( (array) ( $attribute['options'] ?? array() ) as $option ) {
				if ( (string) ( $option['value'] ?? '' ) === $value ) {
					$value = (string) ( $option['label'] ?? $value );
					break;
				}
			}

			$fixed[] = array(
				'label' => (string) ( $attribute['label'] ?? '' ),
				'value' => $value,
			);
		}

		return $fixed;
	}

	/**
	 * Price every selectable variation as a *delta* to the bundle's own price.
	 *
	 * Second pass because under `all_product` the discount applies to the summed total. Deltas are
	 * converted against the bundle so they arrive in its tax basis.
	 *
	 * @param array $items             Item rows, by reference.
	 * @param array $settings          Campaign settings.
	 * @param float $regular_total     Raw regular total across all item rows at their defaults.
	 * @param int   $bundle_product_id Linked `wow_bundle` product ID.
	 * @return void
	 */
	private static function apply_variation_price_deltas( array &$items, array $settings, float $regular_total, int $bundle_product_id ): void {

		$bundle = $bundle_product_id ? wc_get_product( $bundle_product_id ) : null;

		if ( ! $bundle instanceof \WC_Product ) {
			return;
		}

		$offer_type  = (string) ( $settings['offer_all']['offer_type'] ?? 'percentage' );
		$offer_value = (float) ( $settings['offer_all']['offer_value'] ?? 0 );

		foreach ( $items as $index => $item ) {
			if ( empty( $item['variation_selector']['variations'] ) ) {
				continue;
			}

			$baseline = (float) $item['unit_regular'];

			$base_offered = Campaign_Pricing_Util::calculate_discounted_price(
				$regular_total,
				$offer_type,
				$offer_value
			);

			foreach ( $item['variation_selector']['variations'] as $position => $variation ) {
				$raw_delta = (float) $variation['unit_regular'] - $baseline;

				$offered = Campaign_Pricing_Util::calculate_discounted_price(
					$regular_total + $raw_delta,
					$offer_type,
					$offer_value
				);

				$baseline_display = (float) wc_get_price_to_display(
					$bundle,
					array( 'price' => $baseline )
				);

				$variation_display = (float) wc_get_price_to_display(
					$bundle,
					array( 'price' => $variation['unit_regular'] )
				);

				$base_offered_display = (float) wc_get_price_to_display(
					$bundle,
					array( 'price' => $base_offered )
				);

				$offered_display = (float) wc_get_price_to_display(
					$bundle,
					array( 'price' => $offered )
				);

				$items[ $index ]['variation_selector']['variations'][ $position ]['delta_regular'] = $variation_display - $baseline_display;
				$items[ $index ]['variation_selector']['variations'][ $position ]['delta_offered'] = $offered_display - $base_offered_display;
				// `delta_offered` moves the bundle's discounted price. The row has no discount of its own
				// under one shared offer, so its line moves by the regular difference.
				$items[ $index ]['variation_selector']['variations'][ $position ]['line_delta_offered'] = $variation_display - $baseline_display;
				$items[ $index ]['variation_selector']['variations'][ $position ]['unit_display']       = $variation_display;
			}
		}
	}

	/**
	 * The unit price a constituent contributes.
	 *
	 * Mirrors the `min` leg of `Wow_Bundle_Price_Sync::resolve_unit_range()`.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @param string      $basis   Pricing basis.
	 * @return float
	 */
	private static function resolve_unit_price( \WC_Product $product, string $basis ): float {

		if ( $product instanceof \WC_Product_Variable ) {
			$price = Campaign_Pricing_Util::PRICE_BASIS_REGULAR_PRICE === $basis
				? $product->get_variation_regular_price( 'min' )
				: $product->get_variation_price( 'min' );

			return max( 0.0, (float) $price );
		}

		return max( 0.0, Campaign_Pricing_Util::resolve_campaign_base_price( $product, $basis ) );
	}

	/**
	 * Display name for a constituent.
	 *
	 * Variations use the parent's name (their own repeats the attribute list).
	 *
	 * @param \WC_Product $product Product or variation.
	 * @param array       $row     Stored row, source of a merchant-set custom name.
	 * @return string
	 */
	private static function resolve_name( \WC_Product $product, array $row = array() ): string {
		return (string) apply_filters(
			'revenue_campaign_product_title',
			self::resolve_default_name( $product ),
			array(
				'product' => $product,
				'row'     => $row,
				'context' => 'bundle_product',
			)
		);
	}

	private static function resolve_default_name( \WC_Product $product ): string {
		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );

			if ( $parent instanceof \WC_Product ) {
				return (string) $parent->get_name();
			}
		}

		return (string) $product->get_name();
	}

	/**
	 * Attribute label/value pairs for a pinned variation.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return array<int, array{label: string, value: string}>
	 */
	private static function resolve_attributes( \WC_Product $product ): array {

		if ( ! $product->is_type( 'variation' ) ) {
			return array();
		}

		$attributes = array();

		foreach ( (array) $product->get_attributes() as $name => $value ) {
			if ( '' === (string) $value ) {
				continue;
			}

			$attributes[] = array(
				'label' => (string) wc_attribute_label( str_replace( 'attribute_', '', (string) $name ) ),
				'value' => (string) $value,
			);
		}

		return $attributes;
	}

	/**
	 * Thumbnail URL, falling back to WooCommerce's placeholder.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return string
	 */
	private static function resolve_image( \WC_Product $product ): string {

		$url = wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' );

		if ( ! is_string( $url ) || '' === $url ) {
			$url = wc_placeholder_img_src( 'woocommerce_thumbnail' );
		}

		return (string) $url;
	}

	/**
	 * Warm the post cache for every constituent in one query instead of one per row.
	 *
	 * @param array $settings Campaign settings.
	 * @return void
	 */
	private static function prime_product_caches( array $settings ): void {

		if ( ! function_exists( '_prime_post_caches' ) ) {
			return;
		}

		$ids = array();

		foreach ( array_merge(
			array_values( (array) ( $settings['products'] ?? array() ) ),
			array_values( (array) ( $settings['extra_products'] ?? array() ) )
		) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			foreach ( array( $row['product_id'] ?? 0, $row['variation_id'] ?? 0 ) as $id ) {
				$id = absint( $id );

				if ( $id ) {
					$ids[] = $id;
				}
			}
		}

		$ids = array_values( array_unique( $ids ) );

		if ( $ids ) {
			_prime_post_caches( $ids, false, true );
		}
	}

	/**
	 * Read an array-typed key, defaulting to an empty array.
	 *
	 * @param array  $array Source array.
	 * @param string $key   Key to read.
	 * @return array
	 */
	private static function array_value( array $array, string $key ): array {
		return is_array( $array[ $key ] ?? null ) ? $array[ $key ] : array();
	}
}
