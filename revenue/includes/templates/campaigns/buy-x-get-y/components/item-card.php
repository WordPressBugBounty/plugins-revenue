<?php
/**
 * Buy X Get Y product row component.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$product                = is_array( $component_args['product'] ?? null ) ? $component_args['product'] : array();
$is_x_product           = ! empty( $component_args['is_x_product'] );
$show_line_badge        = ! $is_x_product && ! empty( $component_args['show_line_badge'] );
$is_combined            = ! empty( $component_args['is_combined'] );
$show_optional_checkbox = ! $is_x_product && ! empty( $component_args['show_optional_checkbox'] );
$campaign_settings      = is_array( $component_args['campaign_settings'] ?? null ) ? $component_args['campaign_settings'] : array();
$click_action           = $campaign_settings['product_click_action'] ?? 'go_to_product_page';

$product_id     = (int) ( $product['product_id'] ?? 0 );
$variation_id   = (int) ( $product['variation_id'] ?? 0 );
$qty            = max( 1, (int) ( $product['quantity'] ?? 1 ) );
$name           = (string) ( $product['name'] ?? '' );
$image          = (string) ( $product['image'] ?? wc_placeholder_img_src() );
$regular_price  = (float) ( $product['regular_price'] ?? 0 );
$offer_price    = (float) ( $product['offer_price'] ?? $regular_price );
$discount_type  = $is_x_product ? 'no_discount' : (string) ( $product['discount_type'] ?? 'percentage' );
$discount_value = $is_x_product ? 0.0 : (float) ( $product['discount_value'] ?? 0 );
$discount_label = (string) ( $product['discount_label'] ?? '' );
$permalink      = get_permalink( $product_id );
$link_image = (bool) apply_filters(
	'revenue_bxgy_item_image_link',
	'go_to_product_page' === $click_action && ! empty( $permalink ),
	$component_args
);

$variation_selector   = is_array( $product['variation_selector'] ?? null ) ? $product['variation_selector'] : array();
$variation_attributes = is_array( $variation_selector['attributes'] ?? null ) ? $variation_selector['attributes'] : array();
$variation_list       = is_array( $variation_selector['variations'] ?? null ) ? $variation_selector['variations'] : array();
$has_variations       = ! empty( $variation_attributes ) && ! empty( $variation_list );

$regular_display = $regular_price * $qty;
// A price-setting type is a total line price regardless of qty, do not scale by qty.
$offer_display = \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::sets_price( $discount_type ) ? $offer_price : $offer_price * $qty;
// Compare totals for the strike-through, not per-unit prices.
$show_strike = ! $is_x_product && $regular_display > 0 && $offer_display < $regular_display;

$product_details_class = \Revenue\Includes\Templates\Template_Engine::product_details_class( 'buy_x_get_y' );
?>
<div class="rev-product-container">
	<div class="rev-product-card" data-revx-role="bxgy-item"
		data-is-x-product="<?php echo esc_attr( $is_x_product ? 'yes' : 'no' ); ?>"
		data-product-id="<?php echo esc_attr( (string) $product_id ); ?>"
		data-quantity="<?php echo esc_attr( (string) $qty ); ?>"
		data-regular-price="<?php echo esc_attr( (string) $regular_price ); ?>"
		data-offered-price="<?php echo esc_attr( (string) $offer_price ); ?>"
		data-raw-regular-price="<?php echo esc_attr( (string) ( $product['raw_regular_price'] ?? $regular_price ) ); ?>"
		data-discount-type="<?php echo esc_attr( $discount_type ); ?>"
		data-discount-value="<?php echo esc_attr( (string) $discount_value ); ?>"
		data-variation-id="<?php echo esc_attr( (string) $variation_id ); ?>"
		<?php if ( $has_variations ) : ?>
		data-variations="<?php echo esc_attr( wp_json_encode( $variation_list ) ); ?>"
		<?php endif; ?>>
		<div class="rev-product-content">
			<div class="rev-product-image-wrapper">
				<?php if ( $show_optional_checkbox ) : ?>
					<input
						class="rev-product-checkbox"
						type="checkbox"
						data-revx-role="bxgy-y-product-checkbox"
						aria-label="<?php echo esc_attr( $name ); ?>"
						checked
					/>
				<?php endif; ?>
				<?php if ( $link_image ) : ?>
				<a href="<?php echo esc_url( $permalink ); ?>" target="_blank" rel="noopener noreferrer">
				<?php endif; ?>
					<img src="<?php echo esc_url( $image ); ?>" alt="<?php echo esc_attr( $name ); ?>"
						data-revx-role="bxgy-item-thumb" />
				<?php if ( $link_image ) : ?>
				</a>
				<?php endif; ?>
				<?php if ( $qty > 1 ) : ?>
				<div class="rev-product-selected-quantity">x<?php echo esc_html( (string) $qty ); ?></div>
				<?php endif; ?>
			</div>

			<div class="<?php echo esc_attr( $product_details_class ); ?>">
				<div class="rev-product-title" title="<?php echo esc_attr( $name ); ?>">
					<?php if ( 'go_to_product_page' === $click_action && $permalink ) : ?>
					<a href="<?php echo esc_url( $permalink ); ?>" target="_blank" rel="noopener noreferrer"
						style="text-decoration:none;color:inherit;">
						<?php endif; ?>
						<?php echo esc_html( $name ); ?>
						<?php if ( 'go_to_product_page' === $click_action && $permalink ) : ?>
					</a>
					<?php endif; ?>
				</div>

				<div class="rev-product-purchase">
					<div class="rev-price-wrapper">
						<div class="rev-price-container">
							<?php if ( $is_combined ) : ?>
							<div class="rev-price-new" data-revx-role="bxgy-item-regular-price">
								<?php echo wp_kses_post( wc_price( $regular_display ) ); ?>
							</div>
							<?php else : ?>
								<?php if ( $show_strike ) : ?>
							<div class="rev-price-old" data-revx-role="bxgy-item-regular-price">
									<?php echo wp_kses_post( wc_price( $regular_display ) ); ?>
							</div>
							<?php endif; ?>

							<div class="rev-price-new" data-revx-role="bxgy-item-offered-price">
								<?php
								echo wp_kses_post(
									\Revenue\Includes\Utils\Campaign_Pricing_Util::format_discounted_price_html(
										$is_x_product ? $regular_display : $offer_display,
										$regular_display
									)
								);
								?>
							</div>
							<?php endif; ?>
						</div>
						<?php if ( $show_line_badge && '' !== $discount_label ) : ?>
						<div class="rev-price-discount" data-revx-role="bxgy-item-badge">
							<?php echo esc_html( $discount_label ); ?>
						</div>
						<?php endif; ?>
					</div>
				</div>

				<?php if ( $has_variations ) : ?>
					<?php $single_variation_label = \Revenue\Includes\Utils\Variation_Selector_Builder::single_variation_label( (array) $variation_attributes ); ?>
					<?php if ( '' !== $single_variation_label ) : ?>
						<div class="rev-product-variation-single"><?php echo esc_html( $single_variation_label ); ?></div>
					<?php endif; ?>
				<div class="rev-product-variation-wrapper"<?php echo '' !== $single_variation_label ? ' style="display: none;"' : ''; ?>>
					<?php for ( $row_index = 0; $row_index < $qty; $row_index++ ) : ?>
					<div class="rev-product-variation-container" data-revx-role="bxgy-item-variation-row"
						data-row-index="<?php echo esc_attr( (string) $row_index ); ?>">
						<?php if ( $qty > 1 ) : ?>
						<span
							class="rev-product-variation-index"><?php echo esc_html( '#' . ( $row_index + 1 ) ); ?></span>
						<?php endif; ?>
						<div class="rev-product-variation-container">
							<?php foreach ( $variation_attributes as $attr ) : ?>
								<?php
										$attr_slug    = (string) ( $attr['slug'] ?? '' );
										$attr_name    = (string) ( $attr['name'] ?? '' );
										$attr_options = is_array( $attr['options'] ?? null ) ? $attr['options'] : array();
										$attr_value   = (string) ( $attr['value'] ?? '' );
										$data_attr    = '' !== $attr_slug ? $attr_slug : str_replace( 'attribute_', '', $attr_name );
								?>
							<div class="rev-variation-select-wrapper">
								<select class="rev-product-variation-select" data-revx-role="bxgy-item-option"
									data-row-index="<?php echo esc_attr( (string) $row_index ); ?>"
									name="<?php echo esc_attr( $attr_name ); ?>"
									data-attr-name="<?php echo esc_attr( $data_attr ); ?>"
									data-options="<?php echo esc_attr( wp_json_encode( $attr_options ) ); ?>">
									<?php if ( '' === $attr_value ) : ?>
										<option value="" selected="selected"><?php esc_html_e( '— Select —', 'revenue' ); ?></option>
									<?php endif; ?>
									<?php foreach ( $attr_options as $option ) : ?>
										<?php
													$option_value = is_array( $option ) ? (string) ( $option['value'] ?? '' ) : (string) $option;
													$option_label = is_array( $option ) ? (string) ( $option['label'] ?? $option_value ) : (string) $option;
										?>
									<option value="<?php echo esc_attr( $option_value ); ?>"
										<?php selected( $attr_value, $option_value ); ?>>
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
