<?php

/**
 * Normal discount product card partial — mirrors the shared React `ProductCard`
 * (src/pages/campaign-builder/template-preview/components/product-card.js)
 * with a persistent quantity selector + Add to Cart button per row.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$product = is_array( $component_args['product'] ?? null ) ? $component_args['product'] : array();
if ( empty( $product ) ) {
	return;
}

$click_action = (string) ( $component_args['click_action'] ?? 'go_to_product_page' );
$button_text  = (string) ( $component_args['button_text'] ?? __( 'Add to Cart', 'revenue' ) );
$product_id   = (int) ( $product['id'] ?? 0 );
$is_variable  = ! empty( $product['is_variable'] );
$permalink    = get_permalink( $product_id );
$has_link     = 'go_to_product_page' === $click_action && ! empty( $permalink );
$quantity     = max( 1, (int) ( $product['quantity'] ?? 1 ) );
$badge        = (string) ( $product['badge'] ?? '' );
$attributes   = is_array( $product['attributes'] ?? null ) ? $product['attributes'] : array();

$product_details_class = \Revenue\Includes\Templates\Template_Engine::product_details_class( 'normal_discount' );
?>
<div class="rev-product-card" data-revx-role="normal-card"
	data-product-id="<?php echo esc_attr( $product_id ); ?>"
	data-is-variable="<?php echo esc_attr( $is_variable ? '1' : '0' ); ?>"
	data-selected-variation-id=""
	data-base-regular-price="<?php echo esc_attr( (string) ( $product['regular_price'] ?? 0 ) ); ?>"
	data-base-discounted-price="<?php echo esc_attr( (string) ( $product['discounted_price'] ?? 0 ) ); ?>"
	data-variations="<?php echo esc_attr( (string) ( $product['variation_selector_json'] ?? '{}' ) ); ?>">

	<?php if ( '' !== $badge ) : ?>
		<?php \Revenue\Includes\Templates\Template_Engine::display_slot( 'normal_card_ribbon', array( 'label' => $badge ) ); ?>
	<?php endif; ?>

	<div class="rev-product-content">
		<div class="rev-product-image-wrapper">
			<?php if ( $has_link ) : ?>
			<a href="<?php echo esc_url( $permalink ); ?>" target="_blank" rel="noopener noreferrer">
				<?php endif; ?>
				<img src="<?php echo esc_url( (string) ( $product['image_url'] ?? '' ) ); ?>"
					alt="<?php echo esc_attr( (string) ( $product['name'] ?? '' ) ); ?>"
					data-revx-role="product-image" />
				<?php if ( $has_link ) : ?>
			</a>
			<?php endif; ?>
			<div class="rev-product-selected-quantity" data-revx-role="normal-qty-badge" style="display: none;"></div>
		</div>

		<div class="<?php echo esc_attr( $product_details_class ); ?>">
			<div class="rev-product-title" title="<?php echo esc_attr( (string) ( $product['name'] ?? '' ) ); ?>">
				<?php if ( $has_link ) : ?>
				<a href="<?php echo esc_url( $permalink ); ?>" target="_blank" rel="noopener noreferrer" style="text-decoration: none; color: inherit;">
					<?php endif; ?>
					<?php echo esc_html( (string) ( $product['name'] ?? '' ) ); ?>
					<?php if ( $has_link ) : ?>
				</a>
				<?php endif; ?>
			</div>

			<div class="rev-product-purchase">
				<div class="rev-price-wrapper">
					<div class="rev-price-container">
						<div class="rev-price-old" data-revx-role="regular-price-display">
							<?php echo wp_kses_post( (string) ( $product['regular_price_html'] ?? '' ) ); ?>
						</div>
						<div class="rev-price-new" data-revx-role="discounted-price-display">
							<?php echo wp_kses_post( (string) ( $product['discounted_price_html'] ?? '' ) ); ?>
						</div>
					</div>
					<?php if ( ! empty( $product['save_label'] ) ) : ?>
						<?php

						\Revenue\Includes\Templates\Template_Engine::display_component(
							'save-badge',
							array(
								'text' => $product['save_label'],
								'size' => 'min',
							)
						);

						?>
					<?php endif; ?>
				</div>

				<div class="rev-product-action">
					<?php

					\Revenue\Includes\Templates\Template_Engine::display_slot(
						'quantity_selector',
						array(
							'args' => array(
								'name'        => 'quantity',
								'value'       => $quantity,
								'min'         => $quantity,
								'role_prefix' => 'normal',
								'input_id'    => 'revx-normal-qty-input-' . $product_id,
							),
						)
					);

					?>
					<button type="button" class="rev-product-add" data-revx-role="normal-atc">
						<?php echo esc_html( $button_text ); ?>
					</button>
				</div>
			</div>

			<?php if ( $is_variable && ! empty( $attributes ) ) : ?>
				<?php $single_variation_label = \Revenue\Includes\Utils\Variation_Selector_Builder::single_variation_label( (array) $attributes ); ?>
				<?php if ( '' !== $single_variation_label ) : ?>
					<div class="rev-product-variation-single"><?php echo esc_html( $single_variation_label ); ?></div>
				<?php endif; ?>
			<div class="rev-product-variation-wrapper"<?php echo '' !== $single_variation_label ? ' style="display: none;"' : ''; ?> data-revx-role="variation-rows">
				<?php
				$row_count = $quantity > 1 ? $quantity : 1;
				for ( $row_index = 0; $row_index < $row_count; $row_index++ ) :
					?>
				<div class="rev-product-variation-container" data-revx-role="variation-row"
					data-row-index="<?php echo esc_attr( (string) $row_index ); ?>">
					<?php if ( $quantity > 1 ) : ?>
					<span class="rev-product-variation-index" data-revx-role="variation-row-label">
						<?php echo esc_html( '#' . ( $row_index + 1 ) ); ?>
					</span>
					<?php endif; ?>
					<div class="rev-product-variation-container">
						<?php foreach ( $attributes as $attr ) : ?>
						<div class="rev-variation-select-wrapper">
							<select class="rev-product-variation-select" data-revx-role="attribute-selector"
								data-row-index="<?php echo esc_attr( (string) $row_index ); ?>"
								data-attr-name="<?php echo esc_attr( (string) ( $attr['name'] ?? '' ) ); ?>"
								data-default-value="<?php echo esc_attr( (string) ( $attr['value'] ?? '' ) ); ?>">
								<?php if ( '' === (string) ( $attr['value'] ?? '' ) ) : ?>
									<option value="" selected="selected"><?php esc_html_e( '— Select —', 'revenue' ); ?></option>
								<?php endif; ?>
								<?php foreach ( (array) ( $attr['options'] ?? array() ) as $option ) : ?>
								<option value="<?php echo esc_attr( (string) ( $option['value'] ?? '' ) ); ?>" <?php selected( (string) ( $option['value'] ?? '' ), (string) ( $attr['value'] ?? '' ) ); ?>>
									<?php echo esc_html( (string) ( $option['label'] ?? '' ) ); ?>
								</option>
								<?php endforeach; ?>
							</select>
						</div>
						<?php endforeach; ?>
					</div>
				</div>
				<?php endfor; ?>
			</div>
			<?php endif; ?>
		</div>
	</div>
</div>
