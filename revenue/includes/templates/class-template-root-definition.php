<?php

/**
 * Concrete template_roots registry entry.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Templates;

use Revenue\Includes\Extensions\Contracts\Template_Root_Entry;

defined( 'ABSPATH' ) || exit;

/**
 * A plain directory + priority entry for the `template_roots` registry.
 */
final class Template_Root_Definition implements Template_Root_Entry {

	/**
	 * @var string
	 */
	private $id;

	/**
	 * @var string
	 */
	private $path;

	/**
	 * @var int
	 */
	private $priority;

	public function __construct( string $id, string $path, int $priority = 0 ) {
		$this->id       = $id;
		$this->path     = rtrim( $path, '/' );
		$this->priority = $priority;
	}

	public function id(): string {
		return $this->id;
	}

	public function path(): string {
		return $this->path;
	}

	public function priority(): int {
		return $this->priority;
	}
}
