<?php

namespace Revenue\Includes\Extensions\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A `cart_effects` registry entry: one WooCommerce filter the cart runtime
 * attaches on its behalf.
 */
interface Cart_Effect extends Extension_Entry {

	/**
	 * WooCommerce filter this effect hooks.
	 */
	public function hook(): string;

	/**
	 * Number of arguments the filter passes.
	 */
	public function accepted_args(): int;

	/**
	 * Filter callback. The first argument is the value to return, changed or not.
	 *
	 * @param mixed ...$args Filter arguments.
	 * @return mixed
	 */
	public function apply( ...$args );
}
