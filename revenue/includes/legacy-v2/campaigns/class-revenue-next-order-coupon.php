<?php
/**
 * @package Revenue
 */

namespace Revenue;

defined( 'ABSPATH' ) || exit;

/**
 * WowRevenue Campaign: Next Order Coupon
 *
 * @hooked on init
 */
class Revenue_Next_Order_Coupon {
	use SingletonTrait;

	/**
	 * Stores the campaigns to be rendered on the page.
	 *
	 * @var array|null
	 */
	public $campaigns = array();

	/**
	 * The current position for rendering campaigns.
	 *
	 * @var string
	 */
	public $current_position = '';

	/**
	 * Initializes the class.
	 */
	public function init() {
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'edit_form_after_editor', array( $this, 'render_checkbox_after_description' ) );
		add_action( 'save_post', array( $this, 'save_custom_coupon_checkbox' ), 10, 2 );
		add_filter( 'woocommerce_coupon_is_valid', array( $this, 'revx_validate_coupon_eligibility' ), 10, 3 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'update_user_coupon_eligibility' ) );
		add_action( 'woocommerce_order_status_on-hold', array( $this, 'update_user_coupon_eligibility' ) );
		add_action( 'woocommerce_order_status_processing', array( $this, 'update_user_coupon_eligibility' ) );
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'revx_store_campaign_data_for_cart_next_order' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'add_campaign_data_to_order_items' ), 10, 4 );
		add_action( 'template_redirect', array( $this, 'revx_auto_apply_coupon_and_show_notice' ) );
		add_action( 'woocommerce_before_cart_table', array( $this, 'revx_show_next_order_coupon_message' ) );
		$this->is_campaign_applicable();
	}

	/**
	 * Validate the coupon by its ID.
	 *
	 * @param int $coupon_id The coupon ID.
	 *
	 * @return bool True if valid, false otherwise.
	 */
	public function revx_validate_coupon_by_id( $coupon_id ) {
		if ( ! $coupon_id ) {
			return false;
		}

		$coupon = new \WC_Coupon( $coupon_id );

		// Check if coupon exists and is valid.
		if ( ! $coupon->get_id() ) {
			return false;
		}

		// Check if coupon is expired.
		$expiry_date = $coupon->get_date_expires();
		if ( $expiry_date && $expiry_date->getTimestamp() < current_time( 'timestamp' ) ) {
			return false;
		}

		// Check if usage limit is reached.
		$usage_limit = $coupon->get_usage_limit();
		$usage_count = $coupon->get_usage_count();
		if ( $usage_limit && $usage_count >= $usage_limit ) {
			return false;
		}

		// Check if user usage limit is reached (for logged-in users).
		if ( is_user_logged_in() ) {
			$user_id          = get_current_user_id();
			$user_usage_limit = $coupon->get_usage_limit_per_user();
			$user_usage_count = $coupon->get_usage_count( $user_id );
			if ( $user_usage_limit && $user_usage_count >= $user_usage_limit ) {
				return false;
			}
		}

		// Add more checks here if needed (min/max spend, individual use, etc.).

		return true;
	}

	/**
	 * Render the coupon shortcode.
	 *
	 * @return void The rendered coupon HTML.
	 */
	public function is_campaign_applicable() {

		if ( is_user_logged_in() ) {
			$user_id         = get_current_user_id();
			$coupon_id       = get_user_meta( $user_id, '_revx_next_order_coupon_id', true );
			$campaign_id     = get_user_meta( $user_id, '_revx_next_order_campaign_id_' . $coupon_id, true );
			$campaign        = revenue()->get_campaign_data( $campaign_id, 'campaign_status', true );
			$campaign_status = isset( $campaign['campaign_status'] ) ? $campaign['campaign_status'] : '';
		} else {
			$coupon_id       = $this->get_guest_meta( '_revx_next_order_coupon_id' );
			$campaign_id     = $this->get_guest_meta( '_revx_next_order_campaign_id_' . $coupon_id );
			$campaign        = revenue()->get_campaign_data( $campaign_id, 'campaign_status', true );
			$campaign_status = isset( $campaign['campaign_status'] ) ? $campaign['campaign_status'] : '';
		}
		$is_revx_campaign = get_post_meta( $coupon_id, '_revx_next_order_coupon_enable', true );
		if ( 'publish' === $campaign_status && 'yes' === $is_revx_campaign ) {

			if ( isset( $campaign['placement_settings']['thankyou_page'] ) ) {
				$thankyou_page = $campaign['placement_settings']['thankyou_page'];
				if ( isset( $thankyou_page['status'] ) && 'yes' === $thankyou_page['status'] && $this->revx_validate_coupon_by_id( $coupon_id ) ) {
					add_action( 'woocommerce_thankyou', array( $this, 'display_next_order_coupon_message_below' ), 20 );
					add_action( 'woocommerce_before_thankyou', array( $this, 'display_next_order_coupon_message_top' ), 5 );
				}
			}
			if ( isset( $campaign['placement_settings']['my_account'] ) && $this->revx_validate_coupon_by_id( $coupon_id ) ) {
				$my_account = $campaign['placement_settings']['my_account'];
				if ( isset( $my_account['status'] ) && 'yes' === $my_account['status'] ) {
					add_action( 'woocommerce_account_content', array( $this, 'display_next_order_coupon_message_my_account_top' ), 5 );
					add_action( 'woocommerce_account_content', array( $this, 'display_next_order_coupon_message_my_account_bottom' ), 25 );
				}
			}
			if ( isset( $campaign['placement_settings']['to_email'] ) && $this->revx_validate_coupon_by_id( $coupon_id ) ) {
				$to_email = $campaign['placement_settings']['to_email'];
				if ( isset( $to_email['status'] ) && 'yes' === $to_email['status'] ) {
					if ( ! shortcode_exists( 'revenue_coupon' ) ) {
						add_shortcode( 'revenue_coupon', array( $this, 'render_coupon_shortcode' ) );
					}
				}
			}
		}
	}

	/**
	 * Update user coupon eligibility after order completion and load in Email.
	 *
	 * @param mixed  $content The content of the email.
	 * @param object $order   The email order or legacy email object.
	 */
	public function revx_process_email_additional_content( $content, $order = null ) {
		if ( $order instanceof \WC_Email ) {
			$order = $order->object;
		}
		if ( ! $order instanceof \WC_Order || ! is_string( $content ) ) {
			return $content;
		}

		return preg_replace_callback(
			'/' . get_shortcode_regex( array( 'revenue_coupon' ) ) . '/s',
			function ( $shortcode_match ) use ( $order ) {
				if ( '[' === $shortcode_match[1] && ']' === $shortcode_match[6] ) {
					return $shortcode_match[0];
				}
				$atts      = shortcode_parse_atts( $shortcode_match[3] );
				$coupon_id = is_array( $atts ) ? absint( $atts['id'] ?? 0 ) : 0;
				$result    = $this->render_order_coupon_email( $coupon_id, $order );

				// Native campaign-ID shortcodes remain available to the Pro email renderer.
				return null === $result ? $shortcode_match[0] : $result;
			},
			$content
		);
	}

	/**
	 * Render an attributed legacy coupon using the email recipient's order.
	 *
	 * @param int       $coupon_id Coupon ID from the legacy shortcode.
	 * @param \WC_Order $order Email order.
	 * @return string|null Null when the shortcode does not belong to this legacy order.
	 */
	private function render_order_coupon_email( int $coupon_id, $order ): ?string {
		$campaign_ids = array();
		foreach ( $order->get_items() as $item ) {
			$campaign_ids[] = (int) $item->get_meta( '_revx_campaign_next_id' );
		}
		if ( $order->get_user_id() ) {
			$earned_id = (int) get_user_meta( $order->get_user_id(), '_revx_next_order_campaign_id_' . $coupon_id, true );
			if ( 'yes' === get_user_meta( $order->get_user_id(), '_revx_next_order_coupon_eligible_' . $earned_id, true ) ) {
				$campaign_ids[] = $earned_id;
			}
		}
		foreach ( array_unique( $campaign_ids ) as $campaign_id ) {
			if ( ! $campaign_id || ! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ) {
				continue;
			}
			$settings = revenue()->get_campaign_meta( $campaign_id, 'revx_next_order_coupon', true );
			if ( absint( $settings['choose_next_order_coupon'] ?? 0 ) !== $coupon_id ) {
				continue;
			}
			$campaign = revenue()->get_campaign_data( $campaign_id );
			if ( ! is_array( $campaign ) || 'publish' !== ( $campaign['campaign_status'] ?? '' )
				|| 'yes' !== ( $campaign['placement_settings']['to_email']['status'] ?? 'no' )
				|| 'yes' !== get_post_meta( $coupon_id, '_revx_next_order_coupon_enable', true ) ) {
				return '';
			}
			$earned = $order->get_user_id() ? get_user_meta( $order->get_user_id(), '_revx_next_order_coupon_eligible_' . $campaign_id, true ) : '';
			if ( 'yes' !== $earned && ( ! $order->has_status( array( 'processing', 'completed', 'on-hold' ) ) || ! $this->order_matches_coupon_campaign( $order, $campaign ) ) ) {
				return '';
			}
			$coupon = new \WC_Coupon( $coupon_id );
			$expiry = $coupon->get_date_expires();
			if ( ! $coupon->get_id() || 'publish' !== $coupon->get_status()
				|| ( $expiry && $expiry->getTimestamp() < time() )
				|| ( $coupon->get_usage_limit() && $coupon->get_usage_count() >= $coupon->get_usage_limit() ) ) {
				return '';
			}
			if ( $coupon->get_usage_limit_per_user() ) {
				$store = $coupon->get_data_store();
				$used  = $order->get_user_id()
					? $store->get_usage_by_user_id( $coupon, $order->get_user_id() )
					: $store->get_usage_by_email( $coupon, $order->get_billing_email() );
				if ( $used >= $coupon->get_usage_limit_per_user() ) {
					return '';
				}
			}
			$type     = $coupon->get_discount_type();
			$discount = 'percent' === $type ? $coupon->get_amount() . '%' : '';
			if ( in_array( $type, array( 'fixed_cart', 'fixed_product' ), true ) ) {
				$discount = $coupon->get_amount() . get_woocommerce_currency_symbol();
			}
			$revenue_next_order_coupon_buffer_level = ob_get_level();
			ob_start();
			try {
				$this->render_coupon_banner_for_email( $settings, $coupon->get_code(), $discount, $campaign_id );
				if ( ob_get_level() <= $revenue_next_order_coupon_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					throw new \RuntimeException( 'Could not close the campaign output buffer.' );
				}
				return ob_get_clean();
			} finally {
				while ( ob_get_level() > $revenue_next_order_coupon_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					ob_end_clean();
				}
			}
		}

		if ( 'yes' === get_post_meta( $coupon_id, '_revx_next_order_coupon_enable', true ) ) {
			$native_campaign = \Revenue\Includes\Services\Campaign_Service::instance()->get_campaign_data( $coupon_id );
			if ( ! is_array( $native_campaign ) || 'next_order_coupon' !== ( $native_campaign['campaign_type'] ?? '' ) ) {
				return '';
			}
		}
		return null;
	}

	/**
	 * Adds campaign data to order items.
	 *
	 * @param object $item The order item object.
	 * @param string $cart_item_key The cart item key.
	 * @param array  $values The cart item values.
	 * @param object $order The order object.
	 */
	public function add_campaign_data_to_order_items( $item, $cart_item_key, $values, $order ) {
		if ( isset( $values['_revx_campaign_next_id'] ) ) {
			$item->add_meta_data( '_revx_campaign_next_id', $values['_revx_campaign_next_id'], true );
			$item->add_meta_data( '_revenue_runtime', 'v2', true );
			$item->add_meta_data( '_revenue_campaign_id', $values['_revx_campaign_next_id'], true );
		}

		if ( isset( $values['_revx_campaign_next_type'] ) ) {
			$item->add_meta_data( '_revx_campaign_next_type', $values['_revx_campaign_next_type'], true );
		}
	}

	/**
	 * Store campaign data for cart items.
	 *
	 * @param array $cart_item_data The cart item data.
	 * @param int   $product_id     The product ID.
	 *
	 * @return array The modified cart item data.
	 */
	public function revx_store_campaign_data_for_cart_next_order( $cart_item_data, $product_id ) {

		// next order coupon.
		$positions = array(
			'before_thankyou',
			'thankyou',
			'rvex_above_my_account',
			'rvex_below_my_account',
			'before_add_to_cart_form',
			'to_email',
			'email_before_order_table',
			'email_after_order_table',
			'email_after_order_meta',
			'email_after_order_items',
		);
		$pages     = array(
			'thankyou_page',
			'my_account',
			'to_email',
		);

		// Loop through each position.
		foreach ( $positions as $position ) {
			foreach ( $pages as $page ) {
				$campaigns = revenue()->get_available_campaigns( $product_id, $page, 'inpage', $position, false, false, 'next_order_coupon' );
				if ( ! empty( $campaigns ) ) {
					foreach ( $campaigns as $campaign ) {
						$cart_item_data['_revenue_runtime']         = 'v2';
						$cart_item_data['_revenue_campaign_id']     = $campaign['id'];
						$cart_item_data['_revx_campaign_next_id']   = $campaign['id'];
						$cart_item_data['_revx_campaign_next_type'] = $campaign['campaign_type'];
						revenue()->increment_campaign_add_to_cart_count( $campaign['id'] );
						break 3; // Break out of all loops once a campaign is found
					}
				}
			}
		}
		return $cart_item_data;
	}

	/**
	 * Retrieves triggered items for a specific campaign.
	 *
	 * @param int $campaign_id The ID of the campaign.
	 *
	 * @return array An associative array containing triggered items categorized by type.
	 */
	public function get_triggered_items_by_campaign( $campaign_id ) {
		global $wpdb;

		$table_name = $wpdb->prefix . 'revenue_campaign_triggers';

		// Table name is built solely from WordPress's trusted prefix and a fixed plugin suffix.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a fixed suffix, values go through prepare().
		$query = $wpdb->prepare(
			"
			SELECT trigger_action, trigger_type, item_id
			FROM {$table_name}
			WHERE campaign_id = %d
		",
			$campaign_id
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- $query is already prepared above, table name is trusted.
		// The $query variable above is already prepared via $wpdb->prepare().
		// Calling get_results() with the prepared query is intentional and safe.
		$results = $wpdb->get_results( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $query is fully prepared via $wpdb->prepare() above.
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared

		// Initialize return structure.
		$triggered_items = array(
			'include_products'   => array(),
			'exclude_products'   => array(),
			'include_categories' => array(),
		);

		if ( $results ) {
			foreach ( $results as $row ) {
				$action  = $row->trigger_action;
				$type    = $row->trigger_type;
				$item_id = intval( $row->item_id );

				if ( 'products' === $type ) {
					if ( 'include' === $action ) {
						$triggered_items['include_products'][] = $item_id;
					} elseif ( 'exclude' === $action ) {
						$triggered_items['exclude_products'][] = $item_id;
					}
				} elseif ( 'category' === $type && 'include' === $action ) {
					$triggered_items['include_categories'][] = $item_id;
				}
			}

			// Optional: Remove duplicates.
			$triggered_items['include_products']   = array_unique( $triggered_items['include_products'] );
			$triggered_items['exclude_products']   = array_unique( $triggered_items['exclude_products'] );
			$triggered_items['include_categories'] = array_unique( $triggered_items['include_categories'] );
		}

		return $triggered_items;
	}

	/**
	 * Adds a custom checkbox to the coupon edit screen.
	 *
	 * @param WP_Post $post The post object.
	 */
	public function render_checkbox_after_description( $post ) {
		if ( 'shop_coupon' !== $post->post_type ) {
			return;
		}

		$is_checked = get_post_meta( $post->ID, '_revx_next_order_coupon_enable', true );
		wp_nonce_field( 'revenue-next-order-coupon', 'revenue_next_order_coupon_nonce' );
		?>
		<div class="wsx-coupon-checkbox" style="margin: 20px 0; padding: 10px; background: #fff; border: 1px solid #ccd0d4;">
			<label>
				<input type="checkbox" name="revx_next_order_coupon_enable" value="yes" <?php checked( $is_checked, 'yes' ); ?> />
				<?php esc_html_e( 'Enable Custom Coupon Option', 'revenue' ); ?>
			</label>
		</div>
		<?php
	}

	/**
	 * Save the custom checkbox value.
	 *
	 * @param int $post_id The post ID.
	 */
	public function save_custom_coupon_checkbox( $post_id ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( 'shop_coupon' !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['revenue_next_order_coupon_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['revenue_next_order_coupon_nonce'] ) ), 'revenue-next-order-coupon' ) ) {
			return;
		}

		if ( isset( $_POST['revx_next_order_coupon_enable'] ) ) {
			update_post_meta( $post_id, '_revx_next_order_coupon_enable', 'yes' );
		} else {
			delete_post_meta( $post_id, '_revx_next_order_coupon_enable' );
		}
	}

	/**
	 * Register REST API routes.
	 */
	public function register_rest_routes() {
		register_rest_route(
			'revenue/v1',
			// Not '/custom-coupons': that path belongs to revenue-pro and the v3 builder.
			'/legacy-custom-coupons',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_custom_coupons' ),
				'permission_callback' => array( $this, 'get_custom_coupons_permissions_check' ),
			)
		);
	}

	/**
	 * Authorize access to the administrative coupon picker.
	 *
	 * @return bool
	 */
	public function get_custom_coupons_permissions_check() {
		return current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
	}

	/**
	 * Get custom coupons.
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return WP_REST_Response
	 */
	public function get_custom_coupons( $request ) {
		$nonce = '';
		if ( isset( $request['security'] ) ) {
			$nonce = sanitize_key( $request['security'] );
		}
		if ( ! wp_verify_nonce( $nonce, 'revenue-dashboard' ) ) {
			return new \WP_Error( 'revenue_rest_nonce_error', __( 'Nonce Verification Failed!', 'revenue' ), array( 'status' => 403 ) );
		}

		$coupons = $this->revenue_get_custom_coupons();
		return rest_ensure_response( $coupons );
	}

	/**
	 * Filter coupons created from the plugin.
	 */
	public function revenue_get_custom_coupons() {
		global $wpdb;

		$query = "
			SELECT 
				p.ID,
				p.post_title AS coupon_code,
				(
					SELECT meta_value 
					FROM {$wpdb->postmeta} 
					WHERE post_id = p.ID AND meta_key = 'coupon_amount' 
					LIMIT 1
				) AS coupon_amount
			FROM {$wpdb->posts} AS p
			INNER JOIN {$wpdb->postmeta} AS pm
				ON p.ID = pm.post_id
			WHERE p.post_type = 'shop_coupon'
			  AND pm.meta_key = '_revx_next_order_coupon_enable'
			  AND pm.meta_value = 'yes'
			GROUP BY p.ID
		";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- static query using core table names, no user input.
		// The query is intentionally not using $wpdb->prepare() because it only uses trusted table names
		// from WordPress core ($wpdb->posts and $wpdb->postmeta) with hardcoded values.
		$results = $wpdb->get_results( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional direct DB call.
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared

		$coupons = array();
		foreach ( $results as $row ) {
			$coupons[] = array(
				'id'    => $row->ID,
				'title' => $row->coupon_code,
			);
		}

		return $coupons;
	}

	/** Preserve published V2 checks for direct callers; no obsolete endpoint is registered. */
	private function send_error_and_exit( $message ) {
		wp_send_json_error( array( 'message' => $message ) );
		exit;
	}

	/**
	 * Custom AJAX action to save the coupon.
	 *
	 * @return void
	 */
	public function custom_save_coupon_action() {

		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'revenue-dashboard' ) ) {
			$this->send_error_and_exit( __( 'Unauthorized', 'revenue' ) );
		}

		// Ensure the POST index exists and sanitize before comparing.
		$revx_enable = isset( $_POST['revx_next_order_coupon_enable'] ) ? sanitize_text_field( wp_unslash( $_POST['revx_next_order_coupon_enable'] ) ) : '';
		if ( 'yes' !== $revx_enable ) {
			$this->send_error_and_exit( __( 'You must select Enable Custom Coupon Option', 'revenue' ) );
		}

		$allowed_post_statuses = array( 'publish', 'draft' );
		$post_status           = isset( $_POST['post_status'] ) ? sanitize_text_field( wp_unslash( $_POST['post_status'] ) ) : 'publish';
		if ( ! in_array( $post_status, $allowed_post_statuses, true ) ) {
			$post_status = 'publish';
		}

		$post_title   = isset( $_POST['post_title'] ) ? sanitize_text_field( wp_unslash( $_POST['post_title'] ) ) : '';
		$post_excerpt = isset( $_POST['excerpt'] ) ? sanitize_textarea_field( wp_unslash( $_POST['excerpt'] ) ) : '';

		$coupon_post_type_object = get_post_type_object( 'shop_coupon' );
		if ( ! $coupon_post_type_object ) {
			$this->send_error_and_exit( __( 'Unauthorized', 'revenue' ) );
		}

		if ( 'publish' === $post_status && ! current_user_can( $coupon_post_type_object->cap->publish_posts ) ) {
			$this->send_error_and_exit( __( 'Unauthorized', 'revenue' ) );
		}

		// Check if it's a valid coupon ID.
		if ( isset( $_POST['post_ID'] ) && is_numeric( $_POST['post_ID'] ) ) {
			$coupon_id = intval( $_POST['post_ID'] );

			if ( ! current_user_can( 'edit_post', $coupon_id ) ) {
				$this->send_error_and_exit( __( 'Unauthorized', 'revenue' ) );
			}

			// Get the coupon post object.
			$coupon = get_post( $coupon_id );

			if ( ! $coupon || 'shop_coupon' !== $coupon->post_type ) {
				$this->send_error_and_exit( __( 'Invalid coupon ID or data', 'revenue' ) );
			}

			// Update post title and description if provided.
			$post_data = array(
				'ID'          => $coupon_id,
				'post_status' => $post_status,
			);

			if ( isset( $_POST['post_title'] ) ) {
				$post_data['post_title'] = $post_title;
			}

			if ( isset( $_POST['excerpt'] ) ) {
				$post_data['post_excerpt'] = $post_excerpt;
			}

			$updated = wp_update_post( $post_data, true );

			if ( is_wp_error( $updated ) ) {
				$this->send_error_and_exit( $updated->get_error_message() );
			}

			// Update custom meta fields (example).
			if ( isset( $_POST['revx_custom_coupon_text'] ) ) {
				update_post_meta( $coupon_id, '_revx_custom_coupon_text', sanitize_text_field( wp_unslash( $_POST['revx_custom_coupon_text'] ) ) );
			}

			// You can add more update_post_meta() calls here as needed for other custom fields.

			wp_send_json_success(
				array(
					'message'   => __( 'Coupon updated successfully', 'revenue' ),
					'coupon_id' => $coupon_id,
				)
			);
			exit;
		}

		// Handle creating a new coupon.
		if ( ! current_user_can( $coupon_post_type_object->cap->create_posts ) ) {
			$this->send_error_and_exit( __( 'Unauthorized', 'revenue' ) );
		}

		$new_coupon_id = wp_insert_post(
			array(
				'post_title'   => $post_title,
				'post_content' => isset( $_POST['post_content'] ) ? sanitize_textarea_field( wp_unslash( $_POST['post_content'] ) ) : '',
				'post_excerpt' => $post_excerpt, // Save the excerpt.
				'post_type'    => 'shop_coupon',
				'post_status'  => $post_status,
			)
		);
		if ( $new_coupon_id ) {
			update_post_meta( $new_coupon_id, '_revx_next_order_coupon_enable', 'yes' );

			wp_send_json_success(
				array(
					'message'   => __( 'Coupon created successfully', 'revenue' ),
					'coupon_id' => $new_coupon_id,
				)
			);
		} else {
			wp_send_json_error( array( 'message' => __( 'Failed to create coupon', 'revenue' ) ) );
		}
		exit;
	}



	/**
	 * Validate coupon eligibility for the next order.
	 *
	 * @param bool   $is_valid Whether the coupon is valid.
	 * @param object $coupon   The coupon object.
	 * @param object $discount The discount object.
	 *
	 * @return bool True if valid, false otherwise.
	 */
	public function revx_validate_coupon_eligibility( $is_valid, $coupon, $discount ) {

		// WooCommerce validates coupon submissions; this filter only compares the submitted code.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce validates the coupon request, value is only compared.
		$submitted_coupon_code = isset( $_POST['coupon_code'] ) ? sanitize_text_field( wp_unslash( $_POST['coupon_code'] ) ) : '';
		$is_revx_campaign      = get_post_meta( $coupon->get_id(), '_revx_next_order_coupon_enable', true );
		if ( 'yes' === $is_revx_campaign && is_user_logged_in() ) {
				$user_id = get_current_user_id();

				// Support both classic and block cart: check $_POST, then fallback to cart object (blocks).
				$coupon_code = '';
				$coupon_id   = '';
			if ( '' !== $submitted_coupon_code ) {
				$coupon_code = $submitted_coupon_code;
			} elseif ( function_exists( 'WC' ) && WC()->cart ) {
				$applied_coupons = WC()->cart->get_applied_coupons();

				if ( ! empty( $applied_coupons ) ) {
					foreach ( $applied_coupons as $applied_coupon_code ) {
						// Compare with your target coupon.
						if ( strtolower( $coupon->get_code() ) === strtolower( $applied_coupon_code ) ) {
							$coupon_code = $applied_coupon_code;

							// Get WC_Coupon object.
							$coupon_obj = new \WC_Coupon( $applied_coupon_code );

							// Get coupon ID.
							$coupon_id = $coupon_obj->get_id();

							break;
						}
					}
				}
			}
				$coupon_id     = '' !== $submitted_coupon_code ? $coupon->get_id() : $coupon_id;
				$campaign_id   = get_user_meta( $user_id, '_revx_next_order_campaign_id_' . $coupon_id, true );
				$eligible      = get_user_meta( $user_id, '_revx_next_order_coupon_eligible_' . $campaign_id, true );
				$p_coupon_code = '' !== $submitted_coupon_code ? $submitted_coupon_code : $coupon_code;

			if ( $p_coupon_code && strtolower( $coupon->get_code() ) === strtolower( $p_coupon_code ) && 'yes' !== $eligible ) {
				return false; // Invalidate the coupon if not eligible.
			}
		} elseif ( 'yes' === $is_revx_campaign && ! is_user_logged_in() ) {
			// Guest user logic.
			$coupon_id     = $coupon->get_id();
			$campaign_id   = $this->get_guest_meta( '_revx_next_order_campaign_id_' . $coupon_id );
			$eligible      = $this->get_guest_meta( '_revx_next_order_coupon_eligible_' . $campaign_id );
			$p_coupon_code = '' !== $submitted_coupon_code ? $submitted_coupon_code : $coupon->get_code();

			if ( $p_coupon_code && strtolower( $coupon->get_code() ) === strtolower( $p_coupon_code ) && 'yes' !== $eligible ) {
				return false;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return $is_valid;
	}

	/**
	 * Display next order coupon message on the thank-you page.
	 *
	 * @param int    $order_id The order ID.
	 * @param string $position The position to display the coupon ('thankyou' or 'before_thankyou').
	 */
	public function display_next_order_coupon_message( $order_id, $position ) {
		if ( ! $order_id ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( is_user_logged_in() ) {
			// Try to get campaign_id from any of the order items.
			$campaign_id = null;
			foreach ( $order->get_items() as $item ) {
				$maybe_campaign_id = $item->get_meta( '_revx_campaign_next_id' );
				if ( ! empty( $maybe_campaign_id ) && \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( (int) $maybe_campaign_id ) ) {
					$campaign_id = $maybe_campaign_id;
					break;
				}
			}

			// Stop if no campaign ID found.
			if ( ! $campaign_id ) {
				return;
			}

			$campaign_setting  = revenue()->get_campaign_meta( $campaign_id, 'revx_next_order_coupon', true );
			$campaign_position = revenue()->get_campaign_meta( $campaign_id, 'placement_settings', true );
			$thankyou_page     = $campaign_position['thankyou_page']['inpage_position'] ?? 'before_thankyou';

			$user_id  = get_current_user_id();
			$eligible = get_user_meta( $user_id, '_revx_next_order_coupon_eligible_' . $campaign_id, true );

			if ( isset( $campaign_position['thankyou_page'] ) && 'yes' === $eligible ) {
				$coupon_id = get_user_meta( $user_id, '_revx_next_order_coupon_id', true );
				if ( $coupon_id ) {
					$coupon          = new \WC_Coupon( $coupon_id );
					$discount_type   = $coupon->get_discount_type();
					$amount          = $coupon->get_amount();
					$currency_symbol = get_woocommerce_currency_symbol();
					$coupon_amount   = '';
					switch ( $discount_type ) {
						case 'percent':
							$coupon_amount = $amount . '%';
							break;

						case 'fixed_cart':
							$coupon_amount = $amount . $currency_symbol;
							break;

						case 'fixed_product':
							$coupon_amount = $amount . $currency_symbol;
							break;

						default:
							$coupon_amount = '';
							break;
					}
					if ( $coupon->get_id() && $coupon->get_status() === 'publish' && $thankyou_page === $position ) {
						$this->render_coupon_banner( $campaign_setting, $coupon->get_code(), $coupon_amount, $campaign_id );
					}
				}
			}
		} else {
			// Guest user logic.
			$email       = $order->get_billing_email();
			$coupon_id   = $this->get_guest_meta( '_revx_next_order_coupon_id' );
			$campaign_id = $this->get_guest_meta( '_revx_next_order_campaign_id_' . $coupon_id );

			$campaign_setting  = revenue()->get_campaign_meta( $campaign_id, 'revx_next_order_coupon', true );
			$campaign_position = revenue()->get_campaign_meta( $campaign_id, 'placement_settings', true );
			$thankyou_page     = $campaign_position['thankyou_page']['inpage_position'] ?? 'before_thankyou';

			$eligible = $this->get_guest_meta( '_revx_next_order_coupon_eligible_' . $campaign_id );
			if ( isset( $campaign_position['thankyou_page'] ) && 'yes' === $eligible ) {
				if ( $coupon_id ) {
					$coupon          = new \WC_Coupon( $coupon_id );
					$discount_type   = $coupon->get_discount_type();
					$amount          = $coupon->get_amount();
					$currency_symbol = get_woocommerce_currency_symbol();
					$coupon_amount   = '';
					switch ( $discount_type ) {
						case 'percent':
							$coupon_amount = $amount . '%';
							break;
						case 'fixed_cart':
							$coupon_amount = $amount . $currency_symbol;
							break;
						case 'fixed_product':
							$coupon_amount = $amount . $currency_symbol;
							break;
						default:
							$coupon_amount = '';
							break;
					}
					if ( $coupon->get_id() && $coupon->get_status() === 'publish' && $thankyou_page === $position ) {
						$this->render_coupon_banner( $campaign_setting, $coupon->get_code(), $coupon_amount, $campaign_id );
					}
				}
			}
		}
	}

	/**
	 * Display next order coupon message below the thank-you page.
	 *
	 * @param int $order_id The order ID.
	 */
	public function display_next_order_coupon_message_below( $order_id ) {
		$this->display_next_order_coupon_message( $order_id, 'thankyou' );
	}

	/**
	 * Display next order coupon message at the top of the thank-you page.
	 *
	 * @param int $order_id The order ID.
	 */
	public function display_next_order_coupon_message_top( $order_id ) {
		$this->display_next_order_coupon_message( $order_id, 'before_thankyou' );
	}

	/**
	 * Display next order coupon message on the My Account page.
	 *
	 * @param string $position The position to display the coupon ('my_account_top' or 'my_account_bottom').
	 */
	public function display_next_order_coupon_message_my_account( $position ) {
		if ( is_user_logged_in() ) {
			$user_id     = get_current_user_id();
			$coupon_id   = get_user_meta( $user_id, '_revx_next_order_coupon_id', true );
			$campaign_id = get_user_meta( $user_id, '_revx_next_order_campaign_id_' . $coupon_id, true );
			$eligible    = get_user_meta( $user_id, '_revx_next_order_coupon_eligible_' . $campaign_id, true );
		} else {
			$coupon_id   = $this->get_guest_meta( '_revx_next_order_coupon_id' );
			$campaign_id = $this->get_guest_meta( '_revx_next_order_campaign_id_' . $coupon_id );
			$eligible    = $this->get_guest_meta( '_revx_next_order_coupon_eligible_' . $campaign_id );
		}
		if ( 'yes' === $eligible ) {
			if ( $coupon_id ) {
				$coupon          = new \WC_Coupon( $coupon_id );
				$discount_type   = $coupon->get_discount_type();
				$amount          = $coupon->get_amount();
				$currency_symbol = get_woocommerce_currency_symbol();
				$coupon_amount   = '';
				switch ( $discount_type ) {
					case 'percent':
						$coupon_amount = $amount . '%';
						break;

					case 'fixed_cart':
						$coupon_amount = $amount . $currency_symbol;
						break;

					case 'fixed_product':
						$coupon_amount = $amount . $currency_symbol;
						break;

					default:
						$coupon_amount = '';
						break;
				}
				if ( $coupon->get_id() && $coupon->get_status() === 'publish' ) {
					$campaign_setting  = revenue()->get_campaign_meta( $campaign_id, 'revx_next_order_coupon', true );
					$campaign_position = revenue()->get_campaign_meta( $campaign_id, 'placement_settings', true );
					// Older campaigns can enable thank-you placement without an account placement.
					if ( 'yes' !== ( $campaign_position['my_account']['status'] ?? 'no' ) ) {
						return;
					}
					$my_account_page = $campaign_position['my_account']['inpage_position'] ?? '';

					if ( $my_account_page === $position && is_user_logged_in() ) {
						$this->render_coupon_banner( $campaign_setting, $coupon->get_code(), $coupon_amount, $campaign_id );
					} elseif ( ! is_user_logged_in() ) {
						$this->render_coupon_banner( $campaign_setting, $coupon->get_code(), $coupon_amount, $campaign_id );
					}
				}
			}
		}
	}

	/**
	 * Display next order coupon message at the top of the My Account page.
	 */
	public function display_next_order_coupon_message_my_account_top() {
		$this->display_next_order_coupon_message_my_account( 'rvex_above_my_account' );
	}

	/**
	 * Display next order coupon message at the bottom of the My Account page.
	 */
	public function display_next_order_coupon_message_my_account_bottom() {
		$this->display_next_order_coupon_message_my_account( 'rvex_below_my_account' );
	}
	/**
	 * Display next order coupon message at the before cart page.
	 */
	public function revx_show_next_order_coupon_message() {
		$coupon_id = $this->get_guest_meta( '_revx_next_order_coupon_id' );
		if ( ! is_user_logged_in() && $this->revx_validate_coupon_by_id( $coupon_id ) ) {
			$this->display_next_order_coupon_message_my_account( 'rvex_above_cart_page' );
		}
	}

	/**
	 * Update user eligibility for the next order coupon after placing an order.
	 *
	 * @param int $order_id The order ID.
	 */
	public function update_user_coupon_eligibility( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		foreach ( $order->get_items() as $item ) {
			$campaign_id = (int) $item->get_meta( '_revx_campaign_next_id' );
			if ( ! $campaign_id || ! \Revenue\Includes\Legacy_V2\Legacy_V2_Router::is_legacy_campaign_id( $campaign_id ) ) {
				continue;
			}

			$campaign = revenue()->get_campaign_data( $campaign_id );
			if ( ! is_array( $campaign ) || ! $this->order_matches_coupon_campaign( $order, $campaign ) ) {
				return;
			}

			$settings  = revenue()->get_campaign_meta( $campaign_id, 'revx_next_order_coupon', true );
			$coupon_id = $settings['choose_next_order_coupon'];
			$user_id   = $order->get_user_id();
			$metadata  = array(
				'_revx_next_order_coupon_eligible_' . $campaign_id => 'yes',
				'_revx_next_order_coupon_id' => $coupon_id,
				'_revx_next_order_campaign_id_' . $coupon_id => $campaign_id,
			);

			foreach ( $metadata as $key => $value ) {
				if ( $user_id ) {
					update_user_meta( $user_id, $key, $value );
				} elseif ( $order->get_billing_email() ) {
					$this->set_guest_meta( $key, $value );
				}
			}
			return;
		}
	}

	/**
	 * Apply the same product/category eligibility rules to earning and email rendering.
	 *
	 * @param \WC_Order $order Order being evaluated.
	 * @param array     $campaign Legacy campaign data.
	 * @return bool
	 */
	private function order_matches_coupon_campaign( $order, array $campaign ): bool {
		$triggers     = $this->get_triggered_items_by_campaign( (int) $campaign['id'] );
		$relation     = $campaign['campaign_trigger_relation'] ?? 'or';
		$product_ids  = array();
		$category_ids = array();
		foreach ( $order->get_items() as $item ) {
			$product_id    = $item->get_product_id();
			$product_ids[] = $product_id;
			if ( wc_get_product( $product_id ) ) {
				$category_ids = array_merge( $category_ids, wc_get_product_term_ids( $product_id, 'product_cat' ) );
			}
		}
		if ( ! empty( $triggers['exclude_products'] ) && array_intersect( $triggers['exclude_products'], $product_ids ) ) {
			return false;
		}

		$product_match = false;
		if ( 'or' === $relation ) {
			$product_match = ! empty( array_intersect( $triggers['include_products'], $product_ids ) );
		} elseif ( 'and' === $relation ) {
			$product_match = empty( array_diff( $triggers['include_products'], $product_ids ) );
		}
		$category_match = ! empty( array_intersect( $triggers['include_categories'], array_unique( $category_ids ) ) );

		return $product_match || $category_match || 'all_products' === ( $campaign['campaign_trigger_type'] ?? 'no_products' );
	}



	/**
	 * Render the coupon banner.
	 *
	 * @param string $coupon_settings The coupon code to display.
	 * @param string $coupon_code    The coupon code to display.
	 * @param string $discount       The discount percentage to display.
	 */
	public function render_coupon_banner( $coupon_settings, $coupon_code = '', $discount = '', $campaign_id = '' ) {
		$campaign              = revenue()->get_campaign_data( $campaign_id );
		$coupon_settings       = $campaign['revx_next_order_coupon'];
		$discount_with_title   = str_replace( '{discount_value}', $discount, $coupon_settings['coupon_title'] );
		$coupon_banner_message = $coupon_settings['coupon_icon_text'] ?? 'COUPON';

		$file_path = apply_filters(
			'revenue_campaign_view_path',
			REVENUE_PATH . 'includes/legacy-v2/campaigns/views/next-order-coupon/template1.php',
			'next_order_coupon',
			'inpage',
			$campaign
		);

		if ( file_exists( $file_path ) ) {
			do_action( 'revenue_before_campaign_render', $campaign_id, $campaign );
			include $file_path;
		}
	}

	/**
	 * Render the coupon banner for email.
	 *
	 * @param string $coupon_settings The coupon code to display.
	 * @param string $coupon_code     The coupon code to display.
	 * @param string $discount        The discount percentage to display.
	 * @param string $campaign_id     The campaign ID.
	 */
	public function render_coupon_banner_for_email( $coupon_settings, $coupon_code = '', $discount = '', $campaign_id = '' ) {
		$campaign            = revenue()->get_campaign_data( $campaign_id );
		$template_data       = revenue()->get_campaign_meta( $campaign_id, 'builder', true ) ?? array();
		$discount_with_title = str_replace( '{discount_value}', $discount, $coupon_settings['coupon_title'] );

		$revenue_next_order_coupon_buffer_level = ob_get_level();
		ob_start();
		try {

			?>
		<p style="width: fit-content; margin: 0px auto;">
			<table role="presentation" border="0" cellpadding="10" cellspacing="0" style="border-collapse: collapse; max-width: 600px;">
				<tr style="display: block; border: 2px dashed var(--revx-border-color, #6c5ce7); overflow: hidden;">
					<td class="revx-coupon-email-wrapper" style="padding: 20px; text-align: center; color: white; position: relative; background-color: var(--revx-coupon-bg-color, #6c5ce7);">
						<table role="presentation" border="0" cellpadding="0" cellspacing="0" style="width: 100%;">
							<tr>
								<td style="text-align: center;">
									<h2 class="<?php echo esc_attr( Revenue_Template_Utils::get_element_class( $template_data, 'heading' ) ); ?>">
										<?php echo esc_html( $discount_with_title ); ?>
									</h2>

									<p class="<?php echo esc_attr( Revenue_Template_Utils::get_element_class( $template_data, 'subHeading' ) ); ?>">
										<?php echo esc_html( $coupon_settings['coupon_subheading'] ); ?>
									</p>

									<table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin: 10px auto; border-collapse: separate;">
										<tr>
											<td>
												<p class="<?php echo esc_attr( Revenue_Template_Utils::get_element_class( $template_data, 'couponCodeContainer' ) ); ?>">
													<?php echo esc_html( $coupon_code ); ?>
												</p>
											</td>
											<td>
												<a target="_blank" href="<?php echo esc_url( $coupon_settings['coupon_button_link'] ); ?>" class="<?php echo esc_attr( Revenue_Template_Utils::get_element_class( $template_data, 'shopNowButton' ) ); ?>">
													<?php echo esc_html( $campaign['cta_button_text'] ?? 'Shop Now' ); ?>
												</a>
											</td>
										</tr>
									</table>
								</td>
							</tr>
						</table>
					</td>
				</tr>
			</table>
		</p>
		<?php

			if ( ob_get_level() <= $revenue_next_order_coupon_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			$html = ob_get_clean();
		} finally {
			while ( ob_get_level() > $revenue_next_order_coupon_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				ob_end_clean();
			}
		}
		// Minify the HTML before returning or sending in email.
		echo wp_kses_post( $this->minify_email_html( $html ) );
	}

	/**
	 * Automatically apply the coupon on the cart page if eligible.
	 */
	public function revx_auto_apply_coupon_and_show_notice() {
		if ( ! is_cart() || ! is_user_logged_in() || is_admin() || wc_notice_count() > 0 ) {
			return;
		}

		if ( is_user_logged_in() ) {
			$user_id           = get_current_user_id();
			$coupon_id         = get_user_meta( $user_id, '_revx_next_order_coupon_id', true );
			$campaign_id       = get_user_meta( $user_id, '_revx_next_order_campaign_id_' . $coupon_id, true );
			$campaign_setting  = revenue()->get_campaign_meta( $campaign_id, 'revx_next_order_coupon', true );
			$auto_coupon_apply = $campaign_setting['coupon_apply_automatically'] ?? 'no';
			$eligible          = get_user_meta( $user_id, '_revx_next_order_coupon_eligible_' . $campaign_id, true );
			if ( 'yes' === $eligible && 'yes' === $auto_coupon_apply && $coupon_id ) {
				$coupon = new \WC_Coupon( $coupon_id );
				if ( $coupon->get_id() && $coupon->get_status() === 'publish' ) {
					$coupon_code = $coupon->get_code();

					// Apply coupon if not already applied.
					if ( ! WC()->cart->has_discount( $coupon_code ) ) {
						WC()->cart->apply_coupon( $coupon_code );
					}
				}
			}
		} else {
			// Guest user logic.
			$coupon_id         = $this->get_guest_meta( '_revx_next_order_coupon_id' );
			$campaign_id       = $this->get_guest_meta( '_revx_next_order_campaign_id_' . $coupon_id );
			$campaign_setting  = revenue()->get_campaign_meta( $campaign_id, 'revx_next_order_coupon', true );
			$auto_coupon_apply = $campaign_setting['coupon_apply_automatically'] ?? 'no';
			$eligible          = $this->get_guest_meta( '_revx_next_order_coupon_eligible_' . $campaign_id );
			if ( 'yes' === $eligible && 'yes' === $auto_coupon_apply && $coupon_id ) {
				$coupon = new \WC_Coupon( $coupon_id );
				if ( $coupon->get_id() && $coupon->get_status() === 'publish' ) {
					$coupon_code = $coupon->get_code();
					if ( ! WC()->cart->has_discount( $coupon_code ) ) {
						WC()->cart->apply_coupon( $coupon_code );
					}
				}
			}
		}
	}

	/**
	 * Register the [revenue_coupon] shortcode to render the coupon banner in emails.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string Rendered HTML for the coupon banner.
	 */
	public function render_coupon_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'id' => '', // Coupon ID.
			),
			$atts,
			'revenue_coupon'
		);

		$coupon_id = intval( $atts['id'] );
		if ( is_user_logged_in() ) {
			$user_id = get_current_user_id();
			if ( ! $coupon_id ) {
				return ''; // Return empty if no coupon ID is provided.
			}

			$coupon          = new \WC_Coupon( $coupon_id );
			$discount_type   = $coupon->get_discount_type();
			$amount          = $coupon->get_amount();
			$currency_symbol = get_woocommerce_currency_symbol();
			$coupon_amount   = '';
			switch ( $discount_type ) {
				case 'percent':
					$coupon_amount = $amount . '%';
					break;

				case 'fixed_cart':
					$coupon_amount = $amount . $currency_symbol;
					break;

				case 'fixed_product':
					$coupon_amount = $amount . $currency_symbol;
					break;

				default:
					$coupon_amount = '';
					break;
			}
			if ( ! $coupon->get_id() || $coupon->get_status() !== 'publish' ) {
				return ''; // Return empty if the coupon is invalid or not published.
			}

			// Fetch campaign settings if available.
			$campaign_id      = get_user_meta( $user_id, '_revx_next_order_campaign_id_' . $coupon->get_id(), true );
			$campaign_setting = revenue()->get_campaign_meta( $campaign_id, 'revx_next_order_coupon', true );
			$eligible         = get_user_meta( $user_id, '_revx_next_order_coupon_eligible_' . $campaign_id, true );
			// Render the coupon banner.
			$revenue_next_order_coupon_buffer_level = ob_get_level();
			ob_start();
			try {
				if ( 'yes' === $eligible ) {
					$this->render_coupon_banner_for_email( $campaign_setting, $coupon->get_code(), $coupon_amount, $campaign_id );
				}
				if ( ob_get_level() <= $revenue_next_order_coupon_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					throw new \RuntimeException( 'Could not close the campaign output buffer.' );
				}
				return ob_get_clean();
			} finally {
				while ( ob_get_level() > $revenue_next_order_coupon_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					ob_end_clean();
				}
			}
		} else {
			// Guest user logic.
			if ( ! $coupon_id ) {
				return '';
			}
			$coupon          = new \WC_Coupon( $coupon_id );
			$discount_type   = $coupon->get_discount_type();
			$amount          = $coupon->get_amount();
			$currency_symbol = get_woocommerce_currency_symbol();
			$coupon_amount   = '';
			switch ( $discount_type ) {
				case 'percent':
					$coupon_amount = $amount . '%';
					break;
				case 'fixed_cart':
					$coupon_amount = $amount . $currency_symbol;
					break;
				case 'fixed_product':
					$coupon_amount = $amount . $currency_symbol;
					break;
				default:
					$coupon_amount = '';
					break;
			}
			if ( ! $coupon->get_id() || $coupon->get_status() !== 'publish' ) {
				return '';
			}
			$campaign_id      = $this->get_guest_meta( '_revx_next_order_campaign_id_' . $coupon->get_id() );
			$campaign_setting = revenue()->get_campaign_meta( $campaign_id, 'revx_next_order_coupon', true );
			$eligible         = $this->get_guest_meta( '_revx_next_order_coupon_eligible_' . $campaign_id );
			$revenue_next_order_coupon_buffer_level = ob_get_level();
			ob_start();
			try {
				if ( 'yes' === $eligible ) {
					$this->render_coupon_banner_for_email( $campaign_setting, $coupon->get_code(), $coupon_amount, $campaign_id );
				}
				if ( ob_get_level() <= $revenue_next_order_coupon_buffer_level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					throw new \RuntimeException( 'Could not close the campaign output buffer.' );
				}
				return ob_get_clean();
			} finally {
				while ( ob_get_level() > $revenue_next_order_coupon_buffer_level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					ob_end_clean();
				}
			}
		}
	}



	/**
	 * Helper: Set guest meta in session.
	 *
	 * @param string $key   The meta key.
	 * @param mixed  $value The meta value.
	 */
	private function set_guest_meta( $key, $value ) {
		if ( WC()->session ) {
			WC()->session->set( $key, $value );
		}
	}

	/**
	 * Helper: Get guest meta from session.
	 *
	 * @param string $key The meta key.
	 */
	private function get_guest_meta( $key ) {
		if ( WC()->session ) {
			return WC()->session->get( $key );
		}
		return null;
	}

	/**
	 * Minify HTML for email.
	 *
	 * @param string $html The HTML content to minify.
	 * @return string Minified HTML.
	 */
	public function minify_email_html( $html ) {
		return preg_replace( '/>\s+(?=<)/', '>', $html );
	}
}
