<?php

namespace Revenue\Includes\Extensions\Trigger_Types;

use Revenue\Includes\Extensions\Contracts\Trigger_Type;

defined( 'ABSPATH' ) || exit;

/**
 * Shared defaults for the built-in trigger types.
 */
abstract class Abstract_Trigger_Type implements Trigger_Type {

	public function includes_owned_products( array $selected_ids, string $campaign_type ): bool {
		return false;
	}

	public function stores_include_rows(): bool {
		return true;
	}

	public function row_item_type(): string {
		return '';
	}

	public function default_selection(): string {
		return '';
	}

	/**
	 * @param int[] $context_ids   Active IDs.
	 * @param int[] $candidate_ids Candidate IDs.
	 */
	protected function intersects( array $context_ids, array $candidate_ids ): bool {
		return ! empty( $candidate_ids ) && ! empty( array_intersect( $context_ids, $candidate_ids ) );
	}
}
