<?php
/**
 * Volume discount tier card (storefront).
 *
 * @package Revenue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$tier                      = is_array( $tier ?? null ) ? $tier : array();
$index                     = (int) ( $index ?? 0 );
$campaign_id               = (int) ( $campaign_id ?? 0 );
$is_checked                = ! empty( $is_checked );
$is_variable_product       = ! empty( $is_variable_product );
$product_image_src         = (string) ( $product_image_src ?? '' );
$free_shipping_badge_label = (string) ( $free_shipping_badge_label ?? __( 'Free Shipping', 'revenue' ) );
$ribbon_label              = (string) ( $tier['ribbon_label'] ?? '' );
$is_popular                = '' !== $ribbon_label; // Ribbon present, not a popularity signal.
$buy_qty_label             = (string) ( $tier['buy_qty_label'] ?? '' );
$title_template            = (string) ( $tier['title_template'] ?? '' );
$title_qty_label           = (string) ( $tier['title_qty_label'] ?? '' );
$subtitle                  = (string) ( $tier['subtitle'] ?? '' );
$save_label                = (string) ( $tier['save_label'] ?? '' );
$show_price_per_product    = ! empty( $show_price_per_product );
$min_quantity              = max( 1, (int) ( $tier['min_quantity'] ?? 1 ) );
$max_quantity              = max( $min_quantity, (int) ( $tier['max_quantity'] ?? $min_quantity ) );
$gift_timer_minutes        = (int) ( $gift_timer_minutes ?? 0 );
$display_offered           = (float) ( $tier['display_offered'] ?? $tier['line_offered'] ?? 0 );
$display_regular           = (float) ( $tier['display_regular'] ?? $tier['line_regular'] ?? 0 );
$show_per_unit             = ! empty( $tier['show_per_unit'] ) || $show_price_per_product;
$price_suffix              = (string) (
	$text_settings['price_per_product_suffix'] ?? __( '/each', 'revenue' )
);
$discount_type             = sanitize_key( (string) ( $tier['discount_type'] ?? 'percentage' ) );
$discount_value            = (float) ( $tier['discount_value'] ?? 0 );
$display_discount_value    = (float) ( $tier['display_discount_value'] ?? $discount_value );
$base_price                = (float) ( $tier['base_price'] ?? 0 );
$show_qty_selector         = ! empty( $tier['show_qty_selector'] );
$can_buy_extra_items       = ! empty( $tier['can_buy_extra_items'] );
$qty_selector_max          = '' === ( $tier['qty_selector_max'] ?? null )
	? ''
	: max( $max_quantity, (int) ( $tier['qty_selector_max'] ?? $max_quantity ) );

$tier_attr_options_json = (string) ( $tier['tier_attr_options_json'] ?? '{}' );
$tier_custom_image_src  = (string) ( $tier['image_src'] ?? '' );
$tier_image_src         = '' !== $tier_custom_image_src ? $tier_custom_image_src : $product_image_src;
$show_thumb             = ! empty( $tier['is_display_image'] ) && '' !== $tier_image_src;
$is_buy_x_get_y         = ! empty( $tier['is_buy_x_get_y'] );
$radio_id               = 'rev-volume-tier-radio-' . wp_generate_uuid4();

$tier_classes = array_filter(
	array(
		'rev-volume-tier-container',
		$is_checked ? 'is-selected' : '',
	)
);
?>
<div class="<?php echo esc_attr( implode( ' ', $tier_classes ) ); ?>" data-revx-role="volume-tier"<?php if ( $is_checked ) : ?> data-rev-state="selected"<?php endif; ?>
	data-tier-index="<?php echo esc_attr( (string) $index ); ?>"
	data-quantity-min="<?php echo esc_attr( (string) $min_quantity ); ?>"
	data-quantity-max="<?php echo esc_attr( (string) $qty_selector_max ); ?>"
	data-allow-extra-qty="<?php echo esc_attr( $can_buy_extra_items ? '1' : '0' ); ?>"
	data-tier-qty="<?php echo esc_attr( (string) max( 1, (int) ( $tier['tier_quantity'] ?? $min_quantity ) ) ); ?>"
	data-unit-price="<?php echo esc_attr( (string) $base_price ); ?>"
	data-discount-type="<?php echo esc_attr( $discount_type ); ?>"
	data-discount-value="<?php echo esc_attr( (string) $discount_value ); ?>"
	data-display-discount-value="<?php echo esc_attr( (string) $display_discount_value ); ?>"
	data-show-price-per-product="<?php echo esc_attr( $show_price_per_product ? '1' : '0' ); ?>"
	data-price-per-product-suffix="<?php echo esc_attr( $price_suffix ); ?>"
	data-variation-attributes="<?php echo esc_attr( $tier_attr_options_json ); ?>"
	data-is-buy-x-get-y="<?php echo esc_attr( $is_buy_x_get_y ? '1' : '0' ); ?>"
	data-buy-x-qty="<?php echo esc_attr( (string) ( $tier['buy_x_qty'] ?? 1 ) ); ?>"
	data-get-y-qty="<?php echo esc_attr( (string) ( $tier['get_y_qty'] ?? 0 ) ); ?>"
	data-title-template="<?php echo esc_attr( $title_template ); ?>"
	data-title-qty-label="<?php echo esc_attr( $title_qty_label ); ?>">
	<?php if ( $is_popular ) : ?>
		<?php \Revenue\Includes\Templates\Template_Engine::display_slot( 'volume_tier_ribbon', array( 'label' => $ribbon_label ) ); ?>
	<?php endif; ?>

	<label class="rev-volume-tier-header" for="<?php echo esc_attr( $radio_id ); ?>"
		aria-label="<?php echo esc_attr( $buy_qty_label ); ?>">
		<div class="rev-volume-tier-header-content">
			<input id="<?php echo esc_attr( $radio_id ); ?>" type="radio"
				name="revx-volume-tier-<?php echo esc_attr( (string) $campaign_id ); ?>" class="rev-volume-tier-radio"
				data-revx-role="volume-tier-radio" <?php checked( $is_checked ); ?> />
			<?php if ( $show_thumb ) : ?>
				<?php \Revenue\Includes\Templates\Template_Engine::display_slot( 'volume_tier_thumb', array( 'src' => $tier_image_src ) ); ?>
			<?php endif; ?>
			<div class="rev-volume-tier-heading">
				<div class="rev-volume-tier-title" data-revx-role="volume-tier-title"><?php echo esc_html( $buy_qty_label ); ?></div>
				<?php if ( '' !== $subtitle ) : ?>
				<div class="rev-volume-tier-subtitle"><?php echo esc_html( $subtitle ); ?></div>
				<?php endif; ?>
			</div>
			<?php
			if ( $show_qty_selector ) {

				\Revenue\Includes\Templates\Template_Engine::display_slot(
					'quantity_selector',
					array(
						'args' => array(
							'name'        => 'volume-tier-quantity',
							'value'       => $min_quantity,
							'min'         => $min_quantity,
							'max'         => $qty_selector_max,
							'role_prefix' => 'volume-tier',
							'input_id'    => 'volume-tier-qty-' . $campaign_id . '-' . $index,
						),
					)
				);

			}
			?>
			<div class="rev-badge-container" data-revx-role="volume-tier-badge-container">
				<?php
				if ( '' !== $save_label ) {

					\Revenue\Includes\Templates\Template_Engine::display_component(
						'save-badge',
						array(
							'text'           => $save_label,
							'size'           => 'min',
							'badge_template' => (string) ( $text_settings['badge_text'] ?? '' ),
						)
					);

				}
				\Revenue\Includes\Templates\Template_Engine::display_component(
					'tier-free-shipping-badge',
					array(
						'tier'  => $tier,
						'label' => $free_shipping_badge_label,
					),
					'volume-discount'
				);



				?>
			</div>
		</div>
		<?php require __DIR__ . '/tier-price.php'; ?>
	</label>

	<?php if ( $is_variable_product ) : ?>
	<div class="rev-volume-tier-variation" data-revx-role="volume-tier-variation-panel"
		<?php if ( ! $is_checked ) : ?> hidden<?php endif; ?>>
		<div data-revx-role="volume-tier-variations"></div>
		<?php
		\Revenue\Includes\Templates\Template_Engine::display_component(
			'tier-reward-variations',
			array(
				'tier'          => $tier,
				'text_settings' => $text_settings,
			),
			'volume-discount'
		);



		?>
	</div>
	<?php endif; ?>

	<?php
	\Revenue\Includes\Templates\Template_Engine::display_component(
		'tier-extras-panel',
		array(
			'tier'               => $tier,
			'index'              => $index,
			'is_checked'         => $is_checked,
			'gift_timer_minutes' => $gift_timer_minutes,
			'text_settings'      => $text_settings,
		),
		'volume-discount'
	);



	?>
</div>
