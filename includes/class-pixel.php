<?php
/**
 * Pixel: storefront analytics, shipped inside the plugin.
 *
 * @package Hanzo
 */

namespace Hanzo;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues assets/pixel.js on storefront pages when the merchant turned it
 * on and saved a publishable key. The script sends to Hanzo's first-party
 * event endpoint (`/v1/event`). Page views are counted for every visitor
 * without an identifier; product, collection, search, cart, checkout and
 * purchase events are sent only with the visitor's analytics consent, read
 * from the WP Consent API when a consent plugin sets it. With no consent
 * signal, nothing beyond the anonymous page view is sent.
 */
final class Pixel {

	private const QUEUE = 'hanzo_events';

	/**
	 * Registers storefront hooks.
	 */
	public static function hooks(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'woocommerce_add_to_cart', array( self::class, 'added' ), 10, 6 );
		add_action( 'woocommerce_remove_cart_item', array( self::class, 'removed' ), 10, 2 );
		add_filter( 'wp_consent_api_registered_' . plugin_basename( FILE ), '__return_true' );
	}

	/**
	 * Whether the pixel runs on this request.
	 */
	public static function active(): bool {
		return Settings::opted()
			&& Settings::on( Settings::PIXEL )
			&& self::valid( (string) get_option( Settings::PK, '' ) )
			&& ! is_admin()
			&& ! current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Whether a value is a publishable key.
	 *
	 * @param string $pk Candidate.
	 */
	public static function valid( string $pk ): bool {
		return 1 === preg_match( '/^pk-[A-Za-z0-9_-]{8,200}$/', $pk );
	}

	/**
	 * Enqueues the script with its page context.
	 */
	public static function enqueue(): void {
		if ( ! self::active() ) {
			return;
		}
		wp_enqueue_script(
			'hanzo-pixel',
			plugins_url( 'assets/pixel.js', FILE ),
			array(),
			VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		$config = array(
			'endpoint' => Client::base() . '/v1/event',
			'key'      => (string) get_option( Settings::PK, '' ),
			'currency' => get_woocommerce_currency(),
			'version'  => VERSION,
			'page'     => self::context(),
			'queued'   => self::drain(),
		);
		wp_add_inline_script( 'hanzo-pixel', 'window.hanzoPixel=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
	}

	/**
	 * What this page is, for the event it maps to.
	 *
	 * @return array<string,mixed>
	 */
	private static function context(): array {
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) {
			return self::purchase();
		}
		if ( function_exists( 'is_product' ) && is_product() ) {
			$p = wc_get_product( get_queried_object_id() );
			if ( $p ) {
				return array(
					'type'  => 'product',
					'id'    => (string) $p->get_id(),
					'sku'   => (string) $p->get_sku(),
					'price' => (string) wc_get_price_to_display( $p ),
				);
			}
		}
		if ( ( function_exists( 'is_shop' ) && is_shop() ) || ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) ) {
			$term = get_queried_object();
			return array(
				'type' => 'collection',
				'id'   => $term instanceof \WP_Term ? $term->taxonomy . ':' . $term->slug : 'shop',
			);
		}
		if ( is_search() ) {
			return array(
				'type'  => 'search',
				'query' => mb_substr( get_search_query( false ), 0, 100 ),
			);
		}
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			return array(
				'type'  => 'cart',
				'value' => WC()->cart ? (string) WC()->cart->get_total( 'edit' ) : '',
			);
		}
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return array(
				'type'  => 'checkout',
				'value' => WC()->cart ? (string) WC()->cart->get_total( 'edit' ) : '',
			);
		}
		return array( 'type' => 'page' );
	}

	/**
	 * The order on the thank-you page, when its key matches.
	 *
	 * @return array<string,mixed>
	 */
	private static function purchase(): array {
		$id = absint( get_query_var( 'order-received' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order key in the URL is WooCommerce's own capability for this page.
		$key   = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$order = $id > 0 ? wc_get_order( $id ) : false;
		if ( ! $order instanceof \WC_Order || '' === $key || ! hash_equals( (string) $order->get_order_key(), $key ) ) {
			return array( 'type' => 'page' );
		}
		return array(
			'type'     => 'purchase',
			'id'       => (string) $order->get_id(),
			'value'    => (string) $order->get_total(),
			'currency' => (string) $order->get_currency(),
			'items'    => (int) $order->get_item_count(),
		);
	}

	/**
	 * Remembers a cart add made by a full page load, for the next page to
	 * report. Script-driven adds are reported by the script itself.
	 *
	 * @param string $key       Cart item key.
	 * @param int    $product   Product id.
	 * @param int    $quantity  Quantity.
	 * @param int    $variation Variation id.
	 */
	public static function added( $key, $product, $quantity, $variation = 0 ): void {
		self::remember( 'cart_add', (int) ( $variation ? $variation : $product ), (int) $quantity );
	}

	/**
	 * Remembers a cart remove made by a full page load.
	 *
	 * @param string $key  Cart item key.
	 * @param object $cart WC_Cart.
	 */
	public static function removed( $key, $cart ): void {
		$item = is_object( $cart ) && isset( $cart->cart_contents[ $key ] ) ? $cart->cart_contents[ $key ] : array();
		$id   = (int) ( ! empty( $item['variation_id'] ) ? $item['variation_id'] : ( $item['product_id'] ?? 0 ) );
		self::remember( 'cart_remove', $id, (int) ( $item['quantity'] ?? 0 ) );
	}

	/**
	 * Adds an event to the visitor's own WooCommerce session.
	 *
	 * @param string $event    Event name.
	 * @param int    $id       Product or variation id.
	 * @param int    $quantity Quantity.
	 */
	private static function remember( string $event, int $id, int $quantity ): void {
		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! self::active() ) {
			return;
		}
		$session = WC()->session;
		if ( ! $session instanceof \WC_Session ) {
			return;
		}
		$queue   = (array) $session->get( self::QUEUE, array() );
		$queue[] = array(
			'event'    => $event,
			'id'       => (string) $id,
			'quantity' => $quantity,
		);
		$session->set( self::QUEUE, array_slice( $queue, -20 ) );
	}

	/**
	 * Takes the remembered events.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function drain(): array {
		$session = function_exists( 'WC' ) ? WC()->session : null;
		if ( ! $session instanceof \WC_Session ) {
			return array();
		}
		$queue = (array) $session->get( self::QUEUE, array() );
		if ( array() !== $queue ) {
			$session->set( self::QUEUE, array() );
		}
		return array_values( $queue );
	}
}
