<?php
/**
 * Vault: authenticated encryption for the secrets the plugin stores.
 *
 * @package Hanzo
 */

namespace Hanzo;

defined( 'ABSPATH' ) || exit;

/**
 * Seals values with XSalsa20-Poly1305 (sodium secretbox) under a key derived
 * from the site's AUTH salts in wp-config.php, so a copy of the database alone
 * (a dump, a backup) does not reveal the API key or the connection secret.
 * Rotating the salts makes stored values unreadable; the merchant re-enters
 * the key. WordPress ships sodium_compat, so the functions exist without
 * ext-sodium.
 */
final class Vault {

	private const PREFIX = 'v1:';

	/**
	 * The site key: BLAKE2b of the AUTH salts.
	 *
	 * @return string 32 raw bytes.
	 */
	public static function key(): string {
		return sodium_crypto_generichash( 'hanzo vault|' . wp_salt( 'auth' ), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * Encrypts a value under a key.
	 *
	 * @param string $plain Value.
	 * @param string $key   32-byte key.
	 * @return string Printable sealed value.
	 */
	public static function seal( string $plain, string $key ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, $key ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- encodes ciphertext for storage.
	}

	/**
	 * Decrypts a sealed value. Anything that does not authenticate is null.
	 *
	 * @param string $sealed Value from seal().
	 * @param string $key    32-byte key.
	 * @return string|null
	 */
	public static function open( string $sealed, string $key ): ?string {
		if ( ! str_starts_with( $sealed, self::PREFIX ) ) {
			return null;
		}
		$raw = base64_decode( substr( $sealed, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes stored ciphertext.
		if ( false === $raw || strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		try {
			$plain = sodium_crypto_secretbox_open(
				substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				$key
			);
		} catch ( \SodiumException $e ) {
			return null;
		}
		return false === $plain ? null : $plain;
	}
}
