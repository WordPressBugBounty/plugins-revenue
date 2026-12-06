<?php
/**
 * The WowRevenue MCP server.
 *
 * @package Revenue
 * @since   3.2.0
 */

namespace Revenue\Includes\MCP;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the dedicated WowRevenue server on the MCP Adapter.
 *
 * The server lives at `/wp-json/revenue/mcp`. Its transport only accepts
 * signed-in administrators while the AI tools are turned on, and every tool
 * checks the same policy again when it runs.
 *
 * WowRevenue does not bundle or start the MCP Adapter. The server is created
 * only when the MCP Adapter plugin, or another plugin that ships it, runs the
 * `mcp_adapter_init` action.
 */
final class Server {

	/**
	 * Server ID on the MCP Adapter.
	 *
	 * @var string
	 */
	const ID = 'revenue';

	/**
	 * REST namespace of the server endpoint.
	 *
	 * @var string
	 */
	const ROUTE_NAMESPACE = 'revenue';

	/**
	 * REST route of the server endpoint.
	 *
	 * @var string
	 */
	const ROUTE = 'mcp';

	/**
	 * MCP Adapter HTTP transport class.
	 *
	 * @var string
	 */
	const TRANSPORT = 'WP\\MCP\\Transport\\HttpTransport';

	/**
	 * Plugin file of the MCP Adapter plugin from WordPress.org.
	 *
	 * @var string
	 */
	const ADAPTER_PLUGIN = 'mcp-adapter/mcp-adapter.php';

	/**
	 * Return the endpoint URL AI clients connect to.
	 *
	 * @return string
	 */
	public static function endpoint(): string {
		return self::rest_route_url( self::ROUTE_NAMESPACE . '/' . self::ROUTE );
	}

	/**
	 * Address of a REST route, also while plugins are still loading.
	 *
	 * rest_url() reads `$wp_rewrite`, which WordPress creates after
	 * `plugins_loaded`. Other plugins can ask for the current user before then,
	 * and that runs the OAuth sign-in (OAuth::authenticate()). Until the rewrite
	 * object exists, this builds the address the way get_rest_url() does, without
	 * the `rest_url` filter, whose callbacks may not expect to run that early.
	 * OAuth::authenticate_rest() checks a token again with the filtered address
	 * once the REST API runs.
	 *
	 * @param string $route Route, for example "revenue/mcp".
	 * @return string
	 */
	public static function rest_route_url( string $route ): string {
		if ( isset( $GLOBALS['wp_rewrite'] ) ) {
			return rest_url( $route );
		}

		$path      = '/' . ltrim( $route, '/' );
		$structure = (string) get_option( 'permalink_structure' );
		if ( '' === $structure ) {
			$url = add_query_arg( 'rest_route', $path, trailingslashit( get_home_url( null, '', 'rest' ) ) . 'index.php' );
		} else {
			// The same test as WP_Rewrite::using_index_permalinks().
			$index = preg_match( '#^/*index\.php#', $structure ) ? 'index.php/' : '';
			$url   = get_home_url( null, $index . rest_get_url_prefix(), 'rest' ) . $path;
		}

		$server = isset( $_SERVER['SERVER_NAME'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_NAME'] ) ) : '';
		if ( ( is_ssl() && '' !== $server && wp_parse_url( get_home_url(), PHP_URL_HOST ) === $server ) || ( is_admin() && force_ssl_admin() ) ) {
			$url = set_url_scheme( $url, 'https' );
		}
		return $url;
	}

	/**
	 * Whether an MCP Adapter runs on this site, so the server endpoint exists.
	 *
	 * Either the MCP Adapter plugin started it, which loads the adapter class
	 * on every request, or WooCommerce starts its bundled copy on REST requests
	 * because its MCP feature is on. The class is checked without the
	 * autoloader: WooCommerce ships the adapter in its Composer class map, so
	 * autoloading would find it even when nothing starts it and the endpoint
	 * does not exist.
	 *
	 * @return bool
	 */
	public static function adapter_available(): bool {
		$running = class_exists( 'WP\\MCP\\Core\\McpAdapter', false )
			|| ( class_exists( 'Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) && \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'mcp_integration' ) );

		return $running && class_exists( self::TRANSPORT );
	}

	/**
	 * Whether the MCP Adapter plugin is installed but not active.
	 *
	 * @return bool
	 */
	public static function adapter_installed_inactive(): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return file_exists( WP_PLUGIN_DIR . '/' . self::ADAPTER_PLUGIN ) && ! is_plugin_active( self::ADAPTER_PLUGIN );
	}

	/**
	 * Create the server. Runs on the `mcp_adapter_init` action.
	 *
	 * @param object $adapter MCP Adapter instance.
	 * @return void
	 */
	public static function create( $adapter ): void {
		if ( ! Access::is_enabled() || ! is_object( $adapter ) || ! method_exists( $adapter, 'create_server' ) || ! class_exists( self::TRANSPORT ) ) {
			return;
		}

		/**
		 * Filters the abilities served as tools by the WowRevenue MCP server.
		 *
		 * @since 3.2.0
		 *
		 * @param string[] $tools Ability names.
		 */
		$tools = apply_filters( 'revenue_mcp_server_tools', Abilities::registered_names() );
		$tools = is_array( $tools ) ? array_values( array_unique( array_filter( $tools, 'is_string' ) ) ) : array();
		if ( empty( $tools ) ) {
			return;
		}

		$debug         = defined( 'WP_DEBUG' ) && WP_DEBUG;
		$error_handler = $debug && class_exists( 'WP\\MCP\\Infrastructure\\ErrorHandling\\ErrorLogMcpErrorHandler' )
			? 'WP\\MCP\\Infrastructure\\ErrorHandling\\ErrorLogMcpErrorHandler'
			: null;
		$observability = class_exists( 'WP\\MCP\\Infrastructure\\Observability\\NullMcpObservabilityHandler' )
			? 'WP\\MCP\\Infrastructure\\Observability\\NullMcpObservabilityHandler'
			: null;

		try {
			$adapter->create_server(
				self::ID,
				self::ROUTE_NAMESPACE,
				self::ROUTE,
				__( 'WowRevenue', 'revenue' ),
				self::instructions(),
				REVENUE_VER,
				array( self::TRANSPORT ),
				$error_handler,
				$observability,
				$tools,
				array(),
				array(),
				array( __CLASS__, 'transport_permission' )
			);
		} catch ( \Throwable $error ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( 'The WowRevenue MCP server could not start: ' . $error->getMessage(), array( 'source' => 'revenue-mcp' ) );
			}
		}
	}

	/**
	 * Transport permission: signed-in administrators while the tools are on.
	 *
	 * Refused connections from signed-in users, such as a shop manager's
	 * application password, are recorded in the activity log.
	 *
	 * @return true|\WP_Error
	 */
	public static function transport_permission() {
		$allowed = Access::check( Access::READ );
		if ( is_wp_error( $allowed ) && is_user_logged_in() ) {
			Activity_Log::record( 'revenue/connect', Activity_Log::DENIED, '', (string) $allowed->get_error_code() );
		}
		return $allowed;
	}

	/**
	 * Instructions sent to AI clients when they connect.
	 *
	 * @return string
	 */
	public static function instructions(): string {
		$instructions  = __( 'Tools for WowRevenue, the sales campaign plugin of this WooCommerce store: product bundles, volume discounts, buy X get Y offers, frequently bought together offers and more. Start with revenue-get-store-overview, which lists the campaign types this store can use. Find product and category IDs with revenue-search-products and revenue-search-categories before creating campaigns. Read a campaign with revenue-get-campaign before changing it with revenue-update-campaign; list settings are replaced as a whole, so send the complete list. Read settings with revenue-get-settings before changing them with revenue-update-settings; read-only settings must be changed by the store owner on the Settings screen. Changes apply to the live store: new campaigns are drafts unless active is true, so tell the store owner what you created, and confirm with them before deleting anything. Prices use the store currency, and dates use YYYY-MM-DD in the store timezone.', 'revenue' );
		$instructions .= ' ' . __( 'The tool list stays the same across enabled access levels; each call checks the current permissions. Access can change during this session. Before refusing a request because of an earlier access level or permission denial, call revenue-get-store-overview again to read ai_access_level, even if the store owner has not mentioned changing access. Retry their requested operation when the current access level allows it.', 'revenue' );

		$instructions .= ' ' . Pro_Features::instructions() . ' ' . Support::instructions();

		/**
		 * Filters the instructions sent to AI assistants when they connect.
		 *
		 * Extensions that add tools add a sentence about them here.
		 *
		 * @since 3.2.0
		 *
		 * @param string $instructions Instructions.
		 */
		$filtered = apply_filters( 'revenue_mcp_server_instructions', $instructions );
		return is_string( $filtered ) && '' !== $filtered ? $filtered : $instructions;
	}
}
