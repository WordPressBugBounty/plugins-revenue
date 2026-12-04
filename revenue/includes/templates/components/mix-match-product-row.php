<?php
/**
 * Shared Mix & Match product row.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$namespace = sanitize_key( (string) ( $component_args['namespace'] ?? 'mm' ) );
$namespace = 'mmp' === $namespace ? 'mmp' : 'mm';
$is_mmp    = 'mmp' === $namespace;

$item = is_array( $component_args['item'] ?? null ) ? $component_args['item'] : array();

if ( empty( $item ) ) {
	return;
}

$field_key    = (string) ( $component_args['field_key'] ?? '' );
$click_action = (string) ( $component_args['click_action'] ?? 'go_to_product_page' );

if ( $is_mmp && '' === $field_key ) {
	return;
}

$product_id   = (int) ( $item['product_id'] ?? 0 );
$variation_id = (int) ( $item['variation_id'] ?? 0 );
$name         = (string) ( $item['name'] ?? '' );
$thumbnail    = (string) ( $item['thumbnail'] ?? '' );
$product_url  = (string) ( $item['url'] ?? $item['permalink'] ?? '' );
$has_link     = 'go_to_product_page' === $click_action && '' !== $product_url;
$is_in_stock  = (bool) ( $item['is_in_stock'] ?? true );

$regular_price = (float) ( $item['regular_price'] ?? $item['unit_display'] ?? $item['unit_regular'] ?? 0 );
$discount_base = (float) ( $item['discount_base'] ?? $regular_price );
$offered_price = (float) ( $item['offered_price'] ?? $item['unit_display_offered'] ?? $item['unit_offered'] ?? $discount_base );

$is_variable        = ! empty( $item['is_variable'] );
$variation_selector = is_array( $item['variation_selector'] ?? null ) ? $item['variation_selector'] : array();
$attributes         = is_array( $variation_selector['attributes'] ?? null ) ? $variation_selector['attributes'] : array();

$open_axes = $is_mmp ? \Revenue\Includes\Products\Wow_Mix_Match\Wow_Mix_Match_Frontend::open_axes( $item ) : array();

$checkbox_id = 'rev-mmp-select-' . wp_generate_uuid4();
$quantity_id = 'rev-mmp-qty-' . wp_generate_uuid4();

$product_role          = $is_mmp ? 'mmp-item' : 'mm-product';
$image_role            = $is_mmp ? 'mmp-item-thumb' : 'mm-product-image';
$title_role            = $is_mmp ? 'mmp-item-title' : 'mm-product-title';
$qty_badge_role        = $is_mmp ? 'mmp-item-qty-badge' : 'mm-selected-qty-badge';
$price_old_role        = $is_mmp ? 'mmp-item-price-old' : 'mm-product-price-reg';
$price_new_role        = $is_mmp ? 'mmp-item-price' : 'mm-price-display';
$qty_wrap_role         = $is_mmp ? 'mmp-item-qty-wrapper' : 'mm-qty-pillbox';
$qty_input_role        = $is_mmp ? 'mmp-item-qty' : 'qty-input';
$qty_minus_role        = $is_mmp ? 'mmp-qty-minus' : 'qty-minus';
$qty_plus_role         = $is_mmp ? 'mmp-qty-plus' : 'qty-plus';
$add_role              = $is_mmp ? 'mmp-item-add' : 'mm-product-add';
$remove_role           = $is_mmp ? 'mmp-item-remove' : 'mm-qty-trash';
$variations_role       = $is_mmp ? 'mmp-item-variations' : 'mm-product-variations';
$variation_row_role    = $is_mmp ? 'mmp-item-variation-row' : 'mm-variation-row';
$variation_select_role = $is_mmp ? 'mmp-item-variation-select' : 'mm-variation-select';

$show_strike = $is_mmp ? $regular_price > $offered_price : false;

$campaign_type         = $is_mmp ? 'mix_match_product' : 'mix_match';
$product_details_class = \Revenue\Includes\Templates\Template_Engine::product_details_class( $campaign_type );
?>
<div class="rev-product-container"
	data-revx-role="<?php echo esc_attr( $product_role ); ?>"
	<?php if ( $is_mmp ) : ?>
		data-field-key="<?php echo esc_attr( $field_key ); ?>"
	<?php endif; ?>
	data-product-id="<?php echo esc_attr( (string) $product_id ); ?>"
	data-variation-id="<?php echo esc_attr( (string) $variation_id ); ?>"
	<?php if ( ! $is_mmp ) : ?>
		data-is-variable="<?php echo esc_attr( $is_variable ? '1' : '0' ); ?>"
		data-base-price="<?php echo esc_attr( (string) $discount_base ); ?>"
		data-offered-price="<?php echo esc_attr( (string) $offered_price ); ?>"
		data-catalog-regular="<?php echo esc_attr( (string) $regular_price ); ?>"
		data-variations-json="<?php echo esc_attr( wp_json_encode( $variation_selector['variations'] ?? array() ) ); ?>"
	<?php else : ?>
		data-unit-regular="<?php echo esc_attr( (string) $regular_price ); ?>"
		data-unit-offered="<?php echo esc_attr( (string) $offered_price ); ?>"
		<?php if ( ! empty( $variation_selector['variations'] ) ) : ?>
			data-variation-rows="<?php echo esc_attr( wp_json_encode( $variation_selector['variations'] ) ); ?>"
		<?php endif; ?>
	<?php endif; ?>
	<?php if ( ! $is_in_stock ) : ?>
		data-out-of-stock="1"
	<?php endif; ?>>

	<?php if ( $is_mmp ) : ?>
	<input type="checkbox"
		id="<?php echo esc_attr( $checkbox_id ); ?>"
		class="rev-mmp-item-toggle"
		data-revx-role="mmp-item-select"
		name="<?php echo esc_attr( \Revenue\Includes\Products\Wow_Mix_Match\Wow_Mix_Match_Frontend::SELECTED_FIELD ); ?>[<?php echo esc_attr( $field_key ); ?>]"
		value="1"
		<?php disabled( ! $is_in_stock ); ?>
		style="position:absolute;width:1px;height:1px;opacity:0;pointer-events:none;" />
	<?php endif; ?>

	<div class="rev-product-card">
		<div class="rev-product-content">
			<div class="rev-product-image-wrapper">
				<?php if ( $has_link ) : ?>
				<a href="<?php echo esc_url( $product_url ); ?>" target="_blank" rel="noopener noreferrer">
				<?php endif; ?>

				<img data-revx-role="<?php echo esc_attr( $image_role ); ?>"
					src="<?php echo esc_url( $thumbnail ); ?>"
					alt="<?php echo esc_attr( $name ); ?>"
					loading="lazy" />

				<?php if ( $has_link ) : ?>
				</a>
				<?php endif; ?>

				<div class="rev-product-selected-quantity" data-revx-role="<?php echo esc_attr( $qty_badge_role ); ?>" style="display: none;"></div>
			</div>

			<div class="<?php echo esc_attr( $product_details_class ); ?>">
				<div class="rev-product-title" data-revx-role="<?php echo esc_attr( $title_role ); ?>" title="<?php echo esc_attr( $name ); ?>">
					<?php if ( $has_link ) : ?>
					<a href="<?php echo esc_url( $product_url ); ?>" target="_blank" rel="noopener noreferrer" style="text-decoration: none; color: inherit;">
						<?php echo esc_html( $name ); ?>
					</a>
					<?php else : ?>
						<?php echo esc_html( $name ); ?>
					<?php endif; ?>
				</div>

				<div class="rev-product-purchase">
					<div class="rev-price-wrapper">
						<div class="rev-price-container">
							<?php if ( $is_mmp && $show_strike ) : ?>
							<span class="rev-price-old" data-revx-role="<?php echo esc_attr( $price_old_role ); ?>">
								<?php echo wp_kses_post( wc_price( $regular_price ) ); ?>
							</span>
							<?php else : ?>
							<span class="rev-price-old" data-revx-role="<?php echo esc_attr( $price_old_role ); ?>" style="display: none;"></span>
							<?php endif; ?>

							<span class="rev-price-new" data-revx-role="<?php echo esc_attr( $price_new_role ); ?>">
								<?php echo wp_kses_post( wc_price( $offered_price ) ); ?>
							</span>
						</div>
					</div>

					<?php if ( $is_in_stock ) : ?>
					<div class="rev-product-action">
						<div data-revx-role="<?php echo esc_attr( $qty_wrap_role ); ?>" style="display: none;">
							<div class="rev-quantity-selector" data-revx-role="quantity-selector-wrap">
								<button type="button" class="rev-quantity-selector-button" data-revx-role="<?php echo esc_attr( $qty_minus_role ); ?>" aria-label="<?php esc_attr_e( 'Decrease quantity', 'revenue' ); ?>">&#8722;</button>
								<input type="number"
									<?php if ( $is_mmp ) : ?>
										id="<?php echo esc_attr( $quantity_id ); ?>"
										name="<?php echo esc_attr( \Revenue\Includes\Products\Wow_Mix_Match\Wow_Mix_Match_Frontend::QTY_FIELD ); ?>[<?php echo esc_attr( $field_key ); ?>]"
										data-revx-role="<?php echo esc_attr( $qty_input_role ); ?>"
										value="1"
										min="1"
										<?php
										if ( ! empty( $open_axes ) ) :
											?>
											max="1"<?php endif; ?>
									<?php else : ?>
										id="<?php echo esc_attr( 'revx-mm-qty-input-' . wp_generate_uuid4() ); ?>"
										name="mix-match-quantity"
										data-revx-role="qty-input"
										data-campaign-role-prefix="mm"
										value="0"
										min="0"
										max="999"
									<?php endif; ?>
									class="rev-quantity-selector-input"
									step="1" />
								<button type="button" class="rev-quantity-selector-button" data-revx-role="<?php echo esc_attr( $qty_plus_role ); ?>" aria-label="<?php esc_attr_e( 'Increase quantity', 'revenue' ); ?>">+</button>
							</div>
						</div>

						<button type="button" class="rev-product-add rev-btn-icon" data-revx-role="<?php echo esc_attr( $add_role ); ?>">
							<svg width="1em" height="1em" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
								<path d="M10 4.16602V15.8327" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
								<path d="M4.16406 10H15.8307" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
							</svg>
						</button>

						<button type="button" class="rev-product-remove" data-revx-role="<?php echo esc_attr( $remove_role ); ?>" style="display: none;" title="<?php esc_attr_e( 'Remove', 'revenue' ); ?>">
							<svg width="1em" height="1em" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
								<path fill-rule="evenodd" clip-rule="evenodd" d="M12 5.5C11.5346 5.49986 11.0806 5.64404 10.7006 5.91269C10.3205 6.18133 10.0331 6.56121 9.878 7H14.122C13.9667 6.56129 13.6793 6.18149 13.2993 5.91287C12.9193 5.64425 12.4654 5.50001 12 5.5ZM12 4C11.1356 4.00001 10.2977 4.29859 9.62801 4.84525C8.95836 5.3919 8.49807 6.15306 8.325 7H5V8.5H6.27L7.088 17.497C7.15014 18.1805 7.46559 18.816 7.97239 19.2788C8.47919 19.7415 9.14071 19.9981 9.827 19.998H14.174C14.86 19.9978 15.5211 19.7413 16.0277 19.2788C16.5342 18.8163 16.8496 18.1811 16.912 17.498L17.73 8.5H19V7H15.675C15.5019 6.15306 15.0416 5.3919 14.372 4.84525C13.7023 4.29859 12.8644 4.00001 12 4ZM16.224 8.5H7.776L8.582 17.361C8.6102 17.6717 8.75357 17.9606 8.98394 18.171C9.21431 18.3814 9.51502 18.498 9.827 18.498H14.174C14.486 18.498 14.7867 18.3814 15.0171 18.171C15.2474 17.9606 15.3908 17.6717 15.419 17.361L16.224 8.5Z" fill="currentColor"></path>
							</svg>
						</button>
					</div>
					<?php else : ?>
					<div class="rev-mmp-item-stock"><?php esc_html_e( 'Out of stock', 'revenue' ); ?></div>
					<?php endif; ?>
				</div>

				<?php if ( $is_mmp && ! empty( $open_axes ) ) : ?>
				<div class="rev-product-variation-wrapper" data-revx-role="<?php echo esc_attr( $variations_role ); ?>">
					<div class="rev-product-variation-container" data-revx-role="<?php echo esc_attr( $variation_row_role ); ?>" data-row-index="0">
						<span class="rev-product-variation-index" data-revx-role="mmp-item-variation-row-label" hidden>#1</span>
						<?php foreach ( $open_axes as $axis ) : ?>
							<?php
							$axis_slug   = (string) ( $axis['slug'] ?? '' );
							$placeholder = (string) ( $axis['placeholder'] ?? __( '— Select —', 'revenue' ) );
							$axis_value  = (string) ( $axis['value'] ?? '' );

							if ( '' === $axis_slug ) {
								continue;
							}
							?>
							<div class="rev-variation-select-wrapper">
								<select class="rev-product-variation-select"
									data-revx-role="<?php echo esc_attr( $variation_select_role ); ?>"
									data-attribute-slug="<?php echo esc_attr( $axis_slug ); ?>"
									data-default-value="<?php echo esc_attr( $axis_value ); ?>"
									data-name-template="<?php echo esc_attr( \Revenue\Includes\Products\Wow_Mix_Match\Wow_Mix_Match_Frontend::VARIATION_FIELD . '[' . $field_key . '][%d][' . $axis_slug . ']' ); ?>"
									name="<?php echo esc_attr( \Revenue\Includes\Products\Wow_Mix_Match\Wow_Mix_Match_Frontend::VARIATION_FIELD ); ?>[<?php echo esc_attr( $field_key ); ?>][0][<?php echo esc_attr( $axis_slug ); ?>]">
									<option value=""><?php echo esc_html( $placeholder ); ?></option>
									<?php foreach ( (array) ( $axis['options'] ?? array() ) as $option ) : ?>
										<?php $option_value = (string) ( $option['value'] ?? '' ); ?>
										<?php if ( '' !== $option_value ) : ?>
										<option value="<?php echo esc_attr( $option_value ); ?>" <?php selected( $option_value, $axis_value ); ?>><?php echo esc_html( (string) ( $option['label'] ?? $option_value ) ); ?></option>
										<?php endif; ?>
									<?php endforeach; ?>
								</select>
							</div>
						<?php endforeach; ?>
					</div>
				</div>
				<?php elseif ( ! $is_mmp && ! empty( $attributes ) ) : ?>
				<div class="rev-product-variation-wrapper" data-revx-role="<?php echo esc_attr( $variations_role ); ?>" data-attributes-json="<?php echo esc_attr( wp_json_encode( $attributes ) ); ?>">
					<div class="rev-product-variation-container" data-revx-role="<?php echo esc_attr( $variation_row_role ); ?>" data-row-index="0">
						<div class="rev-product-variation-container">
							<?php foreach ( $attributes as $attribute ) : ?>
							<div class="rev-variation-select-wrapper">
								<select class="rev-product-variation-select"
									data-attribute-slug="<?php echo esc_attr( $attribute['slug'] ); ?>"
									data-revx-role="<?php echo esc_attr( $variation_select_role ); ?>">
									<?php foreach ( $attribute['options'] as $option ) : ?>
									<option value="<?php echo esc_attr( $option['value'] ); ?>" <?php selected( $option['value'], $attribute['value'] ); ?>>
										<?php echo esc_html( $option['label'] ); ?>
									</option>
									<?php endforeach; ?>
								</select>
							</div>
							<?php endforeach; ?>
						</div>
					</div>
				</div>
				<?php endif; ?>
				<?php if ( $is_mmp && ! empty( $variation_selector['variations'] ) ) : ?>
					<?php
					$fixed_axes = array_filter(
						$attributes,
						static function ( $axis ): bool {
							return is_array( $axis ) && ! empty( $axis['is_fixed'] ) && '' !== (string) ( $axis['value'] ?? '' );
						}
					);
					?>
					<?php if ( ! empty( $fixed_axes ) ) : ?>
				<div class="rev-product-variation-wrapper">
					<div class="rev-product-variation-container">
						<?php foreach ( $fixed_axes as $axis ) : ?>
						<div class="rev-variation-select-wrapper">
							<select class="rev-product-variation-select" disabled aria-label="<?php echo esc_attr( (string) ( $axis['label'] ?? '' ) ); ?>">
								<?php foreach ( (array) ( $axis['options'] ?? array() ) as $option ) : ?>
									<?php if ( (string) ( $option['value'] ?? '' ) === (string) $axis['value'] ) : ?>
								<option selected><?php echo esc_html( (string) ( $option['label'] ?? $axis['value'] ) ); ?></option>
									<?php endif; ?>
								<?php endforeach; ?>
							</select>
						</div>
						<?php endforeach; ?>
					</div>
				</div>
					<?php endif; ?>
				<?php endif; ?>
			</div>
		</div>
	</div>
</div>