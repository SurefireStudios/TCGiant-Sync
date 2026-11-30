<?php
/**
 * Harness: an eBay account deletion notice really removes the buyer's data (3.48.0).
 *
 * The relay passes every eBay Marketplace Account Deletion notice on to each
 * connected shop. Until 3.48.0 the shop's handler looked the user up by the
 * notice's userId alone, while the order import keeps eBay's BuyerUserID - the
 * buyer's username - in _ebay_buyer_user_id; it dropped any notice within 30
 * seconds of the last one, site-wide, and eBay's notices come in bunches; and
 * what it did remove left the company, state, country, shipping phone and the
 * buyer's eBay name itself. Between them, probably no shop ever had a deleted
 * buyer's data removed.
 *
 * Loaded for real: TCGiant_Sync_Webhooks, the handler, through the REST
 * callback the relay reaches. Stood in: WordPress's transients (autoloaded when
 * they have no expiry, as WordPress keeps them, so reading one costs no query;
 * one with an expiry is a query), and WooCommerce's order query in its two
 * stores, HPOS and the posts table: HPOS's OrdersTableQuery as WooCommerce
 * 11.2.2 has it (the top-level meta vars made one clause, a status kept as
 * given when it is not a "wc-" one, no count query when not paginated), the
 * posts table's store handing the vars on to WP_Query (as 51e3014's handler
 * relied on its meta_key and meta_value doing), each comparing values as
 * MySQL does, without regard to case. Any other query var is refused,
 * loudly. WooCommerce's eraser, WC_Privacy_Erasers::
 * remove_order_personal_data(), is stood in as 11.2.2 has it: its props and
 * their types, its meta, '_anonymized', the save, every note deleted and
 * "Personal data removed." added, its two actions; with WordPress's
 * wp_privacy_anonymize_data() and WooCommerce's own types (address_state,
 * address_country, phone, numeric_id).
 *
 * Fix round 1 (review 1): eBay's portal test answered and said, never
 * looked up; a database error at the day's check stores nothing, and "none"
 * is kept an hour; the orders named in a warning before the first is
 * touched, each loaded and removed on its own, the count said after, and a
 * stop part-way said (a child process stopped in a save); a name the
 * database found but the notice does not hold exactly, said; names trimmed.
 *
 * Fix round 2 (review 2): a removal stopped part-way - in a save, among
 * the notes, or while it checked - is finished by Action Scheduler's
 * resume, with or without WordPress's fatal-error handler ending the
 * request first (a child process stopped, its state loaded here); the
 * buyer's name goes last, in a save of its own; the record's lines are
 * written whatever the Log Detail, and to WooCommerce's log; the lookup
 * failing answers 500 with a line; a stale database error is cleared.
 *
 * Nothing is sent anywhere.
 *
 * @package TCGiant_Sync
 */

$pass = 0;
$fail = 0;

function check( $label, $got, $want ) {
	global $pass, $fail;
	$ok = ( $got === $want );
	if ( $ok ) { $pass++; } else { $fail++; }
	printf( "  %s  %-78s got %-14s want %s\n", $ok ? 'PASS' : 'FAIL', $label, str_replace( "\n", ' ', var_export( $got, true ) ), str_replace( "\n", ' ', var_export( $want, true ) ) );
}

$ROOT = dirname( __DIR__ );

// --- WordPress, as far as the handler reaches ------------------------------
define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

$SETTINGS     = array( 'relay_secret' => 'b7e1c0d4a9f2e8c3b7e1c0d4a9f2e8c3' );
$TRANSIENTS   = array(); // name => array( value, expires at (0: none, autoloaded) ).
$BASE         = time();  // The transients' clock: this, moved on by $SHIFT.
$SHIFT        = 0;       // Seconds the transients' clock has moved on.
$OPTION_READS = 0;       // Reads of a transient WordPress does not autoload: a query each.
$WRITES       = array(); // Transients written, by name.
$LOG          = array();
$ACTIONS      = array();
$LISTENERS    = array();
$ROUTES       = array();

class WP_Error {
	private $code;
	private $message;
	private $data;
	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }

class WP_REST_Server { const CREATABLE = 'POST'; }

class WP_REST_Response {
	private $data;
	private $status;
	public function __construct( $data = null, $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
	public function get_status() { return $this->status; }
	public function get_data() { return $this->data; }
}

class WP_REST_Request {
	private $headers;
	private $body;
	public function __construct( array $headers, $body ) {
		$this->headers = array_change_key_case( $headers, CASE_LOWER );
		$this->body    = $body;
	}
	public function get_header( $name ) { return $this->headers[ strtolower( $name ) ] ?? null; }
	public function get_body() { return $this->body; }
	public function get_json_params() { return json_decode( $this->body, true ); }
}

function __( $text, $domain = 'default' ) { return $text; }
function absint( $value ) { return abs( (int) $value ); }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['LISTENERS'][ $hook ][] = $callback; }
function register_rest_route( $namespace, $route, $args ) { $GLOBALS['ROUTES'][] = array( $namespace, $route, $args ); }
function do_action( $hook, ...$args ) {
	$GLOBALS['ACTIONS'][] = $hook;
	foreach ( $GLOBALS['LISTENERS'][ $hook ] ?? array() as $callback ) {
		call_user_func_array( $callback, $args );
	}
}
function apply_filters( $hook, $value ) { return $value; }

$OPTIONS   = array(); // Options other than the settings: the resume's orders left.
$AUTOLOAD  = array(); // Whether each was kept autoloaded.
$SCHEDULED = array(); // Action Scheduler's pending actions: array( when, hook, args, group ).
function get_option( $name, $default = false ) {
	if ( 'tcgiant_sync_ebay_settings' === $name ) {
		return $GLOBALS['SETTINGS'];
	}
	return array_key_exists( $name, $GLOBALS['OPTIONS'] ) ? $GLOBALS['OPTIONS'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['OPTIONS'][ $name ]  = $value;
	$GLOBALS['AUTOLOAD'][ $name ] = $autoload;
	return true;
}
function delete_option( $name ) {
	unset( $GLOBALS['OPTIONS'][ $name ] );
	return true;
}
function as_schedule_single_action( $when, $hook, $args = array(), $group = '' ) {
	$GLOBALS['SCHEDULED'][] = array( $when, $hook, $args, $group );
	return count( $GLOBALS['SCHEDULED'] );
}
// As Action Scheduler: an action running is counted as waiting (true).
$RUNNING = null;
function as_next_scheduled_action( $hook, $args = null, $group = '' ) {
	foreach ( $GLOBALS['SCHEDULED'] as $a ) {
		if ( $a[1] === $hook && ( null === $args || $a[2] === $args ) && ( '' === $group || $a[3] === $group ) ) {
			return $a[0];
		}
	}
	$r = $GLOBALS['RUNNING'];
	if ( is_array( $r ) && $r[1] === $hook && ( null === $args || $r[2] === $args ) && ( '' === $group || $r[3] === $group ) ) {
		return true;
	}
	return false;
}
function as_unschedule_action( $hook, $args = array(), $group = '' ) {
	foreach ( $GLOBALS['SCHEDULED'] as $i => $a ) {
		if ( $a[1] === $hook && $a[2] === $args && $a[3] === $group ) {
			unset( $GLOBALS['SCHEDULED'][ $i ] );
			$GLOBALS['SCHEDULED'] = array_values( $GLOBALS['SCHEDULED'] );
			return;
		}
	}
}

function get_transient( $name ) {
	$t = $GLOBALS['TRANSIENTS'][ $name ] ?? null;
	if ( null === $t || $t[1] ) {
		// Not among the autoloaded options: WordPress asks the database.
		$GLOBALS['OPTION_READS']++;
	}
	if ( null === $t ) {
		return false;
	}
	if ( $t[1] && $GLOBALS['BASE'] + $GLOBALS['SHIFT'] >= $t[1] ) {
		unset( $GLOBALS['TRANSIENTS'][ $name ] );
		return false;
	}
	return $t[0];
}
function set_transient( $name, $value, $expiration = 0 ) {
	$GLOBALS['TRANSIENTS'][ $name ] = array( $value, $expiration ? $GLOBALS['BASE'] + $GLOBALS['SHIFT'] + $expiration : 0 );
	$GLOBALS['WRITES'][]            = $name;
	return true;
}
function delete_transient( $name ) {
	unset( $GLOBALS['TRANSIENTS'][ $name ] );
	return true;
}

// WordPress's wp_privacy_anonymize_data(), with WooCommerce's own types
// (WC_Privacy::anonymize_custom_data_types(), 11.2.2) on its filter.
function wp_privacy_anonymize_data( $type, $data = '' ) {
	switch ( $type ) {
		case 'email':
			$anonymous = 'deleted@site.invalid';
			break;
		case 'url':
			$anonymous = 'https://site.invalid';
			break;
		case 'ip':
			$anonymous = preg_replace( '/\.\d+$/', '.0', (string) $data );
			break;
		case 'date':
			$anonymous = '0000-00-00 00:00:00';
			break;
		case 'text':
			$anonymous = '[deleted]';
			break;
		case 'longtext':
			$anonymous = 'This content was deleted by the author.';
			break;
		default:
			$anonymous = '';
			break;
	}
	switch ( $type ) {
		case 'address_state':
		case 'address_country':
			$anonymous = '';
			break;
		case 'phone':
			$anonymous = preg_replace( '/\d/u', '0', (string) $data );
			break;
		case 'numeric_id':
			$anonymous = 0;
			break;
	}
	return $anonymous;
}

// The plugin's logger, as it is: log() writes nothing below the shop's Log
// Detail; write_now() writes straight to the file, whatever it is.
class TCGiant_Sync_Logger {
	const LEVELS = array( 'debug' => 10, 'info' => 20, 'success' => 20, 'warning' => 30, 'error' => 40 );
	public static function log( $message, $level = 'info' ) {
		$min = self::LEVELS[ $GLOBALS['SETTINGS']['log_level'] ?? 'info' ] ?? 20;
		if ( ( self::LEVELS[ $level ] ?? 20 ) < $min ) {
			return;
		}
		$GLOBALS['LOG'][] = array( $level, $message );
	}
	public static function warning( $message ) { self::log( $message, 'warning' ); }
	public static function error( $message ) { self::log( $message, 'error' ); }
	public static function write_now( $message, $level = 'error' ) {
		$GLOBALS['LOG'][] = array( $level, $message );
		$GLOBALS['NOW'][] = $message;
	}
}
$NOW    = array(); // Lines written straight to the file.
$WC_LOG = array(); // Lines in WooCommerce's log: array( level, line, source ).
class Harness_WC_Logger {
	public function warning( $message, $context = array() ) { $GLOBALS['WC_LOG'][] = array( 'warning', $message, $context['source'] ?? '' ); }
	public function error( $message, $context = array() ) { $GLOBALS['WC_LOG'][] = array( 'error', $message, $context['source'] ?? '' ); }
}
function wc_get_logger() { return new Harness_WC_Logger(); }

// The plugin's runtime helper, as far as the handler reaches: the time limit
// asked for, recorded.
$TIME_LIMITS = array();
class TCGiant_Sync_Runtime {
	public static function raise_time_limit( $seconds = 300 ) {
		$GLOBALS['TIME_LIMITS'][] = $seconds;
		return true;
	}
}

// $wpdb, as far as the handler reads it: the last query's error. A failed
// SELECT gives WooCommerce's query no rows, and sets this.
class Harness_WPDB {
	public $last_error = '';
}
$wpdb         = new Harness_WPDB();
$DB_ERROR     = false; // true: the next order query fails; 'all': the next one of every order fails.
$QUERY_CACHED = false; // The order query answered from WordPress's query cache: no SQL, $wpdb untouched.

// --- WooCommerce: orders, their notes, the order query, in two stores ------
$STORE         = 'hpos';
$DB            = array(); // id => what the store holds: props, status, meta, items.
$NOTES         = array(); // order id => array( note id => text ).
$NOTE_SEQ      = 0;
$ORDER_QUERIES = array(); // Each wc_get_orders() call: one SQL query (no count: not paginated).
$LOADED        = array(); // Order ids loaded as objects (wc_get_order()), each time.
$SAVES         = array(); // Order ids saved.
$FAIL_SAVE     = array(); // Order ids whose save throws.
$STOP          = array(); // Where the request stops (exit, as PHP's time limit would): array( kind 'save'|'note'|'load', order id, nth ).
$STOPPED       = false;
$SAVE_COUNT    = array(); // Saves, by order.
$NOTE_DELETES  = array(); // Notes deleted, by order.
$LOAD_COUNT    = 0;       // Orders loaded.
$NOTE_OWNER    = array(); // Note id => its order.
function stop_here() {
	$GLOBALS['STOPPED'] = true;
	exit( 3 );
}

const PROPS = array(
	'billing_first_name', 'billing_last_name', 'billing_company', 'billing_address_1', 'billing_address_2', 'billing_city',
	'billing_state', 'billing_postcode', 'billing_country', 'billing_phone', 'billing_email',
	'shipping_first_name', 'shipping_last_name', 'shipping_company', 'shipping_address_1', 'shipping_address_2', 'shipping_city',
	'shipping_state', 'shipping_postcode', 'shipping_country', 'shipping_phone',
	'customer_ip_address', 'customer_user_agent', 'customer_id', 'transaction_id', 'customer_note', 'total',
);

function wc_get_order_statuses() {
	return array(
		'wc-pending'    => 'Pending payment',
		'wc-processing' => 'Processing',
		'wc-on-hold'    => 'On hold',
		'wc-completed'  => 'Completed',
		'wc-cancelled'  => 'Cancelled',
		'wc-refunded'   => 'Refunded',
		'wc-failed'     => 'Failed',
	);
}

class WC_Order {
	private $id;
	private $props;
	private $status;
	private $meta;
	private $items;
	public function __construct( $id ) {
		$row          = $GLOBALS['DB'][ $id ];
		$this->id     = $id;
		$this->props  = $row['props'];
		$this->status = $row['status'];
		$this->meta   = $row['meta'];
		$this->items  = $row['items'];
	}
	public function get_id() { return $this->id; }
	public function get_status() { return 0 === strpos( $this->status, 'wc-' ) ? substr( $this->status, 3 ) : $this->status; }
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function delete_meta_data( $key ) { unset( $this->meta[ $key ] ); }
	public function set_props( array $props ) {
		foreach ( $props as $prop => $value ) {
			$this->{"set_$prop"}( $value );
		}
	}
	public function __call( $name, $args ) {
		$prop = substr( $name, 4 );
		if ( ! in_array( $prop, PROPS, true ) ) {
			throw new BadMethodCallException( $name );
		}
		if ( 0 === strpos( $name, 'get_' ) ) {
			return $this->props[ $prop ] ?? '';
		}
		$this->props[ $prop ] = 'customer_id' === $prop ? abs( (int) $args[0] ) : (string) $args[0];
		return null;
	}
	public function save() {
		$GLOBALS['SAVE_COUNT'][ $this->id ] = ( $GLOBALS['SAVE_COUNT'][ $this->id ] ?? 0 ) + 1;
		if ( array( 'save', $this->id, $GLOBALS['SAVE_COUNT'][ $this->id ] ) === $GLOBALS['STOP'] ) {
			stop_here();
		}
		if ( in_array( $this->id, $GLOBALS['FAIL_SAVE'], true ) ) {
			throw new RuntimeException( 'the database went away while saving bob@example.com' );
		}
		$GLOBALS['SAVES'][]           = $this->id;
		$GLOBALS['DB'][ $this->id ] = array( 'props' => $this->props, 'status' => $this->status, 'meta' => $this->meta, 'items' => $this->items );
		return $this->id;
	}
	public function add_order_note( $text ) {
		$GLOBALS['NOTES'][ $this->id ][ ++$GLOBALS['NOTE_SEQ'] ] = $text;
		$GLOBALS['NOTE_OWNER'][ $GLOBALS['NOTE_SEQ'] ]             = $this->id;
		return $GLOBALS['NOTE_SEQ'];
	}
}

function wc_get_order_notes( $args ) {
	$notes = array();
	foreach ( $GLOBALS['NOTES'][ $args['order_id'] ] ?? array() as $id => $text ) {
		$notes[] = (object) array( 'id' => $id, 'content' => $text );
	}
	return $notes;
}
function wc_delete_order_note( $note_id ) {
	$order_id = $GLOBALS['NOTE_OWNER'][ $note_id ] ?? 0;
	$GLOBALS['NOTE_DELETES'][ $order_id ] = ( $GLOBALS['NOTE_DELETES'][ $order_id ] ?? 0 ) + 1;
	if ( array( 'note', $order_id, $GLOBALS['NOTE_DELETES'][ $order_id ] ) === $GLOBALS['STOP'] ) {
		stop_here();
	}
	unset( $GLOBALS['NOTES'][ $order_id ][ $note_id ] );
	return true;
}

/**
 * The query vars, as each store reads them (WooCommerce 11.2.2): HPOS's
 * OrdersTableQuery (maybe_remap_args(): meta_key, meta_value, meta_compare,
 * meta_compare_key into one clause; a status not "wc-" prefixed as such kept
 * as it is, 'trash' among them; LIMIT; ids selected; no count query when not
 * paginated); the posts table's store (status to post_status, limit to
 * posts_per_page, return to fields, type to post_type, the meta vars to
 * WP_Query's primary meta clause; no_found_rows). Both the same SQL in the
 * end: key IN, value IN, compared as MySQL does by its collation, ignoring case.
 */
function wc_get_orders( $args ) {
	$GLOBALS['ORDER_QUERIES'][] = $args;
	$known = array( 'type', 'status', 'limit', 'return', 'no_found_rows', 'meta_key', 'meta_compare_key', 'meta_value', 'meta_compare' );
	$other = array_diff( array_keys( $args ), $known );
	if ( $other ) {
		throw new LogicException( 'a query var neither store was read for: ' . implode( ', ', $other ) );
	}
	if ( $GLOBALS['QUERY_CACHED'] ) {
		$GLOBALS['QUERY_CACHED'] = false; // No SQL: $wpdb's last error is whatever an earlier query left.
	} else {
		$GLOBALS['wpdb']->last_error = '';
	}
	if ( true === $GLOBALS['DB_ERROR'] || ( 'all' === $GLOBALS['DB_ERROR'] && -1 === $args['limit'] ) ) {
		$GLOBALS['DB_ERROR']         = false;
		$GLOBALS['wpdb']->last_error = 'MySQL server has gone away';
		return array();
	}
	if ( 'hpos' === $GLOBALS['STORE'] ) {
		$clause = array();
		foreach ( array( 'key', 'value', 'compare', 'compare_key' ) as $part ) {
			if ( isset( $args[ "meta_$part" ] ) ) {
				$clause[ $part ] = $args[ "meta_$part" ];
			}
		}
		$q = array( 'status' => (array) $args['status'], 'type' => $args['type'], 'limit' => $args['limit'], 'ids' => 'ids' === $args['return'], 'clause' => $clause );
	} else {
		$wp = array( 'post_status' => (array) $args['status'], 'post_type' => $args['type'], 'posts_per_page' => $args['limit'], 'fields' => $args['return'], 'no_found_rows' => $args['no_found_rows'] );
		$clause = array();
		foreach ( array( 'key', 'compare', 'compare_key' ) as $part ) {
			if ( ! empty( $args[ "meta_$part" ] ) ) {
				$clause[ $part ] = $args[ "meta_$part" ];
			}
		}
		if ( isset( $args['meta_value'] ) && '' !== $args['meta_value'] && array() !== $args['meta_value'] ) {
			$clause['value'] = $args['meta_value'];
		}
		$q = array( 'status' => $wp['post_status'], 'type' => $wp['post_type'], 'limit' => $wp['posts_per_page'], 'ids' => 'ids' === $wp['fields'], 'clause' => $clause );
	}
	$statuses = array();
	foreach ( $q['status'] as $status ) {
		$statuses[] = array_key_exists( 'wc-' . $status, wc_get_order_statuses() ) ? 'wc-' . $status : $status;
	}
	$keys   = (array) ( $q['clause']['key'] ?? array() );
	$values = array_key_exists( 'value', $q['clause'] ) ? array_map( 'strtolower', (array) $q['clause']['value'] ) : null;
	$hits   = array();
	foreach ( $GLOBALS['DB'] as $id => $row ) {
		if ( 'shop_order' !== $q['type'] || ! in_array( $row['status'], $statuses, true ) ) {
			continue;
		}
		$hit = false;
		foreach ( $row['meta'] as $key => $value ) {
			if ( in_array( $key, $keys, true ) && ( null === $values || in_array( strtolower( (string) $value ), $values, true ) ) ) {
				$hit = true;
			}
		}
		if ( $hit ) {
			$hits[] = $id;
		}
		if ( $q['limit'] > 0 && count( $hits ) >= $q['limit'] ) {
			break;
		}
	}
	if ( ! $q['ids'] ) {
		throw new LogicException( 'every order loaded at once: load each on its own' );
	}
	return $hits;
}

/** One order, loaded on its own. */
function wc_get_order( $id ) {
	if ( array( 'load', 0, ++$GLOBALS['LOAD_COUNT'] ) === $GLOBALS['STOP'] ) {
		stop_here();
	}
	if ( ! isset( $GLOBALS['DB'][ $id ] ) ) {
		return false;
	}
	$GLOBALS['LOADED'][] = $id;
	return new WC_Order( $id );
}

/**
 * WooCommerce 11.2.2's eraser, as it is: written to a file under WC_ABSPATH
 * for the handler to load as WooCommerce does, when WooCommerce has not yet.
 */
$ERASER = <<<'PHP'
<?php
class WC_Privacy_Erasers {
	public static function remove_order_personal_data( $order ) {
		$anonymized_data = array();
		do_action( 'woocommerce_privacy_before_remove_order_personal_data', $order );
		$props_to_remove = apply_filters(
			'woocommerce_privacy_remove_order_personal_data_props',
			array(
				'customer_ip_address' => 'ip',
				'customer_user_agent' => 'text',
				'billing_first_name'  => 'text',
				'billing_last_name'   => 'text',
				'billing_company'     => 'text',
				'billing_address_1'   => 'text',
				'billing_address_2'   => 'text',
				'billing_city'        => 'text',
				'billing_postcode'    => 'text',
				'billing_state'       => 'address_state',
				'billing_country'     => 'address_country',
				'billing_phone'       => 'phone',
				'billing_email'       => 'email',
				'shipping_first_name' => 'text',
				'shipping_last_name'  => 'text',
				'shipping_company'    => 'text',
				'shipping_address_1'  => 'text',
				'shipping_address_2'  => 'text',
				'shipping_city'       => 'text',
				'shipping_postcode'   => 'text',
				'shipping_state'      => 'address_state',
				'shipping_country'    => 'address_country',
				'shipping_phone'      => 'phone',
				'customer_id'         => 'numeric_id',
				'transaction_id'      => 'numeric_id',
			),
			$order
		);
		foreach ( $props_to_remove as $prop => $data_type ) {
			$value = $order->{"get_$prop"}( 'edit' );
			if ( empty( $value ) || empty( $data_type ) ) {
				continue;
			}
			$anon_value                = wp_privacy_anonymize_data( $data_type, $value );
			$anonymized_data[ $prop ] = apply_filters( 'woocommerce_privacy_remove_order_personal_data_prop_value', $anon_value, $prop, $value, $data_type, $order );
		}
		$order->set_props( $anonymized_data );
		$meta_to_remove = apply_filters(
			'woocommerce_privacy_remove_order_personal_data_meta',
			array(
				'Payer first name'     => 'text',
				'Payer last name'      => 'text',
				'Payer PayPal address' => 'email',
				'Transaction ID'       => 'numeric_id',
			)
		);
		foreach ( $meta_to_remove as $meta_key => $data_type ) {
			$value = $order->get_meta( $meta_key );
			if ( empty( $value ) || empty( $data_type ) ) {
				continue;
			}
			$anon_value = apply_filters( 'woocommerce_privacy_remove_order_personal_data_meta_value', wp_privacy_anonymize_data( $data_type, $value ), $meta_key, $value, $data_type, $order );
			if ( $anon_value ) {
				$order->update_meta_data( $meta_key, $anon_value );
			} else {
				$order->delete_meta_data( $meta_key );
			}
		}
		$order->update_meta_data( '_anonymized', 'yes' );
		$order->save();
		foreach ( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) as $note ) {
			wc_delete_order_note( $note->id );
		}
		$order->add_order_note( 'Personal data removed.' );
		do_action( 'woocommerce_privacy_remove_order_personal_data', $order );
	}
}
PHP;

// --- the shop's orders -------------------------------------------------------
function buyer_order( $id, $buyer, array $over = array() ) {
	$props = array(
		'billing_first_name' => 'Robert', 'billing_last_name' => 'Buyer', 'billing_company' => 'Buyer Cards Ltd',
		'billing_address_1' => '1 High Street', 'billing_address_2' => 'Flat 2', 'billing_city' => 'Leeds',
		'billing_state' => 'WYK', 'billing_postcode' => 'LS1 1AA', 'billing_country' => 'GB',
		'billing_phone' => '07700 900123', 'billing_email' => 'bob@example.com',
		'shipping_first_name' => 'Robert', 'shipping_last_name' => 'Buyer', 'shipping_company' => 'Buyer Cards Ltd',
		'shipping_address_1' => '1 High Street', 'shipping_address_2' => 'Flat 2', 'shipping_city' => 'Leeds',
		'shipping_state' => 'WYK', 'shipping_postcode' => 'LS1 1AA', 'shipping_country' => 'GB',
		'shipping_phone' => '07700 900123',
		'customer_ip_address' => '203.0.113.7', 'customer_user_agent' => 'WordPress/7.1; https://shop.example',
		'customer_id' => 42, 'transaction_id' => '', 'customer_note' => 'Please pack it well - Robert', 'total' => '19.99',
	);
	$meta = array(
		'_ebay_order_id'        => '12-34567-' . $id,
		'_ebay_order_source'    => 'ebay',
		'_ebay_buyer_user_id'   => $buyer,
		'_ebay_order_status'    => 'Completed',
		'_ebay_order_wc_status' => 'processing',
		'_tcgiant_ebay_refunds' => array( 'r1' => array( 'amount' => 2.0 ) ),
	);
	$GLOBALS['DB'][ $id ] = array(
		'props'  => array_merge( $props, $over['props'] ?? array() ),
		'status' => $over['status'] ?? 'wc-processing',
		'meta'   => array_merge( $meta, $over['meta'] ?? array() ),
		'items'  => array( array( 'name' => 'Charizard Holo', 'qty' => 1, 'total' => '17.99', 'meta' => array( '_ebay_item_id' => '1100' . $id ) ), array( 'name' => 'eBay Shipping', 'qty' => 1, 'total' => '2.00', 'meta' => array() ) ),
	);
	$GLOBALS['NOTES'][ $id ] = array();
	foreach ( array(
		'Imported from eBay Order #12-34567-' . $id,
		'TCGiant Sync left positive feedback on eBay for the buyer, ' . $buyer . ': "Great buyer" (1 line(s) of the order).',
		'Tracking pushed to eBay: AB123456789GB (Royal Mail)',
	) as $text ) {
		$GLOBALS['NOTES'][ $id ][ ++$GLOBALS['NOTE_SEQ'] ] = $text;
		$GLOBALS['NOTE_OWNER'][ $GLOBALS['NOTE_SEQ'] ]     = $id;
	}
}

function website_order( $id ) {
	buyer_order( $id, '' );
	unset( $GLOBALS['DB'][ $id ]['meta']['_ebay_buyer_user_id'], $GLOBALS['DB'][ $id ]['meta']['_ebay_order_id'], $GLOBALS['DB'][ $id ]['meta']['_ebay_order_source'] );
	$GLOBALS['DB'][ $id ]['props']['billing_email'] = 'web@example.com';
}

function shop( $store ) {
	foreach ( array( 'DB', 'NOTES', 'TRANSIENTS', 'WRITES', 'LOG', 'ACTIONS', 'ORDER_QUERIES', 'LOADED', 'SAVES', 'FAIL_SAVE', 'LISTENERS', 'TIME_LIMITS', 'OPTIONS', 'AUTOLOAD', 'SCHEDULED', 'NOW', 'WC_LOG', 'STOP', 'SAVE_COUNT', 'NOTE_DELETES', 'NOTE_OWNER' ) as $name ) {
		$GLOBALS[ $name ] = array();
	}
	$GLOBALS['LOAD_COUNT']       = 0;
	$GLOBALS['QUERY_CACHED']     = false;
	$GLOBALS['DB_ERROR']         = false;
	$GLOBALS['wpdb']->last_error = '';
	$GLOBALS['STORE']        = $store;
	$GLOBALS['BASE']         = time();
	$GLOBALS['SHIFT']        = 0;
	$GLOBALS['OPTION_READS'] = 0;
	$GLOBALS['SETTINGS']     = array( 'relay_secret' => 'b7e1c0d4a9f2e8c3b7e1c0d4a9f2e8c3' );
}

// eBay's documented payload (developer.ebay.com/marketplace-account-deletion),
// its masked values filled in.
function ebay_notice( $username, $user_id, $eias = 'nY+sHZ2PrBmdj6wVnY+sEZ2PrA2dj6wJnY+gAZGEpwmdj6x9nY+seQ==' ) {
	$data = array();
	if ( null !== $username ) {
		$data['username'] = $username;
	}
	if ( null !== $user_id ) {
		$data['userId'] = $user_id;
	}
	$data['eiasToken'] = $eias;
	return array(
		'metadata'     => array( 'topic' => 'MARKETPLACE_ACCOUNT_DELETION', 'schemaVersion' => '1.0', 'deprecated' => false ),
		'notification' => array(
			'notificationId'      => '49feeaeb-4982-42d9-a377-9645b8479411_33f7e043-fed8-442b-9d44-791923bd9a6d',
			'eventDate'           => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
			'publishDate'         => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
			'publishAttemptCount' => 1,
			'data'                => $data,
		),
	);
}

/** What the relay does: sign the body with the shop's key, at its time. */
function post( $payload, array $opts = array() ) {
	$body = is_string( $payload ) ? $payload : json_encode( $payload );
	$ts   = array_key_exists( 'ts', $opts ) ? $opts['ts'] : (string) time();
	$sig  = $opts['sig'] ?? hash_hmac( 'sha256', $body . $ts, (string) ( $GLOBALS['SETTINGS']['relay_secret'] ?? '' ) );
	$q    = count( $GLOBALS['ORDER_QUERIES'] );
	$r    = $GLOBALS['OPTION_READS'];
	$l    = count( $GLOBALS['LOADED'] );
	$res  = $GLOBALS['HOOK']->handle_notification( new WP_REST_Request( array( 'X-TCGiant-Signature' => $sig, 'X-TCGiant-Timestamp' => $ts ), $body ) );
	if ( $res instanceof WP_Error ) {
		$data = $res->get_error_data();
		$out  = array( (int) $data['status'], $res->get_error_code() );
	} else {
		$data = $res->get_data();
		$out  = array( $res->get_status(), $data['status'] );
	}
	$out[] = count( $GLOBALS['ORDER_QUERIES'] ) - $q;
	$out[] = $GLOBALS['OPTION_READS'] - $r;
	$out[] = count( array_unique( array_slice( $GLOBALS['LOADED'], $l ) ) );
	return $out; // code, status, order queries, option reads, orders loaded (each counted once).
}

/** The orders loaded since the shop was set up, each once, in order. */
function loaded() {
	return array_values( array_unique( $GLOBALS['LOADED'] ) );
}

/** What a stopped request left (the child's state), loaded here as the shop's. */
const STATE = array( 'DB', 'NOTES', 'NOTE_SEQ', 'NOTE_OWNER', 'TRANSIENTS', 'OPTIONS', 'SCHEDULED', 'LOG', 'NOW', 'WC_LOG', 'BASE', 'SHIFT', 'STOPPED' );
function dump_state( $file ) {
	$state = array();
	foreach ( STATE as $name ) {
		$state[ $name ] = $GLOBALS[ $name ];
	}
	file_put_contents( $file, json_encode( $state ) );
}
function load_state( array $state ) {
	shop( 'posts' );
	foreach ( STATE as $name ) {
		$GLOBALS[ $name ] = $state[ $name ];
	}
}

/** Run the request in a child, stopped where asked; its state back, or null. */
function stop_child( $first, $count, $kind, $stop_id, $nth, $wp_handler ) {
	$file = str_replace( '\\', '/', sys_get_temp_dir() ) . '/tcg-mad-stop-' . getmypid() . '-' . ( ++$GLOBALS['CHILDREN'] ) . '.json';
	$out  = array();
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' stop ' . implode( ' ', array( $first, $count, $kind, $stop_id, $nth, $wp_handler ? 1 : 0 ) ) . ' ' . escapeshellarg( $file ) . ' 2>&1', $out );
	$state = json_decode( (string) @file_get_contents( $file ), true );
	@unlink( $file );
	return array( is_array( $state ) ? $state : null, $out );
}
$CHILDREN = 0;

/** Action Scheduler: the resume due, taken off the queue and run (running meanwhile). */
function run_resume() {
	foreach ( $GLOBALS['SCHEDULED'] as $i => $action ) {
		if ( TCGiant_Sync_Webhooks::RESUME_HOOK === $action[1] ) {
			unset( $GLOBALS['SCHEDULED'][ $i ] );
			$GLOBALS['SCHEDULED'] = array_values( $GLOBALS['SCHEDULED'] );
			$GLOBALS['RUNNING']   = $action;
			TCGiant_Sync_Webhooks::resume( ...$action[2] );
			$GLOBALS['RUNNING'] = null;
			return $action;
		}
	}
	return null;
}

/** The resume's orders left, by option name. */
function left() {
	return array_filter( $GLOBALS['OPTIONS'], function ( $name ) { return 0 === strpos( $name, TCGiant_Sync_Webhooks::RESUME_PREFIX ); }, ARRAY_FILTER_USE_KEY );
}

/** The removal's two lines, as the handler writes them. */
function lines_for( array $ids, $done = null ) {
	$done = null === $done ? $ids : $done;
	return array(
		array( 'warning', sprintf( 'eBay Deletion: an eBay buyer closed their eBay account: removing their personal data from %d order(s), WC Order #%s.', count( $ids ), implode( ', #', $ids ) ) ),
		array( 'warning', sprintf( 'eBay Deletion: an eBay buyer closed their eBay account, so their personal data was removed from %d of %d order(s)%s. The items, totals, status and eBay order IDs are kept.', count( $done ), count( $ids ), $done ? ', WC Order #' . implode( ', #', $done ) : '' ) ),
	);
}

/** Every value the order holds now, as a string, for "does the buyer appear anywhere". */
function everything( $id ) {
	return json_encode( array( $GLOBALS['DB'][ $id ], $GLOBALS['NOTES'][ $id ] ?? array() ) );
}

function personal_left( $id ) {
	$all  = strtolower( everything( $id ) );
	$left = array();
	foreach ( array( 'robert', 'buyer cards', 'high street', 'flat 2', 'leeds', 'wyk', 'ls1 1aa', '"gb"', '07700', '900123', 'bob@example.com', '203.0.113.7', 'wordpress\/7.1', 'pack it well', 'bob_buyer', 'q7xk2mpz9ab', 'nY+sHZ2P' ) as $needle ) {
		if ( false !== strpos( $all, strtolower( $needle ) ) ) {
			$left[] = $needle;
		}
	}
	return $left;
}

function books( $id ) {
	$row = $GLOBALS['DB'][ $id ];
	return array( $row['props']['total'], $row['status'], $row['items'], $row['meta']['_ebay_order_id'], $row['meta']['_ebay_order_status'], $row['meta']['_tcgiant_ebay_refunds'] );
}

$ERASER_DIR = str_replace( '\\', '/', sys_get_temp_dir() ) . '/tcg-mad-deletion-' . getmypid();

require $ROOT . '/includes/class-tcgiant-sync-webhooks.php';
$HOOK = new TCGiant_Sync_Webhooks();
$SRC  = str_replace( "\r\n", "\n", (string) file_get_contents( $ROOT . '/includes/class-tcgiant-sync-webhooks.php' ) );

if ( 'stop' === ( $argv[1] ?? '' ) ) {
	// The child: one buyer's orders; the request stops where asked (exit, as
	// PHP's time limit would). What the shop holds at the end is written to
	// the file the parent named - by WordPress's fatal-error handler, which
	// then ends the request (no later shutdown function runs), or after the
	// handler's own shutdown function when there is no such handler.
	list( , , $first, $count, $kind, $stop_id, $nth, $wp_handler, $OUT ) = $argv;
	@mkdir( $ERASER_DIR . '-child/includes', 0777, true );
	file_put_contents( $ERASER_DIR . '-child/includes/class-wc-privacy-erasers.php', $ERASER );
	define( 'WC_ABSPATH', $ERASER_DIR . '-child/' );
	shop( 'posts' );
	for ( $i = 0; $i < (int) $count; $i++ ) {
		buyer_order( (int) $first + $i, 'heavy_buyer' );
	}
	$STOP = array( $kind, (int) $stop_id, (int) $nth );
	register_shutdown_function( function () use ( $OUT, $wp_handler ) {
		$clean = function () {
			@unlink( $GLOBALS['ERASER_DIR'] . '-child/includes/class-wc-privacy-erasers.php' );
			@rmdir( $GLOBALS['ERASER_DIR'] . '-child/includes' );
			@rmdir( $GLOBALS['ERASER_DIR'] . '-child' );
		};
		if ( '1' === $wp_handler ) {
			dump_state( $OUT );
			$clean();
			exit( 0 ); // As wp_die() does, from WordPress's fatal-error handler.
		}
		register_shutdown_function( function () use ( $OUT, $clean ) {
			dump_state( $OUT );
			$clean();
		} );
	} );
	post( ebay_notice( 'heavy_buyer', 'H3avyB4yer1' ) );
	echo "not stopped\n";
	exit( 0 );
}

echo "\nTHE ROUTE AND THE SIGNATURE, AS AT 3.45.0\n" . str_repeat( '=', 110 ) . "\n";

$HOOK->register_routes();
check( 'the route: tcgiant-sync/v1/ebay-deletion, POST, the handler, open (the signature is checked inside)', array( $ROUTES[0][0], $ROUTES[0][1], $ROUTES[0][2][0]['methods'], $ROUTES[0][2][0]['callback'][1], $ROUTES[0][2][0]['permission_callback'][1], $HOOK->check_permission( null ) ), array( 'tcgiant-sync/v1', '/ebay-deletion', 'POST', 'handle_notification', 'check_permission', true ) );
check( 'registered on rest_api_init; the resume on its Action Scheduler hook (fix round 2); nothing else hooked', array( array_keys( $LISTENERS ), $LISTENERS[ TCGiant_Sync_Webhooks::RESUME_HOOK ][0] ?? null ), array( array( 'rest_api_init', 'tcgiant_sync_mad_resume' ), array( 'TCGiant_Sync_Webhooks', 'resume' ) ) );
check( 'the signature check\'s lines, word for word as at 51e3014', array(
	substr_count( $SRC, "\tconst MAX_SIGNATURE_AGE = 300;\n" ),
	substr_count( $SRC, "\t\t\$signature = \$request->get_header( 'x-tcgiant-signature' );\n\t\t\$timestamp = \$request->get_header( 'x-tcgiant-timestamp' );\n\t\t\$body      = \$request->get_body();\n" ),
	substr_count( $SRC, "\t\tif ( empty( \$timestamp ) || abs( time() - (int) \$timestamp ) > self::MAX_SIGNATURE_AGE ) {\n\t\t\treturn new WP_Error( 'expired', __( 'Request timestamp is missing or expired.', 'tcgiant-sync' ), array( 'status' => 401 ) );\n\t\t}\n\n\t\t\$expected_signature = hash_hmac( 'sha256', \$body . \$timestamp, \$relay_secret );\n\n\t\tif ( ! hash_equals( \$expected_signature, (string) \$signature ) ) {\n\t\t\treturn new WP_Error( 'unauthorized', __( 'Invalid signature.', 'tcgiant-sync' ), array( 'status' => 401 ) );\n\t\t}\n" ),
	substr_count( $SRC, "\t\t\$settings = get_option( 'tcgiant_sync_ebay_settings', array() );\n\t\tif ( ! empty( \$settings['relay_secret'] ) ) {\n\t\t\treturn \$settings['relay_secret'];\n\t\t}\n\t\treturn false;\n" ),
	substr_count( $SRC, "return new WP_Error( 'not_configured', __( 'Endpoint is not configured.', 'tcgiant-sync' ), array( 'status' => 401 ) );" ),
), array( 1, 1, 1, 1, 1 ) );
check( '  and the site-wide 30-second skip is gone', array( substr_count( $SRC, 'tcgiant_del_rate' ), substr_count( $SRC, 'rate_limited' ) ), array( 0, 0 ) );

echo "\nA BAD SIGNATURE, AN OLD ONE, NO KEY: 401, AS BEFORE, AND NOTHING LOOKED AT\n" . str_repeat( '=', 110 ) . "\n";

shop( 'hpos' );
buyer_order( 101, 'bob_buyer' );
$before = everything( 101 );
check( 'a wrong signature', post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ), array( 'sig' => str_repeat( 'a', 64 ) ) ), array( 401, 'unauthorized', 0, 0, 0 ) );
check( 'signed with another shop\'s key', post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ), array( 'sig' => hash_hmac( 'sha256', json_encode( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) ) . time(), 'another-shops-key' ) ) ), array( 401, 'unauthorized', 0, 0, 0 ) );
check( 'no signature', post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ), array( 'sig' => '' ) ), array( 401, 'unauthorized', 0, 0, 0 ) );
check( 'a timestamp 301 seconds old', post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ), array( 'ts' => (string) ( time() - 301 ) ) ), array( 401, 'expired', 0, 0, 0 ) );
check( 'no timestamp', post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ), array( 'ts' => '' ) ), array( 401, 'expired', 0, 0, 0 ) );
check( '  the order untouched, nothing logged, nothing written', array( everything( 101 ) === $before, $LOG, $WRITES ), array( true, array(), array() ) );

echo "\nNO PER-SITE KEY: 401, AND THE WARNING AT MOST ONCE AN HOUR\n" . str_repeat( '=', 110 ) . "\n";

shop( 'hpos' );
buyer_order( 101, 'bob_buyer' );
$SETTINGS = array();
$got      = array();
for ( $i = 0; $i < 5; $i++ ) {
	$got[] = post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ), array( 'sig' => 'x' ) )[1];
}
check( 'five posts: five 401 not_configured', $got, array_fill( 0, 5, 'not_configured' ) );
check( '  one warning, saying it is said at most once an hour', array( count( $LOG ), $LOG[0][0], $LOG[0][1] ), array( 1, 'warning', 'eBay Deletion: Rejected notification — no per-site relay key is configured. Reconnect the eBay account. (Said at most once an hour.)' ) );
check( '  remembered for exactly an hour', $TRANSIENTS[ TCGiant_Sync_Webhooks::UNCONFIGURED_SAID ][1] - $BASE, 3600 );
$SHIFT = 3599;
post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) );
check( '59 minutes 59 seconds on: still one', count( $LOG ), 1 );
$SHIFT = 3600;
check( 'an hour on: 401 again', post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) ), array( 401, 'not_configured', 0, 1, 0 ) );
check( '  and a second warning', array( count( $LOG ), $LOG[1][1] === $LOG[0][1] ), array( 2, true ) );
check( '  no order looked at, all along', array( $ORDER_QUERIES, $LOADED ), array( array(), array() ) );

echo "\nWOOCOMMERCE'S ERASER: NOT THERE, THEN LOADED FROM WOOCOMMERCE'S FOLDER\n" . str_repeat( '=', 110 ) . "\n";

shop( 'hpos' );
buyer_order( 601, 'bob_buyer' );
$before = everything( 601 );
check( 'WooCommerce\'s eraser not loaded, nor anywhere to load it from: 500, nothing loaded', post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) ), array( 500, 'eraser_missing', 2, 2, 0 ) );
check( '  the order untouched, one error line naming no buyer, the user not marked', array( everything( 601 ) === $before, count( $LOG ), $LOG[0][0], false === strpos( $LOG[0][1], 'bob' ), count( preg_grep( '/^tcgiant_sync_mad_done_/', array_keys( $TRANSIENTS ) ) ) ), array( true, 1, 'error', true, 0 ) );

// WooCommerce loads it at init; here it is not loaded yet, and the handler
// loads it from WooCommerce's folder as WooCommerce would.
@mkdir( $ERASER_DIR . '/includes', 0777, true );
file_put_contents( $ERASER_DIR . '/includes/class-wc-privacy-erasers.php', $ERASER );
define( 'WC_ABSPATH', $ERASER_DIR . '/' );
check( 'WooCommerce\'s eraser in WooCommerce\'s folder, not loaded: loaded, and used', array( class_exists( 'WC_Privacy_Erasers', false ), post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) ), class_exists( 'WC_Privacy_Erasers', false ), personal_left( 601 ) ), array( false, array( 200, 'success', 2, 1, 1 ), true, array() ) );
@unlink( $ERASER_DIR . '/includes/class-wc-privacy-erasers.php' );
@rmdir( $ERASER_DIR . '/includes' );
@rmdir( $ERASER_DIR );

echo "\nEBAY'S DOCUMENTED PAYLOAD, MATCHED BY ITS USERNAME (HPOS, THEN THE POSTS TABLE)\n" . str_repeat( '=', 110 ) . "\n";

foreach ( array( 'hpos', 'posts' ) as $store ) {
	shop( $store );
	buyer_order( 101, 'bob_buyer' );
	buyer_order( 102, 'bob_buyer', array( 'status' => 'wc-completed' ) );
	buyer_order( 103, 'someone_else' );
	buyer_order( 104, 'bob_buyer', array( 'status' => 'trash' ) );
	website_order( 105 );
	$keep = array( 103 => everything( 103 ), 105 => everything( 105 ) );
	$was  = array( 101 => books( 101 ), 102 => books( 102 ), 104 => books( 104 ) );

	$res = post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) );
	check( "$store: 200 success; the day's check, the user's (LIMIT 1, ids), and the matches' IDs: 3 queries", $res, array( 200, 'success', 3, 2, 3 ) );
	check( "$store:   the orders that are the user's, a deleted one among them, and no other; each loaded on its own, twice (checked, then removed)", array( loaded(), array_count_values( $LOADED ) ), array( array( 101, 102, 104 ), array( 101 => 2, 102 => 2, 104 => 2 ) ) );
	check( "$store:   the time limit raised to 300 s, once", $TIME_LIMITS, array( 300 ) );
	check( "$store:   the shop's own query each time, LIMIT 1 and ids until a match", array_map( function ( $a ) { return array( $a['limit'], $a['return'], $a['meta_key'], $a['meta_value'] ?? null ); }, $ORDER_QUERIES ), array(
		array( 1, 'ids', array( '_ebay_buyer_user_id', '_ebay_user_id' ), null ),
		array( 1, 'ids', array( '_ebay_buyer_user_id', '_ebay_user_id' ), array( 'bob_buyer', 'Q7xK2mPz9Ab' ) ),
		array( -1, 'ids', array( '_ebay_buyer_user_id', '_ebay_user_id' ), array( 'bob_buyer', 'Q7xK2mPz9Ab' ) ),
	) );
	check( "$store:   every order status and deleted orders, shop orders only, no count query", array( $ORDER_QUERIES[1]['status'], $ORDER_QUERIES[1]['type'], $ORDER_QUERIES[1]['no_found_rows'], $ORDER_QUERIES[1]['meta_compare_key'], $ORDER_QUERIES[1]['meta_compare'] ), array( array( 'wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-failed', 'trash' ), 'shop_order', true, 'IN', 'IN' ) );
	foreach ( array( 101, 102, 104 ) as $id ) {
		check( "$store:   #$id: nothing personal left, the buyer's eBay name included", personal_left( $id ), array() );
		check( "$store:   #$id: its books kept - total, status, items, eBay order ID, eBay's status, refunds", books( $id ), $was[ $id ] );
	}
	check( "$store:   another buyer's order and a website order untouched", array( everything( 103 ) === $keep[103], everything( 105 ) === $keep[105] ), array( true, true ) );
}

echo "\nEVERY PERSONAL FIELD, ONE BY ONE (THE POSTS TABLE'S ORDER #101 ABOVE)\n" . str_repeat( '=', 110 ) . "\n";

$p = $DB[101]['props'];
check( 'billing: names, company, address lines, city, postcode', array( $p['billing_first_name'], $p['billing_last_name'], $p['billing_company'], $p['billing_address_1'], $p['billing_address_2'], $p['billing_city'], $p['billing_postcode'] ), array_fill( 0, 7, '[deleted]' ) );
check( 'billing: state, country empty; phone zeroed; email WordPress\'s deleted address', array( $p['billing_state'], $p['billing_country'], $p['billing_phone'], $p['billing_email'] ), array( '', '', '00000 000000', 'deleted@site.invalid' ) );
check( 'shipping: names, company, address lines, city, postcode', array( $p['shipping_first_name'], $p['shipping_last_name'], $p['shipping_company'], $p['shipping_address_1'], $p['shipping_address_2'], $p['shipping_city'], $p['shipping_postcode'] ), array_fill( 0, 7, '[deleted]' ) );
check( 'shipping: state, country, phone', array( $p['shipping_state'], $p['shipping_country'], $p['shipping_phone'] ), array( '', '', '00000 000000' ) );
check( 'the IP address cut to its network, the user agent deleted, no customer account linked', array( $p['customer_ip_address'], $p['customer_user_agent'], $p['customer_id'] ), array( '203.0.113.0', '[deleted]', 0 ) );
check( 'the customer\'s note emptied (WooCommerce\'s eraser leaves it)', $p['customer_note'], '' );
check( 'the buyer\'s eBay name gone, WooCommerce\'s mark set', array( array_key_exists( '_ebay_buyer_user_id', $DB[101]['meta'] ), $DB[101]['meta']['_anonymized'] ), array( false, 'yes' ) );
check( 'the rest of the order\'s meta as it was', array_keys( $DB[101]['meta'] ), array( '_ebay_order_id', '_ebay_order_source', '_ebay_order_status', '_ebay_order_wc_status', '_tcgiant_ebay_refunds', '_anonymized' ) );
check( 'saved twice: WooCommerce\'s eraser, then the buyer\'s eBay name on its own, last (fix round 2)', array_count_values( $SAVES ), array( 101 => 2, 102 => 2, 104 => 2 ) );
check( 'the record: every line straight to the file, and in WooCommerce\'s log (fix round 2)', array( array_column( $LOG, 1 ) === $NOW, array_map( function ( $l ) { return array( $l[0], $l[1], 'tcgiant-sync' ); }, $LOG ) === $WC_LOG ), array( true, true ) );
check( 'the orders left and the resume: gone once it finished', array( left(), $SCHEDULED ), array( array(), array() ) );
check( 'WooCommerce\'s two hooks, for each order, before and after', $ACTIONS, array( 'woocommerce_privacy_before_remove_order_personal_data', 'woocommerce_privacy_remove_order_personal_data', 'woocommerce_privacy_before_remove_order_personal_data', 'woocommerce_privacy_remove_order_personal_data', 'woocommerce_privacy_before_remove_order_personal_data', 'woocommerce_privacy_remove_order_personal_data' ) );

echo "\nTHE ORDER NOTES\n" . str_repeat( '=', 110 ) . "\n";

check( 'every earlier note deleted - the feedback note named the buyer - and two said', array_values( $NOTES[101] ), array( 'Personal data removed.', 'TCGiant Sync removed the buyer\'s personal data: eBay said the buyer closed their eBay account (eBay Marketplace Account Deletion). The items, totals, status and eBay order ID are kept.' ) );
check( '  on each order the same', array( array_values( $NOTES[102] ) === array_values( $NOTES[101] ), array_values( $NOTES[104] ) === array_values( $NOTES[101] ) ), array( true, true ) );
check( '  another buyer\'s notes kept', count( $NOTES[103] ), 3 );

echo "\nTHE LOG: TWO WARNINGS PER NOTICE MATCHED - THE ORDERS BEFORE, THE COUNT AFTER - NEVER THE BUYER\n" . str_repeat( '=', 110 ) . "\n";

check( 'two lines, warnings, so "Warnings and errors only" keeps them and WooCommerce\'s log has them (fix round 1, M4)', array( count( $LOG ), $LOG[0][0], $LOG[1][0] ), array( 2, 'warning', 'warning' ) );
check( '  before the first order is touched: every order named', $LOG[0][1], 'eBay Deletion: an eBay buyer closed their eBay account: removing their personal data from 3 order(s), WC Order #101, #102, #104.' );
check( '  after: the count, and the orders', $LOG[1][1], 'eBay Deletion: an eBay buyer closed their eBay account, so their personal data was removed from 3 of 3 order(s), WC Order #101, #102, #104. The items, totals, status and eBay order IDs are kept.' );
check( '  the same as the harness\'s own lines_for()', $LOG, lines_for( array( 101, 102, 104 ) ) );
$named = array();
foreach ( array( 'bob_buyer', 'Q7xK2mPz9Ab', 'nY+sHZ2P', 'Robert', 'bob@example.com', 'Leeds', '07700' ) as $needle ) {
	if ( false !== stripos( $LOG[0][1] . $LOG[1][1], $needle ) ) {
		$named[] = $needle;
	}
}
check( '  no username, userId, eiasToken, name, email, town or phone in it', $named, array() );

echo "\nTHE USERID ALONE, AND THE SHAPES BEFORE 3.48.0\n" . str_repeat( '=', 110 ) . "\n";

foreach ( array( 'hpos', 'posts' ) as $store ) {
	shop( $store );
	buyer_order( 201, 'Q7xK2mPz9Ab' ); // eBay gave the userId in place of a username.
	buyer_order( 202, 'bob_buyer', array( 'meta' => array( '_ebay_user_id' => 'Q7xK2mPz9Ab' ) ) );
	buyer_order( 203, 'bob_buyer' );
	check( "$store: userId only: the order holding it as the buyer's name, and the one holding it in the older key", array( post( ebay_notice( null, 'Q7xK2mPz9Ab' ) ), loaded() ), array( array( 200, 'success', 3, 2, 2 ), array( 201, 202 ) ) );
	check( "$store:   only the userId asked for, in both keys", array( $ORDER_QUERIES[1]['meta_key'], $ORDER_QUERIES[1]['meta_value'] ), array( array( '_ebay_buyer_user_id', '_ebay_user_id' ), array( 'Q7xK2mPz9Ab' ) ) );
	check( "$store:   both keys gone from 202, the order the username alone holds left", array( array_key_exists( '_ebay_user_id', $DB[202]['meta'] ), array_key_exists( '_ebay_buyer_user_id', $DB[202]['meta'] ), personal_left( 203 ) !== array() ), array( false, false, true ) );
}

shop( 'hpos' );
buyer_order( 211, 'bob_buyer' );
buyer_order( 212, 'bob_buyer', array( 'meta' => array( '_ebay_user_id' => 'not-this-one' ) ) );
check( 'the username alone: only _ebay_buyer_user_id asked for', array( post( ebay_notice( 'bob_buyer', null ) ), $ORDER_QUERIES[1]['meta_key'], $ORDER_QUERIES[1]['meta_value'] ), array( array( 200, 'success', 3, 2, 2 ), array( '_ebay_buyer_user_id' ), array( 'bob_buyer' ) ) );
shop( 'hpos' );
buyer_order( 213, 'bob_buyer', array( 'meta' => array( '_ebay_user_id' => 'bob_buyer' ) ) );
buyer_order( 214, 'carol', array( 'meta' => array( '_ebay_user_id' => 'bob_buyer' ) ) );
check( '  a username in the older key is not a match: it held userIds', array( post( ebay_notice( 'bob_buyer', null ) ), loaded(), personal_left( 214 ) !== array() ), array( array( 200, 'success', 3, 2, 1 ), array( 213 ), true ) );
shop( 'posts' );
buyer_order( 215, 'carol', array( 'meta' => array( '_ebay_user_id' => 'bob_buyer' ) ) );
buyer_order( 216, 'dave', array( 'meta' => array( '_ebay_user_id' => 'XYZ' ) ) );
check( '  with a userId too, the database finds it there, and the handler leaves it', array( post( ebay_notice( 'bob_buyer', 'XYZ' ) ), loaded(), personal_left( 215 ) !== array(), personal_left( 216 ) ), array( array( 200, 'success', 3, 2, 2 ), array( 215, 216 ), true, array() ) );
check( '  - and said, by order ID: the name on #215 is not the notice\'s', $LOG[0], array( 'warning', 'eBay Deletion: an eBay account deletion notice names a buyer whose name differs only in case, spacing or accents from the buyer\'s name on WC Order #215; nothing was removed from it. Check whether it is the same buyer.' ) );

shop( 'hpos' );
buyer_order( 221, 'bob_buyer' );
check( 'the top-level userId the handler read before 3.48.0, still read', post( array( 'userId' => 'bob_buyer' ) ), array( 200, 'success', 3, 2, 1 ) );
shop( 'hpos' );
buyer_order( 222, 'bob_buyer' );
check( '  and a top-level username', post( array( 'username' => 'bob_buyer' ) ), array( 200, 'success', 3, 2, 1 ) );
shop( 'hpos' );
buyer_order( 223, '4815162342' );
check( '  a userId sent as a number', post( array( 'notification' => array( 'data' => array( 'userId' => 4815162342 ) ) ) ), array( 200, 'success', 3, 2, 1 ) );
shop( 'posts' );
buyer_order( 225, 'carol', array( 'meta' => array( '_ebay_user_id' => 'Q7xK2mPz9Ab' ) ) );
unset( $DB[225]['meta']['_ebay_buyer_user_id'] );
check( 'a shop whose only buyer data is the older key: the day\'s check finds it, and the userId\'s notice removes it', array( post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) ), $ORDER_QUERIES[0]['meta_key'], personal_left( 225 ) ), array( array( 200, 'success', 3, 2, 1 ), array( '_ebay_buyer_user_id', '_ebay_user_id' ), array() ) );
shop( 'hpos' );
buyer_order( 224, 'bob_buyer' );
check( 'no username or userId (eBay\'s test of the endpoint, the eiasToken alone): acknowledged, nothing asked', post( ebay_notice( null, null ) ), array( 200, 'acknowledged', 0, 0, 0 ) );
check( '  an empty body, a name that is not a string, the same', array( post( '' ), post( array( 'notification' => array( 'data' => array( 'username' => array( 'bob_buyer' ), 'userId' => true ) ) ) ), post( array( 'notification' => 'bob_buyer' ) ) ), array( array( 200, 'acknowledged', 0, 0, 0 ), array( 200, 'acknowledged', 0, 0, 0 ), array( 200, 'acknowledged', 0, 0, 0 ) ) );
check( '  nothing logged, nothing written', array( $LOG, $WRITES ), array( array(), array() ) );
check( '  a name of spaces is none (fix round 1, L3)', post( ebay_notice( '   ', null ) ), array( 200, 'acknowledged', 0, 0, 0 ) );
check( '  a name with outer spaces is the name (eBay\'s have none)', array( post( ebay_notice( ' bob_buyer ', null ) ), $ORDER_QUERIES[1]['meta_value'], personal_left( 224 ) ), array( array( 200, 'success', 3, 2, 1 ), array( 'bob_buyer' ), array() ) );

echo "\nAN EXACT MATCH: THE DATABASE IGNORES CASE, THE HANDLER DOES NOT, AND SAYS SO\n" . str_repeat( '=', 110 ) . "\n";

foreach ( array( 'hpos', 'posts' ) as $store ) {
	shop( $store );
	buyer_order( 231, 'Bob_Buyer' );
	$before = everything( 231 );
	check( "$store: a notice for bob_buyer against an order of Bob_Buyer: the database finds it, the handler does not take it", post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) ), array( 200, 'no_match', 3, 2, 1 ) );
	check( "$store:   the order untouched; one warning naming the order, never a name (fix round 1, L3)", array( everything( 231 ) === $before, $LOG ), array( true, array( array( 'warning', 'eBay Deletion: an eBay account deletion notice names a buyer whose name differs only in case, spacing or accents from the buyer\'s name on WC Order #231; nothing was removed from it. Check whether it is the same buyer.' ) ) ) );
	check( "$store:   nothing kept for a resume, none waiting (fix round 2)", array( left(), $SCHEDULED ), array( array(), array() ) );
}

echo "\nNO MATCH: ONE QUERY; A SHOP WITHOUT BUYER META: NONE\n" . str_repeat( '=', 110 ) . "\n";

foreach ( array( 'hpos', 'posts' ) as $store ) {
	shop( $store );
	buyer_order( 301, 'carol' );
	check( "$store: the day's first notice, nobody's: the day's check and the user's", post( ebay_notice( 'nobody_here', 'ZZZ' ) ), array( 200, 'no_match', 2, 1, 0 ) );
	$got = array();
	for ( $i = 0; $i < 10; $i++ ) {
		$got[] = post( ebay_notice( 'nobody_' . $i, 'ZZZ' . $i ) );
	}
	check( "$store: ten notices more, nobody's: one query each (LIMIT 1, ids), no option read, nothing loaded", array_unique( array_map( 'json_encode', $got ) ), array( json_encode( array( 200, 'no_match', 1, 0, 0 ) ) ) );
	check( "$store:   nothing written, nothing logged, the stamp written once", array( $WRITES, $LOG ), array( array( TCGiant_Sync_Webhooks::BUYERS_STAMP ), array() ) );
}

foreach ( array( 'hpos', 'posts' ) as $store ) {
	shop( $store );
	website_order( 311 );
	check( "$store: a shop no eBay buyer's name is on: the day's first notice asks once (LIMIT 1, ids)", array( post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) ), $ORDER_QUERIES[0]['limit'], $ORDER_QUERIES[0]['return'] ), array( array( 200, 'no_match', 1, 1, 0 ), 1, 'ids' ) );
	check( "$store:   kept as autoloaded (no expiry), with the time asked", array( $TRANSIENTS[ TCGiant_Sync_Webhooks::BUYERS_STAMP ][0]['has'], $TRANSIENTS[ TCGiant_Sync_Webhooks::BUYERS_STAMP ][1], abs( $TRANSIENTS[ TCGiant_Sync_Webhooks::BUYERS_STAMP ][0]['at'] - time() ) <= 1 ), array( 0, 0, true ) );
	$got = array();
	for ( $i = 0; $i < 50; $i++ ) {
		$got[] = post( ebay_notice( 'user_' . $i, 'ID' . $i ) );
	}
	check( "$store:   fifty notices more: no query at all", array_unique( array_map( 'json_encode', $got ) ), array( json_encode( array( 200, 'no_match', 0, 0, 0 ) ) ) );
}

shop( 'hpos' );
website_order( 321 );
post( ebay_notice( 'a', 'b' ) );
$TRANSIENTS[ TCGiant_Sync_Webhooks::BUYERS_STAMP ][0]['at'] = time() - 3590;
check( '"none" an hour less ten seconds on: still no query', post( ebay_notice( 'a', 'b' ) ), array( 200, 'no_match', 0, 0, 0 ) );
$TRANSIENTS[ TCGiant_Sync_Webhooks::BUYERS_STAMP ][0]['at'] = time() - 3600;
check( '"none" an hour on: asked again, once (fix round 1, M2: an hour, not a day)', post( ebay_notice( 'a', 'b' ) ), array( 200, 'no_match', 1, 0, 0 ) );
$TRANSIENTS[ TCGiant_Sync_Webhooks::BUYERS_STAMP ][0]['at'] = time() + 600;
check( 'a stamp from a clock that went back: asked again', post( ebay_notice( 'a', 'b' ) ), array( 200, 'no_match', 1, 0, 0 ) );
shop( 'posts' );
buyer_order( 322, 'carol' );
post( ebay_notice( 'a', 'b' ) );
$TRANSIENTS[ TCGiant_Sync_Webhooks::BUYERS_STAMP ][0]['at'] = time() - 86390;
check( '"has" a day less ten seconds on: the user\'s query only', post( ebay_notice( 'a', 'b' ) ), array( 200, 'no_match', 1, 0, 0 ) );
$TRANSIENTS[ TCGiant_Sync_Webhooks::BUYERS_STAMP ][0]['at'] = time() - 86400;
check( '"has" a day on: the day\'s check again, and the user\'s', post( ebay_notice( 'a', 'b' ) ), array( 200, 'no_match', 2, 0, 0 ) );

echo "\nA DATABASE ERROR IS NOT \"NO BUYER DATA\"; \"NONE\" IS KEPT AN HOUR (FIX ROUND 1, M2)\n" . str_repeat( '=', 110 ) . "\n";

foreach ( array( 'hpos', 'posts' ) as $store ) {
	shop( $store );
	buyer_order( 701, 'bob_buyer' );
	$DB_ERROR = true;
	check( "$store: the day's check fails (no rows, \$wpdb's last error set): nothing kept, the user's query made, the buyer's order removed", array( post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) ), array_key_exists( TCGiant_Sync_Webhooks::BUYERS_STAMP, $TRANSIENTS ), personal_left( 701 ) ), array( array( 200, 'success', 3, 2, 1 ), false, array() ) );
	check( "$store:   the next notice asks the day's check again, and keeps its answer", array( post( ebay_notice( 'someone', 'S0me0neE1s' ) ), $TRANSIENTS[ TCGiant_Sync_Webhooks::BUYERS_STAMP ][0]['has'] ), array( array( 200, 'no_match', 1, 1, 0 ), 0 ) );
	shop( $store );
	website_order( 702 );
	$DB_ERROR = true;
	check( "$store: a shop without buyer data, the day's check failing: the user's query is made, nothing kept", array( post( ebay_notice( 'x_user', 'XuSer000001' ) ), array_key_exists( TCGiant_Sync_Webhooks::BUYERS_STAMP, $TRANSIENTS ) ), array( array( 200, 'no_match', 2, 1, 0 ), false ) );
}

shop( 'hpos' );
website_order( 711 );
$queries = 0;
for ( $hour = 0; $hour < 24; $hour++ ) {
	for ( $n = 0; $n < 10; $n++ ) {
		$queries += post( ebay_notice( 'u' . $hour . '_' . $n, 'I' . $hour . '_' . $n ) )[2];
	}
	$TRANSIENTS[ TCGiant_Sync_Webhooks::BUYERS_STAMP ][0]['at'] -= 3600; // An hour on.
}
check( 'a shop without buyer data, 240 notices over a day (10 an hour): 24 queries, one an hour', $queries, 24 );

echo "\nAN ORDER IMPORTED CLEARS THE SHOP'S \"NONE\"\n" . str_repeat( '=', 110 ) . "\n";

shop( 'hpos' );
website_order( 331 );
post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) );
buyer_order( 332, 'bob_buyer' ); // The order import, an hour later.
TCGiant_Sync_Webhooks::buyer_saved();
check( 'the import\'s call: the "none" gone', array_key_exists( TCGiant_Sync_Webhooks::BUYERS_STAMP, $TRANSIENTS ), false );
check( '  the next notice for that buyer: asked, found, removed', array( post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) ), personal_left( 332 ) ), array( array( 200, 'success', 3, 2, 1 ), array() ) );
$stamp = $TRANSIENTS[ TCGiant_Sync_Webhooks::BUYERS_STAMP ];
TCGiant_Sync_Webhooks::buyer_saved();
check( 'a shop already known to hold buyers: the import changes nothing', $TRANSIENTS[ TCGiant_Sync_Webhooks::BUYERS_STAMP ], $stamp );
shop( 'hpos' );
TCGiant_Sync_Webhooks::buyer_saved();
check( '  nor where nothing was asked yet', $TRANSIENTS, array() );

$ORD = str_replace( "\r\n", "\n", (string) file_get_contents( $ROOT . '/includes/class-tcgiant-sync-orders.php' ) );
$at  = strpos( $ORD, "\$wc_order->update_meta_data( '_ebay_buyer_user_id', \$buyer_email );" );
$sv  = false === $at ? false : strpos( $ORD, "\t\t\t\$wc_order->save();\n", $at );
check( 'the order import calls it once, right after it saves the order with the buyer\'s name', array( substr_count( $ORD, 'TCGiant_Sync_Webhooks::buyer_saved();' ), false !== $sv && false !== strpos( substr( $ORD, $sv, 400 ), "if ( class_exists( 'TCGiant_Sync_Webhooks' ) ) {\n\t\t\t\tTCGiant_Sync_Webhooks::buyer_saved();\n\t\t\t}" ) ), array( 1, true ) );

echo "\nTWO NOTICES A SECOND APART: BOTH HANDLED (BEFORE 3.48.0 THE SECOND WAS DROPPED)\n" . str_repeat( '=', 110 ) . "\n";

foreach ( array( 'hpos', 'posts' ) as $store ) {
	shop( $store );
	buyer_order( 401, 'alice' );
	buyer_order( 402, 'bob_buyer' );
	$a     = post( ebay_notice( 'alice', 'AAA' ) );
	$SHIFT = 1;
	$b     = post( ebay_notice( 'bob_buyer', 'BBB' ) );
	check( "$store: alice, then bob_buyer a second later: both removed", array( $a[1], $b[1], personal_left( 401 ), personal_left( 402 ) ), array( 'success', 'success', array(), array() ) );
	check( "$store:   two lines each", $LOG, array_merge( lines_for( array( 401 ) ), lines_for( array( 402 ) ) ) );
}

echo "\nTHE SAME USER TWICE: DEDUPED\n" . str_repeat( '=', 110 ) . "\n";

foreach ( array( 'hpos', 'posts' ) as $store ) {
	shop( $store );
	buyer_order( 501, 'bob_buyer' );
	post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) );
	$notes = $NOTES[501];
	$saves = $SAVES;
	check( "$store: eBay sends it again: one query, nothing found - the name is gone", post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) ), array( 200, 'no_match', 1, 0, 0 ) );
	check( "$store:   no second note, save or line", array( $NOTES[501] === $notes, $SAVES === $saves, count( $LOG ) ), array( true, true, 2 ) );
	check( "$store:   the user marked handled for five minutes, by a hash - the names are not kept", array( count( preg_grep( '/^tcgiant_sync_mad_done_[0-9a-f]{32}$/', array_keys( $TRANSIENTS ) ) ), strpos( json_encode( array_keys( $TRANSIENTS ) ), 'bob' ), $TRANSIENTS[ TCGiant_Sync_Webhooks::DEDUPE_PREFIX . md5( 'bob_buyer|Q7xK2mPz9Ab' ) ][1] - $BASE ), array( 1, false, 300 ) );
}

// A copy arriving while the first is being handled: eBay sends a notice
// again until it is answered.
foreach ( array( 'hpos', 'posts' ) as $store ) {
	shop( $store );
	buyer_order( 511, 'bob_buyer' );
	buyer_order( 512, 'bob_buyer' );
	$copy = array();
	$LISTENERS['woocommerce_privacy_before_remove_order_personal_data'][] = function ( $order ) use ( &$copy ) {
		if ( ! $copy ) {
			$copy = post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) );
		}
	};
	$first = post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) );
	check( "$store: the copy, mid-way: the user's query finds the order, and it is skipped - nothing loaded", $copy, array( 200, 'duplicate', 1, 1, 0 ) );
	check( "$store:   the first goes on: both orders done, its two lines, each order saved twice (its details, then the name)", array( $first[1], personal_left( 511 ), personal_left( 512 ), $LOG, array_count_values( $SAVES ) ), array( 'success', array(), array(), lines_for( array( 511, 512 ) ), array( 511 => 2, 512 => 2 ) ) );
}

// The mark lasts five minutes: an order of the same buyer's imported meanwhile.
shop( 'hpos' );
buyer_order( 521, 'bob_buyer' );
post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) );
buyer_order( 522, 'bob_buyer' );
$SHIFT = 299;
check( '4 minutes 59 seconds on, the same user: skipped', post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) ), array( 200, 'duplicate', 1, 1, 0 ) );
$SHIFT = 300;
check( '5 minutes on: handled', array( post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) ), personal_left( 522 ) ), array( array( 200, 'success', 2, 1, 1 ), array() ) );
check( '  another user meanwhile was never held up', true, true );
shop( 'hpos' );
buyer_order( 531, 'alice' );
buyer_order( 532, 'bob_buyer' );
post( ebay_notice( 'alice', 'AAA' ) );
check( '  - alice, then bob_buyer straight after: handled', post( ebay_notice( 'bob_buyer', 'BBB' ) ), array( 200, 'success', 2, 1, 1 ) );
buyer_order( 533, 'alice' );
check( '  - and the same username with another userId is another notice: not skipped', array( post( ebay_notice( 'alice', 'AAA2' ) ), personal_left( 533 ) ), array( array( 200, 'success', 2, 1, 1 ), array() ) );

echo "\nWHEN IT CANNOT BE DONE: SAID, ANSWERED 500, AND NOT MARKED HANDLED\n" . str_repeat( '=', 110 ) . "\n";

foreach ( array( 'hpos', 'posts' ) as $store ) {
	shop( $store );
	buyer_order( 611, 'bob_buyer' );
	buyer_order( 612, 'bob_buyer' );
	buyer_order( 613, 'bob_buyer' );
	$FAIL_SAVE = array( 612 );
	check( "$store: one order's save fails: the others done, 500", array( post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) ), personal_left( 611 ), personal_left( 613 ), personal_left( 612 ) !== array() ), array( array( 500, 'scrub_failed', 3, 2, 3 ), array(), array(), true ) );
	check( "$store:   the orders named first; then an error: the count, the orders done and the one not, never the buyer nor the error's words", array( count( $LOG ), $LOG[0], $LOG[1][0], $LOG[1][1] ), array( 2, lines_for( array( 611, 612, 613 ) )[0], 'error', 'eBay Deletion: an eBay buyer closed their eBay account, so their personal data was removed from 2 of 3 order(s), WC Order #611, #613. The items, totals, status and eBay order IDs are kept. It could not be removed from WC Order #612 (RuntimeException) now: it is tried again in a few minutes, and named here again if it still cannot be.' ) );
	check( "$store:   the order not done kept for the resume, scheduled in ten minutes", array( array_values( left() ), $SCHEDULED[0][0] - time() >= 599, $SCHEDULED[0][1], $SCHEDULED[0][3] ), array( array( array( 'phase' => 'erase', 'ids' => array( 612 ), 'tries' => 0 ) ), true, 'tcgiant_sync_mad_resume', 'tcgiant_sync_orders' ) );
	$marked    = count( preg_grep( '/^tcgiant_sync_mad_done_/', array_keys( $TRANSIENTS ) ) );
	$FAIL_SAVE = array();
	check( "$store:   not marked handled: a copy of the notice tries again, and finishes it", array( $marked, post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) ), personal_left( 612 ) ), array( 0, array( 200, 'success', 2, 1, 1 ), array() ) );
}
shop( 'hpos' );
buyer_order( 621, 'bob_buyer' );
$FAIL_SAVE = array( 621 );
check( 'every order\'s save fails: 500, and the line says so', array( post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) )[0], $LOG[1][1] ), array( 500, 'eBay Deletion: an eBay buyer closed their eBay account, so their personal data was removed from 0 of 1 order(s). The items, totals, status and eBay order IDs are kept. It could not be removed from WC Order #621 (RuntimeException) now: it is tried again in a few minutes, and named here again if it still cannot be.' ) );
$FAIL_SAVE = array();
$SHIFT     = 600;
check( '  ten minutes on, the resume: done', array( null !== run_resume(), personal_left( 621 ), left(), $SCHEDULED, end( $LOG ) ), array( true, array(), array(), array(), array( 'warning', 'eBay Deletion: the earlier removal is finished: personal data removed from 1 of 1 order(s), WC Order #621.' ) ) );
shop( 'hpos' );
buyer_order( 622, 'bob_buyer' );
$FAIL_SAVE = array( 622 );
post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) );
for ( $try = 1; $try <= 3; $try++ ) {
	$SHIFT += 600;
	run_resume();
}
$tries = array_values( left() )[0]['tries'] ?? null;
$SHIFT += 600;
run_resume();
check( '  an order that cannot be done: three resumes, then the shop told, by order ID, and the resumes stop', array( $tries, left(), $SCHEDULED, end( $LOG ) ), array( 3, array(), array(), array( 'error', 'eBay Deletion: an earlier removal could not be finished: the personal data of WC Order #622 is still there. Remove it by hand (the order\'s billing and shipping details and notes).' ) ) );

echo "\nEBAY'S PORTAL TEST: ANSWERED AND SAID, NEVER LOOKED UP (FIX ROUND 1, M1)\n" . str_repeat( '=', 110 ) . "\n";

check( 'eBay\'s test user: the userId eBay\'s page shows masked as "********SJC"', array( TCGiant_Sync_Webhooks::TEST_USER_ID, preg_match( '/^.{8}SJC$/', TCGiant_Sync_Webhooks::TEST_USER_ID ) ), array( 'ma8vp1jySJC', 1 ) );
foreach ( array( 'hpos', 'posts' ) as $store ) {
	shop( $store );
	buyer_order( 241, 'test_user' );
	$before = everything( 241 );
	check( "$store: eBay's test notice (test_user, ma8vp1jySJC) on a shop with a buyer called test_user: 200, no query, no option read", post( ebay_notice( 'test_user', 'ma8vp1jySJC' ) ), array( 200, 'acknowledged', 0, 0, 0 ) );
	check( "$store:   the order untouched, nothing written, one warning that shows the payload arrived whole", array( everything( 241 ) === $before, $WRITES, $LOG ), array( true, array(), array( array( 'warning', 'eBay Deletion: eBay\'s test deletion notice reached this shop (username test_user, user ID ma8vp1jySJC); nothing was removed.' ) ) ) );
	check( "$store: a real notice for test_user, another userId: found and removed", array( post( ebay_notice( 'test_user', 'R3alUs3r1D9' ) ), false !== strpos( everything( 241 ), 'test_user' ), personal_left( 241 ) ), array( array( 200, 'success', 3, 2, 1 ), false, array() ) );
}
shop( 'hpos' );
check( 'the test userId in both fields (the six countries\' developers): the same', array( post( ebay_notice( 'ma8vp1jySJC', 'ma8vp1jySJC' ) ), $LOG[0][1] ), array( array( 200, 'acknowledged', 0, 0, 0 ), 'eBay Deletion: eBay\'s test deletion notice reached this shop (username ma8vp1jySJC, user ID ma8vp1jySJC); nothing was removed.' ) );
check( '  the userId alone; a long username cut to 64 characters', array( post( ebay_notice( null, 'ma8vp1jySJC' ) ), $LOG[1][1], post( ebay_notice( str_repeat( 'x', 100 ), 'ma8vp1jySJC' ) ), $LOG[2][1] ), array( array( 200, 'acknowledged', 0, 0, 0 ), 'eBay Deletion: eBay\'s test deletion notice reached this shop (username (none), user ID ma8vp1jySJC); nothing was removed.', array( 200, 'acknowledged', 0, 0, 0 ), 'eBay Deletion: eBay\'s test deletion notice reached this shop (username ' . str_repeat( 'x', 64 ) . ', user ID ma8vp1jySJC); nothing was removed.' ) );
check( '  test_user with no userId is a notice like any other: here, the day\'s check finding no buyer data', post( ebay_notice( 'test_user', null ) ), array( 200, 'no_match', 1, 1, 0 ) );

echo "\nA LARGE BUYER: THE ORDERS NAMED FIRST, ONE AT A TIME, COUNTED; A STOP PART-WAY SAID (FIX ROUND 1, M3)\n" . str_repeat( '=', 110 ) . "\n";

shop( 'hpos' );
$ids = range( 1001, 1060 );
foreach ( $ids as $id ) {
	buyer_order( $id, 'heavy_buyer' );
}
$res = post( ebay_notice( 'heavy_buyer', 'H3avyB4yer1' ) );
check( '60 orders of one buyer: all removed; three queries, each of IDs - never every order at once', array( $res, count( array_filter( $ids, function ( $id ) { return array() === personal_left( $id ); } ) ), array_column( $ORDER_QUERIES, 'return' ) ), array( array( 200, 'success', 3, 2, 60 ), 60, array( 'ids', 'ids', 'ids' ) ) );
check( '  each loaded on its own, twice (checked, then removed); the time limit raised once, to 300 s', array( array_values( array_unique( array_count_values( $LOADED ) ) ), $TIME_LIMITS ), array( array( 2 ), array( 300 ) ) );
$l = lines_for( $ids );
check( '  the lines: the 60 named before the first, 25 and 50 handled on the way, 60 of 60 after', $LOG, array( $l[0], array( 'warning', 'eBay Deletion: 25 of 60 orders handled so far.' ), array( 'warning', 'eBay Deletion: 50 of 60 orders handled so far.' ), $l[1] ) );
$under_way = new ReflectionProperty( 'TCGiant_Sync_Webhooks', 'progress' );
$under_way->setAccessible( true );
TCGiant_Sync_Webhooks::stopped_midway();
check( '  finished, nothing is left under way: the shutdown says nothing', array( $under_way->getValue(), count( $LOG ) ), array( null, 4 ) );
shop( 'posts' );
foreach ( range( 1101, 1125 ) as $id ) {
	buyer_order( $id, 'heavy_buyer' );
}
post( ebay_notice( 'heavy_buyer', 'H3avyB4yer1' ) );
check( '  25 orders: the two lines only', $LOG, lines_for( range( 1101, 1125 ) ) );

list( $got, $out ) = stop_child( 2001, 60, 'save', 2040, 1, false );
$all  = range( 2001, 2060 );
$done = range( 2001, 2039 );
check( 'a request stopped in the first save of the 40th of 60 orders (exit, as PHP\'s time limit would): it ended there', array( $got['STOPPED'] ?? null, $out ), array( true, array() ) );
check( '  every order named before the first was touched; 25 of 60 said on the way', array_slice( $got['LOG'] ?? array(), 0, 2 ), array( lines_for( $all )[0], array( 'warning', 'eBay Deletion: 25 of 60 orders handled so far.' ) ) );
check( '  the stop, written straight to the file: the 39 done, the one in hand, the 20 not started', array( $got['LOG'][2] ?? null, end( $got['NOW'] ) ), array( array( 'error', 'eBay Deletion: the request stopped part-way, after 39 of 60 order(s) (WC Order #' . implode( ', #', $done ) . '). WC Order #2040 was being erased: its details and notes may be partly gone; it still holds the buyer\'s eBay name. Not started: WC Order #' . implode( ', #', range( 2041, 2060 ) ) . '. A resume finishes the rest in a few minutes.' ), $got['LOG'][2][1] ?? null ) );
load_state( $got );
check( '  39 removed, the rest kept; the orders left kept for the resume, IDs only, not autoloaded; the user\'s mark taken off', array( array_values( array_filter( $all, function ( $id ) { return array() === personal_left( $id ); } ) ), array_values( left() ), preg_grep( '/^tcgiant_sync_mad_done_/', array_keys( $TRANSIENTS ) ) ), array( $done, array( array( 'phase' => 'erase', 'ids' => range( 2040, 2060 ), 'tries' => 0 ) ), array() ) );
$SHIFT += 600;
$LOG    = array();
check( '  ten minutes on, Action Scheduler runs the resume: the 21 finished', array( null !== run_resume(), count( array_filter( $all, function ( $id ) { return array() === personal_left( $id ); } ) ), left(), $SCHEDULED ), array( true, 60, array(), array() ) );
check( '  its lines: the orders left, then the count', array( $LOG[0], end( $LOG ) ), array( array( 'warning', 'eBay Deletion: finishing an earlier removal that stopped part-way: 21 order(s) left, WC Order #' . implode( ', #', range( 2040, 2060 ) ) . '.' ), array( 'warning', 'eBay Deletion: the earlier removal is finished: personal data removed from 21 of 21 order(s), WC Order #' . implode( ', #', range( 2040, 2060 ) ) . '.' ) ) );

echo "\nA REMOVAL THAT DIES PART-WAY IS FINISHED LATER, NEVER LEFT HALF-ERASED (FIX ROUND 2, R2-M1)\n" . str_repeat( '=', 110 ) . "\n";

$heavy = 'eBay Deletion: an eBay buyer closed their eBay account: removing their personal data from 3 order(s), WC Order #301, #302, #303.';
list( $got ) = stop_child( 301, 3, 'note', 302, 2, true );
check( 'stopped among #302\'s notes, WordPress\'s fatal-error handler ending the request first: no stop line, the first line only', array( $got['STOPPED'] ?? null, $got['LOG'] ?? null ), array( true, array( array( 'warning', $heavy ) ) ) );
load_state( $got );
check( '  #301 done; #302 half-way - its details gone, a note naming the buyer left - but still holding the buyer\'s name, so still found', array( personal_left( 301 ), $DB[302]['props']['billing_first_name'], in_array( 'bob', array(), true ) || false !== strpos( json_encode( $NOTES[302] ), 'heavy_buyer' ), $DB[302]['meta']['_ebay_buyer_user_id'] ?? null, personal_left( 303 ) !== array() ), array( array(), '[deleted]', true, 'heavy_buyer', true ) );
check( '  the mark left (nothing took it off), the orders left kept, the resume waiting', array( count( preg_grep( '/^tcgiant_sync_mad_done_/', array_keys( $TRANSIENTS ) ) ), array_column( array_values( left() ), 'ids' ), count( $SCHEDULED ) ), array( 1, array( array( 302, 303 ) ), 1 ) );
$LOG = array();
check( '  a repeat of the notice within the five minutes: skipped by the mark', post( ebay_notice( 'heavy_buyer', 'H3avyB4yer1' ) ), array( 200, 'duplicate', 1, 1, 0 ) );
$SHIFT += 600;
run_resume();
check( '  the resume, the mark no matter: #302 finished - its last note naming the buyer gone - and #303', array( personal_left( 302 ), array_values( $NOTES[302] ), personal_left( 303 ), left(), $SCHEDULED ), array( array(), array( 'Personal data removed.', 'TCGiant Sync removed the buyer\'s personal data: eBay said the buyer closed their eBay account (eBay Marketplace Account Deletion). The items, totals, status and eBay order ID are kept.' ), array(), array(), array() ) );

list( $got ) = stop_child( 301, 3, 'save', 302, 2, true );
load_state( $got );
check( 'stopped in #302\'s last save - the buyer\'s name - WordPress\'s handler first: its details and notes gone, the name still there, so found', array( $got['STOPPED'] ?? null, $DB[302]['props']['billing_email'], count( $NOTES[302] ), $DB[302]['meta']['_ebay_buyer_user_id'] ?? null ), array( true, 'deleted@site.invalid', 2, 'heavy_buyer' ) );
$SHIFT += 600;
run_resume();
check( '  the resume finishes it and #303', array( personal_left( 302 ), personal_left( 303 ), array_key_exists( '_ebay_buyer_user_id', $DB[302]['meta'] ), left() ), array( array(), array(), false, array() ) );

list( $got ) = stop_child( 301, 3, 'load', 0, 2, true );
load_state( $got );
check( 'stopped while it checked the candidates (the 2nd load), WordPress\'s handler first: nothing removed, nothing said yet; the candidates kept', array( $got['STOPPED'] ?? null, $LOG, personal_left( 301 ) !== array(), array_values( left() ) ), array( true, array(), true, array( array( 'phase' => 'check', 'ids' => array( 301, 302, 303 ), 'tries' => 0 ) ) ) );
$SHIFT += 600;
run_resume();
check( '  the resume cannot tell them from their IDs: it names them for the shop, and removes nothing', array( $LOG, left(), $SCHEDULED, personal_left( 302 ) !== array() ), array( array( array( 'error', 'eBay Deletion: an earlier removal stopped while it checked WC Order #301, #302, #303 against an eBay account deletion notice; which of them were the closed account\'s cannot be told from their IDs (the names are never kept), so nothing was removed from them. Check them by hand.' ) ), array(), array(), true ) );
list( $got ) = stop_child( 301, 3, 'load', 0, 2, true );
load_state( $got );
$SHIFT += 301;
check( '  - or, the mark gone, the notice again before the resume: done whole, and the resume taken off', array( post( ebay_notice( 'heavy_buyer', 'H3avyB4yer1' ) ), personal_left( 301 ), personal_left( 302 ), personal_left( 303 ), left(), $SCHEDULED ), array( array( 200, 'success', 2, 1, 3 ), array(), array(), array(), array(), array() ) );
list( $got ) = stop_child( 301, 3, 'load', 0, 2, false );
check( 'stopped while checking, no WordPress handler: the stop line says so', $got['LOG'] ?? null, array( array( 'error', 'eBay Deletion: the request stopped while it checked WC Order #301, #302, #303 against an eBay account deletion notice; nothing was removed. The resume in a few minutes names them.' ) ) );

// A repeat of the notice during the resume.
list( $got ) = stop_child( 301, 3, 'save', 302, 1, false );
load_state( $got );
$SHIFT += 600;
$repeat = array();
$LISTENERS['woocommerce_privacy_before_remove_order_personal_data'][] = function () use ( &$repeat ) {
	if ( ! $repeat ) {
		$repeat = post( ebay_notice( 'heavy_buyer', 'H3avyB4yer1' ) );
	}
};
run_resume();
check( 'a repeat of the notice while the resume runs: it does what is left, and the resume finds it done', array( $repeat, personal_left( 301 ), personal_left( 302 ), personal_left( 303 ), array_key_exists( '_ebay_buyer_user_id', $DB[302]['meta'] ), left(), $SCHEDULED ), array( array( 200, 'success', 3, 2, 2 ), array(), array(), array(), false, array(), array() ) );
check( '  the resume\'s last line says #303 was done already', end( $LOG ), array( 'warning', 'eBay Deletion: the earlier removal is finished: personal data removed from 1 of 2 order(s), WC Order #302; WC Order #303 had been done already.' ) );

shop( 'hpos' );
$ids = range( 3001, 4000 );
foreach ( $ids as $id ) {
	buyer_order( $id, 'heavy_buyer' );
}
$res = post( ebay_notice( 'heavy_buyer', 'H3avyB4yer1' ) );
check( '1,000 orders of one buyer: all removed, three queries of IDs, the time limit raised once', array( $res, count( array_filter( $ids, function ( $id ) { return array() === personal_left( $id ); } ) ), array_column( $ORDER_QUERIES, 'return' ), $TIME_LIMITS ), array( array( 200, 'success', 3, 2, 1000 ), 1000, array( 'ids', 'ids', 'ids' ), array( 300 ) ) );
check( '  41 lines (the orders, 39 on the way, the count), each straight to the file and in WooCommerce\'s log; nothing left, no resume waiting', array( count( $LOG ), count( $NOW ), count( $WC_LOG ), left(), $SCHEDULED ), array( 41, 41, 41, array(), array() ) );

echo "\nTHE RECORD WHATEVER THE LOG DETAIL; THE LOOKUP FAILING; A STALE ERROR (FIX ROUND 2)\n" . str_repeat( '=', 110 ) . "\n";

shop( 'posts' );
$SETTINGS['log_level'] = 'error';
buyer_order( 801, 'bob_buyer' );
buyer_order( 802, 'Bob_Buyer' );
post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ) );
post( ebay_notice( 'test_user', 'ma8vp1jySJC' ) );
check( 'Log Detail "Errors only": the near-miss, the removal\'s two lines and the portal test still written, and in WooCommerce\'s log', array( array_column( $LOG, 0 ), count( $NOW ), count( $WC_LOG ) ), array( array( 'warning', 'warning', 'warning', 'warning' ), 4, 4 ) );
$SETTINGS = array( 'log_level' => 'error' );
$LOG      = array();
post( ebay_notice( 'bob_buyer', 'Q7xK2mPz9Ab' ), array( 'sig' => 'x' ) );
check( '  - where the logger\'s own filter holds: the not_configured warning, which is not the record', $LOG, array() );

foreach ( array( 'hpos', 'posts' ) as $store ) {
	shop( $store );
	buyer_order( 811, 'carol' );
	post( ebay_notice( 'carol_x', 'CX' ) );
	$LOG      = array();
	$DB_ERROR = true;
	check( "$store: the buyer's own lookup fails: 500, one error line naming nothing, no mark", array( post( ebay_notice( 'carol', 'C4r0lID0001' ) ), $LOG, count( preg_grep( '/^tcgiant_sync_mad_done_/', array_keys( $TRANSIENTS ) ) ), personal_left( 811 ) !== array() ), array( array( 500, 'lookup_failed', 1, 0, 0 ), array( array( 'error', 'eBay Deletion: an eBay account deletion notice could not be checked: the database answered the lookup with an error, so nothing was removed. The relay counts the notice as refused.' ) ), 0, true ) );
	check( "$store:   in WooCommerce's log, as an error", end( $WC_LOG ), array( 'error', $LOG[0][1], 'tcgiant-sync' ) );
	$LOG      = array();
	$DB_ERROR = 'all';
	check( "$store:   the lookup of every order fails: the same, the mark taken off, nothing kept", array( post( ebay_notice( 'carol', 'C4r0lID0001' ) ), $LOG[0][0], count( preg_grep( '/^tcgiant_sync_mad_done_/', array_keys( $TRANSIENTS ) ) ), left(), $SCHEDULED ), array( array( 500, 'lookup_failed', 2, 1, 0 ), 'error', 0, array(), array() ) );
	check( "$store:   the next notice goes through", post( ebay_notice( 'carol', 'C4r0lID0001' ) ), array( 200, 'success', 2, 1, 1 ) );
}

shop( 'posts' );
website_order( 821 );
$wpdb->last_error = 'an earlier query\'s error';
$QUERY_CACHED     = true;
check( 'an earlier query\'s error left on $wpdb, the day\'s check answered from WordPress\'s query cache: cleared first, so "none" is kept', array( post( ebay_notice( 'a', 'b' ) ), $TRANSIENTS[ TCGiant_Sync_Webhooks::BUYERS_STAMP ][0]['has'] ?? null ), array( array( 200, 'no_match', 1, 1, 0 ), 0 ) );
shop( 'posts' );
buyer_order( 822, 'dave' );
post( ebay_notice( 'x', 'y' ) );
$wpdb->last_error = 'an earlier query\'s error';
$QUERY_CACHED     = true;
check( '  and the buyer\'s own lookup, the same: not a failure', post( ebay_notice( 'dave', 'D4veID00001' ) ), array( 200, 'success', 2, 1, 1 ) );

echo "\nNOTHING SENT ANYWHERE, NO STATUS CHANGED, NO SQL OF ITS OWN\n" . str_repeat( '=', 110 ) . "\n";

check( 'the handler names no eBay call, no request, no email, no status, no SQL of its own ($wpdb only for its last error)', array( substr_count( $SRC, 'TCGiant_Sync_API' ), substr_count( $SRC, 'wp_remote_' ), substr_count( $SRC, 'wp_mail' ), substr_count( $SRC, 'set_status' ), preg_match_all( '/\$wpdb->(?!last_error)/', $SRC ), substr_count( $SRC, '$wpdb->last_error' ) ), array( 0, 0, 0, 0, 0, 4 ) );

printf( "\n  %d passed, %d failed\n\n", $pass, $fail );
exit( $fail > 0 ? 1 : 0 );
