<?php
/**
 * Bootstrap for the WowRevenue AI tools.
 *
 * @package Revenue
 * @since   3.2.0
 */

namespace Revenue\Includes\MCP;

defined( 'ABSPATH' ) || exit;

/**
 * Connects WowRevenue to the WordPress Abilities API and the MCP Adapter.
 *
 * Only the access policy and the OAuth sign-in hooks run on every request.
 * The tool classes are autoloaded when WordPress builds its abilities
 * registry or the MCP Adapter starts, and only while the store owner has
 * turned the AI tools on.
 */
final class MCP {

	/**
	 * Register the hooks. Runs when the plugin loads, so the OAuth sign-in is
	 * in place before WordPress determines the current user.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
		add_action( 'mcp_adapter_init', array( __CLASS__, 'create_server' ) );
		add_filter( 'mcp_adapter_pre_tool_call', array( Pro_Features::class, 'filter_tool_input' ), 10, 2 );
		add_filter( 'wp_ability_validate_input', array( Pro_Features::class, 'filter_validation' ), 10, 3 );
		OAuth::init();

		if ( is_admin() ) {
			Admin_Page::init();
		}
	}

	/**
	 * Whether the tools can run: they are turned on and WowRevenue started,
	 * which it only does once WooCommerce has loaded.
	 *
	 * @return bool
	 */
	public static function is_ready(): bool {
		return Access::is_enabled() && did_action( 'woocommerce_loaded' ) > 0 && self::is_tools_request();
	}

	/**
	 * Whether this request uses the tools: a request to the WowRevenue MCP
	 * endpoint, or a request without an address, such as WP-CLI or the MCP
	 * Adapter's STDIO transport.
	 *
	 * The MCP Adapter starts on every REST API request. Building the tools
	 * only for their own endpoint keeps other REST requests, such as the
	 * WooCommerce cart, as fast as with the tools off.
	 *
	 * @return bool
	 */
	public static function is_tools_request(): bool {
		// WP-CLI sets a request address of its own; it runs the adapter's STDIO transport.
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ! isset( $_SERVER['REQUEST_URI'] ) ) {
			$load = true;
		} else {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only compared with the endpoint route.
			$route = isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ? sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) : '';
			$path  = '' !== $route ? $route : (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
			$path  = untrailingslashit( rawurldecode( $path ) );
			$end   = '/' . Server::ROUTE_NAMESPACE . '/' . Server::ROUTE;
			$load  = substr( $path, -strlen( $end ) ) === $end;
		}

		/**
		 * Filters whether the WowRevenue AI tools are built for this request.
		 *
		 * Return true where another MCP server also serves the tools, for
		 * example together with `revenue_mcp_expose_on_default_server`.
		 *
		 * @since 3.2.0
		 *
		 * @param bool $load Whether the request is for the WowRevenue MCP endpoint or has no address.
		 */
		return (bool) apply_filters( 'revenue_mcp_load_tools', $load );
	}

	/**
	 * Register the ability category.
	 *
	 * @return void
	 */
	public static function register_category(): void {
		if ( ! self::is_ready() ) {
			return;
		}
		Abilities::register_category();
	}

	/**
	 * Register the abilities.
	 *
	 * @return void
	 */
	public static function register_abilities(): void {
		if ( ! self::is_ready() ) {
			return;
		}
		Abilities::register();
	}

	/**
	 * Create the WowRevenue MCP server.
	 *
	 * @param object $adapter MCP Adapter instance.
	 * @return void
	 */
	public static function create_server( $adapter ): void {
		if ( ! self::is_ready() ) {
			return;
		}
		Server::create( $adapter );
	}
}
