<?php

namespace Revenue\Includes\Extensions\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A `volume_offer_types` registry entry: one way a volume campaign prices its tiers.
 * The id is the stored `selectedOfferType` / per-tier `mixedOfferType` value.
 */
interface Volume_Offer_Type extends Extension_Entry {

	/**
	 * Tier is "buy X, get Y free": fixed buy quantity, Y extra units at no charge.
	 */
	public function is_buy_x_get_y(): bool;

	/**
	 * Tier covers a min to max quantity range the shopper steps through.
	 */
	public function is_range(): bool;

	/**
	 * Each tier picks its own type instead of the campaign setting one for all.
	 */
	public function is_mixed(): bool;
}
