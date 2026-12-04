<?php

namespace Revenue\Includes\Extensions\Trigger_Types;

defined( 'ABSPATH' ) || exit;

/**
 * Registered as `specific_products` and, for older saved campaigns, `products`.
 */
final class Specific_Products_Trigger extends Abstract_Trigger_Type {

	/**
	 * @var string
	 */
	private $id;

	public function __construct( string $id = 'specific_products' ) {
		$this->id = $id;
	}

	public function id(): string {
		return $this->id;
	}

	public function matches( array $product_context_ids, array $category_context_ids, array $selected_ids, array $owned_product_ids ): bool {
		if ( empty( $selected_ids ) ) {
			if ( empty( $owned_product_ids ) ) {
				return true;
			}

			return $this->intersects( $product_context_ids, $owned_product_ids );
		}

		return $this->intersects( $product_context_ids, $selected_ids );
	}

	public function row_item_type(): string {
		return 'specific_products' === $this->id ? 'products' : '';
	}

	public function default_selection(): string {
		return 'products';
	}

	public function includes_owned_products( array $selected_ids, string $campaign_type ): bool {
		return empty( $selected_ids );
	}
}
