<?php
/**
 * Client, Vault, Sync, Consent, Pixel and Schema tests.
 *
 * @package Hanzo
 */

namespace Hanzo\Tests;

use Hanzo\Client;
use Hanzo\Consent;
use Hanzo\Pixel;
use Hanzo\Schema;
use Hanzo\Sync;
use Hanzo\Vault;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/samples.php';

/**
 * The signed wire and the pure decisions around it.
 */
final class ClientTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['hanzo_filters'] );
	}

	/**
	 * The same vector commerce's TestSignVector pins.
	 */
	public function testSignVector(): void {
		$this->assertSame(
			'd0790f5b4eed9efe08e42f438bedd3e49c4ce8a62564bdb0b4445ea5fc7a45dd',
			Client::sign(
				'6b1f0a3c9e2d4b5a8c7f6e5d4c3b2a1908f7e6d5c4b3a2918f7e6d5c4b3a2918',
				1793016000,
				'5d0c3f0e-8a7b-4c39-9a51-2f6a3b7e1c11',
				'product.updated',
				'0b6b1c62-3f0f-4c8e-9e8a-6f1d2c3b4a59',
				'[{"id":1}]'
			)
		);
	}

	public function testSignCoversEveryPart(): void {
		$base = Client::sign( 'k', 1, 's', 't', 'd', 'b' );
		$this->assertNotSame( $base, Client::sign( 'k', 2, 's', 't', 'd', 'b' ) );
		$this->assertNotSame( $base, Client::sign( 'k', 1, 'x', 't', 'd', 'b' ) );
		$this->assertNotSame( $base, Client::sign( 'k', 1, 's', 'x', 'd', 'b' ) );
		$this->assertNotSame( $base, Client::sign( 'k', 1, 's', 't', 'x', 'b' ) );
		$this->assertNotSame( $base, Client::sign( 'k', 1, 's', 't', 'd', 'x' ) );
		$this->assertNotSame( $base, Client::sign( 'x', 1, 's', 't', 'd', 'b' ) );
	}

	/**
	 * The base URL filter can only name an https origin.
	 */
	public function testOrigin(): void {
		$this->assertSame( 'https://api.hanzo.ai', Client::origin( 'https://api.hanzo.ai' ) );
		$this->assertSame( 'https://api.hanzo.ai', Client::origin( 'https://API.hanzo.ai/' ) );
		$this->assertSame( 'https://dev.example.com:8443', Client::origin( 'https://dev.example.com:8443' ) );
		foreach ( array(
			'http://api.hanzo.ai',
			'https://user:pass@api.hanzo.ai',
			'https://api.hanzo.ai/v1',
			'https://api.hanzo.ai?x=1',
			'https://api.hanzo.ai#f',
			'file:///etc/passwd',
			'gopher://127.0.0.1:6379',
			'//api.hanzo.ai',
			'',
		) as $bad ) {
			$this->assertNull( Client::origin( $bad ), $bad );
		}
	}

	public function testBaseFallsBack(): void {
		$GLOBALS['hanzo_filters']['hanzo_base'] = static fn() => 'http://169.254.169.254';
		$this->assertSame( Client::BASE, Client::base() );
		$GLOBALS['hanzo_filters']['hanzo_base'] = static fn() => array( 'not a string' );
		$this->assertSame( Client::BASE, Client::base() );
		$GLOBALS['hanzo_filters']['hanzo_base'] = static fn() => 'https://staging.hanzo.ai';
		$this->assertSame( 'https://staging.hanzo.ai', Client::base() );
	}

	public function testVault(): void {
		$key    = random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
		$sealed = Vault::seal( 'sk-secret-value', $key );
		$this->assertStringNotContainsString( 'sk-secret-value', $sealed );
		$this->assertSame( 'sk-secret-value', Vault::open( $sealed, $key ) );
		$this->assertNotSame( $sealed, Vault::seal( 'sk-secret-value', $key ), 'a fresh nonce each time' );
		$this->assertNull( Vault::open( $sealed, random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) ), 'another key opens nothing' );
		$raw    = base64_decode( substr( $sealed, 3 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$raw[30] = chr( ord( $raw[30] ) ^ 1 );
		$this->assertNull( Vault::open( 'v1:' . base64_encode( $raw ), $key ), 'tampering is detected' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$this->assertNull( Vault::open( 'plaintext', $key ) );
		$this->assertNull( Vault::open( 'v1:!!', $key ) );
	}

	public function testDeliveryIsContent(): void {
		$this->assertSame( Sync::delivery( 'product.updated', '[1]' ), Sync::delivery( 'product.updated', '[1]' ) );
		$this->assertNotSame( Sync::delivery( 'product.updated', '[1]' ), Sync::delivery( 'product.updated', '[2]' ) );
		$this->assertNotSame( Sync::delivery( 'product.updated', '[1]' ), Sync::delivery( 'order.updated', '[1]' ) );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9-]{1,64}$/', Sync::delivery( 'x', 'y' ), 'fits the server\'s delivery id rule' );
	}

	public function testAdvance(): void {
		$zero = array(
			't' => 0,
			'n' => 0,
			's' => 0,
		);
		$this->assertSame( $zero, Sync::advance( $zero, array(), false ), 'an empty page leaves the cursor' );
		$this->assertSame(
			array(
				't' => 300,
				'n' => 0,
				's' => 0,
			),
			Sync::advance( $zero, array( 100, 200, 300, 300 ), false ),
			'moves to the last time and re-reads rows at it'
		);
		$at = array(
			't' => 300,
			'n' => 0,
			's' => 0,
		);
		$this->assertSame(
			array(
				't' => 300,
				'n' => 3,
				's' => 0,
			),
			Sync::advance( $at, array( 300, 300, 300 ), true ),
			'a full page entirely at the cursor time advances the offset, so it cannot loop'
		);
		$this->assertSame( $at, Sync::advance( $at, array( 300, 300 ), false ), 'a short page at the cursor time is read again, so a row changed since is not skipped' );
	}

	public function testConsentState(): void {
		$this->assertSame( 'subscribed', Consent::state( '1' ) );
		$this->assertSame( 'unsubscribed', Consent::state( '0' ) );
		$this->assertSame( 'unknown', Consent::state( '' ) );
		$this->assertSame( 'unknown', Consent::state( 'yes' ) );
	}

	public function testPublishableKey(): void {
		$this->assertTrue( Pixel::valid( 'pk-live-abcdefgh1234' ) );
		$this->assertFalse( Pixel::valid( 'sk-live-abcdefgh1234' ), 'a secret key is never shipped to browsers' );
		$this->assertFalse( Pixel::valid( 'pk-"><script>' ) );
		$this->assertFalse( Pixel::valid( '' ) );
	}

	public function testSchema(): void {
		list( $p ) = Samples::product();
		$s         = Schema::product( $p, 'USD', 'https://shop.example.com/i.jpg', 'A </script> line' );
		$this->assertSame( 'Product', $s['@type'] );
		$this->assertSame( 'AggregateOffer', $s['offers']['@type'] );
		$this->assertSame( '8.50', $s['offers']['lowPrice'] );
		$this->assertSame( '9.00', $s['offers']['highPrice'] );
		$this->assertSame( 2, $s['offers']['offerCount'] );
		$this->assertStringNotContainsString( '</script>', (string) json_encode( $s, JSON_HEX_TAG ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode

		$simple = new Fake(
			array(
				'name'         => 'Mug',
				'type'         => 'simple',
				'permalink'    => 'https://shop.example.com/product/mug/',
				'sku'          => '',
				'price'        => '12.00',
				'stock_status' => 'outofstock',
			)
		);
		$s      = Schema::product( $simple, 'EUR', '', '' );
		$this->assertSame( 'https://schema.org/OutOfStock', $s['offers']['availability'] );
		$this->assertSame( '12.00', $s['offers']['price'] );
		$this->assertArrayNotHasKey( 'sku', $s );
		$this->assertArrayNotHasKey( 'image', $s );
	}
}
