<?php

namespace Revenue\Includes\Extensions\Volume_Offer_Types;

use Revenue\Includes\Extensions\Extensions;
use Revenue\Includes\Extensions\Contracts\Volume_Offer_Type;
use Revenue\Includes\Extensions\Contracts\Volume_Tier_Resolver;

defined( 'ABSPATH' ) || exit;

/**
 * Lookups over the `volume_offer_types` registry. An unregistered type prices like classic.
 */
final class Offers {

	/**
	 * Free's built-in types, skipping ids already registered.
	 *
	 * @return void
	 */
	public static function register_builtin(): void {
		$registry = Extensions::registry( 'volume_offer_types' );

		foreach ( array( new Classic_Offer(), new Range_Offer() ) as $type ) {
			if ( ! $registry->has( $type->id() ) ) {
				$registry->register( $type->id(), $type );
			}
		}
	}

	/**
	 * @param mixed $type Stored type value.
	 * @return Volume_Offer_Type|null
	 */
	public static function get( $type ): ?Volume_Offer_Type {
		$type  = self::normalize( (string) $type );
		$entry = Extensions::registry( 'volume_offer_types' )->get( $type );

		if ( ! $entry instanceof Volume_Offer_Type || $entry->id() !== $type ) {
			return null;
		}

		// The reserved composite key and any other mixed entries require operational dispatch.
		if ( ( 'mixed' === $type || $entry->is_mixed() ) && ! $entry instanceof Volume_Tier_Resolver ) {
			return null;
		}

		return $entry;
	}

	/**
	 * @param mixed $type Resolved type value.
	 * @return bool
	 */
	public static function is_buy_x_get_y( $type ): bool {
		$entry = self::get( $type );

		return null !== $entry && $entry->is_buy_x_get_y();
	}

	/**
	 * @param mixed $type Resolved type value.
	 * @return bool
	 */
	public static function is_range( $type ): bool {
		$entry = self::get( $type );

		return null !== $entry && $entry->is_range();
	}

	/**
	 * @param mixed $type Resolved type value.
	 * @return bool
	 */
	public static function is_mixed( $type ): bool {
		$entry = self::get( $type );

		return null !== $entry && $entry->is_mixed();
	}

	/**
	 * Type a tier prices by. Extensions may supply their own tier resolution.
	 *
	 * @param string $selected_offer_type Campaign selectedOfferType value.
	 * @param array  $tier                Tier payload.
	 * @return string
	 */
	public static function resolve_tier_type( string $selected_offer_type, array $tier ): string {
		$selected = self::normalize( $selected_offer_type );
		$entry    = self::get( $selected );

		if ( $entry instanceof Volume_Tier_Resolver ) {
			return $entry->resolve_tier_type( $tier );
		}

		return '' !== $selected ? $selected : 'classic';
	}

	/**
	 * @param string $type Raw type value.
	 * @return string
	 */
	private static function normalize( string $type ): string {
		$type = sanitize_key( $type );

		return 'fixed' === $type ? 'classic' : $type;
	}
}
