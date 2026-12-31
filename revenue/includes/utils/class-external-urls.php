<?php
/**
 * External URLs — single source of truth for every off-site link.
 *
 * @package Revenue
 * @since 3.0.0
 */

namespace Revenue\Includes\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Central registry of every domain/URL the plugin links out to.
 *
 * Nothing outside this class may hardcode one of these hosts, and call sites never concatenate
 * host or path. JS mirror: `src/utils/urls.js`. Change both together.
 */
class External_Urls {

	/**
	 * Product site root. Canonical form is https + www, no trailing slash.
	 *
	 * @var string
	 */
	const BASE = 'https://www.wowrevenue.com';

	/**
	 * Company site (WPXPO) root.
	 *
	 * @var string
	 */
	const WPXPO_BASE = 'https://www.wpxpo.com';

	/**
	 * Customer account / EDD checkout root.
	 *
	 * @var string
	 */
	const ACCOUNT_BASE = 'https://account.wpxpo.com';

	/**
	 * WordPress.org root (plugin directory, support forum, reviews).
	 *
	 * @var string
	 */
	const WP_ORG_BASE = 'https://wordpress.org';

	/**
	 * WordPress.org login. Returns the visitor to the page they asked for.
	 *
	 * @var string
	 */
	const WP_ORG_LOGIN = 'https://login.wordpress.org/';

	/**
	 * WPXPO endpoint for explicitly submitted data sharing and deactivation feedback,
	 * disclosed in readme.txt under External services.
	 *
	 * @var string
	 */
	const DURBIN = 'https://inside.wpxpo.com/wp-json/durbin/v1/analytics';

	/**
	 * WPXPO endpoint that receives support tickets. The Support page posts to it only on submit;
	 * disclosed in readme.txt under External services.
	 *
	 * @var string
	 */
	const SUPPORT_MAIL = 'https://wpxpo.com/wp-json/v2/support_mail';

	/**
	 * Build a URL on the product site.
	 *
	 * @param string $path Path relative to the site root, e.g. `/docs/`.
	 * @return string
	 */
	public static function base( $path = '' ) {
		return self::BASE . ( $path ? '/' . ltrim( $path, '/' ) : '/' );
	}

	/**
	 * Pricing / upgrade page. The most linked-to URL in the plugin.
	 *
	 * @return string
	 */
	public static function pricing() {
		return self::base( '/pricing/' );
	}

	/**
	 * Documentation site.
	 *
	 * @return string
	 */
	public static function docs() {
		return self::base( '/docs/' );
	}

	/**
	 * Public roadmap / feature request board.
	 *
	 * @return string
	 */
	public static function roadmap() {
		return self::base( '/roadmap/' );
	}

	/**
	 * Blog.
	 *
	 * @return string
	 */
	public static function blog() {
		return self::base( '/blog/' );
	}

	/**
	 * A campaign-template preview image hosted on the product site.
	 *
	 * These are remote marketing renders, not bundled plugin assets — bundled ones go
	 * through `REVENUE_URL` (PHP) / `getBaseUrl()` (JS) instead.
	 *
	 * @param string $file File name, e.g. `Classic-Bundle.png`.
	 * @return string
	 */
	public static function template_image( $file ) {
		return self::BASE . '/wp-content/uploads/revenue_templates/' . ltrim( $file, '/' );
	}

	/**
	 * Build a URL on the WPXPO company site.
	 *
	 * @param string $path Path relative to the site root, e.g. `/contact/`.
	 * @return string
	 */
	public static function wpxpo( $path = '' ) {
		return self::WPXPO_BASE . ( $path ? '/' . ltrim( $path, '/' ) : '/' );
	}

	/**
	 * EDD checkout on the account site, for license purchase/renewal/upgrade.
	 *
	 * @param array $args Query args, e.g. `array( 'edd_license_key' => $key, 'renew' => 1 )`.
	 * @return string
	 */
	public static function checkout( $args = array() ) {
		$url = self::ACCOUNT_BASE . '/checkout/';

		return empty( $args ) ? $url : add_query_arg( $args, $url );
	}

	/**
	 * WordPress.org support forum for this plugin.
	 *
	 * @return string
	 */
	public static function wp_org_support() {
		return self::WP_ORG_BASE . '/support/plugin/revenue';
	}

	/**
	 * New topic form on the support forum, reached through the WordPress.org login.
	 *
	 * The forum drops logged-out visitors on the topic list. The login returns them to the form,
	 * and passes logged-in visitors straight there.
	 *
	 * @return string
	 */
	public static function wp_org_new_topic() {
		return add_query_arg( 'redirect_to', rawurlencode( self::wp_org_support() . '/#new-topic-0' ), self::WP_ORG_LOGIN );
	}

	/**
	 * WordPress.org plugin directory URL for a given plugin slug.
	 *
	 * @param string $slug Plugin slug.
	 * @return string
	 */
	public static function wp_org_plugin( $slug ) {
		return self::WP_ORG_BASE . '/plugins/' . trim( $slug, '/' ) . '/';
	}

	/**
	 * WordPress.org reviews page for this plugin.
	 *
	 * @return string
	 */
	public static function wp_org_reviews() {
		return self::WP_ORG_BASE . '/support/plugin/revenue/reviews/';
	}

	/**
	 * The URL map handed to the admin React app via `wp_localize_script()`.
	 *
	 * `src/utils/urls.js` reads it off the `revenue.urls` global, so PHP stays the single source of truth.
	 *
	 * @return array<string, string>
	 */
	public static function for_localize() {
		return array(
			'base'          => self::BASE,
			'pricing'       => self::pricing(),
			'docs'          => self::docs(),
			'roadmap'       => self::roadmap(),
			'blog'          => self::blog(),
			'templateImage' => self::template_image( '' ),
			'wpxpo'         => self::WPXPO_BASE,
			'account'       => self::ACCOUNT_BASE,
			'checkout'      => self::checkout(),
			'wpOrg'         => self::WP_ORG_BASE,
			'wpOrgSupport'  => self::wp_org_support(),
			'wpOrgNewTopic' => self::wp_org_new_topic(),
			'supportMail'   => self::SUPPORT_MAIL,
			'dataPolicy'    => self::wpxpo( '/policy/data-collection/' ),
			'wpOrgReviews'  => self::wp_org_reviews(),
		);
	}
}
