<?php
/**
 * Buy X Get Y CTA button partial.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$view_model         = is_array( $component_args['view_model'] ?? null ) ? $component_args['view_model'] : array();
$campaign_settings  = is_array( $view_model['campaign_settings'] ?? null ) ? $view_model['campaign_settings'] : array();
$show_quantity      = ! empty( $campaign_settings['allow_quantity'] );
$button_text        = (string) ( $component_args['button_text'] ?? '' );
$campaign_id        = (int) ( $component_args['campaign_id'] ?? $view_model['campaign_id'] ?? 0 );
$animation_type     = sanitize_key( (string) ( $campaign_settings['animation_type'] ?? 'none' ) );
$animation_delay    = max( 0, (int) ( $campaign_settings['animation_loop_delay'] ?? 0 ) );
$minimum_x_quantity = max( 1, (int) ( $campaign_settings['minimum_x_quantity'] ?? 1 ) );
?>
<div class="rev-campaign-action">
	<?php
	$quantity_html = $show_quantity ? \Revenue\Includes\Templates\Template_Engine::render_slot(
		'quantity_selector',
		array( 'args' => array(
			'name' => 'revx-bxgy-qty', 'value' => $minimum_x_quantity,
			'min' => $minimum_x_quantity, 'role_prefix' => 'bxgy',
			'input_id' => 'revx-bxgy-qty-input-' . $campaign_id,
		) )
	) : '';
	if ( '' !== $quantity_html ) {
		echo wp_kses( $quantity_html, \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() );
	} else {
		// Quantity picker is hidden, but the offer still requires this many X items.
		?>
		<input type="hidden" data-revx-role="qty-input" data-campaign-role-prefix="bxgy" value="<?php echo esc_attr( (string) $minimum_x_quantity ); ?>" />
		<?php
	}
	?>
	<button type="button" class="rev-campaign-button" data-revx-role="bxgy-atc-button"
		data-campaign-id="<?php echo esc_attr( (string) $campaign_id ); ?>" data-campaign-type="buy_x_get_y"
		data-animation-type="<?php echo esc_attr( $animation_type ); ?>"
		data-loop-delay="<?php echo esc_attr( (string) $animation_delay ); ?>">
		<span data-revx-role="bxgy-atc-text"><?php echo esc_html( $button_text ); ?></span>
		<span data-revx-role="bxgy-atc-spinner" style="display:none;"></span>
	</button>
</div>
