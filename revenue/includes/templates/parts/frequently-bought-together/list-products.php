<?php
/**
 * Frequently bought together list layout: products and footer.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$products              = $slot_data['products'];
$view_model            = $slot_data['view_model'];
$campaign              = $slot_data['campaign'];
$footer_selected_count = $slot_data['footer_selected_count'];
$footer_regular_total  = $slot_data['footer_regular_total'];
$footer_offered_total  = $slot_data['footer_offered_total'];
?>
<div class="rev-fbt-preview-products">
	<?php if ( ! empty( $products ) ) : ?>
		<div
			class="rev-product-wrapper rev-fbt-main-products"
			data-revx-role="fbt-product-main"
		>
			<?php foreach ( $products as $index => $item ) : ?>
				<?php if ( $index > 0 ) : ?>
					<div
						class="rev-product-separator"
						aria-hidden="true"
					>
						<svg
							class="rev-product-separator-icon"
							width="1em"
							height="1em"
							viewBox="0 0 28 28"
							fill="none"
							xmlns="http://www.w3.org/2000/svg"
							aria-hidden="true"
							focusable="false"
						>
							<rect
								width="28"
								height="28"
								rx="14"
								fill="var(--base-2)"
								style="filter: brightness(0.8)"
							></rect>
							<path
								d="M13 14.5V19.5H14.5V14.5H19.5V13H14.5V8H13V13H8V14.5H13Z"
								fill="var(--base-3)"
							></path>
						</svg>
					</div>
				<?php endif; ?>

				<?php
				\Revenue\Includes\Templates\Template_Engine::display_component(
					'fbt-item-row',
					array(
						'item'       => $item,
						'view_model' => $view_model,
						'campaign'   => $campaign ?? null,
					),
					'frequently-bought-together'
				);

				?>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>

	<?php
	\Revenue\Includes\Templates\Template_Engine::display_component(
		'fbt-list-gifts',
		$slot_data,
		'frequently-bought-together'
	);
	?>
</div>
<?php
\Revenue\Includes\Templates\Template_Engine::display_component(
	'fbt-footer',
	array(
		'view_model'            => $view_model,
		'campaign'              => $campaign ?? null,
		'footer_selected_count' => $footer_selected_count,
		'footer_regular_total'  => $footer_regular_total,
		'footer_offered_total'  => $footer_offered_total,
	),
	'frequently-bought-together'
);

?>