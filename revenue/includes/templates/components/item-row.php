<?php

/**
 * Bundle base item row partial.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$is_bp = 'bp' === sanitize_key( (string) ( $component_args['namespace'] ?? '' ) );

$item_role                = $is_bp ? 'bp-item' : 'bundle-item';
$thumb_role               = $is_bp ? 'bp-item-thumb' : 'bundle-item-thumb';
$price_role               = $is_bp ? 'bp-item-price' : 'bundle-item-offered-price';
$variations_role          = $is_bp ? 'bp-item-variations' : 'bundle-item-variations';
$variation_row_role       = $is_bp ? 'bp-variation-row' : 'bundle-item-variation-row';
$variation_row_label_role = $is_bp ? 'bp-variation-row-label' : 'bundle-item-variation-row-label';
$variation_select_role    = $is_bp ? 'bp-variation-select' : 'bundle-item-option';

$item                 = is_array( $component_args['item'] ?? null ) ? $component_args['item'] : array();
$scope                = sanitize_key( (string) ( $component_args['scope'] ?? 'item' ) );
$row_index            = max( 0, (int) ( $component_args['row_index'] ?? 0 ) );
$variation_selector   = is_array( $item['variation_selector'] ?? null ) ? $item['variation_selector'] : array();
$variation_attributes = is_array( $variation_selector['attributes'] ?? null ) ? $variation_selector['attributes'] : array();
$variation_list       = is_array( $variation_selector['variations'] ?? null ) ? $variation_selector['variations'] : array();
$quantity             = max( 1, (int) ( $item['quantity'] ?? 1 ) );
$regular_single       = (float) ( $item['regular'] ?? 0 );
$bundle_single        = (float) ( $item['bundle'] ?? $regular_single );

// Bundle Product shows tax-adjusted display prices, bundle discount keeps raw ones.
if ( $is_bp ) {
	$regular_display = (float) ( $item['line_display'] ?? $item['line_regular'] ?? $regular_single * $quantity );
	$bundle_display  = (float) ( $item['unit_display_offered'] ?? $item['unit_display'] ?? $bundle_single ) * $quantity;
} else {
	$regular_display = $regular_single * $quantity;
	$bundle_display  = $bundle_single * $quantity;
}

$show_strike    = array_key_exists( 'show_strike', $item )
	? (bool) $item['show_strike']
	: ( $regular_single > 0 && $bundle_single < $regular_single );
$has_variations = ! empty( $variation_attributes ) && ! empty( $variation_list );
$enable_badge   = ! empty( $item['enable_badge'] );
$badge_text     = (string) ( $item['badge_text'] ?? '' );
if ( $has_variations ) {
	$default_variation_id = (int) ( $variation_selector['default_id'] ?? ( $variation_list[0]['id'] ?? 0 ) );
}
$campaign_settings = $component_args['view_model']['campaign_settings'] ?? array();
$click_action      = $campaign_settings['product_click_action'] ?? 'go_to_product_page';
$product_url       = $item['url'] ?? '';

$campaign_type         = sanitize_key( (string) ( $component_args['campaign']['campaign_type'] ?? $component_args['view_model']['campaign_type'] ?? 'bundle_discount' ) );
$product_details_class = \Revenue\Includes\Templates\Template_Engine::product_details_class( $campaign_type );
?>
<div class="rev-product-container">
	<div class="rev-product-card" data-revx-role="<?php echo esc_attr( $item_role ); ?>"
		data-scope="<?php echo esc_attr( $scope ); ?>"
		data-row-index="<?php echo esc_attr( (string) $row_index ); ?>"
		data-product-id="<?php echo esc_attr( (int) ( $item['product_id'] ?? 0 ) ); ?>"
		data-quantity="<?php echo esc_attr( $quantity ); ?>"
		data-regular-price="<?php echo esc_attr( (string) $regular_single ); ?>"
		data-offered-price="<?php echo esc_attr( (string) $bundle_single ); ?>"
		data-raw-regular-price="<?php echo esc_attr( (string) ( $item['raw_regular'] ?? $regular_single ) ); ?>"
		data-raw-offered-price="<?php echo esc_attr( (string) ( $item['raw_bundle'] ?? $bundle_single ) ); ?>"
		data-discount-type="<?php echo esc_attr( (string) ( $item['discount_type'] ?? 'no_discount' ) ); ?>"
		data-discount-value="<?php echo esc_attr( (string) ( $item['discount_value'] ?? 0 ) ); ?>"
		<?php if ( $is_bp ) : ?>
		data-unit-display-offered="<?php echo esc_attr( (string) ( $item['unit_display_offered'] ?? $item['unit_display'] ?? $bundle_single ) ); ?>"
		<?php endif; ?>
		<?php if ( $has_variations ) : ?>
		data-variations="<?php echo esc_attr( wp_json_encode( $variation_list ) ); ?>"
		data-regular-price="<?php echo esc_attr( (string) $regular_single ); ?>"
		data-offered-price="<?php echo esc_attr( (string) $bundle_single ); ?>"
		data-variation-id="<?php echo esc_attr( $is_bp ? $default_variation_id : (int) ( $variation_list[0]['id'] ?? 0 ) ); ?>"
			<?php if ( $is_bp ) : ?>
		data-default-variation-id="<?php echo esc_attr( $default_variation_id ); ?>"
		data-variations-json="<?php echo esc_attr( wp_json_encode( $variation_list ) ); ?>"
		data-attributes-json="<?php echo esc_attr( wp_json_encode( $variation_attributes ) ); ?>"
			<?php endif; ?>
		<?php endif; ?>>
		<div class="rev-product-content">
			<div class="rev-product-image-wrapper">
				<?php if ( 'go_to_product_page' === $click_action && ! empty( $product_url ) ) : ?>
				<a href="<?php echo esc_url( $product_url ); ?>" target="_blank" rel="noopener noreferrer">
					<?php endif; ?>
					<img src="<?php echo esc_url( $item['image'] ?? '' ); ?>"
						alt="<?php echo esc_attr( $item['title'] ?? '' ); ?>" data-revx-role="<?php echo esc_attr( $thumb_role ); ?>" />
					<?php if ( 'go_to_product_page' === $click_action && ! empty( $product_url ) ) : ?>
				</a>
				<?php endif; ?>
				<?php if ( $quantity > 1 ) : ?>
				<div class="rev-product-selected-quantity">x<?php echo esc_html( (string) $quantity ); ?></div>
				<?php endif; ?>
			</div>

			<div class="<?php echo esc_attr( $product_details_class ); ?>">
				<div class="rev-product-title" title="<?php echo esc_attr( $item['title'] ?? '' ); ?>">
					<?php if ( 'go_to_product_page' === $click_action && ! empty( $product_url ) ) : ?>
					<a href="<?php echo esc_url( $product_url ); ?>" target="_blank" rel="noopener noreferrer" style="text-decoration: none; color: inherit;">
						<?php endif; ?>
						<?php echo esc_html( $item['title'] ?? '' ); ?>
						<?php if ( 'go_to_product_page' === $click_action && ! empty( $product_url ) ) : ?>
					</a>
					<?php endif; ?>
				</div>

				<div class="rev-price-wrapper">
					<div class="rev-price-container">
						<?php if ( $show_strike ) : ?>
						<div class="rev-price-old" data-revx-role="bundle-item-regular-price">
							<?php echo wp_kses_post( wc_price( $regular_display ) ); ?></div>
						<?php endif; ?>
						<div class="rev-price-new" data-revx-role="<?php echo esc_attr( $price_role ); ?>">
							<?php echo wp_kses_post( \Revenue\Includes\Utils\Campaign_Pricing_Util::format_discounted_price_html( $bundle_display, $regular_display ) ); ?>
						</div>
					</div>
					<?php if ( $enable_badge && ! empty( $badge_text ) ) : ?>
					<div class="rev-price-discount" data-revx-role="bundle-item-badge">
						<?php echo esc_html( $badge_text ); ?>
					</div>
					<?php endif; ?>
				</div>

				<?php if ( $has_variations ) : ?>
					<?php $single_variation_label = \Revenue\Includes\Utils\Variation_Selector_Builder::single_variation_label( (array) $variation_attributes ); ?>
					<?php if ( '' !== $single_variation_label ) : ?>
						<div class="rev-product-variation-single"><?php echo esc_html( $single_variation_label ); ?></div>
					<?php endif; ?>
				<div class="rev-product-variation-wrapper"<?php echo '' !== $single_variation_label ? ' style="display: none;"' : ''; ?> data-revx-role="<?php echo esc_attr( $variations_role ); ?>">
					<?php
						$row_count = $quantity > 1 ? $quantity : 1;
					for ( $row_index = 0; $row_index < $row_count; $row_index++ ) :
						?>
					<div class="rev-product-variation-container" data-revx-role="<?php echo esc_attr( $variation_row_role ); ?>"
						data-row-index="<?php echo esc_attr( (string) $row_index ); ?>">
						<?php if ( $quantity > 1 ) : ?>
						<span
							class="rev-product-variation-index" data-revx-role="<?php echo esc_attr( $variation_row_label_role ); ?>"><?php echo esc_html( '#' . ( $row_index + 1 ) ); ?></span>
						<?php endif; ?>
						<div class="rev-product-variation-container">
							<?php foreach ( $variation_attributes as $attr ) : ?>
								<?php
								$attr_slug    = (string) ( $attr['slug'] ?? '' );
								$attr_name    = (string) ( $attr['name'] ?? '' );
								$attr_label   = (string) ( $attr['label'] ?? $attr_slug );
								$attr_options = is_array( $attr['options'] ?? null ) ? $attr['options'] : array();
								$attr_value   = (string) ( $attr['value'] ?? '' );
								$data_attr    = '' !== $attr_slug
									? $attr_slug
									: str_replace( 'attribute_', '', $attr_name );

								// `$attr_value` is the start `Variation_Selector_Builder::initial_selection()` chose (product
								// default when buyable, else the first buyable variation). Empty means nothing can be
								// bought, so the placeholder shows rather than a value the storefront would grey out.

								$placeholder = (string) ( $attr['placeholder'] ?? '' );

								if ( '' === $placeholder ) {
									$placeholder = __( '— Select —', 'revenue' );
								}
								?>
							<div class="rev-variation-select-wrapper" data-revx-role="bundle-item-option-field">
								<select class="rev-product-variation-select" data-revx-role="<?php echo esc_attr( $variation_select_role ); ?>"
									data-row-index="<?php echo esc_attr( (string) $row_index ); ?>"
									name="<?php echo esc_attr( $attr_name ); ?>"
									data-attr-name="<?php echo esc_attr( $data_attr ); ?>"
									data-attribute-slug="<?php echo esc_attr( $data_attr ); ?>"
									data-placeholder="<?php echo esc_attr( $placeholder ); ?>"
									data-options="<?php echo esc_attr( wp_json_encode( $attr_options ) ); ?>"
									<?php if ( $is_bp ) : ?>required<?php endif; ?>>
									<?php
									if ( $is_bp || '' === $attr_value ) :
										?>
										<option value=""><?php echo esc_html( $placeholder ); ?></option><?php endif; ?>
									<?php foreach ( $attr_options as $option ) : ?>
										<?php
										$option_value = is_array( $option ) ? (string) ( $option['value'] ?? '' ) : (string) $option;
										$option_label = is_array( $option ) ? (string) ( $option['label'] ?? $option_value ) : (string) $option;
										?>
									<option value="<?php echo esc_attr( $option_value ); ?>"
										<?php selected( $option_value, $attr_value ); ?>>
										<?php echo esc_html( $option_label ); ?>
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
</div>
