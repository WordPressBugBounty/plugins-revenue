<?php

namespace Revenue\Includes\Extensions\Template_Presets;

use Revenue\Includes\Extensions\Contracts\Template_Preset;

defined( 'ABSPATH' ) || exit;

/**
 * Plain data preset. Free's built-ins are all this class.
 */
final class Preset implements Template_Preset {

	/**
	 * @var string
	 */
	private $id;

	/**
	 * @var string
	 */
	private $campaign_type;

	/**
	 * @var string
	 */
	private $template_file;

	/**
	 * @var bool
	 */
	private $is_grid;

	/**
	 * @var string
	 */
	private $layout_part;

	public function __construct( string $id, string $campaign_type, string $template_file = 'template1', bool $is_grid = false, string $layout_part = '' ) {
		$this->id            = $id;
		$this->campaign_type = $campaign_type;
		$this->template_file = $template_file;
		$this->is_grid       = $is_grid;
		$this->layout_part   = $layout_part;
	}

	public function id(): string {
		return $this->id;
	}

	public function campaign_type(): string {
		return $this->campaign_type;
	}

	public function template_file(): string {
		return $this->template_file;
	}

	public function layout_part(): string {
		return $this->layout_part;
	}

	public function is_grid(): bool {
		return $this->is_grid;
	}
}
