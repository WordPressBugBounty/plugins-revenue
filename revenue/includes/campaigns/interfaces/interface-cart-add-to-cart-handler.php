<?php
/**
 * Campaign add-to-cart handler contract.
 *
 * @package Revenue\Includes\Campaigns\Interfaces
 */

namespace Revenue\Includes\Campaigns\Interfaces;

defined( 'ABSPATH' ) || exit;

/**
 * Defines campaign-owned add-to-cart behavior.
 */
interface Cart_Add_To_Cart_Handler {
	/**
	 * Add campaign-specific items to the WooCommerce cart.
	 *
	 * @param array $context Normalized add-to-cart context.
	 * @return mixed|\WP_Error
	 */
	public function add_campaign_to_cart( array $context );
}
