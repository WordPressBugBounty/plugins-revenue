<?php
/**
 * Centralized hooks bootstrap.
 *
 * @package Revenue
 */

namespace Revenue\Includes;

use Revenue\Includes\Traits\SingletonTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks class.
 */
class Hooks {
	use SingletonTrait;

	/**
	 * Get Hooks Instance.
	 *
	 * @return Hooks
	 */
	public static function instance() {
		return self::get_instance();
	}

	/**
	 * Register all plugin hooks by delegating to their owners.
	 *
	 * @return void
	 */
	public function register_hooks() {
		// Register position anchors before the first product block is rendered.
		revenue();

		\Revenue\Includes\Runtime\Frontend_Runtime::instance()->boot();
		\Revenue\Includes\Runtime\Cart_Campaign_Runtime::instance()->register_hooks();
		\Revenue\Includes\Runtime\Checkout_Campaign_Runtime::instance()->register_hooks();

		\Revenue\Includes\Services\Campaign_Service::instance()->register_hooks();
		\Revenue\Includes\DB\Campaigns_DB::instance()->register_integrity_hooks();
		\Revenue\Includes\Integrations\Blocks::instance()->register_hooks();
	}
}
