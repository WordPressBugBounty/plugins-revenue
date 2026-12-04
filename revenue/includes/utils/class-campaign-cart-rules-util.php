<?php
/**
 * Campaign Cart Rules Utility.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils;

use Revenue\Includes\Campaigns\Interfaces\Extra_Product_Allowlist_Provider;

defined( 'ABSPATH' ) || exit;

/**
 * Utility functions for parsing campaign cart/discount rules and tiers.
 */
class Campaign_Cart_Rules_Util {

	/**
	 * Hard ceiling on a shopper-raised upsell quantity, matching Wow_Bundle_Frontend::EXTRA_QTY_MAX.
	 */
	const UPSELL_QTY_MAX = 999;

	/**
	 * Normalize nested product data posted by campaign templates.
	 *
	 * @param mixed $products Posted products.
	 * @return array
	 */
	public static function normalize_posted_products( $products ): array {
		if ( ! is_array( $products ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $products as $product ) {
			if ( ! is_array( $product ) ) {
				continue;
			}

			$product_id = isset( $product['product_id'] ) ? absint( $product['product_id'] ) : 0;
			if ( ! $product_id ) {
				continue;
			}

			$normalized[] = array(
				'product_id'          => $product_id,
				'quantity'            => isset( $product['quantity'] ) ? max( 1, absint( $product['quantity'] ) ) : 1,
				'variation_id'        => isset( $product['variation_id'] ) ? absint( $product['variation_id'] ) : 0,
				'selected_attributes' => isset( $product['selected_attributes'] ) ? revenue()->sanitize_posted_attributes( $product['selected_attributes'] ) : array(),
				'type'                => isset( $product['type'] ) ? sanitize_key( wp_unslash( $product['type'] ) ) : '',
				'extra_product_type'  => isset( $product['extra_product_type'] ) ? sanitize_key( wp_unslash( $product['extra_product_type'] ) ) : '',
				'is_x_product'        => isset( $product['is_x_product'] ) ? sanitize_text_field( wp_unslash( $product['is_x_product'] ) ) : '',
				'is_trigger'          => isset( $product['is_trigger'] ) ? sanitize_text_field( wp_unslash( $product['is_trigger'] ) ) : '',
			);
		}

		return $normalized;
	}

	/**
	 * Validate posted "extra" cart items (gifts, upsells, offer products) against the campaign's
	 * config before WC()->cart->add_to_cart(). Items outside the allow-list are dropped, others
	 * clamped (upsell quantity is a floor, see resolve_allowed_quantity()). Main products pass through.
	 *
	 * @param Extra_Product_Allowlist_Provider $handler         Campaign handler providing the allow-list.
	 * @param array                            $campaign        Campaign data.
	 * @param array                            $posted_products Normalized posted products.
	 * @param array                            $context         Extra handler context, e.g. array( 'tier_index' => int ).
	 * @return array Filtered/clamped posted products.
	 */
	public static function filter_products_against_allowlist( Extra_Product_Allowlist_Provider $handler, array $campaign, array $posted_products, array $context = array() ): array {
		$allowlist_cache = array();
		$filtered        = array();

		foreach ( $posted_products as $product ) {
			if ( ! is_array( $product ) ) {
				continue;
			}

			$bucket = $handler->resolve_extra_product_bucket( $product, $campaign, $context );
			if ( null === $bucket ) {
				$filtered[] = $product;
				continue;
			}

			if ( ! array_key_exists( $bucket, $allowlist_cache ) ) {
				$allowlist_cache[ $bucket ] = $handler->get_extra_product_allowlist( $campaign, $bucket, $context );
			}
			$allowlist = $allowlist_cache[ $bucket ];

			$product_id   = absint( $product['product_id'] ?? 0 );
			$variation_id = absint( $product['variation_id'] ?? 0 );
			$exact_key    = $product_id . ':' . $variation_id;
			$wildcard_key = $product_id . ':0';

			$max_quantity = null;
			if ( isset( $allowlist[ $exact_key ] ) ) {
				$max_quantity = $allowlist[ $exact_key ];
			} elseif ( 0 !== $variation_id && isset( $allowlist[ $wildcard_key ] ) ) {
				$max_quantity = $allowlist[ $wildcard_key ];
			}

			if ( null === $max_quantity ) {
				continue; // Not a configured product for this bucket — drop it.
			}

			if ( $variation_id ) {
				$variation_product = wc_get_product( $variation_id );
				if (
					! $variation_product
					|| ! $variation_product->is_type( 'variation' )
					|| (int) $variation_product->get_parent_id() !== $product_id
				) {
					continue; // A wildcard permits this parent's children only.
				}
			}

			$product['quantity'] = self::resolve_allowed_quantity( $bucket, absint( $product['quantity'] ?? 1 ), $max_quantity );
			$filtered[]          = $product;
		}

		return $filtered;
	}

	/**
	 * How many units of an allow-listed extra row to actually add.
	 *
	 * Gift and offer rows: configured quantity is a ceiling. Upsell rows have a stepper, so it is
	 * the floor and the shopper can raise it up to a hard cap.
	 *
	 * @param string $bucket       Allow-list bucket the row belongs to.
	 * @param int    $asked        Quantity the request asked for.
	 * @param int    $configured   Quantity the campaign configured for the row.
	 * @return int
	 */
	private static function resolve_allowed_quantity( string $bucket, int $asked, int $configured ): int {
		$asked      = max( 1, $asked );
		$configured = max( 1, $configured );

		/**
		 * Filter the quantity permitted for an allow-listed product.
		 *
		 * @param int    $quantity   Default permitted quantity.
		 * @param string $bucket     Allow-list bucket.
		 * @param int    $asked      Requested quantity.
		 * @param int    $configured Configured quantity.
		 */
		return apply_filters(
			'revenue_campaign_allowed_extra_quantity',
			min( $asked, $configured ),
			$bucket,
			$asked,
			$configured
		);
	}

	/**
	 * Build discount rules from standard campaign products.
	 *
	 * @param array $products Products settings.
	 * @return array
	 */
	public static function rules_from_products( array $products ): array {
		$rules = array();
		foreach ( $products as $product ) {
			$product_id = (int) ( $product['variation_id'] ?? 0 );
			if ( ! $product_id ) {
				$product_id = (int) ( $product['product_id'] ?? $product['id'] ?? 0 );
			}
			if ( ! $product_id ) {
				continue;
			}

			$rules[] = array(
				'products' => array( $product_id ),
				'quantity' => (int) ( $product['quantity'] ?? 1 ),
				'type'     => $product['discount_type'] ?? 'percentage',
				'value'    => $product['discount_value'] ?? 0,
			);
		}

		return $rules;
	}

	/**
	 * Build discount rules from volume tiers.
	 *
	 * @param array $tiers Volume tiers.
	 * @return array
	 */
	public static function rules_from_tiers( array $tiers ): array {
		$rules = array();
		foreach ( $tiers as $tier ) {
			if ( ! is_array( $tier ) ) {
				continue;
			}

			$tier_quantity = (int) (
				$tier['tierMinQty']
				?? $tier['quantityMin']
				?? $tier['min_quantity']
				?? $tier['quantity']
				?? $tier['tierMaxQty']
				?? 1
			);
			$rules[]       = array(
				'products' => array(),
				'quantity' => max( 1, $tier_quantity ),
				'type'     => $tier['discount_type'] ?? 'percentage',
				'value'    => $tier['discount_value'] ?? 0,
			);
		}

		return $rules;
	}

	/**
	 * Build discount rules from trigger items.
	 *
	 * @param array $items Trigger items.
	 * @param array $offer_all Global offer settings.
	 * @return array
	 */
	public static function rules_from_trigger_items( array $items, array $offer_all = array() ): array {
		$rules = array();
		foreach ( $items as $item ) {
			$item_type = $item['item_type'] ?? $item['trigger_type'] ?? '';
			if ( ! in_array( $item_type, array( 'product', 'variation' ), true ) ) {
				$rule = apply_filters( 'revenue_campaign_trigger_item_discount_rule', null, $item, $offer_all );
				if ( is_array( $rule ) ) {
					$rules[] = $rule;
				}
				continue;
			}

			$product_id = (int) ( $item['item_id'] ?? 0 );
			if ( ! $product_id ) {
				continue;
			}

			$rules[] = array(
				'products'  => in_array( $item_type, array( 'product', 'variation' ), true ) ? array( $product_id ) : array(),
				'item_type' => $item_type,
				'item_id'   => $product_id,
				'quantity'  => (int) ( $item['quantity'] ?? $item['item_quantity'] ?? 1 ),
				'type'      => $item['discount_type'] ?? $offer_all['offer_type'] ?? 'percentage',
				'value'     => $item['discount_value'] ?? $offer_all['offer_value'] ?? 0,
			);
		}

		return $rules;
	}

	/**
	 * Build add-to-cart discount rules for a campaign.
	 *
	 * @param array $campaign Campaign data.
	 * @return array
	 */
	public static function get_campaign_discount_rules( array $campaign ): array {
		$settings = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] )
			? $campaign['campaign_settings']
			: array();

		if ( 'tier' === sanitize_key( (string) ( $settings['discount_type'] ?? '' ) ) ) {
			$rules = self::rules_from_tiers( (array) ( $settings['tiers'] ?? array() ) );
			if ( ! empty( $rules ) ) {
				return $rules;
			}
		}

		return self::rules_from_products( self::discount_product_rows( $campaign, $settings ) );
	}

	/**
	 * Resolve Normal's authoritative offer groups without requiring its UI-derived product alias.
	 * Older product-only payloads retain their existing interpretation.
	 *
	 * @param array $campaign Campaign data.
	 * @param array $settings Campaign settings.
	 * @return array
	 */
	private static function discount_product_rows( array $campaign, array $settings ): array {
		if ( 'normal_discount' === ( $campaign['campaign_type'] ?? '' ) ) {
			$products = \Revenue\Includes\Integrations\Legacy\Normal_Legacy_Compatibility::flatten_promotion_offers_to_products(
				(array) ( $settings['promotion_offers'] ?? array() )
			);
			if ( $products ) {
				// A selected variation group must not become an unrestricted parent product.
				return \Revenue\Includes\Campaigns\Campaign_Data_Helper::instance()->normalize_product_rows( $products, true );
			}
		}
		return (array) ( $settings['products'] ?? array() );
	}

	/**
	 * Build normal discount rules.
	 *
	 * @param array $campaign Campaign data.
	 * @return array
	 */
	public static function get_discount_rules_from_campaign( array $campaign ): array {
		$settings  = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] ) ? $campaign['campaign_settings'] : array();
		$offer_all = isset( $settings['offer_all'] ) && is_array( $settings['offer_all'] ) ? $settings['offer_all'] : array();

		$rules = self::rules_from_products( self::discount_product_rows( $campaign, $settings ) );
		if ( ! empty( $rules ) ) {
			return $rules;
		}

		$rules = self::rules_from_trigger_items( (array) ( $campaign['campaign_trigger_items'] ?? array() ), $offer_all );
		if ( ! empty( $rules ) ) {
			return $rules;
		}

		return (array) apply_filters( 'revenue_campaign_fallback_discount_rules', array(), $campaign );
	}

	/**
	 * Check if a discount rule applies to a product.
	 *
	 * @param array $rule Discount rule.
	 * @param int   $product_id Product ID.
	 * @param int   $variation_id Variation ID.
	 * @return bool
	 */
	public static function discount_rule_applies_to_product( array $rule, int $product_id, int $variation_id = 0 ): bool {
		$target_id = $variation_id ?: $product_id;
		$item_type = $rule['item_type'] ?? '';

		if ( '' !== $item_type && ! in_array( $item_type, array( 'product', 'variation' ), true ) ) {
			return (bool) apply_filters( 'revenue_campaign_discount_rule_matches_product', false, $rule, $product_id, $variation_id );
		}

		$products = (array) ( $rule['products'] ?? array() );
		if ( in_array( $target_id, $products, true ) ) {
			return true;
		}
		if ( $variation_id > 0 && in_array( $product_id, $products, true ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Read a campaign setting, preferring JSON campaign settings.
	 *
	 * @param array  $campaign Campaign data.
	 * @param string $key Setting key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	public static function get_campaign_setting( array $campaign, string $key, $default = null ) {
		$settings = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] )
			? $campaign['campaign_settings']
			: array();

		if ( array_key_exists( $key, $settings ) ) {
			return $settings[ $key ];
		}

		return array_key_exists( $key, $campaign ) ? $campaign[ $key ] : $default;
	}

	/**
	 * Read a boolean campaign setting.
	 *
	 * @param array  $campaign Campaign data.
	 * @param string $key Setting key.
	 * @param bool   $default Default value.
	 * @return bool
	 */
	public static function campaign_setting_enabled( array $campaign, string $key, bool $default = false ): bool {
		$value = self::get_campaign_setting( $campaign, $key, $default );

		return true === $value || 'yes' === $value || '1' === $value || 1 === $value;
	}

	/**
	 * Resolve the "offer product is already in the cart" behavior.
	 *
	 * `in_cart_behavior` is the v3 key; `offered_product_on_cart_action` is the v2 name, read as a fallback.
	 *
	 * @param array  $campaign Campaign data.
	 * @param string $default  Value used when neither key is present.
	 * @return string
	 */
	public static function get_in_cart_behavior( array $campaign, string $default = 'do_nothing' ): string {
		$value = self::get_campaign_setting( $campaign, 'in_cart_behavior' );

		if ( null === $value || '' === $value ) {
			$value = self::get_campaign_setting( $campaign, 'offered_product_on_cart_action', $default );
		}

		return (string) $value;
	}
}
