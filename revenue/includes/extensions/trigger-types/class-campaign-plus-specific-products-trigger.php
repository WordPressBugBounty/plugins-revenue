<?php

namespace Revenue\Includes\Extensions\Trigger_Types;

defined( 'ABSPATH' ) || exit;

final class Campaign_Plus_Specific_Products_Trigger extends Abstract_Trigger_Type {

	public function id(): string {
		return 'campaign_plus_specific_products';
	}

	public function matches( array $product_context_ids, array $category_context_ids, array $selected_ids, array $owned_product_ids ): bool {
		if ( $this->intersects( $product_context_ids, $owned_product_ids ) ) {
			return true;
		}

		return $this->intersects( $product_context_ids, $selected_ids );
	}

	public function row_item_type(): string {
		return 'products';
	}

	public function default_selection(): string {
		return 'products';
	}

	public function includes_owned_products( array $selected_ids, string $campaign_type ): bool {
		return true;
	}
}
