<?php

namespace Revenue\Includes\Extensions\Mix_Match_Rules;

use Revenue\Includes\Extensions\Contracts\Mix_Match_Rule;

defined( 'ABSPATH' ) || exit;

/**
 * Rule type: one threshold, one discount.
 */
final class Single_Rule implements Mix_Match_Rule {

	public function id(): string {
		return 'single';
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
		return true;
	}

	public function has_range_ceiling(): bool {
		return true;
	}

	public function stage_count(): int {
		return 1;
	}

	public function template_part( string $slot ): ?string {
		return null;
	}
}
