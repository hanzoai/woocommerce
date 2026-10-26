<?php
/**
 * Shape tests.
 *
 * @package Hanzo
 */

namespace Hanzo\Tests;

use Hanzo\Shape;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/samples.php';

/**
 * The REST v3 JSON the plugin sends.
 */
final class ShapeTest extends TestCase {

	/**
	 * The samples shape exactly to the golden files commerce normalizes.
	 */
	public function testGolden(): void {
		foreach ( Samples::shaped() as $name => $rows ) {
			$this->assertSame(
				file_get_contents( __DIR__ . '/golden/' . $name . '.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				Samples::json( $rows ),
				$name
			);
		}
	}

	public function testProduct(): void {
		$row = Samples::shaped()['product'][0];
		$this->assertSame( 799, $row['id'] );
		$this->assertSame( 'USD', $row['currency'] );
		$this->assertSame( '2026-03-01T10:00:00', $row['date_modified_gmt'] );
		$this->assertNull( $row['stock_quantity'], 'unmanaged stock is null, as in REST' );
		$this->assertSame( array( 795, 796 ), array_column( $row['images'], 'id' ) );
		$this->assertCount( 2, $row['variations'] );
		$this->assertSame( 7, $row['variations'][0]['stock_quantity'] );
		$this->assertNull( $row['variations'][1]['image'] );
		$this->assertSame(
			array(
				array(
					'name'   => 'pa_color',
					'option' => 'black',
				),
			),
			$row['variations'][0]['attributes']
		);
	}

	public function testCustomerSendsNoAddress(): void {
		$row = Samples::shaped()['customer'][0];
		$this->assertSame( array( 'id', 'email', 'role', 'date_created_gmt', 'date_modified_gmt', 'meta_data' ), array_keys( $row ) );
		$this->assertSame( '2026-02-04T12:00:00', $row['date_modified_gmt'], 'the later of WooCommerce modified and the change stamp' );
		$this->assertSame( Shape::OPTIN, $row['meta_data'][0]['key'] );
	}

	public function testOrder(): void {
		$row = Samples::shaped()['order'][0];
		$this->assertSame( '29.35', $row['total'] );
		$this->assertSame( '8.33', $row['line_items'][0]['price'], 'unit price is total over quantity at store precision' );
		$this->assertSame( '-5.50', $row['refunds'][0]['total'], 'refunds are negative, as in REST' );
		$this->assertSame( array( 'email' => 'guest@example.com' ), $row['billing'] );
		$this->assertSame( array( array( 'code' => 'spring2' ) ), $row['coupon_lines'] );
	}

	public function testRegisteredOrderOmitsEmail(): void {
		$o                     = Samples::order();
		$o->f['customer_id']   = 25;
		$row                   = Shape::order( $o, 2 );
		$this->assertSame( '{}', json_encode( $row['billing'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}

	public function testMetaSkipsEmpty(): void {
		$this->assertSame( array(), Shape::meta( new Fake( array() ) ) );
		$this->assertSame(
			array(
				array(
					'key'   => Shape::OPTIN,
					'value' => '0',
				),
			),
			Shape::meta( new Fake( array(), array( Shape::OPTIN => '0' ) ) )
		);
	}

	public function testZeroDecimals(): void {
		$this->assertSame( '1999', Shape::money( '1999', 0 ) );
		$this->assertSame( '1.250', Shape::money( '1.25', 3 ) );
		$this->assertNull( Shape::date( null ) );
	}
}
