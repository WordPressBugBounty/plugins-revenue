<?php
/**
 * Ordinary Mix & Match product-list row.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$namespace = sanitize_key( (string) ( $component_args['namespace'] ?? 'mm' ) );
$namespace = 'mmp' === $namespace ? 'mmp' : 'mm';

$is_mmp        = 'mmp' === $namespace;
$section       = is_array( $component_args['section'] ?? null ) ? $component_args['section'] : array();
$section_index = (int) ( $component_args['section_index'] ?? 0 );

if ( empty( $section ) ) {
	return;
}

$section_products = array_values( (array) ( $section['products'] ?? array() ) );

if ( empty( $section_products ) ) {
	return;
}

$campaign       = is_array( $component_args['campaign'] ?? null ) ? $component_args['campaign'] : array();
$view_model     = is_array( $component_args['view_model'] ?? null ) ? $component_args['view_model'] : array();
$click_action   = (string) ( $component_args['click_action'] ?? 'go_to_product_page' );
$is_single_list = ! empty( $component_args['is_single_list'] );
$is_range       = ! empty( $component_args['is_range'] );
$section_id     = (int) ( $section['id'] ?? ( $section_index + 1 ) );

$title = (string) ( $section['sectionTitle'] ?? '' );
if ( '' === trim( $title ) ) {
	$title = (string) ( $section['title'] ?? '' );
}
if ( '' === trim( $title ) && $is_mmp ) {
	$title = sprintf(
		/* translators: %d: section number. */
		__( 'Section %d', 'revenue' ),
		$section_index + 1
	);
}

$subtitle = (string) ( $section['sectionSubtitle'] ?? '' );
if ( '' === trim( $subtitle ) ) {
	$subtitle = (string) ( $section['subtitle'] ?? $section['description'] ?? '' );
}

$qty_type = (string) ( $section['quantityType'] ?? 'fixed' );
$qty_min  = max( 0, (int) ( $section['quantityMin'] ?? $section['min'] ?? 0 ) );
$qty_max  = max( $qty_min, (int) ( $section['quantityMax'] ?? $section['max'] ?? $qty_min ) );

if ( $qty_max <= 0 ) {
	$qty_max = count( $section_products );
}

$has_range = $is_mmp
	? $is_range && $qty_max > $qty_min
	: 'range' === $qty_type && $qty_max > $qty_min;

$ceiling = $is_mmp ? ( $has_range ? $qty_max : $qty_min ) : $qty_max;

if ( $ceiling <= 0 ) {
	$ceiling = $qty_max;
}

$added_text = trim( (string) ( $section['selectionText'] ?? '' ) );
if ( '' === $added_text ) {
	$added_text = __( '{selected_qty} added', 'revenue' );
}

$section_role = $is_mmp ? 'mmp-section' : 'mm-section';
$body_role    = $is_mmp ? 'mmp-section-body' : 'mm-section-body';
$body_id      = 'rev-' . $namespace . '-section-body-' . wp_generate_uuid4();
?>
<div class="rev-section-container"
	data-revx-role="<?php echo esc_attr( $section_role ); ?>"
	data-added-text="<?php echo esc_attr( $added_text ); ?>"
	<?php if ( $is_mmp ) : ?>
		data-section-title="<?php echo esc_attr( $is_single_list ? '' : $title ); ?>"
		data-section-subtitle="<?php echo esc_attr( $subtitle ); ?>"
	<?php endif; ?>
	<?php if ( $is_single_list ) : ?> data-rev-state="expanded"<?php endif; ?>
	data-section-id="<?php echo esc_attr( (string) $section_id ); ?>"
	<?php if ( $is_mmp ) : ?>
		data-section-min="<?php echo esc_attr( (string) $qty_min ); ?>"
		data-section-max="<?php echo esc_attr( (string) $qty_max ); ?>"
		data-section-ceiling="<?php echo esc_attr( (string) $ceiling ); ?>"
		data-section-cap="0"
		data-section-count="<?php echo esc_attr( (string) count( $section_products ) ); ?>"
	<?php else : ?>
		data-qty-type="<?php echo esc_attr( $qty_type ); ?>"
		data-qty-min="<?php echo esc_attr( (string) $qty_min ); ?>"
		data-qty-max="<?php echo esc_attr( (string) $qty_max ); ?>"
	<?php endif; ?>
>
	<div class="rev-section-body"
		data-revx-role="<?php echo esc_attr( $body_role ); ?>"
		<?php if ( $is_single_list ) : ?> data-rev-state="section-body-open"<?php endif; ?>
		<?php if ( $is_mmp ) : ?>
			id="<?php echo esc_attr( $body_id ); ?>"
		<?php endif; ?>
	>
		<div class="rev-section-product-list"
			data-revx-role="mm-section-product-list"
			data-visible-products="3">
			<?php foreach ( $section_products as $index => $item ) : ?>
				<?php if ( $index > 0 ) : ?>
					<div class="rev-product-separator" aria-hidden="true"></div>
				<?php endif; ?>

				<?php
				$field_key = '';

				if ( $is_mmp ) {
					$field_key = \Revenue\Includes\Products\Wow_Mix_Match\Wow_Mix_Match_Frontend::item_key( $item );

					if ( ! $is_single_list ) {
						$field_key = 's' . $section_id . '-' . $field_key;
					}
				}

				\Revenue\Includes\Templates\Template_Engine::display_component(
					'mix-match-product-row',
					array(
						'namespace'    => $namespace,
						'item'         => $item,
						'campaign'     => $campaign,
						'view_model'   => $view_model,
						'field_key'    => $field_key,
						'click_action' => $click_action,
					)
				);

				?>
			<?php endforeach; ?>
		</div>
	</div>
</div>