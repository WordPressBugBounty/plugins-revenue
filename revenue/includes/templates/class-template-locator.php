<?php
/**
 * Template path locator.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Templates;

defined( 'ABSPATH' ) || exit;

use Revenue\Includes\Campaigns\Campaign_Module_Map;
use Revenue\Includes\Extensions\Contracts\Template_Slot_Entry;
use Revenue\Includes\Extensions\Extensions;

/**
 * Template Locator class.
 */
class Template_Locator {

	/**
	 * Register free's own template directory into the `template_roots` registry.
	 * Called once, from `init_classes()`, before `revenue_register_extensions` fires.
	 *
	 * @return void
	 */
	public static function register_builtin_template_root(): void {
		$registry = Extensions::registry( 'template_roots' );

		if ( $registry->has( 'free' ) ) {
			return;
		}

		$registry->register( 'free', new Template_Root_Definition( 'free', REVENUE_PATH . 'includes/templates', 0 ) );
	}

	/**
	 * Get campaign template path.
	 *
	 * @param array  $campaign    Campaign data.
	 * @param string $view_type   View type (inpage, popup, etc).
	 * @param string $folder_path Campaign folder path.
	 * @return string
	 */
	public static function get_campaign_path( $campaign, $view_type = 'inpage', $folder_path = '' ) {
		$campaign      = (array) $campaign;
		$campaign_type = sanitize_key( (string) ( $campaign['campaign_type'] ?? '' ) );
		$folder_path   = '' !== (string) $folder_path ? (string) $folder_path : Campaign_Module_Map::template_folder( $campaign_type );
		$file_id       = Campaign_Module_Map::resolve_template_file_id( $campaign );

		// Try loading pagewise/surface-specific template override first (e.g. template1-shop-page.php)
		$placement = $campaign['placment'] ?? $campaign['placement'] ?? '';
		if ( ! empty( $placement ) ) {
			$surface_suffix    = str_replace( '_', '-', sanitize_key( $placement ) );
			$surface_file_name = "{$file_id}-{$surface_suffix}.php";
			$surface_file_path = self::resolve_campaign_template_path( $folder_path, $surface_file_name, $campaign );
			if ( file_exists( $surface_file_path ) ) {
				return $surface_file_path;
			}
		}

		$file_name = $file_id . '.php';

		return self::resolve_campaign_template_path( $folder_path, $file_name, $campaign );
	}

	/**
	 * Resolve campaign template path from the canonical templates structure.
	 *
	 * @param string $folder_path Campaign type folder.
	 * @param string $file_name   Template file name.
	 * @param array  $campaign    Campaign payload.
	 * @return string
	 */
	public static function resolve_campaign_template_path( $folder_path, $file_name, array $campaign = array() ) {
		$modern     = REVENUE_PATH . 'includes/templates/campaigns/' . $folder_path . '/' . $file_name;
		$candidates = self::campaign_template_candidates( $folder_path, $file_name, $campaign );
		foreach ( $candidates as $candidate ) {
			if ( is_string( $candidate ) && '' !== $candidate && file_exists( $candidate ) ) {
				return $candidate;
			}
		}

		if ( function_exists( 'do_action' ) ) {
			do_action( 'revenue_campaign_template_missing', $folder_path, $file_name, $modern );
		}

		return $modern;
	}

	/**
	 * Locate component partial path with theme override priority.
	 *
	 * @param string $component_name Component partial name (without extension).
	 * @param string $folder_path Campaign type folder (optional).
	 * @return string
	 */
	public static function get_component_path( string $component_name, string $folder_path = '' ): string {
		$file_name  = $component_name . '.php';
		$base       = REVENUE_PATH . 'includes/templates/components/' . $file_name;
		$candidates = array();

		foreach ( self::theme_template_bases() as $theme_base ) {
			if ( '' !== $folder_path ) {
				$candidates[] = $theme_base . '/campaigns/' . $folder_path . '/components/' . $file_name;
			}
			$candidates[] = $theme_base . '/components/' . $file_name;
		}

		foreach ( self::ordered_template_roots() as $root ) {
			if ( '' !== $folder_path ) {
				$candidates[] = $root . '/campaigns/' . $folder_path . '/components/' . $file_name;
			}
			$candidates[] = $root . '/components/' . $file_name;
		}

		/**
		 * Filter component template candidates.
		 *
		 * @param array  $candidates     Ordered file candidates.
		 * @param string $component_name Component partial name.
		 * @param string $folder_path    Campaign type folder.
		 */
		$candidates = apply_filters( 'revenue_component_template_candidates', $candidates, $component_name, $folder_path );

		foreach ( $candidates as $candidate ) {
			if ( is_string( $candidate ) && '' !== $candidate && file_exists( $candidate ) ) {
				return $candidate;
			}
		}

		return $base;
	}

	/**
	 * Find the template part a slot resolves to, or '' when nothing claims it.
	 *
	 * @param string $slot Slot name.
	 * @param array  $data View data for the slot.
	 * @return string
	 */
	public static function get_slot_part_path( string $slot, array $data = array() ): string {
		self::register_builtin_template_root();

		$part = null;
		foreach ( Extensions::registry( 'template_roots' )->all() as $entry ) {
			if ( $entry instanceof Template_Slot_Entry ) {
				$part = $entry->template_part( $slot );
				if ( is_string( $part ) && '' !== $part ) {
					break;
				}
			}
		}

		/**
		 * Claim a template slot. Return the part name (relative to `parts/`, no extension).
		 *
		 * @param string|null $part Part name claimed so far.
		 * @param string      $slot Slot name.
		 * @param array       $data View data for the slot.
		 */
		$part = apply_filters( 'revenue_campaign_template_slot_part', $part, $slot, $data );

		return is_string( $part ) ? self::get_part_path( $part ) : '';
	}

	/**
	 * Find a template part file by name across the template roots, or '' when it isn't there.
	 *
	 * @param string $part Part name relative to `parts/`, no extension.
	 * @return string
	 */
	public static function get_part_path( string $part ): string {
		if ( '' === $part || ! preg_match( '#^[a-z0-9_/-]+$#', $part ) || false !== strpos( $part, '..' ) ) {
			return '';
		}

		self::register_builtin_template_root();

		foreach ( self::ordered_template_roots() as $root ) {
			$candidate = $root . '/parts/' . $part . '.php';
			if ( file_exists( $candidate ) ) {
				return $candidate;
			}
		}

		return '';
	}

	/**
	 * Build candidate list for campaign template lookup.
	 *
	 * @param string $folder_path Campaign type folder.
	 * @param string $file_name Template file.
	 * @param array  $campaign Campaign payload.
	 * @return array
	 */
	private static function campaign_template_candidates( string $folder_path, string $file_name, array $campaign ): array {
		$candidates = array();
		foreach ( self::theme_template_bases() as $theme_base ) {
			$candidates[] = $theme_base . '/campaigns/' . $folder_path . '/' . $file_name;
		}
		foreach ( self::ordered_template_roots() as $root ) {
			$candidates[] = $root . '/campaigns/' . $folder_path . '/' . $file_name;
		}

		/**
		 * Filter campaign template candidates.
		 *
		 * @param array  $candidates Ordered file candidates.
		 * @param string $folder_path Campaign type folder.
		 * @param string $file_name Template filename.
		 * @param array  $campaign Campaign payload.
		 */
		return apply_filters( 'revenue_campaign_template_candidates', $candidates, $folder_path, $file_name, $campaign );
	}

	/**
	 * `template_roots` registry paths, highest priority first.
	 *
	 * @return string[]
	 */
	private static function ordered_template_roots(): array {
		// Idempotent: guards against a consumer resolving a template before the
		// priority-11 registration in `init_classes()` runs. See Campaign_Module_Map::all().
		self::register_builtin_template_root();

		$entries = Extensions::registry( 'template_roots' )->all();

		uasort(
			$entries,
			static function ( $a, $b ) {
				return $b->priority() <=> $a->priority();
			}
		);

		return array_map(
			static function ( $entry ) {
				return $entry->path();
			},
			array_values( $entries )
		);
	}

	/**
	 * Get child+parent theme revenue template base dirs.
	 *
	 * @return array
	 */
	private static function theme_template_bases(): array {
		$paths = array();
		if ( function_exists( 'get_stylesheet_directory' ) ) {
			$paths[] = trailingslashit( get_stylesheet_directory() ) . 'revenue';
		}
		if ( function_exists( 'get_template_directory' ) ) {
			$template_dir = trailingslashit( get_template_directory() ) . 'revenue';
			if ( ! in_array( $template_dir, $paths, true ) ) {
				$paths[] = $template_dir;
			}
		}
		return $paths;
	}
}
