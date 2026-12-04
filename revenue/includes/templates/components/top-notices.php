<?php

/**
 * Bundle top notices component (countdown / shipping).
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$countdown_settings = is_array( $component_args['countdown_settings'] ?? null ) ? $component_args['countdown_settings'] : array();

$show_countdown = ! empty( $countdown_settings['show_countdown'] );

$additional_notice_html = \Revenue\Includes\Templates\Template_Engine::render_component(
	'free-shipping-notice',
	$component_args
);

if ( ! $show_countdown && '' === $additional_notice_html ) {
	return;
}
?>
<div class="rev-campaign-offer-banner">
	<?php if ( $show_countdown ) : ?>
	<div class="rev-campaign-offer-card">
		<div class="rev-campaign-offer-heading">
			<div class="rev-campaign-offer-icon">
				<svg width="1em" height="1em" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
					<path
						d="M7.9987 14.6615C4.3168 14.6615 1.33203 11.6767 1.33203 7.99479C1.33203 4.31289 4.3168 1.32812 7.9987 1.32812C11.6806 1.32812 14.6654 4.31289 14.6654 7.99479C14.6654 11.6767 11.6806 14.6615 7.9987 14.6615ZM7.9987 13.3281C10.9442 13.3281 13.332 10.9403 13.332 7.99479C13.332 5.04927 10.9442 2.66146 7.9987 2.66146C5.05318 2.66146 2.66536 5.04927 2.66536 7.99479C2.66536 10.9403 5.05318 13.3281 7.9987 13.3281ZM8.66536 7.99479H11.332V9.32812H7.33203V4.66146H8.66536V7.99479Z"
						fill="currentColor" />
				</svg>
			</div>
			<div class="rev-campaign-offer-title">
				<?php echo esc_html( (string) ( $countdown_settings['countdown_message'] ?? 'Offer expires soon' ) ); ?>
			</div>
		</div>
		<div class="rev-campaign-offer-timer" data-revx-role="countdown-digits"
			data-revx-countdown-seconds="<?php echo esc_attr( (int) ( $countdown_settings['countdown_seconds'] ?? 0 ) ); ?>">
			00:00:00</div>
	</div>
	<?php endif; ?>

	<?php echo wp_kses( $additional_notice_html, \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() ); ?>

</div>
