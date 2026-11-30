<?php
/**
 * Webhook Handler for eBay Notifications
 *
 * @package TCGiant_Sync
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * TCGiant_Sync_Webhooks class
 */
class TCGiant_Sync_Webhooks {

	/**
	 * Maximum age of a signed notification, in seconds.
	 *
	 * Without this, a captured request stays replayable forever.
	 */
	const MAX_SIGNATURE_AGE = 300;

	/**
	 * The order meta the order import writes: eBay's BuyerUserID for the
	 * order, which is the buyer's eBay username (TCGiant_Sync_Orders::
	 * create_wc_order()). A deletion notice's username is matched against it,
	 * and its userId too (3.48.0).
	 */
	const BUYER_META = '_ebay_buyer_user_id';

	/**
	 * An older key, still checked against a notice's userId as before 3.48.0.
	 * Nothing in the plugin writes it.
	 */
	const LEGACY_META = '_ebay_user_id';

	/**
	 * Whether this shop holds any order with an eBay buyer's name on it:
	 * array( 'has' => 0 or 1, 'at' => when it was asked ). A transient with no
	 * expiry, so WordPress autoloads it and reading it costs no query; the
	 * answer "has" is used for BUYERS_STAMP_SECONDS and "none" for
	 * NONE_STAMP_SECONDS, then asked again. A database error stores nothing.
	 * An imported order clears a "none" (buyer_saved()) (3.48.0).
	 */
	const BUYERS_STAMP = 'tcgiant_sync_mad_buyers';

	/** How long "has" is used: a day. */
	const BUYERS_STAMP_SECONDS = 86400;

	/**
	 * How long "none" is used: an hour (fix round 1). An order that arrives
	 * other than by the import - a restore, a migration - is missed for an
	 * hour at most; 24 queries a day on a shop without buyer data.
	 */
	const NONE_STAMP_SECONDS = 3600;

	/**
	 * A user whose notice was handled here: a hash of the notice's username
	 * and userId, never the names themselves. Another notice for the same
	 * user within DEDUPE_SECONDS is skipped (3.48.0).
	 */
	const DEDUPE_PREFIX = 'tcgiant_sync_mad_done_';

	/** The last few minutes, for the skip above. */
	const DEDUPE_SECONDS = 300;

	/** The "no per-site relay key" warning: written at most once an hour (3.48.0). */
	const UNCONFIGURED_SAID = 'tcgiant_sync_mad_unconfigured';

	/**
	 * eBay's test user: the userId of the notice the developer portal's "Send
	 * Test Notification" sends. eBay's page shows it masked, "********SJC";
	 * this is the whole of it. A notice for it is answered and logged, never
	 * looked up: its username, test_user, is a name a real buyer can have
	 * (fix round 1).
	 */
	const TEST_USER_ID = 'ma8vp1jySJC';

	/** A removal of many orders says how far it has got every this many (fix round 1). */
	const PROGRESS_EVERY = 25;

	/**
	 * Action Scheduler's one-off resume of a removal that stopped part-way
	 * (fix round 2): scheduled before the first order is checked, a few
	 * minutes ahead, with the removal's key (the user's mark's hash); taken
	 * off when the removal finishes. Run, it finishes the orders left
	 * (resume()), however the request died - a PHP fatal shown by
	 * WordPress's own error page, memory, or a host killing the process.
	 */
	const RESUME_HOOK = 'tcgiant_sync_mad_resume';

	/** Its Action Scheduler group: the orders'. */
	const RESUME_GROUP = 'tcgiant_sync_orders';

	/**
	 * What a removal still has to do, until it is done: an option per
	 * removal, its name this and the removal's key - array( 'phase' =>
	 * 'check' or 'erase', 'ids' => the order IDs left, 'tries' => resumes
	 * run ). Order IDs only, never the buyer's details. Not autoloaded.
	 */
	const RESUME_PREFIX = 'tcgiant_sync_mad_left_';

	/**
	 * The resume runs this many seconds after its removal began: past the
	 * 300 s the removal's request is given, so the two do not run together.
	 */
	const RESUME_SECONDS = 600;

	/** A removal is resumed at most this many times, then the orders left are named for the shop. */
	const RESUME_TRIES = 3;

	/**
	 * Instance.
	 *
	 * @var self|null
	 */
	private static $_instance = null;

	/**
	 * A removal under way, so that a request that stops part-way says what
	 * it was doing (stopped_midway()): the user's mark, the removal's key,
	 * its phase ('check', 'erase' or 'resume'), the orders, those done and
	 * the one in hand. Null when none is.
	 *
	 * @var array|null
	 */
	private static $progress = null;

	/**
	 * Main instance.
	 *
	 * @return self
	 */
	public static function instance() {
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}
		return self::$_instance;
	}

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( self::RESUME_HOOK, array( __CLASS__, 'resume' ) );
	}

	/**
	 * Register REST API routes.
	 */
	public function register_routes() {
		register_rest_route( 'tcgiant-sync/v1', '/ebay-deletion', array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_notification' ),
				'permission_callback' => array( $this, 'check_permission' ),
			),
		) );
	}

	/**
	 * Check permissions.
	 *
	 * Payload signature is verified inside the handler.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool
	 */
	public function check_permission( $request ) {
		return true;
	}

	/**
	 * Get the signing key for this installation.
	 *
	 * Returns the per-site relay_secret assigned during OAuth connection.
	 *
	 * There is deliberately no fallback. A previous version fell back to a
	 * constant compiled into the plugin, which meant anyone holding a copy of
	 * the source could forge a valid signature against any site that had not
	 * yet been issued a per-site key — and this endpoint destroys order PII.
	 *
	 * @return string|false The HMAC signing key, or false if none is set.
	 */
	private function get_signing_key() {
		$settings = get_option( 'tcgiant_sync_ebay_settings', array() );
		if ( ! empty( $settings['relay_secret'] ) ) {
			return $settings['relay_secret'];
		}
		return false;
	}

	/**
	 * Handle actual Deletion Notification (POST) from Relay.
	 *
	 * eBay's Marketplace Account Deletion notice names the user three ways
	 * (notification.data): username, "the publicly known eBay user ID";
	 * userId, "the immutable identifier of the eBay user"; and eiasToken. The
	 * order import keeps only eBay's BuyerUserID, the username, so that is what
	 * a notice can be matched by: its username, and its userId as before
	 * 3.48.0 (where eBay gives a developer the userId in place of a U.S.
	 * user's username, it does so in both fields). The match is exact, as the
	 * import keeps the name and the follow-through compares it.
	 *
	 * Every notice is checked (3.48.0: no longer a 30-second skip for the whole
	 * site, which dropped notices that came in a bunch). It costs no query on
	 * a shop that holds no eBay buyer's name (that answer kept an hour), and
	 * one - LIMIT 1, ids only - when no order is the user's. eBay's portal
	 * test is answered and logged, never looked up. A matched order keeps its
	 * items, totals, status and eBay order ID; its personal data goes, by
	 * WooCommerce's own eraser, with the buyer's eBay name (last) and every
	 * note on it, one order at a time; lines kept whatever the Log Detail
	 * name the orders before the first and count them after, never the buyer;
	 * a removal cut off part-way is finished by a resume (resume()).
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	public function handle_notification( $request ) {
		$signature = $request->get_header( 'x-tcgiant-signature' );
		$timestamp = $request->get_header( 'x-tcgiant-timestamp' );
		$body      = $request->get_body();

		// No per-site key means this site cannot authenticate anything. Reject
		// rather than falling back to a shared secret. Said at most once an
		// hour: anyone can post here, and a line for each kept pushing the
		// sync's own lines out of the log (3.48.0).
		$relay_secret = $this->get_signing_key();
		if ( false === $relay_secret ) {
			if ( ! get_transient( self::UNCONFIGURED_SAID ) ) {
				set_transient( self::UNCONFIGURED_SAID, 1, HOUR_IN_SECONDS );
				TCGiant_Sync_Logger::warning(
					'eBay Deletion: Rejected notification — no per-site relay key is configured. Reconnect the eBay account. (Said at most once an hour.)'
				);
			}
			return new WP_Error( 'not_configured', __( 'Endpoint is not configured.', 'tcgiant-sync' ), array( 'status' => 401 ) );
		}

		// Reject stale requests so a captured payload cannot be replayed later.
		if ( empty( $timestamp ) || abs( time() - (int) $timestamp ) > self::MAX_SIGNATURE_AGE ) {
			return new WP_Error( 'expired', __( 'Request timestamp is missing or expired.', 'tcgiant-sync' ), array( 'status' => 401 ) );
		}

		$expected_signature = hash_hmac( 'sha256', $body . $timestamp, $relay_secret );

		if ( ! hash_equals( $expected_signature, (string) $signature ) ) {
			return new WP_Error( 'unauthorized', __( 'Invalid signature.', 'tcgiant-sync' ), array( 'status' => 401 ) );
		}

		$params   = $request->get_json_params();
		$data     = $params['notification']['data'] ?? null;
		$data     = is_array( $data ) ? $data : array();
		$username = self::identifier( $data['username'] ?? $params['username'] ?? '' );
		$user_id  = self::identifier( $data['userId'] ?? $params['userId'] ?? '' );

		if ( '' === $username && '' === $user_id ) {
			// Empty payload / test ping - acknowledge instantly, no logging, no DB.
			return new WP_REST_Response( array( 'status' => 'acknowledged' ), 200 );
		}

		// eBay's portal test: answered, never looked up, and said - the line
		// shows eBay's payload reached the shop whole (fix round 1), whatever
		// the Log Detail (fix round 2).
		if ( self::TEST_USER_ID === $user_id ) {
			self::record( sprintf(
				'eBay Deletion: eBay\'s test deletion notice reached this shop (username %s, user ID %s); nothing was removed.',
				'' !== $username ? substr( $username, 0, 64 ) : '(none)',
				$user_id
			) );
			return new WP_REST_Response( array( 'status' => 'acknowledged' ), 200 );
		}

		// A shop that holds no eBay buyer's name: nothing to look for.
		if ( ! self::holds_buyers() ) {
			return new WP_REST_Response( array( 'status' => 'no_match' ), 200 );
		}

		// One query before any order is loaded: is any order this user's?
		$values = array_values( array_unique( array_filter( array( $username, $user_id ), function ( $value ) {
			return '' !== $value;
		} ) ) );
		$keys   = '' !== $user_id ? array( self::BUYER_META, self::LEGACY_META ) : array( self::BUYER_META );
		$found  = self::find_orders( $keys, $values, 1 );

		// A lookup the database refused is a notice not checked: said, and
		// answered 500, so the relay counts it as refused (fix round 2).
		if ( null === $found ) {
			return self::lookup_failed();
		}
		if ( empty( $found ) ) {
			return new WP_REST_Response( array( 'status' => 'no_match' ), 200 );
		}

		// The same user's notice handled in the last few minutes - a copy of it
		// arriving while the first is still being handled, say: skipped.
		$hash     = md5( $username . '|' . $user_id );
		$done_key = self::DEDUPE_PREFIX . $hash;
		if ( get_transient( $done_key ) ) {
			return new WP_REST_Response( array( 'status' => 'duplicate' ), 200 );
		}

		if ( ! self::eraser_ready() ) {
			self::record( 'eBay Deletion: an eBay buyer closed their eBay account, but WooCommerce\'s eraser (WC_Privacy_Erasers) is not available, so nothing was removed. Update WooCommerce.', 'error' );
			return new WP_Error( 'eraser_missing', __( 'WooCommerce\'s eraser is not available.', 'tcgiant-sync' ), array( 'status' => 500 ) );
		}

		// The mark, then the time: everything after this can take long - the
		// check of every candidate among it (fix round 2).
		set_transient( $done_key, 1, self::DEDUPE_SECONDS );
		TCGiant_Sync_Runtime::raise_time_limit( 300 );

		// The candidates' IDs, then each order loaded on its own, so memory
		// stays flat however many there are (fix round 1). The database
		// compares names without regard to case, spacing or accents; the match
		// is exact.
		$ids = self::find_orders( $keys, $values, -1 );
		if ( null === $ids ) {
			delete_transient( $done_key );
			return self::lookup_failed();
		}
		if ( empty( $ids ) ) {
			return new WP_REST_Response( array( 'status' => 'no_match' ), 200 );
		}

		// Kept, and a resume scheduled, before the first is checked: if the
		// request dies now, the resume names these orders for the shop.
		self::keep_left( $hash, 'check', $ids, 0 );
		self::$progress = array( 'key' => $done_key, 'hash' => $hash, 'phase' => 'check', 'ids' => $ids, 'done' => array(), 'current' => 0 );
		register_shutdown_function( array( __CLASS__, 'stopped_midway' ) );

		$matched = array();
		$aside   = array();
		foreach ( $ids as $id ) {
			self::$progress['current'] = $id;
			$order                     = wc_get_order( $id );
			if ( ! $order ) {
				continue;
			}
			if ( self::holds_user( $order, $username, $user_id ) ) {
				$matched[] = $id;
			} else {
				$aside[] = $id;
			}
		}

		// A name the database found that is not the notice's, exactly: said,
		// by order ID only, so a notice that differs in case is not missed in
		// silence (fix round 1, L3).
		if ( $aside ) {
			self::record( sprintf(
				'eBay Deletion: an eBay account deletion notice names a buyer whose name differs only in case, spacing or accents from the buyer\'s name on WC Order #%s; nothing was removed from %s. Check whether it is the same buyer.',
				implode( ', #', $aside ),
				1 === count( $aside ) ? 'it' : 'them'
			) );
		}

		if ( empty( $matched ) ) {
			self::$progress = null;
			self::forget_left( $hash );
			return new WP_REST_Response( array( 'status' => 'no_match' ), 200 );
		}

		// Every order named before the first is touched, kept as the orders
		// left - IDs only - for the resume, whatever the Log Detail (fix
		// rounds 1 and 2).
		$total = count( $matched );
		self::record( sprintf(
			'eBay Deletion: an eBay buyer closed their eBay account: removing their personal data from %d order(s), WC Order #%s.',
			$total,
			implode( ', #', $matched )
		) );
		self::keep_left( $hash, 'erase', $matched, 0 );
		self::$progress = array( 'key' => $done_key, 'hash' => $hash, 'phase' => 'erase', 'ids' => $matched, 'done' => array(), 'current' => 0 );

		list( $done, $failed ) = self::erase_orders( $hash, $matched );
		self::$progress        = null;

		// The count, and the orders, never the buyer.
		$line = sprintf(
			'eBay Deletion: an eBay buyer closed their eBay account, so their personal data was removed from %d of %d order(s)%s. The items, totals, status and eBay order IDs are kept.',
			count( $done ),
			$total,
			$done ? ', WC Order #' . implode( ', #', $done ) : ''
		);
		if ( $failed ) {
			// Not marked as handled: a copy of the notice may try again; the
			// resume tries the orders left once more in a few minutes.
			delete_transient( $done_key );
			self::record( $line . ' It could not be removed from WC Order ' . implode( ', ', $failed ) . ' now: it is tried again in a few minutes, and named here again if it still cannot be.', 'error' );
			return new WP_Error( 'scrub_failed', __( 'Personal data could not be removed from every order.', 'tcgiant-sync' ), array( 'status' => 500 ) );
		}
		self::forget_left( $hash );
		self::record( $line );

		return new WP_REST_Response( array( 'status' => 'success' ), 200 );
	}

	/**
	 * Action Scheduler: finish a removal that stopped part-way (fix round 2).
	 * Its orders left, by ID: each still holding the buyer's eBay name is
	 * erased as the notice would have; one without it is done already. A
	 * removal that stopped while it checked its candidates cannot be told
	 * from their IDs alone (the names are never kept): they are named for
	 * the shop. Not held back by the user's mark.
	 *
	 * @param string $hash The removal's key.
	 * @return void
	 */
	public static function resume( $hash ) {
		$hash = is_string( $hash ) && preg_match( '/^[0-9a-f]{32}$/', $hash ) ? $hash : '';
		$left = '' !== $hash ? get_option( self::RESUME_PREFIX . $hash ) : false;
		if ( ! is_array( $left ) || empty( $left['ids'] ) ) {
			if ( '' !== $hash ) {
				delete_option( self::RESUME_PREFIX . $hash );
			}
			return;
		}
		$ids   = array_values( array_map( 'absint', (array) $left['ids'] ) );
		$tries = (int) ( $left['tries'] ?? 0 ) + 1;

		if ( 'check' === ( $left['phase'] ?? '' ) ) {
			self::forget_left( $hash );
			self::record( sprintf(
				'eBay Deletion: an earlier removal stopped while it checked WC Order #%s against an eBay account deletion notice; which of them were the closed account\'s cannot be told from their IDs (the names are never kept), so nothing was removed from them. Check them by hand.',
				implode( ', #', $ids )
			), 'error' );
			return;
		}
		if ( $tries > self::RESUME_TRIES || ! self::eraser_ready() ) {
			self::forget_left( $hash );
			self::record( sprintf(
				'eBay Deletion: an earlier removal could not be finished: the personal data of WC Order #%s is still there. Remove it by hand (the order\'s billing and shipping details and notes).',
				implode( ', #', $ids )
			), 'error' );
			return;
		}

		// The next resume scheduled first, in case this one dies too; taken
		// off when this one finishes.
		TCGiant_Sync_Runtime::raise_time_limit( 300 );
		self::keep_left( $hash, 'erase', $ids, $tries, true );
		self::record( sprintf(
			'eBay Deletion: finishing an earlier removal that stopped part-way: %d order(s) left, WC Order #%s.',
			count( $ids ),
			implode( ', #', $ids )
		) );
		self::$progress = array( 'key' => '', 'hash' => $hash, 'phase' => 'resume', 'ids' => $ids, 'done' => array(), 'current' => 0 );
		register_shutdown_function( array( __CLASS__, 'stopped_midway' ) );

		list( $done, $failed, $already ) = self::erase_orders( $hash, $ids );
		self::$progress                  = null;

		$line = sprintf(
			'eBay Deletion: the earlier removal is finished: personal data removed from %d of %d order(s)%s%s.',
			count( $done ),
			count( $ids ),
			$done ? ', WC Order #' . implode( ', #', $done ) : '',
			$already ? '; WC Order #' . implode( ', #', $already ) . ' had been done already' : ''
		);
		if ( $failed ) {
			self::record( $line . ' It could not be removed from WC Order ' . implode( ', ', $failed ) . ' now: it is tried again in a few minutes.', 'error' );
			return;
		}
		self::forget_left( $hash );
		self::record( $line );
	}

	/**
	 * Erase these orders, one at a time, each taken off the orders left as
	 * it is done. One that no longer holds the buyer's eBay name is done
	 * already (the name goes last). Every PROGRESS_EVERY, how far it got.
	 *
	 * @param string $hash The removal's key.
	 * @param int[]  $ids  The orders.
	 * @return array array( done IDs, failed "#ID (class)" words, IDs done already ).
	 */
	private static function erase_orders( $hash, array $ids ) {
		$total   = count( $ids );
		$done    = array();
		$failed  = array();
		$already = array();
		foreach ( $ids as $id ) {
			self::$progress['current'] = $id;
			try {
				$order = wc_get_order( $id );
				if ( ! $order ) {
					throw new RuntimeException( 'gone' );
				}
				if ( self::still_named( $order ) ) {
					self::remove_personal_data( $order );
					$done[] = $id;
				} else {
					$already[] = $id;
				}
				self::$progress['done'][] = $id;
				self::drop_left( $hash, $id );
			} catch ( \Throwable $e ) {
				$failed[] = sprintf( '#%d (%s)', $id, get_class( $e ) );
			}
			self::$progress['current'] = 0;
			$handled                   = count( $done ) + count( $failed ) + count( $already );
			if ( 0 === $handled % self::PROGRESS_EVERY && $handled < $total ) {
				self::record( sprintf( 'eBay Deletion: %d of %d orders handled so far.', $handled, $total ) );
			}
		}
		return array( $done, $failed, $already );
	}

	/**
	 * Does this order still hold the buyer's eBay name (or the older key)?
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private static function still_named( $order ) {
		return '' !== (string) $order->get_meta( self::BUYER_META ) || '' !== (string) $order->get_meta( self::LEGACY_META );
	}

	/**
	 * Keep the orders a removal has left, IDs only, and schedule its resume
	 * (Action Scheduler, RESUME_SECONDS ahead): once, unless one is waiting
	 * - or, from a resume running, always: Action Scheduler counts the one
	 * running as waiting.
	 *
	 * @param string $hash   The removal's key.
	 * @param string $phase  'check' or 'erase'.
	 * @param int[]  $ids    The orders left.
	 * @param int    $tries  Resumes run so far.
	 * @param bool   $always Schedule even if one is waiting.
	 * @return void
	 */
	private static function keep_left( $hash, $phase, array $ids, $tries, $always = false ) {
		update_option( self::RESUME_PREFIX . $hash, array( 'phase' => $phase, 'ids' => array_values( $ids ), 'tries' => (int) $tries ), false );
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_next_scheduled_action' ) ) {
			return;
		}
		if ( $always || false === as_next_scheduled_action( self::RESUME_HOOK, array( $hash ), self::RESUME_GROUP ) ) {
			as_schedule_single_action( time() + self::RESUME_SECONDS, self::RESUME_HOOK, array( $hash ), self::RESUME_GROUP );
		}
	}

	/**
	 * One order done: off the orders left.
	 *
	 * @param string $hash The removal's key.
	 * @param int    $id   The order.
	 * @return void
	 */
	private static function drop_left( $hash, $id ) {
		$left = get_option( self::RESUME_PREFIX . $hash );
		if ( is_array( $left ) && ! empty( $left['ids'] ) ) {
			$left['ids'] = array_values( array_diff( (array) $left['ids'], array( $id ) ) );
			update_option( self::RESUME_PREFIX . $hash, $left, false );
		}
	}

	/**
	 * A removal finished: its orders left and its resume go.
	 *
	 * @param string $hash The removal's key.
	 * @return void
	 */
	private static function forget_left( $hash ) {
		delete_option( self::RESUME_PREFIX . $hash );
		if ( function_exists( 'as_unschedule_action' ) ) {
			as_unschedule_action( self::RESUME_HOOK, array( $hash ), self::RESUME_GROUP );
		}
	}

	/**
	 * WooCommerce's order query, its database error read: the order IDs, or
	 * null when the database answered with an error. WooCommerce's query
	 * answers a failed SELECT with no rows; $wpdb's last error, cleared
	 * first, says which it was (fix round 2).
	 *
	 * @param string[] $keys   Meta keys.
	 * @param string[] $values Values.
	 * @param int      $limit  1, or -1 for all.
	 * @return int[]|null
	 */
	private static function find_orders( array $keys, array $values, $limit ) {
		global $wpdb;

		if ( is_object( $wpdb ) ) {
			$wpdb->last_error = '';
		}
		$found = wc_get_orders( self::order_query( $keys, $values, $limit, 'ids' ) );
		if ( is_wp_error( $found ) || ( is_object( $wpdb ) && '' !== (string) $wpdb->last_error ) ) {
			return null;
		}
		return array_values( array_map( 'absint', is_array( $found ) ? $found : array() ) );
	}

	/**
	 * The lookup failed: one line, and 500.
	 *
	 * @return WP_Error
	 */
	private static function lookup_failed() {
		self::record( 'eBay Deletion: an eBay account deletion notice could not be checked: the database answered the lookup with an error, so nothing was removed. The relay counts the notice as refused.', 'error' );
		return new WP_Error( 'lookup_failed', __( 'The orders could not be looked up.', 'tcgiant-sync' ), array( 'status' => 500 ) );
	}

	/**
	 * A line of the removal's record: written to the log file at once,
	 * whatever the Log Detail, and to WooCommerce's log (fix round 2). Order
	 * IDs only, never a buyer's details.
	 *
	 * @param string $line  The line.
	 * @param string $level 'warning' or 'error'.
	 * @return void
	 */
	private static function record( $line, $level = 'warning' ) {
		TCGiant_Sync_Logger::write_now( $line, $level );
		if ( function_exists( 'wc_get_logger' ) ) {
			$context = array( 'source' => 'tcgiant-sync' );
			if ( 'error' === $level ) {
				wc_get_logger()->error( $line, $context );
			} else {
				wc_get_logger()->warning( $line, $context );
			}
		}
	}

	/**
	 * Shutdown: a removal still under way did not finish - PHP stopped the
	 * request. Says what it was doing, straight to the log file, and takes
	 * the user's mark off so a copy of the notice can redo it (fix rounds 1
	 * and 2). Where WordPress's own fatal-error page ends the request first,
	 * this does not run; the resume, scheduled before the first order was
	 * checked, still finishes it.
	 *
	 * @return void
	 */
	public static function stopped_midway() {
		$progress = self::$progress;
		if ( null === $progress ) {
			return;
		}
		self::$progress = null;

		$current = (int) $progress['current'];
		if ( 'check' === $progress['phase'] ) {
			$line = sprintf(
				'eBay Deletion: the request stopped while it checked WC Order #%s against an eBay account deletion notice; nothing was removed. The resume in a few minutes names them.',
				implode( ', #', $progress['ids'] )
			);
		} else {
			$left = array_values( array_diff( $progress['ids'], $progress['done'], array( $current ) ) );
			$line = sprintf(
				'eBay Deletion: the request stopped part-way, after %d of %d order(s)%s.%s%s A resume finishes the rest in a few minutes.',
				count( $progress['done'] ),
				count( $progress['ids'] ),
				$progress['done'] ? ' (WC Order #' . implode( ', #', $progress['done'] ) . ')' : '',
				$current ? sprintf( ' WC Order #%d was being erased: its details and notes may be partly gone; it still holds the buyer\'s eBay name.', $current ) : '',
				$left ? ' Not started: WC Order #' . implode( ', #', $left ) . '.' : ''
			);
		}
		TCGiant_Sync_Logger::write_now( $line, 'error' );
		if ( '' !== $progress['key'] ) {
			delete_transient( $progress['key'] );
		}
	}

	/**
	 * A notice's name for the user, as given: a string, or a number as one,
	 * without outer spaces (eBay's names have none). Anything else, none.
	 *
	 * @param mixed $value The field.
	 * @return string
	 */
	private static function identifier( $value ) {
		if ( is_string( $value ) ) {
			return trim( $value );
		}
		return is_int( $value ) ? (string) $value : '';
	}

	/**
	 * Does this shop hold any order with an eBay buyer's name on it?
	 *
	 * Asked by one query (LIMIT 1, ids only), its answer kept (BUYERS_STAMP):
	 * "has" a day, "none" an hour; meanwhile, no query. An order imported
	 * meanwhile clears a "none". A database error is not a "none": nothing is
	 * kept, and the user's own query is made (fix round 1) - WooCommerce's
	 * query answers a failed SELECT with no rows, so $wpdb's last error is
	 * read (the ids query is one SQL statement on both stores), cleared first
	 * so an earlier query's error is not taken for this one's (fix round 2).
	 *
	 * @return bool
	 */
	private static function holds_buyers() {
		global $wpdb;

		$stamp = get_transient( self::BUYERS_STAMP );
		if ( is_array( $stamp ) && isset( $stamp['at'] ) ) {
			$age = time() - (int) $stamp['at'];
			$for = empty( $stamp['has'] ) ? self::NONE_STAMP_SECONDS : self::BUYERS_STAMP_SECONDS;
			if ( $age >= 0 && $age < $for ) {
				return ! empty( $stamp['has'] );
			}
		}

		if ( is_object( $wpdb ) ) {
			$wpdb->last_error = '';
		}
		$any = wc_get_orders( self::order_query( array( self::BUYER_META, self::LEGACY_META ), null, 1, 'ids' ) );
		if ( is_wp_error( $any ) || ( is_object( $wpdb ) && '' !== (string) $wpdb->last_error ) ) {
			return true;
		}
		$has = ! empty( $any );
		set_transient( self::BUYERS_STAMP, array( 'has' => $has ? 1 : 0, 'at' => time() ) );

		return $has;
	}

	/**
	 * An order holding an eBay buyer's name was saved (the order import):
	 * a "none" kept for the deletion notices no longer holds.
	 *
	 * @return void
	 */
	public static function buyer_saved() {
		$stamp = get_transient( self::BUYERS_STAMP );
		if ( is_array( $stamp ) && empty( $stamp['has'] ) ) {
			delete_transient( self::BUYERS_STAMP );
		}
	}

	/**
	 * WooCommerce's own order query, the same on HPOS and the posts table:
	 * orders (deleted ones too) with one of these meta keys, and one of these
	 * values when given. The top-level meta query vars, which the posts
	 * table's store hands to WP_Query and HPOS's query takes as one clause.
	 *
	 * @param string[]      $keys   Meta keys.
	 * @param string[]|null $values Values, or null for any.
	 * @param int           $limit  1, or -1 for all.
	 * @param string        $return 'ids' or 'objects'.
	 * @return array
	 */
	private static function order_query( array $keys, $values, $limit, $return ) {
		$args = array(
			'type'             => 'shop_order',
			'status'           => array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) ),
			'limit'            => $limit,
			'return'           => $return,
			'no_found_rows'    => true,
			// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_key'         => $keys,
			'meta_compare_key' => 'IN',
		);
		if ( null !== $values ) {
			$args['meta_value']   = $values;
			$args['meta_compare'] = 'IN';
		}
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		return $args;
	}

	/**
	 * Is this order the notice's user's? Its buyer's name is the notice's
	 * username or userId, or its older key the userId - exactly.
	 *
	 * @param WC_Order $order    The order.
	 * @param string   $username The notice's username.
	 * @param string   $user_id  The notice's userId.
	 * @return bool
	 */
	private static function holds_user( $order, $username, $user_id ) {
		$buyer  = (string) $order->get_meta( self::BUYER_META );
		$legacy = (string) $order->get_meta( self::LEGACY_META );

		return ( '' !== $buyer && ( $buyer === $username || $buyer === $user_id ) )
			|| ( '' !== $legacy && $legacy === $user_id );
	}

	/**
	 * WooCommerce's eraser, loaded as WooCommerce loads it (at init, on every
	 * request) if it is not yet.
	 *
	 * @return bool
	 */
	private static function eraser_ready() {
		if ( ! class_exists( 'WC_Privacy_Erasers' ) && defined( 'WC_ABSPATH' ) && is_readable( WC_ABSPATH . 'includes/class-wc-privacy-erasers.php' ) ) {
			include_once WC_ABSPATH . 'includes/class-wc-privacy-erasers.php';
		}
		return is_callable( array( 'WC_Privacy_Erasers', 'remove_order_personal_data' ) );
	}

	/**
	 * Remove an order's personal data, keeping its books.
	 *
	 * The customer's note, then WooCommerce's eraser, as WooCommerce's own
	 * "Remove personal data" does it: the billing and shipping names,
	 * companies, addresses, states, countries, phones and email, the IP
	 * address and user agent, the link to a customer account and the
	 * transaction ID, anonymised; the order saved; every note deleted (one
	 * names the buyer: the feedback note); "Personal data removed." noted;
	 * WooCommerce's hooks fired, for its own data and other plugins'. Then
	 * TCGiant Sync's note, and last, in a save of its own, the buyer's eBay
	 * name (and the older key): until that save the order can still be found
	 * by the name, so a request that dies part-way leaves it for the resume
	 * or a later notice to finish, never half-erased and lost (fix round 2).
	 * The items, totals, status and eBay order ID stay.
	 *
	 * @param WC_Order $order The order.
	 * @return void
	 */
	private static function remove_personal_data( $order ) {
		$order->set_customer_note( '' );

		WC_Privacy_Erasers::remove_order_personal_data( $order );

		$order->add_order_note( __( 'TCGiant Sync removed the buyer\'s personal data: eBay said the buyer closed their eBay account (eBay Marketplace Account Deletion). The items, totals, status and eBay order ID are kept.', 'tcgiant-sync' ) );

		$order->delete_meta_data( self::BUYER_META );
		$order->delete_meta_data( self::LEGACY_META );
		$order->save();
	}
}
