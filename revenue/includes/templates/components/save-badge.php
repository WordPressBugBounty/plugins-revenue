<?php
/**
 * Shared storefront save/savings badge template.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$badge_text = (string) ( $component_args['text'] ?? '' );
if ( empty( $badge_text ) ) {
	return;
}

$badge_template = (string) ( $component_args['badge_template'] ?? '' );
$badge_role     = (string) ( $component_args['role'] ?? 'save-badge' );

?>
<div class="rev-price-discount" data-revx-role="<?php echo esc_attr( $badge_role ); ?>"
<?php
if ( ! empty( $badge_template ) ) :
	?>
	data-badge-template="<?php echo esc_attr( $badge_template ); ?>"<?php endif; ?>>
	<?php echo esc_html( $badge_text ); ?>
</div>
