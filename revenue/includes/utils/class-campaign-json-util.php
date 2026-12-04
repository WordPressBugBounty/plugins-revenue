<?php
/**
 * Campaign JSON utility helpers.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Pure helpers for JSON-backed campaign columns.
 */
class Campaign_JSON_Util {

	/**
	 * JSON-backed columns in the campaigns table.
	 *
	 * @return string[]
	 */
	public static function json_columns(): array {
		return array( 'campaign_version', 'placement_settings', 'design_settings', 'campaign_settings', 'text_settings', 'countdown_settings' );
	}

	/**
	 * Prepare JSON values for DB writes using available columns.
	 *
	 * @param array $args Incoming campaign args.
	 * @param array $available_columns Columns available in the DB table.
	 * @return array
	 */
	public static function prepare_table_json_columns( array $args, array $available_columns ): array {
		$prepared = array();
		foreach ( self::json_columns() as $column ) {
			if ( ! in_array( $column, $available_columns, true ) || ! array_key_exists( $column, $args ) ) {
				continue;
			}

			$prepared[ $column ] = is_array( $args[ $column ] )
				? wp_json_encode( $args[ $column ] )
				: sanitize_text_field( $args[ $column ] );
		}

		return $prepared;
	}

	/**
	 * Decode JSON-backed columns in campaign response payload.
	 *
	 * @param array $campaign Campaign row payload.
	 * @return array
	 */
	public static function decode_campaign_json_columns( array $campaign ): array {
		foreach ( self::json_columns() as $column ) {
			if ( isset( $campaign[ $column ] ) && ! is_null( $campaign[ $column ] ) ) {
				$decoded             = json_decode( $campaign[ $column ], true );
				$campaign[ $column ] = ( null !== $decoded ) ? $decoded : $campaign[ $column ];
			}
		}

		// Rows saved before the minutes-only rule can still carry days and hours.
		if ( isset( $campaign['countdown_settings'] ) && is_array( $campaign['countdown_settings'] ) ) {
			$campaign['countdown_settings'] = Countdown_Settings_Util::collapse_to_minutes( $campaign['countdown_settings'] );
		}

		return $campaign;
	}
}
