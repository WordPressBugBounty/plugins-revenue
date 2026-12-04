<?php

namespace Revenue\Includes\Extensions\Mix_Match_Pool_Displays;

use Revenue\Includes\Extensions\Contracts\Mix_Match_Pool_Display;

defined( 'ABSPATH' ) || exit;

/**
 * Pool display: one flat product list.
 */
final class Single_List_Display implements Mix_Match_Pool_Display {

	public function id(): string {
		return 'single_list';
	}
}
