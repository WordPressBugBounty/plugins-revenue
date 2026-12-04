<?php

namespace Revenue\Includes\Extensions\Mix_Match_Rules;

use Revenue\Includes\Extensions\Contracts\Mix_Match_Rule;

defined( 'ABSPATH' ) || exit;

/**
 * Mode: each section prices its own products.
 */
final class Specific_Mode implements Mix_Match_Rule {

	public function id(): string {
		return 'specific';
	}

	public function is_discount_mode(): bool {
		return true;
	}

	public function is_tiered(): bool {
		return false;
	}

	public function is_per_section(): bool {
		return true;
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
		return 'mix_match_section_rule_text' === $slot ? 'mix-match/section-rule-text-specific' : null;
	}
}
