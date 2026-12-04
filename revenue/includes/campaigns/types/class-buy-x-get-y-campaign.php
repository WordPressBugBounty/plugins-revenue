<?php
/**
 * Buy X Get Y campaign adapter.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Campaigns\Types;

use Revenue\Includes\Campaigns\Campaign_Data_Helper;
use Revenue\Includes\Integrations\Currency\Currency_Switcher_Manager;
use Revenue\Includes\Integrations\Legacy\Buy_X_Get_Y_Legacy_Compatibility;
use Revenue\Includes\Traits\SingletonTrait;
use Revenue\Includes\Services\Campaign_Service;
use Revenue\Includes\Utils\Buy_X_Get_Y_Native_Atc;
use Revenue\Includes\Utils\Campaign_Pricing_Util;
use Revenue\Includes\Utils\Campaign_Validator;
use Revenue\Includes\Utils\Campaign_Cart_Request;
use Revenue\Includes\Utils\Legacy\Campaign_Compatibility;
use Revenue\Includes\Utils\Product_Utility;
use Revenue\Includes\Campaigns\Abstract_Campaign;
use Revenue\Includes\Campaigns\Interfaces\Cart_Add_To_Cart_Handler;
use Revenue\Includes\Campaigns\Interfaces\Extra_Product_Allowlist_Provider;

defined( 'ABSPATH' ) || exit;

class Buy_X_Get_Y_Campaign extends Abstract_Campaign implements Cart_Add_To_Cart_Handler, Extra_Product_Allowlist_Provider {

	use SingletonTrait;

	/**
	 * Whether the saved campaign was legacy; normalize_args() drops the stored version before validate_args().
	 *
	 * @var bool
	 */
	private $was_legacy_going_into_save = false;

	public function apply_cart_rules( \WC_Cart $cart, array $campaign ) {
		foreach ( $cart->get_cart() as $key => $cart_item ) {
			if ( (int) ( $cart_item['revx_native_bxgy']['campaign_id'] ?? 0 ) === (int) $campaign['id'] ) {
				continue;
			}

			if ( isset( $cart_item['revx_campaign_id'] ) && (int) $cart_item['revx_campaign_id'] === (int) $campaign['id'] ) {
				$cart_item = Campaign_Pricing_Util::save_pre_discount_prices( $cart, $key, $cart_item, true );
				$this->set_price_on_cart(
					$cart->cart_contents[ $key ],
					$cart_item['revx_campaign_id'],
					$campaign
				);
			}
		}
	}

	public function native_bxgy_request(): array {
		$raw = isset( $_POST['revx_bxgy'] ) && is_string( $_POST['revx_bxgy'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Offer nonce verified in native_bxgy_cart_item_data().
			? wp_unslash( $_POST['revx_bxgy'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON decoded, sanitized and validated by Campaign_Cart_Request below.
			: '';

		return Campaign_Cart_Request::sanitize_native_bxgy( $raw );
	}

	public function native_bxgy_cart_item_data(
		$data,
		$product_id,
		$variation_id,
		$quantity
	) {
		$request = $this->native_bxgy_request();

		if (
			empty( $request )
			|| (int) ( $request['product_id'] ?? 0 ) !== (int) $product_id
			|| ! empty( $data['revx_bxgy_by'] )
			|| ! empty( $data['revx_extra_type'] )
			|| ! empty( $data['revx_bundled_by'] )
		) {
			return $data;
		}

		$campaign_id = absint( $request['campaign_id'] ?? 0 );
		$campaign    = (array) revenue()->get_campaign_data( $campaign_id );

		if (
			! \Revenue\Includes\Campaigns\Campaign_Runnable::is_id_eligible( $campaign_id )
		) {
			return $data;
		}

		$product            = wc_get_product( $product_id );
		$ids                = array_filter(
			array( (int) $product_id, (int) $variation_id )
		);
		$settings           = (array) ( $campaign['campaign_settings'] ?? array() );
		$y_product_optional = ! empty( $settings['y_product_optional'] );
		$minimum_x_quantity = max( 1, (int) ( $settings['minimum_x_quantity'] ?? 1 ) );
		$excluded           = array_map(
			'absint',
			(array) (
				$settings['trigger_settings']['trigger_exclude_product_ids']
				?? array()
			)
		);

		if (
			! wp_verify_nonce(
				(string) ( $request['nonce'] ?? '' ),
				'revenue-add-to-cart'
			)
			|| 'buy_x_get_y' !== ( $campaign['campaign_type'] ?? '' )
			|| 'publish' !== ( $campaign['campaign_status'] ?? '' )
			|| ! \Revenue\Includes\Utils\Buy_X_Get_Y_Native_Atc::is_native_atc( $campaign )
			|| ! \Revenue\Includes\Services\Campaign_Service::instance()
				->is_campaign_eligible( $campaign )
			|| ! $product
			|| array_intersect( $ids, $excluded )
			|| ! Campaign_Data_Helper::instance()
				->campaign_matches_display_trigger_context(
					$campaign,
					array(
						'product_ids'  => $ids,
						'category_ids' => $product
							? $product->get_category_ids()
							: array(),
					)
				)
		) {
			// Environmental failure (stale nonce, campaign no longer active): drop the offer and let the plain product through.
			return $data;
		}

		$pool = array_values(
			array_filter(
				(array) ( $request['products'] ?? array() ),
				'is_array'
			)
		);

		// Use the same grouped Y products and allowed variations as the template.
		$model = \Revenue\Includes\Templates\Template_Data\Buy_X_Get_Y_Template_Data::build(
			$campaign
		);
		$rules = (array) (
			$model['campaign_settings']['offer_products'] ?? array()
		);
		$rows  = array();

		foreach ( $rules as $rule_index => $rule ) {
			$needed             = max( 1, (int) ( $rule['quantity'] ?? 1 ) );
			$has_rule_selection = false;
			$rule_product       = wc_get_product(
				(int) ( $rule['product_id'] ?? 0 )
			);

			if ( ! $rule_product ) {
				throw new \Exception(
					esc_html__( 'An offered product is unavailable.', 'revenue' )
				);
			}

			$rule_id = $rule_product->is_type( 'variation' )
				? $rule_product->get_parent_id()
				: $rule_product->get_id();

			// A variation whose parent was deleted still loads, its parent doesn't.
			$parent = $rule_product->is_type( 'variation' )
				? wc_get_product( $rule_id )
				: $rule_product;

			if ( ! $parent ) {
				throw new \Exception(
					esc_html__( 'An offered product is unavailable.', 'revenue' )
				);
			}

			$allowed_variations = (array) (
				$rule['variation_selector']['variations'] ?? array()
			);

			foreach ( $pool as $index => $selection ) {
				$selected_quantity  = max(
					0,
					(int) ( $selection['quantity'] ?? 0 )
				);
				$selected_variation = absint(
					$selection['variation_id'] ?? 0
				);

				if (
					! $selected_quantity
					|| (int) ( $selection['product_id'] ?? 0 ) !== $rule_id
				) {
					continue;
				}

				$has_rule_selection = true;
				$prepared           = null;

				if ( $selected_variation ) {
					foreach ( $allowed_variations as $allowed ) {
						if (
							(int) ( $allowed['id'] ?? 0 )
							=== $selected_variation
						) {
							$prepared = $allowed;
							break;
						}
					}

					if ( null === $prepared ) {
						throw new \Exception(
							esc_html__(
								'The selected variation is not part of this offer.',
								'revenue'
							)
						);
					}
				}

				$unit_price = $prepared
					? (float) $prepared['raw_offered_price']
					: (float) ( $rule['raw_offer_price'] ?? 0 );

				$selected   = wc_get_product(
					$selected_variation ?: $rule_id
				);
				$attributes = Campaign_Cart_Request::sanitize_attributes(
					(array) ( $selection['selected_attributes'] ?? array() )
				);
				ksort( $attributes );

				if (
					! $selected
					|| ! $selected->is_purchasable()
					|| ! $selected->is_in_stock()
				) {
					throw new \Exception(
						esc_html__( 'An offered product is unavailable.', 'revenue' )
					);
				}

				if ( $parent->is_type( 'variable' ) ) {
					if (
						! $selected->is_type( 'variation' )
						|| $selected->get_parent_id() !== $rule_id
					) {
						throw new \Exception(
							esc_html__(
								'Please choose the offered product options.',
								'revenue'
							)
						);
					}

					foreach ( $parent->get_variation_attributes() as $name => $options ) {
						$attribute_key = 'attribute_' . sanitize_title( $name );

						if (
							'' === (string) (
								$attributes[ $attribute_key ] ?? ''
							)
						) {
							throw new \Exception(
								esc_html__(
									'Please choose all offered product options.',
									'revenue'
								)
							);
						}
					}

					$matched = \WC_Data_Store::load( 'product' )
						->find_matching_product_variation(
							$parent,
							$attributes
						);

					if ( (int) $matched !== $selected_variation ) {
						throw new \Exception(
							esc_html__(
								'The offered product options are invalid.',
								'revenue'
							)
						);
					}
				} elseif ( $selected_variation ) {
					throw new \Exception(
						esc_html__(
							'The offered product options are invalid.',
							'revenue'
						)
					);
				}

				// The offer price is in the active currency, the cart prices in store base currency.
				$unit_price = Currency_Switcher_Manager::to_base_price( $unit_price );

				$take              = min( $needed, $selected_quantity );
				$row_key           = md5(
					wp_json_encode(
						array(
							$rule_index,
							$rule_id,
							$selected_variation,
							$attributes,
						)
					)
				);
				$previous_quantity = (int) (
					$rows[ $row_key ]['quantity'] ?? 0
				);

				$rows[ $row_key ] = array(
					'product_id'   => $rule_id,
					'variation_id' => $selected_variation,
					'attributes'   => $attributes,
					'quantity'     => $previous_quantity + $take,
					'rule_index'   => $rule_index,
					'unit_price'   => $unit_price,
				);

				$pool[ $index ]['quantity'] -= $take;
				$needed                     -= $take;

				if ( 0 === $needed ) {
					break;
				}
			}

			if (
				$needed
				&& (
					! $y_product_optional
					|| $has_rule_selection
				)
			) {
				throw new \Exception(
					$y_product_optional
						? esc_html__( 'Please select the required quantity for the offered product.', 'revenue' )
						: esc_html__( 'Please select every offered product.', 'revenue' )
				);
			}
		}

		if ( empty( $rows ) ) {
			if ( $y_product_optional ) {
				return $data;
			}

			throw new \Exception(
				esc_html__( 'This offer has no available products.', 'revenue' )
			);
		}

		$data['revx_native_bxgy'] = array(
			'campaign_id'   => $campaign_id,
			'rows'          => $rows,
			'free_shipping' => false,
		);

		// Same field the legacy path writes, so the X minimum stays an offer condition in the cart, not a one-time gate.
		$data['revx_required_qty'] = $minimum_x_quantity;

		return $data;
	}

	public function native_bxgy_added(
		$key,
		$product_id,
		$quantity,
		$variation_id,
		$variation,
		$data
	): void {
		if (
			empty( $data['revx_native_bxgy'] )
			|| ! empty( $data['revx_bxgy_by'] )
			|| ! empty( $data['revx_bxgy_items'] )
		) {
			return;
		}
		$cart     = WC()->cart;
		$offer    = $data['revx_native_bxgy'];
		$added    = array();
		$campaign = (array) revenue()->get_campaign_data( $offer['campaign_id'] );

		if (
			! \Revenue\Includes\Campaigns\Campaign_Runnable::is_id_eligible(
				(int) $offer['campaign_id']
			)
		) {
			return;
		}

		// Add only as many offers as this quantity earns; sync_native_bxgy_quantities() re-derives it on every totals pass.
		$minimum_x_quantity = max( 1, (int) ( $data['revx_required_qty'] ?? 1 ) );
		$offers_earned      = (int) floor( (int) $quantity / $minimum_x_quantity );

		if ( $offers_earned < 1 ) {
			return; // Below the minimum, no free Y.
		}
		$multiplier = $this->native_bxgy_repeat_y_for_every_x( $campaign )
			? $offers_earned
			: 1;

		try {
			foreach ( $offer['rows'] as $row ) {
				$child_quantity = (int) $row['quantity'] * $multiplier;

				$child = $cart->add_to_cart(
					$row['product_id'],
					$child_quantity,
					$row['variation_id'],
					$row['attributes'],
					array(
						'revx_campaign_id'            => $offer['campaign_id'],
						'revx_campaign_type'          => 'buy_x_get_y',
						'revx_bxgy_by'                => array( $key ),
						'revx_bxgy_offer_qty'         => $child_quantity,
						'revx_bxgy_base_offer_qty'    => $row['quantity'],
						'revx_quantity_type'          => 'fixed',
						'revx_native_bxgy_parent'     => $key,
						'revx_native_bxgy_row'        => $row['rule_index'],
						'revx_native_bxgy_unit_price' => $row['unit_price'],
						'rev_is_free_shipping'        => false,
					)
				);

				if ( ! $child ) {
					throw new \Exception(
						esc_html__(
							'The Buy X Get Y products could not be added.',
							'revenue'
						)
					);
				}

				$added[]                                        = $child;
				$cart->cart_contents[ $key ]['revx_bxgy_items'] = $added;
			}
		} catch ( \Exception $error ) {
			foreach ( $added as $child ) {
				unset( $cart->cart_contents[ $child ] );
			}

			unset( $cart->cart_contents[ $key ] );

			// WC already saved the session and persistent cart while adding.
			do_action( 'woocommerce_cart_item_removed', $key, $cart );
			$cart->calculate_totals();

			throw $error;
		}

		revenue()->increment_campaign_add_to_cart_count( $offer['campaign_id'] );
	}

	/**
	 * Whole offers a native X line pays for.
	 *
	 * @param array $x_item X cart item.
	 * @return int Zero when the line is under the configured X minimum.
	 */
	private function native_bxgy_offers_earned( array $x_item ): int {
		$per_offer = max( 1, (int) ( $x_item['revx_required_qty'] ?? 1 ) );

		return (int) floor( (int) $x_item['quantity'] / $per_offer );
	}

	/**
	 * Whether Y quantity should grow with every extra X offer earned (default true).
	 *
	 * @param array $campaign Campaign data.
	 */
	private function native_bxgy_repeat_y_for_every_x( array $campaign ): bool {
		$settings = (array) ( $campaign['campaign_settings'] ?? array() );

		return ! isset( $settings['repeat_y_for_every_x'] )
			|| ! empty( $settings['repeat_y_for_every_x'] );
	}

	public function sync_native_bxgy_quantities( $cart ): void {
		foreach ( $cart->get_cart() as $key => $item ) {
			$parent_key = $item['revx_native_bxgy_parent'] ?? '';

			if ( ! $parent_key ) {
				continue;
			}

			$parent = $cart->cart_contents[ $parent_key ] ?? null;

			if ( ! $parent ) {
				$cart->remove_cart_item( $key );
				continue;
			}

			$campaign = (array) revenue()->get_campaign_data(
				$item['revx_campaign_id'] ?? 0
			);

			$offers = $this->native_bxgy_offers_earned( $parent );

			if ( $offers < 1 ) {
				$cart->remove_cart_item( $key );
				continue;
			}

			$multiplier = $this->native_bxgy_repeat_y_for_every_x(
				$campaign
			)
				? $offers
				: 1;

			$quantity = $multiplier * (
				(int) $item['revx_bxgy_base_offer_qty']
			);

			// This is derived from X, not a shopper edit of the fixed Y quantity.
			$cart->cart_contents[ $key ]['quantity']            = $quantity;
			$cart->cart_contents[ $key ]['revx_bxgy_offer_qty'] = $quantity;
		}
	}

	public function restore_native_bxgy_items( $key, $cart ): void {
		$item = $cart->cart_contents[ $key ] ?? array();

		if ( empty( $item['revx_native_bxgy'] ) ) {
			return;
		}

		foreach ( (array) ( $item['revx_bxgy_items'] ?? array() ) as $child ) {
			if ( isset( $cart->removed_cart_contents[ $child ] ) ) {
				$cart->restore_cart_item( $child );
			}
		}
	}

	private function native_bxgy_y_price(
		array $item,
		array $campaign
	): float {
		$basis      = Campaign_Pricing_Util::pricing_basis_from_campaign( $campaign );
		$unit       = (float) Campaign_Pricing_Util::resolve_campaign_base_price(
			$item,
			$basis
		);
		$parent_key = $item['revx_native_bxgy_parent'];
		$parent     = WC()->cart->cart_contents[ $parent_key ] ?? null;

		if ( ! $parent ) {
			return $unit;
		}

		$offers = $this->native_bxgy_offers_earned( $parent );

		if ( $offers < 1 ) {
			return $unit;
		}

		$settings = (array) ( $campaign['campaign_settings'] ?? array() );
		$resolved = apply_filters( 'revenue_bxgy_native_item_price', null, $item, $settings );
		if ( null !== $resolved ) {
			return (float) $resolved;
		}

		$rule    = (array) ( $settings['offer_all'] ?? array() );
		$type    = $rule['offer_type'] ?? 'no_discount';
		$value   = (float) ( $rule['offer_value'] ?? 0 );
		$regular = 0.0;

		foreach ( WC()->cart->get_cart() as $line ) {
			if (
				( $line['revx_native_bxgy_parent'] ?? '' ) !== $parent_key
			) {
				continue;
			}

			$regular += (float) Campaign_Pricing_Util::resolve_campaign_base_price(
				$line,
				$basis
			) * (int) $line['quantity'];
		}

		if ( $regular <= 0 ) {
			return 0.0;
		}

		// Y holds one copy per offer only when repeat is on; otherwise it stays at one.
		$copies  = $this->native_bxgy_repeat_y_for_every_x( $campaign ) ? $offers : 1;
		$offered = Campaign_Pricing_Util::calculate_discounted_price(
			$regular / $copies,
			$type,
			$value
		) * $copies;

		return max( 0.0, $unit * $offered / $regular );
	}


	/**
	 * Defines the type of campaign being handled.
	 *
	 * @var string $campaign_type
	 */
	public $campaign_type = 'buy_x_get_y';

	public function get_type() {
		return 'buy_x_get_y';
	}

	/**
	 * Return BXGY buy-side product rows used for display trigger matching.
	 *
	 * @param array $args Campaign payload.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_owned_display_product_rows( array $campaign ): array {
		$settings = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] )
			? $campaign['campaign_settings']
			: array();

		return (array) ( $settings['x_products'] ?? array() );
	}

	/**
	 * Role label stored on BXGY-owned trigger rows.
	 *
	 * @return string
	 */
	public function get_owned_trigger_item_role(): string {
		return 'bxgy_x';
	}

	public function init() {
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'native_bxgy_cart_item_data' ), 20, 4 );
		add_action( 'woocommerce_add_to_cart', array( $this, 'native_bxgy_added' ), 30, 6 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'sync_native_bxgy_quantities' ), 9 );
		add_action( 'woocommerce_cart_item_restored', array( $this, 'restore_native_bxgy_items' ), 20, 2 );
		add_action( 'woocommerce_remove_cart_item', array( $this, 'remove_orphaned_native_bxgy_children' ), 20, 2 );

		add_filter( "revenue_campaign_{$this->campaign_type}_cart_item_class", array( $this, 'cart_item_class' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_class', array( $this, 'native_bxgy_parent_cart_item_class' ), 10, 2 );
		add_filter( "revenue_campaign_{$this->campaign_type}_cart_item_remove_link", array( $this, 'cart_item_remove_link' ), 10, 2 );
		add_filter( 'revenue_custom_product_store_api_cart_item_data', array( $this, 'store_api_cart_item_data' ), 10, 2 );
		add_filter( 'woocommerce_mini_cart_item_class', array( $this, 'mini_cart_item_class' ), 10, 2 );

		add_action( "revenue_campaign_{$this->campaign_type}_remove_cart_item", array( $this, 'remove_child_items' ), 10, 3 );

		add_filter( 'revenue_bxgy_template_view_model', array( Buy_X_Get_Y_Legacy_Compatibility::class, 'filter_bxgy_view_model_trigger_relation' ), 10, 2 );

		// Set Discounted Price on Cart Before Calculate Totals.
		add_action( "revenue_campaign_{$this->campaign_type}_before_calculate_cart_totals", array( $this, 'set_price_on_cart' ), 10, 2 );
		add_action( "revenue_campaign_{$this->campaign_type}_added_to_cart", array( $this, 'after_trigger_product_added_to_cart' ), 10, 4 );

		add_filter( "revenue_campaign_{$this->campaign_type}_cart_item_price", array( $this, 'cart_item_price' ), 9999, 2 );
		add_filter( "revenue_campaign_{$this->campaign_type}_cart_item_quantity", array( $this, 'cart_item_quantity' ), 10, 2 );
		add_filter( "revenue_campaign_{$this->campaign_type}_store_api_product_quantity_minimum", array( $this, 'set_cart_item_quantity' ), 10, 2 );
		add_filter( "revenue_campaign_{$this->campaign_type}_store_api_product_quantity_maximum", array( $this, 'set_cart_item_quantity' ), 10, 2 );
		add_action( "revenue_campaign_{$this->campaign_type}_after_cart_item_quantity_update", array( $this, 'after_cart_item_quantity_update' ), 10, 5 );
	}

	public function cart_item_class( $class, $cart_item ) {
		if ( ! is_array( $cart_item ) ) {
			return $class;
		}

		if ( ! empty( $cart_item['revx_native_bxgy_parent'] ) ) {
			return $class . ' rev-custom-product-child rev-custom-product-child--priced';
		}

		if ( ! empty( $cart_item['revx_bxgy_items'] ) ) {
			return $class . ' rev-custom-product-parent';
		}

		return $class;
	}

	/**
	 * Add the parent class to native ATC X cart rows.
	 *
	 * Native X items carry no `revx_campaign_type`, so the type-scoped filter never reaches them.
	 *
	 * @param string $class     Existing cart item class string.
	 * @param mixed  $cart_item Cart item row.
	 * @return string
	 */
	public function native_bxgy_parent_cart_item_class( $class, $cart_item ) {
		if ( is_array( $cart_item ) && ! empty( $cart_item['revx_bxgy_items'] ) ) {
			return $class . ' rev-custom-product-parent';
		}

		return $class;
	}

	public function cart_item_remove_link( $link, $cart_item ) {
		if (
			is_array( $cart_item ) &&
			! empty( $cart_item['revx_native_bxgy_parent'] )
		) {
			return '';
		}

		return $link;
	}

	public function cart_item_quantity( $quantity, $cart_item ) {
		if (
			is_array( $cart_item ) &&
			! empty( $cart_item['revx_native_bxgy_parent'] )
		) {
			return sprintf(
				'<span class="rev-custom-product-child__qty">%s</span>',
				esc_html(
					sprintf(
						'× %d',
						max( 1, (int) ( $cart_item['quantity'] ?? 1 ) )
					)
				)
			);
		}

		return $quantity;
	}

	/**
	 * Remove the Y line when a native ATC X item is removed.
	 *
	 * Native X items carry no `revx_campaign_id`, so the type remove dispatch never runs for them.
	 *
	 * @param string   $key  Removed cart item key.
	 * @param \WC_Cart $cart Cart instance.
	 */
	public function remove_orphaned_native_bxgy_children( $key, $cart ): void {
		$cart_item = $cart->removed_cart_contents[ $key ] ?? null;

		if (
			! is_array( $cart_item )
			|| empty( $cart_item['revx_bxgy_items'] )
			|| ! empty( $cart_item['revx_campaign_type'] )
		) {
			return;
		}

		$this->remove_child_items( $key, $cart_item, (int) ( $cart_item['revx_campaign_id'] ?? 0 ) );
	}

	public function remove_child_items(
		$parent_key,
		$cart_item,
		$campaign_id
	): void {
		if (
			! is_array( $cart_item ) ||
			empty( $cart_item['revx_bxgy_items'] )
		) {
			return;
		}

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}

		foreach ( (array) $cart_item['revx_bxgy_items'] as $child_key ) {
			if ( isset( WC()->cart->cart_contents[ $child_key ] ) ) {
				WC()->cart->remove_cart_item( $child_key );
			}
		}
	}

	public function store_api_cart_item_data( $data, $cart_item ) {
		if ( ! is_array( $cart_item ) ) {
			return $data;
		}

		$is_child  = ! empty( $cart_item['revx_native_bxgy_parent'] );
		$is_parent = ! empty( $cart_item['revx_bxgy_items'] );

		if ( ! $is_child && ! $is_parent ) {
			return $data;
		}

		return array_merge(
			(array) $data,
			array(
				'bundle_class'   => $is_child
					? 'rev-custom-product-child rev-custom-product-child--priced'
					: 'rev-custom-product-parent',
				'is_child'       => $is_child,
				'is_parent'      => $is_parent,
				'is_gift'        => false,
				'is_upsell'      => false,
				'quantity_label' => $is_child
					? sprintf(
						'× %d',
						max( 1, (int) ( $cart_item['quantity'] ?? 1 ) )
					)
					: '',
			)
		);
	}

	public function mini_cart_item_class( $class, $cart_item ) {
		return $this->cart_item_class( $class, $cart_item );
	}

	/**
	 * Add BXGY campaign trigger products to the cart.
	 *
	 * @param array $context Normalized add-to-cart context.
	 * @return mixed
	 */
	public function add_campaign_to_cart( array $context ) {
		$request         = (array) ( $context['request'] ?? array() );
		$campaign        = (array) ( $context['campaign'] ?? array() );
		$campaign_id     = (string) ( $context['campaign_id'] ?? '' );
		$product_id      = (int) ( $context['product_id'] ?? 0 );
		$cart_item_data  = (array) ( $context['cart_item_data'] ?? array() );
		$posted_products = (array) ( $context['posted_products'] ?? array() );

		// Quantity selector buys N copies of the whole offer; base_quantity keeps the unscaled value so the cart can re-derive the multiplier.
		$offer_multiplier = max( 1, (int) ( $context['quantity'] ?? 1 ) );
		foreach ( $posted_products as $posted_index => $posted_product ) {
			$base_qty = max( 1, (int) ( $posted_product['quantity'] ?? 1 ) );

			$posted_products[ $posted_index ]['base_quantity'] = $base_qty;
			$posted_products[ $posted_index ]['quantity']      = $base_qty * $offer_multiplier;
		}

		$bxgy_trigger_data = array();
		$bxgy_offer_data   = array();
		$offers            = array();

		$settings   = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] ) ? $campaign['campaign_settings'] : array();
		$offer_all  = isset( $settings['offer_all'] ) && is_array( $settings['offer_all'] ) ? $settings['offer_all'] : array();
		$y_products = isset( $settings['y_products'] ) && is_array( $settings['y_products'] ) ? $settings['y_products'] : array();

		foreach ( $posted_products as $posted_product ) {
			$p_id      = (int) ( $posted_product['product_id'] ?? 0 );
			$v_id      = (int) ( $posted_product['variation_id'] ?? 0 );
			$qty       = (int) ( $posted_product['quantity'] ?? 1 );
			$is_x      = $this->is_posted_x_product( $posted_product );
			$target_id = $v_id > 0 ? $v_id : $p_id;

			if ( $is_x ) {
				$bxgy_trigger_data[ $p_id ] = ( $bxgy_trigger_data[ $p_id ] ?? 0 ) + $qty;
			} else {
				$bxgy_offer_data[ $target_id ] = ( $bxgy_offer_data[ $target_id ] ?? 0 ) + $qty;

				$discount = apply_filters(
					'revenue_bxgy_row_discount',
					array( 'type' => $offer_all['offer_type'] ?? 'percentage', 'value' => (float) ( $offer_all['offer_value'] ?? 0 ) ),
					$posted_product,
					$settings,
					'posted'
				);

				$offers[] = array(
					'products'      => $v_id > 0 ? array( $v_id ) : array( $p_id ),
					'quantity'      => absint( $qty ),
					'base_quantity' => max( 1, (int) ( $posted_product['base_quantity'] ?? $qty ) ),
					'type'          => $discount['type'],
					'value'         => $discount['value'],
				);
			}
		}

		$trigger_items       = $this->resolve_trigger_items( $campaign, $posted_products, $product_id );
		$trigger_product_ids = array();
		$trigger_product_qty = array();

		foreach ( $trigger_items as $trigger_item ) {
			$item_id                         = $trigger_item['item_id'];
			$trigger_product_ids[ $item_id ] = $bxgy_trigger_data[ $item_id ] ?? 1;
			$trigger_product_qty[ $item_id ] = $trigger_item['quantity'];
		}

		$x_products_posted = array();
		$y_products_posted = array();

		foreach ( $posted_products as $posted_product ) {
			$posted_product_id = $posted_product['product_id'] ?? 0;
			if ( isset( $trigger_product_qty[ $posted_product_id ] ) && $this->is_posted_x_product( $posted_product ) ) {
				$x_products_posted[] = $posted_product;
			} else {
				$y_products_posted[] = $posted_product;
			}
		}

		if ( empty( $x_products_posted ) ) {
			foreach ( $trigger_product_ids as $id => $qty ) {
				$x_products_posted[] = array(
					'product_id'          => $id,
					'quantity'            => $qty,
					'base_quantity'       => $qty,
					'variation_id'        => 0,
					'selected_attributes' => array(),
				);
			}
		}

		$parent_keys    = array();
		$cart_item_data = array_merge(
			$cart_item_data,
			array(
				'revx_bxgy_trigger_products' => $bxgy_trigger_data,
				'revx_bxgy_items'            => array(),
				'revx_offer_data'            => $offers,
				'revx_offer_products'        => $bxgy_offer_data,
				'revx_bxgy_all_triggers_key' => array(),
				'revx_required_qty'          => 1,
			)
		);

		if ( ! empty( $posted_products ) ) {
			$cart_item_data['revx_y_products'] = $y_products_posted;
		}

		$all_passed = true;
		$status     = false;
		$index      = 0;
		$total_x    = count( $x_products_posted );

		foreach ( $x_products_posted as $posted_x ) {
			++$index;
			$id                 = $posted_x['product_id'];
			$qty                = $posted_x['quantity'];
			$current_variation  = $posted_x['variation_id'] ?? 0;
			$current_attributes = $posted_x['selected_attributes'] ?? array();

			$cart_item_data['revx_required_qty'] = $trigger_product_qty[ $id ] ?? 1;
			// One offer's worth of this X line, to work out how many offers remain after a quantity change.
			$cart_item_data['revx_bxgy_base_trigger_qty'] = max( 1, (int) ( $posted_x['base_quantity'] ?? $cart_item_data['revx_required_qty'] ) );

			if ( $total_x === $index ) {
				$cart_item_data['revx_bxgy_last_trigger']     = true;
				$cart_item_data['revx_bxgy_all_triggers_key'] = $parent_keys;
			} else {
				unset( $cart_item_data['revx_bxgy_last_trigger'] );
			}

			$status = WC()->cart->add_to_cart( $id, $qty, $current_variation, $current_attributes, $cart_item_data );
			if ( $status ) {
				$parent_keys[] = $status;
				do_action( 'revenue_item_added_to_cart', $status, $id, $campaign_id );
			} else {
				$all_passed = false;
			}
		}

		if ( $all_passed ) {
			do_action( 'revenue_campaign_buy_x_get_y_after_added_trigger_products', $parent_keys, $cart_item_data, $trigger_product_ids );
			revenue()->increment_campaign_add_to_cart_count( $campaign_id );
		} else {
			$status = false;
		}

		return $status;
	}

	/**
	 * Whether a posted product is flagged as an X (trigger) product.
	 *
	 * @param array $posted_product Normalized posted product row.
	 * @return bool
	 */
	private function is_posted_x_product( array $posted_product ): bool {
		return 'yes' === ( $posted_product['is_x_product'] ?? '' );
	}

	/**
	 * Resolve a campaign's real trigger items, independent of what the request claims.
	 *
	 * @param array $campaign        Campaign data.
	 * @param array $posted_products Normalized posted products (category/all_products triggers only).
	 * @param int   $product_id      The product/page the request came from.
	 * @return array List of trigger item rows as returned by Product_Utility::getTriggerProductsData().
	 */
	private function resolve_trigger_items( array $campaign, array $posted_products, int $product_id ): array {
		$trigger_product_relation = $campaign['campaign_trigger_relation'] ?? 'or';
		if ( empty( $trigger_product_relation ) ) {
			$trigger_product_relation = 'or';
		}

		$resolved = apply_filters( 'revenue_campaign_resolved_main_trigger_items', null, $campaign, $posted_products, $product_id );
		if ( is_array( $resolved ) ) {
			return $resolved;
		}

		$type = $campaign['campaign_settings']['trigger_settings']['trigger_type'] ?? $campaign['campaign_trigger_type'] ?? '';
		if ( ! in_array( $type, array( '', 'specific_products', 'products', 'campaign_plus_specific_products', 'only_campaign_products' ), true ) ) {
			return array();
		}

		$items = array_filter(
			(array) ( $campaign['campaign_trigger_items'] ?? array() ),
			static function ( $item ) {
				return is_array( $item ) && in_array( $item['item_type'] ?? $item['trigger_type'] ?? '', array( '', 'product', 'variation' ), true );
			}
		);
		return Product_Utility::instance()->getTriggerProductsData( $items, $trigger_product_relation, $product_id, false );
	}

	/**
	 * @see Extra_Product_Allowlist_Provider::resolve_extra_product_bucket()
	 *
	 * Uses real trigger membership: the posted is_x_product flag is client-controlled and would let a crafted request skip the Y allow-list.
	 */
	public function resolve_extra_product_bucket( array $posted_product, array $campaign = array(), array $context = array() ): ?string {
		$posted_products = (array) ( $context['posted_products'] ?? array() );
		$product_id      = (int) ( $context['product_id'] ?? 0 );

		$trigger_items = $this->resolve_trigger_items( $campaign, $posted_products, $product_id );
		$trigger_ids   = array_map( 'intval', wp_list_pluck( $trigger_items, 'item_id' ) );

		$p_id = (int) ( $posted_product['product_id'] ?? 0 );
		$is_x = $this->is_posted_x_product( $posted_product );

		if ( $is_x && in_array( $p_id, $trigger_ids, true ) ) {
			return null;
		}

		return 'y_product';
	}

	/**
	 * @see Extra_Product_Allowlist_Provider::get_extra_product_allowlist()
	 */
	public function get_extra_product_allowlist( array $campaign, string $bucket, array $context = array() ): array {
		if ( 'y_product' !== $bucket ) {
			return array();
		}

		$settings = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] ) ? $campaign['campaign_settings'] : array();

		return Campaign_Data_Helper::instance()->allowlist_from_rows( (array) ( $settings['y_products'] ?? array() ) );
	}

	/**
	 * Adds a bundled product to the cart.
	 *
	 * @param  mixed $product Product Object.
	 * @param  int   $quantity Quantity.
	 * @param  int   $variation_id Variation ID.
	 * @param  array $variation Variation Array.
	 * @param  array $cart_item_data Cart item Data.
	 * @return boolean
	 */
	private function add_to_cart( $product, $quantity = 1, $variation_id = '', $variation = array(), $cart_item_data = array() ) {

		if ( $quantity <= 0 ) {
			return false;
		}

		if ( is_a( $product, 'WC_Product' ) ) {
			$product_id   = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
			$variation_id = $product->is_type( 'variation' ) ? $product->get_id() : $variation_id;
			$product_data = $product->is_type( 'variation' ) ? $product : wc_get_product( $variation_id ? $variation_id : $product_id );
		} else {
			$product_id   = absint( $product );
			$product_data = wc_get_product( $product_id );

			if ( ! $product_data ) {
				return false;
			}

			if ( $product_data->is_type( 'variation' ) ) {
				$product_id   = $product_data->get_parent_id();
				$variation_id = $product_data->get_id();
			} else {
				$product_data = wc_get_product( $variation_id ? $variation_id : $product_id );
			}
		}

		if ( ! $product_data ) {
			return false;
		}

		// This writer bypasses WC_Cart::add_to_cart(), including its variation identity check.
		if (
			$variation_id
			&& ( ! $product_data->is_type( 'variation' ) || (int) $product_data->get_parent_id() !== (int) $product_id )
		) {
			return false;
		}

		// Writes straight into cart_contents, so it redoes the purchasable/stock checks core would apply.
		// Runs outside WC_Cart's try/catch, so an unavailable Y product is skipped quietly.
		if (
			! $product_data->is_purchasable()
			|| ! $product_data->is_in_stock()
			|| ! $product_data->has_enough_stock( $quantity )
		) {
			return false;
		}

		$cart_item_data = (array) apply_filters( 'woocommerce_add_cart_item_data', $cart_item_data, $product_id, $variation_id, $quantity );

		$cart_id = WC()->cart->generate_cart_id( $product_id, $variation_id, $variation, $cart_item_data );

		$cart_item_key = WC()->cart->find_product_in_cart( $cart_id );

		// If cart_item_key is set, the item is already in the cart and its quantity will be handled by 'update_quantity_in_cart()'.
		if ( ! $cart_item_key ) {
			$cart_item_key = $cart_id;
		} else {
			$current_qty = WC()->cart->cart_contents[ $cart_item_key ]['quantity'];
			if ( isset( WC()->cart->cart_contents[ $cart_item_key ]['revx_bxgy_offer_qty'] ) ) {
				WC()->cart->cart_contents[ $cart_item_key ]['revx_bxgy_offer_qty'] += $quantity;
			}
			$cart_item_data['revx_bxgy_offer_qty'] = WC()->cart->cart_contents[ $cart_item_key ]['revx_bxgy_offer_qty'] ?? $quantity;

			// revx_offer_data is rebuilt per click; scale it to the accumulated quantity so the discount gate in get_y_item_price() compares like with like.
			if ( isset( $cart_item_data['revx_offer_data'] ) ) {
				$base_offer_qty = max( 1, (int) ( $cart_item_data['revx_bxgy_base_offer_qty'] ?? $quantity ) );
				$multiplier     = max( 1, (int) round( $cart_item_data['revx_bxgy_offer_qty'] / $base_offer_qty ) );

				$cart_item_data['revx_offer_data'] = $this->scale_offer_data( $cart_item_data['revx_offer_data'], $multiplier );
			}

			$quantity = $this->set_cart_item_quantity( $current_qty + $quantity, $cart_item_data );
		}

		$cart_item_data = array_merge(
			$cart_item_data,
			array(
				'key'          => $cart_item_key,
				'product_id'   => absint( $product_id ),
				'variation_id' => absint( $variation_id ),
				'variation'    => $variation,
				'quantity'     => $quantity,
				'data'         => $product_data,
			)
		);

		WC()->cart->cart_contents[ $cart_item_key ] = apply_filters(
			'woocommerce_add_cart_item',
			$cart_item_data,
			$cart_item_key
		);

		do_action( 'revenue_bundled_add_to_cart', $cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data, $cart_item_data['revx_campaign_id'] );

		return $cart_item_key;
	}

	/**
	 * Handles actions and updates when a trigger product is added to the cart.
	 *
	 * @param string $cart_item_key The unique key for the cart item being processed.
	 * @param array  $cart_item_data The data associated with the cart item.
	 * @param int    $product_id The ID of the product being processed.
	 * @param int    $bundle_quantity The quantity of the product being processed.
	 *
	 * @return void
	 */
	public function after_trigger_product_added_to_cart( $cart_item_key, $cart_item_data, $product_id, $bundle_quantity ) {
		if ( isset( $cart_item_data['revx_bxgy_last_trigger'], $cart_item_data['revx_offer_data'] ) ) {

			$trigger_keys   = (array) ( $cart_item_data['revx_bxgy_all_triggers_key'] ?? array() );
			$trigger_keys[] = $cart_item_key;

			foreach ( $trigger_keys as $key ) {
				// A line collected earlier can be gone by now, anything on woocommerce_add_to_cart may have removed it.
				if ( ! isset( WC()->cart->cart_contents[ $key ] ) ) {
					continue;
				}

				WC()->cart->cart_contents[ $key ]['revx_bxgy_all_triggers_key'] = $trigger_keys;
			}

			// Below the minimum X quantity, skip Y products.
			$earned = $this->get_earned_offer_count( WC()->cart, $trigger_keys );
			if ( $earned < 1 ) {
				return;
			}

			$offers = array();
			if ( ! empty( $cart_item_data['revx_y_products'] ) && is_array( $cart_item_data['revx_y_products'] ) ) {
				foreach ( $cart_item_data['revx_y_products'] as $product_data ) {
					$offers[] = array(
						'product_id'          => $product_data['product_id'],
						'quantity'            => $product_data['quantity'] ?? 1,
						'base_quantity'       => $product_data['base_quantity'] ?? $product_data['quantity'] ?? 1,
						'variation_id'        => $product_data['variation_id'] ?? '',
						'selected_attributes' => $product_data['selected_attributes'] ?? array(),
					);
				}
			} else {
				foreach ( (array) ( $cart_item_data['revx_offer_products'] ?? array() ) as $offer_product_id => $qty ) {
					$offers[] = array(
						'product_id'          => $offer_product_id,
						'quantity'            => $qty,
						'base_quantity'       => $qty,
						'variation_id'        => '',
						'selected_attributes' => array(),
					);
				}
			}

			foreach ( $offers as $offer_product ) {
				$offer_product_id = $offer_product['product_id'];
				$item_quantity    = $offer_product['quantity'];
				$variation_id     = $offer_product['variation_id'];
				$variations       = $offer_product['selected_attributes'];

				$bundle_cart_data = array(
					'revx_campaign_id'         => $cart_item_data['revx_campaign_id'],
					'revx_bxgy_offer_qty'      => $item_quantity,
					'revx_bxgy_base_offer_qty' => max( 1, (int) ( $offer_product['base_quantity'] ?? $item_quantity ) ),
					'revx_campaign_type'       => $cart_item_data['revx_campaign_type'],
					'revx_offer_data'          => $cart_item_data['revx_offer_data'],
					'revx_bxgy_by'             => $trigger_keys,
					'revx_quantity_type'       => apply_filters( 'revenue_multi_gift_for_bxgy', 'fixed' ),
					'rev_is_free_shipping'     => false,
				);

				$product = wc_get_product( $offer_product_id );
				if ( ! $product ) {
					continue;
				}
				$product_id = $product->get_id();

				if ( $product->is_type( array( 'simple', 'subscription' ) ) ) {
					$variation_id = '';
					$variations   = array();
				}

				do_action( 'revenue_bxgy_item_before_add_to_cart', $product_id, $item_quantity, $variation_id, $variations, $cart_item_data );

				$bundled_item_cart_key = $this->add_to_cart( $product, $item_quantity, $variation_id, $variations, $bundle_cart_data );

				foreach ( $trigger_keys as $key ) {
					if ( ! $bundled_item_cart_key || ! isset( WC()->cart->cart_contents[ $key ] ) ) {
						continue;
					}

					if ( ! isset( WC()->cart->cart_contents[ $key ]['revx_bxgy_items'] ) || ! is_array( WC()->cart->cart_contents[ $key ]['revx_bxgy_items'] ) ) {
						WC()->cart->cart_contents[ $key ]['revx_bxgy_items'] = array();
					}

					if ( ! in_array( $bundled_item_cart_key, WC()->cart->cart_contents[ $key ]['revx_bxgy_items'], true ) ) {
						WC()->cart->cart_contents[ $key ]['revx_bxgy_items'][] = $bundled_item_cart_key;
					}
				}

				do_action( 'revenue_bxgy_item_after_add_to_cart', $product_id, $item_quantity, $variation_id, $variations, $bundle_cart_data );
			}
		}
	}

	/**
	 * Keep the offered quantity in step with the trigger quantity.
	 *
	 * @param string   $cart_item_key Cart item key.
	 * @param int      $quantity      New quantity.
	 * @param int      $old_quantity  Previous quantity.
	 * @param array    $cart_item     Cart item data.
	 * @param \WC_Cart $cart          Cart instance.
	 * @return void
	 */
	public function after_cart_item_quantity_update( $cart_item_key, $quantity, $old_quantity, $cart_item, $cart ): void {
		static $running = false;
		if ( $running || ! $cart ) {
			return;
		}

		// The offer owns the Y quantity, so a posted change on it is reverted.
		if ( isset( $cart_item['revx_bxgy_by'] ) ) {
			if ( (int) $quantity !== (int) $old_quantity ) {
				$running = true;
				$cart->set_quantity( $cart_item_key, (int) $old_quantity, false );
				$running = false;
				wc_add_notice( __( 'The offered item quantity follows the offer and cannot be changed on its own.', 'revenue' ), 'notice' );
			}
			return;
		}

		if ( ! isset( $cart_item['revx_bxgy_items'] ) && ! isset( $cart_item['revx_bxgy_all_triggers_key'] ) ) {
			return;
		}

		$trigger_keys = isset( $cart_item['revx_bxgy_all_triggers_key'] ) && is_array( $cart_item['revx_bxgy_all_triggers_key'] )
			? $cart_item['revx_bxgy_all_triggers_key']
			: array();
		if ( ! in_array( $cart_item_key, $trigger_keys, true ) ) {
			$trigger_keys[] = $cart_item_key;
		}

		$running = true;
		$this->sync_offer_quantities( $cart, $trigger_keys );
		$running = false;
	}

	/**
	 * How many whole offers the current X quantities pay for.
	 *
	 * @param \WC_Cart $cart         Cart instance.
	 * @param array    $trigger_keys X cart item keys.
	 * @return int Offers earned, or -1 when no X line is left to measure.
	 */
	private function get_earned_offer_count( $cart, array $trigger_keys ): int {
		$earned = null;

		foreach ( $trigger_keys as $trigger_key ) {
			$trigger_item = $cart->cart_contents[ $trigger_key ] ?? null;
			if ( ! $trigger_item ) {
				continue;
			}

			$per_offer = max(
				1,
				(int) ( $trigger_item['revx_bxgy_base_trigger_qty'] ?? 1 ),
				(int) ( $trigger_item['revx_required_qty'] ?? 1 )
			);

			$line_offers = (int) floor( (int) $trigger_item['quantity'] / $per_offer );
			$earned      = null === $earned ? $line_offers : min( $earned, $line_offers );
		}

		return null === $earned ? -1 : max( 0, $earned );
	}

	/**
	 * Rescale the Y lines belonging to these X lines to the offers actually earned.
	 *
	 * @param \WC_Cart $cart         Cart instance.
	 * @param array    $trigger_keys X cart item keys.
	 * @return void
	 */
	private function sync_offer_quantities( $cart, array $trigger_keys ): void {
		$trigger_keys = array_values( array_filter( (array) $trigger_keys ) );
		if ( empty( $trigger_keys ) ) {
			return;
		}

		$earned = $this->get_earned_offer_count( $cart, $trigger_keys );
		if ( $earned < 0 ) {
			return;
		}

		$multiplier = $earned;

		foreach ( $trigger_keys as $trigger_key ) {
			if ( isset( $cart->cart_contents[ $trigger_key ]['revx_offer_data'] ) ) {
				$cart->cart_contents[ $trigger_key ]['revx_offer_data'] = $this->scale_offer_data( $cart->cart_contents[ $trigger_key ]['revx_offer_data'], $multiplier );
			}
		}

		foreach ( $cart->get_cart() as $key => $cart_item ) {
			if ( empty( $cart_item['revx_bxgy_by'] ) || ! is_array( $cart_item['revx_bxgy_by'] ) ) {
				continue;
			}
			if ( ! array_intersect( $trigger_keys, $cart_item['revx_bxgy_by'] ) ) {
				continue;
			}

			$per_offer = max( 1, (int) ( $cart_item['revx_bxgy_base_offer_qty'] ?? $cart_item['revx_bxgy_offer_qty'] ?? 1 ) );
			$target    = $per_offer * $multiplier;

			$cart->cart_contents[ $key ]['revx_bxgy_offer_qty'] = $target;
			$cart->cart_contents[ $key ]['revx_offer_data']     = $this->scale_offer_data( $cart_item['revx_offer_data'] ?? array(), $multiplier );

			if ( (int) $cart_item['quantity'] !== $target ) {
				$cart->set_quantity( $key, $target, false );
			}
		}
	}

	/**
	 * Restate offer rule quantities for the given number of offers.
	 *
	 * @param mixed $offers     Offer rules stored on the cart line.
	 * @param int   $multiplier Offers earned.
	 * @return array
	 */
	private function scale_offer_data( $offers, int $multiplier ): array {
		if ( ! is_array( $offers ) ) {
			return array();
		}

		foreach ( $offers as $index => $offer ) {
			if ( ! is_array( $offer ) ) {
				continue;
			}
			$per_offer                         = max( 1, (int) ( $offer['base_quantity'] ?? $offer['quantity'] ?? 1 ) );
			$offers[ $index ]['base_quantity'] = $per_offer;
			$offers[ $index ]['quantity']      = $per_offer * $multiplier;
		}

		return $offers;
	}

	/**
	 * Determines if a cart item is eligible for a discount.
	 *
	 * @param array $cart_item The data associated with the cart item.
	 * @return bool
	 */
	public function is_eligible_for_discount( $cart_item ) {
		$parents = isset( $cart_item['revx_bxgy_by'] ) ? $cart_item['revx_bxgy_by'] : array();

		if ( isset( $cart_item['revx_required_qty'] ) && $cart_item['quantity'] >= $cart_item['revx_required_qty'] ) {
			return true;
		}

		if ( ! is_array( $parents ) ) {
			return false;
		}

		$status = true;
		foreach ( $parents as $parent_key ) {
			$parent_item = isset( WC()->cart->cart_contents[ $parent_key ] ) ? WC()->cart->cart_contents[ $parent_key ] : false;

			if ( ! ( $parent_item && isset( $parent_item['revx_required_qty'] ) && $parent_item['quantity'] >= $parent_item['revx_required_qty'] ) ) {
				$status = false;
				break;
			}
		}

		return $status;
	}

	/**
	 * Set Price on Cart.
	 *
	 * @param array $cart_item Cart Item.
	 * @param int   $campaign_id Campaign ID.
	 * @return void
	 */
	public function set_price_on_cart( $cart_item, $campaign_id, $campaign = null ) {

		$prices = $this->resolve_cart_unit_prices( $cart_item, $campaign );

		Campaign_Pricing_Util::apply_cart_product_prices(
			$cart_item['data'],
			$prices['offered'],
			$prices['compare_at']
		);
	}

	/**
	 * Sum the base prices of a campaign's Y cart lines.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $price_basis Campaign price basis.
	 * @return float
	 */
	private function get_cart_y_products_regular_total( int $campaign_id, string $price_basis ): float {
		$total = 0.0;
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return 0.0;
		}
		foreach ( WC()->cart->get_cart() as $cart_item ) {
			if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_bxgy_by'] ) && (int) $cart_item['revx_campaign_id'] === $campaign_id ) {
				$qty    = max( 1, (int) $cart_item['quantity'] );
				$price  = Campaign_Pricing_Util::resolve_campaign_base_price( $cart_item, $price_basis );
				$total += $price * $qty;
			}
		}
		return $total;
	}

	/**
	 * Resolve pre-tax compare-at and offered unit prices for a BXGY cart line.
	 *
	 * @param array      $cart_item Cart item.
	 * @param array|null $campaign  Optional campaign payload.
	 * @return array{compare_at:float,offered:float}
	 */
	private function resolve_cart_unit_prices( array $cart_item, $campaign = null ): array {
		$campaign_id = intval( $cart_item['revx_campaign_id'] );
		if ( ! is_array( $campaign ) ) {
			$campaign = revenue()->get_campaign_data( $campaign_id );
		}
		$is_y_product = isset( $cart_item['revx_bxgy_by'] );
		$price_basis  = ( $is_y_product && is_array( $campaign ) )
			? Campaign_Pricing_Util::pricing_basis_from_campaign( $campaign )
			: Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE;

		$compare_at = Campaign_Pricing_Util::resolve_compare_at_price( $cart_item, $price_basis );
		// Baseline is in store base currency, so fixed amounts must stay unconverted too.
		$offered = (float) Currency_Switcher_Manager::in_base_domain(
			function () use ( $cart_item, $campaign ) {
				return $this->get_y_item_price( $cart_item, $campaign );
			}
		);

		return array(
			'compare_at' => $compare_at,
			'offered'    => $offered,
		);
	}

	/**
	 * Cart Item Price.
	 *
	 * @param string $subtotal Subtotal.
	 * @param array  $cart_item Cart Item.
	 * @return string
	 */
	public function cart_item_price( $subtotal, $cart_item ) {
		if ( isset( $cart_item['revx_campaign_id'], $cart_item['revx_campaign_type'] ) ) {
			$campaign = revenue()->get_campaign_data( (int) $cart_item['revx_campaign_id'] );
			if ( is_array( $campaign ) && ! Campaign_Service::instance()->is_campaign_eligible( $campaign ) ) {
				return $subtotal;
			}
			$prices = $this->resolve_cart_unit_prices( $cart_item );

			// Both amounts are in store base currency, the markup shows the active one.
			return Campaign_Pricing_Util::format_cart_item_price_html(
				$cart_item['data'],
				Currency_Switcher_Manager::convert_price( $prices['compare_at'] ),
				Currency_Switcher_Manager::convert_price( $prices['offered'] )
			);
		}

		return $subtotal;
	}

	/**
	 * Get Y Item Price.
	 *
	 * @param array $cart_item Cart Item.
	 * @return string|float
	 */
	public function get_y_item_price( $cart_item, $campaign = null ) {

		if ( ! empty( $cart_item['revx_native_bxgy_parent'] ) ) {
			$native_campaign = is_array( $campaign )
				? $campaign
				: (array) revenue()->get_campaign_data(
					$cart_item['revx_campaign_id']
				);

			return $this->native_bxgy_y_price(
				$cart_item,
				$native_campaign
			);
		}

		$campaign_id = intval( $cart_item['revx_campaign_id'] );
		$offers      = isset( $cart_item['revx_offer_data'] ) && is_array( $cart_item['revx_offer_data'] )
			? $cart_item['revx_offer_data']
			: $this->get_discount_rules( $campaign_id );

		$item_product_id   = (int) $cart_item['product_id'];
		$item_variation_id = (int) $cart_item['variation_id'];
		$product_id        = $item_variation_id ? $item_variation_id : $item_product_id;
		$cart_quantity     = $cart_item['quantity'];

		if ( ! is_array( $campaign ) ) {
			$campaign = revenue()->get_campaign_data( $campaign_id );
		}

		if ( isset( $cart_item['revx_bxgy_by'] ) && $this->is_eligible_for_discount( $cart_item ) ) {
			$price_basis    = is_array( $campaign ) ? Campaign_Pricing_Util::pricing_basis_from_campaign( $campaign ) : Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE;
			$active_price   = Campaign_Pricing_Util::resolve_campaign_base_price( $cart_item, $price_basis );
			$offered_price  = $active_price;
			$filtered_price = apply_filters( 'revenue_base_price_for_discount_filter', $active_price, Campaign_Pricing_Util::sale_price_for_filter( $cart_item['data'] ) );

			$offered_price = $filtered_price;

			$settings  = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] )
				? $campaign['campaign_settings']
				: array();
			$offer_all = isset( $settings['offer_all'] ) && is_array( $settings['offer_all'] )
				? $settings['offer_all']
				: array();
			$offer_on  = $settings['offer_on'] ?? 'all_product';
			if ( is_array( $offers ) ) {
				// Legacy (non-native) path only: native Y lines return earlier via native_bxgy_y_price().
				// When two offer rows match the same product, last wins (same as volume discount).
				foreach ( $offers as $offer ) {
					$offer_type  = '';
					$offer_value = '';
					$offer_qty   = apply_filters( 'revenue_bxgy_eligible_offer_qty', $offer['quantity'], $cart_item );

					$is_in_products = in_array( $item_product_id, $offer['products'] ) ||
										in_array( (string) $item_product_id, $offer['products'] ) ||
										( $item_variation_id > 0 && ( in_array( $item_variation_id, $offer['products'] ) || in_array( (string) $item_variation_id, $offer['products'] ) ) );

					if ( $is_in_products && $offer_qty >= $cart_quantity ) {
						$offer_type  = $offer['type'];
						$offer_value = $offer['value'];
					} else {
						continue;
					}

					if ( $offer_type && ( $offer_value || 'free' === $offer_type || \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::sets_price( $offer_type ) ) ) {
						$resolved = apply_filters( 'revenue_bxgy_offer_unit_price', null, (float) $filtered_price, (string) $offer_type, (float) $offer_value, (int) $cart_quantity, $settings );
						if ( null !== $resolved ) {
							$offered_price = (float) $resolved;
						} elseif ( \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::is_fixed( $offer_type ) ) {
							// Fixed types are line-level amounts: apply to the total Y regular, then scale each unit by the ratio.
							$y_regular_total = $this->get_cart_y_products_regular_total( $campaign_id, $price_basis );
							if ( $y_regular_total > 0 ) {
								$y_offered_total = Campaign_Pricing_Util::calculate_discounted_price( $y_regular_total, $offer_type, (float) $offer_value );
								$ratio           = $y_offered_total / $y_regular_total;
								$offered_price   = (float) ( $filtered_price * $ratio );
							} else {
								$offered_price = (float) $filtered_price;
							}
						} else {
							$offered_price = (float) Campaign_Pricing_Util::calculate_discounted_price(
								(float) $filtered_price,
								$offer_type,
								(float) $offer_value
							);
						}
					}
				}
			}
		} else {
			$offered_price = isset( $cart_item['revx_base_active_price'] ) ? (float) $cart_item['revx_base_active_price'] : (float) $cart_item['data']->get_price();
		}

		return apply_filters( 'revenue_campaign_buy_x_get_y_price', $offered_price, $product_id );
	}

	/**
	 * Sets the quantity of a cart item based on its type and offer quantity.
	 *
	 * @param int   $quantity   The current quantity of the cart item.
	 * @param array $cart_item The data associated with the cart item.
	 * @return int
	 */
	public function set_cart_item_quantity( $quantity, $cart_item ) {
		if ( ! isset( $cart_item['revx_quantity_type'], $cart_item['revx_bxgy_offer_qty'] ) ) {
			return $quantity;
		}

		if ( 'fixed' === $cart_item['revx_quantity_type'] ) {
			$quantity = $cart_item['revx_bxgy_offer_qty'];
		} else {
			$base_offer_qty     = $cart_item['revx_bxgy_offer_qty'];
			$eligible_offer_qty = apply_filters( 'revenue_bxgy_eligible_offer_qty', $base_offer_qty, $cart_item );
			$quantity           = $eligible_offer_qty >= $quantity ? $quantity : $eligible_offer_qty;
		}

		return $quantity;
	}

	public function get_create_defaults( array $args = array() ): array {
		$template_id                           = (string) ( $args['template_id'] ?? '' );
		$defaults                              = parent::get_create_defaults( $args );
		$defaults['campaign_trigger_relation'] = 'and';
		$defaults['campaign_settings']         = array(
			'x_products'            => array(),
			'y_products'            => array(),
			'minimum_x_quantity'    => 2,
			'y_product_optional'    => false,
			'repeat_y_for_every_x'  => true,
			'offer_on'              => 'all_product',
			'offer_all'             => array(
				'offer_value' => 0,
				'offer_type'  => 'percentage',
			),
			'pricing_basis'         => Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE,
			'in_cart_behavior'      => 'do_nothing',
			'product_click_action'  => 'go_to_product_page',
			'animation_type'        => 'none',
			'animation_loop_delay'  => 0,
			'skip_add_to_cart'      => false,
			'disable_coupon_field'  => false,
			'allow_quantity'        => false,
			'free_shipping_enabled' => false,
			'trigger_settings'      => array(
				'trigger_type'                => 'specific_products',
				'trigger_ids'                 => array(),
				'trigger_exclude_product_ids' => array(),
			),
			'css_class'             => '',
			'css_id'                => '',
		);
		$defaults['text_settings']             = array(
			'heading'                   => __( 'Buy {qty-x}, Get {qty-y} Addons', 'revenue' ),
			'subheading'                => '',
			'badge_text'                => __( 'Save {discount_value}', 'revenue' ),
			'buy_badge_text'            => __( 'Buy {qty}', 'revenue' ),
			'button_text'               => __( 'Add to Cart', 'revenue' ),
			'buy_x_get_y_combine_title' => __( 'Get {discount_value} OFF', 'revenue' ),
			'total_price_title'         => __( 'Total Price', 'revenue' ),
			'free_shipping_message'     => '',
		);
		$defaults['countdown_settings']        = array(
			'enabled'          => false,
			'duration_minutes' => 0,
			'message'          => __( 'Hurry up! Offer ends in:', 'revenue' ),
		);

		$template_overrides = array(
			'bxgy_list_layout'              => array(
				'campaign_settings' => array(
					'offer_on' => 'all_product',
				),
			),
			'bxgy_combine_product_discount' => array(
				'campaign_settings' => array(
					'offer_on' => 'all_product',
				),
			),
		);

		if ( $template_id && isset( $template_overrides[ $template_id ] ) ) {
			$override = $template_overrides[ $template_id ];
			if ( isset( $override['campaign_settings'] ) && is_array( $override['campaign_settings'] ) ) {
				$defaults['campaign_settings'] = array_merge(
					(array) ( $defaults['campaign_settings'] ?? array() ),
					$override['campaign_settings']
				);
				unset( $override['campaign_settings'] );
			}
			$defaults = array_merge( $defaults, $override );
		}

		return $defaults;
	}

	public function normalize_args( $args, $is_update = false ) {
		// $was_legacy comes from the stored row's version, not $args: the builder stamps campaign_version '3.0.0' on every payload.
		$raw_trigger_items = $args['campaign_trigger_items'] ?? null;
		$was_legacy        = $is_update && ! Campaign_Compatibility::is_native_v3_campaign(
			array( 'campaign_version' => $args[ Campaign_Service::STORED_CAMPAIGN_VERSION ] ?? '' )
		);
		$edits_campaign    = ! empty( $args[ Campaign_Service::SAVE_CARRIES_SETTINGS ] );

		$this->was_legacy_going_into_save = $was_legacy;

		// Read before merge_default_groups() invents one, so "absent" stays distinguishable.
		$posted_min_x_quantity = isset( $args['campaign_settings']['minimum_x_quantity'] )
			? max( 1, (int) $args['campaign_settings']['minimum_x_quantity'] )
			: 0;

		// Before the parent copies trigger_type into the campaign_trigger_type column.
		if ( isset( $args['campaign_settings'] ) && is_array( $args['campaign_settings'] ) ) {
			$args['campaign_settings'] = $this->canonicalize_trigger_type( $args['campaign_settings'] );
		}

		$args     = parent::normalize_args( $args, $is_update );
		$defaults = $this->get_create_defaults( $args );

		$args = $this->merge_default_groups(
			$args,
			$defaults,
			array( 'campaign_settings', 'design_settings', 'text_settings', 'countdown_settings' )
		);

		$helper     = Campaign_Data_Helper::instance();
		$x_products = $helper->normalize_product_rows(
			(array) ( $args['campaign_settings']['x_products'] ?? array() ),
			true
		);
		$y_products = $helper->normalize_product_rows(
			(array) ( $args['campaign_settings']['y_products'] ?? array() ),
			true
		);

		if ( empty( $x_products ) && empty( $y_products ) && ! empty( $raw_trigger_items ) && is_array( $raw_trigger_items ) ) {
			foreach ( $raw_trigger_items as $item ) {
				$prod = array(
					'product_id'     => $item['item_id'] ?? 0,
					'variation_id'   => $item['variation_id'] ?? 0,
					'quantity'       => $item['quantity'] ?? 1,
					'discount_value' => $item['discount_value'] ?? 0,
					'discount_type'  => $item['discount_type'] ?? 'percentage',
					'item_type'      => $item['item_type'] ?? 'products',
				);
				if ( ( $item['role'] ?? '' ) === 'bxgy_x' ) {
					$x_products[] = $prod;
				} elseif ( ( $item['role'] ?? '' ) === 'bxgy_y' ) {
					$y_products[] = $prod;
				}
			}
		}

		$args['campaign_settings']['x_products'] = $x_products;
		$args['campaign_settings']['y_products'] = $y_products;

		$min_x_quantity = $posted_min_x_quantity;

		if ( ! $min_x_quantity ) {
			if ( $is_update ) {
				// Revenue 2.x held the minimum per X row; seed from the largest stored X quantity (a status-only PATCH comes through here too).
				$min_x_quantity = 1;
				foreach ( $x_products as $x_product ) {
					$min_x_quantity = max( $min_x_quantity, (int) ( $x_product['quantity'] ?? 1 ) );
				}
			} else {
				$min_x_quantity = max( 1, (int) ( $defaults['campaign_settings']['minimum_x_quantity'] ?? 1 ) );
			}
		}

		$args['campaign_settings']['minimum_x_quantity'] = $min_x_quantity;

		// A legacy campaign keeps per-row quantities: the legacy cart path reads each as `revx_required_qty`.
		if ( ! $was_legacy ) {
			foreach ( $args['campaign_settings']['x_products'] as &$x_product ) {
				$x_product['quantity'] = $min_x_quantity;
			}
			unset( $x_product );
		}

		$args['campaign_settings']['y_product_optional'] = ! empty(
			$args['campaign_settings']['y_product_optional']
		);

		$trigger_settings = $args['campaign_settings']['trigger_settings'] ?? array();
		if (
			empty( $trigger_settings['trigger_ids'] ) &&
			in_array( $trigger_settings['trigger_type'] ?? '', array( 'specific_products', 'products' ), true )
		) {
			$trigger_settings['trigger_ids']               = $this->extract_trigger_ids_from_products( $x_products );
			$args['campaign_settings']['trigger_settings'] = $trigger_settings;
		}

		$args['campaign_trigger_items'] = $this->build_trigger_items_from_xy_products( $x_products, $y_products, $args['campaign_settings'] ?? array() );
		$plus_trigger_items             = $helper->build_db_trigger_rows( $trigger_settings );
		if ( ! empty( $plus_trigger_items ) ) {
			$args['campaign_trigger_items'] = array_merge( $args['campaign_trigger_items'], $plus_trigger_items );
		}

		$args['campaign_trigger_relation'] = $this->resolve_trigger_relation_for_x_products( $x_products );

		$args['campaign_settings']['pricing_basis'] = Campaign_Pricing_Util::normalize_price_basis(
			(string) ( $args['campaign_settings']['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE )
		);

		if ( $was_legacy ) {
			$args = $edits_campaign
				? $this->migrate_legacy_campaign( $args )
				: $this->keep_campaign_legacy( $args );
		}

		return $args;
	}

	/**
	 * Rewrite a pre-3.0.0 campaign into the native Add to Cart shape.
	 *
	 * Only called when the merchant edited the campaign; `x_products` stays as the only record of the old shape.
	 *
	 * @param array $args Normalized campaign arguments.
	 * @return array
	 */
	private function migrate_legacy_campaign( array $args ): array {
		$args = Buy_X_Get_Y_Native_Atc::normalize_placement_for_native( $args );

		$args['campaign_version'] = REVENUE_VER;

		return $args;
	}

	/**
	 * Undo the version stamp the parent adds to anything missing one.
	 *
	 * A status-only PATCH must not promote a legacy row to native, so the stamp is dropped.
	 *
	 * @param array $args Normalized campaign arguments.
	 * @return array
	 */
	private function keep_campaign_legacy( array $args ): array {
		unset( $args['campaign_version'] );

		return $args;
	}

	public function prepare_response( array $campaign ): array {
		$campaign = parent::prepare_response( $campaign );
		$defaults = $this->get_create_defaults( $campaign );

		$campaign = $this->merge_default_groups(
			$campaign,
			$defaults,
			array( 'campaign_settings', 'design_settings', 'text_settings', 'countdown_settings' )
		);

		$helper   = Campaign_Data_Helper::instance();
		$settings = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] )
			? $this->canonicalize_trigger_type( $campaign['campaign_settings'] )
			: array();
		if ( 'only_campaign_products' === ( $campaign['campaign_trigger_type'] ?? '' ) ) {
			$campaign['campaign_trigger_type'] = 'specific_products';
		}

		$settings['x_products'] = $helper->hydrate_product_rows(
			(array) ( $settings['x_products'] ?? array() )
		);
		$settings['y_products'] = $helper->hydrate_product_rows(
			(array) ( $settings['y_products'] ?? array() )
		);

		$offer_all             = isset( $settings['offer_all'] ) && is_array( $settings['offer_all'] ) ? $settings['offer_all'] : array();
		$offer_all_fields      = $helper->normalize_discount_fields(
			(string) ( $offer_all['offer_type'] ?? 'percentage' ),
			$offer_all['offer_value'] ?? 0
		);
		$settings['offer_all'] = array(
			'offer_value' => $offer_all_fields['value'],
			'offer_type'  => $offer_all_fields['type'],
		);
		$settings['offer_on']  = sanitize_key( (string) ( $settings['offer_on'] ?? 'all_product' ) );

		$design = isset( $campaign['design_settings'] ) && is_array( $campaign['design_settings'] )
			? $campaign['design_settings']
			: array();
		if ( empty( $design['template_id'] ) && ! empty( $campaign['template_id'] ) ) {
			$design['template_id'] = (string) $campaign['template_id'];
		}
		$campaign['design_settings']           = $design;
		$campaign['campaign_trigger_relation'] = $this->resolve_trigger_relation_for_x_products(
			(array) ( $settings['x_products'] ?? array() )
		);

		$trigger_settings = $settings['trigger_settings'] ?? array();
		if (
			empty( $trigger_settings['trigger_ids'] ) &&
			in_array( $trigger_settings['trigger_type'] ?? '', array( 'specific_products', 'products' ), true )
		) {
			$trigger_settings['trigger_ids'] = $this->extract_trigger_ids_from_products( (array) $settings['x_products'] );
			$settings['trigger_settings']    = $trigger_settings;
		}

		$campaign['campaign_settings']      = $settings;
		$campaign['campaign_trigger_items'] = $this->build_trigger_items_from_xy_products(
			(array) $settings['x_products'],
			(array) $settings['y_products'],
			$settings
		);
		$campaign['display_in_items']       = $helper->hydrate_display_in_items(
			$trigger_settings
		);
		if (
			in_array( $trigger_settings['trigger_type'] ?? '', array( 'specific_products', 'products', 'campaign_plus_specific_products' ), true ) &&
			empty( $campaign['display_in_items']['products'] ) &&
			! empty( $settings['x_products'] )
		) {
			$campaign['display_in_items']['products'] = array_values(
				array_map(
					static function ( $product ) {
						return array(
							'id'            => (int) ( $product['variation_id'] ?: $product['product_id'] ),
							'product_id'    => (int) ( $product['product_id'] ?? 0 ),
							'variation_id'  => (int) ( $product['variation_id'] ?? 0 ),
							'name'          => $product['name'] ?? $product['item_name'] ?? '',
							'item_name'     => $product['item_name'] ?? $product['name'] ?? '',
							'imgSrc'        => $product['imgSrc'] ?? $product['thumbnail'] ?? null,
							'thumbnail'     => $product['thumbnail'] ?? $product['imgSrc'] ?? null,
							'regular_price' => $product['regular_price'] ?? '',
							'url'           => $product['url'] ?? '',
							'type'          => $product['type'] ?? '',
						);
					},
					(array) $settings['x_products']
				)
			);
		}

		return $campaign;
	}

	public function validate_args( $args ) {
		$parent_validation = parent::validate_args( $args );

		if ( is_wp_error( $parent_validation ) ) {
			return $parent_validation;
		}

		return $this->validate_bxgy_settings( (array) ( $args['campaign_settings'] ?? array() ) );
	}

	/**
	 * BXGY-specific checks the builder can't enforce on its own.
	 *
	 * @param array $settings Normalized campaign_settings.
	 * @return true|\WP_Error
	 */
	private function validate_bxgy_settings( array $settings ) {
		$offer_on = (string) ( $settings['offer_on'] ?? 'all_product' );

		$result = Campaign_Validator::validate_enum( $offer_on, array( 'all_product', 'specific_product' ), 'offer_on' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$result = Campaign_Validator::validate_positive_integer( $settings['minimum_x_quantity'] ?? 1, 'minimum_x_quantity' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( 'all_product' === $offer_on ) {
			$offer_all = (array) ( $settings['offer_all'] ?? array() );

			return $this->validate_bxgy_discount_amount(
				(string) ( $offer_all['offer_type'] ?? 'percentage' ),
				$offer_all['offer_value'] ?? 0,
				'offer_all.offer_value'
			);
		}

		foreach ( (array) ( $settings['y_products'] ?? array() ) as $index => $row ) {
			$type  = (string) ( $row['discount_type'] ?? '' );
			$value = $row['discount_value'] ?? null;

			if ( in_array( $type, array( 'free', 'no_discount' ), true ) ) {
				continue;
			}

			// Zero is a valid discount (Y at full price); only negative or out-of-range values fail.
			if ( null === $value || '' === $value ) {
				$value = 0;
			}

			$result = $this->validate_bxgy_discount_amount( $type, $value, "y_products[$index].discount_value" );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		return true;
	}

	/**
	 * Validate a discount amount against the bounds its type implies.
	 *
	 * @param string $type  Discount type (a registered discount type slug).
	 * @param mixed  $value Raw discount value.
	 * @param string $field Field name, for error messaging.
	 * @return true|\WP_Error
	 */
	private function validate_bxgy_discount_amount( string $type, $value, string $field ) {
		if ( 'percentage' === $type ) {
			return Campaign_Validator::validate_percentage( $value, $field );
		}

		return Campaign_Validator::validate_non_negative_number( $value, $field );
	}


	/**
	 * Build normalized offer rows from BXGY trigger items (Y-side only).
	 *
	 * @param array $args Campaign payload.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_offer_item_rows( array $args ): array {
		$settings  = isset( $args['campaign_settings'] ) && is_array( $args['campaign_settings'] ) ? $args['campaign_settings'] : array();
		$offer_all = isset( $settings['offer_all'] ) && is_array( $settings['offer_all'] ) ? $settings['offer_all'] : array();
		$rows      = array();

		foreach ( (array) ( $args['campaign_trigger_items'] ?? array() ) as $item ) {
			$role = $item['role'] ?? $item['item_role'] ?? '';
			if ( 'bxgy_y' !== $role ) {
				continue;
			}

			$product_id = (int) ( $item['item_id'] ?? 0 );
			if ( ! $product_id ) {
				continue;
			}

			$discount       = apply_filters(
				'revenue_bxgy_row_discount',
				array( 'type' => $offer_all['offer_type'] ?? 'percentage', 'value' => $offer_all['offer_value'] ?? 0 ),
				$item,
				$settings,
				'offer_row'
			);
			$discount_type  = $discount['type'];
			$discount_value = (float) $discount['value'];

			$rows[] = array(
				'product_id'     => $product_id,
				'variation_id'   => (int) ( $item['variation_id'] ?? 0 ),
				'item_type'      => 'bxgy_y',
				'quantity'       => (int) ( $item['quantity'] ?? $item['item_quantity'] ?? 1 ),
				'discount_type'  => $discount_type,
				'discount_value' => $discount_value,
			);
		}

		return $rows;
	}

	private function get_discount_rules( int $campaign_id ): array {
		$campaign = revenue()->get_campaign_data( $campaign_id );
		if ( ! is_array( $campaign ) ) {
			return array();
		}

		$settings  = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] )
			? $campaign['campaign_settings']
			: array();
		$offer_all = isset( $settings['offer_all'] ) && is_array( $settings['offer_all'] )
			? $settings['offer_all']
			: array();

		$rules = array();
		foreach ( (array) ( $campaign['campaign_trigger_items'] ?? array() ) as $item ) {
			$role = $item['role'] ?? $item['item_role'] ?? '';
			if ( 'bxgy_y' !== $role ) {
				continue;
			}

			$product_id   = (int) ( $item['item_id'] ?? 0 );
			$variation_id = (int) ( $item['variation_id'] ?? 0 );
			if ( ! $product_id ) {
				continue;
			}

			$discount       = apply_filters(
				'revenue_bxgy_row_discount',
				array( 'type' => $offer_all['offer_type'] ?? 'percentage', 'value' => $offer_all['offer_value'] ?? 0 ),
				$item,
				$settings,
				'offer_row'
			);
			$discount_type  = $discount['type'];
			$discount_value = $discount['value'];

			$rules[] = array(
				'products' => $variation_id > 0 ? array( $variation_id ) : array( $product_id ),
				'quantity' => (int) ( $item['quantity'] ?? $item['item_quantity'] ?? 1 ),
				'type'     => $discount_type,
				'value'    => $discount_value,
			);
		}

		return $rules;
	}

	/**
	 * Resolve trigger relation for BXGY buy products.
	 *
	 * Multiple X products use AND so the storefront lists every buy line and the cart requires all.
	 *
	 * @param array $x_products X product rows.
	 * @return string
	 */
	private function resolve_trigger_relation_for_x_products( array $x_products ): string {
		if ( count( $x_products ) <= 1 ) {
			return 'or';
		}

		return 'and';
	}

	/**
	 * BXGY has no "Only Campaign Products" option; read it as Specific Products, like the builder does.
	 *
	 * @param array $settings Campaign settings.
	 * @return array
	 */
	private function canonicalize_trigger_type( array $settings ): array {
		if ( 'only_campaign_products' === ( $settings['trigger_settings']['trigger_type'] ?? '' ) ) {
			$settings['trigger_settings']['trigger_type'] = 'specific_products';
		}

		return $settings;
	}

	private function build_trigger_items_from_xy_products( array $x_products, array $y_products, array $settings = array() ): array {
		$rows      = array();
		$offer_all = $settings['offer_all'] ?? array();

		foreach ( $x_products as $index => $product ) {
			$item_id = (int) ( $product['product_id'] ?? $product['item_id'] ?? $product['id'] ?? 0 );
			if ( ! $item_id ) {
				continue;
			}
			$rows[] = array(
				'item_id'        => $item_id,
				'item_type'      => $product['item_type'] ?? 'products',
				'item_name'      => $product['item_name'] ?? $product['name'] ?? '',
				'variation_id'   => (int) ( $product['variation_id'] ?? 0 ),
				'quantity'       => (int) ( $product['quantity'] ?? 1 ),
				'discount_value' => (float) ( $product['discount_value'] ?? 0 ),
				'discount_type'  => $product['discount_type'] ?? 'percentage',
				'role'           => 'bxgy_x',
				'sort_order'     => (int) ( $product['sort_order'] ?? $index ),
			);
		}

		foreach ( $y_products as $index => $product ) {
			$item_id = (int) ( $product['product_id'] ?? $product['item_id'] ?? $product['id'] ?? 0 );
			if ( ! $item_id ) {
				continue;
			}
			$discount       = apply_filters(
				'revenue_bxgy_row_discount',
				array( 'type' => $offer_all['offer_type'] ?? 'percentage', 'value' => $offer_all['offer_value'] ?? 0 ),
				$product,
				$settings,
				'trigger_row'
			);
			$discount_type  = $discount['type'];
			$discount_value = (float) $discount['value'];
			$rows[]         = array(
				'item_id'        => $item_id,
				'item_type'      => $product['item_type'] ?? 'products',
				'item_name'      => $product['item_name'] ?? $product['name'] ?? '',
				'variation_id'   => (int) ( $product['variation_id'] ?? 0 ),
				'quantity'       => (int) ( $product['quantity'] ?? 1 ),
				'discount_value' => $discount_value,
				'discount_type'  => $discount_type,
				'role'           => 'bxgy_y',
				'sort_order'     => (int) ( $product['sort_order'] ?? $index ),
			);
		}

		return $rows;
	}

	private function extract_trigger_ids_from_products( array $products ): array {
		$ids = array();
		foreach ( $products as $product ) {
			$variation_id = (int) ( $product['variation_id'] ?? 0 );
			$product_id   = (int) ( $product['product_id'] ?? $product['item_id'] ?? $product['id'] ?? 0 );
			$id           = $variation_id ?: $product_id;
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		return array_values( array_unique( $ids ) );
	}
}
