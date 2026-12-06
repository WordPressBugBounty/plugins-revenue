<?php
/**
 * Product and category lookups for the WowRevenue AI tools.
 *
 * @package Revenue
 * @since   3.2.0
 */

namespace Revenue\Includes\MCP;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the product, variation and category IDs an AI assistant sends.
 *
 * Every ID is checked against a real record before it is saved, so a typo or
 * an invented ID is refused with a message that names it instead of being
 * stored as a campaign target that never matches.
 */
final class Lookup {

	/**
	 * Product statuses an assistant may target. Trashed and auto-draft
	 * products are left out.
	 *
	 * @var string[]
	 */
	const PRODUCT_STATUSES = array( 'publish', 'private', 'draft', 'pending', 'future' );

	/**
	 * Load a product or variation that may be used in a campaign.
	 *
	 * @param int $id Product or variation ID.
	 * @return \WC_Product|null
	 */
	public static function product( int $id ): ?\WC_Product {
		if ( $id <= 0 || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$product = wc_get_product( $id );
		if ( ! $product instanceof \WC_Product || ! in_array( $product->get_status(), self::PRODUCT_STATUSES, true ) ) {
			return null;
		}
		return $product;
	}

	/**
	 * Check a list of product or variation IDs.
	 *
	 * @param array  $ids   IDs.
	 * @param string $field Setting name, for the error message.
	 * @return int[]|\WP_Error The IDs, deduplicated, in the order sent.
	 */
	public static function product_ids( array $ids, string $field ) {
		$ids     = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		$missing = array();
		foreach ( $ids as $id ) {
			if ( ! self::product( $id ) ) {
				$missing[] = $id;
			}
		}
		if ( ! empty( $missing ) ) {
			return Fields::invalid(
				sprintf(
					/* translators: 1: setting name, 2: product IDs. */
					__( '"%1$s": no product or variation with ID %2$s. Find IDs with revenue-search-products.', 'revenue' ),
					$field,
					implode( ', ', $missing )
				)
			);
		}
		return $ids;
	}

	/**
	 * Check a list of product category IDs.
	 *
	 * @param array  $ids   Term IDs.
	 * @param string $field Setting name, for the error message.
	 * @return int[]|\WP_Error
	 */
	public static function category_ids( array $ids, string $field ) {
		$ids     = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		$missing = array();
		foreach ( $ids as $id ) {
			$term = get_term( $id, 'product_cat' );
			if ( ! $term instanceof \WP_Term ) {
				$missing[] = $id;
			}
		}
		if ( ! empty( $missing ) ) {
			return Fields::invalid(
				sprintf(
					/* translators: 1: setting name, 2: category IDs. */
					__( '"%1$s": no product category with ID %2$s. Find IDs with revenue-search-categories.', 'revenue' ),
					$field,
					implode( ', ', $missing )
				)
			);
		}
		return $ids;
	}

	/**
	 * The stored identity of a product or variation, as campaign rows keep it.
	 *
	 * @param int $id Product or variation ID, already checked.
	 * @return array{product_id: int, variation_id: int, name: string}
	 */
	public static function product_identity( int $id ): array {
		$product = self::product( $id );
		if ( ! $product ) {
			return array(
				'product_id'   => $id,
				'variation_id' => 0,
				'name'         => '',
			);
		}
		$parent = (int) $product->get_parent_id();
		return array(
			'product_id'   => $product->is_type( 'variation' ) && $parent ? $parent : $id,
			'variation_id' => $product->is_type( 'variation' ) ? $id : 0,
			'name'         => self::name( $product ),
		);
	}

	/**
	 * The ID an assistant uses for a stored campaign row: the variation when
	 * the row names one, otherwise the product.
	 *
	 * @param array $row Stored row with `product_id` and `variation_id`.
	 * @return int
	 */
	public static function row_id( array $row ): int {
		$variation = absint( $row['variation_id'] ?? 0 );
		return $variation ? $variation : absint( $row['product_id'] ?? ( $row['id'] ?? 0 ) );
	}

	/**
	 * Products with their names, for tool output.
	 *
	 * @param int[] $ids Product or variation IDs.
	 * @return array[]
	 */
	public static function product_references( array $ids ): array {
		$out = array();
		foreach ( array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) ) as $id ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
			$out[]   = array(
				'id'   => $id,
				'name' => $product instanceof \WC_Product ? self::name( $product ) : __( '(deleted product)', 'revenue' ),
			);
		}
		return $out;
	}

	/**
	 * Categories with their names, for tool output.
	 *
	 * @param int[] $ids Term IDs.
	 * @return array[]
	 */
	public static function category_references( array $ids ): array {
		$out = array();
		foreach ( array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) ) as $id ) {
			$term  = get_term( $id, 'product_cat' );
			$out[] = array(
				'id'   => $id,
				'name' => $term instanceof \WP_Term ? html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) : __( '(deleted category)', 'revenue' ),
			);
		}
		return $out;
	}

	/**
	 * Display name of a product. WooCommerce already adds a variation's
	 * attributes to its name.
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function name( \WC_Product $product ): string {
		return html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Search products by name or SKU.
	 *
	 * @param string $search     Search text. Empty lists the newest products.
	 * @param int    $limit      Maximum number of results.
	 * @param int    $offset     Results to skip.
	 * @param bool   $variations Whether variations are separate results.
	 * @return array{total: int, products: array[]}
	 */
	public static function search_products( string $search, int $limit, int $offset, bool $variations ): array {
		if ( '' === $search ) {
			$query = new \WP_Query(
				array(
					'post_type'      => $variations ? array( 'product', 'product_variation' ) : 'product',
					'post_status'    => self::PRODUCT_STATUSES,
					'posts_per_page' => $limit,
					'offset'         => $offset,
					'orderby'        => 'ID',
					'order'          => 'DESC',
					'fields'         => 'ids',
				)
			);
			$ids   = array_map( 'intval', $query->posts );
			$total = (int) $query->found_posts;
		} else {
			$store = \WC_Data_Store::load( 'product' );
			$found = array_values( array_filter( array_unique( array_map( 'intval', (array) $store->search_products( $search, '', $variations, true ) ) ) ) );
			rsort( $found );
			$total = count( $found );
			$ids   = array_slice( $found, $offset, $limit );
		}

		$products = array();
		foreach ( $ids as $id ) {
			$product = self::product( $id );
			if ( ! $product ) {
				continue;
			}
			$item = array(
				'id'            => $product->get_id(),
				'name'          => self::name( $product ),
				'type'          => $product->get_type(),
				'status'        => $product->get_status(),
				'sku'           => (string) $product->get_sku(),
				'price'         => (string) $product->get_price( 'edit' ),
				'regular_price' => (string) $product->get_regular_price( 'edit' ),
				'sale_price'    => (string) $product->get_sale_price( 'edit' ),
				'in_stock'      => $product->is_in_stock(),
			);
			if ( $product->get_parent_id() ) {
				$item['parent_id'] = $product->get_parent_id();
			}
			if ( $product->is_type( 'variable' ) ) {
				$item['variation_ids'] = array_slice( array_map( 'intval', $product->get_children() ), 0, 50 );
			}
			$products[] = $item;
		}

		return array(
			'total'    => $total,
			'products' => $products,
		);
	}

	/**
	 * Search product categories by name.
	 *
	 * @param string $search Search text. Empty lists every category.
	 * @param int    $limit  Maximum number of results.
	 * @param int    $offset Results to skip.
	 * @return array{total: int, categories: array[]}
	 */
	public static function search_categories( string $search, int $limit, int $offset ): array {
		$args = array(
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
			'orderby'    => 'name',
		);
		if ( '' !== $search ) {
			$args['search'] = $search;
		}
		$total = (int) wp_count_terms( $args );
		$terms = get_terms( $args + array( 'number' => $limit, 'offset' => $offset ) );

		$categories = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$categories[] = array(
				'id'            => (int) $term->term_id,
				'name'          => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
				'slug'          => $term->slug,
				'parent_id'     => (int) $term->parent,
				'product_count' => (int) $term->count,
			);
		}

		return array(
			'total'      => $total,
			'categories' => $categories,
		);
	}
}
