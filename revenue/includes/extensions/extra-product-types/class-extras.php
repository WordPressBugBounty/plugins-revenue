<?php

namespace Revenue\Includes\Extensions\Extra_Product_Types;

use Revenue\Includes\Extensions\Extensions;
use Revenue\Includes\Extensions\Contracts\Extra_Product_Type;

defined( 'ABSPATH' ) || exit;

/**
 * Lookups over the `extra_product_types` registry. An unregistered or `none` type is not an extra.
 */
final class Extras {

	/**
	 * @param mixed $type Stored type value.
	 * @return Extra_Product_Type|null
	 */
	public static function get( $type ): ?Extra_Product_Type {
		$entry = Extensions::registry( 'extra_product_types' )->get( (string) $type );

		return $entry instanceof Extra_Product_Type ? $entry : null;
	}

	/**
	 * Registered type ids, without `none`.
	 *
	 * @return string[]
	 */
	public static function ids(): array {
		return Extensions::registry( 'extra_product_types' )->ids();
	}

	/**
	 * First registered free type id, or '' when none is registered.
	 *
	 * @return string
	 */
	public static function free_id(): string {
		foreach ( self::ids() as $id ) {
			if ( self::is_free( $id ) ) {
				return (string) $id;
			}
		}

		return '';
	}

	/**
	 * @param mixed $type Stored type value.
	 * @return bool
	 */
	public static function is_extra( $type ): bool {
		return null !== self::get( $type );
	}

	/**
	 * @param mixed $type Stored type value.
	 * @return bool
	 */
	public static function is_free( $type ): bool {
		$entry = self::get( $type );

		return null !== $entry && $entry->is_free();
	}

	/**
	 * @param mixed $type Stored type value.
	 * @return bool
	 */
	public static function is_optional( $type ): bool {
		$entry = self::get( $type );

		return null !== $entry && $entry->is_optional();
	}

	/**
	 * @param mixed $type Stored type value.
	 * @return string
	 */
	public static function css_modifier( $type ): string {
		$entry = self::get( $type );

		return null !== $entry ? $entry->css_modifier() : '';
	}
}
