<?php

namespace Revenue\Includes\Extensions\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A `template_roots` registry entry: a directory `Template_Locator` searches
 * for campaign and component templates, in `priority()` order (highest first).
 */
interface Template_Root_Entry extends Extension_Entry {

	/**
	 * Directory path, no trailing slash.
	 */
	public function path(): string;

	/**
	 * Higher searches first.
	 */
	public function priority(): int;
}
