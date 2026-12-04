<?php
/** Versioned, additive legacy editor provider registry. */
namespace Revenue\Includes\Legacy_V2;

defined( 'ABSPATH' ) || exit;

class Editor_Registry {
	const API_VERSION = 1;

	private static $definitions = array();

	public static function register( string $type, array $definition ): void {
		if ( sanitize_key( $type ) !== $type || ! isset( $definition['owner'], $definition['schema'], $definition['normalize'], $definition['validate'] ) || ! is_callable( $definition['normalize'] ) || ! is_callable( $definition['validate'] ) ) {
			throw new \InvalidArgumentException( 'Invalid legacy editor provider.' );
		}

		self::$definitions[ $type ] = $definition;
	}

	public static function get( string $type ): ?array {
		return self::$definitions[ $type ] ?? null;
	}

	public static function all(): array {
		return self::$definitions;
	}

	public static function init(): void {
		$schema = Editor_Fields::properties();

		foreach ( array( 'normal_discount', 'bundle_discount', 'volume_discount', 'buy_x_get_y', 'free_shipping_bar', 'countdown_timer', 'stock_scarcity', 'next_order_coupon' ) as $type ) {
			self::register(
				$type,
				array(
					'owner'     => 'revenue',
					'schema'    => $schema,
					'normalize' => array( Editor_Schema::class, 'normalize' ),
					'validate'  => array( Editor_Schema::class, 'validate_values' ),
				)
			);
		}

		do_action( 'revenue_legacy_editor_register_v1', self::API_VERSION );
	}
}
