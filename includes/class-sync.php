<?php
/**
 * Sync: cursor walks of the store, pushed to Hanzo in signed batches.
 *
 * @package Hanzo
 */

namespace Hanzo;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks on product, customer and order changes only schedule work: they
 * enqueue one `hanzo_push` job in Action Scheduler. The job walks each kind
 * by its modified time from a stored cursor through the WooCommerce CRUD
 * classes, and posts pages of REST v3 JSON. Deletes and erasures are queued
 * as their own jobs carrying only an id. A nightly `hanzo_reconcile` resets
 * the cursors and walks everything, which is what guarantees convergence:
 * a change that WooCommerce saves without moving the modified time arrives
 * then.
 *
 * Customers are WordPress users, whose profile edits do not move
 * WooCommerce's own modified time, so the plugin stamps `hanzo_changed` user
 * meta on every customer change and walks that. A customer cursor at zero is
 * a full walk by user id.
 */
final class Sync {

	public const GROUP = 'hanzo';
	public const PAGE  = 50;
	public const KINDS = array( 'product', 'customer', 'order' );

	/** User meta holding the last customer change, Unix seconds. */
	public const CHANGED = 'hanzo_changed';

	/** Seconds one job may spend before handing over to the next. */
	private const BUDGET = 20;

	/** Seconds before a failed send is tried again. */
	private const BACKOFF = 900;

	/**
	 * Registers jobs and change hooks.
	 */
	public static function hooks(): void {
		add_action( 'hanzo_push', array( self::class, 'run' ) );
		add_action( 'hanzo_pull', array( self::class, 'pull' ) );
		add_action( 'hanzo_reconcile', array( self::class, 'reconcile' ) );
		add_action( 'hanzo_gone', array( self::class, 'gone' ), 10, 2 );
		add_action( 'hanzo_erase', array( self::class, 'erase' ) );

		$hints = array(
			'woocommerce_new_product',
			'woocommerce_update_product',
			'woocommerce_new_product_variation',
			'woocommerce_update_product_variation',
			'woocommerce_product_set_stock',
			'woocommerce_variation_set_stock',
			'woocommerce_new_order',
			'woocommerce_update_order',
			'woocommerce_order_refunded',
		);
		foreach ( $hints as $hook ) {
			add_action( $hook, array( self::class, 'hint' ) );
		}
		foreach ( array( 'user_register', 'profile_update', 'woocommerce_created_customer', 'woocommerce_update_customer' ) as $hook ) {
			add_action( $hook, array( self::class, 'touch' ) );
		}
		add_action( 'before_delete_post', array( self::class, 'unpost' ), 10, 2 );
		add_action( 'woocommerce_delete_order', array( self::class, 'unorder' ) );
		add_action( 'delete_user', array( self::class, 'unuser' ) );
	}

	/**
	 * Schedules one push. Many hints before it runs collapse into it.
	 */
	public static function hint(): void {
		if ( Apply::applying() ) {
			return;
		}
		if ( Settings::ready() && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'hanzo_push', array(), self::GROUP, true );
		}
	}

	/**
	 * Stamps a customer change, then hints.
	 *
	 * @param int $user User id.
	 */
	public static function touch( $user ): void {
		if ( Apply::applying() ) {
			return;
		}
		$user = (int) $user;
		if ( Settings::ready() && self::shopper( $user ) ) {
			update_user_meta( $user, self::CHANGED, time() );
			self::hint();
		}
	}

	/**
	 * Queues a product delete. A variation is part of its parent, which the
	 * next walk sends without it.
	 *
	 * @param int           $id   Post id.
	 * @param \WP_Post|null $post Post.
	 */
	public static function unpost( $id, $post = null ): void {
		$type = $post instanceof \WP_Post ? $post->post_type : get_post_type( (int) $id );
		if ( 'product' === $type ) {
			self::queue( 'product', (int) $id );
		} elseif ( 'product_variation' === $type ) {
			self::hint();
		}
	}

	/**
	 * Queues an order delete.
	 *
	 * @param int $id Order id.
	 */
	public static function unorder( $id ): void {
		self::queue( 'order', (int) $id );
	}

	/**
	 * Queues a customer delete.
	 *
	 * @param int $id User id.
	 */
	public static function unuser( $id ): void {
		if ( self::shopper( (int) $id ) ) {
			self::queue( 'customer', (int) $id );
		}
	}

	/**
	 * Whether a user holds the customer role.
	 *
	 * @param int $id User id.
	 */
	private static function shopper( int $id ): bool {
		$u = $id > 0 ? get_userdata( $id ) : false;
		return $u instanceof \WP_User && in_array( 'customer', (array) $u->roles, true );
	}

	/**
	 * Queues a delete for one id.
	 *
	 * @param string $kind Kind.
	 * @param int    $id   Id.
	 */
	private static function queue( string $kind, int $id ): void {
		if ( $id > 0 && Settings::ready() && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'hanzo_gone', array( $kind, $id ), self::GROUP );
		}
	}

	/**
	 * Starts the nightly reconcile and runs one now.
	 */
	public static function start(): void {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( false === as_next_scheduled_action( 'hanzo_reconcile', array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + wp_rand( HOUR_IN_SECONDS, DAY_IN_SECONDS ), DAY_IN_SECONDS, 'hanzo_reconcile', array(), self::GROUP );
		}
		self::reconcile();
	}

	/**
	 * Cancels every Hanzo job.
	 */
	public static function stop(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
	}

	/**
	 * Resets every cursor to the beginning and schedules a push.
	 */
	public static function reconcile(): void {
		if ( ! Settings::ready() ) {
			return;
		}
		update_option( Settings::CURSOR, self::origin(), false );
		self::hint();
	}

	/**
	 * Tells Hanzo the shop is leaving, then stops and forgets the connection.
	 * The API key stays so the merchant can reconnect.
	 */
	public static function remove(): void {
		if ( Settings::ready() ) {
			Client::send( 'shop.removed', '{}', wp_generate_uuid4() );
		}
		self::stop();
		delete_option( Settings::SECRET );
		delete_option( Settings::CURSOR );
	}

	/**
	 * The push job: walks each kind from its cursor within the time budget.
	 */
	public static function run(): void {
		if ( ! Settings::ready() || ! self::lock() ) {
			return;
		}
		try {
			$start  = time();
			$cursor = self::cursor();
			foreach ( self::KINDS as $kind ) {
				do {
					$page = self::read( $kind, $cursor[ $kind ] );
					if ( array() !== $page['rows'] ) {
						$body = (string) wp_json_encode( $page['rows'] );
						$res  = Client::send( $kind . '.updated', $body, self::delivery( $kind . '.updated', $body ) );
						if ( is_wp_error( $res ) ) {
							self::later( $res, 'hanzo_push', array() );
							return;
						}
					}
					$cursor[ $kind ] = $page['next'];
					update_option( Settings::CURSOR, $cursor, false );
					if ( time() - $start >= self::BUDGET ) {
						if ( function_exists( 'as_schedule_single_action' ) ) {
							as_schedule_single_action( time() + 5, 'hanzo_push', array(), self::GROUP );
						}
						return;
					}
				} while ( $page['full'] );
			}
			self::pull_batch();
		} finally {
			self::unlock();
		}
	}

	/**
	 * Pulls and applies pending bidirectional updates from Hanzo Commerce.
	 */
	public static function pull(): void {
		if ( ! Settings::ready() || ! self::lock() ) {
			return;
		}
		try {
			self::pull_batch();
		} finally {
			self::unlock();
		}
	}

	/**
	 * Pulls one batch of outbound jobs while holding the sync lock and acks them.
	 */
	private static function pull_batch(): void {
		$jobs = Client::pull( self::PAGE );
		if ( is_wp_error( $jobs ) || array() === $jobs ) {
			return;
		}
		$outcome = Apply::batch( $jobs );
		if ( ! empty( $outcome['applied'] ) ) {
			Client::ack( $outcome['applied'] );
		}
	}

	/**
	 * Sends one delete.
	 *
	 * @param string $kind Kind.
	 * @param int    $id   Id.
	 */
	public static function gone( $kind, $id ): void {
		$kind = (string) $kind;
		if ( ! in_array( $kind, self::KINDS, true ) || (int) $id <= 0 ) {
			return;
		}
		$body = (string) wp_json_encode( array( 'id' => (int) $id ) );
		$res  = Client::send( $kind . '.deleted', $body, self::delivery( $kind . '.deleted', $body ) );
		if ( is_wp_error( $res ) ) {
			self::later( $res, 'hanzo_gone', array( $kind, (int) $id ) );
		}
	}

	/**
	 * Sends one erase, keyed by the id the person was synced under.
	 *
	 * @param string $id Customer id, or guest:<order id>.
	 */
	public static function erase( $id ): void {
		$id = (string) $id;
		if ( ! preg_match( '/^(guest:)?[1-9][0-9]{0,19}$/', $id ) ) {
			return;
		}
		$body = (string) wp_json_encode( array( 'id' => $id ) );
		$res  = Client::send( 'customer.erased', $body, self::delivery( 'customer.erased', $body ) );
		if ( is_wp_error( $res ) ) {
			self::later( $res, 'hanzo_erase', array( $id ) );
		}
	}

	/**
	 * A delivery id: the SHA-256 of topic and body. A retry of the same body
	 * is the same delivery, which Hanzo drops as already seen; any change to
	 * the body is a new one.
	 *
	 * @param string $topic Topic.
	 * @param string $body  Body.
	 */
	public static function delivery( string $topic, string $body ): string {
		return hash( 'sha256', $topic . "\n" . $body );
	}

	/**
	 * The cursor after a page. It moves to the page's last timestamp and the
	 * rows at that timestamp are read again next time, which is harmless
	 * because upserts are idempotent. A page whose rows all sit at the
	 * cursor's own timestamp leaves the cursor where it is, so a row changed
	 * since is still found, unless the page is full, which advances the offset
	 * so the walk cannot stall.
	 *
	 * @param array{t:int,n:int,s:int} $cur   Cursor before.
	 * @param int[]                    $times Modified times of the rows read, in order.
	 * @param bool                     $full  Whether the page was full.
	 * @return array{t:int,n:int,s:int}
	 */
	public static function advance( array $cur, array $times, bool $full ): array {
		if ( array() === $times ) {
			return $cur;
		}
		$last = (int) end( $times );
		if ( $last <= $cur['t'] ) {
			if ( ! $full ) {
				return $cur;
			}
			return array(
				't' => $cur['t'],
				'n' => $cur['n'] + count( $times ),
				's' => $cur['s'],
			);
		}
		return array(
			't' => $last,
			'n' => 0,
			's' => $cur['s'],
		);
	}

	/**
	 * Cursors at the beginning.
	 *
	 * @return array<string,array{t:int,n:int,s:int}>
	 */
	public static function origin(): array {
		$out = array();
		foreach ( self::KINDS as $kind ) {
			$out[ $kind ] = array(
				't' => 0,
				'n' => 0,
				's' => 0,
			);
		}
		return $out;
	}

	/**
	 * The stored cursors.
	 *
	 * @return array<string,array{t:int,n:int,s:int}>
	 */
	private static function cursor(): array {
		$stored = get_option( Settings::CURSOR );
		$out    = self::origin();
		foreach ( self::KINDS as $kind ) {
			if ( is_array( $stored ) && isset( $stored[ $kind ] ) && is_array( $stored[ $kind ] ) ) {
				foreach ( array( 't', 'n', 's' ) as $f ) {
					$out[ $kind ][ $f ] = max( 0, (int) ( $stored[ $kind ][ $f ] ?? 0 ) );
				}
			}
		}
		return $out;
	}

	/**
	 * Reads one page of a kind.
	 *
	 * @param string                   $kind Kind.
	 * @param array{t:int,n:int,s:int} $cur  Cursor.
	 * @return array{rows:array,next:array{t:int,n:int,s:int},full:bool}
	 */
	private static function read( string $kind, array $cur ): array {
		switch ( $kind ) {
			case 'product':
				return self::products( $cur );
			case 'customer':
				return self::customers( $cur );
			default:
				return self::orders( $cur );
		}
	}

	/**
	 * A page of products. Variations are walked too, so a variation edit
	 * sends its parent with every variation embedded.
	 *
	 * @param array{t:int,n:int,s:int} $cur Cursor.
	 */
	private static function products( array $cur ): array {
		$args = array(
			'type'    => array_merge( array_keys( wc_get_product_types() ), array( 'variation' ) ),
			'status'  => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
			'orderby' => 'modified',
			'order'   => 'ASC',
			'limit'   => self::PAGE,
			'offset'  => $cur['n'],
			'return'  => 'objects',
		);
		if ( $cur['t'] > 0 ) {
			$args['date_modified'] = '>=' . $cur['t'];
		}
		$found    = wc_get_products( $args );
		$times    = array();
		$parents  = array();
		$currency = get_woocommerce_currency();
		$image    = static function ( int $id ): string {
			return (string) wp_get_attachment_image_url( $id, 'full' );
		};
		foreach ( $found as $p ) {
			$m       = $p->get_date_modified();
			$times[] = $m instanceof \DateTimeInterface ? $m->getTimestamp() : 0;
			$id      = $p->is_type( 'variation' ) ? (int) $p->get_parent_id() : (int) $p->get_id();
			if ( $id > 0 ) {
				$parents[ $id ] = true;
			}
		}
		$rows = array();
		foreach ( array_keys( $parents ) as $id ) {
			$p = wc_get_product( $id );
			if ( ! $p ) {
				continue;
			}
			$children = array();
			if ( $p->is_type( 'variable' ) ) {
				foreach ( $p->get_children() as $child ) {
					$v = wc_get_product( $child );
					if ( $v ) {
						$children[] = $v;
					}
				}
			}
			$rows[] = Shape::product( $p, $children, $currency, $image );
		}
		return array(
			'rows' => $rows,
			'next' => self::advance( $cur, $times, count( $found ) >= self::PAGE ),
			'full' => count( $found ) >= self::PAGE,
		);
	}

	/**
	 * A page of orders, refunds excluded (they travel inside their order).
	 *
	 * @param array{t:int,n:int,s:int} $cur Cursor.
	 */
	private static function orders( array $cur ): array {
		$args = array(
			'type'    => 'shop_order',
			'status'  => array_keys( wc_get_order_statuses() ),
			'orderby' => 'modified',
			'order'   => 'ASC',
			'limit'   => self::PAGE,
			'offset'  => $cur['n'],
		);
		if ( $cur['t'] > 0 ) {
			$args['date_modified'] = '>=' . $cur['t'];
		}
		$found = wc_get_orders( $args );
		$dp    = wc_get_price_decimals();
		$times = array();
		$rows  = array();
		foreach ( $found as $o ) {
			$m       = $o->get_date_modified();
			$times[] = $m instanceof \DateTimeInterface ? $m->getTimestamp() : 0;
			$rows[]  = Shape::order( $o, $dp );
		}
		return array(
			'rows' => $rows,
			'next' => self::advance( $cur, $times, count( $found ) >= self::PAGE ),
			'full' => count( $found ) >= self::PAGE,
		);
	}

	/**
	 * A page of customers: by user id while the cursor is at zero, then by
	 * the plugin's change stamp from the time the full walk began.
	 *
	 * @param array{t:int,n:int,s:int} $cur Cursor.
	 */
	private static function customers( array $cur ): array {
		$args = array(
			'role__in'    => array( 'customer' ),
			'number'      => self::PAGE,
			'offset'      => $cur['n'],
			'fields'      => 'ID',
			'count_total' => false,
		);
		$full = 0 === $cur['t'];
		if ( $full ) {
			if ( 0 === $cur['n'] ) {
				$cur['s'] = time();
			}
			$args['orderby'] = 'ID';
			$args['order']   = 'ASC';
		} else {
			$args['meta_key']     = self::CHANGED; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the change stamp is the cursor.
			$args['meta_value']   = $cur['t']; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- the change stamp is the cursor.
			$args['meta_compare'] = '>=';
			$args['meta_type']    = 'NUMERIC';
			$args['orderby']      = 'meta_value_num';
			$args['order']        = 'ASC';
		}
		$ids   = ( new \WP_User_Query( $args ) )->get_results();
		$rows  = array();
		$times = array();
		foreach ( $ids as $id ) {
			$changed = (int) get_user_meta( (int) $id, self::CHANGED, true );
			$times[] = $changed;
			try {
				$rows[] = Shape::customer( new \WC_Customer( (int) $id ), $changed );
			} catch ( \Exception $e ) {
				continue;
			}
		}
		$more = count( $ids ) >= self::PAGE;
		if ( $full ) {
			$next = $more
				? array(
					't' => 0,
					'n' => $cur['n'] + count( $ids ),
					's' => $cur['s'],
				)
				: array(
					't' => max( 1, $cur['s'] ),
					'n' => 0,
					's' => 0,
				);
		} else {
			$next = self::advance( $cur, $times, $more );
		}
		return array(
			'rows' => $rows,
			'next' => $next,
			'full' => $more,
		);
	}

	/**
	 * Schedules a retry for an error that allows one.
	 *
	 * @param \WP_Error $err  Error.
	 * @param string    $hook Job.
	 * @param array     $args Job arguments.
	 */
	private static function later( \WP_Error $err, string $hook, array $args ): void {
		$data = $err->get_error_data();
		if ( is_array( $data ) && ! empty( $data['retry'] ) && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + self::BACKOFF, $hook, $args, self::GROUP );
		}
	}

	/**
	 * Takes the push lock with an atomic insert. A lock older than five
	 * minutes belonged to a job that died and is taken over.
	 */
	private static function lock(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE is the atomic test-and-set; the options API has none.
		$took = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", Settings::LOCK, (string) time() ) );
		if ( 1 === $took ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the lock row written above.
		$held = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Settings::LOCK ) );
		if ( $held > time() - 300 ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-set on the stale value.
		return 1 === $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) time(), Settings::LOCK, (string) $held ) );
	}

	/**
	 * Releases the push lock.
	 */
	private static function unlock(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock row is written outside the options cache.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", Settings::LOCK ) );
	}
}
