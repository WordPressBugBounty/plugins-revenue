<?php
/**
 * Volume discount campaign adapter.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Campaigns\Types;

use Revenue\Includes\Campaigns\Abstract_Campaign;
use Revenue\Includes\Campaigns\Campaign_Data_Helper;
use Revenue\Includes\Campaigns\Interfaces\Cart_Add_To_Cart_Handler;
use Revenue\Includes\Extensions\Volume_Offer_Types\Offers;
use Revenue\Includes\Integrations\Currency\Currency_Switcher_Manager;
use Revenue\Includes\Integrations\Legacy\Volume_Legacy_Compatibility;
use Revenue\Includes\Services\Campaign_Service;
use Revenue\Includes\Traits\SingletonTrait;
use Revenue\Includes\Utils\Campaign_Pricing_Util;
use Revenue\Includes\Utils\Legacy\Campaign_Compatibility;
use Revenue\Includes\Utils\Volume_Tier_Pricing;

defined( 'ABSPATH' ) || exit;

/**
 * Free Volume Discount campaign adapter.
 */
class Volume_Discount_Campaign extends Abstract_Campaign implements Cart_Add_To_Cart_Handler {

	use SingletonTrait;

	public function get_type() {
		return 'volume_discount';
	}

	public function init() {
		add_filter(
			'revenue_volume_discount_template_view_model',
			array( Volume_Legacy_Compatibility::class, 'adjust_volume_view_model' ),
			10,
			2
		);

		add_filter(
			"revenue_campaign_{$this->get_type()}_cart_item_price",
			array( $this, 'cart_item_price' ),
			9999,
			2
		);
	}

	public function get_create_defaults( array $args = array() ): array {
		$template_id = (string) ( $args['template_id'] ?? '' );
		$defaults    = parent::get_create_defaults( $args );
		$offer_type  = self::resolve_offer_type_from_template_id( $template_id );

		$defaults['campaign_settings'] = array(
			'products'               => array(),
			'trigger_settings'       => array(
				'trigger_type'                => 'specific_products',
				'trigger_ids'                 => array(),
				'trigger_exclude_product_ids' => array(),
			),
			'tiers'                  => $this->get_default_tiers( $offer_type ),
			'selectedOfferType'      => $offer_type,
			'extra_products_type'    => 'none',
			'extra_products'         => array(),
			'free_shipping_enabled'  => false,
			'volume_gift_timer'      => 0,
			'layout_mode'            => 'card',
			'pricing_basis'          => Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE,
			'skip_add_to_cart'       => false,
			'disable_coupon_field'   => false,
			'show_price_per_product' => false,
			'css_class'              => '',
			'css_id'                 => '',
		);

		$defaults['countdown_settings'] = array(
			'enabled'          => false,
			'duration_minutes' => 0,
			'message'          => '',
		);

		$defaults['text_settings'] = array(
			'heading'                  => __( 'Buy More, Save More', 'revenue' ),
			'subheading'               => '',
			'button_text'              => __( 'Add to Cart', 'revenue' ),
			'badge_text'               => __( 'Save {discount_value}', 'revenue' ),
			'countdown_message'        => '',
			'price_per_product_suffix' => __( '/each', 'revenue' ),
			'free_shipping_message'    => '',
			'free_gift_heading'        => '',
		);

		$defaults['selectedOfferType'] = $this->build_selected_offer_type_payload( $offer_type );

		return $defaults;
	}

	private function get_default_tiers( string $offer_type ): array {
		$tiers      = array();
		$quantities = array( 1, 2, 4 );

		for ( $index = 0; $index < 3; ++$index ) {
			$quantity = $quantities[ $index ];

			$tier = array(
				'id'                  => $index + 1,
				'sort_order'          => $index,
				'discount_type'       => 'percentage',
				'discount_value'      => $index > 0 ? 10 : 0,
				'title'               => 'Buy {qty}',
				'subtitle'            => '',
				'badge'               => '',
				'quantityMin'         => $quantity,
				'quantityMax'         => $quantity,
				'mixedOfferType'      => $offer_type,
				'extra_products_type' => 'none',
				'extra_products'      => array(),
				'isDefault'           => 1 === $index,
				'isDisplayImage'      => false,
				'image'               => null,
				'isFreeShipping'      => false,
				'canBuyExtraItems'     => false,
			);

			if ( 'range' === $offer_type ) {
				$tier['quantityMin']    = 0 === $index ? 2 : 1 + ( $index * 4 );
				$tier['quantityMax']    = 4 + ( $index * 4 );
				$tier['title']          = 'Buy {qty} Products';
				$tier['discount_value'] = 10;
			}

			$tiers[] = $tier;
		}

		return $tiers;
	}

	public static function resolve_layout_mode_for_template( string $template_id ): string {
		return 'card';
	}

	public static function resolve_offer_type_from_template_id( string $template_id ): string {
		return 'range_quantity_discount' === sanitize_key( $template_id )
			? 'range'
			: 'classic';
	}

	private function build_selected_offer_type_payload( string $offer_type ): array {
		$titles = array(
			'classic'     => __( 'Classic Volume Offer', 'revenue' ),
			'range'       => __( 'Bulk/Range Quantity', 'revenue' ),
			'buy_x_get_y' => __( 'Buy X, Get Y Free', 'revenue' ),
			'mixed'       => __( 'Mixed Volume Offer', 'revenue' ),
		);

		return array(
			'value' => $offer_type,
			'title' => $titles[ $offer_type ] ?? $titles['classic'],
		);
	}

	public function normalize_args( $args, $is_update = false ) {
		$was_legacy = $is_update && ! Campaign_Compatibility::is_native_v3_campaign(
			array(
				'campaign_version' => $args[ Campaign_Service::STORED_CAMPAIGN_VERSION ] ?? '',
			)
		);
		$edits_campaign = ! empty( $args[ Campaign_Service::SAVE_CARRIES_SETTINGS ] );

		// Capture saved offer identity before unavailable runtime defaults are merged.
		$editor_offer_type = apply_filters(
			'revenue_volume_discount_editor_offer_type',
			null,
			$args,
			is_array( $args['campaign_settings'] ?? null ) ? $args['campaign_settings'] : array()
		);

		$args     = parent::normalize_args( $args, $is_update );
		$defaults = $this->get_create_defaults( $args );

		$args = $this->merge_default_groups(
			$args,
			$defaults,
			array( 'campaign_settings', 'design_settings', 'text_settings', 'countdown_settings' )
		);

		$helper = Campaign_Data_Helper::instance();

		$args['campaign_settings']['products'] = $helper->normalize_product_rows(
			$args['campaign_settings']['products'] ?? array(),
			true
		);
		$args['campaign_settings']['tiers'] = $this->normalize_tiers_for_storage(
			(array) ( $args['campaign_settings']['tiers'] ?? array() )
		);

		if ( empty( $args['campaign_settings']['layout_mode'] ) ) {
			$args['campaign_settings']['layout_mode'] = 'card';
		}

		$args['campaign_settings']['pricing_basis'] = Campaign_Pricing_Util::normalize_price_basis(
			(string) ( $args['campaign_settings']['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE )
		);

		$offer_type = in_array( $editor_offer_type, array( 'classic', 'range', 'buy_x_get_y', 'mixed' ), true )
			? $editor_offer_type
			: self::resolve_campaign_offer_type( $args, $args['campaign_settings'] );

		$args['campaign_settings']['selectedOfferType'] = $offer_type;
		$args['selectedOfferType']                      = $this->build_selected_offer_type_payload( $offer_type );

		if ( $was_legacy ) {
			if ( $edits_campaign ) {
				$settings = (array) ( $args['placement_settings']['product_page'] ?? array() );

				$settings['display_style']   = 'inpage';
				$settings['inpage_position'] = 'before_add_to_cart_quantity';
				$settings['position']        = 'before_add_to_cart_quantity';
				$settings['popup_trigger']   = '';

				$args['campaign_placement'] = 'product_page';
				$args['placement_settings'] = array(
					'product_page' => $settings,
				);
				$args['campaign_version'] = REVENUE_VER;

				unset( $args['is_legacy'] );
			} else {
				unset( $args['campaign_version'] );
			}
		}

		return $args;
	}

	private function normalize_tiers_for_storage( array $tiers ): array {
		$normalized = array();

		foreach ( array_values( $tiers ) as $index => $tier ) {
			if ( ! is_array( $tier ) ) {
				continue;
			}

			if ( 'fixed' === ( $tier['mixedOfferType'] ?? '' ) ) {
				$tier['mixedOfferType'] = 'classic';
			}

			$tier['sort_order'] = (int) ( $tier['sort_order'] ?? $index );
			$normalized[]      = $tier;
		}

		return $normalized;
	}

	public function prepare_response( array $campaign ): array {
		$campaign = parent::prepare_response( $campaign );

		$editor_offer_type = apply_filters(
			'revenue_volume_discount_editor_offer_type',
			null,
			$campaign,
			is_array( $campaign['campaign_settings'] ?? null ) ? $campaign['campaign_settings'] : array()
		);

		$defaults = $this->get_create_defaults( $campaign );

		$campaign = $this->merge_default_groups(
			$campaign,
			$defaults,
			array( 'campaign_settings', 'design_settings', 'text_settings', 'countdown_settings' )
		);

		$settings = is_array( $campaign['campaign_settings'] ?? null )
			? $campaign['campaign_settings']
			: array();

		if ( empty( $settings['tiers'] ) || ! is_array( $settings['tiers'] ) ) {
			$settings['tiers'] = $defaults['campaign_settings']['tiers'];
		}

		$helper = Campaign_Data_Helper::instance();

		$settings['products'] = $helper->hydrate_product_rows(
			(array) ( $settings['products'] ?? array() ),
			true
		);
		$settings['tiers'] = $this->normalize_tiers_for_response(
			(array) $settings['tiers'],
			$helper
		);

		$campaign['campaign_settings'] = $settings;

		$design_settings = is_array( $campaign['design_settings'] ?? null )
			? $campaign['design_settings']
			: array();

		if ( empty( $design_settings['template_id'] ) && ! empty( $campaign['template_id'] ) ) {
			$design_settings['template_id'] = sanitize_key( (string) $campaign['template_id'] );
		}

		$campaign['design_settings'] = $design_settings;
		$offer_type = in_array( $editor_offer_type, array( 'classic', 'range', 'buy_x_get_y', 'mixed' ), true )
			? $editor_offer_type
			: self::resolve_campaign_offer_type( $campaign, $settings );

		$campaign['selectedOfferType'] = $this->build_selected_offer_type_payload( $offer_type );

		$campaign['display_in_items'] = $helper->hydrate_display_in_items(
			(array) ( $settings['trigger_settings'] ?? array() )
		);

		$campaign['campaign_trigger_categories'] = array();
		$trigger_type = $campaign['campaign_trigger_type'] ?? '';

		if ( 'specific_products' === $trigger_type ) {
			$campaign['campaign_trigger_items'] = (array) ( $campaign['display_in_items']['products'] ?? array() );

			foreach ( $campaign['campaign_trigger_items'] as &$item ) {
				if ( isset( $item['id'] ) && ! isset( $item['item_id'] ) ) {
					$item['item_id'] = $item['id'];
				}
			}
			unset( $item );
		} elseif ( 'product_categories' === $trigger_type ) {
			$campaign['campaign_trigger_categories'] = (array) ( $campaign['display_in_items']['categories'] ?? array() );

			foreach ( $campaign['campaign_trigger_categories'] as &$item ) {
				if ( isset( $item['id'] ) && ! isset( $item['item_id'] ) ) {
					$item['item_id'] = $item['id'];
				}
			}
			unset( $item );
		}

		return $campaign;
	}

	private function normalize_tiers_for_response( array $tiers, Campaign_Data_Helper $helper ): array {
		$normalized = array();
		$used_ids   = array();

		foreach ( array_values( $tiers ) as $index => $tier ) {
			if ( ! is_array( $tier ) ) {
				continue;
			}

			if ( 'fixed' === ( $tier['mixedOfferType'] ?? '' ) ) {
				$tier['mixedOfferType'] = 'classic';
			}

			$tier_id = absint( $tier['id'] ?? 0 );

			if ( ! $tier_id || in_array( $tier_id, $used_ids, true ) ) {
				$tier_id = $index + 1;

				while ( in_array( $tier_id, $used_ids, true ) ) {
					++$tier_id;
				}
			}

			$used_ids[] = $tier_id;

			$discount_fields = $helper->normalize_discount_fields(
				(string) ( $tier['discount_type'] ?? $tier['type'] ?? 'percentage' ),
				$tier['discount_value'] ?? $tier['value'] ?? 0
			);

			$normalized[] = array_merge(
				$tier,
				array(
					'id'             => $tier_id,
					'sort_order'     => (int) ( $tier['sort_order'] ?? $index ),
					'discount_type'  => $discount_fields['type'],
					'discount_value' => $discount_fields['value'],
				)
			);
		}

		if ( empty( $normalized ) ) {
			$normalized[] = array(
				'id'             => 1,
				'sort_order'     => 0,
				'discount_type'  => 'percentage',
				'discount_value' => 0,
				'quantityMin'    => 1,
				'quantityMax'    => 1,
				'title'          => '',
			);
		}

		return $normalized;
	}

	public function validate_args( $args ) {
		$parent_validation = parent::validate_args( $args );

		if ( is_wp_error( $parent_validation ) ) {
			return $parent_validation;
		}

		if ( ! $this->should_validate( (array) $args ) ) {
			return true;
		}

		$settings = is_array( $args['campaign_settings'] ?? null )
			? $args['campaign_settings']
			: array();
		$tiers = array_values(
			array_filter( (array) ( $settings['tiers'] ?? array() ), 'is_array' )
		);

		if ( count( $tiers ) < 2 ) {
			return true;
		}

		$offer_type = self::resolve_campaign_offer_type( (array) $args, $settings );
		$previous   = null;

		foreach ( $tiers as $index => $tier ) {
			$position = $index + 1;
			$bounds   = Volume_Tier_Pricing::get_tier_qty_bounds( $tier, $offer_type );
			$raw_min  = (int) ( $tier['quantityMin'] ?? $tier['min_quantity'] ?? 0 );
			$raw_max  = (int) ( $tier['quantityMax'] ?? $tier['max_quantity'] ?? 0 );

			if ( $raw_min > 0 && $raw_max > 0 && $raw_max < $raw_min ) {
				return new \WP_Error(
					'volume_tier_invalid_range',
					sprintf(
						/* translators: %d: tier position in the list. */
						__( 'Tier %d: the maximum quantity cannot be lower than the minimum quantity.', 'revenue' ),
						$position
					)
				);
			}

			if ( null !== $previous ) {
				if ( $bounds['min'] < $previous['min'] ) {
					return new \WP_Error(
						'volume_tier_out_of_order',
						sprintf(
							/* translators: 1: tier position, 2: previous tier position. */
							__( 'Tier %1$d starts at a lower quantity than tier %2$d. Sort the tiers from the smallest quantity to the largest, the list order decides which tier a shopper gets.', 'revenue' ),
							$position,
							$previous['position']
						)
					);
				}

				if ( $bounds['min'] <= $previous['max'] ) {
					return new \WP_Error(
						'volume_tier_overlap',
						sprintf(
							/* translators: 1: previous tier, 2: current tier, 3: overlapping quantity. */
							__( 'Tier %1$d and tier %2$d both cover quantity %3$d. Give every tier its own quantity range.', 'revenue' ),
							$previous['position'],
							$position,
							$bounds['min']
						)
					);
				}
			}

			$previous = array(
				'position' => $position,
				'min'      => $bounds['min'],
				'max'      => $bounds['max'],
			);
		}

		return true;
	}

	public function get_owned_display_product_rows( array $campaign ): array {
		$settings = is_array( $campaign['campaign_settings'] ?? null )
			? $campaign['campaign_settings']
			: array();

		return (array) ( $settings['products'] ?? array() );
	}

	public function get_offer_item_rows( array $args ): array {
		return array();
	}

	protected function cart_get_campaign_discount_rules( array $campaign ): array {
		$settings = is_array( $campaign['campaign_settings'] ?? null )
			? $campaign['campaign_settings']
			: array();
		$tiers = (array) ( $settings['tiers'] ?? array() );

		if ( empty( $tiers ) ) {
			$tiers = (array) ( $settings['products'] ?? array() );
		}

		return \Revenue\Includes\Utils\Campaign_Cart_Rules_Util::rules_from_tiers( $tiers );
	}

	public function add_campaign_to_cart( array $context ) {
		$campaign        = (array) ( $context['campaign'] ?? array() );
		$campaign_id     = (string) ( $context['campaign_id'] ?? '' );
		$product_id      = (int) ( $context['product_id'] ?? 0 );
		$quantity        = (int) ( $context['quantity'] ?? 1 );
		$tier_index      = (int) ( $context['tier_index'] ?? 0 );
		$variation_id    = (int) ( $context['variation_id'] ?? 0 );
		$attributes      = (array) ( $context['attributes'] ?? array() );
		$cart_item_data  = (array) ( $context['cart_item_data'] ?? array() );
		$posted_products = (array) ( $context['posted_products'] ?? array() );
		$status          = false;
		$main_products   = $posted_products
			? array_filter( $posted_products, static function ( $row ) { return empty( $row['revx_extra_type'] ); } )
			: array( array( 'product_id' => $product_id, 'variation_id' => $variation_id ) );

		// Validate the complete selection before the first write, including single-product requests.
		if ( ! $main_products ) {
			return $this->invalid_product_selection();
		}
		foreach ( $main_products as $row ) {
			if ( ! $this->is_main_product_allowed( $campaign, (int) ( $row['product_id'] ?? 0 ), (int) ( $row['variation_id'] ?? 0 ) ) ) {
				return $this->invalid_product_selection();
			}
		}

		$cart_item_data['revx_tier_index']      = max( 0, $tier_index );
		$cart_item_data['rev_is_free_shipping'] = false;

		if ( ! empty( $posted_products ) ) {
			$cart_snapshot = array_map(
				static function ( $item ) {
					$item['data'] = clone $item['data'];
					return $item;
				},
				WC()->cart->cart_contents
			);
			$removed_snapshot = WC()->cart->removed_cart_contents;
			$failed           = false;

			foreach ( $posted_products as $posted_product ) {
				if ( ! empty( $posted_product['revx_extra_type'] ) ) {
					continue;
				}

				$added_key = $this->add_or_merge_cart_item(
					(int) $posted_product['product_id'],
					(int) ( $posted_product['quantity'] ?: $quantity ),
					(int) $posted_product['variation_id'],
					(array) $posted_product['selected_attributes'],
					$cart_item_data
				);

				$status = $added_key;

				if ( ! $added_key ) {
					$failed = true;
					break;
				}
			}

			if ( $failed ) {
				WC()->cart->cart_contents         = $cart_snapshot;
				WC()->cart->removed_cart_contents = $removed_snapshot;
				WC()->cart->set_session();

				do_action( 'woocommerce_cart_item_removed', '', WC()->cart );
				WC()->cart->calculate_totals();

				return new \WP_Error(
					'volume_add_failed',
					__( 'Some of the selected products could not be added, so nothing was added to your cart. Please check the product options and stock.', 'revenue' ),
					array( 'status' => 400 )
				);
			}
		} else {
			$status = $this->add_or_merge_cart_item(
				$product_id,
				$quantity,
				$variation_id,
				$attributes,
				$cart_item_data
			);
		}

		revenue()->increment_campaign_add_to_cart_count( $campaign_id );

		if ( $status ) {
			do_action( 'revenue_item_added_to_cart', $status, $product_id, $campaign_id );
		}

		return $status;
	}

	/** Check server-owned targets; shopper-supplied IDs do not establish eligibility. */
	private function is_main_product_allowed( array $campaign, int $product_id, int $variation_id ): bool {
		$product = wc_get_product( $product_id );
		if ( ! $product || $product->is_type( 'variation' ) ) {
			return false;
		}
		if ( $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation || ! $variation->is_type( 'variation' ) || (int) $variation->get_parent_id() !== $product_id ) {
				return false;
			}
		}
		$context_ids = array_values( array_filter( array( $product_id, $variation_id ) ) );
		$settings    = (array) ( $campaign['campaign_settings']['trigger_settings'] ?? array() );
		$excluded    = array_map( 'absint', (array) ( $settings['trigger_exclude_product_ids'] ?? array() ) );
		foreach ( (array) ( $campaign['campaign_trigger_exclude_items'] ?? array() ) as $row ) {
			if ( is_array( $row ) ) {
				$excluded[] = absint( $row['item_id'] ?? 0 );
			}
		}
		if ( array_intersect( $context_ids, $excluded ) ) {
			return false;
		}
		return Campaign_Data_Helper::instance()->campaign_matches_display_trigger_context(
			$campaign,
			array(
				'product_ids'  => $context_ids,
				'category_ids' => revenue()->get_product_category_ids( $product->get_parent_id() ?: $product_id ),
			)
		);
	}

	/** @return \WP_Error */
	private function invalid_product_selection() {
		return new \WP_Error(
			'volume_product_unavailable',
			__( 'One or more selected products are not eligible for this offer. Please refresh the offer and try again.', 'revenue' ),
			array( 'status' => 400 )
		);
	}

	private function add_or_merge_cart_item( int $product_id, int $quantity, int $variation_id, array $attributes, array $cart_item_data ) {
		$existing_key = $this->find_mergeable_cart_item(
			$product_id,
			$variation_id,
			$attributes,
			$cart_item_data
		);
		$existing_qty = $existing_key
			? (int) ( WC()->cart->cart_contents[ $existing_key ]['quantity'] ?? 0 )
			: 0;

		if ( ! $this->has_stock_for( $product_id, $variation_id, $existing_qty + $quantity ) ) {
			wc_add_notice(
				__( 'Sorry, we do not have enough stock to add that to your cart.', 'revenue' ),
				'error'
			);
			return false;
		}

		if ( $existing_key ) {
			$cart = WC()->cart;

			$cart->set_quantity(
				$existing_key,
				$cart->cart_contents[ $existing_key ]['quantity'] + $quantity,
				true
			);

			return $existing_key;
		}

		return WC()->cart->add_to_cart(
			$product_id,
			$quantity,
			$variation_id,
			$attributes,
			$cart_item_data
		);
	}

	private function find_mergeable_cart_item( int $product_id, int $variation_id, array $attributes, array $cart_item_data ): string {
		$bxgy = Buy_X_Get_Y_Campaign::instance()->native_bxgy_request();

		if ( (int) ( $bxgy['product_id'] ?? 0 ) === $product_id ) {
			return '';
		}

		$cart = WC()->cart;
		if ( ! $cart ) {
			return '';
		}

		$campaign_id = (int) ( $cart_item_data['revx_campaign_id'] ?? 0 );
		$grouped_markers = array(
			'revx_bundle_id',
			'revx_bundle_data',
			'revx_bundle_products',
			'revx_bundle_item_type',
			'revx_bxgy_items',
			'revx_bxgy_by',
			'revx_fbt_data',
			'revx_mix_match_products',
		);

		foreach ( $cart->get_cart() as $key => $item ) {
			if ( (int) ( $item['revx_campaign_id'] ?? 0 ) !== $campaign_id ) {
				continue;
			}

			foreach ( $grouped_markers as $marker ) {
				if ( ! empty( $item[ $marker ] ) ) {
					continue 2;
				}
			}

			if ( (string) ( $item['revx_campaign_type'] ?? '' ) !== (string) ( $cart_item_data['revx_campaign_type'] ?? '' ) ) {
				continue;
			}

			if ( ! empty( $item['revx_extra_type'] ) ) {
				continue;
			}

			if ( (int) $item['product_id'] !== $product_id || (int) $item['variation_id'] !== $variation_id ) {
				continue;
			}

			if ( (array) ( $item['variation'] ?? array() ) != $attributes ) { // attribute order is not guaranteed.
				continue;
			}

			return (string) $key;
		}

		return '';
	}

	private function has_stock_for( int $product_id, int $variation_id, int $total_qty ) {
		$product = wc_get_product( $variation_id ?: $product_id );

		if ( ! $product instanceof \WC_Product || ! $product->is_in_stock() ) {
			return false;
		}

		return $product->has_enough_stock( max( 0, $total_qty ) );
	}

	private function get_cart_quantity_of_product( $campaign_id, $parent_id ) {
		$cart_quantity = 0;
		$campaign      = revenue()->get_campaign_data( (int) $campaign_id );
		if ( ! is_array( $campaign ) ) {
			return 0;
		}

		if ( function_exists( 'WC' ) && WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $cart_item ) {
				if (
					absint( $cart_item['product_id'] ) === absint( $parent_id ) &&
					absint( $cart_item['revx_campaign_id'] ?? 0 ) === absint( $campaign_id ) &&
					empty( $cart_item['revx_extra_type'] ) &&
					$this->is_main_product_allowed( $campaign, (int) $cart_item['product_id'], (int) ( $cart_item['variation_id'] ?? 0 ) )
				) {
					$cart_quantity += $cart_item['quantity'];
				}
			}
		}

		return $cart_quantity;
	}

	private function resolve_main_product_unit_price(
		float $unit_price,
		int $line_qty,
		int $aggregated_qty,
		array $tier,
		string $selected_offer_type,
		bool $is_last_tier = false
	): float {
		if ( $unit_price <= 0 ) {
			return $unit_price;
		}

		$discount_fields = Campaign_Data_Helper::instance()->normalize_discount_fields(
			(string) ( $tier['discount_type'] ?? 'percentage' ),
			$tier['discount_value'] ?? 0
		);
		$discount_type  = $discount_fields['type'];
		$discount_value = $discount_fields['value'];

		if ( ! Campaign_Pricing_Util::is_discount_active( $discount_type, $discount_value ) ) {
			return $unit_price;
		}

		return Campaign_Pricing_Util::calculate_unit_price_after_discount(
			$unit_price,
			max( 1, $line_qty ),
			Volume_Tier_Pricing::resolve_tier_qty(
				$tier,
				$selected_offer_type,
				$aggregated_qty,
				$is_last_tier
			),
			$discount_type,
			$discount_value
		);
	}

	public function apply_cart_rules( \WC_Cart $cart, array $campaign ) {
		$campaign_id = (int) ( $campaign['id'] ?? 0 );
		if ( $campaign_id <= 0 ) {
			return;
		}

		$settings = is_array( $campaign['campaign_settings'] ?? null )
			? $campaign['campaign_settings']
			: array();
		$tiers = (array) ( $settings['tiers'] ?? array() );
		$offer_type = self::resolve_campaign_offer_type( $campaign, $settings );

		foreach ( $cart->get_cart() as $key => $item ) {
			if (
				(int) ( $item['revx_campaign_id'] ?? 0 ) !== $campaign_id ||
				(string) ( $item['revx_campaign_type'] ?? '' ) !== $this->get_type() ||
				! empty( $item['revx_extra_type'] )
			) {
				continue;
			}

			$aggregated_qty = $this->get_cart_quantity_of_product(
				$campaign_id,
				(int) $item['product_id']
			);
			$resolved_tier = Volume_Tier_Pricing::resolve_cart_tier_for_quantity(
				$tiers,
				$offer_type,
				$aggregated_qty
			);

			if ( $resolved_tier ) {
				$item['revx_tier_index'] = (int) $resolved_tier['index'];
				$cart->cart_contents[ $key ]['revx_tier_index'] = $item['revx_tier_index'];
			}

			$item['rev_is_free_shipping'] = false;
			$cart->cart_contents[ $key ]['rev_is_free_shipping'] = false;

			$item = Campaign_Pricing_Util::save_pre_discount_prices( $cart, $key, $item, true );

			$offered_price = $this->calculate_item_discounted_price( $item, false );
			$price_basis   = Campaign_Pricing_Util::pricing_basis_from_campaign( $campaign );
			$base_price    = Campaign_Pricing_Util::resolve_campaign_base_price( $item, $price_basis );

			if ( isset( $item['data'] ) && $item['data'] instanceof \WC_Product ) {
				Campaign_Pricing_Util::apply_cart_product_prices(
					$item['data'],
					$offered_price,
					$base_price
				);

				if ( isset( $cart->cart_contents[ $key ]['data'] ) ) {
					Campaign_Pricing_Util::apply_cart_product_prices(
						$cart->cart_contents[ $key ]['data'],
						$offered_price,
						$base_price
					);
				}
			}
		}
	}

	public function get_discounted_price( $cart_item ) {
		return $this->calculate_item_discounted_price( $cart_item, true );
	}

	protected function calculate_item_discounted_price( array $cart_item, bool $include_tax = false ): float {
		return (float) Currency_Switcher_Manager::in_base_domain(
			function () use ( $cart_item, $include_tax ) {
				return $this->compute_item_discounted_price( $cart_item, $include_tax );
			}
		);
	}

	private function compute_item_discounted_price( array $cart_item, bool $include_tax ): float {
		$campaign_id = (int) ( $cart_item['revx_campaign_id'] ?? 0 );
		$campaign    = revenue()->get_campaign_data( $campaign_id );

		if ( ! is_array( $campaign ) ) {
			return 0.0;
		}

		$price_basis = Campaign_Pricing_Util::pricing_basis_from_campaign( $campaign );
		$base_price  = Campaign_Pricing_Util::resolve_campaign_base_price( $cart_item, $price_basis );

		if ( ! Campaign_Service::instance()->is_campaign_eligible( $campaign ) ) {
			return $base_price;
		}
		if ( ! $this->is_main_product_allowed( $campaign, (int) ( $cart_item['product_id'] ?? 0 ), (int) ( $cart_item['variation_id'] ?? 0 ) ) ) {
			return $base_price;
		}

		if ( ! empty( $cart_item['revx_extra_type'] ) ) {
			return $base_price;
		}

		$settings = is_array( $campaign['campaign_settings'] ?? null )
			? $campaign['campaign_settings']
			: array();
		$tiers = (array) ( $settings['tiers'] ?? array() );
		$offer_type = self::resolve_campaign_offer_type( $campaign, $settings );
		$aggregated_qty = $this->get_cart_quantity_of_product(
			$campaign_id,
			(int) $cart_item['product_id']
		);
		$resolved_tier = Volume_Tier_Pricing::resolve_cart_tier_for_quantity(
			$tiers,
			$offer_type,
			$aggregated_qty
		);

		$offered_price = $base_price;

		if ( $resolved_tier ) {
			$offered_price = $this->resolve_main_product_unit_price(
				$base_price,
				max( 1, (int) $cart_item['quantity'] ),
				$aggregated_qty,
				$resolved_tier['tier'],
				$offer_type,
				(int) $resolved_tier['index'] === count( $tiers ) - 1
			);
		}

		$product_id = (int) ( $cart_item['variation_id'] ?: $cart_item['product_id'] );
		$offered_price = apply_filters(
			'revenue_campaign_volume_discount_price',
			$offered_price,
			$product_id
		);

		if ( $include_tax ) {
			$product = $cart_item['data'];

			if ( 'incl' === get_option( 'woocommerce_tax_display_cart', 'incl' ) ) {
				$offered_price = wc_get_price_including_tax(
					$product,
					array( 'price' => $offered_price )
				);
			} else {
				$offered_price = wc_get_price_excluding_tax(
					$product,
					array( 'price' => $offered_price )
				);
			}
		}

		return (float) $offered_price;
	}

	public static function resolve_campaign_offer_type( array $campaign, array $settings = array() ): string {
		if ( empty( $settings ) ) {
			$settings = is_array( $campaign['campaign_settings'] ?? null )
				? $campaign['campaign_settings']
				: array();
		}

		foreach ( array( $campaign['selectedOfferType'] ?? '', $settings['selectedOfferType'] ?? '' ) as $raw ) {
			if ( is_array( $raw ) ) {
				$raw = $raw['value'] ?? '';
			}

			$type = sanitize_key( (string) $raw );
			$type = 'fixed' === $type ? 'classic' : $type;

			if ( null !== Offers::get( $type ) ) {
				return $type;
			}
		}

		$design_settings = is_array( $campaign['design_settings'] ?? null )
			? $campaign['design_settings']
			: array();
		$template_id = sanitize_key(
			(string) ( $design_settings['template_id'] ?? $campaign['template_id'] ?? 'classic_volume_discount' )
		);

		return self::resolve_offer_type_from_template_id( $template_id );
	}

	public function cart_item_price( $subtotal, $cart_item ) {
		if ( ! isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			return $subtotal;
		}

		$campaign = revenue()->get_campaign_data( (int) $cart_item['revx_campaign_id'] );
		$price_basis = is_array( $campaign )
			? Campaign_Pricing_Util::pricing_basis_from_campaign( $campaign )
			: Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE;
		$compare_at = Campaign_Pricing_Util::resolve_campaign_base_price( $cart_item, $price_basis );
		$offered    = $this->calculate_item_discounted_price( $cart_item, false );

		return Campaign_Pricing_Util::format_cart_item_price_html(
			$cart_item['data'],
			Currency_Switcher_Manager::convert_price( $compare_at ),
			Currency_Switcher_Manager::convert_price( $offered )
		);
	}
}
