<?php

namespace Revenue;

defined( 'ABSPATH' ) || exit;

use Revenue;
use Revenue\Services\Revenue_Product_Context;
use WC_Shipping_Free_Shipping;

/**
 * WowRevenue Campaign: Free Shipping
 *
 * @hooked on init
 */
class Revenue_Free_Shipping_Bar {
	use Revenue\SingletonTrait;

	/**
	 * Store all campaigns
	 *
	 * @var array
	 */
	public $campaigns = array();

	/**
	 * Store current position
	 *
	 * @var string
	 */
	public $current_position = '';

	/**
	 * Store campaign type
	 *
	 * @var string
	 */
	public $campaign_type = 'free_shipping_bar';

	/**
	 * Track rendered campaigns to prevent rendering them multiple times
	 *
	 * @var array
	 */
	private static $rendered_campaigns = array();

	/**
	 * Contain All Campaigns
	 *
	 * @var array
	 */
	public $all_campaigns = array();

	/**
	 * Contains Current Campaing
	 *
	 * @var array
	 */
	public $cur_campaign = array();

	/**
	 * Initialize the class
	 *
	 * @return void
	 */
	public function init() {

		add_filter( 'woocommerce_package_rates', array( $this, 'modify_shipping_rates' ), 100, 2 );

		add_action( 'revenue_legacy_campaign_free_shipping_bar_before_calculate_cart_totals', array( $this, 'apply_upsell_product_discount' ), 10, 2 );

		// to modify and show regular price with striketrhough, then discounted price for better visual.
		add_filter( 'revenue_legacy_campaign_free_shipping_bar_cart_item_price', array( $this, 'cart_item_price' ), 99999, 3 );
	}




	/**
	 * Fetch Campaigns
	 *
	 * @return array
	 */
	public function fetch_campaigns() {
		global $post;
		$id            = $post ? $post->ID : 0;
		$all_campaigns = revenue()->get_available_campaigns( $id, '', '', '', false, true );

		$filted_data = array();

		foreach ( $all_campaigns as $cmp ) {
			if ( isset( $cmp['campaign_type'] ) && 'free_shipping_bar' === $cmp['campaign_type'] ) {
				$filted_data[] = $cmp;
			}
		}

		return $filted_data;
	}

	/**
	 * Get Discounted Price
	 *
	 * @param array $cart_item Cart Item.
	 * @param int|string $campaign_id Campaign ID.
	 *
	 * @return float
	 */
	public function get_discounted_price( $cart_item, $campaign_id ) {
		$data = revenue()->get_campaign_meta( $campaign_id, 'upsell_products', true );

		$offered_product_id = isset( $cart_item['variation_id'] ) &&
								$cart_item['variation_id']
									? $cart_item['variation_id']
									: $cart_item['product_id'];

		if ( ! is_array( $data ) ) {
			$data = array();
		}

		$is_found = false;

		$regular_price = $cart_item['data']->get_regular_price( 'edit' );
		$sale_price    = $cart_item['data']->get_sale_price( 'edit' );

		// Extension Filter: Sale Price Addon.
		$filtered_price = apply_filters( 'revenue_base_price_for_discount_filter', $regular_price, $sale_price );
		// based on extension filter use sale price or regular price for calculation.
		$offered_price = $filtered_price;

		foreach ( $data as $pd ) {
			// Ensure 'products' is an array of product IDs.
			if ( ! isset( $pd['products'] ) || ! is_array( $pd['products'] ) ) {
				continue;
			}

			// Process each product ID.
			foreach ( $pd['products'] as $item_data ) {
				if ( intval( $offered_product_id ) === intval( $item_data['item_id'] ) ) {
					// Calculate discounted price based on upsell offer type and value.
					$offered_price = revenue()->calculate_campaign_offered_price(
						$pd['type'],
						isset( $pd['value'] ) ? (float) $pd['value'] : 0,
						$filtered_price,
					);
					$is_found      = true;
					break;
				}
			}
			if ( $is_found ) {
				break;
			}
		}

		return apply_filters(
			'revenue_campaign_free_shipping_bar_discount_price',
			$offered_price,
			$offered_product_id
		);
	}

	/**
	 * Cart Item Price
	 *
	 * Hooked to: revenue_legacy_campaign_free_shipping_bar_cart_item_price
	 *
	 * @param string $price Item Price.
	 * @param array  $cart_item Cart Item.
	 * @param int|string $campaign_id Campaign ID.
	 *
	 * @return string
	 */
	public function cart_item_price( $price, $cart_item, $campaign_id ) {
		if ( 'free_shipping_bar' === $cart_item['revx_campaign_type'] ) {
			$price = $this->get_discounted_price( $cart_item, $campaign_id );
			if ( $cart_item['data']->get_regular_price() != $price ) {
				return wp_kses( '<del>' . wc_price( $cart_item['data']->get_regular_price() ) . '</del> ' . wc_price( $price ), \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() );
			}

			return wp_kses( wc_price( $price ), \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() );
		}

		return $price;
	}

	/**
	 * Apply Upsell Product Discounts
	 *
	 * Hooked to: revenue_legacy_campaign_free_shipping_bar_before_calculate_cart_totals
	 *
	 * @param array      $cart_item Cart item array.
	 * @param int|string $campaign_id Campaign ID.
	 * @return void
	 */
	public function apply_upsell_product_discount( $cart_item, $campaign_id ) {
		$discounted_price = $this->get_discounted_price( $cart_item, $campaign_id );
		$cart_item['data']->set_price( max( 0, $discounted_price ) );
	}

	/**
	 * Modify Shipping Rates
	 *
	 * @param mixed $rates Shipping Rates.
	 * @param mixed $package Shipping Package.
	 * @return mixed
	 */
	public function modify_shipping_rates( $rates, $package ) {

		if ( empty( $this->all_campaigns ) ) {
			$this->all_campaigns = $this->fetch_campaigns();
		}

		$is_free_shipping = false;

		foreach ( $this->all_campaigns as $campaign ) {
			if ( $is_free_shipping ) {
				break;
			}
			$offers = $campaign['offers'];

			$required_goal          = isset( $offers[0]['required_goal'] ) ? $offers[0]['required_goal'] : 0;
			$free_shipping_based_on = isset( $offers[0]['free_shipping_based_on'] ) ? $offers[0]['free_shipping_based_on'] : '';
			$cart_total             = $this->get_eligible_cart_total( $free_shipping_based_on );

			if ( $cart_total >= $required_goal ) {
				$is_free_shipping = true;
			}
		}

		if ( $is_free_shipping ) {
			$free_shipping        = new WC_Shipping_Free_Shipping( 'revenue_free_shipping' );
			$free_shipping->title = apply_filters( 'revenue_free_shipping_title', __( 'Free Shipping (Reward)', 'revenue' ) ); // Add Global Settings.
			$free_shipping->calculate_shipping( $package );
			return $free_shipping->rates;
		}

		return $rates;
	}

	/**
	 * Get Eligible Cart Total
	 *
	 * @param string  $type Type.
	 * @param boolean $rc Is force recalculate.
	 */
	private function get_eligible_cart_total( $type = 'subtotal', $rc = false ) {

		static $recalculating = false;

		if ( ! $recalculating && $rc ) {
			$recalculating = true;
			WC()->cart->calculate_totals();
		}

		$value = 0;

		$cart_total    = 0;
		$cart_subtotal = 0;

		$cart_total = WC()->cart->get_cart_contents_total() + WC()->cart->get_cart_contents_tax();

		if ( WC()->cart->display_prices_including_tax() ) {
			$cart_subtotal = WC()->cart->get_subtotal() + WC()->cart->get_subtotal_tax();

		} else {
			$cart_subtotal = WC()->cart->get_subtotal();
		}

		if ( WC()->cart ) {
			if ( 'cart_total' === $type ) {
				$value = $cart_total;

			} else {
				$value = $cart_subtotal;
			}
		}

		return $value;
	}



	/**
	 * Output Inpage View
	 *
	 * @param array $campaigns Campaigns.
	 * @param array $data Data.
	 * @return void
	 */
	public function output_inpage_views( $campaigns, $data = array() ) {

		foreach ( $campaigns as $campaign ) {
			$this->campaigns['inpage'][ $data['position'] ][] = $campaign;
			$this->all_campaigns[ $campaign['id'] ]           = $campaign;
		}
		$this->current_position = $data['position'];
		$this->render_views( $data, 'inpage' );
	}

	/**
	 * Output Drawer View
	 *
	 * @param array $campaigns Campaigns.
	 * @param array $data Data.
	 * @return void
	 */
	public function output_drawer_views( $campaigns, $data = array() ) {

		foreach ( $campaigns as $campaign ) {

			$placement_settings_all = $campaign['placement_settings'];
			$is_all_page_enabled    = isset( $placement_settings_all['all_page']['status'] ) ? 'yes' == $placement_settings_all['all_page']['status'] : false;
			$is_all_page_drawer     = isset( $placement_settings_all['all_page']['display_style'] ) ? 'drawer' == $placement_settings_all['all_page']['display_style'] : false;

			$current_page       = revenue()->get_current_page();
			$placement_settings = revenue()->get_placement_settings( $campaign['id'], 'all_page' === ( $data['placement'] ?? '' ) ? 'all_page' : '' );

			if ( 'drawer' === ( $placement_settings['display_style'] ?? '' ) || ( $is_all_page_drawer && $is_all_page_enabled ) ) {
				$this->campaigns['drawer'][ $data['position'] ][] = $campaign;
				$this->all_campaigns[ $campaign['id'] ]           = $campaign;
			}
		}
		$this->current_position = $data['position'];
		$this->render_views( $data, 'drawer' );
	}

	/**
	 * Output Top View
	 *
	 * @param array $campaigns Campaigns.
	 * @param array $data Data.
	 * @return void
	 */
	public function output_top_views( $campaigns, $data = array() ) {
		foreach ( $campaigns as $campaign ) {
			$this->campaigns['hellobar']['top'][]   = $campaign;
			$this->all_campaigns[ $campaign['id'] ] = $campaign;
		}
		$data['position']       = 'top';
		$this->current_position = $data['position'];
		$this->render_views( $data, 'top' );
	}

	/**
	 * Output Bottom View
	 *
	 * @param array $campaigns Campaigns.
	 * @param array $data Data.
	 * @return void
	 */
	public function output_bottom_views( $campaigns, $data = array() ) {
		foreach ( $campaigns as $campaign ) {
			$placement_settings_all = $campaign['placement_settings'];
			$is_all_page_enabled    = isset( $placement_settings_all['all_page']['status'] ) ? 'yes' == $placement_settings_all['all_page']['status'] : false;

			if ( $is_all_page_enabled && 'bottom' === $placement_settings_all['all_page']['display_style'] ) {
				$this->campaigns['hellobar']['bottom'][] = $campaign;
				$this->all_campaigns[ $campaign['id'] ]  = $campaign;
			}
		}
		$data['position']        = 'bottom';
		$data['drawer_position'] = '';
		$this->current_position  = $data['position'];

		$this->render_views( $data, 'bottom' );
	}

	/**
	 * Render Views
	 *
	 * @param array $data Data.
	 * @return void
	 */
	public function render_views( $data = array(), $render_for = '' ) {
		global $revenue_current_campaign;

		$data = wp_parse_args(
			$data,
			array(
				'placement' => 'product_page',
			)
		);

		if ( ! empty( $this->campaigns['inpage'][ $this->current_position ] ) ) {
			$output    = '';
			$campaigns = $this->campaigns['inpage'][ $this->current_position ];

			foreach ( $campaigns as $campaign ) {
				// Prevent duplicate rendering of the same campaign in the same position.
				$campaign_key = 'inpage_' . $this->current_position . '_' . $campaign['id'];
				if ( isset( self::$rendered_campaigns[ $campaign_key ] ) ) {
					continue;
				}
				self::$rendered_campaigns[ $campaign_key ] = true;

				$revenue_current_campaign = $campaign;

				wp_enqueue_style( 'revenue-campaign-fsb' );
				wp_enqueue_script( 'revenue-upsell-slider' );
				wp_enqueue_script( 'revenue-free-shipping-bar' );

				revenue()->update_campaign_impression( $campaign['id'] );

				$file_path = revenue()->get_campaign_path( $campaign, 'inpage', 'free-shipping-bar' );

				$file_path = apply_filters( 'revenue_campaign_view_path', $file_path, 'free_shipping_bar', 'inpage', $campaign );

				$revenue_free_shipping_bar_buffer_level = ob_get_level();
				ob_start();
				try {
					if ( file_exists( $file_path ) ) {
						do_action( 'revenue_before_campaign_render', $campaign['id'], $campaign );
						// Template vars supplied by the caller (no extract()).
						$display_type = $data['display_type'] ?? '';
						$placement    = $data['placement'] ?? '';
						$position     = $data['position'] ?? '';
						include $file_path;
					}
					if ( ob_get_level() <= $revenue_free_shipping_bar_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
						throw new \RuntimeException( 'Could not close the campaign output buffer.' );
					}
					$output .= ob_get_clean();
				} finally {
					while ( ob_get_level() > $revenue_free_shipping_bar_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
						ob_end_clean();
					}
				}
			}

			if ( $output ) {
				echo wp_kses( $output, revenue()->get_allowed_tag() );
			}
		}

		if ( ! empty( $this->campaigns['drawer'] ) && 'drawer' === $render_for ) {

			$output    = '';
			$campaigns = $this->campaigns['drawer']['top_left'];

			foreach ( $campaigns as $campaign ) {
				// Prevent duplicate rendering of the same drawer campaign.
				$campaign_key = 'drawer_' . $campaign['id'];
				if ( isset( self::$rendered_campaigns[ $campaign_key ] ) ) {
					continue;
				}
				self::$rendered_campaigns[ $campaign_key ] = true;

				$revenue_current_campaign = $campaign;

				wp_enqueue_style( 'revenue-campaign-fsb' );
				wp_enqueue_script( 'revenue-upsell-slider' );
				wp_enqueue_script( 'revenue-free-shipping-bar' );

				$placement_settings = revenue()->get_placement_settings( $campaign['id'], 'all_page' === ( $data['placement'] ?? '' ) ? 'all_page' : '' );

				$current_page = revenue()->get_current_page();

				if ( ( $current_page || 'all_page' === ( $data['placement'] ?? '' ) ) && ! empty( $placement_settings ) ) {

					$data['position'] = $placement_settings['drawer_position'];

					$file_path = revenue()->get_campaign_path( $campaign, 'drawer', 'free-shipping-bar' );

					$file_path = apply_filters( 'revenue_campaign_view_path', $file_path, 'free_shipping_bar', 'drawer', $campaign );

					$revenue_free_shipping_bar_buffer_level = ob_get_level();
					ob_start();
					try {
						if ( file_exists( $file_path ) ) {
							do_action( 'revenue_before_campaign_render', $campaign['id'], $campaign );
							// Template vars supplied by the caller (no extract()).
							$display_type = $data['display_type'] ?? '';
							$placement    = $data['placement'] ?? '';
							$position     = $data['position'] ?? '';
							include $file_path;
						}

						if ( ob_get_level() <= $revenue_free_shipping_bar_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
							throw new \RuntimeException( 'Could not close the campaign output buffer.' );
						}
						$output .= ob_get_clean();
					} finally {
						while ( ob_get_level() > $revenue_free_shipping_bar_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
							ob_end_clean();
						}
					}
				} else {
					foreach ( $placement_settings as $page => $value ) {

						if ( 'yes' === $value['status'] && ( $page === $current_page || 'all_page' == $page ) ) {
							$data['position'] = $value['drawer_position'];

							$file_path = revenue()->get_campaign_path( $campaign, 'drawer', 'free-shipping-bar' );
							$file_path = apply_filters( 'revenue_campaign_view_path', $file_path, 'free_shipping_bar', 'drawer', $campaign );

							$revenue_free_shipping_bar_buffer_level = ob_get_level();
							ob_start();
							try {
								if ( file_exists( $file_path ) ) {
									do_action( 'revenue_before_campaign_render', $campaign['id'], $campaign );
									// Template vars supplied by the caller (no extract()).
									$display_type = $data['display_type'] ?? '';
									$placement    = $data['placement'] ?? '';
									$position     = $data['position'] ?? '';
									include $file_path;
								}

								if ( ob_get_level() <= $revenue_free_shipping_bar_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
									throw new \RuntimeException( 'Could not close the campaign output buffer.' );
								}
								$output .= ob_get_clean();
							} finally {
								while ( ob_get_level() > $revenue_free_shipping_bar_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
									ob_end_clean();
								}
							}
						}
					}
				}

				revenue()->update_campaign_impression( $campaign['id'] );

			}

			if ( $output ) {
				echo wp_kses( $output, revenue()->get_allowed_tag() );
			}
		}

		if ( ! empty( $this->campaigns['hellobar'] ) ) {

			if ( isset( $this->campaigns['hellobar']['top'] ) && ! empty( $this->campaigns['hellobar']['top'] ) && 'top' === $render_for ) {

				$output    = '';
				$campaigns = $this->campaigns['hellobar']['top'];

				foreach ( $campaigns as $campaign ) {
					// Prevent duplicate rendering of the same top hellobar campaign.
					$campaign_key = 'hellobar_top_' . $campaign['id'];
					if ( isset( self::$rendered_campaigns[ $campaign_key ] ) ) {
						continue;
					}
					self::$rendered_campaigns[ $campaign_key ] = true;

					$revenue_current_campaign = $campaign;

					wp_enqueue_style( 'revenue-campaign-fsb' );
					wp_enqueue_script( 'revenue-upsell-slider' );
					wp_enqueue_script( 'revenue-free-shipping-bar' );

					$placement_settings = revenue()->get_placement_settings( $campaign['id'] );

					$file_path = revenue()->get_campaign_path( $campaign, 'hellobar', 'free-shipping-bar' );

					$file_path = apply_filters( 'revenue_campaign_view_path', $file_path, 'free_shipping_bar', 'hellobar', $campaign );

					$revenue_free_shipping_bar_buffer_level = ob_get_level();
					ob_start();
					try {
						if ( file_exists( $file_path ) ) {
							do_action( 'revenue_before_campaign_render', $campaign['id'], $campaign );
							// Template vars supplied by the caller (no extract()).
							$display_type = $data['display_type'] ?? '';
							$placement    = $data['placement'] ?? '';
							$position     = $data['position'] ?? '';
							include $file_path;
						}

						if ( ob_get_level() <= $revenue_free_shipping_bar_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
							throw new \RuntimeException( 'Could not close the campaign output buffer.' );
						}
						$output .= ob_get_clean();
					} finally {
						while ( ob_get_level() > $revenue_free_shipping_bar_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
							ob_end_clean();
						}
					}

					revenue()->update_campaign_impression( $campaign['id'] );
				}

				if ( $output ) {
					echo wp_kses( $output, revenue()->get_allowed_tag() );
				}
			}

			if ( isset( $this->campaigns['hellobar']['bottom'] ) && ! empty( $this->campaigns['hellobar']['bottom'] ) && 'bottom' === $render_for ) {

				$output    = '';
				$campaigns = $this->campaigns['hellobar']['bottom'];

				foreach ( $campaigns as $campaign ) {
					// Prevent duplicate rendering of the same bottom hellobar campaign.
					$campaign_key = 'hellobar_bottom_' . $campaign['id'];
					if ( isset( self::$rendered_campaigns[ $campaign_key ] ) ) {
						continue;
					}
					self::$rendered_campaigns[ $campaign_key ] = true;

					$revenue_current_campaign = $campaign;

					wp_enqueue_style( 'revenue-campaign-fsb' );
					wp_enqueue_script( 'revenue-upsell-slider' );
					wp_enqueue_script( 'revenue-free-shipping-bar' );

					$placement_settings = revenue()->get_placement_settings( $campaign['id'] );

					$file_path = revenue()->get_campaign_path( $campaign, 'hellobar', 'free-shipping-bar' );

					$file_path = apply_filters( 'revenue_campaign_view_path', $file_path, 'free_shipping_bar', 'hellobar', $campaign );

					$revenue_free_shipping_bar_buffer_level = ob_get_level();
					ob_start();
					try {
						if ( file_exists( $file_path ) ) {
							do_action( 'revenue_before_campaign_render', $campaign['id'], $campaign );
							// Template vars supplied by the caller (no extract()).
							$display_type = $data['display_type'] ?? '';
							$placement    = $data['placement'] ?? '';
							$position     = $data['position'] ?? '';
							include $file_path;
						}

						if ( ob_get_level() <= $revenue_free_shipping_bar_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
							throw new \RuntimeException( 'Could not close the campaign output buffer.' );
						}
						$output .= ob_get_clean();
					} finally {
						while ( ob_get_level() > $revenue_free_shipping_bar_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
							ob_end_clean();
						}
					}

					revenue()->update_campaign_impression( $campaign['id'] );

				}

				if ( $output ) {
					echo wp_kses( $output, revenue()->get_allowed_tag() );
				}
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
		if ( is_array( $campaign ) ) {
			revenue()->update_campaign_impression( $campaign['id'] );
		} else {
			return;
		}
		if ( is_product() ) {

			$this->run_shortcode(
				$campaign,
				array(
					'display_type' => 'inpage',
					'position'     => '',
					'placement'    => 'product_page',
				)
			);
		} elseif ( is_cart() ) {
			$which_page = 'cart_page';
			if ( WC()->cart && ! WC()->cart->is_empty() ) {
				foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
					Revenue_Product_Context::set_product_context( $cart_item['product_id'] );
					$this->run_shortcode(
						$campaign,
						array(
							'display_type' => 'inpage',
							'position'     => '',
							'placement'    => 'cart_page',
						)
					);
					Revenue_Product_Context::clear_product_context();
				}
			}
		} elseif ( is_shop() ) {
			$which_page = 'shop_page';
		} elseif ( is_checkout() ) {
			if ( WC()->cart && ! WC()->cart->is_empty() ) {
				foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
					Revenue_Product_Context::set_product_context( $cart_item['product_id'] );
					$this->run_shortcode(
						$campaign,
						array(
							'display_type' => 'inpage',
							'position'     => '',
							'placement'    => 'checkout_page',
						)
					);
					Revenue_Product_Context::clear_product_context();
				}
			}
		}
	}

	/**
	 * Run shortcode
	 *
	 * @param array $campaign Campaign.
	 * @param array $data Data.
	 * @return mixed
	 */
	public function run_shortcode( $campaign, $data = array() ) {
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

		$file_path_prefix = apply_filters( 'revenue_campaign_file_path', REVENUE_PATH, $campaign['campaign_type'], $campaign );

		// Replace underscores with hyphens in the campaign type.
		$campaign_type = isset( $campaign['campaign_type'] ) ? str_replace( '_', '-', $campaign['campaign_type'] ) : 'free-shipping-bar';

		$file_path = false;
		if ( isset( $campaign['campaign_display_style'] ) ) {
			switch ( $campaign['campaign_display_style'] ) {
				case 'inpage':
				case 'multiple':
					$file_path = revenue()->get_campaign_path( $campaign, 'inpage', $campaign_type );

					break;
				case 'popup':
					$file_path = revenue()->get_campaign_path( $campaign, 'popup', $campaign_type );
					break;
				case 'floating':
					$file_path = revenue()->get_campaign_path( $campaign, 'floating', $campaign_type );
					break;
				default:
					$file_path = revenue()->get_campaign_path( $campaign, 'inpage', $campaign_type );
					break;
			}
		}

		$file_path = apply_filters( 'revenue_campaign_shortcode_file_path', $file_path, $campaign );

		$revenue_free_shipping_bar_buffer_level = ob_get_level();
		ob_start();
		try {
			if ( file_exists( $file_path ) ) {
				do_action( 'revenue_before_campaign_render', $campaign['id'], $campaign );
				// Template vars supplied by the caller (no extract()).
				$display_type = $data['display_type'] ?? '';
				$placement    = $data['placement'] ?? '';
				$position     = $data['position'] ?? '';
				?>
				<div class="revenue-campaign-shortcode">
					<?php
						$position = 'inpage';
						include $file_path;
					?>
				</div>

			<?php
			}

			if ( ob_get_level() <= $revenue_free_shipping_bar_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			$output = ob_get_clean();
		} finally {
			while ( ob_get_level() > $revenue_free_shipping_bar_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				ob_end_clean();
			}
		}

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';

		$rest_prefix         = trailingslashit( rest_get_url_prefix() );
		$is_rest_api_request = ( false !== strpos( $request_uri, $rest_prefix ) );

		if ( $is_rest_api_request ) {
			return $output;
		} else {
			echo wp_kses( $output, revenue()->get_allowed_tag() );
		}
	}
}
