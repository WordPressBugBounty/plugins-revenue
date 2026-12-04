<?php
/**
 * Answers whether a campaign can run on this site.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Campaigns;

use Revenue\Includes\DB\Campaigns_DB;
use Revenue\Includes\Extensions\Extensions;
use Revenue\Includes\Legacy_V2\Legacy_V2_Router;
use Revenue\Includes\Rest\Registry_Validator;
use Revenue\Includes\Services\Campaign_Service;

defined( 'ABSPATH' ) || exit;

/**
 * A campaign runs when its type is registered and none of its price-moving or targeting
 * values is missing from a registry. Nothing is rewritten, so registering the value again
 * brings the campaign back.
 */
final class Campaign_Runnable {

	/**
	 * Campaign types v2 shipped free.
	 *
	 * @var string[]
	 */
	private const LEGACY_FREE_TYPES = array(
		'normal_discount',
		'bundle_discount',
		'volume_discount',
		'buy_x_get_y',
		'free_shipping_bar',
		'stock_scarcity',
		'countdown_timer',
		'next_order_coupon',
	);

	/**
	 * Campaign types v2 shipped outside free. One runs only while an extension reports a
	 * handler for it, never through the v3 registry, which shares some of these keys.
	 *
	 * @var string[]
	 */
	private const LEGACY_EXTENSION_TYPES = array(
		'mix_match',
		'frequently_bought_together',
		'double_order',
		'spending_goal',
	);

	/**
	 * Answers for this request, by campaign id and last modified time.
	 *
	 * @var array<string,bool>
	 */
	private static $runnable = array();

	/**
	 * Answers for this request, by product id.
	 *
	 * @var array<int,bool>
	 */
	private static $products = array();

	/**
	 * @var bool
	 */
	private static $hooked = false;

	/**
	 * Forget this request's answers. A save calls it, tests call it after writing rows directly.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$runnable = array();
		self::$products = array();
	}

	/**
	 * @param array $campaign Campaign data.
	 * @return bool
	 */
	public static function is_runnable( array $campaign ): bool {
		// Before the extensions register, "not in the registry" only means "not yet".
		if ( ! self::registries_ready() ) {
			return true;
		}

		$id  = (int) ( $campaign['id'] ?? 0 );
		$key = '';

		if ( $id && isset( $campaign['date_modified'] ) ) {
			$key = $id . '|' . $campaign['date_modified'];
			if ( isset( self::$runnable[ $key ] ) ) {
				return self::$runnable[ $key ];
			}
			self::hook();
		}

		$result = self::compute( $campaign );

		if ( '' !== $key ) {
			self::$runnable[ $key ] = $result;
		}

		return $result;
	}

	/**
	 * Wow Bundle and Wow Mix Match products. A product with no linked campaign is left alone.
	 *
	 * @param int $product_id Product id.
	 * @return bool
	 */
	public static function is_product_runnable( int $product_id ): bool {
		if ( ! self::registries_ready() ) {
			return true;
		}

		if ( isset( self::$products[ $product_id ] ) ) {
			return self::$products[ $product_id ];
		}

		$result      = true;
		$campaign_id = Campaigns_DB::instance()->get_campaign_id_by_product_id( $product_id );

		if ( $campaign_id ) {
			$campaign = Campaign_Service::instance()->get_campaign_data( $campaign_id );
			$result   = ! is_array( $campaign ) || self::is_runnable( $campaign );
		}

		self::hook();
		self::$products[ $product_id ] = $result;

		return $result;
	}

	/**
	 * Read stored settings before view normalization supplies fallbacks.
	 *
	 * @param int $id Campaign ID.
	 * @return array|null
	 */
	public static function get_stored_campaign( int $id ): ?array {
		$row = Campaigns_DB::instance()->get_raw_campaign( $id );

		if ( ! $row ) {
			return null;
		}

		$campaign = is_object( $row )
			? get_object_vars( $row )
			: (array) $row;

		$campaign = \Revenue\Includes\Utils\Campaign_JSON_Util::decode_campaign_json_columns( $campaign );

		if ( Legacy_V2_Router::is_legacy_campaign( $campaign ) ) {
			foreach (
				(array) Campaigns_DB::instance()->get_campaign_meta( $id )
				as $key => $values
			) {
				if (
					! array_key_exists( $key, $campaign )
					&& isset( $values[0] )
				) {
					$campaign[ $key ] = maybe_unserialize( $values[0] );
				}
			}
		}

		return $campaign;
	}

	/**
	 * Check a stored campaign before a storefront action.
	 *
	 * @param int $id Campaign ID.
	 * @return bool
	 */
	public static function is_id_eligible( int $id ): bool {
		$campaign = self::get_stored_campaign( $id );

		return $campaign
			&& in_array(
				$campaign['campaign_status'] ?? '',
				array( 'publish', 'active' ),
				true
			)
			&& self::is_runnable( $campaign );
	}

	/**
	 * Resolve ownership without treating ordinary BXGY X products as offer lines.
	 *
	 * @param array $item Cart item.
	 * @return int
	 */
	public static function cart_campaign_id( array $item ): int {
		foreach (
			array(
				'revx_campaign_id',
				'revenue_campaign_id',
				'_revenue_campaign_id',
			) as $key
		) {
			$id = (int) ( $item[ $key ] ?? 0 );

			if ( $id > 0 ) {
				return $id;
			}
		}

		return 0;
	}

	/**
	 * Check campaign-owned cart callbacks.
	 *
	 * @param array $item Cart item.
	 * @return bool
	 */
	public static function is_cart_item_eligible( array $item ): bool {
		$id = self::cart_campaign_id( $item );

		return ! $id || self::is_id_eligible( $id );
	}

	/**
	 * @param array $campaign Campaign data.
	 * @return bool
	 */
	private static function compute( array $campaign ): bool {
		$id = (int) ( $campaign['id'] ?? 0 );

		if ( $id ) {
			$campaign = self::get_stored_campaign( $id ) ?? $campaign;
		}

		$type = sanitize_key(
			(string) ( $campaign['campaign_type'] ?? '' )
		);

		if ( Legacy_V2_Router::is_legacy_campaign( $campaign ) ) {
			// V2 editor retirement must not stop the bundled legacy Free runtime or
			// subject it to V3 feature registries. This path has no quota/license gate.
			if ( in_array( $type, self::LEGACY_FREE_TYPES, true ) ) {
				return true;
			}

			if ( in_array( $type, self::LEGACY_EXTENSION_TYPES, true ) ) {
				/**
				 * Legacy v2 campaign types an extension has a loaded handler for.
				 * These implementations are outside the Free package; handler absence
				 * is a missing dependency, not locally included code locked by payment.
				 *
				 * @param string[] $types Handled type keys.
				 */
				$handled = (array) apply_filters( 'revenue_legacy_v2_handled_types', array() );

				return in_array( $type, $handled, true );
			}
		}

		if (
			'' !== $type
			&& ! Extensions::registry( 'campaign_types' )->has( $type )
		) {
			return false;
		}

		return Registry_Validator::values_are_runnable( $campaign );
	}

	/**
	 * Before the extensions register, an unregistered value is not yet a missing one.
	 *
	 * @return bool
	 */
	private static function registries_ready(): bool {
		return did_action( 'revenue_extensions_registered' ) > 0;
	}

	/**
	 * @return void
	 */
	private static function hook(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;
		add_action( 'revenue_campaign_inserted', array( self::class, 'reset' ) );
	}
}
