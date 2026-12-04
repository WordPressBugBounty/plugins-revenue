<?php

namespace Revenue\Includes\Extensions\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A `template_presets` registry entry: one design preset a campaign type offers.
 * The id is the stored `template_id` value.
 */
interface Template_Preset extends Extension_Entry {

	/**
	 * Campaign type the preset belongs to.
	 */
	public function campaign_type(): string;

	/**
	 * Physical template file id (e.g. `template1`) the preset renders through.
	 */
	public function template_file(): string;

	/**
	 * Template part (relative to `parts/`) that renders the preset's layout, or '' for the type's default.
	 */
	public function layout_part(): string;

	/**
	 * Preset lays products out as a grid.
	 */
	public function is_grid(): bool;
}
