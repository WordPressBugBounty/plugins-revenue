<?php
/**
 * Volume tier price display (storefront).
 *
 * @package Revenue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$display_offered = (float) ( $display_offered ?? 0 );
$display_regular = (float) ( $display_regular ?? 0 );
$show_per_unit   = ! empty( $show_per_unit );
$price_suffix    = (string) ( $price_suffix ?? '' );
?>
<div class="rev-volume-tier-price" data-revx-role="volume-tier-price">
	<?php if ( $display_regular > 0 || $display_offered > 0 ) : ?>
		<div class="rev-volume-tier-price-new" data-revx-role="volume-tier-price-offered">
			<?php echo wp_kses_post( \Revenue\Includes\Utils\Campaign_Pricing_Util::format_discounted_price_html( $display_offered, $display_regular ) ); ?>
			<?php if ( $show_per_unit && '' !== $price_suffix ) : ?>
				<span class="rev-volume-tier-price-suffix" data-revx-role="volume-tier-price-suffix"><?php echo esc_html( $price_suffix ); ?></span>
			<?php endif; ?>
		</div>
	<?php endif; ?>
	<?php if ( $display_regular > $display_offered ) : ?>
		<div class="rev-volume-tier-price-old" data-revx-role="volume-tier-price-regular">
			<?php echo wp_kses_post( wc_price( $display_regular ) ); ?>
			<?php if ( $show_per_unit && '' !== $price_suffix ) : ?>
				<span class="rev-volume-tier-price-suffix" data-revx-role="volume-tier-price-suffix"><?php echo esc_html( $price_suffix ); ?></span>
			<?php endif; ?>
		</div>
	<?php endif; ?>
</div>
