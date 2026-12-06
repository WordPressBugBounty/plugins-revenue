<?php
/**
 * Campaign tools.
 *
 * @package Revenue
 * @since   3.2.0
 */

namespace Revenue\Includes\MCP\Abilities;

use Revenue\Includes\Campaigns\Campaign_Module_Map;
use Revenue\Includes\MCP\Access;
use Revenue\Includes\MCP\Campaign_Editor;
use Revenue\Includes\MCP\Campaign_Types;
use Revenue\Includes\MCP\Fields;
use Revenue\Includes\MCP\Rest_Gateway;
use Revenue\Includes\MCP\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Lists, reads, creates, updates, duplicates and deletes campaigns.
 *
 * Writes go through the `revenue/v1/campaigns` routes, the same path as the
 * WowRevenue builder, so the registry checks, the write guards of linked
 * products and extensions, and the publish validation all apply. Campaigns
 * from WowRevenue 2 are listed but can only be changed on the Legacy
 * Campaigns screen.
 */
final class Campaign_Abilities {

	/**
	 * Return the tool definitions.
	 *
	 * @return array<string, array>
	 */
	public static function definitions(): array {
		$types = Campaign_Types::of_group( Campaign_Types::GROUP_CAMPAIGN );

		$type_help = array();
		foreach ( $types as $type => $definition ) {
			$type_help[] = $type . ': ' . $definition['description'];
		}

		return array(
			'revenue/list-campaigns'     => array(
				'label'        => __( 'List campaigns', 'revenue' ),
				'description'  => __( 'Lists WowRevenue campaigns, newest first, with their type, whether they are live, their schedule and whether the AI tools can change them.', 'revenue' ),
				'operation'    => Access::READ,
				'input_schema' => Schema::object(
					array(
						'search'   => Schema::string( __( 'Campaign name, or a campaign ID.', 'revenue' ), 100 ),
						'type'     => Schema::enum( __( 'Only campaigns of this type.', 'revenue' ), array_keys( $types ) ),
						'status'   => Schema::enum( __( 'live, draft or any. Defaults to any.', 'revenue' ), array( 'live', 'draft', 'any' ) ),
						'per_page' => Schema::integer( __( 'Campaigns per page. Defaults to 20.', 'revenue' ), 1, 100 ),
						'page'     => Schema::integer( __( 'Page of results, starting at 1.', 'revenue' ), 1, 10000 ),
					)
				),
				'callback'     => array( __CLASS__, 'list_campaigns' ),
			),
			'revenue/get-campaign'       => array(
				'label'        => __( 'Get a campaign', 'revenue' ),
				'description'  => __( 'Returns every setting of one campaign in the format revenue-update-campaign takes, plus its builder address. Read a campaign before changing it.', 'revenue' ),
				'operation'    => Access::READ,
				'input_schema' => Schema::object( array( 'id' => self::id_schema() ), array( 'id' ) ),
				'callback'     => array( __CLASS__, 'get_campaign' ),
			),
			'revenue/create-campaign'    => array(
				'label'        => __( 'Create a campaign', 'revenue' ),
				'description'  => __( 'Creates a campaign. Settings left out keep the type\'s defaults, as in the WowRevenue builder. Campaigns are drafts unless active is true; going live checks that the campaign is complete, for example that it has its products. Bundle and mix match products also get their WooCommerce product.', 'revenue' ),
				'operation'    => Access::WRITE,
				'input_schema' => self::campaign_schema( $types, true, $type_help ),
				'callback'     => array( __CLASS__, 'create_campaign' ),
			),
			'revenue/update-campaign'    => array(
				'label'        => __( 'Update a campaign', 'revenue' ),
				'description'  => __( 'Changes a campaign. Only the settings you send change; lists such as tiers, products or placements are replaced as a whole, so send the complete list. Set active to put a campaign live or back to draft.', 'revenue' ),
				'operation'    => Access::WRITE,
				'idempotent'   => true,
				'input_schema' => self::campaign_schema( $types, false, $type_help ),
				'callback'     => array( __CLASS__, 'update_campaign' ),
			),
			'revenue/duplicate-campaign' => array(
				'label'        => __( 'Duplicate a campaign', 'revenue' ),
				'description'  => __( 'Copies a campaign with all its settings. The copy is a draft. Bundle and mix match copies get their own product when they are first saved.', 'revenue' ),
				'operation'    => Access::WRITE,
				'input_schema' => Schema::object(
					array(
						'id'   => self::id_schema(),
						'name' => Schema::string( __( 'Name of the copy. Defaults to the original name with "(Copy)".', 'revenue' ), 200, 1 ),
					),
					array( 'id' )
				),
				'callback'     => array( __CLASS__, 'duplicate_campaign' ),
			),
			'revenue/delete-campaign'    => array(
				'label'        => __( 'Delete a campaign', 'revenue' ),
				'description'  => __( 'Permanently deletes a campaign. Past orders keep their records. A bundle or mix match product is unlinked and set to draft, not deleted. Confirm with the store owner first; setting active to false is the reversible choice.', 'revenue' ),
				'operation'    => Access::DELETE,
				'input_schema' => Schema::object( array( 'id' => self::id_schema() ), array( 'id' ) ),
				'callback'     => array( __CLASS__, 'delete_campaign' ),
			),
		);
	}

	/**
	 * List campaigns.
	 *
	 * @param array $input Tool input.
	 * @return array|\WP_Error
	 */
	public static function list_campaigns( array $input ) {
		$params = array(
			'per_page' => (int) ( $input['per_page'] ?? 20 ),
			'page'     => (int) ( $input['page'] ?? 1 ),
			'order_by' => 'id',
			'order'    => 'desc',
		);
		if ( ! empty( $input['search'] ) ) {
			$params['s'] = (string) $input['search'];
		}
		if ( ! empty( $input['type'] ) ) {
			$params['campaign_type'] = (string) $input['type'];
		}
		$status = (string) ( $input['status'] ?? 'any' );
		if ( 'any' !== $status ) {
			$params['campaign_status'] = 'live' === $status ? 'publish' : 'draft';
		}

		$data = Rest_Gateway::request( 'GET', 'campaigns', $params );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$types     = Campaign_Types::of_group( Campaign_Types::GROUP_CAMPAIGN );
		$campaigns = array();
		foreach ( (array) ( $data['campaigns'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$type   = (string) ( $item['campaign_type'] ?? '' );
			$legacy = ! empty( $item['is_legacy'] );
			$row    = array(
				'id'       => (int) ( $item['id'] ?? 0 ),
				'name'     => wp_specialchars_decode( (string) ( $item['campaign_name'] ?? '' ), ENT_QUOTES ),
				'type'     => $type,
				'active'   => 'publish' === ( $item['campaign_status'] ?? '' ),
				'editable' => ! $legacy && isset( $types[ $type ] ),
				'modified' => (string) ( $item['date_modified'] ?? '' ),
			);
			if ( $legacy ) {
				$row['legacy'] = true;
			}
			if ( ! empty( $item['product_id'] ) ) {
				$row['product_id'] = (int) $item['product_id'];
			}
			if ( ! empty( $item['unavailable_features'] ) ) {
				$row['has_unavailable_features'] = true;
			}
			$campaigns[] = $row;
		}

		return array(
			'total'     => (int) ( $data['pagination']['total'] ?? count( $campaigns ) ),
			'page'      => (int) ( $data['pagination']['paged'] ?? 1 ),
			'campaigns' => $campaigns,
		);
	}

	/**
	 * Get one campaign.
	 *
	 * @param array $input Tool input.
	 * @return array|\WP_Error
	 */
	public static function get_campaign( array $input ) {
		$campaign = Campaign_Editor::find( (int) $input['id'] );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		$types = Campaign_Types::types();
		$type  = (string) ( $campaign['campaign_type'] ?? '' );
		if ( isset( $types[ $type ] ) && Campaign_Types::GROUP_CAMPAIGN !== $types[ $type ]['group'] ) {
			return self::other_group( $types[ $type ] );
		}
		return array( 'campaign' => Campaign_Editor::format( $campaign, $types[ $type ] ?? null, true ) );
	}

	/**
	 * Create a campaign.
	 *
	 * @param array $input Tool input.
	 * @return array|\WP_Error
	 */
	public static function create_campaign( array $input ) {
		$types = Campaign_Types::of_group( Campaign_Types::GROUP_CAMPAIGN );
		$type  = (string) ( $input['type'] ?? '' );
		if ( ! isset( $types[ $type ] ) ) {
			/* translators: %s: allowed campaign types. */
			return Fields::invalid( sprintf( __( 'Unknown campaign type. Use one of: %s.', 'revenue' ), implode( ', ', array_keys( $types ) ) ) );
		}
		$definition = $types[ $type ];
		$active     = ! empty( $input['active'] );
		$changes    = array_diff_key( $input, array_flip( array( 'type', 'active' ) ) );

		// Check every value against the type's defaults before anything is created.
		$base = Campaign_Types::defaults( $type );
		unset( $base['campaign_version'], $base['product_id'] );
		$base['campaign_type']   = $type;
		$base['campaign_status'] = 'draft';

		// The builder always picks a template, and a new campaign needs one to go live.
		$template                               = Campaign_Module_Map::resolve_template_id( array( 'campaign_type' => $type ) );
		$base['template_id']                    = $template;
		$base['design_settings']                = is_array( $base['design_settings'] ?? null ) ? $base['design_settings'] : array();
		$base['design_settings']['template_id'] = $template;
		$campaign                               = Campaign_Editor::apply( $base, $changes, $types, $type );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}

		if ( empty( $definition['product_backed'] ) ) {
			$campaign['campaign_status'] = $active ? 'publish' : 'draft';
			$created                     = Rest_Gateway::request( 'POST', 'campaigns', $campaign );
			if ( is_wp_error( $created ) ) {
				return self::with_draft_hint( $created, $active );
			}
			return array( 'campaign' => Campaign_Editor::format( (array) $created, $definition, true ) );
		}

		// A product-backed campaign gets its product on its first save, as in the builder.
		$skeleton = Rest_Gateway::request(
			'POST',
			'campaigns',
			array(
				'campaign_type'   => $type,
				'campaign_name'   => $campaign['campaign_name'],
				'campaign_status' => 'draft',
				'template_id'     => $campaign['template_id'],
			)
		);
		if ( is_wp_error( $skeleton ) ) {
			return $skeleton;
		}
		$id    = (int) $skeleton['id'];
		$draft = Campaign_Editor::apply( (array) $skeleton, $changes, $types, $type );
		if ( is_wp_error( $draft ) ) {
			return $draft;
		}
		$payload                  = Campaign_Editor::changes( (array) $skeleton, $draft );
		$payload['campaign_type'] = $type;
		$payload['campaign_name'] = $draft['campaign_name'];
		$saved                    = Rest_Gateway::request( 'POST', 'campaigns/' . $id, $payload );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$result = array();
		if ( $active ) {
			$live = Rest_Gateway::request(
				'POST',
				'campaigns/' . $id,
				array(
					'campaign_type'   => $type,
					'campaign_status' => 'publish',
				)
			);
			if ( is_wp_error( $live ) ) {
				$result['activation_error'] = sprintf(
					/* translators: %s: reason. */
					__( 'The campaign was created as a draft but could not go live: %s Fix it with revenue-update-campaign and set active to true.', 'revenue' ),
					$live->get_error_message()
				);
			} else {
				$saved = $live;
			}
		}

		return array( 'campaign' => Campaign_Editor::format( (array) $saved, $definition, true ) ) + $result;
	}

	/**
	 * Update a campaign.
	 *
	 * @param array $input Tool input.
	 * @return array|\WP_Error
	 */
	public static function update_campaign( array $input ) {
		$id       = (int) $input['id'];
		$campaign = self::editable( $id );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		$types = Campaign_Types::of_group( Campaign_Types::GROUP_CAMPAIGN );
		$type  = (string) $campaign['campaign_type'];

		$changed = Campaign_Editor::apply( $campaign, array_diff_key( $input, array( 'id' => true ) ), $types, $type );
		if ( is_wp_error( $changed ) ) {
			return $changed;
		}
		$saved = Campaign_Editor::save( $id, $campaign, $changed );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return array( 'campaign' => Campaign_Editor::format( (array) $saved, $types[ $type ], true ) );
	}

	/**
	 * Duplicate a campaign.
	 *
	 * @param array $input Tool input.
	 * @return array|\WP_Error
	 */
	public static function duplicate_campaign( array $input ) {
		$campaign = self::editable( (int) $input['id'] );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		$copy = Rest_Gateway::request( 'POST', 'campaigns/' . (int) $input['id'] . '/clone' );
		if ( is_wp_error( $copy ) ) {
			return $copy;
		}
		$copy = (array) $copy;
		$id   = (int) ( $copy['id'] ?? 0 );

		// The route keeps the original's status; a copy going live at once would surprise the store owner.
		$payload = array();
		if ( 'publish' === ( $copy['campaign_status'] ?? '' ) ) {
			$payload['campaign_status'] = 'draft';
		}
		if ( ! empty( $input['name'] ) ) {
			$payload['campaign_name'] = sanitize_text_field( (string) $input['name'] );
		}
		if ( $id && ! empty( $payload ) ) {
			$payload['campaign_type'] = (string) $campaign['campaign_type'];
			$saved                    = Rest_Gateway::request( 'POST', 'campaigns/' . $id, $payload );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			$copy = (array) $saved;
		}

		$types = Campaign_Types::of_group( Campaign_Types::GROUP_CAMPAIGN );
		return array( 'campaign' => Campaign_Editor::format( $copy, $types[ (string) $campaign['campaign_type'] ] ?? null, true ) );
	}

	/**
	 * Delete a campaign.
	 *
	 * @param array $input Tool input.
	 * @return array|\WP_Error
	 */
	public static function delete_campaign( array $input ) {
		$id       = (int) $input['id'];
		$campaign = Campaign_Editor::find( $id );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		$types = Campaign_Types::types();
		$type  = (string) ( $campaign['campaign_type'] ?? '' );
		if ( isset( $types[ $type ] ) && Campaign_Types::GROUP_CAMPAIGN !== $types[ $type ]['group'] ) {
			return self::other_group( $types[ $type ] );
		}

		$result = Rest_Gateway::request( 'DELETE', 'campaigns/' . $id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array(
			'deleted' => true,
			'id'      => $id,
			'name'    => wp_specialchars_decode( (string) ( $campaign['campaign_name'] ?? '' ), ENT_QUOTES ),
			'type'    => $type,
		);
	}

	/**
	 * Load a campaign the campaign tools may change.
	 *
	 * @param int $id Campaign ID.
	 * @return array|\WP_Error
	 */
	private static function editable( int $id ) {
		$campaign = Campaign_Editor::find( $id );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		if ( Campaign_Editor::is_legacy( $id ) ) {
			return new \WP_Error( 'revenue_mcp_legacy_campaign', __( 'This campaign is from WowRevenue 2. Change it on the Legacy Campaigns screen, or convert it there to a new campaign first.', 'revenue' ), array( 'status' => 409 ) );
		}
		$types = Campaign_Types::types();
		$type  = (string) ( $campaign['campaign_type'] ?? '' );
		if ( ! isset( $types[ $type ] ) ) {
			return new \WP_Error( 'revenue_mcp_type_unavailable', __( 'This campaign type is not available on this site, so the campaign cannot be changed. It can only be deleted.', 'revenue' ), array( 'status' => 501 ) );
		}
		if ( Campaign_Types::GROUP_CAMPAIGN !== $types[ $type ]['group'] ) {
			return self::other_group( $types[ $type ] );
		}
		return $campaign;
	}

	/**
	 * Refuse a campaign that belongs to an extension's own tools.
	 *
	 * @param array $definition Type definition.
	 * @return \WP_Error
	 */
	private static function other_group( array $definition ): \WP_Error {
		$message = isset( $definition['tools_hint'] ) && is_string( $definition['tools_hint'] )
			? $definition['tools_hint']
			: __( 'This campaign is managed by its own tools, not the campaign tools.', 'revenue' );
		return new \WP_Error( 'revenue_mcp_other_tools', $message, array( 'status' => 400 ) );
	}

	/**
	 * Tell the assistant how to keep its work when going live failed.
	 *
	 * @param \WP_Error $error  Error.
	 * @param bool      $active Whether the campaign was to go live.
	 * @return \WP_Error
	 */
	private static function with_draft_hint( \WP_Error $error, bool $active ): \WP_Error {
		if ( ! $active ) {
			return $error;
		}
		return new \WP_Error(
			$error->get_error_code(),
			$error->get_error_message() . ' ' . __( 'Nothing was created. Create it with active false to save a draft, then complete it.', 'revenue' ),
			$error->get_error_data()
		);
	}

	/**
	 * Schema of a campaign ID.
	 *
	 * @return array
	 */
	private static function id_schema(): array {
		return Schema::integer( __( 'Campaign ID from revenue-list-campaigns.', 'revenue' ), 1 );
	}

	/**
	 * Input schema of the create and update tools.
	 *
	 * @param array<string, array> $types      Campaign types.
	 * @param bool                 $for_create Whether the schema is for creating.
	 * @param string[]             $type_help  Type descriptions.
	 * @return array
	 */
	private static function campaign_schema( array $types, bool $for_create, array $type_help ): array {
		$properties = array();
		if ( $for_create ) {
			$properties['type'] = Schema::enum( __( 'Campaign type.', 'revenue' ) . ' ' . implode( ' ', $type_help ), array_keys( $types ) );
		} else {
			$properties['id'] = self::id_schema();
		}
		$properties += Campaign_Editor::properties( $types, $for_create );

		return Schema::object( $properties, $for_create ? array( 'type', 'name' ) : array( 'id' ) );
	}
}
