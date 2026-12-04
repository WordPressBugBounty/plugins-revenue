<?php
/**
 * Bundle Discount inpage Template
 *
 * @package    Revenue
 * @subpackage Templates
 * @version    1.0.0
 */

namespace Revenue;

use Revenue\Services\Revenue_Product_Context;



// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template file: variables are scoped to include context, not true globals.
defined( 'ABSPATH' ) || exit;

$product = Revenue_Product_Context::get_product_context();
if ( ! $product ) {
	return;
}

// Fetch required data.
$display_type           = revenue()->get_placement_settings( $campaign['id'], $placement, 'display_style' ) ?? 'inpage';
$view_mode              = revenue()->get_placement_settings( $campaign['id'], $placement, 'builder_view' ) ?? 'list';
$template_data          = revenue()->get_campaign_meta( $campaign['id'], 'builder', true );
$offers                 = revenue()->get_campaign_meta( $campaign['id'], 'offers', true );
$placement_settings     = revenue()->get_placement_settings( $campaign['id'] );
$display_style          = isset( $placement_settings['display_style'] ) ? $placement_settings['display_style'] : 'inpage';
$slider_columns         = wp_json_encode( Revenue_Template_Utils::get_slider_data( $template_data ), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP );
$products_wrapper_class = 'revx-slider-wrapper';


$revenue_bundle_discount_template_buffer_level = ob_get_level();
ob_start();
try {
	Revenue_Template_Utils::render_products_wrapper(
	$campaign,
	$placement,
	true,
	'bundleFooterPrice',
	'wrapper',
	$product
	);

	if ( ob_get_level() <= $revenue_bundle_discount_template_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
		throw new \RuntimeException( 'Could not close the campaign output buffer.' );
	}
	$output = ob_get_clean();
} finally {
	while ( ob_get_level() > $revenue_bundle_discount_template_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
		ob_end_clean();
	}
}
switch ( $display_style ) {
	case 'inpage':
		Revenue_Template_Utils::inpage_container( $campaign, $output );
		break;
	case 'popup':
		Revenue_Template_Utils::popup_container( $campaign, $output );
		break;
	case 'floating':
		Revenue_Template_Utils::floating_container( $campaign, $output );
		break;
}
