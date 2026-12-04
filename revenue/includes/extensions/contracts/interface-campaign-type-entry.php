<?php

namespace Revenue\Includes\Extensions\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A `campaign_types` registry entry: everything the module map and the
 * handler manager need to know about one campaign type.
 */
interface Campaign_Type_Entry extends Extension_Entry {

	/**
	 * @return array<string,mixed> Same shape `Campaign_Module_Map::all()` returns per type.
	 */
	public function definition(): array;
}
