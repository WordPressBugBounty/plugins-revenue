<?php

namespace Revenue\Includes\Extensions\Mix_Match_Rules;

use Revenue\Includes\Extensions\Contracts\Mix_Match_Rule;

defined( 'ABSPATH' ) || exit;

/**
 * Mode: the discount of the tier the cart matches.
 */
final class Tier_Mode implements Mix_Match_Rule {

	public function id(): string {
		return 'tier';
	}

	public function is_discount_mode(): bool {
		return true;
	}

	public function is_tiered(): bool {
		return true;
	}

	public function is_per_section(): bool {
		return false;
	}

	public function is_single(): bool {
		return false;
	}

	public function has_range_ceiling(): bool {
		return false;
	}

	public function stage_count(): int {
		return 0;
	}

	public function template_part( string $slot ): ?string {
		return 'mix_match_tier_condition' === $slot ? 'mix-match/tier-condition' : null;
	}
}
