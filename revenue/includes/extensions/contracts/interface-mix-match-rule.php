<?php

namespace Revenue\Includes\Extensions\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A `mix_match_rules` registry entry. The id is either a mix match `discount_type` mode
 * (`global`, `tier`, `specific`) or a mix match product `discount_rule.type` value.
 */
interface Mix_Match_Rule extends Extension_Entry {

	/**
	 * True for a `discount_type` mode, false for a `discount_rule.type` value.
	 */
	public function is_discount_mode(): bool;

	/**
	 * The discount comes from the tier the cart matches.
	 */
	public function is_tiered(): bool;

	/**
	 * Each section carries its own discount.
	 */
	public function is_per_section(): bool;

	/**
	 * One threshold and one discount for the whole pool.
	 */
	public function is_single(): bool;

	/**
	 * A `quantity_range` threshold on this rule caps the selection at the stage's max.
	 */
	public function has_range_ceiling(): bool;

	/**
	 * How many `discount_rule.tiers` stages the rule keeps. 0 for a mode or a rule whose discount lives elsewhere.
	 */
	public function stage_count(): int;

	/**
	 * Template part name for a slot (e.g. `mix-match/tier-condition`), or null when the slot is not this rule's.
	 */
	public function template_part( string $slot ): ?string;
}
