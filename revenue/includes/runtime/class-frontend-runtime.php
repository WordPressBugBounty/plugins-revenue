<?php
/**
 * Production frontend runtime for deterministic campaign rendering.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Runtime;

use Revenue\Includes\Campaigns\Campaign_Handler_Manager;
use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Traits\SingletonTrait;
use Revenue\Includes\Campaigns\Campaign_Module_Map;
use Revenue\Includes\Services\Campaign_Service;
use Revenue\Includes\Services\Order_Access;
use Revenue\Includes\Utils\Campaign_Placement;

defined( 'ABSPATH' ) || exit;

/**
 * Frontend runtime.
 */
class Frontend_Runtime {
	use SingletonTrait;

	/**
	 * Whether runtime hooks have been registered.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Request-level render keys.
	 *
	 * @var array
	 */
	private $rendered = array();

	/**
	 * Request-level memo of the thank-you order's product IDs. Null until resolved.
	 *
	 * @var int[]|null
	 */
	private $order_context_product_ids = null;

	/**
	 * Whether this request was checked for a shop loop to batch-resolve trigger matches for.
	 *
	 * @var bool
	 */
	private $shop_loop_checked = false;

	/**
	 * Boot runtime hooks.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		$this->register_display_hooks();
		$this->register_my_account_bridge_hooks();

		if ( ! $this->is_enabled() ) {
			return;
		}

		add_action( 'wp', array( $this, 'register_surface_hooks' ), 9 );
	}

	/**
	 * Register shortcode and AJAX display entry points.
	 *
	 * @return void
	 */
	public function register_display_hooks(): void {
		\Revenue\Includes\Legacy_V2\Legacy_V2_Shortcode_Dispatcher::init();
	}

	/**
	 * Render a campaign via shortcode.
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_campaign_shortcode( $atts ): string {
		$atts = shortcode_atts(
			array(
				'id'         => 0,
				'product_id' => 0,
			),
			$atts,
			Campaign_Handler_Manager::get_campaign_shortcode_tag()
		);

		$campaign_id = (int) $atts['id'];
		if ( $campaign_id <= 0 ) {
			return '';
		}

		$campaign = Campaign_Service::instance()->get_campaign_view_data( $campaign_id, 'frontend' );
		if ( ! is_array( $campaign ) || ! Campaign_Service::instance()->is_campaign_eligible( $campaign ) ) {
			return '';
		}

		$product_id = (int) $atts['product_id'];
		if ( $product_id <= 0 ) {
			$product_id = $this->get_primary_context_product_id();
		}

		$placement = Campaign_Placement::resolve( $campaign );
		$surface   = $placement['surface'];
		$mode      = $placement['render_mode'];
		$position  = 'inpage' === $mode
			? ( '' !== $placement['inpage_position'] ? $placement['inpage_position'] : 'top' )
			: $mode;

		$handler = Campaign_Handler_Manager::resolve_handler( (string) ( $campaign['campaign_type'] ?? '' ) );
		if ( ! $handler ) {
			return '';
		}

		if ( $product_id > 0 ) {
			$campaign['product_id'] = $product_id;
		}

		do_action( 'revenue_campaign_before_render_shortcode', $campaign );

		$html = trim( (string) $handler->render_frontend( $position, $campaign, $mode ) );
		if ( '' === $html ) {
			return '';
		}

		$context = $this->make_context( $surface, $position, $product_id, $mode );
		do_action( 'revenue_campaign_type_rendered', (string) ( $campaign['campaign_type'] ?? '' ), $campaign, $context );

		$viewport_classes = array( 'rev-campaign-viewport', 'rev-campaign-viewport--shortcode' );
		$output           = sprintf(
			'<div class="%s" data-revx-role="campaign-viewport" data-revenue-runtime="v3" data-revenue-surface="%s" data-revenue-position="%s">%s</div>',
			esc_attr( implode( ' ', $viewport_classes ) ),
			esc_attr( $surface ),
			esc_attr( $position ),
			$html
		);

		do_action( 'revenue_campaign_after_render_shortcode', $campaign );

		return $output;
	}

	/**
	 * Register WooCommerce My Account bridge hooks.
	 *
	 * @return void
	 */
	private function register_my_account_bridge_hooks(): void {
		add_action( 'woocommerce_account_content', array( $this, 'render_above_my_account_bridge' ), 5 );
		add_action( 'woocommerce_account_content', array( $this, 'render_below_my_account_bridge' ), 25 );
	}

	/**
	 * Trigger campaigns placed above My Account content.
	 *
	 * @return void
	 */
	public function render_above_my_account_bridge(): void {
		do_action( 'rvex_above_my_account' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- public extension hook, prefix kept for backward compatibility.
	}

	/**
	 * Trigger campaigns placed below My Account content.
	 *
	 * @return void
	 */
	public function render_below_my_account_bridge(): void {
		do_action( 'rvex_below_my_account' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- public extension hook, prefix kept for backward compatibility.
	}

	/**
	 * Whether runtime v2 is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return (bool) apply_filters( 'revenue_use_frontend_runtime_v2', true );
	}

	/**
	 * Register hooks for the current surface.
	 *
	 * @return void
	 */
	public function register_surface_hooks(): void {
		$current_surface = $this->get_current_surface();
		$surfaces        = array_filter( array_unique( array( 'all_page', $current_surface ) ) );
		$surface_hooks   = $this->get_surface_hooks();

		foreach ( $surfaces as $surface ) {
			$hooks = $surface_hooks[ $surface ] ?? array();
			if ( empty( $hooks ) ) {
				continue;
			}

			foreach ( $hooks as $position => $hook ) {
				// wp_footer is registered once below and drives every footer pass.
				// Registering it here too would only add a duplicate no-op callback.
				if ( 'wp_footer' === $hook ) {
					continue;
				}

				$priority = $this->get_surface_hook_priority( $surface, $position, $hook );
				add_action( $hook, array( $this, 'handle_surface_action' ), $priority );
			}
		}

		// The footer pass renders popups, drawers and footer-anchored in-page positions.
		add_action( 'wp_footer', array( $this, 'handle_surface_action' ), 12 );
	}

	/**
	 * Unified, testable callback for all runtime action hooks (in-page placements and popup renders).
	 *
	 * Uses current_filter() to determine the executing action, resolves the active surface
	 * and position, and triggers the rendering pipeline.
	 *
	 * @return void
	 */
	public function handle_surface_action(): void {
		$hook_name = current_filter();
		if ( empty( $hook_name ) ) {
			return;
		}

		$current_surface = $this->get_current_surface();
		$surfaces        = array_filter( array_unique( array( 'all_page', $current_surface ) ) );

		if ( 'wp_footer' === $hook_name ) {
			$this->handle_footer_action( $surfaces );
			return;
		}

		$surface_hooks = $this->get_surface_hooks();
		foreach ( $surfaces as $surface ) {
			$hooks = $surface_hooks[ $surface ] ?? array();
			foreach ( $hooks as $position => $hook ) {
				if ( $hook === $hook_name ) {
					$this->render_position( $surface, $position, $this->get_primary_context_product_id(), 'inpage' );
					return;
				}
			}
		}
	}

	/**
	 * Render every campaign class that belongs at the end of the document body.
	 *
	 * Passes: popup (overlays), drawer (`position: fixed`, so emitted at body level to avoid a
	 * transformed ancestor becoming their containing block), and inpage positions whose hook is
	 * wp_footer (the `bottom` banner).
	 *
	 * @param string[] $surfaces Active surfaces for this request.
	 * @return void
	 */
	private function handle_footer_action( array $surfaces ): void {
		$product_id    = $this->get_primary_context_product_id();
		$surface_hooks = $this->get_surface_hooks();

		foreach ( $surfaces as $surface ) {
			$this->render_position( $surface, 'popup', $product_id, 'popup' );
			$this->render_position( $surface, 'drawer', $product_id, 'drawer' );

			foreach ( $surface_hooks[ $surface ] ?? array() as $position => $hook ) {
				if ( 'wp_footer' === $hook ) {
					$this->render_position( $surface, $position, $product_id, 'inpage' );
				}
			}
		}
	}

	/**
	 * Render campaigns for one frontend position.
	 *
	 * @param string $surface    Surface key.
	 * @param string $position   Position key.
	 * @param int    $product_id Product ID.
	 * @param string $mode       Display mode.
	 * @return void
	 */
	public function render_position( string $surface, string $position, int $product_id = 0, string $mode = 'inpage' ): void {
		$context = $this->make_context( $surface, $position, $product_id, $mode );

		$renderable = $this->get_renderable_campaigns( $context );
		foreach ( $renderable as $campaign ) {
			$render_key = $this->get_render_key( $campaign, $context );
			if ( isset( $this->rendered[ $render_key ] ) ) {
				continue;
			}

			$handler = Campaign_Handler_Manager::resolve_handler( $campaign['campaign_type'] ?? '' );
			if ( ! $handler ) {
				continue;
			}

			// Add product_id to campaign array for context passing down the rendering pipeline
			$campaign['product_id'] = (int) ( $context['product_id'] ?? 0 );

			$published    = '';
			$side_effects = '';
			$direct       = $handler instanceof \Revenue\Includes\Campaigns\Abstract_Campaign && $handler->supports_direct_frontend();
			\Revenue\Includes\Templates\Template_Engine::display(
				static function () use ( $handler, $position, $campaign, $mode, $direct, &$side_effects ): void {
					if ( $direct ) {
						$handler->display_frontend(
							$position,
							$campaign,
							$mode,
							static function ( string $flushed ) use ( &$side_effects ): void {
								$side_effects .= $flushed;
							}
						);
						return;
					}
					// Preserve overrides that echo separately from their returned markup.
					$returned     = '';
					$side_effects = \Revenue\Includes\Templates\Template_Engine::capture_buffered(
						static function () use ( $handler, $position, $campaign, $mode, &$returned ): void {
							$returned = $handler->render_frontend( $position, $campaign, $mode );
						}
					);
					\Revenue\Includes\Templates\Template_Engine::display_legacy_renderer(
						static function () use ( $returned ): string {
							return $returned;
						}
					);
				},
				static function () use ( &$published ): string {
					return $published;
				},
				function ( string $buffer ) use ( $campaign, $context, $render_key, &$published, &$side_effects ): void {
					if ( '' === trim( $buffer ) ) {
						$published = wp_kses( $side_effects, \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() );
						return;
					}
					$this->rendered[ $render_key ] = true;
					$prefix                        = \Revenue\Includes\Templates\Template_Engine::capture_buffered(
						static function () use ( $campaign, $context ): void {
							do_action( 'revenue_campaign_type_rendered', (string) ( $campaign['campaign_type'] ?? '' ), $campaign, $context );
						}
					);
					$variation_ids                 = $this->get_campaign_trigger_variation_ids( $campaign );
					$viewport_classes              = array( 'rev-campaign-viewport', 'alignwide' );
					if ( 'all_page' === (string) ( $context['surface'] ?? '' ) ) {
						$viewport_classes[] = 'rev-campaign-viewport--global';
					}

					$viewport_attributes = array(
						'class'                 => implode( ' ', $viewport_classes ),
						'data-revx-role'        => 'campaign-viewport',
						'data-revenue-runtime'  => 'v3',
						'data-revenue-surface'  => (string) ( $context['surface'] ?? '' ),
						'data-revenue-position' => (string) ( $context['position'] ?? '' ),
					);

					if ( 'volume_discount' === ( $campaign['campaign_type'] ?? '' ) && 'product_page' === (string) ( $context['surface'] ?? '' ) && ! empty( $variation_ids ) ) {
						$viewport_attributes['data-trigger-variation-ids'] = wp_json_encode( array_values( $variation_ids ) );
						$viewport_attributes['style']                      = 'display:none';
					}

					$prefix   .= \Revenue\Includes\Templates\Template_Engine::capture(
						function () use ( $viewport_attributes ): void {
							echo '<div ';
							$this->display_attributes( $viewport_attributes );
							echo '>';
						}
					);
					$published = wp_kses( $side_effects . $prefix . $buffer . '</div>', \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() );
				}
			);
		}
	}

	/**
	 * Get renderable campaigns for context.
	 *
	 * @param array $context Runtime context.
	 * @return array
	 */
	public function get_renderable_campaigns( array $context ): array {
		return Frontend_Campaign_Resolver::instance()->get_renderable_campaigns( $context );
	}

	private function get_surface_hook_priority( string $surface, string $position, string $hook ): int {
		if ( 'product_page' === $surface && 'after_single_product_summary' === $position ) {
			return 12;
		}

		return 8;
	}

	public function get_surface_hooks(): array {
		$position_hooks = array(
			'before_add_to_cart_form'       => 'woocommerce_before_add_to_cart_form',
			'after_add_to_cart_form'        => 'woocommerce_after_add_to_cart_form',
			'before_add_to_cart_quantity'   => 'woocommerce_before_add_to_cart_quantity',
			'before_single_product'         => 'woocommerce_before_single_product',
			'after_single_product'          => 'woocommerce_after_single_product',
			'before_single_product_summary' => 'woocommerce_before_single_product_summary',
			'after_single_product_summary'  => 'woocommerce_after_single_product_summary',
			'rvex_below_the_product_title'  => 'rvex_below_the_product_title',
			'rvex_below_the_product_price'  => 'rvex_below_the_product_price',
			'rvex_above_my_account'         => 'rvex_above_my_account',
			'rvex_below_my_account'         => 'rvex_below_my_account',
			'before_cart'                   => 'woocommerce_before_cart',
			'after_cart'                    => 'woocommerce_after_cart',
			'before_cart_table'             => 'woocommerce_before_cart_table',
			'after_cart_table'              => 'woocommerce_after_cart_table',
			'before_cart_totals'            => 'woocommerce_before_cart_totals',
			'after_cart_totals'             => 'woocommerce_after_cart_totals',
			'proceed_to_checkout'           => 'woocommerce_proceed_to_checkout_button',
			'before_checkout_form'          => 'woocommerce_before_checkout_form',
			'checkout_before_order_review'  => 'woocommerce_checkout_before_order_review',
			'review_order_before_payment'   => 'woocommerce_review_order_before_payment',
			'review_order_after_payment'    => 'woocommerce_review_order_after_payment',
			'review_order_before_submit'    => 'woocommerce_review_order_before_submit',
			'after_checkout_form'           => 'woocommerce_after_checkout_form',
			'before_thankyou'               => 'woocommerce_before_thankyou',
			'thankyou'                      => 'woocommerce_thankyou',
			'before_shop_loop_item'         => 'woocommerce_before_shop_loop_item',
			'after_shop_loop_item'          => 'woocommerce_after_shop_loop_item',
			'shop_loop_item_title'          => 'rvex_shop_before_product_title',
			'after_shop_loop_item_title'    => 'rvex_shop_after_product_title',
			'top'                           => 'wp_body_open',
			'bottom'                        => 'wp_footer',
		);
		$hooks          = array();

		foreach ( Campaign_Module_Map::surface_positions() as $surface => $positions ) {
			foreach ( (array) $positions as $position ) {
				if ( isset( $position_hooks[ $position ] ) ) {
					$hooks[ $surface ][ $position ] = $position_hooks[ $position ];
				}
			}
		}

		return apply_filters( 'revenue_frontend_runtime_v2_surface_hooks', $hooks );
	}

	public function get_current_surface(): string {
		if ( is_product() ) {
			return 'product_page';
		}
		if ( is_cart() ) {
			return 'cart_page';
		}
		if ( is_checkout() && ! is_wc_endpoint_url( 'order-received' ) ) {
			return 'checkout_page';
		}
		if ( is_checkout() && is_wc_endpoint_url( 'order-received' ) ) {
			return 'thankyou_page';
		}
		if ( is_account_page() ) {
			return 'my_account';
		}
		if ( is_shop() || is_product_taxonomy() || is_product_category() || is_product_tag() ) {
			return 'shop_page';
		}
		return '';
	}

	public function make_context( string $surface, string $position, int $product_id = 0, string $mode = 'inpage' ): array {
		// The asset check and every shop card build a product context, so prime the whole loop on the first one.
		// Check once, after the main query, since conditional tags are all false before it.
		if ( $product_id > 0 && ! $this->shop_loop_checked && did_action( 'wp' ) ) {
			$this->shop_loop_checked = true;
			if ( 'shop_page' === $this->get_current_surface() ) {
				$this->prime_shop_loop_matches();
			}
		}

		$product_ids = $this->get_product_context_ids( $product_id, $surface );

		return array(
			'surface'      => $surface,
			'position'     => $position,
			'mode'         => $mode,
			'product_id'   => $product_id,
			'product_ids'  => $product_ids,
			'category_ids' => $this->get_category_context_ids( $product_ids ),
			'page_id'      => get_queried_object_id(),
		);
	}

	/**
	 * Resolve the product IDs that describe the current render context.
	 *
	 * @param int    $product_id Explicit context product, when one exists.
	 * @param string $surface    Surface being rendered.
	 * @return int[]
	 */
	public function get_product_context_ids( int $product_id, string $surface = '' ): array {
		if ( ! $product_id ) {
			return $this->get_page_context_product_ids( $surface );
		}

		$product_ids = array( $product_id );
		$product     = wc_get_product( $product_id );
		if ( $product ) {
			if ( $product->is_type( 'variation' ) ) {
				$product_ids[] = (int) $product->get_parent_id();
			} elseif ( $product->is_type( 'variable' ) ) {
				$product_ids = array_merge( $product_ids, array_map( 'intval', $product->get_children() ) );
			}
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $product_ids ) ) ) );
	}

	/**
	 * Resolve context product IDs from the page itself, with no explicit product.
	 *
	 * On the thank-you page WooCommerce has already emptied the cart, so the purchased order items
	 * are the product context there.
	 *
	 * @param string $surface Surface being rendered.
	 * @return int[]
	 */
	private function get_page_context_product_ids( string $surface ): array {
		if ( 'thankyou_page' === $surface || 'thankyou_page' === $this->get_current_surface() ) {
			$order_product_ids = $this->get_order_context_product_ids();
			if ( ! empty( $order_product_ids ) ) {
				return $order_product_ids;
			}
		}

		return $this->get_cart_context_product_ids();
	}

	/**
	 * Product and variation IDs bought in the order shown on the current thank-you page.
	 *
	 * @return int[]
	 */
	public function get_order_context_product_ids(): array {
		if ( null !== $this->order_context_product_ids ) {
			return $this->order_context_product_ids;
		}

		$this->order_context_product_ids = array();

		$order_id = $this->get_thankyou_order_id();
		if ( ! $order_id || ! function_exists( 'wc_get_order' ) ) {
			return $this->order_context_product_ids;
		}

		$order = Order_Access::get_authorized_order( $order_id );
		if ( ! $order ) {
			return $this->order_context_product_ids;
		}

		$product_ids = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product_ids[] = (int) $item->get_product_id();
			$product_ids[] = (int) $item->get_variation_id();
		}

		$this->order_context_product_ids = array_values( array_unique( array_filter( $product_ids ) ) );
		return $this->order_context_product_ids;
	}

	/**
	 * Read the order ID off the current `order-received` endpoint.
	 *
	 * @return int 0 when this is not a thank-you page.
	 */
	private function get_thankyou_order_id(): int {
		return Order_Access::get_thankyou_order_id();
	}

	public function get_cart_context_product_ids(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return array();
		}

		$product_ids = array();
		foreach ( WC()->cart->get_cart() as $cart_item ) {
			$product_id   = (int) ( $cart_item['product_id'] ?? 0 );
			$variation_id = (int) ( $cart_item['variation_id'] ?? 0 );
			if ( $product_id ) {
				$product_ids[] = $product_id;
			}
			if ( $variation_id ) {
				$product_ids[] = $variation_id;
			}
		}

		return array_values( array_unique( array_filter( $product_ids ) ) );
	}

	/**
	 * Collect explicit variation IDs used by this campaign's display trigger.
	 *
	 * @param array $campaign Campaign payload.
	 * @return int[]
	 */
	private function get_campaign_trigger_variation_ids( array $campaign ): array {
		$trigger_items = isset( $campaign['campaign_trigger_items'] ) ? (array) $campaign['campaign_trigger_items'] : array();
		if ( empty( $trigger_items ) && ! empty( $campaign['id'] ) ) {
			$trigger_items = (array) Campaigns_DB::instance()->get_campaign_meta( (int) $campaign['id'], 'campaign_trigger_items', true );
		}

		$variation_ids = array();
		foreach ( $trigger_items as $trigger_item ) {
			$item_id = isset( $trigger_item['item_id'] ) ? (int) $trigger_item['item_id'] : 0;
			if ( $item_id <= 0 || ! $this->is_variation_product_id( $item_id ) ) {
				continue;
			}

			$variation_ids[] = $item_id;
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $variation_ids ) ) ) );
	}

	/**
	 * Whether a product ID points to a WooCommerce variation.
	 *
	 * @param int $product_id Product ID.
	 * @return bool
	 */
	private function is_variation_product_id( int $product_id ): bool {
		if ( 'product_variation' === get_post_type( $product_id ) ) {
			return true;
		}

		if ( ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		$product = wc_get_product( $product_id );
		return $product instanceof \WC_Product && $product->is_type( 'variation' );
	}

	/**
	 * Render HTML attributes.
	 *
	 * @param array $attributes Attribute map.
	 * @return void
	 */
	private function display_attributes( array $attributes ): void {
		$first = true;
		foreach ( $attributes as $name => $value ) {
			if ( null === $value || false === $value || '' === $value ) {
				continue;
			}

			if ( ! $first ) {
				echo ' ';
			}
			printf( '%s="%s"', esc_attr( (string) $name ), esc_attr( (string) $value ) );
			$first = false;
		}
	}

	private function get_render_key( array $campaign, array $context ): string {
		return implode(
			':',
			array(
				(int) ( $campaign['id'] ?? 0 ),
				(string) ( $context['surface'] ?? '' ),
				(string) ( $context['mode'] ?? '' ),
				(string) ( $context['position'] ?? '' ),
				(int) ( $context['product_id'] ?? 0 ),
			)
		);
	}

	public function get_owned_campaign_types( string $surface = '' ): array {
		return Frontend_Campaign_Resolver::instance()->get_owned_campaign_types( $surface );
	}

	public function owns_campaign_type( string $campaign_type ): bool {
		return Frontend_Campaign_Resolver::instance()->owns_campaign_type( $campaign_type );
	}

	public function owns_campaign_context( string $campaign_type, string $surface, string $mode ): bool {
		return $this->is_enabled() && Frontend_Campaign_Resolver::instance()->owns_campaign_context( $campaign_type, $surface, $mode );
	}

	/**
	 * Clear request-level render tracking.
	 *
	 * @return void
	 */
	public function flush_rendered(): void {
		$this->rendered = array();
	}

	private function get_primary_context_product_id(): int {
		if ( is_product() ) {
			return (int) get_the_ID();
		}

		global $product;
		if ( $product instanceof \WC_Product ) {
			return (int) $product->get_id();
		}

		if ( 'product' === get_post_type() ) {
			return (int) get_the_ID();
		}

		return 0;
	}

	/**
	 * Resolve trigger matches for every product in the main shop query with one query,
	 * so each product card reads from cache instead of running its own.
	 *
	 * @return void
	 */
	private function prime_shop_loop_matches(): void {
		global $wp_query;
		$contexts = array();
		foreach ( (array) ( $wp_query->posts ?? array() ) as $post ) {
			$post_id = $post instanceof \WP_Post ? (int) $post->ID : (int) $post;
			if ( ! $post_id || 'product' !== get_post_type( $post_id ) ) {
				continue;
			}
			$product_ids = $this->get_product_context_ids( $post_id );
			$contexts[]  = array( $post_id, $product_ids, $this->get_category_context_ids( $product_ids ) );
		}

		if ( count( $contexts ) > 1 ) {
			Campaigns_DB::instance()->prime_matching_campaign_ids( $contexts );
		}
	}

	private function get_category_context_ids( array $product_ids ): array {
		$category_ids = array();
		foreach ( array_map( 'intval', $product_ids ) as $product_id ) {
			if ( $product_id ) {
				$category_ids = array_merge( $category_ids, revenue()->get_product_category_ids( $product_id ) );
			}
		}
		return array_values( array_unique( array_filter( array_map( 'intval', $category_ids ) ) ) );
	}
}
