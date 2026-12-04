<?php
/**
 * FBT main product options.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Extensions\Pricing;

defined( 'ABSPATH' ) || exit;

/**
 * Free prices FBT main products at their own price and never requires them. Discounting
 * them with the offer, or requiring them, is an option an extension lists on
 * `revenue_fbt_main_product_options`. A stored option nobody lists is price-moving, so
 * `Registry_Validator` takes the campaign off.
 */
final class Fbt_Main_Products {

	public const DISCOUNTED = 'discounted';
	public const REQUIRED   = 'required';

	/**
	 * Campaign setting that stores each option.
	 *
	 * @var array<string,string>
	 */
	private const SETTINGS = array(
		self::DISCOUNTED => 'offer_on_main_products_enabled',
		self::REQUIRED   => 'main_products_required_enabled',
	);

	/**
	 * Options something listed.
	 *
	 * @return string[]
	 */
	public static function available(): array {
		$options = array_intersect( array_keys( self::SETTINGS ), (array) apply_filters( 'revenue_fbt_main_product_options', array() ) );
		$hooks   = array(
			self::DISCOUNTED => array( 'revenue_fbt_template_data', 'revenue_fbt_cart_item_price' ),
			self::REQUIRED   => array( 'revenue_fbt_template_data', 'revenue_fbt_cart_main_required', 'revenue_fbt_cart_main_present', 'revenue_fbt_cart_quantity_updated' ),
		);

		// Availability requires an implementation, not just an option advertised by an add-on.
		return array_values(
			array_filter(
				$options,
				static function ( $option ) use ( $hooks ) {
					foreach ( $hooks[ $option ] as $hook ) {
						if ( ! has_filter( $hook ) ) {
							return false;
						}
					}
					return true;
				}
			)
		);
	}

	/**
	 * @param string $option Option id.
	 * @return bool
	 */
	public static function is_available( string $option ): bool {
		return in_array( $option, self::available(), true );
	}

	/**
	 * Is the option stored as on and available.
	 *
	 * @param array  $settings     Campaign settings.
	 * @param string $option       Option id.
	 * @param bool   $when_missing Stored value when the setting is missing.
	 * @return bool
	 */
	public static function is_on( array $settings, string $option, bool $when_missing = false ): bool {
		$key = self::SETTINGS[ $option ] ?? '';
		if ( '' === $key ) {
			return false;
		}

		return self::truthy( $settings[ $key ] ?? $when_missing ) && self::is_available( $option );
	}

	/**
	 * Option stored under a campaign setting key.
	 *
	 * @param string $key Setting key.
	 * @return string Option id, empty when the key isn't one.
	 */
	public static function option_for_setting( string $key ): string {
		$option = array_search( $key, self::SETTINGS, true );

		return false === $option ? '' : $option;
	}

	/**
	 * @param mixed $value Stored flag.
	 * @return bool
	 */
	public static function truthy( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return 1 === (int) $value;
		}

		if ( is_string( $value ) ) {
			return in_array( strtolower( trim( $value ) ), array( '1', 'true', 'yes', 'on' ), true );
		}

		return false;
	}
}
