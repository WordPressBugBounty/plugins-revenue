<?php
/** Validation is independent of native V3 services and extension license state. */
namespace Revenue\Includes\Legacy_V2;

use WP_Error;

defined( 'ABSPATH' ) || exit;

class Editor_Schema {
	public static function error( $message, $status = 400, $code = 'legacy_invalid_payload' ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	public static function validate( array $payload, ?array $stored = null ): ?WP_Error {
		$type = $stored['campaign_type'] ?? ( $payload['campaign_type'] ?? '' );

		$definition = Editor_Registry::get( $type );

		if ( ! $definition ) {
			return self::error( 'The legacy editor provider is not installed.', 501, 'legacy_missing_provider' );
		}

		$forbidden = array( 'id', 'campaign_id', 'campaign_version', 'runtime', 'product_id', 'campaign_author', 'date_created', 'date_created_gmt', 'date_modified', 'date_modified_gmt', 'analytics', 'total_order', 'total_revenue', 'campaign_slug' );

		foreach ( $payload as $key => $value ) {
			if ( in_array( $key, $forbidden, true ) || ! isset( $definition['schema'][ $key ] ) ) {
				return self::error( 'Unsupported or server-owned field: ' . $key );
			}

			if ( $stored && 'campaign_type' === $key && $value !== $type ) {
				return self::error( 'Campaign type cannot be changed.' );
			}

			if ( is_string( $value ) && preg_match( '/(^|_)css$/', $key ) && null === Design_CSS::sanitize( $value ) ) {
				return self::error( 'Invalid builder design stylesheet: ' . $key );
			}

			$schema = $definition['schema'][ $key ];

			if ( 'campaign_type' !== $key && isset( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
				return self::error( 'Invalid field value: ' . $key );
			}

			// Placement edits submit the whole page, including unused historical
			// null settings. Validate changed values without rewriting those leaves.
			$stored_placement = 'placement_settings' === $key && is_array( $stored[ $key ] ?? null ) ? $stored[ $key ] : array();
			$shape_error = self::validate_shape( $value, $schema, $key, $stored_placement );

			if ( $shape_error ) {
				return $shape_error;
			}

			$kind = $schema['type'] ?? 'mixed';

			if ( ( 'string' === $kind && ! is_string( $value ) ) || ( in_array( $kind, array( 'array', 'object' ), true ) && ! is_array( $value ) ) ) {
				return self::error( 'Invalid field type: ' . $key );
			}
		}

		foreach ( array( 'campaign_trigger_items', 'campaign_trigger_exclude_items' ) as $key ) {
			foreach ( $payload[ $key ] ?? array() as $item ) {
				if ( ! is_array( $item ) ) {
					return self::error( 'Invalid trigger item.' );
				}

				$trigger_id = (int) ( $item['trigger_id'] ?? 0 );

				if ( $trigger_id && ! in_array( $trigger_id, array_map( 'intval', array_column( $stored[ $key ] ?? array(), 'trigger_id' ) ), true ) ) {
					return self::error( 'Trigger belongs to another campaign.' );
				}

				$is_category = 'campaign_trigger_items' === $key && 'category' === ( $payload['campaign_trigger_type'] ?? ( $stored['campaign_trigger_type'] ?? '' ) );

				$id = (int) ( $item['item_id'] ?? 0 );

				if ( $is_category ? ! term_exists( $id, 'product_cat' ) : ! wc_get_product( $id ) ) {
					return self::error( 'The selected product, variation or category does not exist.' );
				}
			}
		}

		foreach ( $payload['offers'] ?? array() as $offer ) {
			if ( ! is_array( $offer ) || ( isset( $offer['products'] ) && ! is_array( $offer['products'] ) ) ) {
				return self::error( 'Invalid offer products.' );
			}

			foreach ( $offer['products'] ?? array() as $id ) {
				if ( ! is_numeric( $id ) || ! wc_get_product( (int) $id ) ) {
					return self::error( 'The offered product or variation does not exist.' );
				}
			}
		}

		return self::validate_values( $payload );
	}

	private static function validate_shape( $value, array $schema, string $path, array $stored = array() ): ?WP_Error {
		$kind = $schema['type'] ?? 'mixed';

		if ( ( in_array( $kind, array( 'array', 'object' ), true ) && ! is_array( $value ) ) || ( 'string' === $kind && ! is_scalar( $value ) ) || ( 'integer' === $kind && ( ! is_numeric( $value ) || floor( (float) $value ) !== (float) $value ) ) ) {
			return self::error( 'Invalid setting type: ' . $path );
		}

		if ( isset( $schema['maxItems'] ) && is_array( $value ) && count( $value ) > $schema['maxItems'] ) {
			return self::error( 'Too many settings: ' . $path );
		}

		if ( isset( $schema['enum'] ) && 'campaign_type' !== $path && ! in_array( $value, $schema['enum'], true ) ) {
			return self::error( 'Invalid setting: ' . $path );
		}

		if ( ! is_array( $value ) ) {
			return null;
		}

		if ( isset( $schema['properties'] ) ) {
			foreach ( $value as $key => $child ) {
				if ( ! is_array( $child ) && array_key_exists( $key, $stored ) && $stored[ $key ] === $child ) {
					continue;
				}

				if ( isset( $schema['properties'][ $key ] ) ) {
					$error = self::validate_shape( $child, $schema['properties'][ $key ], $path . '.' . $key, is_array( $stored[ $key ] ?? null ) ? $stored[ $key ] : array() );

					if ( $error ) {
						return $error;
					}
				}
			}
		} elseif ( isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
			foreach ( $value as $key => $child ) {
				if ( ! is_array( $child ) && in_array( $schema['items']['type'] ?? '', array( 'object', 'array' ), true ) ) {
					return self::error( 'Invalid setting row: ' . $path );
				}

				$error = self::validate_shape( $child, $schema['items'], $path . '.' . $key, is_array( $stored[ $key ] ?? null ) ? $stored[ $key ] : array() );

				if ( $error ) {
					return $error;
				}
			}
		}

		return null;
	}

	public static function validate_values( array $data ): ?WP_Error {
		if ( isset( $data['campaign_status'] ) && ! in_array( $data['campaign_status'], array( 'publish', 'draft' ), true ) ) {
			return self::error( 'Invalid campaign status.' );
		}

		foreach ( array( 'campaign_trigger_items', 'campaign_trigger_exclude_items' ) as $key ) {
			foreach ( $data[ $key ] ?? array() as $item ) {
				if ( ! is_array( $item ) || ! isset( $item['item_id'] ) || ! ctype_digit( (string) $item['item_id'] ) || (int) $item['item_id'] < 1 || ( isset( $item['item_quantity'] ) && ( ! is_numeric( $item['item_quantity'] ) || $item['item_quantity'] <= 0 || floor( (float) $item['item_quantity'] ) !== (float) $item['item_quantity'] || $item['item_quantity'] > 1000000 ) ) ) {
					return self::error( 'Invalid trigger item or quantity.' );
				}
			}
		}

		foreach ( $data['offers'] ?? array() as $offer ) {
			if ( ! is_array( $offer ) ) {
				return self::error( 'Invalid offer row.' );
			}

			if ( isset( $offer['quantity'] ) && ( ! is_numeric( $offer['quantity'] ) || $offer['quantity'] <= 0 || floor( (float) $offer['quantity'] ) !== (float) $offer['quantity'] || $offer['quantity'] > 1000000 ) ) {
				return self::error( 'Invalid offer quantity.' );
			}

			if ( isset( $offer['value'] ) && ( ! is_numeric( $offer['value'] ) || $offer['value'] < 0 || ( in_array( $offer['type'] ?? '', array( 'percentage', 'percent' ), true ) && $offer['value'] > 100 ) ) ) {
				return self::error( 'Invalid discount amount.' );
			}
		}

		return null;
	}

	/** Sanitize only submitted edits; untouched raw values are never normalized. */
	public static function normalize( array $data ): array {
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = self::normalize( $value );
			} elseif ( is_string( $value ) ) {
				$data[ $key ] = preg_match( '/(^|_)css$/', (string) $key ) ? ( Design_CSS::sanitize( $value ) ?? '' ) : wp_kses_post( $value );
			}
		}

		return $data;
	}
}
