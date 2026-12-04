<?php

namespace Revenue\Includes\Extensions\Display_Styles;

use Revenue\Includes\Extensions\Extensions;
use Revenue\Includes\Extensions\Contracts\Display_Style;
use Revenue\Includes\Templates\Template_Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Lookups over the `display_styles` registry. An unregistered style renders in-page.
 */
final class Styles {

	/**
	 * Free's built-in styles, skipping ids already registered.
	 *
	 * @return void
	 */
	public static function register_builtin(): void {
		$registry = Extensions::registry( 'display_styles' );

		foreach ( array( new Inline_Style(), new Drawer_Style() ) as $style ) {
			if ( ! $registry->has( $style->id() ) ) {
				$registry->register( $style->id(), $style );
			}
		}
	}

	/**
	 * Entry for a stored style, matching its id or an alias.
	 *
	 * @param mixed $style Stored display style.
	 * @return Display_Style|null
	 */
	public static function get( $style ): ?Display_Style {
		if ( ! is_string( $style ) ) {
			return null;
		}

		$registry = Extensions::registry( 'display_styles' );
		if ( ! $registry->has( 'inpage' ) ) {
			self::register_builtin();
		}

		$style = sanitize_key( $style );
		$entry = $registry->get( $style );
		if ( $entry instanceof Display_Style ) {
			return $entry;
		}

		foreach ( $registry->all() as $candidate ) {
			if ( $candidate instanceof Display_Style && in_array( $style, $candidate->aliases(), true ) ) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * Fold aliases and empty values into the registered id. Unknown values pass through.
	 *
	 * @param string $style Raw stored display style.
	 * @return string
	 */
	public static function normalize( string $style ): string {
		$style = sanitize_key( $style );
		if ( '' === $style ) {
			return 'inpage';
		}

		$entry = self::get( $style );

		return null !== $entry ? $entry->id() : $style;
	}

	/**
	 * Render mode for a style. Anything unregistered renders in-page.
	 *
	 * @param string $style Display style.
	 * @return string
	 */
	public static function render_mode( string $style ): string {
		$entry = self::get( $style );

		return null !== $entry ? $entry->render_mode() : 'inpage';
	}

	/**
	 * Whether the style leaves the normal page flow (popup, drawer).
	 *
	 * @param string $style Display style.
	 * @return bool
	 */
	public static function is_overlay( string $style ): bool {
		return 'inpage' !== self::render_mode( $style );
	}

	/**
	 * Whether the style wraps the campaign markup in a container.
	 *
	 * @param string $style Display style or view type.
	 * @return bool
	 */
	public static function wraps( string $style ): bool {
		$entry = self::get( $style );

		return null !== $entry && $entry->wraps_campaign();
	}

	/**
	 * Wrap rendered campaign markup in the style's container part.
	 *
	 * @param string $style     Display style or view type.
	 * @param array  $campaign  Campaign payload.
	 * @param string $output    Rendered campaign markup.
	 * @param string $placement Placement context.
	 * @return string
	 */
	public static function wrap( string $style, array $campaign, string $output, string $placement = '' ): string {
		$entry = self::get( $style );
		if ( null === $entry || ! $entry->wraps_campaign() ) {
			return $output;
		}

		return Template_Engine::render_part(
			$entry->wrapper_part(),
			array(
				'campaign'  => $campaign,
				'output'    => $output,
				'placement' => $placement,
			)
		);
	}
}
