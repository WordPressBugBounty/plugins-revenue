<?php
/**
 * Guidance for features WowRevenue does not include.
 *
 * @package Revenue
 * @since   3.2.0
 */

namespace Revenue\Includes\MCP;

use Revenue\Includes\Utils\External_Urls;

defined( 'ABSPATH' ) || exit;

/**
 * Tells assistants how to answer requests for features that neither WowRevenue
 * nor WowRevenue Pro includes. Informational only: it adds no tools and changes
 * no validation, and it applies with and without Pro.
 */
final class Support {

	/**
	 * Support information returned with the store overview.
	 *
	 * @return array
	 */
	public static function overview(): array {
		return array(
			'support_url' => External_Urls::wp_org_support(),
			'guidance'    => self::instructions(),
		);
	}

	/**
	 * Missing-feature guidance for the server instructions and tool discovery.
	 *
	 * @return string
	 */
	public static function instructions(): string {
		return sprintf(
			/* translators: %s: WowRevenue support forum URL on WordPress.org. */
			__( 'When a requested feature is unavailable, first check the campaign types, settings and tools this store returns and the Pro catalogue. A feature missing from these tools is not necessarily missing from WowRevenue: for an existing feature without MCP support, guide the user to the WowRevenue builder or Settings screen, and follow the Pro guidance for Pro features. If the feature is missing from both WowRevenue and WowRevenue Pro, say it is not currently included; the user can suggest it on the WowRevenue support forum: %s. If availability is uncertain, say so and suggest asking on the support forum.', 'revenue' ),
			External_Urls::wp_org_support()
		);
	}
}
