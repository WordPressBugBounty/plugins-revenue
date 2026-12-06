<?php
/**
 * Campaign types available to the AI tools.
 *
 * @package Revenue
 * @since   3.2.0
 */

namespace Revenue\Includes\MCP;

use Revenue\Includes\Campaigns\Campaign_Handler_Manager;
use Revenue\Includes\Campaigns\Campaign_Module_Map;
use Revenue\Includes\Extensions\Extensions;
use Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry;
use Revenue\Includes\Extensions\Pricing\Fbt_Main_Products;
use Revenue\Includes\Extensions\Pricing\Per_Product_Discount;
use Revenue\Includes\Extensions\Display_Styles\Styles;
use Revenue\Includes\Extensions\Mix_Match_Rules\Rules;
use Revenue\Includes\Extensions\Template_Presets\Presets;
use Revenue\Includes\Utils\Campaign_Pricing_Util;

defined( 'ABSPATH' ) || exit;

/**
 * Describes the campaign types, their settings and the values they accept.
 *
 * Every list of allowed values comes from the extension registries at run
 * time: discount types, display styles, trigger types, suggestion sources,
 * offer types, templates and mix match rules. A value is offered only when
 * something on this site registered it, so the AI tools never offer what the
 * campaign service would refuse, and this class never names a value another
 * plugin adds. Extensions describe their own campaign types, and add
 * settings to these ones, with the `revenue_mcp_campaign_types` filter.
 */
final class Campaign_Types {

	/**
	 * Group of the types managed with the campaign tools.
	 *
	 * @var string
	 */
	const GROUP_CAMPAIGN = 'campaign';

	/**
	 * Most rows a product list takes.
	 *
	 * @var int
	 */
	const MAX_PRODUCTS = 20;

	/**
	 * Return the supported campaign types keyed by campaign type.
	 *
	 * Each type has `label`, `description`, `group` ("campaign" for the
	 * campaign tools; extensions use their own groups), `fields` in the format
	 * of `Fields`, and the computed `product_backed`, `targets` and
	 * `placements` flags.
	 *
	 * @return array<string, array>
	 */
	public static function types(): array {
		$types = self::builtin();

		/**
		 * Filters the campaign types the WowRevenue AI tools describe.
		 *
		 * Add a type or a setting of an existing type with the field format
		 * documented in `Revenue\Includes\MCP\Fields`. A type is only used
		 * while its campaign type is registered.
		 *
		 * @since 3.2.0
		 *
		 * @param array<string, array> $types Types keyed by campaign type.
		 */
		$types = apply_filters( 'revenue_mcp_campaign_types', $types );

		$registry = Extensions::registry( 'campaign_types' );
		$valid    = array();
		foreach ( is_array( $types ) ? $types : array() as $type => $definition ) {
			if ( ! is_string( $type ) || ! is_array( $definition ) || ! $registry->has( $type ) ) {
				continue;
			}
			$map        = Campaign_Module_Map::get( $type );
			$defaults   = self::defaults( $type );
			$definition = wp_parse_args(
				$definition,
				array(
					'label'       => (string) ( $map['label'] ?? $type ),
					'description' => '',
					'group'       => self::GROUP_CAMPAIGN,
					'fields'      => array(),
				)
			);

			$definition['product_backed'] = 'own_product_page' === ( $map['default_surface'] ?? '' );
			$definition['targets']        = ! empty( self::trigger_types( $type ) );
			$definition['placements']     = ! $definition['product_backed'] && ! empty( self::surfaces( $type ) );
			$definition['fields']         = (array) $definition['fields'] + self::common_fields( $defaults );

			$valid[ $type ] = $definition;
		}
		return $valid;
	}

	/**
	 * Return the types of one group.
	 *
	 * @param string $group Group.
	 * @return array<string, array>
	 */
	public static function of_group( string $group ): array {
		return array_filter(
			self::types(),
			static function ( $definition ) use ( $group ) {
				return $group === $definition['group'];
			}
		);
	}

	/**
	 * Default settings of a new campaign of a type, as its handler builds them.
	 *
	 * @param string $type Campaign type.
	 * @return array
	 */
	public static function defaults( string $type ): array {
		$handler = Campaign_Handler_Manager::resolve_campaign_handler( array( 'campaign_type' => $type ) );
		return $handler && method_exists( $handler, 'get_create_defaults' ) ? (array) $handler->get_create_defaults( array() ) : array();
	}

	/**
	 * Discount types with their labels. Aliases are left out.
	 *
	 * @return array<string, string>
	 */
	public static function discount_types(): array {
		$types = array();
		foreach ( Campaign_Pricing_Entry::get_discount_types() as $id => $entry ) {
			$types[ (string) $id ] = is_array( $entry ) && isset( $entry['label'] ) ? (string) $entry['label'] : (string) $id;
		}
		return $types;
	}

	/**
	 * Registered display styles.
	 *
	 * @return string[]
	 */
	public static function display_styles(): array {
		return array_values( array_map( 'strval', Extensions::registry( 'display_styles' )->ids() ) );
	}

	/**
	 * Whether a display style shows the campaign over the page, so it has no
	 * position in the page.
	 *
	 * @param string $style Display style.
	 * @return bool
	 */
	public static function is_overlay( string $style ): bool {
		return Styles::is_overlay( $style );
	}

	/**
	 * Pages a type can be shown on, with the positions on each page.
	 *
	 * @param string $type Campaign type.
	 * @return array<string, string[]>
	 */
	public static function surfaces( string $type ): array {
		$map     = Campaign_Module_Map::get( $type );
		$handler = Campaign_Handler_Manager::resolve_campaign_handler( array( 'campaign_type' => $type ) );
		// The handler can accept fewer pages than the map lists; it moves any other page to its first one on save.
		$valid    = $handler && method_exists( $handler, 'get_valid_placements' ) ? array_map( 'strval', (array) $handler->get_valid_placements() ) : null;
		$surfaces = array();
		foreach ( (array) ( $map['surfaces'] ?? array() ) as $page => $positions ) {
			if ( 'own_product_page' === $page || ( null !== $valid && ! in_array( (string) $page, $valid, true ) ) ) {
				continue;
			}
			$surfaces[ (string) $page ] = array_values( array_map( 'strval', (array) $positions ) );
		}
		return $surfaces;
	}

	/**
	 * Trigger types a campaign type accepts that are registered on this site.
	 *
	 * @param string $type Campaign type.
	 * @return string[]
	 */
	public static function trigger_types( string $type ): array {
		$map      = Campaign_Module_Map::get( $type );
		$registry = Extensions::registry( 'trigger_types' );
		// The buy X get Y handler saves "only campaign products" as specific products; the builder does not offer it.
		$hidden = 'buy_x_get_y' === $type ? array( 'only_campaign_products' ) : array();
		return array_values(
			array_filter(
				array_map( 'strval', (array) ( $map['trigger_types'] ?? array() ) ),
				static function ( $trigger ) use ( $registry, $hidden ) {
					return $registry->has( $trigger ) && ! in_array( $trigger, $hidden, true );
				}
			)
		);
	}

	/**
	 * What a trigger type's IDs are: "products", "categories" or "none".
	 *
	 * @param string $trigger Trigger type.
	 * @return string
	 */
	public static function trigger_targets( string $trigger ): string {
		$entry = Extensions::registry( 'trigger_types' )->get( $trigger );
		$rows  = is_object( $entry ) && method_exists( $entry, 'row_item_type' ) ? (string) $entry->row_item_type() : '';
		if ( 'category' === $rows ) {
			return 'categories';
		}
		return 'products' === $rows ? 'products' : 'none';
	}

	/**
	 * Describe the registered trigger types for the assistant.
	 *
	 * @param string $type Campaign type.
	 * @return array<string, string>
	 */
	public static function trigger_descriptions( string $type ): array {
		$known = array(
			'specific_products'               => __( 'on the products in product_ids', 'revenue' ),
			'only_campaign_products'          => __( 'only on the campaign\'s own offer products', 'revenue' ),
			'campaign_plus_specific_products' => __( 'on the campaign\'s own offer products and on the products in product_ids', 'revenue' ),
		);

		/**
		 * Filters the descriptions of trigger types for the AI tools.
		 *
		 * Extensions that register trigger types describe them here.
		 *
		 * @since 3.2.0
		 *
		 * @param array<string, string> $known Description keyed by trigger type.
		 * @param string                $type  Campaign type.
		 */
		$known = (array) apply_filters( 'revenue_mcp_trigger_descriptions', $known, $type );

		$descriptions = array();
		foreach ( self::trigger_types( $type ) as $trigger ) {
			if ( isset( $known[ $trigger ] ) && is_string( $known[ $trigger ] ) ) {
				$descriptions[ $trigger ] = $known[ $trigger ];
				continue;
			}
			$targets                  = self::trigger_targets( $trigger );
			$descriptions[ $trigger ] = 'categories' === $targets
				? __( 'on products in the categories in category_ids', 'revenue' )
				: ( 'products' === $targets ? __( 'on the products in product_ids', 'revenue' ) : __( 'on every product', 'revenue' ) );
		}
		return $descriptions;
	}

	/**
	 * Templates a type can use on this site.
	 *
	 * @param string $type Campaign type.
	 * @return string[]
	 */
	public static function templates( string $type ): array {
		$ids   = Presets::ids_for_type( $type );
		$locks = Presets::PRO_TEMPLATE_LOCKS[ $type ] ?? array();
		$out   = array();
		foreach ( $ids as $id ) {
			$lock = $locks[ $id ] ?? null;
			if ( is_array( $lock ) && ! Extensions::registry( (string) $lock['registry'] )->has( (string) $lock['id'] ) ) {
				continue;
			}
			$out[] = (string) $id;
		}
		return $out;
	}

	/**
	 * Free's built-in campaign types.
	 *
	 * @return array<string, array>
	 */
	private static function builtin(): array {
		return array(
			'volume_discount'            => array(
				'description' => __( 'Quantity tiers on the product page, such as "buy 2, save 10%; buy 3, save 20%".', 'revenue' ),
				'fields'      => self::volume_discount_fields(),
			),
			'buy_x_get_y'                => array(
				'description' => __( 'Shoppers who buy the trigger products (X) get the Y products at a discount.', 'revenue' ),
				'fields'      => self::buy_x_get_y_fields(),
			),
			'frequently_bought_together' => array(
				'description' => __( 'Suggests products to buy together with the product being viewed, optionally at a discount. It uses a fixed position on the cart, checkout and thank you pages, and on the product page with the classic and grid templates.', 'revenue' ),
				'fields'      => self::frequently_bought_together_fields(),
			),
			'normal_discount'            => array(
				'description' => __( 'Offers each set of products at its own discount. An older campaign type; prefer volume_discount or buy_x_get_y for new offers.', 'revenue' ),
				'fields'      => self::normal_discount_fields(),
			),
			'bundle_product'             => array(
				'description' => __( 'A WooCommerce product that sells a fixed set of products together at a bundle price. WowRevenue creates and keeps the product in sync.', 'revenue' ),
				'fields'      => self::bundle_product_fields(),
			),
			'mix_match_product'          => array(
				'description' => __( 'A WooCommerce product where shoppers pick their own mix from a pool of products, with a discount for buying more. WowRevenue creates and keeps the product in sync.', 'revenue' ),
				'fields'      => self::mix_match_product_fields(),
			),
		);
	}

	/**
	 * Display text, countdown and behavior settings, each only when the
	 * type's defaults contain it.
	 *
	 * @param array $defaults Default campaign.
	 * @return array
	 */
	private static function common_fields( array $defaults ): array {
		$fields   = array();
		$settings = is_array( $defaults['campaign_settings'] ?? null ) ? $defaults['campaign_settings'] : array();

		if ( array_key_exists( 'pricing_basis', $settings ) ) {
			$fields['pricing_basis'] = array(
				'kind'        => 'enum',
				'path'        => 'campaign_settings.pricing_basis',
				'enum'        => array( Campaign_Pricing_Util::PRICE_BASIS_ACTIVE_PRICE, Campaign_Pricing_Util::PRICE_BASIS_REGULAR_PRICE ),
				'description' => __( 'Price the discount starts from. active_price: the current price, the sale price while a product is on sale. regular_price: the regular price.', 'revenue' ),
			);
		}
		if ( array_key_exists( 'in_cart_behavior', $settings ) ) {
			$fields['in_cart_behavior'] = array(
				'kind'        => 'enum',
				'path'        => 'campaign_settings.in_cart_behavior',
				'enum'        => array( 'do_nothing', 'hide_campaign' ),
				'description' => __( 'What happens once the offer is in the cart. do_nothing: keep showing it. hide_campaign: hide it.', 'revenue' ),
			);
		}
		if ( array_key_exists( 'product_click_action', $settings ) ) {
			$fields['product_click_action'] = array(
				'kind'        => 'enum',
				'path'        => 'campaign_settings.product_click_action',
				'enum'        => array( 'do_nothing', 'go_to_product_page' ),
				'description' => __( 'What clicking an offer product does.', 'revenue' ),
			);
		}
		if ( array_key_exists( 'allow_quantity', $settings ) && Extensions::registry( 'cosmetic_controls' )->has( 'quantity_selector' ) ) {
			$fields['allow_quantity'] = array(
				'kind'        => 'boolean',
				'path'        => 'campaign_settings.allow_quantity',
				'description' => __( 'Show a quantity selector on the offer products.', 'revenue' ),
			);
		}

		$texts = is_array( $defaults['text_settings'] ?? null ) ? $defaults['text_settings'] : array();
		if ( ! empty( $texts ) ) {
			$text_fields = array();
			foreach ( array_keys( $texts ) as $key ) {
				$text_fields[ (string) $key ] = array(
					'kind'       => 'text',
					'path'       => (string) $key,
					'max_length' => 300,
				);
			}
			$fields['texts'] = array(
				'kind'        => 'object',
				'path'        => 'text_settings',
				'fields'      => $text_fields,
				'description' => __( 'Text shoppers see. Placeholders in braces, such as {qty} or {discount_value}, are filled in on the store; keep the ones the current text uses. An empty string hides optional text.', 'revenue' ),
			);
		}

		$countdown = is_array( $defaults['countdown_settings'] ?? null ) ? $defaults['countdown_settings'] : array();
		if ( array_key_exists( 'enabled', $countdown ) ) {
			$fields['countdown'] = array(
				'kind'        => 'object',
				'path'        => 'countdown_settings',
				'description' => __( 'A countdown timer shown with the offer.', 'revenue' ),
				'fields'      => array(
					'enabled'          => array(
						'kind'        => 'boolean',
						'path'        => 'enabled',
						'description' => __( 'Show the countdown.', 'revenue' ),
					),
					'duration_minutes' => array(
						'kind'        => 'integer',
						'path'        => 'duration_minutes',
						'minimum'     => 0,
						'maximum'     => 525600,
						'description' => __( 'How long the countdown runs for each shopper, in minutes. 0 counts down to the campaign end date.', 'revenue' ),
					),
					'message'          => array(
						'kind'        => 'text',
						'path'        => 'message',
						'max_length'  => 200,
						'description' => __( 'Text shown next to the countdown.', 'revenue' ),
					),
				),
			);
		}

		return $fields;
	}

	/**
	 * A discount type field.
	 *
	 * @param string $path        Path.
	 * @param string $description Description.
	 * @return array
	 */
	public static function discount_type_field( string $path, string $description = '' ): array {
		return array(
			'kind'        => 'enum',
			'path'        => $path,
			'enum'        => array( __CLASS__, 'discount_type_ids' ),
			'description' => trim( $description . ' ' . __( 'Discount type; revenue-get-store-overview lists them with their labels.', 'revenue' ) ),
		);
	}

	/**
	 * Discount type IDs, for enum fields.
	 *
	 * @return string[]
	 */
	public static function discount_type_ids(): array {
		return array_keys( self::discount_types() );
	}

	/**
	 * A discount value field.
	 *
	 * @param string $path Path.
	 * @return array
	 */
	public static function discount_value_field( string $path ): array {
		return array(
			'kind'        => 'number',
			'path'        => $path,
			'minimum'     => 0,
			'description' => __( 'Discount value: 0 to 100 for a percentage, otherwise an amount in the store currency.', 'revenue' ),
		);
	}

	/**
	 * Fields of a product row: the product or variation and its quantity,
	 * optionally with its own discount.
	 *
	 * @param bool   $with_discount Whether the row has its own discount.
	 * @param string $discount_help When the row discount applies.
	 * @return array
	 */
	public static function product_row_fields( bool $with_discount, string $discount_help = '' ): array {
		$fields = array(
			'product_id' => array(
				'kind'        => 'product',
				'required'    => true,
				'description' => __( 'Product or variation ID from revenue-search-products.', 'revenue' ),
			),
			'quantity'   => array(
				'kind'        => 'integer',
				'path'        => 'quantity',
				'minimum'     => 1,
				'maximum'     => 999,
				'default'     => 1,
				'description' => __( 'Quantity. Defaults to 1.', 'revenue' ),
			),
		);
		if ( $with_discount ) {
			$fields['discount_type']  = self::discount_type_field( 'discount_type', $discount_help ) + array( 'default' => 'percentage' );
			$fields['discount_value'] = self::discount_value_field( 'discount_value' ) + array( 'default' => 0 );
		}
		return $fields;
	}

	/**
	 * Number the rows and set their sort order, as the builder does.
	 *
	 * @param array $rows Rows.
	 * @return array
	 */
	public static function number_rows( array $rows ): array {
		foreach ( array_values( $rows ) as $index => $row ) {
			$rows[ $index ]['id']         = $index + 1;
			$rows[ $index ]['sort_order'] = $index;
		}
		return array_values( $rows );
	}

	/**
	 * Set each row's sort order, keeping its ID.
	 *
	 * @param array $rows Rows.
	 * @return array
	 */
	public static function order_rows( array $rows ): array {
		foreach ( array_values( $rows ) as $index => $row ) {
			$rows[ $index ]['sort_order'] = $index;
		}
		return array_values( $rows );
	}

	/**
	 * The shared offer, or per-product discounts where this site supports them.
	 *
	 * @param string $type Campaign type.
	 * @return array
	 */
	private static function offer_fields( string $type ): array {
		$modes = array( 'all_product' );
		if ( Per_Product_Discount::is_available( $type ) ) {
			$modes[] = 'specific_product';
		}
		return array(
			'offer_on'       => array(
				'kind'        => 'enum',
				'path'        => 'campaign_settings.offer_on',
				'enum'        => $modes,
				'description' => in_array( 'specific_product', $modes, true )
					? __( 'all_product: one discount, discount_type and discount_value, for every offer product. specific_product: each product row has its own discount.', 'revenue' )
					: __( 'all_product: one discount, discount_type and discount_value, for every offer product.', 'revenue' ),
			),
			'discount_type'  => self::discount_type_field( 'campaign_settings.offer_all.offer_type', __( 'The discount for every offer product when offer_on is all_product.', 'revenue' ) ),
			'discount_value' => self::discount_value_field( 'campaign_settings.offer_all.offer_value' ),
		);
	}

	/**
	 * Volume discount settings.
	 *
	 * @return array
	 */
	private static function volume_discount_fields(): array {
		$fields = array(
			'offer_type'             => array(
				'kind'        => 'enum',
				'path'        => 'campaign_settings.selectedOfferType',
				'enum'        => static function () {
					return Extensions::registry( 'volume_offer_types' )->ids();
				},
				'apply'       => array( __CLASS__, 'apply_volume_offer_type' ),
				'description' => __( 'How tiers are counted. classic: each tier is an exact quantity. range: each tier covers quantity to max_quantity. Changing it also switches the template to the offer type\'s own, unless another template was picked.', 'revenue' ),
			),
			'tiers'                  => array(
				'kind'        => 'rows',
				'path'        => 'campaign_settings.tiers',
				'max_items'   => 10,
				'description' => __( 'Quantity tiers, lowest quantity first. The list replaces the stored tiers.', 'revenue' ),
				'template'    => array( __CLASS__, 'volume_tier_template' ),
				'finalize'    => array( __CLASS__, 'finalize_volume_tiers' ),
				'fields'      => array(
					'quantity'       => array(
						'kind'        => 'integer',
						'path'        => 'quantityMin',
						'minimum'     => 1,
						'maximum'     => 9999,
						'required'    => true,
						'description' => __( 'Quantity the tier starts at.', 'revenue' ),
					),
					'max_quantity'   => array(
						'kind'        => 'integer',
						'path'        => 'quantityMax',
						'minimum'     => 1,
						'maximum'     => 9999,
						'description' => __( 'Highest quantity of the tier, for the range offer type. Defaults to quantity.', 'revenue' ),
					),
					'discount_type'  => self::discount_type_field( 'discount_type' ) + array( 'default' => 'percentage' ),
					'discount_value' => self::discount_value_field( 'discount_value' ) + array( 'required' => true ),
					'title'          => array(
						'kind'        => 'text',
						'path'        => 'title',
						'max_length'  => 100,
						'description' => __( 'Tier title. {qty} is replaced by the quantity. Defaults to "Buy {qty}".', 'revenue' ),
					),
					'subtitle'       => array(
						'kind'        => 'text',
						'path'        => 'subtitle',
						'max_length'  => 150,
						'description' => __( 'Optional line under the title.', 'revenue' ),
					),
					'badge'          => array(
						'kind'        => 'text',
						'path'        => 'badge',
						'max_length'  => 50,
						'description' => __( 'Optional badge, for example "Most Popular".', 'revenue' ),
					),
					'is_default'     => array(
						'kind'        => 'boolean',
						'path'        => 'isDefault',
						'description' => __( 'Select this tier when the page opens. At most one tier.', 'revenue' ),
					),
				),
			),
			'show_price_per_product' => array(
				'kind'        => 'boolean',
				'path'        => 'campaign_settings.show_price_per_product',
				'description' => __( 'Show the price per item in each tier.', 'revenue' ),
			),
		);
		if ( ! Extensions::registry( 'cosmetic_controls' )->has( 'badge' ) ) {
			unset( $fields['tiers']['fields']['badge'] );
		}
		return $fields;
	}

	/**
	 * Set the volume offer type the way the builder does.
	 *
	 * The builder keeps the offer type on the campaign and in its settings,
	 * and the campaign copy wins when it saves. A template that is still the
	 * old offer type's own template moves to the new offer type's template.
	 *
	 * @param string $offer    Offer type.
	 * @param array  $campaign Campaign.
	 * @return array
	 */
	public static function apply_volume_offer_type( string $offer, array $campaign ): array {
		$settings = is_array( $campaign['campaign_settings'] ?? null ) ? $campaign['campaign_settings'] : array();
		$previous = $settings['selectedOfferType'] ?? ( $campaign['selectedOfferType'] ?? 'classic' );
		$previous = is_array( $previous ) ? (string) ( $previous['value'] ?? 'classic' ) : (string) $previous;

		$settings['selectedOfferType'] = $offer;
		$campaign['campaign_settings'] = $settings;
		$campaign['selectedOfferType'] = $offer;

		$templates = self::volume_offer_templates();
		$current   = (string) ( $campaign['design_settings']['template_id'] ?? ( $campaign['template_id'] ?? '' ) );
		if ( isset( $templates[ $offer ] ) && ( '' === $current || ( $templates[ $previous ] ?? '' ) === $current ) ) {
			$campaign['template_id']                    = $templates[ $offer ];
			$campaign['design_settings']                = is_array( $campaign['design_settings'] ?? null ) ? $campaign['design_settings'] : array();
			$campaign['design_settings']['template_id'] = $templates[ $offer ];
		}
		return $campaign;
	}

	/**
	 * Each volume offer type's own template, where this site has it.
	 *
	 * @return array<string, string>
	 */
	private static function volume_offer_templates(): array {
		$map = array(
			'classic' => 'classic_volume_discount',
			'range'   => 'range_quantity_discount',
		);
		foreach ( Presets::PRO_TEMPLATE_LOCKS['volume_discount'] ?? array() as $template => $lock ) {
			if ( 'volume_offer_types' === ( $lock['registry'] ?? '' ) ) {
				$map[ (string) $lock['id'] ] = (string) $template;
			}
		}
		return array_intersect( $map, self::templates( 'volume_discount' ) );
	}

	/**
	 * A new volume tier, copied from the type's default tier.
	 *
	 * @return array
	 */
	public static function volume_tier_template(): array {
		$tiers = self::defaults( 'volume_discount' )['campaign_settings']['tiers'] ?? array();
		$tier  = is_array( $tiers[0] ?? null ) ? $tiers[0] : array();
		unset( $tier['id'], $tier['sort_order'] );
		$tier['isDefault'] = false;
		$tier['badge']     = '';
		return $tier;
	}

	/**
	 * Number the tiers, keep max_quantity at or above quantity and allow one default tier.
	 *
	 * @param array $tiers Tiers.
	 * @return array|\WP_Error
	 */
	public static function finalize_volume_tiers( array $tiers ) {
		$has_default = false;
		foreach ( $tiers as $index => $tier ) {
			$min = (int) ( $tier['quantityMin'] ?? 1 );
			if ( (int) ( $tier['quantityMax'] ?? 0 ) < $min ) {
				$tiers[ $index ]['quantityMax'] = $min;
			}
			if ( ! empty( $tier['isDefault'] ) ) {
				if ( $has_default ) {
					return Fields::invalid( __( 'Only one tier can have is_default true.', 'revenue' ) );
				}
				$has_default = true;
			}
		}
		return self::number_rows( $tiers );
	}

	/**
	 * Buy X get Y settings.
	 *
	 * @return array
	 */
	private static function buy_x_get_y_fields(): array {
		return array(
			'minimum_x_quantity'   => array(
				'kind'        => 'integer',
				'path'        => 'campaign_settings.minimum_x_quantity',
				'minimum'     => 1,
				'maximum'     => 999,
				'description' => __( 'How many trigger (X) products the shopper buys to unlock the offer.', 'revenue' ),
			),
			'y_products'           => array(
				'kind'        => 'rows',
				'path'        => 'campaign_settings.y_products',
				'max_items'   => self::MAX_PRODUCTS,
				'description' => __( 'The Y products the shopper gets. The list replaces the stored list.', 'revenue' ),
				'finalize'    => array( __CLASS__, 'order_rows' ),
				'fields'      => self::product_row_fields( true, __( 'Used when offer_on is specific_product.', 'revenue' ) ),
			),
			'y_product_optional'   => array(
				'kind'        => 'boolean',
				'path'        => 'campaign_settings.y_product_optional',
				'description' => __( 'Let shoppers add the X products without the Y products.', 'revenue' ),
			),
			'repeat_y_for_every_x' => array(
				'kind'        => 'boolean',
				'path'        => 'campaign_settings.repeat_y_for_every_x',
				'description' => __( 'Give the Y products again for every further minimum_x_quantity of X in the cart.', 'revenue' ),
			),
		) + self::offer_fields( 'buy_x_get_y' );
	}

	/**
	 * Frequently bought together settings.
	 *
	 * @return array
	 */
	private static function frequently_bought_together_fields(): array {
		$fields = array(
			'suggestions'       => array(
				'kind'        => 'rows',
				'path'        => 'campaign_settings.suggested_items',
				'max_items'   => 6,
				'description' => __( 'Where the suggested products come from, at most six products in total. The list replaces the stored list.', 'revenue' ),
				'template'    => array( __CLASS__, 'fbt_suggestion_template' ),
				'finalize'    => array( __CLASS__, 'finalize_fbt_suggestions' ),
				'fields'      => array(
					'source'        => array(
						'kind'        => 'enum',
						'path'        => 'suggested_product_type',
						'enum'        => static function () {
							return Extensions::registry( 'fbt_sources' )->ids();
						},
						'default'     => 'specific_products',
						'description' => __( 'specific_products: the products in product_ids. Other sources pick products on the store, such as related products or products often bought together.', 'revenue' ),
					),
					'product_ids'   => array(
						'kind'        => 'products',
						'path'        => 'suggested_product_list',
						'store'       => 'rows',
						'max_items'   => 6,
						'description' => __( 'Product or variation IDs, for the specific_products source.', 'revenue' ),
					),
					'limit'         => array(
						'kind'        => 'integer',
						'path'        => 'limit',
						'minimum'     => 1,
						'maximum'     => 6,
						'default'     => 1,
						'description' => __( 'How many products this source suggests, for the other sources.', 'revenue' ),
					),
					'min_co_orders' => array(
						'kind'        => 'integer',
						'path'        => 'min_co_orders',
						'minimum'     => 1,
						'maximum'     => 1000,
						'description' => __( 'For sources based on past orders: how many orders must contain both products.', 'revenue' ),
					),
				),
			),
			'default_selection' => array(
				'kind'        => 'enum',
				'path'        => 'campaign_settings.fbt_default_selection',
				'enum'        => array( 'all', 'single' ),
				'description' => __( 'all: every suggested product starts selected. single: only the viewed product starts selected.', 'revenue' ),
			),
			'discount_type'     => self::discount_type_field( 'campaign_settings.offer_all.offer_type', __( 'The discount on the suggested products.', 'revenue' ) ),
			'discount_value'    => self::discount_value_field( 'campaign_settings.offer_all.offer_value' ),
		);

		// Fbt_Main_Products keeps its option-to-setting map private; these are its two settings.
		$options = array(
			Fbt_Main_Products::REQUIRED   => array( 'main_product_required', 'main_products_required_enabled', __( 'The viewed product must be in the cart for the offer.', 'revenue' ) ),
			Fbt_Main_Products::DISCOUNTED => array( 'discount_main_product', 'offer_on_main_products_enabled', __( 'The discount also applies to the viewed product.', 'revenue' ) ),
		);
		foreach ( $options as $option => $field ) {
			if ( Fbt_Main_Products::is_available( $option ) ) {
				$fields[ $field[0] ] = array(
					'kind'        => 'boolean',
					'path'        => 'campaign_settings.' . $field[1],
					'description' => $field[2],
				);
			}
		}
		return $fields;
	}

	/**
	 * A new suggestion row, copied from the type's default.
	 *
	 * @return array
	 */
	public static function fbt_suggestion_template(): array {
		$rows = self::defaults( 'frequently_bought_together' )['campaign_settings']['suggested_items'] ?? array();
		$row  = is_array( $rows[0] ?? null ) ? $rows[0] : array();
		unset( $row['id'], $row['sort_order'] );
		$row['suggested_product_list'] = array();
		return $row;
	}

	/**
	 * Number the suggestions and keep the source on both keys the builder writes.
	 *
	 * @param array $rows Suggestions.
	 * @return array|\WP_Error
	 */
	public static function finalize_fbt_suggestions( array $rows ) {
		$total = 0;
		foreach ( $rows as $index => $row ) {
			$source                            = (string) ( $row['suggested_product_type'] ?? 'specific_products' );
			$rows[ $index ]['suggestion_type'] = $source;
			$total                            += 'specific_products' === $source ? count( (array) ( $row['suggested_product_list'] ?? array() ) ) : (int) ( $row['limit'] ?? 1 );
		}
		if ( $total > 6 ) {
			return Fields::invalid( __( 'Frequently bought together suggests at most six products in total.', 'revenue' ) );
		}
		return self::number_rows( $rows );
	}

	/**
	 * Normal discount settings.
	 *
	 * @return array
	 */
	private static function normal_discount_fields(): array {
		$fields = array(
			'offers' => array(
				'kind'        => 'rows',
				'path'        => 'campaign_settings.promotion_offers',
				'max_items'   => self::MAX_PRODUCTS,
				'description' => __( 'Each offer gives its products a discount. The campaign needs at least two products in total to go live. The list replaces the stored offers.', 'revenue' ),
				'finalize'    => array( __CLASS__, 'number_rows' ),
				'fields'      => array(
					'product_ids'    => array(
						'kind'        => 'products',
						'path'        => 'products',
						'store'       => 'rows',
						'max_items'   => self::MAX_PRODUCTS,
						'required'    => true,
						'description' => __( 'Product or variation IDs from revenue-search-products.', 'revenue' ),
					),
					'quantity'       => array(
						'kind'        => 'integer',
						'path'        => 'quantity',
						'minimum'     => 1,
						'maximum'     => 999,
						'default'     => 1,
						'description' => __( 'Quantity of each product. Defaults to 1.', 'revenue' ),
					),
					'discount_type'  => self::discount_type_field( 'discount_type' ) + array( 'default' => 'percentage' ),
					'discount_value' => self::discount_value_field( 'discount_value' ) + array( 'default' => 0 ),
					'badge'          => array(
						'kind'        => 'text',
						'path'        => 'badge',
						'max_length'  => 50,
						'default'     => '',
						'description' => __( 'Optional badge text.', 'revenue' ),
					),
				),
			),
		);
		if ( ! Extensions::registry( 'cosmetic_controls' )->has( 'badge' ) ) {
			unset( $fields['offers']['fields']['badge'] );
		}
		return $fields;
	}

	/**
	 * Bundle product settings.
	 *
	 * @return array
	 */
	private static function bundle_product_fields(): array {
		return array(
			'products'          => array(
				'kind'        => 'rows',
				'path'        => 'campaign_settings.products',
				'max_items'   => self::MAX_PRODUCTS,
				'description' => __( 'The products in the bundle, at least two to go live. The list replaces the stored list.', 'revenue' ),
				'finalize'    => array( __CLASS__, 'order_rows' ),
				'fields'      => self::product_row_fields( true, __( 'Used when offer_on is specific_product.', 'revenue' ) ),
			),
			'product_title'     => array(
				'kind'        => 'text',
				'path'        => 'campaign_settings.product_content.title',
				'max_length'  => 200,
				'description' => __( 'Name of the bundle product on the store.', 'revenue' ),
			),
			'short_description' => array(
				'kind'        => 'textarea',
				'path'        => 'campaign_settings.product_content.short_description',
				'max_length'  => 2000,
				'description' => __( 'Short description of the bundle product.', 'revenue' ),
			),
		) + self::offer_fields( 'bundle_product' );
	}

	/**
	 * Mix match product settings.
	 *
	 * @return array
	 */
	private static function mix_match_product_fields(): array {
		return array(
			'products'      => array(
				'kind'        => 'rows',
				'path'        => 'campaign_settings.products',
				'max_items'   => 50,
				'description' => __( 'The pool shoppers pick from, at least two products to go live. The list replaces the stored pool.', 'revenue' ),
				'finalize'    => array( __CLASS__, 'order_rows' ),
				'fields'      => array(
					'product_id' => array(
						'kind'        => 'product',
						'required'    => true,
						'description' => __( 'Product or variation ID from revenue-search-products.', 'revenue' ),
					),
				),
			),
			'quantity_rule' => array(
				'kind'        => 'object',
				'path'        => 'campaign_settings.quantity_rule',
				'description' => __( 'How many items a mix holds.', 'revenue' ),
				'fields'      => array(
					'type' => array(
						'kind'        => 'enum',
						'path'        => 'type',
						'enum'        => array( 'fixed', 'range' ),
						'description' => __( 'fixed: exactly min items. range: min to max items.', 'revenue' ),
					),
					'min'  => array(
						'kind'        => 'integer',
						'path'        => 'min',
						'minimum'     => 1,
						'maximum'     => 999,
						'description' => __( 'Fewest items in a mix.', 'revenue' ),
					),
					'max'  => array(
						'kind'        => 'integer',
						'path'        => 'max',
						'minimum'     => 1,
						'maximum'     => 999,
						'description' => __( 'Most items in a mix, for the range type.', 'revenue' ),
					),
				),
			),
			'discount_rule' => array(
				'kind'        => 'object',
				'path'        => 'campaign_settings.discount_rule',
				'description' => __( 'What earns a discount, and how much.', 'revenue' ),
				'fields'      => array(
					'rule'     => array(
						'kind'        => 'enum',
						'path'        => 'type',
						'enum'        => array( __CLASS__, 'mix_match_rule_types' ),
						'description' => __( 'single: one discount stage. Other rules have more stages, one tier each.', 'revenue' ),
					),
					'based_on' => array(
						'kind'        => 'enum',
						'path'        => 'based_on',
						'enum'        => array( 'minimum_quantity', 'fixed_quantity', 'quantity_range', 'minimum_amount' ),
						'description' => __( 'What a tier\'s min and max count: items in the mix (minimum_quantity, fixed_quantity, quantity_range) or the mix total in the store currency (minimum_amount).', 'revenue' ),
					),
					'tiers'    => array(
						'kind'        => 'rows',
						'path'        => 'tiers',
						'max_items'   => 10,
						'description' => __( 'One row per discount stage. Extra rows are dropped and missing ones are added to fit the rule.', 'revenue' ),
						'finalize'    => array( __CLASS__, 'number_rows' ),
						'fields'      => array(
							'min'            => array(
								'kind'        => 'number',
								'path'        => 'min',
								'minimum'     => 0,
								'required'    => true,
								'description' => __( 'Threshold of the stage.', 'revenue' ),
							),
							'max'            => array(
								'kind'        => 'number',
								'path'        => 'max',
								'minimum'     => 0,
								'description' => __( 'Upper end of the stage, for quantity_range.', 'revenue' ),
							),
							'discount_type'  => self::discount_type_field( 'discount_type' ) + array( 'default' => 'percentage' ),
							'discount_value' => self::discount_value_field( 'discount_value' ) + array( 'required' => true ),
						),
					),
				),
			),
			'product_title' => array(
				'kind'        => 'text',
				'path'        => 'campaign_settings.product_content.title',
				'max_length'  => 200,
				'description' => __( 'Name of the mix and match product on the store.', 'revenue' ),
			),
		);
	}

	/**
	 * Registered mix match rule types (not the section discount modes).
	 *
	 * @return string[]
	 */
	public static function mix_match_rule_types(): array {
		$types = array();
		foreach ( Extensions::registry( 'mix_match_rules' )->ids() as $id ) {
			if ( null !== Rules::rule_type( (string) $id ) ) {
				$types[] = (string) $id;
			}
		}
		return $types;
	}
}
