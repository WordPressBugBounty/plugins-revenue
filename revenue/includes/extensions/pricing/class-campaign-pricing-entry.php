<?php
/**
 * Campaign Pricing Entry Point.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Extensions\Pricing;

use Revenue\Includes\Utils\Campaign_Pricing_Util;

defined( 'ABSPATH' ) || exit;

/**
 * Single entry point for all campaign discount calculations.
 *
 * Free's own types (percentage, free, no_discount) are priced here.
 * Everything else goes through `revenue_campaign_price` so extensions
 * can handle it.
 */
final class Campaign_Pricing_Entry {

	/**
	 * Free's built-in discount types.
	 *
	 * @var array<string, true>
	 */
	private static $free_types = array(
		'percentage'  => true,
		'free'        => true,
		'no_discount' => true,
	);

	/**
	 * Calculate the offered price for a campaign discount.
	 *
	 * @param float  $base_price     Base price before discount.
	 * @param string $discount_type  Discount type slug.
	 * @param float  $discount_value Discount magnitude.
	 * @return float Offered price, always >= 0.
	 */
	public static function calculate( float $base_price, string $discount_type, float $discount_value ): float {
		$type  = sanitize_key( $discount_type );
		$value = max( 0.0, $discount_value );

		if ( 'no_discount' === $type ) {
			return max( 0.0, $base_price );
		}

		if ( isset( self::$free_types[ $type ] ) ) {
			return self::calculate_free_type( $base_price, $type, $value );
		}

		$type = self::get_aliases()[ $type ] ?? $type;
		$args = array(
			'base_price'     => $base_price,
			'discount_type'  => $type,
			'discount_value' => $value,
		);

		$result = apply_filters( 'revenue_campaign_price', null, $args );

		if ( null !== $result ) {
			return max( 0.0, (float) $result );
		}

		return max( 0.0, $base_price );
	}

	/**
	 * Does anything price this discount type. Free's own types always are, the rest need
	 * a `revenue_campaign_price` callback that answers.
	 *
	 * @param string $discount_type Discount type slug or alias.
	 * @return bool
	 */
	public static function is_priced( string $discount_type ): bool {
		$type = sanitize_key( $discount_type );
		$type = self::get_aliases()[ $type ] ?? $type;

		if ( isset( self::$free_types[ $type ] ) ) {
			return true;
		}

		$args = array(
			'base_price'     => 100.0,
			'discount_type'  => $type,
			'discount_value' => 1.0,
		);

		return null !== apply_filters( 'revenue_campaign_price', null, $args );
	}

	/**
	 * Build the "Save ..." label for a discount type.
	 *
	 * Free's own types are handled here. Everything else goes through
	 * `revenue_campaign_save_text`. Unknown types get an empty label.
	 *
	 * @param string           $discount_type  Discount type slug.
	 * @param float|int|string $discount_value Raw discount value, as stored.
	 * @param float|int|string $base_price     Price the discount applies to.
	 * @param string           $save_text      Save text template with {discount_value}.
	 * @return string
	 */
	public static function save_text( string $discount_type, $discount_value, $base_price, string $save_text ): string {
		$type = sanitize_key( $discount_type );

		if ( 'percentage' === $type ) {
			return Campaign_Pricing_Util::is_free_discount( $type, (float) $discount_value )
				? __( 'Free', 'revenue' )
				: revenue()->get_modified_text( $save_text, $discount_value . '%', true );
		}

		if ( isset( self::$free_types[ $type ] ) ) {
			return '';
		}

		$args = array(
			'base_price'     => $base_price,
			'discount_type'  => $type,
			'discount_value' => $discount_value,
			'save_text'      => $save_text,
		);

		return (string) apply_filters( 'revenue_campaign_save_text', '', $args );
	}

	/**
	 * Price free's own discount types.
	 *
	 * @param float  $base_price Base price.
	 * @param string $type       Sanitized type.
	 * @param float  $value      Sanitized value.
	 * @return float
	 */
	private static function calculate_free_type( float $base_price, string $type, float $value ): float {
		if ( 'free' === $type ) {
			return 0.0;
		}

		// percentage
		if ( $base_price <= 0 ) {
			return max( 0.0, $base_price );
		}

		return max( 0.0, $base_price * ( 1 - ( $value / 100 ) ) );
	}

	/**
	 * Register free's built-in discount types on the revenue_discount_types filter.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'revenue_discount_types', array( __CLASS__, 'add_free_types' ), 5 );
	}

	/**
	 * Add free's discount types to the list.
	 *
	 * @param array $types Existing types.
	 * @return array
	 */
	public static function add_free_types( array $types ): array {
		$types['percentage'] = array(
			'label'    => __( 'Percentage', 'revenue' ),
			'is_fixed' => false,
		);

		$types['free'] = array(
			'label'    => __( 'Free', 'revenue' ),
			'is_fixed' => false,
		);

		$types['no_discount'] = array(
			'label'    => __( 'No Discount', 'revenue' ),
			'is_fixed' => false,
			'aliases'  => array( 'none' ),
		);

		return $types;
	}

	/**
	 * Get all registered discount types.
	 *
	 * @return array
	 */
	public static function get_discount_types(): array {
		return apply_filters( 'revenue_discount_types', array() );
	}

	/**
	 * Is the type a fixed amount (line-level) type.
	 *
	 * @param string $type Discount type slug.
	 * @return bool
	 */
	public static function is_fixed( string $type ): bool {
		return self::has_flag( $type, 'is_fixed' );
	}

	/**
	 * Does the type set the final price, so a value of 0 is a real offer.
	 *
	 * @param string $type Discount type slug.
	 * @return bool
	 */
	public static function sets_price( string $type ): bool {
		return self::has_flag( $type, 'sets_price' );
	}

	/**
	 * Map of legacy type alias to registered type slug.
	 *
	 * @return array<string, string>
	 */
	public static function get_aliases(): array {
		$map = array();

		foreach ( self::get_discount_types() as $slug => $definition ) {
			foreach ( (array) ( $definition['aliases'] ?? array() ) as $alias ) {
				$map[ $alias ] = $slug;
			}
		}

		return $map;
	}

	/**
	 * Read a boolean flag from the type's registry definition.
	 *
	 * @param string $type Discount type slug.
	 * @param string $flag Definition key.
	 * @return bool
	 */
	private static function has_flag( string $type, string $flag ): bool {
		$types = self::get_discount_types();

		return ! empty( $types[ $type ][ $flag ] );
	}
}
