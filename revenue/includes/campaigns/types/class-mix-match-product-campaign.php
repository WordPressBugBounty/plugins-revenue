<?php
/**
 * Mix match product campaign adapter.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Campaigns\Types;

use Revenue\Includes\Traits\SingletonTrait;
use Revenue\Includes\Campaigns\Abstract_Campaign;
use Revenue\Includes\Campaigns\Campaign_Data_Helper;
use Revenue\Includes\Extensions\Extra_Product_Types\Extras;
use Revenue\Includes\Extensions\Mix_Match_Rules\Rules;
use Revenue\Includes\Products\Product_Type_Registrar;
use Revenue\Includes\Services\Wow_Bundle_Content_Sync;
use Revenue\Includes\Services\Wow_Bundle_Link_Service;
use Revenue\Includes\Utils\Campaign_Pricing_Util;

defined( 'ABSPATH' ) || exit;

/**
 * `mix_match_product`: a Wow Mix Match campaign backed by a real `wow_mix_match` WooCommerce product.
 *
 * Distinct from the `mix_match` overlay type. Never contributes owned-product trigger rows or cart/fee rules.
 *
 * @see docs/campaigns/mix-match-product/README.md
 * @see \Revenue\Includes\Campaigns\Types\Bundle_Product_Campaign
 */
class Mix_Match_Product_Campaign extends Abstract_Campaign {

	use SingletonTrait;

	/**
	 * The two pool layouts, matching the `poolDisplay` values the builder writes.
	 */
	const POOL_DISPLAY_SINGLE    = 'single_list';
	const POOL_DISPLAY_SECTIONED = 'sectioned_list';

	/**
	 * The fallback `min`, matching `DEFAULT_QUANTITY_RULE.min` in `use-mix-match-product-settings.js`.
	 */
	const DEFAULT_MIN = 3;

	/**
	 * Campaign type slug.
	 *
	 * @return string
	 */
	public function get_type() {
		return 'mix_match_product';
	}

	/**
	 * Get defaults for creating a mix match product campaign.
	 *
	 * @param array $args Creation arguments.
	 * @return array
	 */
	public function get_create_defaults( array $args = array() ): array {
		$defaults = parent::get_create_defaults( $args );

		$defaults['text_settings'] = array(
			'heading'                    => __( 'Bundle & Save', 'revenue' ),
			'subheading'                 => '',
			'button_text'                => __( 'Add Your Mix To Cart', 'revenue' ),
			'badge_text'                 => __( 'Save {discount_value}', 'revenue' ),
			'gift_text'                  => __( 'Gift', 'revenue' ),
			'free_shipping_message'      => __( 'Free Shipping', 'revenue' ),
			'free_gift_message'          => __( 'Add {qty} more products to unlock your free gift', 'revenue' ),
			'free_gift_unlocked_message' => __( 'Free gift unlocked', 'revenue' ),
		);

		$defaults['countdown_settings'] = array(
			'enabled'          => false,
			'duration_minutes' => 0,
			'message'          => __( 'Hurry up! Offer ends in:', 'revenue' ),
		);

		/**
		 * Filters the completed Mix & Match Product defaults.
		 *
		 * @param array $defaults Campaign defaults.
		 * @param array $args     Creation arguments.
		 */
		return apply_filters(
			'revenue_mix_match_product_create_defaults',
			$defaults,
			$args
		);
	}

	/**
	 * Force the dedicated `own_product` trigger slug.
	 *
	 * The base fallback `specific_products` would make a published Mix Match appear as an overlay on other pages.
	 * Both trigger slug copies are set because the settings copy is preferred on reconcile.
	 *
	 * @param array $args      Campaign arguments.
	 * @param bool  $is_update Whether this is an update.
	 * @return array
	 */
	public function normalize_args( $args, $is_update = false ) {
		$args = parent::normalize_args( $args, $is_update );
		$args = $this->merge_default_groups(
			$args,
			$this->get_create_defaults( $args ),
			array( 'text_settings', 'countdown_settings' )
		);

		$helper   = Campaign_Data_Helper::instance();
		$settings = isset( $args['campaign_settings'] ) && is_array( $args['campaign_settings'] ) ? $args['campaign_settings'] : array();

		$extra_products_type = isset( $settings['extra_products_type'] ) ? sanitize_key( $settings['extra_products_type'] ) : '';

		// Same normalizer as a bundle's constituent list: `products` is the shared row key.
		$settings['products']            = $helper->normalize_product_rows( (array) ( $settings['products'] ?? array() ), true );
		$settings['extra_products']      = $helper->normalize_extra_product_rows( (array) ( $settings['extra_products'] ?? array() ), $extra_products_type, true );
		$settings['extra_products_type'] = $extra_products_type;
		$settings['pricing_basis']       = Campaign_Pricing_Util::normalize_price_basis( $settings['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE );
		$settings['quantity_rule']       = self::normalize_quantity_rule( $settings['quantity_rule'] ?? array() );
		$settings['discount_rule']       = self::normalize_discount_rule( $settings['discount_rule'] ?? array() );
		$settings['sections']            = self::normalize_sections( $settings['sections'] ?? array(), $settings['discount_rule']['based_on'] ?? '' );
		$settings['pool_display']        = self::normalize_pool_display( $settings['pool_display'] ?? '', $settings['sections'] );

		$args['campaign_settings'] = $settings;

		$args['campaign_trigger_type']                 = 'own_product';
		$args['campaign_settings']['trigger_settings'] = array( 'trigger_type' => 'own_product' );
		$args['campaign_trigger_items']                = array();
		$args['campaign_trigger_exclude_items']        = array();

		return $args;
	}

	/**
	 * Beyond the base checks, the only type-specific rule is `product_id`.
	 *
	 * Any `product_id` present must resolve to a real `wow_mix_match` product.
	 *
	 * @param array $args Campaign arguments.
	 * @return true|\WP_Error
	 */
	public function validate_args( array $args ) {
		$result = parent::validate_args( $args );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$product_id = isset( $args['product_id'] ) ? absint( $args['product_id'] ) : 0;
		$publishing = 'publish' === sanitize_key( (string) ( $args['campaign_status'] ?? '' ) );

		if ( $product_id ) {

			$product = wc_get_product( $product_id );

			if ( ! $product || Product_Type_Registrar::MIX_MATCH_PRODUCT_TYPE !== $product->get_type() ) {
				return new \WP_Error(
					'invalid_mix_match_product',
					__( 'The linked product must be a Wow Mix Match product.', 'revenue' )
				);
			}
		} elseif ( $publishing && ! empty( $args['id'] ) ) {

			// Only on an existing campaign: the builder attaches the product after the first save.
			return new \WP_Error(
				'mix_match_product_required',
				__( 'Attach a product before publishing this bundle.', 'revenue' )
			);
		}

		if ( $publishing ) {

			$settings = isset( $args['campaign_settings'] ) && is_array( $args['campaign_settings'] ) ? $args['campaign_settings'] : array();

			if ( self::active_pool_has_too_few_products( $settings ) ) {
				return new \WP_Error(
					'mix_match_pool_required',
					self::uses_sections( $settings )
						? __( 'Each section requires at least two products before publishing this bundle.', 'revenue' )
						: __( 'Add at least two products to the pool before publishing this bundle.', 'revenue' ),
					array( 'status' => 400 )
				);
			}
		}

		return true;
	}

	/**
	 * Normalize the quantity rule, the one field with no Wow Bundle counterpart.
	 *
	 * Server-side twin of `normalizeQuantityRule()` in `use-mix-match-product-settings.js`.
	 * `fixed` means `min === max`; `max` is never below `min`.
	 *
	 * @param mixed $rule Raw `campaign_settings.quantity_rule`.
	 * @return array{type: string, min: int, max: int, quantityText: string}
	 */
	public static function normalize_quantity_rule( $rule ): array {

		$rule          = is_array( $rule ) ? $rule : array();
		$type          = ( isset( $rule['type'] ) && 'range' === $rule['type'] ) ? 'range' : 'fixed';
		$min           = self::normalize_min( $rule['min'] ?? 0 );
		$quantity_text = sanitize_text_field( (string) ( $rule['quantityText'] ?? '' ) );

		if ( 'fixed' === $type ) {
			return array(
				'type'         => $type,
				'min'          => $min,
				'max'          => $min,
				'quantityText' => $quantity_text,
			);
		}

		return array(
			'type'         => $type,
			'min'          => $min,
			'max'          => max( $min, absint( $rule['max'] ?? 0 ) ),
			'quantityText' => $quantity_text,
		);
	}

	/**
	 * What a discount-rule threshold can be measured in.
	 *
	 * Mirrors `DISCOUNT_RULE_BASED_ON_OPTIONS` in `use-mix-match-product-settings.js`.
	 */
	private const DISCOUNT_RULE_BASED_ON = array( 'minimum_quantity', 'fixed_quantity', 'quantity_range', 'minimum_amount' );

	/**
	 * Whether a mix has met one stage's threshold.
	 *
	 * `fixed_quantity` asks for an exact count; other units turn on at their number and stay on.
	 * Twin of `meetsThreshold()` in `use-mix-match-product-settings.js`.
	 *
	 * @param float  $value     What the mix has, in the rule's own unit.
	 * @param float  $threshold The stage's `min`.
	 * @param string $based_on  Rule unit.
	 * @return bool
	 */
	public static function threshold_met( $value, $threshold, $based_on ): bool {

		if ( (float) $threshold <= 0 ) {
			return false;
		}

		// An exact count is only ever asked in items, so this side of the test is whole numbers.
		if ( 'fixed_quantity' === (string) $based_on ) {
			return (int) $value === (int) $threshold;
		}

		// Money sums and converted thresholds drift by a float hair, so compare at price precision.
		$decimals = wc_get_price_decimals();

		return round( (float) $value, $decimals ) >= round( (float) $threshold, $decimals );
	}

	/**
	 * Normalize the discount rule: what earns a discount, and how much.
	 *
	 * Twin of `normalizeDiscountRule()` in `use-mix-match-product-settings.js`.
	 * `based_on` drops to `minimum_quantity` on a ladder, which `fixed_quantity` cannot describe.
	 *
	 * @param mixed $rule Raw `campaign_settings.discount_rule`.
	 * @return array{type: string, based_on: string, tiers: array<int, array<string, mixed>>}
	 */
	public static function normalize_discount_rule( $rule ): array {

		$rule = is_array( $rule ) ? $rule : array();

		$raw_type  = isset( $rule['type'] ) && is_string( $rule['type'] ) ? sanitize_key( $rule['type'] ) : '';
		$raw_tiers = array_values( (array) ( $rule['tiers'] ?? array() ) );
		$entry     = Rules::rule_type( $raw_type );

		if ( null !== $entry ) {
			$type        = $raw_type;
			$stage_count = $entry->stage_count();
		} elseif ( '' !== $raw_type && null === Rules::get( $raw_type ) ) {
			// A type nobody registered keeps its stored stages, so the campaign turns off instead of selling as `single`.
			$type        = $raw_type;
			$stage_count = count( $raw_tiers );
		} else {
			$type        = 'single';
			$stage_count = 1;
		}

		$based_on = ( isset( $rule['based_on'] ) && in_array( $rule['based_on'], self::DISCOUNT_RULE_BASED_ON, true ) )
			? $rule['based_on']
			: 'minimum_quantity';

		// `fixed_quantity` becomes the minimum on a ladder: it can't express an exact count.
		if ( $stage_count > 1 && 'fixed_quantity' === $based_on ) {
			$based_on = 'minimum_quantity';
		}

		$is_range  = 'quantity_range' === $based_on;
		$is_amount = 'minimum_amount' === $based_on;
		$tiers     = array();

		for ( $index = 0; $index < $stage_count; $index++ ) {
			$raw_tier = isset( $raw_tiers[ $index ] ) && is_array( $raw_tiers[ $index ] ) ? $raw_tiers[ $index ] : array();
			$tiers[]  = self::normalize_discount_tier( $raw_tier, $index, $is_range, $is_amount );
		}

		return array(
			'type'     => $type,
			'based_on' => $based_on,
			'tiers'    => $tiers,
		);
	}

	/**
	 * Normalize a single discount-rule stage.
	 *
	 * `max` mirrors `min` outside a range `based_on`; `free_gift` is forced on gifts.
	 *
	 * @param array $tier     Raw tier.
	 * @param int   $index    Stage position, for the id fallback.
	 * @param bool  $is_range  Whether the rule's `based_on` is a range.
	 * @param bool  $is_amount Whether the rule's `based_on` is a money amount, which keeps its decimals.
	 * @return array{id: int, min: int|float, max: int|float, discount_type: string, discount_value: float, gift_products: array}
	 */
	private static function normalize_discount_tier( array $tier, int $index, bool $is_range, bool $is_amount = false ): array {

		$helper = Campaign_Data_Helper::instance();

		// The builder starts each stage one step above the last (`3 + index`); falling back to 1 granted every stage at once.
		$min = $is_amount
			? self::normalize_amount( $tier['min'] ?? 0, self::DEFAULT_MIN + $index )
			: self::normalize_min( $tier['min'] ?? 0, self::DEFAULT_MIN + $index );

		return array(
			'id'             => absint( $tier['id'] ?? ( $index + 1 ) ),
			'min'            => $min,
			'max'            => $is_range ? max( $min, absint( $tier['max'] ?? 0 ) ) : $min,
			'quantityText'   => sanitize_text_field( (string) ( $tier['quantityText'] ?? __( 'Add {qty} items', 'revenue' ) ) ),
			'selectionText'  => sanitize_text_field( (string) ( $tier['selectionText'] ?? __( '{selected_qty} added', 'revenue' ) ) ),
			'discount_type'  => sanitize_key( (string) ( $tier['discount_type'] ?? 'percentage' ) ),
			'discount_value' => self::normalize_discount_value( $tier['discount_value'] ?? 0, $tier['discount_type'] ?? 'percentage' ),
			'gift_products'  => $helper->normalize_extra_product_rows( (array) ( $tier['gift_products'] ?? array() ), Extras::free_id(), true ),
		);
	}

	/**
	 * Normalize the pool sections.
	 *
	 * Twin of `normalizeSections()` in `use-mix-match-product-settings.js`. An empty list is valid.
	 *
	 * @param mixed  $sections Raw `campaign_settings.sections`.
	 * @param string $based_on Threshold unit.
	 * @return array<int, array<string, mixed>>
	 */
	public static function normalize_sections( $sections, $based_on = '' ): array {

		$helper     = Campaign_Data_Helper::instance();
		$normalized = array();

		foreach ( array_values( is_array( $sections ) ? $sections : array() ) as $index => $section ) {

			if ( ! is_array( $section ) ) {
				continue;
			}

			$min = 'minimum_amount' === $based_on
				? self::normalize_amount( $section['min'] ?? 0, self::DEFAULT_MIN )
				: self::normalize_min( $section['min'] ?? 0 );

			$normalized[] = array(
				'id'              => absint( $section['id'] ?? ( $index + 1 ) ),
				'sectionTitle'    => sanitize_text_field( (string) ( $section['sectionTitle'] ?? '' ) ),
				'sectionSubtitle' => sanitize_text_field( (string) ( $section['sectionSubtitle'] ?? '' ) ),
				'image'           => empty( $section['image'] ) ? null : esc_url_raw( (string) $section['image'] ),
				'products'        => $helper->normalize_product_rows( (array) ( $section['products'] ?? array() ), true ),
				'min'             => $min,
				'max'             => max( $min, absint( $section['max'] ?? 0 ) ),
				'quantityText'    => sanitize_text_field( (string) ( $section['quantityText'] ?? __( 'Add {qty} items', 'revenue' ) ) ),
				'selectionText'   => sanitize_text_field( (string) ( $section['selectionText'] ?? __( '{selected_qty} added', 'revenue' ) ) ),
				'discount_type'   => sanitize_key( (string) ( $section['discount_type'] ?? 'percentage' ) ),
				'discount_value'  => self::normalize_discount_value( $section['discount_value'] ?? 0, $section['discount_type'] ?? 'percentage' ),
				'gift_products'   => $helper->normalize_extra_product_rows( (array) ( $section['gift_products'] ?? array() ), Extras::free_id(), true ),
				'sort_order'      => (int) ( $section['sort_order'] ?? $index ),
			);
		}

		return $normalized;
	}

	/**
	 * Which array the pool actually lives in.
	 *
	 * `products` and `sections` both stay alive on a switch; an absent value is inferred, since older rows carry sections and no `pool_display`.
	 *
	 * @param mixed $value    Raw `campaign_settings.pool_display`.
	 * @param mixed $sections Raw `campaign_settings.sections`, used only for the inference.
	 * @return string
	 */
	/**
	 * A `min` threshold, falling back to the builder's default rather than to 1.
	 *
	 * @param mixed    $value    Raw `min`.
	 * @param int|null $fallback Fallback, when it is not the plain default.
	 * @return int
	 */
	private static function normalize_min( $value, $fallback = null ): int {

		$min = absint( $value );

		return $min > 0 ? $min : max( 1, (int) ( null === $fallback ? self::DEFAULT_MIN : $fallback ) );
	}

	/**
	 * A money threshold, keeping its decimals to the store's price precision.
	 *
	 * @param mixed $value    Raw `min`.
	 * @param int   $fallback Fallback when the value is not positive.
	 * @return int|float
	 */
	private static function normalize_amount( $value, int $fallback ) {

		$amount = round( max( 0.0, (float) $value ), wc_get_price_decimals() );

		return $amount > 0 ? $amount : max( 1, $fallback );
	}

	/**
	 * A discount value, held inside the range its type can mean.
	 *
	 * `Campaign_Pricing_Util` floors at zero, so a percentage above 100 is just "free"; storing it hides that from the merchant.
	 *
	 * @param mixed $value Raw discount value.
	 * @param mixed $type  Raw discount type.
	 * @return float
	 */
	private static function normalize_discount_value( $value, $type ): float {

		$value = max( 0.0, (float) $value );

		return 'percentage' === sanitize_key( (string) $type ) ? min( 100.0, $value ) : $value;
	}

	public static function normalize_pool_display( $value, $sections = array() ): string {

		$value = sanitize_key( (string) $value );

		if ( in_array( $value, array( self::POOL_DISPLAY_SINGLE, self::POOL_DISPLAY_SECTIONED ), true ) ) {
			return $value;
		}

		foreach ( self::normalize_sections( $sections ) as $section ) {
			if ( ! empty( $section['products'] ) ) {
				return self::POOL_DISPLAY_SECTIONED;
			}
		}

		return self::POOL_DISPLAY_SINGLE;
	}

	/**
	 * Whether this campaign's pool is the sectioned one.
	 *
	 * @param array $settings Campaign settings.
	 * @return bool
	 */
	public static function uses_sections( array $settings ): bool {
		return self::POOL_DISPLAY_SECTIONED === self::normalize_pool_display(
			$settings['pool_display'] ?? '',
			$settings['sections'] ?? array()
		);
	}

	/**
	 * Every row a shopper can pick from, flat pool and sections together.
	 *
	 * The single definition of "the pool" for price sync, the offer-item projection and the view model.
	 * Flat rows come first so a row in both keeps its flat entry.
	 *
	 * @param array $settings Campaign settings.
	 * @return array<int, array<string, mixed>>
	 */
	public static function pool_rows( array $settings ): array {

		$rows = array();
		$seen = array();

		$push = static function ( $row ) use ( &$rows, &$seen ) {

			if ( ! is_array( $row ) ) {
				return;
			}

			$key = absint( $row['product_id'] ?? 0 ) . ':' . absint( $row['variation_id'] ?? 0 );

			if ( '0:0' === $key || isset( $seen[ $key ] ) ) {
				return;
			}

			// Re-stamped across the union: section-local values would give colliding `item_order`s.
			$row['sort_order'] = count( $rows );

			$seen[ $key ] = true;
			$rows[]       = $row;
		};

		foreach ( (array) ( $settings['products'] ?? array() ) as $row ) {
			$push( $row );
		}

		if ( self::uses_sections( $settings ) ) {
			foreach ( self::normalize_sections( $settings['sections'] ?? array() ) as $section ) {
				foreach ( (array) $section['products'] as $row ) {
					$push( $row );
				}
			}
		}

		return $rows;
	}

	private static function active_pool_has_too_few_products( array $settings ): bool {
		if ( ! self::uses_sections( $settings ) ) {
			return self::count_product_rows( (array) ( $settings['products'] ?? array() ) ) < 2;
		}

		foreach ( self::normalize_sections( $settings['sections'] ?? array() ) as $section ) {
			if ( self::count_product_rows( (array) ( $section['products'] ?? array() ) ) < 2 ) {
				return true;
			}
		}

		return false;
	}

	private static function count_product_rows( array $rows ): int {
		$count = 0;

		foreach ( $rows as $row ) {
			if ( is_array( $row ) && absint( $row['product_id'] ?? $row['variation_id'] ?? $row['id'] ?? 0 ) > 0 ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Re-attach the live product data each gift row and section product renders with.
	 *
	 * Not persisted: a save-time snapshot goes stale.
	 *
	 * @param mixed $rule Normalized `campaign_settings.discount_rule`.
	 * @return array
	 */
	private static function hydrate_discount_rule( $rule ): array {

		$rule   = self::normalize_discount_rule( $rule );
		$helper = Campaign_Data_Helper::instance();

		foreach ( $rule['tiers'] as &$tier ) {
			$tier['gift_products'] = $helper->hydrate_product_rows( (array) $tier['gift_products'], false, Extras::free_id() );
		}
		unset( $tier );

		return $rule;
	}

	/**
	 * Re-attach the live product data each section's products and gift rows render with.
	 *
	 * @param mixed  $sections Normalized `campaign_settings.sections`.
	 * @param string $based_on Threshold unit.
	 * @return array<int, array<string, mixed>>
	 */
	private static function hydrate_sections( $sections, $based_on ): array {

		$helper   = Campaign_Data_Helper::instance();
		$sections = self::normalize_sections( $sections, $based_on );

		foreach ( $sections as &$section ) {
			$section['products']      = $helper->hydrate_product_rows( (array) $section['products'], true );
			$section['gift_products'] = $helper->hydrate_product_rows( (array) $section['gift_products'], false, Extras::free_id() );
		}
		unset( $section );

		return $sections;
	}

	/**
	 * Re-attach the live product data the builder renders each pool row with.
	 *
	 * Row `id`, image, price, permalink and live name are not persisted, so they are re-read here.
	 *
	 * @param array $campaign Stored campaign payload.
	 * @return array
	 */
	public function prepare_response( array $campaign ): array {
		$campaign = parent::prepare_response( $campaign );
		$campaign = $this->merge_default_groups(
			$campaign,
			$this->get_create_defaults( $campaign ),
			array( 'text_settings', 'countdown_settings' )
		);

		$settings = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] ) ? $campaign['campaign_settings'] : array();
		$helper   = Campaign_Data_Helper::instance();

		$extra_products_type = $helper->normalize_extra_product_type( $settings['extra_products_type'] ?? '' );

		$settings['products']            = $helper->hydrate_product_rows( (array) ( $settings['products'] ?? array() ), true );
		$settings['extra_products']      = $helper->hydrate_product_rows( (array) ( $settings['extra_products'] ?? array() ), false, $extra_products_type );
		$settings['extra_products_type'] = $extra_products_type ? $extra_products_type : 'none';
		$settings['pricing_basis']       = Campaign_Pricing_Util::normalize_price_basis( $settings['pricing_basis'] ?? Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE );
		$settings['quantity_rule']       = self::normalize_quantity_rule( $settings['quantity_rule'] ?? array() );
		$settings['discount_rule']       = self::hydrate_discount_rule( $settings['discount_rule'] ?? array() );
		$settings['sections']            = self::hydrate_sections( $settings['sections'] ?? array(), $settings['discount_rule']['based_on'] ?? '' );

		// Whether the campaign still has a usable product; the builder blocks publishing on this.
		$campaign['product_link'] = Wow_Bundle_Link_Service::get_product_link_state( absint( $campaign['id'] ?? 0 ) );

		$settings['product_content'] = $this->hydrate_product_content(
			is_array( $settings['product_content'] ?? null ) ? $settings['product_content'] : array(),
			absint( $campaign['product_id'] ?? 0 ),
			absint( $campaign['id'] ?? 0 ),
			$campaign['product_link']
		);

		$campaign['campaign_settings'] = $settings;

		return $campaign;
	}

	/**
	 * Fill the content panel's empty fields from the product they mirror.
	 *
	 * Once the product exists it is the source of truth and overwrites the stored copy on every read.
	 *
	 * Always returns all four keys: an empty PHP array encodes as `[]`, and JS drops named keys set on arrays.
	 *
	 * @param array $content     Stored `campaign_settings.product_content`.
	 * @param int   $product_id  Linked product, or 0.
	 * @param int   $campaign_id Campaign being read.
	 * @return array<string, mixed>
	 */
	private function hydrate_product_content( array $content, int $product_id, int $campaign_id = 0, array $link = array() ): array {
		$content = array_merge(
			array(
				'title'             => '',
				'short_description' => '',
				'main_image'        => '',
				'main_image_id'     => 0,
			),
			$content
		);

		if ( ! $product_id ) {
			// A deleted product's name is what the builder offers as the replacement's, so it wins.
			if ( Wow_Bundle_Link_Service::STATE_DELETED === ( $link['state'] ?? '' ) && '' !== trim( (string) ( $link['title'] ?? '' ) ) ) {
				$content['title'] = (string) $link['title'];

				return $content;
			}

			// Before the first save, show the name it will get; real text so an untouched field still posts a title.
			if ( '' === trim( (string) $content['title'] ) && $campaign_id ) {
				/* translators: %d: campaign ID. */
				$content['title'] = sprintf( __( 'Mix Match Product #%d', 'revenue' ), $campaign_id );
			}

			return $content;
		}

		$live = Wow_Bundle_Content_Sync::read_product_content( $product_id );

		// The product holds the newest value: these fields are editable from the builder and the product screen.
		if ( '' !== trim( (string) $live['title'] ) ) {
			$content['title'] = $live['title'];
		}

		$content['short_description'] = $live['short_description'];

		// Both halves move together: an image URL without its attachment ID cannot be written back.
		$content['main_image']    = $live['main_image'];
		$content['main_image_id'] = $live['main_image_id'];

		return $content;
	}

	/**
	 * Project the pool into `wp_revenue_campaign_offer_items`.
	 *
	 * Uses its own `item_type`; projecting at all lets the price-invalidation reverse lookup find this campaign.
	 *
	 * @param array $args Normalized campaign arguments.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_offer_item_rows( array $args ): array {
		// `pool_rows()` covers sections too; `products` alone left section-only members out of the reverse lookup.
		$settings       = isset( $args['campaign_settings'] ) && is_array( $args['campaign_settings'] ) ? $args['campaign_settings'] : array();
		$products       = self::pool_rows( $settings );
		$extra_products = (array) ( $settings['extra_products'] ?? array() );
		$helper         = Campaign_Data_Helper::instance();
		$rows           = array();

		foreach ( $products as $index => $row ) {
			$projected = $helper->project_offer_item_row( $row, $index, 'mix_match_pool_item' );
			if ( $projected ) {
				$rows[] = $projected;
			}
		}

		foreach ( $extra_products as $index => $row ) {
			$projected = $helper->project_offer_item_row( $row, $index, 'extra_product' );
			if ( $projected ) {
				$rows[] = $projected;
			}
		}

		return $rows;
	}
}
