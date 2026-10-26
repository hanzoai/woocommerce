<?php
/**
 * Uninstall: removes every option and user meta the plugin wrote. Records
 * already synced stay in the merchant's Hanzo org under its retention.
 *
 * @package Hanzo
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'hanzo_optin', 'hanzo_key', 'hanzo_secret', 'hanzo_shop', 'hanzo_pk', 'hanzo_cursor', 'hanzo_status', 'hanzo_pixel', 'hanzo_ask', 'hanzo_schema', 'hanzo_lock' ) as $hanzo_option ) {
	delete_option( $hanzo_option );
}

delete_metadata( 'user', 0, 'hanzo_changed', '', true );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'hanzo' );
}
