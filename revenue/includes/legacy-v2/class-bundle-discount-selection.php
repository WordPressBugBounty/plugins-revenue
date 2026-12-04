<?php
/**
 * Validate storefront selections against a saved legacy bundle.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Legacy_V2;

defined( 'ABSPATH' ) || exit;

final class Bundle_Discount_Selection {

	/**
	 * Resolve the selected offer rows and qualifying trigger before changing the cart.
	 *
	 * @param array $campaign Saved campaign with its include and exclude rows.
	 * @param array $request  Sanitized bundle request.
	 * @return array|null Validated selections, or null for an invalid selection.
	 */
	public static function resolve( array $campaign, array $request ): ?array {
		$slots = self::offer_slots( $campaign['offers'] ?? array() );
		$rows  = $request['products'] ?? array();

		// Older forms leave the bundle contents implicit. An ambiguous variable choice
		// still requires a selection, while fixed products can be resolved from the offer.
		if ( ! $rows ) {
			foreach ( $slots as $product_slots ) {
				foreach ( $product_slots as $slot ) {
					if ( 1 !== count( $slot['ids'] ) ) {
						return null;
					}
					$rows[] = array(
						'product_id' => (int) key( $slot['ids'] ),
						'quantity'   => $slot['quantity'],
					);
				}
			}
			if ( 'yes' === ( $campaign['bundle_with_trigger_products_enabled'] ?? '' ) && ! empty( $request['trigger_product_id'] ) ) {
				$rows[] = array(
					'product_id' => $request['trigger_product_id'],
					'is_trigger' => 'yes',
				);
			}
		}

		$products         = array();
		$trigger_products = array();
		foreach ( $rows as $row ) {
			$selection = self::product_selection( $row );
			if ( null === $selection ) {
				return null;
			}
			$product_id = $selection['product_id'];

			if ( 'yes' === ( $row['is_trigger'] ?? '' ) ) {
				if ( isset( $trigger_products[ $product_id ] ) || ! self::is_trigger( $campaign, $selection ) ) {
					return null;
				}
				$selection['quantity']           = 1;
				$selection['is_trigger']         = 'yes';
				$trigger_products[ $product_id ] = $selection;
			} else {
				if ( empty( $slots[ $product_id ] ) ) {
					return null;
				}
				$quantity = self::take_offer_slot( $slots[ $product_id ], $selection, $row['quantity'] ?? null );
				if ( null === $quantity ) {
					return null;
				}
				$selection['quantity']   = $quantity;
				$selection['is_trigger'] = 'no';
			}

			$products[] = $selection;
		}

		return $products ? array(
			'products'         => $products,
			'trigger_products' => $trigger_products,
		) : null;
	}

	/**
	 * Index the saved offers by product. Each group of sibling variations is one
	 * selection per offer, matching the grouped rows on the storefront.
	 *
	 * @param array $offers Saved offers.
	 * @return array
	 */
	private static function offer_slots( array $offers ): array {
		$slots = array();
		foreach ( $offers as $offer ) {
			$groups = array();
			foreach ( (array) ( $offer['products'] ?? array() ) as $id ) {
				$product = (int) $id > 0 ? wc_get_product( (int) $id ) : false;
				if ( $product ) {
					$group_id = $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : $product->get_id();

					$groups[ $group_id ][ $product->get_id() ] = true;
				}
			}
			foreach ( $groups as $product_id => $ids ) {
				$slots[ $product_id ][] = array(
					'ids'      => $ids,
					'quantity' => max( 1, (int) ( $offer['quantity'] ?? 1 ) ),
				);
			}
		}
		return $slots;
	}

	/**
	 * Consume a matching saved slot once and read its child quantity.
	 *
	 * @param array    $slots    Slots for this product.
	 * @param array    $item     Validated product and variation.
	 * @param int|null $quantity Requested quantity, used to distinguish repeated saved slots.
	 * @return int|null
	 */
	private static function take_offer_slot( array &$slots, array $item, ?int $quantity ): ?int {
		foreach ( $slots as $index => $slot ) {
			if ( ( isset( $slot['ids'][ $item['product_id'] ] ) || isset( $slot['ids'][ $item['variation_id'] ] ) )
				&& ( null === $quantity || $slot['quantity'] === $quantity ) ) {
				unset( $slots[ $index ] );
				return $slot['quantity'];
			}
		}
		return null;
	}

	/**
	 * Resolve a simple product or a variation of the selected parent.
	 *
	 * @param array $row Sanitized request row.
	 * @return array|null
	 */
	private static function product_selection( array $row ): ?array {
		$product      = wc_get_product( $row['product_id'] );
		$variation_id = $row['variation_id'] ?? 0;
		if ( ! $product ) {
			return null;
		}
		if ( $product->is_type( 'variation' ) ) {
			if ( $variation_id && $variation_id !== $product->get_id() ) {
				return null;
			}
			$variation_id = $product->get_id();
			$product      = wc_get_product( $product->get_parent_id() );
		}
		if ( ! $product || ( $product->is_type( 'variable' ) && ! $variation_id ) ) {
			return null;
		}

		$selected = $variation_id ? wc_get_product( $variation_id ) : $product;
		if ( ! $selected || ! $selected->is_purchasable() || ! $selected->is_in_stock() ) {
			return null;
		}
		$attributes = array();
		if ( $variation_id ) {
			if ( ! $selected->is_type( 'variation' ) || (int) $selected->get_parent_id() !== $product->get_id() ) {
				return null;
			}
			$attributes = self::variation_attributes( $product, $selected, $row['selected_attributes'] ?? array() );
			if ( null === $attributes ) {
				return null;
			}
		}

		return array(
			'product_id'          => $product->get_id(),
			'variation_id'        => $variation_id,
			'selected_attributes' => $attributes,
		);
	}

	/**
	 * Preserve catalog attributes and validate shopper choices for wildcard attributes.
	 *
	 * @param \WC_Product           $parent_product Parent product.
	 * @param \WC_Product_Variation $variation      Selected variation.
	 * @param array                 $posted         Sanitized attribute values.
	 * @return array|null
	 */
	private static function variation_attributes( $parent_product, $variation, array $posted ): ?array {
		$saved      = $variation->get_variation_attributes();
		$attributes = array();
		foreach ( $parent_product->get_attributes() as $name => $attribute ) {
			if ( ! $attribute->get_variation() ) {
				continue;
			}
			$key   = 'attribute_' . sanitize_title( $name );
			$fixed = (string) ( $saved[ $key ] ?? '' );
			$value = $posted[ $key ] ?? $fixed;
			if ( '' === $fixed ? ! in_array( $value, $attribute->get_slugs(), true ) : $value !== $fixed ) {
				return null;
			}
			$attributes[ $key ] = $value;
		}
		return $attributes;
	}

	/**
	 * Check a trigger against legacy product or category targeting and exclusions.
	 *
	 * @param array $campaign Saved campaign settings.
	 * @param array $item     Validated product and variation.
	 * @return bool
	 */
	private static function is_trigger( array $campaign, array $item ): bool {
		if ( 'yes' !== ( $campaign['bundle_with_trigger_products_enabled'] ?? '' ) ) {
			return false;
		}

		$type     = $campaign['campaign_trigger_type'] ?? '';
		$products = array_filter( array( $item['product_id'], $item['variation_id'] ) );
		$include  = $campaign['campaign_trigger_items'] ?? array();
		$exclude  = $campaign['campaign_trigger_exclude_items'] ?? array();
		$terms    = array();
		if ( 'category' === $type || $exclude ) {
			$terms = wc_get_product_term_ids( $item['product_id'], 'product_cat' );
			foreach ( $terms as $term_id ) {
				$terms = array_merge( $terms, get_ancestors( $term_id, 'product_cat', 'taxonomy' ) );
			}
			$terms = array_map( 'intval', $terms );
		}

		return ! self::matches_target( $exclude, $products, $terms, 'products' )
			&& ( 'all_products' === $type || self::matches_target( $include, $products, $terms, $type ) );
	}

	/**
	 * Match a saved target row against a resolved product or category.
	 *
	 * @param array  $rows         Saved target rows.
	 * @param array  $products     Matched product and variation IDs.
	 * @param array  $terms        Matched category IDs.
	 * @param string $default_type Target type for older rows.
	 * @return bool
	 */
	private static function matches_target( array $rows, array $products, array $terms, string $default_type ): bool {
		foreach ( $rows as $row ) {
			$type = empty( $row['trigger_type'] ) ? $default_type : $row['trigger_type'];
			$ids  = 'category' === $type ? $terms : ( 'products' === $type ? $products : array() );
			if ( in_array( (int) ( $row['item_id'] ?? 0 ), $ids, true ) ) {
				return true;
			}
		}
		return false;
	}
}
