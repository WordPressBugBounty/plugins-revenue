<?php

namespace Revenue\Includes\Extensions\Mix_Match_Rules;

use Revenue\Includes\Extensions\Contracts\Mix_Match_Rule;

defined( 'ABSPATH' ) || exit;

/**
 * Rule type: one discount across the combined pool.
 */
final class Combined_Rule implements Mix_Match_Rule {

	public function id(): string {
		return 'combined';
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
		return true;
	}

	public function stage_count(): int {
		return 1;
	}

	public function template_part( string $slot ): ?string {
		return null;
	}
}
