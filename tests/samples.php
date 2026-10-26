<?php
/**
 * The store the tests shape: one variable product, one customer who opted in,
 * one guest order. tests/golden holds their JSON, which commerce's
 * source/woocommerce normalizes in its own tests.
 *
 * @package Hanzo
 */

namespace Hanzo\Tests;

use Hanzo\Shape;

/**
 * Sample objects.
 */
final class Samples {

	/**
	 * Image resolver.
	 */
	public static function image(): callable {
		return static fn( int $id ): string => 'https://shop.example.com/wp-content/uploads/' . $id . '.jpg';
	}

	/**
	 * A variable product and its two variations.
	 *
	 * @return array{0:Fake,1:Fake[]}
	 */
	public static function product(): array {
		$p = new Fake(
			array(
				'id'                => 799,
				'name'              => 'Ship Your Idea',
				'type'              => 'variable',
				'status'            => 'publish',
				'permalink'         => 'https://shop.example.com/product/ship-your-idea/',
				'sku'               => 'SYI',
				'price'             => '8.50',
				'regular_price'     => '',
				'sale_price'        => '',
				'manage_stock'      => false,
				'stock_quantity'    => null,
				'stock_status'      => 'instock',
				'date_created'      => at( '2026-01-02 03:04:05' ),
				'date_modified'     => at( '2026-03-01 10:00:00' ),
				'image_id'          => 795,
				'gallery_image_ids' => array( 796 ),
				'children'          => array( 732, 733 ),
				'price_min'         => '8.50',
				'price_max'         => '9.00',
			)
		);
		$v = array(
			new Fake(
				array(
					'id'             => 732,
					'permalink'      => 'https://shop.example.com/product/ship-your-idea/?attribute_pa_color=black',
					'sku'            => 'SYI-BLK',
					'price'          => '9.00',
					'regular_price'  => '9.00',
					'sale_price'     => '',
					'status'         => 'publish',
					'manage_stock'   => true,
					'stock_quantity' => 7,
					'stock_status'   => 'instock',
					'date_modified'  => at( '2026-03-02 08:15:00' ),
					'image_id'       => 795,
					'attributes'     => array( 'pa_color' => 'black' ),
				)
			),
			new Fake(
				array(
					'id'             => 733,
					'permalink'      => 'https://shop.example.com/product/ship-your-idea/?attribute_pa_color=green',
					'sku'            => 'SYI-GRN',
					'price'          => '8.50',
					'regular_price'  => '8.50',
					'sale_price'     => '',
					'status'         => 'publish',
					'manage_stock'   => false,
					'stock_quantity' => null,
					'stock_status'   => 'instock',
					'date_modified'  => at( '2026-03-01 10:00:00' ),
					'image_id'       => 0,
					'attributes'     => array( 'pa_color' => 'green' ),
				)
			),
		);
		return array( $p, $v );
	}

	/**
	 * A customer who ticked the opt-in.
	 */
	public static function customer(): Fake {
		return new Fake(
			array(
				'id'            => 25,
				'email'         => 'John.Doe@Example.com',
				'date_created'  => at( '2026-02-01 09:00:00' ),
				'date_modified' => at( '2026-02-03 09:00:00' ),
			),
			array(
				Shape::OPTIN => '1',
				Shape::OPTAT => '2026-02-03T09:00:00Z',
			)
		);
	}

	/**
	 * The change stamp of the customer: later than WooCommerce's modified time.
	 */
	public static function changed(): int {
		return (int) at( '2026-02-04 12:00:00' )->getTimestamp();
	}

	/**
	 * A paid guest order with a coupon and a partial refund.
	 */
	public static function order(): Fake {
		$item = new Fake(
			array(
				'id'           => 315,
				'product_id'   => 799,
				'variation_id' => 732,
				'quantity'     => 3,
				'total'        => '25.00',
				'product'      => new Fake( array( 'sku' => 'SYI-BLK' ) ),
			)
		);
		return new Fake(
			array(
				'id'             => 1027,
				'order_number'   => '1027',
				'status'         => 'completed',
				'currency'       => 'USD',
				'total'          => '29.35',
				'discount_total' => '2.00',
				'customer_id'    => 0,
				'billing_email'  => 'guest@example.com',
				'date_created'   => at( '2026-03-05 14:00:00' ),
				'date_modified'  => at( '2026-03-06 16:30:00' ),
				'date_paid'      => at( '2026-03-05 14:01:00' ),
				'items'          => array( $item ),
				'coupon_codes'   => array( 'spring2' ),
				'refunds'        => array( new Fake( array( 'id' => 1030, 'amount' => '5.5' ) ) ),
			),
			array(
				Shape::OPTIN => '1',
				Shape::OPTAT => '2026-03-05T14:00:30Z',
			)
		);
	}

	/**
	 * The three samples shaped, keyed by golden file name.
	 *
	 * @return array<string,array>
	 */
	public static function shaped(): array {
		list( $p, $v ) = self::product();
		return array(
			'product'  => array( Shape::product( $p, $v, 'USD', self::image() ) ),
			'customer' => array( Shape::customer( self::customer(), self::changed() ) ),
			'order'    => array( Shape::order( self::order(), 2 ) ),
		);
	}

	/**
	 * Encodes a value the way the plugin sends it, pretty-printed for review.
	 *
	 * @param mixed $v Value.
	 */
	public static function json( $v ): string {
		return json_encode( $v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}
}
