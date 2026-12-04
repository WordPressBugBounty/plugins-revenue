<?php
/**
 * Abstract campaign contract for campaign type classes.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Campaigns;

use Revenue\Includes\Utils\Campaign_Date_Util;
use Revenue\Includes\Utils\Countdown_Settings_Util;
use Revenue\Includes\Utils\Campaign_Validator;
use Revenue\Includes\Campaigns\Campaign_Module_Map;
use Revenue\Includes\Campaigns\Campaign_Data_Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Base abstract class for all campaign types.
 */
abstract class Abstract_Campaign {

	/**
	 * Return canonical campaign type key.
	 *
	 * @return string
	 */
	abstract public function get_type();

	/**
	 * Get default values for a new campaign.
	 *
	 * @param array $args Campaign arguments.
	 * @return array
	 */
	public function get_create_defaults( array $args = array() ): array {
		$template_id        = (string) ( $args['template_id'] ?? '' );
		$default_placement  = Campaign_Handler_Manager::get_campaign_default_placement( $this->get_type() );
		$campaign_placement = sanitize_key( $args['campaign_placement'] ?? $default_placement );

		$defaults = array(
			'campaign_placement'    => $campaign_placement,
			'campaign_trigger_type' => 'specific_products',
			'campaign_version'      => '3.0.0',
			'campaign_settings'     => array(),
			'design_settings'       => array(
				'template_id'   => $template_id,
				'template_type' => 'light',
				'template_size' => 'medium',
				'theme_colors'  => '#000000',
			),
			'text_settings'         => array(),
			'countdown_settings'    => array(),
		);

		$defaults['placement_settings'] = array(
			$campaign_placement => $this->get_default_placement_settings( $campaign_placement ),
		);

		/**
		 * Filters the default campaign values.
		 *
		 * @param array  $defaults    Default values.
		 * @param string $type        Campaign type.
		 * @param string $template_id Template ID.
		 */
		return apply_filters(
			'revenue_campaign_create_defaults',
			$defaults,
			$this->get_type(),
			$template_id
		);
	}

	/**
	 * Determine whether validation should run.
	 *
	 * @param array $args Campaign arguments.
	 * @return bool
	 */
	protected function should_validate( array $args ): bool {
		return 'publish' === ( $args['campaign_status'] ?? '' );
	}

	/**
	 * Register runtime hooks.
	 *
	 * @return void
	 */
	public function register_runtime_hooks(): void {
		if ( method_exists( $this, 'init' ) ) {
			$this->init();
		}
	}

	/**
	 * Normalize campaign arguments.
	 *
	 * @param array $args      Campaign arguments.
	 * @param bool  $is_update Whether this is an update.
	 * @return array
	 */
	public function normalize_args( $args, $is_update = false ) {
		unset( $is_update );

		if ( isset( $args['campaign_surface'] ) ) {
			$args['campaign_placement'] = $args['campaign_surface'];
		}

		if ( isset( $args['placement_settings'] ) && is_string( $args['placement_settings'] ) ) {
			$args['placement_settings'] = json_decode( $args['placement_settings'], true );
		}

		foreach ( array( 'campaign_settings', 'design_settings', 'text_settings', 'countdown_settings' ) as $group ) {
			if ( isset( $args[ $group ] ) && is_string( $args[ $group ] ) ) {
				$decoded        = json_decode( $args[ $group ], true );
				$args[ $group ] = is_array( $decoded ) ? $decoded : array();
			}
		}

		if ( isset( $args['countdown_settings'] ) && is_array( $args['countdown_settings'] ) ) {
			$args['countdown_settings'] = Countdown_Settings_Util::collapse_to_minutes( $args['countdown_settings'] );
		}

		$args = Campaign_Date_Util::normalize_campaign_schedule( $args );

		if ( empty( $args['campaign_version'] ) ) {
			$args['campaign_version'] = '3.0.0';
		}

		if ( empty( $args['design_settings'] ) || ! is_array( $args['design_settings'] ) ) {
			$args['design_settings'] = array();
		}

		$defaults = $this->get_create_defaults( $args );

		$args = Campaign_Data_Helper::instance()->standardize_trigger_settings(
			$args,
			$defaults,
			'specific_products'
		);

		$trigger_settings = $args['campaign_settings']['trigger_settings'] ?? array();

		$args['campaign_trigger_type'] = (string) (
			$trigger_settings['trigger_type']
			?? 'specific_products'
		);

		$args['campaign_trigger_items'] = Campaign_Data_Helper::instance()
			->build_campaign_trigger_items( $args );

		$args['campaign_trigger_exclude_items'] = Campaign_Data_Helper::instance()
			->build_db_exclude_rows( $trigger_settings );

		return $this->normalize_placement_settings( $args, $defaults );
	}


	/**
	 * Normalize placement settings.
	 *
	 * @param array $args     Campaign arguments.
	 * @param array $defaults Default values.
	 * @return array
	 */
	private function normalize_placement_settings( array $args, array $defaults ): array {
		$valid_placements    = $this->get_valid_placements();
		$fallback_placement  = $valid_placements[0] ?? 'product_page';
		$requested_active    = $this->normalize_active_placements(
			$args['campaign_placements'] ?? ( $this->has_placements_in_settings() ? ( $args['campaign_settings']['active_pages'] ?? array() ) : array() ),
			$valid_placements
		);
		$requested_placement = sanitize_key(
			(string) ( $args['campaign_placement'] ?? '' )
		);

		if ( '' === $requested_placement ) {
			$requested_placement = sanitize_key(
				(string) ( $defaults['campaign_placement'] ?? $fallback_placement )
			);
		}

		if ( ! in_array( $requested_placement, $valid_placements, true ) ) {
			$requested_placement = $fallback_placement;
		}

		$args['campaign_placement'] = $requested_placement;

		if ( ! empty( $requested_active ) ) {
			if ( ! in_array( $requested_placement, $requested_active, true ) ) {
				$requested_active[] = $requested_placement;
			}

			$normalized = array();
			foreach ( $requested_active as $page ) {
				$normalized[ $page ] = $this->normalize_single_placement_settings(
					$page,
					(array) ( $defaults['placement_settings'][ $page ] ?? array() ),
					(array) ( ( $args['placement_settings'] ?? array() )[ $page ] ?? array() )
				);
			}

			$args['placement_settings'] = $normalized;
			if ( $this->has_placements_in_settings() ) {
				$args['campaign_placements'] = $requested_active;
				if ( ! isset( $args['campaign_settings'] ) || ! is_array( $args['campaign_settings'] ) ) {
					$args['campaign_settings'] = array();
				}
				$args['campaign_settings']['active_pages'] = $requested_active;
			}

			return $args;
		}

		$default_settings = (array) (
			$defaults['placement_settings'][ $requested_placement ] ?? array()
		);

		$incoming_settings = (array) (
			( $args['placement_settings'] ?? array() )[ $requested_placement ] ?? array()
		);

		$normalized_settings = $this->normalize_single_placement_settings(
			$requested_placement,
			$default_settings,
			$incoming_settings
		);

		$args['placement_settings'] = array(
			$requested_placement => $normalized_settings,
		);
		if ( $this->has_placements_in_settings() ) {
			$args['campaign_placements'] = array( $requested_placement );
			if ( ! isset( $args['campaign_settings'] ) || ! is_array( $args['campaign_settings'] ) ) {
				$args['campaign_settings'] = array();
			}
			$args['campaign_settings']['active_pages'] = array( $requested_placement );
		}

		return $args;
	}

	private function normalize_active_placements( $placements, array $valid_placements ): array {
		if ( ! is_array( $placements ) ) {
			return array();
		}

		$active = array();
		foreach ( $placements as $placement ) {
			$page = sanitize_key( (string) $placement );
			if ( in_array( $page, $valid_placements, true ) && ! in_array( $page, $active, true ) ) {
				$active[] = $page;
			}
		}

		if ( in_array( 'all_page', $active, true ) ) {
			return array( 'all_page' );
		}

		return $active;
	}

	private function normalize_single_placement_settings( string $page, array $default_settings, array $incoming_settings ): array {
		$normalized_settings = array_replace_recursive(
			$default_settings,
			$incoming_settings
		);

		$display_style = sanitize_key(
			(string) ( $normalized_settings['display_style'] ?? 'inpage' )
		);

		if ( \Revenue\Includes\Extensions\Display_Styles\Styles::is_overlay( $display_style ) ) {
			return $normalized_settings;
		}

		$definition        = Campaign_Module_Map::get( $this->get_type() );
		$allowed_positions = $definition['surfaces'][ $page ] ?? array();
		if ( ! empty( $allowed_positions ) ) {
			$current_position = $normalized_settings['inpage_position'] ?? ( $normalized_settings['position'] ?? '' );
			if ( ! in_array( $current_position, $allowed_positions, true ) ) {
				$default_position                       = $allowed_positions[0];
				$normalized_settings['inpage_position'] = $default_position;
				$normalized_settings['position']        = $default_position;
			}
		}

		return $normalized_settings;
	}

	/**
	 * Validate campaign arguments.
	 *
	 * @param array $args Campaign arguments.
	 * @return true|\WP_Error
	 */
	public function validate_args( array $args ) {
		if ( ! $this->should_validate( $args ) ) {
			return true;
		}

		$campaign_id = absint( $args['id'] ?? 0 );

		if ( $campaign_id <= 0 ) {
			$result = Campaign_Validator::validate_required_fields( $args );

			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		$result = $this->validate_placements( $args );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$result = Campaign_Validator::validate_campaign_product_settings( $args );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return Campaign_Validator::validate_trigger_settings( $args );
	}


	/**
	 * Merge argument groups with their defaults.
	 *
	 * Defaults fill absent keys only; a stored empty string is kept so deliberately blanked display copy stays blank.
	 *
	 * @param array $args     Campaign arguments.
	 * @param array $defaults Default values.
	 * @param array $groups   Groups to merge.
	 * @return array
	 */
	protected function merge_default_groups(
		array $args,
		array $defaults,
		array $groups
	): array {
		foreach ( $groups as $group ) {
			$args[ $group ] = wp_parse_args(
				isset( $args[ $group ] ) && is_array( $args[ $group ] )
					? $args[ $group ]
					: array(),
				$defaults[ $group ] ?? array()
			);
		}

		return $args;
	}

	/**
	 * Restore blank display text from the campaign's centralized defaults.
	 *
	 * Runs after type-specific normalization, so legacy fields are already converted.
	 *
	 * @param array $campaign Normalized campaign data.
	 * @return array
	 */
	public function normalize_default_text( array $campaign ): array {
		$defaults = $this->get_create_defaults( $campaign );

		$text_defaults          = (array) ( $defaults['text_settings'] ?? array() );
		$text_fields_to_restore = array_diff(
			array_keys( $text_defaults ),
			array( 'badge_text' )
		);

		$campaign['text_settings'] = $this->fill_blank_text_fields(
			(array) ( $campaign['text_settings'] ?? array() ),
			$text_defaults,
			$text_fields_to_restore
		);

		$campaign['countdown_settings'] = $this->fill_blank_text_fields(
			(array) ( $campaign['countdown_settings'] ?? array() ),
			(array) ( $defaults['countdown_settings'] ?? array() ),
			array( 'message' )
		);

		$settings          = (array) ( $campaign['campaign_settings'] ?? array() );
		$settings_defaults = (array) (
			$defaults['campaign_settings'] ?? array()
		);

		$settings = $this->fill_blank_text_fields(
			$settings,
			$settings_defaults,
			array(
				'promo_message',
				'pre_reward_message',
				'success_message',
				'goal_completion_note',
				'cta_button_text',
				'coupon_button_text',
			)
		);

		$settings = $this->normalize_type_default_text( $settings, $settings_defaults );

		$tier_text_fields = array(
			'volume_discount' => array(
				'volume_gift_timer_message',
			),
		);

		$type = $this->get_type();

		if (
			isset( $tier_text_fields[ $type ] ) &&
			isset( $settings['tiers'] ) &&
			is_array( $settings['tiers'] )
		) {
			$tier_defaults = (array) (
				$settings_defaults['tiers'][0] ?? array()
			);

			foreach ( $settings['tiers'] as $index => $tier ) {
				if ( ! is_array( $tier ) ) {
					continue;
				}

				$settings['tiers'][ $index ] = $this->fill_blank_text_fields(
					$tier,
					$tier_defaults,
					$tier_text_fields[ $type ]
				);
			}
		}

		$campaign['campaign_settings'] = $settings;

		return $campaign;
	}

	/**
	 * Type-specific blank text restore. Types with their own settings blob override this.
	 *
	 * @param array $settings          Campaign settings.
	 * @param array $settings_defaults Default campaign settings.
	 * @return array
	 */
	protected function normalize_type_default_text( array $settings, array $settings_defaults ): array {
		unset( $settings_defaults );

		return $settings;
	}

	/**
	 * Fill selected blank text fields without changing other settings.
	 *
	 * @param array $values   Current values.
	 * @param array $defaults Centralized default values.
	 * @param array $keys     Display-text fields to inspect.
	 * @return array
	 */
	protected function fill_blank_text_fields(
		array $values,
		array $defaults,
		array $keys
	): array {
		foreach ( $keys as $key ) {
			$default = $defaults[ $key ] ?? null;

			if ( ! is_string( $default ) || '' === trim( $default ) ) {
				continue;
			}

			$value = $values[ $key ] ?? null;

			if (
				null === $value ||
				( is_string( $value ) && '' === trim( $value ) )
			) {
				$values[ $key ] = $default;
			}
		}

		return $values;
	}


	/**
	 * Get the current site timestamp.
	 *
	 * @return int
	 */
	protected function get_site_now_timestamp(): int {
		return current_datetime()->getTimestamp();
	}

	/**
	 * Parse a date and time using the site timezone.
	 *
	 * @param string $date      Date value.
	 * @param string $time      Time value.
	 * @param string $field_key Field name.
	 * @return int|\WP_Error
	 */
	protected function parse_site_datetime( $date, $time, $field_key ) {
		$date = trim( (string) $date );

		if ( '' === $date ) {
			return new \WP_Error(
				'missing_datetime',
				sprintf(
					/* translators: %s: Field name. */
					__( '%s is required.', 'revenue' ),
					$field_key
				)
			);
		}

		$value = $date;

		if ( ! empty( $time ) ) {
			$value .= ' ' . trim( $time );
		}

		try {
			$datetime = new \DateTimeImmutable( $value, wp_timezone() );
		} catch ( \Exception $e ) {
			return new \WP_Error(
				'invalid_datetime_format',
				sprintf(
					/* translators: 1: Field name, 2: Invalid value. */
					__( '%1$s has an invalid date/time format: %2$s', 'revenue' ),
					$field_key,
					$value
				)
			);
		}

		return $datetime->getTimestamp();
	}

	/**
	 * Get placement settings.
	 *
	 * @param array  $args Campaign arguments.
	 * @param string $page Placement key.
	 * @return array|null
	 */
	protected function get_placement_setting( array $args, string $page ): ?array {
		return $args['placement_settings'][ $page ] ?? null;
	}

	/**
	 * Get the default position for a placement.
	 *
	 * @param string $surface Placement key.
	 * @return string
	 */
	protected function get_default_position_for_surface( string $surface ): string {
		$surface    = sanitize_key( $surface );
		$definition = Campaign_Module_Map::get( $this->get_type() );

		$positions = isset( $definition['surfaces'][ $surface ] ) && is_array( $definition['surfaces'][ $surface ] )
			? array_values(
				array_filter(
					array_map( 'sanitize_key', $definition['surfaces'][ $surface ] )
				)
			)
			: array();

		return ! empty( $positions )
			? (string) $positions[0]
			: 'after_add_to_cart_form';
	}

	/**
	 * Get default placement settings.
	 *
	 * @param string $surface Placement key.
	 * @return array
	 */
	protected function get_default_placement_settings( string $surface ): array {
		return array(
			'display_style' => 'inpage',
			'position'      => $this->get_default_position_for_surface( $surface ),
			'delay_seconds' => 0,
		);
	}

	/**
	 * Normalize an in-page position.
	 *
	 * @param string $position Position.
	 * @return string
	 */
	protected function normalize_inpage_position( string $position ): string {
		$map = array(
			'before_add_to_cart'           => 'before_add_to_cart_form',
			'after_add_to_cart'            => 'after_add_to_cart_form',
			'before-add-cart'              => 'before_add_to_cart_form',
			'after-add-cart'               => 'after_add_to_cart_form',
			'before-single-product'        => 'before_single_product',
			'after-single-product'         => 'after_single_product',
			'after-single-product-summary' => 'after_single_product_summary',
			'before_content'               => 'before_cart',
		);

		return $map[ $position ] ?? ( $position ? $position : 'after_add_to_cart_form' );
	}

	/**
	 * Run the campaign.
	 *
	 * @param array|object $campaign Campaign.
	 * @param array        $context  Runtime context.
	 * @return void
	 */
	public function run_campaign( $campaign, array $context = array() ): void {
		do_action( 'revenue_campaign_run', $this->get_type(), $campaign, $context );
		do_action( 'revenue_campaign_' . $this->get_type() . '_run', $campaign, $context );
	}

	/**
	 * Render campaign output.
	 *
	 * @param string $placement Placement.
	 * @param array  $campaign  Campaign.
	 * @param string $view_type View type.
	 * @return string
	 */
	public function render_frontend(
		string $placement,
		array $campaign,
		string $view_type = 'inpage'
	): string {
		return $this->render_campaign_template(
			$campaign,
			$placement,
			$view_type
		);
	}

	/**
	 * Execute the template for frontend output, preserving return-only overrides.
	 *
	 * @param string        $placement Placement.
	 * @param array         $campaign Campaign data.
	 * @param string        $view_type View type.
	 * @param callable|null $on_flush Pure observer for explicitly flushed bytes.
	 * @return void
	 */
	public function display_frontend( string $placement, array $campaign, string $view_type = 'inpage', ?callable $on_flush = null ): void {
		if ( ! $this->supports_direct_frontend() ) {
			\Revenue\Includes\Templates\Template_Engine::display_legacy_renderer(
				function () use ( $placement, $campaign, $view_type ): string {
					return $this->render_frontend( $placement, $campaign, $view_type );
				}
			);
			return;
		}
		\Revenue\Includes\Templates\Campaign_Template_Renderer::instance()->display( $campaign, $this->get_type(), $placement, $view_type, $this, $on_flush );
	}

	/**
	 * Whether direct output can use the base renderer without bypassing overrides.
	 *
	 * @return bool
	 */
	final public function supports_direct_frontend(): bool {
		foreach ( array( 'render_frontend', 'render_campaign_template' ) as $method ) {
			$reflection = new \ReflectionMethod( $this, $method );
			if ( self::class !== $reflection->getDeclaringClass()->getName() ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Render the campaign template.
	 *
	 * @param array  $campaign  Campaign.
	 * @param string $placement Placement.
	 * @param string $view_type View type.
	 * @return string
	 */
	protected function render_campaign_template(
		array $campaign,
		string $placement,
		string $view_type = 'inpage'
	): string {
		return \Revenue\Includes\Templates\Campaign_Template_Renderer::instance()->render(
			$campaign,
			$this->get_type(),
			$placement,
			$view_type,
			$this
		);
	}

	// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Parameters are used by the included template.
	/**
	 * Render the in-page container.
	 *
	 * @param array  $campaign  Campaign.
	 * @param array  $args      Template arguments.
	 * @param string $output    Rendered output.
	 * @param string $placement Placement.
	 * @return void
	 */
	public function inpage_container(
		array $campaign,
		array $args,
		string $output,
		string $placement = ''
	): void {
		$template_file = \Revenue\Includes\Templates\Template_Locator::get_component_path(
			'inpage-container'
		);

		if ( file_exists( $template_file ) ) {
			include $template_file;
		}
	}

	/**
	 * Render the core wrapper with a template callback; preserve override inputs.
	 *
	 * @param array    $campaign Campaign data.
	 * @param callable $render_content Structural content callback.
	 * @param string   $output Complete markup for older wrapper overrides.
	 * @param string   $placement Placement context.
	 * @return bool Whether the core callback wrapper was used.
	 */
	public function display_inpage_container( array $campaign, callable $render_content, string $output = '', string $placement = '' ): bool {
		$template_file = \Revenue\Includes\Templates\Template_Locator::get_component_path( 'inpage-container' );
		if ( ! file_exists( $template_file ) ) {
			return false;
		}
		$direct = realpath( $template_file ) === realpath( dirname( __DIR__ ) . '/templates/components/inpage-container.php' );
		$args   = array();
		if ( ! $direct ) {
			unset( $render_content );
		}
		include $template_file;
		return $direct;
	}

	// phpcs:enable Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed

	/**
	 * Get supported placements.
	 *
	 * @return array
	 */
	public function get_valid_placements() {
		$definition = Campaign_Module_Map::get( $this->get_type() );
		$surfaces   = array_keys( (array) ( $definition['surfaces'] ?? array() ) );

		return ! empty( $surfaces )
			? $surfaces
			: array( 'product_page' );
	}

	/**
	 * Validate placement settings.
	 *
	 * @param array $args Campaign arguments.
	 * @return true|\WP_Error
	 */
	protected function validate_placements( array $args ) {
		if ( empty( $args['placement_settings'] ) || ! is_array( $args['placement_settings'] ) ) {
			return true;
		}

		return Campaign_Validator::validate_placement_settings(
			$args['placement_settings'],
			$this->get_valid_placements()
		);
	}

	/**
	 * Prepare a campaign for API responses.
	 *
	 * @param array $campaign Campaign data.
	 * @return array
	 */
	public function prepare_response( array $campaign ): array {
		$campaign = Campaign_Date_Util::apply_schedule_response_fields( $campaign );

		$campaign['template_id'] = Campaign_Module_Map::resolve_template_id( $campaign );

		$campaign['template_file'] = Campaign_Module_Map::resolve_template_file_id( $campaign );

		$campaign['campaign_placement'] = $this->resolve_valid_placement( $campaign );

		$campaign['placement_settings'] = is_array( $campaign['placement_settings'] ?? null )
			? $campaign['placement_settings']
			: array();

		if ( $this->has_placements_in_settings() ) {
			$campaign['campaign_placements'] = $this->resolve_active_placements_for_response( $campaign );
			if ( ! isset( $campaign['campaign_settings'] ) || ! is_array( $campaign['campaign_settings'] ) ) {
				$campaign['campaign_settings'] = array();
			}
			$campaign['campaign_settings']['active_pages'] = $campaign['campaign_placements'];
		}

		$campaign['offer_items'] = $this->enrich_offer_items_for_response(
			(array) ( $campaign['offer_items'] ?? array() )
		);

		$campaign = $this->resolve_trigger_type_for_response( $campaign );

		return $this->apply_ui_response_defaults( $campaign );
	}

	/**
	 * Resolve a valid placement.
	 *
	 * @param array $campaign Campaign data.
	 * @return string
	 */
	private function resolve_valid_placement( array $campaign ): string {
		$valid     = $this->get_valid_placements();
		$fallback  = $valid[0] ?? 'product_page';
		$placement = sanitize_key(
			(string) ( $campaign['campaign_placement'] ?? '' )
		);

		return in_array( $placement, $valid, true )
			? $placement
			: $fallback;
	}

	/**
	 * Whether active placements for this type live in campaign_settings.active_pages.
	 *
	 * @return bool
	 */
	private function has_placements_in_settings(): bool {
		return (bool) apply_filters( 'revenue_campaign_placements_in_settings', false, (string) $this->get_type() );
	}

	/**
	 * Resolve active placements for API/frontend responses.
	 *
	 * @param array $campaign Campaign data.
	 * @return string[]
	 */
	private function resolve_active_placements_for_response( array $campaign ): array {
		$valid = $this->get_valid_placements();

		$active = $this->normalize_active_placements(
			$campaign['campaign_placements'] ?? ( $campaign['campaign_settings']['active_pages'] ?? array() ),
			$valid
		);

		if ( empty( $active ) ) {
			$active = $this->normalize_active_placements(
				array_keys( (array) ( $campaign['placement_settings'] ?? array() ) ),
				$valid
			);
		}

		if ( empty( $active ) ) {
			$active = array( $this->resolve_valid_placement( $campaign ) );
		}

		return $active;
	}

	/**
	 * Resolve the trigger type.
	 *
	 * @param array $campaign Campaign data.
	 * @return array
	 */
	private function resolve_trigger_type_for_response( array $campaign ): array {
		if ( ! empty( $campaign['campaign_trigger_type'] ) ) {
			return $campaign;
		}

		$trigger_settings = $campaign['campaign_settings']['trigger_settings'] ?? array();

		$campaign['campaign_trigger_type'] = sanitize_key(
			(string) (
				$trigger_settings['trigger_type']
				?? 'specific_products'
			)
		);

		return $campaign;
	}

	/**
	 * Apply UI defaults shared by every campaign type.
	 *
	 * Seeded into `campaign_settings`, where the builder and templates read them.
	 *
	 * @param array $campaign Campaign data.
	 * @return array
	 */
	private function apply_ui_response_defaults( array $campaign ): array {
		$defaults = array(
			'animation_type'       => 'none',
			'product_click_action' => 'go_to_product_page',
			'in_cart_behavior'     => 'do_nothing',
		);

		$settings = isset( $campaign['campaign_settings'] ) && is_array( $campaign['campaign_settings'] )
			? $campaign['campaign_settings']
			: array();

		foreach ( $defaults as $key => $value ) {
			if ( empty( $settings[ $key ] ) ) {
				$settings[ $key ] = $value;
			}
		}

		$campaign['campaign_settings'] = $settings;

		return $campaign;
	}

	/**
	 * Enrich offer items.
	 *
	 * @param array $items Offer items.
	 * @return array
	 */
	protected function enrich_offer_items_for_response( array $items ): array {
		$helper = Campaign_Data_Helper::instance();

		foreach ( $items as &$item ) {
			$product_id = (int) ( $item['variation_id'] ?? $item['product_id'] ?? 0 );

			if ( ! $product_id ) {
				continue;
			}

			$product = wc_get_product( $product_id );

			if ( ! $product ) {
				continue;
			}

			$thumbnail = $helper->get_product_thumbnail_url( $product );

			$item_name             = (string) apply_filters( 'revenue_campaign_product_title', wp_strip_all_tags( $product->get_name() ), array( 'product' => $product, 'row' => $item, 'context' => 'campaign_response' ) );
			$item['item_id']       = $product_id;
			$item['item_name']     = $item_name;
			$item['name']          = $item_name;
			$item['thumbnail']     = $thumbnail;
			$item['imgSrc']        = $thumbnail;
			$item['regular_price'] = $product->get_regular_price();
			$item['url']           = get_permalink( $product_id );
		}

		unset( $item );

		return $items;
	}

	/**
	 * Return normalized offer-item rows for searchable offer_items table sync.
	 *
	 * @param array $args Campaign payload.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_offer_item_rows( array $args ): array {
		unset( $args );

		return array();
	}

	/**
	 * Return campaign-owned product rows used for display trigger matching.
	 *
	 * @param array $campaign Campaign payload.
	 * @return array<int, array<string, mixed>|int>
	 */
	public function get_owned_display_product_rows( array $campaign ): array {
		unset( $campaign );

		return array();
	}

	/**
	 * Role label stored on owned-product trigger rows.
	 *
	 * @return string
	 */
	public function get_owned_trigger_item_role(): string {
		return 'campaign_product';
	}

	/**
	 * Default subtotal calculation or cart-level logic.
	 *
	 * @param \WC_Cart $cart     The active WooCommerce cart.
	 * @param array    $campaign The full campaign data array.
	 * @return void
	 */
	public function apply_cart_rules( \WC_Cart $cart, array $campaign ) {
		// Default no-op.
	}

	/**
	 * Default concrete fee application logic.
	 *
	 * @param \WC_Cart $cart     The active WooCommerce cart.
	 * @param array    $campaign The full campaign data array.
	 * @return void
	 */
	public function apply_fee_rules( \WC_Cart $cart, array $campaign ) {
		// Default no-op.
	}
}
