<?php
/**
 * Legacy V2 Singleton Trait compatibility file.
 *
 * @package Revenue\Includes\Legacy_V2
 */

namespace Revenue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! trait_exists( 'Revenue\\SingletonTrait' ) ) {
	/**
	 * Legacy V2 Singleton Trait.
	 */
	trait SingletonTrait {
		/**
		 * The single instance of the class.
		 *
		 * @var object
		 */
		protected static $instance = null;

		/**
		 * Constructor
		 *
		 * @return void
		 */
		protected function __construct() {}

		/**
		 * Get class instance.
		 *
		 * @return object Instance.
		 */
		public static function instance() {
			return static::get_instance();
		}

		/**
		 * Get class instance.
		 *
		 * @return object Instance.
		 */
		public static function get_instance() {
			if ( null === static::$instance ) {
				static::$instance = new static();
			}
			return static::$instance;
		}

		/**
		 * Prevent cloning.
		 */
		private function __clone() {}

		/**
		 * Prevent unserializing.
		 */
		public function __wakeup() {
			die();
		}
	}
}

if ( ! class_exists( 'Revenue\\Revenue_Analytics' ) ) {
	/**
	 * Compatibility bridge for legacy code calling Revenue\Revenue_Analytics::instance().
	 */
	class Revenue_Analytics {
		private static $instance = null;
		public static function instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}
		public function update_campaign_stat( $campaign_id, $stat_type, $value = 1 ) {
			if ( class_exists( '\\Revenue\\Includes\\Revenue_Analytics' ) ) {
				return \Revenue\Includes\Revenue_Analytics::instance()->update_campaign_stat( $campaign_id, $stat_type, $value );
			}
			return false;
		}
	}
}
