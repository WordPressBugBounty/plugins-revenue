<?php
/**
 * Central registry for campaign legacy hydration.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Integrations\Legacy;

use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Utils\Legacy\Campaign_Compatibility;
use Revenue\Includes\Utils\Legacy\Placement_Compatibility;
use Revenue\Includes\Utils\Campaign_Placement;

defined( 'ABSPATH' ) || exit;

/**
 * Maps campaign types to legacy hydrator classes.
 */
class Legacy_Compatibility_Registry {

	/**
	 * Campaign type to hydrator class map.
	 *
	 * @var array<string, class-string>
	 */
	private const MAP = array(
		'normal_discount'            => Normal_Legacy_Compatibility::class,
		'volume_discount'            => Volume_Legacy_Compatibility::class,
		'buy_x_get_y'                => Buy_X_Get_Y_Legacy_Compatibility::class,
		'frequently_bought_together' => Frequently_Bought_Together_Legacy_Compatibility::class,
	);

	/**
	 * Hydrate campaign data through the type-specific legacy shim.
	 *
	 * @param array $set_props Campaign properties.
	 * @return array
	 */
	public static function hydrate( array $set_props ): array {
		$type = sanitize_key( (string) ( $set_props['campaign_type'] ?? '' ) );
		$map  = self::handlers();
		if ( '' === $type || ! isset( $map[ $type ] ) ) {
			return $set_props;
		}

		$handler = $map[ $type ];
		if ( ! method_exists( $handler, 'hydrate_campaign_data' ) ) {
			return $set_props;
		}

		$is_legacy   = ! Campaign_Compatibility::is_native_v3_campaign( $set_props );
		$campaign_id = (int) ( $set_props['id'] ?? 0 );
		$placements  = null;

		if ( $is_legacy && $campaign_id > 0 ) {
			$db   = Campaigns_DB::instance();
			$meta = $db->get_campaign_meta( $campaign_id );
			$meta = is_array( $meta ) ? $meta : array();

			$placements = Placement_Compatibility::hydrate_placement_settings(
				$campaign_id,
				$set_props,
				$meta,
				$db
			);
		}

		$set_props = $handler::hydrate_campaign_data( $set_props );

		if ( null !== $placements ) {
			$hydrated_placements = is_array( $set_props['placement_settings'] ?? null )
				? $set_props['placement_settings']
				: array();

			foreach ( $placements as $page => $settings ) {
				if ( ! is_array( $settings ) ) {
					continue;
				}

				$defaults = is_array( $hydrated_placements[ $page ] ?? null )
					? $hydrated_placements[ $page ]
					: array();

				$placements[ $page ] = array_replace( $defaults, $settings );
			}

			$set_props['placement_settings'] = $placements;
			$set_props['is_legacy']          = true;

			$grid_templates = array(
				'buy_x_get_y'                => 'bxgy_grid_layout',
				'frequently_bought_together' => 'fbt_grid_layout',
			);

			if ( isset( $grid_templates[ $type ] ) ) {
				$surface = Campaign_Placement::resolve_surface( $set_props );

				$builder_view = sanitize_key(
					(string) (
						$placements[ $surface ]['builder_view']
						?? Campaign_Compatibility::get_meta_single(
							$meta,
							'campaign_builder_view',
							''
						)
					)
				);

				if ( 'grid' === $builder_view ) {
					if (
						! isset( $set_props['design_settings'] )
						|| ! is_array( $set_props['design_settings'] )
					) {
						$set_props['design_settings'] = array();
					}

					$set_props['template_id']                    = $grid_templates[ $type ];
					$set_props['design_settings']['template_id'] = $grid_templates[ $type ];
				}
			}
		}

		return $set_props;
	}

	/**
	 * Registered campaign types.
	 *
	 * @return array<int, string>
	 */
	public static function registered_types(): array {
		return array_keys( self::handlers() );
	}

	/**
	 * Built-in map plus whatever extensions register on `revenue_legacy_compatibility_handlers`.
	 *
	 * @return array<string, class-string>
	 */
	private static function handlers(): array {
		return (array) apply_filters( 'revenue_legacy_compatibility_handlers', self::MAP );
	}
}
