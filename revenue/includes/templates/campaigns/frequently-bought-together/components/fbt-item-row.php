<?php
/**
 * FBT product row partial.
 *
 * Mirrors the React `<ProductCard type="fbt_main" />` component
 * (see `src/pages/campaign-builder/template-preview/components/product-card.js`).
 * The rendered DOM matches the React output 1:1 so that the new
 * `_frequently-bought-together.scss` rules apply correctly in both
 * grid and list layouts.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$item              = is_array( $component_args['item'] ?? null ) ? $component_args['item'] : array();
$view_model        = is_array( $component_args['view_model'] ?? null ) ? $component_args['view_model'] : array();
$text_settings     = is_array( $view_model['text_settings'] ?? null ) ? $view_model['text_settings'] : array();
$campaign_settings = is_array( $view_model['campaign_settings'] ?? null ) ? $view_model['campaign_settings'] : array();
$show_quantity     = ! empty( $campaign_settings['show_quantity'] );
$click_action      = (string) ( $campaign_settings['product_click_action'] ?? 'go_to_product_page' );
$product_url       = (string) ( $item['url'] ?? '' );
$has_link          = 'go_to_product_page' === $click_action && '' !== $product_url;
$link_image = (bool) apply_filters(
	'revenue_fbt_item_image_link',
	$has_link,
	$component_args
);

$variation_selector    = is_array( $item['variation_selector'] ?? null ) ? $item['variation_selector'] : array();
$variation_attributes  = is_array( $variation_selector['attributes'] ?? null ) ? $variation_selector['attributes'] : array();
$variation_list        = is_array( $variation_selector['variations'] ?? null ) ? $variation_selector['variations'] : array();
$quantity              = max( 1, (int) ( $item['quantity'] ?? 1 ) );
$effective_row_count   = $quantity;
$regular_single        = (float) ( $item['regular_price'] ?? $item['regular'] ?? 0 );
$offered_single        = (float) ( $item['offered_price'] ?? $item['offered'] ?? $regular_single );
$regular_display       = $regular_single * $quantity;
$offered_display       = $offered_single * $quantity;
$has_variations        = ! empty( $variation_attributes ) && ! empty( $variation_list );
$is_suggested          = ! empty( $item['is_suggested'] );
$is_checked            = array_key_exists( 'is_checked', $item )
	? (bool) $item['is_checked']
	: ( array_key_exists( 'preselected', $item ) ? (bool) $item['preselected'] : true );
$is_disabled = (bool) apply_filters(
	'revenue_fbt_item_checkbox_disabled',
	false,
	$component_args
);
$show_strike           = $regular_single > $offered_single;
$show_quantity_input   = $show_quantity;
$show_variations       = $has_variations;
$show_selected_qty     = $effective_row_count > 1;
$discount_type         = (string) ( $item['discount_type'] ?? '' );
$discount_value        = (float) ( $item['discount_value'] ?? 0 );
$show_strike_price     = $show_strike;
$line_regular          = $regular_display;
$line_offered          = $offered_display;
$badge_amount          = \Revenue\Includes\Utils\Campaign_Pricing_Util::format_line_badge_amount(
	$discount_type,
	$discount_value,
	$line_regular,
	$line_offered
);
$enable_badge          = (float) $badge_amount['amount'] > 0;
$discount_formatted    = ! empty( $badge_amount['is_percent'] )
	? (float) $badge_amount['amount'] . '%'
	: \Revenue\Includes\Utils\Campaign_Pricing_Util::format_badge_currency_amount( (float) $badge_amount['amount'] );
$has_custom_badge_text = ! empty( $text_settings['badge_text'] );
$badge_text_template   = $has_custom_badge_text
	? (string) $text_settings['badge_text']
	: __( 'Save {discount_value}', 'revenue' );
$badge_text            = \Revenue\Includes\Utils\Campaign_Pricing_Util::format_discount_badge_text(
	$badge_text_template,
	$discount_type,
	$discount_value,
	$discount_formatted,
	$has_custom_badge_text
);

$placeholder_img = wc_placeholder_img_src( 'woocommerce_thumbnail' );

$product_details_class = \Revenue\Includes\Templates\Template_Engine::product_details_class( 'frequently_bought_together' );
?>
<div class="rev-product-container">
	<div class="rev-product-card" data-revx-role="fbt-product"
		data-product-id="<?php echo esc_attr( (int) ( $item['product_id'] ?? 0 ) ); ?>"
		data-variation-id="<?php echo esc_attr( (int) ( $item['variation_id'] ?? 0 ) ); ?>"
		data-is-variable="<?php echo esc_attr( $has_variations ? '1' : '0' ); ?>"
		data-base-price="<?php echo esc_attr( (string) $regular_single ); ?>"
		data-offered-price="<?php echo esc_attr( (string) $offered_single ); ?>"
		data-raw-base-price="<?php echo esc_attr( (string) ( $item['raw_regular_price'] ?? $regular_single ) ); ?>"
		data-is-suggested="<?php echo esc_attr( $is_suggested ? '1' : '0' ); ?>"
		data-discount-type="<?php echo esc_attr( $discount_type ); ?>"
		data-discount-value="<?php echo esc_attr( (string) $discount_value ); ?>"
		data-is-context="<?php echo esc_attr( ! empty( $item['is_context_product'] ) ? '1' : '0' ); ?>"
		data-global-discount-qualifies="<?php echo esc_attr( ! empty( $item['global_discount_qualifies'] ) ? '1' : '0' ); ?>"
		<?php if ( $has_variations ) : ?>
		data-variations-json="<?php echo esc_attr( wp_json_encode( $variation_list ) ); ?>"
		data-variations="<?php echo esc_attr( wp_json_encode( $variation_list ) ); ?>"
		data-regular-price="<?php echo esc_attr( (string) $regular_single ); ?>"
		data-offered-price="<?php echo esc_attr( (string) $offered_single ); ?>"
		data-variation-id="<?php echo esc_attr( (int) ( $variation_list[0]['id'] ?? 0 ) ); ?>"
		<?php endif; ?>>
			<div class="rev-product-content">
				<div class="rev-product-image-wrapper">
					<input class="rev-product-checkbox" type="checkbox" data-revx-role="fbt-product-checkbox"
						aria-label="<?php echo esc_attr( (string) ( $item['name'] ?? $item['title'] ?? '' ) ); ?>"
						<?php checked( $is_checked ); ?> <?php disabled( $is_disabled ); ?> />
					<?php if ( $link_image ) : ?>
					<a href="<?php echo esc_url( $product_url ); ?>" target="_blank" rel="noopener noreferrer">
					<?php endif; ?>
					<img src="<?php echo esc_url( (string) ( $item['thumbnail'] ?? $item['image'] ?? $placeholder_img ) ); ?>"
						alt="<?php echo esc_attr( (string) ( $item['name'] ?? $item['title'] ?? '' ) ); ?>"
						data-revx-role="fbt-product-image-img" />
					<?php if ( $link_image ) : ?>
					</a>
					<?php endif; ?>
					<div class="rev-product-selected-quantity" data-revx-role="fbt-product-selected-quantity"
						<?php if ( ! $show_selected_qty ) : ?> style="display:none;"<?php endif; ?>>
						x<?php echo esc_html( (int) $effective_row_count ); ?>
					</div>
				</div>

				<div class="<?php echo esc_attr( $product_details_class ); ?>">
					<div class="rev-product-title" title="<?php echo esc_attr( (string) ( $item['name'] ?? $item['title'] ?? '' ) ); ?>">
						<?php if ( $has_link ) : ?>
						<a href="<?php echo esc_url( $product_url ); ?>" target="_blank" rel="noopener noreferrer" style="text-decoration: none; color: inherit;">
							<?php echo esc_html( (string) ( $item['name'] ?? $item['title'] ?? '' ) ); ?>
						</a>
						<?php else : ?>
							<?php echo esc_html( (string) ( $item['name'] ?? $item['title'] ?? '' ) ); ?>
						<?php endif; ?>
					</div>

					<div class="rev-product-purchase">
						<div class="rev-price-wrapper" data-revx-role="fbt-product-price-wrapper">
							<div class="rev-price-container" data-revx-role="fbt-product-price-container">
								<div class="rev-price-old" data-revx-role="fbt-product-price-regular"
									<?php if ( ! $show_strike_price ) : ?> style="display:none;"<?php endif; ?>>
									<?php echo wp_kses_post( wc_price( $line_regular ) ); ?>
								</div>
								<div class="rev-price-new" data-revx-role="fbt-product-price-offered">
									<?php echo wp_kses_post( \Revenue\Includes\Utils\Campaign_Pricing_Util::format_discounted_price_html( $line_offered, $line_regular ) ); ?>
								</div>
							</div>
							<?php
							if ( $enable_badge ) {
								\Revenue\Includes\Templates\Template_Engine::display_component(
									'save-badge',
									array(
										'text'           => $badge_text,
										'badge_template' => $has_custom_badge_text ? (string) $text_settings['badge_text'] : '',
										'size'           => 'min',
									)
								);

							}
							?>
						</div>

						<?php if ( $show_quantity_input ) : ?>
						<div class="rev-product-action">
							<?php
							\Revenue\Includes\Templates\Template_Engine::display_slot(
								'quantity_selector',
								array(
									'args' => array(
										'name'        => 'qty-input-' . (int) ( $item['product_id'] ?? 0 ),
										'value'       => $quantity,
										'min'         => $quantity,
										'role_prefix' => 'fbt',
										'input_id'    => 'rev-quantity-selector-input-' . (int) ( $item['product_id'] ?? 0 ),
									),
								)
							);

							?>
						</div>
						<?php endif; ?>
					</div>

					<?php if ( $show_variations ) : ?>
						<?php $single_variation_label = \Revenue\Includes\Utils\Variation_Selector_Builder::single_variation_label( (array) $variation_attributes ); ?>
						<?php if ( '' !== $single_variation_label ) : ?>
							<div class="rev-product-variation-single"><?php echo esc_html( $single_variation_label ); ?></div>
						<?php endif; ?>
					<div class="rev-product-variation-wrapper"<?php echo '' !== $single_variation_label ? ' style="display: none;"' : ''; ?> data-revx-role="fbt-product-variations"
						data-attributes-json="<?php echo esc_attr( wp_json_encode( $variation_attributes ) ); ?>">
						<?php
							$row_count = $quantity > 1 ? $quantity : 1;
						for ( $row_index = 0; $row_index < $row_count; $row_index++ ) :
							?>
						<div class="rev-product-variation-container" data-revx-role="fbt-variation-row"
							data-row-index="<?php echo esc_attr( (string) $row_index ); ?>">
							<?php if ( $quantity > 1 ) : ?>
							<span class="rev-product-variation-index" data-revx-role="fbt-variation-row-label">#<?php echo esc_html( (int) ( $row_index + 1 ) ); ?></span>
							<?php endif; ?>
							<?php
							foreach ( $variation_attributes as $attribute ) :
										$attr_slug    = (string) ( $attribute['slug'] ?? '' );
										$attr_name    = (string) ( $attribute['name'] ?? '' );
										$attr_options = is_array( $attribute['options'] ?? null ) ? $attribute['options'] : array();
										$attr_value   = (string) ( $attribute['value'] ?? '' );
										$data_attr    = '' !== $attr_slug ? $attr_slug : str_replace( 'attribute_', '', $attr_name );
								?>
							<div class="rev-variation-select-wrapper">
								<select
									id="<?php echo esc_attr( 'rev-product-variation-select-' . wp_generate_uuid4() ); ?>"
									class="rev-product-variation-select" data-revx-role="fbt-variation-select"
									data-attribute-slug="<?php echo esc_attr( $data_attr ); ?>"
									data-attr-name="<?php echo esc_attr( $data_attr ); ?>"
									data-row-index="<?php echo esc_attr( (string) $row_index ); ?>"
									data-options="<?php echo esc_attr( wp_json_encode( $attr_options ) ); ?>"
									data-default-value="<?php echo esc_attr( $attr_value ); ?>"
									name="<?php echo esc_attr( $attr_name ); ?>">
									<?php if ( '' === $attr_value ) : ?>
										<option value="" selected="selected"><?php esc_html_e( '— Select —', 'revenue' ); ?></option>
									<?php endif; ?>
									<?php
									foreach ( $attr_options as $option ) :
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
						<?php endfor; ?>
					</div>
					<?php endif; ?>
				</div>
			</div>
	</div>
</div>
