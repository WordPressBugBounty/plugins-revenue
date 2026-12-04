<?php

/**
 * Shared campaign header.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$title    = (string) ( $component_args['title'] ?? '' );
$subtitle = (string) ( $component_args['subtitle'] ?? '' );

if ( '' === $title && '' === $subtitle ) {
	return;
}
?>
<div class="rev-campaign-header">
	<?php if ( '' !== $title ) : ?>
	<div class="rev-campaign-title"><?php echo esc_html( $title ); ?></div>
	<?php endif; ?>
	<?php if ( '' !== $subtitle ) : ?>
	<div class="rev-campaign-subtitle"><?php echo esc_html( $subtitle ); ?></div>
	<?php endif; ?>
</div>