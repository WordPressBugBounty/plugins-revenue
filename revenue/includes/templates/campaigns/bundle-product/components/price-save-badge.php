<?php
/**
 * Wow Bundle savings pill, rendered inline beside the linked product's own price.
 *
 * A `<span>`, not the shared `save-badge.php` `<div>`: it is appended inside core's
 * `<p class="price">` by `Wow_Bundle_Frontend::price_html_save_badge()`, and a block element would
 * split the line. Same `.rev-price-discount` class. Design tokens are re-emitted on the pill
 * because it sits outside the `.rev-bundle-product-contents` wrapper and can't inherit them.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

use Revenue\Includes\Templates\Template_Engine;

$badge      = is_array( $component_args['badge'] ?? null ) ? $component_args['badge'] : array();
$badge_text = (string) ( $badge['text'] ?? '' );

if ( '' === $badge_text ) {
	return;
}

?>
<span class="rev-price-discount"
	data-revx-role="save-badge"
	data-badge-type="<?php echo esc_attr( (string) ( $badge['type'] ?? '' ) ); ?>"
	data-badge-template="<?php echo esc_attr( (string) ( $badge['text_template'] ?? '' ) ); ?>"><?php echo esc_html( $badge_text ); ?></span>
