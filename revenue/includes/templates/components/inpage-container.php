<?php

/**
 * Campaign inpage visual template wrapper.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$design_settings   = is_array( $campaign['design_settings'] ?? null ) ? $campaign['design_settings'] : array();
$style_string      = \Revenue\Includes\Templates\Template_Engine::get_custom_design_styles( $design_settings );
$campaign_settings = is_array( $campaign['campaign_settings'] ?? null ) ? $campaign['campaign_settings'] : array();
$css_class         = (string) ( $campaign_settings['css_class'] ?? '' );
$css_id            = (string) ( $campaign_settings['css_id'] ?? '' );
// $output is a complete renderer result, including template-owned CSS/extension output.
// Dynamic fields are escaped by the leaf templates; component KSES would strip that contract.
$wrapper_class = trim( 'rev-campaign-wrapper ' . $css_class );
?>
<div class="<?php echo esc_attr( $wrapper_class ); ?>" data-revx-role="campaign-wrapper"<?php echo '' !== $css_id ? ' id="' . esc_attr( $css_id ) . '"' : ''; ?> style="<?php echo esc_attr( $style_string ); ?>">
	<?php
	if ( isset( $render_content ) && is_callable( $render_content ) ) {
		$render_content();
	} else {
		\Revenue\Includes\Templates\Template_Engine::display_legacy_renderer(
			static function () use ( $output ): string {
				return $output;
			}
		);
	}
	?>
</div>
