<?php
/**
 * Apply tests: bidirectional apply, HMAC verification and loop suppression.
 *
 * @package Hanzo
 */

namespace Hanzo\Tests;

use Hanzo\Apply;
use Hanzo\Client;
use Hanzo\Shape;
use PHPUnit\Framework\TestCase;

/**
 * Verifies inbound/pull bidirectional updates from Hanzo Commerce.
 */
final class ApplyTest extends TestCase {

	public function testVerifySignature(): void {
		$secret   = '6b1f0a3c9e2d4b5a8c7f6e5d4c3b2a1908f7e6d5c4b3a2918f7e6d5c4b3a2918';
		$shop     = '5d0c3f0e-8a7b-4c39-9a51-2f6a3b7e1c11';
		$topic    = 'outbound.apply';
		$delivery = '0b6b1c62-3f0f-4c8e-9e8a-6f1d2c3b4a59';
		$body     = '{"jobs":[]}';
		$now      = 1793016000;
		$hdr      = 't=' . $now . ',v1=' . Client::sign( $secret, $now, $shop, $topic, $delivery, $body );

		$this->assertTrue( Apply::verify( $secret, $hdr, $shop, $shop, $topic, $delivery, $body, $now + 5 ) );
		$this->assertFalse( Apply::verify( 'wrong', $hdr, $shop, $shop, $topic, $delivery, $body, $now ) );
		$this->assertFalse( Apply::verify( $secret, $hdr, 'other-shop', $shop, $topic, $delivery, $body, $now ) );
		$this->assertFalse( Apply::verify( $secret, $hdr, $shop, $shop, $topic, $delivery, '{}', $now ) );
		$this->assertFalse( Apply::verify( $secret, $hdr, $shop, $shop, $topic, $delivery, $body, $now + 900 ) );
	}

	public function testBatchProductInventoryCouponFulfillmentAndLoopGuard(): void {
		$prod   = new Fake( array( 'id' => 799 ) );
		$coupon = new Fake( array( 'id' => 501 ) );
		$order  = new Fake( array( 'id' => 1027 ) );
		$cust   = new Fake( array( 'id' => 25 ) );

		$saw_applying = false;
		$resolver     = static function ( string $op ) use ( $prod, $coupon, $order, $cust, &$saw_applying ) {
			if ( Apply::applying() ) {
				$saw_applying = true;
			}
			switch ( $op ) {
				case 'product.upsert':
				case 'inventory.set':
					return $prod;
				case 'coupon.upsert':
					return $coupon;
				case 'fulfillment.create':
					return $order;
				case 'customer.consent':
					return $cust;
			}
			return null;
		};

		$jobs = array(
			array(
				'job_id'      => 'job_1',
				'operation'   => 'product.upsert',
				'synced_hash' => 'hash_prod_v1',
				'data'        => array(
					'name'           => 'Carbon Hoodie',
					'slug'           => 'carbon-hoodie',
					'status'         => 'publish',
					'sku'            => 'CD-HOODIE',
					'regular_price'  => '120.00',
					'manage_stock'   => true,
					'stock_quantity' => 20,
				),
			),
			array(
				'job_id'      => 'job_2',
				'operation'   => 'inventory.set',
				'synced_hash' => 'hash_inv_17',
				'data'        => array(
					'sku'      => 'CD-HOODIE',
					'quantity' => 17,
				),
			),
			array(
				'job_id'      => 'job_3',
				'operation'   => 'coupon.upsert',
				'synced_hash' => 'hash_cpn_1',
				'data'        => array(
					'code'           => 'carbon20',
					'description'    => 'Carbon 20%',
					'discount_type'  => 'percent',
					'amount'         => '20',
					'usage_limit'    => 100,
					'individual_use' => true,
				),
			),
			array(
				'job_id'      => 'job_4',
				'operation'   => 'fulfillment.create',
				'synced_hash' => 'hash_ful_1',
				'data'        => array(
					'carrier'        => 'UPS',
					'trackingNumber' => '1Z999AA10123456784',
					'trackingUrl'    => 'https://ups.example/track/1Z999',
					'notifyCustomer' => true,
				),
			),
			array(
				'job_id'      => 'job_5',
				'operation'   => 'customer.consent',
				'synced_hash' => 'hash_con_1',
				'data'        => array(
					'marketingConsent' => 'unsubscribed',
					'consentUpdatedAt' => '2026-10-10T12:00:00Z',
				),
			),
		);

		$res = Apply::batch( $jobs, $resolver );
		$this->assertTrue( $saw_applying, 'Apply::applying() must be true while mutating CRUD objects' );
		$this->assertFalse( Apply::applying(), 'Apply::applying() resets after batch completes' );
		$this->assertCount( 5, $res['applied'] );
		$this->assertCount( 0, $res['skipped'] );

		$this->assertSame( 'Carbon Hoodie', $prod->get_name() );
		$this->assertSame( 17, $prod->get_stock_quantity() );
		$this->assertSame( 'instock', $prod->get_stock_status() );
		$this->assertSame( 'hash_inv_17', $prod->get_meta( Apply::HASH ) );

		$this->assertSame( 'carbon20', $coupon->get_code() );
		$this->assertSame( 'percent', $coupon->get_discount_type() );
		$this->assertSame( 'hash_cpn_1', $coupon->get_meta( Apply::HASH ) );

		$this->assertSame( 'completed', $order->get_status() );
		$this->assertSame( '1Z999AA10123456784', $order->get_meta( '_hanzo_tracking_number' ) );
		$this->assertCount( 1, $order->notes );

		$this->assertSame( '0', $cust->get_meta( Shape::OPTIN ) );

		// Re-applying the exact same synced_hash on inventory/coupon/order/customer skips saves!
		$saves_before = $coupon->saves;
		$replay       = Apply::batch( array( $jobs[2] ), $resolver );
		$this->assertSame( array( 'job_3' ), $replay['skipped'] );
		$this->assertSame( $saves_before, $coupon->saves );
	}
}
