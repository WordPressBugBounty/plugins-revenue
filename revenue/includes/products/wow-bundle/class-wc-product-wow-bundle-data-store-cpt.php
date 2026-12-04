<?php
/**
 * Wow Bundle product data store.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Products\Wow_Bundle;

defined( 'ABSPATH' ) || exit;

/**
 * CPT data store for the `wow_bundle` product type.
 *
 * Registered against `product-wow_bundle` by Product_Type_Registrar::init(). Without that, core's
 * `explode('-', $object_type)[0]` fallback uses the plain product store.
 *
 * - `$internal_meta_keys` gains the `_revx_*` keys so they stay out of `get_meta_data()` and are not
 *   copied by admin duplication (a copy would keep the source `_revx_campaign_id`).
 * - `get_data_for_lookup_table()` feeds `_revx_max_price` into `max_price`. Core reads the single
 *   `_price` for both min and max; `_price` already holds the rollup minimum. Falls through to core
 *   when `_revx_max_price` is unset.
 *
 * `read_product_data()` is not overridden: the `_revx_*` keys are not WC_Data props, so there is
 * nothing to populate. See docs/campaigns/bundle-product/README.md Part B.
 */
class WC_Product_Wow_Bundle_Data_Store_CPT extends \WC_Product_Data_Store_CPT {

	/**
	 * Extend the parent's internal meta key list with the Wow Bundle postmeta keys.
	 *
	 * Merges onto the property's default so a future core addition is not dropped.
	 */
	public function __construct() {
		$this->internal_meta_keys = array_merge(
			$this->internal_meta_keys,
			array(
				'_revx_campaign_id',
				'_revx_max_price',
				'_revx_max_regular_price',
				'_revx_link_origin',
				'_revx_pre_bundle_price',
			)
		);
	}

	/**
	 * Get data to save to a lookup table, with `max_price` widened from `_revx_max_price`.
	 *
	 * @param int    $id    ID of object to update.
	 * @param string $table Lookup table name.
	 * @return array
	 */
	protected function get_data_for_lookup_table( $id, $table ) {

		$data = parent::get_data_for_lookup_table( $id, $table );

		if ( 'wc_product_meta_lookup' !== $table ) {
			return $data;
		}

		$max_price = get_post_meta( $id, '_revx_max_price', true );

		if ( '' !== $max_price ) {
			$data['max_price'] = wc_format_decimal( $max_price );
		}

		return $data;
	}

	/**
	 * Rewrite this product's `wc_product_meta_lookup` row now.
	 *
	 * Core refreshes the lookup from `$this->updated_props`, and `_revx_max_price` is postmeta, so a
	 * rollup that moves only the ceiling would leave the catalog price filter stale. The parent's
	 * `update_lookup_table()` is protected, and the public core alternative rebuilds the whole catalog.
	 *
	 * @since 3.0.0
	 * @param int $product_id Product ID.
	 * @return void
	 */
	public function refresh_lookup_row( $product_id ) {

		$product_id = absint( $product_id );

		if ( $product_id ) {
			$this->update_lookup_table( $product_id, 'wc_product_meta_lookup' );
		}
	}
}
