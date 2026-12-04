<?php

namespace Revenue\Includes\Extensions\Display_Styles;

use Revenue\Includes\Extensions\Contracts\Display_Style;

defined( 'ABSPATH' ) || exit;

/**
 * Drawer: rendered like in-page, the stylesheet positions it.
 */
final class Drawer_Style implements Display_Style {

	public function id(): string {
		return 'drawer';
	}

	public function aliases(): array {
		return array();
	}

	public function render_mode(): string {
		return 'drawer';
	}

	public function wraps_campaign(): bool {
		return false;
	}

	public function wrapper_part(): string {
		return '';
	}
}
