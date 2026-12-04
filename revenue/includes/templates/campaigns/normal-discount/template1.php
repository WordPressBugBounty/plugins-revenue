<?php
/**
 * Normal discount campaign template.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$campaign_settings  = is_array( $view_model['campaign_settings'] ?? null ) ? $view_model['campaign_settings'] : array();
$text_settings      = is_array( $view_model['text_settings'] ?? null ) ? $view_model['text_settings'] : array();
$countdown_settings = is_array( $view_model['countdown_settings'] ?? null ) ? $view_model['countdown_settings'] : array();

$click_action = $campaign_settings['product_click_action'] ?? 'go_to_product_page';

$campaign_id = (int) ( $view_model['campaign_id'] ?? 0 );
$title       = (string) ( $text_settings['title'] ?? '' );
$subtitle    = (string) ( $text_settings['subtitle'] ?? '' );
$button_text = (string) ( $text_settings['button_text'] ?? __( 'Add to Cart', 'revenue' ) );
$products    = is_array( $view_model['products'] ?? null ) ? $view_model['products'] : array();

if ( empty( $products ) ) {
	return;
}
?>
<div class="rev-campaign-container" data-revx-role="normal-root" data-campaign-id="<?php echo esc_attr( $campaign_id ); ?>">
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

	<div class="rev-campaign-product-container rev-nd-product-container">
		<div class="rev-nd-product-wrapper">
			<?php foreach ( $products as $product ) : ?>
				<?php

				\Revenue\Includes\Templates\Template_Engine::display_component(
					'product-card',
					array(
						'product'      => $product,
						'click_action' => $click_action,
						'button_text'  => $button_text,
					),
					'normal-discount'
				);

				?>
			<?php endforeach; ?>
		</div>
	</div>
</div>
