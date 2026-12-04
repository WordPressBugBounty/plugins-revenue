<?php
/**
 * Wow Mix Match storefront chooser block.
 *
 * Rendered on the linked `wow_mix_match` product's page by `Wow_Mix_Match_Frontend`, above the
 * add-to-cart form like `bundle-product/template1.php`. Unlike that file it renders inside the
 * form (opened by `render_chooser()`, closed by `render_add_to_cart_button()`): each row's
 * checkbox and quantity input are the selection, so they must be real submittable controls.
 *
 * An empty pool prints nothing; the early return also covers a direct call through
 * `Template_Locator::get_campaign_path()` from another placement.
 *
 * Sections emit the v2 overlay's `.rev-section-*` DOM verbatim, since `_mix-match.scss` already
 * forwards that stylesheet to the storefront. Every section ships open so no-JS shoppers can reach
 * every row; `mix-match-product.js` collapses all but the first.
 *
 * @package Revenue
 *
 * @var array $view_model Built by \Revenue\Includes\Templates\Template_Data\Mix_Match_Product_Template_Data.
 */

use Revenue\Includes\Extensions\Mix_Match_Rules\Rules;
use Revenue\Includes\Templates\Template_Engine;
use Revenue\Includes\Products\Wow_Mix_Match\Wow_Mix_Match_Frontend;
use Revenue\Includes\Utils\Campaign_Pricing_Util;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$view_model = is_array( $view_model ?? null ) ? $view_model : array();

$items    = array_values( (array) ( $view_model['items'] ?? array() ) );
$sections = array_values( (array) ( $view_model['sections'] ?? array() ) );

// Either half can be the pool: `products` and `sections` can each be empty while the other is
// not, so guarding on `items` alone returned early on a valid sectioned campaign.
if ( empty( $items ) && empty( $sections ) ) {
	return;
}

$text          = is_array( $view_model['text_settings'] ?? null ) ? $view_model['text_settings'] : array();
$rule          = is_array( $view_model['quantity_rule'] ?? null ) ? $view_model['quantity_rule'] : array();
$discount_rule = is_array( $view_model['discount_rule'] ?? null ) ? $view_model['discount_rule'] : array();

$settings           = is_array( $view_model['campaign_settings'] ?? null ) ? $view_model['campaign_settings'] : array();
$countdown_settings = is_array( $view_model['countdown_settings'] ?? null ) ? $view_model['countdown_settings'] : array();
$click_action       = (string) ( $settings['product_click_action'] ?? 'go_to_product_page' );

$discount_type         = sanitize_key( (string) ( $settings['discount_type'] ?? 'global' ) );
$has_custom_badge_text = ! empty( $text['badge_text'] );
$badge_text            = $has_custom_badge_text ? (string) $text['badge_text'] : __( 'Save {discount_value}', 'revenue' );

$summary_rule_type = (string) ( $discount_rule['type'] ?? 'single' );
$summary_tier      = (array) ( $discount_rule['tiers'][0] ?? array() );

$is_single_summary_discount = in_array(
	$summary_rule_type,
	array( 'single', 'combined' ),
	true
);

$offer_all = $settings['offer_all'] ?? array();

$offer_type = sanitize_key(
	(string) (
		$is_single_summary_discount
			? ( $summary_tier['discount_type'] ?? 'no_discount' )
			: ( $offer_all['offer_type'] ?? 'no_discount' )
	)
);

$offer_value = (float) (
	$is_single_summary_discount
		? ( $summary_tier['discount_value'] ?? 0 )
		: ( $offer_all['offer_value'] ?? 0 )
);

$is_tiered_rule = Rules::is_tiered_type( $summary_rule_type );

$show_global_badge  = (
	$is_single_summary_discount || 'global' === $discount_type
) && ! $is_tiered_rule
	&& \Revenue\Includes\Utils\Campaign_Pricing_Util::is_discount_active(
		$offer_type,
		$offer_value
	);
$global_badge_label = $show_global_badge
	? \Revenue\Includes\Utils\Campaign_Pricing_Util::format_discount_badge_text(
		$badge_text,
		$offer_type,
		$offer_value,
		'percentage' === $offer_type
			? $offer_value . '%'
			: \Revenue\Includes\Utils\Campaign_Pricing_Util::format_badge_currency_amount( $offer_value ),
		$has_custom_badge_text
	)
	: '';

$heading    = (string) ( $text['heading'] ?? '' );
$subheading = (string) ( $text['subheading'] ?? '' );

if ( '' === $heading ) {
	$heading = __( 'Build your own mix', 'revenue' );
}

$rule_min = max( 1, (int) ( $rule['min'] ?? 1 ) );
$rule_max = max( $rule_min, (int) ( $rule['max'] ?? $rule_min ) );

// `$rule_min` is an eligibility floor, not a ceiling: shoppers may add past it (and past
// `$rule_max`), so the copy only asks for "at least".
$rule_text = sprintf(
	/* translators: %d: minimum item count. */
	_n( 'Choose at least %d item to add to cart.', 'Choose at least %d items to add to cart.', $rule_min, 'revenue' ),
	$rule_min
);

// A section is pure grouping under every rule but one. `per_section` makes each section a threshold
// in its own right; its rule supplies the section row args through the `mix_match_product_section_row` slot.
$rule_type      = (string) ( $discount_rule['type'] ?? 'single' );
$based_on       = (string) ( $discount_rule['based_on'] ?? 'minimum_quantity' );
// `no_discount` has no stage, so `based_on` is whatever the merchant last picked for a rule they
// have since switched away from. Its only threshold is the quantity rule's item count.
$is_no_discount    = 'no_discount' === $rule_type;
$is_amount         = ! $is_no_discount && 'minimum_amount' === $based_on;
$is_range          = ! $is_no_discount && 'quantity_range' === $based_on;
$is_sectioned_pool = ! empty( $sections );
$is_single_list    = ! $is_sectioned_pool;
// A no-discount pool still gates its add-to-cart button on a minimum, so it gets the same header
// the single/combined rules use -- the only place the shopper is told what that minimum is.
$show_combined_header = $is_no_discount || ( $is_sectioned_pool ? 'combined' === $rule_type : 'single' === $rule_type );

$tiers = array_values( (array) ( $discount_rule['tiers'] ?? array() ) );

// Smallest money stage this campaign can qualify on. Only `tiered_*` rules draw a ladder, so
// without this the gate would not know a `single`/`combined` money threshold exists and would
// keep the button locked on a mix the server accepts.
$amount_threshold = 0.0;

if ( $is_amount ) {
	foreach ( $tiers as $tier ) {
		$stage_min = (float) ( $tier['min'] ?? 0 );

		if ( $stage_min > 0 && ( $amount_threshold <= 0 || $stage_min < $amount_threshold ) ) {
			$amount_threshold = $stage_min;
		}
	}
}
$combined_tier = is_array( $tiers[0] ?? null ) ? $tiers[0] : array();

// Item count a rule caps the whole mix at, 0 for none. Only `fixed_quantity` and `quantity_range`
// cap; a ladder stage above the last is still that stage, and `per_section` counts per section.
// `mix-match-product.js` turns this into a hard ceiling.
$quantity_cap = 0;

if ( in_array( $rule_type, array( 'single', 'combined' ), true ) ) {
	if ( 'fixed_quantity' === $based_on ) {
		$quantity_cap = max( 0, (int) ( $combined_tier['min'] ?? 0 ) );
	} elseif ( $is_range ) {
		$quantity_cap = max( 0, (int) ( $combined_tier['max'] ?? 0 ) );
	}
}

$combined_min = $is_amount
	? (float) ( $combined_tier['min'] ?? 0 )
	: (float) $rule_min;

$combined_max = $is_amount
	? max( $combined_min, (float) ( $combined_tier['max'] ?? $combined_min ) )
	: (float) $rule_max;

if ( $combined_max <= 0 ) {
	$combined_max = $combined_min;
}

$combined_ceiling = $is_range ? $combined_max : $combined_min;

$combined_quantity_value = $is_range
	? (
		$is_amount
			? wp_strip_all_tags( wc_price( $combined_min ) ) . '-' . wp_strip_all_tags( wc_price( $combined_max ) )
			: (string) (int) $combined_min . '-' . (string) (int) $combined_max
	)
	: (
		$is_amount
			? wp_strip_all_tags( wc_price( $combined_min ) )
			: (string) (int) $combined_min
	);

$combined_quantity_text = $is_no_discount
	? (string) ( $rule['quantityText'] ?? '' )
	: (string) ( $combined_tier['quantityText'] ?? '' );

if ( $is_no_discount && '' === trim( $combined_quantity_text ) ) {
	$combined_quantity_text = __( 'Buy at least {qty} items to add to cart', 'revenue' );
}

$combined_selection_text = trim( (string) ( $combined_tier['selectionText'] ?? '' ) );
if ( '' === $combined_selection_text ) {
	$combined_selection_text = __( '{selected_qty} added', 'revenue' );
}

if ( '' !== trim( $combined_quantity_text ) ) {
	$combined_header_title = str_replace(
		array( '{qty}', '{discount_value}' ),
		array(
			$combined_quantity_value,
			\Revenue\Includes\Utils\Campaign_Pricing_Util::format_smart_tag_discount(
				(string) ( $combined_tier['discount_type'] ?? '' ),
				(float) ( $combined_tier['discount_value'] ?? 0 )
			),
		),
		$combined_quantity_text
	);
	$combined_header_title = trim( (string) preg_replace( '/\s{2,}/', ' ', $combined_header_title ) );
} elseif ( $is_amount ) {
	$combined_header_title = sprintf(
		/* translators: %s: required amount. */
		__( 'Add %s', 'revenue' ),
		$combined_quantity_value
	);
} else {
	$combined_header_title = sprintf(
		/* translators: %s: required quantity. */
		__( 'Add %s items', 'revenue' ),
		$combined_quantity_value
	);
}

$display_sections = $is_sectioned_pool
	? $sections
	: array(
		array(
			'id'            => 0,
			'title'         => '',
			'subtitle'      => '',
			'image'         => '',
			'products'      => $items,
			'min'           => $rule_min,
			'max'           => $rule_max,
			'selectionText' => $combined_selection_text,
		),
	);

if ( 'combined' === $rule_type || $is_tiered_rule ) {
	foreach ( $display_sections as $section_index => $section ) {
		$display_sections[ $section_index ]['selectionText'] = $combined_selection_text;
	}
}

$style_string = Template_Engine::get_custom_design_styles( $view_model );

\Revenue\Includes\Utils\Campaign_Layout_Styles::enqueue_mix_match();

// Sections are display grouping only; `items` is the full flat pool a selection prices against.
// Each row renders once, with the section id prefixed on its posted key to avoid collisions;
// pricing strips it (Wow_Mix_Match_Frontend::normalize_posted_key()).
?>
<div
	class="rev-campaign-viewport rev-campaign-viewport--custom-product"
	data-revx-role="campaign-viewport"
	data-revenue-runtime="v3"
	data-revenue-surface="product_page"
	data-revenue-position="own_product_page"
>
	<div class="rev-campaign-wrapper"
		<?php echo '' !== $style_string ? ' style="' . esc_attr( $style_string ) . '"' : ''; ?>>
		<div class="rev-campaign-container rev-custom-product-container"
			data-revx-role="mix-match-product-root"
			data-campaign-type="mix_match_product"
			data-campaign-id="<?php echo esc_attr( (string) (int) ( $view_model['campaign_id'] ?? 0 ) ); ?>"
			data-product-id="<?php echo esc_attr( (string) (int) ( $view_model['product_id'] ?? 0 ) ); ?>"
			data-rule-type="<?php echo esc_attr( (string) ( $rule['type'] ?? 'fixed' ) ); ?>"
			data-rule-min="<?php echo esc_attr( (string) $rule_min ); ?>"
			data-rule-max="<?php echo esc_attr( (string) $rule_max ); ?>"
			data-discount-rule-type="<?php echo esc_attr( $rule_type ); ?>"
			data-discount-rule-min="<?php echo esc_attr( (string) ( $summary_tier['min'] ?? 0 ) ); ?>"
			data-discount-based-on="<?php echo esc_attr( $based_on ); ?>"
			data-quantity-cap="<?php echo esc_attr( (string) $quantity_cap ); ?>"
			data-amount-threshold="<?php echo esc_attr( (string) $amount_threshold ); ?>">
			<?php do_action( 'revenue_campaign_before_header', (int) ( $view_model['campaign_id'] ?? 0 ) ); ?>

			<?php
			Template_Engine::display_component(
				'campaign-header',
				array(
					'title'    => $heading,
					'subtitle' => $subheading,
				)
			);


			Template_Engine::display_component(
				'top-notices',
				array(
					'campaign_settings'  => $settings,
					'countdown_settings' => $countdown_settings,
					'text_settings'      => $text,
				)
			);

			?>

			<?php
			// The ladder is the campaign's, not a section's. Only a tiered rule claims this slot.
			Template_Engine::display_slot(
				'mix_match_product_tier_ladder',
				array(
					'rule_id'               => $rule_type,
					'gift_text'             => (string) ( $text['gift_text'] ?? __( 'Gift', 'revenue' ) ),
					'tiers'                 => $tiers,
					'is_amount'             => $is_amount,
					'is_range'              => $is_range,
					'badge_text'            => $badge_text,
					'has_custom_badge_text' => $has_custom_badge_text,
				)
			);

			?>

			<div class="rev-section-scroll-wrapper">
				<div class="
				<?php
				echo esc_attr(
					implode(
						' ',
						array_filter(
							array(
								'rev-section-wrapper',
								$is_single_list ? 'rev-section-wrapper-single-list' : '',
								! $is_single_list && ! $show_combined_header ? 'rev-section-wrapper-separated' : '',
							)
						)
					)
				);
				?>
				">

					<?php if ( $show_combined_header ) : ?>
					<div class="rev-section-header rev-mm-combined-header"
						data-revx-role="mmp-combined-header"
						data-combined-min="<?php echo esc_attr( (string) $combined_min ); ?>"
						data-combined-max="<?php echo esc_attr( (string) $combined_max ); ?>"
						data-combined-ceiling="<?php echo esc_attr( (string) $combined_ceiling ); ?>"
						data-combined-is-amount="<?php echo esc_attr( $is_amount ? '1' : '0' ); ?>"
						data-combined-is-range="<?php echo esc_attr( $is_range ? '1' : '0' ); ?>">

						<div class="rev-section-content-wrapper">
							<div class="rev-section-content">
								<div class="rev-section-rules">
									<div class="rev-mm-combined-title">
										<?php echo esc_html( $combined_header_title ); ?>
									</div>

									<div class="rev-section-rules-title" data-revx-role="mmp-combined-selected-label" style="display: none;">
										<div
											class="rev-selected-label"
											data-revx-role="mmp-combined-count"
											data-added-text="<?php echo esc_attr( $combined_selection_text ); ?>"
										>
											<?php echo esc_html( str_replace( '{selected_qty}', '0', $combined_selection_text ) ); ?>
										</div>
									</div>

									<div class="rev-selected-progress rev-mm-progress" data-revx-role="mmp-combined-progress" style="display: none;">
										<progress class="rev-progress-bar" data-revx-role="mmp-combined-progress-bar" value="0" max="<?php echo esc_attr( (string) $combined_ceiling ); ?>"></progress>

										<div class="rev-progress-node <?php echo esc_attr( $is_amount ? 'rev-progress-capsule ' : '' ); ?>rev-progress-node-max rev-condition-incomplete" data-revx-role="mmp-combined-node-max">
											<?php echo esc_html( $is_amount ? wp_strip_all_tags( wc_price( $combined_ceiling ) ) : (string) (int) $combined_ceiling ); ?>
										</div>

										<?php if ( $is_range ) : ?>
											<div class="rev-progress-node <?php echo esc_attr( $is_amount ? 'rev-progress-capsule ' : '' ); ?>rev-progress-node-min rev-condition-incomplete" data-revx-role="mmp-combined-node-min">
												<?php echo esc_html( $is_amount ? wp_strip_all_tags( wc_price( $combined_min ) ) : (string) (int) $combined_min ); ?>
											</div>
										<?php endif; ?>
									</div>
								</div>
							</div>
						</div>
					</div>
					<?php endif; ?>

					<?php foreach ( $display_sections as $section_index => $section ) : ?>
						<?php
						$section_row_args = array(
							'namespace'         => 'mmp',
							'section'           => $section,
							'section_index'     => $section_index,
							'campaign'          => $campaign ?? array(),
							'view_model'        => $view_model,
							'click_action'      => $click_action,
							'show_progress'     => false,
							'show_rules'        => false,
							'is_amount'         => $is_amount,
							'is_range'          => $is_range,
							'cap_basis'         => '',
							'is_single_list'    => $is_single_list,
							'hide_header'       => $is_single_list,
						);

						// A rule that changes how a section row behaves returns the whole row from this slot.
						$section_row_html = Template_Engine::render_slot(
							'mix_match_product_section_row',
							array(
								'rule_id'           => $rule_type,
								'based_on'          => $based_on,
								'is_sectioned_pool' => $is_sectioned_pool,
								'row_args'          => $section_row_args,
							)
						);
						echo wp_kses(
							'' !== $section_row_html ? $section_row_html : Template_Engine::render_component( 'mix-match-section-row', $section_row_args ),
							\Revenue\Includes\Utils\Campaign_HTML::allowed_tags()
						);
						?>
					<?php endforeach; ?>

				</div>
			</div>

			<?php
			Template_Engine::display_component(
				'mix-match-summary-bar',
				array(
					'namespace'             => 'mmp',
					'show_button'           => false,
					'discount_type'         => $discount_type,
					'offer_type'            => $offer_type,
					'offer_value'           => $offer_value,
					'has_custom_badge_text' => $has_custom_badge_text,
					'badge_text'            => $badge_text,
					'show_global_badge'     => $show_global_badge,
					'gate_global_badge'     => true,
					'global_badge_label'    => $global_badge_label,
				)
			);

			?>

			<?php
			Template_Engine::display_component(
				'mix-match-see-all',
				array(
					'namespace'     => 'mmp',
					'text_settings' => $text,
					'campaign_id'   => (int) ( $view_model['campaign_id'] ?? 0 ),
					'view_type'     => 'inpage',
				)
			);

			?>

		</div>
	</div>
</div>