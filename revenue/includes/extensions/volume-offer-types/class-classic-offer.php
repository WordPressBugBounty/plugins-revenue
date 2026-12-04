<?php

namespace Revenue\Includes\Extensions\Volume_Offer_Types;

use Revenue\Includes\Extensions\Contracts\Volume_Offer_Type;

defined( 'ABSPATH' ) || exit;

/**
 * Classic: a fixed quantity per tier.
 */
final class Classic_Offer implements Volume_Offer_Type {

	public function id(): string {
		return 'classic';
	}

	public function is_buy_x_get_y(): bool {
		return false;
	}

	public function is_range(): bool {
		return false;
	}

	public function is_mixed(): bool {
		return false;
	}
}
