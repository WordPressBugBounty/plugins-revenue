<?php
/**
 * Bundle product campaign adapter.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Campaigns\Types;

use Revenue\Includes\Traits\SingletonTrait;
use Revenue\Includes\Campaigns\Abstract_Campaign;
use Revenue\Includes\Campaigns\Campaign_Data_Helper;
use Revenue\Includes\Products\Product_Type_Registrar;
use Revenue\Includes\Services\Wow_Bundle_Content_Sync;
use Revenue\Includes\Services\Wow_Bundle_Link_Service;
use Revenue\Includes\Utils\Campaign_Pricing_Util;

defined( 'ABSPATH' ) || exit;

/**
 * `bundle_product`: a Wow Bundle campaign backed by a real `wow_bundle` WooCommerce product.
 *
 * Never contributes owned-product trigger rows or cart/fee rules: the price lives on the product.
 */
class Bundle_Product_Campaign extends Abstract_Campaign {

	use SingletonTrait;

	public function get_type() {
		return 'bundle_product';
	}

		/**
	 * Get defaults for creating a bundle product campaign.
	 *
	 * @param array $args Creation arguments.
	 * @return array
	 */
	public function get_create_defaults( array $args = array() ): array {
		$defaults = parent::get_create_defaults( $args );

		$defaults['text_settings'] = array(
			'heading'               => '',
			'subheading'            => '',
			'button_text'           => __( 'Buy This Bundle', 'revenue' ),
			'badge_text'            => __( 'Save {discount_value}', 'revenue' ),
			'free_shipping_message' => __( 'Free Shipping', 'revenue' ),
			'free_gift_heading'     => __( 'Free Gift', 'revenue' ),
			'upsell_heading'        => __( 'Recommended Add-ons', 'revenue' ),
		);

		$defaults['countdown_settings'] = array(
			'enabled'          => false,
			'duration_minutes' => 0,
			'message'          => __( 'Hurry up! Offer ends in:', 'revenue' ),
		);

		return $defaults;
	}

	/**
	 * Force a dedicated trigger slug so a Wow Bundle is never matched through the overlay/trigger pipeline.
	 *
	 * Both trigger slug copies are set because the settings copy is preferred on reconcile.
	 *
	 * @param array $args      Campaign arguments.
	 * @param bool  $is_update Whether this is an update.
	 * @return array
	 */
	public function normalize_args( $args, $is_update = false ) {
		$args = parent::normalize_args( $args, $is_update );
		$args = $this->merge_default_groups(
			$args,
			$this->get_create_defaults( $args ),
			array( 'text_settings', 'countdown_settings' )
		);

		$helper   = Campaign_Data_Helper::instance();
		$settings = isset( $args['campaign_settings'] ) && is_array( $args['campaign_settings'] ) ? $args['campaign_settings'] : array();

		$extra_products_type = isset( $settings['extra_products_type'] ) ? sanitize_key( $settings['extra_products_type'] ) : '';

		$settings['products']            = $helper->normalize_product_rows( (array) ( $settings['products'] ?? array() ), true );
		$settings['extra_products']      = $helper->normalize_extra_product_rows( (array) ( $settings['extra_products'] ?? array() ), $extra_products_type, true );
		$settings['extra_products_type'] = $extra_products_type;
		$settings['pricing_basis']       = Campaign_Pricing_Util::normalize_price_basis( $settings['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE );

		$args['campaign_settings'] = $settings;

		$args['campaign_trigger_type']                 = 'own_product';
		$args['campaign_settings']['trigger_settings'] = array( 'trigger_type' => 'own_product' );
		$args['campaign_trigger_items']                = array();
		$args['campaign_trigger_exclude_items']        = array();

		return $args;
	}

	/**
	 * Beyond the base checks, the only type-specific rule is `product_id`.
	 *
	 * Any value present must resolve to a real `wow_bundle` product.
	 *
	 * @param array $args Campaign arguments.
	 * @return true|\WP_Error
	 */
	public function validate_args( array $args ) {
		$result = parent::validate_args( $args );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$product_id = isset( $args['product_id'] ) ? absint( $args['product_id'] ) : 0;

		if ( ! $product_id ) {
			return true;
		}

		$product = wc_get_product( $product_id );

		if ( ! $product || Product_Type_Registrar::PRODUCT_TYPE !== $product->get_type() ) {
			return new \WP_Error(
				'invalid_bundle_product',
				__( 'The linked product must be a Wow Bundle product.', 'revenue' )
			);
		}

		return true;
	}

	/**
	 * Re-attach the live product data the builder renders with.
	 *
	 * Row id, image, price and permalink are not persisted, so they are re-read from WooCommerce.
	 *
	 * @param array $campaign Campaign data.
	 * @return array
	 */
	public function prepare_response( array $campaign ): array {
		$campaign = parent::prepare_response( $campaign );
		$campaign = $this->merge_default_groups(
			$campaign,
			$this->get_create_defaults( $campaign ),
			array( 'text_settings', 'countdown_settings' )
		);

		$settings = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] ) ? $campaign['campaign_settings'] : array();
		$helper   = Campaign_Data_Helper::instance();

		$extra_products_type = $helper->normalize_extra_product_type( $settings['extra_products_type'] ?? '' );

		$settings['products']            = $helper->hydrate_product_rows( (array) ( $settings['products'] ?? array() ), true );
		$settings['extra_products']      = $helper->hydrate_product_rows( (array) ( $settings['extra_products'] ?? array() ), false, $extra_products_type );
		$settings['extra_products_type'] = $extra_products_type ? $extra_products_type : 'none';
		$settings['pricing_basis']       = Campaign_Pricing_Util::normalize_price_basis( $settings['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE );
		// Whether the campaign still has a usable product; the builder blocks publishing on this.
		$campaign['product_link'] = Wow_Bundle_Link_Service::get_product_link_state( absint( $campaign['id'] ?? 0 ) );

		$settings['product_content'] = $this->hydrate_product_content(
			is_array( $settings['product_content'] ?? null ) ? $settings['product_content'] : array(),
			absint( $campaign['product_id'] ?? 0 ),
			absint( $campaign['id'] ?? 0 ),
			$campaign['product_link']
		);

		$campaign['campaign_settings'] = $settings;

		return $campaign;
	}

	/**
	 * Fill the content panel's empty fields from the product they mirror.
	 *
	 * An empty builder field means "not specified", so the linked product's values overwrite the stored copy on every read.
	 *
	 * Always returns all four keys: an empty PHP array encodes as `[]`, and JS drops named keys set on arrays.
	 *
	 * @param array $content     Stored `campaign_settings.product_content`.
	 * @param int   $product_id  Linked product, or 0.
	 * @param int   $campaign_id Campaign being read.
	 * @return array<string, mixed>
	 */
	private function hydrate_product_content( array $content, int $product_id, int $campaign_id = 0, array $link = array() ): array {
		$content = array_merge(
			array(
				'title'             => '',
				'short_description' => '',
				'main_image'        => '',
				'main_image_id'     => 0,
			),
			$content
		);

		if ( ! $product_id ) {
			// A deleted product's name is what the builder offers as the replacement's, so it wins.
			if ( Wow_Bundle_Link_Service::STATE_DELETED === ( $link['state'] ?? '' ) && '' !== trim( (string) ( $link['title'] ?? '' ) ) ) {
				$content['title'] = (string) $link['title'];

				return $content;
			}

			// Before the first save, show the name it will get; real text so an untouched field still posts a title.
			if ( '' === trim( (string) $content['title'] ) && $campaign_id ) {
				/* translators: %d: campaign ID. */
				$content['title'] = sprintf( __( 'Bundle Product #%d', 'revenue' ), $campaign_id );
			}

			return $content;
		}

		$live = Wow_Bundle_Content_Sync::read_product_content( $product_id );

		// The product holds the newest value: these fields are editable from the builder and the product screen.
		if ( '' !== trim( (string) $live['title'] ) ) {
			$content['title'] = $live['title'];
		}

		$content['short_description'] = $live['short_description'];

		// Both halves move together: an image URL without its attachment ID cannot be written back.
		$content['main_image']    = $live['main_image'];
		$content['main_image_id'] = $live['main_image_id'];

		return $content;
	}

	/**
	 * Projects `campaign_settings.products` and `.extra_products` into `wp_revenue_campaign_offer_items` rows.
	 *
	 * `product_id` always holds the parent, with the variation in `variation_id`.
	 *
	 * @param array $args Campaign payload.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_offer_item_rows( array $args ): array {
		$settings       = isset( $args['campaign_settings'] ) && is_array( $args['campaign_settings'] ) ? $args['campaign_settings'] : array();
		$products       = (array) ( $settings['products'] ?? array() );
		$extra_products = (array) ( $settings['extra_products'] ?? array() );
		$rows           = array();

		foreach ( $products as $index => $row ) {
			$projected = self::project_offer_item_row( $row, $index, 'bundle_item' );
			if ( $projected ) {
				$rows[] = $projected;
			}
		}

		foreach ( $extra_products as $index => $row ) {
			$projected = self::project_offer_item_row( $row, $index, 'extra_product' );
			if ( $projected ) {
				$rows[] = $projected;
			}
		}

		return $rows;
	}

	/**
	 * Project one normalized constituent row into an offer-item row.
	 *
	 * @param mixed  $row       Normalized constituent row.
	 * @param int    $index     Position in the list.
	 * @param string $item_type Offer-item type stamp.
	 * @return array<string, mixed>|null
	 */
	private static function project_offer_item_row( $row, $index, $item_type ) {
		return Campaign_Data_Helper::instance()->project_offer_item_row( $row, $index, $item_type );
	}
}
