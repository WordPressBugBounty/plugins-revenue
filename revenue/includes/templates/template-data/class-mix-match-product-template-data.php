<?php
/**
 * Wow Mix Match storefront view model.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Templates\Template_Data;

use Revenue\Includes\Campaigns\Types\Mix_Match_Product_Campaign;
use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Products\Product_Type_Registrar;
use Revenue\Includes\Integrations\Currency\Currency_Switcher_Manager;
use Revenue\Includes\Utils\Campaign_Pricing_Util;
use Revenue\Includes\Utils\Variation_Selector_Builder;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the data the Wow Mix Match templates render: the pool, the rules the chooser validates
 * against, and the advertised price range. Keys match Wow Bundle's except `items`, which is the
 * pool the shopper chooses from. Selection totals are the chooser's job.
 *
 * @see docs/campaigns/mix-match-product/README.md
 * @see \Revenue\Includes\Templates\Template_Data\Bundle_Product_Template_Data
 * @see \Revenue\Includes\Services\Wow_Mix_Match_Price_Sync
 */
class Mix_Match_Product_Template_Data {

	/**
	 * Build the view model from a campaign payload.
	 *
	 * @param array $campaign Campaign payload, as returned by `revenue()->get_campaign_data()`.
	 * @return array
	 */
	public static function build( array $campaign ): array {

		$settings = self::array_value( $campaign, 'campaign_settings' );
		$text     = self::array_value( $campaign, 'text_settings' );
		$design   = self::array_value( $campaign, 'design_settings' );

		$countdown         = self::array_value( $campaign, 'countdown_settings' );
		$countdown_msg     = (string) ( $countdown['message'] ?? '' );
		$countdown_seconds = max( 0, ( (int) ( $countdown['duration_days'] ?? 0 ) * DAY_IN_SECONDS ) + ( (int) ( $countdown['duration_hours'] ?? 0 ) * HOUR_IN_SECONDS ) + ( (int) ( $countdown['duration_minutes'] ?? 0 ) * MINUTE_IN_SECONDS ) );

		$basis = Campaign_Pricing_Util::normalize_price_basis(
			(string) ( $settings['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE )
		);

		self::prime_product_caches( $settings );

		$rule = Mix_Match_Product_Campaign::normalize_quantity_rule(
			$settings['quantity_rule'] ?? array()
		);

		$inputs = (array) apply_filters(
			'revenue_mix_match_product_template_inputs',
			array(
				'per_line'      => false,
				'discount_rule' => Mix_Match_Product_Campaign::normalize_discount_rule(
					$settings['discount_rule'] ?? array()
				),
				'sections'      => array(),
				'extras'        => array(),
			),
			$settings,
			$basis
		);

		$discount_rule = self::convert_amount_thresholds(
			(array) $inputs['discount_rule']
		);

		$items = self::build_pool(
			(array) ( $settings['products'] ?? array() ),
			$basis,
			! empty( $inputs['per_line'] )
		);

		$sections = (array) $inputs['sections'];
		$extras   = (array) $inputs['extras'];

		$model = array(
			'campaign_id'        => (int) ( $campaign['id'] ?? 0 ),
			'campaign_type'      => 'mix_match_product',
			'product_id'         => (int) ( $campaign['product_id'] ?? 0 ),

			// `sections` is display grouping only (empty for a flat pool); thresholds come from `discount_rule.type`.
			'items'              => $items,
			'sections'           => $sections,

			'extras'             => $extras,
			'campaign_settings'  => $settings,
			'countdown_settings' => array(
				'show_countdown'    => ! empty( $countdown['enabled'] ),
				'countdown_message' => $countdown_msg ?: __( 'Hurry up! Offer ends in:', 'revenue' ),
				'duration_minutes'  => max( 0, (int) ( $countdown['duration_minutes'] ?? 0 ) ),
				'countdown_seconds' => (int) $countdown_seconds,
			),

			'quantity_rule'      => $rule,
			'discount_rule'      => $discount_rule,

			'text_settings'      => array(
				'heading'                    => (string) ( $text['heading'] ?? '' ),
				'subheading'                 => (string) ( $text['subheading'] ?? '' ),
				'button_text'                => (string) ( $text['button_text'] ?? '' ),
				'free_gift_message'          => (string) ( $text['free_gift_message'] ?? '' ),
				'free_gift_unlocked_message' => (string) ( $text['free_gift_unlocked_message'] ?? '' ),
				'free_shipping_message'      => (string) ( $text['free_shipping_message'] ?? '' ),
				'badge_text'                 => (string) ( $text['badge_text'] ?? '' ),
				'gift_text'                  => (string) ( $text['gift_text'] ?? __( 'Gift', 'revenue' ) ),
			),
			'design_settings'    => array(
				'theme_color'   => (string) ( $design['theme_colors'] ?? '#111827' ),
				'template_type' => (string) ( $design['template_type'] ?? 'light' ),
				'template_size' => sanitize_key( (string) ( $design['template_size'] ?? 'medium' ) ),
			),

			// A range read off the product's `_price`/`_revx_max_price` (see Wow_Mix_Match_Price_Sync).
			'pricing'            => array_merge(
				array( 'pricing_basis' => $basis ),
				self::resolve_display_prices( (int) ( $campaign['product_id'] ?? 0 ) )
			),
		);

		/**
		 * Filter the Wow Mix Match storefront view model.
		 *
		 * @param array $model    View model.
		 * @param array $campaign Campaign payload.
		 */
		return apply_filters( 'revenue_mix_match_product_template_view_model', $model, $campaign );
	}

	/**
	 * Request-level memo, keyed by product ID (see `Bundle_Product_Template_Data::$resolved`).
	 *
	 * @var array<int, array|null>
	 */
	private static $resolved = array();

	/**
	 * Build the view model for a `wow_mix_match` product, resolving its campaign first.
	 *
	 * Shared by storefront and cart, so the pool that prices a selection is the one the page offered.
	 *
	 * @param int $product_id Wow Mix Match product ID.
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

		if ( ! is_array( $campaign ) || 'mix_match_product' !== ( $campaign['campaign_type'] ?? '' ) ) {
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
	 * Resolve pool rows into renderable candidates.
	 *
	 * Unit prices, not line totals; rows are grouped by parent so a variable product is one card.
	 *
	 * @param array  $rows     Normalized product rows.
	 * @param string $basis    Pricing basis.
	 * @param bool   $per_line Whether the row's own discount applies to its displayed price.
	 * @return array<int, array<string, mixed>>
	 */
	public static function build_pool( array $rows, string $basis, bool $per_line ): array {

		$items = array();

		foreach ( array_values( self::merge_variation_rows( $rows ) ) as $index => $row ) {

			$item = self::build_item_row( $row, $index, $basis, $per_line );

			if ( null !== $item ) {
				$items[] = $item;
			}
		}

		return $items;
	}

	/**
	 * Convert money tier thresholds from store base currency to the active currency.
	 *
	 * @param array $rule Discount rule.
	 * @return array
	 */
	private static function convert_amount_thresholds( array $rule ): array {

		if ( 'minimum_amount' !== (string) ( $rule['based_on'] ?? '' ) ) {
			return $rule;
		}

		$decimals = wc_get_price_decimals();

		foreach ( (array) ( $rule['tiers'] ?? array() ) as $index => $tier ) {
			if ( ! is_array( $tier ) ) {
				continue;
			}

			// Stored thresholds are base currency; the cart totals they are compared to are active currency.
			$rule['tiers'][ $index ]['min'] = round( Currency_Switcher_Manager::convert_price( (float) ( $tier['min'] ?? 0 ) ), $decimals );

			if ( isset( $tier['max'] ) ) {
				$rule['tiers'][ $index ]['max'] = round( Currency_Switcher_Manager::convert_price( (float) $tier['max'] ), $decimals );
			}
		}

		return $rule;
	}

	/**
	 * Fold every row of one parent product into a single pool row.
	 *
	 * Variations union into `allowed_variation_ids`; a row naming the parent widens it to the whole product. The first row's discount wins.
	 *
	 * @param array $rows Normalized product rows.
	 * @return array<int, array<string, mixed>>
	 */
	public static function merge_variation_rows( array $rows ): array {

		$merged = array();

		foreach ( array_values( $rows ) as $index => $row ) {

			if ( ! is_array( $row ) ) {
				continue;
			}

			$parent    = absint( $row['product_id'] ?? 0 );
			$variation = absint( $row['variation_id'] ?? 0 );
			$key       = $parent ? 'p' . $parent : 'i' . $index;

			if ( ! isset( $merged[ $key ] ) ) {
				$row['allowed_variation_ids'] = self::row_variation_ids( $row );
				$merged[ $key ]               = $row;
				continue;
			}

			$current = $merged[ $key ];

			$current['variation_id'] = 0;
			$current['sort_order']   = min( (int) ( $current['sort_order'] ?? $index ), (int) ( $row['sort_order'] ?? $index ) );

			// An empty list on either side is "any variation", which no addition can narrow.
			$existing = (array) ( $current['allowed_variation_ids'] ?? array() );
			$incoming = self::row_variation_ids( $row );

			$current['allowed_variation_ids'] = ( empty( $existing ) || empty( $incoming ) )
				? array()
				: array_values( array_unique( array_merge( $existing, $incoming ) ) );

			$merged[ $key ] = $current;
		}

		return array_values( $merged );
	}

	/**
	 * The variation IDs one stored row names, or an empty list when it names the whole product.
	 *
	 * @param array $row Normalized product row.
	 * @return array<int, int>
	 */
	private static function row_variation_ids( array $row ): array {

		$allowed   = array_values( array_filter( array_map( 'absint', (array) ( $row['allowed_variation_ids'] ?? array() ) ) ) );
		$variation = absint( $row['variation_id'] ?? 0 );

		if ( $variation ) {
			$allowed[] = $variation;
		}

		return array_values( array_unique( $allowed ) );
	}

	/**
	 * Resolve one pool row into a renderable candidate.
	 *
	 * @param mixed  $row      Normalized product row.
	 * @param int    $index    Position, used as the sort-order fallback.
	 * @param string $basis    Pricing basis.
	 * @param bool   $per_line Whether the row's own discount applies to its displayed price.
	 * @return array<string, mixed>|null
	 */
	public static function build_item_row( $row, $index, string $basis, bool $per_line ) {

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

		// Nested mix match or bundle is blocked at the picker; this covers a type switched after picking.
		if ( $product->is_type( Product_Type_Registrar::PRODUCT_TYPE ) || $product->is_type( Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE ) ) {
			return null;
		}

		$discount_type  = (string) ( $row['discount_type'] ?? 'no_discount' );
		$discount_value = (float) ( $row['discount_value'] ?? 0 );

		$permalink = $product->is_type( 'variation' ) ? get_permalink( $product->get_parent_id() ) : $product->get_permalink();
		$permalink = is_string( $permalink ) ? $permalink : '';

		$variable = Variation_Selector_Builder::get_variable_product_context( $product )['variable_product'];

		$selector = $variable instanceof \WC_Product_Variable
			? self::build_variation_selector( $variable, $row, $basis, $per_line, $discount_type, $discount_value, $variation_id )
			: array();

		if ( ! empty( $selector['variations'] ) ) {
			$unit_regular = (float) $selector['default_unit_regular'];
			$unit_offered = (float) $selector['default_unit_offered'];
		} else {
			$unit_regular = max( 0.0, self::resolve_unit_price( $product, $basis ) );
			$unit_offered = $per_line ? Campaign_Pricing_Util::calculate_discounted_price( $unit_regular, $discount_type, $discount_value ) : $unit_regular;
		}

		return array(
			'product_id'           => $parent_id ? $parent_id : (int) $product->get_id(),
			'variation_id'         => $variation_id,
			'name'                 => self::resolve_name( $product, $row ),
			'permalink'            => $permalink,
			'thumbnail'            => self::resolve_image( $product ),
			'unit_regular'         => $unit_regular,
			'unit_offered'         => $unit_offered,
			'unit_display'         => (float) wc_get_price_to_display( $product, array( 'price' => $unit_regular ) ),
			'unit_display_offered' => (float) wc_get_price_to_display( $product, array( 'price' => $unit_offered ) ),
			'attributes'           => empty( $selector['variations'] )
				? self::resolve_attributes( $product )
				: self::fixed_attributes( $selector ),
			'is_price_from'        => $product instanceof \WC_Product_Variable && empty( $selector['variations'] ),
			'is_in_stock'          => (bool) $product->is_in_stock(),
			'is_variable'          => ! empty( $selector['variations'] ),
			'sort_order'           => (int) ( $row['sort_order'] ?? $index ),
			'discount_type'        => $discount_type,
			'discount_value'       => $discount_value,
			'variation_selector'   => $selector,
		);
	}

	/**
	 * Build the per-unit variation chooser for a variable pool candidate.
	 *
	 * Same shape as `Bundle_Product_Template_Data::build_variation_selector()`, but each variation
	 * carries `unit_regular`/`unit_offered` instead of a delta (a pool candidate has no settled price).
	 *
	 * @param \WC_Product_Variable $variable       Variable parent of the candidate.
	 * @param array                $row            Normalized pool row.
	 * @param string               $basis          Pricing basis.
	 * @param bool                 $per_line       Whether the row's own discount applies.
	 * @param string               $discount_type  Row discount type.
	 * @param float                $discount_value Row discount value.
	 * @param int                  $pinned_id      Variation the campaign pinned, or 0 for a free choice.
	 * @return array<string, mixed>
	 */
	private static function build_variation_selector( \WC_Product_Variable $variable, array $row, string $basis, bool $per_line, string $discount_type, float $discount_value, int $pinned_id = 0 ): array {

		$empty = array(
			'attributes'           => array(),
			'variations'           => array(),
			'default_id'           => 0,
			'default_unit_regular' => 0.0,
			'default_unit_offered' => 0.0,
			'has_choices'          => false,
		);

		$allowed = array_values( array_filter( array_map( 'absint', (array) ( $row['allowed_variation_ids'] ?? array() ) ) ) );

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

			$unit_regular = max( 0.0, Campaign_Pricing_Util::resolve_campaign_base_price( $variation, $basis ) );
			$unit_offered = $per_line ? Campaign_Pricing_Util::calculate_discounted_price( $unit_regular, $discount_type, $discount_value ) : $unit_regular;

			// Default to the cheapest-offered variation (as `Wow_Mix_Match_Price_Sync::pick_line()`) so the page price matches `_price`.
			if ( null === $default_unit || $unit_offered < $default_unit ) {
				$default_unit = $unit_offered;
				$default_id   = $variation_id;
			}

			$variations[] = array(
				'id'                   => $variation_id,
				'attributes'           => $attrs,
				'image_url'            => (string) ( $available['image']['src'] ?? '' ),
				'unit_regular'         => $unit_regular,
				'unit_offered'         => $unit_offered,
				'unit_display'         => (float) wc_get_price_to_display( $variation, array( 'price' => $unit_regular ) ),
				'unit_display_offered' => (float) wc_get_price_to_display( $variation, array( 'price' => $unit_offered ) ),
				// Kept in the list so its options still show; the storefront greys out what only it offers.
				'is_available'         => Variation_Selector_Builder::is_variation_available( $variation ),
			);
		}

		if ( empty( $variations ) ) {
			return $empty;
		}

		$attributes = Variation_Selector_Builder::filter_attributes_by_variations( $attributes, $variations );

		$defaults             = array();
		$default_unit_regular = 0.0;
		$default_unit_offered = 0.0;

		foreach ( $variations as $variation ) {
			if ( (int) $variation['id'] === $default_id ) {
				$defaults             = (array) $variation['attributes'];
				$default_unit_regular = (float) $variation['unit_regular'];
				$default_unit_offered = (float) $variation['unit_offered'];
				break;
			}
		}

		$has_choices = false;

		foreach ( $attributes as $slug => $attribute ) {

			$options = array_values( (array) ( $attribute['options'] ?? array() ) );

			$is_fixed = count( $options ) < 2;

			// A fixed axis shows its one value. An open one is filled below from `initial_selection()`
			// (product default when buyable, else the first buyable variation), not from the cheapest
			// `default_id`, which may be out of stock and only prices the row.
			$value = $is_fixed ? (string) ( $defaults[ $slug ] ?? $options[0]['value'] ?? '' ) : '';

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
			'default_unit_regular' => $default_unit_regular,
			'default_unit_offered' => $default_unit_offered,
			'has_choices'          => $has_choices,
		);
	}

	/**
	 * The axes a selector has already settled, as label/value pairs for display.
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
	 * The unit price a pool candidate contributes at its default variation, if any.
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
	 * Display name for a pool candidate.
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
				'context' => 'mix_match_product',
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
	 * The advertised range, read back off the linked product so the "from" can't drift.
	 *
	 * The ceiling is plain postmeta, so it goes through the `wc_get_price_to_display()` chain by hand.
	 *
	 * @param int $product_id Linked `wow_mix_match` product ID.
	 * @return array{display_from: float, display_to: float, display_from_regular: float, display_to_regular: float}
	 */
	private static function resolve_display_prices( int $product_id ): array {

		$empty = array(
			'display_from'         => 0.0,
			'display_to'           => 0.0,
			'display_from_regular' => 0.0,
			'display_to_regular'   => 0.0,
		);

		$product = $product_id && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;

		if ( ! $product instanceof \WC_Product ) {
			return $empty;
		}

		$max_offered = (float) get_post_meta( $product_id, '_revx_max_price', true );
		$max_regular = (float) get_post_meta( $product_id, '_revx_max_regular_price', true );

		return array(
			'display_from'         => (float) wc_get_price_to_display( $product ),
			'display_to'           => (float) wc_get_price_to_display( $product, array( 'price' => $max_offered ) ),
			'display_from_regular' => (float) wc_get_price_to_display( $product, array( 'price' => $product->get_regular_price() ) ),
			'display_to_regular'   => (float) wc_get_price_to_display( $product, array( 'price' => $max_regular ) ),
		);
	}

	/**
	 * Warm the post cache for every pool candidate in one query instead of one per row.
	 *
	 * @param array $settings Campaign settings.
	 * @return void
	 */
	private static function prime_product_caches( array $settings ): void {

		if ( ! function_exists( '_prime_post_caches' ) ) {
			return;
		}

		$ids = array();

		$rows = array_values( (array) ( $settings['products'] ?? array() ) );

		foreach ( (array) ( $settings['sections'] ?? array() ) as $section ) {
			if ( is_array( $section ) ) {
				$rows = array_merge( $rows, array_values( (array) ( $section['products'] ?? array() ) ) );
			}
		}

		foreach ( $rows as $row ) {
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
