<?php
/**
 * FBT plus separator between product cards.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;

$revenue_is_first = ! empty( $component_args['is_first'] );
?>
<div class="rev-product-separator" aria-hidden="true">
	<svg class="rev-product-separator-icon" style="<?php echo esc_attr( $revenue_is_first ? 'z-index: 999;' : 'z-index:1;' ); ?>" width="1em" height="1em" viewBox="0 0 28 28" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
		<rect width="28" height="28" rx="14" fill="var(--base-2)" style="filter: brightness(0.8)"></rect>
		<path d="M13 14.5V19.5H14.5V14.5H19.5V13H14.5V8H13V13H8V14.5H13Z" fill="var(--base-3)"></path>
	</svg>
</div>