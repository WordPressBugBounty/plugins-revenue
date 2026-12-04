<?php
namespace Revenue;

defined( 'ABSPATH' ) || exit;

use WC_Shipping_Free_Shipping;
use DateTime;
use Revenue\Services\Revenue_Product_Context;

/**
 * Revenue Campaign
 *
 * @hooked on init
 */
class Revenue_Campaign {

	/**
	 * Contains campaigns
	 *
	 * @var array
	 */
	public $campaigns = array();

	/**
	 * Contain stock scarcities
	 *
	 * @var array
	 */
	public $stock_scacities = array();

	/**
	 * Contain campaign additional data
	 *
	 * @var array
	 */
	public $campaign_additional_data = array();

	/**
	 * Contain countdown data
	 *
	 * @var array
	 */
	public $countdown_data = array();

	/**
	 * Contain animated button data.
	 *
	 * @var array
	 */
	public $animated_button_data = array();

	/**
	 * Contain free shipping status
	 *
	 * @var boolean
	 */
	public $is_free_shipping = false;

	/**
	 * Contain status of is script already enqueued or not.
	 *
	 * @var boolean
	 */
	public $is_enqueue_data_already = false;

	/**
	 * Contain is already render or not
	 *
	 * @var integer
	 */
	public $is_already_render = 0;

	/**
	 * Contain rendered campaings
	 *
	 * @var array
	 */
	public $renderd_campaigns = array();
	/**
	 * Flag to avoid infinite loops when removing a bundle parent via a child.
	 *
	 * @var string
	 */
	protected $removing_container_key = null;


	/**
	 * Contain revenue price
	 *
	 * @var array
	 */
	public $revenue_price = array();

	/**
	 * Checkout filters
	 *
	 * @var array
	 */
	private $checkout_filters = array(
		'revenue_block_checkout_before_order_review',
		'revenue_block_add_text_after_billing_form',
		'revenue_block_before_checkout_billing_form',
		'revenue_block_before_checkout_form',
		'revenue_block_review_order_before_payment',
		'revenue_block_review_order_after_payment',
		'revenue_block_after_checkout_form',
	);

	/**
	 * Cart filters
	 *
	 * @var array
	 */
	private $cart_filters = array(
		'revenue_block_before_cart_table',
		'revenue_block_after_cart_table',
		'revenue_block_before_cart_form',
		'revenue_block_after_cart_form',
		'revenue_block_before_cart_totals',
		'revenue_block_after_cart_totals',
		'revenue_block_proceed_to_checkout',
	);

	/**
	 * Registry for block injection (blockName => array of ['filter' => ..., 'position' => 'before'|'after'])
	 *
	 * @var array
	 */
	private $block_injection_registry = array();

	/**
	 * Whether the render_block_data filter has been registered.
	 *
	 * @var bool
	 */
	private $render_block_data_registered = false;

	/**
	 * Constructor (side-effect-free, state initialization only).
	 */
	public function __construct() {
		// State initialization only. Hook registration is owned exclusively by Legacy_V2_Runtime.
	}

	/**
	 * Get campaign html for the given position through ajax.
	 *
	 * @return void|\WP_REST_Response
	 */
	public function get_campaign_html() {
		check_ajax_referer( 'revenue-add-to-cart', 'security' );

		$position          = isset( $_GET['position'] ) ? sanitize_key( wp_unslash( $_GET['position'] ) ) : '';
		$allowed_positions = array(
			'before_cart',
			'after_cart',
			'before_cart_table',
			'after_cart_table',
			'before_cart_totals',
			'after_cart_totals',
			'proceed_to_checkout',
			'before_checkout_form',
			'after_checkout_form',
			'before_checkout_billing_form',
			'after_checkout_billing_form',
			'checkout_before_order_review',
			'checkout_after_order_review',
			'review_order_before_submit',
			'review_order_before_payment',
			'review_order_after_payment',
			'review_order_before_shipping',
			'review_order_after_shipping',
		);

		if ( ! in_array( $position, $allowed_positions, true ) || ! method_exists( $this, $position ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid campaign position.', 'revenue' ) ), 400 );
			return;
		}

		$buffer_level = ob_get_level();
		ob_start();
		try {
			$this->{$position}();
			if ( ob_get_level() <= $buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			$html = ob_get_clean();
		} finally {
			while ( ob_get_level() > $buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				ob_end_clean();
			}
		}

		wp_send_json_success( array( 'innerHtml' => $html ) );
	}
	/**
	 * Reference blocks, do not delete, add more if found, might be needed in future.
	 *
	 * @var array $cart_blocks
	 */
	protected $cart_blocks = array(
		'woocommerce/cart',
		'woocommerce/filled-cart-block',
		'woocommerce/cart-items-block',
		'woocommerce/cart-line-items-block',
		'woocommerce/cart-cross-sells-block',
		'woocommerce/cart-cross-sells-products-block',
		'woocommerce/cart-totals-block',
		'woocommerce/cart-order-summary-block',
		'woocommerce/cart-order-summary-heading-block',
		'woocommerce/cart-order-summary-coupon-form-block',
		'woocommerce/cart-order-summary-subtotal-block',
		'woocommerce/cart-order-summary-fee-block',
		'woocommerce/cart-order-summary-discount-block',
		'woocommerce/cart-order-summary-shipping-block',
		'woocommerce/cart-order-summary-taxes-block',
		'woocommerce/cart-express-payment-block',
		'woocommerce/proceed-to-checkout-block',
		'woocommerce/cart-accepted-payment-methods-block',
	);

	/**
	 * Reference blocks, do not delete, add more if found, might be needed in future.
	 *
	 * @var array $checkout_blocks
	 */
	protected $checkout_blocks = array(
		'woocommerce/checkout',
		'woocommerce/checkout-fields-block',
		'woocommerce/checkout-contact-information-block',
		'woocommerce/checkout-billing-address-block',
		'woocommerce/checkout-shipping-address-block',
		'woocommerce/checkout-methods-block',
		'woocommerce/checkout-payment-block',
		'woocommerce/checkout-order-summary-block',
		'woocommerce/checkout-order-summary-heading-block',
		'woocommerce/checkout-order-summary-coupon-form-block',
		'woocommerce/checkout-order-summary-subtotal-block',
		'woocommerce/checkout-order-summary-fee-block',
		'woocommerce/checkout-order-summary-discount-block',
		'woocommerce/checkout-order-summary-shipping-block',
		'woocommerce/checkout-order-summary-taxes-block',
		'woocommerce/checkout-order-summary-total-block',
		'woocommerce/checkout-terms-and-conditions-block',
		'woocommerce/checkout-actions-block',
	);

	/**
	 * Modify WooCommerce Cart blocks to insert revenue campaign placeholders.
	 *
	 * Placeholders are siblings of the block, not children, so React-based WC blocks keep working.
	 *
	 * @param string $block_content The original block HTML content.
	 * @param array  $block         The full block array including blockName, attrs, etc.
	 * @param array  $attrs         Optional block attributes (from block parser).
	 *
	 * @return string Modified block content with revenue campaign placeholders.
	 */
	public function render_block( $block_content, $block, $attrs ) {
		if ( ! WC()->cart ) {
			return $block_content;
		}
		// add more positions when needed.
		$blocks_map = array(
			// cart positions.
			'woocommerce/cart'                         => '{pos}_cart',
			'woocommerce/cart-line-items-block'        => '{pos}_cart_table',
			'woocommerce/cart-order-summary-block'     => '{pos}_cart_totals',
			'woocommerce/proceed-to-checkout-block'    => 'proceed_to_checkout',
			// checkout positions.
			'woocommerce/checkout'                     => '{pos}_checkout_form',
			'woocommerce/checkout-contact-information-block' => 'before_checkout_billing_form',
			'woocommerce/checkout-actions-block'       => 'after_checkout_billing_form',
			'woocommerce/checkout-order-summary-block' => 'checkout_{pos}_order_review',
			'woocommerce/checkout-payment-block'       => 'review_order_{pos}_payment',
			'woocommerce/checkout-order-summary-shipping-block' => 'review_order_{pos}_shipping',
		);

		if ( ! isset( $block['blockName'] ) || ! isset( $blocks_map[ $block['blockName'] ] ) ) {
			return $block_content;
		}

		// enqueue the script that will later render the campaign on frontend.
		// Same asset set V2 enqueued for Cart/Checkout blocks (all handles are registered as aliases by Campaign_Runtime_Bootstrap).
		wp_enqueue_style( 'revx-animation' );
		wp_enqueue_style( 'revx-campaign' );
		wp_enqueue_style( 'revenue-campaign' );
		wp_enqueue_style( 'revenue-campaign-buyx_gety' );
		wp_enqueue_style( 'revenue-campaign-volume' );
		do_action( 'revenue_enqueue_campaign_assets' );
		wp_enqueue_style( 'revenue-utility' );
		wp_enqueue_style( 'revenue-responsive' );
		wp_enqueue_style( 'revenue-animated-add-to-cart' );
		wp_enqueue_script( 'revenue-block-integration' );
		wp_enqueue_script( 'revenue-campaign' );
		wp_enqueue_script( 'revenue-slider' );
		wp_enqueue_script( 'revenue-add-to-cart' );
		wp_enqueue_script( 'revenue-variation-product-selection' );
		wp_enqueue_script( 'revenue-checkbox-handler' );
		wp_enqueue_script( 'revenue-campaign-total' );
		wp_enqueue_script( 'revenue-countdown' );
		wp_enqueue_script( 'revenue-animated-add-to-cart' );
		$this->localize_script();

		$position = $blocks_map[ $block['blockName'] ];

		// forcefully matching positon with classic cart hook position the before billing form.
		if ( 'before_checkout_billing_form' === $position ) {
			return (
				'<div class="revenue-block-slot revenue-' . esc_attr( $position ) . '" data-position="' . esc_attr( $position ) . '"></div>' .
				$block_content
			);
		}
		// forcefully matching positon with classic cart hook position the after billing form.
		if ( 'after_checkout_billing_form' === $position ) {
			return (
				$block_content .
				'<div class="revenue-block-slot revenue-' . esc_attr( $position ) . '" data-position="' . esc_attr( $position ) . '"></div>'
			);
		}
		// proceed to checkout doesn't have before after in our architecture.
		if ( 'proceed_to_checkout' === $position ) {
			return (
				$block_content .
				'<div class="revenue-block-slot revenue-' . esc_attr( $position ) . '" data-position="' . esc_attr( $position ) . '"></div>'
			);
		}

		$before_position = str_replace( '{pos}', 'before', $position );
		$after_position  = str_replace( '{pos}', 'after', $position );

		return (
			'<div class="revenue-block-slot revenue-' . esc_attr( $before_position ) . '" data-position="' . esc_attr( $before_position ) . '"></div>' .
			$block_content .
			'<div class="revenue-block-slot revenue-' . esc_attr( $after_position ) . '" data-position="' . esc_attr( $after_position ) . '"></div>'
		);
	}

	/**
	 * Set variation stock scarity
	 *
	 * @param array $variation_data Variation data woocommerce filter.
	 * @return array
	 */
	public function set_variation_stock_scarity( $variation_data ) {
		// Example: override availability HTML.
		$output = '';
		$revenue_campaign_buffer_level = ob_get_level();
		ob_start();
		try {
			$this->fetch_and_run_campaigns(
			$variation_data['variation_id'],
			'product_page',
			'inpage',
			'before_add_to_cart_quantity',
			false,
			false,
			'stock_scarcity'
			);
			if ( ob_get_level() <= $revenue_campaign_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			$output = ob_get_clean();
		} finally {
			while ( ob_get_level() > $revenue_campaign_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				ob_end_clean();
			}
		}

		if ( $output ) {
			$variation_data['availability_html'] = $output;
		}

		// Custom flag for JS.
		$variation_data['revx_campaign'] = true;

		return $variation_data;
	}

	/**
	 * Add campaign CSS styles
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return void
	 */
	public function add_campaign_css( $campaign_id ) {
		$campaign = revenue()->get_campaign_data( $campaign_id );
		if ( ! is_array( $campaign ) || empty( $campaign['campaign_type'] ) ) {
			return;
		}
		$global_handle = $this->enqueue_global_campaign_styles();

		$placement_settings = revenue()->get_placement_settings( $campaign_id );
		// Category, archive and plain pages have no WooCommerce page key, so the call above returns the whole map. Use the all_page entry there.
		if ( ! isset( $placement_settings['display_style'] ) ) {
			$placement_settings = revenue()->get_placement_settings( $campaign_id, 'all_page' );
		}
		$display_style = isset( $placement_settings['display_style'] ) ? $placement_settings['display_style'] : 'inpage';
		$campaign_type = $campaign['campaign_type'];

		$css = '';
		switch ( $display_style ) {
			case 'inpage':
				$css = revenue()->get_campaign_meta( $campaign_id, 'inpage_css', true );
				break;
			case 'popup':
				$css = revenue()->get_campaign_meta( $campaign_id, 'popup_css', true );
				break;
			case 'floating':
				$css = revenue()->get_campaign_meta( $campaign_id, 'floating_css', true );
				break;
			case 'top':
				$css = revenue()->get_campaign_meta( $campaign_id, 'top_css', true );
				break;
			case 'bottom':
				$css = revenue()->get_campaign_meta( $campaign_id, 'bottom_css', true );
				break;
			case 'drawer':
				$css = revenue()->get_campaign_meta( $campaign_id, 'drawer_css', true );
				break;

			default:
				// code...
				break;
		}

		// conditionally add css for all page top and bottom placement.
		$site_wide_types = apply_filters( 'revenue_campaign_site_wide_placement_types', array( 'free_shipping_bar', 'countdown_timer' ) );
		if ( in_array( $campaign_type, (array) $site_wide_types, true ) ) {
			$entire_site_placement = revenue()->get_placement_settings( $campaign_id, 'all_page' );
			if (
				isset( $entire_site_placement['page'] ) &&
				'all_page' === $entire_site_placement['page'] &&
				'yes' === $entire_site_placement['status']
			) {
				if ( 'top' === $entire_site_placement['display_style'] ) {
					$css .= revenue()->get_campaign_meta( $campaign_id, 'top_css', true );
				} elseif ( 'bottom' === $entire_site_placement['display_style'] ) {
					$css .= revenue()->get_campaign_meta( $campaign_id, 'bottom_css', true );
				} elseif ( 'drawer' === $entire_site_placement['display_style'] ) {
					// Builder UUIDs can be shared across modes. Keep drawer overrides out of a local in-page bar.
					$drawer_css = (string) revenue()->get_campaign_meta( $campaign_id, 'drawer_css', true );
					$css .= preg_replace( '/(^|[{}])(\s*)(\.revx-uuid-[a-zA-Z0-9_-]+(?:\h+\.[a-zA-Z0-9_-]+)*(?::hover)?)(\s*\{)/m', '$1$2.revx-sitewide-drawer $3$4', $drawer_css );
				}
			}
		}

		// V2 stored container queries as `width &lt; Npx`, which browsers treat as invalid inside <style>, so V2 never applied those rules.
		// Keep that exact V2 output by default; opt in to the repaired max-width rules with this filter.
		$css = \Revenue\Includes\Legacy_V2\Design_CSS::sanitize( (string) $css, (int) $campaign_id ) ?? '';
		if ( apply_filters( 'revenue_legacy_v2_repair_container_queries', false, $campaign_id ) ) {
			$css = preg_replace( '/width &lt; ([0-9.]+)px/', 'max-width: $1px', $css );
		}

		$dependencies = $global_handle ? array( $global_handle ) : array();
		$this->enqueue_inline_campaign_style( 'campaign-' . absint( $campaign_id ), $css, $dependencies );
	}

	/**
	 * Enqueue the shared legacy theme and typography CSS.
	 *
	 * @return string Registered shared style handle, or empty string.
	 */
	private function enqueue_global_campaign_styles(): string {
		wp_enqueue_style( 'revx-animation', REVENUE_URL . 'assets/legacy-v2/css/common/revenue-animation.css', array(), REVENUE_VER );
		wp_enqueue_style( 'revx-campaign', REVENUE_URL . 'assets/legacy-v2/css/common/revenue-campaign.css', array(), REVENUE_VER );
		$theme_css   = wp_strip_all_tags( Revenue_Template_Utils::get_global_themes() );
		$global_css  = '' !== trim( $theme_css ) ? ':root{' . $theme_css . "}\n" : '';
		$global_css .= wp_strip_all_tags( Revenue_Template_Utils::get_global_typography() );
		return $this->enqueue_inline_campaign_style( 'globals', $global_css );
	}

	/**
	 * Queue each CSS payload once, including campaigns discovered after wp_head.
	 *
	 * A separate handle avoids appending CSS to an already printed stylesheet.
	 * WordPress owns the style tags and dependency order, including AJAX fragments.
	 *
	 * @param string $key Stable payload owner.
	 * @param string $css Restricted builder CSS or server-generated global variables.
	 * @param array  $dependencies Additional stylesheet handles.
	 * @return string Registered handle, or empty string for an empty payload.
	 */
	private function enqueue_inline_campaign_style( string $key, string $css, array $dependencies = array() ): string {
		if ( '' === trim( $css ) ) {
			return '';
		}
		$handle = 'revenue-legacy-v2-' . $key . '-' . md5( $css );
		if ( ! wp_style_is( $handle, 'registered' ) ) {
			wp_register_style( $handle, false, array_merge( array( 'revx-animation', 'revx-campaign' ), $dependencies ), REVENUE_VER );
			wp_add_inline_style( $handle, $css );
		}
		wp_enqueue_style( $handle );

		if ( did_action( 'wp_head' ) || did_action( 'wp_print_styles' ) || wp_style_is( 'revx-campaign', 'done' ) || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			wp_print_styles( array( $handle ) );
		}
		return $handle;
	}

	/**
	 * Custom cart text injection for WooCommerce Cart blocks.
	 *
	 * @param array $block_registry Block registry.
	 * @return array
	 */
	public function custom_cart_text_injection( $block_registry ) {
		// Map WooCommerce blocks to their corresponding revenue filters.
		$block_mappings = array(
			'woocommerce/cart-line-items-block'     => array(
				'filters' => array(
					'revenue_block_before_cart_table' => 'before',
					'revenue_block_after_cart_table'  => 'after',
				),
			),
			'woocommerce/filled-cart-block'         => array(
				'filters' => array(
					'revenue_block_before_cart_form' => 'before',
					'revenue_block_after_cart_form'  => 'after',
				),
			),
			'woocommerce/cart-order-summary-block'  => array(
				'filters' => array(
					'revenue_block_before_cart_totals'  => 'before',
					'revenue_block_proceed_to_checkout' => 'after',
				),
			),
			'woocommerce/proceed-to-checkout-block' => array(
				'filter'   => 'revenue_block_after_cart_totals',
				'position' => 'after',
			),
		);
		// Filtering rendered HTML conflicts with React's children vs dangerouslySetInnerHTML rule in
		// block-based blocks, so register block names and mutate parsed data in `render_block_data` instead.
		foreach ( $block_mappings as $block_name => $config ) {
			if ( isset( $config['filters'] ) ) {
				foreach ( $config['filters'] as $filter => $position ) {
					$this->block_injection_registry[ $block_name ][] = array(
						'filter'   => $filter,
						'position' => $position,
					);
				}
			} else {
				$this->block_injection_registry[ $block_name ][] = array(
					'filter'   => $config['filter'],
					'position' => $config['position'],
				);
			}
		}

		// Register the render_block_data filter only once.
		if ( ! $this->render_block_data_registered ) {
			add_filter( 'render_block_data', array( $this, 'filter_render_block_data' ), 10, 2 );
			$this->render_block_data_registered = true;
		}
		return $block_registry;
	}

	/**
	 * Custom checkout text injection for WooCommerce Checkout blocks.
	 *
	 * @param array $block_registry Block registry.
	 * @return array
	 */
	public function custom_checkout_text_injection( $block_registry ) {
		// Map WooCommerce blocks to their corresponding revenue filters.
		$block_mappings = array(
			'woocommerce/checkout-order-summary-cart-items-block' => array(
				'filter'   => 'revenue_block_checkout_before_order_review',
				'position' => 'before',
			),
			'woocommerce/checkout-billing-address-block' => array(
				'filter'   => 'revenue_block_add_text_after_billing_form',
				'position' => 'before',
			),
			'woocommerce/checkout-contact-information-block' => array(
				'filter'   => 'revenue_block_before_checkout_billing_form',
				'position' => 'before',
			),
			'woocommerce/checkout'                       => array(
				'filters' => array(
					'revenue_block_before_checkout_form' => 'before',
					'revenue_block_after_checkout_form'  => 'after',
				),
			),
			'woocommerce/checkout-payment-block'         => array(
				'filters' => array(
					'revenue_block_review_order_before_payment' => 'before',
					'revenue_block_review_order_after_payment' => 'after',
				),
			),
		);

		// Build registry for checkout blocks and register render_block_data handler.
		foreach ( $block_mappings as $block_name => $config ) {
			if ( isset( $config['filters'] ) ) {
				foreach ( $config['filters'] as $filter => $position ) {
					$this->block_injection_registry[ $block_name ][] = array(
						'filter'   => $filter,
						'position' => $position,
					);
				}
			} else {
				$this->block_injection_registry[ $block_name ][] = array(
					'filter'   => $config['filter'],
					'position' => $config['position'],
				);
			}
		}

		if ( ! $this->render_block_data_registered ) {
			add_filter( 'render_block_data', array( $this, 'filter_render_block_data' ), 10, 2 );
			$this->render_block_data_registered = true;
		}

		return $block_registry;
	}


	/**
	 * Inject content into parsed block data before rendering, avoiding React children vs dangerouslySetInnerHTML errors.
	 *
	 * @param array $parsed_block Parsed block data.
	 * @param array $source_block Source block (unused).
	 * @return array
	 */
	public function filter_render_block_data( $parsed_block, $source_block ) {
		// Avoid mutating blocks in admin/editor or REST render contexts to prevent
		// React errors in the block editor. Only mutate blocks on the front-end.
		if ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $parsed_block;
		}

		if ( empty( $parsed_block ) || ! isset( $parsed_block['blockName'] ) ) {
			return $parsed_block;
		}

		$block_name = $parsed_block['blockName'];

		if ( empty( $this->block_injection_registry[ $block_name ] ) ) {
			return $parsed_block;
		}

		// Get the original innerHTML or content for this block. Prefer innerHTML
		// in parsed_block if present, otherwise fallback to render() output.
		$original_inner = '';
		if ( isset( $parsed_block['innerHTML'] ) ) {
			$original_inner = $parsed_block['innerHTML'];
		} elseif ( isset( $parsed_block['innerBlocks'] ) && is_array( $parsed_block['innerBlocks'] ) ) {
			// If innerBlocks exist, concatenate their innerHTML when available.
			$parts = array();
			foreach ( $parsed_block['innerBlocks'] as $inner ) {
				if ( isset( $inner['innerHTML'] ) ) {
					$parts[] = $inner['innerHTML'];
				}
			}
			$original_inner = implode( '', $parts );
		}

		// For each configured injection for this block, run the filter and inject
		// before or after the inner content.
		foreach ( $this->block_injection_registry[ $block_name ] as $injection ) {
			$filter   = $injection['filter'];
			$position = $injection['position'];

			// Apply the existing filter to get the HTML we want to inject.
			$injected_html = apply_filters( $filter, '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- $filter is built from our own registry keys.

			if ( $injected_html ) {
				if ( 'before' === $position ) {
					$original_inner = $injected_html . $original_inner;
				} else {
					$original_inner = $original_inner . $injected_html;
				}
			}
		}

		// Assign modified innerHTML back to parsed block so React sees a single
		// dangerouslySetInnerHTML source for the block (avoids children conflict).
		$parsed_block['innerHTML'] = $original_inner;

		return $parsed_block;
	}



	/**
	 * Handle revenue Checkout block filters.
	 *
	 * @return string
	 */
	public function revenue_block_handler() {
		$filter_name = current_filter();

		// Map filter names to position names.
		$position_map = array(
			'revenue_block_checkout_before_order_review' => 'checkout_before_order_review',
			'revenue_block_add_text_after_billing_form'  => 'after_checkout_billing_form',
			'revenue_block_before_checkout_billing_form' => 'before_checkout_billing_form',
			'revenue_block_before_checkout_form'         => 'before_checkout_form',
			'revenue_block_review_order_before_payment'  => 'review_order_before_payment',
			'revenue_block_review_order_after_payment'   => 'review_order_after_payment',
			'revenue_block_after_checkout_form'          => 'after_checkout_form',
		);

		$position = $position_map[ $filter_name ] ?? '';
		$revenue_campaign_buffer_level = ob_get_level();
		ob_start();
		try {
			$this->checkout_common_position_callback( $position, 'checkout_page' );
			if ( ob_get_level() <= $revenue_campaign_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			return ob_get_clean();
		} finally {
			while ( ob_get_level() > $revenue_campaign_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				ob_end_clean();
			}
		}
	}

	/**
	 * Handle revenue cart block filters.
	 *
	 * @return string
	 */
	public function revenue_cart_block_handler() {
		$filter_name = current_filter();

		// Map filter names to position names.
		$position_map = array(
			'revenue_block_before_cart_table'   => 'before_cart_table',
			'revenue_block_after_cart_table'    => 'after_cart_table',
			'revenue_block_before_cart_form'    => 'before_cart',
			'revenue_block_after_cart_form'     => 'after_cart',
			'revenue_block_before_cart_totals'  => 'before_cart_totals',
			'revenue_block_after_cart_totals'   => 'after_cart_totals',
			'revenue_block_proceed_to_checkout' => 'proceed_to_checkout',
		);

		$position = $position_map[ $filter_name ] ?? '';
		$revenue_campaign_buffer_level = ob_get_level();
		ob_start();
		try {
			$this->checkout_common_position_callback( $position, 'cart_page' );
			if ( ob_get_level() <= $revenue_campaign_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			return ob_get_clean();
		} finally {
			while ( ob_get_level() > $revenue_campaign_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				ob_end_clean();
			}
		}
	}

	/**
	 * Callback for checkout common position.
	 *
	 * @param string $position Position.
	 * @param string $which_page Which page (cart_page or checkout_page).
	 */
	public function checkout_common_position_callback( $position = '', $which_page = 'checkout_page' ) {
		if ( WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
				$product_id = isset( $cart_item['variation_id'] ) && $cart_item['variation_id'] ? $cart_item['variation_id'] : $cart_item['product_id'];

				Revenue_Product_Context::set_product_context( $product_id );

				$campaigns = revenue()->get_available_campaigns( $product_id, $which_page, 'inpage', $position );
				if ( ! empty( $campaigns ) ) {
					// Run campaigns for the product in the checkout page.
					$this->run_campaigns( $campaigns, 'inpage', $which_page, $position );
					break; // Break after running campaigns for the first product.
				}

				Revenue_Product_Context::clear_product_context();
			}
		}
	}

	/**
	 * Cart fragment
	 *
	 * @param array $fragment Fragment.
	 * @return array
	 */
	public function cart_fragment( $fragment ) {

		WC()->cart->calculate_totals();

		$cart_total    = 0;
		$cart_subtotal = 0;

		if ( wc_prices_include_tax() ) {
			$cart_total = WC()->cart->get_cart_contents_total() + WC()->cart->get_cart_contents_tax();
		} else {
			$cart_total = WC()->cart->get_cart_contents_total();
		}

		if ( WC()->cart->display_prices_including_tax() ) {
			$cart_subtotal = WC()->cart->get_subtotal() + WC()->cart->get_subtotal_tax();

		} else {
			$cart_subtotal = WC()->cart->get_subtotal();
		}

		$fragment['subtotal'] = $cart_subtotal;
		$fragment['total']    = $cart_total;
		return $fragment;
	}


	/**
	 * Recalculate Fees
	 *
	 * @return void
	 */
	public function recalculate_fees() {
		// Avoid infinite loop by checking if totals are already calculated.
		static $recalculating = false;

		// Prevent further recalculation if it's already happening.
		if ( $recalculating ) {
			return;
		}

		// Set flag to indicate we're recalculating.
		$recalculating = true;

		// Ensure the cart is updated, and check if it's in the front-end or during AJAX request.
		if ( ! is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}

		// Check if the cart contains a legacy V2 specific product.
		$contains_specific_item = false;
		foreach ( WC()->cart->get_cart() as $cart_item ) {
			if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
				if ( \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $cart_item['revx_campaign_id'] ) ) {
					$contains_specific_item = true;
					break;
				}
			}
		}

		// Only recalculate if the specific item is found in the cart.
		if ( $contains_specific_item ) {
			// Recalculate taxes (force the cart to recalculate totals).
			WC()->cart->calculate_totals();  // This triggers recalculation of taxes.
			WC()->cart->calculate_shipping(); // This triggers recalculation of shipping costs.
		}

		// Reset the flag after the recalculation.
		$recalculating = false;
	}


	/**
	 * Get cart contents total
	 *
	 * @param string|float $sub_total Subtotal.
	 * @return mixed
	 */
	public function get_cart_contents_total( $sub_total ) {
		$total               = 0;
		$has_revenue_product = false;
		foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
			// Revenue Cart Item: Added through revenue (checking for campaign data).
			if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
				$campaign_type = $cart_item['revx_campaign_type'];
				$campaign_id   = $cart_item['revx_campaign_id'];

				// Each campaign type updates its own cart price on this hook.
				do_action( "revenue_legacy_campaign_{$campaign_type}_before_calculate_cart_totals", $cart_item, $campaign_id, WC()->cart );
				$has_revenue_product = true;
			}
			$total += floatval( $cart_item['data']->get_price() ) * $cart_item['quantity'];
		}
		if ( $total && $has_revenue_product ) {
			if ( WC()->cart->display_prices_including_tax() ) {
				return $total - WC()->cart->get_subtotal_tax();
			} else {
				return $total;
			}
		}
		return $sub_total;
	}


	/**
	 * Add Edit Campaign link
	 *
	 * @param string $campaign_id Campaign Id.
	 * @return void
	 */
	public function add_edit_campaign_link( $campaign_id ) {
		$has_permission = current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
		if ( ! $has_permission ) {
			return;
		}
		?>
		<a class="revx-admin-edit" target="_blank" href="<?php echo esc_url( revenue()->get_edit_campaign_url( $campaign_id ) ); ?>"><?php echo esc_html__( 'Edit Campaign', 'revenue' ); ?></a>
		<?php
	}




	/**
	 * Localize script
	 *
	 * @return void
	 */
	public function localize_script() {

		$campaign_localize_data = array(
			'ajax'                         => admin_url( 'admin-ajax.php' ),
			'nonce'                        => wp_create_nonce( 'revenue-add-to-cart' ),
			'user'                         => get_current_user_id(),
			'data'                         => $this->campaign_additional_data,
			'currency_format_num_decimals' => wc_get_price_decimals(),
			'currency_format_symbol'       => get_woocommerce_currency_symbol(),
			'currency_format_decimal_sep'  => wc_get_price_decimal_separator(),
			'currency_format_thousand_sep' => wc_get_price_thousand_separator(),
			'currency_format'              => get_woocommerce_price_format(),
			'checkout_page_url'            => wc_get_checkout_url(),
			'added_to_cart'                => __( 'Added to Cart', 'revenue' ),
			'adding'                       => __( 'Adding...', 'revenue' ),
			'free_gift_added_to_cart'      => __( 'Free gift added to cart', 'revenue' ),
			'free_gifts_added_to_cart'     => __( 'Free gifts added to cart', 'revenue' ),
			'select_all_attributes'        => __( 'Please select all required attributes', 'revenue' ),
			'free_gift_removed'            => __( 'Free gift removed', 'revenue' ),
			'required_product_missing'     => __( 'Error adding to cart, A required product is missing!', 'revenue' ),
			'required_products_missing'    => __( 'Error adding to cart, Some required products are missing!', 'revenue' ),
			'select_items_first'           => __( 'Please select the item(s) first', 'revenue' ),
			'error_adding_to_cart'         => __( 'Error adding to cart', 'revenue' ),
			'select_at_least_one_product'  => __( 'Please select at least one product to add', 'revenue' ),
		);

		$campaign_localize_data = apply_filters( 'revenue_campaign_localize_data', $campaign_localize_data );

		wp_localize_script( 'revenue-legacy-v2-campaign', 'revenue_legacy_v2', $campaign_localize_data );
	}


	/**
	 * Run all page campaigns.
	 *
	 * @return void
	 */
	public function run_all_page_campaigns() {
		$which_page = '';
		if ( is_product() ) {
			$which_page = 'product_page';
		} elseif ( is_cart() ) {
			$which_page = 'cart_page';
		} elseif ( is_checkout() ) {
			$which_page = 'checkout_page';
		} elseif ( is_shop() ) {
			$which_page = 'shop_page';
		} elseif ( is_account_page() ) {
			$which_page = 'my_account';
		}

		if ( ! empty( $which_page ) ) {

			$positions = revenue()->get_campaign_inpage_positions();

			$inpage_positions = isset( $positions[ $which_page ] ) ? array_keys( $positions[ $which_page ] ) : array();
			foreach ( $inpage_positions as $position ) {
				if ( strpos( $position, 'rvex_' ) === 0 ) {
					// Handle positions with the 'rvex_' prefix.
					// Legacy V2 listens on its own action so native V3 `rvex_*` anchors never trigger V2 rendering (and vice versa).
					add_action( 'revenue_legacy_v2_' . $position, array( $this, $position ) );
				} elseif ( method_exists( $this, $position ) ) {
					// Handle other positions.
					add_action( 'woocommerce_' . $position, array( $this, $position ), 1 );
				}
			}

			if ( 'checkout_page' === $which_page ) {
				add_action( 'woocommerce_before_thankyou', array( $this, 'before_thankyou' ) );
				add_action( 'woocommerce_thankyou', array( $this, 'thankyou' ) );
				wp_enqueue_script( 'revenue-campaign' );
			}
			if ( 'cart_page' === $which_page ) {
				add_action( 'woocommerce_after_cart_item_name', array( $this, 'cart_item_name' ), 10, 2 );
				add_filter( 'woocommerce_cart_item_price', array( $this, 'rvex_add_text_after_cart_item_price' ), 10, 3 );
			}
			if ( 'product_page' === $which_page ) {
				// This Hook is used to add the campaign Stock Scarcity in the product page.
				add_action( 'revenue_legacy_v2_rvex_below_the_product_title', array( $this, 'rvex_below_the_product_title' ) );
				add_action( 'revenue_legacy_v2_rvex_below_the_product_price', array( $this, 'rvex_below_the_product_price' ) );
				add_action( 'woocommerce_before_add_to_cart_quantity', array( $this, 'before_add_to_cart_quantity' ) );
			}

			if ( 'my_account' === $which_page ) {
				// Enqueue scripts for My Account page campaigns.
				wp_enqueue_script( 'revenue-campaign' );
			}
		}

		add_action( 'woocommerce_review_order_before_submit', array( $this, 'review_order_before_submit' ) );
		add_action( 'woocommerce_review_order_before_payment', array( $this, 'review_order_before_payment' ) );
		add_action( 'woocommerce_review_order_before_shipping', array( $this, 'review_order_before_shipping' ) );
		add_action( 'woocommerce_review_order_after_shipping', array( $this, 'review_order_after_shipping' ) );

		/**
		 * Filters the post content.
		 *
		 * @param string $content Content of the current post.
		 * @return string Content of the current post.
		 */
		add_filter( 'the_content', array( $this, 'run_cart_checkout_block_campaigns' ) );

		// Render body markup at the body hook; the footer covers older themes without it.
		add_action( 'wp_body_open', array( $this, 'run_hellobar_campaings' ) );
		add_action( 'wp_footer', array( $this, 'run_global_campaigns' ) );

		do_action( 'revenue_run_campaign' );
	}

	/**
	 * Run hellobar campaigns.
	 *
	 * @return void
	 */
	public function run_hellobar_campaings() {
		static $rendered = false;
		if ( $rendered ) {
			return;
		}
		$rendered = true;
		$this->fetch_and_run_campaigns( 0, 'all_page', 'top' );
	}

	/**
	 * Fetch available campaigns for a product and execute them.
	 *
	 * @param int|string $pid       Product ID.
	 * @param string     $page      Placement/page context.
	 * @param string     $dp_mode   Display mode.
	 * @param string     $position  Optional. Position within the placement.
	 * @param bool       $with_ids  Optional. Include campaign IDs.
	 * @param bool       $is_cart   Optional. Campaign is for a cart item.
	 * @param string     $campaign_type Optional. Campaign type filter (variation stock scarcity case).
	 *
	 * @return void
	 */
	private function fetch_and_run_campaigns(
		$pid,
		$page,
		$dp_mode,
		$position = '',
		$with_ids = false,
		$is_cart = false,
		$campaign_type = ''
	) {
		Revenue_Product_Context::set_product_context( $pid );

		$campaigns = revenue()->get_available_campaigns(
			$pid,
			$page,
			$dp_mode,
			$position,
			$with_ids,
			$is_cart,
			$campaign_type
		);
		$this->run_campaigns( $campaigns, $dp_mode, $page, $position );

		Revenue_Product_Context::clear_product_context();
	}

	/**
	 * Run popup and floating campaigns.
	 *
	 * @param string|int $pid Product ID.
	 * @param string     $page Current page context.
	 *
	 * @return void
	 */
	private function run_popup_and_floating_campaigns( $pid, $page ) {
		$display_modes = array( 'popup', 'floating' );

		foreach ( $display_modes as $dp_mode ) {
			$this->fetch_and_run_campaigns( $pid, $page, $dp_mode );
		}
	}

	/**
	 * Run campaigns on cart and checkout page based on cart items.
	 *
	 * @param string $page      Placement/page context.
	 * @param string $dp_mode   Display mode.
	 * @param string $position  Optional. Position within the placement.
	 *
	 * @return void
	 */
	private function run_campaigns_for_cart_items( $page, $dp_mode, $position = '' ) {
		foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
			// Run campaigns for variations.
			// Needed when a campaign uses a variation trigger.
			if ( ! empty( $cart_item['variation_id'] ) ) {
				$this->fetch_and_run_campaigns( $cart_item['variation_id'], $page, $dp_mode, $position );
			}
			// Run campaigns for main products.
			// Most campaigns use main product as trigger.
			$this->fetch_and_run_campaigns( $cart_item['product_id'], $page, $dp_mode, $position );
		}
	}

	/**
	 * Run campaigns on thankyou page based on order items.
	 *
	 * @param \WC_Order $_order                    Order object.
	 * @param string    $position                  Optional. Position within the placement.
	 * @param bool      $is_run_popup_and_floating Optional. Also run popup and floating campaigns.
	 *
	 * @return void
	 */
	private function run_campaigns_for_order_items( $_order, $position, $is_run_popup_and_floating = false ) {
		foreach ( $_order->get_items() as $item ) {
			/**
			 * This comment is for the linters.
			 *
			 * @var \WC_Order_Item_Product $item
			 */

			$pid = $item->get_product_id();

			$this->fetch_and_run_campaigns( $pid, 'thankyou_page', 'inpage', $position );

			if ( $is_run_popup_and_floating ) {
				$this->run_popup_and_floating_campaigns( $pid, 'thankyou_page' );
			}
		}
	}

	/**
	 * Run global campaigns.
	 *
	 * @return void
	 */
	public function run_global_campaigns() {
		global $post;
		$which_page = 'all_page';
		if ( is_product() ) {
			$which_page = 'product_page';
		} elseif ( is_cart() ) {
			$which_page = 'cart_page';
		} elseif ( is_checkout() ) {
			$which_page = 'checkout_page';
		}

		$this->run_hellobar_campaings();
		// Entire Site placements also run on archives and requests without a global post.
		if ( $post && 'all_page' !== $which_page ) {
			// Keep an explicitly configured local drawer ahead of the sitewide fallback.
			$this->fetch_and_run_campaigns( $post->ID, $which_page, 'drawer', 'top_left' );
		}
		$this->fetch_and_run_campaigns( 0, 'all_page', 'drawer', 'top_left' );
		$this->fetch_and_run_campaigns( 0, 'all_page', 'bottom' );
		if ( is_product() ) {
			$this->run_popup_and_floating_campaigns( get_the_ID(), $which_page );

		} elseif ( ! is_wc_endpoint_url( 'order-received' ) && ( is_cart() || is_checkout() ) ) {
			foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
				$this->run_popup_and_floating_campaigns( $cart_item['product_id'], $which_page );
			}
		}
	}


	/**
	 * Run cart and checkout block campaigns
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public function run_cart_checkout_block_campaigns( $content ) {
		// These placements are filtered again after their outer content buffers close.
		// Prepare styles before those buffers so CSS never becomes HTML-filter input.
		$page = is_cart() ? 'cart_page' : ( is_checkout() ? 'checkout_page' : '' );
		if ( $page && has_block( 'woocommerce/' . ( 'cart_page' === $page ? 'cart' : 'checkout' ), get_the_ID() ) && WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $cart_item ) {
				$product_id = (int) $cart_item['product_id'];
				Revenue_Product_Context::set_product_context( $product_id );
				try {
					foreach ( array( 'before_content', 'after_content' ) as $position ) {
						foreach ( revenue()->get_available_campaigns( $product_id, $page, 'inpage', $position ) as $style_campaign ) {
							$style_campaign = (array) $style_campaign;
							if ( $this->is_campaign_valid( $style_campaign ) ) {
								$this->add_campaign_css( (int) $style_campaign['id'] );
							}
						}
					}
				} finally {
					Revenue_Product_Context::clear_product_context();
				}
			}
		}
		$buffer_level = ob_get_level();
		try {
			$before_extra      = '';
			$after_extra       = '';
			$showed_product_id = array();
			ob_start();
			if ( is_cart() && has_block( 'woocommerce/cart', get_the_ID() ) ) {

				foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
					$product_id = $cart_item['product_id'];

					Revenue_Product_Context::set_product_context( $product_id );

					if ( ! isset( $showed_product_id[ $product_id ] ) ) {
						$showed_product_id[ $product_id ] = true;
						$this->fetch_and_run_campaigns( $product_id, 'cart_page', 'inpage', 'before_content' );
					}
					Revenue_Product_Context::clear_product_context();
				}
			}
			if ( is_checkout() && has_block( 'woocommerce/checkout', get_the_ID() ) ) {
				foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
					$product_id = $cart_item['product_id'];

					Revenue_Product_Context::set_product_context( $product_id );

					if ( ! isset( $showed_product_id[ $product_id ] ) ) {
						$showed_product_id[ $product_id ] = true;
						$campaigns                        = revenue()->get_available_campaigns( $product_id, 'checkout_page', 'inpage', 'before_content' );

						$this->run_campaigns( $campaigns, 'inpage', 'checkout_page', 'before_content' );
					}
					Revenue_Product_Context::clear_product_context();
				}
			}
			if ( ob_get_level() <= $buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			$before_extra = ob_get_clean();
			// The same product may have distinct campaigns on either side of the block.
			$showed_product_id = array();
			ob_start();
			if ( is_cart() && has_block( 'woocommerce/cart', get_the_ID() ) ) {

				foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
					$product_id = $cart_item['product_id'];

					Revenue_Product_Context::set_product_context( $product_id );

					if ( ! isset( $showed_product_id[ $product_id ] ) ) {
						$showed_product_id[ $product_id ] = true;
						$campaigns                        = revenue()->get_available_campaigns( $product_id, 'cart_page', 'inpage', 'after_content' );

						$this->run_campaigns( $campaigns, 'inpage', 'cart_page', 'after_content' );
					}
					Revenue_Product_Context::clear_product_context();
				}
			}
			if ( is_checkout() && has_block( 'woocommerce/checkout', get_the_ID() ) ) {

				foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
					$product_id = $cart_item['product_id'];

					Revenue_Product_Context::set_product_context( $product_id );

					if ( ! isset( $showed_product_id[ $product_id ] ) ) {
						$showed_product_id[ $product_id ] = true;
						$campaigns                        = revenue()->get_available_campaigns( $product_id, 'checkout_page', 'inpage', 'after_content' );

						$this->run_campaigns( $campaigns, 'inpage', 'checkout_page', 'after_content' );
					}
					Revenue_Product_Context::clear_product_context();
				}
			}

			if ( ob_get_level() <= $buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			$after_extra = ob_get_clean();

			return wp_kses( $before_extra, revenue()->get_allowed_tag() ) . $content . wp_kses( $after_extra, revenue()->get_allowed_tag() );
		} catch ( \Throwable $error ) {
			Revenue_Product_Context::clear_product_context();
			throw $error;
		} finally {
			while ( ob_get_level() > $buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				ob_end_clean();
			}
		}
	}

	/**
	 * Is campaign valid
	 *
	 * @param array $campaign Campaign.
	 * @return boolean
	 */
	private function is_campaign_valid( $campaign ) {
		$valid = false;
		if ( isset( $campaign['campaign_type'], $campaign['campaign_status'], $campaign['id'] ) && 'publish' === $campaign['campaign_status'] ) {
			$valid = true;
		}

		if ( ! $valid || revenue()->is_hide_campaign( $campaign['id'], $campaign['campaign_type'] ) ) {
			return false;
		}

		switch ( $campaign['campaign_type'] ) {
			case 'bundle_discount':
				return $this->is_bundle_discount_campaign_stock_valid( $campaign );

			case 'buy_x_get_y':
				return $this->is_buy_x_get_y_campaign_stock_valid( $campaign );

			default:
				// Types whose trigger products must all be in stock before the offer runs.
				$trigger_stock_types = apply_filters( 'revenue_campaign_trigger_stock_types', array() );
				if ( in_array( $campaign['campaign_type'], (array) $trigger_stock_types, true ) ) {
					return $this->are_all_trigger_products_in_stock( $campaign );
				}

				return true;
		}
	}

	/**
	 * Check bundle discount campaign stock validity.
	 *
	 * @param array $campaign Campaign data.
	 * @return bool
	 */
	private function is_bundle_discount_campaign_stock_valid( $campaign ) {
		$product_ids = array();

		$offers = $campaign['offers'] ?? revenue()->get_campaign_meta( $campaign['id'], 'offers', true );
		if ( is_array( $offers ) ) {
			foreach ( $offers as $offer ) {
				if ( ! empty( $offer['products'] ) && is_array( $offer['products'] ) ) {
					$product_ids = array_merge( $product_ids, $offer['products'] );
				}
			}
		}

		$include_required_products = isset( $campaign['bundle_with_trigger_products_enabled'] ) && 'yes' === $campaign['bundle_with_trigger_products_enabled'];
		if ( $include_required_products && ! empty( $campaign['campaign_trigger_items'] ) && is_array( $campaign['campaign_trigger_items'] ) ) {
			foreach ( $campaign['campaign_trigger_items'] as $trigger_item ) {
				if ( isset( $trigger_item['item_id'] ) && $trigger_item['item_id'] ) {
					$product_ids[] = $trigger_item['item_id'];
				}
			}
		}

		return $this->are_all_products_in_stock( $product_ids );
	}

	/**
	 * Check buy x get y campaign stock validity.
	 *
	 * @param array $campaign Campaign data.
	 * @return bool
	 */
	private function is_buy_x_get_y_campaign_stock_valid( $campaign ) {
		$required_product_ids = $this->get_required_product_ids_from_campaign( $campaign );
		return $this->are_all_products_in_stock( $required_product_ids );
	}

	/**
	 * Check that every trigger product the campaign needs is in stock.
	 *
	 * @param array $campaign Campaign data.
	 * @return bool
	 */
	private function are_all_trigger_products_in_stock( $campaign ) {
		return $this->are_all_products_in_stock( $this->get_required_product_ids_from_campaign( $campaign ) );
	}

	/**
	 * Get required product IDs from campaign trigger items.
	 *
	 * @param array $campaign Campaign data.
	 * @return array
	 */
	private function get_required_product_ids_from_campaign( $campaign ) {
		$required_product_ids = array();

		if ( empty( $campaign['campaign_trigger_items'] ) || ! is_array( $campaign['campaign_trigger_items'] ) ) {
			return $required_product_ids;
		}

		$trigger_relation = isset( $campaign['campaign_trigger_relation'] ) ? $campaign['campaign_trigger_relation'] : 'or';
		$trigger_relation = strtolower( (string) $trigger_relation );

		if ( 'and' !== $trigger_relation ) {
			$trigger_product_id = $this->get_triggering_product_id_for_or_relation( $campaign );

			if ( $trigger_product_id ) {
				return array( $trigger_product_id );
			}

			return $required_product_ids;
		}

		foreach ( $campaign['campaign_trigger_items'] as $trigger_item ) {
			if ( isset( $trigger_item['item_id'] ) && $trigger_item['item_id'] ) {
				$required_product_ids[] = $trigger_item['item_id'];
			}
		}

		return $required_product_ids;
	}

	/**
	 * Get currently triggering product id for OR trigger relation.
	 *
	 * @param array $campaign Campaign data.
	 * @return int
	 */
	private function get_triggering_product_id_for_or_relation( $campaign ) {
		$current_product_id = Revenue_Product_Context::get_product_context_id();

		foreach ( $campaign['campaign_trigger_items'] as $trigger_item ) {
			if (
				isset( $trigger_item['item_id'] ) &&
				$trigger_item['item_id'] &&
				(int) $trigger_item['item_id'] === $current_product_id
			) {
				return $current_product_id;
			}
		}

		return 0;
	}

	/**
	 * Check if all given products are in stock.
	 *
	 * @param array $product_ids Product IDs.
	 * @return bool
	 */
	private function are_all_products_in_stock( $product_ids ) {
		if ( empty( $product_ids ) || ! \function_exists( 'wc_get_product' ) ) {
			return true;
		}

		$product_ids = array_unique( array_map( 'intval', $product_ids ) );

		foreach ( $product_ids as $product_id ) {
			if ( ! $product_id ) {
				continue;
			}

			$product = \wc_get_product( $product_id );
			if ( ! $product || ! $product->is_in_stock() ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Run campaigns.
	 *
	 * @param array  $campaigns Campaigns.
	 * @param string $display_type Display type.
	 * @param string $placement Placement.
	 * @param string $position Position.
	 * @return void
	 */
	/**
	 * Determine the placement_settings key for the page currently being viewed.
	 *
	 * @return string
	 */
	private function get_current_placement_key() {
		$which_page = 'all_page';
		if ( is_product() ) {
			$which_page = 'product_page';
		} elseif ( is_cart() ) {
			$which_page = 'cart_page';
		} elseif ( is_shop() ) {
			$which_page = 'shop_page';
		} elseif ( is_product_category() ) {
			$which_page = 'product_category_page';
		} elseif ( is_product_tag() ) {
			$which_page = 'product_tag_page';
		} elseif ( is_account_page() ) {
			$which_page = 'my_account';
		} elseif ( is_wc_endpoint_url( 'order-received' ) ) {
			$which_page = 'thankyou_page';
		} elseif ( is_checkout() ) {
			$which_page = 'checkout_page';
		}

		return $which_page;
	}

	public function run_campaigns( $campaigns, $display_type = 'inpage', $placement = '', $position = '' ) {
		$typewise_campaigns = array();
		$campaigns          = $this->filter_running_campaigns( $campaigns, 'all_page' === $placement ? 'all_page' : '' );

		$campaign_id = '';
		foreach ( $campaigns as $campaign ) {
			$campaign = (array) $campaign;

			$campaign_id = $campaign['id'];

			if ( ! $this->is_campaign_valid( $campaign ) ) {
				continue;
			}

			$typewise_campaigns[ $campaign['campaign_type'] ][] = $campaign;

			wp_enqueue_style( 'revenue-campaign' );
			wp_enqueue_style( 'revenue-campaign-buyx_gety' );
			wp_enqueue_style( 'revenue-campaign-volume' );
			do_action( 'revenue_enqueue_campaign_assets', $campaign['campaign_type'] );
			wp_enqueue_style( 'revenue-utility' );
			wp_enqueue_style( 'revenue-responsive' );
			wp_enqueue_script( 'revenue-campaign' );
			wp_enqueue_script( 'revenue-slider' );
			wp_enqueue_script( 'revenue-add-to-cart' );
			wp_enqueue_script( 'revenue-variation-product-selection' );
			wp_enqueue_script( 'revenue-checkbox-handler' );
			wp_enqueue_script( 'revenue-campaign-total' );
			wp_enqueue_script( 'revenue-countdown' );
			wp_enqueue_script( 'revenue-animated-add-to-cart' );
			wp_enqueue_style( 'revenue-animated-add-to-cart' );

			$which_page = $placement ?: $this->get_current_placement_key();

			// If the campaign is not set to display on this page, skip it. Might be done in better way.
			if ( ! isset( $campaign['placement_settings'][ $which_page ] ) ) {
				continue;
			}

			$campaign_view = $campaign['placement_settings'][ $which_page ]['builder_view'] ?? 'list';
			$is_grid       = 'grid' === $campaign_view;

			$is_divider         = Revenue_Template_Utils::uses_item_divider( $campaign['campaign_type'] );
			$is_buy_x_get_y     = in_array( $campaign['campaign_type'], array( 'buy_x_get_y' ), true );
			$is_volume_discount = in_array( $campaign['campaign_type'], array( 'volume_discount' ), true );

			$this->campaign_additional_data[ $campaign['id'] ]['revenue_campaign_type']              = $campaign['campaign_type'];
			$this->campaign_additional_data[ $campaign['id'] ]['revenue_campaign_view']              = $campaign_view;
			$this->campaign_additional_data[ $campaign['id'] ]['offered_product_click_action']       = $campaign['offered_product_click_action'];
			$this->campaign_additional_data[ $campaign['id'] ]['offered_product_on_cart_action']     = $campaign['offered_product_on_cart_action'];
			$this->campaign_additional_data[ $campaign['id'] ]['animated_add_to_cart_enabled']       = $campaign['animated_add_to_cart_enabled'];
			$this->campaign_additional_data[ $campaign['id'] ]['add_to_cart_animation_trigger_type'] = $campaign['add_to_cart_animation_trigger_type'];
			$this->campaign_additional_data[ $campaign['id'] ]['add_to_cart_animation_type']         = $campaign['add_to_cart_animation_type'];
			$this->campaign_additional_data[ $campaign['id'] ]['add_to_cart_animation_start_delay']  = $campaign['add_to_cart_animation_start_delay'];
			$this->campaign_additional_data[ $campaign['id'] ]['free_shipping_enabled']              = $campaign['free_shipping_enabled'];
			$this->campaign_additional_data[ $campaign['id'] ]['is_campaign_divider']                = $is_divider;
			if ( $is_divider ) {
				$this->campaign_additional_data[ $campaign['id'] ]['revenue_divider_size'] = $campaign['builder']['sliderParent']['dividerSize'][ $display_type ] ?? null;
			}
			if ( $is_buy_x_get_y ) {
				if ( $is_grid ) {
					$this->campaign_additional_data[ $campaign['id'] ]['revenue_separator_width']  = $campaign['builder']['sliderParent']['separatorWidth'][ $display_type ] ?? null;
					$this->campaign_additional_data[ $campaign['id'] ]['revenue_separator_height'] = null;
				} else {
					$this->campaign_additional_data[ $campaign['id'] ]['revenue_separator_width']  = null;
					$this->campaign_additional_data[ $campaign['id'] ]['revenue_separator_height'] = $campaign['builder']['productsContainerWrapper']['separatorHeight'][ $display_type ] ?? null;
				}
			}
			if ( $is_volume_discount ) {
				$this->campaign_additional_data[ $campaign['id'] ]['multiple_variation_selection_enabled'] = $campaign['multiple_variation_selection_enabled'] ?? 'no';
			}
			$this->campaign_additional_data[ $campaign['id'] ]['revenue_slider_gap'] =
				isset(
					$campaign['builder']['sliderParent']['gap'][ $display_type ]
				)
					? $campaign['builder']['sliderParent']['gap'][ $display_type ]
					: '';
			if ( isset( $campaign['countdown_timer_enabled'] ) && 'yes' === $campaign['countdown_timer_enabled'] ) {

				$countdown_data = array();

				$end_date = revenue()->get_campaign_meta( $campaign['id'], 'countdown_end_date', true );
				$end_time = revenue()->get_campaign_meta( $campaign['id'], 'countdown_end_time', true );

				$end_date_time = $end_date . ' ' . $end_time;

				$have_start_date_time = ( 'schedule_to_later' === revenue()->get_campaign_meta( $campaign['id'], 'countdown_start_time_status', true ) );

				$start_date_time = '';
				if ( $have_start_date_time ) {
					$start_date = revenue()->get_campaign_meta( $campaign['id'], 'countdown_start_date', true );
					$start_time = revenue()->get_campaign_meta( $campaign['id'], 'countdown_start_time', true );

					$start_date_time = $start_date . ' ' . $start_time;
				}

				// If start_date_time is empty, set it to current date and time.
				if ( empty( $start_date_time ) ) {
					$start_date_time = current_time( 'mysql' );
				}

				$current_date_time = new DateTime( current_time( 'mysql' ) );

				$end_date_time_obj = new DateTime( $end_date_time );
				if ( $end_date_time_obj >= $current_date_time ) {
					$countdown_data = array(
						'end_time'   => $end_date_time,
						'start_time' => $start_date_time,
					);
				}

				$this->campaign_additional_data[ $campaign['id'] ]['countdown_data'] = $countdown_data;
			}

			$campaign['placement_settings'] = revenue()->resolve_placement_settings( $campaign );

			$placement_settings = isset( $campaign['placement_settings'][ $placement ] ) ? $campaign['placement_settings'][ $placement ] : '';

			if ( is_array( $placement_settings ) && isset( $placement_settings['display_style'] ) && 'popup' === $placement_settings['display_style'] ) {
				$this->campaign_additional_data[ $campaign['id'] ]['campaign_popup_animation']       = $placement_settings['popup_animation'] ?? '';
				$this->campaign_additional_data[ $campaign['id'] ]['campaign_popup_animation_delay'] = $placement_settings['popup_animation_delay'] ?? '';
			}

			if ( isset( $campaign['animated_add_to_cart_enabled'] ) && 'yes' === $campaign['animated_add_to_cart_enabled'] ) {

				$trigger_when    = revenue()->get_campaign_meta( $campaign['id'], 'add_to_cart_animation_trigger_type', true );
				$animation_type  = revenue()->get_campaign_meta( $campaign['id'], 'add_to_cart_animation_type', true );
				$animation_delay = 0;

				if ( 'loop' === $trigger_when && empty( $loop_animation ) ) {
					$animation_delay = revenue()->get_campaign_meta( $campaign['id'], 'add_to_cart_animation_start_delay', true ) ?? 0;
					$loop_animation  = array(
						'type'  => $animation_type,
						'delay' => $animation_delay,
					);
				} elseif ( 'on_hover' === $trigger_when && empty( $hover_animation ) ) {
					$hover_animation = $animation_type;
				}
				$this->animated_button_data[ $campaign['id'] ] = array(
					'loop_animation'  => $animation_type,
					'delay'           => $animation_delay,
					'hover_animation' => $animation_type,
				);
			}
		}

		$this->localize_script();

		$display_type_methods = array(
			'inpage'   => 'output_inpage_views',
			'floating' => 'output_floating_views',
			'popup'    => 'output_popup_views',
			'drawer'   => 'output_drawer_views',
			'top'      => 'output_top_views',
			'bottom'   => 'output_bottom_views',
		);

		$class = false;

		foreach ( $typewise_campaigns as $type => $_campaigns ) {
			// Check if the display type and campaign type are valid.
			if ( isset( $display_type_methods[ $display_type ] ) ) {
				$method = $display_type_methods[ $display_type ];

				// Determine the appropriate class based on the campaign type.
				switch ( $type ) {
					case 'normal_discount':
						$class = Revenue_Normal_Discount::instance();
						break;
					case 'bundle_discount':
						$class = Revenue_Bundle_Discount::instance();
						break;
					case 'volume_discount':
						$class = Revenue_Volume_Discount::instance();
						break;
					case 'buy_x_get_y':
						$class = Revenue_Buy_X_Get_Y::instance();
						break;
					case 'free_shipping_bar':
						$class = Revenue_Free_Shipping_Bar::instance();
						break;
					case 'countdown_timer':
						$class = Revenue_Countdown_Timer::instance();
						break;
					case 'stock_scarcity':
						$class = Revenue_Stock_Scarcity::instance();
						break;
					case 'next_order_coupon':
						$class = Revenue_Next_Order_Coupon::instance();
						break;
					default:
						$class = false;
						break;
				}
				$class = apply_filters( 'revenue_campaign_instance', $class, $type );

				if ( $class ) {
					do_action( "revenue_campaign_{$type}_{$display_type}_before_render_content" );

					if ( method_exists( $class, $method ) ) {
						$this->enqueue_global_campaign_styles();
						// Print validated styles before capturing HTML. KSES's default less-than
						// filter treats raw container comparisons as HTML and encodes later CSS quotes.
						foreach ( $_campaigns as $style_campaign ) {
							$this->add_campaign_css( (int) $style_campaign['id'] );
						}
						// keep revx-template as wrapper for every campaign.
						echo '<div class="revx-template' . ( 'all_page' === $placement && 'drawer' === $display_type ? ' revx-sitewide-drawer' : '' ) . '">';
						// Start output buffering to capture all inner output to prevent printing before revx-template.
						$revenue_campaign_buffer_level = ob_get_level();
						ob_start();
						try {

							$class->$method(
							$_campaigns,
							array(
								'display_type' => $display_type,
								'position'     => $position,
								'placement'    => $placement,
							)
							);
							if ( ob_get_level() <= $revenue_campaign_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
								throw new \RuntimeException( 'Could not close the campaign output buffer.' );
							}
							$method_content = ob_get_clean();
						} finally {
							while ( ob_get_level() > $revenue_campaign_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
								ob_end_clean();
							}
						}
						// Echo the buffered content inside the wrapper div.
						echo wp_kses( $method_content, revenue()->get_allowed_tag() );
						// Close the wrapper revx-template after all inner content has been printed.
						echo '</div>';
					}
					do_action( "revenue_campaign_{$type}_{$display_type}_after_render_content" );
				}
			}
		}
	}

	/**
	 * Check if campaign is already running.
	 *
	 * @param int $id Campaign ID.
	 * @return bool
	 */
	private function is_campaign_running( $id ) {
		static $tracked_campaign_ids = array();

		if ( in_array( $id, $tracked_campaign_ids, true ) ) {
			return true;
		}

		$tracked_campaign_ids[] = $id;
		return false;
	}

	/**
	 * Filter campaign based on running id and allowed multi render.
	 *
	 * @param array  $campaign Campaign.
	 * @param string $context Optional render context for separately configured Entire Site placements.
	 * @return bool
	 */
	private function filter_campaign( $campaign, $context = '' ) {
		$campaign = (array) $campaign;

		// Orphan trigger rows can outlive their campaign, leaving an entry with no id or type.
		if ( empty( $campaign['id'] ) || empty( $campaign['campaign_type'] ) ) {
			return false;
		}

		$allowed_multi_render = array( 'stock_scarcity', 'countdown_timer' );
		if (
			! in_array( $campaign['campaign_type'], $allowed_multi_render, true )
			&& $this->is_campaign_running( $context ? $campaign['id'] . ':' . $context : $campaign['id'] )
		) {
			return false;
		}
		return true;
	}

	/**
	 * Filter running campaigns array based on filter campaign function.
	 *
	 * @param array  $campaigns Campaigns.
	 * @param string $context Optional render context for duplicate protection.
	 * @return array
	 */
	public function filter_running_campaigns( $campaigns, $context = '' ) {
		return array_filter(
			$campaigns,
			function ( $campaign ) use ( $context ) {
				// A local placement must not consume the separately configured Entire Site placement.
				return $this->filter_campaign( $campaign, $context );
			}
		);
	}

	/**
	 * Run campaign on before add to cart button.
	 *
	 * @return void
	 */
	public function before_add_to_cart_button() {
		$this->fetch_and_run_campaigns( get_the_ID(), 'product_page', 'inpage', __FUNCTION__ );
	}





	/**
	 * Run campaign on before add to cart quantity.
	 *
	 * @return void
	 */
	public function before_add_to_cart_quantity() {
		$this->fetch_and_run_campaigns( get_the_ID(), 'product_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on below the product title.
	 *
	 * @return void
	 */
	public function rvex_below_the_product_title() {
		$this->fetch_and_run_campaigns( get_the_ID(), 'product_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on below the product price.
	 *
	 * @return void
	 */
	public function rvex_below_the_product_price() {
		$this->fetch_and_run_campaigns( get_the_ID(), 'product_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on before add to cart form.
	 *
	 * @return void
	 */
	public function before_add_to_cart_form() {
		$this->fetch_and_run_campaigns( get_the_ID(), 'product_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on after add to cart form.
	 *
	 * @return void
	 */
	public function after_add_to_cart_form() {
		$this->fetch_and_run_campaigns( get_the_ID(), 'product_page', 'inpage', __FUNCTION__ );
	}
	/**
	 * Run campaign on after shop loop item title.
	 *
	 * @return void
	 */
	public function after_shop_loop_item_title() {
		$this->fetch_and_run_campaigns( get_the_ID(), 'shop_page', 'inpage', __FUNCTION__ );
	}
	/**
	 * Run campaign on before shop loop item title.
	 *
	 * @return void
	 */
	public function shop_loop_item_title() {
		$this->fetch_and_run_campaigns( get_the_ID(), 'shop_page', 'inpage', __FUNCTION__ );
	}
	/**
	 * Run campaign on Cart Item Name
	 *
	 * @param array $cart_item Cart Item.
	 * @return void
	 */
	public function cart_item_name( $cart_item ) {
		// usually during cart
		// necessary for using inside stock scarcity and countdown timer: render views function.
		$this->fetch_and_run_campaigns( $cart_item['product_id'], 'cart_page', 'inpage', __FUNCTION__ );
	}
	/**
	 * Legacy cart item campaigns as HTML, for the block cart (no PHP item hooks there).
	 *
	 * @param array $cart_item Cart Item.
	 * @return string
	 */
	public function get_cart_block_item_html( $cart_item ) {
		if ( empty( $cart_item['product_id'] ) ) {
			return '';
		}

		$revenue_campaign_buffer_level = ob_get_level();
		ob_start();
		try {
			$this->cart_item_name( $cart_item );
			$this->fetch_and_run_campaigns( $cart_item['product_id'], 'cart_page', 'inpage', 'cart_item_price' );
			if ( ob_get_level() <= $revenue_campaign_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			return (string) ob_get_clean();
		} finally {
			while ( ob_get_level() > $revenue_campaign_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				ob_end_clean();
			}
		}
	}

	/**
	 * Run campaign on Cart Item Name
	 *
	 * @param string $price Price.
	 * @param array  $cart_item Cart Item.
	 * @return void
	 */
	public function rvex_add_text_after_cart_item_price( $price, $cart_item ) {
		$revenue_campaign_buffer_level = ob_get_level();
		ob_start();
		try {
			$this->fetch_and_run_campaigns( $cart_item['product_id'], 'cart_page', 'inpage', 'cart_item_price' );

			if ( ob_get_level() <= $revenue_campaign_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			$cart_item_content = ob_get_clean();
		} finally {
			while ( ob_get_level() > $revenue_campaign_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				ob_end_clean();
			}
		}
		return $price . $cart_item_content;
	}



	/**
	 * Run campaign on after single product summary
	 *
	 * @return void
	 */
	public function after_single_product_summary() {
		$this->fetch_and_run_campaigns( get_the_ID(), 'product_page', 'inpage', __FUNCTION__ );
	}


	/**
	 * Run campaign on after single product
	 *
	 * @return void
	 */
	public function after_single_product() {
		$this->fetch_and_run_campaigns( get_the_ID(), 'product_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on before single product
	 *
	 * @return void
	 */
	public function before_single_product() {
		$this->fetch_and_run_campaigns( get_the_ID(), 'product_page', 'inpage', __FUNCTION__ );
	}



	/**
	 * Run campaign on before cart table
	 *
	 * @return void
	 */
	public function before_cart_table() {
		$this->run_campaigns_for_cart_items( 'cart_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on before cart
	 *
	 * @return void
	 */
	public function before_cart() {
		$this->run_campaigns_for_cart_items( 'cart_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on after cart table
	 *
	 * @return void
	 */
	public function after_cart_table() {
		$this->run_campaigns_for_cart_items( 'cart_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on after cart
	 *
	 * @return void
	 */
	public function after_cart() {
		$this->run_campaigns_for_cart_items( 'cart_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on before cart totals
	 *
	 * @return void
	 */
	public function before_cart_totals() {
		$this->run_campaigns_for_cart_items( 'cart_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on after cart totals
	 *
	 * @return void
	 */
	public function after_cart_totals() {
		$this->run_campaigns_for_cart_items( 'cart_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on after proceed to checkout
	 *
	 * @return void
	 */
	public function proceed_to_checkout() {
		$this->run_campaigns_for_cart_items( 'cart_page', 'inpage', __FUNCTION__ );
	}

	// Checkout.
	/**
	 * Run campaign on before checkout form
	 *
	 * @return void
	 */
	public function before_checkout_form() {
		$this->run_campaigns_for_cart_items( 'checkout_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on before checkout billing form
	 *
	 * @return void
	 */
	public function before_checkout_billing_form() {
		$this->run_campaigns_for_cart_items( 'checkout_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on review order before submit
	 *
	 * @return void
	 */
	public function review_order_before_submit() {
		$this->run_campaigns_for_cart_items( 'checkout_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on after checkout billing form
	 *
	 * @return void
	 */
	public function after_checkout_billing_form() {
		$this->run_campaigns_for_cart_items( 'checkout_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on checkout after order review
	 *
	 * @return void
	 */
	public function checkout_after_order_review() {
		$this->run_campaigns_for_cart_items( 'checkout_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on checkout before order review
	 *
	 * @return void
	 */
	public function checkout_before_order_review() {
		$this->run_campaigns_for_cart_items( 'checkout_page', 'inpage', __FUNCTION__ );
	}





	/**
	 * Run campaign on review order before payment
	 *
	 * @return void
	 */
	public function review_order_before_payment() {
		$this->run_campaigns_for_cart_items( 'checkout_page', 'inpage', __FUNCTION__ );
	}
	/**
	 * Run campaign on review order before shipping.
	 *
	 * @return void
	 */
	public function review_order_before_shipping() {
		$this->run_campaigns_for_cart_items( 'checkout_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on review order after shipping.
	 *
	 * @return void
	 */
	public function review_order_after_shipping() {
		$this->run_campaigns_for_cart_items( 'checkout_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on review order after payment
	 *
	 * @return void
	 */
	public function review_order_after_payment() {
		$this->run_campaigns_for_cart_items( 'checkout_page', 'inpage', __FUNCTION__ );
	}

	/**
	 * Run campaign on after checkout form
	 *
	 * @return void
	 */
	public function after_checkout_form() {
		$this->run_campaigns_for_cart_items( 'checkout_page', 'inpage', __FUNCTION__ );
	}

	// Thankyou page.
	/**
	 * Run campaign on before thankyou
	 *
	 * @param int $order_id Order Id.
	 * @return void
	 */
	public function before_thankyou( $order_id ) {
		$_order = wc_get_order( $order_id );

		$this->run_campaigns_for_order_items( $_order, __FUNCTION__, true );
	}

	/**
	 * Run campaign on thankyou page after thankyou hook
	 *
	 * @param string|int $order_id Order ID.
	 * @return void
	 */
	public function thankyou( $order_id ) {
		$_order = wc_get_order( $order_id );

		$this->run_campaigns_for_order_items( $_order, __FUNCTION__ );
	}


	/**
	 * Handle Free Shipping
	 *
	 * @param Object $package_rates Shipping Package Rate.
	 * @param array  $package Package Data.
	 * @return mixed
	 */
	public function handle_free_shipping( $package_rates, $package ) {

		$is_free_shipping = true;
		foreach ( WC()->cart->get_cart() as $cart_item ) {
			if ( ! ( isset( $cart_item['rev_is_free_shipping'] ) && 'yes' === $cart_item['rev_is_free_shipping'] ) ) {
				$is_free_shipping = false;
				break;
			}

			if ( isset( $cart_item['revx_campaign_type'] ) && 'buy_x_get_y' === $cart_item['revx_campaign_type'] ) {
				if ( ! Revenue_Buy_X_Get_Y::instance()->is_eligible_for_discount( $cart_item ) ) {
					$is_free_shipping = false;
					break;
				}
			}
		}

		// Check if the campaign products remove from the cart and still free shipping is applied.

		foreach ( WC()->cart->get_cart() as  $cart_item ) {

			$campaign_id = $cart_item['revx_campaign_id'] ?? 0;
			$product_id  = $cart_item['variation_id'] ? $cart_item['variation_id'] : $cart_item['product_id'];

			if ( ! $campaign_id ) {
				continue;
			}

			$campaign_data = revenue()->get_campaign_data( $campaign_id );
			$offers        = $campaign_data['offers'] ?? array();
			$offer_product = array();
			if ( is_array( $offers ) ) {
				foreach ( $offers as $offer ) {
					if ( isset( $offer['products'] ) && is_array( $offer['products'] ) ) {
						$offer_product = array_merge( $offer_product, $offer['products'] );
					}
				}
				$offer_product = array_unique( array_map( 'intval', $offer_product ) );
			}

			if ( ! in_array( (int) $product_id, $offer_product, true ) ) {
				$is_free_shipping = false;
				break;
			}
		}

		$is_free_shipping = apply_filters( 'revenue_free_shipping', $is_free_shipping );

		if ( $is_free_shipping ) {
			$free_shipping        = new WC_Shipping_Free_Shipping( 'revenue_free_shipping' );
			$free_shipping->title = apply_filters( 'revenue_free_shipping_title', __( 'WowRevenue Free Shipping', 'revenue' ) ); // Add Global Settings.
			$free_shipping->calculate_shipping( $package );
			return $free_shipping->rates;
		}

		return $package_rates;
	}



	/**
	 * WooCommerce check cart items
	 *
	 * @return void
	 */
	public function woocommerce_check_cart_items() {
		$cart_hash = isset( $_COOKIE['woocommerce_cart_hash'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['woocommerce_cart_hash'] ) ) : '';
		$revx_hash = isset( $_COOKIE['revenue_cart_checked_hash'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['revenue_cart_checked_hash'] ) ) : '';

		if ( $cart_hash !== $revx_hash ) {
			// Not Checked.
			$cart = WC()->cart;

			do_action( 'revenue_check_cart_items', $cart );

			if ( ! headers_sent() ) {
				setcookie( 'revenue_cart_checked_hash', $cart_hash, time() + ( 86400 * 30 ), '/' );
			}
		}
	}

	/**
	 * After Add to cart from revenue campaign
	 *
	 * @since 1.0.0
	 *
	 * @param string     $key Cart item hash.
	 * @param int|string $product_id Product Id.
	 * @param int|string $campaign_id Campaign id.
	 * @return void
	 */
	public function after_add_to_cart( $key, $product_id, $campaign_id ) {
		$cart_data = WC()->session->get( 'revenue_cart_data' );
		if ( ! is_array( $cart_data ) ) {
			$cart_data = array();
		}
		if ( ! isset( $cart_data[ $campaign_id ][ $product_id ] ) ) {
			$cart_data[ $campaign_id ][ $product_id ] = $key;
			WC()->session->set( 'revenue_cart_data', $cart_data );
		}
	}

	/**
	 * Actions After remove cart item
	 *
	 * @param string  $key Cart Item Hash Key.
	 * @param WC_Cart $cart Cart.
	 * @return void
	 */
	public function after_remove_cart_item( $key, $cart ) {
		$cart_item = $cart->removed_cart_contents[ $key ];
		if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$campaign_id   = $cart_item['revx_campaign_id'];
			$campaign_type = $cart_item['revx_campaign_type'];
			$item          = WC()->cart->get_cart()[ $key ];
			$cart_data     = WC()->session->get( 'revenue_cart_data' );
			if ( ! is_array( $cart_data ) ) {
				$cart_data = array();
			}
			if ( isset( $cart_data[ $item['revx_campaign_id'] ][ $item['product_id'] ] ) ) {
				unset( $cart_data[ $item['revx_campaign_id'] ][ $item['product_id'] ] );
				if ( empty( $cart_data[ $item['revx_campaign_id'] ] ) ) {
					unset( $cart_data[ $item['revx_campaign_id'] ] );
				}
				WC()->session->set( 'revenue_cart_data', $cart_data );
			}

			// Each campaign type updates its own cart price on this hook.
			do_action( "revenue_legacy_campaign_{$campaign_type}_remove_cart_item", $key, $cart_item, $campaign_id );
		}
	}

	/**
	 * After cart item restored
	 *
	 * @param string  $key Restored item cart hash key.
	 * @param WC_Cart $cart Cart.
	 * @return void
	 */
	public function after_cart_item_restored( $key, $cart ) {
		// WC unsets removed_cart_contents before firing woocommerce_cart_item_restored.
		$cart_item = $cart->cart_contents[ $key ] ?? null;

		if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$campaign_id   = $cart_item['revx_campaign_id'];
			$campaign_type = $cart_item['revx_campaign_type'];

			$cart_data = WC()->session->get( 'revenue_cart_data' );
			if ( ! is_array( $cart_data ) ) {
				$cart_data = array();
			}
			if ( ! isset( $cart_data[ $campaign_id ][ $cart_item['product_id'] ] ) ) {
				$cart_data[ $campaign_id ][ $cart_item['product_id'] ] = $key;
				WC()->session->set( 'revenue_cart_data', $cart_data );
			}

			// Each campaign type updates its own cart price on this hook.
			do_action( "revenue_legacy_campaign_{$campaign_type}_restore_cart_item", $key, $cart_item, $campaign_id );
		}
	}

	/**
	 * Set Revenue cart data Null after cart empty
	 *
	 * @return void
	 */
	public function after_cart_emptied() {
		WC()->session->set( 'revenue_cart_data', null );
	}



	/**
	 * WooCommerce After Add to cart an item.
	 *
	 * @since 1.0.0
	 *
	 * @param string     $cart_item_key Cart Item Key.
	 * @param int|string $product_id Product Id.
	 * @param int        $quantity Added Quantity.
	 * @param int        $variation_id Variation Id.
	 * @param array      $variation Variation Data.
	 * @param array      $cart_item_data Cart Item Data.
	 * @return void
	 */
	public function woocommerce_after_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data ) {

		if ( ! did_action( 'woocommerce_cart_loaded_from_session' ) ) {
			return;
		}

		if ( isset( $cart_item_data['revx_campaign_id'], $cart_item_data['revx_campaign_type'] ) ) {
			$campaign_type = $cart_item_data['revx_campaign_type'];
			// Each campaign type updates its own cart price on this hook.
			do_action( "revenue_legacy_campaign_{$campaign_type}_added_to_cart", $cart_item_key, $cart_item_data, $product_id, $quantity );
		}
	}

	/**
	 * WooCommerce Before Calculate Total
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Cart $cart Cart.
	 * @return void
	 */
	public function woocommerce_before_calculate_totals( $cart ) {
		wp_cache_delete( 'revx_cart_product_ids' );
		$has_revenue_price = false;
		foreach ( $cart->get_cart() as $cart_item ) {
			$is_from_revenue = false;

			// A removal hook can recalculate totals while a bundle child is
			// temporarily present without its product object.
			if ( ! isset( $cart_item['data'] ) || ! $cart_item['data'] instanceof \WC_Product ) {
				continue;
			}

			if ( $cart_item['data']->is_type( 'etn' ) ) {
				continue;
			}

			// Revenue Cart Item : Added through revenue.
			if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
				$campaign_type = $cart_item['revx_campaign_type'];
				$campaign_id   = $cart_item['revx_campaign_id'];

				// Skip native V3 campaign items
				if ( ! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ) {
					continue;
				}

				// Each campaign type updates its own cart price on this hook.
				do_action( "revenue_legacy_campaign_{$campaign_type}_before_calculate_cart_totals", $cart_item, $campaign_id, $cart );

				$has_revenue_price = true;

				$pid = isset( $cart_item['variation_id'] ) && $cart_item['variation_id'] ? $cart_item['variation_id'] : $cart_item['product_id'];

				$this->revenue_price[ $pid ] = $cart_item['data']->get_price();

			}
		}
	}

	/**
	 * Adds price filter hooks for WooCommerce products and variations.
	 *
	 * @since 1.0.0
	 * @access public
	 *
	 * @return void
	 */
	public function add_price_filter() {
		add_filter( 'woocommerce_product_get_price', array( $this, 'set_product_price' ), 10, 2 );
		add_filter( 'woocommerce_product_variation_get_price', array( $this, 'set_product_price' ), 10, 2 );
	}

	/**
	 * Removes previously added price filter hooks.
	 *
	 * @since 1.0.0
	 * @access public
	 *
	 * @return void
	 */
	public function remove_price_filter() {
		remove_filter( 'woocommerce_product_get_price', array( $this, 'set_product_price' ), 10, 2 );
		remove_filter( 'woocommerce_product_variation_get_price', array( $this, 'set_product_price' ), 10, 2 );
	}

	/**
	 * Sets the product price based on stored revenue prices.
	 *
	 * @since 1.0.0
	 * @access public
	 *
	 * @param float           $price   The original product price.
	 * @param WC_Product|null $product The product object.
	 *
	 * @return float The modified or original price.
	 */
	public function set_product_price( $price, $product ) {
		if ( isset( $this->revenue_price[ $product->get_id() ] ) ) {
			$price = $this->revenue_price[ $product->get_id() ];
		}

		return $price;
	}
	/**
	 * WooCommerce Before Calculate Total
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Cart $cart Cart.
	 * @return void
	 */
	public function woocommerce_cart_calculate_fees( $cart ) {
		if ( is_admin() ) {
			return;
		}

		foreach ( $cart->get_cart() as $cart_item ) {
			// Revenue Cart Item : Added through revenue.
			if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
				$campaign_type = $cart_item['revx_campaign_type'];
				$campaign_id   = $cart_item['revx_campaign_id'];

				// Each campaign type updates its own cart price on this hook.
				do_action( "revenue_legacy_campaign_{$campaign_type}_cart_calculate_fees", $cart_item, $campaign_id, $cart );
			}
		}
	}


	/**
	 * WooCommerce Cart Item Remove Link
	 *
	 * @since 1.0.0
	 *
	 * @param string $link Remove Link.
	 * @param string $cart_item_key Cart Hash Key.
	 * @return string
	 */
	public function woocommerce_cart_item_remove_link( $link, $cart_item_key ) {
		$cart_item = WC()->cart->cart_contents[ $cart_item_key ] ?? null;
		if ( $cart_item && isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$campaign_id   = $cart_item['revx_campaign_id'];
			$campaign_type = $cart_item['revx_campaign_type'];

			if ( \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ) {
				$link = apply_filters( "revenue_legacy_campaign_{$campaign_type}_cart_item_remove_link", $link, $cart_item, $campaign_id );
			}
		}

		return $link;
	}


	/**
	 * WooCommerce Cart Item Quantity
	 *
	 * @since 1.0.0
	 *
	 * @param string $quantity Item Quantity.
	 * @param string $cart_item_key Cart Hash Key.
	 * @return string
	 */
	public function woocommerce_cart_item_quantity( $quantity, $cart_item_key ) {
		$cart_item = WC()->cart->cart_contents[ $cart_item_key ] ?? null;
		if ( $cart_item && isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$campaign_id   = $cart_item['revx_campaign_id'];
			$campaign_type = $cart_item['revx_campaign_type'];

			if ( \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ) {
				$quantity = apply_filters( "revenue_legacy_campaign_{$campaign_type}_cart_item_quantity", $quantity, $cart_item, $campaign_id );
			}
		}
		return $quantity;
	}

	/**
	 * Add Custom class name on cart item based on campaign type
	 *
	 * @since 1.0.0
	 *
	 * @param string $classname Class Name.
	 * @param array  $cart_item Cart Item.
	 * @return string
	 */
	public function woocommerce_cart_item_class( $classname, $cart_item ) {

		if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$campaign_id   = $cart_item['revx_campaign_id'];
			$campaign_type = $cart_item['revx_campaign_type'];

			if ( \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ) {
				$classname = apply_filters( "revenue_legacy_campaign_{$campaign_type}_cart_item_class", $classname, $cart_item, $campaign_id );
			}
		}
		return $classname;
	}

	/**
	 * Change Cart Item Subtotal based on campaign
	 *
	 * @param string $subtotal Item Subtotal.
	 * @param array  $cart_item Cart Item.
	 * @return string|float
	 */
	public function woocommerce_cart_item_subtotal( $subtotal, $cart_item ) {

		if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$campaign_id   = $cart_item['revx_campaign_id'];
			$campaign_type = $cart_item['revx_campaign_type'];

			if ( \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ) {
				$subtotal = apply_filters( "revenue_legacy_campaign_{$campaign_type}_cart_item_subtotal", $subtotal, $cart_item, $campaign_id );
			}
		}
		return $subtotal;
	}

	/**
	 * Change Cart Item Name based on campaign
	 *
	 * @param string $item_name Item Name.
	 * @param array  $cart_item Cart Item.
	 * @return string|float
	 */
	public function woocommerce_cart_item_name( $item_name, $cart_item ) {

		if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$campaign_id   = $cart_item['revx_campaign_id'];
			$campaign_type = $cart_item['revx_campaign_type'];

			if ( \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ) {
				$item_name = apply_filters( "revenue_legacy_campaign_{$campaign_type}_cart_item_name", $item_name, $cart_item, $campaign_id );
			}
		}
		return $item_name;
	}

	/**
	 * Change Minimum Product quantity on Cart Block based on campaign
	 *
	 * @param string     $value Minimum Quantity Value.
	 * @param WC_Product $product Product Object.
	 * @param array      $cart_item Cart Item.
	 * @return string|float
	 */
	public function woocommerce_store_api_product_quantity_minimum( $value, $product, $cart_item ) {

		if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$campaign_id   = $cart_item['revx_campaign_id'];
			$campaign_type = $cart_item['revx_campaign_type'];

			if ( \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ) {
				$value = apply_filters( "revenue_legacy_campaign_{$campaign_type}_store_api_product_quantity_minimum", $value, $cart_item, $campaign_id );
			}
		}
		return $value;
	}
	/**
	 * Change maximum Product quantity on Cart Block based on campaign
	 *
	 * @param string     $value Maximum Quantity Value.
	 * @param WC_Product $product Product Object.
	 * @param array      $cart_item Cart Item.
	 * @return string|float
	 */
	public function woocommerce_store_api_product_quantity_maximum( $value, $product, $cart_item ) {

		if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$campaign_id   = $cart_item['revx_campaign_id'];
			$campaign_type = $cart_item['revx_campaign_type'];

			if ( \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ) {
				$value = apply_filters( "revenue_legacy_campaign_{$campaign_type}_store_api_product_quantity_maximum", $value, $cart_item, $campaign_id );
			}
		}
		return $value;
	}



	/**
	 * Change Cart Item Price based on campaign
	 *
	 * @since 1.0.0
	 *
	 * @param string $price Item Price.
	 * @param array  $cart_item Cart Item.
	 * @return string|float
	 */
	public function woocommerce_cart_item_price( $price, $cart_item ) {

		if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$campaign_id   = $cart_item['revx_campaign_id'];
			$campaign_type = $cart_item['revx_campaign_type'];

			if ( \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ) {
				$price = apply_filters( "revenue_legacy_campaign_{$campaign_type}_cart_item_price", $price, $cart_item, $campaign_id );
			}
		}
		return $price;
	}

	/**
	 * Get Cart item Data
	 *
	 * @since 1.0.0
	 *
	 * @param array $data Item Data.
	 * @param array $cart_item Cart Item.
	 * @return array
	 */
	public function woocommerce_get_item_data( $data, $cart_item ) {
		if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$campaign_id   = $cart_item['revx_campaign_id'];
			$campaign_type = $cart_item['revx_campaign_type'];

			$data = apply_filters( "revenue_legacy_campaign_{$campaign_type}_cart_item_data", $data, $cart_item, $campaign_id );
		}
		return $data;
	}


	/**
	 * WooCommerce create order line item
	 *
	 * @param object   $item Item Data.
	 * @param string   $cart_item_key Cart Item Key.
	 * @param array    $cart_item Cart Item.
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public function woocommerce_checkout_create_order_line_item( $item, $cart_item_key, $cart_item, $order ) {

		// Item order through revenue.
		if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$campaign_id   = $cart_item['revx_campaign_id'];
			$campaign_type = $cart_item['revx_campaign_type'];

			$item->add_meta_data( '_revx_campaign_id', $campaign_id, true );
			$item->add_meta_data( '_revx_campaign_type', $campaign_type, true );
			// Each campaign type adds its own line item meta on this hook.
			do_action( "revenue_legacy_campaign_{$campaign_type}_create_order_line_item", $item, $cart_item_key, $cart_item, $campaign_id, $order );
		}
	}


	/**
	 * Add Hidden Order Item Meta
	 *
	 * @param array $hidden_meta Hidden Meta.
	 * @return array
	 */
	public function woocommerce_hidden_order_itemmeta( $hidden_meta ) {
		$hidden_meta[] = '_revx_campaign_id';
		$hidden_meta[] = '_revx_campaign_type';

		$hidden_meta = apply_filters( 'revenue_hidden_order_item_meta', $hidden_meta );

		return $hidden_meta;
	}


	/**
	 * Perform action after create order on WooCommerce
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public function woocommerce_checkout_create_order( $order ) {
		$order = wc_get_order( $order );

		if ( ! $order ) {
			return;
		}

		// Get all items from the order.
		$items = $order->get_items();

		$data = array();

		// Loop through each item in the order.
		foreach ( $items as $item ) {
			// Get the campaign ID from the item's meta data.
			$campaign_id = $item->get_meta( '_revx_campaign_id' );

			if ( $campaign_id ) {
				// Get the product associated with the item.
				$order->update_meta_data( '_revx_campaign_id', $campaign_id );
				$product = $item->get_product();
				// Add the product ID and campaign ID to the data array.
				$data[] = array(
					'item_id'     => $product->get_id(),
					'campaign_id' => $campaign_id,
				);
			}
		}

		// If data array is not empty, trigger the custom action.
		if ( ! empty( $data ) ) {
			$order->save();
			do_action( 'revenue_campaign_order_created', $data, $order );
		}
	}

	/**
	 * Get appropriate product id for the current page.
	 *
	 * @return false|int Product ID, or false if none found.
	 */
	private function get_product_id_for_context() {
		global $post;

		$product_id = false;

		if ( isset( $post->post_type ) && 'product' === $post->post_type ) {
			// Single product page.
			$product_id = $post->ID;

		} elseif ( is_shop() || is_product_category() || is_product_tag() ) {
			// Shop / Product Archive page.
			$products = wc_get_products(
				array(
					'limit'   => 1, // Only the first product.
					'orderby' => 'date',
					'order'   => 'ASC',
				)
			);
			if ( ! empty( $products ) ) {
				$product_id = $products[0]->get_id();
			}
		} elseif ( is_order_received_page() ) {
			$order_id = \Revenue\Includes\Services\Order_Access::get_thankyou_order_id( true );
			if ( $order_id ) {
				$order = \Revenue\Includes\Services\Order_Access::get_authorized_order( $order_id );
				if ( $order ) {
					$items = $order->get_items();
					if ( ! empty( $items ) ) {
						$first_item = reset( $items );
						$product_id = $first_item->get_product_id();
					}
				}
			}
		} elseif ( is_cart() || is_checkout() ) {
			// Cart or Checkout page.
			$cart_items = WC()->cart->get_cart();
			if ( ! empty( $cart_items ) ) {
				$first_item = reset( $cart_items );
				$product_id = $first_item['product_id'];
			}
		}

		// Now $product_id has the appropriate product ID.
		return $product_id;
	}

	/**
	 * Render campaign view shortcode
	 *
	 * @param array $atts Attributes.
	 * @return mixed
	 */
	public function render_campaign_view_shortcode( $atts ) {
		if ( ! isset( $atts['id'] ) ) {
			return false;
		}

		$id = (int) $atts['id'];

		if ( $this->is_campaign_running( $id ) ) {
			return;
		}

		$campaign = revenue()->get_campaign_data( $id );

		if ( ! $this->is_campaign_valid( $campaign ) ) {
			return;
		}

		$class = false;

		switch ( $campaign['campaign_type'] ) {
			case 'normal_discount':
				$class = Revenue_Normal_Discount::instance();
				break;
			case 'bundle_discount':
				$class = Revenue_Bundle_Discount::instance();
				break;
			case 'volume_discount':
				$class = Revenue_Volume_Discount::instance();
				break;
			case 'buy_x_get_y':
				$class = Revenue_Buy_X_Get_Y::instance();
				break;
			case 'free_shipping_bar':
				$class = Revenue_Free_Shipping_Bar::instance();
				break;
			case 'countdown_timer':
				$class = Revenue_Countdown_Timer::instance();
				break;
			case 'stock_scarcity':
				$class = Revenue_Stock_Scarcity::instance();
				break;
			default:
				$class = false;
				break;
		}

		$product_id = $this->get_product_id_for_context();

		Revenue_Product_Context::set_product_context( $product_id );

		$class = apply_filters( 'revenue_campaign_instance', $class, $campaign['campaign_type'] );

		// Nothing can render this type here, so the shortcode outputs nothing at all.
		if ( ! $class ) {
			Revenue_Product_Context::clear_product_context();
			return '';
		}

		do_action( 'revenue_campaign_before_render_shortcode', $campaign );
		// Custom legacy shortcode handlers have their own filtered HTML buffers.
		$this->add_campaign_css( $id );
		$revenue_campaign_buffer_level = ob_get_level();
		ob_start();
		try {
			switch ( $campaign['campaign_type'] ) {
				case 'free_shipping_bar':
				case 'stock_scarcity':
					$class->render_shortcode( $campaign );
					break;

				default:
					$this->render_shortcode( $campaign );
					break;
			}
			do_action( 'revenue_campaign_after_render_shortcode', $campaign );

			Revenue_Product_Context::clear_product_context();

			// shortcode expects raw html.
			if ( ob_get_level() <= $revenue_campaign_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			return ob_get_clean();
		} finally {
			while ( ob_get_level() > $revenue_campaign_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				ob_end_clean();
			}
		}
	}


	/**
	 * Renders and outputs a shortcode view for a single campaign.
	 *
	 * @param array $campaign The campaign data to be rendered.
	 * @param array $data Data.
	 *
	 * @return void
	 */
	public function render_shortcode( $campaign, $data = array() ) {
		if ( ! is_array( $campaign ) ) {
			return;
		}

		revenue()->update_campaign_impression( $campaign['id'] );

		$this->run_shortcode(
			$campaign,
			array(
				'display_type' => 'inpage',
				'position'     => '',
				'placement'    => $this->get_current_placement_key(),
			),
			true,
		);
	}

	/**
	 * Run shortcode
	 *
	 * @param array $campaign Campaign.
	 * @param array $data Data.
	 * @param bool  $should_echo Should echo.
	 *
	 * @return mixed
	 */
	public function run_shortcode( $campaign, $data = array(), $should_echo = false ) {
		$display_type = $data['display_type'];
		$which_page   = $data['placement'];
		$campaign_id  = $campaign['id'];

		wp_enqueue_style( 'revenue-campaign' );
		wp_enqueue_style( 'revenue-campaign-buyx_gety' );
		wp_enqueue_style( 'revenue-campaign-volume' );
		do_action( 'revenue_enqueue_campaign_assets', $campaign['campaign_type'] );
		wp_enqueue_style( 'revenue-utility' );
		wp_enqueue_style( 'revenue-responsive' );
		wp_enqueue_script( 'revenue-campaign' );
		wp_enqueue_script( 'revenue-slider' );
		wp_enqueue_script( 'revenue-add-to-cart' );
		wp_enqueue_script( 'revenue-variation-product-selection' );
		wp_enqueue_script( 'revenue-checkbox-handler' );
		wp_enqueue_script( 'revenue-campaign-total' );
		wp_enqueue_script( 'revenue-countdown' );
		wp_enqueue_script( 'revenue-animated-add-to-cart' );
		wp_enqueue_style( 'revenue-animated-add-to-cart' );
		wp_enqueue_script( 'revenue-campaign-countdown' );
		wp_enqueue_style( 'revenue-campaign-countdown' );

		$campaign_view = $campaign['placement_settings'][ $which_page ]['builder_view'] ?? 'list';
		$is_grid       = 'grid' === $campaign_view;

		$is_divider     = Revenue_Template_Utils::uses_item_divider( $campaign['campaign_type'] );
		$is_buy_x_get_y = in_array( $campaign['campaign_type'], array( 'buy_x_get_y' ), true );

		$this->campaign_additional_data[ $campaign['id'] ]['revenue_campaign_type']              = $campaign['campaign_type'];
		$this->campaign_additional_data[ $campaign['id'] ]['revenue_campaign_view']              = $campaign_view;
		$this->campaign_additional_data[ $campaign['id'] ]['offered_product_click_action']       = $campaign['offered_product_click_action'];
		$this->campaign_additional_data[ $campaign['id'] ]['offered_product_on_cart_action']     = $campaign['offered_product_on_cart_action'];
		$this->campaign_additional_data[ $campaign['id'] ]['animated_add_to_cart_enabled']       = $campaign['animated_add_to_cart_enabled'];
		$this->campaign_additional_data[ $campaign['id'] ]['add_to_cart_animation_trigger_type'] = $campaign['add_to_cart_animation_trigger_type'];
		$this->campaign_additional_data[ $campaign['id'] ]['add_to_cart_animation_type']         = $campaign['add_to_cart_animation_type'];
		$this->campaign_additional_data[ $campaign['id'] ]['add_to_cart_animation_start_delay']  = $campaign['add_to_cart_animation_start_delay'];
		$this->campaign_additional_data[ $campaign['id'] ]['free_shipping_enabled']              = $campaign['free_shipping_enabled'];
		$this->campaign_additional_data[ $campaign['id'] ]['is_campaign_divider']                = $is_divider;
		if ( $is_divider ) {
			$this->campaign_additional_data[ $campaign['id'] ]['revenue_divider_size'] = $campaign['builder']['sliderParent']['dividerSize'][ $display_type ] ?? null;
		}
		if ( $is_buy_x_get_y ) {
			if ( $is_grid ) {
				$this->campaign_additional_data[ $campaign['id'] ]['revenue_separator_width']  = $campaign['builder']['sliderParent']['separatorWidth'][ $display_type ] ?? null;
				$this->campaign_additional_data[ $campaign['id'] ]['revenue_separator_height'] = null;
			} else {
				$this->campaign_additional_data[ $campaign['id'] ]['revenue_separator_width']  = null;
				$this->campaign_additional_data[ $campaign['id'] ]['revenue_separator_height'] = $campaign['builder']['productsContainerWrapper']['separatorHeight'][ $display_type ] ?? null;
			}
		}
		$this->campaign_additional_data[ $campaign['id'] ]['revenue_slider_gap'] =
			isset(
				$campaign['builder']['sliderParent']['gap'][ $display_type ]
			)
				? $campaign['builder']['sliderParent']['gap'][ $display_type ]
				: '';
		if ( isset( $campaign['countdown_timer_enabled'] ) && 'yes' === $campaign['countdown_timer_enabled'] ) {

			$countdown_data = array();

			$end_date = revenue()->get_campaign_meta( $campaign['id'], 'countdown_end_date', true );
			$end_time = revenue()->get_campaign_meta( $campaign['id'], 'countdown_end_time', true );

			$end_date_time = $end_date . ' ' . $end_time;

			$have_start_date_time = ( 'schedule_to_later' === revenue()->get_campaign_meta( $campaign['id'], 'countdown_start_time_status', true ) );

			$start_date_time = '';
			if ( $have_start_date_time ) {
				$start_date = revenue()->get_campaign_meta( $campaign['id'], 'countdown_start_date', true );
				$start_time = revenue()->get_campaign_meta( $campaign['id'], 'countdown_start_time', true );

				$start_date_time = $start_date . ' ' . $start_time;
			}

			// If start_date_time is empty, set it to current date and time.
			if ( empty( $start_date_time ) ) {
				$start_date_time = current_time( 'mysql' );
			}

			$current_date_time = new DateTime( current_time( 'mysql' ) );

			$end_date_time_obj = new DateTime( $end_date_time );
			if ( $end_date_time_obj >= $current_date_time ) {
				$countdown_data = array(
					'end_time'   => $end_date_time,
					'start_time' => $start_date_time,
				);
			}

			$this->campaign_additional_data[ $campaign['id'] ]['countdown_data'] = $countdown_data;
		}

		$campaign['placement_settings'] = revenue()->resolve_placement_settings( $campaign );

		$placement_settings = isset( $campaign['placement_settings'][ $which_page ] ) ? $campaign['placement_settings'][ $which_page ] : '';

		if ( is_array( $placement_settings ) && isset( $placement_settings['display_style'] ) && 'popup' === $placement_settings['display_style'] ) {
			$this->campaign_additional_data[ $campaign['id'] ]['campaign_popup_animation']       = $placement_settings['popup_animation'] ?? '';
			$this->campaign_additional_data[ $campaign['id'] ]['campaign_popup_animation_delay'] = $placement_settings['popup_animation_delay'] ?? '';
		}

		if ( isset( $campaign['animated_add_to_cart_enabled'] ) && 'yes' === $campaign['animated_add_to_cart_enabled'] ) {

			$trigger_when    = revenue()->get_campaign_meta( $campaign['id'], 'add_to_cart_animation_trigger_type', true );
			$animation_type  = revenue()->get_campaign_meta( $campaign['id'], 'add_to_cart_animation_type', true );
			$animation_delay = 0;

			if ( 'loop' === $trigger_when && empty( $loop_animation ) ) {
				$animation_delay = revenue()->get_campaign_meta( $campaign['id'], 'add_to_cart_animation_start_delay', true ) ?? 0;
				$loop_animation  = array(
					'type'  => $animation_type,
					'delay' => $animation_delay,
				);
			} elseif ( 'on_hover' === $trigger_when && empty( $hover_animation ) ) {
				$hover_animation = $animation_type;
			}
			$this->animated_button_data[ $campaign['id'] ] = array(
				'loop_animation'  => $animation_type,
				'delay'           => $animation_delay,
				'hover_animation' => $animation_type,
			);
		}

		$this->localize_script();

		// Replace underscores with hyphens in the campaign type.
		$campaign_type = isset( $campaign['campaign_type'] ) ? str_replace( '_', '-', $campaign['campaign_type'] ) : 'normal-discount';

		$file_path = false;
		if ( isset( $campaign['campaign_display_style'] ) ) {
			$file_path = revenue()->get_campaign_path( $campaign, 'inpage', $campaign_type );
		}

		$file_path = apply_filters( 'revenue_campaign_shortcode_file_path', $file_path, $campaign );

		if ( $file_path && file_exists( $file_path ) ) {
			// A direct run_shortcode() call must not capture style text in its HTML filter.
			$this->add_campaign_css( (int) $campaign_id );
		}
		$revenue_campaign_buffer_level = ob_get_level();
		ob_start();
		try {
			if ( file_exists( $file_path ) ) {
				// Template vars supplied by the caller (no extract()).
				$display_type = $data['display_type'] ?? '';
				$placement    = $data['placement'] ?? '';
				$position     = $data['position'] ?? '';
				?>
			<div class="revx-template">
				<div class="revenue-campaign-shortcode">
					<?php
						do_action( 'revenue_before_campaign_render', $campaign['id'], $campaign );
						include $file_path;
					?>
				</div>
			</div>
			<?php
			}

			if ( ob_get_level() <= $revenue_campaign_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			$output = ob_get_clean();
		} finally {
			while ( ob_get_level() > $revenue_campaign_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				ob_end_clean();
			}
		}
		if ( ! $should_echo ) {
			return $output;
		}
		echo wp_kses( $output, revenue()->get_allowed_tag() );
	}

	/**
	 * Localize countdown timer data for shortcode use.
	 *
	 * @param array $campaign The campaign data.
	 *
	 * @return array
	 */
	public function count_down_localize_data( $campaign = array() ) {

		$countdown_timer_type = $campaign['countdown_timer_type'] ?? 'static';
		$evergreen_settings   = $campaign['countdown_timer_evergreen_settings'] ?? array();

		$evergreen_days        = $evergreen_settings['evergreen_days'] ?? 0;
		$evergreen_hours       = $evergreen_settings['evergreen_hours'] ?? 0;
		$evergreen_minutes     = $evergreen_settings['evergreen_minutes'] ?? 0;
		$evergreen_seconds     = $evergreen_settings['evergreen_seconds'] ?? 0;
		$repeat_after_finished = $evergreen_settings['repeatAfterFinished'] ?? 'no';

		$daily_recurring_settings = $campaign['countdown_timer_daily_recurring_settings'] ?? array();
		$set_select_mode          = $daily_recurring_settings['setSelectMode'] ?? 'dailyMode'; // weekdaysMode.
		$daily_time_slots         = $daily_recurring_settings['dailySlotsTimes'] ?? array();
		$weekly_time_slots        = $daily_recurring_settings['weeklyTimeSlot'] ?? array();
		$is_saturday              = $daily_recurring_settings['issaturdaySlot'] ?? 'no';
		$is_sunday                = $daily_recurring_settings['issundaySlot'] ?? 'no';
		$is_monday                = $daily_recurring_settings['ismondaySlot'] ?? 'no';
		$is_tuesday               = $daily_recurring_settings['istuesdaySlot'] ?? 'no';
		$is_wednesday             = $daily_recurring_settings['iswednesdaySlot'] ?? 'no';
		$is_thursday              = $daily_recurring_settings['isthursdaySlot'] ?? 'no';
		$is_friday                = $daily_recurring_settings['isfridaySlot'] ?? 'no';

		$action_type   = $campaign['countdown_timer_entire_site_action_type'] ?? 'makeFullAction';
		$action_link   = $campaign['countdown_timer_entire_site_action_link'] ?? '#';
		$action_enable = $campaign['countdown_timer_entire_site_action_enable'] ?? 'yes';

		$static_settings     = $campaign['countdown_timer_static_settings'] ?? array();
		$current_active_page = is_shop() ? 'shop_page' : ( is_product() ? 'product_page' : ( is_cart() ? 'cart_page' : 'others' ) );

		$static_time_frame_mode    = $static_settings['setTimeFrame'] ?? 'startNow';
		$static_end_date_time      = $static_settings['setEndDateTime'] ?? '2025-03-03';
		$static_end_select_time    = $static_settings['setEndSelectTime'] ?? '00:30';
		$static_timer_end_behavior = $static_settings['timerEndBehavior'] ?? 'hideTimer';
		$static_start_date_time    = $static_settings['setStartDateTime'] ?? '2025-02-27';
		$static_start_select_time  = $static_settings['setStartSelectTime'] ?? '01:00';
		$is_product_page_enable    = $campaign['placement_settings']['product_page']['status'] ?? 'no';
		$is_shop_page_enable       = $campaign['placement_settings']['shop_page']['status'] ?? 'no';
		$is_cart_page_enable       = $campaign['placement_settings']['cart_page']['status'] ?? 'no';

		// Format the dates for JavaScript.
		$end_date_time   = gmdate( 'Y-m-d H:i:s', strtotime( "$static_end_date_time $static_end_select_time" ) );
		$start_date_time = gmdate( 'Y-m-d H:i:s', strtotime( "$static_start_date_time $static_start_select_time" ) );

		$is_close_button_enable = $campaign['countdown_timer_enable_close_button'] ?? 'no';
		$is_all_page_enable     = 'no';
		if ( isset( $campaign['placement_settings']['all_page'] ) && ! empty( $campaign['placement_settings']['all_page'] ) && 'yes' === $campaign['placement_settings']['all_page']['status'] ) {
			$is_all_page_enable = 'yes';
		}

		$data = array(
			'timeFrameMode'       => esc_js( $static_time_frame_mode ),
			'endDateTime'         => esc_js( $end_date_time ),
			'startDateTime'       => esc_js( $start_date_time ),
			'timerEndBehavior'    => esc_js( $static_timer_end_behavior ),
			'countdownTimerType'  => esc_js( $countdown_timer_type ),
			'currentPage'         => esc_js( $current_active_page ),
			'actionType'          => esc_js( $action_type ),
			'actionLink'          => esc_js( $action_link ),
			'actionEnable'        => esc_js( $action_enable ),
			'isProductPageEnable' => esc_js( $is_product_page_enable ),
			'isShopPageEnable'    => esc_js( $is_shop_page_enable ),
			'isCartPageEnable'    => esc_js( $is_cart_page_enable ),
			'isAllPageEnable'     => esc_js( $is_all_page_enable ),
			'evergreenDays'       => esc_js( $evergreen_days ),
			'evergreenHours'      => esc_js( $evergreen_hours ),
			'evergreenMinutes'    => esc_js( $evergreen_minutes ),
			'evergreenSeconds'    => esc_js( $evergreen_seconds ),
			'repeatAfterFinished' => esc_js( $repeat_after_finished ),
			'setSelectMode'       => esc_js( $set_select_mode ),
			'dailyTimeSlots'      => $daily_time_slots,
			'weeklyTimeSlots'     => $weekly_time_slots,
			'isSaturdaySlot'      => esc_js( $is_saturday ),
			'isSundaySlot'        => esc_js( $is_sunday ),
			'isMondaySlot'        => esc_js( $is_monday ),
			'isTuesdaySlot'       => esc_js( $is_tuesday ),
			'isWednesdaySlot'     => esc_js( $is_wednesday ),
			'isThursdaySlot'      => esc_js( $is_thursday ),
			'isFridaySlot'        => esc_js( $is_friday ),
		);

		return $data;
	}


	/**
	 * WooCommerce after item quantity update.
	 *
	 * @param string  $cart_item_key Cart item key.
	 * @param integer $quantity quantity.
	 * @return void
	 */
	public function woocommerce_after_cart_item_quantity_update( $cart_item_key, $quantity = 0 ) {
		$cart_item = WC()->cart->cart_contents[ $cart_item_key ];
		if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$campaign_id   = $cart_item['revx_campaign_id'];
			$campaign_type = $cart_item['revx_campaign_type'];

			// Each campaign type adds its own line item meta on this hook.
			do_action( "revenue_legacy_campaign_{$campaign_type}_after_item_quantity_updated", $cart_item, $cart_item_key, $quantity );
		}
	}




	/**
	 * Integrates subscription plugin functionality by adding filters for recurring price calculations.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function subscriptions_plugin_integrations() {
		add_filter( 'ywsbs_subscription_recurring_price', array( $this, 'yith_subscription_recurring_price' ), 10, 3 );
	}

	/**
	 * Filters the recurring price for YITH WooCommerce Subscription.
	 *
	 * @since 1.0.0
	 * @param float      $recurring_price The recurring price.
	 * @param WC_Product $product The product object.
	 * @param array      $subscription_info Subscription information.
	 * @return float Returns the product's price.
	 */
	public function yith_subscription_recurring_price( $recurring_price, $product, $subscription_info ) {

		if ( 0 == did_action( 'woocommerce_before_calculate_totals' ) ) {
			WC()->cart->calculate_totals();
		}
		return $product->get_price();
	}
}
