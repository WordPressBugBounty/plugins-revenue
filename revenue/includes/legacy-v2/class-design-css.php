<?php
/**
 * Restricted legacy builder stylesheet grammar; not a custom CSS editor.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Legacy_V2;

defined( 'ABSPATH' ) || exit;

/** Validates and scopes styles emitted by the visual builder. */
final class Design_CSS {
	/** Properties emitted by the bundled visual builder. No arbitrary properties or resources. */
	private const PROPERTIES = array(
		'align-items',
		'align-content',
		'align-self',
		'background',
		'background-color',
		'border',
		'border-width',
		'border-color',
		'border-style',
		'border-radius',
		'border-top-width',
		'border-right-width',
		'border-bottom-width',
		'border-left-width',
		'border-top-left-radius',
		'border-top-right-radius',
		'border-bottom-left-radius',
		'border-bottom-right-radius',
		'box-shadow',
		'box-sizing',
		'color',
		'container-name',
		'container-type',
		'cursor',
		'display',
		'flex',
		'flex-basis',
		'flex-direction',
		'flex-grow',
		'flex-shrink',
		'flex-wrap',
		'gap',
		'row-gap',
		'column-gap',
		'font-family',
		'font-size',
		'font-weight',
		'font-style',
		'height',
		'width',
		'max-height',
		'max-width',
		'min-height',
		'min-width',
		'justify-content',
		'line-height',
		'letter-spacing',
		'margin',
		'margin-top',
		'margin-right',
		'margin-bottom',
		'margin-left',
		'overflow',
		'overflow-x',
		'overflow-y',
		'padding',
		'padding-top',
		'padding-right',
		'padding-bottom',
		'padding-left',
		'position',
		'top',
		'right',
		'bottom',
		'left',
		'text-align',
		'text-decoration',
		'text-transform',
		'white-space',
		'grid-template-columns',
		'grid-template-rows',
		'object-fit',
		'opacity',
		'transition',
		'transform',
		'z-index',
	);
	private const FUNCTIONS  = array( 'var', 'calc', 'min', 'max', 'clamp', 'rgb', 'rgba', 'hsl', 'hsla', 'color-mix', 'linear-gradient', 'radial-gradient', 'repeating-linear-gradient', 'repeating-radial-gradient', 'cubic-bezier', 'steps', 'translate', 'translatex', 'translatey', 'scale', 'rotate', 'repeat', 'minmax' );

	/**
	 * Accept only builder rules. At output, UUID rules are bound to the campaign, including its root.
	 *
	 * Existing generated CSS remains a compatibility input; it is never an unrestricted stylesheet.
	 * null means invalid. Empty CSS is valid. No CSS executes or resources are fetched here.
	 *
	 * @param string $css Saved/submitted builder output.
	 * @param int    $campaign_id Optional output scope; zero validates storage form only.
	 * @return string|null Restricted CSS or null.
	 */
	public static function sanitize( string $css, int $campaign_id = 0 ): ?string {
		if ( strlen( $css ) > 1048576 || preg_match( '/[\x00-\x08\x0b\x0c\x0e-\x1f\\\\]/', $css ) || preg_match( '/<\s*[!\/?a-z]/i', $css ) ) {
			return null;
		}
		$css = preg_replace( '~/\*.*?\*/~s', '', $css );
		if ( null === $css || false !== strpos( $css, '/*' ) || false !== strpos( $css, '*/' ) ) {
			return null;
		}
		$offset = 0;
		return self::rules( $css, $offset, max( 0, $campaign_id ), false, 0 );
	}

	/**
	 * Parse balanced rule blocks; only numeric builder container queries may nest.
	 *
	 * @param string $css Builder stylesheet.
	 * @param int    $offset Current byte offset, advanced after each rule.
	 * @param int    $campaign_id Rendered campaign scope.
	 * @param bool   $nested Whether a closing container brace is expected.
	 * @param int    $depth Current query nesting depth.
	 * @return string|null Validated rules or null.
	 */
	private static function rules( string $css, int &$offset, int $campaign_id, bool $nested, int $depth ): ?string {
		if ( $depth > 4 ) {
			return null;
		}
		$output = '';
		$length = strlen( $css );
		while ( $offset < $length ) {
			while ( $offset < $length && ctype_space( $css[ $offset ] ) ) {
				++$offset;
			}
			if ( $offset === $length ) {
				break;
			}
			if ( '}' === $css[ $offset ] ) {
				if ( ! $nested ) {
					return null;
				}
				++$offset;
				return $output;
			}
			$open = strpos( $css, '{', $offset );
			if ( false === $open ) {
				return null;
			}
			$selector = trim( substr( $css, $offset, $open - $offset ) );
			$offset   = $open + 1;
			if ( 0 === strpos( $selector, '@' ) ) {
				$query = str_replace( array( '&lt;', '&gt;' ), array( '<', '>' ), $selector );
				if ( ! preg_match( '/^@container\s+revenue-campaign\s*\(\s*(?:width\s*(?:<=?|>=?)\s*[0-9]{1,5}(?:\.[0-9]+)?px|(?:min|max)-width\s*:\s*[0-9]{1,5}(?:\.[0-9]+)?px)\s*\)$/', $query ) ) {
					return null;
				}
				$contents = self::rules( $css, $offset, $campaign_id, true, $depth + 1 );
				if ( null === $contents ) {
					return null;
				}
				// Retain historical entity-encoded queries; opting into their repair remains separate.
				$output .= $selector . '{' . $contents . '}';
				continue;
			}
			$close = strpos( $css, '}', $offset );
			if ( false === $close || false !== strpos( substr( $css, $offset, $close - $offset ), '{' ) ) {
				return null;
			}
			$declarations = self::declarations( substr( $css, $offset, $close - $offset ) );
			$offset       = $close + 1;
			if ( null === $declarations ) {
				return null;
			}
			// These two rules are constants emitted by generateCampaignCSS, not custom selectors.
			if ( '.revx-template' === $selector ) {
				if ( 'container-type:inline-size;container-name:revenue-campaign;' !== $declarations ) {
					return null;
				}
			} elseif ( '.revx-countdown-timer-container' === $selector ) {
				if ( 'flex-wrap:wrap;' !== $declarations ) {
					return null;
				}
			} else {
				// Only generated UUID class chains and the supported hover state are design targets.
				if ( ! preg_match( '/^(?:\.revx-sitewide-drawer\s+)?\.revx-uuid-[a-zA-Z0-9_-]+(?:\s+\.[a-zA-Z0-9_-]+)*(?::hover)?$/', $selector ) ) {
					return null;
				}
				if ( $campaign_id ) {
					$scope = '[data-campaign-id="' . $campaign_id . '"]';
					if ( 0 === strpos( $selector, '.revx-sitewide-drawer ' ) ) {
						$leaf     = substr( $selector, strlen( '.revx-sitewide-drawer ' ) );
						$selector = '.revx-sitewide-drawer :is(' . $scope . $leaf . ',' . $scope . ' ' . $leaf . ')';
					} else {
						$selector = ':is(' . $scope . $selector . ',' . $scope . ' ' . $selector . ')';
					}
				}
			}
			$output .= $selector . '{' . $declarations . '}';
		}
		return $nested ? null : $output;
	}

	/**
	 * Validate builder declarations, including only the revx custom-property namespace.
	 *
	 * @param string $block Declaration block without braces.
	 * @return string|null Validated declarations or null.
	 */
	private static function declarations( string $block ): ?string {
		$output = '';
		foreach ( explode( ';', $block ) as $declaration ) {
			$declaration = trim( $declaration );
			if ( '' === $declaration ) {
				continue;
			}
			if ( ! preg_match( '/^([a-zA-Z0-9_-]+)\s*:\s*(.+)$/s', $declaration, $parts ) ) {
				return null;
			}
			$property = $parts[1];
			$value    = trim( $parts[2] );
			if ( ! in_array( $property, self::PROPERTIES, true ) && ! preg_match( '/^--revx-[a-zA-Z0-9_-]+$/', $property ) ) {
				return null;
			}
			// Disallow resources, code, selector/declaration escapes and arbitrary functions.
			$plain = preg_replace( '/\s*!important\s*$/i', '', $value );
			if ( '' === trim( $plain ) ) {
				// Older builders emitted empty optional declarations; browsers ignore them too.
				continue;
			}
			if ( preg_match( '/[^\p{L}\p{N}\s_#.,%\-()+\/*\'"]/u', $plain ) || preg_match( '/(?:expression|javascript|vbscript|behavior|-moz-binding)/i', $plain ) ) {
				return null;
			}
			preg_match_all( '/([a-zA-Z_-][a-zA-Z0-9_-]*)\s*\(/', $plain, $functions );
			foreach ( $functions[1] as $function ) {
				if ( ! in_array( strtolower( $function ), self::FUNCTIONS, true ) ) {
					return null;
				}
			}
			// Balanced parentheses/quotes prevent a value from changing the next declaration's context.
			$balance = 0;
			$quote   = '';
			for ( $i = 0, $n = strlen( $plain ); $i < $n; ++$i ) {
				$char = $plain[ $i ];
				if ( '' !== $quote ) {
					if ( $char === $quote ) {
						$quote = ''; }
					continue;
				}
				if ( '"' === $char || "'" === $char ) {
					$quote = $char; } elseif ( '(' === $char ) {
					++$balance; } elseif ( ')' === $char && --$balance < 0 ) {
						return null; }
			}
			if ( 0 !== $balance || '' !== $quote ) {
				return null;
			}
			$output .= $property . ':' . $value . ';';
		}
		return $output;
	}
}
