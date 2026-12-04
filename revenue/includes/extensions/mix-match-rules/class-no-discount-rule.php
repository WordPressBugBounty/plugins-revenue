<?php

namespace Revenue\Includes\Extensions\Mix_Match_Rules;

use Revenue\Includes\Extensions\Contracts\Mix_Match_Rule;

defined( 'ABSPATH' ) || exit;

/**
 * Rule type: no discount.
 */
final class No_Discount_Rule implements Mix_Match_Rule {

	public function id(): string {
		return 'no_discount';
	}

	public function is_discount_mode(): bool {
		return false;
	}

	public function is_tiered(): bool {
		return false;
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
		return null;
	}
}
