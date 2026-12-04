<?php
/**
 * Shared campaign component markup policy, adapted from the V2 release allowlist.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Allow the SVG and controls actually used by campaign templates.
 *
 * Leaf templates must still escape their text, attributes, URLs, and JSON values.
 * This policy is for rendered component fragments, not scripts or arbitrary CSS.
 */
final class Campaign_HTML {
	/**
	 * Read the shared allowlist without registering filters during rendering.
	 *
	 * @param bool $legacy Preserve the historical trusted V2 style-tag contract.
	 * @return array
	 */
	public static function allowed_tags( bool $legacy = false ): array {
		$tags   = wp_kses_allowed_html( 'post' );
		$common = array_fill_keys(
			array(
				'id',
				'class',
				'title',
				'style',
				'role',
				'tabindex',
				'hidden',
				'data-*',
				'aria-controls',
				'aria-expanded',
				'aria-haspopup',
				'aria-hidden',
				'aria-label',
				'aria-labelledby',
				'aria-describedby',
				'aria-live',
				'aria-disabled',
				'aria-required',
				'aria-checked',
				'aria-selected',
				'aria-valuemax',
				'aria-valuemin',
				'aria-valuenow',
				'aria-valuetext',
			),
			true
		);
		foreach ( $tags as $name => $attributes ) {
			$tags[ $name ] = array_merge( $common, (array) $attributes );
		}

		$controls = array(
			'div'    => array( 'campaign_id', 'campaign_type', 'product_type', 'revx-campaign-id' ),
			'input'  => array( 'name', 'type', 'value', 'checked', 'disabled', 'readonly', 'required', 'placeholder', 'min', 'max', 'step', 'autocomplete' ),
			'button' => array( 'name', 'type', 'value', 'disabled' ),
			'select' => array( 'name', 'disabled', 'required', 'multiple' ),
			'option' => array( 'value', 'selected', 'disabled', 'label' ),
			'label'  => array( 'for' ),
			'bdi'    => array( 'dir', 'lang' ),
		);
		foreach ( $controls as $name => $attributes ) {
			$tags[ $name ] = array_merge( $tags[ $name ] ?? array(), $common, array_fill_keys( $attributes, true ) );
		}

		$shapes = array(
			'svg'      => array( 'xmlns', 'xmlns:xlink', 'width', 'height', 'viewbox', 'preserveaspectratio', 'focusable', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'transform' ),
			'path'     => array( 'd', 'fill', 'fill-rule', 'clip-rule', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'strokewidth', 'strokelinecap', 'strokelinejoin', 'opacity', 'transform' ),
			'g'        => array( 'fill', 'opacity', 'transform' ),
			'defs'     => array(),
			'clippath' => array( 'id' ),
			'circle'   => array( 'cx', 'cy', 'r', 'fill', 'stroke', 'stroke-width', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-linecap', 'opacity', 'transform' ),
			'rect'     => array( 'x', 'y', 'width', 'height', 'rx', 'ry', 'fill', 'stroke', 'opacity', 'transform' ),
			'use'      => array(),
		);
		foreach ( $shapes as $name => $attributes ) {
			$tags[ $name ]          = array_merge( $common, array_fill_keys( $attributes, true ) );
			$tags[ $name ]['style'] = array( 'value_callback' => array( self::class, 'is_safe_svg_style' ) );
			foreach ( array( 'fill', 'stroke' ) as $paint ) {
				if ( isset( $tags[ $name ][ $paint ] ) ) {
					$tags[ $name ][ $paint ] = array( 'value_callback' => array( self::class, 'is_safe_svg_paint' ) );
				}
			}
		}
		$tags['g']['clip-path'] = array( 'value_callback' => array( self::class, 'is_local_svg_url' ) );
		if ( $legacy ) {
			// V2's public helper historically accepts trusted template-owned style tags.
			// KSES does not sanitize CSS element text; never use this mode for stored HTML.
			$tags['style'] = array();
		}

		$filtered = apply_filters( 'revenue_kses_notice_allowed_tags', $tags );
		if ( is_array( $filtered ) ) {
			$tags = $filtered;
		}
		foreach ( $tags as $name => $attributes ) {
			if ( in_array( strtolower( $name ), array( 'script', 'iframe', 'object', 'embed', 'foreignobject', 'animate', 'set' ), true ) || ( ! $legacy && 'style' === strtolower( $name ) ) ) {
				unset( $tags[ $name ] );
				continue;
			}
			foreach ( (array) $attributes as $attribute => $rule ) {
				if ( 0 === stripos( $attribute, 'on' ) || 'srcdoc' === strtolower( $attribute ) ) {
					unset( $tags[ $name ][ $attribute ] );
				}
			}
			if ( isset( $tags[ $name ]['style'] ) ) {
				$callback               = isset( $shapes[ $name ] ) ? 'is_safe_svg_style' : 'is_safe_component_style';
				$tags[ $name ]['style'] = array( 'value_callback' => array( self::class, $callback ) );
			}
		}
		if ( isset( $tags['use'] ) ) {
			// External documents are not needed by the built-in header-cart icon.
			$local                     = array( 'value_callback' => array( self::class, 'is_local_svg_reference' ) );
			$tags['use']['href']       = $local;
			$tags['use']['xlink:href'] = $local;
		}
		return $tags;
	}

	/**
	 * Restrict SVG use references to local symbols after decoding HTML entities.
	 *
	 * @param string $value Attribute value passed by KSES.
	 * @return bool
	 */
	public static function is_local_svg_reference( string $value ): bool {
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return 1 === preg_match( '/\A#[A-Za-z_][A-Za-z0-9_.:-]*\z/', $value );
	}

	/**
	 * Accept local clip/paint references, without loading external SVG resources.
	 *
	 * @param string $value Attribute value passed by KSES.
	 * @return bool
	 */
	public static function is_local_svg_url( string $value ): bool {
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return 'none' === $value || 1 === preg_match( '/\Aurl\(\s*([\'\"]?)#[A-Za-z_][A-Za-z0-9_.:-]*\1\s*\)\z/i', $value );
	}

	/**
	 * Keep colors and CSS variables, rejecting external or escaped SVG paint URLs.
	 *
	 * @param string $value Attribute value passed by KSES.
	 * @return bool
	 */
	public static function is_safe_svg_paint( string $value ): bool {
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( false !== strpos( $value, '\\' ) || preg_match( '/(?:javascript|data)\s*:|expression\s*\(/i', $value ) ) {
			return false;
		}
		return ! preg_match( '/url\s*\(/i', $value ) || self::is_local_svg_url( $value );
	}

	/**
	 * SVG styles are also filtered by WordPress safe CSS before this callback.
	 *
	 * @param string $value Sanitized SVG style attribute.
	 * @return bool
	 */
	public static function is_safe_svg_style( string $value ): bool {
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return self::is_safe_component_style( $value ) && false === strpos( $value, '\\' ) && ! preg_match( '/url\s*\(/i', $value );
	}

	/**
	 * Check full contrast and built-in theme color declarations.
	 *
	 * WordPress removes validated URI tokens from the string passed to its CSS
	 * decision hook. The attribute callback must therefore reject combinations
	 * such as contrast(...) url(...) using the actual sanitized attribute value.
	 *
	 * @param string $value Sanitized component style attribute.
	 * @return bool
	 */
	public static function is_safe_component_style( string $value ): bool {
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		preg_match_all( '/(?:\A|;)\s*filter\s*:\s*([^;]*)/i', $value, $matches );
		foreach ( $matches[1] as $declaration ) {
			if ( 1 !== preg_match( '/\A\s*(?:none|contrast\(\s*(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)%?\s*\))\s*\z/i', $declaration ) ) {
				return false;
			}
		}
		// Only accept the generated theme mix, including its exact variable reference.
		// The core decision hook sees a var()-stripped value, so it cannot enforce this.
		preg_match_all( '/(?:\A|;)\s*--theme-color-(?:light|selected-bg)\s*:\s*([^;]*)/i', $value, $mixes );
		foreach ( $mixes[1] as $mix ) {
			if ( false !== stripos( $mix, 'color-mix' ) && 1 !== preg_match( '/\A\s*color-mix\(\s*in\s+srgb\s*,\s*var\(\s*--theme-color\s*\)\s+(?:8|16|24|48)%\s*,\s*transparent\s*\)\s*\z/i', $mix ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Register the shared safe CSS policy once, outside allowlist lookups.
	 *
	 * @return void
	 */
	public static function register_style_hooks(): void {
		if ( false === has_filter( 'safe_style_css', array( self::class, 'allowed_styles' ) ) ) {
			add_filter( 'safe_style_css', array( self::class, 'allowed_styles' ) );
		}
		if ( false === has_filter( 'safecss_filter_attr_allow_css', array( self::class, 'allow_static_contrast' ) ) ) {
			add_filter( 'safecss_filter_attr_allow_css', array( self::class, 'allow_static_contrast' ), 10, 2 );
		}
	}

	/**
	 * Preserve the release's layout/progress styles, with WordPress value checks.
	 *
	 * @param array $styles Allowed CSS properties.
	 * @return array
	 */
	public static function allowed_styles( array $styles ): array {
		$extra = array(
			'display',
			'align-items',
			'justify-content',
			'flex-direction',
			'flex-wrap',
			'gap',
			'column-gap',
			'row-gap',
			'box-sizing',
			'position',
			'top',
			'right',
			'bottom',
			'left',
			'z-index',
			'visibility',
			'opacity',
			'cursor',
			'pointer-events',
			'outline',
			'transition',
			'transform',
			'object-fit',
			'aspect-ratio',
			'border-collapse',
			'border-spacing',
			'fill',
			'stroke',
			'stroke-width',
			'stroke-dasharray',
			'stroke-dashoffset',
			'stroke-linecap',
			'stroke-linejoin',
			'text-shadow',
			'white-space',
			'word-break',
			'text-overflow',
			'filter',
		);
		return array_values( array_unique( array_merge( $styles, $extra ) ) );
	}

	/**
	 * Recognize numeric contrast and built-in theme colors after core validation.
	 *
	 * The allowlist additionally checks the full style attribute, since this
	 * hook receives a test string with validated URL tokens already removed.
	 *
	 * @param bool   $allowed WordPress's existing safe-CSS decision.
	 * @param string $css CSS declaration being checked.
	 * @return bool
	 */
	public static function allow_static_contrast( bool $allowed, string $css ): bool {
		return $allowed
			|| 1 === preg_match( '/\A\s*filter\s*:\s*contrast\(\s*(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)%?\s*\)\s*\z/i', $css )
			// Core removes var() from this test string; the attribute callback checks the full value.
			|| 1 === preg_match( '/\A\s*--theme-color-(?:light|selected-bg)\s*:\s*color-mix\(\s*in\s+srgb\s*,\s*(?:var\(\s*--theme-color\s*\)\s*)?(?:8|16|24|48)%\s*,\s*transparent\s*\)\s*\z/i', $css );
	}
}
