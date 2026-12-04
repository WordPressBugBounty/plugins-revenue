<?php
/** Local WooCommerce resources for the isolated V2 editor. */
namespace Revenue\Includes\Legacy_V2;

defined( 'ABSPATH' ) || exit;

class Editor_Resources {
	public static function config(): array {
		$types = array();

		foreach ( Editor_Registry::all() as $type => $definition ) {
			$types[] = array(
				'type'           => $type,
				'owner'          => $definition['owner'],
				'schema'         => $definition['schema'],
				'editableFields' => array_values( array_diff( array_keys( $definition['schema'] ), array( 'id', 'date_created', 'date_created_gmt', 'date_modified', 'date_modified_gmt' ) ) ),
			);
		}

		return array(
			'apiVersion' => 1,
			'restBase'   => '/revenue/v1/legacy-campaigns',
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'locale'     => get_locale(),
			'timezone'   => wp_timezone_string(),
			'currency'   => get_woocommerce_currency(),
			'types'      => $types,
		);
	}

	public function items( array $query ): array {
		$page = max( 1, absint( $query['page'] ?? 1 ) );

		$limit = min( 100, max( 1, absint( $query['per_page'] ?? 20 ) ) );

		$search = sanitize_text_field( $query['search'] ?? '' );

		$type = $query['type'] ?? 'products';

		if ( 'category' === $type ) {
			$args = array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'search'     => $search,
			);

			if ( ! empty( $query['include'] ) ) {
				$args['include'] = array_map( 'absint', (array) $query['include'] );
			}

			$total = wp_count_terms( $args );

			$args['number'] = $limit;

			$args['offset'] = ( $page - 1 ) * $limit;

			$terms = get_terms( $args );

			$items = array();

			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $term ) {
					$url = get_term_link( $term );
					$items[] = array(
						'id'        => $term->term_id,
						'item_id'   => $term->term_id,
						'name'      => $term->name,
						'item_name' => $term->name,
						'type'      => 'category',
						'url'       => is_wp_error( $url ) ? '' : $url,
					);
				}
			}

			$total = is_wp_error( $total ) ? 0 : (int) $total;
		} else {
			$args = array(
				'post_type'      => 'variation' === $type ? 'product_variation' : 'product',
				'post_status'    => 'publish',
				's'              => $search,
				'posts_per_page' => $limit,
				'paged'          => $page,
			);

			if ( isset( $query['parent'] ) ) {
				$args['post_parent'] = absint( $query['parent'] );
			}

			if ( ! empty( $query['include'] ) ) {
				$args['post__in'] = array_map( 'absint', (array) $query['include'] );
			}

			$result = new \WP_Query( $args );

			$total = $result->found_posts;

			$items = array();

			foreach ( $result->posts as $post ) {
				$product = wc_get_product( $post->ID );

				if ( $product ) {
					$items[] = $this->product( $product );
				}
			}
		}

		return array(
			'items'      => $items,
			'pagination' => array(
				'page'        => $page,
				'per_page'    => $limit,
				'total'       => (int) $total,
				'total_pages' => (int) ceil( $total / $limit ),
			),
		);
	}

	private function product( $product ): array {
		return array(
			'id'            => $product->get_id(),
			'item_id'       => $product->get_id(),
			'name'          => $product->get_name(),
			'item_name'     => $product->get_name(),
			'url'           => $product->get_permalink(),
			'price'         => $product->get_price(),
			'regular_price' => $product->get_regular_price(),
			'sale_price'    => $product->get_sale_price(),
			'image'         => ( wp_get_attachment_image_url( $product->get_image_id(), 'thumbnail' ) ? wp_get_attachment_image_url( $product->get_image_id(), 'thumbnail' ) : '' ),
			'type'          => $product->get_type(),
			'parent_id'     => $product->get_parent_id(),
			'stock_status'  => $product->get_stock_status(),
			'variations'    => $product->is_type( 'variable' ) ? $product->get_children() : array(),
		);
	}

	public function coupons( array $query ): array {
		$page = max( 1, absint( $query['page'] ?? 1 ) );

		$limit = min( 100, max( 1, absint( $query['per_page'] ?? 20 ) ) );

		$result = new \WP_Query(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => array( 'publish', 'draft' ),
				's'              => sanitize_text_field( $query['search'] ?? '' ),
				'posts_per_page' => $limit,
				'paged'          => $page,
			)
		);

		$coupons = array();

		foreach ( $result->posts as $post ) {
			$coupon = new \WC_Coupon( $post->ID );

			$coupon_data = $coupon->get_data();

			$coupon_data['legacy_next_order_coupon'] = 'yes' === get_post_meta( $coupon->get_id(), '_revx_next_order_coupon_enable', true );

			$coupons[] = $coupon_data;
		}

		return array(
			'coupons'    => $coupons,
			'pagination' => array(
				'page'        => $page,
				'per_page'    => $limit,
				'total'       => (int) $result->found_posts,
				'total_pages' => (int) $result->max_num_pages,
			),
		);
	}

	/** @return array|\WP_Error */
	public function save_coupon( array $payload ) {
		if ( ! current_user_can( 'edit_shop_coupons' ) ) {
			return Editor_Schema::error( 'Coupon permission required.', 403 );
		}

		if ( isset( $payload['id'] ) && ( ! ctype_digit( (string) $payload['id'] ) || (float) $payload['id'] > PHP_INT_MAX ) ) {
			return Editor_Schema::error( 'Invalid coupon ID.' );
		}

		$id = absint( $payload['id'] ?? 0 );

		if ( $id && ( 'shop_coupon' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) ) {
			return Editor_Schema::error( 'Coupon cannot be edited.', 403 );
		}

		$allowed = array( 'id', 'code', 'discount_type', 'amount', 'date_expires', 'individual_use', 'product_ids', 'excluded_product_ids', 'usage_limit', 'usage_limit_per_user', 'limit_usage_to_x_items', 'free_shipping', 'product_categories', 'excluded_product_categories', 'exclude_sale_items', 'minimum_amount', 'maximum_amount', 'email_restrictions', 'description', 'status', 'legacy_next_order_coupon' );

		foreach ( $payload as $key => $value ) {
			if ( ! in_array( $key, $allowed, true ) ) {
				return Editor_Schema::error( 'Unsupported coupon field: ' . $key );
			}
		}

		if ( isset( $payload['discount_type'] ) && ! isset( wc_get_coupon_types()[ $payload['discount_type'] ] ) ) {
			return Editor_Schema::error( 'Invalid coupon type.' );
		}

		foreach ( array( 'amount', 'minimum_amount', 'maximum_amount', 'usage_limit', 'usage_limit_per_user', 'limit_usage_to_x_items' ) as $key ) {
			if ( isset( $payload[ $key ] ) && ! ( 'amount' !== $key && '' === $payload[ $key ] ) && ( ! is_numeric( $payload[ $key ] ) || $payload[ $key ] < 0 ) ) {
				return Editor_Schema::error( 'Invalid coupon amount or limit.' );
			}
		}

		if ( 'percent' === ( $payload['discount_type'] ?? '' ) && (float) ( $payload['amount'] ?? 0 ) > 100 ) {
			return Editor_Schema::error( 'Percentage cannot exceed 100.' );
		}

		$status = $payload['status'] ?? ( $id ? get_post_status( $id ) : 'draft' );

		if ( ! in_array( $status, array( 'draft', 'publish' ), true ) || ( 'publish' === $status && ! current_user_can( 'publish_shop_coupons' ) ) ) {
			return Editor_Schema::error( 'Coupon publication permission required.', 403 );
		}

		try {
			$coupon = new \WC_Coupon( $id );

			$legacy_coupon = $payload['legacy_next_order_coupon'] ?? null;

			if ( null !== $legacy_coupon && ! is_bool( $legacy_coupon ) ) {
				return Editor_Schema::error( 'Invalid legacy coupon flag.' );
			}

			unset( $payload['id'], $payload['status'], $payload['legacy_next_order_coupon'] );

			$error = $coupon->set_props( $payload );

			if ( is_wp_error( $error ) ) {
				return Editor_Schema::error( $error->get_error_message() );
			}

			if ( 'percent' === $coupon->get_discount_type() && (float) $coupon->get_amount() > 100 ) {
				return Editor_Schema::error( 'Percentage cannot exceed 100.' );
			}

			if ( (float) $coupon->get_maximum_amount() > 0 && (float) $coupon->get_minimum_amount() > (float) $coupon->get_maximum_amount() ) {
				return Editor_Schema::error( 'Coupon minimum exceeds its maximum.' );
			}

			if ( ! $coupon->get_code() ) {
				return Editor_Schema::error( 'Coupon code is required.' );
			}

			if ( null !== $legacy_coupon ) {
				if ( $legacy_coupon ) {
					$coupon->update_meta_data( '_revx_next_order_coupon_enable', 'yes' );
				} else {
					$coupon->delete_meta_data( '_revx_next_order_coupon_enable' );
				}
			}

			$coupon->set_status( $status );

			$coupon->save();

			$result = $coupon->get_data();

			$result['legacy_next_order_coupon'] = 'yes' === $coupon->get_meta( '_revx_next_order_coupon_enable', true );

			return $result;
		} catch ( \Throwable $error ) {
			return Editor_Schema::error( $error->getMessage() );
		}
	}
}
