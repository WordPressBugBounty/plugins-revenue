<?php
/**
 * Frequently bought together template.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

if ( empty( $view_model ) && ! empty( $campaign ) ) {
	$view_model = \Revenue\Includes\Templates\Campaign_Template_Data::build( $campaign );
}

$text_settings      = is_array( $view_model['text_settings'] ?? null ) ? $view_model['text_settings'] : array();
$design_settings    = is_array( $view_model['design_settings'] ?? null ) ? $view_model['design_settings'] : array();
$campaign_settings  = is_array( $view_model['campaign_settings'] ?? null ) ? $view_model['campaign_settings'] : array();
$countdown_settings = is_array( $view_model['countdown_settings'] ?? null ) ? $view_model['countdown_settings'] : array();

$campaign_id    = (int) ( $view_model['campaign_id'] ?? 0 );
$campaign_title = (string) ( $text_settings['title'] ?? '' );
$subtitle       = (string) ( $text_settings['subtitle'] ?? '' );
$products       = array_values( (array) ( $campaign_settings['items'] ?? array() ) );
$template_id    = (string) ( $view_model['template_id'] ?? $design_settings['template_id'] ?? 'classic_fbt' );

$countdown_for_notices = $countdown_settings;
if ( ! empty( $countdown_settings['show_countdown'] ) ) {
	$duration_minutes = (int) ( $countdown_settings['duration_minutes'] ?? 0 );
	if ( $duration_minutes > 0 ) {
		$countdown_for_notices['countdown_seconds'] = $duration_minutes * 60;
	}
}

// Render initial footer totals from the checked product rows.
$footer_selected_count = 0;
$footer_regular_total  = 0.0;
$footer_offered_total  = 0.0;

foreach ( $products as $item ) {
	$is_checked = array_key_exists( 'is_checked', $item )
		? (bool) $item['is_checked']
		: ( array_key_exists( 'preselected', $item ) ? (bool) $item['preselected'] : true );

	if ( ! $is_checked ) {
		continue;
	}

	$item_qty     = max( 1, (int) ( $item['quantity'] ?? 1 ) );
	$item_regular = (float) ( $item['regular_price'] ?? $item['regular'] ?? 0 );
	$item_offered = (float) ( $item['offered_price'] ?? $item['offered'] ?? $item_regular );

	++$footer_selected_count;
	$footer_regular_total += $item_regular * $item_qty;
	$footer_offered_total += $item_offered * $item_qty;
}

$render_data = (array) apply_filters(
	'revenue_fbt_template_render_data',
	array(
		'show'             => ! empty( $products ),
		'classes'          => array( 'rev-campaign-container', 'rev-fbt-list-layout' ),
		'columns'          => max( 1, count( $products ) ),
		'style_size'       => '',
		'attributes'       => array(),
		'notices_settings' => $campaign_settings,
		'part_args'        => array(
			'products'              => $products,
			'view_model'            => $view_model,
			'campaign'              => $campaign ?? null,
			'footer_selected_count' => $footer_selected_count,
			'footer_regular_total'  => $footer_regular_total,
			'footer_offered_total'  => $footer_offered_total,
		),
	),
	$view_model,
	$campaign ?? array()
);

if ( empty( $render_data['show'] ) ) {
	return;
}

$style_string = \Revenue\Includes\Templates\Template_Engine::get_custom_design_styles(
	$view_model,
	(string) $render_data['style_size']
);

$container_style_vars = sprintf(
	'--rev-fbt-columns:%1$dfr;--rev-fbt-product-count:%1$d;',
	(int) $render_data['columns']
);
?>
<div class="<?php echo esc_attr( implode( ' ', $render_data['classes'] ) ); ?>"
	style="<?php echo esc_attr( $style_string ); ?>"
	data-revx-role="fbt-root"
	data-campaign-id="<?php echo esc_attr( (string) $campaign_id ); ?>"
	data-campaign-type="frequently_bought_together"
	data-template-id="<?php echo esc_attr( $template_id ); ?>"
	data-global-discount-type="<?php echo esc_attr( $campaign_settings['global_discount_type'] ?? '' ); ?>"
	data-global-discount-value="<?php echo esc_attr( (string) ( $campaign_settings['global_discount_raw_value'] ?? $campaign_settings['global_discount_value'] ?? 0 ) ); ?>"
	<?php foreach ( $render_data['attributes'] as $attribute_name => $attribute_value ) : ?>
		<?php echo esc_attr( $attribute_name ); ?>="<?php echo esc_attr( (string) $attribute_value ); ?>"
	<?php endforeach; ?>
>
	<?php
	\Revenue\Includes\Templates\Template_Engine::display_component(
		'campaign-header',
		array(
			'title'    => $campaign_title,
			'subtitle' => $subtitle,
		)
	);


	\Revenue\Includes\Templates\Template_Engine::display_component(
		'top-notices',
		array(
			'campaign_settings'  => $render_data['notices_settings'],
			'countdown_settings' => $countdown_for_notices,
			'text_settings'      => $text_settings,
		)
	);

	?>

	<div class="rev-campaign-product-container"
		style="<?php echo esc_attr( $container_style_vars ); ?>"
		data-revx-role="fbt-product-container">
		<?php
		\Revenue\Includes\Templates\Template_Engine::display_part(
			\Revenue\Includes\Extensions\Template_Presets\Presets::layout_part(
				'frequently_bought_together',
				$template_id,
				'frequently-bought-together/list-products'
			),
			$render_data['part_args']
		);

		?>
	</div>
</div>