<?php
/**
 * Settings: the plugin's stored state.
 *
 * @package Hanzo
 */

namespace Hanzo;

defined( 'ABSPATH' ) || exit;

/**
 * Every option the plugin writes, with typed accessors. Secrets go through
 * Vault; nothing secret autoloads.
 */
final class Settings {

	public const OPTIN  = 'hanzo_optin';
	public const KEY    = 'hanzo_key';
	public const SECRET = 'hanzo_secret';
	public const SHOP   = 'hanzo_shop';
	public const SOURCE = 'hanzo_source';
	public const PK     = 'hanzo_pk';
	public const CURSOR = 'hanzo_cursor';
	public const STATUS = 'hanzo_status';
	public const PIXEL  = 'hanzo_pixel';
	public const ASK    = 'hanzo_ask';
	public const SCHEMA = 'hanzo_schema';
	public const LOCK   = 'hanzo_lock';

	/**
	 * Every option name, for uninstall.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array( self::OPTIN, self::KEY, self::SECRET, self::SHOP, self::SOURCE, self::PK, self::CURSOR, self::STATUS, self::PIXEL, self::ASK, self::SCHEMA, self::LOCK );
	}

	/**
	 * Whether a store manager opted in to external calls.
	 */
	public static function opted(): bool {
		$o = get_option( self::OPTIN );
		return is_array( $o ) && ! empty( $o['at'] );
	}

	/**
	 * The API key: the HANZO_API_KEY constant when wp-config.php defines it,
	 * otherwise the sealed option.
	 */
	public static function key(): string {
		if ( defined( 'HANZO_API_KEY' ) && is_string( constant( 'HANZO_API_KEY' ) ) ) {
			return (string) constant( 'HANZO_API_KEY' );
		}
		return self::opened( self::KEY );
	}

	/**
	 * Whether the key comes from wp-config.php.
	 */
	public static function pinned(): bool {
		return defined( 'HANZO_API_KEY' );
	}

	/**
	 * Stores the API key sealed.
	 *
	 * @param string $key API key.
	 */
	public static function store( string $key ): void {
		update_option( self::KEY, Vault::seal( $key, Vault::key() ), false );
	}

	/**
	 * The per-connection HMAC secret, or ''.
	 */
	public static function secret(): string {
		return self::opened( self::SECRET );
	}

	/**
	 * Stores the per-connection secret sealed.
	 *
	 * @param string $secret Secret from connect.
	 */
	public static function bind( string $secret ): void {
		update_option( self::SECRET, Vault::seal( $secret, Vault::key() ), false );
	}

	/**
	 * The shop id: a UUID minted once per site.
	 */
	public static function shop(): string {
		$id = get_option( self::SHOP );
		if ( ! is_string( $id ) || ! preg_match( '/^[A-Za-z0-9-]{1,64}$/', $id ) ) {
			$id = wp_generate_uuid4();
			update_option( self::SHOP, $id, false );
		}
		return $id;
	}

	/**
	 * Whether sync may run: opted in, keyed and connected.
	 */
	public static function ready(): bool {
		return self::opted() && '' !== self::key() && '' !== self::secret();
	}

	/**
	 * A boolean setting.
	 *
	 * @param string $name Option name.
	 */
	public static function on( string $name ): bool {
		return 'yes' === get_option( $name, 'no' );
	}

	/**
	 * Records the outcome of the last call for the settings page.
	 *
	 * @param string $state ok|error|denied.
	 * @param string $code  Short machine code, never a response body.
	 */
	public static function report( string $state, string $code ): void {
		update_option(
			self::STATUS,
			array(
				'state' => $state,
				'code'  => $code,
				'at'    => time(),
			),
			false
		);
	}

	/**
	 * Reads a sealed option.
	 *
	 * @param string $name Option name.
	 */
	private static function opened( string $name ): string {
		$v = get_option( $name );
		if ( ! is_string( $v ) || '' === $v ) {
			return '';
		}
		return (string) Vault::open( $v, Vault::key() );
	}
}
