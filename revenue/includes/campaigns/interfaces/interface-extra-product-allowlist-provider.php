<?php
/**
 * Extra-product allow-list contract.
 *
 * Implemented by handlers that add "extra" cart items (free gifts, upsells, offer products)
 * so the add-to-cart service can validate a posted extra item against the campaign config
 * instead of trusting the AJAX payload.
 *
 * @package Revenue\Includes\Campaigns\Interfaces
 */

namespace Revenue\Includes\Campaigns\Interfaces;

defined( 'ABSPATH' ) || exit;

/**
 * Defines how a campaign type validates posted "extra" cart items.
 */
interface Extra_Product_Allowlist_Provider {

	/**
	 * Decide whether a posted product needs an allow-list check, and which bucket applies
	 * (e.g. 'free_gift', 'upsell', 'y_product').
	 *
	 * Return null for a genuine main/trigger product that should pass through unchecked.
	 *
	 * @param array $posted_product Normalized posted product row (product_id, variation_id, quantity, plus type-marker keys such as revx_extra_type or is_x_product).
	 * @param array $campaign       Campaign data, to check a type-marker claim against the real configuration.
	 * @param array $context        Extra context, e.g. array( 'product_id' => int, 'posted_products' => array ).
	 * @return string|null
	 */
	public function resolve_extra_product_bucket( array $posted_product, array $campaign = array(), array $context = array() ): ?string;

	/**
	 * Return the allow-list for a bucket: "{product_id}:{variation_id}" => max quantity.
	 *
	 * variation_id = 0 also matches any variation, unless the campaign pinned a variation for that row.
	 *
	 * @param array  $campaign Campaign data (with campaign_settings).
	 * @param string $bucket   Value returned by resolve_extra_product_bucket().
	 * @param array  $context  Extra context, e.g. array( 'tier_index' => int ).
	 * @return array<string,int>
	 */
	public function get_extra_product_allowlist( array $campaign, string $bucket, array $context = array() ): array;
}
