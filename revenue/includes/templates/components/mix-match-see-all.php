<?php
/**
 * Shared Mix & Match added items modal shell.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$namespace = sanitize_key( (string) ( $component_args['namespace'] ?? 'mm' ) );
$namespace = 'mmp' === $namespace ? 'mmp' : 'mm';

$is_mmp       = 'mmp' === $namespace;
$modal_prefix = $namespace . '-modal';
$tmpl_prefix  = 'tmpl-' . $namespace . '-modal';

$view_type   = (string) ( $component_args['view_type'] ?? 'inpage' );
$campaign_id = (int) ( $component_args['campaign_id'] ?? 0 );
$is_popup    = 'popup' === $view_type;

$modal_role = $is_mmp ? 'mmp-see-all' : 'mm-modal';
$close_role = $is_mmp ? 'mmp-see-all-close' : 'mm-modal-close';
$body_role  = $is_mmp ? 'mmp-see-all-body' : 'mm-modal-selections';

$tmpl_section_role       = $tmpl_prefix . '-section';
$tmpl_section_empty_role = $tmpl_prefix . '-section-empty';
$tmpl_product_row_role   = $tmpl_prefix . '-product-row';
$tmpl_add_more_role      = $tmpl_prefix . '-add-more';

$modal_section_role          = $modal_prefix . '-section';
$modal_section_header_role   = $modal_prefix . '-section-header';
$modal_section_icon_role     = $modal_prefix . '-section-icon';
$modal_sec_title_role        = $modal_prefix . '-sec-title';
$modal_sec_subtitle_role     = $modal_prefix . '-sec-subtitle';
$modal_section_body_role     = $modal_prefix . '-section-body';
$modal_section_products_role = $modal_prefix . '-section-products';

$modal_product_row_role   = $is_mmp ? 'mmp-modal-row' : 'mm-modal-product-row';
$modal_product_img_role   = $modal_prefix . '-product-img';
$modal_qty_badge_role     = $is_mmp ? 'mmp-modal-qty-badge' : 'mm-selected-qty-badge';
$modal_product_title_role = $modal_prefix . '-product-title';
$modal_price_old_role     = $modal_prefix . '-product-price-reg';
$modal_price_new_role     = $modal_prefix . '-product-price';
$modal_price_wrapper_role = $is_mmp ? 'mmp-modal-product-price-wrapper' : '';
$modal_qty_pillbox_role   = $modal_prefix . '-qty-pillbox';
$modal_qty_input_role     = $modal_prefix . '-qty-input';
$modal_minus_role         = $modal_prefix . '-minus';
$modal_plus_role          = $modal_prefix . '-plus';
$modal_remove_role        = $is_mmp ? 'mmp-modal-remove' : 'mm-modal-trash';
$modal_add_more_role      = $modal_prefix . '-add-more';
$modal_variations_role    = $modal_prefix . '-variations';

$campaign_type         = $is_mmp ? 'mix_match_product' : 'mix_match';
$product_details_class = \Revenue\Includes\Templates\Template_Engine::product_details_class( $campaign_type );
?>
<div class="rev-see-all-overlay<?php echo esc_attr( ! $is_popup ? ' rev-campaign-popup-overlay' : '' ); ?>"
	data-revx-role="<?php echo esc_attr( $modal_role ); ?>"
	data-campaign-id="<?php echo esc_attr( (string) $campaign_id ); ?>">
<?php if ( ! $is_popup ) : ?>
	<div class="rev-campaign-wrapper">
		<div class="rev-campaign-popup-container rev-see-all-inpage">
<?php endif; ?>
			<div class="rev-see-all-wrapper">
				<div class="rev-see-all-header">
					<div class="rev-see-all-title">
						<button type="button" class="rev-see-all-back" data-revx-role="<?php echo esc_attr( $close_role ); ?>">
							<svg xmlns="http://www.w3.org/2000/svg" width="1em" height="1em" fill="none" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
								<path fill="currentColor" d="M19.998 11.2h-13.2l3.7-3.7-1-1-5.6 5.5 5.6 5.5 1-1-3.7-3.7h13.2z"></path>
							</svg>
						</button>
						<?php esc_html_e( 'Added Items', 'revenue' ); ?>
					</div>
					<button type="button" class="rev-see-all-close" data-revx-role="<?php echo esc_attr( $close_role ); ?>">
						<svg xmlns="http://www.w3.org/2000/svg" width="1em" height="1em" fill="none" viewBox="0 0 16 16" aria-hidden="true" focusable="false">
							<path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.2" d="m12 4-8 8m0-8 8 8"></path>
						</svg>
					</button>
				</div>

				<div class="rev-see-all-container">
					<div class="rev-see-all-selections" data-revx-role="<?php echo esc_attr( $body_role ); ?>"></div>

					<?php
					\Revenue\Includes\Templates\Template_Engine::display_component(
						'mix-match-see-all-gifts',
						$component_args
					);
					?>
				</div>
			</div>
<?php if ( ! $is_popup ) : ?>
		</div>
	</div>
<?php endif; ?>

	<div hidden class="rev-mm-html-tmpl" data-revx-role="<?php echo esc_attr( $tmpl_section_role ); ?>">
		<div class="rev-section-container rev-section-selected" data-revx-role="<?php echo esc_attr( $modal_section_role ); ?>" data-rev-state="selected" data-section-id="">
			<div class="rev-section-header" data-revx-role="<?php echo esc_attr( $modal_section_header_role ); ?>" role="button" tabindex="0" aria-expanded="true">
				<div class="rev-section-icon" data-revx-role="<?php echo esc_attr( $modal_section_icon_role ); ?>" data-rev-state="section-icon-open">
					<svg width="1em" height="1em" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
						<path d="M15 8.83203L14.1667 7.83203L10 11.6654L5.83333 7.83203L5 8.83203L10 13.332L15 8.83203Z" fill="currentColor"></path>
					</svg>
				</div>
				<div class="rev-section-content">
					<div class="rev-section-heading">
						<div class="rev-section-title" data-revx-role="<?php echo esc_attr( $modal_sec_title_role ); ?>"></div>
						<div class="rev-section-subtitle" data-revx-role="<?php echo esc_attr( $modal_sec_subtitle_role ); ?>"></div>
					</div>
					<?php if ( $is_mmp ) : ?>
						<div class="rev-selected-label" data-revx-role="mmp-modal-sec-selected-label">
							<?php echo esc_html( str_replace( '{selected_qty}', '0', __( '{selected_qty} added', 'revenue' ) ) ); ?>
						</div>
					<?php else : ?>
						<div class="rev-selected-label" data-revx-role="mm-modal-sec-selected-label">
							<?php echo esc_html( str_replace( '{selected_qty}', '0', __( '{selected_qty} added', 'revenue' ) ) ); ?>
						</div>
					<?php endif; ?>
				</div>
			</div>
			<div class="rev-section-body" data-revx-role="<?php echo esc_attr( $modal_section_body_role ); ?>" data-rev-state="section-body-open">
				<div data-revx-role="<?php echo esc_attr( $modal_section_products_role ); ?>"></div>
			</div>
		</div>
	</div>

	<div hidden class="rev-mm-html-tmpl" data-revx-role="<?php echo esc_attr( $tmpl_section_empty_role ); ?>">
		<div class="rev-section-container rev-section-empty" data-revx-role="<?php echo esc_attr( $modal_section_role ); ?>" data-rev-state="empty" data-section-id="">
			<div class="rev-section-header">
				<div class="rev-section-content">
					<div class="rev-section-heading">
						<div class="rev-section-title" data-revx-role="<?php echo esc_attr( $modal_sec_title_role ); ?>"></div>
						<div class="rev-section-subtitle" data-revx-role="<?php echo esc_attr( $modal_sec_subtitle_role ); ?>"></div>
					</div>
				</div>
			</div>
		</div>
	</div>

	<div hidden class="rev-mm-html-tmpl" data-revx-role="<?php echo esc_attr( $tmpl_product_row_role ); ?>">
		<div class="rev-product-container" data-revx-role="<?php echo esc_attr( $modal_product_row_role ); ?>" data-product-id="" data-field-key="">
			<div class="rev-product-card">
				<div class="rev-product-content">
					<div class="rev-product-image-wrapper">
						<img data-revx-role="<?php echo esc_attr( $modal_product_img_role ); ?>" src="" alt="" />
						<div class="rev-product-selected-quantity" data-revx-role="<?php echo esc_attr( $modal_qty_badge_role ); ?>" style="display: none;"></div>
					</div>
					<div class="<?php echo esc_attr( $product_details_class ); ?>">
						<div class="rev-product-title" data-revx-role="<?php echo esc_attr( $modal_product_title_role ); ?>"></div>
						<div class="rev-product-purchase">
							<?php if ( '' !== $modal_price_wrapper_role ) : ?>
								<div class="rev-price-wrapper" data-revx-role="<?php echo esc_attr( $modal_price_wrapper_role ); ?>"></div>
							<?php else : ?>
								<div class="rev-price-wrapper">
									<div class="rev-price-container">
										<span class="rev-price-old" data-revx-role="<?php echo esc_attr( $modal_price_old_role ); ?>" style="display: none;"></span>
										<span class="rev-price-new" data-revx-role="<?php echo esc_attr( $modal_price_new_role ); ?>"></span>
									</div>
								</div>
							<?php endif; ?>

							<div class="rev-product-action">
								<div class="rev-quantity-selector" data-revx-role="<?php echo esc_attr( $modal_qty_pillbox_role ); ?>">
									<button type="button" class="rev-quantity-selector-button" data-revx-role="<?php echo esc_attr( $modal_minus_role ); ?>" data-section-id="" data-product-id="">
										<svg width="20" height="20" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
											<path d="M4.16406 10H15.8307" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
										</svg>
									</button>
									<input type="number" class="rev-quantity-selector-input" data-revx-role="<?php echo esc_attr( $modal_qty_input_role ); ?>" value="<?php echo esc_attr( 'mmp-modal-qty-input' === $modal_qty_input_role ? '1' : '0' ); ?>" min="<?php echo esc_attr( 'mmp-modal-qty-input' === $modal_qty_input_role ? '1' : '0' ); ?>" />
									<button type="button" class="rev-quantity-selector-button" data-revx-role="<?php echo esc_attr( $modal_plus_role ); ?>" data-section-id="" data-product-id="">
										<svg width="1em" height="1em" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
											<path d="M10 4.16602V15.8327" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
											<path d="M4.16406 10H15.8307" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
										</svg>
									</button>
								</div>
								<button type="button" class="rev-product-remove" data-revx-role="<?php echo esc_attr( $modal_remove_role ); ?>" data-section-id="" data-product-id="" title="<?php esc_attr_e( 'Remove', 'revenue' ); ?>">
									<svg width="1em" height="1em" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
										<path fill-rule="evenodd" clip-rule="evenodd" d="M12 5.5C11.5346 5.49986 11.0806 5.64404 10.7006 5.91269C10.3205 6.18133 10.0331 6.56121 9.878 7H14.122C13.9667 6.56129 13.6793 6.18149 13.2993 5.91287C12.9193 5.64425 12.4654 5.50001 12 5.5ZM12 4C11.1356 4.00001 10.2977 4.29859 9.62801 4.84525C8.95836 5.3919 8.49807 6.15306 8.325 7H5V8.5H6.27L7.088 17.497C7.15014 18.1805 7.46559 18.816 7.97239 19.2788C8.47919 19.7415 9.14071 19.9981 9.827 19.998H14.174C14.86 19.9978 15.5211 19.7413 16.0277 19.2788C16.5342 18.8163 16.8496 18.1811 16.912 17.498L17.73 8.5H19V7H15.675C15.5019 6.15306 15.0416 5.3919 14.372 4.84525C13.7023 4.29859 12.8644 4.00001 12 4ZM16.224 8.5H7.776L8.582 17.361C8.6102 17.6717 8.75357 17.9606 8.98394 18.171C9.21431 18.3814 9.51502 18.498 9.827 18.498H14.174C14.486 18.498 14.7867 18.3814 15.0171 18.171C15.2474 17.9606 15.3908 17.6717 15.419 17.361L16.224 8.5Z" fill="currentColor"></path>
									</svg>
								</button>
							</div>
						</div>
						<?php if ( $is_mmp ) : ?>
						<div class="rev-product-variation-wrapper" data-revx-role="<?php echo esc_attr( $modal_variations_role ); ?>" style="display: none;"></div>
						<?php endif; ?>
					</div>
				</div>
			</div>
		</div>
	</div>

	<div hidden class="rev-mm-html-tmpl" data-revx-role="<?php echo esc_attr( $tmpl_add_more_role ); ?>">
		<button type="button" class="rev-see-all-add-cta" data-revx-role="<?php echo esc_attr( $modal_add_more_role ); ?>" data-section-id="">
			<div class="rev-see-all-add-icon">
				<svg width="1em" height="1em" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
					<path d="M10 4.16602V15.8327" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
					<path d="M4.16406 10H15.8307" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
				</svg>
			</div>
			<?php esc_html_e( 'Add Product From List', 'revenue' ); ?>
		</button>
	</div>
</div>