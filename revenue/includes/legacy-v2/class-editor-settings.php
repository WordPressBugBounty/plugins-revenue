<?php
/** Isolated V2 presentation preferences with read-through for existing V2 data. */
namespace Revenue\Includes\Legacy_V2;

defined( 'ABSPATH' ) || exit;

class Editor_Settings {
	const OPTION = 'revenue_legacy_editor_settings';

	const ROOTS = array( 'themes', 'typography', 'styles', 'theme', 'campaign_list_columns_visible' );

	public static function snapshot(): array {
		$defaults = Campaign_Runtime_Bootstrap::get_legacy_functions()->get_default_settings();

		$original = get_option( 'revenue_settings', array() );

		$isolated = get_option( self::OPTION, array() );

		$allowed = array_flip( self::ROOTS );

		$original = is_array( $original ) ? array_intersect_key( $original, $allowed ) : array();

		$isolated = is_array( $isolated ) ? $isolated : array();

		$settings = array_replace( array_intersect_key( $defaults, $allowed ), $original, array_intersect_key( $isolated, $allowed ) );

		return array(
			'settings' => $settings,
			'revision' => hash( 'sha256', serialize( array( $original, $isolated ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Hash raw bytes only; this path never unserializes or instantiates objects.
		);
	}

	/** @return array|\WP_Error */
	public static function save( string $key, $value, string $expected_revision ) {
		global $wpdb;

		$path = explode( '.', $key );

		$root = array_shift( $path );

		if ( ! in_array( $root, self::ROOTS, true ) || count( $path ) > 8 ) {
			return Editor_Schema::error( 'Unsupported legacy setting.' );
		}

		foreach ( $path as $part ) {
			if ( ! preg_match( '/^[a-zA-Z0-9_-]+$/', $part ) ) {
				return Editor_Schema::error( 'Invalid legacy setting path.' );
			}
		}

		if ( 'theme' === $root ? ( ! is_string( $value ) || strlen( $value ) > 100 ) : ( ! $path && ! is_array( $value ) ) ) {
			return Editor_Schema::error( 'Invalid legacy setting value.' );
		}

		$lock = 'revenue_legacy_settings_' . substr( hash( 'sha256', DB_NAME . $wpdb->prefix ), 0, 30 );

		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
			return Editor_Schema::error( 'Legacy settings are busy. Retry.', 409 );
		}

		try {
			$snapshot = self::snapshot();

			if ( ! hash_equals( $snapshot['revision'], $expected_revision ) ) {
				return Editor_Schema::error( 'Legacy settings changed. Reload before saving.', 409 );
			}

			$value = Editor_Schema::normalize( array( 'value' => $value ) )['value'];

			$settings = get_option( self::OPTION, array() );

			$settings = is_array( $settings ) ? $settings : array();

			if ( $path ) {
				$settings[ $root ] = $settings[ $root ] ?? ( $snapshot['settings'][ $root ] ?? array() );

				$target =& $settings[ $root ];

				foreach ( $path as $part ) {
					if ( ! is_array( $target ) ) {
						$target = array();
					}

					$target =& $target[ $part ];
				}

				$target = $value;

				unset( $target );
			} else {
				$settings[ $root ] = $value;
			}

			$valid = self::validate( $root, $settings[ $root ] );

			if ( $valid ) {
				return $valid;
			}

			$before = get_option( self::OPTION, array() );

			if ( $before !== $settings && ! update_option( self::OPTION, $settings, false ) ) {
				return Editor_Schema::error( 'Could not persist legacy settings.', 500 );
			}

			return self::snapshot();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
		}
	}

	private static function validate( string $root, $value ) {
		if ( 'themes' === $root ) {
			foreach ( $value as $group ) {
				if ( ! is_array( $group ) ) {
					return Editor_Schema::error( 'Invalid theme palette.' );
				}

				foreach ( $group as $color ) {
					foreach ( is_array( $color ) ? $color : array( $color ) as $hex ) {
						if ( ! is_string( $hex ) || ! preg_match( '/^#(?:[a-fA-F0-9]{3,4}|[a-fA-F0-9]{6}|[a-fA-F0-9]{8})$/', $hex ) ) {
							return Editor_Schema::error( 'Invalid theme color.' );
						}
					}
				}
			}
		}

		if ( 'typography' === $root ) {
			foreach ( $value as $style ) {
				if ( ! is_array( $style ) ) {
					return Editor_Schema::error( 'Invalid typography style.' );
				}

				foreach ( $style as $device ) {
					if ( ! is_array( $device ) ) {
						return Editor_Schema::error( 'Invalid typography device.' );
					}

					foreach ( array(
						'fontSize'   => 500,
						'fontWeight' => 1000,
					) as $property => $maximum ) {
						if ( isset( $device[ $property ] ) && ( ! is_numeric( $device[ $property ] ) || $device[ $property ] <= 0 || $device[ $property ] > $maximum ) ) {
								return Editor_Schema::error( 'Invalid typography value.' );
						}
					}
				}
			}
		}

		return null;
	}
}
