<?php
/**
 * Wow Mix Match product data store.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Products\Wow_Mix_Match;

defined( 'ABSPATH' ) || exit;

/**
 * CPT data store for the `wow_mix_match` product type.
 *
 * Mirrors WC_Product_Wow_Bundle_Data_Store_CPT. Feeds `_revx_max_price` into the lookup table's
 * `max_price` so catalog sort and price filter see the range.
 */
class WC_Product_Wow_Mix_Match_Data_Store_CPT extends \WC_Product_Data_Store_CPT {

	/**
	 * Add the `_revx_*` keys to the internal meta list so admin duplication does not copy the campaign link.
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
	 * Unchanged when `_revx_max_price` is not written yet.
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
	 * Core's `update_lookup_table()` is protected, and postmeta changes to `_revx_max_price` trigger no core refresh.
	 *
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
