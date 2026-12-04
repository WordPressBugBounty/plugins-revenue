<?php
/**
 * Countdown settings normalization helpers.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps countdown_settings on a single unit.
 */
class Countdown_Settings_Util {

	/**
	 * Campaigns/offers never run longer than a year, so this is the hard ceiling for duration_minutes.
	 */
	const MAX_DURATION_MINUTES = YEAR_IN_SECONDS / MINUTE_IN_SECONDS;

	/**
	 * Fold legacy duration_days and duration_hours into duration_minutes.
	 *
	 * V3 stores the discount-type countdown in minutes only. Days and hours are a v2 input
	 * format, so they are converted here and never reach the rest of the plugin.
	 *
	 * @param array $countdown Countdown settings.
	 * @return array
	 */
	public static function collapse_to_minutes( array $countdown ): array {
		// Guard keeps the countdown_timer type (evergreen_*) and double order (duration_seconds) untouched.
		if ( ! isset( $countdown['duration_days'] ) && ! isset( $countdown['duration_hours'] ) ) {
			if ( isset( $countdown['duration_minutes'] ) ) {
				$countdown['duration_minutes'] = self::clamp_minutes( (int) $countdown['duration_minutes'] );
			}

			return $countdown;
		}

		$minutes = ( (int) ( $countdown['duration_days'] ?? 0 ) * 24 * 60 )
			+ ( (int) ( $countdown['duration_hours'] ?? 0 ) * 60 )
			+ ( (int) ( $countdown['duration_minutes'] ?? 0 ) );

		unset( $countdown['duration_days'], $countdown['duration_hours'] );

		$countdown['duration_minutes'] = self::clamp_minutes( $minutes );

		return $countdown;
	}

	/**
	 * Clamp a minute count to [0, MAX_DURATION_MINUTES].
	 *
	 * @param int $minutes Minute count.
	 * @return int
	 */
	private static function clamp_minutes( int $minutes ): int {
		return max( 0, min( self::MAX_DURATION_MINUTES, $minutes ) );
	}
}
