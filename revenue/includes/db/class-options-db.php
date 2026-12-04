<?php
/**
 * Options DB gateway.
 *
 * @package Revenue
 */

namespace Revenue\Includes\DB;

use Revenue\Includes\Traits\SingletonTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Options Database Class
 */
class Options_DB {
	use SingletonTrait;

	/**
	 * Settings option key.
	 */
	const SETTINGS_KEY = 'revenue_settings';

	/**
	 * Get plugin settings.
	 *
	 * @return array
	 */
	public function get_settings() {
		$settings = get_option( self::SETTINGS_KEY, array() );

		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		return wp_parse_args( $settings, $this->get_default_settings() );
	}

	/**
	 * Get default settings.
	 *
	 * @return array
	 */
	public function get_default_settings() {
		$defaults = array(
			'enable_campaigns'         => 'yes',
			'enable_analytics'         => 'yes',
			'delete_data_on_uninstall' => 'no',
			'global_design_settings'   => array(
				'template_type' => 'light',
				'theme_colors'  => '#000000',
				'template_size' => 'medium',
			),
			'currency_position'        => get_option( 'woocommerce_currency_pos' ),
			'thousand_separator'       => get_option( 'woocommerce_price_thousand_sep' ),
			'decimal_separator'        => get_option( 'woocommerce_price_decimal_sep' ),
			'number_of_decimals'       => get_option( 'woocommerce_price_num_decimals' ),
		);

		return apply_filters( 'revenue_get_default_settings', $defaults );
	}

	/**
	 * Update plugin settings.
	 *
	 * @param array $data New settings data.
	 * @return bool
	 */
	public function update_settings( $data ) {
		if ( ! is_array( $data ) ) {
			return false;
		}

		$settings = $this->get_settings();
		$updated  = false;

		foreach ( $data as $key => $val ) {
			if ( 'global_design_settings' === $key && is_array( $val ) ) {
				$design = $settings[ $key ] ?? array();
				$val    = array_replace( is_array( $design ) ? $design : array(), $val );
			}
			if ( ! isset( $settings[ $key ] ) || $settings[ $key ] !== $val ) {
				$settings[ $key ] = $val;
				$updated          = true;
			}
		}

		if ( $updated ) {
			return update_option( self::SETTINGS_KEY, $settings );
		}

		return true;
	}

	/**
	 * Read option row directly from options table.
	 *
	 * @param string $option Option name.
	 * @return object|null Row object or null if not found.
	 */
	public function get_option_row( $option ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $wpdb->options WHERE option_name = %s LIMIT 1", $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fresh options row, bypasses option cache on purpose
	}

	/**
	 * Update or insert option directly in options table.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Value to set.
	 * @param string $autoload Whether to autoload (yes/no).
	 * @return bool True on success, false on failure.
	 */
	public function upsert_option( $option, $value, $autoload = 'yes' ) {
		global $wpdb;

		$row = $this->get_option_row( $option );

		if ( is_object( $row ) ) {
			return $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- options table write
				$wpdb->options,
				array( 'option_value' => $value, 'autoload' => $autoload ),
				array( 'option_name' => $option )
			) !== false;
		} else {
			return $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- options table write
				$wpdb->options,
				array( 'option_name' => $option, 'option_value' => $value, 'autoload' => $autoload )
			) !== false;
		}
	}
}
