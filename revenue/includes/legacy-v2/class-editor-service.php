<?php
/** Legacy CRUD with server-owned identity and optimistic revisions. */
namespace Revenue\Includes\Legacy_V2;

use WP_Error;

defined( 'ABSPATH' ) || exit;

class Editor_Service {
	private $repository;

	public function __construct() {
		$this->repository = new Editor_Repository();
	}

	public function get( int $id ) {
		$snapshot = $this->repository->snapshot( $id );

		if ( ! $snapshot ) {
			return Editor_Schema::error( 'Legacy campaign not found.', 404, 'legacy_not_found' );
		}

		if ( 'v2' !== $snapshot['runtime'] ) {
			return Editor_Schema::error( 'This record is not a supported legacy campaign.', 409, 'legacy_runtime_conflict' );
		}

		return $snapshot;
	}

	private function checked( int $id, string $revision ) {
		$snapshot = $this->get( $id );

		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}

		if ( ! preg_match( '/^[a-f0-9]{64}$/', $revision ) || ! hash_equals( $snapshot['revision'], $revision ) ) {
			return Editor_Schema::error( 'Campaign changed. Reload before saving.', 409, 'legacy_revision_conflict' );
		}

		return $snapshot;
	}

	/** @return array|WP_Error */
	public function create( array $payload ) {
		$error = Editor_Schema::validate( $payload );

		if ( $error ) {
			return $error;
		}

		$definition = Editor_Registry::get( $payload['campaign_type'] );

		$data = call_user_func( $definition['normalize'], $payload );

		$error = call_user_func( $definition['validate'], $data );

		if ( $error ) {
			return $error;
		}

		$data = array_merge(
			array(
				'campaign_name'             => 'Untitled legacy campaign',
				'campaign_placement'        => 'inpage',
				'campaign_trigger_type'     => 'all_products',
				'campaign_trigger_relation' => 'or',
			),
			$data,
			array(
				'campaign_status'  => 'draft',
				'campaign_version' => REVENUE_LEGACY_DATA_VERSION,
				'date_created'     => current_time( 'mysql' ),
				'date_created_gmt' => current_time( 'mysql', true ),
			)
		);

		return $this->persist( 0, $data, '' );
	}

	/** @return array|WP_Error */
	public function update( int $id, array $payload, string $expected_revision ) {
		$stored = $this->checked( $id, $expected_revision );

		if ( is_wp_error( $stored ) ) {
			return $stored;
		}

		$error = Editor_Schema::validate( $payload, $stored['data'] );

		if ( $error ) {
			return $error;
		}

		$definition = Editor_Registry::get( $stored['data']['campaign_type'] );

		if ( array_key_exists( 'placement_settings', $payload ) ) {
			// An explicit page list replaces the original single-page fallback, even when cleared.
			$payload['campaign_placement'] = 'multiple';
		}

		foreach ( $payload as $key => $value ) {
			if ( isset( $stored['data'][ $key ] ) && $stored['data'][ $key ] === $value ) {
				unset( $payload[ $key ] );

				continue;
			}

			if ( is_array( $value ) && isset( $stored['data'][ $key ] ) && is_array( $stored['data'][ $key ] ) ) {
				if ( 'placement_settings' === $key ) {
					// Submitted page keys are authoritative: omitted pages were removed in the editor.
					// Preserve untouched historical settings only within pages that remain selected.
					foreach ( $value as $page => $settings ) {
						if ( is_array( $settings ) && is_array( $stored['data'][ $key ][ $page ] ?? null ) ) {
							$payload[ $key ][ $page ] = self::merge( $stored['data'][ $key ][ $page ], $settings );
						}
					}
				} else {
					$payload[ $key ] = self::merge( $stored['data'][ $key ], $value );
				}
			}
		}

		$data = call_user_func( $definition['normalize'], $payload );

		$merged = array_replace( $stored['data'], $data );

		$error = call_user_func( $definition['validate'], $merged );

		if ( $error ) {
			return $error;
		}

		if ( ! $data ) {
			return $stored;
		}

		if ( array_key_exists( 'schedule_end_time_enabled', $data ) || array_key_exists( 'schedule_end_date', $data ) || array_key_exists( 'schedule_end_time', $data ) ) {
			$data['schedule_end_time_enabled'] = $data['schedule_end_time_enabled'] ?? ( $merged['schedule_end_time_enabled'] ?? 'no' );
			if ( 'yes' === $data['schedule_end_time_enabled'] && ! array_key_exists( 'schedule_end_date', $data ) && ! array_key_exists( 'schedule_end_time', $data ) && self::valid_datetime( $merged['campaign_end_date_time'] ?? null ) ) {
				$data['campaign_end_date_time'] = $merged['campaign_end_date_time'];
			}
		}

		// Schedule controls submit only their edited half; complete it from the raw
		// snapshot's site-local presentation fields before converting back to UTC.
		foreach ( array( 'start', 'end' ) as $side ) {
			$date_key = 'schedule_' . $side . '_date';

			$time_key = 'schedule_' . $side . '_time';

			if ( array_key_exists( $date_key, $data ) || array_key_exists( $time_key, $data ) ) {
				$data[ $date_key ] = $data[ $date_key ] ?? ( $merged[ $date_key ] ?? '' );

				$data[ $time_key ] = $data[ $time_key ] ?? ( $merged[ $time_key ] ?? '' );
			}
		}

		// Trigger reconciliation needs authoritative type even during a partial edit.
		if ( isset( $data['campaign_trigger_type'] ) && $data['campaign_trigger_type'] !== $stored['data']['campaign_trigger_type'] && ! isset( $data['campaign_trigger_items'] ) ) {
			$data['campaign_trigger_items'] = array();
		}

		if ( isset( $data['campaign_trigger_items'] ) ) {
			$data['campaign_trigger_type'] = $merged['campaign_trigger_type'];
		}

		return $this->persist( $id, $data, $expected_revision );
	}

	private static function merge( array $stored, array $edit ): array {
		if ( ! $edit || array_keys( $edit ) === range( 0, count( $edit ) - 1 ) ) {
			return $edit;
		}

		foreach ( $edit as $key => $value ) {
			$stored[ $key ] = is_array( $value ) && isset( $stored[ $key ] ) && is_array( $stored[ $key ] ) ? self::merge( $stored[ $key ], $value ) : $value;
		}

		return $stored;
	}

	private static function valid_datetime( $value ): bool {
		if ( ! is_string( $value ) || ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/', $value ) || 0 === (int) substr( $value, 0, 4 ) ) {
			return false;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		return $date && $date->format( 'Y-m-d H:i:s' ) === $value;
	}

	private function dates( array $data ) {
		foreach ( array( 'start', 'end' ) as $side ) {
			$key = 'campaign_' . $side . '_date_time';

			if ( 'end' === $side && isset( $data['schedule_end_time_enabled'] ) && 'no' === $data['schedule_end_time_enabled'] ) {
				$data[ $key ] = null;

				continue;
			}

			if ( isset( $data[ 'schedule_' . $side . '_date' ], $data[ 'schedule_' . $side . '_time' ] ) ) {
				$value = trim( $data[ 'schedule_' . $side . '_date' ] . ' ' . $data[ 'schedule_' . $side . '_time' ] );

				if ( '' === $value ) {
					$data[ $key ] = null;
				} else {
					$format = preg_match( '/\d{2}:\d{2}:\d{2}$/', $value ) ? 'Y-m-d H:i:s' : 'Y-m-d H:i';

					$date = \DateTimeImmutable::createFromFormat( '!' . $format, $value, wp_timezone() );

					if ( ! $date || $date->format( $format ) !== $value ) {
						return Editor_Schema::error( 'Invalid schedule date or time.' );
					}

					$data[ $key ] = $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
				}
			}
		}

		if ( 'yes' === ( $data['schedule_end_time_enabled'] ?? '' ) && ! self::valid_datetime( $data['campaign_end_date_time'] ?? null ) ) {
			return Editor_Schema::error( 'An enabled expiry requires a valid end date and time.' );
		}
		return $data;
	}

	private function persist( int $id, array $data, string $revision ) {
		$data = $this->dates( $data );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$data['date_modified'] = current_time( 'mysql' );

		$data['date_modified_gmt'] = current_time( 'mysql', true );

		$result = $this->repository->atomic(
			$id ? array( $id ) : array(),
			function ( &$created ) use ( $id, $data, $revision ) {
				if ( $id ) {
					$guard = $this->checked( $id, $revision );
					if ( is_wp_error( $guard ) ) {
								return $guard;
					}
				}

				return $this->repository->write( $id, $data, $created );
			}
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$this->repository->invalidate( $result );

		return $this->repository->snapshot( $result );
	}

	/** @return array|WP_Error */
	public function clone_campaign( int $id, string $expected_revision ) {
		$source = $this->checked( $id, $expected_revision );

		if ( is_wp_error( $source ) ) {
			return $source;
		}

		$definition = Editor_Registry::get( $source['data']['campaign_type'] );

		if ( ! $definition ) {
			return Editor_Schema::error( 'The legacy provider is not installed.', 501, 'legacy_missing_provider' );
		}

		$data = array_intersect_key( $source['data'], $definition['schema'] );

		foreach ( $definition['schema'] as $key => $schema ) {
			if ( ! empty( $schema['readonly'] ) ) {
				unset( $data[ $key ] );
			}
		}

		foreach ( array( 'campaign_trigger_items', 'campaign_trigger_exclude_items' ) as $key ) {
			if ( ! isset( $data[ $key ] ) ) {
				continue;
			}

			foreach ( $data[ $key ] as &$trigger ) {
				unset( $trigger['trigger_id'], $trigger['campaign_id'] );
			}

			unset( $trigger );
		}

		$data['campaign_name'] = $source['data']['campaign_name'] . ' (copy)';

		// ID-specific V2 CSS lives under the explicitly generated campaign wrapper.
		$view = (string) ( $data['campaign_view_id'] ?? '' );

		if ( $view && preg_match( '/^revx?[-_]campaign[-_]\d+$/', $view ) ) {
			unset( $data['campaign_view_id'] );
		}

		$data['campaign_version'] = ( null === $source['data']['campaign_version'] || '' === $source['data']['campaign_version'] ) ? REVENUE_LEGACY_DATA_VERSION : $source['data']['campaign_version'];

		$data['campaign_status'] = 'draft';

		$data['date_created'] = current_time( 'mysql' );

		$data['date_created_gmt'] = current_time( 'mysql', true );

		$data['date_modified'] = $data['date_created'];

		$data['date_modified_gmt'] = $data['date_created_gmt'];

		$result = $this->repository->atomic(
			array( $id ),
			function ( &$created ) use ( $id, $expected_revision, $data ) {
				$guard = $this->checked( $id, $expected_revision );
				if ( is_wp_error( $guard ) ) {
					return $guard;
				}

				$new_id  = $this->repository->write( 0, $data, $created );
				$rebound = Editor_Serializer::rebind( $data, $id, $new_id );
				$changes = array_diff_assoc( array_filter( $rebound, 'is_string' ), array_filter( $data, 'is_string' ) );
				if ( $changes ) {
					$this->repository->write( $new_id, $changes, $created );
				}

				return $new_id;
			}
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$this->repository->invalidate( $result );

		return $this->repository->snapshot( $result );
	}

	/** Providerless management deliberately permits pausing, never activation. @return array|WP_Error */
	public function set_status( int $id, string $status, string $expected_revision ) {
		$snapshot = $this->checked( $id, $expected_revision );

		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}

		if ( ! in_array( $status, array( 'draft', 'publish' ), true ) ) {
			return Editor_Schema::error( 'Invalid status.' );
		}

		if ( 'publish' === $status && ! Editor_Registry::get( $snapshot['data']['campaign_type'] ) ) {
			return Editor_Schema::error( 'The legacy provider is not installed.', 501, 'legacy_missing_provider' );
		}

		return $this->persist( $id, array( 'campaign_status' => $status ), $expected_revision );
	}

	/** @return true|WP_Error */
	public function delete( int $id, string $expected_revision ) {
		return $this->bulk(
			array(
				array(
					'id'                => $id,
					'expected_revision' => $expected_revision,
				),
			),
			'delete'
		);
	}

	/** Preflight the entire batch within the same storage lock. @return true|WP_Error */
	public function bulk( array $items, string $action, string $status = 'draft' ) {
		if ( ! $items || count( $items ) > 200 || ! in_array( $action, array( 'delete', 'status' ), true ) || ! in_array( $status, array( 'draft', 'publish' ), true ) ) {
			return Editor_Schema::error( 'Invalid batch.' );
		}

		$ids = array_map(
			static function ( $item ) {
				return (int) ( $item['id'] ?? 0 );
			},
			$items
		);

		$result = $this->repository->atomic(
			$ids,
			function ( &$created ) use ( $items, $action, $status ) {
				global $wpdb;
				foreach ( $items as $item ) {
					$snapshot = $this->checked( (int) $item['id'], (string) ( $item['expected_revision'] ?? '' ) );
					if ( is_wp_error( $snapshot ) ) {
								return $snapshot;
					}

					if ( 'status' === $action && 'publish' === $status && ! Editor_Registry::get( $snapshot['data']['campaign_type'] ) ) {
						return Editor_Schema::error( 'Provider unavailable.', 501 );
					}
				}

				foreach ( $items as $item ) {
					$id = (int) $item['id'];
					if ( 'status' === $action ) {
						$this->repository->write( $id, array( 'campaign_status' => $status ), $created );
					} else {
						$this->repository->remove_indexes( $id );
						foreach ( array( 'campaign_meta', 'campaign_triggers', 'campaign_analytics', 'campaigns' ) as $suffix ) {
							if ( false === $wpdb->delete( Editor_Repository::table( $suffix ), array( 'campaigns' === $suffix ? 'id' : 'campaign_id' => $id ) ) || apply_filters( 'revenue_legacy_editor_fail_write', false, 'delete_' . $suffix ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
												throw new \RuntimeException( 'Could not delete campaign.' );
							}
						}
					}
				}

				return true;
			}
		);

		if ( ! is_wp_error( $result ) ) {
			foreach ( $ids as $id ) {
				$this->repository->invalidate( $id );

				if ( 'delete' === $action ) {
					wp_clear_scheduled_hook( 'revenue_campaign_start', array( $id ) );

					wp_clear_scheduled_hook( 'revenue_campaign_end', array( $id ) );
				}
			}
		}

		return $result;
	}
}
