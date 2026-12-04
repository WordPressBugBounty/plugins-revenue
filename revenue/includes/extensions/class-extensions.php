<?php

namespace Revenue\Includes\Extensions;

defined( 'ABSPATH' ) || exit;

/**
 * Entry point for the named extension registries free and pro share. See
 * docs/pro-split/README.md#php.
 */
final class Extensions {

	/**
	 * @var array<string, Extension_Registry>
	 */
	private static $registries = array();

	/**
	 * Named registry, created on first use.
	 */
	public static function registry( string $name ): Extension_Registry {
		if ( ! isset( self::$registries[ $name ] ) ) {
			self::$registries[ $name ] = new Extension_Registry();
		}

		return self::$registries[ $name ];
	}

	/**
	 * Whether the Pro effect that grants free shipping is registered. Storefront claims must use this,
	 * not the saved setting, so nothing advertises a benefit checkout won't give.
	 */
	public static function free_shipping_available(): bool {
		return self::registry( 'cart_effects' )->has( 'free_shipping' );
	}

	/** Stable identity-neutral signature for session benefits provided by extensions. */
	public static function runtime_signature(): string {
		$capabilities = array();
		foreach ( self::$registries as $name => $registry ) {
			$ids = $registry->ids();
			if ( ! $ids ) {
				continue;
			}
			sort( $ids, SORT_STRING );
			$capabilities[ $name ] = $ids;
		}
		ksort( $capabilities, SORT_STRING );
		$legacy = (array) apply_filters( 'revenue_legacy_v2_handled_types', array() );
		sort( $legacy, SORT_STRING );
		return hash( 'sha256', wp_json_encode( array( REVENUE_VER, REVENUE_INTEGRATION_API, $capabilities, $legacy ) ) );
	}

	/**
	 * Test-only reset. Never called from production code.
	 */
	public static function reset_for_tests(): void {
		self::$registries = array();
	}
}
