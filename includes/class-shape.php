<?php
/**
 * Shape: WooCommerce objects as REST v3 JSON.
 *
 * @package Hanzo
 */

namespace Hanzo;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the REST v3 representation of products, customers and orders from
 * WooCommerce CRUD objects, limited to the fields Hanzo reads. Field names and
 * formats are the REST API's (`*_gmt` timestamps, decimal strings), so the
 * server's normalizer reads plugin batches and REST exports alike. Two
 * additions: products carry the store `currency`, and a variable product
 * embeds its variation objects where the REST API lists only their ids.
 *
 * Every method is pure: it reads only the getters of the objects it is given
 * and the callables passed in.
 */
final class Shape {

	/** Meta key the checkout opt-in is stored under (Additional Checkout Fields, contact location). */
	public const OPTIN = '_wc_other/hanzo/marketing';

	/** Meta key holding when the opt-in was recorded. */
	public const OPTAT = 'hanzo_consent_at';

	/**
	 * A product with its variations.
	 *
	 * @param object   $p          WC_Product.
	 * @param object[] $variations WC_Product_Variation children, for a variable product.
	 * @param string   $currency   Store currency.
	 * @param callable $image      Maps an attachment id to its URL or ''.
	 * @return array<string,mixed>
	 */
	public static function product( object $p, array $variations, string $currency, callable $image ): array {
		$images = array();
		foreach ( array_merge( array( (int) $p->get_image_id() ), array_map( 'intval', (array) $p->get_gallery_image_ids() ) ) as $id ) {
			$src = $id > 0 ? (string) $image( $id ) : '';
			if ( '' !== $src ) {
				$images[] = array(
					'id'  => $id,
					'src' => $src,
				);
			}
		}
		$out = array(
			'id'                => (int) $p->get_id(),
			'name'              => (string) $p->get_name(),
			'type'              => (string) $p->get_type(),
			'status'            => (string) $p->get_status(),
			'permalink'         => (string) $p->get_permalink(),
			'sku'               => (string) $p->get_sku(),
			'price'             => (string) $p->get_price( 'edit' ),
			'regular_price'     => (string) $p->get_regular_price( 'edit' ),
			'sale_price'        => (string) $p->get_sale_price( 'edit' ),
			'manage_stock'      => (bool) $p->get_manage_stock(),
			'stock_quantity'    => $p->get_manage_stock() ? (int) $p->get_stock_quantity() : null,
			'stock_status'      => (string) $p->get_stock_status(),
			'date_created_gmt'  => self::date( $p->get_date_created() ),
			'date_modified_gmt' => self::date( $p->get_date_modified() ),
			'images'            => $images,
			'currency'          => $currency,
			'variations'        => array(),
		);
		if ( method_exists( $p, 'get_global_unique_id' ) ) {
			$out['global_unique_id'] = (string) $p->get_global_unique_id();
		}
		foreach ( $variations as $v ) {
			$out['variations'][] = self::variation( $v, $image );
		}
		return $out;
	}

	/**
	 * One variation.
	 *
	 * @param object   $v     WC_Product_Variation.
	 * @param callable $image Maps an attachment id to its URL or ''.
	 * @return array<string,mixed>
	 */
	public static function variation( object $v, callable $image ): array {
		$id         = (int) $v->get_image_id();
		$src        = $id > 0 ? (string) $image( $id ) : '';
		$attributes = array();
		foreach ( (array) $v->get_attributes() as $name => $option ) {
			$attributes[] = array(
				'name'   => (string) $name,
				'option' => (string) $option,
			);
		}
		return array(
			'id'                => (int) $v->get_id(),
			'permalink'         => (string) $v->get_permalink(),
			'sku'               => (string) $v->get_sku(),
			'price'             => (string) $v->get_price( 'edit' ),
			'regular_price'     => (string) $v->get_regular_price( 'edit' ),
			'sale_price'        => (string) $v->get_sale_price( 'edit' ),
			'status'            => (string) $v->get_status(),
			'manage_stock'      => (bool) $v->get_manage_stock(),
			'stock_quantity'    => $v->get_manage_stock() ? (int) $v->get_stock_quantity() : null,
			'stock_status'      => (string) $v->get_stock_status(),
			'date_modified_gmt' => self::date( $v->get_date_modified() ),
			'image'             => '' === $src ? null : array(
				'id'  => $id,
				'src' => $src,
			),
			'attributes'        => $attributes,
		);
	}

	/**
	 * A customer. Only the id, email, dates and opt-in are sent.
	 *
	 * @param object $c       WC_Customer.
	 * @param int    $changed The plugin's last change stamp for the customer, Unix seconds.
	 * @return array<string,mixed>
	 */
	public static function customer( object $c, int $changed ): array {
		$modified = $c->get_date_modified();
		$at       = $modified instanceof \DateTimeInterface ? $modified->getTimestamp() : 0;
		$created  = $c->get_date_created();
		if ( 0 === $at && $created instanceof \DateTimeInterface ) {
			$at = $created->getTimestamp();
		}
		return array(
			'id'                => (int) $c->get_id(),
			'email'             => (string) $c->get_email(),
			'role'              => 'customer',
			'date_created_gmt'  => self::date( $created ),
			'date_modified_gmt' => self::stamp( max( $at, $changed ) ),
			'meta_data'         => self::meta( $c ),
		);
	}

	/**
	 * An order. A guest's billing email is included; a registered customer's
	 * is not, since the customer record carries it.
	 *
	 * @param object $o  WC_Order.
	 * @param int    $dp Price decimals of the store.
	 * @return array<string,mixed>
	 */
	public static function order( object $o, int $dp ): array {
		$lines = array();
		foreach ( (array) $o->get_items( 'line_item' ) as $item ) {
			$qty     = (int) $item->get_quantity();
			$product = $item->get_product();
			$lines[] = array(
				'id'           => (int) $item->get_id(),
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'quantity'     => $qty,
				'sku'          => is_object( $product ) ? (string) $product->get_sku() : '',
				'total'        => self::money( $item->get_total(), $dp ),
				'price'        => self::money( $qty > 0 ? (float) $item->get_total() / $qty : 0, $dp ),
			);
		}
		$coupons = array();
		foreach ( (array) $o->get_coupon_codes() as $code ) {
			$coupons[] = array( 'code' => (string) $code );
		}
		$refunds = array();
		foreach ( (array) $o->get_refunds() as $r ) {
			$refunds[] = array(
				'id'    => (int) $r->get_id(),
				'total' => self::money( -1 * abs( (float) $r->get_amount() ), $dp ),
			);
		}
		$customer = (int) $o->get_customer_id();
		return array(
			'id'                => (int) $o->get_id(),
			'number'            => (string) $o->get_order_number(),
			'status'            => (string) $o->get_status(),
			'currency'          => (string) $o->get_currency(),
			'total'             => self::money( $o->get_total(), $dp ),
			'discount_total'    => self::money( $o->get_discount_total(), $dp ),
			'customer_id'       => $customer,
			'billing'           => 0 === $customer ? array( 'email' => (string) $o->get_billing_email() ) : (object) array(),
			'date_created_gmt'  => self::date( $o->get_date_created() ),
			'date_modified_gmt' => self::date( $o->get_date_modified() ),
			'date_paid_gmt'     => self::date( $o->get_date_paid() ),
			'line_items'        => $lines,
			'coupon_lines'      => $coupons,
			'refunds'           => $refunds,
			'meta_data'         => self::meta( $o ),
		);
	}

	/**
	 * The opt-in meta an object holds, as REST meta_data.
	 *
	 * @param object $o WC_Data.
	 * @return array<int,array{key:string,value:string}>
	 */
	public static function meta( object $o ): array {
		$out = array();
		foreach ( array( self::OPTIN, self::OPTAT ) as $key ) {
			$v = $o->get_meta( $key, true );
			if ( is_scalar( $v ) && '' !== (string) $v ) {
				$out[] = array(
					'key'   => $key,
					'value' => (string) $v,
				);
			}
		}
		return $out;
	}

	/**
	 * A REST `*_gmt` timestamp, or null.
	 *
	 * @param mixed $d WC_DateTime or null.
	 */
	public static function date( $d ): ?string {
		return $d instanceof \DateTimeInterface ? self::stamp( $d->getTimestamp() ) : null;
	}

	/**
	 * Unix seconds as a REST `*_gmt` timestamp, or null for zero.
	 *
	 * @param int $t Unix seconds.
	 */
	public static function stamp( int $t ): ?string {
		return $t > 0 ? gmdate( 'Y-m-d\TH:i:s', $t ) : null;
	}

	/**
	 * A decimal string at the store's precision.
	 *
	 * @param mixed $v  Amount.
	 * @param int   $dp Decimals.
	 */
	public static function money( $v, int $dp ): string {
		return number_format( (float) $v, max( 0, $dp ), '.', '' );
	}
}
