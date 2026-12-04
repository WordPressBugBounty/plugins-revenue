<?php
/**
 * Gutenberg / WooCommerce Blocks integration.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Integrations;

use Revenue\Includes\Traits\SingletonTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Blocks class.
 */
class Blocks {
	use SingletonTrait;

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
	 * Get Blocks Instance.
	 *
	 * @return Blocks
	 */
	public static function instance() {
		return self::get_instance();
	}

	/**
	 * Register all hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_filter( 'woocommerce_blocks_checkout_block_registration', array( $this, 'custom_checkout_text_injection' ) );

		add_action( 'wp_footer', array( $this, 'output_cart_block_campaigns_json' ) );

		// Register all revenue block filters dynamically.
		foreach ( $this->checkout_filters as $filter ) {
			add_filter( $filter, array( $this, 'revenue_block_handler' ) );
		}

		foreach ( $this->cart_filters as $filter ) {
			add_filter( $filter, array( $this, 'revenue_cart_block_handler' ) );
		}

		add_filter(
			'revenue_block_before_cart_form',
			function ( $content ) {
				$revenue_blocks_buffer_level = ob_get_level();
				ob_start();
				try {
					revenue()->before_cart();
					if ( ob_get_level() <= $revenue_blocks_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
						throw new \RuntimeException( 'Could not close the campaign output buffer.' );
					}
					return ob_get_clean();
				} finally {
					while ( ob_get_level() > $revenue_blocks_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
						ob_end_clean();
					}
				}
			}
		);

		add_filter( 'render_block', array( $this, 'render_block' ), 9999, 3 );
	}

	/**
	 * Handle revenue Checkout block filters.
	 *
	 * @return string
	 */
	public function revenue_block_handler() {
		$filter_name = current_filter();
		$position    = str_replace( 'revenue_block_', '', $filter_name );

		$revenue_blocks_buffer_level = ob_get_level();
		ob_start();
		try {
			revenue()->checkout_common_position_callback( $position, 'checkout_page' );
			if ( ob_get_level() <= $revenue_blocks_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			return ob_get_clean();
		} finally {
			while ( ob_get_level() > $revenue_blocks_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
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
		$position    = str_replace( 'revenue_block_', '', $filter_name );

		if ( 'before_cart_form' === $position ) {
			return '';
		}

		$revenue_blocks_buffer_level = ob_get_level();
		ob_start();
		try {
			revenue()->checkout_common_position_callback( $position, 'cart_page' );
			if ( ob_get_level() <= $revenue_blocks_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			return ob_get_clean();
		} finally {
			while ( ob_get_level() > $revenue_blocks_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				ob_end_clean();
			}
		}
	}

	/**
	 * Modify WooCommerce Cart blocks to insert revenue campaign placeholders.
	 *
	 * @param string $block_content The original block HTML content.
	 * @param array  $block         The full block array including blockName, attrs, etc.
	 * @param array  $attrs         Optional block attributes (from block parser).
	 *
	 * @return string Modified block content with revenue campaign placeholders.
	 */
	public function render_block( $block_content, $block, $attrs ) {
		if ( ! is_cart() && ! is_checkout() && ! is_product() ) {
			return $block_content;
		}

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return $block_content;
		}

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
		wp_enqueue_style( 'revenue-frontend' );
		wp_enqueue_script( 'revenue-frontend' );
		\Revenue\Includes\Utils\Frontend_Scripts::localize_script();

		$position = $blocks_map[ $block['blockName'] ];
		$surface  = is_checkout() ? 'checkout_page' : ( is_cart() ? 'cart_page' : 'product_page' );

		// forcefully matching positon with classic cart hook position the before billing form.
		if ( 'before_checkout_billing_form' === $position ) {
			$revenue_blocks_buffer_level = ob_get_level();
			ob_start();
			try {
				\Revenue\Includes\Runtime\Frontend_Runtime::instance()->render_position( $surface, $position, 0, 'inpage' );
				if ( ob_get_level() <= $revenue_blocks_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					throw new \RuntimeException( 'Could not close the campaign output buffer.' );
				}
				$campaign_html = ob_get_clean();
			} finally {
				while ( ob_get_level() > $revenue_blocks_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					ob_end_clean();
				}
			}
			return $campaign_html . $block_content;
		}
		// forcefully matching positon with classic cart hook position the after billing form.
		if ( 'after_checkout_billing_form' === $position ) {
			// The actions block holds the place order button, so it also stands in for review_order_before_submit.
			$revenue_blocks_buffer_level = ob_get_level();
			ob_start();
			try {
				\Revenue\Includes\Runtime\Frontend_Runtime::instance()->render_position( $surface, 'review_order_before_submit', 0, 'inpage' );
				if ( ob_get_level() <= $revenue_blocks_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					throw new \RuntimeException( 'Could not close the campaign output buffer.' );
				}
				$before_submit_html = ob_get_clean();
			} finally {
				while ( ob_get_level() > $revenue_blocks_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					ob_end_clean();
				}
			}

			$revenue_blocks_buffer_level = ob_get_level();
			ob_start();
			try {
				\Revenue\Includes\Runtime\Frontend_Runtime::instance()->render_position( $surface, $position, 0, 'inpage' );
				if ( ob_get_level() <= $revenue_blocks_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					throw new \RuntimeException( 'Could not close the campaign output buffer.' );
				}
				$campaign_html = ob_get_clean();
			} finally {
				while ( ob_get_level() > $revenue_blocks_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					ob_end_clean();
				}
			}
			return $before_submit_html . $block_content . $campaign_html;
		}
		// proceed to checkout doesn't have before after in our architecture.
		if ( 'proceed_to_checkout' === $position ) {
			$revenue_blocks_buffer_level = ob_get_level();
			ob_start();
			try {
				\Revenue\Includes\Runtime\Frontend_Runtime::instance()->render_position( $surface, $position, 0, 'inpage' );
				if ( ob_get_level() <= $revenue_blocks_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					throw new \RuntimeException( 'Could not close the campaign output buffer.' );
				}
				$campaign_html = ob_get_clean();
			} finally {
				while ( ob_get_level() > $revenue_blocks_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					ob_end_clean();
				}
			}
			return $block_content . $campaign_html;
		}

		$before_position = str_replace( '{pos}', 'before', $position );
		$after_position  = str_replace( '{pos}', 'after', $position );

		$revenue_blocks_buffer_level = ob_get_level();
		ob_start();
		try {
			\Revenue\Includes\Runtime\Frontend_Runtime::instance()->render_position( $surface, $before_position, 0, 'inpage' );
			if ( ob_get_level() <= $revenue_blocks_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			$before_html = ob_get_clean();
		} finally {
			while ( ob_get_level() > $revenue_blocks_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				ob_end_clean();
			}
		}

		$revenue_blocks_buffer_level = ob_get_level();
		ob_start();
		try {
			\Revenue\Includes\Runtime\Frontend_Runtime::instance()->render_position( $surface, $after_position, 0, 'inpage' );
			if ( ob_get_level() <= $revenue_blocks_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			$after_html = ob_get_clean();
		} finally {
			while ( ob_get_level() > $revenue_blocks_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				ob_end_clean();
			}
		}

		return $before_html . $block_content . $after_html;
	}

	/**
	 * Custom checkout text injection for WooCommerce Checkout blocks.
	 *
	 * @param array $block_registry Block registry.
	 * @return array
	 */
	public function custom_checkout_text_injection( $block_registry ) {
		if ( ! is_admin() && is_checkout() ) {
			$checkout_positions = array(
				'billing_address' => array(
					'before' => 'revenue_block_before_checkout_billing_form',
					'after'  => 'revenue_block_add_text_after_billing_form',
				),
				'order_notes'     => array(
					'before' => 'revenue_block_checkout_before_order_review',
				),
				'contact_info'    => array(
					'before' => 'revenue_block_before_checkout_form',
				),
			);

			foreach ( $checkout_positions as $block_name => $filters ) {
				foreach ( $filters as $position => $filter_name ) {
					$block_registry->register_block_filter(
						$block_name,
						$position,
						function ( $block_content ) use ( $filter_name ) {
							return $this->inject_content_checkout_block( $block_content, $filter_name );
						}
					);
				}
			}
		}

		return $block_registry;
	}

	/**
	 * Inject content into the block content.
	 */
	public function inject_content_checkout_block( $block_content, $filter_name, $position = 'after' ) {
		$output = apply_filters( $filter_name, '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- plugin hook name passed by caller
		if ( 'before' === $position ) {
			return $output . $block_content;
		}
		return $block_content . $output;
	}

	/**
	 * Output cart block campaigns data as JSON in the footer.
	 *
	 * @return void
	 */
	public function output_cart_block_campaigns_json() {
		if ( ! is_cart() || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}

		\Revenue\Includes\Runtime\Frontend_Runtime::instance()->flush_rendered();

		$cart_campaigns = array();
		foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
			$product_id = ! empty( $cart_item['variation_id'] ) ? (int) $cart_item['variation_id'] : (int) $cart_item['product_id'];
			if ( ! $product_id ) {
				continue;
			}

			// Capture all potential cart page positions
			$revenue_blocks_buffer_level = ob_get_level();
			ob_start();
			try {
				\Revenue\Includes\Runtime\Frontend_Runtime::instance()->render_position( 'cart_page', 'cart_item_name', $product_id, 'inpage' );
				\Revenue\Includes\Runtime\Frontend_Runtime::instance()->render_position( 'cart_page', 'after_cart_item_name', $product_id, 'inpage' );
				\Revenue\Includes\Runtime\Frontend_Runtime::instance()->render_position( 'cart_page', 'cart_item_price', $product_id, 'inpage' );
				\Revenue\Includes\Runtime\Frontend_Runtime::instance()->render_position( 'cart_page', 'cart_item_subtotal', $product_id, 'inpage' );
				if ( ob_get_level() <= $revenue_blocks_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					throw new \RuntimeException( 'Could not close the campaign output buffer.' );
				}
				$html_name = ob_get_clean();
			} finally {
				while ( ob_get_level() > $revenue_blocks_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					ob_end_clean();
				}
			}
			$html_name = (string) apply_filters( 'revenue_cart_block_item_html', $html_name, $cart_item, $product_id );

			if ( ! empty( $html_name ) ) {
				$product          = $cart_item['data'];
				$permalink        = $product ? $product->get_permalink() : '';
				$cart_campaigns[] = array(
					'permalink'     => esc_url( $permalink ),
					'cart_item_key' => (string) $cart_item_key,
					'html_name'     => $html_name,
				);
			}
		}

		if ( ! empty( $cart_campaigns ) ) {
			wp_print_inline_script_tag(
				(string) wp_json_encode( $cart_campaigns ),
				array(
					'id'   => 'revenue-cart-block-campaigns',
					'type' => 'application/json',
				)
			);
		}
	}
}
