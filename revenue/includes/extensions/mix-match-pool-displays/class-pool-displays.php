<?php

namespace Revenue\Includes\Extensions\Mix_Match_Pool_Displays;

use Revenue\Includes\Extensions\Extensions;
use Revenue\Includes\Extensions\Contracts\Mix_Match_Pool_Display;

defined( 'ABSPATH' ) || exit;

/**
 * Lookups over the `mix_match_pool_displays` registry. An unregistered value is not a pool display.
 */
final class Pool_Displays {

	/**
	 * Free's built-in pool displays, skipping ids already registered.
	 *
	 * @return void
	 */
	public static function register_builtin(): void {
		$registry = Extensions::registry( 'mix_match_pool_displays' );

		foreach ( array( new Single_List_Display() ) as $display ) {
			if ( ! $registry->has( $display->id() ) ) {
				$registry->register( $display->id(), $display );
			}
		}
	}

	/**
	 * @param mixed $id Stored value.
	 * @return Mix_Match_Pool_Display|null
	 */
	public static function get( $id ): ?Mix_Match_Pool_Display {
		if ( ! is_string( $id ) ) {
			return null;
		}

		$registry = Extensions::registry( 'mix_match_pool_displays' );
		if ( ! $registry->has( 'single_list' ) ) {
			self::register_builtin();
		}

		$entry = $registry->get( $id );

		return $entry instanceof Mix_Match_Pool_Display ? $entry : null;
	}
}
