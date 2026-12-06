<?php
/**
 * Access policy for the WowRevenue AI tools.
 *
 * @package Revenue
 * @since   3.2.0
 */

namespace Revenue\Includes\MCP;

defined( 'ABSPATH' ) || exit;

/**
 * Decides who may use the WowRevenue AI tools and which operations are allowed.
 *
 * Every entry point asks this class: the MCP transport, each ability's
 * permission check and each ability's execution. The rules therefore live in
 * one place and cannot drift apart.
 *
 * Two independent conditions must both hold:
 * 1. The connected WordPress user is an administrator (`manage_options`).
 *    This capability is deliberately not filterable, so shop managers and
 *    other roles never gain AI access through the wider WowRevenue menu
 *    access settings (`revenue_admin_menu_capability`).
 * 2. The store owner turned the tools on and the access level permits the
 *    operation. The level is stored in its own option so that settings
 *    imports, resets or the general settings screen never change it.
 */
final class Access {

	/**
	 * Option holding the AI tools settings.
	 *
	 * @var string
	 */
	const OPTION = 'revenue_mcp_settings';

	/**
	 * Capability required for every AI tool request.
	 *
	 * @var string
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Access level: AI tools are turned off. This is the default.
	 *
	 * @var string
	 */
	const LEVEL_OFF = 'off';

	/**
	 * Access level: AI tools may only read data.
	 *
	 * @var string
	 */
	const LEVEL_READ = 'read';

	/**
	 * Access level: AI tools may read, create and edit data.
	 *
	 * @var string
	 */
	const LEVEL_WRITE = 'write';

	/**
	 * Access level: AI tools may also delete data.
	 *
	 * @var string
	 */
	const LEVEL_FULL = 'full';

	/**
	 * Operation kind: reading data.
	 *
	 * @var string
	 */
	const READ = 'read';

	/**
	 * Operation kind: creating or editing data.
	 *
	 * @var string
	 */
	const WRITE = 'write';

	/**
	 * Operation kind: deleting data.
	 *
	 * @var string
	 */
	const DELETE = 'delete';

	/**
	 * Return every supported access level, from most to least restrictive.
	 *
	 * @return string[]
	 */
	public static function levels(): array {
		return array( self::LEVEL_OFF, self::LEVEL_READ, self::LEVEL_WRITE, self::LEVEL_FULL );
	}

	/**
	 * Access levels with their label and description, for screens.
	 *
	 * @return array<string, string[]>
	 */
	public static function level_labels(): array {
		$labels = array(
			self::LEVEL_OFF   => array(
				__( 'Off', 'revenue' ),
				__( 'AI assistants cannot use WowRevenue.', 'revenue' ),
			),
			self::LEVEL_READ  => array(
				__( 'Read only', 'revenue' ),
				__( 'Look up campaigns, their performance, settings, products and categories. Nothing can be changed.', 'revenue' ),
			),
			self::LEVEL_WRITE => array(
				__( 'Read and write', 'revenue' ),
				__( 'Also create, edit, duplicate, turn on and turn off campaigns, and change settings. Nothing can be deleted.', 'revenue' ),
			),
			self::LEVEL_FULL  => array(
				__( 'Full access', 'revenue' ),
				__( 'Also delete campaigns.', 'revenue' ),
			),
		);

		/**
		 * Filters the access level descriptions shown on the AI Tools and consent screens.
		 *
		 * Extensions that add tools describe them here. The levels themselves
		 * cannot be changed.
		 *
		 * @since 3.2.0
		 *
		 * @param array<string, string[]> $labels Label and description keyed by level.
		 */
		$filtered = apply_filters( 'revenue_mcp_level_labels', $labels );
		foreach ( array_keys( $labels ) as $level ) {
			if ( isset( $filtered[ $level ][0], $filtered[ $level ][1] ) && is_string( $filtered[ $level ][0] ) && is_string( $filtered[ $level ][1] ) ) {
				$labels[ $level ] = array( $filtered[ $level ][0], $filtered[ $level ][1] );
			}
		}
		return $labels;
	}

	/**
	 * Return the configured access level.
	 *
	 * Anything other than a known level, including a missing or corrupted
	 * option, resolves to "off".
	 *
	 * The MCP Adapter's STDIO server (`wp mcp-adapter serve`) is one WP-CLI
	 * process for the whole conversation, and WordPress keeps options in
	 * memory for the life of a process. Without dropping that copy, a level
	 * saved on the admin screen would never reach the running session, so
	 * "Read only" or "Off" would still allow changes. HTTP requests start
	 * fresh every time and keep using the cache.
	 *
	 * @return string
	 */
	public static function level(): string {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			wp_cache_delete( self::OPTION, 'options' );
		}
		$settings = get_option( self::OPTION, array() );
		$level    = is_array( $settings ) && isset( $settings['access'] ) && is_string( $settings['access'] ) ? $settings['access'] : self::LEVEL_OFF;

		return in_array( $level, self::levels(), true ) ? $level : self::LEVEL_OFF;
	}

	/**
	 * Store a new access level.
	 *
	 * Callers are responsible for authorizing the change; the admin screen
	 * checks the capability and a nonce before calling this.
	 *
	 * @param string $level New access level.
	 * @return bool True when the level is valid and stored.
	 */
	public static function set_level( string $level ): bool {
		if ( ! in_array( $level, self::levels(), true ) ) {
			return false;
		}

		$settings           = get_option( self::OPTION, array() );
		$settings           = is_array( $settings ) ? $settings : array();
		$settings['access'] = $level;

		update_option( self::OPTION, $settings, false );

		return self::level() === $level;
	}

	/**
	 * Whether the AI tools are turned on at any level.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return self::LEVEL_OFF !== self::level();
	}

	/**
	 * Whether an access level permits an operation.
	 *
	 * @param string      $operation One of the READ, WRITE or DELETE constants.
	 * @param string|null $level     Level to test. Defaults to the configured level.
	 * @return bool
	 */
	public static function level_allows( string $operation, $level = null ): bool {
		$level = is_string( $level ) ? $level : self::level();
		$rank  = array(
			self::LEVEL_OFF   => 0,
			self::LEVEL_READ  => 1,
			self::LEVEL_WRITE => 2,
			self::LEVEL_FULL  => 3,
		);
		$need  = array(
			self::READ   => 1,
			self::WRITE  => 2,
			self::DELETE => 3,
		);

		if ( ! isset( $rank[ $level ], $need[ $operation ] ) ) {
			return false;
		}

		return $rank[ $level ] >= $need[ $operation ];
	}

	/**
	 * Whether the current user may use the AI tools at all.
	 *
	 * @return bool
	 */
	public static function current_user_is_allowed(): bool {
		return is_user_logged_in() && current_user_can( self::CAPABILITY );
	}

	/**
	 * Authorize one operation for the current request.
	 *
	 * The messages are written for the AI assistant and the store owner, and
	 * never reveal more than whether the tools are available.
	 *
	 * @param string $operation One of the READ, WRITE or DELETE constants.
	 * @return true|\WP_Error
	 */
	public static function check( string $operation ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'revenue_mcp_unauthenticated',
				__( 'Sign in with a WordPress administrator account, through OAuth or an application password, to use the WowRevenue AI tools.', 'revenue' ),
				array( 'status' => 401 )
			);
		}

		if ( ! current_user_can( self::CAPABILITY ) ) {
			return new \WP_Error(
				'revenue_mcp_forbidden',
				__( 'Only store administrators can use the WowRevenue AI tools.', 'revenue' ),
				array( 'status' => 403 )
			);
		}

		$level = self::level();
		if ( self::level_allows( $operation, $level ) ) {
			return true;
		}

		if ( self::LEVEL_OFF === $level ) {
			$message = __( 'The WowRevenue AI tools are turned off. An administrator can turn them on in WowRevenue > Mcp Tools.', 'revenue' );
		} elseif ( self::DELETE === $operation && self::LEVEL_WRITE === $level ) {
			$message = __( 'Deleting is turned off for the WowRevenue AI tools. An administrator can allow it in WowRevenue > Mcp Tools.', 'revenue' );
		} else {
			$message = __( 'The WowRevenue AI tools are in read-only mode. An administrator can allow changes in WowRevenue > Mcp Tools.', 'revenue' );
		}

		return new \WP_Error( 'revenue_mcp_access_level', $message, array( 'status' => 403 ) );
	}
}
