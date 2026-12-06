<?php
/**
 * Settings the AI tools can read and change.
 *
 * @package Revenue
 * @since   3.2.0
 */

namespace Revenue\Includes\MCP;

use Revenue\Includes\DB\Options_DB;

defined( 'ABSPATH' ) || exit;

/**
 * Describes the WowRevenue settings to the settings tools.
 *
 * Only settings that WowRevenue applies are listed: the global design, which
 * every campaign uses, and the data removal setting, which assistants may
 * read but not change. Sections are saved through the `revenue/v1/settings`
 * route the Settings screen uses. Extensions add sections with the
 * `revenue_mcp_settings_sections` filter.
 */
final class Settings_Catalog {

	/**
	 * Return the settings sections keyed by section ID.
	 *
	 * Each section has `label`, `fields`, a `read` callable that returns the
	 * current values keyed by setting key, and a `save` callable that receives
	 * the changed values keyed by setting key and returns true or a WP_Error.
	 *
	 * Each field has `label`, `type` (toggle, choice, color, text or number),
	 * optional `options`, `help` and `read_only` (the reason it cannot be
	 * changed here).
	 *
	 * @return array<string, array>
	 */
	public static function sections(): array {
		$sections = array(
			'design'  => array(
				'label'  => __( 'Global design', 'revenue' ),
				'fields' => array(
					'template_type' => array(
						'label'   => __( 'Color mode', 'revenue' ),
						'type'    => 'choice',
						'options' => array( 'light', 'dark' ),
						'help'    => __( 'Light or dark campaign templates on the store. A default theme color follows the mode.', 'revenue' ),
					),
					'theme_colors'  => array(
						'label' => __( 'Theme color', 'revenue' ),
						'type'  => 'color',
						'help'  => __( 'Accent color of every campaign, as a hex color such as #00a464.', 'revenue' ),
					),
					'template_size' => array(
						'label'   => __( 'Size', 'revenue' ),
						'type'    => 'choice',
						'options' => array( 'small', 'medium', 'large' ),
						'help'    => __( 'Size of text, images and buttons in every campaign.', 'revenue' ),
					),
				),
				'read'   => array( __CLASS__, 'read_design' ),
				'save'   => array( __CLASS__, 'save_design' ),
			),
			'general' => array(
				'label'  => __( 'General', 'revenue' ),
				'fields' => array(
					'delete_data_on_uninstall' => array(
						'label'     => __( 'Delete data on uninstall', 'revenue' ),
						'type'      => 'toggle',
						'help'      => __( 'Whether removing the plugin deletes every campaign, its analytics and the WowRevenue settings.', 'revenue' ),
						'read_only' => __( 'It decides whether uninstalling deletes every campaign, so only the store owner can change it.', 'revenue' ),
					),
				),
				'read'   => array( __CLASS__, 'read_general' ),
				'save'   => array( __CLASS__, 'save_general' ),
			),
		);

		/**
		 * Filters the settings sections of the WowRevenue AI tools.
		 *
		 * Save through the code your own settings screen uses, so its checks
		 * apply. Never list secrets such as license or API keys.
		 *
		 * @since 3.2.0
		 *
		 * @param array<string, array> $sections Sections keyed by section ID.
		 */
		$sections = apply_filters( 'revenue_mcp_settings_sections', $sections );

		$valid = array();
		foreach ( is_array( $sections ) ? $sections : array() as $id => $section ) {
			if ( ! is_string( $id ) || ! is_array( $section ) || ! isset( $section['label'], $section['fields'], $section['read'], $section['save'] ) || ! is_array( $section['fields'] ) || ! is_callable( $section['read'] ) || ! is_callable( $section['save'] ) ) {
				continue;
			}
			foreach ( $section['fields'] as $key => $field ) {
				if ( ! is_string( $key ) || ! is_array( $field ) || ! isset( $field['label'], $field['type'] ) || self::is_secret( $key ) ) {
					unset( $section['fields'][ $key ] );
				}
			}
			$valid[ $id ] = $section;
		}
		return $valid;
	}

	/**
	 * Validate and convert one text value sent by an assistant.
	 *
	 * @param string $key   Setting key.
	 * @param array  $field Field definition.
	 * @param string $value Value as text.
	 * @return mixed|\WP_Error
	 */
	public static function normalize( string $key, array $field, string $value ) {
		$value = trim( $value );
		switch ( $field['type'] ) {
			case 'toggle':
				if ( ! in_array( strtolower( $value ), array( 'yes', 'no', 'true', 'false', '1', '0', 'on', 'off' ), true ) ) {
					/* translators: %s: setting key. */
					return self::invalid( sprintf( __( '%s: use "yes" or "no".', 'revenue' ), $key ) );
				}
				return rest_sanitize_boolean( $value ) ? 'yes' : 'no';
			case 'choice':
				$options = array_map( 'strval', (array) ( $field['options'] ?? array() ) );
				if ( ! in_array( $value, $options, true ) ) {
					/* translators: 1: setting key, 2: allowed values. */
					return self::invalid( sprintf( __( '%1$s: use one of %2$s.', 'revenue' ), $key, implode( ', ', $options ) ) );
				}
				return $value;
			case 'color':
				$color = sanitize_hex_color( $value );
				if ( empty( $color ) ) {
					/* translators: %s: setting key. */
					return self::invalid( sprintf( __( '%s: use a hex color such as #00a464.', 'revenue' ), $key ) );
				}
				return strtolower( $color );
			case 'number':
				if ( ! is_numeric( $value ) ) {
					/* translators: %s: setting key. */
					return self::invalid( sprintf( __( '%s: use a number.', 'revenue' ), $key ) );
				}
				return 0 + $value;
			default:
				return mb_substr( sanitize_text_field( $value ), 0, 500 );
		}
	}

	/**
	 * Current global design.
	 *
	 * @return array
	 */
	public static function read_design(): array {
		$settings = Options_DB::get_instance()->get_settings();
		$design   = is_array( $settings['global_design_settings'] ?? null ) ? $settings['global_design_settings'] : array();
		return wp_parse_args(
			$design,
			array(
				'template_type' => 'light',
				'theme_colors'  => '#000000',
				'template_size' => 'medium',
			)
		);
	}

	/**
	 * Save the global design the way the Settings screen does.
	 *
	 * @param array $changes Changed values.
	 * @return true|\WP_Error
	 */
	public static function save_design( array $changes ) {
		$design = array_replace( self::read_design(), $changes );

		// As on the screen: a default theme color follows a mode change.
		if ( isset( $changes['template_type'] ) && ! isset( $changes['theme_colors'] ) && in_array( strtolower( (string) $design['theme_colors'] ), array( '#000000', '#ffffff' ), true ) ) {
			$design['theme_colors'] = 'dark' === $design['template_type'] ? '#ffffff' : '#000000';
		}

		$result = Rest_Gateway::request( 'POST', 'settings', array( 'data' => array( 'global_design_settings' => $design ) ) );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Current general settings.
	 *
	 * @return array
	 */
	public static function read_general(): array {
		$settings = Options_DB::get_instance()->get_settings();
		return array(
			'delete_data_on_uninstall' => 'yes' === ( $settings['delete_data_on_uninstall'] ?? 'no' ) ? 'yes' : 'no',
		);
	}

	/**
	 * General settings are read-only for assistants.
	 *
	 * @return \WP_Error
	 */
	public static function save_general() {
		return new \WP_Error( 'revenue_mcp_setting_read_only', __( 'These settings can only be changed on the Settings screen.', 'revenue' ) );
	}

	/**
	 * Whether a key looks like a secret, which is never listed.
	 *
	 * @param string $key Setting key.
	 * @return bool
	 */
	private static function is_secret( string $key ): bool {
		return 1 === preg_match( '/secret|password|token|license|api_key|private_key/i', $key );
	}

	/**
	 * Build a validation error.
	 *
	 * @param string $message Message.
	 * @return \WP_Error
	 */
	private static function invalid( string $message ): \WP_Error {
		return new \WP_Error( 'revenue_mcp_setting_invalid', $message, array( 'status' => 400 ) );
	}
}
