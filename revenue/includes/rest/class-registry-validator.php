<?php
/**
 * Checks a campaign save against the extension registries.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Rest;

use WP_Error;
use Revenue\Includes\Campaigns\Campaign_Module_Map;
use Revenue\Includes\Campaigns\Types\Mix_Match_Product_Campaign;
use Revenue\Includes\Extensions\Extensions;
use Revenue\Includes\Extensions\Extra_Product_Types\Extras;
use Revenue\Includes\Extensions\Display_Styles\Styles;
use Revenue\Includes\Extensions\Mix_Match_Pool_Displays\Pool_Displays;
use Revenue\Includes\Extensions\Mix_Match_Rules\Rules;
use Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry;
use Revenue\Includes\Extensions\Pricing\Fbt_Main_Products;
use Revenue\Includes\Extensions\Pricing\Per_Product_Discount;
use Revenue\Includes\Extensions\Template_Presets\Presets;
use Revenue\Includes\Extensions\Volume_Offer_Types\Offers;

defined( 'ABSPATH' ) || exit;

/**
 * A value nobody registered can't be saved. Registered means available, so nothing here
 * looks at a license.
 */
final class Registry_Validator {

	/**
	 * Kinds whose unregistered value would change a price or who sees the offer.
	 *
	 * @var string[]
	 */
	private const BLOCKING_KINDS = array(
		'discount',
		'offer',
		'extra',
		'mix_mode',
		'mix_rule',
		'pool_display',
		'trigger',
		'fbt_main',
		'per_product',
		'effect',
		'fbt_source',
		'display',
		'cosmetic',
		'gift_products',
		'pro_template',
	);

	/**
	 * Values free handles itself that no registry lists.
	 *
	 * @var array<string,string[]>
	 */
	private const PASSTHROUGH = array(
		'trigger' => array( 'products', 'own_product', 'only_bundle_products', 'bundle_plus_specific_products' ),
		'display' => array( 'top', 'bottom', 'inline', 'multiple' ),
	);

	/**
	 * Values the validator accepts although no registry lists them, keyed by
	 * registry name, so the admin UI never locks them.
	 *
	 * @return array<string, string[]>
	 */
	public static function passthrough_for_localize(): array {
		$templates = array();
		foreach ( Campaign_Module_Map::all() as $definition ) {
			$templates = array_merge( $templates, array_map( 'strval', (array) ( $definition['templates'] ?? array() ) ) );
		}

		return array(
			'trigger_types'       => self::PASSTHROUGH['trigger'],
			'display_styles'      => self::PASSTHROUGH['display'],
			'discount_types'      => array_map( 'strval', array_keys( Campaign_Pricing_Entry::get_aliases() ) ),
			'template_presets'    => array_values( array_unique( $templates ) ),
			'volume_offer_types'  => array( 'fixed' ),
			'extra_product_types' => array( 'none' ),
		);
	}

	/**
	 * @var array<string,string>
	 */
	private const LABELS = array(
		'discount'      => 'Discount type',
		'offer'         => 'Offer type',
		'extra'         => 'Extra product type',
		'mix_mode'      => 'Mix match mode',
		'mix_rule'      => 'Mix match rule',
		'pool_display'  => 'Mix match layout',
		'trigger'       => 'Display condition',
		'template'      => 'Template',
		'display'       => 'Display style',
		'fbt_source'    => 'Suggestion source',
		'effect'        => 'Cart effect',
		'fbt_main'      => 'Main product option',
		'per_product'   => 'Per product discount for',
		'cosmetic'      => 'Appearance option',
		'gift_products' => 'Gift products',
		'pro_template'  => 'Template',
	);

	/**
	 * @param array      $payload Posted campaign fields.
	 * @param array|null $stored  Stored campaign on update, null on create.
	 * @return WP_Error|null
	 */
	public static function validate( array $payload, ?array $stored = null ): ?WP_Error {
		$type = sanitize_key( (string) ( $payload['campaign_type'] ?? ( $stored['campaign_type'] ?? '' ) ) );

		if ( '' !== $type && ! Extensions::registry( 'campaign_types' )->has( $type ) ) {
			return new WP_Error(
				'revenue_rest_campaign_type_unavailable',
				__( 'This campaign type is not available on this site.', 'revenue' ),
				array( 'status' => 501 )
			);
		}

		$before = array();
		foreach ( self::collect( (array) $stored, $type ) as $item ) {
			$before[ $item['path'] ] = $item['value'];
		}

		$context = self::context();

		foreach ( self::collect( $payload, $type ) as $item ) {
			if ( self::is_available( $item, $type, $context ) ) {
				continue;
			}

			if ( ! array_key_exists( $item['path'], $before ) || $before[ $item['path'] ] !== $item['value'] ) {
				return self::unavailable( $item );
			}
		}

		if ( ! self::is_publishing( $payload, $stored ) ) {
			return null;
		}

		foreach ( self::collect( array_merge( (array) $stored, $payload ), $type ) as $item ) {
			if ( in_array( $item['kind'], self::BLOCKING_KINDS, true ) && ! self::is_available( $item, $type, $context ) ) {
				return self::unavailable( $item );
			}
		}

		return null;
	}

	/**
	 * Are all price-moving and targeting values registered, and every discount type priced by someone.
	 * One walk of the campaign.
	 *
	 * @param array $campaign Campaign data.
	 * @return bool
	 */
	public static function values_are_runnable( array $campaign ): bool {
		$type    = sanitize_key( (string) ( $campaign['campaign_type'] ?? '' ) );
		$context = self::context();
		$priced  = array();

		foreach ( self::collect( $campaign, $type ) as $item ) {
			if ( ! in_array( $item['kind'], self::BLOCKING_KINDS, true ) ) {
				continue;
			}
			if ( ! self::is_available( $item, $type, $context ) ) {
				return false;
			}
			if ( 'discount' === $item['kind'] ) {
				$value = $item['value'];
				if ( ! isset( $priced[ $value ] ) ) {
					$priced[ $value ] = Campaign_Pricing_Entry::is_priced( $value );
				}
				if ( ! $priced[ $value ] ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Every registry-backed value in a campaign that nobody registered, as field, value and kind.
	 * Kind is price (campaign not shown), cosmetic (default layout) or effect (skipped).
	 *
	 * @param array $campaign Raw campaign data.
	 * @return array<int,array{field:string,value:string,kind:string,fallback:mixed}>
	 */
	public static function unavailable_features( array $campaign ): array {
		$type    = sanitize_key( (string) ( $campaign['campaign_type'] ?? '' ) );
		$context = self::context();
		$list    = array();

		foreach ( self::collect( $campaign, $type ) as $item ) {
			// Stored template ids from older builds aren't in the preset registry and already fall back, so they would only be noise.
			if ( 'template' === $item['kind'] ) {
				continue;
			}

			$missing = ! self::is_available( $item, $type, $context );

			if ( ! $missing && 'discount' === $item['kind'] ) {
				$missing = ! Campaign_Pricing_Entry::is_priced( $item['value'] );
			}
			if ( ! $missing ) {
				continue;
			}

			if ( in_array( $item['kind'], self::BLOCKING_KINDS, true ) ) {
				$kind = 'price';
			} elseif ( in_array( $item['kind'], array( 'effect', 'fbt_source' ), true ) ) {
				$kind = 'effect';
			} else {
				$kind = 'cosmetic';
			}

			$list[] = array(
				'field'    => $item['path'],
				'value'    => $item['value'],
				'kind'     => $kind,
				'fallback' => self::free_fallback( $item, $context ),
			);
		}

		return $list;
	}

	/**
	 * What free runs in place of an unavailable value. Null when there is no safe stand-in.
	 *
	 * @param array $item    Collected item.
	 * @param array $context Lookups from context().
	 * @return mixed
	 */
	private static function free_fallback( array $item, array $context ) {
		switch ( $item['kind'] ) {
			case 'cosmetic':
				return 'badge' === $item['value'] ? '' : false;

			case 'gift_products':
				return array();

			case 'effect':
			case 'fbt_main':
				return false;
			case 'per_product':
				return 'all_product';
			case 'extra':
				return 'none';
			case 'offer':
				return 'classic';
			case 'display':
				return 'inpage';
			case 'pool_display':
				return 'single_list';
			case 'discount':
				return in_array( 'percentage', $context['discount'], true ) ? 'percentage' : null;
		}

		return null;
	}

	/**
	 * Puts stored values nobody registered back into a campaign that is about to be saved.
	 * A rename or status change must not quietly turn them into a fallback value.
	 *
	 * @param array $args   Campaign about to be saved.
	 * @param array $stored Campaign row as stored, JSON decoded.
	 * @return array
	 */
	public static function keep_stored_unavailable( array $args, array $stored ): array {
		$type    = sanitize_key( (string) ( $stored['campaign_type'] ?? '' ) );
		$context = self::context();

		foreach ( self::collect( $stored, $type ) as $item ) {
			if ( 'template' === $item['kind'] || self::is_available( $item, $type, $context ) ) {
				continue;
			}

			$keys = explode( '.', $item['path'] );
			$node = &$args;
			foreach ( $keys as $i => $key ) {
				if ( $i === count( $keys ) - 1 ) {
					$node[ $key ] = self::value_at( $stored, $keys );
					// Keep the data belonging to an unavailable title editor, not only its flag.
					if ( 'cosmetic' === $item['kind'] && 'product_title_editor' === $item['value'] ) {
						$name_keys = array_merge( array_slice( $keys, 0, -1 ), array( 'name' ) );
						$node['name'] = self::value_at( $stored, $name_keys );
					}
					break;
				}
				if ( ! isset( $node[ $key ] ) || ! is_array( $node[ $key ] ) ) {
					break;
				}
				$node = &$node[ $key ];
			}
			unset( $node );
		}

		return $args;
	}

	/** Preserve unavailable editor metadata on full draft saves without undoing explicit conversion. */
	public static function keep_unavailable_title_names( array $posted, array $stored ): array {
		if ( Extensions::registry( 'cosmetic_controls' )->has( 'product_title_editor' ) ) {
			return $posted;
		}
		return self::restore_title_rows( $posted, $stored );
	}

	private static function restore_title_rows( array $posted, array $stored ): array {
		if ( ! empty( $posted['is_name_custom'] ) && ! empty( $stored['is_name_custom'] ) && array_key_exists( 'name', $stored ) ) {
			$posted['name'] = $stored['name'];
		}
		foreach ( $posted as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}
			$before = isset( $stored[ $key ] ) && is_array( $stored[ $key ] ) ? $stored[ $key ] : array();
			// Product rows may be reordered by the builder; match their identity rather than index.
			$id = (int) ( $value['product_id'] ?? $value['id'] ?? 0 );
			if ( $id ) {
				$before = array();
				foreach ( $stored as $candidate ) {
					if ( is_array( $candidate ) && $id === (int) ( $candidate['product_id'] ?? $candidate['id'] ?? 0 )
						&& (int) ( $value['variation_id'] ?? 0 ) === (int) ( $candidate['variation_id'] ?? 0 ) ) {
						$before = $candidate;
						break;
					}
				}
			}
			$posted[ $key ] = self::restore_title_rows( $value, $before );
		}
		return $posted;
	}

	/**
	 * @param array    $data Nested array.
	 * @param string[] $keys Path keys.
	 * @return mixed
	 */
	private static function value_at( array $data, array $keys ) {
		foreach ( $keys as $key ) {
			$data = $data[ $key ] ?? null;
		}

		return $data;
	}

	/**
	 * @param array      $payload Posted fields.
	 * @param array|null $stored  Stored campaign.
	 * @return bool
	 */
	private static function is_publishing( array $payload, ?array $stored ): bool {
		$status = $payload['campaign_status'] ?? ( $stored['campaign_status'] ?? '' );
		$status = sanitize_key( (string) $status );

		return 'publish' === $status || 'active' === $status;
	}

	/**
	 * @param array $item Collected item.
	 * @return WP_Error
	 */
	private static function unavailable( array $item ): WP_Error {
		return new WP_Error(
			'revenue_rest_value_unavailable',
			sprintf(
				/* translators: 1: field label, 2: the selected value. */
				__( '%1$s "%2$s" is not available on this site.', 'revenue' ),
				self::LABELS[ $item['kind'] ] ?? 'Value',
				$item['value']
			),
			array(
				'status' => 400,
				'field'  => $item['path'],
			)
		);
	}

	/**
	 * Lookups that don't change while one request is validated.
	 *
	 * @return array
	 */
	private static function context(): array {
		return array(
			'discount' => array_keys( Campaign_Pricing_Entry::get_discount_types() ),
			'aliases'  => array_keys( Campaign_Pricing_Entry::get_aliases() ),
		);
	}

	/**
	 * @param array  $item    Collected item.
	 * @param string $type    Campaign type.
	 * @param array  $context Lookups from context().
	 * @return bool
	 */
	private static function is_available( array $item, string $type, array $context ): bool {
		$kind  = $item['kind'];
		$value = $item['value'];

		if ( in_array( $value, self::PASSTHROUGH[ $kind ] ?? array(), true ) ) {
			return true;
		}

		switch ( $kind ) {
			case 'cosmetic':
				return Extensions::registry( 'cosmetic_controls' )->has( $value );

			case 'gift_products':
				return null !== Extras::get( $value );

			case 'pro_template':
				$lock = Presets::PRO_TEMPLATE_LOCKS[ $type ][ $value ] ?? null;

				if ( null === $lock ) {
					return false;
				}

				return 'volume_offer_types' === $lock['registry']
					? null !== Offers::get( $lock['id'] )
					: Extensions::registry( $lock['registry'] )->has( $lock['id'] );

			case 'discount':
				return in_array( $value, $context['discount'], true ) || in_array( $value, $context['aliases'], true );
			case 'offer':
				return null !== Offers::get( 'fixed' === $value ? 'classic' : $value );
			case 'extra':
				return 'none' === $value || null !== Extras::get( $value );
			case 'mix_mode':
				return null !== Rules::mode( $value );
			case 'mix_rule':
				return null !== Rules::rule_type( $value );
			case 'pool_display':
				return null !== Pool_Displays::get( $value );
			case 'trigger':
				return Extensions::registry( 'trigger_types' )->has( $value );
			case 'template':
				$definition = Campaign_Module_Map::get( $type );

				// A type with no presets (bundle product, mix match product) uses the gallery id client-side only.
				return Presets::type_has( $type, $value )
					|| in_array( $value, (array) ( $definition['templates'] ?? array() ), true )
					|| array() === Presets::ids_for_type( $type );
			case 'display':
				return null !== Styles::get( $value );
			case 'fbt_source':
				return Extensions::registry( 'fbt_sources' )->has( $value );
			case 'effect':
				return Extensions::registry( 'cart_effects' )->has( $value );
			case 'fbt_main':
				return Fbt_Main_Products::is_available( $value );
			case 'per_product':
				return Per_Product_Discount::is_available( $value );
		}

		return true;
	}

	/**
	 * Collect a template without reclassifying historical free aliases.
	 *
	 * @param array  $items Collected features.
	 * @param string $path  Field path.
	 * @param string $type  Campaign type.
	 * @param mixed  $value Template ID.
	 * @return void
	 */
	private static function add_template(
		array &$items,
		string $path,
		string $type,
		$value
	): void {
		$kind = is_string( $value )
			&& isset( Presets::PRO_TEMPLATE_LOCKS[ $type ][ $value ] )
				? 'pro_template'
				: 'template';

		self::add( $items, $path, $kind, $value );
	}

	/**
	 * Every registry-backed value in a campaign payload.
	 *
	 * @param array  $data Campaign fields.
	 * @param string $type Campaign type.
	 * @return array<int,array{path:string,kind:string,value:string}>
	 */
	private static function collect( array $data, string $type ): array {
		$items = array();

		$root = array(
			'template_id'            => 'template',
			'campaign_display_style' => 'display',
			'campaign_trigger_type'  => 'trigger',
			'selectedOfferType'      => 'offer',
		);
		foreach ( $root as $key => $kind ) {
			$value = $data[ $key ] ?? null;

			if ( 'template' === $kind ) {
				self::add_template( $items, $key, $type, $value );
			} else {
				self::add(
					$items,
					$key,
					$kind,
					is_array( $value ) ? ( $value['value'] ?? null ) : $value
				);
			}
		}

		if ( is_array( $data['design_settings'] ?? null ) ) {
			self::add_template(
				$items,
				'design_settings.template_id',
				$type,
				$data['design_settings']['template_id'] ?? null
			);
		}

		if ( is_array( $data['placement_settings'] ?? null ) ) {
			self::walk( $items, $data['placement_settings'], 'placement_settings', $type, 0 );
		}

		if ( is_array( $data['campaign_settings'] ?? null ) ) {
			self::walk( $items, $data['campaign_settings'], 'campaign_settings', $type, 0 );

			if ( 'mix_match_product' === $type ) {
				$settings = $data['campaign_settings'];
				self::add(
					$items,
					'campaign_settings.pool_display',
					'pool_display',
					Mix_Match_Product_Campaign::normalize_pool_display( $settings['pool_display'] ?? '', $settings['sections'] ?? array() )
				);
			}
		}

		return $items;
	}

	/**
	 * @param array  $items  Collected so far.
	 * @param array  $node   Array to walk.
	 * @param string $path   Path of $node.
	 * @param string $type   Campaign type.
	 * @param int    $depth  Depth below the settings root.
	 * @return void
	 */
	private static function walk( array &$items, array $node, string $path, string $type, int $depth ): void {
		$parent = substr( $path, (int) strrpos( '.' . $path, '.' ) );

		foreach ( $node as $key => $value ) {
			$child = $path . '.' . $key;

			if (
				'mix_match_product' === $type
				&& 'gift_products' === $key
				&& is_array( $value )
				&& ! empty( $value )
			) {
				self::add( $items, $child, 'gift_products', 'free_gift' );
			}

			if ( is_array( $value ) ) {
				if ( 'selectedOfferType' === $key && isset( $value['value'] ) ) {
					self::add( $items, $child, 'offer', $value['value'] );
					continue;
				}
				if ( $depth < 8 ) {
					self::walk( $items, $value, $child, $type, $depth + 1 );
				}
				continue;
			}

			$main_option = 0 === $depth ? Fbt_Main_Products::option_for_setting( (string) $key ) : '';
			if ( '' !== $main_option ) {
				if ( Fbt_Main_Products::truthy( $value ) ) {
					self::add( $items, $child, 'fbt_main', $main_option );
				}
				continue;
			}

			if ( 0 === $depth && 'offer_on' === $key && 'specific_product' === $value && Per_Product_Discount::has_mode( $type ) ) {
				self::add( $items, $child, 'per_product', $type );
				continue;
			}

			switch ( (string) $key ) {
				case 'isDisplayImage':
				case 'canBuyExtraItems':
				case 'allow_quantity':
				case 'is_name_custom':
					$controls = array(
						'isDisplayImage'   => 'product_image',
						'canBuyExtraItems' => 'quantity_selector',
						'allow_quantity'   => 'quantity_selector',
						'is_name_custom'   => 'product_title_editor',
					);

					if ( self::truthy( $value ) ) {
						self::add(
							$items,
							$child,
							'cosmetic',
							$controls[ $key ]
						);
					}
					break;

				case 'badge':
					if ( is_string( $value ) && '' !== $value ) {
						self::add( $items, $child, 'cosmetic', 'badge' );
					}
					break;

				case 'discount_type':
					self::add( $items, $child, 'discount', $value );
					break;
				case 'offer_type':
					if ( 'offer_all' === $parent ) {
						self::add( $items, $child, 'discount', $value );
					}
					break;
				case 'type':
					if ( 'discount_rule' === $parent ) {
						self::add( $items, $child, 'mix_rule', $value );
					}
					break;
				case 'selectedOfferType':
				case 'mixedOfferType':
					self::add( $items, $child, 'offer', $value );
					break;
				case 'extra_products_type':
					self::add( $items, $child, 'extra', $value );
					break;
				case 'trigger_type':
					self::add( $items, $child, 'trigger', $value );
					break;
				case 'display_style':
					self::add( $items, $child, 'display', $value );
					break;
				case 'suggested_product_type':
					self::add( $items, $child, 'fbt_source', $value );
					break;
				case 'free_shipping_enabled':
				case 'isFreeShipping':
					if ( self::truthy( $value ) ) {
						self::add( $items, $child, 'effect', 'free_shipping' );
					}
					break;
				case 'disable_coupon_field':
					if ( self::truthy( $value ) ) {
						self::add( $items, $child, 'effect', 'disable_coupon' );
					}
					break;
			}
		}
	}

	/**
	 * @param array  $items Collected so far.
	 * @param string $path  Field path.
	 * @param string $kind  Value kind.
	 * @param mixed  $value Raw value.
	 * @return void
	 */
	private static function add( array &$items, string $path, string $kind, $value ): void {
		if ( ! is_scalar( $value ) ) {
			return;
		}

		$value = sanitize_key( (string) $value );
		if ( '' === $value ) {
			return;
		}

		$items[] = array(
			'path'  => $path,
			'kind'  => $kind,
			'value' => $value,
		);
	}

	/**
	 * @param mixed $value Raw flag.
	 * @return bool
	 */
	private static function truthy( $value ): bool {
		return ! in_array( $value, array( null, false, 0, '0', '', 'false', 'no' ), true );
	}
}
