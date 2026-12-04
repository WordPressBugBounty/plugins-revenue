<?php
/**
 * Versioned extension lifecycle. Independent of payment, licenses and extension identity.
 *
 * @package Revenue
 */
namespace Revenue\Includes\Integrations;

defined( 'ABSPATH' ) || exit;

final class Integration_API {
 private static $initialized = false;
 private static $plugins_ready = false;
 private static $free_ready = false;
 private static $dispatched = false;

 public static function init(): void {
  if ( self::$initialized ) return;
  self::$initialized = true;
  add_action( 'plugins_loaded', array( __CLASS__, 'plugins_loaded' ), 30 );
  // Retire obsolete protocol endpoints before any extension callback executes.
  // These names are retired for every caller, not conditionally on an installed product.
  foreach ( array( 'save_coupon_action', 'add_free_gift', 'remove_free_gift', 'auto_add_free_gifts', 'double_order_multiplier' ) as $action ) {
   add_action( 'wp_ajax_revenue_' . $action, array( __CLASS__, 'retired_endpoint' ), PHP_INT_MIN );
   add_action( 'wp_ajax_nopriv_revenue_' . $action, array( __CLASS__, 'retired_endpoint' ), PHP_INT_MIN );
  }
 }

 public static function plugins_loaded(): void {
  self::$plugins_ready = true;
  self::maybe_dispatch();
 }

 public static function mark_free_ready(): void {
  self::$free_ready = true;
  self::maybe_dispatch();
 }

 public static function maybe_dispatch(): void {
  if ( self::$dispatched || ! self::$plugins_ready || ! self::$free_ready || ! did_action( 'woocommerce_loaded' ) ) return;
  self::$dispatched = true;
  do_action( 'revenue_integration_api_ready_v1', REVENUE_INTEGRATION_API );
 }

 public static function retired_endpoint(): void {
  wp_send_json_error(
   array( 'code' => 'revenue_api_retired', 'message' => __( 'This integration API is no longer supported. Use a compatible extension API.', 'revenue' ) ),
   410
  );
 }
}
