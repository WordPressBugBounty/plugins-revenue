<?php
/**
 * Sanitization and structural validation for storefront campaign requests.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Accepts unslashed input; callers reading WordPress superglobals unslash once.
 */
class Campaign_Cart_Request {

	private const INTEGER_FIELDS      = array( 'product_id', 'productId', 'campaign_id', 'campaignId', 'variation_id', 'variationId', 'trigger_product_id', 'context_product_id', 'tier_index', 'quantity' );
	private const TEXT_FIELDS         = array( 'index', 'offer_index', 'offerIndex', 'campaign_source_page', 'campaignSourcePage', 'campaignSrcPage', 'campaign_type', 'campaignType', 'nonce' );
	private const ATTRIBUTE_FIELDS    = array( 'selected_attributes', 'selectedAttr' );
	private const PRODUCT_FIELDS      = array( 'products', 'free_products', 'upsell_products' );
	private const QUANTITY_MAP_FIELDS = array( 'bxgy_data', 'bxgy_trigger_data', 'bxgy_offer_data', 'fbt_data', 'mix_match_data' );
	private const BUNDLE_FIELDS       = array( 'campaign_id', 'campaignId', 'quantity', 'trigger_product_id', 'products', 'campaign_source_page', 'campaignSourcePage', 'campaignSrcPage', 'campaign_type', 'campaignType' );

	/**
	 * Read only supported form fields after the AJAX handler verifies its nonce.
	 *
	 * @param bool $bundle Whether this is a bundle form.
	 * @return array|WP_Error
	 */
	public static function from_post( bool $bundle = false ) {
		$fields  = $bundle ? self::BUNDLE_FIELDS : array_merge(
			self::INTEGER_FIELDS,
			self::TEXT_FIELDS,
			self::ATTRIBUTE_FIELDS,
			self::PRODUCT_FIELDS,
			self::QUANTITY_MAP_FIELDS,
			array( 'requiredProducts', 'revx_bxgy' )
		);
		$request = array();
		foreach ( $fields as $field ) {
			// The AJAX handler verifies the nonce before reading the form; sanitize() validates each field below.
			// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- See boundary above.
			if ( isset( $_POST[ $field ] ) ) {
				$request[ $field ] = wp_unslash( $_POST[ $field ] );
			}
			// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}

		return self::sanitize( $request );
	}

	/**
	 * Clean a request before dispatching it to a cart handler or extension.
	 *
	 * @param array $request Unslashed request payload.
	 * @return array|WP_Error
	 */
	public static function sanitize( array $request ) {
		$clean = array();
		foreach ( self::INTEGER_FIELDS as $key ) {
			if ( ! array_key_exists( $key, $request ) ) {
				continue;
			}
			$value = in_array( $key, array( 'variation_id', 'variationId' ), true )
				? self::optional_integer( $request[ $key ] )
				: self::integer( $request[ $key ], 'quantity' === $key ? 1 : 0 );
			if ( null === $value ) {
				return self::invalid_request();
			}
			$clean[ $key ] = $value;
		}

		foreach ( self::TEXT_FIELDS as $key ) {
			if ( ! isset( $request[ $key ] ) ) {
				continue;
			}
			if ( ! is_scalar( $request[ $key ] ) ) {
				return self::invalid_request();
			}
			$clean[ $key ] = is_string( $request[ $key ] ) ? sanitize_text_field( $request[ $key ] ) : $request[ $key ];
		}

		foreach ( self::ATTRIBUTE_FIELDS as $key ) {
			if ( array_key_exists( $key, $request ) ) {
				$clean[ $key ] = self::sanitize_attributes( $request[ $key ] );
			}
		}

		foreach ( self::PRODUCT_FIELDS as $key ) {
			if ( ! array_key_exists( $key, $request ) ) {
				continue;
			}
			$products = self::sanitize_products( $request[ $key ] );
			if ( is_wp_error( $products ) ) {
				return $products;
			}
			$clean[ $key ] = $products;
		}

		foreach ( self::QUANTITY_MAP_FIELDS as $key ) {
			if ( ! array_key_exists( $key, $request ) ) {
				continue;
			}
			if ( ! is_array( $request[ $key ] ) ) {
				return self::invalid_request();
			}
			$clean[ $key ] = array();
			foreach ( $request[ $key ] as $id => $quantity ) {
				$id       = self::integer( $id, 1 );
				$quantity = self::optional_integer( $quantity );
				if ( null === $id || null === $quantity ) {
					return self::invalid_request();
				}
				$clean[ $key ][ $id ] = $quantity;
			}
		}

		if ( isset( $request['requiredProducts'] ) ) {
			if ( ! is_array( $request['requiredProducts'] ) ) {
				return self::invalid_request();
			}
			$clean['requiredProducts'] = array();
			foreach ( $request['requiredProducts'] as $id ) {
				$id = self::integer( $id, 1 );
				if ( null === $id ) {
					return self::invalid_request();
				}
				$clean['requiredProducts'][] = $id;
			}
		}

		if ( ! empty( $request['revx_bxgy'] ) ) {
			$bxgy = self::sanitize_native_bxgy( $request['revx_bxgy'] );
			if ( ! $bxgy ) {
				return self::invalid_request();
			}
			$clean['revx_bxgy'] = wp_json_encode( $bxgy );
		}

		return $clean;
	}

	/**
	 * Decode and validate the native WooCommerce form's BXGY JSON.
	 *
	 * @param mixed $raw Unslashed JSON string.
	 * @return array
	 */
	public static function sanitize_native_bxgy( $raw ): array {
		if ( ! is_string( $raw ) ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		// Never accept nested requests or arbitrary cart metadata from this form.
		$decoded = array_intersect_key( $decoded, array_flip( array( 'campaign_id', 'product_id', 'products', 'nonce' ) ) );
		$clean   = self::sanitize( $decoded );
		if ( is_wp_error( $clean ) || empty( $clean['campaign_id'] ) || empty( $clean['product_id'] ) || empty( $clean['nonce'] ) || ! isset( $clean['products'] ) ) {
			return array();
		}
		return $clean;
	}

	/**
	 * Clean variation selections without destroying percent-encoded term slugs.
	 * WooCommerce validates each value against the selected product's attributes.
	 *
	 * @param mixed $attributes Unslashed array or JSON string.
	 * @return array
	 */
	public static function sanitize_attributes( $attributes ): array {
		if ( is_string( $attributes ) ) {
			$attributes = json_decode( $attributes, true );
		}
		if ( ! is_array( $attributes ) ) {
			return array();
		}
		$clean = array();
		foreach ( $attributes as $key => $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$key = sanitize_title( (string) $key );
			if ( '' !== $key ) {
				$clean[ $key ] = trim( wp_strip_all_tags( (string) $value ) );
			}
		}
		return $clean;
	}

	/**
	 * Allow only product-selection fields to enter bundle cart metadata.
	 *
	 * @param mixed $products Unslashed product rows.
	 * @return array|WP_Error
	 */
	private static function sanitize_products( $products ) {
		if ( ! is_array( $products ) ) {
			return self::invalid_request();
		}
		$clean = array();
		foreach ( $products as $product ) {
			if ( ! is_array( $product ) ) {
				return self::invalid_request();
			}
			$row = array();
			foreach ( array( 'product_id' => 1, 'variation_id' => 0, 'quantity' => 1, 'base_quantity' => 1 ) as $key => $minimum ) {
				if ( ! array_key_exists( $key, $product ) && 'product_id' !== $key ) {
					continue;
				}
				$value = 'variation_id' === $key
					? self::optional_integer( $product[ $key ] )
					: self::integer( $product[ $key ] ?? null, $minimum );
				if ( null === $value ) {
					return self::invalid_request();
				}
				$row[ $key ] = $value;
			}
			$row['selected_attributes'] = self::sanitize_attributes( $product['selected_attributes'] ?? array() );
			foreach ( array( 'is_x_product', 'is_trigger' ) as $key ) {
				if ( array_key_exists( $key, $product ) ) {
					if ( ! in_array( $product[ $key ], array( 'yes', 'no' ), true ) ) {
						return self::invalid_request();
					}
					$row[ $key ] = $product[ $key ];
				}
			}
			foreach ( array( 'revx_extra_type', 'type', 'extra_product_type' ) as $key ) {
				if ( array_key_exists( $key, $product ) ) {
					if ( ! is_string( $product[ $key ] ) ) {
						return self::invalid_request();
					}
					$row[ $key ] = sanitize_key( $product[ $key ] );
				}
			}
			$clean[] = $row;
		}
		return $clean;
	}

	/**
	 * Reject arrays, negatives, fractions, overflow and nonnumeric identifiers.
	 *
	 * @param mixed $value Candidate integer.
	 * @param int   $minimum Minimum accepted value.
	 * @return int|null
	 */
	private static function integer( $value, int $minimum ) {
		if ( ! is_int( $value ) && ! is_string( $value ) ) {
			return null;
		}
		$value = trim( (string) $value );
		if ( ! preg_match( '/^[0-9]+$/D', $value ) ) {
			return null;
		}
		$digits = ltrim( $value, '0' );
		if ( strlen( $digits ) > strlen( (string) PHP_INT_MAX ) || ( strlen( $digits ) === strlen( (string) PHP_INT_MAX ) && strcmp( $digits, (string) PHP_INT_MAX ) > 0 ) ) {
			return null;
		}
		return (int) $value >= $minimum ? (int) $value : null;
	}

	/**
	 * Read an optional non-negative integer, where an empty value means 0.
	 *
	 * The legacy storefront script posts `null`/`undefined` values, which jQuery
	 * serializes as an empty string (simple products have no variation, and
	 * legacy BXGY has no per-product quantity input).
	 *
	 * @param mixed $value Candidate integer.
	 * @return int|null
	 */
	private static function optional_integer( $value ) {
		return null === $value || '' === $value ? 0 : self::integer( $value, 0 );
	}

	/**
	 * Build the common error without exposing submitted values.
	 *
	 * @return WP_Error
	 */
	private static function invalid_request(): WP_Error {
		return new WP_Error( 'revenue_invalid_cart_request', __( 'Invalid product selection. Please refresh the page and try again.', 'revenue' ), array( 'status' => 400 ) );
	}
}
