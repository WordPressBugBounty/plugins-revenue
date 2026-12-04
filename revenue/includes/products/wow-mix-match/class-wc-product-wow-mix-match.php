<?php
/**
 * Wow Mix Match product object.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Products\Wow_Mix_Match;

use Revenue\Includes\Products\Product_Type_Registrar;

defined( 'ABSPATH' ) || exit;

/**
 * Wow Mix Match product type.
 *
 * Product post linked 1:1 to a `mix_match_product` campaign row. Not a bundle subclass:
 * contents are shopper-chosen, so `_price` is only a "from" baseline.
 */
class WC_Product_Wow_Mix_Match extends \WC_Product {

	/**
	 * Product type slug, also the data store suffix (`product-wow_mix_match`).
	 *
	 * @var string
	 */
	const PRODUCT_TYPE = Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE;

	/**
	 * Type this object was actually loaded against.
	 *
	 * Lets save() bail when the stored type is not `wow_mix_match`.
	 *
	 * @var string
	 */
	protected $data_store_type = self::PRODUCT_TYPE;

	/**
	 * Runtime cache for the linked campaign.
	 *
	 * Never persisted; dropped on clone so a duplicate is not linked to the source campaign.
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
	 * Save, unless this object no longer describes a Wow Mix Match.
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
	 * The admin process action cannot return false, so this vetoes an unsupported type conversion.
	 *
	 * @param string $actual_type The type this post really has in the database.
	 * @return void
	 */
	public function block_save( $actual_type ) {
		$this->data_store_type = $actual_type;
	}

	/**
	 * Clone handler: drops the campaign cache.
	 */
	public function __clone() {
		parent::__clone();
		$this->campaign_cache = null;
	}

	/**
	 * Whether the mix match can be purchased.
	 *
	 * An empty `_price` must never be buyable at 0, even if a filter flips core's check.
	 *
	 * @return bool
	 */
	public function is_purchasable() {
		return parent::is_purchasable() && '' !== $this->get_price() && \Revenue\Includes\Campaigns\Campaign_Runnable::is_product_runnable( (int) $this->get_id() );
	}

	/**
	 * Catalog/archive loop button label.
	 *
	 * "Select options" like variable products: items must be chosen on the product page first.
	 *
	 * @return string
	 */
	public function add_to_cart_text() {

		if ( $this->is_purchasable() && $this->is_in_stock() ) {
			return apply_filters( 'woocommerce_product_add_to_cart_text', __( 'Select options', 'revenue' ), $this );
		}

		return parent::add_to_cart_text();
	}

	/**
	 * Catalog/archive loop button aria-label description.
	 *
	 * Kept in sync with add_to_cart_text() for screen readers.
	 *
	 * @return string
	 */
	public function add_to_cart_description() {

		if ( $this->is_purchasable() && $this->is_in_stock() ) {
			/* translators: %s: product title. */
			return apply_filters( 'woocommerce_product_add_to_cart_description', sprintf( __( 'Select options for &ldquo;%s&rdquo;', 'revenue' ), $this->get_name() ), $this );
		}

		return parent::add_to_cart_description();
	}

	/**
	 * Advertise the minimum qualifying mix using WooCommerce's "From:" label.
	 *
	 * Numeric price getters remain the floor for REST consumers and catalog
	 * sorting; the selected mix determines the final cart price.
	 *
	 * @param string $price Optional price to render instead of the product's own.
	 * @return string
	 */
	public function get_price_html( $price = '' ) {

		// No floor price yet (empty pool or never synced): render like core, not a bare infinity sign.
		if ( '' === $this->get_price() ) {
			return parent::get_price_html( $price );
		}

		/* translators: %s: minimum qualifying mix and match price. */
		$price_html = sprintf( __( 'From: %s', 'revenue' ), wc_price( wc_get_price_to_display( $this ) ) );

		return wp_kses( apply_filters( 'woocommerce_get_price_html', $price_html . $this->get_price_suffix(), $this ), \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() );
	}
}
