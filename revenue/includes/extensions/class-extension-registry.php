<?php

namespace Revenue\Includes\Extensions;

defined( 'ABSPATH' ) || exit;

/**
 * One named registry: an ordered, id-keyed set of entries. Registered means
 * available, nothing gates that here.
 */
final class Extension_Registry {

	/**
	 * @var array<string, mixed>
	 */
	private $entries = array();

	/**
	 * @param mixed $entry
	 */
	public function register( string $id, $entry ): void {
		if ( isset( $this->entries[ $id ] ) ) {
			_doing_it_wrong(
				__METHOD__,
				esc_html( "Extension id \"{$id}\" is already registered." ),
				'3.0.0'
			);
			return;
		}

		$this->entries[ $id ] = $entry;
	}

	/**
	 * @return mixed|null
	 */
	public function get( string $id ) {
		return $this->entries[ $id ] ?? null;
	}

	public function has( string $id ): bool {
		return isset( $this->entries[ $id ] );
	}

	/**
	 * @return array<string, mixed> Insertion order.
	 */
	public function all(): array {
		return $this->entries;
	}

	/**
	 * @return string[] Insertion order.
	 */
	public function ids(): array {
		return array_keys( $this->entries );
	}
}
