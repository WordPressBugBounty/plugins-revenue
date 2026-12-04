<?php

namespace Revenue\Includes\Extensions\Template_Presets;

use Revenue\Includes\Extensions\Extensions;
use Revenue\Includes\Extensions\Contracts\Template_Preset;
use Revenue\Includes\Templates\Template_Locator;

defined( 'ABSPATH' ) || exit;

/**
 * Lookups over the `template_presets` registry. An unregistered id is not a grid.
 */
final class Presets {

	public const PRO_TEMPLATE_LOCKS = array(
		'volume_discount'            => array(
			'volume_discount_bxgy_style' => array(
				'registry' => 'volume_offer_types',
				'id'       => 'buy_x_get_y',
			),
			'mixed_volume_discount'      => array(
				'registry' => 'volume_offer_types',
				'id'       => 'mixed',
			),
		),
		'frequently_bought_together' => array(
			'fbt_grid_layout' => array(
				'registry' => 'template_presets',
				'id'       => 'fbt_grid_layout',
			),
		),
		'buy_x_get_y'                => array(
			'bxgy_grid_layout' => array(
				'registry' => 'template_presets',
				'id'       => 'bxgy_grid_layout',
			),
		),
		'mix_match_product'          => array(
			'wow_mix_match_sectioned' => array(
				'registry' => 'mix_match_pool_displays',
				'id'       => 'sectioned_list',
			),
		),
	);

	/**
	 * Free's built-in presets, skipping ids already registered. Order per type is the
	 * order the module map lists them, and the first one is the type's default.
	 *
	 * @return void
	 */
	public static function register_builtin(): void {
		$registry = Extensions::registry( 'template_presets' );

		foreach ( self::builtin_presets() as $preset ) {
			if ( ! $registry->has( $preset->id() ) ) {
				$registry->register( $preset->id(), $preset );
			}
		}
	}

	/**
	 * @param mixed $id Stored template id.
	 * @return Template_Preset|null
	 */
	public static function get( $id ): ?Template_Preset {
		if ( ! is_string( $id ) ) {
			return null;
		}

		$entry = Extensions::registry( 'template_presets' )->get( $id );

		return $entry instanceof Template_Preset ? $entry : null;
	}

	/**
	 * Grid check scoped to a type, so another type's grid id never counts.
	 *
	 * @param string $campaign_type Campaign type key.
	 * @param mixed  $id            Stored template id.
	 * @return bool
	 */
	public static function is_grid( string $campaign_type, $id ): bool {
		$entry = self::get( $id );

		return null !== $entry && $campaign_type === $entry->campaign_type() && $entry->is_grid();
	}

	/**
	 * Template part that renders the preset's layout. Falls back to the type's default part
	 * for an unregistered id, another type's id, or a preset that names none.
	 *
	 * @param string $campaign_type Campaign type key.
	 * @param mixed  $id            Stored template id.
	 * @param string $default_part  Part used when the preset doesn't supply one.
	 * @return string
	 */
	public static function layout_part( string $campaign_type, $id, string $default_part ): string {
		$entry = self::get( $id );

		if ( null === $entry || $campaign_type !== $entry->campaign_type() ) {
			return $default_part;
		}

		$part = $entry->layout_part();

		return '' !== $part && '' !== Template_Locator::get_part_path( $part ) ? $part : $default_part;
	}

	/**
	 * Preset ids for a campaign type, in registration order.
	 *
	 * @param string $campaign_type Campaign type key.
	 * @return string[]
	 */
	public static function ids_for_type( string $campaign_type ): array {
		$ids = array();
		foreach ( Extensions::registry( 'template_presets' )->all() as $id => $entry ) {
			if ( $entry instanceof Template_Preset && $campaign_type === $entry->campaign_type() ) {
				$ids[] = (string) $id;
			}
		}

		return $ids;
	}

	/**
	 * Whether a preset id is registered for the campaign type.
	 *
	 * @param string $campaign_type Campaign type key.
	 * @param mixed  $id            Stored template id.
	 * @return bool
	 */
	public static function type_has( string $campaign_type, $id ): bool {
		$entry = self::get( $id );

		return null !== $entry && $campaign_type === $entry->campaign_type();
	}

	/**
	 * @return Template_Preset[]
	 */
	private static function builtin_presets(): array {
		$table = array(
			'volume_discount'            => array( 'classic_volume_discount', 'range_quantity_discount' ),
			'buy_x_get_y'                => array( 'bxgy_list_layout', 'bxgy_with_free_shipping', 'bxgy_combine_product_discount' ),
			'frequently_bought_together' => array( 'classic_fbt', 'fbt_with_gift', 'fbt_modern_layout', 'fbt_amazon_template', 'fbt_classic_layout' ),
		);

		// Physical files, where a preset isn't template1. Mirrors the module map's template_file_map.
		$files = array();

		$parts = array();

		$presets = array();
		foreach ( $table as $campaign_type => $ids ) {
			foreach ( $ids as $id ) {
				$presets[] = new Preset( $id, $campaign_type, $files[ $id ] ?? 'template1', false, $parts[ $id ] ?? '' );
			}
		}

		return $presets;
	}
}
