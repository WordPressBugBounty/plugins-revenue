<?php
/**
 * Per-site consent shared by all Durbin copies.
 *
 * @package Durbin
 */

namespace Revenue\Includes\Durbin;

defined( 'ABSPATH' ) || exit;

/** Per-site consent shared by all Durbin copies. */
final class State {
	/** Cross-product registry shared with the other WPXPO hosts. */
	public const HOSTS = 'wpxpo_durbin_hosts';

	private const OPTION                = 'wpxpo_durbin';
	private const ALLOW_COOLDOWN_DAYS   = 30;
	private const DECLINE_COOLDOWN_DAYS = 15;
	private const RECOVERY_DELAY        = 5 * MINUTE_IN_SECONDS;

	/**
	 * Preserve unknown fields. Never treat an unreadable choice as undecided.
	 *
	 * @return array|null Null when a copy cannot interpret the registry.
	 */
	public static function read() {
		$state = get_option( self::OPTION, array() );
		if ( ! is_array( $state ) ) {
			return null;
		}
		$state += array(
			'schema'         => 1,
			'next_notice_at' => 0,
			'plugins'        => array(),
		);
		if ( 1 !== $state['schema'] || ! is_array( $state['plugins'] )
			|| ! is_int( $state['next_notice_at'] ) || $state['next_notice_at'] < 0 ) {
			return null;
		}
		foreach ( $state['plugins'] as $slug => $plugin ) {
			if ( '' === $slug || ! is_array( $plugin ) || ! self::valid_entry( $plugin ) ) {
				return null;
			}
		}
		return $state;
	}

	/**
	 * Check the fields understood by schema 1, including sibling entries.
	 *
	 * @param array $plugin Stored host entry.
	 */
	private static function valid_entry( $plugin ) {
		$fields = array(
			'variant' => array( 'a', 'b' ),
			'status'  => array( 'allowed', 'declined' ),
			'source'  => array( 'notice', 'onboarding', 'deactivation' ),
		);
		foreach ( $fields as $key => $values ) {
			if ( array_key_exists( $key, $plugin ) && ! in_array( $plugin[ $key ], $values, true ) ) {
				return false;
			}
		}
		if ( array_key_exists( 'at', $plugin ) && ( ! is_int( $plugin['at'] ) || $plugin['at'] < 0 ) ) {
			return false;
		}
		if ( array_key_exists( 'prompts', $plugin ) ) {
			// Entries without a decision may still contain historical prompt outcomes.
			if ( ! is_array( $plugin['prompts'] ) || ( isset( $plugin['status'] ) && ! isset( $plugin['source'], $plugin['at'], $plugin['prompts'][ $plugin['source'] ] ) ) ) {
				return false;
			}
			foreach ( $plugin['prompts'] as $source => $outcome ) {
				if ( ! in_array( $source, $fields['source'], true ) || ! in_array( $outcome, array( 'declined', 'pending', 'failed', 'collected' ), true ) ) {
					return false;
				}
			}
		}
		return isset( $plugin['status'] ) || ( ! isset( $plugin['source'] ) && ! isset( $plugin['at'] ) );
	}

	/** Report a local failure without exposing stored data. */
	public static function unavailable() {
		return new \WP_Error( 'durbin_unavailable', __( 'Consent information is unavailable.', 'revenue' ), array( 'status' => 503 ) );
	}

	/**
	 * Serialize mutations across all copies on this site. Never do HTTP here.
	 *
	 * @param callable $change Mutates the registry by reference. Null deletes it.
	 * @return bool|\WP_Error True for a committed change, false for a no-op.
	 */
	private static function update( callable $change ) {
		return Option_Lock::run(
			self::OPTION,
			static function () use ( $change ) {
				$before = self::read();
				if ( null === $before ) {
					return self::unavailable();
				}
				$state = $before;
				$change( $state );
				if ( $state === $before ) {
					return false;
				}
				if ( null === $state ) {
					$saved = false === get_option( self::OPTION ) || delete_option( self::OPTION );
				} else {
					$saved = update_option( self::OPTION, $state, true ) && get_option( self::OPTION ) === $state;
				}
				if ( ! $saved ) {
					return new \WP_Error( 'durbin_storage', __( 'Could not save your choice.', 'revenue' ), array( 'status' => 500 ) );
				}
				return true;
			}
		);
	}

	/**
	 * Assign a random group on first use and reuse it on subsequent visits.
	 *
	 * @param string $slug Host identifier.
	 */
	public static function variant( $slug ) {
		$state = self::read();
		if ( null === $state ) {
			return null;
		}

		$variant = $state['plugins'][ $slug ]['variant'] ?? null;
		if ( ! $variant ) {
			$variant = wp_rand( 0, 1 ) ? 'a' : 'b';
			$result  = self::update(
				static function ( &$state ) use ( $slug, $variant ) {
					$state['plugins'][ $slug ]['variant'] = $state['plugins'][ $slug ]['variant'] ?? $variant;
				}
			);
			if ( is_wp_error( $result ) ) {
				return null;
			}
			$variant = self::read()['plugins'][ $slug ]['variant'] ?? null;
		}
		return $variant;
	}

	/**
	 * Older entries have no receipt. Keep previous Allows closed to avoid sending twice.
	 *
	 * @param array $plugin Stored host entry.
	 */
	private static function prompts( $plugin ) {
		if ( ! isset( $plugin['status'] ) ) {
			return array();
		}
		if ( isset( $plugin['prompts'] ) ) {
			return $plugin['prompts'];
		}
		$outcome = 'allowed' === $plugin['status'] ? 'collected' : 'declined';
		if ( ! isset( $plugin['source'] ) ) {
			return array(
				'notice'     => $outcome,
				'onboarding' => $outcome,
			);
		}
		return array( $plugin['source'] => $outcome );
	}

	/**
	 * Identify an interrupted delivery without exposing the receipt ID. This is
	 * only a guard against stale forms, never permission to send automatically.
	 *
	 * @param array $plugin Stored host entry.
	 */
	public static function recovery_key( $plugin ) {
		$source = $plugin['source'] ?? '';
		if ( 'pending' !== ( $plugin['prompts'][ $source ] ?? null )
			|| ! isset( $plugin['at'] ) || time() < $plugin['at'] + self::RECOVERY_DELAY
			|| ! is_string( $plugin['delivery_id'] ?? '' )
			|| in_array( 'collected', $plugin['prompts'], true ) ) {
			return '';
		}
		return hash( 'sha256', $source . '|' . $plugin['at'] . '|' . ( $plugin['delivery_id'] ?? '' ) );
	}

	/**
	 * Preserve previous decisions while allowing explicit recovery of an interrupted send.
	 *
	 * @param array  $plugin Stored host entry.
	 * @param string $source Prompt to check.
	 */
	public static function status_for( $plugin, $source ) {
		$prompts = self::prompts( $plugin );
		if ( in_array( 'collected', $prompts, true ) ) {
			return 'allowed';
		}
		// A setup refusal also settles this product's email banner, including in stale tabs.
		if ( 'notice' === $source && 'declined' === ( $prompts['onboarding'] ?? null ) ) {
			return 'declined';
		}
		$outcome = $prompts[ $source ] ?? null;
		if ( 'declined' !== $outcome && self::recovery_key( $plugin ) ) {
			return null;
		}
		if ( null === $outcome || ( 'notice' === $source && 'failed' === $outcome ) ) {
			return in_array( 'pending', $prompts, true ) ? 'pending' : null;
		}
		return 'declined' === $outcome ? 'declined' : 'allowed';
	}

	/**
	 * Return the prompt's own choice and the shared collection result.
	 *
	 * @param string $slug   Host identifier.
	 * @param string $source Prompt to check.
	 */
	public static function summary( $slug, $source = 'onboarding' ) {
		$variant = self::variant( $slug );
		$state   = self::read();
		if ( null === $variant || null === $state ) {
			return null;
		}
		$plugin  = $state['plugins'][ $slug ] ?? array();
		$summary = array(
			'variant'   => $variant,
			'status'    => self::status_for( $plugin, $source ),
			'collected' => in_array( 'collected', self::prompts( $plugin ), true ),
		);
		$retry   = self::recovery_key( $plugin );
		if ( $retry && null === $summary['status'] ) {
			$summary['retry'] = $retry;
		}
		return $summary;
	}

	/**
	 * Bind feedback to this installation before releasing the lock for HTTP.
	 * A previously decided host can send feedback without changing its choice.
	 *
	 * @param string $slug Host identifier.
	 * @return array|\WP_Error Variant and local feedback ID, or a storage error.
	 */
	public static function prepare_feedback( $slug ) {
		$context = array();
		$result  = self::update(
			static function ( &$state ) use ( $slug, &$context ) {
				$plugin  = $state['plugins'][ $slug ] ?? array();
				$variant = $plugin['variant'] ?? ( wp_rand( 0, 1 ) ? 'a' : 'b' );
				$context = array(
					'variant'     => $variant,
					'feedback_id' => null,
				);
				if ( ! isset( $plugin['status'] ) ) {
					$plugin['variant']         = $variant;
					$plugin['feedback_id']     = $plugin['feedback_id'] ?? bin2hex( random_bytes( 16 ) );
					$state['plugins'][ $slug ] = $plugin;
					$context['feedback_id']    = $plugin['feedback_id'];
				}
			}
		);
		return is_wp_error( $result ) ? $result : $context;
	}

	/**
	 * Reserve at most one attempt per prompt. Deactivation preserves any earlier choice.
	 *
	 * @param string      $slug       Host identifier.
	 * @param string      $status     Allowed or declined.
	 * @param string      $source     Interface that prompted the choice.
	 * @param string|null $attempt_id Local ID for the outgoing request or accepted feedback.
	 * @param string      $retry      Interrupted attempt shown on the submitting form.
	 */
	public static function decide( $slug, $status, $source, $attempt_id = null, $retry = '' ) {
		return self::update(
			static function ( &$state ) use ( $slug, $status, $source, $attempt_id, $retry ) {
				$plugin = $state['plugins'][ $slug ] ?? array();
				if ( 'deactivation' === $source &&
					( isset( $plugin['status'] ) || ! isset( $plugin['feedback_id'] ) || $plugin['feedback_id'] !== $attempt_id ) ) {
					return;
				}
				// Block stale opt-ins during a shared cooldown, but still save a dismissal.
				$current = self::status_for( $plugin, $source );
				if ( null !== $current || self::recovery_key( $plugin ) !== $retry
					|| ( 'notice' === $source && 'allowed' === $status && time() < $state['next_notice_at'] ) ) {
					return;
				}
				unset( $plugin['feedback_id'] );
				$now     = time();
				$prompts = self::prompts( $plugin );
				if ( $retry ) {
					// Retire the old reservation only when the admin makes a fresh choice.
					unset( $prompts[ $plugin['source'] ], $plugin['delivery_id'] );
				}
				if ( ! isset( $plugin['variant'] ) ) {
					$plugin['variant'] = wp_rand( 0, 1 ) ? 'a' : 'b';
				}
				$prompts[ $source ] = 'declined' === $status ? 'declined' : 'pending';
				if ( 'deactivation' === $source ) {
					$prompts[ $source ] = 'collected';
				} elseif ( 'allowed' === $status ) {
					$plugin['delivery_id'] = $attempt_id;
				}
				// Keep the latest choice in the original fields for older Durbin copies.
				$plugin['status']  = $status;
				$plugin['source']  = $source;
				$plugin['at']      = $now;
				$plugin['prompts'] = $prompts;

				$state['plugins'][ $slug ] = $plugin;
				if ( 'notice' === $source && 'declined' === $status ) {
					// A banner in an already open tab may predate a longer shared cooldown.
					$state['next_notice_at'] = max( $state['next_notice_at'], $now + self::DECLINE_COOLDOWN_DAYS * DAY_IN_SECONDS );
				}
			}
		);
	}

	/**
	 * Finish a reserved attempt without recreating a removed or reset entry.
	 *
	 * @param string      $slug       Host identifier.
	 * @param string      $source     Prompt that sent the request.
	 * @param bool        $collected  Whether the service accepted the data.
	 * @param string|null $attempt_id Local ID of the reserved delivery, absent on older entries.
	 */
	public static function finish_delivery( $slug, $source, $collected, $attempt_id = null ) {
		return self::update(
			static function ( &$state ) use ( $slug, $source, $collected, $attempt_id ) {
				$plugin = $state['plugins'][ $slug ] ?? array();
				if ( ! isset( $plugin['status'] ) || ( $plugin['delivery_id'] ?? null ) !== $attempt_id
					|| 'pending' !== ( $plugin['prompts'][ $source ] ?? null ) ) {
					return;
				}
				unset( $state['plugins'][ $slug ]['delivery_id'] );
				$state['plugins'][ $slug ]['prompts'][ $source ] = $collected ? 'collected' : 'failed';
				if ( $collected ) {
					// Another host may have started a later cooldown while delivery was in flight.
					$state['next_notice_at'] = max( $state['next_notice_at'], $plugin['at'] + self::ALLOW_COOLDOWN_DAYS * DAY_IN_SECONDS );
				}
			}
		);
	}

	/**
	 * Ask all compatible WPXPO hosts, or just the host of the current dashboard.
	 *
	 * @param string $only Optional host slug.
	 */
	public static function hosts( $only = '' ) {
		return apply_filters( self::HOSTS, array(), $only ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Fixed wpxpo_durbin_hosts hook shared by all WPXPO plugins; renaming it would break their consent coordination.
	}

	/**
	 * Remove only this host, keeping the rotation for remaining hosts.
	 *
	 * @param string $slug Host identifier.
	 */
	public static function uninstall( $slug ) {
		if ( false === get_option( self::OPTION ) ) {
			return false;
		}
		$hosts = self::hosts();
		unset( $hosts[ $slug ] );
		return self::update(
			static function ( &$state ) use ( $slug, $hosts ) {
				unset( $state['plugins'][ $slug ] );
				if ( ! $hosts && ! $state['plugins'] ) {
					$state = null;
				}
			}
		);
	}
}
