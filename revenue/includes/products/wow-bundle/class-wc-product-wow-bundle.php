<?php
/**
 * Wow Bundle product object.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Products\Wow_Bundle;

use Revenue\Includes\Products\Product_Type_Registrar;

defined( 'ABSPATH' ) || exit;

/**
 * Wow Bundle product type: product identity only, linked 1:1 to a `bundle_product` campaign row.
 *
 * Contents and settings live on the campaign row. See docs/campaigns/bundle-product/README.md (Part B).
 */
class WC_Product_Wow_Bundle extends \WC_Product {

	/**
	 * Product type slug, aliased from Product_Type_Registrar so callers skip autoloading this class.
	 *
	 * @var string
	 */
	const PRODUCT_TYPE = Product_Type_Registrar::PRODUCT_TYPE;

	/**
	 * Type this object was loaded against, so save() can bail if the product is no longer `wow_bundle`.
	 *
	 * @var string
	 */
	protected $data_store_type = self::PRODUCT_TYPE;

	/**
	 * Runtime cache for the linked campaign, never persisted. Dropped on clone.
	 *
	 * @var array|null
	 */
	protected $campaign_cache = null;

	/**
	 * Constructor.
	 *
	 * @param \WC_Product|int|object $product Product object or ID.
	 */
	public function __construct( $product = 0 ) {

		// Constructed around an already-loaded product of a different type: remember the real
		// type so save() can refuse to write. Loading by ID always matches, by definition.
		if ( $product instanceof \WC_Product && ! $product->is_type( self::PRODUCT_TYPE ) ) {
			$this->data_store_type = $product->get_type();
		}

		parent::__construct( $product );
	}

	/**
	 * Get internal type.
	 *
	 * @return string
	 */
	public function get_type() {
		return self::PRODUCT_TYPE;
	}

	/**
	 * Get the type this object was loaded against.
	 *
	 * @return string
	 */
	public function get_data_store_type() {
		return $this->data_store_type;
	}

	/**
	 * Save, unless this object no longer describes a Wow Bundle.
	 *
	 * @return int Product ID.
	 */
	public function save() {

		if ( $this->get_type() !== $this->get_data_store_type() ) {
			return $this->get_id();
		}

		return parent::save();
	}

	/**
	 * Refuse the next save().
	 *
	 * `woocommerce_admin_process_product_object` is an action, so a handler can't return false to stop the save.
	 *
	 * @param string $actual_type The type this post really has in the database.
	 * @return void
	 */
	public function block_save( $actual_type ) {
		$this->data_store_type = $actual_type;
	}

	/**
	 * Clone handler: drops the campaign cache so a duplicate does not inherit the source's link.
	 */
	public function __clone() {
		parent::__clone();
		$this->campaign_cache = null;
	}

	/**
	 * Whether the bundle can be purchased.
	 *
	 * Re-asserts the empty-price rule after core; a third-party `woocommerce_is_purchasable` filter can flip it.
	 *
	 * @return bool
	 */
	public function is_purchasable() {
		return parent::is_purchasable() && '' !== $this->get_price() && \Revenue\Includes\Campaigns\Campaign_Runnable::is_product_runnable( (int) $this->get_id() );
	}

	/**
	 * Catalog/archive loop button label.
	 *
	 * Not "Add to cart": the button navigates to the permalink.
	 *
	 * @return string
	 */
	public function add_to_cart_text() {

		if ( $this->is_purchasable() && $this->is_in_stock() ) {
			return apply_filters( 'woocommerce_product_add_to_cart_text', __( 'View bundle', 'revenue' ), $this );
		}

		return parent::add_to_cart_text();
	}

	/**
	 * Catalog/archive loop button aria-label description.
	 *
	 * Matches add_to_cart_text() so screen readers don't announce "Read more about".
	 *
	 * @return string
	 */
	public function add_to_cart_description() {

		if ( $this->is_purchasable() && $this->is_in_stock() ) {
			/* translators: %s: product title. */
			return apply_filters( 'woocommerce_product_add_to_cart_description', sprintf( __( 'View bundle: &ldquo;%s&rdquo;', 'revenue' ), $this->get_name() ), $this );
		}

		return parent::add_to_cart_description();
	}

	/**
	 * Deliberately not overridden: `$supports` lacks 'ajax_add_to_cart' and `add_to_cart_url()` is the permalink.
	 */
}
