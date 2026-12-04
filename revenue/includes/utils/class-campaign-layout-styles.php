<?php
/**
 * Layout styles kept outside filtered campaign markup.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueue trusted campaign layout CSS through WordPress's styles API.
 */
final class Campaign_Layout_Styles {
	/**
	 * Handles requested during this response, including after wp_head.
	 *
	 * @var array<string, bool>
	 */
	private static $handles = array();

	/**
	 * Hide the native controls replaced by volume tier cards.
	 *
	 * @param int  $displayed_product_id Product being viewed, rather than the campaign's first product.
	 * @param bool $variable             Whether tier cards own variation selection.
	 * @return void
	 */
	public static function enqueue_volume( int $displayed_product_id, bool $variable ): void {
		$displayed_product_id = max( 0, $displayed_product_id );
		$handle               = 'revenue-campaign-volume-layout-' . $displayed_product_id . ( $variable ? '-variable' : '-simple' );
		$css                  = '';

		if ( $displayed_product_id > 0 ) {
			$css .= '#product-' . $displayed_product_id . ' form.cart > .quantity,' . "\n";
			$css .= '#product-' . $displayed_product_id . ' form.cart div.quantity,' . "\n";
		}

		$css .= <<<'CSS'
form.cart.rev-volume-native-controls > .quantity,
form.cart.rev-volume-native-controls div.quantity {
	display: none !important;
}
CSS;

		if ( $variable ) {
			$css .= "\n" . <<<'CSS'
/* The tier cards own variation choice, so the native picker would be a second, ignored one. */
form.cart.rev-volume-native-variations-hidden table.variations,
form.cart.rev-volume-native-variations-hidden .variations,
form.cart.rev-volume-native-variations-hidden .reset_variations_alert,
form.cart.rev-volume-native-variations-hidden .woocommerce-variation-description,
form.cart.rev-volume-native-variations-hidden .woocommerce-variation-price,
form.cart.rev-volume-native-variations-hidden .woocommerce-variation-availability {
	display: none !important;
}
CSS;
		}

		self::enqueue( $handle, $css );
	}

	/**
	 * Hide native quantity controls and preserve the chooser's bottom spacing.
	 *
	 * @return void
	 */
	public static function enqueue_mix_match(): void {
		self::enqueue(
			'revenue-campaign-mix-match-layout',
			<<<'CSS'
form.cart.rev-mix-match-native-controls > .quantity,
form.cart.rev-mix-match-native-controls div.quantity {
	display: none !important;
}

form.cart.rev-mix-match-native-controls .rev-campaign-wrapper {
	margin-bottom: var(--padding-2-base, 16px);
}
CSS
		);
	}

	/**
	 * Print late styles; core's done tracking skips handles printed in wp_head.
	 *
	 * @return void
	 */
	public static function print_pending_styles(): void {
		if ( self::$handles ) {
			wp_print_styles( array_keys( self::$handles ) );
		}
	}

	/**
	 * Attach each deterministic style once and arrange a footer fallback.
	 *
	 * @param string $handle Unique layout and product scope.
	 * @param string $css    Trusted CSS with numeric product interpolation only.
	 * @return void
	 */
	private static function enqueue( string $handle, string $css ): void {
		if ( isset( self::$handles[ $handle ] ) ) {
			return;
		}

		if ( ! self::$handles ) {
			add_action( 'wp_footer', array( __CLASS__, 'print_pending_styles' ), PHP_INT_MAX );
		}

		wp_register_style( $handle, false, array(), '1.0.0' );
		wp_enqueue_style( $handle );
		wp_add_inline_style( $handle, $css );
		self::$handles[ $handle ] = true;
	}
}
