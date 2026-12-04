<?php
/**
 * Shared campaign CTA.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$view_model = is_array( $component_args['view_model'] ?? null ) ? $component_args['view_model'] : array();
if ( empty( $view_model['button_text'] ) ) {
	return;
}
$campaign_type = sanitize_key( (string) ( $view_model['campaign_type'] ?? '' ) );
?>
<div class="revx-canonical-template__actions">
	<button class="revx-atc-button"
		data-campaign-id="<?php echo esc_attr( (int) ( $view_model['campaign_id'] ?? 0 ) ); ?>"
		data-campaign-type="<?php echo esc_attr( $campaign_type ); ?>">
		<?php echo esc_html( (string) $view_model['button_text'] ); ?>
	</button>
</div>