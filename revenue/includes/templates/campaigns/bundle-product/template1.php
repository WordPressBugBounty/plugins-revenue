<?php
/**
 * Wow Bundle storefront contents block.
 *
 * Rendered on the linked `wow_bundle` product's page by `Wow_Bundle_Frontend`, above the
 * add-to-cart form. Renders only the constituent list: image, title and price are the linked
 * product's own (see Bundle_Product_Template_Data).
 *
 * @package Revenue
 *
 * @var array $view_model Built by \Revenue\Includes\Templates\Template_Data\Bundle_Product_Template_Data.
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

use Revenue\Includes\Templates\Template_Engine;

$view_model = is_array( $view_model ?? null ) ? $view_model : array();

$items = array_values( (array) ( $view_model['items'] ?? array() ) );

$extras_html = Template_Engine::render_component(
	'bundle-product-extras',
	array(
		'view_model' => $view_model,
		'campaign'   => $campaign ?? array(),
	)
);

if ( empty( $items ) && '' === $extras_html ) {
	return;
}

$text = is_array( $view_model['text_settings'] ?? null ) ? $view_model['text_settings'] : array();

$settings           = is_array( $view_model['campaign_settings'] ?? null ) ? $view_model['campaign_settings'] : array();
$countdown_settings = is_array( $view_model['countdown_settings'] ?? null ) ? $view_model['countdown_settings'] : array();

$heading    = (string) ( $text['heading'] ?? '' );
$subheading = (string) ( $text['subheading'] ?? '' );

$style_string = Template_Engine::get_custom_design_styles( $view_model );
$pricing      = is_array( $view_model['pricing'] ?? null ) ? $view_model['pricing'] : array();
$badge_html   = empty( $view_model['save_badge']['enabled'] )
	? ''
	: Template_Engine::render_component(
		'price-save-badge',
		array(
			'badge'      => $view_model['save_badge'],
			'view_model' => $view_model,
		),
		'bundle-product'
	);
?>
<?php
// Two elements, like an overlay campaign: `campaign-shared` declares tokens on the wrapper and
// container, but its `@container` rules only match descendants, never the container itself. One
// div would leave the tokens at their widest values (thumbnails at `width: 16vw`, no `--image-max`).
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
			data-revx-role="bundle-product-root"
			data-campaign-type="bundle_product"
			data-campaign-id="<?php echo esc_attr( (string) (int) ( $view_model['campaign_id'] ?? 0 ) ); ?>"
			data-product-id="<?php echo esc_attr( (string) (int) ( $view_model['product_id'] ?? 0 ) ); ?>"
			data-base-regular="<?php echo esc_attr( (string) (float) ( $pricing['display_regular'] ?? 0 ) ); ?>"
			data-base-offered="<?php echo esc_attr( (string) (float) ( $pricing['display_offered'] ?? 0 ) ); ?>">

			<?php if ( '' !== $badge_html ) : ?>
				<div class="rev-campaign-wrapper rev-bundle-product-save-badge"
					data-revx-role="bundle-product-save-badge"
					<?php echo '' !== $style_string ? ' style="' . esc_attr( $style_string . ';display:none;' ) . '"' : ' style="display:none;"'; ?>>
					<?php echo wp_kses( $badge_html, \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() ); ?>
				</div>
			<?php endif; ?>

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

			<?php if ( ! empty( $items ) ) : ?>
				<div class="rev-product-wrapper">
					<?php foreach ( $items as $index => $item ) : ?>
						<?php if ( $index > 0 ) : ?>
						<div class="rev-product-separator" data-revx-role="bundle-item-separator" aria-hidden="true">
							<svg class="rev-product-separator-icon" width="1em" height="1em" viewBox="0 0 28 28" fill="none"
								xmlns="http://www.w3.org/2000/svg">
								<rect width="28" height="28" rx="14" fill="var(--base-2)" style="filter: brightness(0.8)"></rect>
								<path d="M13 14.5V19.5H14.5V14.5H19.5V13H14.5V8H13V13H8V14.5H13Z" fill="var(--base-3)"></path>
							</svg>
						</div>
						<?php endif; ?>
						<?php
						Template_Engine::display_component(
							'item-row',
							array(
								'namespace'  => 'bp',
								'item'       => $item,
								'scope'      => 'item',
								'row_index'  => $index,
								'campaign'   => $campaign ?? array(),
								'view_model' => $view_model,
							)
						);

						?>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php echo wp_kses( $extras_html, \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() ); ?>

		</div>
	</div>
</div>
