<?php
/**
 * Shared campaign wrapper.
 *
 * Header, body and CTA are component HTML fragments filtered by the campaign
 * allowlist. Complete campaigns with template-owned styles use their placement
 * wrappers instead.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$view_model  = is_array( $component_args['view_model'] ?? null ) ? $component_args['view_model'] : array();
$body_html   = (string) ( $component_args['body_html'] ?? '' );
$header_html = (string) ( $component_args['header_html'] ?? '' );
$cta_html    = (string) ( $component_args['cta_html'] ?? '' );
$type        = sanitize_key( (string) ( $view_model['campaign_type'] ?? '' ) );
$size        = sanitize_key( (string) ( $view_model['template_size'] ?? 'medium' ) );
$theme_color = (string) ( $view_model['theme_color'] ?? '#111827' );
$extra_class = sanitize_html_class( (string) ( $component_args['extra_classes'] ?? '' ) );
$classes     = array_filter(
	array(
		'revx-campaign-wrapper',
		'revx-canonical-template',
		'revx-canonical-template--' . $type,
		'revx-canonical-template--' . $size,
		$extra_class,
	)
);

$classes      = (array) apply_filters( 'revenue_campaign_wrapper_classes', $classes, $type );
$style_string = \Revenue\Includes\Templates\Template_Engine::get_custom_design_styles( $view_model );
?>
<div
	class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>"
	data-campaign-id="<?php echo esc_attr( (int) ( $view_model['campaign_id'] ?? 0 ) ); ?>"
	data-campaign-type="<?php echo esc_attr( $type ); ?>"
	style="<?php echo esc_attr( $style_string ); ?>"
>
	<?php echo wp_kses( $header_html, \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() ); ?>
	<?php echo wp_kses( $body_html, \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() ); ?>
	<?php echo wp_kses( $cta_html, \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() ); ?>
</div>
