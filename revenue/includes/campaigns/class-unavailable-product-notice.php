<?php
/**
 * Admin notice on a Wow Bundle or Wow Mix Match product whose campaign uses an unavailable feature.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Campaigns;

use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Rest\Registry_Validator;
use Revenue\Includes\Utils\Campaign_JSON_Util;

defined( 'ABSPATH' ) || exit;

/**
 * Same wording as the campaign builder notice.
 */
final class Unavailable_Product_Notice {

	/**
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_notices', array( __CLASS__, 'render' ) );
	}

	/**
	 * @return void
	 */
	public static function render(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'product' !== $screen->post_type || 'post' !== $screen->base || ! current_user_can( 'edit_products' ) ) {
			return;
		}

		$product_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display param, absint, capability checked
		$message    = $product_id ? self::message_for_product( $product_id ) : '';
		if ( '' === $message ) {
			return;
		}

		printf( '<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html( $message ) );
	}

	/**
	 * @param int $product_id Product id.
	 * @return string Empty when nothing is unavailable.
	 */
	public static function message_for_product( int $product_id ): string {
		$product = wc_get_product( $product_id );
		if ( ! $product || ! in_array( $product->get_type(), array( 'wow_bundle', 'wow_mix_match' ), true ) ) {
			return '';
		}

		$campaign_id = Campaigns_DB::instance()->get_campaign_id_by_product_id( $product_id );
		$row         = $campaign_id ? Campaigns_DB::instance()->get_raw_campaign( (int) $campaign_id ) : null;
		if ( ! $row ) {
			return '';
		}

		$campaign = Campaign_JSON_Util::decode_campaign_json_columns( is_object( $row ) ? get_object_vars( $row ) : (array) $row );

		return self::message_for( Registry_Validator::unavailable_features( $campaign ) );
	}

	/**
	 * Hardest kind wins.
	 *
	 * @param array $features Output of Registry_Validator::unavailable_features().
	 * @return string
	 */
	public static function message_for( array $features ): string {
		$kinds = array_column( $features, 'kind' );

		if ( in_array( 'price', $kinds, true ) ) {
			return __( "This campaign uses a feature that isn't available on this site, so it isn't shown to shoppers.", 'revenue' );
		}
		if ( in_array( 'cosmetic', $kinds, true ) ) {
			return __( "This campaign uses a feature that isn't available on this site, so it is shown with the default layout.", 'revenue' );
		}
		if ( in_array( 'effect', $kinds, true ) ) {
			return __( "This campaign uses a feature that isn't available on this site, so the effect is skipped.", 'revenue' );
		}

		return '';
	}
}
