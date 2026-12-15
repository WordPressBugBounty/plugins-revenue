<?php
/**
 * Normal discount campaign view model data.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Templates\Template_Data;

use Revenue\Includes\Extensions\Extensions;
use Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry;
use Revenue\Includes\Integrations\Currency\Currency_Switcher_Manager;
use Revenue\Includes\Utils\Campaign_Pricing_Util;
use Revenue\Includes\Utils\Variation_Selector_Builder;

defined( 'ABSPATH' ) || exit;

/**
 * Builds normal discount-specific template data.
 */
class Normal_Discount_Template_Data {
	/**
	 * Build normal discount data.
	 *
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	public static function build( array $campaign ): array {
		$settings  = is_array( $campaign['campaign_settings'] ?? null ) ? $campaign['campaign_settings'] : array();
		$text      = is_array( $campaign['text_settings'] ?? null ) ? $campaign['text_settings'] : array();
		$design    = is_array( $campaign['design_settings'] ?? null ) ? $campaign['design_settings'] : array();
		$countdown = is_array( $campaign['countdown_settings'] ?? null ) ? $campaign['countdown_settings'] : array();

		$campaign_id               = (int) ( $campaign['id'] ?? 0 );
		$theme_color               = (string) ( $design['theme_colors'] ?? '#111827' );
		$template_size             = (string) ( $design['template_size'] ?? 'medium' );
			$show_free_shipping    = ! empty( $settings['free_shipping_enabled'] ) && Extensions::free_shipping_available();
			$free_shipping_message = (string) ( $text['free_shipping_message'] ?? __( 'Free Shipping', 'revenue' ) );
			$has_custom_badge_text = ! empty( $text['badge_text'] );
			$badge_text_template   = $has_custom_badge_text ? (string) $text['badge_text'] : __( 'Save {discount_value}', 'revenue' );

		$countdown_enabled = ! empty( $countdown['is_enabled'] ) || ! empty( $countdown['enabled'] ) || ! empty( $countdown['show'] );
		$countdown_message = (string) ( $countdown['message'] ?? __( 'Offer expires in', 'revenue' ) );
		$countdown_seconds = max( 0, (int) ( $countdown['duration_minutes'] ?? 0 ) ) * MINUTE_IN_SECONDS;

		$pricing_basis = Campaign_Pricing_Util::normalize_price_basis(
			(string) ( $settings['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE )
		);

		$products = self::build_products_from_promotion_offers( $settings );
		if ( empty( $products ) ) {
			$products = isset( $settings['products'] ) && is_array( $settings['products'] ) ? $settings['products'] : array();
		}
		$products            = self::group_rows_by_parent( array_values( $products ) );
		$normalized_products = array();

		foreach ( $products as $index => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$identity             = self::resolve_row_identity( $item );
			$item['product_id']   = (int) $identity['product_id'];
			$item['variation_id'] = (int) $identity['variation_id'];
			$product_id           = isset( $item['product_id'] ) ? absint( $item['product_id'] ) : ( isset( $item['id'] ) ? absint( $item['id'] ) : 0 );
			if ( ! $product_id ) {
				continue;
			}

			$wc_product = wc_get_product( $product_id );
			if ( ! $wc_product ) {
				continue;
			}

			$is_variable = $wc_product->is_type( 'variable' );
			// Only a builder rename is kept: the stored `name` goes stale after a WooCommerce rename and
			// may be a per-variation compound name, where the parent card needs the parent title.
			$name = (string) apply_filters(
				'revenue_campaign_product_title',
				$wc_product->get_name(),
				array(
					'product' => $wc_product,
					'row'     => $item,
					'context' => 'normal_discount',
				)
			);

			// Raw prices. Variable parents never store `_regular_price` (WooCommerce clears it on sync), so
			// get_regular_price() returns '' there; use the synced min-variation regular price.
			$regular_price_raw = $is_variable
				? (float) $wc_product->get_variation_regular_price( 'min', false )
				: (float) $wc_product->get_regular_price();
			$active_price_raw  = (float) $wc_product->get_price();

			// Resolve default image
			$image_id  = $wc_product->get_image_id();
			$image_url = $image_id ? wp_get_attachment_url( $image_id ) : wc_placeholder_img_src();
			if ( ! $image_url ) {
				$image_url = wc_placeholder_img_src();
			}

			// Apply discount configuration
			$discount_type  = sanitize_key( (string) ( $item['discount_type'] ?? 'percentage' ) );
			$discount_value = (float) ( $item['discount_value'] ?? 0 );

			$canonical_type = Campaign_Pricing_Entry::get_aliases()[ $discount_type ] ?? $discount_type;

			// Respect the campaign's pricing basis. The base is resolved from an override array so the
			// variable-product fix above carries through (resolve_campaign_base_price() would call
			// get_regular_price() on the parent and hit the same empty value).
			$raw_base_price    = Campaign_Pricing_Util::resolve_campaign_base_price(
				array(
					'data'                    => $wc_product,
					'revx_base_regular_price' => $regular_price_raw,
					'revx_base_active_price'  => $active_price_raw,
				),
				$pricing_basis
			);
			$raw_offered_price = Campaign_Pricing_Util::is_discount_active( $canonical_type, $discount_value )
				? Campaign_Pricing_Util::calculate_discounted_price( $raw_base_price, $canonical_type, $discount_value )
				: $raw_base_price;

			$display_prices   = Campaign_Pricing_Util::display_price_pair( $wc_product, $raw_base_price, $raw_offered_price );
			$active_price     = (float) $display_prices['display_base_price'];
			$discounted_price = (float) $display_prices['display_offered_price'];
			// The strike-through must be the price the discount was taken from (the resolved basis), or an
			// active-price basis on a sale product would overstate the discount.
			$regular_price = $active_price;

				$save_label = '';
			if ( Campaign_Pricing_Util::is_discount_active( $canonical_type, $discount_value ) && $active_price > $discounted_price ) {
				$discount_formatted = 'percentage' === $canonical_type
					? (int) $discount_value . '%'
					: Campaign_Pricing_Util::format_badge_currency_amount( Currency_Switcher_Manager::convert_price( $active_price - $discounted_price ) );
				$save_label         = Campaign_Pricing_Util::format_discount_badge_text(
					$badge_text_template,
					$discount_type,
					$discount_value,
					$discount_formatted,
					$has_custom_badge_text
				);
			}

			// Build variations JSON structure if variable product
			$variation_json  = '{}';
			$variations_list = array();
			$attributes_data = array();

			$allowed_variation_ids = array_values( array_filter( array_map( 'absint', (array) ( $item['allowed_variation_ids'] ?? array() ) ) ) );
			$variation_discounts   = is_array( $item['variation_discounts'] ?? null ) ? (array) $item['variation_discounts'] : array();

			if ( $is_variable ) {
				$allowed_variation_id_map = ! empty( $allowed_variation_ids )
					? array_fill_keys( $allowed_variation_ids, true )
					: array();
				$attribute_value_sets     = array();

				foreach ( (array) $wc_product->get_available_variations() as $variation_row ) {
					$variation_id = (int) ( $variation_row['variation_id'] ?? 0 );
					if ( $variation_id <= 0 ) {
						continue;
					}

					if ( ! empty( $allowed_variation_id_map ) && empty( $allowed_variation_id_map[ $variation_id ] ) ) {
						continue;
					}

					foreach ( (array) ( $variation_row['attributes'] ?? array() ) as $raw_name => $raw_value ) {
						$key = 'attribute_' . sanitize_title( str_replace( 'attribute_', '', (string) $raw_name ) );
						if ( '' === (string) $raw_value ) {
							continue;
						}
						if ( ! isset( $attribute_value_sets[ $key ] ) ) {
							$attribute_value_sets[ $key ] = array();
						}
						$attribute_value_sets[ $key ][ (string) $raw_value ] = true;
					}
				}

				foreach ( (array) $wc_product->get_variation_attributes() as $attr_name => $values ) {
					$key                = sanitize_title( str_replace( 'attribute_', '', (string) $attr_name ) );
					$taxonomy_name      = 'attribute_' . $key;
					$allowed_values_map = isset( $attribute_value_sets[ $taxonomy_name ] ) && is_array( $attribute_value_sets[ $taxonomy_name ] )
						? $attribute_value_sets[ $taxonomy_name ]
						: array();

					$option_entries     = array();
					$attribute_taxonomy = str_replace( 'attribute_', '', $taxonomy_name );
					foreach ( array_values( array_map( 'strval', (array) $values ) ) as $option_value ) {
						if ( ! empty( $allowed_values_map ) && empty( $allowed_values_map[ $option_value ] ) ) {
							continue;
						}
						$option_label = $option_value;
						if ( taxonomy_exists( $attribute_taxonomy ) ) {
							$term = get_term_by( 'slug', $option_value, $attribute_taxonomy );
							if ( $term && ! is_wp_error( $term ) ) {
								$option_label = (string) $term->name;
							}
						}
						$option_entries[] = array(
							'value' => $option_value,
							'label' => $option_label,
						);
					}

					$attributes_data[] = array(
						'name'    => $taxonomy_name,
						'label'   => wc_attribute_label( str_replace( 'attribute_', '', $taxonomy_name ) ),
						'options' => $option_entries,
					);
				}

				foreach ( (array) $wc_product->get_available_variations() as $variation_row ) {
					$variation_id = (int) ( $variation_row['variation_id'] ?? 0 );
					if ( $variation_id <= 0 ) {
						continue;
					}
					if ( ! empty( $allowed_variation_id_map ) && empty( $allowed_variation_id_map[ $variation_id ] ) ) {
						continue;
					}

					$attrs = array();
					foreach ( (array) ( $variation_row['attributes'] ?? array() ) as $raw_name => $raw_value ) {
						$key           = 'attribute_' . sanitize_title( str_replace( 'attribute_', '', (string) $raw_name ) );
						$attrs[ $key ] = (string) $raw_value;
					}

					$var_product = wc_get_product( $variation_id );
					if ( ! $var_product instanceof \WC_Product ) {
						continue;
					}

					$row_discount_type  = sanitize_key( (string) ( $variation_discounts[ $variation_id ]['discount_type'] ?? $discount_type ) );
					$row_discount_value = (float) ( $variation_discounts[ $variation_id ]['discount_value'] ?? $discount_value );
					$row_canonical_type = Campaign_Pricing_Entry::get_aliases()[ $row_discount_type ] ?? $row_discount_type;

					// Respect the campaign's configured pricing basis here too,
					// same as the parent product above.
					$var_price_pair       = Campaign_Pricing_Util::product_display_price_pair(
						$var_product,
						$pricing_basis,
						$row_canonical_type,
						$row_discount_value
					);
					$var_act_price        = (float) $var_price_pair['display_base_price'];
					$var_discounted_price = (float) $var_price_pair['display_offered_price'];
					// Same as the parent: strike-through is the resolved basis, not the variation's regular price.
					$var_reg_price = $var_act_price;

					$var_image_id  = $variation_row['image_id'] ?? 0;
					$var_image_url = $var_image_id ? wp_get_attachment_url( $var_image_id ) : $image_url;

					$variations_list[] = array(
						'variation_id'       => $variation_id,
						'attributes'         => $attrs,
						'regular_price'      => $var_reg_price,
						'sale_price'         => $var_act_price,
						'price'              => $var_act_price,
						'discounted_price'   => $var_discounted_price,
						'regular_price_html' => $var_discounted_price < $var_act_price ? wp_strip_all_tags( wc_price( $var_reg_price ) ) : '',
						'price_html'         => wp_strip_all_tags( Campaign_Pricing_Util::format_discounted_price_html( $var_discounted_price, $var_act_price ) ),
						'image'              => array(
							'src' => (string) ( $variation_row['image']['src'] ?? $var_image_url ),
							'alt' => (string) ( $variation_row['image']['alt'] ?? $name ),
						),
						// Kept in the list so its options still show; the storefront greys out what only it offers.
						'is_available'       => Variation_Selector_Builder::is_variation_available( $var_product ),
					);
				}

				// Starting pick: the product default when buyable, else the first buyable variation.
				$attributes_data = Variation_Selector_Builder::apply_initial_selection( $wc_product, $attributes_data, $variations_list );

				$variation_json = wp_json_encode(
					array(
						'attributes' => $attributes_data,
						'variations' => $variations_list,
					)
				);

				if ( empty( $variations_list ) ) {
					continue;
				}
			}

			// Pre-format prices for dumb output. Strike-through only when the offer is a real reduction (a
			// fixed price above base is not), matching the `showStrike`/`showBadge` gate in the React preview.
			$formatted_regular_price    = $discounted_price < $active_price ? wp_strip_all_tags( wc_price( $regular_price ) ) : '';
			$formatted_discounted_price = wp_strip_all_tags( Campaign_Pricing_Util::format_discounted_price_html( $discounted_price, $active_price ) );

			$normalized_products[] = array(
				'id'                      => $product_id,
				'name'                    => $name,
				'image_url'               => $image_url,
				'is_variable'             => $is_variable,
				'regular_price'           => $regular_price,
				'price'                   => $active_price,
				'discounted_price'        => $discounted_price,
				'regular_price_html'      => $formatted_regular_price,
				'discounted_price_html'   => $formatted_discounted_price,
				'save_label'              => $save_label,
				'badge'                   => sanitize_text_field( (string) ( $item['badge'] ?? '' ) ),
				'quantity'                => max( 1, (int) ( $item['quantity'] ?? 1 ) ),
				'variation_selector_json' => $variation_json,
				'attributes'              => $attributes_data,
				'variations'              => $variations_list,
				'checkbox_id'             => 'revx-normal-' . $campaign_id . '-' . $index . '-' . $product_id,
			);
		}

		$template_type = (string) ( $design['template_type'] ?? 'light' );

		$model = array(
			'campaign_id'        => $campaign_id,
			'campaign_type'      => 'normal_discount',
			'campaign_settings'  => array(
				'show_free_shipping'   => (bool) $show_free_shipping,
				'product_click_action' => sanitize_key( (string) ( $settings['product_click_action'] ?? 'go_to_product_page' ) ),
			),
			'design_settings'    => array(
				'theme_color'   => $theme_color,
				'template_type' => $template_type,
				'template_size' => $template_size,
			),
			'text_settings'      => array(
				'title'                 => (string) ( $text['heading'] ?? '' ),
				'subtitle'              => (string) ( $text['subheading'] ?? '' ),
				'button_text'           => (string) ( $text['button_text'] ?? __( 'Add to Cart', 'revenue' ) ),
				'badge_text'            => ! empty( $text['badge_text'] ) ? (string) $text['badge_text'] : '',
				'free_shipping_message' => $free_shipping_message,
			),
			'countdown_settings' => array(
				'show_countdown'    => (bool) $countdown_enabled,
				'countdown_seconds' => (int) $countdown_seconds,
				'countdown_message' => $countdown_message,
			),
			'products'           => $normalized_products,
		);

		return apply_filters( 'revenue_normal_discount_template_view_model', $model, $campaign );
	}

	/**
	 * Build storefront product rows from builder promotion offers.
	 *
	 * @param array $settings Campaign settings.
	 * @return array
	 */
	private static function build_products_from_promotion_offers( array $settings ): array {
		$promotion_offers = is_array( $settings['promotion_offers'] ?? null ) ? $settings['promotion_offers'] : array();
		if ( empty( $promotion_offers ) ) {
			return array();
		}

		$products = array();
		foreach ( array_values( $promotion_offers ) as $offer_index => $offer ) {
			if ( ! is_array( $offer ) || empty( $offer['products'] ) || ! is_array( $offer['products'] ) ) {
				continue;
			}

			$offer_quantity       = max( 1, (int) ( $offer['quantity'] ?? 1 ) );
			$offer_discount_type  = sanitize_key( (string) ( $offer['discount_type'] ?? 'percentage' ) );
			$offer_discount_value = (float) ( $offer['discount_value'] ?? 0 );
			$offer_badge          = (string) ( $offer['badge'] ?? '' );

			foreach ( array_values( $offer['products'] ) as $product_index => $product ) {
				if ( ! is_array( $product ) ) {
					continue;
				}

				$products[] = array_merge(
					$product,
					array(
						'quantity'       => max( 1, (int) ( $product['quantity'] ?? $offer_quantity ) ),
						'discount_type'  => $offer_discount_type,
						'discount_value' => $offer_discount_value,
						'badge'          => $offer_badge,
						'sort_order'     => $offer_index * 1000 + $product_index,
					)
				);
			}
		}

		return $products;
	}

	/**
	 * Group variation rows by parent product so selected variations are represented in one parent card.
	 *
	 * @param array $rows Raw campaign product rows.
	 * @return array
	 */
	private static function group_rows_by_parent( array $rows ): array {
		$grouped = array();
		$result  = array();

		foreach ( $rows as $row ) {
			$identity            = self::resolve_row_identity( is_array( $row ) ? $row : array() );
			$variation_id        = (int) $identity['variation_id'];
			$parent_id           = (int) $identity['product_id'];
			$row['variation_id'] = $variation_id;
			$row['product_id']   = $parent_id;
			if ( $variation_id <= 0 || $parent_id <= 0 ) {
				$result[] = $row;
				continue;
			}

			$key = 'parent_' . $parent_id;
			if ( ! isset( $grouped[ $key ] ) ) {
				$grouped[ $key ] = array(
					'base' => $row,
					'rows' => array(),
				);
			}

			$grouped[ $key ]['rows'][] = $row;
		}

		foreach ( $grouped as $group ) {
			$rows_in_group = $group['rows'];
			usort(
				$rows_in_group,
				static function ( array $a, array $b ): int {
					return (int) ( $a['sort_order'] ?? 0 ) <=> (int) ( $b['sort_order'] ?? 0 );
				}
			);

			$base_row            = $group['base'];
			$allowed             = array();
			$variation_discounts = array();
			foreach ( $rows_in_group as $entry ) {
				$vid = (int) ( $entry['variation_id'] ?? 0 );
				if ( $vid <= 0 ) {
					continue;
				}

				$allowed[]                   = $vid;
				$variation_discounts[ $vid ] = array(
					'discount_type'  => sanitize_key( (string) ( $entry['discount_type'] ?? 'percentage' ) ),
					'discount_value' => max( 0.0, (float) ( $entry['discount_value'] ?? 0 ) ),
				);
			}

			$base_row['variation_id']          = (int) ( $allowed[0] ?? 0 );
			$base_row['allowed_variation_ids'] = array_values( array_unique( $allowed ) );
			$base_row['variation_discounts']   = $variation_discounts;
			$base_row['quantity']              = max( 1, (int) ( $base_row['quantity'] ?? 1 ) );
			$result[]                          = $base_row;
		}

		usort(
			$result,
			static function ( array $a, array $b ): int {
				return (int) ( $a['sort_order'] ?? 0 ) <=> (int) ( $b['sort_order'] ?? 0 );
			}
		);

		return $result;
	}

	/**
	 * Resolve normalized parent/variation identity for a campaign row.
	 *
	 * Supports legacy rows where `product_id` stores a variation id.
	 *
	 * @param array $row Campaign product row.
	 * @return array{product_id:int,variation_id:int}
	 */
	private static function resolve_row_identity( array $row ): array {
		$product_id   = absint( $row['product_id'] ?? $row['id'] ?? 0 );
		$variation_id = absint( $row['variation_id'] ?? 0 );

		if ( $variation_id <= 0 && $product_id > 0 ) {
			$product = wc_get_product( $product_id );
			if ( $product && $product->is_type( 'variation' ) ) {
				$variation_id = (int) $product->get_id();
				$product_id   = (int) $product->get_parent_id();
			}
		}

		if ( $variation_id > 0 && $product_id <= 0 ) {
			$variation = wc_get_product( $variation_id );
			if ( $variation && $variation->is_type( 'variation' ) ) {
				$product_id = (int) $variation->get_parent_id();
			}
		}

		return array(
			'product_id'   => max( 0, (int) $product_id ),
			'variation_id' => max( 0, (int) $variation_id ),
		);
	}
}
