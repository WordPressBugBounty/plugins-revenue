<?php

namespace Revenue\Includes\Extensions\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional tier resolution supplied by a volume offer extension.
 *
 * Separate from Volume_Offer_Type so existing simple offer extensions remain compatible.
 */
interface Volume_Tier_Resolver {

	/**
	 * Resolve a tier to an available leaf offer type.
	 *
	 * @param array $tier Tier payload.
	 * @return string
	 */
	public function resolve_tier_type( array $tier ): string;
}
