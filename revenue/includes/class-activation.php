<?php
/**
 * Activation logic.
 *
 * @package Revenue
 */

namespace Revenue\Includes;

defined( 'ABSPATH' ) || exit;

/**
 * Activation class
 */
class Activation {

	/**
	 * Activate plugin
	 *
	 * @return void
	 */
	public static function activate() {
		\Revenue\Includes\DB\Install::install();
	}
}
