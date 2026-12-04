<?php
/** Server-owned membership for legacy volume offers. @package Revenue */
namespace Revenue\Includes\Legacy_V2;

defined( 'ABSPATH' ) || exit;

final class Volume_Discount_Eligibility {
	/** Read authoritative V2 settings, including the separate targeting table. */
	public static function get_campaign( $campaign_id ): array {
		$row = Legacy_V2_Repository::get_campaign( (int) $campaign_id );
		if ( ! is_array( $row ) ) {
			return array();
		}
		$campaign                                   = array_merge( Legacy_V2_Repository::get_campaign_meta( $campaign_id ), $row );
		$campaign['campaign_trigger_items']         = Legacy_V2_Repository::get_campaign_triggers( $campaign_id );
		$campaign['campaign_trigger_exclude_items'] = Legacy_V2_Repository::get_campaign_trigger_excludes( $campaign_id );
		return $campaign;
	}

	/** Parent selections include their variations; an individual variation includes only itself. */
	public static function is_eligible( array $campaign, $product_id, $variation_id = 0 ): bool {
		if ( 'volume_discount' !== ( $campaign['campaign_type'] ?? '' )
			|| ! in_array( $campaign['campaign_status'] ?? '', array( 'publish', 'active' ), true )
			|| ! \Revenue\Includes\Campaigns\Campaign_Runnable::is_id_eligible( (int) ( $campaign['id'] ?? 0 ) )
		) {
			return false;
		}
		try {
			if ( ! Campaign_Runtime_Bootstrap::get_legacy_functions()->is_campaign_eligible( $campaign ) ) {
				return false;
			}
		} catch ( \Exception $exception ) {
			// Malformed stored dates cannot authorize a price change.
			return false;
		}

		$product_id   = (int) $product_id;
		$variation_id = (int) $variation_id;
		$product      = wc_get_product( $product_id );
		if ( ! $product || $product_id <= 0 || $variation_id < 0 ) {
			return false;
		}
		$ids = array( $product_id );
		if ( $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation || ! $variation->is_type( 'variation' ) || (int) $variation->get_parent_id() !== $product_id ) {
				return false;
			}
			$ids[] = $variation_id;
		} elseif ( $product->is_type( 'variation' ) ) {
			$product_id = (int) $product->get_parent_id();
			if ( ! $product_id || ! wc_get_product( $product_id ) ) {
				return false;
			}
			$ids[] = $product_id;
		}

		$categories = wc_get_product_term_ids( $product_id, 'product_cat' );
		foreach ( $categories as $category_id ) {
			$categories = array_merge( $categories, get_ancestors( $category_id, 'product_cat', 'taxonomy' ) );
		}
		$categories = array_map( 'intval', $categories );
		if ( self::matches( $campaign['campaign_trigger_exclude_items'] ?? array(), $ids, $categories, 'products' ) ) {
			return false;
		}
		$type = $campaign['campaign_trigger_type'] ?? '';
		return 'all_products' === $type
			|| ( in_array( $type, array( 'products', 'category' ), true )
				&& self::matches( $campaign['campaign_trigger_items'] ?? array(), $ids, $categories, $type ) );
	}

	private static function matches( array $rows, array $ids, array $categories, string $default_type ): bool {
		foreach ( $rows as $row ) {
			$type     = $row['trigger_type'] ?? $default_type;
			$haystack = 'category' === $type ? $categories : ( 'products' === $type ? $ids : array() );
			if ( in_array( (int) ( $row['item_id'] ?? 0 ), $haystack, true ) ) {
				return true;
			}
		}
		return false;
	}

	/** Restore the underlying WooCommerce price, even when this cart object was discounted earlier. */
	public static function restore_price( array $item ) {
		$product = wc_get_product( (int) ( ! empty( $item['variation_id'] ) ? $item['variation_id'] : $item['product_id'] ) );
		$price   = $product ? $product->get_price( 'edit' ) : $item['data']->get_regular_price( 'edit' );
		$item['data']->set_price( $price );
		return $price;
	}
}
