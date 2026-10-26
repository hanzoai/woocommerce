<?php
/**
 * Consent: the marketing opt-in at checkout.
 *
 * @package Hanzo
 */

namespace Hanzo;

defined( 'ABSPATH' ) || exit;

/**
 * When the merchant turns it on, checkout asks for marketing consent with an
 * unchecked box. Block checkout gets it through the Additional Checkout Fields
 * API as `hanzo/marketing` (contact location, saved to the order and the
 * customer); classic checkout gets the same box and the same meta key. When
 * an order is placed the time is recorded beside the answer, so Hanzo knows
 * when and where consent was given. Hanzo sends marketing only to people
 * whose answer is yes.
 */
final class Consent {

	/** The field id registered with WooCommerce. */
	public const FIELD = 'hanzo/marketing';

	/**
	 * Registers the field and checkout hooks.
	 */
	public static function hooks(): void {
		add_action( 'woocommerce_init', array( self::class, 'field' ) );
		add_action( 'woocommerce_review_order_before_submit', array( self::class, 'box' ) );
		add_action( 'woocommerce_checkout_create_order', array( self::class, 'classic' ), 10, 1 );
		add_action( 'woocommerce_checkout_update_customer', array( self::class, 'classic' ), 10, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'placed' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'placed' ), 10, 1 );
	}

	/**
	 * Whether checkout asks.
	 */
	public static function asking(): bool {
		return Settings::opted() && Settings::on( Settings::ASK );
	}

	/**
	 * The block checkout field.
	 */
	public static function field(): void {
		if ( ! self::asking() || ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		$label = __( 'Email me news and offers', 'hanzo' );
		woocommerce_register_additional_checkout_field(
			array(
				'id'            => self::FIELD,
				'label'         => $label,
				'optionalLabel' => $label,
				'location'      => 'contact',
				'type'          => 'checkbox',
			)
		);
	}

	/**
	 * The classic checkout box, unchecked.
	 */
	public static function box(): void {
		if ( ! self::asking() ) {
			return;
		}
		printf(
			'<p class="form-row hanzo-marketing"><input type="hidden" name="hanzo_marketing_shown" value="1" /><label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox"><input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="hanzo_marketing" value="1" /> <span>%s</span></label></p>',
			esc_html__( 'Email me news and offers', 'hanzo' )
		);
	}

	/**
	 * Saves the classic box onto the order or customer being created.
	 * WooCommerce has verified the checkout nonce before these hooks run.
	 *
	 * @param object $o WC_Order or WC_Customer.
	 */
	public static function classic( $o ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WC_Checkout::process_checkout verifies woocommerce-process-checkout-nonce first.
		if ( ! self::asking() || ! is_object( $o ) || ! method_exists( $o, 'update_meta_data' ) || empty( $_POST['hanzo_marketing_shown'] ) ) {
			return;
		}
		$o->update_meta_data( Shape::OPTIN, empty( $_POST['hanzo_marketing'] ) ? '0' : '1' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Records when an answer was given, on the order and the customer.
	 *
	 * @param mixed $a Order id (classic) or WC_Order (Store API).
	 * @param mixed $b Posted data (classic).
	 * @param mixed $c WC_Order (classic).
	 */
	public static function placed( $a, $b = null, $c = null ): void {
		$order = $c instanceof \WC_Order ? $c : ( $a instanceof \WC_Order ? $a : wc_get_order( $a ) );
		if ( ! $order instanceof \WC_Order || ! Settings::opted() ) {
			return;
		}
		$answer = (string) $order->get_meta( Shape::OPTIN, true );
		if ( '' === $answer ) {
			return;
		}
		$at = gmdate( 'Y-m-d\TH:i:s\Z' );
		$order->update_meta_data( Shape::OPTAT, $at );
		$order->save();
		$user = (int) $order->get_customer_id();
		if ( $user > 0 ) {
			update_user_meta( $user, Shape::OPTIN, $answer );
			update_user_meta( $user, Shape::OPTAT, $at );
			Sync::touch( $user );
		}
	}

	/**
	 * A person's answer as Hanzo's consent state.
	 *
	 * @param string $answer Stored meta value.
	 */
	public static function state( string $answer ): string {
		if ( '1' === $answer ) {
			return 'subscribed';
		}
		return '0' === $answer ? 'unsubscribed' : 'unknown';
	}
}
