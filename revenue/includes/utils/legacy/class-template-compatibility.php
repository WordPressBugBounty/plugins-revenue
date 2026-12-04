<?php
/**
 * Shared legacy template ID resolution.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils\Legacy;

defined( 'ABSPATH' ) || exit;

/**
 * Maps legacy template tokens to v3 template presets.
 */
class Template_Compatibility {

	/**
	 * Resolve a v3 template preset from legacy meta and row data.
	 *
	 * @param array  $set_props Campaign properties.
	 * @param array  $meta      Bulk-loaded meta.
	 * @param string $default   Fallback preset ID.
	 * @param array  $legacy_map Legacy token => v3 preset map.
	 * @return string
	 */
	public static function resolve( array $set_props, array $meta, string $default, array $legacy_map = array() ): string {
		$candidates = array(
			sanitize_key( (string) ( $set_props['template_id'] ?? '' ) ),
			sanitize_key( (string) Campaign_Compatibility::get_meta_single( $meta, 'activeTemplate', '' ) ),
			sanitize_key( (string) Campaign_Compatibility::get_meta_single( $meta, 'campaign_builder_view', '' ) ),
		);

		$presets = array_values( array_filter( array_map( 'sanitize_key', $legacy_map ) ) );

		foreach ( $candidates as $legacy_token ) {
			if ( '' === $legacy_token ) {
				continue;
			}
			if ( isset( $legacy_map[ $legacy_token ] ) ) {
				return sanitize_key( (string) $legacy_map[ $legacy_token ] );
			}
			if ( in_array( $legacy_token, $presets, true ) ) {
				return $legacy_token;
			}
		}

		return sanitize_key( $default );
	}
}
