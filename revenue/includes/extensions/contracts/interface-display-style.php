<?php

namespace Revenue\Includes\Extensions\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A `display_styles` registry entry: how a campaign is placed on the page.
 * The id is the stored `display_style` value.
 */
interface Display_Style extends Extension_Entry {

	/**
	 * Other stored values that mean this style (e.g. the pre-2.x `floating`).
	 *
	 * @return string[]
	 */
	public function aliases(): array;

	/**
	 * Render mode the runtime dispatches on: `inpage`, `popup` or `drawer`.
	 */
	public function render_mode(): string;

	/**
	 * Whether the campaign markup is wrapped in a container part.
	 */
	public function wraps_campaign(): bool;

	/**
	 * Wrapper template part (relative to `parts/`, no extension), or '' when there is none.
	 */
	public function wrapper_part(): string;
}
