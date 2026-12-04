<?php
/** Rebind only generated V2 wrapper selectors when cloning. */
namespace Revenue\Includes\Legacy_V2;

defined( 'ABSPATH' ) || exit;

class Editor_Serializer {
	public static function rebind( array $data, int $source, int $target ): array {
		foreach ( array( 'css', 'drawer_css', 'inpage_css', 'floating_css', 'popup_css', 'top_css', 'bottom_css' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				$data[ $key ] = self::css( $data[ $key ], $source, $target );
			}
		}

		return $data;
	}

	/** Preserve declarations, quoted strings, comments and unrelated merchant selectors. */
	private static function css( string $css, int $source, int $target ): string {
		$output = '';

		$mask = '';

		$start = 0;

		$quote = '';

		$comment = false;

		$length = strlen( $css );

		for ( $index = 0; $index < $length; ++$index ) {
			$char = $css[ $index ];

			$next = $css[ $index + 1 ] ?? '';

			if ( $comment ) {
				$mask .= ' ';

				if ( '*' === $char && '/' === $next ) {
					$mask .= ' ';

					++$index;

					$comment = false;
				}

				continue;
			}

			if ( $quote ) {
				$mask .= ' ';

				if ( '\\' === $char && '' !== $next ) {
					$mask .= ' ';

					++$index;
				} elseif ( $quote === $char ) {
					$quote = '';
				}

				continue;
			}

			if ( '/' === $char && '*' === $next ) {
				$comment = true;

				$mask .= '  ';

				++$index;

				continue;
			}

			if ( '"' === $char || "'" === $char ) {
				$quote = $char;

				$mask .= ' ';

				continue;
			}

			$mask .= $char;

			if ( '{' === $char ) {
				$segment = substr( $css, $start, $index - $start );

				preg_match_all( '/(?<![a-zA-Z0-9_-])(\.revx-campaign(?:-view)?-)' . $source . '(?![a-zA-Z0-9_-])/', substr( $mask, $start, $index - $start ), $matches, PREG_OFFSET_CAPTURE );

				for ( $match = count( $matches[0] ) - 1; $match >= 0; --$match ) {
					$segment = substr_replace( $segment, $matches[1][ $match ][0] . $target, $matches[0][ $match ][1], strlen( $matches[0][ $match ][0] ) );
				}

				$output .= $segment . '{';

				$start = $index + 1;
			} elseif ( '}' === $char ) {
				$output .= substr( $css, $start, $index - $start ) . '}';

				$start = $index + 1;
			}
		}

		return $output . substr( $css, $start );
	}
}
