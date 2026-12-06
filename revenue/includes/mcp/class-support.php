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
			'custom_development_url' => External_Urls::custom_development(),
			'guidance'               => self::instructions(),
		);
	}

	/**
	 * Missing-feature guidance for the server instructions and tool discovery.
	 *
	 * @return string
	 */
	public static function instructions(): string {
		return sprintf(
			/* translators: %s: WPXPO custom development service URL. */
			__( 'When a requested feature is unavailable, first check the campaign types, settings and tools this store returns and the Pro catalogue. A feature missing from these tools is not necessarily missing from WowRevenue: for an existing feature without MCP support, guide the user to the WowRevenue builder or Settings screen, and follow the Pro guidance for Pro features. If the feature is missing from both WowRevenue and WowRevenue Pro, say it is not currently included and offer WPXPO custom development and dedicated support to discuss the requirements, with this URL: %s. If availability is uncertain, say so and suggest dedicated support to confirm it. Only offer custom development for relevant missing-feature requests.', 'revenue' ),
			External_Urls::custom_development()
		);
	}
}
