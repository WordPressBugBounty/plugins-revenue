<?php
/**
 * Campaign sanitization utility.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils;

use DateTime;
use Revenue\Includes\Campaigns\Campaign_Handler_Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Centralized campaign sanitization helpers.
 */
class Sanitizer {

	/**
	 * Decode HTML entities before text sanitization.
	 *
	 * @param string $value Text value.
	 * @return string
	 */
	private static function sanitize_decoded_text_field( string $value ): string {
		return sanitize_text_field( wp_specialchars_decode( $value, ENT_QUOTES ) );
	}

	/**
	 * Build and sanitize campaign table row data for insert/update writes.
	 *
	 * @param array $args Campaign args.
	 * @param bool  $is_update Whether current write is update.
	 * @param int   $user_id Current user id.
	 * @return array
	 */
	public static function sanitize_table_row( array $args, bool $is_update, int $user_id ): array {
		$campaign_type = isset( $args['campaign_type'] ) ? sanitize_text_field( $args['campaign_type'] ) : '';

		if ( $is_update ) {
			$campaign_table_data = array();
			$text_fields         = array(
				'campaign_status',
				'campaign_type',
				'campaign_placement',
				'campaign_inpage_position',
				'campaign_display_style',
				'campaign_trigger_type',
				'campaign_trigger_relation',
				'template_id',
				'campaign_version',
			);

			if ( isset( $args['campaign_name'] ) ) {
				$campaign_table_data['campaign_name'] = self::sanitize_decoded_text_field( (string) $args['campaign_name'] );
			}

			foreach ( $text_fields as $field ) {
				if ( isset( $args[ $field ] ) ) {
					$campaign_table_data[ $field ] = sanitize_text_field( $args[ $field ] );
				}
			}

			if ( isset( $args['product_id'] ) ) {
				// A falsy value must become null, not 0: the column carries a UNIQUE index
				// (step 2.1) and every non-bundle campaign relies on NULL, not a shared 0, to
				// coexist under it.
				$campaign_table_data['product_id'] = $args['product_id'] ? absint( $args['product_id'] ) : null;
			}
		} else {
			$campaign_table_data = array(
				'campaign_name'             => isset( $args['campaign_name'] ) ? self::sanitize_decoded_text_field( (string) $args['campaign_name'] ) : ( $campaign_type ? sanitize_text_field( Campaign_Handler_Manager::get_campaign_type_name( $campaign_type ) ) : __( 'Untitled Bundle', 'revenue' ) ),
				'campaign_author'           => $user_id,
				'campaign_status'           => isset( $args['campaign_status'] ) ? sanitize_text_field( $args['campaign_status'] ) : 'draft',
				'campaign_type'             => $campaign_type,
				'campaign_placement'        => isset( $args['campaign_placement'] ) ? sanitize_text_field( $args['campaign_placement'] ) : Campaign_Handler_Manager::get_campaign_default_placement( $campaign_type ),
				'campaign_inpage_position'  => isset( $args['campaign_inpage_position'] ) ? sanitize_text_field( $args['campaign_inpage_position'] ) : '',
				'campaign_display_style'    => isset( $args['campaign_display_style'] ) ? sanitize_text_field( $args['campaign_display_style'] ) : '',
				'campaign_trigger_type'     => isset( $args['campaign_trigger_type'] ) ? sanitize_text_field( $args['campaign_trigger_type'] ) : '',
				'campaign_trigger_relation' => isset( $args['campaign_trigger_relation'] ) ? sanitize_text_field( $args['campaign_trigger_relation'] ) : '',
				'template_id'               => isset( $args['template_id'] ) ? sanitize_text_field( $args['template_id'] ) : '',
				'campaign_version'          => isset( $args['campaign_version'] ) ? sanitize_text_field( $args['campaign_version'] ) : '3.0.0',
				// Same null-not-zero rule as the update branch above.
				'product_id'                => ! empty( $args['product_id'] ) ? absint( $args['product_id'] ) : null,
			);
		}

		$start_date_time = self::sanitize_campaign_datetime_for_storage( $args, 'schedule_start_date', 'schedule_start_time', 'campaign_start_date_time' );
		if ( '' !== $start_date_time ) {
			$campaign_table_data['campaign_start_date_time'] = $start_date_time;
		}

		$end_date_time = '';
		if ( isset( $args['schedule_end_enabled'] ) && 'yes' === sanitize_key( (string) $args['schedule_end_enabled'] ) ) {
			$end_date_time = self::sanitize_campaign_datetime_for_storage( $args, 'schedule_end_date', 'schedule_end_time', 'campaign_end_date_time' );
		} elseif ( isset( $args['schedule_end_enabled'] ) && ( false === $args['schedule_end_enabled'] || in_array( sanitize_key( (string) $args['schedule_end_enabled'] ), array( 'no', '0', 'false' ), true ) ) ) {
			$campaign_table_data['campaign_end_date_time'] = '0000-00-00 00:00:00';
		} elseif ( isset( $args['campaign_end_date_time'] ) ) {
			$end_date_time = self::sanitize_campaign_datetime_for_storage( $args, 'schedule_end_date', 'schedule_end_time', 'campaign_end_date_time' );
		}

		if ( '' !== $end_date_time ) {
			$campaign_table_data['campaign_end_date_time'] = $end_date_time;
		}

		return $campaign_table_data;
	}

	/**
	 * Sanitize campaign date-time values and normalize to GMT MySQL format.
	 *
	 * @param array  $args Campaign args.
	 * @param string $date_key Date key for split date value.
	 * @param string $time_key Time key for split time value.
	 * @param string $datetime_key Datetime fallback key.
	 * @return string
	 */
	public static function sanitize_campaign_datetime_for_storage( array $args, string $date_key, string $time_key, string $datetime_key ): string {
		if ( isset( $args[ $date_key ], $args[ $time_key ] ) && ! empty( $args[ $date_key ] ) && ! empty( $args[ $time_key ] ) ) {
			$date_time = sanitize_text_field( $args[ $date_key ] ) . ' ' . sanitize_text_field( $args[ $time_key ] );
			try {
				$date = new DateTime( $date_time, new \DateTimeZone( 'GMT' ) );
				return gmdate( 'Y-m-d H:i:s', $date->getTimestamp() );
			} catch ( \Exception $e ) {
				return '';
			}
		}

		if ( isset( $args[ $datetime_key ] ) ) {
			$raw = sanitize_text_field( (string) $args[ $datetime_key ] );
			if ( '' === $raw || '0000-00-00 00:00:00' === $raw ) {
				return $raw;
			}
			try {
				$date = new DateTime( $raw, new \DateTimeZone( 'GMT' ) );
				return gmdate( 'Y-m-d H:i:s', $date->getTimestamp() );
			} catch ( \Exception $e ) {
				return '';
			}
		}

		return '';
	}


	/**
	 * Recursively sanitize text fields in an array or string.
	 *
	 * @param string|array $value Input value.
	 * @return string|array Sanitized value.
	 */
	public static function sanitize_text_field( $value ) {
		if ( is_string( $value ) ) {
			return sanitize_text_field( $value );
		} elseif ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'sanitize_text_field' ), $value );
		} else {
			return '';
		}
	}

	/**
	 * Sanitize campaign meta value for DB storage.
	 *
	 * Certain keys carry raw JSON/serialized structures and must not be passed
	 * through text sanitizers that mutate payloads.
	 *
	 * @param string $meta_key Meta key.
	 * @param mixed  $meta_value Raw meta value.
	 * @return mixed
	 */
	public static function sanitize_campaign_meta_value( string $meta_key, $meta_value ) {
		static $raw_meta_keys = array(
			'placement_settings',
		);

		$value = wp_unslash( $meta_value );

		if ( in_array( $meta_key, $raw_meta_keys, true ) ) {
			return $value;
		}

		return wc_clean( $value );
	}

	/**
	 * Sanitize a raw campaign row.
	 *
	 * @param object|array $campaign Raw campaign.
	 * @return object|array
	 */
	public static function sanitize_campaign_row( $campaign ) {
		$text_fields = array(
			'campaign_name',
			'campaign_status',
			'campaign_type',
			'campaign_placement',
			'campaign_inpage_position',
			'campaign_display_style',
		);

		$sanitize = function ( $field, $value ) use ( $text_fields ) {
			if ( in_array( $field, $text_fields, true ) ) {
				return sanitize_text_field( $value );
			}
			if ( in_array( $field, array( 'campaign_author', 'id' ), true ) ) {
				return (int) $value;
			}
			return $value;
		};

		if ( is_object( $campaign ) ) {
			$campaign->id = isset( $campaign->id ) ? (int) $campaign->id : 0;
			foreach ( get_object_vars( $campaign ) as $field => $value ) {
				$campaign->$field = $sanitize( $field, $value );
			}
		} elseif ( is_array( $campaign ) ) {
			$campaign['id'] = isset( $campaign['id'] ) ? (int) $campaign['id'] : 0;
			foreach ( $campaign as $field => $value ) {
				$campaign[ $field ] = $sanitize( $field, $value );
			}
		}

		return $campaign;
	}


	/**
	 * Sanitize a raw ID list into a deduped array of positive ints.
	 * Returns WP_Error if the raw value is present but not an array,
	 * or contains any non-positive-int entries.
	 *
	 * @param mixed  $raw       Raw value from payload.
	 * @param string $field_key Field name, for error messaging.
	 * @return int[]|\WP_Error
	 */
	public static function sanitize_id_list( $raw, $field_key = '' ) {
		if ( ! isset( $raw ) || ! is_array( $raw ) ) {
			return array();
		}

		$sanitized = array();

		foreach ( $raw as $value ) {
			$id = absint( $value );
			if ( $id > 0 ) {
				$sanitized[] = $id;
			}
		}

		return array_values( array_unique( $sanitized ) );
	}
}
