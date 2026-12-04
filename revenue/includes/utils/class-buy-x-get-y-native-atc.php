<?php
/**
 * Decides whether a Buy X Get Y campaign uses the native Add to Cart button or the legacy renderer.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils;

use Revenue\Includes\Utils\Legacy\Campaign_Compatibility;

defined( 'ABSPATH' ) || exit;

/**
 * Static and dependency-free, shared by Runtime and Templates.
 */
class Buy_X_Get_Y_Native_Atc {

	/**
	 * Whether a BXGY campaign renders with the native Add to Cart button.
	 *
	 * Empty `campaign_version` means a v2 record, which never had the native button.
	 *
	 * @param array $campaign Campaign payload.
	 * @return bool
	 */
	public static function is_native_atc( array $campaign ): bool {
		$native = Campaign_Compatibility::is_native_v3_campaign( $campaign );

		/**
		 * Filters whether a BXGY campaign is treated as native Add to Cart.
		 *
		 * Internal, not public API. Callers that force native must also run the campaign through
		 * self::normalize_for_native(), or placement and `x_products` won't match native.
		 *
		 * @param bool  $native   Resolved from campaign_version.
		 * @param array $campaign Campaign payload.
		 */
		return (bool) apply_filters( 'revenue_bxgy_is_native_atc', $native, $campaign );
	}

	/**
	 * Native only renders on the product page, so a legacy placement collapses to it. Shared with
	 * Buy_X_Get_Y_Campaign::normalize_args() so stored and in-memory shapes match.
	 *
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	public static function normalize_placement_for_native( array $campaign ): array {
		$campaign['campaign_placement'] = 'product_page';
		$campaign['placement_settings'] = isset( $campaign['placement_settings']['product_page'] )
			? array( 'product_page' => $campaign['placement_settings']['product_page'] )
			: array();

		return $campaign;
	}

	/**
	 * Reshape a legacy campaign in memory for the native render path, without touching the stored row.
	 * Only needed when the filter above forced native on a row with empty `campaign_version`.
	 *
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	public static function normalize_for_native( array $campaign ): array {
		$campaign = self::normalize_placement_for_native( $campaign );

		if ( is_array( $campaign['campaign_settings'] ?? null ) ) {
			unset( $campaign['campaign_settings']['x_products'] );
		}

		return $campaign;
	}
}
