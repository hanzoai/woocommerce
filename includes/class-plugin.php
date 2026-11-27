<?php
/**
 * Plugin: wiring.
 *
 * @package Hanzo
 */

namespace Hanzo;

defined( 'ABSPATH' ) || exit;

/**
 * Registers every hook once WooCommerce is loaded.
 */
final class Plugin {

	/**
	 * Boots on plugins_loaded.
	 */
	public static function boot(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		Apply::hooks();
		Sync::hooks();
		Consent::hooks();
		Privacy::hooks();
		Pixel::hooks();
		Schema::hooks();
		if ( is_admin() ) {
			Admin::hooks();
		}
	}

	/**
	 * On deactivation, tells Hanzo and stops every job. The key and opt-in stay
	 * for a later reactivation; uninstall removes everything.
	 */
	public static function deactivate(): void {
		if ( class_exists( 'WooCommerce' ) ) {
			Sync::remove();
		}
	}
}
