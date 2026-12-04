<?php

/**
 * Buy X Get Y template.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$text_settings      = is_array( $view_model['text_settings'] ?? null ) ? $view_model['text_settings'] : array();
$campaign_settings  = is_array( $view_model['campaign_settings'] ?? null ) ? $view_model['campaign_settings'] : array();
$countdown_settings = is_array( $view_model['countdown_settings'] ?? null ) ? $view_model['countdown_settings'] : array();
$pricing_settings   = is_array( $view_model['pricing_settings'] ?? null ) ? $view_model['pricing_settings'] : array();
$display_settings   = is_array( $view_model['display_settings'] ?? null ) ? $view_model['display_settings'] : array();
$design_settings    = is_array( $view_model['design_settings'] ?? null ) ? $view_model['design_settings'] : array();

$campaign_id          = (int) ( $view_model['campaign_id'] ?? 0 );
$title                = (string) ( $text_settings['title'] ?? '' );
$subtitle             = (string) ( $text_settings['subtitle'] ?? '' );
$button_text          = (string) ( $text_settings['button_text'] ?? '' );
$offer_products       = array_values( (array) ( $campaign_settings['offer_products'] ?? array() ) );
$is_combined_mode     = \Revenue\Includes\Extensions\Pricing\Per_Product_Discount::is_global( $campaign_settings['offer_on'] ?? '', 'buy_x_get_y' );
$show_ribbon          = ! empty( $display_settings['show_get_ribbon'] );
$get_header_label     = (string) ( $display_settings['get_header_label'] ?? '' );
$y_product_optional   = ! empty( $campaign_settings['y_product_optional'] );
$minimum_x_quantity   = max( 1, (int) ( $campaign_settings['minimum_x_quantity'] ?? 1 ) );
$repeat_y_for_every_x = ! isset( $campaign_settings['repeat_y_for_every_x'] )
	|| ! empty( $campaign_settings['repeat_y_for_every_x'] );

$is_native        = (bool) ( $view_model['is_native'] ?? true );
$trigger_products = array_values( (array) ( $campaign_settings['trigger_products'] ?? array() ) );

// Only the non-native (legacy) layout renders this ribbon, and the builder no longer exposes the field. See docs/campaigns/buy-x-get-y/README.md.
$buy_badge_template = trim( (string) ( $text_settings['buy_badge_text'] ?? '' ) );
if ( '' === $buy_badge_template ) {
	$buy_badge_template = __( 'Buy {qty}', 'revenue' );
}
$buy_quantity = 0;
foreach ( $trigger_products as $product ) {
	$buy_quantity += max( 1, (int) ( $product['quantity'] ?? 1 ) );
}
$buy_ribbon_label = str_replace( '{qty}', (string) $buy_quantity, $buy_badge_template );

$template_id = (string) ( $view_model['template_id'] ?? $design_settings['template_id'] ?? 'bxgy_list_layout' );

$layout = (array) apply_filters(
	'revenue_bxgy_template_layout',
	array(
		'is_grid' => false,
		'class'   => 'rev-bxgy-list-layout',
	),
	$template_id
);

$is_grid = ! empty( $layout['is_grid'] );

$container_classes = array(
	'rev-campaign-container',
	'rev-bxgy-template',
	(string) ( $layout['class'] ?? 'rev-bxgy-list-layout' ),
);

if ( empty( $trigger_products ) && empty( $offer_products ) ) {
	return;
}

$main_product_id = (int) ( $view_model['product_id'] ?? 0 );
$main_product    = $main_product_id
	? wc_get_product( $main_product_id )
	: null;

$main_price = $main_product
	? (float) wc_get_price_to_display( $main_product )
	: 0.0;
?>

<div class="<?php echo esc_attr( implode( ' ', $container_classes ) ); ?>" data-revx-role="bxgy-root"
	data-campaign-id="<?php echo esc_attr( (string) $campaign_id ); ?>"
	data-campaign-type="buy_x_get_y"
	data-native="<?php echo esc_attr( $is_native ? 'yes' : 'no' ); ?>"
	data-y-product-optional="<?php echo esc_attr( $y_product_optional ? 'yes' : 'no' ); ?>"
	data-minimum-x-quantity="<?php echo esc_attr( (string) $minimum_x_quantity ); ?>"
	data-repeat-y-for-every-x="<?php echo esc_attr( $repeat_y_for_every_x ? 'yes' : 'no' ); ?>"
	data-template-id="<?php echo esc_attr( $template_id ); ?>"
	data-product-id="<?php echo esc_attr( (string) $main_product_id ); ?>"
	data-main-price="<?php echo esc_attr( (string) $main_price ); ?>"
	data-button-text="<?php echo esc_attr( $button_text ); ?>">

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

	<div class="rev-campaign-product-container">

		<?php if ( ! $is_native && ! empty( $trigger_products ) ) : ?>
		<div class="rev-product-wrapper" data-revx-role="bxgy-buy-items">
			<?php if ( '' !== $buy_ribbon_label ) : ?>
			<div class="rev-bxgy-ribbon" data-revx-role="bxgy-buy-ribbon" aria-hidden="true">
				<?php echo esc_html( $buy_ribbon_label ); ?>
			</div>
			<?php endif; ?>

			<?php foreach ( $trigger_products as $index => $product ) : ?>

				<?php

					\Revenue\Includes\Templates\Template_Engine::display_component(
						'item-card',
						array(
							'product'           => $product,
							'is_x_product'      => true,
							'show_ribbon'       => false,
							'show_line_badge'   => false,
							'is_grid'           => $is_grid,
							'campaign_settings' => $campaign_settings,
						),
						'buy-x-get-y'
					);

				?>

				<?php if ( $index < count( $trigger_products ) - 1 ) : ?>
			<div class="rev-product-separator" data-revx-role="bxgy-item-separator" aria-hidden="true">
			</div>
			<?php endif; ?>

			<?php endforeach; ?>
		</div>
		<?php endif; ?>

		<?php if ( ! $is_native && ! empty( $trigger_products ) && ! empty( $offer_products ) ) : ?>
		<div class="rev-product-separator rev-bxgy-plus-separator" aria-hidden="true">
			<svg width="1em" height="1em" viewBox="0 0 18 18" fill="none" xmlns="http://www.w3.org/2000/svg">
				<rect width="17.46" height="17.46" rx="8.73" fill="var(--base-2)"/>
				<path d="M11.459 9.63828L9.21586 11.8814V3.87891H8.30648V11.8814L6.00273 9.63828L5.39648 10.2445L8.73086 13.6395L12.0652 10.2445L11.459 9.63828Z" fill="var(--base-3)"/>
			</svg>
		</div>
		<?php endif; ?>

		<?php if ( ! empty( $offer_products ) ) : ?>

			<?php if ( $is_combined_mode ) : ?>

				<?php

				\Revenue\Includes\Templates\Template_Engine::display_component(
					'get-combined-group',
					array(
						'offer_products'    => $offer_products,
						'get_header_label'  => $get_header_label,
						'is_grid'           => $is_grid,
						'campaign_settings' => $campaign_settings,
					),
					'buy-x-get-y'
				);

				?>

		<?php else : ?>

		<div class="rev-bxgy-get-products">
			<div class="rev-bxgy-get-standalone" data-revx-role="bxgy-get-standalone">
				<?php foreach ( $offer_products as $product ) : ?>
					<div class="rev-product-extra" data-revx-role="bxgy-get-item">

						<?php
						$discount_label = (string) ( $product['discount_label'] ?? '' );
						$discount_type  = sanitize_key( (string) ( $product['discount_type'] ?? 'percentage' ) );
						$label_template = (string) ( $product['badge_text_template'] ?? __( '{discount_value} OFF', 'revenue' ) );
						$ribbon_html    = $show_ribbon ? \Revenue\Includes\Templates\Template_Engine::render_slot(
							'bxgy_item_ribbon',
							array(
								'discount_type'  => $discount_type,
								'discount_label' => $discount_label,
								'label_template' => $product['badge_text_template'] ?? null,
							)
						) : '';
						$render_ribbon  = $show_ribbon && '' !== $discount_label;
						?>

						<?php if ( '' !== $ribbon_html ) : ?>
							<?php
							echo wp_kses( $ribbon_html, \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() );
							?>
						<?php elseif ( $render_ribbon ) : ?>
						<div class="rev-bxgy-ribbon" data-revx-role="bxgy-item-ribbon"
							data-discount-type="<?php echo esc_attr( $discount_type ); ?>"
							data-label-template="<?php echo esc_attr( $label_template ); ?>"
							<?php if ( '' === $discount_label ) : ?> style="display:none"<?php endif; ?>
							aria-hidden="true">
							<?php echo esc_html( $discount_label ); ?>
						</div>
						<?php endif; ?>

						<?php

						\Revenue\Includes\Templates\Template_Engine::display_component(
							'item-card',
							array(
								'product'                => $product,
								'is_x_product'           => false,
								'show_line_badge'        => false,
								'show_optional_checkbox' => $y_product_optional,
								'is_grid'                => $is_grid,
								'campaign_settings'      => $campaign_settings,
							),
							'buy-x-get-y'
						);

						?>
					</div>

				<?php endforeach; ?>

			</div>
		</div>

		<?php endif; ?>

		<?php endif; ?>

	</div>

	<div class="rev-campaign-footer">

		<?php

		\Revenue\Includes\Templates\Template_Engine::display_component(
			'summary-row',
			array(
				'footer_regular' => (float) ( $pricing_settings['footer_regular'] ?? 0 ),
				'footer_offered' => (float) ( $pricing_settings['footer_offered'] ?? 0 ),
				'text_settings'  => $text_settings,
				'view_model'     => $view_model,
			),
			'buy-x-get-y'
		);

		?>

		<?php if ( ! $is_native ) : ?>
			<?php

			\Revenue\Includes\Templates\Template_Engine::display_component(
				'cta-button',
				array(
					'campaign_id' => $campaign_id,
					'button_text' => $button_text,
					'view_model'  => $view_model,
				),
				'buy-x-get-y'
			);

			?>
		<?php endif; ?>

	</div>

</div>
