<?php

namespace Revenue\Includes\Extensions\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A `template_roots` registry entry that renders markup into a template slot.
 * Filter-based code claims a slot through `revenue_campaign_template_slot_part` instead.
 */
interface Template_Slot_Entry extends Template_Root_Entry {

	/**
	 * Template part name for the slot (e.g. `pricing/fixed-ribbon`), or null when the slot is not this entry's.
	 */
	public function template_part( string $slot ): ?string;
}
