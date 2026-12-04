<?php

namespace Revenue\Includes\Extensions\Fbt_Sources;

use Revenue\Includes\Extensions\Contracts\Fbt_Source;

defined( 'ABSPATH' ) || exit;

/**
 * Manually specified products from campaign configuration.
 */
final class Specific_Products_Source implements Fbt_Source {

	public function id(): string {
		return 'specific_products';
	}

	public function get_products( \WC_Product $context_product, array $rule, int $limit, int $min_co ): array {
		$ids  = array();
		$list = (array) ( $rule['suggested_product_list'] ?? array() );
		foreach ( $list as $entry ) {
			$pid = (int) ( $entry['product_id'] ?? $entry['id'] ?? 0 );
			if ( $pid > 0 ) {
				$ids[] = $pid;
			}
		}
		return $ids;
	}
}
