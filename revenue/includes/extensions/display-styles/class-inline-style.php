<?php

namespace Revenue\Includes\Extensions\Display_Styles;

use Revenue\Includes\Extensions\Contracts\Display_Style;

defined( 'ABSPATH' ) || exit;

/**
 * In-page: rendered where its hook fires, no wrapper. `grid` is a template variant stored here.
 */
final class Inline_Style implements Display_Style {

	public function id(): string {
		return 'inpage';
	}

	public function aliases(): array {
		return array( 'grid' );
	}

	public function render_mode(): string {
		return 'inpage';
	}

	public function wraps_campaign(): bool {
		return false;
	}

	public function wrapper_part(): string {
		return '';
	}
}
