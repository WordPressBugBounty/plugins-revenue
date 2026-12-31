<?php
/**
 * Entry point for one host's copy of Durbin.
 *
 * @package Durbin
 */

namespace Revenue\Includes\Durbin;

defined( 'ABSPATH' ) || exit;

/** Entry point for one host's copy of Durbin. */
final class Durbin {
	/**
	 * Host settings.
	 *
	 * @var array
	 */
	private static $config;

	/**
	 * Register one copy per host namespace.
	 *
	 * @param array $config Host settings.
	 * @throws \InvalidArgumentException For incomplete host configuration.
	 */
	public static function init( array $config ) {
		foreach ( array( 'slug', 'basename', 'name', 'dashboard_page', 'rest_namespace', 'assets_url', 'version' ) as $key ) {
			if ( empty( $config[ $key ] ) || ! is_string( $config[ $key ] ) ) {
				throw new \InvalidArgumentException( 'Missing Durbin config: ' . esc_html( $key ) );
			}
		}
		if ( ! is_callable( $config['milestone'] ?? null ) ) {
			throw new \InvalidArgumentException( 'Durbin requires a milestone callback.' );
		}
		if ( self::$config ) {
			return;
		}
		self::$config = $config;
		// Resolve only ranked candidates. Every copy must see the same outcome
		// if assigning a variant fails temporarily and a lower priority host wins.
		$variant_ready = static function () use ( $config ) {
			static $ready = array();

			return $ready[ get_current_blog_id() ] ??= null !== State::variant( $config['slug'] );
		};
		add_filter(
			State::HOSTS,
			static function ( $hosts, $only = '' ) use ( $config, $variant_ready ) {
				$slug = $config['slug'];
				if ( '' !== $only && $only !== $slug ) {
					return $hosts;
				}
				$milestone      = $only === $slug || Notice::shared_screen() ? self::milestone( $config ) : array();
				$hosts[ $slug ] = array(
					'priority'      => 20,
					'variant_ready' => $variant_ready,
					'deferred'      => ! $milestone,
					'milestone'     => $milestone,
				);
				return $hosts;
			},
			10,
			2
		);
		add_action(
			'admin_init',
			static function () use ( $config ) {
				( new Notice( $config ) )->hooks();
				( new Deactivation( $config ) )->hooks();
			}
		);
		add_action(
			'rest_api_init',
			static function () use ( $config ) {
				( new Rest( $config ) )->register();
			}
		);
	}

	/**
	 * Check local usage at most once per site per request, even with multiple active copies.
	 *
	 * @param array $config Host settings.
	 */
	private static function milestone( array $config ): array {
		static $milestones = array();
		if ( defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			return array();
		}
		$state = State::read();
		if ( null === $state || time() < $state['next_notice_at']
			|| null !== State::status_for( $state['plugins'][ $config['slug'] ] ?? array(), 'notice' ) ) {
			return array();
		}
		$site                         = get_current_blog_id();
		return $milestones[ $site ] ??= $config['milestone']();
	}

	/**
	 * Return the public onboarding fields.
	 */
	public static function summary() {
		return State::summary( self::$config['slug'] );
	}
}
