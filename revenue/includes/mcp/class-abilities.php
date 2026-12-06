<?php
/**
 * Registers the WowRevenue abilities.
 *
 * @package Revenue
 * @since   3.2.0
 */

namespace Revenue\Includes\MCP;

use Revenue\Includes\MCP\Abilities\Analytics_Abilities;
use Revenue\Includes\MCP\Abilities\Campaign_Abilities;
use Revenue\Includes\MCP\Abilities\Lookup_Abilities;
use Revenue\Includes\MCP\Abilities\Settings_Abilities;
use Revenue\Includes\MCP\Abilities\Store_Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Turns WowRevenue tool definitions into WordPress abilities.
 *
 * Each definition is wrapped the same way:
 * - While the tools are enabled, every operation is registered so clients
 *   that cache the tool list can use access upgrades in the same session.
 * - Its permission callback and its execution both check the access policy,
 *   so the check still holds if another plugin replaces the permission
 *   callback through the `wp_register_ability_args` filter.
 * - Changes and refused attempts are written to the activity log.
 * - Unexpected exceptions become a plain error without internal details.
 *
 * The abilities are not exposed through the WordPress REST API, and they are
 * not exposed through the MCP Adapter's shared default server unless the
 * `revenue_mcp_expose_on_default_server` filter allows it. AI assistants
 * reach them through the dedicated WowRevenue MCP server.
 */
final class Abilities {

	/**
	 * Ability category slug.
	 *
	 * @var string
	 */
	const CATEGORY = 'revenue';

	/**
	 * Register the WowRevenue ability category.
	 *
	 * @return void
	 */
	public static function register_category(): void {
		if ( ! Access::is_enabled() || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		if ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( self::CATEGORY ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'WowRevenue', 'revenue' ),
				'description' => __( 'Sales campaigns, product bundles and offers managed by WowRevenue.', 'revenue' ),
			)
		);
	}

	/**
	 * Register every ability while the tools are enabled.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( ! Access::is_enabled() || ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		foreach ( self::definitions() as $name => $definition ) {
			if ( function_exists( 'wp_has_ability' ) && wp_has_ability( $name ) ) {
				continue;
			}
			wp_register_ability( $name, self::to_ability_args( $name, $definition ) );
		}
	}

	/**
	 * Return the names of the registered WowRevenue abilities.
	 *
	 * Calling this initializes the abilities registry when needed. Keep the
	 * catalog independent of the enabled access level: clients may cache it
	 * for the whole session. Permissions are checked when a tool is called.
	 *
	 * @return string[]
	 */
	public static function registered_names(): array {
		if ( ! Access::is_enabled() || ! function_exists( 'wp_has_ability' ) ) {
			return array();
		}
		$names = array();
		foreach ( self::definitions() as $name => $definition ) {
			if ( wp_has_ability( $name ) ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/**
	 * Return every valid tool definition, keyed by ability name.
	 *
	 * Extensions add tools with the `revenue_mcp_ability_definitions`
	 * filter. Definitions are validated here, so a malformed extension entry
	 * is skipped instead of breaking every other tool.
	 *
	 * @return array<string, array>
	 */
	public static function definitions(): array {
		$definitions = array_merge(
			Store_Abilities::definitions(),
			Campaign_Abilities::definitions(),
			Analytics_Abilities::definitions(),
			Lookup_Abilities::definitions(),
			Settings_Abilities::definitions()
		);

		/**
		 * Filters the WowRevenue AI tool definitions.
		 *
		 * Each definition is an array with `label`, `description`, `operation`
		 * ("read", "write" or "delete"), `input_schema`, `callback` and,
		 * optionally, `output_schema` and `idempotent`. Every definition gets
		 * the administrator-only permission check, the access level check and
		 * activity logging automatically. Names must match
		 * `revenue/<lowercase-name>`.
		 *
		 * @since 3.2.0
		 *
		 * @param array<string, array> $definitions Definitions keyed by ability name.
		 */
		$definitions = apply_filters( 'revenue_mcp_ability_definitions', $definitions );

		$valid = array();
		foreach ( is_array( $definitions ) ? $definitions : array() as $name => $definition ) {
			if ( self::is_valid_definition( $name, $definition ) ) {
				$valid[ $name ] = $definition;
			}
		}
		return $valid;
	}

	/**
	 * Check the shape of one definition.
	 *
	 * @param mixed $name       Ability name.
	 * @param mixed $definition Definition.
	 * @return bool
	 */
	private static function is_valid_definition( $name, $definition ): bool {
		return is_string( $name )
			&& 1 === preg_match( '/^revenue\/[a-z0-9-]+$/', $name )
			&& is_array( $definition )
			&& isset( $definition['label'], $definition['description'], $definition['operation'], $definition['input_schema'], $definition['callback'] )
			&& is_string( $definition['label'] )
			&& is_string( $definition['description'] )
			&& in_array( $definition['operation'], array( Access::READ, Access::WRITE, Access::DELETE ), true )
			&& is_array( $definition['input_schema'] )
			&& is_callable( $definition['callback'] )
			&& ( ! isset( $definition['output_schema'] ) || is_array( $definition['output_schema'] ) );
	}

	/**
	 * Build the `wp_register_ability()` arguments for one definition.
	 *
	 * @param string $name       Ability name.
	 * @param array  $definition Definition.
	 * @return array
	 */
	private static function to_ability_args( string $name, array $definition ): array {
		$operation  = $definition['operation'];
		$readonly   = Access::READ === $operation;
		$idempotent = isset( $definition['idempotent'] ) ? (bool) $definition['idempotent'] : Access::WRITE !== $operation;

		/**
		 * Filters whether WowRevenue tools are also listed on the MCP Adapter's
		 * shared default server.
		 *
		 * The dedicated WowRevenue server is always available. The shared
		 * server is off by default because every plugin's public abilities
		 * meet there, behind a transport that only requires a signed-in user.
		 * The administrator-only check still applies to every call.
		 *
		 * @since 3.2.0
		 *
		 * @param bool   $expose Whether to expose the tool. Default false.
		 * @param string $name   Ability name.
		 */
		$on_default_server = (bool) apply_filters( 'revenue_mcp_expose_on_default_server', false, $name );

		$args = array(
			'label'               => $definition['label'],
			'description'         => $definition['description'],
			'category'            => self::CATEGORY,
			'input_schema'        => $definition['input_schema'],
			'execute_callback'    => static function ( $input = array() ) use ( $name, $definition ) {
				return Abilities::execute( $name, $definition, $input );
			},
			'permission_callback' => static function () use ( $name, $operation ) {
				return Abilities::authorize( $name, $operation );
			},
			'meta'                => array(
				'annotations'  => array(
					'readonly'      => $readonly,
					'destructive'   => Access::DELETE === $operation,
					'idempotent'    => $idempotent,
					'openWorldHint' => false,
				),
				'show_in_rest' => false,
				'mcp'          => array(
					'public' => $on_default_server,
					'type'   => 'tool',
				),
			),
		);
		if ( isset( $definition['output_schema'] ) ) {
			$args['output_schema'] = $definition['output_schema'];
		}
		return $args;
	}

	/**
	 * Permission callback shared by every WowRevenue ability.
	 *
	 * @param string $name      Ability name.
	 * @param string $operation Operation kind.
	 * @return true|\WP_Error
	 */
	public static function authorize( string $name, string $operation ) {
		$allowed = Access::check( $operation );
		if ( is_wp_error( $allowed ) && is_user_logged_in() ) {
			Activity_Log::record( $name, Activity_Log::DENIED, '', $allowed->get_error_code() );
		}
		return $allowed;
	}

	/**
	 * Execute callback shared by every WowRevenue ability.
	 *
	 * @param string $name       Ability name.
	 * @param array  $definition Definition.
	 * @param mixed  $input      Validated input.
	 * @return mixed|\WP_Error
	 */
	public static function execute( string $name, array $definition, $input ) {
		// Defense in depth: the permission callback can be replaced by other code.
		$allowed = self::authorize( $name, $definition['operation'] );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		// Core validates input against the schema but passes it on as sent, so
		// coerce it to the schema types: (bool) "false" would otherwise be true.
		$input = rest_sanitize_value_from_schema( is_array( $input ) ? $input : array(), $definition['input_schema'], 'input' );
		if ( is_wp_error( $input ) ) {
			return $input;
		}
		$input = is_array( $input ) ? $input : array();
		try {
			$result = Pro_Features::check_input( $name, $input );
			if ( ! is_wp_error( $result ) ) {
				$result = call_user_func( $definition['callback'], $input );
			}
		} catch ( \Throwable $error ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( $name . ': ' . $error->getMessage(), array( 'source' => 'revenue-mcp' ) );
			}
			$result = new \WP_Error( 'revenue_mcp_failed', __( 'The WowRevenue tool stopped because of an unexpected error. Details are in the WooCommerce log under "revenue-mcp".', 'revenue' ) );
		}

		if ( Access::READ !== $definition['operation'] ) {
			Activity_Log::record(
				$name,
				is_wp_error( $result ) ? Activity_Log::ERROR : Activity_Log::SUCCESS,
				self::object_id( $result, $input ),
				is_wp_error( $result ) ? (string) $result->get_error_code() : ''
			);
		}

		return $result;
	}

	/**
	 * Find the ID of the record a tool changed, for the activity log.
	 *
	 * @param mixed $result Tool result.
	 * @param array $input  Tool input.
	 * @return string
	 */
	private static function object_id( $result, array $input ): string {
		if ( is_array( $result ) ) {
			if ( isset( $result['id'] ) && is_scalar( $result['id'] ) ) {
				return (string) $result['id'];
			}
			foreach ( $result as $value ) {
				if ( is_array( $value ) && isset( $value['id'] ) && is_scalar( $value['id'] ) ) {
					return (string) $value['id'];
				}
			}
		}
		foreach ( array( 'id', 'name' ) as $key ) {
			if ( isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ) {
				return (string) $input[ $key ];
			}
		}
		return '';
	}
}
