<?php
/**
 * Shared legacy campaign compatibility helpers.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Utils\Legacy;

use Revenue\Includes\Campaigns\Campaign_Data_Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Cross-type utilities for v2 → v3 campaign hydration.
 */
class Campaign_Compatibility {
	/**
	 * Drop copy the v2 campaign never actually had, so PHP defaults can fill it.
	 *
	 * A shim must emit nothing for an absent key: `wp_parse_args()` treats `''` as set, so an invented
	 * blank would shadow the type default. Only applied to shim output, since a blank on a real
	 * campaign is deliberate.
	 *
	 * @param array $text Text settings the shim assembled.
	 * @return array
	 */
	public static function drop_untranslated_text( array $text ): array {
		return array_filter(
			$text,
			static function ( $value ) {
				return null !== $value && '' !== $value;
			}
		);
	}

	/**
	 * Read a single meta value from bulk-loaded campaign meta.
	 *
	 * @param array  $meta    Bulk loaded meta.
	 * @param string $key     Meta key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	public static function get_meta_single( array $meta, string $key, $default = '' ) {
		return Placement_Compatibility::get_meta_single( $meta, $key, $default );
	}

	/**
	 * Whether the campaign is a native v3 record that should skip legacy shims.
	 *
	 * @param array $set_props Campaign properties.
	 * @return bool
	 */
	public static function is_native_v3_campaign( array $set_props ): bool {
		return ! empty( $set_props['campaign_version'] )
			&& version_compare( (string) $set_props['campaign_version'], '3.0.0', '>=' );
	}

	/**
	 * Normalize legacy yes/no and bool-ish values to boolean.
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	public static function normalize_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_numeric( $value ) ) {
			return (int) $value > 0;
		}

		$normalized = strtolower( trim( (string) $value ) );
		return in_array( $normalized, array( 'yes', 'true', '1', 'on' ), true );
	}

	/**
	 * Collect include trigger product/category IDs from campaign trigger rows.
	 *
	 * @param array $set_props Campaign properties.
	 * @return array<int>
	 */
	public static function collect_trigger_ids( array $set_props ): array {
		$trigger_ids = array();
		foreach ( (array) ( $set_props['campaign_trigger_items'] ?? array() ) as $trig ) {
			if ( ! empty( $trig['item_id'] ) ) {
				$trigger_ids[] = (int) $trig['item_id'];
			}
		}

		return array_values( array_unique( array_filter( $trigger_ids ) ) );
	}

	/**
	 * Collect exclude trigger IDs from campaign trigger rows.
	 *
	 * @param array $set_props Campaign properties.
	 * @return array<int>
	 */
	public static function collect_exclude_ids( array $set_props ): array {
		$exclude_ids = array();
		foreach ( (array) ( $set_props['campaign_trigger_exclude_items'] ?? array() ) as $trig ) {
			if ( ! empty( $trig['item_id'] ) ) {
				$exclude_ids[] = (int) $trig['item_id'];
			}
		}

		return array_values( array_unique( array_filter( $exclude_ids ) ) );
	}

	/**
	 * Map legacy campaign_trigger_type to v3 trigger_settings.trigger_type.
	 *
	 * @param string $legacy_trigger_type Legacy trigger type.
	 * @param array  $trigger_ids         Include trigger IDs.
	 * @return string
	 */
	public static function map_legacy_trigger_type( string $legacy_trigger_type, array $trigger_ids ): string {
		if ( 'all_products' === $legacy_trigger_type ) {
			return 'all_products';
		}

		if ( 'category' === $legacy_trigger_type ) {
			return 'product_categories';
		}

		if ( 'products' === $legacy_trigger_type ) {
			return ! empty( $trigger_ids ) ? 'specific_products' : 'all_products';
		}

		return 'all_products';
	}

	/**
	 * Build canonical trigger_settings for utility campaign types.
	 *
	 * @param array $set_props Campaign properties.
	 * @return array
	 */
	public static function hydrate_trigger_settings( array $set_props ): array {
		$trigger_ids = self::collect_trigger_ids( $set_props );
		$exclude_ids = self::collect_exclude_ids( $set_props );

		return array(
			'trigger_type'                => self::map_legacy_trigger_type(
				(string) ( $set_props['campaign_trigger_type'] ?? '' ),
				$trigger_ids
			),
			'trigger_ids'                 => $trigger_ids,
			'trigger_exclude_product_ids' => $exclude_ids,
		);
	}

	/**
	 * Map legacy flip/general message type tokens to v3 builder values.
	 *
	 * @param string $legacy_type Legacy token.
	 * @return string
	 */
	public static function map_flip_message_type( string $legacy_type ): string {
		$map = array(
			'stockNumber' => 'stock_number',
			'saleNumber'  => 'sales_number',
			'viewNumber'  => 'view_number',
			'userNumber'  => 'shopper_number',
		);

		return $map[ $legacy_type ] ?? sanitize_key( $legacy_type );
	}

	/**
	 * Whether legacy upsell rows still use grouped v2 shape.
	 *
	 * @param mixed $rows Upsell rows.
	 * @return bool
	 */
	public static function has_legacy_grouped_upsell_rows( $rows ): bool {
		if ( ! is_array( $rows ) ) {
			return false;
		}

		foreach ( $rows as $row ) {
			if ( is_array( $row ) && ! empty( $row['products'] ) && is_array( $row['products'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether canonical settings still need upsell hydration from legacy meta.
	 *
	 * @param array  $set_props    Campaign properties.
	 * @param array  $meta         Bulk meta array.
	 * @param string $products_key Legacy upsell products meta key.
	 * @param string $status_key   Legacy upsell status meta key.
	 * @return bool
	 */
	public static function needs_legacy_upsell_hydration( array $set_props, array $meta, string $products_key, string $status_key ): bool {
		$settings       = is_array( $set_props['campaign_settings'] ?? null ) ? $set_props['campaign_settings'] : array();
		$canonical_rows = (array) ( $settings['upsell_products'] ?? array() );
		$legacy_rows    = self::get_meta_single( $meta, $products_key, array() );

		if ( self::has_legacy_grouped_upsell_rows( $canonical_rows ) ) {
			return true;
		}

		if ( ! empty( $canonical_rows ) ) {
			return false;
		}

		if ( ! is_array( $legacy_rows ) || empty( $legacy_rows ) ) {
			return false;
		}

		if ( '' !== $status_key && isset( $meta[ $status_key ][0] ) && ! self::normalize_bool( self::get_meta_single( $meta, $status_key, 'no' ) ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Map legacy upsell discount tokens to storefront pricing types.
	 *
	 * @param string $legacy_type Legacy discount type.
	 * @param float  $value       Legacy discount value.
	 * @return array{discount_type:string,discount_value:float}
	 */
	public static function map_legacy_upsell_discount( string $legacy_type, float $value ): array {
		$fields = Campaign_Data_Helper::instance()->normalize_discount_fields( $legacy_type, $value );

		return array(
			'discount_type'  => $fields['type'],
			'discount_value' => $fields['value'],
		);
	}

	/**
	 * Expand a legacy product reference into purchasable product IDs.
	 *
	 * @param mixed $product_ref Legacy product reference.
	 * @return array<int>
	 */
	public static function expand_legacy_product_refs( $product_ref ): array {
		if ( ! is_array( $product_ref ) ) {
			$product_id = (int) $product_ref;
			return $product_id > 0 ? array( $product_id ) : array();
		}

		if ( ! empty( $product_ref['children'] ) && is_array( $product_ref['children'] ) ) {
			$product_ids = array();
			foreach ( $product_ref['children'] as $child ) {
				if ( ! is_array( $child ) ) {
					continue;
				}
				$child_id = (int) ( $child['item_id'] ?? $child['product_id'] ?? $child['id'] ?? 0 );
				if ( $child_id > 0 ) {
					$product_ids[] = $child_id;
				}
			}

			return array_values( array_unique( $product_ids ) );
		}

		$product_id = (int) ( $product_ref['item_id'] ?? $product_ref['product_id'] ?? $product_ref['id'] ?? 0 );
		if ( $product_id <= 0 ) {
			return array();
		}

		if ( function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product && $product->is_type( 'variable' ) ) {
				$children = $product->get_children();
				return ! empty( $children ) ? array( (int) $children[0] ) : array();
			}
		}

		return array( $product_id );
	}

	/**
	 * Normalize legacy grouped upsell rows into v3 flat product rows.
	 *
	 * @param mixed  $raw_rows    Legacy upsell rows.
	 * @param string $status_key  Optional meta key gating upsell enablement.
	 * @param array  $meta        Bulk meta array.
	 * @return array<int, array<string, mixed>>
	 */
	public static function hydrate_legacy_upsell_products( $raw_rows, string $status_key, array $meta ): array {
		if ( '' !== $status_key && isset( $meta[ $status_key ][0] ) && ! self::normalize_bool( self::get_meta_single( $meta, $status_key, 'no' ) ) ) {
			return array();
		}

		if ( ! is_array( $raw_rows ) ) {
			return array();
		}

		$rows = array();

		foreach ( $raw_rows as $group ) {
			if ( ! is_array( $group ) ) {
				$product_id = (int) $group;
				if ( $product_id > 0 ) {
					$rows[] = array(
						'product_id'     => $product_id,
						'discount_type'  => 'percentage',
						'discount_value' => 0,
					);
				}
				continue;
			}

			$discount_fields = self::map_legacy_upsell_discount(
				(string) ( $group['discount_type'] ?? $group['type'] ?? 'percentage' ),
				(float) ( $group['discount_value'] ?? $group['value'] ?? 0 )
			);
			$product_refs    = (array) ( $group['products'] ?? array() );

			if ( empty( $product_refs ) ) {
				foreach ( self::expand_legacy_product_refs( $group ) as $product_id ) {
					$rows[] = self::build_legacy_upsell_row(
						$product_id,
						$discount_fields,
						max( 1, (int) ( $group['quantity'] ?? 1 ) ),
						$group
					);
				}
				continue;
			}

			foreach ( $product_refs as $product_ref ) {
				foreach ( self::expand_legacy_product_refs( $product_ref ) as $product_id ) {
					$rows[] = self::build_legacy_upsell_row(
						$product_id,
						$discount_fields,
						max( 1, (int) ( $group['quantity'] ?? 1 ) ),
						is_array( $product_ref ) ? $product_ref : array()
					);
				}
			}
		}

		return $rows;
	}

	/**
	 * Build a flat legacy upsell row with optional display metadata.
	 *
	 * @param int                  $product_id       Resolved product or variation ID.
	 * @param array<string, mixed> $discount_fields  Discount mapping.
	 * @param int                  $quantity         Quantity.
	 * @param array<string, mixed> $source           Legacy source row.
	 * @return array<string, mixed>
	 */
	public static function build_legacy_product_row( int $product_id, int $quantity, array $source = array() ): array {
		$row = array(
			'product_id' => $product_id,
			'quantity'   => $quantity,
		);

		$legacy_name  = sanitize_text_field(
			(string) ( $source['item_name'] ?? $source['name'] ?? '' )
		);
		$legacy_thumb = esc_url_raw(
			(string) ( $source['thumbnail'] ?? $source['imgSrc'] ?? $source['image'] ?? '' )
		);

		if ( '' !== $legacy_name ) {
			$row['name'] = $legacy_name;
		}
		if ( '' !== $legacy_thumb ) {
			$row['thumbnail'] = $legacy_thumb;
			$row['imgSrc']    = $legacy_thumb;
		}

		if ( function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product && $product->is_type( 'variation' ) ) {
				$row['variation_id'] = $product_id;
				$row['product_id']   = (int) $product->get_parent_id();
			}
		}

		return $row;
	}

	/**
	 * Build a flat legacy upsell row with optional display metadata.
	 *
	 * @param int                  $product_id       Resolved product or variation ID.
	 * @param array<string, mixed> $discount_fields  Discount mapping.
	 * @param int                  $quantity         Quantity.
	 * @param array<string, mixed> $source           Legacy source row.
	 * @return array<string, mixed>
	 */
	private static function build_legacy_upsell_row( int $product_id, array $discount_fields, int $quantity, array $source ): array {
		return array_merge(
			self::build_legacy_product_row( $product_id, $quantity, $source ),
			array(
				'discount_type'  => $discount_fields['discount_type'],
				'discount_value' => $discount_fields['discount_value'],
			)
		);
	}

	/**
	 * Resolve legacy CTA link from meta or offer rows.
	 *
	 * @param array $meta   Bulk meta.
	 * @param array $offers Legacy offers.
	 * @return string
	 */
	public static function resolve_legacy_cta_link( array $meta, array $offers = array() ): string {
		$link = sanitize_text_field(
			(string) self::get_meta_single( $meta, 'spending_goal_on_cta_click', '' )
		);
		if ( '' !== $link ) {
			return $link;
		}

		foreach ( array_values( $offers ) as $offer ) {
			if ( ! is_array( $offer ) || empty( $offer['cta_link'] ) ) {
				continue;
			}

			$offer_link = sanitize_text_field( (string) $offer['cta_link'] );
			if ( '' !== $offer_link ) {
				return $offer_link;
			}
		}

		return '';
	}

	/**
	 * Merge legacy CTA settings into canonical campaign settings when missing.
	 *
	 * @param array $set_props Campaign properties.
	 * @param array $meta      Bulk meta.
	 * @param array $offers    Legacy offers.
	 * @return array
	 */
	public static function merge_legacy_cta_settings( array $set_props, array $meta, array $offers = array() ): array {
		if ( ! is_array( $set_props['campaign_settings'] ?? null ) ) {
			$set_props['campaign_settings'] = array();
		}

		$settings     = $set_props['campaign_settings'];
		$enabled_meta = self::get_meta_single( $meta, 'enable_cta_button', '' );

		if ( '' !== $enabled_meta && empty( $settings['is_cta_button_enabled'] ) ) {
			$settings['is_cta_button_enabled'] = self::normalize_bool( $enabled_meta );
		}

		if ( empty( $settings['cta_button_link'] ) ) {
			$link = self::resolve_legacy_cta_link( $meta, $offers );
			if ( '' !== $link ) {
				$settings['cta_button_link'] = $link;
			}
		}

		if ( empty( $settings['cta_button_text'] ) ) {
			$text = sanitize_text_field( (string) self::get_meta_single( $meta, 'cta_button_text', '' ) );
			if ( '' !== $text ) {
				$settings['cta_button_text'] = $text;
			}
		}

		$set_props['campaign_settings'] = $settings;

		if ( ! is_array( $set_props['text_settings'] ?? null ) ) {
			$set_props['text_settings'] = array();
		}

		if ( empty( $set_props['text_settings']['button_text'] ) ) {
			$button_text = (string) ( $settings['cta_button_text'] ?? '' );
			if ( '' === $button_text ) {
				$button_text = sanitize_text_field( (string) self::get_meta_single( $meta, 'cta_button_text', '' ) );
			}
			if ( '' !== $button_text ) {
				$set_props['text_settings']['button_text'] = $button_text;
			}
		}

		return $set_props;
	}

	/**
	 * Map legacy cart-basis tokens to v3 based_on values.
	 *
	 * @param string $legacy_basis Legacy basis token.
	 * @return string
	 */
	public static function map_legacy_cart_basis( string $legacy_basis ): string {
		$legacy_basis = sanitize_key( $legacy_basis );
		return in_array( $legacy_basis, array( 'cart_total', 'subtotal' ), true ) ? $legacy_basis : 'subtotal';
	}

	/**
	 * Load meta and offers once for a hydration pass.
	 *
	 * @param array $set_props Campaign properties.
	 * @return array{campaign_id:int,meta:array,offers:array,db:\Revenue\Includes\DB\Campaigns_DB|null}
	 */
	public static function load_hydration_meta( array $set_props ): array {
		$campaign_id = (int) ( $set_props['id'] ?? 0 );
		$meta        = array();
		$offers      = array();
		$db          = null;

		if ( $campaign_id > 0 ) {
			$db   = \Revenue\Includes\DB\Campaigns_DB::instance();
			$meta = $db->get_campaign_meta( $campaign_id );
			if ( ! is_array( $meta ) ) {
				$meta = array();
			}
			$offers = self::get_meta_single( $meta, 'offers', array() );
			if ( ! is_array( $offers ) ) {
				$offers = array();
			}
		}

		return array(
			'campaign_id' => $campaign_id,
			'meta'        => $meta,
			'offers'      => $offers,
			'db'          => $db,
		);
	}

	/**
	 * Merge legacy meta into canonical utility campaigns without full re-hydration.
	 * Only fills fields that are empty or missing in $set_props.
	 *
	 * @param array $set_props Campaign properties.
	 * @param array $meta      Bulk meta.
	 * @param array $offers    Legacy offers.
	 * @param array $options   Optional keys: upsell_products_key, upsell_status_key.
	 * @return array
	 */
	public static function apply_partial_utility_backfill( array $set_props, array $meta, array $offers = array(), array $options = array() ): array {
		$set_props = self::merge_legacy_cta_settings( $set_props, $meta, $offers );

		$upsell_products_key = (string) ( $options['upsell_products_key'] ?? '' );
		$upsell_status_key   = (string) ( $options['upsell_status_key'] ?? '' );

		if ( '' !== $upsell_products_key && self::needs_legacy_upsell_hydration( $set_props, $meta, $upsell_products_key, $upsell_status_key ) ) {
			$upsell = self::hydrate_legacy_upsell_products(
				self::get_meta_single( $meta, $upsell_products_key, array() ),
				$upsell_status_key,
				$meta
			);
			if ( ! empty( $upsell ) ) {
				if ( ! is_array( $set_props['campaign_settings'] ?? null ) ) {
					$set_props['campaign_settings'] = array();
				}
				$set_props['campaign_settings']['upsell_products'] = $upsell;
			}
		}

		$filtered = apply_filters( 'revenue_legacy_utility_backfill', $set_props, $meta, $options );

		return is_array( $filtered ) ? $filtered : $set_props;
	}
}
