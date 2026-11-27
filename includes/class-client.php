<?php
/**
 * Client: signed calls to the Hanzo API.
 *
 * @package Hanzo
 */

namespace Hanzo;

defined( 'ABSPATH' ) || exit;

/**
 * Talks to https://api.hanzo.ai (filterable with `hanzo_base`). Every call
 * carries the API key as a bearer; ingest calls also carry the shop, topic,
 * delivery id and an HMAC-SHA256 signature under the per-connection secret.
 * Calls go through wp_safe_remote_post, never follow redirects and are only
 * made after a store manager opted in.
 */
final class Client {

	public const BASE = 'https://api.hanzo.ai';

	/**
	 * The API origin. A filtered value that is not a plain https origin falls
	 * back to the default.
	 */
	public static function base(): string {
		$base = apply_filters( 'hanzo_base', self::BASE );
		return self::origin( is_string( $base ) ? $base : '' ) ?? self::BASE;
	}

	/**
	 * Reduces a URL to an https origin, or null when it is anything else
	 * (another scheme, credentials, a path, query or fragment).
	 *
	 * @param string $url Candidate.
	 */
	public static function origin( string $url ): ?string {
		$p = wp_parse_url( trim( $url ) );
		if ( ! is_array( $p ) || ( $p['scheme'] ?? '' ) !== 'https' || empty( $p['host'] ) ) {
			return null;
		}
		if ( isset( $p['user'] ) || isset( $p['pass'] ) || isset( $p['query'] ) || isset( $p['fragment'] ) ) {
			return null;
		}
		if ( isset( $p['path'] ) && '' !== trim( $p['path'], '/' ) ) {
			return null;
		}
		$host = strtolower( $p['host'] );
		if ( ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
			return null;
		}
		return 'https://' . $host . ( isset( $p['port'] ) ? ':' . (int) $p['port'] : '' );
	}

	/**
	 * The v1 signature: hex HMAC-SHA256 over the timestamp, shop, topic and
	 * delivery, each followed by a newline, then the body.
	 *
	 * @param string $secret   Connection secret.
	 * @param int    $t        Unix seconds.
	 * @param string $shop     Shop id.
	 * @param string $topic    Topic.
	 * @param string $delivery Delivery id.
	 * @param string $body     Raw body.
	 */
	public static function sign( string $secret, int $t, string $shop, string $topic, string $delivery, string $body ): string {
		return hash_hmac( 'sha256', $t . "\n" . $shop . "\n" . $topic . "\n" . $delivery . "\n" . $body, $secret );
	}

	/**
	 * Connects the shop to the key's org and stores the secret it issues.
	 *
	 * @return true|\WP_Error
	 */
	public static function connect() {
		if ( ! Settings::opted() ) {
			return new \WP_Error( 'hanzo_optin', 'opt-in required' );
		}
		$key = Settings::key();
		if ( '' === $key ) {
			return new \WP_Error( 'hanzo_key', 'no key' );
		}
		$body = wp_json_encode(
			array(
				'shop'     => Settings::shop(),
				'domain'   => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
				'currency' => get_woocommerce_currency(),
				'locale'   => get_locale(),
				'timezone' => wp_timezone_string(),
			)
		);
		$res  = self::post( '/v1/source/woocommerce/connect', (string) $body, array( 'Authorization' => 'Bearer ' . $key ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data   = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$secret = is_array( $data ) && isset( $data['secret'] ) && is_string( $data['secret'] ) ? $data['secret'] : '';
		if ( ! preg_match( '/^[0-9a-f]{64}$/', $secret ) ) {
			return new \WP_Error( 'hanzo_connect', 'no secret' );
		}
		Settings::bind( $secret );
		update_option(
			Settings::SOURCE,
			array(
				'source_id' => isset( $data['source_id'] ) && is_string( $data['source_id'] ) ? $data['source_id'] : '',
				'org'       => isset( $data['org'] ) && is_string( $data['org'] ) ? $data['org'] : '',
				'sync_mode' => isset( $data['sync_mode'] ) && is_string( $data['sync_mode'] ) ? $data['sync_mode'] : 'bidirectional',
			),
			false
		);
		return true;
	}

	/**
	 * Pulls pending bidirectional outbound jobs for this shop from Hanzo Commerce.
	 *
	 * @param int $limit Maximum jobs to fetch.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	public static function pull( int $limit = 50 ) {
		$body = (string) wp_json_encode( array( 'limit' => max( 1, min( 100, $limit ) ) ) );
		$res  = self::signed_post( '/v1/source/woocommerce/outbound', 'outbound.pull', $body, Sync::delivery( 'outbound.pull', $body ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		return is_array( $data ) && isset( $data['jobs'] ) && is_array( $data['jobs'] ) ? $data['jobs'] : array();
	}

	/**
	 * Acknowledges applied outbound jobs so Hanzo records `last_synced_hash`.
	 *
	 * @param array<int,array{job_id:string,external_id:string}> $applied Applied results.
	 * @return true|\WP_Error
	 */
	public static function ack( array $applied ) {
		if ( array() === $applied ) {
			return true;
		}
		$body = (string) wp_json_encode( array( 'ack' => $applied ) );
		$res  = self::signed_post( '/v1/source/woocommerce/outbound', 'outbound.ack', $body, Sync::delivery( 'outbound.ack', $body ) );
		return is_wp_error( $res ) ? $res : true;
	}

	/**
	 * Sends one signed request to ingest.
	 *
	 * @param string $topic    Topic, e.g. product.updated.
	 * @param string $body     Raw JSON.
	 * @param string $delivery Delivery id, stable across retries.
	 * @return true|\WP_Error
	 */
	public static function send( string $topic, string $body, string $delivery ) {
		$res = self::signed_post( '/v1/source/woocommerce/ingest', $topic, $body, $delivery );
		return is_wp_error( $res ) ? $res : true;
	}

	/**
	 * Sends one HMAC-signed POST to a WooCommerce source endpoint.
	 *
	 * @param string $path     API path.
	 * @param string $topic    Topic.
	 * @param string $body     Raw JSON.
	 * @param string $delivery Delivery id.
	 * @return array|\WP_Error
	 */
	private static function signed_post( string $path, string $topic, string $body, string $delivery ) {
		if ( ! Settings::ready() ) {
			return new \WP_Error( 'hanzo_ready', 'not connected' );
		}
		$shop = Settings::shop();
		$t    = time();
		return self::post(
			$path,
			$body,
			array(
				'Authorization'     => 'Bearer ' . Settings::key(),
				'X-Hanzo-Shop'      => $shop,
				'X-Hanzo-Topic'     => $topic,
				'X-Hanzo-Delivery'  => $delivery,
				'X-Hanzo-Signature' => 't=' . $t . ',v1=' . self::sign( Settings::secret(), $t, $shop, $topic, $delivery, $body ),
			)
		);
	}

	/**
	 * POSTs JSON and maps the outcome. 401 and 403 mean the key or the
	 * connection was revoked; those are recorded as denied and not retried.
	 *
	 * @param string               $path    API path.
	 * @param string               $body    JSON.
	 * @param array<string,string> $headers Extra headers.
	 * @return array|\WP_Error
	 */
	private static function post( string $path, string $body, array $headers ) {
		$res = wp_safe_remote_post(
			self::base() . $path,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'user-agent'  => 'Hanzo-WooCommerce/' . VERSION,
				'headers'     => array( 'Content-Type' => 'application/json' ) + $headers,
				'body'        => $body,
			)
		);
		if ( is_wp_error( $res ) ) {
			Settings::report( 'error', 'network' );
			return new \WP_Error( 'hanzo_network', 'network', array( 'retry' => true ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code >= 200 && $code < 300 ) {
			Settings::report( 'ok', (string) $code );
			return $res;
		}
		if ( 401 === $code || 403 === $code || 409 === $code ) {
			Settings::report( 'denied', (string) $code );
			return new \WP_Error( 'hanzo_denied', (string) $code, array( 'retry' => false ) );
		}
		Settings::report( 'error', (string) $code );
		return new \WP_Error( 'hanzo_http', (string) $code, array( 'retry' => $code >= 500 || 429 === $code ) );
	}
}
