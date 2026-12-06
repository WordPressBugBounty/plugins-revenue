<?php
/**
 * Reads, changes and saves campaigns for the AI tools.
 *
 * @package Revenue
 * @since   3.2.0
 */

namespace Revenue\Includes\MCP;

use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Legacy_V2\Legacy_V2_Router;
use Revenue\Includes\Utils\Campaign_Date_Util;

defined( 'ABSPATH' ) || exit;

/**
 * The shared core of the campaign tools.
 *
 * Campaigns are read and written through the `revenue/v1/campaigns` routes
 * (see `Rest_Gateway`), in the shape the WowRevenue builder edits. This class
 * turns friendly tool input into that shape and back: the settings every type
 * shares (name, status, schedule, pages, products it shows on, template)
 * here, and each type's own settings through `Campaign_Types` and `Fields`.
 *
 * Extensions that add tools for their own campaign types use the same
 * methods, so their input is checked and saved the same way.
 */
final class Campaign_Editor {

	/**
	 * Top-level campaign keys a change can touch. Only changed keys are sent.
	 *
	 * @var string[]
	 */
	const SAVED_KEYS = array(
		'campaign_name',
		'selectedOfferType',
		'campaign_status',
		'campaign_placement',
		'campaign_placements',
		'placement_settings',
		'campaign_settings',
		'text_settings',
		'design_settings',
		'countdown_settings',
		'template_id',
		'schedule_start_date',
		'schedule_start_time',
		'schedule_end_enabled',
		'schedule_end_date',
		'schedule_end_time',
	);

	/**
	 * Most pages one campaign is placed on.
	 *
	 * @var int
	 */
	const MAX_PLACEMENTS = 6;

	/**
	 * Load a campaign in the shape the builder edits.
	 *
	 * @param int $id Campaign ID.
	 * @return array|\WP_Error
	 */
	public static function find( int $id ) {
		$campaign = $id > 0 ? Rest_Gateway::request( 'GET', 'campaigns/' . $id ) : null;

		// The campaigns route serves v3 campaigns only; a v2 campaign is described from its row.
		if ( ( ! is_array( $campaign ) || empty( $campaign['id'] ) ) && $id > 0 && self::is_legacy( $id ) ) {
			$row      = Campaigns_DB::instance()->get_campaign_row( $id );
			$campaign = $row ? array_intersect_key( (array) $row, array_flip( array( 'id', 'campaign_name', 'campaign_type', 'campaign_status', 'campaign_start_date_time', 'campaign_end_date_time' ) ) ) : null;
		}
		if ( ! is_array( $campaign ) || empty( $campaign['id'] ) ) {
			return new \WP_Error(
				'revenue_mcp_not_found',
				sprintf(
					/* translators: %d: campaign ID. */
					__( 'Campaign %d not found. Use revenue-list-campaigns to find campaign IDs.', 'revenue' ),
					$id
				),
				array( 'status' => 404 )
			);
		}
		return $campaign;
	}

	/**
	 * Whether a campaign is a v2 campaign, which only the Legacy Campaigns
	 * screen can change.
	 *
	 * @param int $id Campaign ID.
	 * @return bool
	 */
	public static function is_legacy( int $id ): bool {
		return ! Legacy_V2_Router::is_native_v3_campaign_id( $id );
	}

	/**
	 * Input schema properties shared by the create and update tools of a set
	 * of types, followed by one settings object per type.
	 *
	 * @param array<string, array> $types      Types keyed by campaign type.
	 * @param bool                 $for_create Whether the schema is for creating.
	 * @return array
	 */
	public static function properties( array $types, bool $for_create ): array {
		$pages     = array();
		$positions = array();
		$triggers  = array();
		$templates = array();
		$help      = array();
		foreach ( array_keys( $types ) as $type ) {
			foreach ( Campaign_Types::surfaces( $type ) as $page => $page_positions ) {
				$pages[]   = $page;
				$positions = array_merge( $positions, $page_positions );
			}
			foreach ( Campaign_Types::trigger_descriptions( $type ) as $trigger => $description ) {
				$triggers[ $trigger ] = $trigger . ': ' . $description;
			}
			$type_templates = Campaign_Types::templates( $type );
			$templates      = array_merge( $templates, $type_templates );
			if ( count( $type_templates ) > 1 ) {
				$help[] = $type . ': ' . implode( ', ', $type_templates );
			}
		}

		$properties               = array(
			'name'   => Schema::string( __( 'Campaign name shown in the WowRevenue admin.', 'revenue' ), 200, 1 ),
			'active' => Schema::boolean( $for_create ? __( 'Whether the campaign goes live right away. Defaults to false, a draft the store owner can review first. Going live checks that the campaign is complete.', 'revenue' ) : __( 'true puts the campaign live, false makes it a draft. Going live checks that the campaign is complete.', 'revenue' ) ),
		);
		$properties['start_date'] = Schema::date( __( 'First day the campaign runs, YYYY-MM-DD in the store timezone. An empty string removes the start date.', 'revenue' ), true );
		$properties['start_time'] = Schema::time( __( 'Time on the start date, HH:MM. Defaults to 00:00.', 'revenue' ) );
		$properties['end_date']   = Schema::date( __( 'Last day the campaign runs, YYYY-MM-DD in the store timezone. An empty string removes the end date.', 'revenue' ), true );
		$properties['end_time']   = Schema::time( __( 'Time on the end date, HH:MM. Defaults to 00:00.', 'revenue' ) );

		if ( ! empty( $pages ) ) {
			$properties['placements'] = Schema::object_list(
				__( 'Pages the campaign shows on, and how. The list replaces the stored pages; pages a type does not support are refused.', 'revenue' ),
				Schema::object(
					array(
						'page'          => Schema::enum( __( 'Store page.', 'revenue' ), $pages ),
						'display_style' => Schema::enum( __( 'inpage: inside the page at position. Other styles, such as drawer or popup, show over the page and ignore position.', 'revenue' ), Campaign_Types::display_styles() ),
						'position'      => Schema::enum( __( 'Where on the page, for the inpage style. Each page accepts its own positions; revenue-get-store-overview lists them per type. Some types use a fixed position on some pages; the placements returned show where the campaign appears.', 'revenue' ), array_values( array_unique( $positions ) ) ),
					),
					array( 'page' )
				),
				self::MAX_PLACEMENTS
			);
		}
		if ( ! empty( $triggers ) ) {
			$properties['show_on']             = Schema::enum( __( 'Which products the campaign shows on.', 'revenue' ) . ' ' . implode( ' ', $triggers ) . '.', array_keys( $triggers ) );
			$properties['product_ids']         = Schema::id_list( __( 'Product or variation IDs for show_on values that use products. The list replaces the stored products. Find them with revenue-search-products.', 'revenue' ) );
			$properties['category_ids']        = Schema::id_list( __( 'Product category IDs for show_on values that use categories. The list replaces the stored categories. Find them with revenue-search-categories.', 'revenue' ) );
			$properties['exclude_product_ids'] = Schema::id_list( __( 'Product or variation IDs the campaign never shows on.', 'revenue' ) );
		}
		if ( ! empty( $templates ) ) {
			$properties['template'] = Schema::enum( trim( __( 'Layout of the campaign.', 'revenue' ) . ( empty( $help ) ? '' : ' ' . __( 'Templates per type:', 'revenue' ) . ' ' . implode( '; ', $help ) . '.' ) ), array_values( array_unique( $templates ) ) );
		}

		foreach ( $types as $type => $definition ) {
			if ( empty( $definition['fields'] ) ) {
				continue;
			}
			$properties[ $type ] = Fields::schema(
				$definition['fields'],
				sprintf(
					/* translators: 1: campaign type label, 2: campaign type. */
					__( 'Settings for a %1$s campaign. Only send this object when the campaign type is %2$s.', 'revenue' ),
					$definition['label'],
					$type
				)
			);
		}

		return $properties;
	}

	/**
	 * Apply tool input to a campaign.
	 *
	 * @param array  $campaign Campaign in the builder shape.
	 * @param array  $input    Tool input.
	 * @param array  $types    Types the tool handles, keyed by campaign type.
	 * @param string $type     Campaign type.
	 * @return array|\WP_Error The changed campaign.
	 */
	public static function apply( array $campaign, array $input, array $types, string $type ) {
		foreach ( array_keys( $types ) as $other ) {
			if ( $other !== $type && array_key_exists( $other, $input ) ) {
				return Fields::invalid(
					sprintf(
						/* translators: 1: settings object, 2: campaign type. */
						__( 'The "%1$s" settings do not apply to a %2$s campaign. Send settings in the object named after the campaign type.', 'revenue' ),
						$other,
						$type
					)
				);
			}
		}
		$definition = $types[ $type ];

		if ( array_key_exists( 'name', $input ) ) {
			$campaign['campaign_name'] = sanitize_text_field( (string) $input['name'] );
		}
		if ( array_key_exists( 'active', $input ) ) {
			$campaign['campaign_status'] = ! empty( $input['active'] ) ? 'publish' : 'draft';
		}

		$campaign = self::apply_schedule( $campaign, $input );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}

		if ( array_key_exists( 'placements', $input ) ) {
			if ( empty( $definition['placements'] ) ) {
				return Fields::invalid( __( 'This campaign type has its own product page, so it has no placements.', 'revenue' ) );
			}
			$campaign = self::apply_placements( $campaign, (array) $input['placements'], $type );
			if ( is_wp_error( $campaign ) ) {
				return $campaign;
			}
		}

		$campaign = self::apply_targets( $campaign, $input, $type, ! empty( $definition['targets'] ) );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}

		if ( array_key_exists( $type, $input ) ) {
			if ( ! is_array( $input[ $type ] ) ) {
				return Fields::invalid( __( 'Campaign settings must be an object.', 'revenue' ) );
			}
			$campaign = Fields::apply( $definition['fields'], $input[ $type ], $campaign, $type . '.' );
			if ( is_wp_error( $campaign ) ) {
				return $campaign;
			}
		}

		// After the type's settings, so a template sent with them wins over one they move.
		if ( array_key_exists( 'template', $input ) ) {
			$template = (string) $input['template'];
			$allowed  = Campaign_Types::templates( $type );
			if ( ! in_array( $template, $allowed, true ) ) {
				return Fields::invalid(
					sprintf(
						/* translators: %s: allowed templates. */
						__( 'This campaign type uses one of these templates: %s.', 'revenue' ),
						empty( $allowed ) ? __( 'none', 'revenue' ) : implode( ', ', $allowed )
					)
				);
			}
			$campaign['template_id']                    = $template;
			$campaign['design_settings']                = is_array( $campaign['design_settings'] ?? null ) ? $campaign['design_settings'] : array();
			$campaign['design_settings']['template_id'] = $template;
		}

		return $campaign;
	}

	/**
	 * Save the changed parts of a campaign.
	 *
	 * @param int   $id     Campaign ID.
	 * @param array $before Campaign as loaded.
	 * @param array $after  Campaign with the changes applied.
	 * @return array|\WP_Error The saved campaign, as the builder reads it.
	 */
	public static function save( int $id, array $before, array $after ) {
		$payload = self::changes( $before, $after );
		if ( empty( $payload ) ) {
			return $before;
		}
		$payload['campaign_type'] = (string) ( $before['campaign_type'] ?? '' );
		return Rest_Gateway::request( 'POST', 'campaigns/' . $id, $payload );
	}

	/**
	 * The top-level keys a change touched.
	 *
	 * @param array $before Campaign as loaded.
	 * @param array $after  Campaign with the changes applied.
	 * @return array
	 */
	public static function changes( array $before, array $after ): array {
		$payload = array();
		foreach ( self::SAVED_KEYS as $key ) {
			if ( array_key_exists( $key, $after ) && ( ! array_key_exists( $key, $before ) || $before[ $key ] !== $after[ $key ] ) ) {
				$payload[ $key ] = $after[ $key ];
			}
		}

		// The route rebuilds a schedule edge only from all of its keys; the stored row does not keep them.
		$edges = array(
			array( 'schedule_start_date', 'schedule_start_time' ),
			array( 'schedule_end_enabled', 'schedule_end_date', 'schedule_end_time' ),
		);
		foreach ( $edges as $keys ) {
			if ( empty( array_intersect_key( $payload, array_flip( $keys ) ) ) ) {
				continue;
			}
			foreach ( $keys as $key ) {
				if ( array_key_exists( $key, $after ) ) {
					$payload[ $key ] = $after[ $key ];
				}
			}
		}
		return $payload;
	}

	/**
	 * Describe a campaign for the assistant.
	 *
	 * @param array      $campaign   Campaign in the builder shape.
	 * @param array|null $definition Its type definition, null when no tool handles the type.
	 * @param bool       $full       Whether to include every setting.
	 * @return array
	 */
	public static function format( array $campaign, ?array $definition, bool $full ): array {
		$id     = (int) ( $campaign['id'] ?? 0 );
		$type   = (string) ( $campaign['campaign_type'] ?? '' );
		$legacy = self::is_legacy( $id );
		$output = array(
			'id'       => $id,
			'name'     => wp_specialchars_decode( (string) ( $campaign['campaign_name'] ?? '' ), ENT_QUOTES ),
			'type'     => $type,
			'active'   => 'publish' === ( $campaign['campaign_status'] ?? '' ),
			'editable' => ! $legacy && null !== $definition,
		);
		if ( $legacy ) {
			$output['note'] = __( 'A campaign from WowRevenue 2. Change it on the Legacy Campaigns screen, or convert it there.', 'revenue' );
		} elseif ( null === $definition ) {
			$output['note'] = __( 'This campaign type is not available on this site, so the campaign does not run. It can only be deleted.', 'revenue' );
		}
		$output += self::read_schedule( $campaign );
		if ( ! empty( $campaign['product_id'] ) ) {
			$output['product_id'] = (int) $campaign['product_id'];
		}

		if ( ! $full ) {
			return $output;
		}

		$output['edit_url'] = self::edit_url( $id, $type );
		if ( null === $definition || $legacy ) {
			return $output;
		}

		if ( ! empty( $definition['placements'] ) ) {
			$output['placements'] = self::read_placements( $campaign );
		}
		if ( ! empty( $definition['targets'] ) ) {
			$output += self::read_targets( $campaign );
		}
		if ( ! empty( Campaign_Types::templates( $type ) ) ) {
			$output['template'] = (string) ( $campaign['template_id'] ?? ( $campaign['design_settings']['template_id'] ?? '' ) );
		}
		$output[ $type ] = Fields::read( $definition['fields'], $campaign );

		$unavailable = is_array( $campaign['unavailable_features'] ?? null ) ? $campaign['unavailable_features'] : array();
		if ( ! empty( $unavailable ) ) {
			$output['unavailable_features'] = array_values( $unavailable );
		}
		if ( ! empty( $campaign['product_link'] ) && is_array( $campaign['product_link'] ) ) {
			$output['product_state'] = (string) ( $campaign['product_link']['state'] ?? '' );
		}
		return $output;
	}

	/**
	 * Address of the campaign in the WowRevenue builder.
	 *
	 * @param int    $id   Campaign ID.
	 * @param string $type Campaign type.
	 * @return string
	 */
	public static function edit_url( int $id, string $type ): string {
		/** This filter is documented in includes/services/class-campaign-service.php. */
		$route = (string) apply_filters( 'revenue_campaign_admin_route', 'bundles/' . $id, $type, $id );
		return add_query_arg( 'page', revenue()->get_admin_menu_slug(), admin_url( 'admin.php' ) ) . '#/' . $route;
	}

	/**
	 * Apply the schedule.
	 *
	 * @param array $campaign Campaign.
	 * @param array $input    Tool input.
	 * @return array|\WP_Error
	 */
	private static function apply_schedule( array $campaign, array $input ) {
		$current = self::read_schedule( $campaign );

		foreach ( array( 'start', 'end' ) as $edge ) {
			if ( ! array_key_exists( $edge . '_date', $input ) && ! array_key_exists( $edge . '_time', $input ) ) {
				continue;
			}
			$date = array_key_exists( $edge . '_date', $input ) ? (string) $input[ $edge . '_date' ] : $current[ $edge . '_date' ];
			$time = array_key_exists( $edge . '_time', $input ) ? (string) $input[ $edge . '_time' ] : $current[ $edge . '_time' ];

			if ( '' === $date ) {
				if ( array_key_exists( $edge . '_time', $input ) && ! array_key_exists( $edge . '_date', $input ) ) {
					/* translators: %s: setting name. */
					return Fields::invalid( sprintf( __( 'Send "%s" with the time.', 'revenue' ), $edge . '_date' ) );
				}
				if ( 'start' === $edge ) {
					$campaign['schedule_start_date'] = '';
				} else {
					$campaign['schedule_end_enabled'] = false;
				}
				$current[ $edge . '_date' ] = '';
				continue;
			}
			if ( ! Campaign_Date_Util::is_valid_schedule_date( $date ) ) {
				/* translators: %s: setting name. */
				return Fields::invalid( sprintf( __( '"%s" is not a valid calendar date.', 'revenue' ), $edge . '_date' ) );
			}
			$time = '' === $time ? '00:00' : $time;

			$campaign[ 'schedule_' . $edge . '_date' ] = $date;
			$campaign[ 'schedule_' . $edge . '_time' ] = $time;
			if ( 'end' === $edge ) {
				$campaign['schedule_end_enabled'] = true;
			}
			$current[ $edge . '_date' ] = $date;
			$current[ $edge . '_time' ] = $time;
		}

		if ( '' !== $current['start_date'] && '' !== $current['end_date'] && $current['start_date'] . ' ' . $current['start_time'] >= $current['end_date'] . ' ' . $current['end_time'] ) {
			return Fields::invalid( __( 'The campaign must end after it starts.', 'revenue' ) );
		}
		return $campaign;
	}

	/**
	 * Read the schedule.
	 *
	 * @param array $campaign Campaign.
	 * @return array{start_date: string, start_time: string, end_date: string, end_time: string}
	 */
	private static function read_schedule( array $campaign ): array {
		$out = array();
		foreach ( array( 'start', 'end' ) as $edge ) {
			$value = (string) ( $campaign[ 'campaign_' . $edge . '_date_time' ] ?? '' );
			$valid = '' !== $value && 0 !== strpos( $value, '0000-00-00' ) && preg_match( '/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/', $value, $match );

			$out[ $edge . '_date' ] = $valid ? $match[1] : '';
			$out[ $edge . '_time' ] = $valid ? $match[2] : '';
		}
		return $out;
	}

	/**
	 * Apply the pages a campaign shows on.
	 *
	 * @param array  $campaign   Campaign.
	 * @param array  $placements Placements sent.
	 * @param string $type       Campaign type.
	 * @return array|\WP_Error
	 */
	private static function apply_placements( array $campaign, array $placements, string $type ) {
		if ( empty( $placements ) ) {
			return Fields::invalid( __( 'A campaign needs at least one page in placements.', 'revenue' ) );
		}
		$surfaces = Campaign_Types::surfaces( $type );
		$styles   = Campaign_Types::display_styles();
		$existing = is_array( $campaign['placement_settings'] ?? null ) ? $campaign['placement_settings'] : array();
		$settings = array();

		foreach ( array_values( $placements ) as $index => $placement ) {
			$page = is_array( $placement ) ? (string) ( $placement['page'] ?? '' ) : '';
			if ( ! isset( $surfaces[ $page ] ) ) {
				return Fields::invalid(
					sprintf(
						/* translators: 1: setting name, 2: allowed pages. */
						__( '"%1$s": this campaign type shows on one of these pages: %2$s.', 'revenue' ),
						'placements[' . $index . '].page',
						implode( ', ', array_keys( $surfaces ) )
					)
				);
			}
			if ( isset( $settings[ $page ] ) ) {
				/* translators: %s: page. */
				return Fields::invalid( sprintf( __( 'The page %s is listed twice in placements.', 'revenue' ), $page ) );
			}

			$current = is_array( $existing[ $page ] ?? null ) ? $existing[ $page ] : array(
				'display_style' => 'inpage',
				'delay_seconds' => 0,
			);
			$style   = (string) ( $placement['display_style'] ?? ( $current['display_style'] ?? 'inpage' ) );
			if ( ! in_array( $style, $styles, true ) ) {
				/* translators: 1: setting name, 2: allowed values. */
				return Fields::invalid( sprintf( __( '"%1$s" must be one of: %2$s.', 'revenue' ), 'placements[' . $index . '].display_style', implode( ', ', $styles ) ) );
			}
			$current['display_style'] = $style;

			// A position sent for the wrong page is refused even for styles that show over the page.
			if ( isset( $placement['position'] ) && ! in_array( (string) $placement['position'], $surfaces[ $page ], true ) ) {
				return Fields::invalid(
					sprintf(
						/* translators: 1: setting name, 2: page, 3: allowed positions. */
						__( '"%1$s": on %2$s the position is one of: %3$s.', 'revenue' ),
						'placements[' . $index . '].position',
						$page,
						implode( ', ', $surfaces[ $page ] )
					)
				);
			}
			if ( ! Campaign_Types::is_overlay( $style ) ) {
				$position = (string) ( $placement['position'] ?? ( $current['inpage_position'] ?? ( $current['position'] ?? '' ) ) );
				if ( ! in_array( $position, $surfaces[ $page ], true ) ) {
					$position = (string) ( $surfaces[ $page ][0] ?? '' );
				}
				$current['position']        = $position;
				$current['inpage_position'] = $position;
			}
			$settings[ $page ] = $current;
		}

		$pages                           = array_keys( $settings );
		$campaign['placement_settings']  = $settings;
		$campaign['campaign_placements'] = $pages;
		$campaign['campaign_placement']  = $pages[0];
		return $campaign;
	}

	/**
	 * Read the pages a campaign shows on.
	 *
	 * @param array $campaign Campaign.
	 * @return array[]
	 */
	private static function read_placements( array $campaign ): array {
		$settings = is_array( $campaign['placement_settings'] ?? null ) ? $campaign['placement_settings'] : array();
		$out      = array();
		foreach ( $settings as $page => $placement ) {
			if ( ! is_array( $placement ) ) {
				continue;
			}
			$style = (string) ( $placement['display_style'] ?? 'inpage' );
			$item  = array(
				'page'          => (string) $page,
				'display_style' => $style,
			);
			if ( ! Campaign_Types::is_overlay( $style ) ) {
				$item['position'] = (string) ( $placement['inpage_position'] ?? ( $placement['position'] ?? '' ) );
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Apply which products the campaign shows on.
	 *
	 * @param array  $campaign Campaign.
	 * @param array  $input    Tool input.
	 * @param string $type     Campaign type.
	 * @param bool   $targets  Whether the type has targets.
	 * @return array|\WP_Error
	 */
	private static function apply_targets( array $campaign, array $input, string $type, bool $targets ) {
		$keys = array( 'show_on', 'product_ids', 'category_ids', 'exclude_product_ids' );
		if ( empty( array_intersect_key( $input, array_flip( $keys ) ) ) ) {
			return $campaign;
		}
		if ( ! $targets ) {
			return Fields::invalid( __( 'This campaign type has its own product page, so show_on, product_ids, category_ids and exclude_product_ids do not apply.', 'revenue' ) );
		}

		$settings = is_array( $campaign['campaign_settings'] ?? null ) ? $campaign['campaign_settings'] : array();
		$trigger  = is_array( $settings['trigger_settings'] ?? null ) ? $settings['trigger_settings'] : array();
		$before   = Campaign_Types::trigger_targets( (string) ( $trigger['trigger_type'] ?? '' ) );

		if ( array_key_exists( 'show_on', $input ) ) {
			$allowed = Campaign_Types::trigger_types( $type );
			if ( ! in_array( (string) $input['show_on'], $allowed, true ) ) {
				/* translators: %s: allowed values. */
				return Fields::invalid( sprintf( __( 'This campaign type shows on one of: %s.', 'revenue' ), implode( ', ', $allowed ) ) );
			}
			$trigger['trigger_type'] = (string) $input['show_on'];
		}
		$after = Campaign_Types::trigger_targets( (string) ( $trigger['trigger_type'] ?? '' ) );

		// IDs of one kind mean nothing for the other, so a switch between products and categories starts empty.
		if ( $after !== $before ) {
			$trigger['trigger_ids'] = array();
		}
		foreach ( array(
			'product_ids'  => 'products',
			'category_ids' => 'categories',
		) as $key => $kind ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			if ( $after !== $kind ) {
				return Fields::invalid(
					sprintf(
						/* translators: 1: setting name, 2: show_on value. */
						__( '"%1$s" does not apply when show_on is %2$s.', 'revenue' ),
						$key,
						(string) ( $trigger['trigger_type'] ?? '' )
					)
				);
			}
			$ids = 'products' === $kind ? Lookup::product_ids( (array) $input[ $key ], $key ) : Lookup::category_ids( (array) $input[ $key ], $key );
			if ( is_wp_error( $ids ) ) {
				return $ids;
			}
			$trigger['trigger_ids'] = $ids;
		}
		if ( array_key_exists( 'exclude_product_ids', $input ) ) {
			$ids = Lookup::product_ids( (array) $input['exclude_product_ids'], 'exclude_product_ids' );
			if ( is_wp_error( $ids ) ) {
				return $ids;
			}
			$trigger['trigger_exclude_product_ids'] = $ids;
		}

		$settings['trigger_settings']  = $trigger;
		$campaign['campaign_settings'] = $settings;
		return $campaign;
	}

	/**
	 * Read which products the campaign shows on.
	 *
	 * @param array $campaign Campaign.
	 * @return array
	 */
	private static function read_targets( array $campaign ): array {
		$trigger = $campaign['campaign_settings']['trigger_settings'] ?? array();
		$trigger = is_array( $trigger ) ? $trigger : array();
		$show_on = (string) ( $trigger['trigger_type'] ?? '' );
		$ids     = array_map( 'absint', (array) ( $trigger['trigger_ids'] ?? array() ) );
		$out     = array( 'show_on' => $show_on );

		$kind = Campaign_Types::trigger_targets( $show_on );
		if ( 'products' === $kind ) {
			$out['products'] = Lookup::product_references( $ids );
		} elseif ( 'categories' === $kind ) {
			$out['categories'] = Lookup::category_references( $ids );
		}
		$exclude = array_map( 'absint', (array) ( $trigger['trigger_exclude_product_ids'] ?? array() ) );
		if ( ! empty( $exclude ) ) {
			$out['excluded_products'] = Lookup::product_references( $exclude );
		}
		return $out;
	}
}
