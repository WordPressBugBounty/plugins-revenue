<?php
/**
 * Campaign template data builder.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Templates;

use Revenue\Includes\Campaigns\Campaign_Module_Map;
use Revenue\Includes\Templates\Template_Data\Bundle_Product_Template_Data;
use Revenue\Includes\Templates\Template_Data\Mix_Match_Product_Template_Data;
use Revenue\Includes\Templates\Template_Data\Normal_Discount_Template_Data;
use Revenue\Includes\Templates\Template_Data\Buy_X_Get_Y_Template_Data;
use Revenue\Includes\Templates\Template_Data\Volume_Discount_Template_Data;
use Revenue\Includes\Templates\Template_Data\Frequently_Bought_Together_Template_Data;
use Revenue\Includes\Utils\Variation_Selector_Builder;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the stable data shape consumed by campaign templates.
 */
class Campaign_Template_Data {

	/**
	 * Build a normalized template payload for a campaign.
	 *
	 * Built under the campaign's "Pre-select product options" setting.
	 *
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	public static function build( array $campaign ): array {
		return Variation_Selector_Builder::for_campaign(
			$campaign,
			static function () use ( $campaign ) {
				return self::build_model( $campaign );
			}
		);
	}

	/**
	 * Build the payload with the campaign type's builder.
	 *
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	private static function build_model( array $campaign ): array {
		// Design is site-wide: merge global design over the campaign values so
		// every view model reflects the global configuration.
		$campaign['design_settings'] = array_merge(
			is_array( $campaign['design_settings'] ?? null ) ? $campaign['design_settings'] : array(),
			Template_Engine::get_global_design_settings()
		);

		$type    = sanitize_key( (string) ( $campaign['campaign_type'] ?? '' ) );
		$builder = Campaign_Module_Map::get( $type )['template_data'] ?? null;
		if ( is_callable( $builder ) ) {
			$model = $builder( $campaign );
		} elseif ( 'bundle_product' === $type ) {
			$model = Bundle_Product_Template_Data::build( $campaign );
		} elseif ( 'mix_match_product' === $type ) {
			$model = Mix_Match_Product_Template_Data::build( $campaign );
		} elseif ( 'normal_discount' === $type ) {
			$model = Normal_Discount_Template_Data::build( $campaign );
		} elseif ( 'buy_x_get_y' === $type ) {
			$model = Buy_X_Get_Y_Template_Data::build( $campaign );
		} elseif ( 'volume_discount' === $type ) {
			$model = Volume_Discount_Template_Data::build( $campaign );
		} elseif ( 'frequently_bought_together' === $type ) {
			$model = Frequently_Bought_Together_Template_Data::build( $campaign );
		} else {
			$model = self::normalize( self::build_generic_model( $campaign, $type ) );
		}

		return apply_filters( 'revenue_campaign_view_model', $model, $campaign, $type );
	}

	/**
	 * Build the common view model used by most fixed campaign types.
	 *
	 * @param array  $campaign Campaign payload.
	 * @param string $type Campaign type.
	 * @return array
	 */
	private static function build_generic_model( array $campaign, string $type ): array {
		$text        = self::array_value( $campaign, 'text_settings' );
		$design      = self::array_value( $campaign, 'design_settings' );
		$offer_items = self::array_value( $campaign, 'offer_items' );

		return array(
			'campaign_id'   => (int) ( $campaign['id'] ?? 0 ),
			'campaign_type' => $type,
			'title'         => (string) ( $text['heading'] ?? self::default_title( $type ) ),
			'subtitle'      => (string) ( $text['subheading'] ?? '' ),
			'theme_color'   => (string) ( $design['theme_colors'] ?? '#111827' ),
			'template_type' => (string) ( $design['template_type'] ?? 'light' ),
			'button_text'   => (string) ( $text['button_text'] ?? self::default_button_text( $type ) ),
			'template_size' => (string) ( $design['template_size'] ?? 'medium' ),
			'items'         => array_map( array( __CLASS__, 'normalize_item' ), $offer_items ),
			'type_data'     => self::type_data( $campaign, $type ),
		);
	}

	/**
	 * Build campaign-specific supplemental data for generic models.
	 *
	 * @param array  $campaign Campaign payload.
	 * @param string $type Campaign type.
	 * @return array
	 */
	private static function type_data( array $campaign, string $type ): array {
		$settings = self::array_value( $campaign, 'campaign_settings' );

		switch ( $type ) {
			case 'buy_x_get_y':
				return array(
					'trigger_rules' => (array) ( $settings['trigger_settings'] ?? array() ),
				);
		}

		return array();
	}

	/**
	 * Normalize final model shape.
	 *
	 * @param array $payload Raw model.
	 * @return array
	 */
	private static function normalize( array $payload ): array {
		$pricing = is_array( $payload['pricing'] ?? null ) ? $payload['pricing'] : array();

		return array(
			'campaign_id'   => (int) ( $payload['campaign_id'] ?? 0 ),
			'campaign_type' => sanitize_key( (string) ( $payload['campaign_type'] ?? '' ) ),
			'title'         => (string) ( $payload['title'] ?? '' ),
			'subtitle'      => (string) ( $payload['subtitle'] ?? '' ),
			'badge_text'    => (string) ( $payload['badge_text'] ?? '' ),
			'theme_color'   => (string) ( $payload['theme_color'] ?? '#111827' ),
			'template_type' => (string) ( $payload['template_type'] ?? 'light' ),
			'button_text'   => (string) ( $payload['button_text'] ?? '' ),
			'template_size' => sanitize_key( (string) ( $payload['template_size'] ?? 'medium' ) ),
			'show_quantity' => (bool) ( $payload['show_quantity'] ?? false ),
			'items'         => array_values( (array) ( $payload['items'] ?? array() ) ),
			'extras'        => array_values( (array) ( $payload['extras'] ?? array() ) ),
			'type_data'     => is_array( $payload['type_data'] ?? null ) ? $payload['type_data'] : array(),
			'pricing'       => array(
				'regular_total'   => (float) ( $pricing['regular_total'] ?? 0.0 ),
				'bundle_total'    => (float) ( $pricing['bundle_total'] ?? 0.0 ),
				'savings_amount'  => (float) ( $pricing['savings_amount'] ?? 0.0 ),
				'savings_percent' => (int) ( $pricing['savings_percent'] ?? 0 ),
			),
		);
	}

	private static function array_value( array $array, string $key ): array {
		return is_array( $array[ $key ] ?? null ) ? $array[ $key ] : array();
	}

	private static function default_title( string $type ): string {
		$titles = array(
			'volume_discount'            => __( 'Volume Discount', 'revenue' ),
			'buy_x_get_y'                => __( 'Buy X Get Y', 'revenue' ),
			'normal_discount'            => '',
			'frequently_bought_together' => __( 'Frequently Bought Together', 'revenue' ),
		);

		return (string) ( $titles[ $type ] ?? '' );
	}

	private static function default_button_text( string $type ): string {
		return __( 'Add to Cart', 'revenue' );
	}

	private static function normalize_item( $item ): array {
		$item = is_array( $item ) ? $item : array();

		return array(
			'name'      => (string) ( $item['name'] ?? $item['item_name'] ?? '' ),
			'item_name' => (string) ( $item['item_name'] ?? $item['name'] ?? '' ),
			'quantity'  => max( 1, (int) ( $item['quantity'] ?? 1 ) ),
			'price'     => (float) ( $item['price'] ?? $item['regular_price'] ?? 0 ),
			'thumbnail' => (string) ( $item['thumbnail'] ?? $item['imgSrc'] ?? '' ),
			'imgSrc'    => (string) ( $item['imgSrc'] ?? $item['thumbnail'] ?? '' ),
		);
	}
}
