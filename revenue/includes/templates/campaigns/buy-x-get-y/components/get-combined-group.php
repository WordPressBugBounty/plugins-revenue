<?php
/**
 * Buy X Get Y combined get group partial.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$offer_products     = array_values( (array) ( $component_args['offer_products'] ?? array() ) );
$get_header_label   = (string) ( $component_args['get_header_label'] ?? '' );
$campaign_settings  = is_array( $component_args['campaign_settings'] ?? null ) ? $component_args['campaign_settings'] : array();
$y_product_optional = ! empty( $campaign_settings['y_product_optional'] );
$group_checkbox_id  = 'rev-bxgy-group-checkbox-' . wp_generate_uuid4();

if ( empty( $offer_products ) ) {
	return;
}
?>
<div class="rev-bxgy-get-products">
	<div class="rev-product-extra" data-revx-role="bxgy-get-combined">
		<?php if ( '' !== $get_header_label ) : ?>
			<?php if ( $y_product_optional ) : ?>
				<label
					class="rev-product-extra-header"
					for="<?php echo esc_attr( $group_checkbox_id ); ?>"
				>
					<input
						id="<?php echo esc_attr( $group_checkbox_id ); ?>"
						class="rev-product-checkbox"
						type="checkbox"
						data-revx-role="bxgy-y-group-checkbox"
						aria-label="<?php esc_attr_e( 'Include Y products', 'revenue' ); ?>"
						checked
					/>

					<div class="rev-product-extra-title">
						<?php echo esc_html( $get_header_label ); ?>
					</div>
				</label>
			<?php else : ?>
				<div class="rev-product-extra-header">
					<div class="rev-product-extra-title">
						<?php echo esc_html( $get_header_label ); ?>
					</div>
				</div>
			<?php endif; ?>
		<?php endif; ?>
		
		<div class="rev-product-extra-items">
		<?php foreach ( $offer_products as $index => $product ) : ?>
			<?php

			\Revenue\Includes\Templates\Template_Engine::display_component(
				'item-card',
				array(
					'product'                => $product,
					'is_x_product'           => false,
					'show_line_badge'        => false,
					'is_combined'            => true,
					'is_grid'                => ! empty( $component_args['is_grid'] ),
					'show_optional_checkbox' => $y_product_optional && '' === $get_header_label,
					'campaign_settings'      => $campaign_settings,
				),
				'buy-x-get-y'
			);

			?>
			<?php if ( $index < count( $offer_products ) - 1 ) : ?>
				<div class="rev-product-separator" aria-hidden="true"></div>
			<?php endif; ?>
		<?php endforeach; ?>
		</div>

	</div>
</div>
