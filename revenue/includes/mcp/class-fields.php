<?php
/**
 * Declarative field mapping for campaign settings.
 *
 * @package Revenue
 * @since   3.2.0
 */

namespace Revenue\Includes\MCP;

defined( 'ABSPATH' ) || exit;

/**
 * Converts campaign settings between the AI tool format and the stored format.
 *
 * Campaign types describe their settings as a list of fields. Each field has a
 * friendly name used by the AI tools, a `path` into the stored campaign (dot
 * separated, for example `campaign_settings.offer_all.offer_value`) and a
 * `kind` that decides how the value is validated and converted:
 *
 * - text, textarea:  string, sanitized, limited by `max_length`.
 * - number, integer: numeric, limited by `minimum` and `maximum`.
 * - enum:            one of `enum`, an array or a callable that returns one.
 * - boolean:         boolean in both formats.
 * - yes_no:          boolean in the tools, "yes" or "no" in storage.
 * - color:           hex color such as "#00a464".
 * - url:             a path on this site such as "/shop", or a URL on this site.
 * - date:            YYYY-MM-DD, or an empty string to clear it.
 * - time:            HH:MM on a 24-hour clock.
 * - products:        product or variation IDs. `store` is "ids" (a list of
 *                    IDs) or "rows" (rows with `product_id` and `variation_id`).
 * - categories:      product category IDs.
 * - product:         one product or variation ID, stored on the row itself as
 *                    `product_id`, `variation_id` and `name`. Rows only.
 * - rows:            a list of objects described by `fields`. The list sent
 *                    replaces the stored list. Rows are matched by position,
 *                    so settings only the WowRevenue builder shows stay with
 *                    the row at the same position. `template` gives a new row
 *                    (array or callable receiving the campaign), `finalize`
 *                    fixes the list after conversion (callable receiving the
 *                    rows and the campaign), `max_items` limits its length.
 * - object:          a group of `fields` whose paths are relative to `path`.
 * - custom:          `schema`, `to_storage` and `from_storage` callables.
 *
 * A scalar field may also set `apply`: a callable that receives the converted
 * value, the campaign and the setting name and returns the changed campaign,
 * for a setting the builder stores in more than one place.
 *
 * Extensions describe their own campaign types in the same format.
 */
final class Fields {

	/**
	 * Build the input schema of a settings object.
	 *
	 * @param array  $fields      Field definitions keyed by friendly name.
	 * @param string $description Object description.
	 * @return array
	 */
	public static function schema( array $fields, string $description ): array {
		$properties = array();
		foreach ( $fields as $name => $field ) {
			$properties[ $name ] = self::field_schema( $field );
		}
		return Schema::object( $properties, array(), $description );
	}

	/**
	 * Apply friendly settings to a stored campaign.
	 *
	 * Only the settings sent change. Every value is checked before the
	 * campaign is returned, so an invalid value leaves nothing half applied.
	 *
	 * @param array  $fields Field definitions keyed by friendly name.
	 * @param array  $input  Friendly settings.
	 * @param array  $target Stored campaign, or a row for row fields.
	 * @param string $prefix Name prefix for error messages, for example "tiers[2].".
	 * @return array|\WP_Error The target with the changes applied.
	 */
	public static function apply( array $fields, array $input, array $target, string $prefix = '' ) {
		foreach ( $fields as $name => $field ) {
			if ( ! array_key_exists( $name, $input ) ) {
				continue;
			}
			$target = self::apply_one( $prefix . $name, $field, $input[ $name ], $target );
			if ( is_wp_error( $target ) ) {
				return $target;
			}
		}
		return $target;
	}

	/**
	 * Read friendly settings from a stored campaign.
	 *
	 * @param array $fields Field definitions keyed by friendly name.
	 * @param array $source Stored campaign, or a row for row fields.
	 * @return array
	 */
	public static function read( array $fields, array $source ): array {
		$settings = array();
		foreach ( $fields as $name => $field ) {
			$value = self::read_one( $field, $source );
			if ( null !== $value ) {
				$settings[ $name ] = $value;
			}
		}
		return $settings;
	}

	/**
	 * Resolve the allowed values of an enum field.
	 *
	 * @param array $field Field definition.
	 * @return string[]
	 */
	public static function enum_values( array $field ): array {
		$values = $field['enum'] ?? array();
		if ( self::is_callback( $values ) ) {
			$values = call_user_func( $values );
		}
		return array_values( array_unique( array_map( 'strval', is_array( $values ) ? $values : array() ) ) );
	}

	/**
	 * Whether a definition value is a callback: a closure or a class method.
	 *
	 * `is_callable()` alone would also accept a list of two allowed values
	 * such as array( 'static', 'evergreen' ), which PHP reads as a method of
	 * the calling class.
	 *
	 * @param mixed $value Definition value.
	 * @return bool
	 */
	public static function is_callback( $value ): bool {
		if ( $value instanceof \Closure ) {
			return true;
		}
		if ( ! is_array( $value ) || 2 !== count( $value ) || ! isset( $value[0], $value[1] ) || ! is_string( $value[1] ) ) {
			return false;
		}
		return ( is_object( $value[0] ) || ( is_string( $value[0] ) && class_exists( $value[0] ) ) ) && is_callable( $value );
	}

	/**
	 * Read a value at a dot path.
	 *
	 * @param array  $data Data.
	 * @param string $path Dot path. An empty path is the data itself.
	 * @return mixed|null
	 */
	public static function get( array $data, string $path ) {
		if ( '' === $path ) {
			return $data;
		}
		foreach ( explode( '.', $path ) as $key ) {
			if ( ! is_array( $data ) || ! array_key_exists( $key, $data ) ) {
				return null;
			}
			$data = $data[ $key ];
		}
		return $data;
	}

	/**
	 * Write a value at a dot path, creating the groups on the way.
	 *
	 * @param array  $data  Data.
	 * @param string $path  Dot path.
	 * @param mixed  $value Value.
	 * @return array
	 */
	public static function set( array $data, string $path, $value ): array {
		$keys = explode( '.', $path );
		$node = &$data;
		foreach ( $keys as $index => $key ) {
			if ( count( $keys ) - 1 === $index ) {
				$node[ $key ] = $value;
				break;
			}
			if ( ! isset( $node[ $key ] ) || ! is_array( $node[ $key ] ) ) {
				$node[ $key ] = array();
			}
			$node = &$node[ $key ];
		}
		unset( $node );
		return $data;
	}

	/**
	 * Build a validation error.
	 *
	 * @param string $message Message.
	 * @return \WP_Error
	 */
	public static function invalid( string $message ): \WP_Error {
		return new \WP_Error( 'revenue_mcp_invalid_input', $message, array( 'status' => 400 ) );
	}

	/**
	 * Build the schema of one field.
	 *
	 * @param array $field Field definition.
	 * @return array
	 */
	private static function field_schema( array $field ): array {
		$description = (string) ( $field['description'] ?? '' );
		switch ( $field['kind'] ) {
			case 'number':
				return Schema::number( $description, $field['minimum'] ?? null, $field['maximum'] ?? null );
			case 'integer':
				return Schema::integer( $description, $field['minimum'] ?? null, $field['maximum'] ?? null );
			case 'enum':
				return Schema::enum( $description, self::enum_values( $field ) );
			case 'boolean':
			case 'yes_no':
				return Schema::boolean( $description );
			case 'color':
				$schema            = Schema::string( $description, 7 );
				$schema['pattern'] = '^#[0-9a-fA-F]{6}$';
				return $schema;
			case 'url':
				return Schema::string( $description, 500 );
			case 'date':
				return Schema::date( $description, true );
			case 'time':
				return Schema::time( $description );
			case 'products':
			case 'categories':
				return Schema::id_list( $description, 'integer', (int) ( $field['max_items'] ?? 200 ) );
			case 'product':
				return Schema::integer( $description, 1 );
			case 'rows':
				$item = self::schema( (array) $field['fields'], '' );
				unset( $item['description'] );
				$required = array();
				foreach ( (array) $field['fields'] as $name => $sub ) {
					if ( ! empty( $sub['required'] ) ) {
						$required[] = $name;
					}
				}
				if ( ! empty( $required ) ) {
					$item['required'] = $required;
				}
				return Schema::object_list( $description, $item, (int) ( $field['max_items'] ?? 20 ) );
			case 'object':
				return self::schema( (array) $field['fields'], $description );
			case 'custom':
				return is_array( $field['schema'] ?? null ) ? $field['schema'] : Schema::string( $description );
			case 'textarea':
				return Schema::string( $description, (int) ( $field['max_length'] ?? 1000 ) );
			default:
				return Schema::string( $description, (int) ( $field['max_length'] ?? 200 ) );
		}
	}

	/**
	 * Validate one friendly value and write it into the target.
	 *
	 * @param string $name   Friendly name with its prefix, for messages.
	 * @param array  $field  Field definition.
	 * @param mixed  $value  Friendly value.
	 * @param array  $target Stored campaign or row.
	 * @return array|\WP_Error
	 */
	private static function apply_one( string $name, array $field, $value, array $target ) {
		$path = (string) ( $field['path'] ?? '' );

		switch ( $field['kind'] ) {
			case 'product':
				$ids = Lookup::product_ids( array( $value ), $name );
				if ( is_wp_error( $ids ) ) {
					return $ids;
				}
				if ( empty( $ids ) ) {
					return self::invalid( self::message( $name, __( 'needs a product or variation ID', 'revenue' ) ) );
				}
				$identity               = Lookup::product_identity( $ids[0] );
				$target['product_id']   = $identity['product_id'];
				$target['variation_id'] = $identity['variation_id'];
				$target['id']           = $ids[0];
				if ( empty( $target['is_name_custom'] ) ) {
					$target['name'] = $identity['name'];
				}
				return $target;

			case 'rows':
				return self::apply_rows( $name, $field, $value, $target );

			case 'object':
				if ( ! is_array( $value ) ) {
					return self::invalid( self::message( $name, __( 'must be an object', 'revenue' ) ) );
				}
				$current = self::get( $target, $path );
				$group   = self::apply( (array) $field['fields'], $value, is_array( $current ) ? $current : array(), $name . '.' );
				return is_wp_error( $group ) ? $group : self::set( $target, $path, $group );

			case 'custom':
				$stored = isset( $field['to_storage'] ) && self::is_callback( $field['to_storage'] ) ? call_user_func( $field['to_storage'], $value, $target, $name ) : $value;
				return is_wp_error( $stored ) ? $stored : self::set( $target, $path, $stored );
		}

		$stored = self::convert( $name, $field, $value );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		if ( isset( $field['apply'] ) && self::is_callback( $field['apply'] ) ) {
			return call_user_func( $field['apply'], $stored, $target, $name );
		}
		return self::set( $target, $path, $stored );
	}

	/**
	 * Replace a stored list with the rows sent.
	 *
	 * @param string $name   Friendly name with its prefix, for messages.
	 * @param array  $field  Field definition.
	 * @param mixed  $value  Friendly rows.
	 * @param array  $target Stored campaign.
	 * @return array|\WP_Error
	 */
	private static function apply_rows( string $name, array $field, $value, array $target ) {
		if ( ! is_array( $value ) ) {
			return self::invalid( self::message( $name, __( 'must be a list', 'revenue' ) ) );
		}
		$max = (int) ( $field['max_items'] ?? 20 );
		if ( count( $value ) > $max ) {
			/* translators: %d: maximum number of rows. */
			return self::invalid( self::message( $name, sprintf( __( 'takes at most %d rows', 'revenue' ), $max ) ) );
		}

		$path     = (string) $field['path'];
		$existing = self::get( $target, $path );
		$existing = is_array( $existing ) ? array_values( $existing ) : array();
		$template = $field['template'] ?? array();
		$template = self::is_callback( $template ) ? call_user_func( $template, $target ) : $template;
		$rows     = array();

		foreach ( array_values( $value ) as $index => $row_input ) {
			$label = $name . '[' . $index . ']';
			if ( ! is_array( $row_input ) ) {
				return self::invalid( self::message( $label, __( 'must be an object', 'revenue' ) ) );
			}
			$is_new = ! isset( $existing[ $index ] ) || ! is_array( $existing[ $index ] );
			$row    = $is_new ? ( is_array( $template ) ? $template : array() ) : $existing[ $index ];

			foreach ( (array) $field['fields'] as $sub_name => $sub ) {
				if ( array_key_exists( $sub_name, $row_input ) ) {
					continue;
				}
				if ( $is_new && array_key_exists( 'default', $sub ) ) {
					$row_input[ $sub_name ] = $sub['default'];
				} elseif ( ! empty( $sub['required'] ) && ( $is_new || null === self::read_one( $sub, $row ) ) ) {
					/* translators: %s: setting name. */
					return self::invalid( sprintf( __( 'The "%s" setting is required.', 'revenue' ), $label . '.' . $sub_name ) );
				}
			}

			$row = self::apply( (array) $field['fields'], $row_input, $row, $label . '.' );
			if ( is_wp_error( $row ) ) {
				return $row;
			}
			$rows[] = $row;
		}

		if ( isset( $field['finalize'] ) && self::is_callback( $field['finalize'] ) ) {
			$rows = call_user_func( $field['finalize'], $rows, $target );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
		}

		return self::set( $target, $path, array_values( $rows ) );
	}

	/**
	 * Read one field from a stored campaign or row.
	 *
	 * @param array $field  Field definition.
	 * @param array $source Stored campaign or row.
	 * @return mixed|null Null when the campaign has no value.
	 */
	private static function read_one( array $field, array $source ) {
		$path = (string) ( $field['path'] ?? '' );

		if ( 'product' === $field['kind'] ) {
			$id = Lookup::row_id( $source );
			return $id ? $id : null;
		}

		$value = self::get( $source, $path );
		if ( null === $value && 'object' !== $field['kind'] ) {
			return null;
		}

		switch ( $field['kind'] ) {
			case 'number':
				return is_numeric( $value ) ? 0 + $value : null;
			case 'integer':
				return is_numeric( $value ) ? (int) $value : null;
			case 'boolean':
				return in_array( $value, array( true, 1, '1', 'yes', 'true', 'on' ), true );
			case 'yes_no':
				return 'yes' === $value || true === $value;
			case 'products':
				$ids = array();
				foreach ( (array) $value as $item ) {
					$ids[] = is_array( $item ) ? Lookup::row_id( $item ) : absint( $item );
				}
				return array_values( array_filter( $ids ) );
			case 'categories':
				return array_values( array_filter( array_map( 'absint', (array) $value ) ) );
			case 'rows':
				$rows = array();
				foreach ( is_array( $value ) ? array_values( $value ) : array() as $row ) {
					if ( is_array( $row ) ) {
						$rows[] = self::read( (array) $field['fields'], $row );
					}
				}
				return $rows;
			case 'object':
				return self::read( (array) $field['fields'], is_array( $value ) ? $value : array() );
			case 'custom':
				return isset( $field['from_storage'] ) && self::is_callback( $field['from_storage'] ) ? call_user_func( $field['from_storage'], $value, $source ) : $value;
			default:
				return is_scalar( $value ) ? (string) $value : null;
		}
	}

	/**
	 * Validate and convert one scalar or ID list value.
	 *
	 * @param string $name  Friendly name with its prefix, for messages.
	 * @param array  $field Field definition.
	 * @param mixed  $value Friendly value.
	 * @return mixed|\WP_Error Stored value.
	 */
	private static function convert( string $name, array $field, $value ) {
		switch ( $field['kind'] ) {
			case 'number':
			case 'integer':
				if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) ) {
					return self::invalid( self::message( $name, __( 'must be a number', 'revenue' ) ) );
				}
				$number = 'integer' === $field['kind'] ? (int) $value : 0 + $value;
				if ( isset( $field['minimum'] ) && $number < $field['minimum'] ) {
					/* translators: %s: minimum value. */
					return self::invalid( self::message( $name, sprintf( __( 'must be at least %s', 'revenue' ), $field['minimum'] ) ) );
				}
				if ( isset( $field['maximum'] ) && $number > $field['maximum'] ) {
					/* translators: %s: maximum value. */
					return self::invalid( self::message( $name, sprintf( __( 'must be at most %s', 'revenue' ), $field['maximum'] ) ) );
				}
				return $number;

			case 'enum':
				$allowed = self::enum_values( $field );
				if ( ! is_string( $value ) || ! in_array( $value, $allowed, true ) ) {
					/* translators: %s: allowed values. */
					return self::invalid( self::message( $name, sprintf( __( 'must be one of: %s', 'revenue' ), implode( ', ', $allowed ) ) ) );
				}
				return $value;

			case 'boolean':
				return (bool) rest_sanitize_boolean( $value );

			case 'yes_no':
				return rest_sanitize_boolean( $value ) ? 'yes' : 'no';

			case 'color':
				$color = is_string( $value ) ? sanitize_hex_color( $value ) : null;
				if ( empty( $color ) ) {
					return self::invalid( self::message( $name, __( 'must be a hex color such as #00a464', 'revenue' ) ) );
				}
				return $color;

			case 'url':
				return self::site_url( $name, $value );

			case 'date':
				$date = is_string( $value ) ? trim( $value ) : '';
				if ( '' !== $date && ! \Revenue\Includes\Utils\Campaign_Date_Util::is_valid_schedule_date( $date ) ) {
					return self::invalid( self::message( $name, __( 'must be a calendar date, YYYY-MM-DD', 'revenue' ) ) );
				}
				return $date;

			case 'time':
				if ( ! is_string( $value ) || ! preg_match( '/' . Schema::TIME_PATTERN . '/', $value ) ) {
					return self::invalid( self::message( $name, __( 'must be a time, HH:MM', 'revenue' ) ) );
				}
				return $value;

			case 'products':
				$ids = Lookup::product_ids( (array) $value, $name );
				if ( is_wp_error( $ids ) ) {
					return $ids;
				}
				if ( 'rows' !== ( $field['store'] ?? 'ids' ) ) {
					return $ids;
				}
				$rows = array();
				foreach ( $ids as $index => $id ) {
					$identity = Lookup::product_identity( $id );
					$rows[]   = array(
						'id'           => $id,
						'product_id'   => $identity['product_id'],
						'variation_id' => $identity['variation_id'],
						'name'         => $identity['name'],
						'quantity'     => 1,
						'sort_order'   => $index,
					);
				}
				return $rows;

			case 'categories':
				return Lookup::category_ids( (array) $value, $name );

			case 'textarea':
				if ( ! is_scalar( $value ) ) {
					return self::invalid( self::message( $name, __( 'must be text', 'revenue' ) ) );
				}
				return mb_substr( sanitize_textarea_field( (string) $value ), 0, (int) ( $field['max_length'] ?? 1000 ) );

			default:
				if ( ! is_scalar( $value ) ) {
					return self::invalid( self::message( $name, __( 'must be text', 'revenue' ) ) );
				}
				return mb_substr( sanitize_text_field( (string) $value ), 0, (int) ( $field['max_length'] ?? 200 ) );
		}
	}

	/**
	 * Accept a path on this site, such as "/shop", or a URL on this site.
	 *
	 * Campaign buttons link shoppers to this store; an AI assistant must not
	 * be able to send them elsewhere.
	 *
	 * @param string $name  Friendly name, for messages.
	 * @param mixed  $value Friendly value.
	 * @return string|\WP_Error
	 */
	private static function site_url( string $name, $value ) {
		$url = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $url ) {
			return '';
		}
		if ( 0 === strpos( $url, '/' ) ) {
			// "//host" and "/\host" are read as other sites by browsers.
			if ( ! preg_match( '#^/(?![/\\\\])[^\s\\\\]*$#', $url ) ) {
				return self::invalid( self::message( $name, __( 'must be a path on this site such as /shop', 'revenue' ) ) );
			}
			return esc_url_raw( $url );
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		// A user name in a link ("https://name@host") is a phishing pattern, so links may not carry one.
		if ( '' === $host || $host !== $home || null !== wp_parse_url( $url, PHP_URL_USER ) || ! in_array( wp_parse_url( $url, PHP_URL_SCHEME ), array( 'http', 'https' ), true ) ) {
			return self::invalid( self::message( $name, __( 'must be a path on this site such as /shop, or a link to a page on this site', 'revenue' ) ) );
		}
		return esc_url_raw( $url );
	}

	/**
	 * Build a "setting is invalid" sentence.
	 *
	 * @param string $name   Setting name.
	 * @param string $reason Reason.
	 * @return string
	 */
	private static function message( string $name, string $reason ): string {
		/* translators: 1: setting name, 2: reason. */
		return sprintf( __( 'The "%1$s" setting %2$s.', 'revenue' ), $name, $reason );
	}
}
