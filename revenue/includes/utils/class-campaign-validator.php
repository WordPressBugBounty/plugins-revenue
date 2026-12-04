<?php

/**
 * Campaign payload validation utility.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils;

use Revenue\Includes\Campaigns\Campaign_Module_Map;
use Revenue\Includes\Services\Wow_Bundle_Link_Service;

defined( 'ABSPATH' ) || exit;

/**
 * Centralized, stateless campaign validation helpers.
 *
 * Every method only answers "is this acceptable?" via true|\WP_Error; cleaning happens in Sanitizer first.
 */
class Campaign_Validator {


	protected const TRIGGER_TYPES_WITHOUT_IDS = array(
		'only_campaign_products',
	);

	protected const PRODUCT_SCOPED_TRIGGER_TYPES = array(
		'only_campaign_products',
		'campaign_plus_specific_products',
		'specific_products',
	);

	protected const REQUIRED_FIELD_LABELS = array(
		'campaign_name'      => 'Campaign Name',
		'campaign_placement' => 'Campaign Placement',
		'template_id'        => 'Template',
	);

	/**
	 * Resolve the UI label for the selector represented by a trigger type.
	 *
	 * @param string $trigger_type Trigger type.
	 * @param array  $definition   Campaign module definition.
	 * @return string
	 */
	private static function get_trigger_field_label( string $trigger_type, array $definition ): string {
		$option_key = (string) ( $definition['trigger_option_key'] ?? '' );

		switch ( $trigger_type ) {
			case 'campaign_plus_specific_products':
				return $option_key
					? sprintf(
						/* translators: %s: campaign trigger option key, e.g. Bundle */
						__( '%s Products + Specific Product', 'revenue' ),
						$option_key
					)
					: __( 'Specific Product', 'revenue' );

			case 'specific_products':
				return __( 'Specific Product', 'revenue' );

		}

		return (string) apply_filters( 'revenue_trigger_field_label', __( 'Selected products', 'revenue' ), $trigger_type, $definition );
	}

	/**
	 * Validate that all required fields are present and non-empty.
	 *
	 * @param array $args             Campaign payload.
	 * @return true|\WP_Error
	 */
	public static function validate_required_fields( array $args ) {
		$missing = array();

		foreach ( self::REQUIRED_FIELD_LABELS as $field => $label ) {
			$value = $args[ $field ] ?? null;

			if (
				null === $value ||
				'' === $value ||
				( is_array( $value ) && empty( $value ) )
			) {
				$missing[] = self::REQUIRED_FIELD_LABELS[ $field ] ?? $field;
			}
		}

		if ( ! empty( $missing ) ) {
			return new \WP_Error(
				'rest_missing_required_fields',
				sprintf(
					/* translators: %s: comma-separated list of missing required fields. */
					__( 'Missing required fields: %s', 'revenue' ),
					implode( ', ', $missing )
				),
				array( 'status' => 400 )
			);
		}

		return true;
	}

	/**
	 * Validate that a value, if present, is an array of positive integer IDs.
	 *
	 * An empty value is not an error (required-ness is the caller's call); only malformed content is.
	 *
	 * @param mixed  $value Raw value from payload.
	 * @param string $field Field name, for error messaging.
	 * @return true|\WP_Error
	 */
	public static function validate_id_list( $value, string $field ) {
		if ( ! isset( $value ) || '' === $value ) {
			return true;
		}

		if ( ! is_array( $value ) ) {
			return new \WP_Error(
				'invalid_field_format',
				sprintf(
					/* translators: %s: field key. */
					__( '%s must be an array of IDs.', 'revenue' ),
					$field
				)
			);
		}

		foreach ( $value as $entry ) {
			if ( ! is_numeric( $entry ) || absint( $entry ) <= 0 ) {
				return new \WP_Error(
					'invalid_id_value',
					sprintf(
						/* translators: 1: field key, 2: invalid ID value. */
						__( '%1$s contains an invalid ID: %2$s', 'revenue' ),
						$field,
						is_scalar( $entry ) ? (string) $entry : wp_json_encode( $entry )
					)
				);
			}
		}

		return true;
	}

	/**
	 * Validate that two ID lists have no overlap.
	 *
	 * @param int[]  $ids           First (already-clean) ID list, e.g. trigger IDs.
	 * @param int[]  $exclude_ids   Second (already-clean) ID list, e.g. excluded IDs.
	 * @param string $exclude_field Field name of the exclude list, for error messaging.
	 * @return true|\WP_Error
	 */
	public static function validate_overlap( array $ids, array $exclude_ids, string $exclude_field ) {
		$overlap = array_intersect( $ids, $exclude_ids );

		if ( ! empty( $overlap ) ) {
			return new \WP_Error(
				'trigger_exclude_overlap',
				sprintf(
					/* translators: 1: exclude field, 2: comma separated overlapping IDs */
					__( 'IDs cannot be in both trigger_ids and %1$s: %2$s', 'revenue' ),
					$exclude_field,
					implode( ', ', $overlap )
				)
			);
		}

		return true;
	}

	/**
	 * Validate a value is a non-negative number.
	 *
	 * @param mixed  $value Raw value.
	 * @param string $field Field name, for error messaging.
	 * @param bool   $allow_zero Whether zero is allowed.
	 * @return true|\WP_Error
	 */
	public static function validate_non_negative_number(
		$value,
		string $field,
		bool $allow_zero = true
	) {
		if ( ! is_numeric( $value ) ) {
			return new \WP_Error(
				'invalid_numeric_value',
				sprintf(
					/* translators: %s: field key. */
					__( '%s must be numeric.', 'revenue' ),
					$field
				)
			);
		}

		$value = (float) $value;

		if ( $allow_zero ) {
			if ( $value < 0 ) {
				return new \WP_Error(
					'invalid_numeric_value',
					sprintf(
						/* translators: %s: field key. */
						__( '%s must be zero or greater.', 'revenue' ),
						$field
					)
				);
			}
		} elseif ( $value <= 0 ) {
			return new \WP_Error(
				'invalid_numeric_value',
				sprintf(
					/* translators: %s: field key. */
					__( '%s must be greater than zero.', 'revenue' ),
					$field
				)
			);
		}

		return true;
	}

	/**
	 * Validate a percentage value is between 0 and 100 inclusive.
	 *
	 * @param mixed  $value Raw value.
	 * @param string $field Field name, for error messaging.
	 * @return true|\WP_Error
	 */
	public static function validate_percentage( $value, string $field ) {
		if ( ! is_numeric( $value ) || (float) $value < 0 || (float) $value > 100 ) {
			return new \WP_Error(
				'invalid_percentage_value',
				sprintf(
					/* translators: %s: field key. */
					__( '%s must be a percentage between 0 and 100.', 'revenue' ),
					$field
				)
			);
		}

		return true;
	}

	/**
	 * Validate a time-of-day string in 24-hour HH:mm format.
	 *
	 * @param mixed  $value Raw value.
	 * @param string $field Field name, for error messaging.
	 * @return true|\WP_Error
	 */
	public static function validate_time_string( $value, string $field ) {
		if ( ! is_string( $value ) || ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $value ) ) {
			return new \WP_Error(
				'invalid_time_format',
				sprintf(
					/* translators: %s: field key */
					__( '%s has an invalid time format (expected HH:mm).', 'revenue' ),
					$field
				)
			);
		}

		return true;
	}

	/**
	 * Validate that an end time-of-day string is after a start time-of-day string.
	 *
	 * String comparison works: validate_time_string() guarantees zero-padded HH:mm.
	 *
	 * @param string $start Start time, "HH:mm".
	 * @param string $end   End time, "HH:mm".
	 * @param string $label Human-readable label, for error messaging.
	 * @return true|\WP_Error
	 */
	public static function validate_time_range( string $start, string $end, string $label ) {
		if ( $end <= $start ) {
			return new \WP_Error(
				'invalid_time_range',
				sprintf(
					/* translators: %s: slot label */
					__( '%s must have an end time after its start time.', 'revenue' ),
					$label
				)
			);
		}

		return true;
	}

	/**
	 * Validate a value is one of an allowed set of keys (enum-style fields).
	 *
	 * @param mixed    $value   Raw value.
	 * @param string[] $allowed Allowed values.
	 * @param string   $field   Field name, for error messaging.
	 * @return true|\WP_Error
	 */
	public static function validate_enum( $value, array $allowed, string $field ) {
		if ( ! in_array( $value, $allowed, true ) ) {
			return new \WP_Error(
				'invalid_enum_value',
				sprintf(
					/* translators: 1: field key, 2: value */
					__( 'Invalid %1$s value: %2$s', 'revenue' ),
					$field,
					is_scalar( $value ) ? (string) $value : wp_json_encode( $value )
				)
			);
		}

		return true;
	}

	/**
	 * Validate a value is a positive integer.
	 *
	 * @param mixed  $value Raw value.
	 * @param string $field Field name, for error messaging.
	 * @return true|\WP_Error
	 */
	public static function validate_positive_integer( $value, string $field ) {
		if ( ! is_numeric( $value ) || absint( $value ) <= 0 ) {
			return new \WP_Error(
				'invalid_positive_integer',
				sprintf(
					/* translators: %s: field key. */
					__( '%s must be a positive integer.', 'revenue' ),
					$field
				)
			);
		}

		return true;
	}

	/**
	 * Validate a value is boolean-like.
	 *
	 * @param mixed  $value Raw value.
	 * @param string $field Field name, for error messaging.
	 * @return true|\WP_Error
	 */
	public static function validate_boolean( $value, string $field ) {
		if ( ! is_bool( $value ) && ! in_array( $value, array( 0, 1, '0', '1', 'yes', 'no', 'true', 'false', 'on', 'off' ), true ) ) {
			return new \WP_Error(
				'invalid_boolean',
				sprintf(
					/* translators: %s: field key. */
					__( '%s must be a boolean value.', 'revenue' ),
					$field
				)
			);
		}

		return true;
	}

	/**
	 * Validate placement settings.
	 *
	 * @param array $placement_settings Placement settings array.
	 * @param array $valid_placements   Allowed placement page slugs.
	 * @return true|\WP_Error
	 */
	public static function validate_placement_settings( array $placement_settings, array $valid_placements ) {
		foreach ( $placement_settings as $page => $setting ) {
			if ( ! in_array( $page, $valid_placements, true ) ) {
				return new \WP_Error(
					'invalid_placement_page',
					sprintf(
						/* translators: %s: page key */
						__( 'Invalid placement page: %s', 'revenue' ),
						$page
					)
				);
			}
		}

		return true;
	}

	/**
	 * Validate trigger settings under campaign_settings.
	 *
	 * @param array $args Campaign payload.
	 * @return true|\WP_Error
	 */
	public static function validate_trigger_settings( array $args ) {
		$campaign_id = absint( $args['id'] ?? 0 );

		$campaign_type = sanitize_key(
			(string) ( $args['campaign_type'] ?? '' )
		);

		$definition = Campaign_Module_Map::get( $campaign_type );

		if ( empty( $definition ) ) {
			return new \WP_Error(
				'invalid_campaign_type',
				__( 'Invalid bundle type.', 'revenue' )
			);
		}

		$allowed_types = (array) ( $definition['trigger_types'] ?? array() );

		if ( empty( $allowed_types ) ) {
			return true;
		}

		$trigger_settings = $args['campaign_settings']['trigger_settings'] ?? null;

		if ( null === $trigger_settings ) {
			if ( $campaign_id > 0 ) {
				return true;
			}

			return new \WP_Error(
				'missing_trigger_settings',
				__( 'Trigger settings are required.', 'revenue' )
			);
		}

		if ( ! is_array( $trigger_settings ) ) {
			return new \WP_Error(
				'invalid_trigger_settings',
				__( 'Trigger settings must be an array.', 'revenue' )
			);
		}

		$trigger_type = sanitize_key(
			(string) ( $trigger_settings['trigger_type'] ?? '' )
		);

		if ( '' === $trigger_type ) {
			return new \WP_Error(
				'missing_trigger_type',
				__( 'Trigger type is required.', 'revenue' )
			);
		}

		if ( ! in_array( $trigger_type, $allowed_types, true ) ) {
			return new \WP_Error(
				'invalid_trigger_type',
				sprintf(
					/* translators: %s: trigger type */
					__( 'Targeting type %s is unavailable. Choose an available targeting type before publishing. Saved targeting settings have been retained.', 'revenue' ),
					$trigger_type
				)
			);
		}

		$trigger_ids_raw = $trigger_settings['trigger_ids'] ?? array();

		$result = self::validate_id_list( $trigger_ids_raw, 'trigger_ids' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$trigger_ids = is_array( $trigger_ids_raw )
			? array_map( 'absint', $trigger_ids_raw )
			: array();

		if (
			! in_array( $trigger_type, (array) apply_filters( 'revenue_trigger_types_without_ids', self::TRIGGER_TYPES_WITHOUT_IDS ), true ) &&
			empty( $trigger_ids )
		) {
			$field_label = self::get_trigger_field_label( $trigger_type, $definition );
			$error_code  = (string) ( $definition['missing_trigger_ids_error_code'] ?? 'missing_trigger_ids' );
			$message     = (string) ( $definition['missing_trigger_ids_error_message'] ?? '' );

			return new \WP_Error(
				$error_code,
				$message
					? $message
					: sprintf(
						/* translators: %s: trigger field label */
						__( 'Select at least one item in "%s" before publishing.', 'revenue' ),
						$field_label
					),
				array( 'status' => 400 )
			);
		}

		if ( empty( $trigger_ids ) ) {
			return true;
		}

		$exclude_key = in_array(
			$trigger_type,
			(array) apply_filters( 'revenue_product_scoped_trigger_types', self::PRODUCT_SCOPED_TRIGGER_TYPES ),
			true
		)
			? 'trigger_exclude_product_ids'
			: 'trigger_exclude_page_ids';

		if ( ! isset( $trigger_settings[ $exclude_key ] ) ) {
			return true;
		}

		$exclude_ids_raw = $trigger_settings[ $exclude_key ];

		$result = self::validate_id_list(
			$exclude_ids_raw,
			$exclude_key
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$exclude_ids = is_array( $exclude_ids_raw )
			? array_map( 'absint', $exclude_ids_raw )
			: array();

		$result = self::validate_overlap(
			$trigger_ids,
			$exclude_ids,
			$exclude_key
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return apply_filters( 'revenue_validate_trigger_exclusions', true, $trigger_type, $trigger_ids, $exclude_ids );
	}

	/**
	 * Validate configured campaign product requirements.
	 *
	 * @param array $args Campaign payload.
	 * @return true|\WP_Error
	 */
	public static function validate_campaign_product_settings( array $args ) {
		$campaign_type = sanitize_key(
			(string) ( $args['campaign_type'] ?? '' )
		);

		$definition = Campaign_Module_Map::get( $campaign_type );
		$rules      = (array) ( $definition['campaign_product_requirements'] ?? array() );

		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}

			$rows      = self::get_path_value( $args, (array) ( $rule['path'] ?? array() ) );
			$item_path = (array) ( $rule['item_path'] ?? array() );
			$mode      = sanitize_key( (string) ( $rule['mode'] ?? 'list' ) );
			$minimum   = max( 1, absint( $rule['minimum'] ?? 1 ) );

			// Product-backed types: a missing or trashed product means a 404 storefront, so pick the message by product state.
			if ( 'linked_product' === $mode ) {
				$state    = Wow_Bundle_Link_Service::get_product_link_state( absint( $args['id'] ?? 0 ) );
				$messages = (array) ( $rule['messages'] ?? array() );
				$failure  = $messages[ $state['state'] ] ?? null;

				if ( is_array( $failure ) ) {
					return new \WP_Error( (string) $failure[0], (string) $failure[1], array( 'status' => 400 ) );
				}

				continue;
			}

			// Product-backed types need one product ID: there is no storefront surface until it exists.
			if ( 'positive_int' === $mode ) {
				if ( absint( $rows ) < 1 ) {
					return new \WP_Error( (string) $rule['error_code'], (string) $rule['message'], array( 'status' => 400 ) );
				}

				continue;
			}

			// Sums the configured quantities across several lists instead of counting rows.
			if ( 'quantity_sum' === $mode ) {
				$total        = 0;
				$minimum_each = absint( $rule['minimum_each'] ?? 0 );

				foreach ( (array) ( $rule['paths'] ?? array() ) as $path ) {
					$list = (array) self::get_path_value( $args, (array) $path );

					if ( $minimum_each > 0 && self::count_product_rows( $list ) < $minimum_each ) {
						return new \WP_Error(
							(string) $rule['error_code'],
							(string) ( $rule['each_message'] ?? $rule['message'] ),
							array( 'status' => 400 )
						);
					}

					$total += self::sum_product_quantities( $list );
				}

				if ( $total < $minimum ) {
					return new \WP_Error( (string) $rule['error_code'], (string) $rule['message'], array( 'status' => 400 ) );
				}

				continue;
			}

			if ( 'each' === $mode ) {
				if ( empty( $rows ) ) {
					return new \WP_Error( (string) $rule['error_code'], (string) $rule['message'], array( 'status' => 400 ) );
				}

				foreach ( (array) $rows as $row ) {
					if ( self::count_product_rows( (array) self::get_path_value( (array) $row, $item_path ) ) < $minimum ) {
						return new \WP_Error( (string) $rule['error_code'], (string) $rule['message'], array( 'status' => 400 ) );
					}
				}

				continue;
			}

			// FBT suggestion rows: a manual row needs a product; other types resolve products at runtime.
			if ( 'configured_rows' === $mode ) {
				$needs_item = (array) ( $rule['item_required_for'] ?? array() );
				$configured = 0;

				foreach ( (array) $rows as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}

					if ( array_intersect_assoc( $needs_item, $row ) !== $needs_item ) {
						++$configured;
						continue;
					}

					if ( self::count_product_rows( (array) self::get_path_value( $row, $item_path ) ) > 0 ) {
						++$configured;
					}
				}

				if ( $configured < $minimum ) {
					return new \WP_Error( (string) $rule['error_code'], (string) $rule['message'], array( 'status' => 400 ) );
				}

				continue;
			}

			if ( 'flatten' === $mode ) {
				$products = array();
				$filter   = (array) ( $rule['filter'] ?? array() );
				$matched  = false;

				if ( empty( $rows ) ) {
					return new \WP_Error( (string) $rule['error_code'], (string) $rule['message'], array( 'status' => 400 ) );
				}

				foreach ( (array) $rows as $row ) {
					if ( ! is_array( $row ) || array_intersect_assoc( $filter, $row ) !== $filter ) {
						continue;
					}

					$matched  = true;
					$products = array_merge( $products, (array) self::get_path_value( $row, $item_path ) );
				}

				if ( ! $matched ) {
					continue;
				}

				$rows = $products;
			}

			if ( self::count_product_rows( (array) $rows ) < $minimum ) {
				return new \WP_Error( (string) $rule['error_code'], (string) $rule['message'], array( 'status' => 400 ) );
			}
		}

		return true;
	}

	/**
	 * Read a nested value from an array path.
	 *
	 * @param array $source Source array.
	 * @param array $path   Path segments.
	 * @return mixed
	 */
	private static function get_path_value( array $source, array $path ) {
		foreach ( $path as $key ) {
			if ( ! is_array( $source ) || ! array_key_exists( $key, $source ) ) {
				return array();
			}

			$source = $source[ $key ];
		}

		return $source;
	}

	/**
	 * Sum the configured quantity of every row that has a selected product identity.
	 *
	 * @param array $rows Product rows.
	 * @return int
	 */
	private static function sum_product_quantities( array $rows ): int {
		$total = 0;

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || absint( $row['product_id'] ?? $row['variation_id'] ?? $row['id'] ?? 0 ) <= 0 ) {
				continue;
			}

			$total += max( 1, absint( $row['quantity'] ?? 1 ) );
		}

		return $total;
	}

	/**
	 * Count rows that contain a selected product identity.
	 *
	 * @param array $rows Product rows.
	 * @return int
	 */
	private static function count_product_rows( array $rows ): int {
		$count = 0;

		foreach ( $rows as $row ) {
			if ( is_array( $row ) && absint( $row['product_id'] ?? $row['variation_id'] ?? $row['id'] ?? 0 ) > 0 ) {
				++$count;
			}
		}

		return $count;
	}
}
