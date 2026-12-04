<?php
/**
 * Shared message body component.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$message = (string) ( $component_args['message'] ?? '' );
if ( '' === trim( $message ) ) {
	$message = (string) __( 'Details will appear here.', 'revenue' );
}
?>
<p class="revx-canonical-template__message"><?php echo esc_html( $message ); ?></p>
