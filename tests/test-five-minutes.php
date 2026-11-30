<?php
/**
 * Harness: "Every 5 minutes" (3.49.0) - an Auto-Sync Interval for paid
 * plans.
 *
 * eBay sales reached the website only at the Auto-Sync Interval, 15 minutes
 * at the fastest, and order import ran every 15 minutes whatever it said. A
 * paid shop may now choose every 5 minutes: the scheduled sync (the delta,
 * and order sync with its sale checks) runs every 5, and order import with
 * it. On the free plan the option is shown, not offered, and a saved one
 * runs every 15. Near the day's 80% ceiling for every shop together it
 * slows to 15 by itself, says so once, and comes back once the calls are
 * clear or the UTC day has turned. A move between 5 and 15 keeps each
 * event's next run, and leaves one event. At 5 an order run never meets the
 * next; the delta's own guards, and the stall rules, hold as they are. Every
 * other interval schedules and asks eBay exactly as before.
 *
 * The world is tests/test-push-switch.php's, taken as it stands up to its
 * first case (the real cron, orders, importer, inventory, admin, telemetry
 * and API down to the HTTP call), with WP-Cron played as WordPress keeps it
 * - each event's schedule and interval, a schedule it does not know refused,
 * wp-cron.php's reschedule before a run - the plan answered by $W['pro'],
 * and the database's suppress_errors().
 *
 * @package TCGiant_Sync
 */

// --- The world: tests/test-push-switch.php's, up to its first case -------------

$WORLD_SRC = (string) file_get_contents( __DIR__ . '/test-push-switch.php' );
$WORLD_CUT = strpos( $WORLD_SRC, 'echo "' . chr( 92 ) . 'nTHE SWITCH ITSELF' );
$WORLD_SWAPS = array(
	// WP-Cron, played below as WordPress keeps it.
	"function wp_next_scheduled( \$hook, \$args = array() ) { return \$GLOBALS['W']['cron'][ \$hook ] ?? false; }\n" => '',
	"function wp_get_schedule( \$hook, \$args = array() ) { return isset( \$GLOBALS['W']['cron'][ \$hook ] ) ? 'tcgiant_hourly' : false; }\n" => '',
	"function wp_schedule_event( \$when, \$recurrence, \$hook, \$args = array() ) { \$GLOBALS['W']['cron'][ \$hook ] = (int) \$when; return true; }\n" => '',
	"function wp_clear_scheduled_hook( \$hook, \$args = array() ) { unset( \$GLOBALS['W']['cron'][ \$hook ] ); \$GLOBALS['W']['cleared'][] = \$hook; return 0; }\n" => '',
	"function wp_schedule_single_event( \$when, \$hook, \$args = array() ) { \$GLOBALS['W']['cron'][ \$hook ] = (int) \$when; return true; }\n" => '',
	// The plan: paid unless $W['pro'] says not.
	"\tpublic function get_status_for_ui() { return array( 'is_pro' => true, 'upgrade_url' => 'https://tcgiant.example/pro', 'variant' => 'annual' ); }\n" => "\tpublic function get_status_for_ui() { return array( 'is_pro' => \$this->is_pro(), 'upgrade_url' => 'https://tcgiant.example/pro', 'variant' => 'annual' ); }\n\tpublic function is_pro() { return false !== ( \$GLOBALS['W']['pro'] ?? true ); }\n",
	// wpdb's own, which the hold asks.
	"\tpublic function delete() { return 0; }\n" => "\tpublic function delete() { return 0; }\n\tpublic function suppress_errors( \$suppress = true ) { return false; }\n",
);
$WORLD_OK = false !== $WORLD_CUT;
if ( $WORLD_OK ) {
	$WORLD_SRC = substr( $WORLD_SRC, 0, $WORLD_CUT );
	foreach ( $WORLD_SWAPS as $tcg_from => $tcg_to ) {
		$WORLD_OK = $WORLD_OK && 1 === substr_count( $WORLD_SRC, $tcg_from );
		$WORLD_SRC = str_replace( $tcg_from, $tcg_to, $WORLD_SRC );
	}
}
if ( ! $WORLD_OK ) {
	echo "the world of tests/test-push-switch.php is not as this harness takes it\n\n  0 passed, 1 failed\n";
	exit( 1 );
}
$WORLD_SRC = str_replace( '__DIR__', var_export( __DIR__, true ), $WORLD_SRC );
eval( '?>' . $WORLD_SRC );
unset( $WORLD_SRC );

if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir() { return array( 'basedir' => sys_get_temp_dir() ); }
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $p ) { return rtrim( (string) $p, '/' . chr( 92 ) ) . '/'; }
}
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $p ) { return rtrim( (string) $p, '/' . chr( 92 ) ); }
}
if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	function wp_generate_uuid4() { return bin2hex( random_bytes( 16 ) ); }
}

// --- WP-Cron, as WordPress keeps it ------------------------------------------------

/** wp_get_schedules(): WordPress's own and the cron_schedules filter's. */
function wp_get_schedules() {
	return array_merge( array(
		'hourly'     => array( 'interval' => HOUR_IN_SECONDS, 'display' => 'Once Hourly' ),
		'twicedaily' => array( 'interval' => 12 * HOUR_IN_SECONDS, 'display' => 'Twice Daily' ),
		'daily'      => array( 'interval' => DAY_IN_SECONDS, 'display' => 'Once Daily' ),
		'weekly'     => array( 'interval' => WEEK_IN_SECONDS, 'display' => 'Once Weekly' ),
	), (array) apply_filters( 'cron_schedules', array() ) );
}
/** A recurring event: refused, as WordPress refuses it, for a schedule it does not know. */
function wp_schedule_event( $when, $recurrence, $hook, $args = array() ) {
	$schedules = wp_get_schedules();
	if ( ! isset( $schedules[ $recurrence ] ) ) {
		$GLOBALS['W']['refused'][] = array( $hook, $recurrence );
		return false;
	}
	$GLOBALS['W']['cron'][] = array( 'hook' => $hook, 'when' => (int) $when, 'schedule' => $recurrence, 'interval' => (int) $schedules[ $recurrence ]['interval'] );
	return true;
}
function wp_schedule_single_event( $when, $hook, $args = array() ) {
	$GLOBALS['W']['cron'][] = array( 'hook' => $hook, 'when' => (int) $when, 'schedule' => false, 'interval' => 0 );
	return true;
}
/** A hook's events, the next first. */
function hook_events( $hook ) {
	$out = array_values( array_filter( $GLOBALS['W']['cron'], function ( $e ) use ( $hook ) { return $e['hook'] === $hook; } ) );
	usort( $out, function ( $a, $b ) { return $a['when'] <=> $b['when']; } );
	return $out;
}
function wp_next_scheduled( $hook, $args = array() ) { $e = hook_events( $hook ); return $e ? $e[0]['when'] : false; }
function wp_get_schedule( $hook, $args = array() ) { $e = hook_events( $hook ); return $e ? $e[0]['schedule'] : false; }
function wp_clear_scheduled_hook( $hook, $args = array() ) {
	$n = count( hook_events( $hook ) );
	$GLOBALS['W']['cron'] = array_values( array_filter( $GLOBALS['W']['cron'], function ( $e ) use ( $hook ) { return $e['hook'] !== $hook; } ) );
	$GLOBALS['W']['cleared'][] = $hook;
	return $n;
}
/**
 * wp-cron.php: each event due now, rescheduled first as
 * wp_reschedule_event() does (its interval on from now), then run.
 */
function cron_run( array $only = array() ) {
	$now = time();
	$ran = array();
	foreach ( $GLOBALS['W']['cron'] as $i => $e ) {
		if ( $e['when'] > $now || ( $only && ! in_array( $e['hook'], $only, true ) ) ) {
			continue;
		}
		unset( $GLOBALS['W']['cron'][ $i ] );
		if ( false !== $e['schedule'] ) {
			$GLOBALS['W']['cron'][] = array_merge( $e, array( 'when' => $now + $e['interval'] ) );
		}
		$ran[] = $e['hook'];
	}
	$GLOBALS['W']['cron'] = array_values( $GLOBALS['W']['cron'] );
	foreach ( $ran as $hook ) {
		do_action( $hook );
	}
	return $ran;
}

// --- The plugin, as WordPress loads it ---------------------------------------------

const POLL   = 'tcgiant_sync_poll_ebay_cron';
const ORDERS = 'tcgiant_sync_import_orders';
const FIVE   = 'tcgiant_5mins';
const LOCK   = 'tcgiant_sync.lock';

$CRON_OBJ   = TCGiant_Sync_Cron::instance();       // cron_schedules, the poll's two callbacks
$ORDERS_OBJ = TCGiant_Sync_Orders::instance();     // order import's callback
TCGiant_Sync_Telemetry::instance();                // the ping that rides the poll

/** A shop with these settings, on a paid plan unless told not; nothing scheduled, nothing held. */
function shop( array $settings = array(), $pro = true ) {
	fresh_shop( $settings );
	$GLOBALS['W']['pro']     = $pro;
	$GLOBALS['W']['refused'] = array();
	$GLOBALS['W']['context'] = 'cron';
	$GLOBALS['W']['row_reads'] = array();
	@unlink( sys_get_temp_dir() . DIRECTORY_SEPARATOR . LOCK );
}
/** What a request's init does: the sync's schedule, then order import's. */
function a_request() {
	$GLOBALS['CRON_OBJ']->schedule_events();
	$GLOBALS['ORDERS_OBJ']->schedule_cron();
}
/** The two events' schedules and how many of each there are. */
function ours() {
	return array(
		POLL   => array( wp_get_schedule( POLL ), count( hook_events( POLL ) ) ),
		ORDERS => array( wp_get_schedule( ORDERS ), count( hook_events( ORDERS ) ) ),
	);
}
/** Put an event at $when, as an earlier request left it. */
function scheduled( $hook, $schedule, $when ) {
	wp_clear_scheduled_hook( $hook );
	wp_schedule_event( $when, $schedule, $hook );
	$GLOBALS['W']['cleared'] = array();
}
/** The Trading calls on the wire (the ones the day's budget counts). */
function trading() { return array_values( array_filter( calls(), function ( $c ) { return false === strpos( $c, ' ' ); } ) ); }
/** The delta position: a complete delta whose window ended $ago seconds ago. */
function delta_done_ago( $ago ) {
	update_option( TCGiant_Sync_Importer::STATE_OPTION, array( 'status' => 'complete', 'sync_mode' => 'delta', 'last_successful_sync_at' => gmdate( 'Y-m-d\TH:i:s.000\Z', time() - $ago ), 'last_activity_ts' => time() - $ago ) );
}
/** One tick of the sync's event, as wp-cron.php runs it, then Action Scheduler's queue; minutes since the last, by the rate limit. */
function poll_tick() {
	delete_transient( 'tcgiant_sync_last_cron_run' );
	do_action( POLL );
	run_queue();
	run_queue();
}
/** The relay's figures for today: $calls of every shop's, of $limit, given $age seconds ago. */
function fleet( $calls, $limit = 50000, $age = 60, array $more = array() ) {
	set_transient( 'tcgiant_relay_budget_' . gmdate( 'Y-m-d' ), array_merge( array( 'remaining' => max( 0, $limit - $calls ), 'global_calls' => $calls, 'daily_limit' => $limit, 'updated_at' => time() - $age, 'local_calls' => 0 ), $more ), DAY_IN_SECONDS );
}
function slowed() { return get_option( TCGiant_Sync_Cron::SLOWED_OPTION, null ); }
/** A hold's row, as the database holds it. */
function hold_row( $run ) { return $GLOBALS['W']['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . $run ] ?? null; }
/** The holds this request took, read from the class. */
function hold_list() {
	$p = new ReflectionProperty( 'TCGiant_Sync_Cron', 'holds' );
	if ( PHP_VERSION_ID < 80100 ) {
		$p->setAccessible( true );
	}
	return $p;
}

// --- Children: a run PHP stops part way (fix round 1, review 1's M3) ---------------
//
// "child=exit" ends the request inside the run's GetOrders (as a time limit
// does); "child=memory" runs out of memory there. Neither reaches the run's
// finally. Each prints the hold's row as the run reads eBay and after every
// other shutdown function - so after the plugin's own - has run.
if ( isset( $argv[1] ) && in_array( $argv[1], array( 'child=exit', 'child=memory' ), true ) ) {
	$GLOBALS['tcg_child'] = $argv[1];
	shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
	register_shutdown_function( function () {
		register_shutdown_function( function () {
			echo 'CHILD after the request: ', json_encode( hold_row( 'orders' ) ), "\n";
		} );
	} );
	$W['on_call']['GetOrders'] = function () {
		echo 'CHILD while it reads eBay: ', json_encode( null !== hold_row( 'orders' ) ), "\n";
		$GLOBALS['harness_done'] = true;
		if ( 'child=exit' === $GLOBALS['tcg_child'] ) {
			exit( 0 );
		}
		ini_set( 'memory_limit', (string) ( memory_get_usage() + 4 * 1024 * 1024 ) );
		$GLOBALS['tcg_hog'] = str_repeat( 'x', 64 * 1024 * 1024 );
	};
	do_action( ORDERS );
	exit( 0 );
}

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nTHE OPTION: PAID PLANS, AND A FREE SITE WITH IT SAVED\n" . str_repeat( '=', 124 ) . "\n";

check( 'WP-Cron knows "Every 5 minutes": 300 seconds, as the plugin\'s other two', array( wp_get_schedules()[ FIVE ]['interval'] ?? null, wp_get_schedules()['tcgiant_15mins']['interval'] ?? null, wp_get_schedules()['tcgiant_hourly']['interval'] ?? null ), array( 300, 900, 3600 ) );
check( '  named in the constants the scheduler reads', array( TCGiant_Sync_Cron::FIVE_MINUTES, TCGiant_Sync_Cron::FIFTEEN_MINUTES ), array( FIVE, 'tcgiant_15mins' ) );

/** The Auto-Sync select's options as drawn: value => [label, selected, disabled]. */
function interval_options( $html ) {
	$dom = new DOMDocument();
	libxml_use_internal_errors( true );
	$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html );
	libxml_clear_errors();
	$out = array();
	$sel = $dom->getElementById( 'ebay_sync_interval' );
	if ( ! $sel ) {
		return $out;
	}
	foreach ( $sel->getElementsByTagName( 'option' ) as $o ) {
		$out[ $o->getAttribute( 'value' ) ] = array( trim( $o->textContent ), $o->hasAttribute( 'selected' ), $o->hasAttribute( 'disabled' ) );
	}
	return $out;
}

shop( array(), true );
$page = settings_page();
$opts = interval_options( $page );
check( 'paid: "Every 5 Minutes" offered, above "Every 15 Minutes"', array_keys( $opts ), array( 'disabled', FIVE, 'tcgiant_15mins', 'tcgiant_hourly', 'twicedaily', 'daily' ) );
check( '  not disabled, not chosen; hourly still the default', array( $opts[ FIVE ] ?? null, $opts['tcgiant_hourly'][1] ?? null ), array( array( 'Every 5 Minutes', false, false ), true ) );
check( '  the hint: paid plans, a real server cron, and the calls it costs', array(
	false !== strpos( $page, 'Every 5 Minutes, for paid plans, brings eBay sales here within about 5 minutes and imports eBay orders as often.' ),
	false !== strpos( $page, 'so a quiet site needs a real server cron, every 5 minutes, for it to happen.' ),
	false !== strpos( $page, 'It uses about 580 eBay calls a day, where Every 15 Minutes uses about 190' ),
	false !== strpos( $page, 'it runs every 15 minutes until they clear.' ),
), array( true, true, true, true ) );
check( '  the order import\'s hint says it follows', false !== strpos( $page, 'every 15 minutes (every 5 with Every 5 Minutes)' ), true );
check( '  no line about the free plan, nothing slowed', array( false !== strpos( $page, 'On the free plan it runs every 15 minutes.' ), false !== strpos( $page, 'Running every 15 minutes for now' ) ), array( false, false ) );

shop( array( 'sync_interval' => FIVE ), true );
$opts = interval_options( settings_page() );
check( 'paid, saved: chosen', array( $opts[ FIVE ] ?? null, $opts['tcgiant_hourly'][1] ?? null ), array( array( 'Every 5 Minutes', true, false ), false ) );

shop( array(), false );
$page = settings_page();
$opts = interval_options( $page );
check( 'free: shown, disabled, "(paid plans)"', $opts[ FIVE ] ?? null, array( 'Every 5 Minutes (paid plans)', false, true ) );
check( '  the other five as on a paid plan', array_map( function ( $o ) { return $o[2]; }, array_diff_key( $opts, array( FIVE => 1 ) ) ), array( 'disabled' => false, 'tcgiant_15mins' => false, 'tcgiant_hourly' => false, 'twicedaily' => false, 'daily' => false ) );

shop( array( 'sync_interval' => FIVE ), false );
$page = settings_page();
$opts = interval_options( $page );
check( 'free, saved (a downgrade, an import of the settings): shown chosen and disabled', $opts[ FIVE ] ?? null, array( 'Every 5 Minutes (paid plans)', true, true ) );
check( '  and said: it runs every 15 minutes', false !== strpos( $page, 'On the free plan it runs every 15 minutes.' ), true );
// A browser sends nothing for a select whose chosen option is disabled: the
// Import form saved so keeps what is stored, as every field it does not send.
$tcg_pairs = array_values( array_filter( page_forms( $page )[0]['pairs'], function ( $p ) { return 'tcgiant_sync_ebay_settings[sync_interval]' !== $p[0]; } ) );
post_pairs( $tcg_pairs );
check( '  the Import form saved as a browser sends it: still saved, nothing else lost', array( settings()['sync_interval'] ?? null, isset( settings()['access_token'] ) ), array( FIVE, true ) );
$CRON_OBJ->schedule_events();
check( '  and it runs every 15 minutes', ours()[ POLL ], array( 'tcgiant_15mins', 1 ) );
check( '  said once in the log', count_logged( 'Auto-Sync: "Every 5 minutes" is for paid plans, so this site syncs every 15 minutes, and order import with it.' ), 1 );
a_request();
a_request();
check( '  later requests: the same one event, nothing said again', array( ours()[ POLL ], count_logged( 'Auto-Sync:' ) ), array( array( 'tcgiant_15mins', 1 ), 1 ) );
check( 'the scheduler asks the plugin\'s entitlement check, and nothing else decides the plan', array( TCGiant_Sync_Cron::five_minutes_allowed(), ( function () { $GLOBALS['W']['pro'] = true; return TCGiant_Sync_Cron::five_minutes_allowed(); } )() ), array( false, true ) );

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nEVERY OTHER INTERVAL: SCHEDULED AS BEFORE\n" . str_repeat( '=', 124 ) . "\n";

foreach ( array( 'never set' => null, 'Disabled' => 'disabled', 'Every 15 Minutes' => 'tcgiant_15mins', 'Hourly' => 'tcgiant_hourly', 'Twice Daily' => 'twicedaily', 'Daily' => 'daily' ) as $label => $interval ) {
	foreach ( array( true, false ) as $pro ) {
		shop( array_merge( null === $interval ? array() : array( 'sync_interval' => $interval ), array( 'enable_order_import' => '1' ) ), $pro );
		a_request();
		$want_poll = 'disabled' === $interval ? array( false, 0 ) : array( null === $interval ? 'tcgiant_hourly' : $interval, 1 );
		check( sprintf( '%s, %s: the sync at its own, order import every 15 minutes, both due now, nothing said', $label, $pro ? 'paid' : 'free' ), array( ours(), 'disabled' === $interval || abs( (int) wp_next_scheduled( POLL ) - time() ) <= 1, abs( (int) wp_next_scheduled( ORDERS ) - time() ) <= 1, count_logged( 'Auto-Sync:' ) ), array( array( POLL => $want_poll, ORDERS => array( 'tcgiant_15mins', 1 ) ), true, true, 0 ) );
	}
}
shop( array( 'sync_interval' => 'tcgiant_hourly', 'enable_order_import' => '1' ) );
scheduled( ORDERS, 'tcgiant_15mins', time() + 400 );
scheduled( POLL, 'tcgiant_hourly', time() + 1200 );
a_request();
check( 'events already there are left exactly as they are', array( hook_events( POLL )[0]['when'] - time(), hook_events( ORDERS )[0]['when'] - time(), ours(), $W['cleared'] ), array( 1200, 400, array( POLL => array( 'tcgiant_hourly', 1 ), ORDERS => array( 'tcgiant_15mins', 1 ) ), array() ) );
shop( array( 'sync_interval' => 'tcgiant_hourly' ) );
scheduled( ORDERS, 'tcgiant_15mins', time() + 400 );
a_request();
check( 'order import off: its event cleared, as before', ours()[ ORDERS ], array( false, 0 ) );
shop( array( 'sync_interval' => 'tcgiant_hourly', 'enable_order_import' => '1' ) );
scheduled( ORDERS, 'hourly', time() + 400 );
a_request();
check( 'an order import event on a schedule the plugin never sets is not changed by it', ours()[ ORDERS ], array( 'hourly', 1 ) );

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nEVERY 5 MINUTES: ORDER IMPORT FOLLOWS, MOVES KEEP THE NEXT RUN, NO DUPLICATES\n" . str_repeat( '=', 124 ) . "\n";

shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
a_request();
check( 'a new shop at every 5 minutes: both every 5, one event each, due now', array( ours(), abs( (int) wp_next_scheduled( POLL ) - time() ) <= 1, abs( (int) wp_next_scheduled( ORDERS ) - time() ) <= 1 ), array( array( POLL => array( FIVE, 1 ), ORDERS => array( FIVE, 1 ) ), true, true ) );
check( '  said once', count_logged( 'Auto-Sync: every 5 minutes, and order import with it.' ), 1 );
a_request();
a_request();
check( '  three requests on: still one event each, nothing said again', array( ours(), count_logged( 'Auto-Sync:' ) ), array( array( POLL => array( FIVE, 1 ), ORDERS => array( FIVE, 1 ) ), 1 ) );
check( '  order import\'s schedule is the sync\'s', array( TCGiant_Sync_Cron::poll_schedule(), TCGiant_Sync_Cron::orders_schedule() ), array( FIVE, FIVE ) );
delta_done_ago( 300 );
$ran = cron_run( array( POLL, ORDERS ) );
check( 'wp-cron.php runs both, and puts each 5 minutes on', array( $ran, hook_events( POLL )[0]['when'] - time(), hook_events( ORDERS )[0]['when'] - time(), ours() ), array( array( POLL, ORDERS ), 300, 300, array( POLL => array( FIVE, 1 ), ORDERS => array( FIVE, 1 ) ) ) );
check( '  the poll ran the delta and order sync (its sale checks), order import its read', array( in_array( 'GET sell/fulfillment/v1/order', calls(), true ), queued_hooks(), trading() ), array( true, array( 'tcgiant_sync_fetch_delta_events' ), array( 'GetOrders' ) ) );

// From every 15 minutes, saved: each event moved, keeping its next run.
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
scheduled( POLL, 'tcgiant_15mins', time() + 700 );
scheduled( ORDERS, 'tcgiant_15mins', time() + 400 );
a_request();
check( 'from every 15 to every 5: both moved, each keeping its next run, one event each', array( ours(), hook_events( POLL )[0]['when'] - time(), hook_events( ORDERS )[0]['when'] - time() ), array( array( POLL => array( FIVE, 1 ), ORDERS => array( FIVE, 1 ) ), 700, 400 ) );
check( '  said once', count_logged( 'Auto-Sync: every 5 minutes, and order import with it.' ), 1 );
// From hourly: the sync as any change of the setting (at once), order import moved.
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
scheduled( POLL, 'tcgiant_hourly', time() + 2000 );
scheduled( ORDERS, 'tcgiant_15mins', time() + 400 );
a_request();
check( 'from hourly to every 5: the sync rescheduled as any change of the setting is, order import moved', array( ours(), abs( (int) wp_next_scheduled( POLL ) - time() ) <= 1, hook_events( ORDERS )[0]['when'] - time() ), array( array( POLL => array( FIVE, 1 ), ORDERS => array( FIVE, 1 ) ), true, 400 ) );
// Back to every 15, saved: the sync as any change of the setting, order import moved back.
shop( array( 'sync_interval' => 'tcgiant_15mins', 'enable_order_import' => '1' ) );
scheduled( POLL, FIVE, time() + 200 );
scheduled( ORDERS, FIVE, time() + 100 );
a_request();
check( 'every 5 to every 15: the sync as any change of the setting, order import back to 15 keeping its next run', array( ours(), abs( (int) wp_next_scheduled( POLL ) - time() ) <= 1, hook_events( ORDERS )[0]['when'] - time(), count_logged( 'Auto-Sync:' ) ), array( array( POLL => array( 'tcgiant_15mins', 1 ), ORDERS => array( 'tcgiant_15mins', 1 ) ), true, 100, 0 ) );
shop( array( 'sync_interval' => 'tcgiant_hourly', 'enable_order_import' => '1' ) );
scheduled( POLL, FIVE, time() + 200 );
scheduled( ORDERS, FIVE, time() + 100 );
a_request();
check( 'every 5 to hourly: the same', array( ours(), hook_events( ORDERS )[0]['when'] - time() ), array( array( POLL => array( 'tcgiant_hourly', 1 ), ORDERS => array( 'tcgiant_15mins', 1 ) ), 100 ) );
shop( array( 'sync_interval' => 'disabled', 'enable_order_import' => '1' ) );
scheduled( POLL, FIVE, time() + 200 );
scheduled( ORDERS, FIVE, time() + 100 );
a_request();
check( 'every 5 to Disabled: the sync cleared, order import every 15', ours(), array( POLL => array( false, 0 ), ORDERS => array( 'tcgiant_15mins', 1 ) ) );
// The plan changes under it.
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ), false );
scheduled( POLL, FIVE, time() + 200 );
scheduled( ORDERS, FIVE, time() + 100 );
a_request();
check( 'the site moves to the free plan: both to every 15, keeping their next runs, said once', array( ours(), hook_events( POLL )[0]['when'] - time(), hook_events( ORDERS )[0]['when'] - time(), count_logged( 'is for paid plans' ) ), array( array( POLL => array( 'tcgiant_15mins', 1 ), ORDERS => array( 'tcgiant_15mins', 1 ) ), 200, 100, 1 ) );
$W['pro'] = true;
a_request();
check( '  and back to a paid plan: both every 5 again, said', array( ours(), hook_events( POLL )[0]['when'] - time(), count_logged( 'Auto-Sync: every 5 minutes, and order import with it.' ) ), array( array( POLL => array( FIVE, 1 ), ORDERS => array( FIVE, 1 ) ), 200, 1 ) );
shop( array( 'sync_interval' => FIVE ) );
scheduled( ORDERS, FIVE, time() + 100 );
a_request();
check( 'order import switched off at every 5: its event cleared', ours()[ ORDERS ], array( false, 0 ) );
set_setting( 'enable_order_import', '1' );
a_request();
check( '  on again: one, every 5, due now', array( ours()[ ORDERS ], abs( (int) wp_next_scheduled( ORDERS ) - time() ) <= 1 ), array( array( FIVE, 1 ), true ) );
check( 'TCGiant_Sync_Cron::move() changes only these two events, and only between 5 and 15', array(
	TCGiant_Sync_Cron::move( 'tcgiant_sync_check_ended_listings', FIVE ),
	TCGiant_Sync_Cron::move( ORDERS, 'tcgiant_hourly' ),
	TCGiant_Sync_Cron::move( ORDERS, FIVE ),
	TCGiant_Sync_Cron::move( 'tcgiant_sync_nothing', FIVE ),
), array( false, false, false, false ) );
check( 'no event was ever refused for its schedule', $W['refused'], array() );

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nNO OVERLAP: AN ORDER RUN LONGER THAN 5 MINUTES NEVER MEETS THE NEXT\n" . str_repeat( '=', 124 ) . "\n";

/** The order import's event fired, as wp-cron.php fires it. */
function order_run() { do_action( ORDERS ); }

shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
// The next run's event fires while this one is still reading eBay's orders.
$W['on_call']['GetOrders'] = function () { order_run(); };
order_run();
check( 'every 5: the run fired while one is at work steps aside - one read of eBay\'s orders, not two', array( trading(), count_logged( 'Order Import: Fetching recent eBay orders...' ) ), array( array( 'GetOrders' ), 1 ) );
check( '  said', count_logged( 'Order Import: the last run is still at work, so this one is skipped; the next comes as scheduled.' ), 1 );
check( '  the hold let go when the run ended', array( hold_row( 'orders' ), hold_list()->getValue() ), array( null, array() ) );
order_run();
check( '  the next run, five minutes on, runs', array( trading(), count_logged( 'Order Import: Fetching recent eBay orders...' ) ), array( array( 'GetOrders', 'GetOrders' ), 2 ) );
shop( array( 'sync_interval' => 'tcgiant_15mins', 'enable_order_import' => '1' ) );
$W['on_call']['GetOrders'] = function () { order_run(); };
order_run();
// Fix round 1 (review 1's M2): one read of the row each, for a 5-minute run's hold; none here.
check( 'every 15: no hold taken, as before (the nested run reads too)', array( trading(), count_logged( 'still at work' ), $W['row_reads'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] ?? 0, hold_row( 'orders' ) ), array( array( 'GetOrders', 'GetOrders' ), 0, 2, null ) );

// Order sync, the poll's own, the same.
shop( array( 'sync_interval' => FIVE ) );
$W['on_call']['GET sell/fulfillment/v1/order'] = function () { $GLOBALS['CRON_OBJ']->sync_orders(); };
$CRON_OBJ->sync_orders();
check( 'every 5: order sync fired while one is at work steps aside', array( count( array_filter( calls(), function ( $c ) { return 'GET sell/fulfillment/v1/order' === $c; } ) ), count_logged( 'Order Sync: the last run is still at work' ), hold_row( 'order_sync' ) ), array( 1, 1, null ) );
shop( array( 'sync_interval' => 'tcgiant_hourly' ) );
$W['on_call']['GET sell/fulfillment/v1/order'] = function () { $GLOBALS['CRON_OBJ']->sync_orders(); };
$CRON_OBJ->sync_orders();
check( 'hourly: order sync as before, no hold', array( count( array_filter( calls(), function ( $c ) { return 'GET sell/fulfillment/v1/order' === $c; } ) ), count_logged( 'still at work' ) ), array( 2, 0 ) );

// A hold left by a run that died, and one still within its time.
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
$W['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] = ( time() + 300 ) . '|other-run';
order_run();
check( 'a hold another run renewed five minutes ago (five left): skipped, the hold left as it is', array( trading(), hold_row( 'orders' ), count_logged( 'still at work' ) ), array( array(), ( time() + 300 ) . '|other-run', 1 ) );
$W['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] = ( time() - 1 ) . '|dead-run';
order_run();
check( 'one with no sign for 10 minutes: taken to have stopped, taken over, said, run, let go', array( trading(), hold_row( 'orders' ), count_logged( 'Order Import: the run before showed no sign of work for 10 minutes and is taken to have stopped, so this one takes over.' ) ), array( array( 'GetOrders' ), null, 1 ) );

// A run longer than the hold renews it as it goes: its first page, read a
// minute and more after the hold was taken, renews it.
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
ebay_answers( 'GetOrders', array( '__xml' => '<OrderArray><Order><OrderID>11-1</OrderID></Order></OrderArray><PaginationResult><TotalNumberOfPages>2</TotalNumberOfPages></PaginationResult>' ), array( '__xml' => '<OrderArray></OrderArray>' ) );
$tcg_orders_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-tcgiant-sync-orders.php' );
$tcg_beat = new ReflectionMethod( 'TCGiant_Sync_Orders', 'fetch_orders' );
if ( PHP_VERSION_ID < 80100 ) {
	$tcg_beat->setAccessible( true );
}
$tcg_hold = new ReflectionMethod( 'TCGiant_Sync_Cron', 'hold' );
if ( PHP_VERSION_ID < 80100 ) {
	$tcg_hold->setAccessible( true );
}
$tcg_hold->invoke( null, 'orders', 'Order Import' );
$tcg_first = hold_row( 'orders' );
$h = hold_list()->getValue();
$h['orders'][1] = time() - 61;
hold_list()->setValue( null, $h );
$tcg_beat->invoke( $ORDERS_OBJ );
$tcg_after = hold_row( 'orders' );
check( 'a long run renews its hold at each page it reads: its time moved on, its own value', array( null !== $tcg_first, $tcg_first !== $tcg_after, (int) $tcg_after >= time() + TCGiant_Sync_Cron::RUN_HOLD_SECONDS - 2, hold_list()->getValue()['orders'][0] ?? null ), array( true, true, true, $tcg_after ) );
$tcg_let = new ReflectionMethod( 'TCGiant_Sync_Cron', 'let_go' );
if ( PHP_VERSION_ID < 80100 ) {
	$tcg_let->setAccessible( true );
}
$tcg_let->invoke( null, 'orders' );
check( '  let go: the row gone', hold_row( 'orders' ), null );
// Fix round 2: each renewal also stops a run that lost its hold; one more, for each order the follow-up brings up to date.
check( '  its pages, its orders, its follow-up calls and the orders they bring each renew it', array( substr_count( $tcg_orders_src, "if ( ! \$this->beat() ) {" ), substr_count( $tcg_orders_src, "TCGiant_Sync_Cron::beat( 'orders' )" ) ), array( 4, 1 ) );
// A hold taken over since: never renewed, never let go of by this run.
$tcg_hold->invoke( null, 'orders', 'Order Import' );
$W['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] = ( time() + 900 ) . '|taken-over';
$h = hold_list()->getValue();
$h['orders'][1] = time() - 61;
hold_list()->setValue( null, $h );
TCGiant_Sync_Cron::beat( 'orders' );
$tcg_let->invoke( null, 'orders' );
check( 'a hold another run has taken over: not renewed, not deleted', hold_row( 'orders' ), ( time() + 900 ) . '|taken-over' );
unset( $W['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] );
TCGiant_Sync_Cron::beat( 'orders' );
check( '  and no beat without a hold writes anything', hold_row( 'orders' ), null );
$W['on_call'] = array();

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nTHE DELTA AT EVERY 5 MINUTES: ITS OWN GUARDS, AND THE STALL RULES, AS THEY ARE\n" . str_repeat( '=', 124 ) . "\n";

/** A delta at work: its window begun $begun seconds ago, its last progress $quiet seconds ago, its next run queued or not. */
function delta_running( $begun, $quiet, $queued ) {
	update_option( TCGiant_Sync_Importer::STATE_OPTION, array(
		'status'                  => 'scanning',
		'sync_mode'               => 'delta',
		'last_successful_sync_at' => gmdate( 'Y-m-d\TH:i:s.000\Z', time() - $begun - 300 ),
		'delta_mod_from'          => gmdate( 'Y-m-d\TH:i:s.000\Z', time() - $begun - 600 ),
		'started_at'              => gmdate( 'Y-m-d H:i:s', time() - $begun ),
		'last_activity'           => gmdate( 'Y-m-d H:i:s', time() - $quiet ),
		'last_activity_ts'        => time() - $quiet,
	) );
	if ( $queued ) {
		as_enqueue_async_action( 'tcgiant_sync_fetch_delta_events', array(), 'tcgiant_sync_group' );
	}
	file_put_contents( sys_get_temp_dir() . DIRECTORY_SEPARATOR . LOCK, (string) ( time() - $quiet ) );
}
function state_ts() { return TCGiant_Sync_Importer::get_sync_state()['last_activity_ts'] ?? null; }

shop( array( 'sync_interval' => FIVE ) );
delta_running( 7 * 60, 30, true );
$tcg_before = state_ts();
delete_transient( 'tcgiant_sync_last_cron_run' );
do_action( POLL );
check( 'a delta 7 minutes into its window, at work, its next run queued: the 5-minute poll starts nothing', array( trading(), count( array_filter( queued_hooks(), function ( $h ) { return 'tcgiant_sync_fetch_delta_events' === $h; } ) ), logged( 'Sync already in progress' ) ), array( array(), 1, true ) );
check( '  and writes nothing to the sync\'s state, so a dead one cannot look alive', state_ts(), $tcg_before );
shop( array( 'sync_interval' => FIVE ) );
delta_running( 12 * 60, 6 * 60, false );
delete_transient( 'tcgiant_sync_last_cron_run' );
do_action( POLL );
check( 'one 12 minutes in, quiet 6 minutes (a long listing), nothing queued: not taken for stalled', array( trading(), queued_hooks(), logged( 'Sync already in progress' ), logged( 'presumed to have failed' ) ), array( array(), array(), true, false ) );
// A run that died: quiet from now on, polled every 5 minutes.
shop( array( 'sync_interval' => FIVE ) );
$tcg_taken = null;
foreach ( range( 1, 7 ) as $tick ) {
	delta_running( 40 * 60, $tick * 5 * 60 - 60, false );
	$W['log'] = array();
	delete_transient( 'tcgiant_sync_last_cron_run' );
	do_action( POLL );
	if ( null === $tcg_taken && logged( 'presumed to have failed' ) ) {
		$tcg_taken = $tick * 5 * 60 - 60;
	}
}
check( 'a run that died, polled every 5 minutes: taken over at the first poll past 30 minutes quiet, not before', $tcg_taken, 34 * 60 );
check( '  and its next run queued once', count( array_filter( queued_hooks(), function ( $h ) { return 'tcgiant_sync_fetch_delta_events' === $h; } ) ), 1 );
check( 'the stall rules read the sync\'s own clock, not the interval: 30 minutes, a day behind before it says so', array( TCGiant_Sync_Importer::SYNC_STALL_MINUTES, TCGiant_Sync_Importer::delta_behind_threshold() ), array( 30, DAY_IN_SECONDS ) );
set_setting( 'sync_interval', 'tcgiant_15mins' );
$tcg_15 = TCGiant_Sync_Importer::delta_behind_threshold();
set_setting( 'sync_interval', 'daily' );
check( '  the same at every 15, and two days at Daily, as before', array( $tcg_15, TCGiant_Sync_Importer::delta_behind_threshold() ), array( DAY_IN_SECONDS, 2 * DAY_IN_SECONDS ) );
// The poll itself is never stacked: two within two minutes, the second refused.
shop( array( 'sync_interval' => FIVE ) );
delta_done_ago( 300 );
delete_transient( 'tcgiant_sync_last_cron_run' );
do_action( POLL );
do_action( POLL );
check( 'two polls within 2 minutes (a slow cron fired twice): the second refused by the rate limit, as before', array( count( array_filter( queued_hooks(), function ( $h ) { return 'tcgiant_sync_fetch_delta_events' === $h; } ) ), logged( 'Rate limited' ), TCGiant_Sync_Cron::MIN_INTERVAL_SECONDS < 300 ), array( 1, true, true ) );
// A poll while the delta's own run is reading eBay: nothing stacks.
shop( array( 'sync_interval' => FIVE ) );
delta_done_ago( 300 );
$W['on_call']['GetSellerEvents'] = function () { delete_transient( 'tcgiant_sync_last_cron_run' ); do_action( POLL ); };
poll_tick();
check( 'the next poll fired while the delta reads eBay: skipped, one read, no second run queued', array( count( array_filter( trading(), function ( $c ) { return 'GetSellerEvents' === $c; } ) ), logged( 'Sync already in progress' ), queued_hooks() ), array( 1, true, array() ) );
$W['on_call'] = array();

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nTHE CALLS A DAY, MEASURED: IDLE, AND A FEW SALES AN HOUR, AT 5 AND AT 15 MINUTES\n" . str_repeat( '=', 124 ) . "\n";

/** One tick of a shop whose sync runs every $interval: the poll, its queue, and order import when it is on. */
function idle_tick( $interval, $orders ) {
	shop( array_merge( array( 'sync_interval' => $interval ), $orders ? array( 'enable_order_import' => '1' ) : array() ) );
	delta_done_ago( 300 );
	poll_tick();
	if ( $orders ) {
		order_run();
	}
	return trading();
}
$tcg_idle5  = idle_tick( FIVE, true );
$tcg_idle15 = idle_tick( 'tcgiant_15mins', true );
check( 'an idle tick, every 5: one GetSellerEvents (the delta), one GetOrders (order import); order sync\'s read is the REST API, not counted', $tcg_idle5, array( 'GetSellerEvents', 'GetOrders' ) );
check( '  every 15: the same', $tcg_idle15, array( 'GetSellerEvents', 'GetOrders' ) );
check( '  order import off: the delta\'s alone', array( idle_tick( FIVE, false ), idle_tick( 'tcgiant_15mins', false ) ), array( array( 'GetSellerEvents' ), array( 'GetSellerEvents' ) ) );
$tcg_ticks5  = intdiv( DAY_IN_SECONDS, wp_get_schedules()[ FIVE ]['interval'] );
$tcg_ticks15 = intdiv( DAY_IN_SECONDS, wp_get_schedules()['tcgiant_15mins']['interval'] );
check( 'ticks a day: 288 at 5 minutes, 96 at 15', array( $tcg_ticks5, $tcg_ticks15 ), array( 288, 96 ) );
check( 'an idle shop, a day: 576 calls at 5 minutes, 192 at 15 (288 and 96 with order import off)', array( $tcg_ticks5 * count( $tcg_idle5 ), $tcg_ticks15 * count( $tcg_idle15 ), $tcg_ticks5, $tcg_ticks15 ), array( 576, 192, 288, 96 ) );
check( '  the hint\'s "about 580" and "about 190"', array( (int) ( round( $tcg_ticks5 * count( $tcg_idle5 ) / 10 ) * 10 ), (int) ( round( $tcg_ticks15 * count( $tcg_idle15 ) / 10 ) * 10 ) ), array( 580, 190 ) );

// A sale of a listing of 3 that stays live: one tick, and the next.
function sale_shop( $interval ) {
	shop( array( 'sync_interval' => $interval, 'enable_order_import' => '1' ) );
	delta_done_ago( 300 );
	product( 360, 3, '360000000360' );
	ebay_has( '360000000360', listing( '360000000360', 3, 1 ) + array( 'Title' => 'Coin 360', 'SKU' => 'SKU-360', 'ItemSpecifics' => array( 'NameValueList' => array( array( 'Name' => 'Year', 'Value' => '1990' ) ) ), 'PictureDetails' => array( 'PictureURL' => 'https://i.ebayimg.com/x.jpg' ), 'StartPrice' => '10.00', 'PrimaryCategory' => array( 'CategoryID' => '11116' ) ) );
	$GLOBALS['W']['ebay']['orders'] = array( 'orders' => array( array( 'orderId' => 'O-1', 'creationDate' => gmdate( 'Y-m-d\TH:i:s.000\Z' ), 'lineItems' => array( array( 'lineItemId' => 'L-1', 'sku' => 'SKU-360', 'legacyItemId' => '360000000360', 'quantity' => 1 ) ) ) ) );
}
function seller_events() { ebay_answers( 'GetSellerEvents', array( '__xml' => '<ItemArray><Item><ItemID>360000000360</ItemID><Quantity>3</Quantity><SellingStatus><QuantitySold>1</QuantitySold><ListingStatus>Active</ListingStatus></SellingStatus></Item></ItemArray>' ) ); }
sale_shop( FIVE );
seller_events();
poll_tick();
order_run();
$tcg_sale1 = trading();
check( 'a sale, its tick: the delta reads the listing (GetItem), the sale check reads it (GetItem); the stock 2', array( $tcg_sale1, stock( 360 ) ), array( array( 'GetSellerEvents', 'GetItem', 'GetItem', 'GetOrders' ), 2 ) );
$tcg_end1 = (string) TCGiant_Sync_Importer::get_sync_state()['last_successful_sync_at'];
$W['wire'] = array();
seller_events();
poll_tick();
$tcg_from2 = (string) TCGiant_Sync_Importer::get_sync_state()['delta_mod_from'];
check( '  the next window reaches back 5 minutes over the last one\'s end: at every 5 minutes, the whole interval', array( strtotime( $tcg_end1 ) - strtotime( $tcg_from2 ), TCGiant_Sync_Importer::DELTA_OVERLAP_SECONDS ), array( 300, 300 ) );
check( '  so the next tick reads the sale\'s listing again (GetItem); order sync queues no second check', trading(), array( 'GetSellerEvents', 'GetItem' ) );
$tcg_per_sale5  = 3;
$tcg_per_sale15 = 1 + TCGiant_Sync_Importer::DELTA_OVERLAP_SECONDS / wp_get_schedules()['tcgiant_15mins']['interval'] + 1;
check( 'a sale costs 3 calls at 5 minutes (read twice by the delta, once by the sale check), 2.33 at 15 (a third read twice)', array( count( array_filter( $tcg_sale1, function ( $c ) { return 'GetItem' === $c; } ) ) + 1, round( $tcg_per_sale15, 2 ) ), array( $tcg_per_sale5, 2.33 ) );
check( 'three sales an hour, a day: 792 calls at 5 minutes, 360 at 15', array( 576 + 72 * $tcg_per_sale5, (int) round( 192 + 72 * $tcg_per_sale15 ) ), array( 792, 360 ) );
check( '  the hint\'s "up to 3 more for each eBay sale"', false !== strpos( settings_page(), 'and up to 3 more for each eBay sale.' ), true );

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nNEAR THE FLEET'S CEILING: EVERY 15 MINUTES BY ITSELF, AND BACK\n" . str_repeat( '=', 124 ) . "\n";

/** A paid shop at every 5, both events every 5, its delta done; the fleet at $calls. */
function five_shop( $calls, $pro = true, array $more = array() ) {
	shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ), $pro );
	a_request();
	$GLOBALS['W']['log'] = array();
	delta_done_ago( 300 );
	if ( null !== $calls ) {
		fleet( $calls, 50000, 60, $more );
	}
}
five_shop( 37499 );
poll_tick();
check( 'every shop together at 37,499 of 50,000 (2,501 left under the 80% ceiling): every 5 minutes as it is', array( slowed(), ours()[ POLL ], count_logged( 'Auto-Sync:' ) ), array( null, array( FIVE, 1 ), 0 ) );
five_shop( 37500 );
poll_tick();
check( 'at 37,500 (75%, 2,500 left): slowed - the UTC day noted, one line', array( slowed(), count_logged( 'Auto-Sync: eBay\'s calls today for every shop together are near the 80% ceiling (2500 left under it), so "Every 5 minutes" runs every 15 minutes, and order import with it, until they are clear or the UTC day ends.' ) ), array( gmdate( 'Y-m-d' ), 1 ) );
check( '  that poll ran as any: its delta started, its calls through the API\'s gate', array( logged( 'Starting delta sync' ), trading() ), array( true, array( 'GetSellerEvents' ) ) );
$tcg_p = wp_next_scheduled( POLL );
$tcg_o = wp_next_scheduled( ORDERS );
a_request();
check( '  the next request: both every 15, each keeping its next run, one event each', array( ours(), wp_next_scheduled( POLL ) === $tcg_p, wp_next_scheduled( ORDERS ) === $tcg_o ), array( array( POLL => array( 'tcgiant_15mins', 1 ), ORDERS => array( 'tcgiant_15mins', 1 ) ), true, true ) );
check( '  the schedule says 15', array( TCGiant_Sync_Cron::poll_schedule(), TCGiant_Sync_Cron::orders_schedule() ), array( 'tcgiant_15mins', 'tcgiant_15mins' ) );
fleet( 38500 );
poll_tick();
a_request();
check( '  polled again, still near: nothing said again, nothing moved', array( count_logged( 'Auto-Sync:' ), ours()[ POLL ], slowed() ), array( 1, array( 'tcgiant_15mins', 1 ), gmdate( 'Y-m-d' ) ) );
set_transient( 'tcgiant_relay_budget_' . gmdate( 'Y-m-d' ), array( 'remaining' => 40000, 'global_calls' => 100, 'daily_limit' => 50000, 'updated_at' => time() - 3 * HOUR_IN_SECONDS, 'local_calls' => 0 ), DAY_IN_SECONDS );
poll_tick();
check( '  the relay\'s figure three hours old (the site\'s own count clear): no evidence, still slowed', array( slowed(), count_logged( 'Auto-Sync:' ) ), array( gmdate( 'Y-m-d' ), 1 ) );
fleet( 30000, 50000, 60 );
poll_tick();
check( '  a fresh figure clear of it: back, one line', array( slowed(), count_logged( 'Auto-Sync: every 5 minutes again, and order import with it: eBay\'s calls today for every shop together are clear of the 80% ceiling (10000 left under it).' ) ), array( null, 1 ) );
$tcg_p = wp_next_scheduled( POLL );
a_request();
check( '  the next request: both every 5 again, the sync keeping its next run', array( ours(), wp_next_scheduled( POLL ) === $tcg_p ), array( array( POLL => array( FIVE, 1 ), ORDERS => array( FIVE, 1 ) ), true ) );
// A new UTC day: the fleet's count starts again.
five_shop( null );
update_option( TCGiant_Sync_Cron::SLOWED_OPTION, gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ) );
a_request();
check( 'slowed yesterday: every 15 until a poll looks', ours()[ POLL ], array( 'tcgiant_15mins', 1 ) );
poll_tick();
a_request();
check( '  the first poll of the new UTC day, no figure from the relay yet: back, said, every 5', array( slowed(), count_logged( 'Auto-Sync: every 5 minutes again, and order import with it: a new UTC day has begun.' ), ours()[ POLL ] ), array( null, 1, array( FIVE, 1 ) ) );
five_shop( null );
update_option( TCGiant_Sync_Cron::SLOWED_OPTION, gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ) );
fleet( 39000 );
poll_tick();
check( '  a new day, but the fresh figure already near: still slowed', slowed(), gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ) );
// Other ways near.
five_shop( 1000, true, array( 'site_capped' => true, 'global_calls' => 50000 ) );
poll_tick();
check( 'the relay says this site is capped (the fleet reported spent): slowed too', slowed(), gmdate( 'Y-m-d' ) );
five_shop( 34000, true );
fleet( 34000, 45000 );
poll_tick();
check( 'the relay\'s own limit (45,000): near at 75% of it, 33,750', slowed(), gmdate( 'Y-m-d' ) );
five_shop( 33600, true );
fleet( 33600, 45000 );
poll_tick();
check( '  and not near below it: 33,600 of 45,000 (2,400 left, 2,250 the margin)', slowed(), null );
five_shop( null );
update_option( TCGiant_Sync_API::CALL_COUNT_PREFIX . gmdate( 'Y-m-d' ), 37600 );
poll_tick();
check( 'no figure from the relay: this site\'s own count, as the API\'s gate reads it', slowed(), gmdate( 'Y-m-d' ) );
// Never round the gate.
five_shop( 40000 );
poll_tick();
order_run();
check( 'at the ceiling itself: the poll and order import make no call - the API refuses them, as before', array( trading(), logged( 'eBay daily API budget reached' ) ), array( array(), true ) );
// Only a paid site set to every 5 is ever slowed.
five_shop( 39000, false );
poll_tick();
check( 'free, every 5 saved: nothing noted, nothing said (it runs every 15)', array( slowed(), count_logged( 'Auto-Sync: eBay' ) ), array( null, 0 ) );
foreach ( array( 'tcgiant_15mins', 'tcgiant_hourly' ) as $tcg_i ) {
	shop( array( 'sync_interval' => $tcg_i ) );
	fleet( 39000 );
	delta_done_ago( 300 );
	poll_tick();
	check( $tcg_i . ' near the ceiling: nothing noted, nothing said, its schedule its own', array( slowed(), count_logged( 'Auto-Sync:' ) ), array( null, 0 ) );
}

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nTHE USAGE PING: NO MORE OFTEN THAN AT 15 MINUTES\n" . str_repeat( '=', 124 ) . "\n";

function pings() { return count( array_filter( $GLOBALS['W']['pings'], function ( $p ) { return false !== strpos( $p[0], 'telemetry' ); } ) ); }
foreach ( array( 'tcgiant_15mins' => 3, 'tcgiant_hourly' => 3, FIVE => 1 ) as $tcg_i => $tcg_want ) {
	shop( array( 'sync_interval' => $tcg_i ) );
	delta_done_ago( 300 );
	poll_tick();
	poll_tick();
	poll_tick();
	check( $tcg_i . ': three polls, ' . $tcg_want . ' ping(s)', pings(), $tcg_want );
}
delete_transient( 'tcgiant_sync_ping_spaced' );
poll_tick();
check( '  every 5, fifteen minutes on (its mark gone): pinged again', pings(), 2 );

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nFIX ROUND 1: THE HOLD AS TAKE_LOCK() TAKES IT, AT EVERY INTERVAL, LET GO AT THE REQUEST'S END; DEACTIVATION\n" . str_repeat( '=', 124 ) . "\n";

/** An options table that has lost its unique key: the holds' rows in a list by option_id, as MySQL keeps them. */
class Five_Keyless_Wpdb extends Harness_Wpdb {
	public $rows   = array();
	public $next   = 1000;
	public $ordered = 0;
	private function ours( $q ) { return 1 === preg_match( "/'(" . preg_quote( TCGiant_Sync_Cron::RUN_HOLD_PREFIX, '/' ) . "[a-z_]+)'/", (string) $q, $m ) ? $m[1] : null; }
	public function query( $query ) {
		$name = $this->ours( $query );
		if ( null === $name ) {
			return parent::query( $query );
		}
		$q = (string) $query;
		if ( preg_match( "/^\\s*INSERT INTO wp_options .* VALUES \\( '[^']+', '([^']*)', '[^']*' \\)\\s*$/s", $q, $m ) ) {
			$this->rows[ ++$this->next ] = array( $name, stripslashes( $m[1] ) );
			return 1;
		}
		if ( preg_match( "/^\\s*UPDATE wp_options SET option_value = '([^']*)' WHERE option_name = '[^']+' AND option_value = '([^']*)'\\s*$/s", $q, $m ) ) {
			foreach ( $this->rows as $id => $r ) {
				if ( $r[0] === $name && $r[1] === stripslashes( $m[2] ) ) {
					$this->rows[ $id ][1] = stripslashes( $m[1] );
					return 1;
				}
			}
			return 0;
		}
		if ( preg_match( "/^\\s*DELETE FROM wp_options WHERE option_name = '[^']+' AND option_value = '([^']*)'\\s*$/s", $q, $m ) ) {
			$n = 0;
			foreach ( $this->rows as $id => $r ) {
				if ( $r[0] === $name && $r[1] === stripslashes( $m[1] ) ) {
					unset( $this->rows[ $id ] );
					$n++;
				}
			}
			return $n;
		}
		return parent::query( $query );
	}
	public function get_var( $query ) {
		$name = $this->ours( $query );
		if ( null === $name || 0 !== strpos( ltrim( (string) $query ), 'SELECT option_value' ) ) {
			return parent::get_var( $query );
		}
		if ( false !== strpos( (string) $query, 'ORDER BY option_id ASC' ) ) {
			$this->ordered++;
		}
		ksort( $this->rows );
		foreach ( $this->rows as $r ) {
			if ( $r[0] === $name ) {
				return $r[1];
			}
		}
		return null;
	}
	public function count( $run ) { return count( array_filter( $this->rows, function ( $r ) use ( $run ) { return TCGiant_Sync_Cron::RUN_HOLD_PREFIX . $run === $r[0]; } ) ); }
	/** Five minutes go by: each row's time five minutes nearer. */
	public function later( $seconds = 300 ) {
		foreach ( $this->rows as $id => $r ) {
			$p = explode( '|', $r[1], 2 );
			$this->rows[ $id ][1] = ( (int) $p[0] - $seconds ) . '|' . ( $p[1] ?? '' );
		}
	}
}
function getorders() { return count( array_filter( trading(), function ( $c ) { return 'GetOrders' === $c; } ) ); }

// M1 on a keyed table: the plugin's own shape.
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
$tcg_seen_b = null;
$W['on_call']['GetOrders'] = function () use ( &$tcg_seen_b ) { order_run(); $tcg_seen_b = hold_row( 'orders' ); };
order_run();
check( 'M1 keyed: B fired during A steps aside, A\'s row its own throughout, none left after', array( getorders(), count_logged( 'still at work' ), null !== $tcg_seen_b, hold_row( 'orders' ) ), array( 1, 1, true, null ) );
$tcg_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-tcgiant-sync-cron.php' );
check( '  its reads earliest first, as take_lock() (hold() and live_hold())', substr_count( $tcg_src, 'WHERE option_name = %s ORDER BY option_id ASC LIMIT 1' ), 2 );

// M1 on a table without its unique key.
$tcg_keyed = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = $KL = new Five_Keyless_Wpdb();
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
order_run();
check( 'M1 keyless: a run alone runs, its row gone after, read earliest first', array( getorders(), $KL->count( 'orders' ), $KL->ordered > 0 ), array( 1, 0, true ) );
$W['on_call']['GetOrders'] = function () { order_run(); };
order_run();
check( '  B fired during A: B steps aside and takes its own row back out - none left once A lets go', array( getorders(), count_logged( 'still at work' ), $KL->count( 'orders' ) ), array( 2, 1, 0 ) );
$tcg_ran = 0;
for ( $k = 1; $k <= 24; $k++ ) {
	$KL->later();
	$was = getorders();
	order_run();
	$tcg_ran += getorders() > $was ? 1 : 0;
}
check( '  the next 24 runs, two hours, nothing else at work: 24 ran, no row left, no warning', array( $tcg_ran, $KL->count( 'orders' ), count_logged( 'taken to have stopped' ) ), array( 24, 0, 0 ) );
// Rows a run of an earlier build left (the review's K2): two past their time.
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
$KL->rows = array( 10 => array( 'tcgiant_sync_running_orders', ( time() - 60 ) . '|orphan-1' ), 11 => array( 'tcgiant_sync_running_orders', ( time() - 30 ) . '|orphan-2' ) );
order_run();
$tcg_first_run = getorders();
order_run();
check( '  two rows left past their time: both taken out at the first run (which steps aside), the next runs, none left', array( $tcg_first_run, getorders(), $KL->count( 'orders' ), count_logged( 'taken to have stopped' ) ), array( 0, 1, 0, 2 ) );
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
$KL->rows = array( 10 => array( 'tcgiant_sync_running_orders', ( time() + 300 ) . '|live-run' ) );
order_run();
check( '  a live row first: skipped, this run\'s own row taken back out', array( getorders(), $KL->count( 'orders' ), count_logged( 'still at work' ) ), array( 0, 1, 1 ) );
$GLOBALS['wpdb'] = $tcg_keyed;

// M1: no run without a hold.
class Five_Vanish_Wpdb extends Harness_Wpdb {
	public $vanish = false;
	public $blind  = false;
	public function query( $query ) {
		$r = parent::query( $query );
		if ( $this->vanish && false === $r && false !== strpos( (string) $query, 'INSERT INTO' ) && false !== strpos( (string) $query, TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ) ) {
			unset( $GLOBALS['W']['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] );   // A ends and lets go just now.
			$this->vanish = false;
		}
		return $r;
	}
	public function get_var( $query ) {
		if ( $this->blind && false !== strpos( (string) $query, TCGiant_Sync_Cron::RUN_HOLD_PREFIX ) ) {
			return null;   // A replica behind, a read error: the row is not seen.
		}
		return parent::get_var( $query );
	}
}
$GLOBALS['wpdb'] = $VW = new Five_Vanish_Wpdb();
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
$W['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] = ( time() + 300 ) . '|run-a';
$VW->vanish = true;
order_run();
check( 'M1 the holder lets go between this run\'s INSERT and its read: not run, no hold, said as it is (not "still at work")', array( getorders(), hold_list()->getValue(), count_logged( 'Order Import: no hold could be read back from the database, so this run is skipped. The next tries again.' ), count_logged( 'still at work' ) ), array( 0, array(), 1, 0 ) );
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
$VW->blind = true;
order_run();
check( '  the INSERT taken but the read answers nothing: not run, its own row taken back out', array( getorders(), hold_row( 'orders' ), hold_list()->getValue() ), array( 0, null, array() ) );
$VW->blind = false;
$GLOBALS['wpdb'] = $tcg_keyed;

// L2: a hold dated beyond a hold's length.
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
$W['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] = ( time() + 3 * HOUR_IN_SECONDS + 1800 ) . '|clock-put-back';
order_run();
check( 'L2 a hold dated 3.5 hours on (the clock put back): taken over, run, let go', array( getorders(), hold_row( 'orders' ), count_logged( 'taken to have stopped' ) ), array( 1, null, 1 ) );
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
$W['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] = ( time() + TCGiant_Sync_Cron::RUN_HOLD_SECONDS ) . '|just-renewed';
order_run();
check( '  one renewed this second (a hold\'s length on): at work, skipped', array( getorders(), count_logged( 'still at work' ) ), array( 0, 1 ) );

// M2: a 5-minute run still at work when the next run finds another interval.
foreach ( array(
	'slowed near the ceiling' => function () { update_option( TCGiant_Sync_Cron::SLOWED_OPTION, gmdate( 'Y-m-d' ) ); },
	'the plan lapsed'         => function () { $GLOBALS['W']['pro'] = false; },
	'the owner saved Every 15 Minutes' => function () { set_setting( 'sync_interval', 'tcgiant_15mins' ); },
	'the owner saved Hourly'  => function () { set_setting( 'sync_interval', 'tcgiant_hourly' ); },
) as $tcg_how => $tcg_change ) {
	shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
	$W['on_call']['GetOrders'] = function () use ( $tcg_change ) { $tcg_change(); order_run(); };
	order_run();
	check( 'M2 ' . $tcg_how . ' while a 5-minute run reads eBay: the next run steps aside - one read, said, none left', array( getorders(), count_logged( 'Order Import: Fetching recent eBay orders...' ), count_logged( 'Order Import: the last run is still at work, so this one is skipped; the next comes as scheduled.' ), hold_row( 'orders' ) ), array( 1, 1, 1, null ) );
}
shop( array( 'sync_interval' => FIVE ) );
$W['on_call']['GET sell/fulfillment/v1/order'] = function () { update_option( TCGiant_Sync_Cron::SLOWED_OPTION, gmdate( 'Y-m-d' ) ); $GLOBALS['CRON_OBJ']->sync_orders(); };
$CRON_OBJ->sync_orders();
check( '  order sync, slowed while a 5-minute one reads eBay: one read, said', array( count( array_filter( calls(), function ( $c ) { return 'GET sell/fulfillment/v1/order' === $c; } ) ), count_logged( 'Order Sync: the last run is still at work' ) ), array( 1, 1 ) );
shop( array( 'sync_interval' => 'tcgiant_15mins', 'enable_order_import' => '1' ) );
order_run();
$CRON_OBJ->sync_orders();
check( '  at 15 with no hold: each run reads the row once and writes nothing, its calls as before', array( trading(), $W['row_reads'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] ?? 0, $W['row_reads'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'order_sync' ] ?? 0, hold_row( 'orders' ), hold_row( 'order_sync' ) ), array( array( 'GetOrders' ), 1, 1, null, null ) );
shop( array( 'sync_interval' => 'tcgiant_hourly', 'enable_order_import' => '1' ) );
$W['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] = ( time() - 5 ) . '|dead-run';
order_run();
check( '  at hourly, a hold past its time: not at work - the run goes on, takes none, leaves the row', array( getorders(), hold_row( 'orders' ) ), array( 1, ( time() - 5 ) . '|dead-run' ) );

// M3: a run PHP stops lets go at the request's end.
foreach ( array( 'exit' => 'an exit (as a time limit ends it)', 'memory' => 'memory run out (a fatal error)' ) as $tcg_mode => $tcg_label ) {
	$tcg_out = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' child=' . $tcg_mode . ' 2>&1' );
	check( 'M3 a run stopped by ' . $tcg_label . ' in its GetOrders: held while it read, let go at the request\'s end', array( false !== strpos( $tcg_out, 'CHILD while it reads eBay: true' ), false !== strpos( $tcg_out, 'CHILD after the request: null' ) ), array( true, true ) );
}
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
$tcg_ran = array();
for ( $k = 1; $k <= 4; $k++ ) {
	// A request killed outright (no shutdown at all) just after its renewal; five minutes on each time.
	$W['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] = ( time() + TCGiant_Sync_Cron::RUN_HOLD_SECONDS - $k * 300 ) . '|killed-outright';
	$was = getorders();
	order_run();
	$tcg_ran[ $k * 5 ] = getorders() > $was ? 'ran' : 'skipped';
	if ( 'ran' === $tcg_ran[ $k * 5 ] ) {
		break;
	}
}
check( '  a request killed outright: skipped at 5 minutes, taken over at 10, said once', array( $tcg_ran, count_logged( 'Order Import: the run before showed no sign of work for 10 minutes and is taken to have stopped, so this one takes over.' ) ), array( array( 5 => 'skipped', 10 => 'ran' ), 1 ) );
// Ten minutes: the longest wait between two renewals is one Trading call -
// three tries of its 45-second timeout and their pauses, a token refresh's
// 30 seconds before it, all twice for an expired token - with the minute
// between renewals.
$tcg_step = 2 * ( 3 * 45 + 1 + 2 + 30 ) + MINUTE_IN_SECONDS;
check( '  ten minutes, above the longest wait between two renewals (' . $tcg_step . ' seconds)', array( TCGiant_Sync_Cron::RUN_HOLD_SECONDS, TCGiant_Sync_Cron::RUN_HOLD_SECONDS > $tcg_step ), array( 600, true ) );

// M4: deactivated at 5, active again.
foreach ( array( 'paid' => true, 'free' => false ) as $tcg_plan => $tcg_pro ) {
	shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ), $tcg_pro );
	TCGiant_Sync_Cron::deactivate();
	check( 'M4 ' . $tcg_plan . ': deactivated at 5 - Every 15 Minutes stored, the mark a key of the settings (fix round 2), all else kept', array( settings()['sync_interval'] ?? null, settings()[ TCGiant_Sync_Cron::RESTORE_KEY ] ?? null, isset( settings()['access_token'] ), array_key_exists( 'tcgiant_sync_five_minutes_restore', $W['options'] ) ), array( 'tcgiant_15mins', FIVE, true, false ) );
	a_request();
	check( '  active again, the first request: ' . ( $tcg_pro ? '5 back, both events every 5, the mark gone, said' : 'free - 15 stays, the mark gone, said' ), array( settings()['sync_interval'] ?? null, ours(), settings()[ TCGiant_Sync_Cron::RESTORE_KEY ] ?? null, isset( settings()['access_token'] ), count_logged( $tcg_pro ? 'Auto-Sync: "Every 5 minutes" is back' : 'it is for paid plans, so Every 15 Minutes stays' ) ), $tcg_pro ? array( FIVE, array( POLL => array( FIVE, 1 ), ORDERS => array( FIVE, 1 ) ), null, true, 1 ) : array( 'tcgiant_15mins', array( POLL => array( 'tcgiant_15mins', 1 ), ORDERS => array( 'tcgiant_15mins', 1 ) ), null, true, 1 ) );
	a_request();
	check( '  the next request: nothing more', array( settings()['sync_interval'] ?? null, count_logged( 'Auto-Sync: "Every 5 minutes"' ) ), array( $tcg_pro ? FIVE : 'tcgiant_15mins', 1 ) );
}
shop( array( 'sync_interval' => FIVE ) );
TCGiant_Sync_Cron::deactivate();
set_setting( 'sync_interval', 'tcgiant_hourly' );
a_request();
check( '  another interval chosen meanwhile: it stands, the mark gone', array( settings()['sync_interval'] ?? null, ours()[ POLL ], settings()[ TCGiant_Sync_Cron::RESTORE_KEY ] ?? null ), array( 'tcgiant_hourly', array( 'tcgiant_hourly', 1 ), null ) );
foreach ( array( 'tcgiant_15mins', 'tcgiant_hourly', 'disabled' ) as $tcg_i ) {
	shop( array( 'sync_interval' => $tcg_i ) );
	TCGiant_Sync_Cron::deactivate();
	check( '  deactivated at ' . $tcg_i . ': the setting as it was, no mark', array( settings()['sync_interval'] ?? null, settings()[ TCGiant_Sync_Cron::RESTORE_KEY ] ?? null ), array( $tcg_i, null ) );
}
check( '  the mark is a key of the settings, which uninstall deletes with them; no option of its own listed (fix round 2)', array( false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' ), "\t'tcgiant_sync_ebay_settings'," ), false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' ), 'tcgiant_sync_five_minutes_restore' ) ), array( true, false ) );

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nFIX ROUND 2: CLOCKS A LITTLE APART, A RUN TAKEN OVER STOPS, EVERY ORDER RENEWS, THE MARK IN THE SETTINGS\n" . str_repeat( '=', 124 ) . "\n";

// R2-1: a hold just taken or renewed by a clock a little ahead is a run at work.
foreach ( array( 1, 30, 599 ) as $tcg_ahead ) {
	foreach ( array( FIVE, 'tcgiant_15mins' ) as $tcg_i ) {
		shop( array( 'sync_interval' => $tcg_i, 'enable_order_import' => '1' ) );
		$W['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] = ( time() + $tcg_ahead + TCGiant_Sync_Cron::RUN_HOLD_SECONDS ) . '|node-b';
		order_run();
		check( sprintf( 'R2-1 at %s, a hold written this second by a clock %d s ahead: at work - skipped, no takeover', $tcg_i, $tcg_ahead ), array( getorders(), count_logged( 'still at work' ), count_logged( 'taken to have stopped' ) ), array( 0, 1, 0 ) );
	}
}
foreach ( array( '3.5 hours' => 3 * HOUR_IN_SECONDS + 1800, 'a minute past twice a hold\'s length' => 2 * TCGiant_Sync_Cron::RUN_HOLD_SECONDS + MINUTE_IN_SECONDS ) as $tcg_how => $tcg_ahead ) {
	shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
	$W['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] = ( time() + $tcg_ahead ) . '|clock-put-back';
	order_run();
	check( '  one dated ' . $tcg_how . ' on (a clock put back): taken over, run, let go', array( getorders(), count_logged( 'taken to have stopped' ), hold_row( 'orders' ) ), array( 1, 1, null ) );
}

// R2-2: a run taken over while still at work stops, and never saves an order twice.
/** A WooCommerce order as create_wc_order() uses it: its save writes its meta where order_exists() reads it. */
class Five_Order {
	public $id;
	public $meta   = array();
	public $status = 'pending';
	public function __construct( $id ) { $this->id = $id; }
	public function get_id() { return $this->id; }
	public function set_status( $s ) { $this->status = $s; }
	public function get_status() { return $this->status; }
	public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
	public function get_meta( $k, $single = true ) { return $this->meta[ $k ] ?? ''; }
	public function delete( $force = false ) { $GLOBALS['FIVE_DELETED'][] = $this->id; return true; }
	public function save() {
		$GLOBALS['W']['posts'][ $this->id ] = array( 'type' => 'shop_order', 'status' => 'publish' );
		foreach ( $this->meta as $k => $v ) {
			$GLOBALS['W']['meta'][ $this->id ][ $k ] = $v;
		}
		$GLOBALS['W']['orders'][ $this->id ] = $this;
		if ( is_callable( $GLOBALS['FIVE_ON_SAVE'] ?? null ) ) {
			$f = $GLOBALS['FIVE_ON_SAVE'];
			$GLOBALS['FIVE_ON_SAVE'] = null;
			$f();
		}
		return $this->id;
	}
	public function __call( $name, $args ) { return null; }
}
if ( ! function_exists( 'wc_create_order' ) ) {
	/** wc_create_order(): an order made (in WooCommerce saved, and announced) with no eBay order ID yet. */
	function wc_create_order() {
		$o = new Five_Order( ++$GLOBALS['FIVE_NEXT'] );
		if ( is_callable( $GLOBALS['FIVE_ON_CREATE'] ?? null ) ) {
			$f = $GLOBALS['FIVE_ON_CREATE'];
			$GLOBALS['FIVE_ON_CREATE'] = null;
			$f();
		}
		return $o;
	}
}
$FIVE_NEXT = 9500;
/** The WC orders saved for an eBay order. */
function saved_for( $ebay_id ) { return count( array_filter( $GLOBALS['W']['meta'], function ( $m ) use ( $ebay_id ) { return (string) ( $m['_ebay_order_id'] ?? '' ) === $ebay_id; } ) ); }
/** Run A shows no sign of work for a hold's length: its row as the next run reads it, its own record as old. */
function a_quiet() {
	$aged = ( time() - 1 ) . '|run-a';
	$GLOBALS['W']['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] = $aged;
	$h = hold_list()->getValue();
	$h['orders'] = array( $aged, time() - 700 );
	hold_list()->setValue( null, $h );
}
/** Run B, in this request as another request would run it: A's own record of its hold kept aside meanwhile, as A's process keeps it. */
function b_runs() {
	$a = hold_list()->getValue();
	order_run();
	hold_list()->setValue( null, $a );
}
$TCG_TWO = '<OrderArray><Order><OrderID>31-1</OrderID><OrderStatus>Active</OrderStatus><Total>5.00</Total></Order><Order><OrderID>31-2</OrderID><OrderStatus>Active</OrderStatus><Total>6.00</Total></Order></OrderArray>';
foreach ( array(
	'inside creating 31-1, before its save (a slow new-order hook)' => array( 'FIVE_ON_CREATE', 1 ),
	'just after its save of 31-1 (a slow e-mail)'                  => array( 'FIVE_ON_SAVE', 0 ),
) as $tcg_where => $tcg_case ) {
	shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
	$FIVE_DELETED = array();
	ebay_answers( 'GetOrders', array( '__xml' => $TCG_TWO ), array( '__xml' => $TCG_TWO ) );
	$GLOBALS[ $tcg_case[0] ] = function () { a_quiet(); b_runs(); };   // B takes over, imports both, lets go
	order_run();   // A
	check( 'R2-2 A stalls ' . $tcg_where . ', B takes over: each eBay order saved once, A\'s half-made orders deleted, A says it stops', array( saved_for( '31-1' ), saved_for( '31-2' ), count( $FIVE_DELETED ), count_logged( 'taken to have stopped' ), count_logged( 'Order Import: another run has taken this one\'s hold over (it showed no sign of work for 10 minutes), so this one stops here; the other imports what is left.' ) ), array( 1, 1, $tcg_case[1], 1, 1 ) );
	check( '  only B completes: one "Complete", two orders created between them' . ( $tcg_case[1] ? ', A\'s one not saved said' : '' ), array( count_logged( 'Order Import: Complete.' ), count_logged( 'Created WC Order' ), count_logged( 'Order Import: eBay order 31-1 was not saved here by this run: another run has taken its hold over, and imports it.' ) ), array( 1, 2, $tcg_case[1] ) );
}
// Taken over part way through its orders: A stops there. 31-3, which B's read did not bring (on eBay since), is left to the next run - A neither makes it nor half makes it.
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
$FIVE_DELETED = array();
ebay_answers( 'GetOrders', array( '__xml' => str_replace( '</OrderArray>', '<Order><OrderID>31-3</OrderID><OrderStatus>Active</OrderStatus><Total>7.00</Total></Order></OrderArray>', $TCG_TWO ) ), array( '__xml' => $TCG_TWO ) );
$FIVE_ON_SAVE = function () { a_quiet(); b_runs(); };
order_run();
check( '  taken over during its first order\'s save, with a third on its page: A stops at once - 31-3 not made, not half made, not said; one each of the others', array( saved_for( '31-1' ), saved_for( '31-2' ), saved_for( '31-3' ), count( $FIVE_DELETED ), count_logged( 'was not saved here by this run' ), count_logged( 'Order Import: another run has taken this one\'s hold over' ) ), array( 1, 1, 0, 0, 0, 1 ) );
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
$FIVE_DELETED = array();
ebay_answers( 'GetOrders', array( '__xml' => $TCG_TWO ) );
order_run();
check( '  control, no stall: each saved once, nothing deleted, nothing said', array( saved_for( '31-1' ), saved_for( '31-2' ), count( $FIVE_DELETED ), count_logged( 'another run has taken' ), count_logged( 'Order Import: Complete.' ) ), array( 1, 1, 0, 0, 1 ) );
shop( array( 'sync_interval' => 'tcgiant_15mins', 'enable_order_import' => '1' ) );
ebay_answers( 'GetOrders', array( '__xml' => $TCG_TWO ) );
order_run();
check( '  at 15 (no hold): each saved once, as before, and no read before a save (the one read is the run\'s)', array( saved_for( '31-1' ), saved_for( '31-2' ), $W['row_reads'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] ?? 0 ), array( 1, 1, 1 ) );
// The pages: taken over during its page 1, A reads no page 2 and imports nothing.
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
ebay_answers( 'GetOrders',
	array( '__xml' => '<OrderArray></OrderArray>' ),
	array( '__xml' => '<OrderArray><Order><OrderID>11-1</OrderID><OrderStatus>Active</OrderStatus></Order></OrderArray><PaginationResult><TotalNumberOfPages>2</TotalNumberOfPages></PaginationResult>' ),
	array( '__xml' => '<OrderArray></OrderArray>' )
);
$W['on_call']['GetOrders'] = function () { a_quiet(); b_runs(); };
order_run();
check( '  taken over while it reads its page 1: A reads no page 2 (GetOrders: B 1, A 1), imports nothing, says it stops', array( getorders(), saved_for( '11-1' ), count_logged( 'another run has taken this one\'s hold over' ) ), array( 2, 0, 1 ) );
check( 'with no hold (any other interval), beat() and still_held() each say go on', array( TCGiant_Sync_Cron::beat( 'orders' ), TCGiant_Sync_Cron::still_held( 'orders' ) ), array( true, true ) );
// still_held() renews at once, with no minute's wait: the hold the run's for a hold's length from now.
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
$tcg_hold_m = new ReflectionMethod( 'TCGiant_Sync_Cron', 'hold' );
if ( PHP_VERSION_ID < 80100 ) {
	$tcg_hold_m->setAccessible( true );
}
$tcg_hold_m->invoke( null, 'orders', 'Order Import' );
$W['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] = $tcg_aged = ( time() + 5 ) . '|' . explode( '|', (string) hold_row( 'orders' ), 2 )[1];
$h = hold_list()->getValue();
$h['orders'] = array( $tcg_aged, time() );
hold_list()->setValue( null, $h );
$tcg_kept = TCGiant_Sync_Cron::still_held( 'orders' );
$tcg_row  = (string) hold_row( 'orders' );
check( 'still_held() at 5, its hold five seconds from its end and renewed this second: still the run\'s, renewed now for a hold\'s length, its own record the row', array( $tcg_kept, (int) $tcg_row >= time() + TCGiant_Sync_Cron::RUN_HOLD_SECONDS - 2, hold_list()->getValue()['orders'][0] ?? null ), array( true, true, $tcg_row ) );
$W['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] = ( time() + 900 ) . '|taken-over';
check( '  the row another run\'s: lost, the record gone, the other\'s row untouched', array( TCGiant_Sync_Cron::still_held( 'orders' ), hold_list()->getValue(), hold_row( 'orders' ) ), array( false, array(), ( time() + 900 ) . '|taken-over' ) );
unset( $W['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] );

// R2-3: every order the follow-up brings up to date renews the hold.
$tcg_orders_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-tcgiant-sync-orders.php' );
check( 'R2-3 the follow-up renews for each order it brings up to date, and stops there', substr_count( $tcg_orders_src, "\t\t\t\tif ( ! \$this->beat() ) {\n\t\t\t\t\tbreak 2;\n" ), 1 );

// R2-4: the mark is a key of the settings: nothing more is read at any interval.
$tcg_marks = 0;
add_filter( 'pre_option_tcgiant_sync_five_minutes_restore', function ( $pre ) use ( &$tcg_marks ) { $tcg_marks++; return $pre; } );
foreach ( array( 'tcgiant_hourly', 'tcgiant_15mins', 'daily', 'disabled', FIVE ) as $tcg_i ) {
	shop( array( 'sync_interval' => $tcg_i, 'enable_order_import' => '1' ) );
	a_request();
	a_request();
}
shop( array( 'sync_interval' => 'tcgiant_15mins', TCGiant_Sync_Cron::RESTORE_KEY => 'tcgiant_hourly', 'enable_order_import' => '1' ) );
a_request();
check( '  a mark naming anything but "Every 5 minutes" (never written so): 15 stays, the mark gone, nothing said', array( settings()['sync_interval'] ?? null, settings()[ TCGiant_Sync_Cron::RESTORE_KEY ] ?? null, ours()[ POLL ], count_logged( 'Auto-Sync: "Every 5 minutes"' ) ), array( 'tcgiant_15mins', null, array( 'tcgiant_15mins', 1 ), 0 ) );
check( 'R2-4 the restore mark is a key of the settings: no option of its own, none read at any interval', array( $tcg_marks, substr_count( (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-tcgiant-sync-cron.php' ), 'tcgiant_sync_five_minutes_restore' ), TCGiant_Sync_Cron::RESTORE_KEY ), array( 0, 0, 'sync_interval_was' ) );

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nREVIEW 3'S LOW: A DATABASE ERROR AT THE RENEWAL IS NOT A TAKEOVER\n" . str_repeat( '=', 124 ) . "\n";

/** The world's options table, whose UPDATE of the order import's hold fails (false), as on a deadlock or a lost connection, while $fail is set. */
class Five_Failing_Wpdb extends Harness_Wpdb {
	public $fail = false;
	public function query( $query ) {
		if ( $this->fail && 0 === strpos( ltrim( (string) $query ), 'UPDATE' ) && false !== strpos( (string) $query, "'" . TCGiant_Sync_Cron::RUN_HOLD_PREFIX . "orders'" ) ) {
			return false;
		}
		return parent::query( $query );
	}
}
$tcg_world_db    = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = $FW = new Five_Failing_Wpdb();
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
$FIVE_DELETED = array();
ebay_answers( 'GetOrders', array( '__xml' => $TCG_TWO ) );
$FW->fail = true;
order_run();
check( 'LOW the renewal before a save fails on a database error: the order not saved (its half-made order deleted), the run stops, said as an error - never as a takeover', array( saved_for( '31-1' ), saved_for( '31-2' ), count( $FIVE_DELETED ), count_logged( 'Order Import: its hold could not be renewed (a database error), so this run stops here; the next run imports what is left.' ), count_logged( 'Order Import: eBay order 31-1 was not saved here by this run: its hold could not be renewed (a database error); the next run imports it.' ), count_logged( 'another run has taken' ), count_logged( 'Order Import: Complete.' ) ), array( 0, 0, 1, 1, 1, 0, 0 ) );
check( '  its record kept, so its let-go deleted its row: none left, nothing held', array( hold_row( 'orders' ), hold_list()->getValue() ), array( null, array() ) );
$FW->fail = false;
ebay_answers( 'GetOrders', array( '__xml' => $TCG_TWO ) );
order_run();
check( '  the next run comes at once (no hold left to wait out) and imports both, once each', array( saved_for( '31-1' ), saved_for( '31-2' ), count_logged( 'still at work' ), count_logged( 'taken to have stopped' ) ), array( 1, 1, 0, 0 ) );
// beat() alike, past its minute.
shop( array( 'sync_interval' => FIVE, 'enable_order_import' => '1' ) );
$tcg_low_hold = new ReflectionMethod( 'TCGiant_Sync_Cron', 'hold' );
if ( PHP_VERSION_ID < 80100 ) {
	$tcg_low_hold->setAccessible( true );
}
$tcg_low_hold->invoke( null, 'orders', 'Order Import' );
$tcg_low_row = hold_row( 'orders' );
$h = hold_list()->getValue();
$h['orders'][1] = time() - 61;
hold_list()->setValue( null, $h );
$FW->fail = true;
check( '  beat() on a database error: false, renew_failed(), the record and the row kept as they were', array( TCGiant_Sync_Cron::beat( 'orders' ), TCGiant_Sync_Cron::renew_failed(), hold_list()->getValue()['orders'][0] ?? null, hold_row( 'orders' ) ), array( false, true, $tcg_low_row, $tcg_low_row ) );
$FW->fail = false;
check( '  the next renewal that works: true, renew_failed() no longer', array( TCGiant_Sync_Cron::still_held( 'orders' ), TCGiant_Sync_Cron::renew_failed() ), array( true, false ) );
$W['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] = ( time() + 900 ) . '|taken-over';
check( '  a hold taken over (no row changed): false, not an error, the record gone', array( TCGiant_Sync_Cron::still_held( 'orders' ), TCGiant_Sync_Cron::renew_failed(), hold_list()->getValue() ), array( false, false, array() ) );
unset( $W['options'][ TCGiant_Sync_Cron::RUN_HOLD_PREFIX . 'orders' ] );
$GLOBALS['wpdb'] = $tcg_world_db;

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nTHE WORDS\n" . str_repeat( '=', 124 ) . "\n";

$tcg_readme = (string) file_get_contents( dirname( __DIR__ ) . '/readme.txt' );
$tcg_chg    = (string) file_get_contents( dirname( __DIR__ ) . '/changelog.txt' );
$tcg_md     = (string) file_get_contents( dirname( __DIR__ ) . '/README.md' );
check( 'the readme: a 3.49.0 entry, dated or not yet', 1 === preg_match( '/^= 3\.49\.0 - (\d{4}-\d{2}-\d{2}|YYYY-MM-DD) =$/m', $tcg_readme ), true );
check( '  NEW and the NOTEs: paid plans, the real cron and the calls, order import, the slowing, every other interval', array(
	false !== strpos( $tcg_readme, '* NEW: "Every 5 Minutes" (Settings, Auto-Sync Interval), for paid plans' ),
	false !== strpos( $tcg_readme, 'a quiet site needs a real server cron, every 5 minutes' ),
	false !== strpos( $tcg_readme, 'about 580 eBay calls a day' ),
	false !== strpos( $tcg_readme, 'Order import follows it' ),
	false !== strpos( $tcg_readme, 'runs every 15 minutes by itself' ),
	false !== strpos( $tcg_readme, 'Every other interval works as before.' ),
), array( true, true, true, true, true, true ) );
check( '  the upgrade notice', false !== strpos( $tcg_readme, "= 3.49.0 =\nNew for paid plans: \"Every 5 Minutes\"" ), true );
check( 'the changelog: a 3.49.0 entry, dated or not yet', 1 === preg_match( '/^(\d{4}-\d{2}-\d{2}|YYYY-MM-DD) - version 3\.49\.0$/m', $tcg_chg ), true );
check( 'README.md: a row', false !== strpos( $tcg_md, '| **Every 5 Minutes** (3.49.0' ), true );
check( 'fix round 1: the rollback line, the moves as they are, the honest range, the overlap at any interval', array(
	false !== strpos( $tcg_readme, 'Set Auto-Sync to 15 minutes before installing an older version' ),
	false !== strpos( $tcg_readme, 'When the interval changes, order import keeps its next run; the sync starts again at once, as at any change of the interval' ),
	false === strpos( $tcg_readme, 'moves both at the next run they had' ),
	false !== strpos( $tcg_readme, 'Orders awaiting payment for over a day can double that, and each further 100 eBay orders a day adds about 290' ),
	false !== strpos( $tcg_readme, 'is not met by the next one; a run already at work when Every 5 Minutes is chosen is the exception' ),
	false !== strpos( settings_page(), 'Orders awaiting payment for over a day, or more than 100 eBay orders a day, add more.' ),
	false !== strpos( $tcg_chg, '- Fix round 1 (review 1). M1: TCGiant_Sync_Cron::hold() takes its row' ),
), array( true, true, true, true, true, true, true ) );
check( 'fix round 2: the overlap softened; the rollback NOTE - the events at 15 leave no sync, 5 back with 3.49 or later; the changelog', array(
	false === strpos( $tcg_readme, 'even after a change to another interval' ),
	false !== strpos( $tcg_readme, 'with it running every 15 minutes (slowed, or on the free plan), it schedules no sync at all' ),
	false !== strpos( $tcg_readme, 'and 5 comes back when 3.49 or later is active again on a paid plan' ),
	false !== strpos( $tcg_chg, '- Fix round 2 (review 2). R2-1: TCGiant_Sync_Cron::at_work() takes a hold dated up to twice' ),
), array( true, true, true, true ) );

done();
