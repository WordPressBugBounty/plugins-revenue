<?php
/**
 * Shortcode Dispatcher for Legacy V2 vs Native V3 Campaigns.
 *
 * @package Revenue\Includes\Legacy_V2
 */

namespace Revenue\Includes\Legacy_V2;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Legacy_V2_Shortcode_Dispatcher {

	/**
	 * Register shortcode handlers.
	 */
	public static function init() {
		$shortcode_tag = apply_filters( 'revenue_get_campaign_shortcode_tag', 'revenue_campaign' );
		add_shortcode( $shortcode_tag, array( __CLASS__, 'render_shortcode' ) );
		add_shortcode( 'revenue_offer', array( __CLASS__, 'render_shortcode' ) );
	}

	/**
	 * Render shortcode dynamically based on campaign runtime.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string HTML output.
	 */
	public static function render_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'id' => 0,
			),
			$atts,
			'revenue_campaign'
		);

		$campaign_id = (int) $atts['id'];
		if ( ! $campaign_id ) {
			return '';
		}

		$runtime = Legacy_V2_Router::get_runtime_for_campaign_id( $campaign_id );
		if ( 'v2' === $runtime ) {
			return self::render_v2_campaign( $campaign_id );
		}

		if ( 'v3' === $runtime ) {
			return self::render_v3_campaign( $campaign_id );
		}

		return '';
	}

	/**
	 * Render legacy V2 campaign HTML.
	 *
	 * @param int   $campaign_id Campaign ID.
	 * @param array $atts        Shortcode attributes.
	 * @return string
	 */
	private static function render_v2_campaign( $campaign_id, $atts = array() ) {
		if ( class_exists( '\\Revenue\\Revenue_Campaign' ) ) {
			$campaign_instance = new \Revenue\Revenue_Campaign();
			if ( method_exists( $campaign_instance, 'render_campaign_view_shortcode' ) ) {
				$atts['id'] = $campaign_id;
				return (string) $campaign_instance->render_campaign_view_shortcode( $atts );
			}
		}
		return '';
	}

	/**
	 * Render native V3 campaign HTML.
	 *
	 * @param int   $campaign_id Campaign ID.
	 * @param array $atts        Shortcode attributes.
	 * @return string
	 */
	private static function render_v3_campaign( $campaign_id, $atts = array() ) {
		if ( class_exists( '\\Revenue\\Includes\\Runtime\\Frontend_Runtime' ) ) {
			$atts['id'] = $campaign_id;
			return (string) \Revenue\Includes\Runtime\Frontend_Runtime::instance()->render_campaign_shortcode( $atts );
		}
		return '';
	}
}
