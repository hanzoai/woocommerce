<?php
/**
 * Privacy: WordPress personal data export and erase.
 *
 * @package Hanzo
 */

namespace Hanzo;

defined( 'ABSPATH' ) || exit;

/**
 * The eraser forwards an erase request to Hanzo for every id the person was
 * synced under: their customer id, and guest:<order id> for each guest order
 * placed with their email. It runs before WooCommerce's own erasers, which
 * may anonymize those orders. The exporter states what Hanzo receives.
 */
final class Privacy {

	private const PAGE = 100;

	/**
	 * Registers the exporter, eraser and policy text.
	 */
	public static function hooks(): void {
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_action( 'admin_init', array( self::class, 'policy' ) );
	}

	/**
	 * Puts the Hanzo eraser first.
	 *
	 * @param array $erasers Registered erasers.
	 */
	public static function erasers( $erasers ): array {
		return array(
			'hanzo' => array(
				'eraser_friendly_name' => __( 'Hanzo', 'hanzo' ),
				'callback'             => array( self::class, 'erase' ),
			),
		) + (array) $erasers;
	}

	/**
	 * Adds the Hanzo exporter.
	 *
	 * @param array $exporters Registered exporters.
	 */
	public static function exporters( $exporters ): array {
		$exporters          = (array) $exporters;
		$exporters['hanzo'] = array(
			'exporter_friendly_name' => __( 'Hanzo', 'hanzo' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Queues erase requests for one email, a page of guest orders at a time.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page, from 1.
	 */
	public static function erase( $email, $page = 1 ): array {
		$page = max( 1, (int) $page );
		$done = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
		if ( ! Settings::ready() || ! function_exists( 'as_enqueue_async_action' ) || ! is_email( $email ) ) {
			return $done;
		}
		$ids = self::ids( (string) $email, $page );
		foreach ( $ids['ids'] as $id ) {
			as_enqueue_async_action( 'hanzo_erase', array( $id ), Sync::GROUP );
		}
		if ( array() !== $ids['ids'] ) {
			$done['messages'][] = __( 'Hanzo was asked to erase the records it synced for this person.', 'hanzo' );
		}
		$done['done'] = $ids['done'];
		return $done;
	}

	/**
	 * The ids a person was synced under, for one page of their guest orders.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page, from 1.
	 * @return array{ids:string[],done:bool}
	 */
	private static function ids( string $email, int $page ): array {
		$ids = array();
		if ( 1 === $page ) {
			$user = get_user_by( 'email', $email );
			if ( $user instanceof \WP_User ) {
				$ids[] = (string) $user->ID;
			}
		}
		$orders = wc_get_orders(
			array(
				'type'          => 'shop_order',
				'billing_email' => $email,
				'limit'         => self::PAGE,
				'page'          => $page,
				'orderby'       => 'ID',
				'order'         => 'ASC',
			)
		);
		foreach ( $orders as $o ) {
			if ( 0 === (int) $o->get_customer_id() ) {
				$ids[] = 'guest:' . (int) $o->get_id();
			}
		}
		return array(
			'ids'  => $ids,
			'done' => count( $orders ) < self::PAGE,
		);
	}

	/**
	 * Exports what the plugin sends to Hanzo about one email.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 */
	public static function export( $email, $page = 1 ): array {
		$out = array(
			'data' => array(),
			'done' => true,
		);
		if ( ! Settings::opted() || (int) $page > 1 ) {
			return $out;
		}
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user instanceof \WP_User ) {
			return $out;
		}
		$out['data'][] = array(
			'group_id'    => 'hanzo',
			'group_label' => __( 'Hanzo', 'hanzo' ),
			'item_id'     => 'hanzo-' . $user->ID,
			'data'        => array(
				array(
					'name'  => __( 'Sent to Hanzo', 'hanzo' ),
					'value' => __( 'Customer id, email, account dates, orders and marketing consent', 'hanzo' ),
				),
				array(
					'name'  => __( 'Marketing consent', 'hanzo' ),
					'value' => Consent::state( (string) get_user_meta( $user->ID, Shape::OPTIN, true ) ),
				),
			),
		);
		return $out;
	}

	/**
	 * Suggested privacy policy text.
	 */
	public static function policy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) || ! Settings::opted() ) {
			return;
		}
		wp_add_privacy_policy_content(
			'Hanzo',
			wp_kses_post(
				wpautop(
					__( 'This store uses Hanzo (hanzo.ai) for marketing and analytics. Product, customer and order records, including customer email addresses and marketing consent, are sent to Hanzo. Pages you visit are counted without identifying you; with your analytics consent, product views, searches, cart activity and purchases are recorded under an anonymous id. Marketing email is sent only if you opted in.', 'hanzo' )
				)
			)
		);
	}
}
