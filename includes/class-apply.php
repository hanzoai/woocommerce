<?php
/**
 * Apply: bidirectional updates from Hanzo applied to WooCommerce CRUD objects.
 *
 * @package Hanzo
 */

namespace Hanzo;

defined( 'ABSPATH' ) || exit;

/**
 * Applies outbound product, inventory, coupon, fulfillment and consent updates
 * from Hanzo Commerce into WooCommerce. Every applied record stamps its
 * canonical `synced_hash` in `_hanzo_synced_hash` meta and runs inside an
 * in-process guard (`Apply::applying()`) so local hooks do not echo the same
 * mutation back to Hanzo.
 */
final class Apply {

	/** Meta key storing the last canonical hash applied from Hanzo. */
	public const HASH = '_hanzo_synced_hash';

	/** Skew window in seconds for signed REST push requests. */
	public const SKEW = 300;

	/**
	 * True while Apply::batch is mutating WooCommerce objects.
	 *
	 * @var bool
	 */
	private static bool $applying = false;

	/**
	 * Whether an inbound apply pass is currently running.
	 */
	public static function applying(): bool {
		return self::$applying;
	}

	/**
	 * Registers the signed REST push endpoint `/wp-json/hanzo/v1/apply`.
	 */
	public static function hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Registers REST routes.
	 */
	public static function routes(): void {
		register_rest_route(
			'hanzo/v1',
			'/apply',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Verifies `X-Hanzo-Signature` on an inbound push from Hanzo Commerce.
	 *
	 * @param string $secret      Per-shop HMAC secret.
	 * @param string $header      X-Hanzo-Signature value.
	 * @param string $expect_shop Local shop UUID.
	 * @param string $shop        X-Hanzo-Shop header.
	 * @param string $topic       X-Hanzo-Topic header.
	 * @param string $delivery    X-Hanzo-Delivery header.
	 * @param string $body        Raw request body.
	 * @param int    $now         Current Unix timestamp.
	 */
	public static function verify( string $secret, string $header, string $expect_shop, string $shop, string $topic, string $delivery, string $body, int $now ): bool {
		if ( '' === $secret || '' === $header || '' === $expect_shop || ! hash_equals( $expect_shop, $shop ) ) {
			return false;
		}
		if ( '' === $topic || ! preg_match( '/^[A-Za-z0-9-]{1,64}$/', $delivery ) ) {
			return false;
		}
		$ts = 0;
		$v1 = '';
		foreach ( explode( ',', $header ) as $part ) {
			$kv = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $kv ) ) {
				continue;
			}
			if ( 't' === $kv[0] && ctype_digit( $kv[1] ) ) {
				$ts = (int) $kv[1];
			} elseif ( 'v1' === $kv[0] ) {
				$v1 = $kv[1];
			}
		}
		if ( $ts <= 0 || 64 !== strlen( $v1 ) || abs( $now - $ts ) > self::SKEW ) {
			return false;
		}
		$want = Client::sign( $secret, $ts, $shop, $topic, $delivery, $body );
		return hash_equals( $want, $v1 );
	}

	/**
	 * Handles a signed `POST /wp-json/hanzo/v1/apply` push.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest( $req ) {
		if ( ! Settings::ready() ) {
			return new \WP_Error( 'hanzo_unauthorized', 'not connected', array( 'status' => 401 ) );
		}
		$body = (string) $req->get_body();
		$ok   = self::verify(
			Settings::secret(),
			(string) $req->get_header( 'x-hanzo-signature' ),
			Settings::shop(),
			(string) $req->get_header( 'x-hanzo-shop' ),
			(string) $req->get_header( 'x-hanzo-topic' ),
			(string) $req->get_header( 'x-hanzo-delivery' ),
			$body,
			time()
		);
		if ( ! $ok ) {
			return new \WP_Error( 'hanzo_unauthorized', 'invalid signature', array( 'status' => 401 ) );
		}
		$decoded = json_decode( $body, true );
		$jobs    = is_array( $decoded ) && isset( $decoded['jobs'] ) && is_array( $decoded['jobs'] ) ? $decoded['jobs'] : array();
		return new \WP_REST_Response( self::batch( $jobs ), 200 );
	}

	/**
	 * Applies a batch of outbound job envelopes under the echo-suppression guard.
	 *
	 * @param array         $jobs     Outbound job envelopes.
	 * @param callable|null $resolver Optional `(string $op, array $job): ?object` for tests.
	 * @return array{applied:array<int,array{job_id:string,external_id:string}>,skipped:string[]}
	 */
	public static function batch( array $jobs, ?callable $resolver = null ): array {
		$applied        = array();
		$skipped        = array();
		self::$applying = true;
		try {
			foreach ( $jobs as $job ) {
				if ( ! is_array( $job ) ) {
					continue;
				}
				$job_id = isset( $job['job_id'] ) ? (string) $job['job_id'] : '';
				$op     = isset( $job['operation'] ) ? (string) $job['operation'] : '';
				$hash   = isset( $job['synced_hash'] ) ? (string) $job['synced_hash'] : '';
				$data   = isset( $job['data'] ) && is_array( $job['data'] ) ? $job['data'] : array();
				if ( '' === $job_id || '' === $op ) {
					continue;
				}
				$target = null !== $resolver ? $resolver( $op, $job ) : self::resolve( $op, $job, $data );
				if ( ! is_object( $target ) ) {
					$skipped[] = $job_id;
					continue;
				}
				$changed = self::dispatch( $op, $target, $data, $hash );
				$ext_id  = method_exists( $target, 'get_id' ) || is_callable( array( $target, 'get_id' ) ) ? (string) $target->get_id() : (string) ( $job['external_id'] ?? '' );
				if ( $changed ) {
					$applied[] = array(
						'job_id'      => $job_id,
						'external_id' => $ext_id,
					);
				} else {
					$skipped[] = $job_id;
					$applied[] = array(
						'job_id'      => $job_id,
						'external_id' => $ext_id,
					);
				}
			}
		} finally {
			self::$applying = false;
		}
		return array(
			'applied' => $applied,
			'skipped' => $skipped,
		);
	}

	/**
	 * Dispatches one outbound operation onto a target object.
	 *
	 * @param string $op     Operation name.
	 * @param object $target CRUD object.
	 * @param array  $data   Operation payload.
	 * @param string $hash   Canonical synced hash.
	 */
	private static function dispatch( string $op, object $target, array $data, string $hash ): bool {
		switch ( $op ) {
			case 'product.upsert':
				return self::product( $target, $data, $hash );
			case 'inventory.set':
				return self::inventory( $target, $data, $hash );
			case 'coupon.upsert':
				return self::coupon( $target, $data, $hash );
			case 'fulfillment.create':
				return self::fulfillment( $target, $data, $hash );
			case 'customer.consent':
				return self::consent( $target, $data, $hash );
			default:
				return false;
		}
	}

	/**
	 * Checks whether the target already carries `$hash` in `_hanzo_synced_hash`.
	 *
	 * @param object $target CRUD object.
	 * @param string $hash   Synced hash.
	 */
	private static function seen( object $target, string $hash ): bool {
		if ( '' === $hash ) {
			return false;
		}
		$prev = (string) $target->get_meta( self::HASH, true );
		return '' !== $prev && hash_equals( $prev, $hash );
	}

	/**
	 * Applies a product upsert onto a WC_Product.
	 *
	 * @param object $p    WC_Product.
	 * @param array  $data Product payload.
	 * @param string $hash Canonical hash.
	 */
	public static function product( object $p, array $data, string $hash ): bool {
		if ( self::seen( $p, $hash ) ) {
			return false;
		}
		if ( isset( $data['name'] ) ) {
			$p->set_name( (string) $data['name'] );
		}
		if ( isset( $data['slug'] ) && '' !== (string) $data['slug'] ) {
			$p->set_slug( (string) $data['slug'] );
		}
		if ( isset( $data['status'] ) ) {
			$p->set_status( (string) $data['status'] );
		}
		if ( isset( $data['sku'] ) && '' !== (string) $data['sku'] ) {
			$p->set_sku( (string) $data['sku'] );
		}
		if ( isset( $data['regular_price'] ) ) {
			$p->set_regular_price( (string) $data['regular_price'] );
			$p->set_price( (string) $data['regular_price'] );
		}
		if ( array_key_exists( 'manage_stock', $data ) ) {
			$manage = (bool) $data['manage_stock'];
			$p->set_manage_stock( $manage );
			if ( $manage && isset( $data['stock_quantity'] ) ) {
				$qty = (int) $data['stock_quantity'];
				$p->set_stock_quantity( $qty );
				$p->set_stock_status( $qty > 0 ? 'instock' : 'outofstock' );
			}
		}
		$p->update_meta_data( self::HASH, $hash );
		$p->save();
		return true;
	}

	/**
	 * Applies a master SKU inventory update onto a WC_Product or WC_Product_Variation.
	 *
	 * @param object $p    WC_Product.
	 * @param array  $data Inventory payload (`quantity`).
	 * @param string $hash Canonical hash.
	 */
	public static function inventory( object $p, array $data, string $hash ): bool {
		if ( self::seen( $p, $hash ) ) {
			return false;
		}
		$qty = isset( $data['quantity'] ) ? max( 0, (int) $data['quantity'] ) : 0;
		$p->set_manage_stock( true );
		$p->set_stock_quantity( $qty );
		$p->set_stock_status( $qty > 0 ? 'instock' : 'outofstock' );
		$p->update_meta_data( self::HASH, $hash );
		$p->save();
		return true;
	}

	/**
	 * Applies a coupon upsert onto a WC_Coupon.
	 *
	 * @param object $c    WC_Coupon.
	 * @param array  $data Coupon payload.
	 * @param string $hash Canonical hash.
	 */
	public static function coupon( object $c, array $data, string $hash ): bool {
		if ( self::seen( $c, $hash ) ) {
			return false;
		}
		if ( isset( $data['code'] ) ) {
			$c->set_code( (string) $data['code'] );
		}
		if ( isset( $data['description'] ) ) {
			$c->set_description( (string) $data['description'] );
		}
		if ( isset( $data['discount_type'] ) ) {
			$c->set_discount_type( (string) $data['discount_type'] );
		}
		if ( isset( $data['amount'] ) ) {
			$c->set_amount( (string) $data['amount'] );
		}
		if ( isset( $data['usage_limit'] ) && (int) $data['usage_limit'] > 0 ) {
			$c->set_usage_limit( (int) $data['usage_limit'] );
		}
		if ( isset( $data['individual_use'] ) ) {
			$c->set_individual_use( (bool) $data['individual_use'] );
		}
		$c->update_meta_data( self::HASH, $hash );
		$c->save();
		return true;
	}

	/**
	 * Applies an order fulfillment and tracking update onto a WC_Order.
	 *
	 * @param object $o    WC_Order.
	 * @param array  $data Fulfillment payload.
	 * @param string $hash Canonical hash.
	 */
	public static function fulfillment( object $o, array $data, string $hash ): bool {
		if ( self::seen( $o, $hash ) ) {
			return false;
		}
		$number  = isset( $data['trackingNumber'] ) ? (string) $data['trackingNumber'] : '';
		$carrier = isset( $data['carrier'] ) ? (string) $data['carrier'] : '';
		$url     = isset( $data['trackingUrl'] ) ? (string) $data['trackingUrl'] : '';
		if ( '' !== $number ) {
			$o->update_meta_data( '_hanzo_tracking_number', $number );
		}
		if ( '' !== $carrier ) {
			$o->update_meta_data( '_hanzo_tracking_carrier', $carrier );
		}
		if ( '' !== $url ) {
			$o->update_meta_data( '_hanzo_tracking_url', $url );
		}
		if ( '' !== $number && method_exists( $o, 'add_order_note' ) ) {
			$note = trim( $carrier . ' ' . $number . ( '' !== $url ? ' (' . $url . ')' : '' ) );
			$o->add_order_note( $note, empty( $data['notifyCustomer'] ) ? 0 : 1 );
		}
		$o->set_status( 'completed' );
		$o->update_meta_data( self::HASH, $hash );
		$o->save();
		return true;
	}

	/**
	 * Applies a marketing consent update onto a WC_Customer.
	 *
	 * @param object $c    WC_Customer.
	 * @param array  $data Consent payload.
	 * @param string $hash Canonical hash.
	 */
	public static function consent( object $c, array $data, string $hash ): bool {
		if ( self::seen( $c, $hash ) ) {
			return false;
		}
		$state = isset( $data['marketingConsent'] ) ? (string) $data['marketingConsent'] : '';
		if ( 'subscribed' === $state ) {
			$c->update_meta_data( Shape::OPTIN, '1' );
		} elseif ( 'unsubscribed' === $state ) {
			$c->update_meta_data( Shape::OPTIN, '0' );
		}
		$at = isset( $data['consentUpdatedAt'] ) && '' !== (string) $data['consentUpdatedAt']
			? (string) $data['consentUpdatedAt']
			: gmdate( 'Y-m-d\TH:i:s\Z' );
		$c->update_meta_data( Shape::OPTAT, $at );
		$c->update_meta_data( self::HASH, $hash );
		$c->save();
		return true;
	}

	/**
	 * Resolves or instantiates the WooCommerce CRUD target for an outbound job.
	 *
	 * @param string $op   Operation name.
	 * @param array  $job  Job envelope.
	 * @param array  $data Job data.
	 * @return object|null
	 */
	private static function resolve( string $op, array $job, array $data ): ?object {
		$ext_id = isset( $job['external_id'] ) ? (int) $job['external_id'] : 0;
		$sku    = isset( $job['sku'] ) ? (string) $job['sku'] : (string) ( $data['sku'] ?? '' );

		switch ( $op ) {
			case 'product.upsert':
				if ( $ext_id > 0 && function_exists( 'wc_get_product' ) ) {
					$p = wc_get_product( $ext_id );
					if ( is_object( $p ) ) {
						return $p;
					}
				}
				if ( '' !== $sku && function_exists( 'wc_get_product_id_by_sku' ) && function_exists( 'wc_get_product' ) ) {
					$found = (int) wc_get_product_id_by_sku( $sku );
					if ( $found > 0 ) {
						$p = wc_get_product( $found );
						if ( is_object( $p ) ) {
							return $p;
						}
					}
				}
				if ( class_exists( '\WC_Product_Simple' ) ) {
					return new \WC_Product_Simple();
				}
				return null;

			case 'inventory.set':
				if ( $ext_id > 0 && function_exists( 'wc_get_product' ) ) {
					$p = wc_get_product( $ext_id );
					if ( is_object( $p ) ) {
						return $p;
					}
				}
				if ( '' !== $sku && function_exists( 'wc_get_product_id_by_sku' ) && function_exists( 'wc_get_product' ) ) {
					$found = (int) wc_get_product_id_by_sku( $sku );
					if ( $found > 0 ) {
						$p = wc_get_product( $found );
						if ( is_object( $p ) ) {
							return $p;
						}
					}
				}
				return null;

			case 'coupon.upsert':
				$code = isset( $data['code'] ) ? (string) $data['code'] : '';
				if ( class_exists( '\WC_Coupon' ) ) {
					return new \WC_Coupon( $ext_id > 0 ? $ext_id : $code );
				}
				return null;

			case 'fulfillment.create':
				$ord_id = $ext_id > 0 ? $ext_id : (int) ( $data['orderExternalId'] ?? 0 );
				if ( $ord_id > 0 && function_exists( 'wc_get_order' ) ) {
					$o = wc_get_order( $ord_id );
					return is_object( $o ) ? $o : null;
				}
				return null;

			case 'customer.consent':
				if ( $ext_id > 0 && class_exists( '\WC_Customer' ) ) {
					try {
						return new \WC_Customer( $ext_id );
					} catch ( \Exception $e ) {
						return null;
					}
				}
				$email = isset( $data['email'] ) ? (string) $data['email'] : '';
				if ( '' !== $email && function_exists( 'get_user_by' ) && class_exists( '\WC_Customer' ) ) {
					$u = get_user_by( 'email', $email );
					if ( $u instanceof \WP_User ) {
						try {
							return new \WC_Customer( (int) $u->ID );
						} catch ( \Exception $e ) {
							return null;
						}
					}
				}
				return null;
		}
		return null;
	}
}
