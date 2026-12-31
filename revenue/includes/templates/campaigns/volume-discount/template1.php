<?php
/**
 * Volume discount template.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$text_settings               = is_array( $view_model['text_settings'] ?? null ) ? $view_model['text_settings'] : array();
$design_settings             = is_array( $view_model['design_settings'] ?? null ) ? $view_model['design_settings'] : array();
$campaign_settings           = is_array( $view_model['campaign_settings'] ?? null ) ? $view_model['campaign_settings'] : array();
$countdown_settings          = is_array( $view_model['countdown_settings'] ?? null ) ? $view_model['countdown_settings'] : array();
$tiers                       = array_values( (array) ( $campaign_settings['tiers'] ?? array() ) );
$product_context             = is_array( $campaign_settings['product_context'] ?? null ) ? $campaign_settings['product_context'] : array();
$campaign_id                 = (int) ( $view_model['campaign_id'] ?? 0 );
$first_product_id            = (int) ( $product_context['product_id'] ?? 0 );
$first_variation_id          = (int) ( $product_context['variation_id'] ?? 0 );
$is_variable_product         = ! empty( $product_context['is_variable_product'] );
$show_variation_image        = ! empty( $design_settings['show_variation_image'] );
$product_image_src           = (string) ( $product_context['image_src'] ?? '' );
$pricing_basis               = (string) ( $product_context['pricing_basis'] ?? 'active_price' );
$trigger_variation_ids_json  = (string) ( $product_context['trigger_variation_ids_json'] ?? '[]' );
$trigger_variation_rows_json = (string) ( $product_context['trigger_variation_rows_json'] ?? '[]' );
$show_free_shipping          = ! empty( $campaign_settings['show_free_shipping'] );
$default_tier_index          = (int) ( $campaign_settings['default_tier_index'] ?? -1 );
$show_price_per_product      = ! empty( $campaign_settings['show_price_per_product'] );
$gift_timer_minutes          = max( 0, (int) ( $campaign_settings['volume_gift_timer'] ?? 0 ) );
$free_shipping_message       = (string) ( $text_settings['free_shipping_message'] ?? __( 'Free Shipping', 'revenue' ) );
$free_shipping_badge_label   = (string) ( $text_settings['free_shipping_badge_label'] ?? __( 'Free Shipping', 'revenue' ) );
$show_countdown              = ! empty( $countdown_settings['show_countdown'] );
$countdown_seconds           = (int) ( $countdown_settings['countdown_seconds'] ?? 0 );
$title                       = (string) ( $text_settings['title'] ?? __( 'Buy More, Save More', 'revenue' ) );
$subtitle                    = (string) ( $text_settings['subtitle'] ?? '' );
$button_text                 = (string) ( $text_settings['button_text'] ?? __( 'Add to Cart', 'revenue' ) );

if ( empty( $tiers ) ) {
	return;
}

$variation_preselect = \Revenue\Includes\Utils\Variation_Selector_Builder::is_preselect_enabled( (array) ( $campaign['campaign_settings'] ?? array() ) );

// The tier cards read the variations from WooCommerce's form, which omits them on products with many.
$missing_form_variations = $is_variable_product
	? \Revenue\Includes\Utils\Variation_Selector_Builder::missing_form_variations( $first_product_id )
	: array();
// JSON_HEX_AMP because esc_attr() leaves an entity in an option value alone, and the browser would decode it.
$missing_form_variations_json = (string) wp_json_encode( $missing_form_variations, JSON_HEX_AMP );

$is_native = \Revenue\Includes\Utils\Legacy\Campaign_Compatibility::is_native_v3_campaign(
	$campaign
);

// Scope the quantity rule to the product being viewed, not the campaign's first product.
$displayed_product_id = (int) get_the_ID();

$style_string = \Revenue\Includes\Templates\Template_Engine::get_custom_design_styles( $view_model );

if ( $is_native ) {
	\Revenue\Includes\Utils\Campaign_Layout_Styles::enqueue_volume( $displayed_product_id, $is_variable_product );
}

?>
<div class="rev-volume-template revx-volume-template rev-campaign-container"
	style="<?php echo esc_attr( $style_string ); ?>"
	data-revx-role="volume-root" data-campaign-id="<?php echo esc_attr( (string) $campaign_id ); ?>"
	data-native="<?php echo esc_attr( $is_native ? 'yes' : 'no' ); ?>"
	data-campaign-type="volume_discount" data-product-id="<?php echo esc_attr( (string) $first_product_id ); ?>"
	data-variation-id="<?php echo esc_attr( (string) $first_variation_id ); ?>"
	data-is-variable="<?php echo esc_attr( $is_variable_product ? '1' : '0' ); ?>"
	data-pricing-basis="<?php echo esc_attr( $pricing_basis ); ?>"
	data-trigger-variation-ids="<?php echo esc_attr( $trigger_variation_ids_json ); ?>"
	data-trigger-variation-rows="<?php echo esc_attr( $trigger_variation_rows_json ); ?>"
	<?php if ( $missing_form_variations ) : ?>
		data-form-variations="<?php echo esc_attr( $missing_form_variations_json ); ?>"
	<?php endif; ?>
	data-show-variation-image="<?php echo esc_attr( $show_variation_image ? '1' : '0' ); ?>"
	data-show-price-per-product="<?php echo esc_attr( $show_price_per_product ? '1' : '0' ); ?>"
	data-variation-preselect="<?php echo esc_attr( $variation_preselect ? '1' : '0' ); ?>"
	data-button-text="<?php echo esc_attr( $button_text ); ?>">
	<?php

	\Revenue\Includes\Templates\Template_Engine::display_component(
		'campaign-header',
		array(
			'title'    => $title,
			'subtitle' => $subtitle,
		)
	);

	?>

	<?php

	\Revenue\Includes\Templates\Template_Engine::display_component(
		'top-notices',
		array(
			'campaign_settings'  => $campaign_settings,
			'countdown_settings' => $countdown_settings,
			'text_settings'      => $text_settings,
		)
	);

	?>

	<div class="rev-volume-tier-scroll-wrapper">
		<div class="rev-volume-tier-wrapper" role="radiogroup"
			aria-label="<?php esc_attr_e( 'Volume discount options', 'revenue' ); ?>">
			<?php foreach ( $tiers as $index => $tier ) : ?>
				<?php
				$is_checked         = (int) $index === $default_tier_index;
				$gift_timer_minutes = max( 0, (int) ( $tier['volume_gift_timer'] ?? $campaign_settings['volume_gift_timer'] ?? 0 ) );
				require __DIR__ . '/components/tier-card.php';
				?>
			<?php endforeach; ?>
		</div>
	</div>

	<?php if ( ! $is_native ) : ?>
		<div class="rev-campaign-footer">
			<button
				type="button"
				class="rev-campaign-button"
				data-revx-role="volume-atc-button"
				data-campaign-id="<?php echo esc_attr( (string) $campaign_id ); ?>"
				data-campaign-type="volume_discount"
			>
				<?php echo esc_html( $button_text ); ?>
			</button>
		</div>
	<?php endif; ?>
</div>
