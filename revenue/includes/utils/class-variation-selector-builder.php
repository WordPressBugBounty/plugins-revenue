<?php
/**
 * Variation selector helpers for campaign view models.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Builds variation selector payloads for storefront JS.
 */
class Variation_Selector_Builder {

	/**
	 * @param string $raw_key Raw attribute key.
	 * @return string Canonical slug (e.g. pa-color).
	 */
	public static function normalize_attribute_slug( string $raw_key ): string {
		$key = sanitize_title( str_replace( 'attribute_', '', $raw_key ) );
		return is_string( $key ) ? trim( $key ) : '';
	}

	/**
	 * @param \WC_Product $product WooCommerce product.
	 * @return array{variable_product: ?\WC_Product, default_values: array<string, string>}
	 */
	public static function get_variable_product_context( \WC_Product $product ): array {
		$variable_product = null;
		$default_values   = array();

		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent instanceof \WC_Product && $parent->is_type( 'variable' ) ) {
				$variable_product = $parent;
				foreach ( (array) $product->get_attributes() as $key => $val ) {
					$slug = self::normalize_attribute_slug( (string) $key );
					if ( '' !== $slug ) {
						$default_values[ $slug ] = (string) $val;
					}
				}
			}
		} elseif ( $product->is_type( 'variable' ) ) {
			$variable_product = $product;
		}

		return array(
			'variable_product' => $variable_product,
			'default_values'   => $default_values,
		);
	}

	/**
	 * @param string      $attribute_key    Canonical attribute slug.
	 * @param array       $values           Raw option values.
	 * @param \WC_Product $variable_product Variable product.
	 * @return array<int, array{value: string, label: string}>
	 */
	public static function build_attribute_options( string $attribute_key, array $values, \WC_Product $variable_product ): array {
		$slugs = array_values(
			array_filter(
				array_map( 'strval', $values ),
				static function ( string $v ): bool {
					return '' !== $v;
				}
			)
		);
		if ( empty( $slugs ) ) {
			return array();
		}

		$options = array();
		if ( taxonomy_exists( $attribute_key ) ) {
			foreach ( (array) wc_get_product_terms( $variable_product->get_id(), $attribute_key, array( 'fields' => 'all' ) ) as $term ) {
				$slug = (string) ( $term->slug ?? '' );
				if ( '' === $slug || ! in_array( $slug, $slugs, true ) ) {
					continue;
				}
				$options[] = array(
					'value' => $slug,
					'label' => (string) apply_filters( 'woocommerce_variation_option_name', (string) ( $term->name ?? '' ), $term, $attribute_key, $variable_product ),
				);
			}
			return $options;
		}

		foreach ( $slugs as $slug ) {
			$options[] = array(
				'value' => $slug,
				'label' => (string) apply_filters( 'woocommerce_variation_option_name', $slug, null, $attribute_key, $variable_product ),
			);
		}

		return $options;
	}

	/**
	 * Bundle/BXGY: narrow dropdown options to allowed variations.
	 * Wildcard axes (`''`) keep the full catalog.
	 *
	 * @param array<string, array> $attributes Keyed by attribute slug.
	 * @param array                $variations Variation rows (slug-keyed attributes).
	 * @return array<string, array>
	 */
	public static function filter_attributes_by_variations( array $attributes, array $variations ): array {
		foreach ( $attributes as $slug => $attribute ) {
			$allowed  = array();
			$wildcard = false;
			foreach ( $variations as $variation ) {
				$value = (string) ( $variation['attributes'][ $slug ] ?? '' );
				if ( '' === $value ) {
					$wildcard = true;
					continue;
				}
				$allowed[ $value ] = true;
			}
			if ( $wildcard || empty( $allowed ) ) {
				continue;
			}

			$options = array_values(
				array_filter(
					(array) ( $attribute['options'] ?? array() ),
					static function ( $option ) use ( $allowed ): bool {
						$value = is_array( $option ) ? (string) ( $option['value'] ?? '' ) : (string) $option;
						return '' !== $value && isset( $allowed[ $value ] );
					}
				)
			);

			$attributes[ $slug ]['options'] = $options;
			$values                         = array_map(
				static function ( $option ): string {
					return is_array( $option ) ? (string) ( $option['value'] ?? '' ) : (string) $option;
				},
				$options
			);
			// A value the narrowed list no longer offers is cleared, not moved to the first option: the
			// first option of each axis on its own may name a combination that does not exist.
			// `apply_initial_selection()` fills the start from a whole buyable variation instead.
			if ( ! in_array( (string) ( $attributes[ $slug ]['value'] ?? '' ), $values, true ) ) {
				$attributes[ $slug ]['value'] = '';
			}
		}

		return $attributes;
	}

	/**
	 * Which variation of a selector a set of chosen attribute values names.
	 *
	 * Read-back half of the `{ id, attributes }` payload the builders above emit, shared by
	 * `Wow_Bundle_Frontend::match_variation()` and `Wow_Mix_Match_Frontend::resolve_posted_variation()`.
	 *
	 * Two passes: strict first, then tolerant, where a variation with an empty stored value
	 * (WooCommerce's "Any") may stand in, so an exact match always beats a wildcard. The customer's
	 * own values are returned with the ID because an "Any" axis has nothing to re-read.
	 *
	 * @param array $variations Selector variation rows (slug-keyed attributes).
	 * @param array $attributes Chosen attribute values, keyed by attribute slug.
	 * @return array{variation_id: int, attributes: array<string, string>}|null
	 */
	public static function match_variation( array $variations, array $attributes ) {

		if ( empty( $attributes ) ) {
			return null;
		}

		foreach ( array( true, false ) as $strict ) {
			foreach ( $variations as $variation ) {

				$candidate = (array) ( $variation['attributes'] ?? array() );
				$matches   = true;

				foreach ( $attributes as $slug => $value ) {

					$actual = (string) ( $candidate[ $slug ] ?? '' );

					if ( $actual === (string) $value ) {
						continue;
					}

					if ( ! $strict && '' === $actual ) {
						continue;
					}

					$matches = false;
					break;
				}

				if ( $matches ) {
					return array(
						'variation_id' => (int) ( $variation['id'] ?? 0 ),
						'attributes'   => $attributes,
					);
				}
			}
		}

		return null;
	}

	/**
	 * Can a shopper buy this variation right now?
	 *
	 * The storefront keeps an unavailable variation in its selector rows so its options still show, and
	 * greys out an option only unavailable variations offer (`updateVariationRowSelectOptions()` in
	 * `core/variation-group.js`). In stock includes backorders; `variation_is_active()` is the filter
	 * WooCommerce's own variation form disables options by.
	 *
	 * @param \WC_Product|int $variation Variation product or ID.
	 * @return bool
	 */
	public static function is_variation_available( $variation ): bool {
		$variation = $variation instanceof \WC_Product ? $variation : wc_get_product( (int) $variation );

		if ( ! $variation instanceof \WC_Product_Variation ) {
			return false;
		}

		return $variation->is_in_stock() && $variation->variation_is_active();
	}

	/**
	 * The variation rows WooCommerce leaves out of its own add to cart form.
	 *
	 * Above `woocommerce_ajax_variation_threshold` (30 by default) the form carries `false` instead of
	 * its variations and looks each one up by AJAX, so a chooser that reads the form has no options.
	 * The rows are WooCommerce's own, so plugins that filter `woocommerce_available_variation` (prices,
	 * role restrictions) still apply, trimmed to the fields the storefront reads.
	 *
	 * @param int|\WC_Product $product Product ID or object.
	 * @return array<int, array<string, mixed>> Empty when the form already carries the variations.
	 */
	public static function missing_form_variations( $product ): array {
		$product = $product instanceof \WC_Product ? $product : wc_get_product( (int) $product );

		if ( ! $product instanceof \WC_Product_Variable ) {
			return array();
		}

		// Same check as woocommerce_variable_add_to_cart().
		if ( count( $product->get_children() ) <= apply_filters( 'woocommerce_ajax_variation_threshold', 30, $product ) ) {
			return array();
		}

		$fields = array_flip( array( 'variation_id', 'attributes', 'display_price', 'display_regular_price', 'is_in_stock', 'is_purchasable', 'variation_is_active' ) );

		return array_map(
			static function ( $row ) use ( $fields ): array {
				return array_intersect_key( (array) $row, $fields );
			},
			$product->get_available_variations()
		);
	}

	/**
	 * Where a variation chooser starts.
	 *
	 * The product's WooCommerce default ("Default Form Values") when a buyable variation offers it,
	 * otherwise the first buyable variation, taken whole so the starting colour and size always exist
	 * together. A greyed-out (`is_available: false`) variation is never the start. Mirrors
	 * `pickInitialSelection()` in `core/variation-group.js`.
	 *
	 * @param \WC_Product $variable     Variable product whose default attributes are read.
	 * @param array       $variations   Selector rows: `attributes` keyed by axis (with or without `attribute_`), `is_available`.
	 * @param array       $axis_options Optional normalized axis slug => option values, to fill an "Any" axis with no default.
	 * @param array       $preferred    Optional values already settled (a pinned variation), which outrank the product default.
	 * @return array<string, string> Normalized axis slug => starting value; empty when nothing can be bought.
	 */
	public static function initial_selection( \WC_Product $variable, array $variations, array $axis_options = array(), array $preferred = array() ): array {
		$defaults = array();

		foreach ( (array) $variable->get_default_attributes() as $name => $value ) {
			$slug = self::normalize_attribute_slug( (string) $name );

			if ( '' !== $slug && '' !== (string) $value ) {
				$defaults[ $slug ] = (string) $value;
			}
		}

		foreach ( $preferred as $name => $value ) {
			$slug = self::normalize_attribute_slug( (string) $name );

			if ( '' !== $slug && '' !== (string) $value ) {
				$defaults[ $slug ] = (string) $value;
			}
		}

		$buyable = array();

		foreach ( $variations as $row ) {
			if ( ! is_array( $row ) || false === ( $row['is_available'] ?? true ) ) {
				continue;
			}

			$attributes = array();

			foreach ( (array) ( $row['attributes'] ?? array() ) as $name => $value ) {
				$slug = self::normalize_attribute_slug( (string) $name );

				if ( '' !== $slug ) {
					$attributes[ $slug ] = (string) $value;
				}
			}

			$buyable[] = $attributes;
		}

		if ( empty( $buyable ) ) {
			return array();
		}

		$picked = null;

		if ( $defaults ) {
			foreach ( $buyable as $attributes ) {
				$matches = true;

				foreach ( $attributes as $slug => $value ) {
					// An "Any" axis takes whatever the default says; a missing default does not rule a row out.
					if ( '' !== $value && isset( $defaults[ $slug ] ) && $defaults[ $slug ] !== $value ) {
						$matches = false;
						break;
					}
				}

				if ( $matches ) {
					$picked = $attributes;
					break;
				}
			}
		}

		if ( null === $picked ) {
			$picked = $buyable[0];
		}

		$selection = array();

		foreach ( $picked as $slug => $value ) {
			if ( '' === $value ) {
				$options = array_values( (array) ( $axis_options[ $slug ] ?? array() ) );
				$value   = $defaults[ $slug ] ?? (string) ( $options[0] ?? '' );
			}

			$selection[ $slug ] = $value;
		}

		return $selection;
	}

	/**
	 * Option values of a selector's axes, keyed by normalized slug, for `initial_selection()`.
	 *
	 * @param array $attributes Axes, each with `options` as values or `{ value, label }`.
	 * @return array<string, string[]>
	 */
	public static function axis_option_values( array $attributes ): array {
		$values = array();

		foreach ( $attributes as $key => $attribute ) {
			$name = (string) ( $attribute['slug'] ?? $attribute['name'] ?? $key );
			$slug = self::normalize_attribute_slug( $name );

			if ( '' === $slug ) {
				continue;
			}

			$values[ $slug ] = array_values(
				array_filter(
					array_map(
						static function ( $option ) {
							return is_array( $option ) ? (string) ( $option['value'] ?? '' ) : (string) $option;
						},
						(array) ( $attribute['options'] ?? array() )
					),
					'strlen'
				)
			);
		}

		return $values;
	}

	/**
	 * The "Pre-select product options" setting of the campaign being built. On by default.
	 *
	 * @var bool
	 */
	private static $preselect = true;

	/**
	 * Whether a campaign's variation choosers start on a selected option.
	 *
	 * A campaign saved before the setting existed has no value and keeps the pre-selected start.
	 *
	 * @param array $settings Campaign `campaign_settings`.
	 * @return bool
	 */
	public static function is_preselect_enabled( array $settings ): bool {
		return 'no' !== sanitize_key( (string) ( $settings['variation_preselect'] ?? 'yes' ) );
	}

	/**
	 * Build a campaign's view model under its "Pre-select product options" setting.
	 *
	 * Every chooser built inside `$build` reads the setting through `apply_initial_selection()`,
	 * so no builder has to pass it along. The previous value comes back afterwards.
	 *
	 * @param array    $campaign Campaign payload.
	 * @param callable $build    Builds and returns the view model.
	 * @return mixed What `$build` returns.
	 */
	public static function for_campaign( array $campaign, callable $build ) {
		$previous        = self::$preselect;
		self::$preselect = self::is_preselect_enabled( (array) ( $campaign['campaign_settings'] ?? array() ) );

		try {
			return $build();
		} finally {
			self::$preselect = $previous;
		}
	}

	/**
	 * Whether choosers built now start on a selected option.
	 *
	 * @return bool
	 */
	public static function is_preselecting(): bool {
		return self::$preselect;
	}

	/**
	 * The one variation a chooser offers, as text such as "Blue, Large". Empty when the shopper has a choice.
	 *
	 * Templates show this text in place of the dropdowns and keep the dropdowns hidden, so the variation id still reaches the cart.
	 *
	 * @param array $attributes Chooser attributes, each with `options` of `value`/`label` pairs or strings.
	 * @return string
	 */
	public static function single_variation_label( array $attributes ): string {
		$labels = array();

		foreach ( $attributes as $attribute ) {
			$options = array();
			foreach ( (array) ( $attribute['options'] ?? array() ) as $option ) {
				$value = is_array( $option ) ? (string) ( $option['value'] ?? '' ) : (string) $option;
				if ( '' !== $value ) {
					$options[] = is_array( $option ) ? (string) ( $option['label'] ?? $value ) : $value;
				}
			}

			if ( 1 !== count( $options ) ) {
				return '';
			}

			$labels[] = $options[0];
		}

		return implode( ', ', $labels );
	}

	/**
	 * Fill each empty axis `value` with the chooser's starting selection.
	 *
	 * A value already set (a variation the campaign pinned) is kept and steers the pick. With
	 * "Pre-select product options" off, the shopper picks: only a pinned value or an axis with a
	 * single option is filled, and every other axis stays empty so its placeholder shows.
	 *
	 * @param \WC_Product $variable   Variable product.
	 * @param array       $attributes Axes (keyed or listed), each with `slug` or `name`, `options` and `value`.
	 * @param array       $variations Selector rows.
	 * @return array The axes with every empty `value` the selection covers filled in.
	 */
	public static function apply_initial_selection( \WC_Product $variable, array $attributes, array $variations ): array {
		if ( ! self::$preselect ) {
			$options = self::axis_option_values( $attributes );

			foreach ( $attributes as $key => $attribute ) {
				$slug = self::normalize_attribute_slug( (string) ( $attribute['slug'] ?? $attribute['name'] ?? $key ) );

				if ( '' === (string) ( $attribute['value'] ?? '' ) && 1 === count( $options[ $slug ] ?? array() ) ) {
					$attributes[ $key ]['value'] = $options[ $slug ][0];
				}
			}

			return $attributes;
		}

		$slugs     = array();
		$preferred = array();

		foreach ( $attributes as $key => $attribute ) {
			$slug          = self::normalize_attribute_slug( (string) ( $attribute['slug'] ?? $attribute['name'] ?? $key ) );
			$slugs[ $key ] = $slug;

			if ( '' !== $slug && '' !== (string) ( $attribute['value'] ?? '' ) ) {
				$preferred[ $slug ] = (string) $attribute['value'];
			}
		}

		$selection = self::initial_selection( $variable, $variations, self::axis_option_values( $attributes ), $preferred );

		foreach ( $attributes as $key => $attribute ) {
			if ( '' === (string) ( $attribute['value'] ?? '' ) && isset( $selection[ $slugs[ $key ] ] ) ) {
				$attributes[ $key ]['value'] = $selection[ $slugs[ $key ] ];
			}
		}

		return $attributes;
	}

	/**
	 * Build one storefront variation row with live image and price data.
	 *
	 * @param int   $variation_id Variation ID.
	 * @param array $attributes   Canonical variation attributes.
	 * @param array $source       Optional WooCommerce/source row.
	 * @return array<string, mixed>
	 */
	private static function build_selector_variation_row( int $variation_id, array $attributes, array $source = array() ): array {
		$image_src             = '';
		$image_alt             = '';
		$source_price          = $source['display_price'] ?? null;
		$source_regular_price  = $source['display_regular_price'] ?? null;
		$has_source_price      = is_numeric( $source_price );
		$has_source_regular    = is_numeric( $source_regular_price );
		$display_price         = $has_source_price ? (float) $source_price : 0.0;
		$display_regular_price = $has_source_regular ? (float) $source_regular_price : 0.0;
		$variation_product     = wc_get_product( $variation_id );

		if ( $variation_product instanceof \WC_Product ) {
			$image_id = $variation_product->get_image_id();
			if ( $image_id ) {
				$image_src = (string) wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' );
				$image_alt = (string) get_post_meta( $image_id, '_wp_attachment_image_alt', true );
			}
			if ( ! $has_source_price ) {
				$active_price  = (float) $variation_product->get_price();
				$display_price = (float) wc_get_price_to_display(
					$variation_product,
					array( 'price' => $active_price )
				);
			}
			if ( ! $has_source_regular ) {
				$regular_price         = (float) $variation_product->get_regular_price();
				$display_regular_price = (float) wc_get_price_to_display(
					$variation_product,
					array( 'price' => $regular_price )
				);
			}
		} else {
			$display_price         = is_numeric( $source['price'] ?? null ) ? (float) $source['price'] : $display_price;
			$display_regular_price = is_numeric( $source['regular_price'] ?? null ) ? (float) $source['regular_price'] : $display_regular_price;
		}

		if ( ! $has_source_regular && $display_regular_price <= 0 ) {
			$display_regular_price = $display_price;
		}
		if ( ! $image_src && function_exists( 'wc_placeholder_img_src' ) ) {
			$image_src = wc_placeholder_img_src();
		}

		return array(
			'variation_id'          => $variation_id,
			'attributes'            => $attributes,
			'display_price'         => $display_price,
			'display_regular_price' => $display_regular_price,
			'image'                 => array(
				'src' => $image_src,
				'alt' => $image_alt,
			),
			'is_available'          => self::is_variation_available( $variation_product ? $variation_product : $variation_id ),
		);
	}

	/**
	 * Volume: full selector { attributes, variations }.
	 *
	 * @param int|\WC_Product $product Product ID or object.
	 * @param array           $args {
	 *     @type array $allowed_variation_ids Allowed variation IDs (empty = all).
	 *     @type array $variation_rows        Campaign rows (optional).
	 * }
	 * @return array{attributes: array<int, array>, variations: array<int, array>}
	 */
	public static function build_variation_selector( $product, array $args = array() ): array {
		$empty = array( 'attributes' => array(), 'variations' => array() );

		$base = $product instanceof \WC_Product ? $product : wc_get_product( (int) $product );
		if ( ! ( $base instanceof \WC_Product ) ) {
			return $empty;
		}

		$variable = self::get_variable_product_context( $base )['variable_product'];
		if ( ! ( $variable instanceof \WC_Product ) ) {
			return $empty;
		}

		$allowed_ids   = array_values( array_filter( array_map( 'intval', (array) ( $args['allowed_variation_ids'] ?? array() ) ) ) );
		$campaign_rows = is_array( $args['variation_rows'] ?? null ) ? $args['variation_rows'] : array();
		$variations    = array();

		if ( ! empty( $campaign_rows ) ) {
			foreach ( $campaign_rows as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$id = (int) ( $row['variation_id'] ?? 0 );
				if ( $id <= 0 || ( $allowed_ids && ! in_array( $id, $allowed_ids, true ) ) ) {
					continue;
				}
				$attrs = array();
				foreach ( (array) ( $row['attributes'] ?? $row['selected_attributes'] ?? array() ) as $name => $value ) {
					$slug = self::normalize_attribute_slug( (string) $name );
					if ( '' !== $slug ) {
						$attrs[ 'attribute_' . $slug ] = (string) $value;
					}
				}
				if ( empty( $attrs ) ) {
					$variation_product = wc_get_product( $id );
					if ( $variation_product instanceof \WC_Product_Variation ) {
						foreach ( $variation_product->get_variation_attributes() as $name => $value ) {
							$slug = self::normalize_attribute_slug( (string) $name );
							if ( '' !== $slug ) {
								$attrs[ 'attribute_' . $slug ] = (string) $value;
							}
						}
					}
				}
				if ( $attrs ) {
					$variations[] = self::build_selector_variation_row( $id, $attrs, $row );
				}
			}
		} else {
			$allow_all = empty( $allowed_ids );
			foreach ( (array) $variable->get_available_variations() as $row ) {
				$id = (int) ( $row['variation_id'] ?? 0 );
				if ( $id <= 0 || ( ! $allow_all && ! in_array( $id, $allowed_ids, true ) ) ) {
					continue;
				}
				$attrs = array();
				foreach ( (array) ( $row['attributes'] ?? array() ) as $name => $value ) {
					$slug = self::normalize_attribute_slug( (string) $name );
					if ( '' !== $slug ) {
						$attrs[ 'attribute_' . $slug ] = (string) $value;
					}
				}
				$variations[] = self::build_selector_variation_row( $id, $attrs, $row );
			}
		}

		if ( empty( $variations ) ) {
			return $empty;
		}

		$attributes = array();
		foreach ( (array) $variable->get_variation_attributes() as $attr_name => $catalog_slugs ) {
			$axis     = 'attribute_' . self::normalize_attribute_slug( (string) $attr_name );
			$catalog  = array_values( array_map( 'strval', (array) $catalog_slugs ) );
			$allowed  = array();
			$wildcard = false;

			foreach ( $variations as $variation ) {
				$value = (string) ( $variation['attributes'][ $axis ] ?? '' );
				if ( '' === $value ) {
					$wildcard = true;
					continue;
				}
				$allowed[ $value ] = true;
			}

			$use_slugs = ( $wildcard || empty( $allowed ) )
				? $catalog
				: array_values(
					array_filter(
						$catalog,
						static function ( $s ) use ( $allowed ) {
							return isset( $allowed[ (string) $s ] );
						}
					)
				);
			if ( empty( $use_slugs ) ) {
				$use_slugs = $catalog;
			}

			$taxonomy = str_replace( 'attribute_', '', $axis );
			$options  = array();
			foreach ( $use_slugs as $slug ) {
				if ( '' === $slug ) {
					continue;
				}
				$label = $slug;
				if ( taxonomy_exists( $taxonomy ) ) {
					$term = get_term_by( 'slug', $slug, $taxonomy );
					if ( $term && ! is_wp_error( $term ) ) {
						$label = (string) $term->name;
					}
				}
				$options[] = array( 'value' => $slug, 'label' => $label );
			}
			if ( empty( $options ) ) {
				continue;
			}

			$attributes[] = array(
				'name'    => $axis,
				'label'   => wc_attribute_label( $taxonomy ),
				'options' => $options,
			);
		}

		return array(
			'attributes' => self::apply_initial_selection( $variable, $attributes, $variations ),
			'variations' => $variations,
		);
	}

	/**
	 * Volume tier: every variation option the parent product offers, labelled, as JSON.
	 *
	 * @param \WC_Product|null $variable_product Parent variable product.
	 * @return string
	 */
	public static function build_tier_attribute_options( $variable_product = null ): string {
		if ( ! $variable_product instanceof \WC_Product || ! $variable_product->is_type( 'variable' ) ) {
			return '{}';
		}

		$label_map = array();

		foreach ( (array) $variable_product->get_variation_attributes() as $attr_name => $catalog_slugs ) {
			$axis     = 'attribute_' . self::normalize_attribute_slug( (string) $attr_name );
			$taxonomy = str_replace( 'attribute_', '', $axis );
			$options  = array();

			foreach ( (array) $catalog_slugs as $slug ) {
				$slug = (string) $slug;
				if ( '' === $slug ) {
					continue;
				}

				$label = $slug;
				if ( taxonomy_exists( $taxonomy ) ) {
					$term = get_term_by( 'slug', $slug, $taxonomy );
					if ( $term && ! is_wp_error( $term ) ) {
						$label = (string) $term->name;
					}
				}

				$options[] = array( 'value' => $slug, 'label' => $label );
			}

			if ( $options ) {
				$label_map[ $axis ] = $options;
			}
		}

		return $label_map ? wp_json_encode( $label_map ) : '{}';
	}
}
