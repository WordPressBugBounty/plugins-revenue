<?php
/**
 * Frequently bought together campaign adapter.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Campaigns\Types;

use Revenue\Includes\Campaigns\Campaign_Data_Helper;
use Revenue\Includes\Integrations\Currency\Currency_Switcher_Manager;
use Revenue\Includes\Integrations\Legacy\Buy_X_Get_Y_Legacy_Compatibility;
use Revenue\Includes\Integrations\Legacy\Frequently_Bought_Together_Legacy_Compatibility;
use Revenue\Includes\Campaigns\Abstract_Campaign;
use Revenue\Includes\Campaigns\Interfaces\Cart_Add_To_Cart_Handler;
use Revenue\Includes\Utils\Campaign_Pricing_Util;
use Revenue\Includes\Templates\Template_Data\Frequently_Bought_Together_Template_Data;

use Revenue\Includes\Traits\SingletonTrait;
use Revenue\Includes\Services\Campaign_Service;
use Revenue\Includes\Utils\Legacy\Campaign_Compatibility;

defined( 'ABSPATH' ) || exit;

class Frequently_Bought_Together_Campaign extends Abstract_Campaign implements Cart_Add_To_Cart_Handler {

	use SingletonTrait;

	/**
	 * Defines the type of campaign being handled.
	 *
	 * @var string $campaign_type
	 */
	public $campaign_type = 'frequently_bought_together';

	public function get_type() {
		return 'frequently_bought_together';
	}

	/**
	 * Return FBT product rows used for display trigger matching.
	 *
	 * @param array $args Campaign payload.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_owned_display_product_rows( array $campaign ): array {
		$settings = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] )
			? $campaign['campaign_settings']
			: array();

		return (array) ( $settings['products'] ?? array() );
	}

	/**
	 * Role label stored on FBT-owned trigger rows.
	 *
	 * @return string
	 */
	public function get_owned_trigger_item_role(): string {
		return 'fbt_product';
	}

	/**
	 * Register cart runtime hooks for FBT integrity.
	 *
	 * @return void
	 */
	public function init() {
		add_filter( 'revenue_fbt_template_view_model', array( Frequently_Bought_Together_Legacy_Compatibility::class, 'filter_fbt_view_model_trigger_relation' ), 10, 2 );
		add_filter( "revenue_campaign_{$this->get_type()}_cart_item_price", array( $this, 'cart_item_price' ), 9999, 2 );
	}

	public function get_create_defaults( array $args = array() ): array {
		$template_id                           = (string) ( $args['template_id'] ?? '' );
		$defaults                              = parent::get_create_defaults( $args );
				$defaults['campaign_settings'] = array(
					'products'                       => array(),
					'extra_products'                 => array(),
					// One seed rule, matching normalize_suggested_items() output. Must be non-empty:
					// use-fbt-settings.js falls back on `.length`, so an empty array would leave that JS default load-bearing.
					'suggested_items'                => array(
						array(
							'id'                     => 1,
							'suggested_product_type' => 'specific_products',
							'suggestion_type'        => 'specific_products',
							'limit'                  => 1,
							'min_co_orders'          => 2,
							'sort_order'             => 0,
							'suggested_product_list' => array(),
						),
					),
					'trigger_settings'               => array(
						'trigger_type'                => 'specific_products',
						'trigger_ids'                 => array(),
						'trigger_exclude_product_ids' => array(),
					),
					'main_products_required_enabled' => false,
					'offer_on_main_products_enabled' => false,
					'offer_all'                      => array(
						'offer_value' => 0,
						'offer_type'  => 'percentage',
					),
					'gift_qualifying_min_quantity'   => 1,
					'free_shipping_enabled'          => false,
					'in_cart_behavior'               => 'do_nothing',
					'product_click_action'           => 'go_to_product_page',
					'animation_type'                 => 'none',
					'animation_loop_delay'           => 0,
					'skip_add_to_cart'               => false,
					'disable_coupon_field'           => false,
					'allow_quantity'                 => false,
					'fbt_default_selection'          => 'all',
					'pricing_basis'                  => Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE,
					'css_class'                      => '',
					'css_id'                         => '',
				);
				$defaults['text_settings']      = array(
					'heading'                    => __( 'Frequently Bought Together', 'revenue' ),
					'subheading'                 => '',
					'button_text'                => __( 'Add Selected to Cart', 'revenue' ),
					'badge_text'                 => __( 'Save {discount_value}', 'revenue' ),
					'total_price_title'          => __( 'Total Price:', 'revenue' ),
					'free_gift_message'          => '',
					'free_gift_unlocked_message' => '',
					'free_shipping_message'      => '',
					'fbt_empty_message'          => __( 'Please select at least 1 product to proceed', 'revenue' ),
				);
				$defaults['countdown_settings'] = array(
					'enabled'          => false,
					'duration_minutes' => 0,
					'message'          => __( 'Hurry up! Offer ends in:', 'revenue' ),
				);

				return $this->normalize_product_page_position( $defaults );
	}

	/**
	 * Normalize FBT placement positions and the classic product-page layout.
	 *
	 * @param array $args Campaign data.
	 * @return array
	 */
	private function normalize_product_page_position( array $args ): array {
		if ( ! Campaign_Compatibility::is_native_v3_campaign( $args ) ) {
			return $args;
		}

		$page = (string) ( $args['campaign_placement'] ?? 'product_page' );

		$positions = array(
			'cart_page'     => 'after_cart_table',
			'checkout_page' => 'review_order_before_submit',
			'thankyou_page' => 'before_thankyou',
		);

		if ( isset( $positions[ $page ] ) ) {
			if ( ! isset( $args['placement_settings'] ) || ! is_array( $args['placement_settings'] ) ) {
				$args['placement_settings'] = array();
			}

			if ( ! isset( $args['placement_settings'][ $page ] ) || ! is_array( $args['placement_settings'][ $page ] ) ) {
				$args['placement_settings'][ $page ] = array();
			}

			$args['placement_settings'][ $page ]['inpage_position'] = $positions[ $page ];
			$args['placement_settings'][ $page ]['position']        = $positions[ $page ];

			return $args;
		}

		$template_id = $args['template_id']
			?? $args['design_settings']['template_id']
			?? '';

		if ( 'classic_fbt' !== $template_id ) {
			return $args;
		}

		if (
			'product_page' !== ( $args['campaign_placement'] ?? 'product_page' )
			&& ! isset( $args['placement_settings']['product_page'] )
		) {
			return $args;
		}

		if ( ! isset( $args['placement_settings'] ) || ! is_array( $args['placement_settings'] ) ) {
			$args['placement_settings'] = array();
		}

		if ( ! isset( $args['placement_settings']['product_page'] ) || ! is_array( $args['placement_settings']['product_page'] ) ) {
			$args['placement_settings']['product_page'] = array();
		}

		$position = 'after_add_to_cart_form';

		$args['placement_settings']['product_page']['inpage_position'] = $position;
		$args['placement_settings']['product_page']['position']        = $position;

		return $args;
	}

	public function normalize_args( $args, $is_update = false ) {
		$was_legacy     = $is_update && ! Campaign_Compatibility::is_native_v3_campaign(
			array(
				'campaign_version' => $args[ Campaign_Service::STORED_CAMPAIGN_VERSION ] ?? '',
			)
		);
		$edits_campaign = ! empty( $args[ Campaign_Service::SAVE_CARRIES_SETTINGS ] );

		$args     = parent::normalize_args( $args, $is_update );
		$defaults = $this->get_create_defaults( $args );

		$args = $this->merge_default_groups(
			$args,
			$defaults,
			array( 'campaign_settings', 'design_settings', 'text_settings', 'countdown_settings' )
		);

		$args['campaign_settings']['pricing_basis'] = Campaign_Pricing_Util::normalize_price_basis(
			$args['campaign_settings']['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE
		);

		$args['campaign_settings']['main_products_required_enabled'] = $this->normalize_bool_flag(
			$args['campaign_settings']['main_products_required_enabled'] ?? false
		);
		$args['campaign_settings']['offer_on_main_products_enabled'] = $this->normalize_bool_flag(
			$args['campaign_settings']['offer_on_main_products_enabled'] ?? false
		);
		$args['campaign_settings']['fbt_default_selection']          = $this->normalize_default_selection(
			$args['campaign_settings']['fbt_default_selection'] ?? 'all'
		);
		$offer_all                              = isset( $args['campaign_settings']['offer_all'] ) && is_array( $args['campaign_settings']['offer_all'] )
			? $args['campaign_settings']['offer_all']
			: array();
		$args['campaign_settings']['offer_all'] = array(
			'offer_value' => (float) ( $offer_all['offer_value'] ?? 0 ),
			'offer_type'  => sanitize_key( (string) ( $offer_all['offer_type'] ?? 'percentage' ) ),
		);
		$args['campaign_settings']['gift_qualifying_min_quantity'] = max(
			1,
			(int) ( $args['campaign_settings']['gift_qualifying_min_quantity'] ?? 1 )
		);

		$helper                                      = Campaign_Data_Helper::instance();
		$args['campaign_settings']['products']       = $helper->normalize_product_rows(
			(array) ( $args['campaign_settings']['products'] ?? array() )
		);
		$args['campaign_settings']['extra_products'] = (array) ( $args['campaign_settings']['extra_products'] ?? array() );

		$args['campaign_settings']['suggested_items'] = $this->normalize_suggested_items(
			(array) ( $args['campaign_settings']['suggested_items'] ?? array() )
		);

		$args['campaign_settings'] = Frequently_Bought_Together_Template_Data::strip_main_product_discounts(
			$args['campaign_settings']
		);

		if ( $was_legacy ) {
			if ( $edits_campaign ) {
				$page     = (string) ( $args['campaign_placement'] ?? 'product_page' );
				$settings = (array) ( $args['placement_settings'][ $page ] ?? array() );
				$position = $this->get_default_position_for_surface( $page );

				$settings['display_style']   = 'inpage';
				$settings['inpage_position'] = $position;
				$settings['position']        = $position;
				$settings['popup_trigger']   = '';

				$args['placement_settings'] = array(
					$page => $settings,
				);
				$args['campaign_version']   = REVENUE_VER;

				unset( $args['is_legacy'] );
			} else {
				unset( $args['campaign_version'] );
			}
		}

		return $this->normalize_product_page_position( $args );
	}

	public function validate_args( array $args ) {
		if ( ! $this->should_validate( $args ) ) {
			return true;
		}

		$parent_validation = parent::validate_args( $args );
		if ( is_wp_error( $parent_validation ) ) {
			return $parent_validation;
		}

		// A single main product can't be its own only suggestion.
		$trigger_settings = (array) ( $args['campaign_settings']['trigger_settings'] ?? array() );
		$trigger_type     = sanitize_key( (string) ( $trigger_settings['trigger_type'] ?? '' ) );

		if ( in_array( $trigger_type, array( 'specific_products', 'products' ), true ) ) {
			$main_product_ids = array();
			foreach ( (array) ( $trigger_settings['trigger_ids'] ?? array() ) as $item ) {
				$pid = isset( $item['product_id'] ) ? (int) $item['product_id'] : (int) $item;
				if ( $pid > 0 ) {
					$main_product_ids[] = $pid;
				}
			}

			if ( 1 === count( $main_product_ids ) ) {
				foreach ( (array) ( $args['campaign_settings']['suggested_items'] ?? array() ) as $rule ) {
					if ( 'specific_products' !== sanitize_key( (string) ( $rule['suggested_product_type'] ?? '' ) ) ) {
						continue;
					}

					$suggested_ids = array();
					foreach ( (array) ( $rule['suggested_product_list'] ?? array() ) as $item ) {
						$pid = isset( $item['product_id'] ) ? (int) $item['product_id'] : (int) ( $item['id'] ?? 0 );
						if ( $pid > 0 ) {
							$suggested_ids[] = $pid;
						}
					}

					if ( 1 === count( $suggested_ids ) && $suggested_ids[0] === $main_product_ids[0] ) {
						$product = wc_get_product( $main_product_ids[0] );

						return new \WP_Error(
							'fbt_main_product_only_suggestion',
							sprintf(
								/* translators: %s: product name */
								__( 'The main product "%s" cannot be the only suggested product. Please add at least one different main/suggested product.', 'revenue' ),
								$product ? $product->get_name() : '#' . $main_product_ids[0]
							),
							array( 'status' => 400 )
						);
					}
				}
			}
		}

		return true;
	}

	public function prepare_response( array $campaign ): array {
		$campaign = parent::prepare_response( $campaign );
		$campaign = $this->normalize_product_page_position( $campaign );
		$defaults = $this->get_create_defaults( $campaign );
		$campaign = $this->merge_default_groups(
			$campaign,
			$defaults,
			array( 'campaign_settings', 'design_settings', 'text_settings', 'countdown_settings' )
		);

		$settings = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] )
			? $campaign['campaign_settings']
			: array();
		$helper   = Campaign_Data_Helper::instance();

		$settings                   = Frequently_Bought_Together_Template_Data::strip_main_product_discounts( $settings );
		$settings['products']       = $helper->hydrate_product_rows( (array) ( $settings['products'] ?? array() ) );
		$settings['extra_products'] = (array) ( $settings['extra_products'] ?? array() );

		$settings['suggested_items'] = $this->hydrate_suggested_items_for_response(
			(array) ( $settings['suggested_items'] ?? array() ),
			$helper
		);

		$settings['main_products_required_enabled'] = $this->normalize_bool_flag(
			$settings['main_products_required_enabled'] ?? false
		);
		$settings['offer_on_main_products_enabled'] = $this->normalize_bool_flag(
			$settings['offer_on_main_products_enabled'] ?? false
		);
		$settings['fbt_default_selection']          = $this->normalize_default_selection(
			$settings['fbt_default_selection'] ?? 'all'
		);
		$offer_all                                  = isset( $settings['offer_all'] ) && is_array( $settings['offer_all'] )
			? $settings['offer_all']
			: array();
		$offer_all_fields                           = $helper->normalize_discount_fields(
			(string) ( $offer_all['offer_type'] ?? 'percentage' ),
			$offer_all['offer_value'] ?? 0
		);
		$settings['offer_all']                      = array(
			'offer_value' => $offer_all_fields['value'],
			'offer_type'  => $offer_all_fields['type'],
		);

		$design = isset( $campaign['design_settings'] ) && is_array( $campaign['design_settings'] )
			? $campaign['design_settings']
			: array();
		if ( empty( $design['template_id'] ) && ! empty( $campaign['template_id'] ) ) {
			$design['template_id'] = (string) $campaign['template_id'];
		}
		$campaign['design_settings']              = $design;
		$campaign['campaign_trigger_relation']    = Buy_X_Get_Y_Legacy_Compatibility::sanitize_trigger_relation(
			$campaign['campaign_trigger_relation'] ?? 'or'
		);
		$settings['gift_qualifying_min_quantity'] = max(
			1,
			(int) ( $settings['gift_qualifying_min_quantity'] ?? 1 )
		);
		$settings['pricing_basis']                = Campaign_Pricing_Util::normalize_price_basis(
			$settings['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE
		);

		$campaign['campaign_settings'] = $settings;
		$campaign['display_in_items']  = $helper->hydrate_display_in_items(
			(array) ( $settings['trigger_settings'] ?? array() )
		);

		return $campaign;
	}

	/**
	 * Skip rendering when the box has nothing to offer alongside the main product.
	 *
	 * @param string $placement Placement.
	 * @param array  $campaign  Campaign.
	 * @param string $view_type View type.
	 * @return string
	 */
	public function render_frontend( string $placement, array $campaign, string $view_type = 'inpage' ): string {
		if ( ! is_product() && ! is_cart() && ! is_checkout() ) {
			return '';
		}

		if ( is_order_received_page() && empty( \Revenue\Includes\Runtime\Frontend_Runtime::instance()->get_order_context_product_ids() ) ) {
			return '';
		}

		if ( $this->count_offer_products( $campaign ) < 2 ) {
			return '';
		}

		return parent::render_frontend( $placement, $campaign, $view_type );
	}

	/**
	 * How many ordinary products the rendered box offers.
	 *
	 * @param array $campaign           Campaign payload.
	 * @param int   $context_product_id Product whose page the box is rendered on, 0 to auto-detect.
	 * @return int
	 */
	private function count_offer_products( array $campaign, int $context_product_id = 0 ): int {
		$model = $context_product_id > 0
			? Frequently_Bought_Together_Template_Data::build_for_context( $campaign, $context_product_id )
			: Frequently_Bought_Together_Template_Data::build( $campaign );

		return $this->count_model_offer_products( $model );
	}

	/**
	 * Product count of a built FBT view model.
	 *
	 * @param array $model FBT view model.
	 * @return int
	 */
	private function count_model_offer_products( array $model ): int {
		$settings = isset( $model['campaign_settings'] ) && is_array( $model['campaign_settings'] ) ? $model['campaign_settings'] : array();

		return count( (array) ( $settings['items'] ?? array() ) );
	}

	public function get_valid_placements() {
		return array( 'product_page' );
	}

	/**
	 * Build normalized offer rows for FBT products.
	 *
	 * @param array $args Campaign payload.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_offer_item_rows( array $args ): array {
		$settings = isset( $args['campaign_settings'] ) && is_array( $args['campaign_settings'] ) ? $args['campaign_settings'] : array();
		$products = (array) ( $settings['products'] ?? array() );
		$rows     = array();

		foreach ( $products as $index => $row ) {
			$product_id = (int) ( $row['variation_id'] ?: $row['product_id'] ?: $row['id'] ?: 0 );
			if ( ! $product_id ) {
				continue;
			}

			$rows[] = array(
				'product_id' => $product_id,
				'item_type'  => 'fbt_product',
				'item_order' => (int) ( $row['sort_order'] ?? $index ),
				'quantity'   => (int) ( $row['quantity'] ?? 1 ),
			);
		}

		return $rows;
	}


	/**
	 * Add FBT campaign items to the cart.
	 *
	 * @param array $context Normalized add-to-cart context.
	 * @return mixed|\WP_Error
	 */
	public function add_campaign_to_cart( array $context ) {
		$request        = (array) ( $context['request'] ?? array() );
		$campaign       = (array) ( $context['campaign'] ?? array() );
		$campaign_id    = (string) ( $context['campaign_id'] ?? '' );
		$cart_item_data = (array) ( $context['cart_item_data'] ?? array() );
		$offers         = \Revenue\Includes\Utils\Campaign_Cart_Rules_Util::get_campaign_discount_rules(
			Frequently_Bought_Together_Template_Data::without_main_product_discounts( $campaign )
		);
		$settings       = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] ) ? $campaign['campaign_settings'] : array();
		$required_products = $request['requiredProducts'] ?? array();

		if ( ! is_array( $required_products ) ) {
			$required_products = array( $required_products );
		}

		$required_products = array_filter( array_map( 'absint', $required_products ) );
		$fbt_data          = isset( $request['fbt_data'] ) ? array_map( 'sanitize_text_field', wp_unslash( $request['fbt_data'] ) ) : array();
		$posted_products   = $this->normalize_posted_products( (array) ( $context['posted_products'] ?? array() ), $campaign );

		$main_product_required = false;

		if ( ! empty( $posted_products ) ) {
			$posted_products = $this->resolve_posted_quantities( $posted_products, $campaign, $main_product_required, absint( $request['context_product_id'] ?? 0 ) );
			if ( is_wp_error( $posted_products ) ) {
				return $posted_products;
			}
		}

		$price_basis = Campaign_Pricing_Util::normalize_price_basis( (string) ( $settings['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE ) );

		$status         = false;
		$cart_item_data = array_merge(
			$cart_item_data,
			array(
				'revx_campaign_id'            => $campaign_id,
				'revx_campaign_type'          => $campaign['campaign_type'] ?? '',
				'revx_fbt_required_products'  => $required_products,
				'revx_fbt_data'               => $fbt_data,
				'revx_offer_data'             => $offers,
				'revx_pricing_basis'          => $price_basis,
				'rev_is_free_shipping'        => false,
				'revx_main_products_required' => false,
				'revx_fbt_allow_quantity'     => ! array_key_exists( 'allow_quantity', $settings ) || $this->normalize_bool_flag( $settings['allow_quantity'] ),
			)
		);

		if ( ! empty( $posted_products ) ) {
			$stock_error = $this->validate_batch_stock( $posted_products );
			if ( is_wp_error( $stock_error ) ) {
				return $stock_error;
			}

			$cart_item_data['revx_products_data'] = $posted_products;
			$trigger_keys                         = array();
			$item_keys                            = array();
			$added_keys                           = array();

			foreach ( $posted_products as $posted_product ) {
				$item_cart_data = $cart_item_data;
				$extra_type     = 'main';
				if ( isset( $posted_product['revx_extra_type'] ) && '' !== (string) $posted_product['revx_extra_type'] ) {
					$extra_type = sanitize_key( (string) $posted_product['revx_extra_type'] );
				}
				$item_cart_data['revx_extra_type'] = $extra_type;
				// One offer's worth of this line, to re-derive offers when the main quantity changes.
				$item_cart_data['revx_fbt_base_quantity'] = max( 1, (int) ( $posted_product['base_quantity'] ?? $posted_product['quantity'] ?? 1 ) );

				$status = WC()->cart->add_to_cart(
					$posted_product['product_id'],
					$posted_product['quantity'],
					$posted_product['variation_id'],
					$posted_product['selected_attributes'],
					$item_cart_data
				);

				if ( ! $status ) {
					// A bundle offer is priced as a set, so a partial batch is rolled back.
					foreach ( $added_keys as $added_key ) {
						WC()->cart->remove_cart_item( $added_key );
					}

					return new \WP_Error(
						'fbt_add_to_cart_failed',
						sprintf(
							/* translators: %s: product name. */
							__( '"%s" could not be added to the cart, so the offer was not added.', 'revenue' ),
							$this->describe_posted_product( $posted_product )
						),
						array( 'status' => 400 )
					);
				}

				$added_keys[] = $status;

				// Classify by the frontend's main/suggested tag: every selected ID is posted as a required product (payload.js).
				if ( 'main' === $extra_type ) {
					$trigger_keys[] = $status;
				} else {
					$item_keys[] = $status;
				}
				do_action( 'revenue_item_added_to_cart', $status, $posted_product['product_id'], $campaign_id );
			}

			foreach ( $trigger_keys as $key ) {
				WC()->cart->cart_contents[ $key ]['revx_fbt_all_triggers_key'] = $trigger_keys;
				WC()->cart->cart_contents[ $key ]['revx_fbt_all_items_key']    = $item_keys;
			}
			foreach ( $item_keys as $key ) {
				WC()->cart->cart_contents[ $key ]['revx_fbt_all_triggers_key'] = $trigger_keys;
				WC()->cart->cart_contents[ $key ]['revx_fbt_all_items_key']    = $item_keys;
			}
		} else {
			foreach ( $fbt_data as $pid => $qty ) {
				$status = WC()->cart->add_to_cart( $pid, $qty, 0, array(), $cart_item_data );
				if ( $status ) {
					do_action( 'revenue_item_added_to_cart', $status, $pid, $campaign_id );
				}
			}
		}

		revenue()->increment_campaign_add_to_cart_count( $campaign_id );

		return $status;
	}

	/**
	 * Validate the posted selection against the offer the storefront rendered, and restate quantities.
	 *
	 * The offered set is rebuilt from the template's view model plus the configured rows, so a moved-on suggestion engine can't reject a valid selection.
	 *
	 * @param array $posted_products       Normalized posted products.
	 * @param array $campaign              Campaign payload.
	 * @param bool  $main_product_required Whether a main product must be selected.
	 * @param int   $context_product_id    Product the offer was rendered for, 0 if unknown.
	 * @return array|\WP_Error
	 */
	private function resolve_posted_quantities( array $posted_products, array $campaign, bool $main_product_required, int $context_product_id = 0 ) {
		$offer = $this->build_offered_items_index( $campaign, $posted_products, $context_product_id );

		if ( (int) ( $offer['product_count'] ?? 0 ) < 2 ) {
			return new \WP_Error(
				'fbt_offer_unavailable',
				__( 'This offer is no longer available.', 'revenue' ),
				array( 'status' => 400 )
			);
		}

		$settings       = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] ) ? $campaign['campaign_settings'] : array();
		$resolved       = array();

		foreach ( $posted_products as $posted_product ) {
			$extra_type = sanitize_key( (string) ( $posted_product['revx_extra_type'] ?? 'main' ) );
			$extra_type = '' === $extra_type ? 'main' : $extra_type;

			$offer_quantity = $this->offer_quantity_for( $posted_product, $offer['offer'] );

			if ( null === $offer_quantity ) {
				return new \WP_Error(
					'fbt_product_not_offered',
					sprintf(
						/* translators: %s: product name. */
						__( '"%s" is not part of this offer.', 'revenue' ),
						$this->describe_posted_product( $posted_product )
					),
					array( 'status' => 400 )
				);
			}

			$posted_product['quantity'] = $offer_quantity;

			$posted_product['base_quantity']   = $offer_quantity;
			$posted_product['revx_extra_type'] = $extra_type;

			$resolved[] = $posted_product;
		}

		return $resolved;
	}

	/**
	 * Build the set of products this campaign may add, keyed by product ID.
	 *
	 * @param array $campaign        Campaign payload.
	 * @param array $posted_products Normalized posted products.
	 * @param int   $context_product_id Product the offer was rendered for, 0 if unknown.
	 * @return array{offer: array<int,int>, extra: array<int,int>}
	 */
	private function build_offered_items_index( array $campaign, array $posted_products, int $context_product_id = 0 ): array {
		$settings = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] ) ? $campaign['campaign_settings'] : array();

		$offer_rows = (array) ( $settings['products'] ?? array() );

		foreach ( (array) ( $settings['suggested_items'] ?? array() ) as $rule ) {
			foreach ( (array) ( $rule['suggested_product_list'] ?? array() ) as $suggested ) {
				$offer_rows[] = $suggested;
			}
		}

		$model          = Frequently_Bought_Together_Template_Data::build_for_context(
			$campaign,
			$context_product_id > 0 ? $context_product_id : $this->resolve_context_product_id( $posted_products )
		);
		$model_settings = (array) ( $model['campaign_settings'] ?? array() );

		$offer_rows = array_merge( $offer_rows, (array) ( $model_settings['items'] ?? array() ) );

		return array(
			'offer'         => $this->collect_offer_quantities( $offer_rows ),
			'extra'         => array(),
			'product_count' => $this->count_model_offer_products( $model ),
		);
	}

	/**
	 * The product whose page the offer was rendered on, as far as the posted selection shows.
	 *
	 * @param array $posted_products Normalized posted products.
	 * @return int
	 */
	private function resolve_context_product_id( array $posted_products ): int {
		foreach ( $posted_products as $posted_product ) {
			if ( 'main' !== sanitize_key( (string) ( $posted_product['revx_extra_type'] ?? 'main' ) ) ) {
				continue;
			}
			$product_id = (int) ( $posted_product['product_id'] ?? 0 );
			if ( $product_id > 0 ) {
				return $product_id;
			}
		}

		return (int) ( $posted_products[0]['product_id'] ?? 0 );
	}

	/**
	 * Flatten offer rows into product ID => configured quantity, parents included.
	 *
	 * @param array $rows Offer or gift rows.
	 * @return array<int,int>
	 */
	private function collect_offer_quantities( array $rows ): array {
		$quantities = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$quantity = max( 1, (int) ( $row['quantity'] ?? 1 ) );

			foreach ( array( (int) ( $row['product_id'] ?? $row['id'] ?? 0 ), (int) ( $row['variation_id'] ?? 0 ) ) as $id ) {
				if ( $id <= 0 ) {
					continue;
				}

				$quantities[ $id ] = max( (int) ( $quantities[ $id ] ?? 0 ), $quantity );

				// A row may be stored as a variation while the storefront posts its parent.
				$product = wc_get_product( $id );
				if ( $product && $product->is_type( 'variation' ) ) {
					$parent_id = (int) $product->get_parent_id();
					if ( $parent_id > 0 ) {
						$quantities[ $parent_id ] = max( (int) ( $quantities[ $parent_id ] ?? 0 ), $quantity );
					}
				}
			}
		}

		return $quantities;
	}

	/**
	 * Configured quantity for a posted row, or null when it was never offered.
	 *
	 * @param array           $posted_product Normalized posted product.
	 * @param array<int,int>  $quantities     Offered product ID => quantity.
	 * @return int|null
	 */
	private function offer_quantity_for( array $posted_product, array $quantities ): ?int {
		$variation_id = (int) ( $posted_product['variation_id'] ?? 0 );
		$product_id   = (int) ( $posted_product['product_id'] ?? 0 );

		foreach ( array( $variation_id, $product_id ) as $id ) {
			if ( $id > 0 && isset( $quantities[ $id ] ) ) {
				return (int) $quantities[ $id ];
			}
		}

		if ( $variation_id > 0 ) {
			$variation = wc_get_product( $variation_id );
			if ( $variation && $variation->is_type( 'variation' ) ) {
				$parent_id = (int) $variation->get_parent_id();
				if ( $parent_id > 0 && isset( $quantities[ $parent_id ] ) ) {
					return (int) $quantities[ $parent_id ];
				}
			}
		}

		return null;
	}

	/**
	 * Reject the whole batch if any line cannot be fulfilled.
	 *
	 * WooCommerce checks stock per line, so a failing gift would leave a half-added offer.
	 *
	 * @param array $posted_products Resolved posted products.
	 * @return \WP_Error|null
	 */
	private function validate_batch_stock( array $posted_products ) {
		$wanted = array();
		foreach ( $posted_products as $posted_product ) {
			$id = (int) ( $posted_product['variation_id'] ?? 0 );
			if ( $id <= 0 ) {
				$id = (int) ( $posted_product['product_id'] ?? 0 );
			}
			if ( $id <= 0 ) {
				continue;
			}
			$wanted[ $id ] = (int) ( $wanted[ $id ] ?? 0 ) + max( 1, (int) ( $posted_product['quantity'] ?? 1 ) );
		}

		foreach ( $posted_products as $posted_product ) {
			$id = (int) ( $posted_product['variation_id'] ?? 0 );
			if ( $id <= 0 ) {
				$id = (int) ( $posted_product['product_id'] ?? 0 );
			}

			$product = $id > 0 ? wc_get_product( $id ) : null;
			$reason  = '';

			if ( ! $product instanceof \WC_Product ) {
				$reason = 'missing';
			} elseif ( ! $product->is_purchasable() ) {
				$reason = 'unpurchasable';
			} elseif ( ! $product->is_in_stock() || ! $product->has_enough_stock( (int) ( $wanted[ $id ] ?? 1 ) ) ) {
				$reason = 'stock';
			}

			if ( '' === $reason ) {
				continue;
			}

			if ( 'stock' === $reason ) {
				/* translators: %s: product name. */
				$message = __( '"%s" does not have enough stock for this offer.', 'revenue' );
			} else {
				/* translators: %s: product name. */
				$message = __( '"%s" is not available right now, so the offer was not added.', 'revenue' );
			}

			return new \WP_Error(
				'fbt_product_unavailable',
				sprintf( $message, $this->describe_posted_product( $posted_product ) ),
				array( 'status' => 400 )
			);
		}

		return null;
	}

	/**
	 * Shopper-facing name for a posted row.
	 *
	 * @param array $posted_product Normalized posted product.
	 * @return string
	 */
	private function describe_posted_product( array $posted_product ): string {
		$id = (int) ( $posted_product['variation_id'] ?? 0 );
		if ( $id <= 0 ) {
			$id = (int) ( $posted_product['product_id'] ?? 0 );
		}

		$product = $id > 0 ? wc_get_product( $id ) : null;

		return $product instanceof \WC_Product ? $product->get_name() : __( 'Selected product', 'revenue' );
	}

	/**
	 * Cart line unit price, with the regular price struck through.
	 *
	 * Reads the offered price from the product object, so there is one copy of the discount math.
	 *
	 * @param string $subtotal  Default price HTML.
	 * @param array  $cart_item Cart item.
	 * @return string
	 */
	public function cart_item_price( $subtotal, $cart_item ) {
		if ( ! isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			return $subtotal;
		}

		if ( ! isset( $cart_item['data'] ) || ! $cart_item['data'] instanceof \WC_Product ) {
			return $subtotal;
		}

		$campaign = revenue()->get_campaign_data( (int) $cart_item['revx_campaign_id'] );
		if ( is_array( $campaign ) && ! Campaign_Service::instance()->is_campaign_eligible( $campaign ) ) {
			return $subtotal;
		}
		$settings    = is_array( $campaign['campaign_settings'] ?? null ) ? $campaign['campaign_settings'] : array();
		$price_basis = Campaign_Pricing_Util::normalize_price_basis(
			(string) ( $cart_item['revx_pricing_basis'] ?? $settings['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE )
		);

		$compare_at = Campaign_Pricing_Util::resolve_compare_at_price( $cart_item, $price_basis );
		$offered    = (float) $cart_item['data']->get_price();

		// Compare-at is in store base currency, the offered price is already read through the switcher.
		return Campaign_Pricing_Util::format_cart_item_price_html(
			$cart_item['data'],
			Currency_Switcher_Manager::convert_price( $compare_at ),
			$offered
		);
	}

	/**
	 * Apply FBT pricing rules in cart runtime pipeline.
	 *
	 * @param \WC_Cart $cart Cart instance.
	 * @param array    $campaign Campaign payload.
	 * @return void
	 */
	public function apply_cart_rules( \WC_Cart $cart, array $campaign ) {
		$campaign_id = (int) ( $campaign['id'] ?? 0 );
		if ( $campaign_id <= 0 ) {
			return;
		}

		$settings    = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] ) ? $campaign['campaign_settings'] : array();
		$price_basis = Campaign_Pricing_Util::normalize_price_basis( (string) ( $settings['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE ) );
		$offers      = \Revenue\Includes\Utils\Campaign_Cart_Rules_Util::get_campaign_discount_rules(
			Frequently_Bought_Together_Template_Data::without_main_product_discounts( $campaign )
		);

		foreach ( $cart->get_cart() as $key => $item ) {
			if ( (int) ( $item['revx_campaign_id'] ?? 0 ) !== $campaign_id ) {
				continue;
			}
			if ( (string) ( $item['revx_campaign_type'] ?? '' ) !== $this->get_type() ) {
				continue;
			}

			$item          = Campaign_Pricing_Util::save_pre_discount_prices( $cart, $key, $item, true );
			$offered_price = $this->calculate_item_discounted_price( $item, $offers, 0, 1, $price_basis, $campaign );
			$compare_at    = Campaign_Pricing_Util::resolve_compare_at_price( $item, $price_basis );

			if ( isset( $item['data'] ) && $item['data'] instanceof \WC_Product ) {
				Campaign_Pricing_Util::apply_cart_product_prices( $item['data'], $offered_price, $compare_at );

				if ( isset( $cart->cart_contents[ $key ]['data'] ) ) {
					Campaign_Pricing_Util::apply_cart_product_prices( $cart->cart_contents[ $key ]['data'], $offered_price, $compare_at );
				}
			}
		}
	}

	/**
	 * Calculate the discounted price for a cart item in FBT.
	 *
	 * @param array  $cart_item         Cart item data.
	 * @param array  $offers            Campaign discount rules.
	 * @param int    $main_products_qty Combined quantity of main products in cart.
	 * @param int    $gift_min_qty      Qualifying quantity for free gifts.
	 * @param string $price_basis       Pricing basis (active_price or regular_price).
	 * @param array  $campaign          Campaign details.
	 * @param bool   $main_present      Whether a required main/trigger product is still in the cart.
	 * @return float
	 */
	public function calculate_item_discounted_price( array $cart_item, array $offers, int $main_products_qty, int $gift_min_qty, string $price_basis, array $campaign, bool $main_present = true ): float {
		// The cart baseline is in store base currency, so fixed amounts must stay unconverted too.
		return (float) Currency_Switcher_Manager::in_base_domain(
			function () use ( $cart_item, $offers, $main_products_qty, $gift_min_qty, $price_basis, $campaign, $main_present ) {
				return $this->compute_item_discounted_price( $cart_item, $offers, $main_products_qty, $gift_min_qty, $price_basis, $campaign, $main_present );
			}
		);
	}

	/**
	 * Pricing for one FBT cart item. Wrapped by calculate_item_discounted_price().
	 *
	 * @param array  $cart_item         Cart item data.
	 * @param array  $offers            Campaign discount rules.
	 * @param int    $main_products_qty Combined quantity of main products in cart.
	 * @param int    $gift_min_qty      Qualifying quantity for free gifts.
	 * @param string $price_basis       Pricing basis.
	 * @param array  $campaign          Campaign details.
	 * @param bool   $main_present      Whether a required main product is still in the cart.
	 * @return float
	 */
	private function compute_item_discounted_price( array $cart_item, array $offers, int $main_products_qty, int $gift_min_qty, string $price_basis, array $campaign, bool $main_present ): float {
		$resolved = apply_filters( 'revenue_fbt_cart_item_price', null, $cart_item, $offers, $main_products_qty, $gift_min_qty, $price_basis, $campaign, $main_present );
		if ( null !== $resolved ) {
			return (float) $resolved;
		}

		$base_price             = Campaign_Pricing_Util::resolve_campaign_base_price( $cart_item, $price_basis );
		$product_id             = (int) ( $cart_item['product_id'] ?? 0 );
		$variation_id           = (int) ( $cart_item['variation_id'] ?? 0 );
		$quantity               = max( 1, (int) ( $cart_item['quantity'] ?? 1 ) );
		$campaign_line_quantity = 1;
		$offer_type             = '';
		$offer_value            = 0.0;
		$rule_found             = false;

		foreach ( $offers as $offer ) {
			if ( 'free' === ( $offer['type'] ?? '' ) ) {
				continue;
			}

			if ( ! \Revenue\Includes\Utils\Campaign_Cart_Rules_Util::discount_rule_applies_to_product( $offer, $product_id, $variation_id ) ) {
				continue;
			}

			if ( (int) ( $offer['quantity'] ?? 1 ) > $quantity ) {
				continue;
			}

			$campaign_line_quantity = max( 1, (int) ( $offer['quantity'] ?? 1 ) );
			$candidate_type         = (string) ( $offer['type'] ?? '' );
			$candidate_value        = (float) ( $offer['value'] ?? 0 );

			if (
				'no_discount' === $candidate_type ||
				Campaign_Pricing_Util::is_discount_active( $candidate_type, $candidate_value )
			) {
				$offer_type  = $candidate_type;
				$offer_value = $candidate_value;
				$rule_found  = true;
			}
		}

		$settings  = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] ) ? $campaign['campaign_settings'] : array();
		$offer_all = isset( $settings['offer_all'] ) && is_array( $settings['offer_all'] ) ? $settings['offer_all'] : array();

		if (
			( ! $rule_found || 'no_discount' === $offer_type ) &&
			'main' !== ( $cart_item['revx_extra_type'] ?? 'main' )
		) {
			$global_type  = sanitize_key( (string) ( $offer_all['offer_type'] ?? 'percentage' ) );
			$global_value = (float) ( $offer_all['offer_value'] ?? 0 );

			if ( Campaign_Pricing_Util::is_discount_active( $global_type, $global_value ) ) {
				$offer_type  = $global_type;
				$offer_value = $global_value;

				if ( ! $rule_found ) {
					foreach ( (array) ( $settings['products'] ?? array() ) as $row ) {
						if ( (int) ( $row['product_id'] ?? $row['id'] ?? 0 ) === $product_id ) {
							$campaign_line_quantity = max( 1, (int) ( $row['quantity'] ?? 1 ) );
							break;
						}
					}
				}
			}
		}

		if ( ! Campaign_Pricing_Util::is_discount_active( $offer_type, $offer_value ) ) {
			return $base_price;
		}

		return Campaign_Pricing_Util::calculate_unit_price_after_discount(
			$base_price,
			$quantity,
			$campaign_line_quantity,
			$offer_type,
			$offer_value
		);
	}

	/**
	 * Normalize posted products, resolving wildcards/variations.
	 *
	 * @param array $posted_products Posted products.
	 * @param array $campaign        Campaign payload.
	 * @return array
	 */
	public function normalize_posted_products( array $posted_products, array $campaign ): array {
		$normalized = \Revenue\Includes\Utils\Campaign_Cart_Rules_Util::normalize_posted_products( $posted_products );

		foreach ( $normalized as $key => &$item ) {
			if ( isset( $posted_products[ $key ]['revx_extra_type'] ) ) {
				$item['revx_extra_type'] = sanitize_key( $posted_products[ $key ]['revx_extra_type'] );
			} elseif ( isset( $posted_products[ $key ]['extra_product_type'] ) ) {
				$item['revx_extra_type'] = sanitize_key( $posted_products[ $key ]['extra_product_type'] );
			}

			if ( $item['product_id'] > 0 && $item['variation_id'] <= 0 && ! empty( $item['selected_attributes'] ) ) {
				$product = wc_get_product( $item['product_id'] );
				if ( $product && $product->is_type( 'variable' ) ) {
					$resolved_var_id = $this->resolve_posted_variation_id( $product, $item['selected_attributes'] );
					if ( $resolved_var_id > 0 ) {
						$item['variation_id'] = $resolved_var_id;
					}
				}
			}
		}
		unset( $item );

		return $normalized;
	}

	/**
	 * Resolve a variable product variation ID from posted attributes.
	 *
	 * @param \WC_Product $product Variable product.
	 * @param array       $variation_attributes Posted variation attributes.
	 * @return int
	 */
	private function resolve_posted_variation_id( \WC_Product $product, array $variation_attributes ): int {
		if ( ! $product->is_type( 'variable' ) || empty( $variation_attributes ) ) {
			return 0;
		}

		$sanitized_attributes = array();
		foreach ( $variation_attributes as $attribute_key => $attribute_value ) {
			$attribute_key = wc_clean( (string) $attribute_key );
			if ( '' === $attribute_key ) {
				continue;
			}

			if ( 0 !== strpos( $attribute_key, 'attribute_' ) ) {
				$attribute_key = 'attribute_' . ltrim( $attribute_key, '_' );
			}

			$sanitized_attributes[ $attribute_key ] = wc_clean( wp_unslash( (string) $attribute_value ) );
		}

		if ( empty( $sanitized_attributes ) ) {
			return 0;
		}

		$data_store = \WC_Data_Store::load( 'product' );
		if ( ! $data_store || ! is_callable( array( $data_store, 'find_matching_product_variation' ) ) ) {
			return 0;
		}

		$variation_id = (int) $data_store->find_matching_product_variation( $product, $sanitized_attributes );
		if ( $variation_id > 0 ) {
			return $variation_id;
		}

		// Fallback matcher for edge cases where data-store matching fails due key/value normalization drift.
		foreach ( (array) $product->get_available_variations() as $variation_row ) {
			$candidate_id = (int) ( $variation_row['variation_id'] ?? 0 );
			if ( $candidate_id <= 0 ) {
				continue;
			}

			$candidate_attrs = is_array( $variation_row['attributes'] ?? null ) ? (array) $variation_row['attributes'] : array();
			$all_match       = true;
			foreach ( $sanitized_attributes as $posted_key => $posted_value ) {
				$posted_value = (string) $posted_value;
				if ( '' === $posted_value ) {
					continue;
				}

				$candidate_value = (string) ( $candidate_attrs[ $posted_key ] ?? '' );
				if ( '' === $candidate_value ) {
					continue; // Wildcard matches any posted value
				}

				if ( sanitize_title( $candidate_value ) !== sanitize_title( $posted_value ) ) {
					$all_match = false;
					break;
				}
			}

			if ( $all_match ) {
				return $candidate_id;
			}
		}

		return 0;
	}

	/**
	 * Normalize and hydrate suggested_items for API/builder responses.
	 *
	 * @param array                     $items  Raw suggested_items rows.
	 * @param Campaign_Data_Helper|null $helper Optional helper instance.
	 * @return array
	 */
	private function hydrate_suggested_items_for_response( array $items, ?Campaign_Data_Helper $helper = null ): array {
		$helper     = $helper ?? Campaign_Data_Helper::instance();
		$normalized = $this->normalize_suggested_items( $items );

		foreach ( $normalized as $index => $rule ) {
			if ( 'specific_products' !== ( $rule['suggested_product_type'] ?? '' ) ) {
				continue;
			}

			$list = (array) ( $rule['suggested_product_list'] ?? array() );
			if ( empty( $list ) ) {
				continue;
			}

			$normalized[ $index ]['suggested_product_list'] = $helper->hydrate_product_rows( $list, false );
		}

		return $normalized;
	}

	/**
	 * Normalize a suggested_items array, sanitizing each rule's per-rule fields.
	 *
	 * @param array $items Raw suggested_items array from request.
	 * @return array Normalized array.
	 */
	private function normalize_suggested_items( array $items ): array {
		$normalized = array();

		foreach ( $items as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}

			$type = sanitize_key( (string) ( $rule['suggested_product_type'] ?? $rule['suggestion_type'] ?? '' ) );
			if ( '' === $type ) {
				continue;
			}

			$entry = array(
				'id'                     => (int) ( $rule['id'] ?? 0 ),
				'suggested_product_type' => $type,
				'suggestion_type'        => $type, // backward compatibility
				'limit'                  => 1,
				'min_co_orders'          => 2,
				'sort_order'             => (int) ( $rule['sort_order'] ?? 0 ), // backward compatibility
			);

			// Preserve the explicit product list for specific_products type.
			if ( 'specific_products' === $type ) {
				$entry['suggested_product_list'] = array_values(
					array_filter(
						(array) ( $rule['suggested_product_list'] ?? array() ),
						'is_array'
					)
				);
			}

			$normalized[] = $entry;
		}

		return $normalized;
	}

	private function normalize_bool_flag( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return (int) $value === 1;
		}

		if ( is_string( $value ) ) {
			$normalized = strtolower( trim( $value ) );
			return in_array( $normalized, array( '1', 'true', 'yes', 'on' ), true );
		}

		return false;
	}

	private function normalize_default_selection( $value ): string {
		$value = sanitize_key( (string) $value );

		return 'single' === $value ? 'single' : 'all';
	}

}