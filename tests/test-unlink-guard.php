<?php
/**
 * Harness: Unlink from a listing still live on eBay, and the push that
 * would list the product twice (3.53.0).
 *
 * Unlink only forgets the link: the listing stays for sale on eBay. A push
 * of the product then made a new listing beside it - the same item listed
 * twice - until a sync linked one of them again. Now the Unlink handler
 * keeps what the product was unlinked from (_ebay_unlinked_from) when that
 * listing was live, judged from what the product holds, and no other
 * product holds it; a push that would make a new listing asks eBay about
 * it first, with the GetItem Link sends: live, refused; ended or gone,
 * forgotten and pushed; no answer, refused and kept. Verify says so with no
 * call. Any link of the product takes the mark off.
 *
 * Loaded for real: the Unlink, Link and Verify handlers, the eBay tab and
 * the products list's eBay column (TCGiant_Sync_Admin);
 * TCGiant_Sync_Listing_Link; the exporter's push (process_single_push(),
 * do_push()), relist and record_listing_made(); TCGiant_Sync_DB::upsert();
 * and the API class's GetItem, with its day's budget, call counter and
 * request, down to the HTTP request, which is played. The sync's links run
 * in support/unlink-guard-import.php.
 *
 * @package TCGiant_Sync
 */

require __DIR__ . '/support/template-world.php';

function check_ajax_referer( $action = -1, $arg = false, $die = true ) { return 1; }
class Harness_Json_Answer extends Exception {
	public $success;
	public $data;
	public function __construct( $success, $data ) { parent::__construct( 'json' ); $this->success = $success; $this->data = $data; }
}
function wp_send_json_success( $data = null ) { throw new Harness_Json_Answer( true, $data ); }
function wp_send_json_error( $data = null ) { throw new Harness_Json_Answer( false, $data ); }
function sanitize_textarea_field( $text ) { return trim( (string) $text ); }
function esc_html_e( $text, $domain = null ) { echo esc_html( $text ); }
function esc_attr_e( $text, $domain = null ) { echo esc_attr( $text ); }
if ( ! function_exists( 'esc_attr__' ) ) {
	function esc_attr__( $text, $domain = null ) { return esc_attr( $text ); }
}
function selected( $a, $b = true, $echo = true ) { $out = ( (string) $a === (string) $b ) ? ' selected="selected"' : ''; if ( $echo ) { echo $out; } return $out; }
function checked( $a, $b = true, $echo = true ) { $out = ( (string) $a === (string) $b ) ? ' checked="checked"' : ''; if ( $echo ) { echo $out; } return $out; }
function wp_create_nonce( $action = -1 ) { return 'nonce'; }
function date_i18n( $format, $time = false ) { return gmdate( (string) $format, $time ? (int) $time : time() ); }
function woocommerce_wp_select( $args ) {}
function woocommerce_wp_text_input( $args ) {}
function get_terms( $args = array() ) { return array(); }
function get_post_field( $field, $id ) { return ''; }
function get_post_type( $id ) {
	$post = $GLOBALS['W']['posts'][ (int) $id ] ?? null;
	return $post ? $post->post_type : false;
}
function get_post_status( $id ) {
	$post = $GLOBALS['W']['posts'][ (int) $id ] ?? null;
	return $post ? $post->post_status : false;
}

// The HTTP request a Trading call ends in, played: what each call is
// answered from $W['wire'] by its name, and every request kept in $W['sent'].
// Nothing leaves the machine.
function wp_remote_request( $url, $args = array() ) {
	$call = (string) ( $args['headers']['X-EBAY-API-CALL-NAME'] ?? '' );
	$GLOBALS['W']['sent'][] = array(
		'url'  => $url,
		'call' => $call,
		'site' => (string) ( $args['headers']['X-EBAY-API-SITEID'] ?? '' ),
		'body' => (string) ( $args['body'] ?? '' ),
	);
	return array( 'response' => array( 'code' => isset( $GLOBALS['W']['wire'][ $call ] ) ? 200 : 400 ), 'body' => (string) ( $GLOBALS['W']['wire'][ $call ] ?? '' ) );
}
function wp_remote_retrieve_response_code( $response ) { return $response['response']['code']; }
function wp_remote_retrieve_body( $response ) { return $response['body']; }
function wp_remote_retrieve_header( $response, $header ) { return ''; }
function wp_rand( $min = 0, $max = 0 ) { return (int) $min; }

// What a push and the eBay tab need of the plugin's other classes, played.
class TCGiant_Sync_Runtime {
	public static function __callStatic( $name, $args ) { return null; }
}
class TCGiant_Sync_Inventory {
	const SETTLE_KEYS         = array();
	const AUCTION_LISTED_KEY  = '_tcgiant_auction_listed';
	const AUCTION_FIGURE_KEYS = array();
	public static function __callStatic( $name, $args ) { return null; }
	public static function restocked_after_website_sale( $product_id ) { return 0; }
	public static $settled = array();
	public static function listing_already_settled( $product_id, $item_id ) { return isset( self::$settled[ $product_id . '|' . $item_id ] ); }
	public static function apply_ended_listing_stock( $product_id, $listed, $sold, $item = null ) {
		self::$settled[ $product_id . '|' . get_post_meta( $product_id, '_ebay_item_id', true ) ] = true;
		return (int) wc_get_product( $product_id )->get_stock_quantity();
	}
}
class TCGiant_Sync_Mapper {
	public static function __callStatic( $name, $args ) { return ''; }
}

/**
 * The database: the products sharing a listing from the products' meta
 * (TCGiant_Sync_Listing_Link::find_products_sharing_item_id()), the day's
 * count of eBay calls from $day_count, the Listings table there or not, and
 * every write kept.
 */
class Unlink_World_DB extends Template_World_DB {
	public $insert_id = 0;
	public $day_count = 0;
	public $table     = false;
	public $queries   = array();
	public $inserted  = array();
	public function get_col( $query ) {
		list( $sql, $args ) = is_array( $query ) ? $query : array( (string) $query, array() );
		if ( false === strpos( $sql, "pm.meta_key = '_ebay_item_id'" ) || false === strpos( $sql, 'pm.post_id != %d' ) ) {
			return parent::get_col( $query );
		}
		$out = array();
		foreach ( $GLOBALS['W']['meta'] as $id => $meta ) {
			$post = $GLOBALS['W']['posts'][ $id ] ?? null;
			if ( (int) $id !== (int) $args[1] && (string) ( $meta['_ebay_item_id'] ?? "\0" ) === (string) $args[0]
				&& $post && 'product' === $post->post_type && 'trash' !== $post->post_status ) {
				$out[] = (string) $id;
			}
		}
		return $out;
	}
	public function get_var( $query ) {
		list( $sql, $args ) = is_array( $query ) ? $query : array( (string) $query, array() );
		if ( false !== strpos( $sql, 'SELECT option_value FROM' ) ) {
			return 0 === strpos( (string) ( $args[0] ?? '' ), TCGiant_Sync_API::CALL_COUNT_PREFIX ) ? (string) $this->day_count : null;
		}
		if ( false !== strpos( $sql, 'SHOW TABLES' ) ) {
			return $this->table ? $args[0] : null;
		}
		if ( false !== strpos( $sql, 'SELECT id FROM' ) ) {
			return null;
		}
		return parent::get_var( $query );
	}
	public function query( $query ) { $this->queries[] = $query; return 0; }
	public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }
	public function insert( $table, $data, $format = null ) { $this->inserted[] = array( $table, $data ); $this->insert_id = count( $this->inserted ); return 1; }
	public function update( $table, $data, $where, $format = null, $where_format = null ) { return 1; }
	public function delete( $table, $where = array(), $format = null ) { return 0; }
	/** The day's call counter's increments. */
	public function counted() {
		$n = 0;
		foreach ( $this->queries as $q ) {
			if ( is_array( $q ) && 0 === strpos( ltrim( $q[0] ), 'INSERT INTO wp_options' ) && 0 === strpos( (string) ( $q[1][0] ?? '' ), TCGiant_Sync_API::CALL_COUNT_PREFIX ) ) {
				$n++;
			}
		}
		return $n;
	}
}
$GLOBALS['wpdb'] = new Unlink_World_DB();
$wpdb            = $GLOBALS['wpdb'];

require dirname( __DIR__ ) . '/includes/class-tcgiant-sync-db.php';
require dirname( __DIR__ ) . '/includes/class-tcgiant-sync-listing-link.php';
require dirname( __DIR__ ) . '/admin/class-tcgiant-sync-admin.php';

/**
 * eBay as template-world.php plays it, except GetItem on $wire: then it is
 * the real API class's, down to the HTTP request - the day's budget, the
 * call counter, eBay's XML read back - and only what reached
 * wp_remote_request() was sent.
 */
class Unlink_World_API extends Template_World_API {
	public $wire  = false;
	public $asked = array();
	public function trading_api_request( $call_name, $xml_body, $allow_retry = true, $max_body_bytes = 0 ) {
		if ( $this->wire && 'GetItem' === $call_name ) {
			$this->asked[] = $call_name;
			return TCGiant_Sync_API::trading_api_request( $call_name, $xml_body, $allow_retry, $max_body_bytes );
		}
		return parent::trading_api_request( $call_name, $xml_body, $allow_retry, $max_body_bytes );
	}
}
$API = new Unlink_World_API();
$GLOBALS['API'] = $API;
$tcg_slot->setValue( null, $API );
$exp_slot = new ReflectionProperty( 'TCGiant_Sync_Exporter', '_instance' );
if ( PHP_VERSION_ID < 80100 ) {
	$exp_slot->setAccessible( true );
}
$exp_slot->setValue( null, exporter() );
$table_slot = new ReflectionProperty( 'TCGiant_Sync_DB', 'table_exists' );
if ( PHP_VERSION_ID < 80100 ) {
	$table_slot->setAccessible( true );
}
$table_slot->setValue( null, false );

TCGiant_Sync_OAuth::$settings['export_category_id'] = '29223';
$GLOBALS['W']['options']['date_format'] = 'Y-m-d';
set_transient( 'tcgiant_ebay_user_id', 'harness_seller', DAY_IN_SECONDS );
$API->answers['VerifyAddFixedPriceItem'] = array( 'Ack' => 'Success', 'Fees' => array( 'Fee' => array( array( 'Name' => 'InsertionFee', 'Fee' => '0.30' ) ) ) );

const LIVE_REFUSAL    = 'Not pushed: this product was unlinked from eBay listing %s, which is still live on eBay, so pushing would list it twice. End that listing on eBay, or link this product back to it, then push again.';
const UNKNOWN_REFUSAL = 'Not pushed: could not check whether eBay listing %s, which this product was unlinked from, is still live (%s). Try again later.';
const VERIFY_LINE     = 'A push would be refused while eBay listing %s, which this product was unlinked from, is still live on eBay, so that it is not listed twice. End that listing on eBay, or link this product back to it.';
const UNLINKED_NOTE   = 'Unlinked from eBay listing %1$s on %2$s, while it was still live. Link it back with that number, or end it on eBay before pushing this product as a new listing.';
const RELIST_REFUSAL  = 'Not pushed: eBay listing %1$s, which this product was unlinked from, was relisted on eBay as %2$s, so pushing could list it twice. Link this product to %2$s, or end that listing on eBay, then push again.';

/** A listing still live, as a product linked to it holds it. */
const LIVE = array(
	'_ebay_listing_status'   => 'Active',
	'_ebay_site'             => 'US',
	'_ebay_listing_type'     => 'FixedPriceItem',
	'_ebay_listing_duration' => 'GTC',
	'_ebay_end_time'         => '2099-01-01T00:00:00.000Z',
);

function admin() {
	static $a = null;
	if ( null === $a ) {
		$a = ( new ReflectionClass( 'TCGiant_Sync_Admin' ) )->newInstanceWithoutConstructor();
	}
	return $a;
}

/** Product $id, published (or $status), with these meta and nothing else. */
function product( $id, array $meta = array(), $status = 'publish' ) {
	$GLOBALS['W']['posts'][ $id ] = new WP_Post( array( 'ID' => $id, 'post_type' => 'product', 'post_status' => $status, 'post_title' => 'Card ' . $id, 'post_name' => 'card-' . $id ) );
	unset( $GLOBALS['W']['meta'][ $id ] );
	new WC_Product( $id, array( 'name' => 'Card ' . $id, 'description' => 'A card.', 'status' => $status ) );
	foreach ( $meta as $key => $value ) {
		update_post_meta( $id, $key, $value );
	}
	return $id;
}

/** A handler run as its button's request: answered OK or not, and its message. */
function ajax( $method, array $post ) {
	$_POST = $post;
	try {
		admin()->$method();
	} catch ( Harness_Json_Answer $answer ) {
		$_POST = array();
		return array( $answer->success, (string) ( $answer->data['message'] ?? '' ) );
	}
	$_POST = array();
	return array( null, 'no answer' );
}
function unlink_product( $id ) { return ajax( 'ajax_unlink_ebay', array( 'product_id' => (string) $id ) ); }
function link_product( $id, $item_id ) { return ajax( 'ajax_link_ebay', array( 'product_id' => (string) $id, 'ebay_item_id' => $item_id ) ); }

function mark( $id ) { return get_post_meta( $id, '_ebay_unlinked_from', true ); }

/** A mark as the Unlink handler writes it. */
function a_mark( $item_id, $at = 1700000000 ) { return array( 'item' => $item_id, 'site' => 'US', 'at' => $at ); }

/** eBay's GetItem answer for a listing of the shop's, as the API class gives it back. */
function listing_answer( $item_id, $status = 'Active', array $extra = array() ) {
	return array( 'Ack' => 'Success', 'Item' => $extra + array(
		'ItemID'         => $item_id,
		'Title'          => 'Listing ' . $item_id,
		'ListingType'    => 'FixedPriceItem',
		'Quantity'       => '1',
		'Site'           => 'US',
		'Seller'         => array( 'UserID' => 'harness_seller' ),
		'SellingStatus'  => array( 'ListingStatus' => $status, 'QuantitySold' => '0', 'CurrentPrice' => '9.99' ),
		'ListingDetails' => array( 'StartTime' => '2026-01-05T10:00:00.000Z', 'EndTime' => '2099-01-05T10:00:00.000Z' ),
	) );
}

/** The same, as eBay sends it, for the played HTTP request. */
function getitem_xml( $item_id, $status ) {
	return '<?xml version="1.0" encoding="UTF-8"?><GetItemResponse xmlns="urn:ebay:apis:eBLBaseComponents"><Ack>Success</Ack><Item><ItemID>' . $item_id . '</ItemID><Title>Listing ' . $item_id . '</Title><ListingType>FixedPriceItem</ListingType><Quantity>1</Quantity><Site>US</Site>'
		. '<Seller><UserID>harness_seller</UserID></Seller><SellingStatus><ListingStatus>' . $status . '</ListingStatus><QuantitySold>0</QuantitySold><CurrentPrice currencyID="USD">9.99</CurrentPrice></SellingStatus>'
		. '<ListingDetails><StartTime>2026-01-05T10:00:00.000Z</StartTime><EndTime>2099-01-05T10:00:00.000Z</EndTime></ListingDetails></Item></GetItemResponse>';
}

/** eBay's GetItem answer for a listing that is over and was relisted as $relist, as the API class gives it back. */
function relisted_answer( $item_id, $relist, $status = 'Completed' ) {
	return listing_answer( $item_id, $status, array( 'ListingDetails' => array( 'StartTime' => '2026-01-05T10:00:00.000Z', 'EndTime' => '2026-02-04T10:00:00.000Z', 'RelistedItemID' => $relist ) ) );
}

/** The same, as eBay sends it, for the played HTTP request. */
function relisted_xml( $item_id, $relist ) {
	return str_replace( '<EndTime>2099-01-05T10:00:00.000Z</EndTime>', '<EndTime>2026-02-04T10:00:00.000Z</EndTime><RelistedItemID>' . $relist . '</RelistedItemID>', getitem_xml( $item_id, 'Completed' ) );
}

/** eBay's refusal, as it sends it: one error, or a list. */
function failure_xml( array $codes ) {
	$errors = '';
	foreach ( $codes as $code ) {
		$errors .= '<Errors><ShortMessage>Item not found.</ShortMessage><LongMessage>The item ID you entered is invalid, or the item has been removed.</LongMessage><ErrorCode>' . $code . '</ErrorCode><SeverityCode>Error</SeverityCode><ErrorClassification>RequestError</ErrorClassification></Errors>';
	}
	return '<?xml version="1.0" encoding="UTF-8"?><GetItemResponse xmlns="urn:ebay:apis:eBLBaseComponents"><Ack>Failure</Ack>' . $errors . '</GetItemResponse>';
}

/** The push, as Action Scheduler runs it: the calls it made, and what it left on the product. */
function push( $id ) {
	$GLOBALS['API']->calls = array();
	$GLOBALS['API']->asked = array();
	$GLOBALS['W']['sent']  = array();
	$from                  = count( $GLOBALS['W']['log'] );
	exporter()->process_single_push( $id );
	return array(
		'calls'  => array_column( $GLOBALS['API']->calls, 0 ),
		'asked'  => $GLOBALS['API']->asked,
		'sent'   => array_column( $GLOBALS['W']['sent'], 'call' ),
		'status' => (string) get_post_meta( $id, '_ebay_export_status', true ),
		'error'  => (string) get_post_meta( $id, '_ebay_export_error', true ),
		'item'   => (string) get_post_meta( $id, '_ebay_item_id', true ),
		'mark'   => mark( $id ),
		'log'    => array_slice( $GLOBALS['W']['log'], $from ),
	);
}

/** The lines logged at a level. */
function at_level( array $log, $level ) {
	return array_values( array_map( function ( $l ) { return $l[1]; }, array_filter( $log, function ( $l ) use ( $level ) { return $l[0] === $level; } ) ) );
}

/** Product $id's eBay tab. */
function tab( $id ) {
	$GLOBALS['post'] = (object) array( 'ID' => $id );
	ob_start();
	admin()->render_ebay_listing_panel();
	return ob_get_clean();
}

/** Product $id's eBay column in the products list. */
function column( $id ) {
	ob_start();
	admin()->render_ebay_column( 'tcgiant_ebay', $id );
	return ob_get_clean();
}

/** An attribute of the first tag a pattern finds, as the browser reads it, or null. */
function attribute( $html, $tag_pattern, $name ) {
	if ( ! preg_match( $tag_pattern, $html, $tag ) || ! preg_match( '#\s' . preg_quote( $name, '#' ) . '="([^"]*)"#', $tag[0], $m ) ) {
		return null;
	}
	return array( 'raw' => $m[1], 'read' => html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) );
}

// ─────────────────────────────────────────────────────────────────────────────
echo "\nUNLINK KEEPS WHAT A LIVE LISTING WAS (U1, U2)\n" . str_repeat( '=', 124 ) . "\n";

product( 701, LIVE + array( '_ebay_item_id' => '110000000701' ) );
$before = time();
$said   = unlink_product( 701 );
$after  = time();
$m701   = mark( 701 );
check( 'a live listing unlinked: answered as before', $said, array( true, 'Unlinked from eBay listing 110000000701. The eBay listing itself was not changed.' ) );
check( '  the link is gone', get_post_meta( 701, '_ebay_item_id', true ), '' );
check( '  what it was unlinked from is kept: item, site, time', array( is_array( $m701 ) ? array_keys( $m701 ) : $m701, $m701['item'] ?? null, $m701['site'] ?? null ), array( array( 'item', 'site', 'at' ), '110000000701', 'US' ) );
check( '  the time a Unix time, read at the unlink', is_int( $m701['at'] ?? null ) && $m701['at'] >= $before && $m701['at'] <= $after, true );
check( '  and no eBay call made', $API->calls, array() );

product( 702, array( '_ebay_listing_status' => 'Ended' ) + LIVE + array( '_ebay_item_id' => '110000000702' ) );
unlink_product( 702 );
check( 'a listing the product holds as Ended: nothing kept', mark( 702 ), '' );

product( 703, array( '_ebay_listing_duration' => 'Days_7', '_ebay_end_time' => '2020-01-01T00:00:00.000Z' ) + LIVE + array( '_ebay_item_id' => '110000000703' ) );
unlink_product( 703 );
check( 'a 7-day listing whose end time has passed, judged ended as the products list judges it: nothing kept', mark( 703 ), '' );

product( 704, LIVE + array( '_ebay_item_id' => '110000000704' ) );
product( 705, LIVE + array( '_ebay_item_id' => '110000000704' ) );
check( 'a live listing another product still holds - the copy the button is for', unlink_product( 705 )[0], true );
check( '  nothing kept on the copy: the other product has the listing', mark( 705 ), '' );
check( '  and the other product keeps its link', get_post_meta( 704, '_ebay_item_id', true ), '110000000704' );

product( 706, LIVE + array( '_ebay_item_id' => '110000000706' ) );
product( 707, LIVE + array( '_ebay_item_id' => '110000000706' ), 'trash' );
unlink_product( 706 );
check( 'a live listing only a trashed product also holds: kept, as nothing here has it', mark( 706 )['item'] ?? null, '110000000706' );

product( 708 );
check( 'a product with no link: answered as before', unlink_product( 708 ), array( true, 'This product was not linked to an eBay listing.' ) );
check( '  nothing kept', mark( 708 ), '' );

product( 709, array( '_ebay_site' => 'UK' ) + LIVE + array( '_ebay_item_id' => '110000000709' ) );
unlink_product( 709 );
check( 'unlinked from a live listing on eBay UK: its site kept with it', array( mark( 709 )['item'] ?? null, mark( 709 )['site'] ?? null ), array( '110000000709', 'UK' ) );
$API->answers['GetItem'] = listing_answer( '110000000719' );
check( '  linked to another listing', link_product( 709, '110000000719' )[0], true );
check( '  which takes it off (U5)', mark( 709 ), '' );
unlink_product( 709 );
check( '  unlinked from that one, still live: kept for it instead', mark( 709 )['item'] ?? null, '110000000719' );
unset( $API->answers['GetItem'] );

// Not possible through the plugin, which takes it off at every link; a
// product holding one from before anyway, linked to a listing that ended.
product( 710, array( '_ebay_listing_status' => 'Ended' ) + LIVE + array( '_ebay_item_id' => '110000000710', '_ebay_unlinked_from' => a_mark( '110000000777' ) ) );
unlink_product( 710 );
check( 'an old one is taken with the rest of the link, and an ended listing leaves none', mark( 710 ), '' );

// An unfinished push, kept across the Unlink for the Link that follows, as before.
product( 711, LIVE + array( '_ebay_item_id' => '110000000711', '_ebay_export_status' => 'pushing', '_ebay_export_error' => '', '_ebay_push_attempt' => 1700000000 ) );
unlink_product( 711 );
check( 'a product whose push did not finish: kept with what that push said', array( mark( 711 )['item'] ?? null, get_post_meta( 711, '_ebay_export_status', true ), get_post_meta( 711, '_ebay_push_attempt', true ) ), array( '110000000711', 'failed', 1700000000 ) );

echo "\n  copies\n";
check( 'WooCommerce\'s duplicator is told to leave it out', in_array( '_ebay_unlinked_from', TCGiant_Sync_Listing_Link::duplicate_exclude_meta( array() ), true ), true );
check( '  it is one of the keys that name a listing', in_array( '_ebay_unlinked_from', TCGiant_Sync_Listing_Link::listing_identity_meta_keys(), true ), true );
product( 712, array( '_ebay_unlinked_from' => a_mark( '110000000701' ) ) );
TCGiant_Sync_Listing_Link::on_product_duplicated( wc_get_product( 712 ), wc_get_product( 701 ) );
check( '  a copy that carries it anyway loses it (WooCommerce\'s duplicate)', mark( 712 ), '' );
product( 713, array( '_ebay_unlinked_from' => a_mark( '110000000701' ) ) );
TCGiant_Sync_Listing_Link::on_third_party_duplicate( 713 );
check( '  and so does one another plugin copies', mark( 713 ), '' );
check( '  the original keeps its own', mark( 701 )['item'] ?? null, '110000000701' );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nWHAT THE UNLINK BUTTONS ASK FIRST (U3)\n" . str_repeat( '=', 124 ) . "\n";

product( 720, LIVE + array( '_ebay_item_id' => '110000000720' ) );
$confirm = attribute( tab( 720 ), '#<button[^>]*id="tc-unlink-ebay-btn"[^>]*>#', 'data-confirm' );
check( 'the eBay tab, a live listing: the words', $confirm['read'] ?? null, 'eBay listing 110000000720 is still live. Unlinking leaves it for sale on eBay, and this product can\'t be pushed as a new listing until that listing has ended or is linked to a product again. To stop selling it, use End Listing instead. Unlink anyway?' );
check( '  escaped in the attribute', false !== strpos( $confirm['raw'] ?? '', 'can&#039;t be pushed' ) && false === strpos( $confirm['raw'] ?? '', "'" ), true );

product( 721, array( '_ebay_listing_status' => 'Ended' ) + LIVE + array( '_ebay_item_id' => '110000000721' ) );
check( 'the eBay tab, an ended listing', attribute( tab( 721 ), '#<button[^>]*id="tc-unlink-ebay-btn"[^>]*>#', 'data-confirm' )['read'] ?? null, 'Forget the link to eBay listing 110000000721? The listing itself is not changed.' );

product( 727, LIVE + array( '_ebay_item_id' => '110000000727' ) );
product( 728, LIVE + array( '_ebay_item_id' => '110000000727' ) );
product( 729, array( '_ebay_listing_status' => 'Ended' ) + LIVE + array( '_ebay_item_id' => '110000000727' ) );
$shared_words = "Unlink this product from eBay listing 110000000727, which it shares with another product?\n\nThis only removes the link stored in WordPress. The eBay listing itself is NOT changed or ended.";
check( 'the eBay tab, a live listing another product shares: the products list\'s words', array( attribute( tab( 728 ), '#<button[^>]*id="tc-unlink-ebay-btn"[^>]*>#', 'data-confirm' )['read'] ?? null, attribute( column( 728 ), '#<button[^>]*tc-ebay-btn-unlink[^>]*>#', 'data-confirm' )['read'] ?? null ), array( $shared_words, $shared_words ) );
check( '  and one held ended: the same', attribute( tab( 729 ), '#<button[^>]*id="tc-unlink-ebay-btn"[^>]*>#', 'data-confirm' )['read'] ?? null, $shared_words );
unlink_product( 728 );
check( '  as the Unlink keeps no mark for it', array( get_post_meta( 728, '_ebay_item_id', true ), mark( 728 ) ), array( '', '' ) );

product( 722, LIVE + array( '_ebay_item_id' => '110000000722' ) );
product( 723, LIVE + array( '_ebay_item_id' => '110000000722' ) );
$html = column( 723 );
check( 'the products list, a product sharing a listing: the listing named', attribute( $html, '#<button[^>]*tc-ebay-btn-unlink[^>]*>#', 'data-confirm' )['read'] ?? null, "Unlink this product from eBay listing 110000000722, which it shares with another product?\n\nThis only removes the link stored in WordPress. The eBay listing itself is NOT changed or ended." );
check( '  and in its title', attribute( $html, '#<button[^>]*tc-ebay-btn-unlink[^>]*>#', 'title' )['read'] ?? null, 'This product shares eBay listing 110000000722 with another product. Unlink it so it can be listed separately. The eBay listing is not changed.' );
product( 724, LIVE + array( '_ebay_item_id' => '110000000724' ) );
check( '  no Unlink there for a product that shares nothing, as before', false !== strpos( column( 724 ), 'tc-ebay-btn-unlink' ), false );
product( 725, LIVE + array( '_ebay_item_id' => '1100<b>725' ) );
product( 726, LIVE + array( '_ebay_item_id' => '1100<b>725' ) );
$html = column( 726 );
check( '  escaped there too: the words read as written, the number never markup', array( attribute( $html, '#<button[^>]*tc-ebay-btn-unlink[^>]*>#', 'data-confirm' )['read'] ?? null, false !== strpos( $html, 'eBay listing 1100&lt;b&gt;725, which it shares' ) ), array( "Unlink this product from eBay listing 1100<b>725, which it shares with another product?\n\nThis only removes the link stored in WordPress. The eBay listing itself is NOT changed or ended.", true ) );

$src = (string) file_get_contents( dirname( __DIR__ ) . '/admin/class-tcgiant-sync-admin.php' );
check( 'the tab\'s script asks what the page says', false !== strpos( $src, "if(!window.confirm(\$b.attr('data-confirm')||" ), true );
check( 'the list\'s script asks what the page says', false !== strpos( $src, "if (!confirm(btn.attr('data-confirm') || " ), true );
check( '  neither script judges the listing itself: no "still live" in either', 1 === substr_count( $src, 'is still live. Unlinking leaves it for sale on eBay' ), true );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nA PUSH THAT WOULD MAKE A NEW LISTING ASKS EBAY FIRST (U4)\n" . str_repeat( '=', 124 ) . "\n";

product( 730, array( '_ebay_unlinked_from' => a_mark( '110000000730' ) ) );
$API->answers['GetItem'] = listing_answer( '110000000730', 'Active' );
$r = push( 730 );
check( 'still live: GetItem, and nothing else sent', $r['calls'], array( 'GetItem' ) );
check( '  asked about the listing it was unlinked from', false !== strpos( $API->calls[0][1] ?? '', '<ItemID>110000000730</ItemID>' ), true );
check( '  refused, in the export status and error as any refusal', array( $r['status'], $r['error'] ), array( 'error', sprintf( LIVE_REFUSAL, '110000000730' ) ) );
check( '  logged as an error, with the same words', at_level( $r['log'], 'error' ), array( sprintf( 'Export failed for "Card 730" (WC #730): %s', sprintf( LIVE_REFUSAL, '110000000730' ) ) ) );
check( '  still unlinked, and the mark kept', array( $r['item'], $r['mark']['item'] ?? null ), array( '', '110000000730' ) );
$guard_getitem = $API->calls[0][1] ?? null;

// Linked back to it, as the refusal says: Link's GetItem is the push's.
check( 'linked back to it, as the refusal says', link_product( 730, '110000000730' )[0], true );
$link_getitem = $API->calls[ count( $API->calls ) - 1 ][1] ?? null;
check( '  the GetItem Link sent is the one the push sent', array( $API->calls[ count( $API->calls ) - 1 ][0] ?? null, $link_getitem ), array( 'GetItem', $guard_getitem ) );
check( '  the mark taken off (U5)', mark( 730 ), '' );
unset( $API->answers['GetItem'] );

product( 731, array( '_ebay_unlinked_from' => a_mark( '110000000731' ), '_ebay_export_status' => 'failed', '_ebay_export_error' => 'The push of "Card 731" (WC #731) did not finish - your server stopped it.' ) );
$API->answers['GetItem'] = listing_answer( '110000000731', 'Active' );
$r = push( 731 );
check( 'still live, after a push that did not finish: refused as any push then is, that push still said', array( $r['calls'], $r['status'], $r['error'] ), array( array( 'GetItem' ), 'failed', 'The push of "Card 731" (WC #731) did not finish - your server stopped it.' . TCGiant_Sync_Exporter::REFUSED_AFTER_UNFINISHED . sprintf( LIVE_REFUSAL, '110000000731' ) ) );

foreach ( array( 'Completed', 'Ended' ) as $n => $status ) {
	$id = 732 + $n;
	product( $id, array( '_ebay_unlinked_from' => a_mark( '1100000007' . $id ) ) );
	$API->answers['GetItem'] = listing_answer( '1100000007' . $id, $status );
	$r = push( $id );
	check( "eBay says $status: GetItem, then the new listing", $r['calls'], array( 'GetItem', 'AddFixedPriceItem' ) );
	check( '  pushed and linked to it, the mark gone', array( $r['status'], $r['item'], $r['mark'] ), array( 'pushed', '110000000001', '' ) );
	check( '  one line said, naming the listing', count( array_keys( at_level( $r['log'], 'info' ), sprintf( 'Push of WC #%1$d: eBay listing %2$s, which it was unlinked from, is no longer live (%3$s), so it is pushed as a new listing.', $id, '1100000007' . $id, $status ), true ) ), 1 );
}

product( 734, array( '_ebay_unlinked_from' => a_mark( '110000000734' ) ) );
$API->answers['GetItem'] = new WP_Error( 'api_error', 'The item ID you entered is invalid, or the item has been removed.', array( 'Ack' => 'Failure', 'Errors' => array( 'ShortMessage' => 'Item not found.', 'ErrorCode' => '17', 'SeverityCode' => 'Error' ) ) );
$r = push( 734 );
check( 'eBay says it has no such item (17): as ended', array( $r['calls'], $r['status'], $r['mark'] ), array( array( 'GetItem', 'AddFixedPriceItem' ), 'pushed', '' ) );
check( '  said so', in_array( 'Push of WC #734: eBay listing 110000000734, which it was unlinked from, is no longer live (not on this eBay account), so it is pushed as a new listing.', at_level( $r['log'], 'info' ), true ), true );
product( 735, array( '_ebay_unlinked_from' => a_mark( '110000000735' ) ) );
$API->answers['GetItem'] = new WP_Error( 'api_error', 'Item not found.', array( 'Ack' => 'Failure', 'Errors' => array( array( 'ErrorCode' => '21917062', 'SeverityCode' => 'Warning' ), array( 'ErrorCode' => '231', 'SeverityCode' => 'Error' ) ) ) );
check( 'or that it is not this account\'s (231), among others', push( 735 )['calls'], array( 'GetItem', 'AddFixedPriceItem' ) );

// The mark goes when eBay says the listing is over, not only when the new
// one is made: a new listing eBay then refuses leaves nothing to ask again.
product( 737, array( '_ebay_unlinked_from' => a_mark( '110000000737' ) ) );
$API->answers['GetItem']           = listing_answer( '110000000737', 'Completed' );
$API->answers['AddFixedPriceItem'] = new WP_Error( 'api_error', 'The category is not valid.', array( 'Ack' => 'Failure', 'Errors' => array( 'ErrorCode' => '87', 'SeverityCode' => 'Error' ) ) );
$r = push( 737 );
check( 'ended, and eBay then refuses the new listing: the mark gone all the same', array( $r['calls'], $r['status'], $r['item'], $r['mark'] ), array( array( 'GetItem', 'AddFixedPriceItem' ), 'error', '', '' ) );
unset( $API->answers['AddFixedPriceItem'] );
check( '  so the next push asks nothing', push( 737 )['calls'], array( 'AddFixedPriceItem' ) );

echo "\n  over, but relisted on eBay\n";
product( 900, array( '_ebay_unlinked_from' => a_mark( '110000000900', 1700000000 ) ) );
$API->answers['GetItem'] = relisted_answer( '110000000900', '110000000901' );
$r = push( 900 );
check( 'eBay says it is over but was relisted: GetItem, and nothing else sent', $r['calls'], array( 'GetItem' ) );
check( '  refused, naming both, in the export status and error as any refusal', array( $r['status'], $r['error'] ), array( 'error', sprintf( RELIST_REFUSAL, '110000000900', '110000000901' ) ) );
check( '  logged as an error, with the same words', at_level( $r['log'], 'error' ), array( sprintf( 'Export failed for "Card 900" (WC #900): %s', sprintf( RELIST_REFUSAL, '110000000900', '110000000901' ) ) ) );
check( '  the mark moved to the relist, its site and time kept', $r['mark'], array( 'item' => '110000000901', 'site' => 'US', 'at' => 1700000000 ) );
check( '  not said to be over', count( preg_grep( '/no longer live/', at_level( $r['log'], 'info' ) ) ), 0 );
$html = tab( 900 );
preg_match( '#<p class="tc-unlinked-from"[^>]*>(.*?)</p>#s', $html, $note );
check( '  the eBay tab names the relist, and fills it in for Link', array( trim( html_entity_decode( $note[1] ?? '', ENT_QUOTES, 'UTF-8' ) ), attribute( $html, '#<input[^>]*id="tc-link-item-id"[^>]*>#', 'value' )['read'] ?? null ), array( sprintf( UNLINKED_NOTE, '110000000901', '2023-11-14' ), '110000000901' ) );
$API->answers['GetItem'] = relisted_answer( '110000000901', '110000000902', 'Active' );
$r = push( 900 );
check( '  the next push asks eBay about the relist, once: live, refused', array( $r['calls'], $r['error'], $r['mark']['item'] ?? null ), array( array( 'GetItem' ), sprintf( LIVE_REFUSAL, '110000000901' ), '110000000901' ) );
check( '    asked about the relist, not the old one', false !== strpos( $API->calls[0][1] ?? '', '<ItemID>110000000901</ItemID>' ), true );
check( '  linked to the relist, as the refusal says: the mark gone', array( link_product( 900, '110000000901' )[0], mark( 900 ) ), array( true, '' ) );

product( 901, array( '_ebay_unlinked_from' => a_mark( '110000000911' ) ) );
$API->answers['GetItem'] = relisted_answer( '110000000911', '110000000912', 'Ended' );
check( 'Ended and relisted: the same', array( push( 901 )['calls'], mark( 901 )['item'] ?? null ), array( array( 'GetItem' ), '110000000912' ) );
product( 902, array( '_ebay_unlinked_from' => a_mark( '110000000921' ) ) );
$API->answers['GetItem'] = relisted_answer( '110000000921', " 110000000922\n" );
$r = push( 902 );
check( '  a relist number with spaces round it: read trimmed', array( $r['calls'], $r['error'], $r['mark']['item'] ?? null ), array( array( 'GetItem' ), sprintf( RELIST_REFUSAL, '110000000921', '110000000922' ), '110000000922' ) );

$not_relists = array(
	'no relist number'        => '',
	'its own number'          => '110000000903',
	'not a number'            => 'relisted',
	'a zero'                  => '0',
	'a leading zero'          => '0110000000903',
	'twenty digits'           => '11000000090311000000',
	'a number and a letter'   => '110000000903x',
	'a number, a line break and more' => "110000000903\n1",
	'an element with no text' => array( 'x' => '1' ),
);
$n = 0;
foreach ( $not_relists as $what => $relist ) {
	$id = 903 + $n++;
	product( $id, array( '_ebay_unlinked_from' => a_mark( '110000000903' ) ) );
	$API->answers['GetItem'] = relisted_answer( '110000000903', $relist );
	$r = push( $id );
	check( "over, the relist $what: as ended - GetItem, then the new listing, the mark gone", array( $r['calls'], $r['status'], $r['mark'] ), array( array( 'GetItem', 'AddFixedPriceItem' ), 'pushed', '' ) );
}

product( 920, array( '_ebay_unlinked_from' => a_mark( '110000000930' ) ) );
product( 921, LIVE + array( '_ebay_item_id' => '110000000931' ) );
$API->answers['GetItem'] = relisted_answer( '110000000930', '110000000931' );
$r = push( 920 );
check( 'the relist linked to another product since: it has it - the mark gone, and the new listing made', array( $r['calls'], $r['status'], $r['mark'] ), array( array( 'GetItem', 'AddFixedPriceItem' ), 'pushed', '' ) );
check( '  as the listing itself held by another is (one rule): nothing said of it', count( preg_grep( '/unlinked from/', at_level( $r['log'], 'info' ) ) ), 0 );
product( 922, array( '_ebay_unlinked_from' => a_mark( '110000000932' ) ) );
product( 923, LIVE + array( '_ebay_item_id' => '110000000933' ), 'trash' );
$API->answers['GetItem'] = relisted_answer( '110000000932', '110000000933' );
$r = push( 922 );
check( '  but not a trashed one: refused, the mark moved', array( $r['calls'], $r['error'], $r['mark']['item'] ?? null ), array( array( 'GetItem' ), sprintf( RELIST_REFUSAL, '110000000932', '110000000933' ), '110000000933' ) );
unset( $API->answers['GetItem'] );

product( 736, array( '_ebay_unlinked_from' => a_mark( '110000000736' ) ) );
$API->answers['GetItem'] = new WP_Error( 'api_error', 'Internal error to the application.', array( 'Ack' => 'Failure', 'Errors' => array( 'ErrorCode' => '10007', 'SeverityCode' => 'Error' ) ) );
$r = push( 736 );
check( 'any other refusal from eBay: refused, nothing else sent, the mark kept', array( $r['calls'], $r['status'], $r['error'], $r['mark']['item'] ?? null ), array( array( 'GetItem' ), 'error', sprintf( UNKNOWN_REFUSAL, '110000000736', 'Internal error to the application.' ), '110000000736' ) );

$unknown = array(
	'no answer at all'                  => array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 45001 milliseconds' ), 'cURL error 28: Operation timed out after 45001 milliseconds' ),
	'an answer that could not be read'  => array( new WP_Error( 'invalid_xml', 'Invalid XML from eBay Trading API.' ), 'Invalid XML from eBay Trading API.' ),
	'an answer with no item in it'      => array( array( 'Ack' => 'Success' ), 'eBay sent nothing for it' ),
	'an item eBay gave no status for'   => array( array( 'Ack' => 'Success', 'Item' => array( 'ItemID' => '110000000740' ) ), 'eBay did not say whether it is live' ),
	'the day\'s ceiling, as eBay says it' => array( new WP_Error( 'rate_limited', 'Daily API call budget exhausted. Will resume tomorrow.', array( 'daily_budget' => true ) ), 'Daily API call budget exhausted. Will resume tomorrow.' ),
);
$n = 0;
foreach ( $unknown as $what => list( $answer, $why ) ) {
	$id = 740 + $n++;
	product( $id, array( '_ebay_unlinked_from' => a_mark( '1100000007' . $id ) ) );
	$API->answers['GetItem'] = $answer;
	$r = push( $id );
	check( "$what: refused, and nothing else sent", array( $r['calls'], $r['status'], $r['error'] ), array( array( 'GetItem' ), 'error', sprintf( UNKNOWN_REFUSAL, '1100000007' . $id, $why ) ) );
	check( '  the mark kept, to ask again', $r['mark'], a_mark( '1100000007' . $id ) );
}
unset( $API->answers['GetItem'] );

echo "\n  another product holds it\n";
product( 750, array( '_ebay_unlinked_from' => a_mark( '110000000750' ) ) );
product( 751, LIVE + array( '_ebay_item_id' => '110000000750' ) );
$r = push( 750 );
check( 'another product linked to it since: no GetItem, the new listing made', $r['calls'], array( 'AddFixedPriceItem' ) );
check( '  the mark gone, and nothing said of it', array( $r['mark'], count( preg_grep( '/unlinked from/', at_level( $r['log'], 'info' ) ) ) ), array( '', 0 ) );
product( 745, array( '_ebay_unlinked_from' => a_mark( '110000000745' ) ) );
product( 746, LIVE + array( '_ebay_item_id' => '110000000745' ) );
$API->answers['AddFixedPriceItem'] = new WP_Error( 'api_error', 'The category is not valid.', array( 'Ack' => 'Failure', 'Errors' => array( 'ErrorCode' => '87', 'SeverityCode' => 'Error' ) ) );
$r = push( 745 );
check( '  and gone when eBay then refuses the new listing', array( $r['calls'], $r['status'], $r['mark'] ), array( array( 'AddFixedPriceItem' ), 'error', '' ) );
unset( $API->answers['AddFixedPriceItem'] );
product( 752, array( '_ebay_unlinked_from' => a_mark( '110000000752' ) ) );
product( 753, LIVE + array( '_ebay_item_id' => '110000000752' ), 'trash' );
$API->answers['GetItem'] = listing_answer( '110000000752', 'Active' );
check( '  but not a trashed one: eBay asked, and the push refused', array( push( 752 )['calls'], mark( 752 )['item'] ?? null ), array( array( 'GetItem' ), '110000000752' ) );
unset( $API->answers['GetItem'] );

echo "\n  only a push that would make a new listing\n";
product( 755, LIVE + array( '_ebay_item_id' => '110000000755', '_ebay_origin' => 'push' ) );
$r = push( 755 );
check( 'a linked product revises its listing: no GetItem for anything', array( $r['calls'], $r['status'] ), array( array( 'ReviseFixedPriceItem' ), 'pushed' ) );
// Not possible through the plugin, which takes the mark off at every link.
product( 756, LIVE + array( '_ebay_item_id' => '110000000756', '_ebay_origin' => 'push', '_ebay_unlinked_from' => a_mark( '110000000999' ) ) );
check( '  even one holding a mark: the mark is not asked about', push( 756 )['calls'], array( 'ReviseFixedPriceItem' ) );
product( 757, array( '_ebay_unlinked_from' => 'not a mark' ) );
check( 'a mark that is not one: pushed as before, nothing asked', push( 757 )['calls'], array( 'AddFixedPriceItem' ) );
product( 758, array( '_ebay_unlinked_from' => array( 'item' => '  ', 'site' => 'US', 'at' => 1 ) ) );
check( '  nor one with no item number', push( 758 )['calls'], array( 'AddFixedPriceItem' ) );
product( 759 );
check( 'a product never unlinked: pushed as before', push( 759 )['calls'], array( 'AddFixedPriceItem' ) );

echo "\n  through the API class, to the HTTP request\n";
$API->wire = true;
product( 760, array( '_ebay_unlinked_from' => a_mark( '110000000760' ) ) );
$wpdb->day_count = 40000;
$wpdb->queries   = array();
$r = push( 760 );
check( 'the day\'s budget used: refused before anything is sent', array( $r['asked'], $r['sent'], $wpdb->counted() ), array( array( 'GetItem' ), array(), 0 ) );
check( '  in the words of every call the budget stops', array( $r['status'], $r['error'] ), array( 'error', sprintf( UNKNOWN_REFUSAL, '110000000760', 'Daily API call budget exhausted. Will resume tomorrow.' ) ) );
check( '  no listing made, the mark kept', array( $r['calls'], $r['mark']['item'] ?? null ), array( array(), '110000000760' ) );
$wpdb->day_count = 0;

product( 761, array( '_ebay_unlinked_from' => a_mark( '110000000761' ) ) );
$GLOBALS['W']['wire'] = array( 'GetItem' => getitem_xml( '110000000761', 'Active' ) );
$wpdb->queries        = array();
$r = push( 761 );
check( 'under the budget: one GetItem sent, and counted', array( $r['sent'], $wpdb->counted() ), array( array( 'GetItem' ), 1 ) );
check( '  eBay\'s Active read back: refused', array( $r['calls'], $r['status'], $r['error'] ), array( array(), 'error', sprintf( LIVE_REFUSAL, '110000000761' ) ) );
$guard_sent = $GLOBALS['W']['sent'][0] ?? array();

$GLOBALS['W']['sent'] = array();
check( '  linked back by hand', link_product( 761, '110000000761' )[0], true );
check( '  what Link sent is what the push sent, byte for byte', ( $GLOBALS['W']['sent'][0] ?? null ) === $guard_sent && array() !== $guard_sent, true );

product( 762, array( '_ebay_unlinked_from' => a_mark( '110000000762' ) ) );
$GLOBALS['W']['wire'] = array( 'GetItem' => failure_xml( array( '17' ) ) );
$r = push( 762 );
check( 'eBay\'s own "item not found" (17), read back: pushed as a new listing', array( $r['sent'], $r['calls'], $r['status'], $r['mark'] ), array( array( 'GetItem' ), array( 'AddFixedPriceItem' ), 'pushed', '' ) );
product( 763, array( '_ebay_unlinked_from' => a_mark( '110000000763' ) ) );
$GLOBALS['W']['wire'] = array( 'GetItem' => failure_xml( array( '21917062', '231' ) ) );
check( '  and 231 among others', push( 763 )['calls'], array( 'AddFixedPriceItem' ) );
product( 764, array( '_ebay_unlinked_from' => a_mark( '110000000764' ) ) );
$GLOBALS['W']['wire'] = array( 'GetItem' => failure_xml( array( '10007' ) ) );
$r = push( 764 );
check( 'eBay\'s own other refusal, read back: refused, the mark kept', array( $r['calls'], $r['status'], $r['mark']['item'] ?? null ), array( array(), 'error', '110000000764' ) );
product( 924, array( '_ebay_unlinked_from' => a_mark( '110000000934' ) ) );
$GLOBALS['W']['wire'] = array( 'GetItem' => relisted_xml( '110000000934', '110000000935' ) );
$r = push( 924 );
check( 'eBay\'s own Completed with a RelistedItemID, read back: one GetItem sent, refused, the mark moved', array( $r['sent'], $r['calls'], $r['error'], $r['mark']['item'] ?? null ), array( array( 'GetItem' ), array(), sprintf( RELIST_REFUSAL, '110000000934', '110000000935' ), '110000000935' ) );
$API->wire            = false;
$GLOBALS['W']['wire'] = array();

echo "\n  where it is asked\n";
$exp_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-tcgiant-sync-exporter.php' );
$start   = strpos( $exp_src, 'private function do_push( WC_Product $product ) {' );
$end     = strpos( $exp_src, "\n\t}\n", (int) $start );
$guard   = strpos( $exp_src, '$unlinked = $this->unlinked_listing_guard( $product );', (int) $start );
preg_match_all( '/->add_(?:fixed_price_)?item\(/', $exp_src, $adds, PREG_OFFSET_CAPTURE );
$inside = array_filter( $adds[0], function ( $a ) use ( $start, $end ) { return $a[1] > $start && $a[1] < $end; } );
check( 'every AddItem and AddFixedPriceItem is in do_push()', array( count( $adds[0] ) > 0, count( $inside ) === count( $adds[0] ) ), array( true, true ) );
check( '  after the guard, asked before the item is built or anything in it reaches eBay', false !== $guard && $guard < min( array_column( $adds[0], 1 ) ) && $guard < strpos( $exp_src, 'TCGiant_Sync_API::instance()', (int) $start ) && $guard < strpos( $exp_src, '$this->build_item_xml(', (int) $start ), true );
check( '  and after the refusals made from what the site holds', array( strpos( $exp_src, '$this->validate_export_settings(', (int) $start ) < $guard, strpos( $exp_src, "'out_of_stock'", (int) $start ) < $guard, strpos( $exp_src, '$this->buffer_leaves_nothing(', (int) $start ) < $guard, strpos( $exp_src, "'missing_required_aspects'", (int) $start ) < $guard ), array( true, true, true, true ) );
$all = '';
foreach ( array_merge( glob( dirname( __DIR__ ) . '/includes/*.php' ), glob( dirname( __DIR__ ) . '/admin/*.php' ) ) as $file ) {
	if ( false === strpos( $file, 'class-tcgiant-sync-exporter.php' ) ) {
		$all .= (string) file_get_contents( $file );
	}
}
check( '  and no other file adds a listing', preg_match( '/->add_(?:fixed_price_)?item\(\s*\$(?!shipping_item|item\b)/', $all ), 0 );
check( '  nor calls do_push() but the queued push', array( preg_match_all( '/->do_push\(/', $exp_src ), preg_match( '/->do_push\(/', $all ) ), array( 1, 0 ) );

echo "\n  a push refused from what the site holds spends no GetItem\n";
$API->answers['GetItem'] = listing_answer( '110000000765', 'Active' );
product( 765, array( '_ebay_unlinked_from' => a_mark( '110000000765' ) ) );
$GLOBALS['W']['products'][765]->data['stock'] = 0;
$r = push( 765 );
check( 'no stock: refused as before, nothing asked, the mark kept', array( $r['calls'], $r['sent'], $r['status'], $r['error'], $r['mark'] ), array( array(), array(), 'error', 'Cannot list on eBay: this product has no stock available. Add stock, or turn off stock management for it, then push again.', a_mark( '110000000765' ) ) );
product( 766, array( '_ebay_unlinked_from' => a_mark( '110000000766' ), '_ebay_export_stock_keep_back' => '1' ) );
$r = push( 766 );
check( 'a buffer that leaves nothing: the same', array( $r['calls'], $r['sent'], $r['status'], $r['error'], $r['mark'] ), array( array(), array(), 'error', 'Cannot list on eBay: its stock of 1, less "Keep back from eBay" (or no more than "Show at most on eBay"), leaves nothing for eBay. Change those on its eBay tab or in Settings, or add stock, then push again.', a_mark( '110000000766' ) ) );
product( 767, array( '_ebay_unlinked_from' => a_mark( '110000000767' ) ) );
$API->aspects = array( array( 'name' => 'Game', 'required' => true ) );
$r = push( 767 );
check( 'an item specific eBay requires, empty: the same', array( $r['calls'], $r['sent'], $r['status'], $r['error'], $r['mark'] ), array( array(), array(), 'error', 'eBay requires these item specifics for the selected category and they are empty: Game. Add them as product attributes (Product data → Attributes), then push again.', a_mark( '110000000767' ) ) );
$API->aspects            = array();
$API->answers['GetItem'] = listing_answer( '110000000767', 'Active' );
$r = push( 767 );
check( '  and once it is not, eBay is asked, and the push refused', array( $r['calls'], $r['error'] ), array( array( 'GetItem' ), sprintf( LIVE_REFUSAL, '110000000767' ) ) );
unset( $API->answers['GetItem'] );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nVERIFY SAYS SO, WITH NO CALL TO ASK (U4)\n" . str_repeat( '=', 124 ) . "\n";

/** Verify pressed: the calls it made, OK or not, its message. */
function verify( $id ) {
	$GLOBALS['API']->calls = array();
	$said                  = ajax( 'ajax_verify_product', array( 'product_id' => (string) $id ) );
	return array( array_column( $GLOBALS['API']->calls, 0 ), $said[0], $said[1] );
}
product( 770, array( '_ebay_unlinked_from' => a_mark( '110000000770' ) ) );
list( $calls, $ok, $message ) = verify( 770 );
check( 'a marked product: only the verify call - no GetItem', array( $calls, $ok ), array( array( 'VerifyAddFixedPriceItem' ), true ) );
check( '  the line added to what Verify says', $message, "✅ Listing verified! No errors.\nEstimated fees: InsertionFee: \$0.30\n" . sprintf( VERIFY_LINE, '110000000770' ) );
check( '  the mark left as it was', mark( 770 ), a_mark( '110000000770' ) );
product( 771, array( '_ebay_unlinked_from' => a_mark( '1100<b>771' ) ) );
check( '  escaped, as the page shows it as HTML', false !== strpos( verify( 771 )[2], 'eBay listing 1100&lt;b&gt;771, which' ), true );
product( 772 );
check( 'a product with none: as before', verify( 772 )[2], "✅ Listing verified! No errors.\nEstimated fees: InsertionFee: \$0.30" );
check( 'the line, from the mark alone', TCGiant_Sync_Exporter::unlinked_verify_line( 770 ), sprintf( VERIFY_LINE, '110000000770' ) );
check( '  none for a linked product, or one with no mark', array( TCGiant_Sync_Exporter::unlinked_verify_line( 755 ), TCGiant_Sync_Exporter::unlinked_verify_line( 772 ), TCGiant_Sync_Exporter::unlinked_verify_line( 757 ) ), array( '', '', '' ) );
product( 773, LIVE + array( '_ebay_item_id' => '110000000773', '_ebay_unlinked_from' => a_mark( '110000000999' ) ) );
check( '  none for a linked product holding a mark: its push revises, and asks nothing', TCGiant_Sync_Exporter::unlinked_verify_line( 773 ), '' );
product( 774, array( '_ebay_unlinked_from' => array( 'item' => " 110000000774\n", 'site' => 'US', 'at' => 1 ) ) );
check( 'the mark\'s number read trimmed', array( TCGiant_Sync_Listing_Link::unlinked_from( 774 )['item'] ?? null, TCGiant_Sync_Exporter::unlinked_verify_line( 774 ) ), array( '110000000774', sprintf( VERIFY_LINE, '110000000774' ) ) );

echo "\n  and when Verify is refused\n";
$verified                                = $API->answers['VerifyAddFixedPriceItem'];
$API->answers['VerifyAddFixedPriceItem'] = new WP_Error( 'api_error', 'Listing violates the Duplicate Listing policy.', array( 'Ack' => 'Failure', 'Errors' => array( 'ErrorCode' => '21919067', 'SeverityCode' => 'Error' ) ) );
product( 910, array( '_ebay_unlinked_from' => a_mark( '110000000910' ) ) );
list( $calls, $ok, $message ) = verify( 910 );
check( 'eBay refuses it: eBay\'s words, then the line', array( $calls, $ok, $message ), array( array( 'VerifyAddFixedPriceItem' ), false, "Listing violates the Duplicate Listing policy.\n" . sprintf( VERIFY_LINE, '110000000910' ) ) );
check( '  a product with none: eBay\'s words alone, as before', verify( product( 911 ) )[2], 'Listing violates the Duplicate Listing policy.' );
product( 912, array( '_ebay_unlinked_from' => a_mark( '1100<b>912' ) ) );
check( '  as text, not escaped: the page shows a refusal with .text()', array( false !== strpos( verify( 912 )[2], 'eBay listing 1100<b>912, which' ), false !== strpos( $src, "else{st.css('color','#cc1818').text('Verify failed: '+(r.data?r.data.message:'Unknown error'));}" ), false !== strpos( $src, "if(r.success){st.css('color','#2a8a2a').html(r.data.message.replace(/\\n/g,'<br>'));}" ) ), array( true, true, true ) );
$API->answers['VerifyAddFixedPriceItem'] = $verified;
product( 913, array( '_ebay_unlinked_from' => a_mark( '110000000913' ), '_ebay_export_price' => '0.50' ) );
list( $calls, $ok, $message ) = verify( 913 );
check( 'refused here after the build (its eBay price below the lowest): nothing asked, those words, then the line', array( $calls, $ok, $message ), array( array(), false, 'The eBay price of WC #913 would be 0.50, below 0.99, the lowest TCGiant Sync sends eBay from the eBay price rule, tax or an eBay price of its own. Raise its price or its eBay price, then push again. Nothing was sent to eBay.' . "\n" . sprintf( VERIFY_LINE, '110000000913' ) ) );
check( '  a product with none: those words alone, as before', verify( product( 914, array( '_ebay_export_price' => '0.50' ) ) )[2], 'The eBay price of WC #914 would be 0.50, below 0.99, the lowest TCGiant Sync sends eBay from the eBay price rule, tax or an eBay price of its own. Raise its price or its eBay price, then push again. Nothing was sent to eBay.' );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nANY LINK TAKES IT OFF (U5)\n" . str_repeat( '=', 124 ) . "\n";

// Link (above, 709 and 730); and a Link eBay refuses leaves it.
product( 780, array( '_ebay_unlinked_from' => a_mark( '110000000780' ) ) );
$API->answers['GetItem'] = new WP_Error( 'api_error', 'Item not found.' );
check( 'a Link eBay refuses: not linked, the mark kept', array( link_product( 780, '110000000781' )[0], mark( 780 )['item'] ?? null ), array( false, '110000000780' ) );
$API->answers['GetItem'] = listing_answer( '110000000781' );
check( 'a Link to another listing takes it off', array( link_product( 780, '110000000781' )[0], mark( 780 ) ), array( true, '' ) );
unset( $API->answers['GetItem'] );

// A push that makes a listing, or the import's link of one a push made
// (TCGiant_Sync_Mapper::link_unfinished_push()), saves through this.
product( 782, array( '_ebay_unlinked_from' => a_mark( '110000000782' ) ) );
TCGiant_Sync_Exporter::record_listing_made( wc_get_product( 782 ), array( 'item_id' => '110000000783', 'action' => 'created' ) );
check( 'the save of a listing made (record_listing_made()): linked, the mark gone', array( get_post_meta( 782, '_ebay_item_id', true ), mark( 782 ) ), array( '110000000783', '' ) );

// Relist and Auto-Relist: straight to the table.
product( 784, array( '_ebay_listing_status' => 'Ended' ) + LIVE + array( '_ebay_item_id' => '110000000784', '_ebay_origin' => 'push', '_ebay_unlinked_from' => a_mark( '110000000999' ) ) );
$API->calls              = array();
$API->answers['GetItem'] = listing_answer( '110000000784', 'Completed' );
$relisted                = exporter()->relist_ended_listing( 784, 'Relist' );
check( 'relisted: RelistItem as before, and the mark gone', array( is_wp_error( $relisted ) ? $relisted->get_error_message() : 'relisted', array_column( $API->calls, 0 ), get_post_meta( 784, '_ebay_item_id', true ), mark( 784 ) ), array( 'relisted', array( 'GetItem', 'RelistFixedPriceItem' ), '110000000001', '' ) );
unset( $API->answers['GetItem'] );

// The Listings table's own write of the link.
$table_slot->setValue( null, true );
product( 786, array( '_ebay_unlinked_from' => a_mark( '110000000999' ) ) );
product( 787, array( '_ebay_unlinked_from' => a_mark( '110000000999' ) ) );
TCGiant_Sync_DB::upsert( array( 'product_id' => 786, 'ebay_item_id' => '110000000786', 'listing_status' => 'Active' ) );
TCGiant_Sync_DB::upsert( array( 'product_id' => 787, 'listing_status' => 'Active' ) );
$table_slot->setValue( null, false );
check( 'the Listings table\'s write of an item number: the mark gone', array( get_post_meta( 786, '_ebay_item_id', true ), mark( 786 ) ), array( '110000000786', '' ) );
check( '  a write with no item number leaves it', mark( 787 )['item'] ?? null, '110000000999' );

// The sync's links: in a process of their own.
$out = array();
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/support/unlink-guard-import.php' ) . ' 2>&1', $out, $code );
$SYNC = json_decode( (string) end( $out ), true );
check( 'the sync\'s run', array( $code, is_array( $SYNC ) ), array( 0, true ) );
check( 'the sync links an unlinked product by its SKU: the mark gone', array_slice( (array) ( $SYNC['sku'] ?? array() ), 0, 3 ), array( 801, '701', null ) );
check( '  and leaves another product\'s', $SYNC['sku'][3]['item'] ?? null, '110000000999' );
check( 'by its SKU over an ended listing, the save after dying: the link and the mark\'s removal both kept', $SYNC['relink_died'] ?? null, array( 'RuntimeException', '712', null ) );
check( '  the save living', $SYNC['relink'] ?? null, array( '722', null ) );
check( 'by a push\'s mark, as the push would have: the mark gone', array( $SYNC['has_push_mark'] ?? null, array_slice( (array) ( $SYNC['push_mark'] ?? array() ), 0, 3 ) ), array( true, array( '731', 'pushed', null ) ) );
check( '  and another product\'s left', $SYNC['push_mark'][3]['item'] ?? null, '110000000999' );
check( 'a relist followed: the mark gone', $SYNC['follow'] ?? null, array( '742', null ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nTHE EBAY TAB, WHILE MARKED (U6)\n" . str_repeat( '=', 124 ) . "\n";

product( 790, array( '_ebay_unlinked_from' => a_mark( '110000000790', 1700000000 ) ) );
$html = tab( 790 );
preg_match( '#<p class="tc-unlinked-from"[^>]*>(.*?)</p>#s', $html, $note );
check( 'the note, with the date it was unlinked', trim( html_entity_decode( $note[1] ?? '', ENT_QUOTES, 'UTF-8' ) ), sprintf( UNLINKED_NOTE, '110000000790', '2023-11-14' ) );
check( '  above the "Link to this listing" field', false !== strpos( $html, 'tc-unlinked-from' ) && strpos( $html, 'tc-unlinked-from' ) < strpos( $html, 'id="tc-link-item-id"' ), true );
check( '  the field filled in with that number', attribute( $html, '#<input[^>]*id="tc-link-item-id"[^>]*>#', 'value' )['read'] ?? null, '110000000790' );
product( 791, array( '_ebay_unlinked_from' => a_mark( '1100"><b>791' ) ) );
$html = tab( 791 );
check( '  escaped, in the note and the field', array( false !== strpos( $html, '1100&quot;&gt;&lt;b&gt;791' ), false === strpos( $html, '1100"><b>791' ) ), array( true, true ) );
foreach ( array( 792 => array( 'none', array() ), 793 => array( 'not one', array( '_ebay_unlinked_from' => 'x' ) ) ) as $id => list( $what, $meta ) ) {
	$html = tab( product( $id, $meta ) );
	check( "  $what: no note, the field empty", array( false !== strpos( $html, 'tc-unlinked-from' ), attribute( $html, '#<input[^>]*id="tc-link-item-id"[^>]*>#', 'value' )['read'] ?? null ), array( false, '' ) );
}

// ─────────────────────────────────────────────────────────────────────────────
echo "\nTHE LOG LINE NAMES THE LISTING (U7)\n" . str_repeat( '=', 124 ) . "\n";

$logged = function ( $from ) { return array_map( function ( $l ) { return $l[1]; }, array_slice( $GLOBALS['W']['log'], $from ) ); };
product( 795, LIVE + array( '_ebay_item_id' => '110000000795' ) );
$from = count( $GLOBALS['W']['log'] );
unlink_product( 795 );
check( 'an Unlink', $logged( $from ), array( 'Product #795 unlinked by admin — eBay listing 110000000795 link removed. It is now treated as not yet listed.' ) );
product( 796 );
$from = count( $GLOBALS['W']['log'] );
unlink_product( 796 );
check( '  of a product with no link: as before', $logged( $from ), array( 'Product #796 unlinked by admin — eBay listing link removed. It is now treated as not yet listed.' ) );
product( 797, array( '_ebay_item_id' => '110000000795' ) );
$from = count( $GLOBALS['W']['log'] );
TCGiant_Sync_Listing_Link::on_product_duplicated( wc_get_product( 797 ) );
check( 'a copy that carried the link', $logged( $from ), array( 'Product #797 duplicated — eBay listing 110000000795 link removed. It is now treated as not yet listed.' ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nUNINSTALL\n" . str_repeat( '=', 124 ) . "\n";

$uninstall = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
$gate      = strpos( $uninstall, 'delete_data_on_uninstall' );
$removal   = strpos( $uninstall, "WHERE meta_key IN ( '_ebay_unlinked_from' )" );
check( '"Delete all data on uninstall" removes it, after its own check', false !== $gate && false !== $removal && $removal > $gate, true );

done();
