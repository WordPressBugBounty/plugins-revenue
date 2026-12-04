<?php

/**
 * Shared campaign data normalization and response hydration helpers.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Campaigns;

defined( 'ABSPATH' ) || exit;

use Revenue\Includes\Extensions\Extensions;
use Revenue\Includes\Extensions\Trigger_Types;
use Revenue\Includes\Extensions\Extra_Product_Types\Extras;
use Revenue\Includes\Traits\SingletonTrait;

/**
 * Keeps common campaign data helpers out of individual campaign type classes.
 */
class Campaign_Data_Helper {

	use SingletonTrait;

	/**
	 * Normalize main product rows (those with discount_type / discount_value).
	 */
	public function normalize_product_rows( array $products, bool $expand_grouped_variations = false ): array {
		$rows  = array();
		$index = 0;
		foreach ( array_values( $products ) as $product ) {
			if ( ! is_array( $product ) ) {
				continue;
			}

			$product_rows = $expand_grouped_variations ? $this->expand_product_variations( $product ) : array( $product );
			foreach ( $product_rows as $expanded_product ) {
				$rows[] = $this->normalize_product_row( $expanded_product, $index, 'percentage' );
				++$index;
			}
		}
		return $rows;
	}

	/**
	 * Normalize extra product rows (free gifts, upsells, no main discount).
	 *
	 * @param string $default_type Fallback extra type when the row has none ('free_gift'|'upsell'|'none').
	 */
	public function normalize_extra_product_rows( array $products, string $default_type = '', bool $expand_grouped_variations = false ): array {
		$rows  = array();
		$index = 0;
		foreach ( array_values( $products ) as $product ) {
			if ( ! is_array( $product ) ) {
				continue;
			}

			$extra_type   = $this->resolve_extra_product_type(
				$product['type'] ?? '',
				array(),
				$default_type
			);
			$product_rows = $expand_grouped_variations ? $this->expand_product_variations( $product ) : array( $product );
			foreach ( $product_rows as $expanded_product ) {
				$row          = $this->normalize_product_row( $expanded_product, $index, 'no_discount' );
				$row['type']  = $extra_type;
				$row['notes'] = sanitize_text_field( $expanded_product['notes'] ?? $product['notes'] ?? '' );
				$rows[]       = $row;
				++$index;
			}
		}
		return $rows;
	}

	/**
	 * Build a product-identity allow-list from normalized campaign product rows.
	 *
	 * @param array $rows Product rows with product_id, variation_id, quantity.
	 * @return array<string,int> "{product_id}:{variation_id}" => max quantity (variation 0 = any).
	 */
	public function allowlist_from_rows( array $rows ): array {
		$allowlist = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$product_id = absint( $row['product_id'] ?? 0 );
			if ( $product_id <= 0 ) {
				continue;
			}

			$variation_id = absint( $row['variation_id'] ?? 0 );
			$quantity     = max( 1, (int) ( $row['quantity'] ?? 1 ) );
			$key          = $product_id . ':' . $variation_id;

			$allowlist[ $key ] = max( $allowlist[ $key ] ?? 0, $quantity );
		}

		return $allowlist;
	}

	/**
	 * Expand an editor-grouped variable product into canonical child rows.
	 *
	 * @param array $product Product row, optionally containing nested variations.
	 * @return array<int, array<string, mixed>>
	 */
	private function expand_product_variations( array $product ): array {
		$variations = array_values(
			array_filter(
				(array) ( $product['variations'] ?? array() ),
				'is_array'
			)
		);

		if ( empty( $variations ) && empty( $product['variation_id'] ) ) {
			foreach ( (array) ( $product['allowed_variation_ids'] ?? array() ) as $variation_id ) {
				$variation_id = absint( $variation_id );
				if ( $variation_id > 0 ) {
					$variations[] = array(
						'id'           => $variation_id,
						'variation_id' => $variation_id,
					);
				}
			}
		}

		if ( empty( $variations ) ) {
			return array( $product );
		}

		$parent_product_id = absint( $product['product_id'] ?? $product['id'] ?? 0 );
		$expanded          = array();

		foreach ( $variations as $variation ) {
			$variation_id = absint( $variation['variation_id'] ?? $variation['id'] ?? 0 );
			if ( $variation_id <= 0 ) {
				continue;
			}

			$row = array_merge( $product, $variation );
			unset( $row['variations'], $row['allowed_variation_ids'] );

			$row['product_id']     = $parent_product_id ?: absint( $variation['parent_id'] ?? $variation['parent_product_id'] ?? 0 );
			$row['variation_id']   = $variation_id;
			$row['name']           = $product['name'] ?? $variation['name'] ?? '';
			$row['is_name_custom'] = ! empty( $product['is_name_custom'] ) || ! empty( $variation['is_name_custom'] );
			$expanded[]            = $row;
		}

		return ! empty( $expanded ) ? $expanded : array( $product );
	}

	/**
	 * Normalize a product row shared by main and extra product lists.
	 *
	 * @param array  $product Product row.
	 * @param int    $index Row index.
	 * @param string $default_discount_type Default discount type.
	 * @return array
	 */
	private function normalize_product_row( array $product, int $index, string $default_discount_type ): array {
		$identity = $this->normalize_product_identity( $product );
		$discount = $this->normalize_discount_fields(
			(string) ( $product['discount_type'] ?? $product['type'] ?? $default_discount_type ),
			$product['discount_value'] ?? $product['value'] ?? 0
		);

		return array(
			'product_id'     => $identity['product_id'],
			'variation_id'   => $identity['variation_id'],
			'quantity'       => max( 1, (int) ( $product['quantity'] ?? 1 ) ),
			'name'           => sanitize_text_field( $product['name'] ?? $product['item_name'] ?? '' ),
			'is_name_custom' => ! empty( $product['is_name_custom'] ),
			'sort_order'     => (int) ( $product['sort_order'] ?? $index ),
			'discount_type'  => $discount['type'],
			'discount_value' => $discount['value'],
		);
	}

	/**
	 * Single PHP entry point for legacy discount type/value normalization.
	 *
	 * @param string $type Raw discount type.
	 * @return string
	 */
	public function normalize_discount_type( string $type ): string {
		$raw = rtrim( sanitize_key( str_replace( ' ', '_', trim( $type ) ) ), '_' );

		$aliases = \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::get_aliases();

		if ( isset( $aliases[ $raw ] ) ) {
			return $aliases[ $raw ];
		}

		return isset( \Revenue\Includes\Extensions\Pricing\Campaign_Pricing_Entry::get_discount_types()[ $raw ] ) ? $raw : 'percentage';
	}

	/**
	 * Normalize legacy discount type/value pair for builder and API consumers.
	 *
	 * @param string       $type  Raw discount type.
	 * @param float|string $value Raw discount value.
	 * @return array{type:string,value:float}
	 */
	public function normalize_discount_fields( string $type, $value ): array {
		$raw_type         = rtrim( sanitize_key( str_replace( ' ', '_', trim( $type ) ) ), '_' );
		$normalized_type  = $this->normalize_discount_type( $raw_type );
		$normalized_value = (float) $value;

		if ( 'free' === $normalized_type ) {
			$normalized_value = 0;
		}

		return array(
			'type'  => $normalized_type,
			'value' => $normalized_value,
		);
	}

	/**
	 * Normalize product/variation identity.
	 *
	 * @param array $product Product row.
	 * @return array
	 */
	public function normalize_product_identity( array $product ): array {
		$product_id   = absint( $product['product_id'] ?? $product['id'] ?? 0 );
		$variation_id = absint( $product['variation_id'] ?? 0 );

		if ( $product_id && ! $variation_id ) {
			$product_object = wc_get_product( $product_id );
			if ( $product_object && $product_object->is_type( 'variation' ) ) {
				$variation_id = $product_id;
				$product_id   = $product_object->get_parent_id();
			}
		}

		if ( $variation_id && ! $product_id ) {
			$variation = wc_get_product( $variation_id );
			if ( $variation && $variation->is_type( 'variation' ) ) {
				$product_id = $variation->get_parent_id();
			}
		}

		return array(
			'product_id'   => absint( $product_id ),
			'variation_id' => absint( $variation_id ),
		);
	}

	/**
	 * Normalize bundle extra product type.
	 *
	 * @param mixed $type Raw type.
	 * @return string
	 */
	public function normalize_extra_product_type( $type ): string {
		$type = sanitize_key( (string) $type );
		if ( 'gift' === $type ) {
			$type = 'free_gift';
		}
		return in_array( $type, array( 'none', 'free_gift', 'upsell' ), true ) ? $type : '';
	}

	/**
	 * Resolve an extra-product type from its container, rows, and fallback.
	 *
	 * Explicit `none` wins; a missing container type may inherit a per-row type (legacy payloads).
	 *
	 * @param mixed  $container_type Tier/global extra type.
	 * @param array  $products       Extra product rows.
	 * @param string $default_type   Final fallback type.
	 * @return string
	 */
	public function resolve_extra_product_type( $container_type, array $products = array(), string $default_type = 'none' ): string {
		$resolved = $this->normalize_extra_product_type( $container_type );
		if ( '' !== $resolved ) {
			return $resolved;
		}

		foreach ( $products as $product ) {
			if ( ! is_array( $product ) ) {
				continue;
			}
			$resolved = $this->normalize_extra_product_type(
				$product['extra_products_type'] ?? $product['type'] ?? ''
			);
			if ( Extras::is_extra( $resolved ) ) {
				return $resolved;
			}
		}

		$resolved = $this->normalize_extra_product_type( $default_type );
		return $resolved ?: 'none';
	}

	/**
	 * Hydrate product rows with live WooCommerce display data.
	 *
	 * @param array  $rows Product rows.
	 * @param bool   $with_discount Whether discount fields should be included.
	 * @param string $default_extra_type Default extra product type.
	 * @return array
	 */
	public function hydrate_product_rows( array $rows, bool $with_discount = true, string $default_extra_type = '' ): array {
		$hydrated = array();

		foreach ( array_values( $rows ) as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$product_id   = absint( $row['product_id'] ?? $row['item_id'] ?? $row['id'] ?? 0 );
			$variation_id = absint( $row['variation_id'] ?? 0 );
			if ( ! $product_id && ! $variation_id ) {
				continue;
			}

			$lookup_id = $variation_id ?: $product_id;
			$product   = wc_get_product( $lookup_id );
			if ( ! $product && $product_id ) {
				$product = wc_get_product( $product_id );
			}

			$item_name    = $product ? wp_strip_all_tags( $product->get_name() ) : '';
			$custom_name  = sanitize_text_field( $row['name'] ?? '' );
			$legacy_thumb = esc_url_raw( (string) ( $row['thumbnail'] ?? $row['imgSrc'] ?? '' ) );
			$thumbnail    = $product
				? $this->get_product_thumbnail_url( $product )
				: ( $legacy_thumb ?: wc_placeholder_img_src() );
			$live_fields  = $product ? $this->get_live_product_response_fields( $product, $thumbnail ) : array();

			$item = array(
				'id'             => $variation_id ?: $product_id,
				'product_id'     => $product_id ?: ( $product && $product->is_type( 'variation' ) ? $product->get_parent_id() : 0 ),
				'variation_id'   => $variation_id,
				'quantity'       => max( 1, absint( $row['quantity'] ?? 1 ) ),
				// Only a builder rename outranks the live name; the saved name is a fallback for a product that no longer loads.
				'name'           => (string) apply_filters( 'revenue_campaign_product_title', $item_name ?: $custom_name, array( 'product' => $product, 'row' => $row, 'context' => 'campaign_response' ) ),
				'is_name_custom' => ! empty( $row['is_name_custom'] ),
				'imgSrc'         => $live_fields['imgSrc'] ?? $thumbnail,
				'thumbnail'      => $live_fields['thumbnail'] ?? $thumbnail,
				'regular_price'  => $live_fields['regular_price'] ?? '',
				'url'            => $product ? get_permalink( $product->get_id() ) : '',
				'sort_order'     => (int) ( $row['sort_order'] ?? $index ),
			);

			if ( $product && $product->is_type( 'variation' ) ) {
				$item['attributes'] = $this->build_variation_attribute_pairs( $product );
			}
			$item = array_merge( $item, $live_fields );

			$variation_rows = array_values(
				array_filter(
					(array) ( $row['variations'] ?? array() ),
					'is_array'
				)
			);

			if ( ! empty( $variation_rows ) ) {
				$item['variations'] = $this->hydrate_product_rows( $variation_rows, $with_discount, $default_extra_type );
			}

			$allowed_variation_ids = array_values(
				array_unique(
					array_filter(
						array_map(
							'absint',
							(array) ( $row['allowed_variation_ids'] ?? array() )
						)
					)
				)
			);

			if ( empty( $allowed_variation_ids ) && ! empty( $item['variations'] ) ) {
				$allowed_variation_ids = array_values(
					array_filter(
						array_map(
							static function ( $variation ) {
								return absint( $variation['variation_id'] ?? $variation['id'] ?? 0 );
							},
							$item['variations']
						)
					)
				);
			}

			if ( ! empty( $allowed_variation_ids ) ) {
				$item['allowed_variation_ids'] = $allowed_variation_ids;
			}

			if ( $with_discount ) {
				$item['discount_type']  = sanitize_key( (string) ( $row['discount_type'] ?? 'percentage' ) );
				$item['discount_value'] = (float) ( $row['discount_value'] ?? 0 );
			} else {
				$extra_product_type = $this->normalize_extra_product_type( $row['type'] ?? $default_extra_type );
				if ( $extra_product_type || '' !== $default_extra_type ) {
					$item['type'] = $extra_product_type;
				}
				$item['notes']          = sanitize_text_field( $row['notes'] ?? '' );
				$item['discount_type']  = sanitize_key( (string) ( $row['discount_type'] ?? 'no_discount' ) );
				$item['discount_value'] = (float) ( $row['discount_value'] ?? 0 );
			}

			$hydrated[] = $item;
		}

		return $hydrated;
	}

	/**
	 * Hydrate display selector items for a trigger settings group.
	 *
	 * @param array $trigger_settings Trigger settings.
	 * @param array $product_trigger_types Trigger types that use selected products.
	 * @param array $category_trigger_types Trigger types that use selected categories.
	 * @return array
	 */
	public function hydrate_display_in_items( array $trigger_settings, array $product_trigger_types = array(), array $category_trigger_types = array() ): array {
		$trigger_type      = sanitize_key( (string) ( $trigger_settings['trigger_type'] ?? 'only_campaign_products' ) );
		$entry             = Extensions::registry( 'trigger_types' )->get( $trigger_type );
		$default_selection = $entry ? $entry->default_selection() : '';
		$uses_products     = $product_trigger_types ? in_array( $trigger_type, $product_trigger_types, true ) : 'products' === $default_selection;
		$uses_categories   = $category_trigger_types ? in_array( $trigger_type, $category_trigger_types, true ) : 'categories' === $default_selection;
		$selected_ids      = $this->sanitize_and_extract_ids( $trigger_settings['trigger_ids'] ?? array() );
		$exclude_ids       = $this->sanitize_and_extract_ids( $trigger_settings['trigger_exclude_product_ids'] ?? array() );

		return array(
			'products'          => $uses_products
				? $this->hydrate_display_products( $selected_ids )
				: array(),
			'categories'        => $uses_categories
				? $this->hydrate_display_categories( $selected_ids )
				: array(),
			'excluded_products' => $this->hydrate_display_products( $exclude_ids ),
			'excluded_pages'    => $this->hydrate_display_pages( $this->sanitize_and_extract_ids( $trigger_settings['trigger_exclude_page_ids'] ?? array() ) ),
		);
	}

	/**
	 * Hydrate WordPress Page/Post IDs for selector/display response.
	 *
	 * @param array $page_ids Page IDs.
	 * @return array
	 */
	public function hydrate_display_pages( array $page_ids ): array {
		$items = array();

		foreach ( array_values( array_unique( array_filter( $page_ids ) ) ) as $page_id ) {
			$post = get_post( $page_id );
			if ( ! $post ) {
				$items[] = array(
					'id'   => (int) $page_id,
					'name' => sprintf( 'Page #%d', (int) $page_id ),
				);
				continue;
			}

			$items[] = array(
				'id'   => (int) $page_id,
				'name' => wp_strip_all_tags( $post->post_title ),
				'url'  => get_permalink( $page_id ),
			);
		}

		return $items;
	}

	/**
	 * Hydrate product IDs for selector/display response.
	 *
	 * @param array $product_ids Product IDs.
	 * @return array
	 */
	public function hydrate_display_products( array $product_ids ): array {
		$items = array();

		foreach ( array_values( array_unique( array_filter( $product_ids ) ) ) as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				$items[] = array(
					'id'   => (int) $product_id,
					'name' => sprintf( 'Product #%d', (int) $product_id ),
				);
				continue;
			}

			$parent_id   = $product->is_type( 'variation' ) ? $product->get_parent_id() : 0;
			$thumbnail   = $this->get_product_thumbnail_url( $product );
			$live_fields = $this->get_live_product_response_fields( $product, $thumbnail );
			$item        = array_merge(
				array(
					'id'            => (int) $product_id,
					'product_id'    => $parent_id ? (int) $parent_id : (int) $product->get_id(),
					'variation_id'  => $parent_id ? (int) $product->get_id() : 0,
					'name'          => wp_strip_all_tags( $product->get_name() ),
					'imgSrc'        => $live_fields['imgSrc'] ?? $thumbnail,
					'thumbnail'     => $live_fields['thumbnail'] ?? $thumbnail,
					'regular_price' => $live_fields['regular_price'] ?? '',
					'url'           => get_permalink( $product->get_id() ),
					'type'          => $product->get_type(),
				),
				$live_fields
			);

			if ( $product->is_type( 'variation' ) ) {
				$item['attributes'] = $this->build_variation_attribute_pairs( $product );
			}

			$items[] = $item;
		}

		return $items;
	}

	/**
	 * Hydrate product category IDs for selector/display response.
	 *
	 * @param array $term_ids Term IDs.
	 * @return array
	 */
	public function hydrate_display_categories( array $term_ids ): array {
		$items = array();

		foreach ( array_values( array_unique( array_filter( $term_ids ) ) ) as $term_id ) {
			$term = get_term( $term_id, 'product_cat' );
			if ( ! $term || is_wp_error( $term ) ) {
				$items[] = array(
					'id'   => (int) $term_id,
					'name' => sprintf( 'Category #%d', (int) $term_id ),
				);
				continue;
			}

			$thumbnail_id = get_term_meta( $term->term_id, 'thumbnail_id', true );
			$thumbnail    = $thumbnail_id ? wp_get_attachment_url( $thumbnail_id ) : '';
			$url          = get_term_link( $term );
			$items[]      = array(
				'id'        => (int) $term->term_id,
				'name'      => $term->name,
				'slug'      => $term->slug,
				'imgSrc'    => $thumbnail ?: null,
				'thumbnail' => $thumbnail ?: null,
				'url'       => is_wp_error( $url ) ? '' : $url,
			);
		}

		return $items;
	}

	/**
	 * Flatten product rows into comparable parent/variation IDs.
	 *
	 * @param array $rows Product rows or scalar IDs.
	 * @return int[]
	 */
	public function flatten_product_row_ids( array $rows ): array {
		$product_ids = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				$product_id = absint( $row );
				if ( $product_id > 0 ) {
					$product_ids[] = $product_id;
				}
				continue;
			}

			$product_id   = absint( $row['product_id'] ?? $row['item_id'] ?? $row['id'] ?? 0 );
			$variation_id = absint( $row['variation_id'] ?? 0 );

			if ( $product_id > 0 ) {
				$product_ids[] = $product_id;
			}
			if ( $variation_id > 0 ) {
				$product_ids[] = $variation_id;
			}
		}

		return array_values( array_unique( array_filter( $product_ids ) ) );
	}

	/**
	 * Resolve campaign-owned product rows for display trigger matching.
	 *
	 * @param array $campaign Campaign payload.
	 * @return array<int, array<string, mixed>>
	 */
	private function resolve_owned_display_product_rows( array $campaign ): array {
		$campaign_type = sanitize_key( (string) ( $campaign['campaign_type'] ?? '' ) );
		$handler       = Campaign_Handler_Manager::resolve_handler( $campaign_type );
		if ( ! $handler || ! method_exists( $handler, 'get_owned_display_product_rows' ) ) {
			return array();
		}

		$rows = $handler->get_owned_display_product_rows( $campaign );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Resolve campaign-owned product IDs for display trigger matching.
	 *
	 * @param array $campaign Campaign payload.
	 * @return int[]
	 */
	private function resolve_owned_display_product_ids( array $campaign ): array {
		return $this->flatten_product_row_ids( $this->resolve_owned_display_product_rows( $campaign ) );
	}

	/**
	 * Register the built-in trigger types, skipping ids already registered.
	 *
	 * @return void
	 */
	public static function register_builtin_trigger_types(): void {
		$registry = Extensions::registry( 'trigger_types' );

		$entries = array(
			new Trigger_Types\Only_Campaign_Products_Trigger(),
			new Trigger_Types\Specific_Products_Trigger(),
			new Trigger_Types\Specific_Products_Trigger( 'products' ),
			new Trigger_Types\Campaign_Plus_Specific_Products_Trigger(),
		);

		foreach ( $entries as $entry ) {
			if ( ! $registry->has( $entry->id() ) ) {
				$registry->register( $entry->id(), $entry );
			}
		}
	}

	/**
	 * Whether a campaign's display trigger matches the current frontend context.
	 *
	 * @param array $campaign Campaign payload.
	 * @param array $context  Runtime context.
	 * @return bool
	 */
	public function campaign_matches_display_trigger_context( array $campaign, array $context ): bool {
		$definition = Campaign_Module_Map::get( sanitize_key( (string) ( $campaign['campaign_type'] ?? '' ) ) );
		if ( $definition && ! array_key_exists( 'trigger_types', $definition ) ) {
			// Product-backed campaigns own their page identity and verify it in their handler.
			return true;
		}

		$trigger_settings = $this->get_trigger_settings( $campaign );
		if ( empty( $trigger_settings ) ) {
			$saved_type = sanitize_key( (string) ( $campaign['campaign_trigger_type'] ?? '' ) );
			return '' === $saved_type || Extensions::registry( 'trigger_types' )->has( $saved_type );
		}

		$trigger_type         = $this->get_trigger_type( $campaign, $trigger_settings );
		$selected_ids         = $this->normalize_trigger_ids( $trigger_settings );
		$product_context_ids  = $this->normalize_context_ids( $context, 'product_ids' );
		$category_context_ids = $this->normalize_context_ids( $context, 'category_ids' );
		$owned_product_ids    = $this->resolve_owned_display_product_ids( $campaign );

		$entry = Extensions::registry( 'trigger_types' )->get( $trigger_type );
		if ( ! $entry ) {
			// An unavailable extension must never broaden a saved campaign's targeting.
			return false;
		}

		return $entry->matches( $product_context_ids, $category_context_ids, $selected_ids, $owned_product_ids );
	}

	/**
	 * Whether owned products should be written into trigger rows for a trigger type.
	 *
	 * @param string $trigger_type  Canonical trigger type.
	 * @param int[]  $selected_ids  Selected trigger IDs.
	 * @param string $campaign_type Campaign type.
	 * @return bool
	 */
	private function should_include_owned_products_in_trigger_rows( string $trigger_type, array $selected_ids, string $campaign_type = '' ): bool {
		$entry = Extensions::registry( 'trigger_types' )->get( sanitize_key( $trigger_type ) );

		return $entry ? $entry->includes_owned_products( $selected_ids, $campaign_type ) : false;
	}

	/**
	 * Extract trigger settings from a campaign payload.
	 *
	 * @param array $campaign Campaign payload.
	 * @return array
	 */
	private function get_trigger_settings( array $campaign ): array {
		return isset( $campaign['campaign_settings']['trigger_settings'] ) && is_array( $campaign['campaign_settings']['trigger_settings'] )
			? $campaign['campaign_settings']['trigger_settings']
			: array();
	}

	/**
	 * Resolve the canonical trigger type for a campaign.
	 *
	 * @param array $campaign         Campaign payload.
	 * @param array $trigger_settings Trigger settings.
	 * @return string
	 */
	private function get_trigger_type( array $campaign, array $trigger_settings ): string {
		return sanitize_key(
			(string) ( $trigger_settings['trigger_type'] ?? ( $campaign['campaign_trigger_type'] ?? 'all_products' ) )
		);
	}

	/**
	 * Normalize trigger IDs from settings.
	 *
	 * @param array $trigger_settings Trigger settings.
	 * @return int[]
	 */
	private function normalize_trigger_ids( array $trigger_settings ): array {
		return $this->sanitize_and_extract_ids( $trigger_settings['trigger_ids'] ?? array() );
	}

	/**
	 * Normalize context IDs for matching.
	 *
	 * @param array  $context Context payload.
	 * @param string $key     Context key.
	 * @return int[]
	 */
	private function normalize_context_ids( array $context, string $key ): array {
		return $this->sanitize_and_extract_ids( $context[ $key ] ?? array() );
	}

	/**
	 * Build display trigger rows from campaign settings and owned products.
	 *
	 * @param array $args Campaign args.
	 * @return array
	 */
	public function build_campaign_trigger_items( array $args ): array {
		$settings         = $args['campaign_settings'] ?? array();
		$trigger_settings = $settings['trigger_settings'] ?? array();
		$trigger          = sanitize_key( (string) ( $trigger_settings['trigger_type'] ?? 'only_campaign_products' ) );
		$selected_ids     = $this->sanitize_and_extract_ids( $trigger_settings['trigger_ids'] ?? array() );
		$items            = array();
		$campaign_type    = sanitize_key( (string) ( $args['campaign_type'] ?? '' ) );
		$include_owned    = $this->should_include_owned_products_in_trigger_rows( $trigger, $selected_ids, $campaign_type );

		$handler    = Campaign_Handler_Manager::resolve_handler( $campaign_type );
		$owned_role = 'campaign_product';
		if ( $handler && method_exists( $handler, 'get_owned_trigger_item_role' ) ) {
			$owned_role = sanitize_key( (string) $handler->get_owned_trigger_item_role() );
		}

		if ( $include_owned ) {
			foreach ( $this->resolve_owned_display_product_rows( $args ) as $product ) {
				if ( ! is_array( $product ) ) {
					$product_id = absint( $product );
					if ( ! $product_id ) {
						continue;
					}

					$items[] = array(
						'item_id'   => $product_id,
						'item_type' => 'products',
						'role'      => $owned_role,
					);
					continue;
				}

				$product_id   = absint( $product['product_id'] ?? 0 );
				$variation_id = absint( $product['variation_id'] ?? 0 );
				if ( ! $product_id && ! $variation_id ) {
					continue;
				}

				$item = array(
					'item_id'   => $variation_id > 0 ? $variation_id : $product_id,
					'item_type' => 'products',
					'role'      => $owned_role,
				);

				if ( isset( $product['quantity'] ) ) {
					$item['quantity'] = $product['quantity'];
				}
				if ( isset( $product['discount_type'] ) ) {
					$item['discount_type'] = $product['discount_type'];
				}
				if ( isset( $product['discount_value'] ) ) {
					$item['discount_value'] = $product['discount_value'];
				}

				$items[] = $item;
			}
		}

		$entry     = Extensions::registry( 'trigger_types' )->get(
			'products' === $trigger ? 'specific_products' : $trigger
		);
		$item_type = $entry ? $entry->row_item_type() : '';

		if ( in_array( $item_type, array( 'products', 'category' ), true ) ) {
			foreach ( $selected_ids as $id ) {
				$items[] = array(
					'item_id'   => $id,
					'item_type' => $item_type,
					'role'      => 'category' === $item_type ? 'display_category' : 'display_product',
				);
			}
		}

		return $items;
	}

	/**
	 * Get product thumbnail URL with placeholder fallback.
	 *
	 * @param \WC_Product|false $product Product object.
	 * @return string
	 */
	public function get_product_thumbnail_url( $product ): string {
		$image_id = $product ? $product->get_image_id() : 0;
		if ( ! $image_id && $product && $product->is_type( 'variation' ) ) {
			$parent   = wc_get_product( $product->get_parent_id() );
			$image_id = $parent ? $parent->get_image_id() : 0;
		}

		return $image_id ? ( wp_get_attachment_url( $image_id ) ?: wc_placeholder_img_src() ) : wc_placeholder_img_src();
	}

	/**
	 * Build live product response fields.
	 *
	 * @param \WC_Product $product Product object.
	 * @param string      $thumbnail Thumbnail URL.
	 * @return array
	 */
	public function get_live_product_response_fields( $product, string $thumbnail ): array {
		$image_id  = $product ? $product->get_image_id() : 0;
		$image     = $image_id ? wp_get_attachment_image_src( $image_id, 'full' ) : false;
		$image_obj = $image
			? array(
				'id'  => $image_id,
				'src' => $image[0],
			)
			: null;

		return array(
			'price'              => (string) $product->get_price(),
			'regular_price'      => (string) $product->get_regular_price(),
			'sale_price'         => (string) $product->get_sale_price(),
			'price_html'         => (string) $product->get_price_html(),
			'stock_status'       => (string) $product->get_stock_status(),
			'stock_quantity'     => $product->get_stock_quantity(),
			'catalog_visibility' => (string) $product->get_catalog_visibility(),
			'type'               => (string) $product->get_type(),
			'slug'               => (string) $product->get_slug(),
			'image'              => $image_obj,
			'images'             => $image_obj ? array( $image_obj ) : array(),
			'imgSrc'             => $thumbnail,
			'thumbnail'          => $thumbnail,
		);
	}

	/**
	 * Build normalized variation attribute pairs for response payloads.
	 *
	 * @param \WC_Product $variation Variation product.
	 * @return array
	 */
	private function build_variation_attribute_pairs( \WC_Product $variation ): array {
		$attributes = array();
		$parent     = wc_get_product( $variation->get_parent_id() );

		foreach ( (array) $variation->get_variation_attributes() as $raw_name => $raw_option ) {
			$taxonomy = str_replace( 'attribute_', '', (string) $raw_name );
			if ( '' === $taxonomy ) {
				continue;
			}

			$label        = wc_attribute_label( $taxonomy, $parent );
			$option_label = (string) $raw_option;
			$is_taxonomy  = taxonomy_exists( $taxonomy );
			$slug         = $is_taxonomy ? sanitize_title( $option_label ) : trim( wc_clean( wp_unslash( $option_label ) ) );

			if ( '' === $slug ) {
				$attributes[] = array(
					'name'   => $label,
					'slug'   => $taxonomy,
					'option' => '',
				);
				continue;
			}

			if ( $is_taxonomy ) {
				$term = get_term_by( 'slug', $slug, $taxonomy );
				if ( $term && ! is_wp_error( $term ) ) {
					$option_label = $term->name;
				}
			}

			$attributes[] = array(
				'name'         => $label,
				'slug'         => $taxonomy,
				'option'       => $slug,
				'option_label' => $option_label,
			);
		}

		return $attributes;
	}

	/**
	 * Normalize base trigger settings keys and cast values to clean types.
	 *
	 * @param array $trigger_settings Trigger settings payload.
	 * @return array
	 */
	public function normalize_base_trigger_settings( array $trigger_settings ): array {
		$trigger_settings['trigger_type'] = sanitize_key( (string) ( $trigger_settings['trigger_type'] ?? '' ) );

		$raw_ids                         = ! empty( $trigger_settings['trigger_ids'] ) ? $trigger_settings['trigger_ids'] : ( $trigger_settings['trigger_products_id'] ?? array() );
		$trigger_settings['trigger_ids'] = $this->sanitize_and_extract_ids( $raw_ids );

		$raw_excludes                                    = ! empty( $trigger_settings['trigger_exclude_product_ids'] ) ? $trigger_settings['trigger_exclude_product_ids'] : ( $trigger_settings['trigger_exclude_products_id'] ?? array() );
		$trigger_settings['trigger_exclude_product_ids'] = $this->sanitize_and_extract_ids( $raw_excludes );

		$trigger_settings['trigger_exclude_page_ids'] = $this->sanitize_and_extract_ids( $trigger_settings['trigger_exclude_page_ids'] ?? array() );

		return $trigger_settings;
	}

	/**
	 * Build trigger items (display targets) formatted for database rows.
	 *
	 * @param array $trigger_settings Normalized trigger settings.
	 * @return array
	 */
	public function build_db_trigger_rows( array $trigger_settings ): array {
		$items = array();
		$type  = sanitize_key( (string) ( $trigger_settings['trigger_type'] ?? 'all_products' ) );
		$ids   = $this->sanitize_and_extract_ids( $trigger_settings['trigger_ids'] ?? array() );

		$entry     = Extensions::registry( 'trigger_types' )->get( $type );
		$item_type = $entry ? $entry->row_item_type() : '';
		if ( '' === $item_type ) {
			return $items;
		}
		foreach ( $ids as $id ) {
			$items[] = array(
				'item_id'   => $id,
				'item_type' => $item_type,
				'role'      => 'display_target',
			);
		}

		return $items;
	}

	/**
	 * Build excluded trigger items formatted for database rows.
	 *
	 * @param array $trigger_settings Trigger settings.
	 * @return array
	 */
	public function build_db_exclude_rows( array $trigger_settings ): array {
		$items = array();
		foreach ( $this->sanitize_and_extract_ids( $trigger_settings['trigger_exclude_product_ids'] ?? array() ) as $product_id ) {
			$items[] = array( 'item_id' => $product_id );
		}

		return $items;
	}

	/**
	 * Extract and sanitize list of integer IDs from various input structures.
	 *
	 * @param mixed $rows Product rows or ID array.
	 * @return array
	 */
	public function sanitize_and_extract_ids( $rows ): array {
		$ids = array();
		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) ) {
				$raw_id = $row['id'] ?? $row['item_id'] ?? $row['variation_id'] ?? $row['product_id'] ?? 0;
				if ( is_string( $raw_id ) && 0 === strpos( $raw_id, 'parent_' ) ) {
					$raw_id = substr( $raw_id, 7 );
				}
				$ids[] = absint( $raw_id );
			} else {
				$raw_id = $row;
				if ( is_string( $raw_id ) && 0 === strpos( $raw_id, 'parent_' ) ) {
					$raw_id = substr( $raw_id, 7 );
				}
				$ids[] = absint( $raw_id );
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Normalize trigger settings with default fallbacks.
	 *
	 * @param array  $trigger_settings Trigger settings payload.
	 * @param array  $defaults Default trigger settings.
	 * @param string $fallback Fallback trigger type.
	 * @return array
	 */
	public function normalize_trigger_settings( array $trigger_settings, array $defaults = array(), string $fallback = '' ): array {
		$trigger_settings = wp_parse_args( $trigger_settings, $defaults );
		$trigger_settings = $this->normalize_base_trigger_settings( $trigger_settings );

		$fallback = $fallback ? sanitize_key( $fallback ) : sanitize_key( (string) ( $defaults['trigger_type'] ?? '' ) );
		$type     = sanitize_key( (string) ( $trigger_settings['trigger_type'] ?? '' ) );

		if ( '' === $type ) {
			$type = $fallback;
		}

		$trigger_settings['trigger_type'] = $type;

		return $trigger_settings;
	}

	/**
	 * Standardize the complete trigger settings block, extracting exclusion IDs.
	 *
	 * @param array  $args          The arguments array.
	 * @param array  $defaults      The defaults configuration array.
	 * @param string $fallback      Fallback trigger type.
	 * @return array
	 */
	public function standardize_trigger_settings( array $args, array $defaults = array(), string $fallback = '' ): array {
		$trigger_settings = isset( $args['campaign_settings']['trigger_settings'] ) && is_array( $args['campaign_settings']['trigger_settings'] )
			? $args['campaign_settings']['trigger_settings']
			: array();

		if ( empty( $trigger_settings ) && ! empty( $args['campaign_trigger_items'] ) && is_array( $args['campaign_trigger_items'] ) ) {
			$first_item = reset( $args['campaign_trigger_items'] );
			$item_type  = $first_item['item_type'] ?? '';

			if ( 'category' === $item_type ) {
				$trigger_settings['trigger_type'] = 'product_categories';
			} elseif ( 'products' === $item_type || 'product' === $item_type || 'variation' === $item_type ) {
				$trigger_settings['trigger_type'] = 'specific_products';
			}

			$ids = array();
			foreach ( $args['campaign_trigger_items'] as $item ) {
				if ( isset( $item['item_id'] ) ) {
					$ids[] = (int) $item['item_id'];
				}
			}
			$trigger_settings['trigger_ids'] = $ids;
		}

		if (
			! array_key_exists( 'trigger_exclude_product_ids', $trigger_settings )
			&& ! empty( $args['campaign_trigger_exclude_items'] )
			&& is_array( $args['campaign_trigger_exclude_items'] )
		) {
			$ex_ids = array();
			foreach ( $args['campaign_trigger_exclude_items'] as $item ) {
				if ( isset( $item['item_id'] ) ) {
					$ex_ids[] = (int) $item['item_id'];
				}
			}
			$trigger_settings['trigger_exclude_product_ids'] = $ex_ids;
		}

		$trigger_settings = $this->normalize_trigger_settings(
			$trigger_settings,
			$defaults['campaign_settings']['trigger_settings'] ?? array(),
			$fallback
		);

		$exclude_key                                     = isset( $args['id'] )
			? sprintf( '%d_%s_exclude_products', (int) $args['id'], $trigger_settings['trigger_type'] )
			: '';
		$exclude_raw                                     = $exclude_key && isset( $args[ $exclude_key ] )
			? $args[ $exclude_key ]
			: ( $trigger_settings['trigger_exclude_product_ids'] ?? array() );
		$trigger_settings['trigger_exclude_product_ids'] = $this->sanitize_and_extract_ids( $exclude_raw );

		$exclude_page_key                             = isset( $args['id'] )
			? sprintf( '%d_%s_exclude_pages', (int) $args['id'], $trigger_settings['trigger_type'] )
			: '';
		$exclude_page_raw                             = $exclude_page_key && isset( $args[ $exclude_page_key ] )
			? $args[ $exclude_page_key ]
			: ( $trigger_settings['trigger_exclude_page_ids'] ?? array() );
		$trigger_settings['trigger_exclude_page_ids'] = $this->sanitize_and_extract_ids( $exclude_page_raw );

		$args['campaign_settings']['trigger_settings'] = $trigger_settings;
		return $args;
	}

	/**
	 * Project one normalized product row into a `wp_revenue_campaign_offer_items` row.
	 *
	 * Falls back to `variation_id` for `product_id`, since `sync_offer_items()` drops rows with `product_id = 0`.
	 *
	 * @param mixed  $row       Normalized product row.
	 * @param int    $index     Position, used when the row has no sort_order.
	 * @param string $item_type Offer-item type, e.g. `bundle_item`.
	 * @return array<string, mixed>|null Null when the row names no product.
	 */
	public function project_offer_item_row( $row, $index, string $item_type ) {

		if ( ! is_array( $row ) ) {
			return null;
		}

		$variation_id = absint( $row['variation_id'] ?? 0 );
		$product_id   = absint( $row['product_id'] ?? 0 );

		if ( ! $product_id ) {
			$product_id = $variation_id;
		}

		if ( ! $product_id ) {
			return null;
		}

		return array(
			'product_id'     => $product_id,
			'variation_id'   => $variation_id,
			'item_type'      => $item_type,
			'item_order'     => (int) ( $row['sort_order'] ?? $index ),
			'quantity'       => max( 1, (int) ( $row['quantity'] ?? 1 ) ),
			'discount_type'  => (string) ( $row['discount_type'] ?? '' ),
			'discount_value' => (float) ( $row['discount_value'] ?? 0 ),
		);
	}
}
