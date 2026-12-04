<?php
/**
 * Wow Bundle product type registration.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Products;

use Revenue\Includes\Products\Wow_Bundle\WC_Product_Wow_Bundle;
use Revenue\Includes\Products\Wow_Bundle\WC_Product_Wow_Bundle_Data_Store_CPT;
use Revenue\Includes\Products\Wow_Mix_Match\WC_Product_Wow_Mix_Match;
use Revenue\Includes\Products\Wow_Mix_Match\WC_Product_Wow_Mix_Match_Data_Store_CPT;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `wow_bundle` and `wow_mix_match` product types with WooCommerce.
 *
 * One class for both types: every filter below is a list filter, and two registrars would race on the same arrays.
 *
 * `init()` runs from revenue.php at file scope, not `Init::init_classes()`: a product loaded before the `woocommerce_product_class` filter exists comes back as `WC_Product_Simple` and, if saved, rewrites derived price meta.
 *
 * @see docs/campaigns/bundle-product/README.md Part C and Part E.
 */
class Product_Type_Registrar {

	/**
	 * Product type slug.
	 *
	 * Lives here, not on WC_Product_Wow_Bundle, so comparing slugs doesn't autoload a `\WC_Product` subclass.
	 *
	 * @var string
	 */
	const PRODUCT_TYPE = 'wow_bundle';

	/**
	 * Option that records the Wow Bundle `product_type` term having been created.
	 *
	 * Avoids a term query on every request; the option is autoloaded.
	 *
	 * @var string
	 */
	const TERM_READY_OPTION = 'revenue_wow_bundle_term_ready';

	/**
	 * Wow Mix Match product type slug.
	 *
	 * A sibling of `PRODUCT_TYPE` because that one is read from many call sites.
	 *
	 * @var string
	 */
	const MIX_MATCH_PRODUCT_TYPE = 'wow_mix_match';

	/**
	 * Option that records the Wow Mix Match `product_type` term having been created.
	 *
	 * One flag per type: a site that already latched the bundle's flag must still get this term created.
	 *
	 * @var string
	 */
	const MIX_MATCH_TERM_READY_OPTION = 'revenue_wow_mix_match_term_ready';

	/**
	 * Every product type this plugin registers, and what each one needs.
	 *
	 * The single place a new type is added. No label here: an early `__()` makes WordPress 6.7+ emit a `_load_textdomain_just_in_time` notice.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function product_types() {
		return array(
			self::PRODUCT_TYPE           => array(
				'class'       => WC_Product_Wow_Bundle::class,
				'data_store'  => WC_Product_Wow_Bundle_Data_Store_CPT::class,
				'term_option' => self::TERM_READY_OPTION,
			),
			self::MIX_MATCH_PRODUCT_TYPE => array(
				'class'       => WC_Product_Wow_Mix_Match::class,
				'data_store'  => WC_Product_Wow_Mix_Match_Data_Store_CPT::class,
				'term_option' => self::MIX_MATCH_TERM_READY_OPTION,
			),
		);
	}

	/**
	 * Every product type slug this plugin registers.
	 *
	 * Public so other classes (e.g. `Product_Admin_Panels`) can iterate it while `product_types()` stays private.
	 *
	 * @return string[]
	 */
	public static function registered_types() {
		return array_keys( self::product_types() );
	}

	/**
	 * Translated labels for the product-data dropdown, keyed by type slug.
	 *
	 * Separate from `product_types()` so nothing before `init` touches `__()`. Callers must run after `init`.
	 *
	 * @return array<string, string>
	 */
	public static function type_labels() {
		return array(
			self::PRODUCT_TYPE           => __( 'Bundle Product', 'revenue' ),
			self::MIX_MATCH_PRODUCT_TYPE => __( 'Mix Match Product', 'revenue' ),
		);
	}

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'woocommerce_product_class', array( __CLASS__, 'filter_product_class' ), 10, 2 );
		add_filter( 'product_type_selector', array( __CLASS__, 'filter_product_type_selector' ) );
		add_filter( 'woocommerce_data_stores', array( __CLASS__, 'filter_data_stores' ) );
		add_action( 'init', array( __CLASS__, 'maybe_create_product_type_term' ), 6 );
	}

	/**
	 * Resolve `wow_bundle` to the Wow Bundle product class.
	 *
	 * Covers `wc_get_product()`, but not the Products REST controllers with a `type`; the class alias from `Product_Types_Bootstrap::alias_product_classes()` covers those.
	 *
	 * @param string $classname    Class name WooCommerce resolved from the naming convention.
	 * @param string $product_type Product type slug.
	 * @return string
	 */
	public static function filter_product_class( $classname, $product_type ) {

		$types = self::product_types();

		if ( isset( $types[ $product_type ] ) ) {
			return $types[ $product_type ]['class'];
		}

		return $classname;
	}

	/**
	 * Add Wow Bundle to the list of product types.
	 *
	 * Registered unconditionally: the dropdown, list-table filter and REST `type` enum all read this list.
	 *
	 * @param array $types Product types, keyed by slug.
	 * @return array
	 */
	public static function filter_product_type_selector( $types ) {

		foreach ( self::type_labels() as $slug => $label ) {
			$types[ $slug ] = $label;
		}

		return $types;
	}

	/**
	 * Register the Wow Bundle CPT data store.
	 *
	 * No `class_exists()` guard on purpose: `WC_Data_Store` throws for an unresolvable name, and a guard would hide that.
	 *
	 * @param array $stores Object type to data store class name map.
	 * @return array
	 */
	public static function filter_data_stores( $stores ) {

		foreach ( self::product_types() as $slug => $definition ) {
			$stores[ 'product-' . $slug ] = $definition['data_store'];
		}

		return $stores;
	}

	/**
	 * Create each registered type's term in the `product_type` taxonomy if it is missing.
	 *
	 * Runs on `init` priority 6, after WooCommerce registers `product_type` at 5 (migrations run too early). Only a convenience: `wp_set_object_terms()` creates a missing term itself.
	 *
	 * @return void
	 */
	public static function maybe_create_product_type_term() {

		if ( ! taxonomy_exists( 'product_type' ) ) {
			return;
		}

		foreach ( self::product_types() as $slug => $definition ) {

			if ( 'yes' === get_option( $definition['term_option'] ) ) {
				continue;
			}

			if ( ! get_term_by( 'slug', $slug, 'product_type' ) ) {

				$result = wp_insert_term( $slug, 'product_type' );

				// Anything other than "already there" is a real failure: leave the flag unset so the next request retries.
				if ( is_wp_error( $result ) && 'term_exists' !== $result->get_error_code() ) {
					continue;
				}
			}

			update_option( $definition['term_option'], 'yes', true );
		}
	}
}
