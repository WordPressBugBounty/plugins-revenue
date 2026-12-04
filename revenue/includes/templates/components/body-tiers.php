<?php
/**
 * Shared tiers body component.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$tiers         = (array) ( $component_args['tiers'] ?? array() );
$empty_message = (string) ( $component_args['empty_message'] ?? __( 'Details will appear here.', 'revenue' ) );
$fallback      = (string) ( $component_args['fallback_label'] ?? __( 'Tier', 'revenue' ) );

if ( ! empty( $tiers ) ) {
	echo '<ul class="revx-canonical-template__list">';
	foreach ( $tiers as $tier ) {
		$label = (string) ( $tier['reward_label'] ?? $tier['title'] ?? $fallback );
		echo '<li>' . esc_html( $label ) . '</li>';
	}
	echo '</ul>';
} else {
	echo '<p class="revx-canonical-template__message">' . esc_html( $empty_message ) . '</p>';
}
