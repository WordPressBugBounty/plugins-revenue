<?php
/**
 * Shared Mix & Match summary bar.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$namespace = sanitize_key( (string) ( $component_args['namespace'] ?? 'mm' ) );
$namespace = 'mmp' === $namespace ? 'mmp' : 'mm';

$is_mmp      = 'mmp' === $namespace;
$show_button = ! empty( $component_args['show_button'] );

$button_text    = (string) ( $component_args['button_text'] ?? __( 'Add to Cart', 'revenue' ) );
$animation_type = (string) ( $component_args['animation_type'] ?? 'none' );
$loop_delay     = (float) ( $component_args['animation_loop_delay'] ?? 0 );

$discount_type         = sanitize_key( (string) ( $component_args['discount_type'] ?? 'global' ) );
$offer_type            = sanitize_key( (string) ( $component_args['offer_type'] ?? 'no_discount' ) );
$offer_value           = (float) ( $component_args['offer_value'] ?? 0 );
$has_custom_badge_text = ! empty( $component_args['has_custom_badge_text'] );
$badge_text            = (string) ( $component_args['badge_text'] ?? __( 'Save {discount_value}', 'revenue' ) );
$show_global_badge     = ! empty( $component_args['show_global_badge'] );
$global_badge_label    = (string) ( $component_args['global_badge_label'] ?? '' );

// The badge names a saving the mix has not earned yet, so a gated caller prints the label but
// leaves it hidden until the storefront script sees the server price a discount in.
$gate_global_badge = ! empty( $component_args['gate_global_badge'] );
$badge_visible     = $show_global_badge && ! $gate_global_badge;

$summary_role        = $is_mmp ? 'mix-match-summary' : 'mm-summary-bar';
$price_old_role      = $is_mmp ? 'mmp-summary-price-old' : 'mm-total-regular-price';
$price_new_role      = $is_mmp ? 'mmp-summary-price-new' : 'mm-total-price';
$discount_badge_role = $is_mmp ? 'mmp-summary-discount-badge' : 'mm-total-discount-badge';
$empty_role          = $is_mmp ? 'mmp-summary-empty' : 'mm-summary-empty-state';
$filled_role         = $is_mmp ? 'mmp-summary-filled' : 'mm-summary-filled-state';
$avatars_role        = $is_mmp ? 'mmp-summary-avatars' : 'mm-summary-avatars';
$see_all_role        = $is_mmp ? 'mmp-summary-see-all' : 'mm-see-all-btn';
?>
<div class="rev-campaign-footer"
	data-revx-role="<?php echo esc_attr( $summary_role ); ?>"
	data-discount-type="<?php echo esc_attr( $discount_type ); ?>"
	data-global-discount-type="<?php echo esc_attr( $offer_type ); ?>"
	data-global-discount-value="<?php echo esc_attr( (string) $offer_value ); ?>"
	<?php if ( $has_custom_badge_text ) : ?>
		data-badge-text-template="<?php echo esc_attr( $badge_text ); ?>"
	<?php endif; ?>>
	<div class="rev-campaign-price-card">
		<div class="rev-price-wrapper">
			<div class="rev-price-container">
				<div class="rev-price-old" data-revx-role="<?php echo esc_attr( $price_old_role ); ?>" style="display: none;"></div>
				<div class="rev-price-new" data-revx-role="<?php echo esc_attr( $price_new_role ); ?>">
					<?php echo wp_kses_post( wc_price( 0 ) ); ?>
				</div>
			</div>

			<div class="rev-price-discount" data-revx-role="<?php echo esc_attr( $discount_badge_role ); ?>"
				<?php if ( ! $badge_visible ) : ?> style="display: none;"<?php endif; ?>>
				<?php echo esc_html( $show_global_badge ? $global_badge_label : '' ); ?>
			</div>
		</div>

		<div class="rev-selected-products-empty" data-revx-role="<?php echo esc_attr( $empty_role ); ?>">
			<?php esc_html_e( 'No Product Added Yet', 'revenue' ); ?>
		</div>

		<div class="rev-selected-product-container"
			data-revx-role="<?php echo esc_attr( $filled_role ); ?>"
			style="display: none;"
			role="button"
			tabindex="0">
			<div class="rev-selected-products-info" data-revx-role="<?php echo esc_attr( $avatars_role ); ?>"></div>
			<div class="rev-selected-product-view" data-revx-role="<?php echo esc_attr( $see_all_role ); ?>">
				<?php esc_html_e( 'See all', 'revenue' ); ?>
			</div>
		</div>
	</div>

	<?php if ( $show_button ) : ?>
	<button type="button" class="rev-campaign-button"
		data-revx-role="mm-atc-button"
		data-animation-type="<?php echo esc_attr( $animation_type ); ?>"
		data-loop-delay="<?php echo esc_attr( (string) $loop_delay ); ?>"
		disabled>
		<span class="rev-mm-atc-text" data-revx-role="mm-atc-text">
			<?php echo esc_html( $button_text ); ?>
		</span>
	</button>
	<?php endif; ?>
</div>