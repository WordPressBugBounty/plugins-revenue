<?php
/** Raw legacy persistence. Never enters native hydration or singleton filters. */
namespace Revenue\Includes\Legacy_V2;

use WP_Error;

defined( 'ABSPATH' ) || exit;

class Editor_Repository {
	private $dirty_resources = array();

	public static function table( $suffix = 'campaigns' ) {
		global $wpdb;

		return $wpdb->prefix . 'revenue_' . $suffix;
	}

	public function raw( int $id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.

		if ( ! $row ) {
			return null;
		}

		return array(
			'row'      => $row,
			'metadata' => $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE campaign_id = %d ORDER BY meta_id', self::table( 'campaign_meta' ), $id ), ARRAY_A ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
			'triggers' => $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE campaign_id = %d ORDER BY trigger_id', self::table( 'campaign_triggers' ), $id ), ARRAY_A ),
		);
	}

	private static function canonical( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		if ( array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			ksort( $value, SORT_STRING );
		}

		foreach ( $value as &$item ) {
			$item = self::canonical( $item );
		}

		return $value;
	}

	public function snapshot( int $id ): ?array {
		$raw = $this->raw( $id );

		if ( ! $raw ) {
			return null;
		}

		$data = $raw['row'];

		foreach ( array( 'placement_settings', 'campaign_settings', 'text_settings', 'design_settings', 'countdown_settings' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				$decoded = json_decode( $data[ $key ], true );

				if ( is_array( $decoded ) ) {
					$data[ $key ] = $decoded;
				}
			}
		}

				$seen_meta = array();

		foreach ( $raw['metadata'] as $meta ) {
			if ( ! isset( $seen_meta[ $meta['meta_key'] ] ) ) {
				$data[ $meta['meta_key'] ] = maybe_unserialize( $meta['meta_value'] );

				$seen_meta[ $meta['meta_key'] ] = true;
			}
		}

		foreach ( array(
			'campaign_trigger_items'         => 'include',
			'campaign_trigger_exclude_items' => 'exclude',
		) as $key => $action ) {
			$data[ $key ] = array_values(
				array_filter(
					$raw['triggers'],
					static function ( $trigger ) use ( $action ) {
						return $trigger['trigger_action'] === $action;
					}
				)
			);
		}

		foreach ( array( 'start', 'end' ) as $side ) {
			$value = $data[ 'campaign_' . $side . '_date_time' ] ?? '';

			if ( $value && '0000-00-00 00:00:00' !== $value ) {
				$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );

				if ( ! $date || $date->format( 'Y-m-d H:i:s' ) !== $value ) {
					continue;
				}

				$date = $date->setTimezone( wp_timezone() );

				$data[ 'schedule_' . $side . '_date' ] = $date->format( 'Y-m-d' );

				$data[ 'schedule_' . $side . '_time' ] = $date->format( '00' === $date->format( 's' ) ? 'H:i' : 'H:i:s' );
			}
		}

		return array(
			'id'                 => $id,
			'runtime'            => Legacy_V2_Router::get_runtime_for_campaign( $raw['row'] ),
			'revision'           => hash( 'sha256', serialize( self::canonical( $raw ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Hash raw bytes only; this path never unserializes or instantiates objects.
			'data'               => $data,
			'metadata'           => $raw['metadata'],
			'provider_available' => null !== Editor_Registry::get( $data['campaign_type'] ),
		);
	}

	/** Serialized writes, including optimistic comparison, cover row/meta/triggers together. */
	public function atomic( array $ids, callable $operation ) {
		global $wpdb;

		$lock = 'revenue_legacy_' . substr( hash( 'sha256', DB_NAME . $wpdb->prefix ), 0, 40 );

		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
			return Editor_Schema::error( 'Campaign storage is busy. Retry.', 409 );
		}

		$backups = array();

		$created = array();

		$result = null;

		$transactional = true;

		$analytics_backups = array();

		$index_backups = array();

		try {
			foreach ( array( 'campaigns', 'campaign_meta', 'campaign_triggers', 'campaign_analytics' ) as $suffix ) {
				$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', self::table( $suffix ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.

				if ( 'InnoDB' !== $engine ) {
					$transactional = false;
				}
			}

			foreach ( array( $wpdb->postmeta, $wpdb->termmeta ) as $table ) {
				$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.

				if ( 'InnoDB' !== $engine ) {
					$transactional = false;
				}
			}

			foreach ( $ids as $id ) {
				$backups[ $id ] = $this->raw( $id );

				$index_backups[ $id ] = $this->indexes( $id );

				$analytics_backups[ $id ] = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE campaign_id = %d ORDER BY id', self::table( 'campaign_analytics' ), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
			}

			if ( $transactional && false === $wpdb->query( 'START TRANSACTION' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
				throw new \RuntimeException( 'Could not start transaction.' );
			}

			$result = $operation( $created );

			if ( is_wp_error( $result ) ) {
				throw new \RuntimeException( $result->get_error_message(), 0, new \Exception( $result->get_error_code() ) );
			}

			if ( $transactional && false === $wpdb->query( 'COMMIT' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
				throw new \RuntimeException( 'Could not commit campaign.' );
			}

			return $result;
		} catch ( \Throwable $error ) {
			if ( $transactional ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
			} else {
				$restored = true;

				foreach ( array_unique( array_merge( $ids, $created ) ) as $id ) {
					foreach ( $this->indexes( $id ) as $table => $rows ) {
						foreach ( $rows as $row ) {
							$restored = false !== $wpdb->delete( $table, array( 'meta_id' => $row['meta_id'] ) ) && $restored; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
						}

						foreach ( $index_backups[ $id ][ $table ] ?? array() as $row ) {
							$restored = false !== $wpdb->insert( $table, $row ) && $restored; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table or bulk operation, no WP API equivalent.
						}
					}

					foreach ( array( 'campaign_meta', 'campaign_triggers', 'campaign_analytics', 'campaigns' ) as $suffix ) {
						$restored = false !== $wpdb->delete( self::table( $suffix ), array( 'campaigns' === $suffix ? 'id' : 'campaign_id' => $id ) ) && $restored; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
					}

					if ( ! empty( $backups[ $id ] ) ) {
						$backup = $backups[ $id ];

						$restored = false !== $wpdb->insert( self::table(), $backup['row'] ) && $restored; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table or bulk operation, no WP API equivalent.

						foreach ( array(
							'metadata' => 'campaign_meta',
							'triggers' => 'campaign_triggers',
						) as $key => $suffix ) {
							foreach ( $backup[ $key ] as $row ) {
								$restored = false !== $wpdb->insert( self::table( $suffix ), $row ) && $restored; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table or bulk operation, no WP API equivalent.
							}
						}

						foreach ( $analytics_backups[ $id ] ?? array() as $row ) {
							$restored = false !== $wpdb->insert( self::table( 'campaign_analytics' ), $row ) && $restored; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table or bulk operation, no WP API equivalent.
						}

						$restored = $this->raw( $id ) === $backup && $this->indexes( $id ) === $index_backups[ $id ] && $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE campaign_id = %d ORDER BY id', self::table( 'campaign_analytics' ), $id ), ARRAY_A ) === $analytics_backups[ $id ] && $restored; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
					}
				}

				if ( ! $restored ) {
					return Editor_Schema::error( 'Storage failed and recovery could not be confirmed. Restore the database backup.', 500, 'legacy_recovery_failed' );
				}
			}

				return is_wp_error( $result ) ? $result : Editor_Schema::error( $error->getMessage(), 500, 'legacy_storage_failed' );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
		}
	}

	public function write( int $id, array $data, array &$created ) {
		global $wpdb;

		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.

		$owned_columns = array( 'campaign_name', 'campaign_status', 'campaign_type', 'campaign_placement', 'campaign_inpage_position', 'campaign_display_style', 'campaign_behavior', 'campaign_recommendation', 'campaign_trigger_type', 'campaign_trigger_relation', 'campaign_start_date_time', 'campaign_end_date_time', 'placement_settings', 'campaign_version', 'date_created', 'date_created_gmt', 'date_modified', 'date_modified_gmt' );
		$columns = array_values( array_intersect( $columns, $owned_columns ) );
		$row = array();

		foreach ( $data as $key => $value ) {
			if ( in_array( $key, $columns, true ) ) {
				$row[ $key ] = is_array( $value ) ? wp_json_encode( $value ) : $value;
			}
		}

		if ( $id ) {
			$ok = $row ? $wpdb->update( self::table(), $row, array( 'id' => $id ) ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
		} else {
			$ok = $wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table or bulk operation, no WP API equivalent.

			$id = (int) $wpdb->insert_id;

			if ( false !== $ok ) {
				$created[] = $id;

				$data['campaign_slug'] = sanitize_title( $data['campaign_name'] ?? 'legacy-campaign' ) . '-' . $id;
			}
		}

			$this->check( $ok, 'row' );

		foreach ( $data as $key => $value ) {
			if ( ( 'placement_settings' !== $key && in_array( $key, $columns, true ) ) || in_array( $key, array( 'campaign_trigger_items', 'campaign_trigger_exclude_items', 'schedule_start_date', 'schedule_start_time', 'schedule_end_date', 'schedule_end_time' ), true ) ) {
				continue;
			}

			$existing = $wpdb->get_col( $wpdb->prepare( 'SELECT meta_id FROM %i WHERE campaign_id = %d AND meta_key = %s ORDER BY meta_id', self::table( 'campaign_meta' ), $id, $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.

			if ( $existing ) {
				$ok = $wpdb->update( self::table( 'campaign_meta' ), array( 'meta_value' => maybe_serialize( $value ) ), array( 'meta_id' => $existing[0] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- custom table or bulk operation, no WP API equivalent.
			} else {
								$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table or bulk operation, no WP API equivalent.
									self::table( 'campaign_meta' ),
									array(
										'campaign_id' => $id,
										'meta_key'    => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded lookup, meta query required.
										'meta_value'  => maybe_serialize( $value ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- bounded lookup, meta query required.
									)
								);
			}

				$this->check( $ok, 'meta' );
		}

		foreach ( array(
			'campaign_trigger_items'         => 'include',
			'campaign_trigger_exclude_items' => 'exclude',
		) as $key => $action ) {
			if ( ! array_key_exists( $key, $data ) ) {
				continue;
			}

			$old = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE campaign_id = %d AND trigger_action = %s', self::table( 'campaign_triggers' ), $id, $action ), OBJECT_K ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.

			$keep = array();

			foreach ( $data[ $key ] as $item ) {
				$trigger_id = absint( $item['trigger_id'] ?? 0 );

				if ( $trigger_id && ! isset( $old[ $trigger_id ] ) ) {
					throw new \RuntimeException( 'Trigger belongs to another campaign.' );
				}

				$trigger = array_intersect_key( $item, array_flip( array( 'item_id', 'item_quantity', 'item_role', 'discount_value', 'discount_type', 'parent_wildcard' ) ) );

				$trigger['campaign_id'] = $id;

				$trigger['trigger_action'] = $action;

				$trigger['trigger_type'] = 'exclude' === $action ? 'products' : ( $data['campaign_trigger_type'] ?? 'products' );

				if ( $trigger_id ) {
					$ok = $wpdb->update( self::table( 'campaign_triggers' ), $trigger, array( 'trigger_id' => $trigger_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
				} else {
										$ok = $wpdb->insert( self::table( 'campaign_triggers' ), $trigger ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table or bulk operation, no WP API equivalent.

										$trigger_id = (int) $wpdb->insert_id;
				}

					$this->check( $ok, 'trigger' );

					$keep[] = $trigger_id;
			}

			foreach ( $old as $old_id => $item ) {
				if ( ! in_array( (int) $old_id, $keep, true ) ) {
							$this->check( $wpdb->delete( self::table( 'campaign_triggers' ), array( 'trigger_id' => $old_id ) ), 'trigger' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
				}
			}
		}

			$this->reconcile_indexes( $id );

		return $id;
	}

	private function check( $result, $boundary ) {
		if ( false === $result || apply_filters( 'revenue_legacy_editor_fail_write', false, $boundary ) ) {
			throw new \RuntimeException( 'Could not persist campaign ' . $boundary . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static internal boundary, converted to JSON by the service; no HTML output.
		}
	}

	private function indexes( int $id ): array {
		global $wpdb;

		$result = array();

		foreach ( array( $wpdb->postmeta, $wpdb->termmeta ) as $table ) {
			$result[ $table ] = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE meta_key LIKE %s AND meta_value = %s ORDER BY meta_id', $table, $wpdb->esc_like( 'revx_camp_' ) . '%', (string) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
		}

		return $result;
	}

	public function remove_indexes( int $id ): void {
		global $wpdb;

		foreach ( $this->indexes( $id ) as $table => $rows ) {
			foreach ( $rows as $row ) {
				$this->dirty_resources[ $table ][ $row[ $table === $wpdb->postmeta ? 'post_id' : 'term_id' ] ] = true;

				$this->check( $wpdb->delete( $table, array( 'meta_id' => $row['meta_id'] ) ), 'indexes' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table or bulk operation, no WP API equivalent.
			}
		}
	}

	private function reconcile_indexes( int $id ): void {
		global $wpdb;

		$this->remove_indexes( $id );

		$snapshot = $this->snapshot( $id );

		$data = $snapshot['data'];

		$placements = Campaign_Runtime_Bootstrap::get_legacy_functions()->resolve_placement_settings( $data );

		foreach ( $placements as $page => $setting ) {
			if ( ! is_array( $setting ) || 'yes' !== ( $setting['status'] ?? '' ) ) {
				continue;
			}

			$style = sanitize_key( $setting['display_style'] ?? 'inpage' );

			$prefix = 'revx_camp_' . sanitize_key( $page ) . '_' . $style . ( 'inpage' === $style ? '_' . sanitize_key( $setting['inpage_position'] ?? '' ) : '' );

			foreach ( array(
				'campaign_trigger_items'         => 'in',
				'campaign_trigger_exclude_items' => 'ex',
			) as $key => $suffix ) {
				foreach ( $data[ $key ] ?? array() as $trigger ) {
					if ( 'in' === $suffix && 'all_products' === $data['campaign_trigger_type'] ) {
						continue;
					}

					$category = 'category' === $trigger['trigger_type'];

					$table = $category ? $wpdb->termmeta : $wpdb->postmeta;

					$object_key = $category ? 'term_id' : 'post_id';

					$this->check(
						$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table or bulk operation, no WP API equivalent.
							$table,
							array(
								$object_key  => $trigger['item_id'],
								'meta_key'   => $prefix . '_' . $suffix, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded lookup, meta query required.
								'meta_value' => (string) $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- bounded lookup, meta query required.
							)
						),
						'indexes'
					);

					$this->dirty_resources[ $table ][ $trigger['item_id'] ] = true;
				}
			}
		}
	}

	public function invalidate( int $id ): void {
		global $wpdb;

		foreach ( $this->dirty_resources as $table => $ids ) {
			foreach ( array_keys( $ids ) as $object_id ) {
				wp_cache_delete( $object_id, $table === $wpdb->postmeta ? 'post_meta' : 'term_meta' );
			}
		}

		Legacy_V2_Repository::reset_cache();

		wp_cache_set( 'legacy_list_generation', wp_generate_uuid4(), 'revenue_campaigns' );

		Legacy_V2_Router::reset_cache();

		Campaign_Runtime_Bootstrap::get_legacy_functions()->clear_campaign_runtime_cache( $id );

		do_action( 'revenue_legacy_editor_saved', $id );
	}
}
