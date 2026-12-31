<?php
/**
 * Revenue Init (formerly class-revenue.php)
 *
 * @package Revenue
 * @since 1.0.0
 */

namespace Revenue\Includes;

use Revenue\Includes\Revenue_Analytics;
use Revenue\Includes\Utils\Revenue_Options;
use Revenue\Includes\Rest\Rest;
use Revenue\Includes\Xpo;
use Revenue\Includes\Campaigns;
use Revenue\Includes\Campaigns\Campaign_Handler_Manager;
use Revenue\Includes\Utils\External_Urls;
use Revenue\Includes\Utils\Promo_Campaigns;
use Revenue\Includes\Utils\Product_Utility;
use Revenue\Includes\Hooks;
use Revenue\Includes\View_Helper;
use Revenue\Includes\Utils\Utils;
use Revenue\Includes\Rest\Server;
use Revenue\Includes\Utils\Stats;

defined( 'ABSPATH' ) || exit;

/**
 * Main Init Class
 *
 * @since 1.0.0
 */
final class Init {


	/**
	 * Containt Instance of this class
	 *
	 * @var Init
	 * @since 1.0.0
	 */
	private static $instance = null;

	/**
	 * Contains class instances
	 *
	 * @var array
	 * @since 1.0.0
	 */
	private $container = array();

	/**
	 * Stats Tracker
	 *
	 * @var Stats
	 */
	private $stats;

	/**
	 * Component Properties
	 */
	public $campaigns;
	public $product_utility;
	public $hooks;
	public $cache;
	public $analytics_report;
	public $campaign_service;
	public $campaign_runtime;
	private $classes_initialized = false;

	/**
	 * Constructor
	 *
	 * @since 1.0.0
	 */
	private function __construct() {
		$this->define_constants();

		register_activation_hook( REVENUE_FILE, array( __NAMESPACE__ . '\\Activation', 'activate' ) );
		register_deactivation_hook( REVENUE_FILE, array( __NAMESPACE__ . '\\Deactivation', 'deactivate' ) );

		register_activation_hook( REVENUE_FILE, array( Review_Popup::class, 'activate' ) );
		add_action( 'init', array( Onboarding::class, 'init' ), 20 );

		$this->include_ajax();

		$this->include_revenue_menu();

		add_action( 'init', array( $this, 'init_menu' ) );

		add_action( 'woocommerce_loaded', array( $this, 'init_plugin' ) );

		add_filter( 'plugin_action_links_' . plugin_basename( REVENUE_FILE ), array( $this, 'plugin_list_action_links' ) );

		add_filter( 'plugin_row_meta', array( $this, 'plugin_row_meta' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'inline_critical_css' ), 0 );
	}
	// NOTE: If faced with fatal error and page does not show, comment the above action with this function.
	public function inline_critical_css() {
		wp_register_style( 'revenue-critical', false, array(), REVENUE_VER );
		wp_enqueue_style( 'revenue-critical' );
		wp_add_inline_style(
			'revenue-critical',
			'.revx-template{visibility:hidden;opacity:0;transition:opacity 0.5s ease-out,visibility 0.3s ease-out;}'
		);
	}

	/**
	 * Initializes the Init class
	 *
	 * Checks for an existing Init instance
	 * and if it doesn't find one, creates it.
	 *
	 * @return Init
	 * @since 1.0.0
	 */
	public static function init() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Magic Getter Functions
	 *
	 * @param string $name Name.
	 * @return Class Instance
	 */
	public function __get( $name ) {
		if ( array_key_exists( $name, $this->container ) ) {
			return $this->container[ $name ];
		}
	}


	/**
	 * Loads after woocommerce loaded
	 *
	 * @return void
	 */
	public function init_plugin() {
		/**
		 * Action triggered before Revenue initialization begins.
		 */
		do_action( 'revenue_before_init' );
		\Revenue\Includes\Utils\Campaign_HTML::register_style_hooks();

		// Check for migrations.
		\Revenue\Includes\DB\Install::maybe_install();

		// Includes Files.
		$this->includes();

		// Load init hooks.
		$this->init_hooks();

		// Announce readiness without inspecting any installed extension.
		\Revenue\Includes\Integrations\Integration_API::mark_free_ready();
	}

	/**
	 * Define Required Constants
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function define_constants() {
		define( 'REVENUE_BASE', plugin_basename( __FILE__ ) );
	}

	/**
	 * Include all required files
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function includes() {
		// Services and REST controllers are now handled by the autoloader.
		if ( $this->is_request( 'frontend' ) || $this->is_rest_api_request() ) {
			$this->frontend_includes();
		}
	}

	/**
	 * Include Revenue Menu File.
	 *
	 * @return void
	 */
	public function include_revenue_menu() {
		if ( is_admin() ) {

		}
		// Redundant manual loads removed. Autoloader handles Xpo, etc.
	}

	/**
	 * Initialize Revenue Menu
	 *
	 * @return void
	 */
	public function init_menu() {
		if ( is_admin() ) {
			Revenue_Options::get_instance();
			\Revenue\Includes\Campaigns\Unavailable_Product_Notice::init();
		}
	}

	/**
	 * Include all required file on frontend
	 *
	 * @return void
	 */
	public function frontend_includes() {
		require_once REVENUE_PATH . 'includes/utils/class-frontend-scripts.php';
	}
	/**
	 * Initialize the actions
	 *
	 * @return void
	 */
	public function init_hooks() {
		// WooCommerce loads after WordPress init on normal frontend requests.
		// Initialize immediately so runtime hooks are registered before `wp`.
		add_action( 'init', array( $this, 'init_classes' ), 11 );

		// After init_classes (11) so every free built-in has registered into the
		// extension registries, before REST/admin/storefront consult them. All
		// plugins are loaded by 'init' regardless of load order, so extensions see this
		// too.
		add_action( 'init', array( $this, 'register_extensions' ), 12 );

		add_action( 'wp_enqueue_scripts', array( $this, 'load_scripts' ) );
	}



	/**
	 * Register free's built-in extension entries.
	 *
	 * @return void
	 */
	public static function register_builtins(): void {
		// Free's own built-ins, before anything below resolves a campaign type or template.
		Campaigns\Campaign_Module_Map::register_builtin_campaign_types();
		\Revenue\Includes\Templates\Template_Locator::register_builtin_template_root();
		Campaigns\Campaign_Data_Helper::register_builtin_trigger_types();
		\Revenue\Includes\Services\Fbt_Suggested_Items_Service::register_builtin_fbt_sources();
		\Revenue\Includes\Extensions\Volume_Offer_Types\Offers::register_builtin();
		\Revenue\Includes\Extensions\Mix_Match_Rules\Rules::register_builtin();
		\Revenue\Includes\Extensions\Mix_Match_Rules\Rules::register();
		\Revenue\Includes\Extensions\Mix_Match_Pool_Displays\Pool_Displays::register_builtin();
		\Revenue\Includes\Extensions\Template_Presets\Presets::register_builtin();
		\Revenue\Includes\Extensions\Display_Styles\Styles::register_builtin();
		\Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::register();
	}

	/**
	 * Initialize all classes
	 *
	 * @return void
	 */
	public function init_classes() {
		if ( $this->classes_initialized ) {
			return;
		}
		$this->classes_initialized = true;

		self::register_builtins();

		// Initialize Switchboard.
		\Revenue\Includes\Hooks::instance()->register_hooks();

		// $this->campaigns is deprecated.
		$this->product_utility  = Product_Utility::instance();
		$this->stats            = Stats::instance();
		$this->cache            = null;
		$this->analytics_report = \Revenue\Includes\Services\Analytics_Report_Service::instance();
		$this->campaign_service = \Revenue\Includes\Services\Campaign_Service::instance();
		Revenue_Analytics::instance()->init();

		// Register analytics background cron hooks (flushing & retention rollup).
		\Revenue\Includes\Services\Analytics_Cron_Service::register_hooks();

		// Load REST API.
		\Revenue\Includes\Rest\Rest::instance()->init();

		// Runtime handlers boot in register_extensions(), once extension types exist.
	}

	/**
	 * Let extensions register into the extension registries.
	 *
	 * @return void
	 */
	public function register_extensions() {
		do_action( 'revenue_integration_register_v1', REVENUE_INTEGRATION_API );

		// The map may have been read before extension types landed. Rebuild it, then boot handlers.
		Campaigns\Campaign_Module_Map::flush_cache();
		Campaign_Handler_Manager::bootstrap_runtime_handlers();
		do_action( 'revenue_extensions_registered' );
	}

	/**
	 * Load Frontend Scripts.
	 *
	 * @return void
	 */
	public function load_scripts() {
		\Revenue\Includes\Utils\Frontend_Scripts::load_scripts();
	}
	/**
	 * Include ajax
	 *
	 * @return void
	 */
	public function include_ajax() {

		if ( ! class_exists( '\Revenue\Includes\Revenue_Ajax', false ) ) {

			new \Revenue\Includes\Revenue_Ajax();
		}
	}

	/**
	 * What type of request is this?
	 *
	 * @param  string $type admin, ajax, cron or frontend.
	 * @return bool
	 */
	private function is_request( $type ) {
		switch ( $type ) {
			case 'admin':
				return is_admin();
			case 'ajax':
				return defined( 'DOING_AJAX' );
			case 'cron':
				return defined( 'DOING_CRON' );
			case 'frontend':
				return ( ! is_admin() || defined( 'DOING_AJAX' ) ) && ! defined( 'DOING_CRON' ) && ! $this->is_rest_api_request();
		}
	}

	/**
	 * @todo: replace this function once core WP function is available: https://core.trac.wordpress.org/ticket/42061.
	 *
	 * @return bool
	 */
	public function is_rest_api_request() {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || empty( $_SERVER['REQUEST_URI'] ) ) {
			return false;
		}

		// Unslash and sanitize the REQUEST_URI.
		$request_uri = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );

		$rest_prefix         = trailingslashit( rest_get_url_prefix() );
		$is_rest_api_request = ( false !== strpos( $request_uri, $rest_prefix ) );

		/**
		 * Whether this is a REST API request.
		 *
		 * @since 1.0.0
		 */
		return apply_filters( 'revenue_is_rest_api_request', $is_rest_api_request );
	}


	/**
	 * Plugin List Action Links
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function plugin_list_action_links( $links ) {

		// Create the base URL for campaigns admin page.
		$campaign_url = esc_url( admin_url( 'admin.php?page=' . revenue()->get_admin_menu_slug() . '#/bundles' ) );

		$first_part = array(
			'create_campaign' => sprintf(
				'<a target="_blank" href="%s">%s</a>',
				$campaign_url,
				esc_html__( 'Create Bundle', 'revenue' )
			),
		);

		$links = array_merge( $first_part, $links );

		$offer = Promo_Campaigns::get_plugin_link_offer();

		$links['get_discounts'] = sprintf(
			'<a style="color:#00a44a; font-weight: 700;" target="_blank" href="%s">%s</a>',
			esc_url( $offer ? $offer['url'] : revenue()->get_pricing_page_url() ),
			$offer ? esc_html( $offer['text'] ) : esc_html__( 'Upgrade', 'revenue' )
		);

		return $links;
	}

	/**
	 * Plugin Row Meta
	 *
	 * @param array  $links Links array.
	 * @param string $file File Path.
	 * @return array
	 */
	public function plugin_row_meta( $links, $file ) {
		if ( $file !== plugin_basename( REVENUE_FILE ) ) {
			return $links;
		}

		$docs_link    = '<a target="_blank" href="' . esc_url( External_Urls::docs() ) . '" title="' . __( 'Docs', 'revenue' ) . '">' . __( 'Docs', 'revenue' ) . '</a>';
		$support_link = '<a target="_blank" href="' . esc_url( External_Urls::wp_org_support() ) . '" title="' . __( 'Support', 'revenue' ) . '">' . __( 'Support', 'revenue' ) . '</a>';

		$links[] = $docs_link;
		$links[] = $support_link;

		return $links;
	}
}
