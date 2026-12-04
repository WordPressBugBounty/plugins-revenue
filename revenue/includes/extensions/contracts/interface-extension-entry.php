<?php

namespace Revenue\Includes\Extensions\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Base interface every registry entry implements.
 */
interface Extension_Entry {

	/**
	 * Stable id this entry is registered under.
	 */
	public function id(): string;
}
