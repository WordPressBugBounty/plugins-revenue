<?php
/**
 * Campaign date utility helpers.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Pure helpers for campaign scheduling date fields.
 */
class Campaign_Date_Util {

	/**
	 * Apply schedule fields to response payload.
	 *
	 * @param array $data Campaign response payload.
	 * @return array
	 */
	public static function apply_schedule_response_fields( array $data ): array {
		if ( self::has_valid_datetime( $data['campaign_start_date_time'] ?? '' ) ) {
			$start                       = new \DateTime( $data['campaign_start_date_time'], new \DateTimeZone( 'GMT' ) );
			$data['schedule_start_date'] = $start->format( 'Y-m-d' );
			$data['schedule_start_time'] = $start->format( 'H:i' );
		}

		if ( self::has_valid_datetime( $data['campaign_end_date_time'] ?? '' ) ) {
			$end                          = new \DateTime( $data['campaign_end_date_time'], new \DateTimeZone( 'GMT' ) );
			$data['schedule_end_date']    = $end->format( 'Y-m-d' );
			$data['schedule_end_time']    = $end->format( 'H:i' );
			$data['schedule_end_enabled'] = true;
		} else {
			$data['schedule_end_enabled'] = false;
		}

		return $data;
	}

	/**
	 * Determine if campaign is currently eligible by schedule window.
	 *
	 * @param array $campaign Campaign payload.
	 * @return bool
	 */
	public static function is_campaign_eligible( array $campaign ): bool {
		$current_date_time = new \DateTime( current_time( 'mysql' ) );

		$start_date_time = self::to_datetime_or_null( $campaign['campaign_start_date_time'] ?? '' );
		$end_date_time   = self::to_datetime_or_null( $campaign['campaign_end_date_time'] ?? '' );
		// Raw DB rows carry no flag; a disabled end is stored as the zero date, so a valid end date means enabled.
		$end_enabled = array_key_exists( 'schedule_end_enabled', $campaign ) ? self::is_schedule_end_enabled( $campaign['schedule_end_enabled'] ) : ! is_null( $end_date_time );

		if ( is_null( $start_date_time ) && is_null( $end_date_time ) ) {
			return true;
		}

		if ( is_null( $start_date_time ) && $end_enabled ) {
			return ! is_null( $end_date_time ) && $current_date_time <= $end_date_time;
		}

		if ( is_null( $end_date_time ) || ! $end_enabled ) {
			return ! is_null( $start_date_time ) && $current_date_time >= $start_date_time;
		}

		return ! is_null( $start_date_time ) && $current_date_time >= $start_date_time && $current_date_time <= $end_date_time;
	}

	/**
	 * Check whether schedule end is enabled for date eligibility checks.
	 *
	 * @param mixed $value Raw schedule_end_enabled value.
	 * @return bool
	 */
	public static function is_schedule_end_enabled( $value ): bool {
		if ( true === $value || 1 === $value || '1' === $value ) {
			return true;
		}

		if ( is_string( $value ) ) {
			$normalized = sanitize_key( $value );
			return in_array( $normalized, array( 'yes', 'true', 'on' ), true );
		}

		return false;
	}

	/**
	 * Normalize schedule time value to 24-hour HH:ii.
	 *
	 * @param string $time Raw time string.
	 * @return string
	 */
	public static function normalize_schedule_time( string $time ): string {
		$time = trim( $time );
		if ( '' === $time ) {
			return '00:00';
		}

		$dt = \DateTime::createFromFormat( 'H:i', $time );
		if ( $dt instanceof \DateTime ) {
			return $dt->format( 'H:i' );
		}

		$ts = strtotime( $time );
		if ( false !== $ts ) {
			return gmdate( 'H:i', $ts );
		}

		return '00:00';
	}

	/**
	 * Validate schedule date format (Y-m-d).
	 *
	 * @param string $date Raw date value.
	 * @return bool
	 */
	public static function is_valid_schedule_date( string $date ): bool {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return false;
		}

		list( $year, $month, $day ) = array_map( 'intval', explode( '-', $date ) );
		return checkdate( $month, $day, $year );
	}

	/**
	 * Safely parse date-time string.
	 *
	 * @param mixed $value Date-time value.
	 * @return \DateTime|null
	 */
	public static function to_datetime_or_null( $value ) {
		if ( ! self::has_valid_datetime( $value ) ) {
			return null;
		}

		return new \DateTime( (string) $value );
	}

	/**
	 * Check whether value is a valid non-zero datetime string.
	 *
	 * @param mixed $value Date-time value.
	 * @return bool
	 */
	public static function has_valid_datetime( $value ): bool {
		return ! empty( $value ) && '0000-00-00 00:00:00' !== (string) $value;
	}


	/**
	 * Normalize schedule start and end date/time fields on a campaign payload.
	 *
	 * Reads from top-level args keys first, falls back to campaign_settings.
	 * Writes canonical datetime strings back to the top-level args keys.
	 *
	 * @param array $args Campaign payload.
	 * @return array
	 */
	public static function normalize_campaign_schedule( array $args ): array {
		$settings = isset( $args['campaign_settings'] ) && is_array( $args['campaign_settings'] )
		? $args['campaign_settings']
		: array();

		// Start date.
		$start_date = sanitize_text_field( $args['schedule_start_date'] ?? $settings['schedule_start_date'] ?? '' );
		$start_time = sanitize_text_field( $args['schedule_start_time'] ?? $settings['schedule_start_time'] ?? '' );

		if ( self::is_valid_schedule_date( $start_date ) ) {
			$start_time                       = self::normalize_schedule_time( $start_time );
			$args['campaign_start_date_time'] = $start_date . ' ' . $start_time;
			$args['schedule_start_date']      = $start_date;
			$args['schedule_start_time']      = $start_time;
		} elseif ( array_key_exists( 'schedule_start_date', $args ) && '' === $start_date ) {
			// Explicit clear: drop the merged-in stored datetime too, or it wins on save.
			$args['campaign_start_date_time'] = '0000-00-00 00:00:00';
			$args['schedule_start_date']      = '';
			$args['schedule_start_time']      = '';
		}

		// End date.
		$end_enabled = $args['schedule_end_enabled'] ?? $settings['schedule_end_enabled'] ?? '';
		$end_date    = sanitize_text_field( $args['schedule_end_date'] ?? $settings['schedule_end_date'] ?? '' );
		$end_time    = sanitize_text_field( $args['schedule_end_time'] ?? $settings['schedule_end_time'] ?? '' );

		if ( self::is_schedule_end_enabled( $end_enabled ) && self::is_valid_schedule_date( $end_date ) ) {
			$end_time                       = self::normalize_schedule_time( $end_time );
			$args['campaign_end_date_time'] = $end_date . ' ' . $end_time;
			$args['schedule_end_date']      = $end_date;
			$args['schedule_end_time']      = $end_time;
			$args['schedule_end_enabled']   = true;
		} elseif ( array_key_exists( 'schedule_end_enabled', $args ) && ! self::is_schedule_end_enabled( $end_enabled ) ) {
			$args['campaign_end_date_time'] = '0000-00-00 00:00:00';
			$args['schedule_end_enabled']   = false;
			// Split fields would otherwise outrank the zero date when the row is built.
			unset( $args['schedule_end_date'], $args['schedule_end_time'] );
		}

		if ( isset( $args['campaign_settings'] ) && is_array( $args['campaign_settings'] ) ) {
			unset(
				$args['campaign_settings']['schedule_start_date'],
				$args['campaign_settings']['schedule_start_time'],
				$args['campaign_settings']['schedule_end_date'],
				$args['campaign_settings']['schedule_end_time'],
				$args['campaign_settings']['schedule_end_enabled']
			);
		}

		return $args;
	}
}
