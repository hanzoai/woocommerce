<?php
/**
 * Admin: the WooCommerce > Hanzo page.
 *
 * @package Hanzo
 */

namespace Hanzo;

defined( 'ABSPATH' ) || exit;

/**
 * One page under WooCommerce. Before a store manager opts in it shows only
 * what Hanzo would receive and an agree button; the plugin makes no external
 * call until then. After opting in: the API key, connect, the storefront
 * options, sync now, and disconnect. Every action posts to admin-post.php
 * with its own nonce and requires manage_woocommerce. The stored key is
 * never printed back.
 */
final class Admin {

	private const CAP = 'manage_woocommerce';

	/** Result codes the page may report, and their text. */
	private const NOTES = array(
		'optin'        => array( 'success', 'Opted in. Paste your Hanzo API key to connect.' ),
		'saved'        => array( 'success', 'Settings saved.' ),
		'connected'    => array( 'success', 'Connected. The first sync has been scheduled.' ),
		'synced'       => array( 'success', 'A full sync has been scheduled.' ),
		'disconnected' => array( 'success', 'Disconnected. The plugin makes no further calls to Hanzo.' ),
		'badkey'       => array( 'error', 'That does not look like a Hanzo API key.' ),
		'badpk'        => array( 'error', 'A publishable key starts with pk-.' ),
		'nokey'        => array( 'error', 'Save an API key first.' ),
		'denied'       => array( 'error', 'Hanzo refused the key, or this shop is connected to another org.' ),
		'failed'       => array( 'error', 'Hanzo could not be reached. Try again shortly.' ),
	);

	/**
	 * Registers the menu, the action handlers and the plugin row link.
	 */
	public static function hooks(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		foreach ( array( 'optin', 'save', 'connect', 'sync', 'disconnect' ) as $action ) {
			add_action( 'admin_post_hanzo_' . $action, array( self::class, $action ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( FILE ), array( self::class, 'links' ) );
	}

	/**
	 * Adds WooCommerce > Hanzo.
	 */
	public static function menu(): void {
		add_submenu_page( 'woocommerce', __( 'Hanzo', 'hanzo' ), __( 'Hanzo', 'hanzo' ), self::CAP, 'hanzo', array( self::class, 'page' ) );
	}

	/**
	 * Adds a Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 */
	public static function links( $links ): array {
		$links   = (array) $links;
		$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=hanzo' ) ) . '">' . esc_html__( 'Settings', 'hanzo' ) . '</a>';
		return $links;
	}

	/**
	 * Renders the page.
	 */
	public static function page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to manage Hanzo.', 'hanzo' ), 403 );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Hanzo', 'hanzo' ) . '</h1>';
		self::note();
		if ( Settings::opted() ) {
			self::settings();
		} else {
			self::consent();
		}
		echo '</div>';
	}

	/**
	 * Shows the result of the last action. Only known codes print, as fixed
	 * text.
	 */
	private static function note(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only; the value selects a fixed message.
		$code = isset( $_GET['hanzo'] ) ? sanitize_key( wp_unslash( $_GET['hanzo'] ) ) : '';
		if ( ! isset( self::NOTES[ $code ] ) ) {
			return;
		}
		list( $type, $text ) = self::NOTES[ $code ];
		printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $type ), esc_html( $text ) );
	}

	/**
	 * The opt-in screen: what is sent, where, and why, before anything is.
	 */
	private static function consent(): void {
		$items = array(
			__( 'Products and variations: id, name, type, status, link, SKU, GTIN, prices, stock, images and modified dates.', 'hanzo' ),
			__( 'Customers: id, email address, account dates and marketing consent. Names, addresses and phone numbers are not sent.', 'hanzo' ),
			__( 'Orders: id, number, status, currency, totals, line items, coupon codes, refunds, dates, and the billing email of guest orders.', 'hanzo' ),
			__( 'Erase requests from Tools > Erase Personal Data, as the ids a person was synced under.', 'hanzo' ),
			__( 'If you turn on storefront analytics: anonymous page views for every visitor; product views, searches, cart activity, checkout starts and purchases only from visitors who give analytics consent through your consent plugin.', 'hanzo' ),
		);
		echo '<p>' . esc_html__( 'Hanzo runs marketing, analytics, insights, SEO and AEO for your store from a copy of your catalog, customers and orders kept in your Hanzo org.', 'hanzo' ) . '</p>';
		echo '<h2>' . esc_html__( 'What this plugin sends to Hanzo', 'hanzo' ) . '</h2><ul class="ul-disc">';
		foreach ( $items as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}
		echo '</ul><p>';
		printf(
			/* translators: %s: API host. */
			esc_html__( 'Data goes to %s over HTTPS, signed with a key unique to this store. Nothing is sent until you agree below, and Disconnect stops it at any time.', 'hanzo' ),
			'<code>' . esc_html( (string) wp_parse_url( Client::base(), PHP_URL_HOST ) ) . '</code>'
		);
		echo '</p><p><a href="https://hanzo.ai/terms" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Terms of Service', 'hanzo' ) . '</a> &middot; <a href="https://hanzo.ai/privacy" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Privacy Policy', 'hanzo' ) . '</a></p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="hanzo_optin" />';
		wp_nonce_field( 'hanzo_optin' );
		submit_button( __( 'I agree, allow the plugin to contact Hanzo', 'hanzo' ) );
		echo '</form>';
	}

	/**
	 * The settings screen.
	 */
	private static function settings(): void {
		$key       = Settings::key();
		$connected = '' !== Settings::secret();
		$status    = get_option( Settings::STATUS );
		$source    = get_option( Settings::SOURCE );
		$post      = esc_url( admin_url( 'admin-post.php' ) );

		echo '<h2>' . esc_html__( 'Connection', 'hanzo' ) . '</h2><table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Status', 'hanzo' ) . '</th><td>';
		echo esc_html( $connected ? __( 'Connected', 'hanzo' ) : __( 'Not connected', 'hanzo' ) );
		if ( is_array( $status ) && isset( $status['state'], $status['at'] ) ) {
			printf(
				/* translators: 1: outcome, 2: code, 3: time. */
				' &middot; ' . esc_html__( 'last call: %1$s (%2$s) at %3$s', 'hanzo' ),
				esc_html( (string) $status['state'] ),
				esc_html( (string) ( $status['code'] ?? '' ) ),
				esc_html( wp_date( 'Y-m-d H:i', (int) $status['at'] ) )
			);
		}
		echo '</td></tr><tr><th scope="row">' . esc_html__( 'Shop id', 'hanzo' ) . '</th><td><code>' . esc_html( Settings::shop() ) . '</code>';
		if ( $connected && is_array( $source ) && ! empty( $source['source_id'] ) ) {
			printf(
				' &middot; <code>%1$s</code> (%2$s, %3$s)',
				esc_html( (string) $source['source_id'] ),
				esc_html( (string) ( $source['org'] ?? '' ) ),
				esc_html( (string) ( $source['sync_mode'] ?? 'bidirectional' ) )
			);
		}
		echo '</td></tr></table>';

		echo '<form method="post" action="' . $post . '"><input type="hidden" name="action" value="hanzo_save" />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		wp_nonce_field( 'hanzo_save' );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="hanzo_key">' . esc_html__( 'Hanzo API key', 'hanzo' ) . '</label></th><td>';
		if ( Settings::pinned() ) {
			echo '<p>' . esc_html__( 'Set by HANZO_API_KEY in wp-config.php.', 'hanzo' ) . '</p>';
		} else {
			echo '<input type="password" id="hanzo_key" name="hanzo_key" class="regular-text" autocomplete="off" spellcheck="false" value="" placeholder="' . esc_attr( '' !== $key ? __( 'Saved. Leave empty to keep it.', 'hanzo' ) : '' ) . '" />';
			echo '<p class="description">' . esc_html__( 'Create a key for your org in the Hanzo console and paste it here. It is stored encrypted and never shown again.', 'hanzo' ) . '</p>';
		}
		echo '</td></tr><tr><th scope="row"><label for="hanzo_pk">' . esc_html__( 'Publishable key', 'hanzo' ) . '</label></th><td>';
		echo '<input type="text" id="hanzo_pk" name="hanzo_pk" class="regular-text" autocomplete="off" spellcheck="false" value="' . esc_attr( (string) get_option( Settings::PK, '' ) ) . '" />';
		echo '<p class="description">' . esc_html__( 'The pk- key from the Hanzo console for storefront analytics. It is public by design: it can write events and read nothing.', 'hanzo' ) . '</p></td></tr>';
		self::toggle( Settings::PIXEL, __( 'Storefront analytics', 'hanzo' ), __( 'Load the Hanzo pixel on storefront pages. Page views are anonymous; other events need the visitor\'s analytics consent from your consent plugin.', 'hanzo' ) );
		self::toggle( Settings::ASK, __( 'Ask for marketing consent', 'hanzo' ), __( 'Add an unchecked "Email me news and offers" box to checkout. Hanzo emails only people who tick it.', 'hanzo' ) );
		self::toggle( Settings::SCHEMA, __( 'Product structured data', 'hanzo' ), __( 'Print Product JSON-LD on product pages, only when WooCommerce and your SEO plugin do not already print it.', 'hanzo' ) );
		echo '</table>';
		submit_button( __( 'Save settings', 'hanzo' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Sync', 'hanzo' ) . '</h2><p>';
		self::button( 'connect', $connected ? __( 'Reconnect', 'hanzo' ) : __( 'Connect', 'hanzo' ), 'primary' );
		if ( $connected ) {
			self::button( 'sync', __( 'Sync everything now', 'hanzo' ), 'secondary' );
		}
		self::button( 'disconnect', __( 'Disconnect and stop', 'hanzo' ), 'delete' );
		echo '</p>';
	}

	/**
	 * One yes/no setting row.
	 *
	 * @param string $name  Option.
	 * @param string $label Label.
	 * @param string $help  Description.
	 */
	private static function toggle( string $name, string $label, string $help ): void {
		printf(
			'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="%2$s" value="yes" %3$s /> %4$s</label></td></tr>',
			esc_html( $label ),
			esc_attr( $name ),
			checked( Settings::on( $name ), true, false ),
			esc_html( $help )
		);
	}

	/**
	 * One action button in its own form.
	 *
	 * @param string $action Action suffix.
	 * @param string $label  Label.
	 * @param string $type   Button class.
	 */
	private static function button( string $action, string $label, string $type ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px"><input type="hidden" name="action" value="' . esc_attr( 'hanzo_' . $action ) . '" />';
		wp_nonce_field( 'hanzo_' . $action );
		submit_button( $label, $type, 'submit', false );
		echo '</form>';
	}

	/**
	 * Stops a request from anyone who may not manage the store. Each action
	 * checks its own nonce right after.
	 */
	private static function allowed(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to manage Hanzo.', 'hanzo' ), 403 );
		}
	}

	/**
	 * Returns to the page with a result code.
	 *
	 * @param string $code Key of NOTES.
	 */
	private static function back( string $code ): void {
		wp_safe_redirect( add_query_arg( 'hanzo', $code, admin_url( 'admin.php?page=hanzo' ) ) );
		exit;
	}

	/**
	 * Records the opt-in.
	 */
	public static function optin(): void {
		self::allowed();
		check_admin_referer( 'hanzo_optin' );
		update_option(
			Settings::OPTIN,
			array(
				'at'   => time(),
				'user' => get_current_user_id(),
			),
			false
		);
		Settings::shop();
		self::back( 'optin' );
	}

	/**
	 * Saves the key and toggles.
	 */
	public static function save(): void {
		self::allowed();
		check_admin_referer( 'hanzo_save' );
		if ( ! Settings::opted() ) {
			self::back( 'nokey' );
		}
		$key = isset( $_POST['hanzo_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['hanzo_key'] ) ) ) : '';
		if ( '' !== $key && ! Settings::pinned() ) {
			if ( ! preg_match( '/^[A-Za-z0-9._-]{16,512}$/', $key ) || str_starts_with( $key, 'pk-' ) ) {
				self::back( 'badkey' );
			}
			Settings::store( $key );
		}
		$pk = isset( $_POST['hanzo_pk'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['hanzo_pk'] ) ) ) : '';
		if ( '' !== $pk && ! Pixel::valid( $pk ) ) {
			self::back( 'badpk' );
		}
		update_option( Settings::PK, $pk, false );
		foreach ( array( Settings::PIXEL, Settings::ASK, Settings::SCHEMA ) as $name ) {
			update_option( $name, empty( $_POST[ $name ] ) ? 'no' : 'yes' );
		}
		self::back( 'saved' );
	}

	/**
	 * Connects and schedules the first full sync.
	 */
	public static function connect(): void {
		self::allowed();
		check_admin_referer( 'hanzo_connect' );
		if ( '' === Settings::key() ) {
			self::back( 'nokey' );
		}
		$res = Client::connect();
		if ( is_wp_error( $res ) ) {
			self::back( 'hanzo_denied' === $res->get_error_code() ? 'denied' : 'failed' );
		}
		Sync::start();
		self::back( 'connected' );
	}

	/**
	 * Schedules a full sync.
	 */
	public static function sync(): void {
		self::allowed();
		check_admin_referer( 'hanzo_sync' );
		Sync::reconcile();
		self::back( 'synced' );
	}

	/**
	 * Disconnects, forgets the key and withdraws the opt-in.
	 */
	public static function disconnect(): void {
		self::allowed();
		check_admin_referer( 'hanzo_disconnect' );
		Sync::remove();
		foreach ( array( Settings::KEY, Settings::OPTIN, Settings::STATUS, Settings::SOURCE ) as $name ) {
			delete_option( $name );
		}
		foreach ( array( Settings::PIXEL, Settings::ASK, Settings::SCHEMA ) as $name ) {
			update_option( $name, 'no' );
		}
		self::back( 'disconnected' );
	}
}
