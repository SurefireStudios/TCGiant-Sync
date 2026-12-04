<?php
/**
 * Harness: whether the seller's Out-of-Stock control is on, asked of eBay's
 * Account API (3.51.0).
 *
 * A renewal of a listing of one takes the light path - its end date moved,
 * no GetItem - only while eBay says Out-of-Stock control is off (3.28.6;
 * test-delta-renewal.php). Until 3.51.0 that was the Trading call
 * GetUserPreferences, and eBay retires the Trading API on 2027-06-30. Now:
 * the Account API's getOptedInPrograms, GET
 * https://api.ebay.com/sell/account/v1/program/get_opted_in_programs, no
 * parameters, no body, through request() with the token the policy reads
 * already send (sell.account), so no shop reconnects. Its answer, by eBay's
 * docs: { "programs": [ { "programType": ... }, ... ] }, "An empty array is
 * returned if the seller is not opted in to any of the seller programs."
 *
 *  - OUT_OF_STOCK_CONTROL among the programs: on ('true');
 *  - a list of programs without it, empty included: off ('false') - the one
 *    answer that lets the light path in, so only from a well-formed list
 *    with none of eBay's errors or warnings beside it;
 *  - no list of programs, one that cannot be read, or one without it beside
 *    eBay's errors or warnings: did not say ('');
 *  - any error (404 included), a transport failure or no token: a failure,
 *    named "getOptedInPrograms: ...";
 *  - a 403, or a 400 or 401 whose words say the token lacks the scope:
 *    GetUserPreferences once, as before 3.51.0 (counted, held at the day's
 *    ceiling), and the log says so once a UTC day;
 *  - asked to confirm an off (eBay said on when last asked): an off from
 *    getOptedInPrograms is asked again of GetUserPreferences, whose answer
 *    is the one given back, its failure never off; when it says on, the log
 *    says the two disagree, once a UTC day.
 *
 * Loaded for real: TCGiant_Sync_API's get_out_of_stock_preference(),
 * request(), request_with_retry() and trading_api_request() down to the HTTP
 * call, wp_remote_request() played as eBay; the day's count read from its
 * one statement, as test-media-upload.php reads it; only the day's call
 * budget is played (is_daily_budget_exhausted(); the real one is
 * test-call-budget.php's). How the answer is kept and used, once a day, is
 * test-delta-renewal.php's.
 *
 * @package TCGiant_Sync
 */

require __DIR__ . '/support/template-world.php';

if ( ! function_exists( 'wp_rand' ) ) {
	function wp_rand( $min = 0, $max = 0 ) { return (int) $min; }
}

const PROGRAMS = 'https://api.ebay.com/sell/account/v1/program/get_opted_in_programs';
const TRADING  = 'https://api.ebay.com/ws/api.dll';
const NOTED    = 'tcgiant_sync_oos_fallback_noted';
const DISAGREE = 'tcgiant_sync_oos_disagreement_noted';

/** An HTTP answer; a body that is no string is sent as JSON. */
function answer( $code, $body = '', array $headers = array() ) {
	return array( 'response' => array( 'code' => $code ), 'headers' => $headers, 'body' => is_string( $body ) ? $body : json_encode( $body ) );
}
/** eBay's 200 to getOptedInPrograms, with these programs. */
function opted_in( array $types ) {
	return answer( 200, array( 'programs' => array_map( function ( $type ) { return array( 'programType' => $type ); }, $types ) ) );
}
/** eBay's 200 to getOptedInPrograms, with these programs and eBay's own errors or warnings beside them ($field). */
function partly( array $types, $field ) {
	return answer( 200, array(
		'programs' => array_map( function ( $type ) { return array( 'programType' => $type ); }, $types ),
		$field     => array( array( 'errorId' => 20200, 'domain' => 'API_ACCOUNT', 'category' => 'APPLICATION', 'message' => 'Some programs could not be read.' ) ),
	) );
}
/** eBay's REST error answer. */
function refused( $code, $error_id, $message, $long = null ) {
	$error = array( 'errorId' => $error_id, 'domain' => 'ACCESS', 'category' => 'REQUEST', 'message' => $message );
	if ( null !== $long ) {
		$error['longMessage'] = $long;
	}
	return answer( $code, array( 'errors' => array( $error ) ) );
}
/** GetUserPreferences' answer, its OutOfStockControlPreference as given ('' leaves it out). */
function trading_prefs( $pref ) {
	return answer( 200, '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<GetUserPreferencesResponse xmlns="urn:ebay:apis:eBLBaseComponents"><Timestamp>2026-12-03T12:00:00.000Z</Timestamp><Ack>Success</Ack><Version>1323</Version>' . ( '' === $pref ? '' : '<OutOfStockControlPreference>' . $pref . '</OutOfStockControlPreference>' ) . '</GetUserPreferencesResponse>' );
}
/** eBay's 403 when the token lacks the scope (its "Insufficient permissions"). */
function no_scope() {
	return refused( 403, 1100, 'Access denied', 'Insufficient permissions to fulfill the request.' );
}

/** eBay, played: every request recorded, its URL and its arguments, and answered from $REPLIES in order; none left, a 500. */
$GLOBALS['WIRE']    = array();
$GLOBALS['REPLIES'] = array();
function wp_remote_request( $url, $args ) {
	$GLOBALS['WIRE'][] = array( 'url' => $url, 'args' => $args );
	return $GLOBALS['REPLIES'] ? array_shift( $GLOBALS['REPLIES'] ) : answer( 500, '' );
}
function wp_remote_retrieve_response_code( $response ) { return $response['response']['code'] ?? ''; }
function wp_remote_retrieve_body( $response ) { return $response['body'] ?? ''; }
function wp_remote_retrieve_header( $response, $header ) {
	foreach ( (array) ( $response['headers'] ?? array() ) as $name => $value ) {
		if ( strtolower( (string) $name ) === strtolower( (string) $header ) ) {
			return $value;
		}
	}
	return '';
}

/** The real API class; only the day's call budget played. */
class OOS_API extends TCGiant_Sync_API {
	public $budget_spent = false;
	public function is_daily_budget_exhausted() { return $this->budget_spent; }
}
/** The day's call count as the real API class writes it, by its one statement, counted here; the day's tidy finds no row. */
class OOS_World_DB extends Template_World_DB {
	public $counted = 0;
	public function query( $query ) {
		if ( false !== strpos( is_array( $query ) ? (string) $query[0] : (string) $query, 'ON DUPLICATE KEY UPDATE' ) ) {
			$this->counted++;
		}
		return 1;
	}
	public function get_var( $query ) {
		if ( false !== strpos( is_array( $query ) ? (string) $query[0] : (string) $query, 'option_name' ) ) {
			return null;
		}
		return parent::get_var( $query );
	}
}
$GLOBALS['wpdb'] = new OOS_World_DB();
$GLOBALS['API']  = new OOS_API();
$API             = $GLOBALS['API'];
$tcg_slot        = new ReflectionProperty( 'TCGiant_Sync_API', '_instance' );
if ( PHP_VERSION_ID < 80100 ) {
	$tcg_slot->setAccessible( true );
}
$tcg_slot->setValue( null, $API );

/**
 * The question asked once, eBay answering from $replies: what it gave back,
 * every request it made, in order, and how many of the day's calls it
 * counted; the log and the once-a-day note as this run left them.
 */
function ask( array $replies, $confirm_off = false ) {
	$GLOBALS['WIRE']    = array();
	$GLOBALS['REPLIES'] = $replies;
	$GLOBALS['W']['log'] = array();
	$before             = $GLOBALS['wpdb']->counted;
	$got                = $confirm_off ? $GLOBALS['API']->get_out_of_stock_preference( true ) : $GLOBALS['API']->get_out_of_stock_preference();
	return array( $got, $GLOBALS['WIRE'], $GLOBALS['wpdb']->counted - $before );
}
/** What the question gave back, as one word: the preference, or the error's code. */
function said( $got ) { return is_wp_error( $got ) ? 'error:' . $got->get_error_code() : $got; }
function message( $got ) { return is_wp_error( $got ) ? $got->get_error_message() : ''; }
/** getOptedInPrograms' request, exactly: a GET with no body, the user token as Bearer, JSON both ways, 30 seconds - as the policy reads are sent. */
const GET_PROGRAMS = array( 'url' => PROGRAMS, 'args' => array( 'method' => 'GET', 'headers' => array( 'Authorization' => 'Bearer world-token', 'Content-Type' => 'application/json', 'Accept' => 'application/json' ), 'timeout' => 30 ) );
/** Each request's URL, in order. */
function urls( array $wire ) { return array_map( function ( $w ) { return $w['url']; }, $wire ); }
/** The log, its lines' texts. */
function log_lines() { return array_map( function ( $row ) { return $row[0] . ': ' . $row[1]; }, $GLOBALS['W']['log'] ); }
/** The lines of the log that speak of Out-of-Stock control - the fallback's and the disagreement's - not request()'s own. */
function oos_lines() { return array_values( array_filter( log_lines(), function ( $line ) { return false !== strpos( $line, 'Out-of-Stock' ); } ) ); }
/** A fresh day: no note made yet. */
function fresh() {
	delete_option( NOTED );
	delete_option( DISAGREE );
	$GLOBALS['API']->budget_spent    = false;
	TCGiant_Sync_OAuth::$token      = 'world-token';
	TCGiant_Sync_OAuth::$connected  = true;
}

// ─────────────────────────────────────────────────────────────────────────────
echo "\nTHE REQUEST: ONE GET OF THE ACCOUNT API, NOT A TRADING CALL, NOT COUNTED\n" . str_repeat( '=', 124 ) . "\n";

fresh();
list( $got, $wire, $counted ) = ask( array( opted_in( array( 'OUT_OF_STOCK_CONTROL' ) ) ) );
check( 'one request, to getOptedInPrograms, no query string', urls( $wire ), array( PROGRAMS ) );
check( '  a GET with no body, sent as the policy reads are: the user token as Bearer, JSON both ways, 30 seconds', $wire, array( GET_PROGRAMS ) );
check( '  no Trading header of any kind', array_values( array_filter( array_keys( $wire[0]['args']['headers'] ?? array() ), function ( $h ) { return 0 === stripos( $h, 'X-EBAY' ); } ) ), array() );
check( '  not counted against the day\'s calls, as no REST read but the Media API\'s is', $counted, 0 );
check( '  and its answer read: on', said( $got ), 'true' );
check( 'the endpoint, by its constant: the Account API\'s path under api.ebay.com', TCGiant_Sync_API::BASE_URL_PRODUCTION . TCGiant_Sync_API::OPTED_IN_PROGRAMS_ENDPOINT, PROGRAMS );

fresh();
$API->budget_spent = true;
list( $got, $wire, $counted ) = ask( array( opted_in( array() ) ) );
check( 'at the day\'s call ceiling: asked all the same - the ceiling holds Trading calls - and read', array( urls( $wire ), said( $got ), $counted ), array( array( PROGRAMS ), 'false', 0 ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nEVERY ROW OF THE TABLE: ON, OFF, DID NOT SAY, FAILED\n" . str_repeat( '=', 124 ) . "\n";

$rows = array(
	'OUT_OF_STOCK_CONTROL alone: on'                                              => array( opted_in( array( 'OUT_OF_STOCK_CONTROL' ) ), 'true' ),
	'OUT_OF_STOCK_CONTROL beside other programs: on'                              => array( opted_in( array( 'SELLING_POLICY_MANAGEMENT', 'PARTNER_MOTORS_DEALER', 'OUT_OF_STOCK_CONTROL' ) ), 'true' ),
	'OUT_OF_STOCK_CONTROL in another case or with spaces: on (on never lets the light path in)' => array( opted_in( array( ' out_of_stock_control ' ) ), 'true' ),
	'OUT_OF_STOCK_CONTROL beside an entry it cannot read: on'                     => array( answer( 200, array( 'programs' => array( array(), array( 'programType' => 'OUT_OF_STOCK_CONTROL' ) ) ) ), 'true' ),
	'other programs only: off'                                                    => array( opted_in( array( 'SELLING_POLICY_MANAGEMENT', 'PARTNER_MOTORS_DEALER' ) ), 'false' ),
	'an empty list - eBay\'s "not opted in to any": off'                          => array( opted_in( array() ), 'false' ),
	'an empty list beside fields eBay may add: off'                               => array( answer( 200, array( 'programs' => array(), 'warnings' => array() ) ), 'false' ),
	'other programs beside empty errors and warnings: off'                        => array( answer( 200, array( 'programs' => array( array( 'programType' => 'SELLING_POLICY_MANAGEMENT' ) ), 'errors' => array(), 'warnings' => array() ) ), 'false' ),
	'other programs beside eBay\'s warnings: did not say - off never from an answer eBay says it only partly gave' => array( partly( array( 'SELLING_POLICY_MANAGEMENT' ), 'warnings' ), '' ),
	'other programs beside eBay\'s errors: did not say'                           => array( partly( array( 'SELLING_POLICY_MANAGEMENT' ), 'errors' ), '' ),
	'an empty list beside eBay\'s warnings: did not say'                          => array( partly( array(), 'warnings' ), '' ),
	'an empty list beside eBay\'s errors: did not say'                            => array( partly( array(), 'errors' ), '' ),
	'other programs beside warnings that are a word: did not say'                 => array( answer( 200, array( 'programs' => array( array( 'programType' => 'SELLING_POLICY_MANAGEMENT' ) ), 'warnings' => 'Some programs could not be read.' ) ), '' ),
	'OUT_OF_STOCK_CONTROL beside eBay\'s warnings: on - on still wins'            => array( partly( array( 'SELLING_POLICY_MANAGEMENT', 'OUT_OF_STOCK_CONTROL' ), 'warnings' ), 'true' ),
	'OUT_OF_STOCK_CONTROL beside eBay\'s errors: on'                              => array( partly( array( 'OUT_OF_STOCK_CONTROL' ), 'errors' ), 'true' ),
	'no list of programs: did not say'                                            => array( answer( 200, array() ), '' ),
	'programs null: did not say'                                                  => array( answer( 200, array( 'programs' => null ) ), '' ),
	'programs a word: did not say'                                                => array( answer( 200, array( 'programs' => 'OUT_OF_STOCK_CONTROL' ) ), '' ),
	'programs keyed by name, not a list: did not say'                             => array( answer( 200, array( 'programs' => array( 'x' => array( 'programType' => 'SELLING_POLICY_MANAGEMENT' ) ) ) ), '' ),
	'a program with no programType: did not say'                                  => array( answer( 200, array( 'programs' => array( array( 'programType' => 'SELLING_POLICY_MANAGEMENT' ), array() ) ) ), '' ),
	'a programType that is no word: did not say'                                  => array( answer( 200, array( 'programs' => array( array( 'programType' => 7 ) ) ) ), '' ),
	'a programType of nothing: did not say'                                       => array( answer( 200, array( 'programs' => array( array( 'programType' => ' ' ) ) ) ), '' ),
	'programs as words, not objects: did not say'                                 => array( answer( 200, array( 'programs' => array( 'SELLING_POLICY_MANAGEMENT' ) ) ), '' ),
	'a body that is not JSON: did not say'                                        => array( answer( 200, '<html>Service Unavailable</html>' ), '' ),
	'an empty body: did not say'                                                  => array( answer( 200, '' ), '' ),
	'a JSON word: did not say'                                                    => array( answer( 200, '"programs"' ), '' ),
);
foreach ( $rows as $label => $row ) {
	fresh();
	list( $got, $wire, $counted ) = ask( array( $row[0] ) );
	check( $label, array( said( $got ), $wire, $counted, log_lines() ), array( $row[1], array( GET_PROGRAMS ), 0, array() ) );
}

$errors = array(
	'400'                         => array( array( refused( 400, 20400, 'Invalid request.' ) ), 'api_error', 'getOptedInPrograms: eBay API Error 400 (Invalid request.)' ),
	'404, which eBay lists'       => array( array( refused( 404, 20404, 'Not found.', 'The resource was not found.' ) ), 'api_error', 'getOptedInPrograms: eBay API Error 404 (The resource was not found.)' ),
	'404 with no body'            => array( array( answer( 404, '' ) ), 'api_error', 'getOptedInPrograms: eBay API Error 404' ),
	'401, a token eBay refuses'   => array( array( refused( 401, 1001, 'Invalid access token', 'Invalid access token. Check the value of the Authorization HTTP request header.' ) ), 'api_error', 'getOptedInPrograms: eBay API Error 401 (Invalid access token. Check the value of the Authorization HTTP request header.)' ),
	'429'                         => array( array( answer( 429, '' ) ), 'rate_limited', 'getOptedInPrograms: eBay returned HTTP 429 (too many requests).' ),
	'500, three times'            => array( array( answer( 500, '' ), answer( 500, '' ), refused( 500, 20500, 'System error.' ) ), 'api_error', 'getOptedInPrograms: eBay API Error 500 (System error.)' ),
	'400 whose longMessage is empty: its message said' => array( array( refused( 400, 20400, 'Invalid request.', '' ) ), 'api_error', 'getOptedInPrograms: eBay API Error 400 (Invalid request.)' ),
	'400 whose longMessage is spaces: its message said' => array( array( refused( 400, 20400, 'Invalid request.', '  ' ) ), 'api_error', 'getOptedInPrograms: eBay API Error 400 (Invalid request.)' ),
	'400 whose longMessage is no word: its message said' => array( array( answer( 400, array( 'errors' => array( array( 'errorId' => 20400, 'message' => 'Invalid request.', 'longMessage' => array() ) ) ) ) ), 'api_error', 'getOptedInPrograms: eBay API Error 400 (Invalid request.)' ),
	'400 with neither: no words'  => array( array( refused( 400, 20400, ' ', '' ) ), 'api_error', 'getOptedInPrograms: eBay API Error 400' ),
	'a transport failure, three times' => array( array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ), 'http_request_failed', 'getOptedInPrograms: cURL error 28: Operation timed out' ),
);
foreach ( $errors as $label => $row ) {
	fresh();
	list( $got, $wire, $counted ) = ask( $row[0] );
	check( 'a failure - ' . $label . ': never off, named, no fallback, nothing counted', array( said( $got ), message( $got ), array_values( array_unique( $wire, SORT_REGULAR ) ), $counted, get_option( NOTED, null ) ), array( 'error:' . $row[1], $row[2], array( GET_PROGRAMS ), 0, null ) );
}
fresh();
list( $got, $wire ) = ask( array( answer( 500, '' ), opted_in( array() ) ) );
check( 'a 500 then the list: request_with_retry()\'s second attempt read, off', array( said( $got ), count( $wire ) ), array( 'false', 2 ) );
fresh();
list( $got, $wire ) = ask( array( refused( 404, 20404, 'Not found.' ) ) );
check( 'request() logs none of its own errors here: the importer says the failure, once, as a warning (test-delta-renewal.php)', log_lines(), array() );

fresh();
TCGiant_Sync_OAuth::$token = '';
list( $got, $wire, $counted ) = ask( array( opted_in( array() ) ) );
check( 'no token: nothing sent, a failure named, no fallback', array( said( $got ), message( $got ), $wire, $counted ), array( 'error:no_token', 'getOptedInPrograms: No valid eBay token.', array(), 0 ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nTHE FALLBACK: A 403, OR THE TOKEN'S SCOPE REFUSED - GETUSERPREFERENCES ONCE, AS BEFORE 3.51.0\n" . str_repeat( '=', 124 ) . "\n";

fresh();
$day                          = gmdate( 'Y-m-d' );
list( $got, $wire, $counted ) = ask( array( no_scope(), trading_prefs( 'false' ) ) );
$after                        = gmdate( 'Y-m-d' );
check( 'a 403: getOptedInPrograms, then GetUserPreferences, once', array( urls( $wire ), $wire[0] ?? null ), array( array( PROGRAMS, TRADING ), GET_PROGRAMS ) );
check( '  GetUserPreferences\' request as 3.49.2 sent it: POST, the Trading headers, its one field', $wire[1]['args'] ?? null, array(
	'method'  => 'POST',
	'headers' => array(
		'X-EBAY-API-SITEID'              => '0',
		'X-EBAY-API-COMPATIBILITY-LEVEL' => '1323',
		'X-EBAY-API-CALL-NAME'           => 'GetUserPreferences',
		'X-EBAY-API-IAF-TOKEN'           => 'world-token',
		'Content-Type'                   => 'text/xml',
	),
	'body'    => '<?xml version="1.0" encoding="utf-8"?>' . "\n" . '<GetUserPreferencesRequest xmlns="urn:ebay:apis:eBLBaseComponents">' . "\n" . '<ShowOutOfStockControlPreference>true</ShowOutOfStockControlPreference>' . "\n" . '</GetUserPreferencesRequest>',
	'timeout' => 45,
) );
check( '  counted once, as a Trading call; its answer read: off', array( $counted, said( $got ) ), array( 1, 'false' ) );
check( '  the log says so, once, as info, naming both calls and eBay\'s words', log_lines(), array( 'info: eBay\'s Account API would not say whether your Out-of-Stock control is on (getOptedInPrograms: eBay API Error 403 (Insufficient permissions to fulfill the request.)), so it is asked with GetUserPreferences, the Trading call it replaces, instead. Said once a day.' ) );
check( '  the day it said so kept, never autoloaded', array( in_array( get_option( NOTED, null ), array( $day, $after ), true ), $GLOBALS['W']['autoload'][ NOTED ] ?? null ), array( true, 'no' ) );
$day                          = gmdate( 'Y-m-d' );
list( $got, $wire, $counted ) = ask( array( no_scope(), trading_prefs( 'true' ) ) );
$after                        = gmdate( 'Y-m-d' );
check( '  the same day again: asked the same way, on, and not said again', array( urls( $wire ), said( $got ), $counted, $day === $after ? log_lines() : array() ), array( array( PROGRAMS, TRADING ), 'true', 1, array() ) );
update_option( NOTED, '2000-01-01', false );
list( $got ) = ask( array( no_scope(), trading_prefs( '' ) ) );
check( '  another day: said again; GetUserPreferences leaving the field out: did not say', array( count( log_lines() ), said( $got ), in_array( get_option( NOTED, null ), array( $day, $after, gmdate( 'Y-m-d' ) ), true ) ), array( 1, '', true ) );
fresh();
list( $got ) = ask( array( no_scope(), trading_prefs( 'FALSE' ) ) );
check( '  GetUserPreferences\' answer in another case: read as 3.49.2 read it, lower-cased', said( $got ), 'false' );

fresh();
list( $got, $wire ) = ask( array( answer( 403, '' ), trading_prefs( 'false' ) ) );
check( 'a 403 with no body: the status alone falls back', array( urls( $wire ), said( $got ), log_lines() ), array( array( PROGRAMS, TRADING ), 'false', array( 'info: eBay\'s Account API would not say whether your Out-of-Stock control is on (getOptedInPrograms: eBay API Error 403), so it is asked with GetUserPreferences, the Trading call it replaces, instead. Said once a day.' ) ) );
$scope_words = array(
	'a 400 saying the token lacks the scope'         => refused( 400, 1100, 'Access denied', 'The access token does not have the required scope.' ),
	'a 401 saying "Insufficient permissions"'        => refused( 401, 1100, 'Insufficient permissions to fulfill the request.' ),
	'a 401 whose only words name the OAuth scope'    => answer( 401, array( 'errors' => array( array( 'errorId' => 1100, 'message' => 'Invalid OAuth SCOPE' ) ) ) ),
	'a 401 naming the scopes, plural'                => answer( 401, array( 'errors' => array( array( 'errorId' => 1100, 'message' => 'Access denied', 'longMessage' => 'Missing scopes: sell.account' ) ) ) ),
	'a 401 saying OAuth\'s "insufficient_scope"'     => answer( 401, array( 'errors' => array( array( 'errorId' => 1100, 'message' => 'insufficient_scope' ) ) ) ),
);
foreach ( $scope_words as $label => $reply ) {
	fresh();
	list( $got, $wire ) = ask( array( $reply, trading_prefs( 'false' ) ) );
	check( $label . ': falls back too', array( urls( $wire ), said( $got ) ), array( array( PROGRAMS, TRADING ), 'false' ) );
}
fresh();
list( $got, $wire ) = ask( array( answer( 404, array( 'errors' => array( array( 'errorId' => 1, 'message' => 'Not found', 'longMessage' => 'Nothing here, whatever its permissions.' ) ) ) ) ) );
check( 'words of permissions without "insufficient", or of a scope, are not the scope\'s: no fallback', array( urls( $wire ), said( $got ) ), array( array( PROGRAMS ), 'error:api_error' ) );
fresh();
list( $got, $wire ) = ask( array( answer( 401, array( 'errors' => array( 'Insufficient permissions' ) ) ) ) );
check( '  nor words that are no error object eBay sends', array( urls( $wire ), said( $got ) ), array( array( PROGRAMS ), 'error:api_error' ) );
$outages = array(
	'a 500 whose words name a scope'                 => array( answer( 500, '' ), answer( 500, '' ), refused( 500, 20500, 'System error.', 'Out of scope error' ) ),
	'a 500 saying "Insufficient permissions"'        => array( answer( 500, '' ), answer( 500, '' ), refused( 500, 1100, 'Insufficient permissions to fulfill the request.' ) ),
	'a 404 whose words name a scope'                 => array( refused( 404, 20404, 'Not found.', 'No program in this scope.' ) ),
	'a 429 whose words name a scope'                 => array( refused( 429, 20429, 'Too many requests for this scope.' ) ),
);
foreach ( $outages as $label => $replies ) {
	fresh();
	list( $got, $wire, $counted ) = ask( $replies );
	check( $label . ': no fallback - only a 400, 401 or 403 is the token\'s grant - a failure, nothing counted, nothing noted', array( array_values( array_unique( urls( $wire ) ) ), said( $got ) !== 'false', is_wp_error( $got ), $counted, oos_lines(), get_option( NOTED, null ) ), array( array( PROGRAMS ), true, true, 0, array(), null ) );
}
fresh();
list( $got, $wire ) = ask( array( answer( 401, array( 'errors' => array( array( 'errorId' => 1001, 'message' => 'Invalid access token', 'longMessage' => 'Check the telescope.' ) ) ) ) ) );
check( '  nor "scope" inside another word ("telescope"), with a 401', array( urls( $wire ), message( $got ) ), array( array( PROGRAMS ), 'getOptedInPrograms: eBay API Error 401 (Check the telescope.)' ) );
fresh();
list( $got, $wire ) = ask( array( answer( 400, array( 'errors' => array( array( 'errorId' => 20400, 'message' => 'Bad scopeId.' ) ) ) ) ) );
check( '  nor "scope" running into a word ("scopeId"), with a 400', array( urls( $wire ), said( $got ) ), array( array( PROGRAMS ), 'error:api_error' ) );

fresh();
$API->budget_spent = true;
list( $got, $wire, $counted ) = ask( array( no_scope(), trading_prefs( 'false' ) ) );
check( 'the fallback at the day\'s call ceiling: held by trading_api_request(), as a Trading call - not sent, not counted, a failure named', array( urls( $wire ), $counted, said( $got ), message( $got ) ), array( array( PROGRAMS ), 0, 'error:rate_limited', 'GetUserPreferences: Daily API call budget exhausted. Will resume tomorrow.' ) );
fresh();
list( $got, $wire ) = ask( array( no_scope(), answer( 200, '<?xml version="1.0" encoding="UTF-8"?><GetUserPreferencesResponse xmlns="urn:ebay:apis:eBLBaseComponents"><Ack>Failure</Ack><Errors><ShortMessage>Auth token is invalid.</ShortMessage><LongMessage>Validation of the authentication token in API request failed.</LongMessage><ErrorCode>931</ErrorCode><SeverityCode>Error</SeverityCode></Errors></GetUserPreferencesResponse>' ) ) );
check( 'the fallback refused by eBay: a failure, named GetUserPreferences, never off', array( urls( $wire ), said( $got ), 0 === strpos( message( $got ), 'GetUserPreferences: ' ) ), array( array( PROGRAMS, TRADING ), 'error:api_error', true ) );
fresh();
$tcg_libxml = libxml_use_internal_errors( true );
list( $got, $wire ) = ask( array( no_scope(), answer( 404, 'Not Found' ) ) );
libxml_clear_errors();
libxml_use_internal_errors( $tcg_libxml );
check( '  answered with no XML: a failure, named', array( said( $got ), message( $got ) ), array( 'error:invalid_xml', 'GetUserPreferences: Invalid XML from eBay Trading API.' ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nON TO OFF, CONFIRMED: EBAY SAID ON, GETOPTEDINPROGRAMS NOW SAYS OFF - GETUSERPREFERENCES ASKED TOO\n" . str_repeat( '=', 124 ) . "\n";

const DISAGREES = 'info: eBay\'s Account API says your Out-of-Stock control is off (getOptedInPrograms does not list OUT_OF_STOCK_CONTROL), but GetUserPreferences, the Trading call it replaces, says it is on, as eBay said before: on is kept. Said once a day.';

fresh();
$day                          = gmdate( 'Y-m-d' );
list( $got, $wire, $counted ) = ask( array( opted_in( array( 'SELLING_POLICY_MANAGEMENT' ) ), trading_prefs( 'true' ) ), true );
$after                        = gmdate( 'Y-m-d' );
check( 'off, to confirm: getOptedInPrograms, then GetUserPreferences, once, sent as the fallback sends it', array( urls( $wire ), $wire[0] ?? null, $wire[1]['args']['headers']['X-EBAY-API-CALL-NAME'] ?? null, $wire[1]['args']['body'] ?? null ), array( array( PROGRAMS, TRADING ), GET_PROGRAMS, 'GetUserPreferences', '<?xml version="1.0" encoding="utf-8"?>' . "\n" . '<GetUserPreferencesRequest xmlns="urn:ebay:apis:eBLBaseComponents">' . "\n" . '<ShowOutOfStockControlPreference>true</ShowOutOfStockControlPreference>' . "\n" . '</GetUserPreferencesRequest>' ) );
check( '  counted once, as a Trading call; it says on: on given back', array( $counted, said( $got ) ), array( 1, 'true' ) );
check( '  the log says the two disagree, once, as info, naming both calls', log_lines(), array( DISAGREES ) );
check( '  the day it said so kept, never autoloaded; the fallback\'s note untouched', array( in_array( get_option( DISAGREE, null ), array( $day, $after ), true ), $GLOBALS['W']['autoload'][ DISAGREE ] ?? null, get_option( NOTED, null ) ), array( true, 'no', null ) );
$day                          = gmdate( 'Y-m-d' );
list( $got, $wire, $counted ) = ask( array( opted_in( array() ), trading_prefs( 'true' ) ), true );
$after                        = gmdate( 'Y-m-d' );
check( '  the same day again (an empty list this time): asked the same way, on, and not said again', array( urls( $wire ), said( $got ), $counted, $day === $after ? log_lines() : array() ), array( array( PROGRAMS, TRADING ), 'true', 1, array() ) );
update_option( DISAGREE, gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ), false );
list( $got ) = ask( array( opted_in( array() ), trading_prefs( 'TRUE' ) ), true );
check( '  another day: said again; GetUserPreferences\' answer lower-cased', array( log_lines(), said( $got ) ), array( array( DISAGREES ), 'true' ) );

$confirmed = array(
	'GetUserPreferences says off too: off'                    => array( trading_prefs( 'false' ), 'false', '' ),
	'GetUserPreferences leaves the field out: did not say'    => array( trading_prefs( '' ), '', '' ),
	'GetUserPreferences refused by eBay: a failure, named, never off' => array( answer( 200, '<?xml version="1.0" encoding="UTF-8"?><GetUserPreferencesResponse xmlns="urn:ebay:apis:eBLBaseComponents"><Ack>Failure</Ack><Errors><ShortMessage>Auth token is invalid.</ShortMessage><LongMessage>Validation of the authentication token in API request failed.</LongMessage><ErrorCode>931</ErrorCode><SeverityCode>Error</SeverityCode></Errors></GetUserPreferencesResponse>' ), 'error:api_error', 'GetUserPreferences: ' ),
);
foreach ( $confirmed as $label => $row ) {
	fresh();
	list( $got, $wire, $counted ) = ask( array( opted_in( array( 'SELLING_POLICY_MANAGEMENT' ) ), $row[0] ), true );
	check( '  ' . $label . ': counted once, nothing said of a disagreement', array( urls( $wire ), $counted, said( $got ), '' === $row[2] ? '' : substr( message( $got ), 0, strlen( $row[2] ) ), oos_lines(), get_option( DISAGREE, null ) ), array( array( PROGRAMS, TRADING ), 1, $row[1], $row[2], array(), null ) );
}
fresh();
$API->budget_spent = true;
list( $got, $wire, $counted ) = ask( array( opted_in( array() ), trading_prefs( 'false' ) ), true );
check( '  at the day\'s call ceiling: held by trading_api_request() - not sent, not counted - a failure named, never off', array( urls( $wire ), $counted, said( $got ), message( $got ), get_option( DISAGREE, null ) ), array( array( PROGRAMS ), 0, 'error:rate_limited', 'GetUserPreferences: Daily API call budget exhausted. Will resume tomorrow.', null ) );

$unconfirmed = array(
	'on'                       => array( array( opted_in( array( 'OUT_OF_STOCK_CONTROL' ) ) ), 'true' ),
	'did not say'              => array( array( answer( 200, array() ) ), '' ),
	'did not say - a list without it beside eBay\'s warnings' => array( array( partly( array( 'SELLING_POLICY_MANAGEMENT' ), 'warnings' ) ), '' ),
	'did not say - a list without it beside eBay\'s errors'   => array( array( partly( array(), 'errors' ) ), '' ),
	'a failure (a 404)'        => array( array( refused( 404, 20404, 'Not found.' ) ), 'error:api_error' ),
);
foreach ( $unconfirmed as $label => $row ) {
	fresh();
	list( $got, $wire, $counted ) = ask( array_merge( $row[0], array( trading_prefs( 'false' ) ) ), true );
	check( 'to confirm, but getOptedInPrograms says ' . $label . ': nothing to confirm - no Trading call', array( urls( $wire ), $counted, said( $got ) ), array( array( PROGRAMS ), 0, $row[1] ) );
}
fresh();
list( $got, $wire, $counted ) = ask( array( no_scope(), trading_prefs( 'false' ), trading_prefs( 'true' ) ), true );
check( 'to confirm, but refused for the scope: GetUserPreferences\' off is its own answer, not asked twice', array( urls( $wire ), $counted, said( $got ), get_option( DISAGREE, null ) ), array( array( PROGRAMS, TRADING ), 1, 'false', null ) );
fresh();
list( $got, $wire, $counted ) = ask( array( opted_in( array() ), trading_prefs( 'true' ) ) );
check( 'not asked to confirm: off taken as it comes, no Trading call', array( urls( $wire ), $counted, said( $got ) ), array( array( PROGRAMS ), 0, 'false' ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nWHAT IS NOT ASKED, AND WHAT THE PLUGIN SAYS\n" . str_repeat( '=', 124 ) . "\n";

$importer_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-tcgiant-sync-importer.php' );
check( 'the stage line names the call asked', array( substr_count( $importer_src, "stage( 'asking eBay whether Out-of-Stock control is on (getOptedInPrograms)' )" ), substr_count( $importer_src, '(GetUserPreferences)\' )' ) ), array( 1, 0 ) );
check( 'the note\'s day deleted with the plugin\'s data', false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' ), "'" . NOTED . "'," ), true );
check( '  and the disagreement\'s', false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' ), "'" . DISAGREE . "'," ), true );
check( 'GetUserPreferences, the fallback, is still a read a staging copy may send', TCGiant_Sync_API::is_read_call( 'GetUserPreferences' ), true );

done();
