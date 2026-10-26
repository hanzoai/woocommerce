<?php
/**
 * In-memory stand-ins for the WooCommerce CRUD getters Shape and Schema read.
 *
 * @package Hanzo
 */

namespace Hanzo\Tests;

/**
 * Answers get_<field>() from an array, and get_meta() from a meta array.
 */
class Fake {

	/**
	 * Fields.
	 *
	 * @var array<string,mixed>
	 */
	public array $f;

	/**
	 * Meta.
	 *
	 * @var array<string,mixed>
	 */
	public array $m;

	/**
	 * Builds a fake.
	 *
	 * @param array<string,mixed> $f Fields.
	 * @param array<string,mixed> $m Meta.
	 */
	public function __construct( array $f, array $m = array() ) {
		$this->f = $f;
		$this->m = $m;
	}

	/**
	 * Answers get_<field>().
	 *
	 * @param string $name Method.
	 * @param array  $args Arguments.
	 * @return mixed
	 */
	public function __call( $name, $args ) {
		if ( str_starts_with( $name, 'get_' ) ) {
			return $this->f[ substr( $name, 4 ) ] ?? null;
		}
		throw new \BadMethodCallException( esc( $name ) );
	}

	/**
	 * Meta by key.
	 *
	 * @param string $key    Key.
	 * @param bool   $single Single.
	 * @return mixed
	 */
	public function get_meta( $key, $single = true ) {
		return $this->m[ $key ] ?? '';
	}

	/**
	 * Type check.
	 *
	 * @param string $type Type.
	 */
	public function is_type( $type ): bool {
		return ( $this->f['type'] ?? '' ) === $type;
	}

	/**
	 * Line items, like WC_Order::get_items().
	 *
	 * @param string $type Item type.
	 * @return array
	 */
	public function get_items( $type = '' ) {
		return $this->f['items'] ?? array();
	}

	/**
	 * Variation price, like WC_Product_Variable::get_variation_price().
	 *
	 * @param string $which min or max.
	 * @return string
	 */
	public function get_variation_price( $which = 'min' ) {
		return $this->f[ 'price_' . $which ] ?? '';
	}
}

/**
 * Plain-text echo for exception messages.
 *
 * @param string $s Text.
 */
function esc( string $s ): string {
	return preg_replace( '/[^A-Za-z0-9_]/', '', $s );
}

/**
 * A UTC timestamp as the DateTime WooCommerce returns.
 *
 * @param string $s Time.
 */
function at( string $s ): \DateTimeImmutable {
	return new \DateTimeImmutable( $s, new \DateTimeZone( 'UTC' ) );
}
