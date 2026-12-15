<?php
/**
 * Wow Bundle constituent row partial.
 *
 * Emits the same DOM as the React `<ProductCard />` so the shared `.rev-product-*` rules style the
 * storefront row and builder preview identically.
 *
 * No quantity input: a constituent's quantity is fixed and priced into the bundle. The checkbox
 * appears only on an optional upsell (`is_optional`). A constituent with quantity N gets N
 * variation selectors, one per unit in a bundle; every bundle bought ships the same choices, so the
 * add-to-cart quantity adds no rows. This prints those rows (also the no-JS post); `bundle-product.js`
 * clones more only when an upsell's quantity stepper raises N.
 *
 * Only still-open axes become dropdowns, laid out as a table with axis names as column headings
 * (`--rev-bp-axis-count` sets the columns). Settled axes print beside the name and reach the cart
 * through `Wow_Bundle_Frontend::render_selection_fields()`.
 *
 * @package Revenue
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scoped variables

$item = is_array( $component_args['item'] ?? null ) ? $component_args['item'] : array();

if ( empty( $item ) ) {
	return;
}

$scope     = 'extra' === ( $component_args['scope'] ?? 'item' ) ? 'extra' : 'item';
$row_index = max( 0, (int) ( $component_args['row_index'] ?? 0 ) );

$name         = (string) ( $item['name'] ?? '' );
$permalink    = (string) ( $item['permalink'] ?? '' );
$quantity     = max( 1, (int) ( $item['quantity'] ?? 1 ) );
$is_free      = ! empty( $item['is_free'] );
$line_display = (float) ( $item['line_display'] ?? $item['line_regular'] ?? 0 );
$attributes   = is_array( $item['attributes'] ?? null ) ? $item['attributes'] : array();

$selector     = is_array( $item['variation_selector'] ?? null ) ? $item['variation_selector'] : array();
$axes         = is_array( $selector['attributes'] ?? null ) ? $selector['attributes'] : array();
$variations   = is_array( $selector['variations'] ?? null ) ? $selector['variations'] : array();
$selected_id  = (int) ( $selector['default_id'] ?? 0 );
$product_id   = (int) ( $item['product_id'] ?? 0 );
$default_unit = (float) ( $selector['default_unit_regular'] ?? 0 );

// The axes with something left to decide. A row whose every axis is settled keeps its selector data
// — the cart still resolves the selection through it — but prints no controls.
$open_axes = array_values(
	array_filter(
		$axes,
		static function ( $axis ) {
			return is_array( $axis ) && empty( $axis['is_fixed'] );
		}
	)
);

$has_selector = ! empty( $variations ) && ! empty( $open_axes );
$is_numbered  = $quantity > 1;

// The one row the customer may decline. Unticked by default: the bundle price is the floor and
// an upsell must not be added by inaction.
$is_optional = ! empty( $item['is_optional'] );
$checkbox_id         = 'rev-bp-optin-' . wp_generate_uuid4();
$variation_id_prefix = 'rev-bp-variation-' . wp_generate_uuid4();

$product_details_class = \Revenue\Includes\Templates\Template_Engine::product_details_class( 'bundle_product' );
?>
<div class="rev-product-container">
<div class="rev-product-card"
	data-revx-role="bp-item"
	data-variation-id-prefix="<?php echo esc_attr( $variation_id_prefix ); ?>"
	data-scope="<?php echo esc_attr( $scope ); ?>"
	data-row-index="<?php echo esc_attr( (string) $row_index ); ?>"
	data-product-id="<?php echo esc_attr( (string) $product_id ); ?>"
	data-variation-id="<?php echo esc_attr( (string) (int) ( $item['variation_id'] ?? 0 ) ); ?>"
	data-quantity="<?php echo esc_attr( (string) $quantity ); ?>"
	<?php if ( $is_optional ) : ?>
	data-optional="1"
	data-optin-regular="<?php echo esc_attr( (string) (float) ( $item['optin_regular'] ?? 0 ) ); ?>"
	data-optin-offered="<?php echo esc_attr( (string) (float) ( $item['optin_offered'] ?? 0 ) ); ?>"
	<?php endif; ?>
	<?php if ( $has_selector ) : ?>
	data-default-variation-id="<?php echo esc_attr( (string) $selected_id ); ?>"
	data-default-unit-price="<?php echo esc_attr( (string) $default_unit ); ?>"
	data-attributes-json="<?php echo esc_attr( (string) wp_json_encode( $axes ) ); ?>"
	data-variations-json="<?php echo esc_attr( (string) wp_json_encode( $variations ) ); ?>"
	<?php endif; ?>>
	<div class="rev-product-content">
		<div class="rev-product-image-wrapper">
			<?php if ( $is_optional ) : ?>
				<?php // Same control, same class and same place in the card as the builder preview's `<ProductCard type="upsell" />`, so the two render identically. ?>
			<input type="checkbox" class="rev-product-checkbox"
				id="<?php echo esc_attr( $checkbox_id ); ?>"
				data-revx-role="bp-item-optin"
				value="1"
				aria-label="<?php echo esc_attr( sprintf( /* translators: %s: product name. */ __( 'Add %s to this bundle', 'revenue' ), $name ) ); ?>" />
			<?php endif; ?>
			<?php if ( '' !== $permalink ) : ?>
			<a href="<?php echo esc_url( $permalink ); ?>" target="_blank" rel="noopener noreferrer">
			<?php endif; ?>
				<img src="<?php echo esc_url( (string) ( $item['thumbnail'] ?? '' ) ); ?>" alt="<?php echo esc_attr( $name ); ?>" loading="lazy" data-revx-role="bp-item-thumb" />
			<?php if ( '' !== $permalink ) : ?>
			</a>
			<?php endif; ?>

			<?php if ( $quantity > 1 ) : ?>
			<div class="rev-product-selected-quantity">x<?php echo esc_html( (string) $quantity ); ?></div>
			<?php endif; ?>
		</div>

		<div class="<?php echo esc_attr( $product_details_class ); ?>">
			<div class="rev-product-title" title="<?php echo esc_attr( $name ); ?>">
				<?php if ( '' !== $permalink ) : ?>
				<a href="<?php echo esc_url( $permalink ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $name ); ?></a>
				<?php else : ?>
					<?php echo esc_html( $name ); ?>
				<?php endif; ?>
			</div>

			<?php if ( ! empty( $attributes ) ) : ?>
			<div class="rev-bp-item-attributes">
				<?php foreach ( $attributes as $attribute ) : ?>
				<span class="rev-bp-item-attribute">
					<?php echo esc_html( (string) ( $attribute['label'] ?? '' ) ); ?>:
					<strong><?php echo esc_html( (string) ( $attribute['value'] ?? '' ) ); ?></strong>
				</span>
				<?php endforeach; ?>
			</div>
			<?php endif; ?>

			<div class="rev-product-purchase">
				<div class="rev-price-wrapper">
					<div class="rev-price-container">
						<div class="rev-price-new" data-revx-role="bp-item-price">
							<?php
							if ( $is_free ) {
								echo esc_html__( 'Free', 'revenue' );
							} elseif ( ! empty( $item['is_price_from'] ) ) {
								printf(
									/* translators: %s: formatted price. */
									esc_html__( 'From %s', 'revenue' ),
									wp_kses_post( wc_price( $line_display ) )
								);
							} else {
								echo wp_kses_post( wc_price( $line_display ) );
							}
							?>
						</div>
					</div>
				</div>

				<?php if ( empty( $item['is_in_stock'] ) ) : ?>
				<div class="rev-bp-item-stock"><?php esc_html_e( 'Out of stock', 'revenue' ); ?></div>
				<?php endif; ?>
			</div>

			<?php if ( $has_selector ) : ?>
			<div class="rev-product-variation-wrapper rev-bp-item-variations<?php echo esc_attr( $is_numbered ? ' is-numbered' : '' ); ?>"
				data-revx-role="bp-item-variations"
				style="--rev-bp-axis-count: <?php echo esc_attr( (string) count( $open_axes ) ); ?>">

				<?php // Printed once for the whole constituent, and hidden from assistive tech because every select carries its own label. ?>
				<div class="rev-bp-variation-head" aria-hidden="true">
					<span class="rev-bp-variation-head-index"></span>
					<?php foreach ( $open_axes as $axis ) : ?>
					<span class="rev-bp-variation-head-cell"><?php echo esc_html( (string) ( $axis['label'] ?? '' ) ); ?></span>
					<?php endforeach; ?>
				</div>

				<?php for ( $unit_index = 0; $unit_index < $quantity; $unit_index++ ) : ?>
				<div class="rev-product-variation-container rev-bp-variation-row"
					role="group"
					aria-label="<?php echo esc_attr( sprintf( /* translators: %d: position of this unit within the constituent. */ __( 'Item %d', 'revenue' ), $unit_index + 1 ) ); ?>"
					data-revx-role="bp-variation-row"
					data-unit-index="<?php echo esc_attr( (string) $unit_index ); ?>"
					data-variation-id="<?php echo esc_attr( (string) $selected_id ); ?>">

					<span class="rev-product-variation-index rev-bp-variation-index" data-revx-role="bp-variation-row-label" aria-hidden="true">#<?php echo esc_html( (string) ( $unit_index + 1 ) ); ?></span>

					<?php
					foreach ( $open_axes as $axis ) :
						$axis_slug   = (string) ( $axis['slug'] ?? '' );
						$axis_value  = (string) ( $axis['value'] ?? '' );
						$axis_label  = (string) ( $axis['label'] ?? $axis_slug );
						$field_id    = $variation_id_prefix . '-' . $unit_index . '-' . $axis_slug;
						$placeholder = (string) ( $axis['placeholder'] ?? '' );
						?>
					<div class="rev-bp-variation-field">
						<?php // Duplicates the column heading above, and is what carries it at widths too narrow for columns. ?>
						<label class="rev-bp-variation-field-label" for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $axis_label ); ?></label>
						<div class="rev-variation-select-wrapper">
						<select class="rev-product-variation-select"
							id="<?php echo esc_attr( $field_id ); ?>"
							data-revx-role="bp-variation-select"
							data-attr-name="<?php echo esc_attr( (string) ( $axis['name'] ?? 'attribute_' . $axis_slug ) ); ?>"
							data-attribute-slug="<?php echo esc_attr( $axis_slug ); ?>"
							data-placeholder="<?php echo esc_attr( $placeholder ); ?>"
							required>
							<option value="" <?php selected( '', $axis_value ); ?>><?php echo esc_html( $placeholder ); ?></option>
							<?php foreach ( (array) ( $axis['options'] ?? array() ) as $option ) : ?>
								<?php $option_value = (string) ( $option['value'] ?? '' ); ?>
							<option value="<?php echo esc_attr( $option_value ); ?>" <?php selected( $option_value, $axis_value ); ?>>
								<?php echo esc_html( (string) ( $option['label'] ?? $option_value ) ); ?>
							</option>
							<?php endforeach; ?>
						</select>
						</div>
					</div>
					<?php endforeach; ?>
				</div>
				<?php endfor; ?>
			</div>

				<?php
				// Shown by `bundle-product.js` when an axis is unanswered. Named, since "please select an option"
				// doesn't say which product. No-JS gets the same refusal from
				// Wow_Bundle_Frontend::validate_posted_selection().
				$axis_labels = array();

				foreach ( $open_axes as $axis ) {
					$axis_labels[] = (string) ( $axis['label'] ?? '' );
				}

				// Settled axes go into the name so two rows of the same product are told apart.
				$notice_name = $name;

				if ( ! empty( $attributes ) ) {
					$notice_name .= ' (' . implode( ', ', array_column( $attributes, 'value' ) ) . ')';
				}
				?>
			<p class="rev-bp-variation-notice" data-revx-role="bp-item-notice" role="alert" hidden>
				<?php
				printf(
					/* translators: 1: attribute names, e.g. "Size" or "Color, Size". 2: product name. */
					esc_html__( 'Choose %1$s for %2$s to add this bundle.', 'revenue' ),
					esc_html( implode( ', ', array_filter( $axis_labels ) ) ),
					esc_html( $notice_name )
				);
				?>
			</p>
			<?php endif; ?>
		</div>
	</div>
</div>
</div>
