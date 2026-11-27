<?php
/**
 * Loads the pure classes outside WordPress. The test doubles below stand in
 * for the two core helpers those classes call.
 *
 * @package Hanzo
 */

define( 'ABSPATH', __DIR__ . '/' );

if ( ! function_exists( 'wp_parse_url' ) ) {
	/**
	 * Same contract as core's wp_parse_url.
	 *
	 * @param string $url       URL.
	 * @param int    $component Component.
	 * @return mixed
	 */
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * Returns the value with the filters the test registered applied.
	 *
	 * @param string $hook  Hook.
	 * @param mixed  $value Value.
	 * @return mixed
	 */
	function apply_filters( $hook, $value ) {
		$f = $GLOBALS['hanzo_filters'][ $hook ] ?? null;
		return $f ? $f( $value ) : $value;
	}
}

require dirname( __DIR__ ) . '/includes/class-vault.php';
require dirname( __DIR__ ) . '/includes/class-settings.php';
require dirname( __DIR__ ) . '/includes/class-client.php';
require dirname( __DIR__ ) . '/includes/class-shape.php';
require dirname( __DIR__ ) . '/includes/class-apply.php';
require dirname( __DIR__ ) . '/includes/class-sync.php';
require dirname( __DIR__ ) . '/includes/class-consent.php';
require dirname( __DIR__ ) . '/includes/class-pixel.php';
require dirname( __DIR__ ) . '/includes/class-schema.php';
require __DIR__ . '/fakes.php';
