<?php
/**
 * FBT footer partial.
 *
 * Mirrors the React `<div class="rev-fbt-footer">` block at the bottom of
 * `frequently-bought-together-preview.js`. The footer contains either an
 * empty-state message, or a PriceDisplay plus an Add-to-Cart button.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$view_model        = is_array( $component_args['view_model'] ?? null ) ? $component_args['view_model'] : array();
$campaign_settings = is_array( $view_model['campaign_settings'] ?? null ) ? $view_model['campaign_settings'] : array();
$design_settings   = is_array( $view_model['design_settings'] ?? null ) ? $view_model['design_settings'] : array();
$text_settings     = is_array( $view_model['text_settings'] ?? null ) ? $view_model['text_settings'] : array();

$regular_total  = (float) ( $component_args['footer_regular_total'] ?? 0 );
$offered_total  = (float) ( $component_args['footer_offered_total'] ?? 0 );
$selected_count = (int) ( $component_args['footer_selected_count'] ?? 0 );

$button_text   = (string) ( $text_settings['button_text'] ?? '' );
$empty_message = (string) ( $text_settings['fbt_empty_message'] ?? '' );
$price_title   = (string) ( $text_settings['total_price_title'] ?? '' );
if ( '' === $button_text ) {
	$button_text = __( 'Add to Cart', 'revenue' );
}
if ( '' === $empty_message ) {
	$empty_message = __( 'Please select at least 1 product to proceed', 'revenue' );
}

$show_strike    = $regular_total > $offered_total;
$show_prices    = $selected_count > 0;
$button_enabled = $selected_count > 0;

$animation_type = sanitize_key( (string) ( $campaign_settings['animation_type'] ?? 'none' ) );
$loop_delay     = max( 0, (int) ( $campaign_settings['animation_loop_delay'] ?? 0 ) );

$template_id      = (string) ( $view_model['template_id'] ?? $design_settings['template_id'] ?? 'classic_fbt' );
$price_card_class = \Revenue\Includes\Extensions\Template_Presets\Presets::is_grid( 'frequently_bought_together', $template_id ) ? 'rev-campaign-price-card' : 'rev-fbt-price-card';

// Render both the empty state and the price wrapper on first paint, with
// visibility controlled via inline `style` so `pricing.js` can toggle them
// on checkbox change without losing the references (jQuery `.show()`/`.hide()`).
?>
<div class="rev-fbt-footer" data-revx-role="fbt-footer" data-template-id="<?php echo esc_attr( $template_id ); ?>">
	<div class="rev-fbt-footer-empty" data-revx-role="fbt-footer-empty"<?php if ( $show_prices ) : ?> style="display:none;"<?php endif; ?>>
		<?php echo esc_html( $empty_message ); ?>
	</div>

	<div
		class="<?php echo esc_attr( $price_card_class ); ?>"
		data-revx-role="fbt-footer-price"
		<?php if ( ! $show_prices ) : ?> style="display:none;"<?php endif; ?>
	>
		<div class="rev-campaign-price-title">
			<?php echo esc_html( $price_title ); ?>
		</div>

		<div class="rev-price-wrapper">
			<div class="rev-price-container">
				<div
					class="rev-price-old"
					data-revx-role="fbt-footer-price-regular"
					<?php if ( ! $show_strike ) : ?> style="display:none;"<?php endif; ?>
				>
					<?php echo wp_kses_post( wc_price( $regular_total ) ); ?>
				</div>

				<div
					class="rev-price-new"
					data-revx-role="fbt-footer-price-offered"
				>
					<?php
					echo wp_kses_post(
						\Revenue\Includes\Utils\Campaign_Pricing_Util::format_discounted_price_html(
							$offered_total,
							$regular_total
						)
					);
					?>
				</div>
			</div>
		</div>
	</div>

	<button
		type="button"
		class="rev-campaign-button"
		data-revx-role="fbt-atc-button"
		data-animation-type="<?php echo esc_attr( $animation_type ); ?>"
		data-loop-delay="<?php echo esc_attr( (string) $loop_delay ); ?>"
		<?php disabled( ! $button_enabled ); ?>
	>
		<?php echo esc_html( $button_text ); ?>
	</button>
</div>
