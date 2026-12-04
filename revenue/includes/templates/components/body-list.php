<?php
/**
 * Shared list body component.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$view_model     = is_array( $component_args['view_model'] ?? null ) ? $component_args['view_model'] : array();
$items          = (array) ( $view_model['items'] ?? array() );
$empty_message  = (string) ( $component_args['empty_message'] ?? __( 'Details will appear here.', 'revenue' ) );
$fallback_label = (string) ( $component_args['fallback_label'] ?? __( 'Item', 'revenue' ) );
$show_image     = ! empty( $component_args['show_image'] );
$show_quantity  = ! empty( $component_args['show_quantity'] );

if ( ! empty( $items ) ) {
	echo '<div class="revx-canonical-template__items">';
	foreach ( $items as $item ) {
		$name = $item['name'] ?? $item['item_name'] ?? '';
		echo '<div class="revx-canonical-template__item">';
		if ( $show_image ) {
			$thumb = (string) ( $item['thumbnail'] ?? $item['imgSrc'] ?? wc_placeholder_img_src() );
			echo '<img class="revx-canonical-template__item-image" src="' . esc_url( $thumb ) . '" alt="' . esc_attr( $name ) . '" />';
		}
		echo '<div class="revx-canonical-template__item-content"><strong>' . esc_html( $name ?: $fallback_label ) . '</strong>';
		if ( $show_quantity ) {
			$quantity = max( 1, (int) ( $item['quantity'] ?? 1 ) );
			/* translators: %d: item quantity */
			echo '<span>' . esc_html( sprintf( __( 'Qty: %d', 'revenue' ), $quantity ) ) . '</span>';
		}
		echo '</div></div>';
	}
	echo '</div>';
} else {
	echo '<p class="revx-canonical-template__message">' . esc_html( $empty_message ) . '</p>';
}
