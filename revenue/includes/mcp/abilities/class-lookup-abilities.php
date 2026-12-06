<?php
/**
 * Lookup tools for products and categories.
 *
 * @package Revenue
 * @since   3.2.0
 */

namespace Revenue\Includes\MCP\Abilities;

use Revenue\Includes\MCP\Access;
use Revenue\Includes\MCP\Lookup;
use Revenue\Includes\MCP\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Lets an AI assistant find the product and category IDs the campaign tools
 * need.
 */
final class Lookup_Abilities {

	/**
	 * Most results a lookup returns at once.
	 *
	 * @var int
	 */
	const MAX_RESULTS = 100;

	/**
	 * Return the tool definitions.
	 *
	 * @return array<string, array>
	 */
	public static function definitions(): array {
		return array(
			'revenue/search-products'   => array(
				'label'        => __( 'Search products', 'revenue' ),
				'description'  => __( 'Finds WooCommerce products by name or SKU and returns their IDs, type, SKU, prices and stock. Variable products also list their variation IDs. Use the IDs in campaign products and in product_ids.', 'revenue' ),
				'operation'    => Access::READ,
				'input_schema' => Schema::object(
					Schema::list_properties( __( 'Product name or SKU. Leave empty to list the newest products.', 'revenue' ) ) + array(
						'include_variations' => Schema::boolean( __( 'Also return matching variations as separate results.', 'revenue' ) ),
					)
				),
				'callback'     => array( __CLASS__, 'search_products' ),
			),
			'revenue/search-categories' => array(
				'label'        => __( 'Search product categories', 'revenue' ),
				'description'  => __( 'Finds WooCommerce product categories by name and returns their IDs, parent and product count. Use the IDs in category_ids.', 'revenue' ),
				'operation'    => Access::READ,
				'input_schema' => Schema::object( Schema::list_properties( __( 'Category name. Leave empty to list every category.', 'revenue' ) ) ),
				'callback'     => array( __CLASS__, 'search_categories' ),
			),
		);
	}

	/**
	 * Search products.
	 *
	 * @param array $input Tool input.
	 * @return array
	 */
	public static function search_products( array $input ): array {
		return Lookup::search_products(
			trim( (string) ( $input['search'] ?? '' ) ),
			max( 1, min( self::MAX_RESULTS, (int) ( $input['limit'] ?? 20 ) ) ),
			max( 0, (int) ( $input['offset'] ?? 0 ) ),
			! empty( $input['include_variations'] )
		);
	}

	/**
	 * Search categories.
	 *
	 * @param array $input Tool input.
	 * @return array
	 */
	public static function search_categories( array $input ): array {
		return Lookup::search_categories(
			trim( (string) ( $input['search'] ?? '' ) ),
			max( 1, min( self::MAX_RESULTS, (int) ( $input['limit'] ?? 20 ) ) ),
			max( 0, (int) ( $input['offset'] ?? 0 ) )
		);
	}
}
