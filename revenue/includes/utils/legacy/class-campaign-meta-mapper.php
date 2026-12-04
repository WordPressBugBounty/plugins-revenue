<?php
/**
 * Shared legacy campaign meta mapping helpers.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils\Legacy;

defined( 'ABSPATH' ) || exit;

/**
 * Normalizes v2 meta/columns into v3 JSON shapes used by legacy hydrators.
 */
class Campaign_Meta_Mapper {

	/**
	 * Read a single meta value from bulk-loaded meta rows.
	 *
	 * @param array  $meta    Bulk loaded meta.
	 * @param string $key     Meta key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	public static function get_meta_single( array $meta, string $key, $default = '' ) {
		return Campaign_Compatibility::get_meta_single( $meta, $key, $default );
	}

	/**
	 * Hydrate and normalize placement_settings from meta or legacy columns.
	 *
	 * Maps v2 floating/popup display styles to v3 popup.
	 *
	 * @param array $set_props Campaign row payload.
	 * @param array $meta      Bulk-loaded campaign meta.
	 * @return array<string, array<string, mixed>>
	 */
	public static function hydrate_placement_settings( array $set_props, array $meta ): array {
		$campaign_id = (int) ( $set_props['id'] ?? 0 );
		$db          = \Revenue\Includes\DB\Campaigns_DB::instance();

		return Placement_Compatibility::hydrate_placement_settings( $campaign_id, $set_props, $meta, $db );
	}

	/**
	 * Hydrate countdown settings from legacy meta.
	 *
	 * V2 stores days, hours and minutes; v3 stores minutes only, so the total is folded here.
	 *
	 * @param array $meta Bulk-loaded campaign meta.
	 * @return array<string, mixed>
	 */
	public static function hydrate_countdown_settings( array $meta ): array {
		$countdown_enabled = 'yes' === self::get_meta_single( $meta, 'countdown_timer_enabled', 'no' );
		$countdown_type    = self::get_meta_single( $meta, 'countdown_timer_type', 'static' );
		$is_evergreen      = 'evergreen' === $countdown_type;
		$duration_minutes  = 0;

		if ( $countdown_enabled ) {
			if ( $is_evergreen ) {
				$evergreen_settings = self::get_meta_single( $meta, 'countdown_timer_evergreen_settings', array() );
				$duration_minutes   = ( (int) ( $evergreen_settings['evergreen_days'] ?? 0 ) * 24 * 60 )
					+ ( (int) ( $evergreen_settings['evergreen_hours'] ?? 0 ) * 60 )
					+ (int) ( $evergreen_settings['evergreen_minutes'] ?? 0 );
			} else {
				$end_date        = self::get_meta_single( $meta, 'countdown_end_date', '' );
				$end_time        = self::get_meta_single( $meta, 'countdown_end_time', '00:00' );
				$static_settings = self::get_meta_single( $meta, 'countdown_timer_static_settings', array() );
				if ( empty( $end_date ) && ! empty( $static_settings['setEndDateTime'] ) ) {
					$end_date = $static_settings['setEndDateTime'];
					$end_time = $static_settings['setEndSelectTime'] ?? '00:00';
				}

				if ( ! empty( $end_date ) ) {
					try {
						$wp_timezone      = wp_timezone();
						$now              = new \DateTime( 'now', $wp_timezone );
						$end_dt           = new \DateTime( "{$end_date} {$end_time}", $wp_timezone );
						$diff_seconds     = max( 0, $end_dt->getTimestamp() - $now->getTimestamp() );
						$duration_minutes = (int) floor( $diff_seconds / MINUTE_IN_SECONDS );
					} catch ( \Exception $e ) {
						// Fallback to zero duration.
					}
				}
			}
		}

		return array(
			'enabled'          => $countdown_enabled,
			'duration_minutes' => max( 0, $duration_minutes ),
		);
	}
}
