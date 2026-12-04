<?php

namespace Revenue\Includes\Extensions\Trigger_Types;

defined( 'ABSPATH' ) || exit;

final class Only_Campaign_Products_Trigger extends Abstract_Trigger_Type {

	public function id(): string {
		return 'only_campaign_products';
	}

	public function matches( array $product_context_ids, array $category_context_ids, array $selected_ids, array $owned_product_ids ): bool {
		return $this->intersects( $product_context_ids, $owned_product_ids );
	}

	public function includes_owned_products( array $selected_ids, string $campaign_type ): bool {
		return true;
	}
}
