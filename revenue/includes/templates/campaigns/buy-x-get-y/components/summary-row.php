<?php
/**
 * Buy X Get Y summary row partial.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$footer_regular   = (float) ( $component_args['footer_regular'] ?? 0 );
$footer_offered   = (float) ( $component_args['footer_offered'] ?? 0 );
$text_settings    = is_array( $component_args['text_settings'] ?? null ) ? $component_args['text_settings'] : array();
$view_model       = is_array( $component_args['view_model'] ?? null ) ? $component_args['view_model'] : array();
$pricing_settings = is_array( $view_model['pricing_settings'] ?? null ) ? $view_model['pricing_settings'] : array();
$offer_on         = (string) ( $pricing_settings['offer_on'] ?? 'all_product' );
$offer_type       = (string) ( $pricing_settings['offer_type'] ?? 'percentage' );
$offer_value      = (float) ( $pricing_settings['raw_offer_value'] ?? $pricing_settings['offer_value'] ?? 0 );
$price_title      = (string) ( $text_settings['total_price_title'] ?? __( 'Total', 'revenue' ) );
$show_strike      = $footer_regular > $footer_offered;

?>
<div
	class="rev-campaign-price-card"
	data-revx-role="bxgy-summary"
	data-offer-on="<?php echo esc_attr( $offer_on ); ?>"
	data-offer-type="<?php echo esc_attr( $offer_type ); ?>"
	data-offer-value="<?php echo esc_attr( (string) $offer_value ); ?>"
>
	<div class="rev-campaign-price-title"><?php echo esc_html( $price_title ); ?></div>
	<div class="rev-price-wrapper">
		<div class="rev-price-container">
			<?php if ( $footer_regular > 0 ) : ?>
				<div
					class="rev-price-old"
					data-revx-role="bxgy-summary-regular"
					<?php if ( ! $show_strike ) : ?> style="display:none"<?php endif; ?>
				>
					<?php echo wp_kses_post( wc_price( $footer_regular ) ); ?>
				</div>
			<?php endif; ?>
			<div class="rev-price-new" data-revx-role="bxgy-summary-offered">
				<?php echo wp_kses_post( \Revenue\Includes\Utils\Campaign_Pricing_Util::format_discounted_price_html( $footer_offered, $footer_regular ) ); ?>
			</div>
		</div>
	</div>
</div>
