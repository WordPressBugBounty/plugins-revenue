<?php

namespace Revenue\Includes\Extensions\Volume_Offer_Types;

use Revenue\Includes\Extensions\Contracts\Volume_Offer_Type;

defined( 'ABSPATH' ) || exit;

/**
 * Range: a quantity band per tier, the shopper picks within it.
 */
final class Range_Offer implements Volume_Offer_Type {

	public function id(): string {
		return 'range';
	}

	public function is_buy_x_get_y(): bool {
		return false;
	}

	public function is_range(): bool {
		return true;
	}

	public function is_mixed(): bool {
		return false;
	}
}
