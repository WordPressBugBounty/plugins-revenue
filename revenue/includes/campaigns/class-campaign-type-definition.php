<?php

/**
 * Concrete campaign_types registry entry.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Campaigns;

use Revenue\Includes\Extensions\Contracts\Campaign_Type_Entry;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps one campaign type's definition array for the `campaign_types` registry.
 */
final class Campaign_Type_Definition implements Campaign_Type_Entry {

	/**
	 * @var string
	 */
	private $id;

	/**
	 * @var array<string,mixed>
	 */
	private $definition;

	/**
	 * @param array<string,mixed> $definition
	 */
	public function __construct( string $id, array $definition ) {
		$this->id         = $id;
		$this->definition = $definition;
	}

	public function id(): string {
		return $this->id;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function definition(): array {
		return $this->definition;
	}
}
