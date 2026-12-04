<?php

namespace Revenue\Includes\Extensions\Mix_Match_Rules;

use Revenue\Includes\Extensions\Extensions;
use Revenue\Includes\Extensions\Contracts\Mix_Match_Rule;
use Revenue\Includes\Extensions\Contracts\Mix_Match_Section_Pricing;

defined( 'ABSPATH' ) || exit;

/**
 * Lookups over the `mix_match_rules` registry. An unregistered value is not a rule.
 */
final class Rules {

	/**
	 * Free's built-in rules, skipping ids already registered.
	 *
	 * @return void
	 */
	public static function register_builtin(): void {
		$registry = Extensions::registry( 'mix_match_rules' );

		$rules = array(
			new Global_Mode(),
			new Tier_Mode(),
			new Specific_Mode(),
			new No_Discount_Rule(),
			new Single_Rule(),
			new Combined_Rule(),
		);

		foreach ( $rules as $rule ) {
			if ( ! $registry->has( $rule->id() ) ) {
				$registry->register( $rule->id(), $rule );
			}
		}
	}

	/**
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'revenue_campaign_template_slot_part', array( __CLASS__, 'template_slot_part' ), 10, 3 );
	}

	/**
	 * Claim a template slot for the rule named in the slot data.
	 *
	 * @param string|null $part Part claimed so far.
	 * @param string      $slot Slot name.
	 * @param array       $data View data for the slot.
	 * @return string|null
	 */
	public static function template_slot_part( $part, string $slot, array $data ) {
		$entry = self::get( $data['rule_id'] ?? null );

		return null !== $entry ? ( $entry->template_part( $slot ) ?? $part ) : $part;
	}

	/**
	 * @param mixed $id Stored value.
	 * @return Mix_Match_Rule|null
	 */
	public static function get( $id ): ?Mix_Match_Rule {
		if ( ! is_string( $id ) ) {
			return null;
		}

		$registry = Extensions::registry( 'mix_match_rules' );
		if ( ! $registry->has( 'global' ) ) {
			self::register_builtin();
		}

		$entry = $registry->get( $id );

		return $entry instanceof Mix_Match_Rule ? $entry : null;
	}

	/**
	 * Entry for a `discount_type` mode, or null for anything else.
	 *
	 * @param mixed $mode Stored `discount_type`.
	 * @return Mix_Match_Rule|null
	 */
	public static function mode( $mode ): ?Mix_Match_Rule {
		$entry = self::get( $mode );

		return null !== $entry && $entry->is_discount_mode() ? $entry : null;
	}

	/**
	 * Entry for a `discount_rule.type` value, or null for anything else.
	 *
	 * @param mixed $type Stored `discount_rule.type`.
	 * @return Mix_Match_Rule|null
	 */
	public static function rule_type( $type ): ?Mix_Match_Rule {
		$entry = self::get( $type );

		return null !== $entry && ! $entry->is_discount_mode() ? $entry : null;
	}

	/**
	 * @param mixed $mode Stored `discount_type`.
	 * @return bool
	 */
	public static function is_tier_mode( $mode ): bool {
		$entry = self::mode( $mode );

		return null !== $entry && $entry->is_tiered();
	}

	/**
	 * @param mixed $mode Stored `discount_type`.
	 * @return bool
	 */
	public static function is_specific_mode( $mode ): bool {
		$entry = self::mode( $mode );

		return null !== $entry && $entry->is_per_section();
	}

	/**
	 * @param mixed $type Stored `discount_rule.type`.
	 * @return bool
	 */
	public static function is_single_type( $type ): bool {
		$entry = self::rule_type( $type );

		return null !== $entry && $entry->is_single();
	}

	/**
	 * @param mixed $type Stored `discount_rule.type`.
	 * @return bool
	 */
	public static function is_tiered_type( $type ): bool {
		$entry = self::rule_type( $type );

		return null !== $entry && $entry->is_tiered();
	}

	/**
	 * @param mixed $type Stored `discount_rule.type`.
	 * @return bool
	 */
	public static function is_per_section_type( $type ): bool {
		$entry = self::rule_type( $type );

		return null !== $entry && $entry->is_per_section();
	}

	/**
	 * Section pricing for a `discount_rule.type` value, or null when the rule does not price by section.
	 *
	 * @param mixed $type Stored `discount_rule.type`.
	 * @return Mix_Match_Section_Pricing|null
	 */
	public static function section_pricing( $type ): ?Mix_Match_Section_Pricing {
		$entry = self::rule_type( $type );

		return $entry instanceof Mix_Match_Section_Pricing ? $entry : null;
	}

	/**
	 * @param mixed $type Stored `discount_rule.type`.
	 * @return bool
	 */
	public static function has_range_ceiling_type( $type ): bool {
		$entry = self::rule_type( $type );

		return null !== $entry && $entry->has_range_ceiling();
	}
}
