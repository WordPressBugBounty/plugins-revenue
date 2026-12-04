<?php

/**
 * Template rendering helpers.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Templates;

defined( 'ABSPATH' ) || exit;

/**
 * Lightweight template engine for partial rendering.
 */
class Template_Engine {

	/**
	 * Run a callback and return what it printed. Buffers are always closed, even on a throw.
	 *
	 * @param callable $render Callback that prints output.
	 * @return string
	 */
	public static function capture( callable $render ): string {
		$level = ob_get_level();
		ob_start();
		try {
			$render();
			return self::capture_top_buffer( $level );
		} finally {
			self::discard_buffers_above( $level );
		}
	}

	/**
	 * Read a removable buffer above the caller's level.
	 *
	 * @param int $level Caller buffer level.
	 * @return string
	 */
	private static function capture_top_buffer( int $level ): string {
		if ( ob_get_level() <= $level || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
			throw new \RuntimeException( 'Could not close the campaign output buffer.' );
		}
		return (string) ob_get_clean();
	}

	/**
	 * Discard removable buffers created during rendering.
	 *
	 * @param int $level Caller buffer level.
	 * @return void
	 */
	private static function discard_buffers_above( int $level ): void {
		while ( ob_get_level() > $level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
			ob_end_clean();
		}
	}

	/**
	 * Execute a template callback and flush only after rendering succeeds.
	 *
	 * The optional transform rearranges generated template markup; it does not
	 * sanitize it. Templates must escape their dynamic fields at output.
	 *
	 * @param callable      $render       Template execution callback.
	 * @param callable|null $transform    Pure output-buffer transformation.
	 * @param callable|null $before_flush Callback after rendering, before output.
	 * @param callable|null $on_flush     Pure observer for explicit premature flushes.
	 * @return void
	 * @throws \RuntimeException If a template closes its owning buffer.
	 */
	public static function display( callable $render, ?callable $transform = null, ?callable $before_flush = null, ?callable $on_flush = null ): void {
		$level = ob_get_level();
		ob_start(
			static function ( string $buffer, int $phase ) use ( $transform, $on_flush ): string {
				if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
					return '';
				}
				if ( $phase & PHP_OUTPUT_HANDLER_FINAL ) {
					return null === $transform ? $buffer : $transform( $buffer );
				}
				if ( null !== $on_flush ) {
					$on_flush( $buffer );
					return '';
				}
				return $buffer;
			}
		);
		try {
			$render();
			if ( ob_get_level() > $level + 1 ) {
				// Keep capture()'s top-buffer contract for older template overrides.
				$output = self::capture_top_buffer( $level + 1 );
				self::discard_buffers_above( $level + 1 );
				if ( ob_get_level() !== $level + 1 ) {
					throw new \RuntimeException( 'Could not close the campaign output buffer.' );
				}
				ob_clean();
				self::display_legacy_renderer(
					static function () use ( $output ): string {
						return $output;
					}
				);
			}
			if ( ob_get_level() !== $level + 1 ) {
				throw new \RuntimeException( 'A campaign closed its owning output buffer.' );
			}
			if ( null !== $before_flush ) {
				$before_flush( (string) ob_get_contents() );
			}
			if ( ob_get_level() !== $level + 1 || ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new \RuntimeException( 'Could not close the campaign output buffer.' );
			}
			ob_end_flush();
		} finally {
			self::discard_buffers_above( $level );
		}
	}

	/**
	 * Capture all callback output, including explicit flushes, without leaking it.
	 *
	 * A supplied flush observer receives those early bytes separately, matching
	 * returning renderers whose flushed output precedes their returned markup.
	 *
	 * @param callable      $render Output-producing callback.
	 * @param callable|null $on_flush Pure observer for premature flushes.
	 * @return string
	 */
	public static function capture_buffered( callable $render, ?callable $on_flush = null ): string {
		$captured = '';
		$collect  = static function ( string $buffer ) use ( &$captured ): void {
			$captured .= $buffer;
		};
		self::display(
			$render,
			static function ( string $buffer ) use ( $collect ): string {
				$collect( $buffer );
				return '';
			},
			null,
			$on_flush ?? $collect
		);
		return $captured;
	}

	/**
	 * Print return-only renderer markup through the campaign HTML allowlist.
	 *
	 * Templates must enqueue styles/scripts separately and escape their fields.
	 * The final policy preserves supported SVG and controls, rejecting active HTML.
	 *
	 * @param callable $render Existing string-returning renderer.
	 * @return void
	 */
	public static function display_legacy_renderer( callable $render ): void {
		$returned = '';
		$printed  = self::capture_buffered(
			static function () use ( $render, &$returned ): void {
				$returned = $render();
			}
		);
		echo wp_kses( $printed . $returned, \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() );
	}

	/**
	 * Read the site-wide design settings stored in the plugin settings option.
	 *
	 * @return array
	 */
	public static function get_global_design_settings(): array {
		$settings    = get_option( \Revenue\Includes\DB\Options_DB::SETTINGS_KEY, array() );
		$global      = is_array( $settings['global_design_settings'] ?? null ) ? $settings['global_design_settings'] : array();
		$theme_color = (string) ( $global['theme_colors'] ?? '#000000' );
		$sanitized   = sanitize_hex_color( $theme_color );

		return array(
			'template_type' => sanitize_key( (string) ( $global['template_type'] ?? 'light' ) ),
			'theme_colors'  => '' !== $sanitized ? $sanitized : '#000000',
			'template_size' => sanitize_key( (string) ( $global['template_size'] ?? 'medium' ) ),
		);
	}
	/**
	 * Render a component partial and return markup.
	 *
	 * @param string $component_name Component filename without .php.
	 * @param array  $args Context args.
	 * @param string $campaign_folder Campaign folder slug.
	 * @return string
	 */
	public static function render_component( string $component_name, array $args = array(), string $campaign_folder = '' ): string {
		$path = self::resolve_component_path( $component_name, $args, $campaign_folder );
		return '' === $path ? '' : self::include_component( $path, $args );
	}

	/**
	 * Print a component whose dynamic fields are escaped in its template.
	 *
	 * Prefer this over echoing render_component() when no returned string is needed.
	 *
	 * @param string $component_name Component filename without .php.
	 * @param array  $args Context args.
	 * @param string $campaign_folder Campaign folder slug.
	 * @return void
	 */
	public static function display_component( string $component_name, array $args = array(), string $campaign_folder = '' ): void {
		$path = self::resolve_component_path( $component_name, $args, $campaign_folder );
		if ( '' === $path ) {
			return;
		}

		self::display_template(
			static function () use ( $path, $args ) {
				$component_args = $args;
				include $path;
			}
		);
	}

	/**
	 * Resolve the same filtered path for returning and displaying components.
	 *
	 * @param string $component_name Component filename without .php.
	 * @param array  $args Context args.
	 * @param string $campaign_folder Campaign folder slug.
	 * @return string
	 */
	private static function resolve_component_path( string $component_name, array $args, string $campaign_folder ): string {
		$path = Template_Locator::get_component_path( $component_name, $campaign_folder );
		$path = apply_filters( 'revenue_component_template_path', $path, $component_name, $campaign_folder, $args );
		if ( ! is_string( $path ) || '' === $path || ! file_exists( $path ) ) {
			return '';
		}

		return $path;
	}

	/**
	 * Render whatever claims a template slot. Empty when nothing does.
	 *
	 * @param string $slot Slot name.
	 * @param array  $data View data for the slot.
	 * @return string
	 */
	public static function render_slot( string $slot, array $data = array() ): string {
		$path = Template_Locator::get_slot_part_path( $slot, $data );
		if ( '' === $path ) {
			return '';
		}

		return self::include_slot_part( $path, $data );
	}

	/**
	 * Print the template claiming a slot; leaf templates escape their own fields.
	 *
	 * @param string $slot Slot name.
	 * @param array  $data View data.
	 * @return void
	 */
	public static function display_slot( string $slot, array $data = array() ): void {
		$path = Template_Locator::get_slot_part_path( $slot, $data );
		if ( '' !== $path ) {
			self::display_slot_part( $path, $data );
		}
	}

	/**
	 * Render a template part by name. Empty when the part file isn't found.
	 *
	 * @param string $part Part name relative to `parts/`, no extension.
	 * @param array  $data View data for the part.
	 * @return string
	 */
	public static function render_part( string $part, array $data = array() ): string {
		$path = Template_Locator::get_part_path( $part );
		if ( '' === $path ) {
			return '';
		}

		return self::include_slot_part( $path, $data );
	}

	/**
	 * Print a named template part using the returning API's local scope.
	 *
	 * @param string $part Part name relative to parts/, no extension.
	 * @param array  $data View data for the part.
	 * @return void
	 */
	public static function display_part( string $part, array $data = array() ): void {
		$path = Template_Locator::get_part_path( $part );
		if ( '' !== $path ) {
			self::display_slot_part( $path, $data );
		}
	}

	/**
	 * Keep the local variable contract used by returning slot/part includes.
	 *
	 * @param string $path Template path.
	 * @param array  $slot_data View data.
	 * @return void
	 */
	private static function display_slot_part( string $path, array $slot_data ): void {
		self::display_template(
			static function () use ( $path, $slot_data ) {
				include $path;
			}
		);
	}

	/**
	 * Flush template-owned output only on success, discarding it on exceptions.
	 *
	 * This accepts a template callback, not arbitrary HTML to be marked as safe.
	 * Dynamic values are escaped by the PHP template that prints them.
	 *
	 * @param callable $render Template include callback.
	 * @return void
	 */
	private static function display_template( callable $render ): void {
		$level = ob_get_level();
		ob_start();
		try {
			$render();
			if ( ob_get_level() === $level + 1 ) {
				if ( ! ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					throw new \RuntimeException( 'Could not close the campaign output buffer.' );
				}
				ob_end_flush();
			} else {
				// Match capture() for third-party templates leaving an extra buffer open:
				// return only the top buffer and discard all intermediate buffers.
				$output = self::capture_top_buffer( $level );
				self::discard_buffers_above( $level );
				if ( ob_get_level() !== $level ) {
					throw new \RuntimeException( 'Could not close the campaign output buffer.' );
				}
				self::display_legacy_renderer(
					static function () use ( $output ): string {
						return $output;
					}
				);
			}
		} finally {
			self::discard_buffers_above( $level );
		}
	}

	/**
	 * Isolated include scope for a slot part.
	 *
	 * @param string $path File path.
	 * @param array  $slot_data View data.
	 * @return string
	 */
	private static function include_slot_part( string $path, array $slot_data ): string {
		return self::capture(
			function () use ( $path, $slot_data ) {
				include $path;
			}
		);
	}

	/**
	 * Isolated include scope without extract().
	 *
	 * @param string $path File path.
	 * @param array  $args Render args.
	 * @return string
	 */
	private static function include_component( string $path, array $args ): string {
		return self::capture(
			function () use ( $path, $args ) {
				$component_args = $args; // read by the included component.
				include $path;
			}
		);
	}

	/**
	 * Compute and return dynamic CSS custom property inline styles based on campaign design settings.
	 *
	 * Global design settings take precedence over the per-campaign values so the
	 * storefront always reflects the site-wide design configuration.
	 *
	 * @param array $design_settings Merchant-configured design options.
	 * @return string
	 */
	public static function get_custom_design_styles( array $design_settings, string $forced_template_size = '' ): string {
		$settings = ( isset( $design_settings['design_settings'] ) && is_array( $design_settings['design_settings'] ) )
			? $design_settings['design_settings']
			: $design_settings;

		$settings = array_merge( $settings, self::get_global_design_settings() );

		if ( '' !== $forced_template_size ) {
			$settings['template_size'] = sanitize_key( $forced_template_size );
		}

		$theme_color   = (string) ( $settings['theme_colors'] ?? $settings['theme_color'] ?? '' );
		$template_type = (string) ( $settings['template_type'] ?? 'light' );
		$template_size = (string) ( $settings['template_size'] ?? 'medium' );

		$base_colors = array(
			'--base-1' => 'dark' === $template_type ? '#0d1117' : '#ffffff',
			'--base-2' => 'dark' === $template_type ? '#21262d' : '#ececec',
			'--base-3' => 'dark' === $template_type ? '#e6edf3' : '#0a0a0a',
			'--base-4' => 'dark' === $template_type ? '#8b949e' : '#4d4d4d',
			'--base-5' => 'dark' === $template_type ? '#484f57' : '#a3a3a3',
		);

		$size_vars = array(
			'large'  => array(
				'--responsive-factor-1'       => '1',
				'--responsive-factor-2'       => '2',
				'--responsive-factor-3'       => '3',
				'--responsive-factor-medium'  => '0',
				'--campaign-width-base'       => '620px',
				'--close-size-base'           => '32px',
				'--popup-close-position-base' => '-16px',
				'--image-max-base'            => '96px',
				'--min-qty-base'              => '32px',
				'--variation-width-base'      => '7.4rem',
				'--campaign-btn-size-base'    => '48px',
				'--qty-max-1-base'            => '148px',
				'--qty-max-2-base'            => '114px',
				'--product-btn-base'          => '36px',
				'--checkbox-size-base'        => '24px',
				'--checkbox-mark-base'        => '14px',
				'--border-radius-large-base'  => '12px',
				'--border-radius-1-base'      => '8px',
				'--border-radius-2-base'      => '8px',
				'--border-radius-3-base'      => '4px',

				'--font-size-1-base'          => '32px',
				'--font-size-2-base'          => '24px',
				'--font-size-3-base'          => '20px',
				'--font-size-4-base'          => '18px',
				'--font-size-5-base'          => '16px',
				'--font-size-6-base'          => '14px',
				'--gap-1-base'                => '24px',
				'--gap-2-base'                => '20px',
				'--gap-3-base'                => '16px',
				'--gap-4-base'                => '12px',
				'--gap-5-base'                => '10px',
				'--gap-6-base'                => '8px',
				'--gap-7-base'                => '4px',
				'--padding-1-base'            => '32px',
				'--padding-2-base'            => '20px',
				'--padding-3-base'            => '16px',
				'--padding-4-base'            => '12px',
				'--responsive-factor-fbt'     => '1',
				'--grid-product-width-base'   => '278px',
				'--fbt-plus-width-base'       => '24px',
				'--fbt-column-gap-base'       => '12px',
			),
			'medium' => array(
				'--responsive-factor-1'       => '0',
				'--responsive-factor-2'       => '1',
				'--responsive-factor-3'       => '2',
				'--responsive-factor-medium'  => '1',
				'--campaign-width-base'       => '480px',
				'--close-size-base'           => '26px',
				'--popup-close-position-base' => '-12px',
				'--image-max-base'            => '80px',
				'--min-qty-base'              => '24px',
				'--variation-width-base'      => '5.4rem',
				'--campaign-btn-size-base'    => '40px',
				'--qty-max-1-base'            => '124px',
				'--qty-max-2-base'            => '92px',
				'--product-btn-base'          => '28px',
				'--checkbox-size-base'        => '16px',
				'--checkbox-mark-base'        => '10px',
				'--border-radius-large-base'  => '8px',
				'--border-radius-1-base'      => '4px',
				'--border-radius-2-base'      => '4px',
				'--border-radius-3-base'      => '2px',
				'--font-size-1-base'          => '24px',
				'--font-size-2-base'          => '20px',
				'--font-size-3-base'          => '16px',
				'--font-size-4-base'          => '16px',
				'--font-size-5-base'          => '14px',
				'--font-size-6-base'          => '12px',
				'--gap-1-base'                => '20px',
				'--gap-2-base'                => '16px',
				'--gap-3-base'                => '12px',
				'--gap-4-base'                => '8px',
				'--gap-5-base'                => '6px',
				'--gap-6-base'                => '6px',
				'--gap-7-base'                => '2px',
				'--padding-1-base'            => '24px',
				'--padding-2-base'            => '16px',
				'--padding-3-base'            => '12px',
				'--padding-4-base'            => '8px',
				'--responsive-factor-fbt'     => '1',
				'--grid-product-width-base'   => '132px',
				'--fbt-plus-width-base'       => '16px',
				'--fbt-column-gap-base'       => '4px',
			),
			'small'  => array(
				'--responsive-factor-1'       => '0',
				'--responsive-factor-2'       => '0',
				'--responsive-factor-3'       => '1',
				'--responsive-factor-medium'  => '0',
				'--campaign-width-base'       => '382px',
				'--close-size-base'           => '20px',
				'--popup-close-position-base' => '-8px',
				'--image-max-base'            => '64px',
				'--min-qty-base'              => '24px',
				'--variation-width-base'      => '3.4rem',
				'--campaign-btn-size-base'    => '36px',
				'--qty-max-1-base'            => '112px',
				'--qty-max-2-base'            => '81px',
				'--product-btn-base'          => '24px',
				'--checkbox-size-base'        => '16px',
				'--checkbox-mark-base'        => '10px',
				'--border-radius-large-base'  => '8px',
				'--border-radius-1-base'      => '4px',
				'--border-radius-2-base'      => '2px',
				'--border-radius-3-base'      => '2px',
				'--font-size-1-base'          => '16px',
				'--font-size-2-base'          => '18px',
				'--font-size-3-base'          => '12px',
				'--font-size-4-base'          => '14px',
				'--font-size-5-base'          => '12px',
				'--font-size-6-base'          => '12px',
				'--gap-1-base'                => '16px',
				'--gap-2-base'                => '12px',
				'--gap-3-base'                => '8px',
				'--gap-4-base'                => '8px',
				'--gap-5-base'                => '6px',
				'--gap-6-base'                => '4px',
				'--gap-7-base'                => '2px',
				'--padding-1-base'            => '20px',
				'--padding-2-base'            => '12px',
				'--padding-3-base'            => '8px',
				'--padding-4-base'            => '8px',
				'--responsive-factor-fbt'     => '0',
				'--grid-product-width-base'   => '110px',
				'--fbt-plus-width-base'       => '12px',
				'--fbt-column-gap-base'       => '4px',
			),
		);

		$selected_size_vars        = $size_vars[ $template_size ] ?? $size_vars['medium'];
		$selected_size_vars        = (array) apply_filters( 'revenue_template_size_vars', $selected_size_vars, $template_size );
		$theme_color_light_alpha   = 'dark' === $template_type ? '24%' : '8%';
		$selected_background_alpha = 'dark' === $template_type ? '48%' : '16%';
		$resolved_theme            = $theme_color ?: ( 'dark' === $template_type ? '#ffffff' : '#000000' );
		$normalized_theme          = strtolower( $resolved_theme );
		$is_first_dark             = 'dark' === $template_type && '#ffffff' === $normalized_theme;
		$is_fourth_theme           = '#ffc107' === $normalized_theme;
		$inline_styles             = array(
			'--theme-color'             => $resolved_theme,
			'--theme-fixed'             => ( $is_first_dark || $is_fourth_theme ) ? '#1a1a1a' : '#ffffff',
			'--theme-color-light'       => 'color-mix(in srgb, var(--theme-color) ' . $theme_color_light_alpha . ', transparent)',
			'--theme-color-selected-bg' => 'color-mix(in srgb, var(--theme-color) ' . $selected_background_alpha . ', transparent)',
		);
		$inline_styles             = array_merge(
			$inline_styles,
			$base_colors,
			$selected_size_vars
		);

		$style_string = '';
		foreach ( $inline_styles as $prop => $val ) {
			$style_string .= esc_attr( $prop ) . ': ' . esc_attr( $val ) . '; ';
		}

		return $style_string;
	}

	public static function product_details_class( string $campaign_type ): string {
		$campaign_type = sanitize_key( $campaign_type );

		$classes = array( 'rev-product-details' );

		if ( '' !== $campaign_type ) {
			$classes[] = 'rev-product-' . str_replace( '_', '-', $campaign_type );
		}

		return implode( ' ', array_map( 'sanitize_html_class', $classes ) );
	}
}
