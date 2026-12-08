<?php
/**
 * Harness: the tracking push by eBay's Fulfillment API (3.52.0), on
 * support/followthrough-world.php - the real API, environment, orders and
 * follow-through classes down to wp_remote_request(), eBay's Fulfillment
 * API played from its orders, or from a script of HTTP answers.
 *
 * The requests: one getOrder (GET, the order's ID encoded, the shop's token
 * as Bearer, JSON both ways, 30 seconds, no body, no Trading header, not
 * counted), then at most one POST with eBay's carrier code and the tracking
 * number, the JSON's keys in the order sent. A shipping fulfillment with this
 * tracking number already (its URI's last segment read as the number is)
 * sends nothing and says so, asked before the line items. eBay holding no
 * package: createShippingFulfillment of every line item with its quantity.
 * eBay holding one (fulfillmentHrefs, or a line IN_PROGRESS or FULFILLED):
 * createAdditionalShippingFulfillment of the lines exactly NOT_STARTED,
 * never a replacement, the lines left out (neither FULFILLED nor
 * NOT_STARTED) said for the order. None of those (fix round 2, R1):
 * getShippingFulfillments, as getOrder is sent - this number there is
 * "already"; another number there is kept, nothing sent, the note naming
 * eBay's numbers (three at most) and this one; no number there (marked
 * shipped without one) is CompleteSale, as 3.51.0 sent it, said for the
 * order; the read failing or unreadable sends nothing, the error naming it.
 * The fake eBay's CompleteSale replaces the order's tracking, as eBay's
 * reference has it. An answer whose line items cannot be read sends nothing.
 * getOrder failing sends nothing and says so (R2). A POST that failed after
 * a resend, or answered 409/34500 or 400/34600, reads getOrder again: a
 * package with the number there now is success, else the failure stands,
 * and never CompleteSale. The tracking number letters and digits only; the
 * carrier eBay's code (every code in any case and with any marks, every
 * alias, Other otherwise, never CustomCode), the note naming what was stored
 * when it differs. CompleteSale - 729b184's body, the tracking number and
 * carrier as stored - when getOrder is refused for the scope or cannot find
 * the order, or the POST is refused for the scope with no Fulfillment API
 * errorId (32900 is eBay refusing the order), or with a 400 or a 403 for a
 * Global Shipping Program order (34200, 34300; R4); counted once, past the
 * soft ceiling, said once a UTC day; never for any other failure. The REST
 * calls go at the ceilings. Completing an order twice sends one package. The
 * order notes and log lines, and no buyer's name, email or address in them.
 * A staging copy (a child run of this file, TCGIANT_SYNC_IS_STAGING defined)
 * sends nothing; its POST is refused by the API's own guard as well.
 *
 * @package TCGiant_Sync
 */

$STAGING_CHILD = in_array( '--staging', (array) ( $argv ?? array() ), true );
if ( $STAGING_CHILD ) {
	define( 'TCGIANT_SYNC_IS_STAGING', true );
}

$pass = 0;
$fail = 0;

function check( $label, $got, $want ) {
	global $pass, $fail;
	$ok = ( $got === $want );
	if ( $ok ) { $pass++; } else { $fail++; }
	printf( "  %s  %-96s got %-14s want %s\n", $ok ? 'PASS' : 'FAIL', $label, str_replace( "\n", ' ', var_export( $got, true ) ), str_replace( "\n", ' ', var_export( $want, true ) ) );
}

require __DIR__ . '/support/followthrough-world.php';

$BASE    = 'https://api.ebay.com/sell/fulfillment/v1/order/';
$HEADERS = array( 'Authorization' => 'Bearer token', 'Content-Type' => 'application/json', 'Accept' => 'application/json' );
$NOTED   = TCGiant_Sync_Orders::TRACKING_FALLBACK_NOTED_OPTION;

/**
 * An eBay order imported here, its tracking meta as given, ready to be
 * completed. Its stock already settled, as the import's Processing left it
 * (the inventory guard said its line then), so completing it runs the push
 * alone.
 */
function tracked( $ebay_id, array $meta, array $o = array() ) {
	$order = stored_order( ebay( array_merge( array( 'id' => $ebay_id ), $o ) ) );
	$order->stock_reduced = true;
	foreach ( $meta as $k => $v ) {
		$order->update_meta_data( $k, $v );
	}
	return $order;
}

/** Marked Completed here, as the shop marks it: the push runs on the status hook. Calls and the log start empty. */
function complete( $order ) {
	reset_calls();
	$GLOBALS['LOG'] = array();
	$order->update_status( 'completed' );
}

/** Every REST request sent: method and URL. */
function rest() {
	$out = array();
	foreach ( $GLOBALS['REST'] as $r ) {
		$out[] = $r['args']['method'] . ' ' . $r['url'];
	}
	return $out;
}

/** The POSTs sent: URL and body. */
function posts() {
	$out = array();
	foreach ( $GLOBALS['REST'] as $r ) {
		if ( 'POST' === $r['args']['method'] ) {
			$out[] = array( $r['url'], $r['args']['body'] );
		}
	}
	return $out;
}

/** The body a push sends, as sent: lineItems ({ id, quantity } each), carrier, number. */
function package( array $lines, $carrier, $number ) {
	$items = array();
	foreach ( $lines as $id => $quantity ) {
		$items[] = '{"lineItemId":"' . $id . '","quantity":' . $quantity . '}';
	}
	return '{"lineItems":[' . implode( ',', $items ) . '],"shippingCarrierCode":"' . $carrier . '","trackingNumber":"' . $number . '"}';
}

/** eBay's line item ID for an order's line, as the world's getOrder gives it. */
function line_id( $ebay_id, $i = 0 ) {
	return '1' . $GLOBALS['EBAY'][ $ebay_id ]['lines'][ $i ]['tx'];
}

/** getOrder's answer as eBay would give it now, for a script. */
function got( $ebay_id ) {
	$keep               = $GLOBALS['FULFIL'];
	$GLOBALS['FULFIL']  = array();
	$answer             = answer_fulfillment( $GLOBALS['BASE'] . $ebay_id, array( 'method' => 'GET' ) );
	$GLOBALS['FULFIL']  = $keep;
	return $answer;
}

/** A shipping fulfillment's URI on eBay. */
function href( $ebay_id, $id ) {
	return $GLOBALS['BASE'] . $ebay_id . '/shipping_fulfillment/' . $id;
}

/** eBay's REST error answer: one error, or several given as lists. */
function refusal( $code, $id, $message, $long = null ) {
	$one = array( 'errorId' => $id, 'domain' => 'API_FULFILLMENT', 'category' => 'REQUEST', 'message' => $message );
	if ( null !== $long ) {
		$one['longMessage'] = $long;
	}
	return rest_answer( $code, array( 'errors' => array( $one ) ) );
}

/** getOrder's answer for a script: line items as id => array( quantity, status ) (no status: none sent), and fulfillmentHrefs when given. */
function order_answer( $ebay_id, array $lines, array $hrefs = array() ) {
	$items = array();
	foreach ( $lines as $id => $line ) {
		$item = array( 'lineItemId' => (string) $id, 'quantity' => $line[0] );
		if ( array_key_exists( 1, $line ) ) {
			$item['lineItemFulfillmentStatus'] = $line[1];
		}
		$items[] = $item;
	}
	$answer = array( 'orderId' => $ebay_id, 'lineItems' => $items );
	if ( $hrefs ) {
		$answer['fulfillmentHrefs'] = $hrefs;
	}
	return rest_answer( 200, $answer );
}

/** getShippingFulfillments' answer for a script: one fulfillment for each entry, its tracking number, or null for one without (marked shipped without a number). */
function fulfillments( array $numbers ) {
	$list = array();
	foreach ( $numbers as $i => $number ) {
		$one = array( 'fulfillmentId' => null === $number ? '500000000' . $i : $number );
		if ( null !== $number ) {
			$one['shipmentTrackingNumber'] = $number;
		}
		$list[] = $one;
	}
	return rest_answer( 200, array( 'fulfillments' => $list, 'total' => count( $list ) ) );
}

/** The order note for eBay's tracking kept: eBay's numbers, then this one. */
function kept_note( $held, $number ) {
	return 'eBay already shows this order shipped with tracking number ' . $held . ', so ' . $number . ' was not sent. To add a second parcel, or to correct eBay\'s number, use Seller Hub.';
}

/** Its log line, as info. */
function kept_line( $order, $held, $number ) {
	return sprintf( 'Order #%d: eBay already shows this order shipped with tracking number %s, so %s was not sent: CompleteSale would have replaced it.', $order->get_id(), $held, $number );
}

/** The CompleteSale tracking bodies sent, inner. */
function tracking_bodies() {
	$out = array();
	foreach ( $GLOBALS['BODIES']['CompleteSale'] ?? array() as $b ) {
		$out[] = inner( 'CompleteSale', $b );
	}
	return $out;
}

/** CompleteSale's tracking body as 729b184 built it (and cfd71f5, 3.51.0, sent it). */
function tracking_body_729b184( $order_id, $number, $carrier ) {
	return '
<OrderID>' . $order_id . '</OrderID>
<Shipment>
<ShipmentTrackingDetails>
<ShipmentTrackingNumber>' . $number . '</ShipmentTrackingNumber>
<ShippingCarrierUsed>' . $carrier . '</ShippingCarrierUsed>
</ShipmentTrackingDetails>
</Shipment>
<Shipped>true</Shipped>';
}

/** Today's count of calls, every day's row summed (a tick past midnight changes nothing). */
function counted() {
	$n = 0;
	foreach ( $GLOBALS['OPTIONS'] as $k => $v ) {
		if ( 1 === preg_match( '/^tcgiant_sync_api_calls_\d{4}-\d{2}-\d{2}$/', $k ) ) {
			$n += (int) $v;
		}
	}
	return $n;
}

/** The log lines at one level. */
function lines( $level ) {
	$out = array();
	foreach ( $GLOBALS['LOG'] as $entry ) {
		if ( $level === $entry[0] ) {
			$out[] = $entry[1];
		}
	}
	return $out;
}

/** The push's own failure lines. */
function push_errors() {
	return array_values( array_filter( lines( 'error' ), function ( $l ) { return false !== strpos( $l, 'Failed to push tracking' ); } ) );
}

$SCOPE_WORDS = 'Insufficient permissions to fulfill the request.';
$AGAIN       = '. Nothing was sent: to send it later, set the order to Processing and then to Completed again, or add the tracking number in Seller Hub.';
$UNREAD_SEE  = '. Nothing was sent: eBay shows this order shipped, and with its tracking numbers unread, one sent now could replace eBay\'s. Add the tracking number in Seller Hub.';
$SHIPPED_ON_EBAY_LINE = 'Order #%d: eBay already shows this order shipped, or being shipped, so its tracking number was sent with CompleteSale, as before 3.52.0.';

// ---------------------------------------------------------------------------
// A staging copy: a child run of this file.
// ---------------------------------------------------------------------------

if ( $STAGING_CHILD ) {
	check( 'the child is a staging copy', TCGiant_Sync_Environment::write_block() instanceof WP_Error, true );

	shop();
	$o = tracked( '29-00001-00001', array( '_tracking_number' => '1Z999AA10123456784', '_tracking_provider' => 'UPS' ) );
	complete( $o );
	check( 'D9: completed on a staging copy - nothing sent at all, getOrder included; no note; one line, as before', array( $HTTP, $REST, $CALLS, $o->notes, lines( 'warning' ) ), array( 0, array(), array(), array(), array( sprintf( 'Tracking for order #%d, and anything else in this request that would change something on eBay, was not sent: this site looks like a staging or development copy (TCGIANT_SYNC_IS_STAGING is true in wp-config.php). Reading from eBay carries on as normal.', $o->get_id() ) ) ) );

	// The API's own guard: asked directly, getOrder (a read) goes, the POST
	// does not - refused by post_json() before the token is read.
	reset_calls();
	$GLOBALS['LOG'] = array();
	$r = TCGiant_Sync_API::instance()->ship_with_tracking( '29-00001-00001', '1Z999AA10123456784', 'UPS' );
	check( 'D9: ship_with_tracking() on a staging copy - getOrder sent, the POST refused (staging_blocked), named', array( rest(), is_wp_error( $r ) ? $r->get_error_code() : $r, is_wp_error( $r ) ? 0 === strpos( $r->get_error_message(), 'createShippingFulfillment: ' ) : false ), array( array( 'GET ' . $BASE . '29-00001-00001' ), 'staging_blocked', true ) );
	check( '  the refusal counted with the push\'s, the line said once', array( (int) ( get_transient( TCGiant_Sync_Environment::BLOCKED_TRANSIENT )['count'] ?? 0 ), lines( 'warning' ), $CALLS ), array( 2, array(), array() ) );

	reset_calls();
	$SHIPPED['29-00001-00001']       = array( href( '29-00001-00001', '9400111111111111111111' ) );
	$SHIPPED_LINES['29-00001-00001'] = array();
	$r = TCGiant_Sync_API::instance()->ship_with_tracking( '29-00001-00001', '1Z999AA10123456784', 'UPS' );
	check( '  an additional package refused the same way, named createAdditionalShippingFulfillment', array( count( $REST ), is_wp_error( $r ) ? $r->get_error_code() : $r, is_wp_error( $r ) ? 0 === strpos( $r->get_error_message(), 'createAdditionalShippingFulfillment: ' ) : false, $SHIPPED['29-00001-00001'] ), array( 1, 'staging_blocked', true, array( href( '29-00001-00001', '9400111111111111111111' ) ) ) );

	printf( "\n  %d passed, %d failed\n", $pass, $fail );
	exit( $fail > 0 ? 1 : 0 );
}

// ---------------------------------------------------------------------------
echo "\nTHE REQUESTS\n" . str_repeat( '=', 132 ) . "\n";

check( 'the endpoint', TCGiant_Sync_API::FULFILLMENT_ORDER_ENDPOINT, 'sell/fulfillment/v1/order/' );

shop();
$o = tracked( '20-00001-00001', array( '_tracking_number' => '1Z999AA10123456784', '_tracking_provider' => 'UPS' ) );
complete( $o );
check( 'one getOrder, then one createShippingFulfillment; no Trading call', array( rest(), $CALLS, $HTTP ), array( array( 'GET ' . $BASE . '20-00001-00001', 'POST ' . $BASE . '20-00001-00001/shipping_fulfillment' ), array(), 2 ) );
check( 'getOrder: GET, the token as Bearer, JSON both ways, 30 s - no body, no Trading header', $REST[0]['args'], array( 'method' => 'GET', 'headers' => $HEADERS, 'timeout' => 30 ) );
check( 'the POST: the same headers, its JSON body', $REST[1]['args'], array( 'method' => 'POST', 'headers' => $HEADERS, 'timeout' => 30, 'body' => package( array( line_id( '20-00001-00001' ) => 1 ), 'UPS', '1Z999AA10123456784' ) ) );
check( 'the body, as sent, keys in this order', $REST[1]['args']['body'], '{"lineItems":[{"lineItemId":"1' . $EBAY['20-00001-00001']['lines'][0]['tx'] . '","quantity":1}],"shippingCarrierCode":"UPS","trackingNumber":"1Z999AA10123456784"}' );
check( 'neither counted against the day\'s calls', counted(), 0 );
check( 'the note and the log', array( $o->notes, $LOG ), array( array( 'Tracking pushed to eBay: 1Z999AA10123456784 (UPS)' ), array( array( 'success', sprintf( 'Order #%d: Tracking pushed to eBay (1Z999AA10123456784) (Fulfillment API).', $o->get_id() ) ) ) ) );
check( 'eBay has the package', $SHIPPED['20-00001-00001'], array( href( '20-00001-00001', '1Z999AA10123456784' ) ) );

// Several line items: every one eBay lists, its quantity, in eBay's order -
// whatever the order here holds (one item with an eBay item ID).
shop();
$o = tracked( '20-00002-00001', array( '_tracking_number' => 'RM123456789GB', '_tracking_provider' => 'Royal Mail' ) );
$FULFIL = array( rest_answer( 200, array(
	'orderId'   => '20-00002-00001',
	'lineItems' => array(
		array( 'lineItemId' => '10000000301', 'legacyItemId' => '110000000001', 'legacyVariationId' => '0', 'quantity' => 2, 'lineItemFulfillmentStatus' => 'NOT_STARTED' ),
		array( 'lineItemId' => '10000000302', 'legacyItemId' => '110000000002', 'quantity' => 1 ),
		array( 'lineItemId' => '10000000303', 'legacyItemId' => '110000000003', 'quantity' => 3, 'title' => 'Card' ),
	),
) ) );
complete( $o );
check( 'three line items, quantities 2, 1, 3: all three, each with its quantity, in eBay\'s order', posts(), array( array( $BASE . '20-00002-00001/shipping_fulfillment', '{"lineItems":[{"lineItemId":"10000000301","quantity":2},{"lineItemId":"10000000302","quantity":1},{"lineItemId":"10000000303","quantity":3}],"shippingCarrierCode":"RoyalMail","trackingNumber":"RM123456789GB"}' ) ) );
check( '  the note names what was stored', $o->notes, array( 'Tracking pushed to eBay: RM123456789GB (RoyalMail, from "Royal Mail")' ) );

shop();
$o = tracked( '20-00003-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ), array( 'lines' => array( array( 'item' => '110000000001' ), array( 'item' => '110000000002' ), array( 'item' => '110000000003' ) ) ) );
complete( $o );
check( 'an order of three lines here and on eBay: one package of the three', posts(), array( array( $BASE . '20-00003-00001/shipping_fulfillment', package( array( line_id( '20-00003-00001', 0 ) => 1, line_id( '20-00003-00001', 1 ) => 1, line_id( '20-00003-00001', 2 ) => 1 ), 'UPS', '1Z1' ) ) ) );

shop();
$o = tracked( 'A/B C+D', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
complete( $o );
check( 'the order ID encoded in the path, both requests', rest(), array( 'GET ' . $BASE . 'A%2FB%20C%2BD', 'POST ' . $BASE . 'A%2FB%20C%2BD/shipping_fulfillment' ) );

// ---------------------------------------------------------------------------
echo "\nD2: WHAT EBAY HAS ALREADY\n" . str_repeat( '=', 132 ) . "\n";

$already = array(
	'the URI ends in the number'                    => array( href( '21-00001-00001', '1Z999AA10123456784' ) ),
	'in another case'                               => array( href( '21-00001-00001', '1z999aa10123456784' ) ),
	'with a trailing slash'                         => array( href( '21-00001-00001', '1Z999AA10123456784/' ) ),
	'with a query string'                           => array( href( '21-00001-00001', '1Z999AA10123456784?fieldGroups=X' ) ),
	'with a fragment'                               => array( href( '21-00001-00001', '1Z999AA10123456784#top' ) ),
	'the second of three'                           => array( href( '21-00001-00001', '9400111111111111111111' ), href( '21-00001-00001', '1Z999AA10123456784' ), href( '21-00001-00001', 'RM1GB' ) ),
	'a relative URI'                                => array( '/sell/fulfillment/v1/order/21-00001-00001/shipping_fulfillment/1Z999AA10123456784' ),
	'fulfillmentHrefs a word, not a list'           => href( '21-00001-00001', '1Z999AA10123456784' ),
	'its spaces kept, encoded (CompleteSale\'s)'    => array( href( '21-00001-00001', '1Z%20999%20AA1%20012%20345%206784' ) ),
	'its hyphens kept'                              => array( href( '21-00001-00001', '1Z-999-AA1-012-345-6784' ) ),
	'its hyphens kept, encoded, lower case'         => array( href( '21-00001-00001', '1z%2D999%2Daa1%2D012%2D345%2D6784' ) ),
	'its spaces kept, encoded with +'               => array( href( '21-00001-00001', '1Z+999+AA1+012+345+6784' ) ),
);
foreach ( $already as $label => $hrefs ) {
	shop();
	$o = tracked( '21-00001-00001', array( '_tracking_number' => '1Z 999 AA1 012 345 6784', '_tracking_provider' => 'UPS' ) );
	$FULFIL = array( rest_answer( 200, array( 'orderId' => '21-00001-00001', 'lineItems' => array( array( 'lineItemId' => '1', 'quantity' => 1 ) ), 'fulfillmentHrefs' => $hrefs ) ) );
	complete( $o );
	check( 'already on eBay - ' . $label . ': getOrder only, nothing sent; the note; logged as info', array( rest(), $CALLS, counted(), $o->notes, $LOG ), array( array( 'GET ' . $BASE . '21-00001-00001' ), array(), 0, array( 'Tracking already on eBay: 1Z999AA10123456784 (UPS)' ), array( array( 'info', sprintf( 'Order #%d: Tracking already on eBay (1Z999AA10123456784), so nothing was sent.', $o->get_id() ) ) ) ) );
}

$additional = array(
	'another number (a label bought on eBay)'       => array( href( '21-00002-00001', '9400111111111111111111' ) ),
	'the number, then more path'                    => array( href( '21-00002-00001', '1Z999AA10123456784/items' ) ),
	'the number with more after it'                 => array( href( '21-00002-00001', '1Z999AA10123456784X' ) ),
	'the number short of its end'                   => array( href( '21-00002-00001', '1Z999AA1012345678' ) ),
	'the number in the query only'                  => array( $BASE . '21-00002-00001/shipping_fulfillment/OTHER?n=1Z999AA10123456784' ),
	'two, neither this number'                      => array( href( '21-00002-00001', 'RM1GB' ), href( '21-00002-00001', 'RM2GB' ) ),
	'an entry that is no word'                      => array( array( 'href' => href( '21-00002-00001', '1Z999AA10123456784' ) ) ),
	'a number, not a URI'                           => array( 42 ),
);
foreach ( $additional as $label => $hrefs ) {
	shop();
	$o = tracked( '21-00002-00001', array( '_tracking_number' => '1Z999AA10123456784', '_tracking_provider' => 'UPS' ) );
	$FULFIL = array( rest_answer( 200, array( 'orderId' => '21-00002-00001', 'lineItems' => array( array( 'lineItemId' => '7', 'quantity' => 1, 'lineItemFulfillmentStatus' => 'NOT_STARTED' ) ), 'fulfillmentHrefs' => $hrefs ) ) );
	complete( $o );
	check( 'other packages on eBay - ' . $label . ': an additional package, never a replacement', array( posts(), $CALLS, counted() ), array( array( array( $BASE . '21-00002-00001/shipping_fulfillment/create_additional', package( array( '7' => 1 ), 'UPS', '1Z999AA10123456784' ) ) ), array(), 0 ) );
	check( '  the note; the log says an additional package', array( $o->notes, $LOG ), array( array( 'Tracking pushed to eBay: 1Z999AA10123456784 (UPS)' ), array( array( 'success', sprintf( 'Order #%d: Tracking pushed to eBay (1Z999AA10123456784) (Fulfillment API, an additional package).', $o->get_id() ) ) ) ) );
}

$new = array(
	'fulfillmentHrefs absent'         => null,
	'an empty list'                   => array(),
	'a list of one empty word'        => array( '' ),
	'null'                            => 'null',
);
foreach ( $new as $label => $hrefs ) {
	shop();
	$o      = tracked( '21-00003-00001', array( '_tracking_number' => '1Z999AA10123456784', '_tracking_provider' => 'UPS' ) );
	$answer = array( 'orderId' => '21-00003-00001', 'lineItems' => array( array( 'lineItemId' => '8', 'quantity' => 1 ) ) );
	if ( null !== $hrefs ) {
		$answer['fulfillmentHrefs'] = 'null' === $hrefs ? null : $hrefs;
	}
	$FULFIL = array( rest_answer( 200, $answer ) );
	complete( $o );
	check( 'no package on eBay - ' . $label . ': createShippingFulfillment', array( posts(), $o->notes ), array( array( array( $BASE . '21-00003-00001/shipping_fulfillment', package( array( '8' => 1 ), 'UPS', '1Z999AA10123456784' ) ) ), array( 'Tracking pushed to eBay: 1Z999AA10123456784 (UPS)' ) ) );
}

// eBay as it would be: a label bought there for the whole order, then the
// shop's own tracking - no line left to ship. CompleteSale would replace the
// label's number (eBay's reference: "The old number and carrier are deleted
// and the new ones are added"), so nothing is sent, and the note says so.
shop();
$o = tracked( '21-00004-00001', array( '_tracking_number' => '1Z 999 AA1 012 345 6784', '_tracking_provider' => 'UPS' ) );
$SHIPPED['21-00004-00001'] = array( href( '21-00004-00001', '9400111111111111111111' ) );
complete( $o );
check( 'R1 - a label bought on eBay for the whole order, another number here: getOrder, getShippingFulfillments, nothing sent; the label kept', array( rest(), $CALLS, counted(), $SHIPPED['21-00004-00001'] ), array( array( 'GET ' . $BASE . '21-00004-00001', 'GET ' . $BASE . '21-00004-00001/shipping_fulfillment' ), array(), 0, array( href( '21-00004-00001', '9400111111111111111111' ) ) ) );
check( '  the note names eBay\'s number and this one; the line for the order, as info; no error, no once-a-day line', array( $o->notes, $LOG, get_option( $NOTED, '' ) ), array( array( kept_note( '9400111111111111111111', '1Z999AA10123456784' ) ), array( array( 'info', kept_line( $o, '9400111111111111111111', '1Z999AA10123456784' ) ) ), '' ) );
check( '  getShippingFulfillments: GET, as getOrder - the token as Bearer, JSON, 30 s, no body - not counted', $REST[1]['args'], array( 'method' => 'GET', 'headers' => $HEADERS, 'timeout' => 30 ) );

// Marked shipped in Seller Hub without a number: CompleteSale, as 3.51.0 -
// and eBay then holds the number, so completing it again sends nothing.
shop();
$o = tracked( '21-00011-00001', array( '_tracking_number' => '1Z 999 AA1 012 345 6784', '_tracking_provider' => 'UPS' ) );
$SHIPPED['21-00011-00001'] = array( href( '21-00011-00001', '5000000001' ) );
$UNTRACKED                 = array( '5000000001' );
complete( $o );
check( 'R1 - marked shipped on eBay without a tracking number: getOrder, getShippingFulfillments, then CompleteSale as 3.51.0 sent it, counted once', array( rest(), tracking_bodies(), counted() ), array( array( 'GET ' . $BASE . '21-00011-00001', 'GET ' . $BASE . '21-00011-00001/shipping_fulfillment' ), array( tracking_body_729b184( '21-00011-00001', '1Z 999 AA1 012 345 6784', 'UPS' ) ), 1 ) );
check( '  its note and line as 3.51.0\'s, "(CompleteSale)"; the reason said for the order, as info; no once-a-day line, no error', array( $o->notes, lines( 'success' ), lines( 'info' ), lines( 'error' ), get_option( $NOTED, '' ) ), array( array( 'Tracking pushed to eBay: 1Z 999 AA1 012 345 6784 (UPS)' ), array( sprintf( 'Order #%d: Tracking pushed to eBay (1Z 999 AA1 012 345 6784) (CompleteSale).', $o->get_id() ) ), array( sprintf( $SHIPPED_ON_EBAY_LINE, $o->get_id() ) ), array(), '' ) );
check( '  eBay holds the number now, beside the package without one (the fake\'s CompleteSale, as eBay\'s reference has it)', $SHIPPED['21-00011-00001'], array( href( '21-00011-00001', '5000000001' ), href( '21-00011-00001', '1Z%20999%20AA1%20012%20345%206784' ) ) );
$o->update_status( 'processing' );
complete( $o );
check( '  completed again, the same number: getOrder, "already", nothing sent', array( rest(), $CALLS, $o->notes[1] ?? null ), array( array( 'GET ' . $BASE . '21-00011-00001' ), array(), 'Tracking already on eBay: 1Z999AA10123456784 (UPS)' ) );

// Two packages on eBay for the order's two lines: one without a number, one
// with - eBay's number is kept, nothing sent.
shop();
$o = tracked( '21-00012-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ), array( 'lines' => array( array( 'item' => '110000000001' ), array( 'item' => '110000000002' ) ) ) );
$SHIPPED['21-00012-00001'] = array( href( '21-00012-00001', '5000000002' ), href( '21-00012-00001', 'LX123456789DE' ) );
$UNTRACKED                 = array( '5000000002' );
complete( $o );
check( 'R1 - two packages on eBay, one without a number and one with: nothing sent; the note names the one number', array( rest(), $CALLS, $o->notes, lines( 'info' ), lines( 'error' ) ), array( array( 'GET ' . $BASE . '21-00012-00001', 'GET ' . $BASE . '21-00012-00001/shipping_fulfillment' ), array(), array( kept_note( 'LX123456789DE', '1Z1' ) ), array( kept_line( $o, 'LX123456789DE', '1Z1' ) ), array() ) );

// getShippingFulfillments, scripted: the order shows every line shipped, with
// a package whose ID is no tracking number.
$GONE = order_answer( '21-00013-00001', array( '1' => array( 1, 'FULFILLED' ) ), array( href( '21-00013-00001', '5000000003' ) ) );
$GET2 = array( 'GET ' . $BASE . '21-00013-00001', 'GET ' . $BASE . '21-00013-00001/shipping_fulfillment' );
$kept = array(
	'one number'                                   => array( fulfillments( array( 'LX123456789DE' ) ), 'LX123456789DE' ),
	'five, one twice: the first three named'        => array( fulfillments( array( 'A1', 'B2', 'A1', 'C3', 'D4' ) ), 'A1, B2, C3' ),
	'a number with spaces round it and in it'       => array( fulfillments( array( ' RM 1234 GB ' ) ), 'RM 1234 GB' ),
	'one without a number, then one with'           => array( fulfillments( array( null, 'LX1' ) ), 'LX1' ),
	'a blank number, then one'                      => array( rest_answer( 200, array( 'fulfillments' => array( array( 'fulfillmentId' => 'X', 'shipmentTrackingNumber' => '  ' ), array( 'fulfillmentId' => 'LX1', 'shipmentTrackingNumber' => 'LX1' ) ) ) ), 'LX1' ),
	'a number without a fulfillmentId'              => array( rest_answer( 200, array( 'fulfillments' => array( array( 'shipmentTrackingNumber' => 'LX1' ) ) ) ), 'LX1' ),
);
foreach ( $kept as $label => $case ) {
	shop();
	$o      = tracked( '21-00013-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
	$FULFIL = array( $GONE, $case[0] );
	complete( $o );
	check( 'R1 - eBay\'s number kept - ' . $label . ': getOrder, getShippingFulfillments, nothing sent; the note and the line', array( rest(), $CALLS, counted(), $o->notes, $LOG ), array( $GET2, array(), 0, array( kept_note( $case[1], '1Z1' ) ), array( array( 'info', kept_line( $o, $case[1], '1Z1' ) ) ) ) );
}

$there = array(
	'the number itself'                       => fulfillments( array( 'LX1', '1Z1' ) ),
	'with spaces, in another case'            => fulfillments( array( '1z 1' ) ),
	'with hyphens'                            => fulfillments( array( 'LX1', '1Z-1' ) ),
);
foreach ( $there as $label => $answer ) {
	shop();
	$o      = tracked( '21-00013-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
	$FULFIL = array( $GONE, $answer );
	complete( $o );
	check( 'R1 - this number among eBay\'s fulfillments, not in its hrefs - ' . $label . ': "already", nothing sent', array( rest(), $CALLS, $o->notes, $LOG ), array( $GET2, array(), array( 'Tracking already on eBay: 1Z1 (UPS)' ), array( array( 'info', sprintf( 'Order #%d: Tracking already on eBay (1Z1), so nothing was sent.', $o->get_id() ) ) ) ) );
}

$none = array(
	'one without a number'                    => fulfillments( array( null ) ),
	'two without'                             => fulfillments( array( null, null ) ),
	'a number null'                           => rest_answer( 200, '{"fulfillments":[{"fulfillmentId":"X","shipmentTrackingNumber":null}],"total":1}' ),
	'a number empty'                          => rest_answer( 200, array( 'fulfillments' => array( array( 'fulfillmentId' => 'X', 'shipmentTrackingNumber' => '' ) ) ) ),
	'a number of spaces'                      => rest_answer( 200, array( 'fulfillments' => array( array( 'fulfillmentId' => 'X', 'shipmentTrackingNumber' => '   ' ) ) ) ),
	'an empty list'                           => rest_answer( 200, array( 'fulfillments' => array(), 'total' => 0 ) ),
	'no list, total 0'                        => rest_answer( 200, array( 'total' => 0 ) ),
	'a list null, total 0'                    => rest_answer( 200, '{"fulfillments":null,"total":0}' ),
);
foreach ( $none as $label => $answer ) {
	shop();
	$o      = tracked( '21-00013-00001', array( '_tracking_number' => 'RM 1234 GB', '_tracking_provider' => 'Royal Mail' ) );
	$FULFIL = array( $GONE, $answer );
	complete( $o );
	check( 'R1 - no tracking number on eBay - ' . $label . ': CompleteSale as 3.51.0 sent it, counted once; its note; the line for the order', array( rest(), tracking_bodies(), counted(), $o->notes, lines( 'info' ), lines( 'error' ) ), array( $GET2, array( tracking_body_729b184( '21-00013-00001', 'RM 1234 GB', 'Royal Mail' ) ), 1, array( 'Tracking pushed to eBay: RM 1234 GB (Royal Mail)' ), array( sprintf( $SHIPPED_ON_EBAY_LINE, $o->get_id() ) ), array() ) );
}

// The message, its full stop taken off before the words (with_words()).
$UNREAD    = 'getShippingFulfillments: eBay\'s answer could not be read';
$unread_sf = array(
	'a body that is not JSON'                 => array( array( rest_answer( 200, '<html>eBay</html>' ) ), $UNREAD, 2 ),
	'an empty body'                           => array( array( rest_answer( 200, '' ) ), $UNREAD, 2 ),
	'an empty object'                         => array( array( rest_answer( 200, '{}' ) ), $UNREAD, 2 ),
	'no list, total 1'                        => array( array( rest_answer( 200, array( 'total' => 1 ) ) ), $UNREAD, 2 ),
	'no list, total "0", a word'              => array( array( rest_answer( 200, array( 'total' => '0' ) ) ), $UNREAD, 2 ),
	'a JSON list'                             => array( array( rest_answer( 200, '[{"shipmentTrackingNumber":"LX1"}]' ) ), $UNREAD, 2 ),
	'fulfillments a word'                     => array( array( rest_answer( 200, array( 'fulfillments' => 'LX1' ) ) ), $UNREAD, 2 ),
	'fulfillments keyed by name'              => array( array( rest_answer( 200, array( 'fulfillments' => array( 'a' => array( 'shipmentTrackingNumber' => 'LX1' ) ) ) ) ), $UNREAD, 2 ),
	'a fulfillment that is a word'            => array( array( rest_answer( 200, array( 'fulfillments' => array( 'LX1' ) ) ) ), $UNREAD, 2 ),
	'a fulfillment null'                      => array( array( rest_answer( 200, '{"fulfillments":[null]}' ) ), $UNREAD, 2 ),
	'a number that is a number'               => array( array( rest_answer( 200, '{"fulfillments":[{"shipmentTrackingNumber":9400111}]}' ) ), $UNREAD, 2 ),
	'a number that is a list'                 => array( array( rest_answer( 200, array( 'fulfillments' => array( array( 'shipmentTrackingNumber' => array( 'LX1' ) ) ) ) ) ), $UNREAD, 2 ),
	'a number that is true'                   => array( array( rest_answer( 200, '{"fulfillments":[{"shipmentTrackingNumber":true}]}' ) ), $UNREAD, 2 ),
	'one without a number, then one unreadable' => array( array( rest_answer( 200, '{"fulfillments":[{"fulfillmentId":"X"},{"shipmentTrackingNumber":5}]}' ) ), $UNREAD, 2 ),
	'B (fix round 3): one without a number, total 2'            => array( array( rest_answer( 200, '{"fulfillments":[{"fulfillmentId":"5000000003"}],"total":2}' ) ), $UNREAD, 2 ),
	'C (fix round 3): one without a number, a next page'        => array( array( rest_answer( 200, '{"fulfillments":[{"fulfillmentId":"5000000003"}],"total":1,"next":"https://api.ebay.com/sell/fulfillment/v1/order/21-00013-00001/shipping_fulfillment?offset=1"}' ) ), $UNREAD, 2 ),
	'D (fix round 3): [{}], no fulfillmentId'                   => array( array( rest_answer( 200, '{"fulfillments":[{}],"total":1}' ) ), $UNREAD, 2 ),
	'E (fix round 3): [[]], a fulfillment that is a list'       => array( array( rest_answer( 200, '{"fulfillments":[[]],"total":1}' ) ), $UNREAD, 2 ),
	'F (fix round 3): [["9400..."]], a list with a word in it' => array( array( rest_answer( 200, '{"fulfillments":[["9400111111111111111111"]],"total":1}' ) ), $UNREAD, 2 ),
	'G (fix round 3): an empty list beside eBay\'s warnings'     => array( array( rest_answer( 200, '{"fulfillments":[],"total":0,"warnings":[{"errorId":30500,"message":"System error"}]}' ) ), $UNREAD, 2 ),
	'fix round 3: no list, total 0, beside eBay\'s warnings'     => array( array( rest_answer( 200, '{"total":0,"warnings":[{"errorId":30500,"message":"System error"}]}' ) ), $UNREAD, 2 ),
	'fix round 3: one without a number, a fulfillmentId of spaces' => array( array( rest_answer( 200, '{"fulfillments":[{"fulfillmentId":"  "}],"total":1}' ) ), $UNREAD, 2 ),
	'fix round 3: one without a number, a fulfillmentId a number' => array( array( rest_answer( 200, '{"fulfillments":[{"fulfillmentId":5000000003}],"total":1}' ) ), $UNREAD, 2 ),
	'500, three times'                        => array( array_fill( 0, 3, refusal( 500, 10500, 'System error' ) ), 'getShippingFulfillments: eBay API Error 500 (System error)', 4 ),
	'out of reach, three times'               => array( array( 'timeout', 'timeout', 'timeout' ), 'getShippingFulfillments: cURL error 28: Operation timed out', 4 ),
	'404, the order not found'                => array( array( refusal( 404, 32100, 'Invalid order ID: 21-00013-00001' ) ), 'getShippingFulfillments: eBay API Error 404 (Invalid order ID: 21-00013-00001)', 2 ),
	'404, no body'                            => array( array( rest_answer( 404, '' ) ), 'getShippingFulfillments: eBay API Error 404', 2 ),
	'403 for the scope'                       => array( array( refusal( 403, 1100, 'Access denied', $SCOPE_WORDS ) ), 'getShippingFulfillments: eBay API Error 403 (' . $SCOPE_WORDS . ')', 2 ),
	'429'                                     => array( array( rest_answer( 429, '' ) ), 'getShippingFulfillments: eBay returned HTTP 429 (too many requests)', 2 ),
);
foreach ( $unread_sf as $label => $case ) {
	shop();
	$o      = tracked( '21-00013-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
	$FULFIL = array_merge( array( $GONE ), $case[0] );
	complete( $o );
	check( 'R1 - getShippingFulfillments unread - ' . $label . ': nothing sent, no CompleteSale, no note; the error names the call and says Seller Hub', array( count( $REST ), $REST[1]['url'] ?? null, $CALLS, counted(), $o->notes, push_errors(), get_option( $NOTED, '' ) ), array( $case[2], $BASE . '21-00013-00001/shipping_fulfillment', array(), 0, array(), array( sprintf( 'Order #%d: Failed to push tracking to eBay — %s', $o->get_id(), $case[1] . $UNREAD_SEE ) ), '' ) );
}
$tcg_code = function ( $got ) { return is_wp_error( $got ) ? $got->get_error_code() : $got; };
check( 'fulfillment_numbers() (fix round 3): with no number, a partial or unnamed answer is unread; with a number, eBay\'s numbers all the same; an empty list with total 0 (row A) and a total that is a word still none', array(
	$tcg_code( TCGiant_Sync_API::fulfillment_numbers( array( 'fulfillments' => array( array( 'fulfillmentId' => 'X' ) ), 'total' => 2 ) ) ),
	$tcg_code( TCGiant_Sync_API::fulfillment_numbers( array( 'fulfillments' => array( array( 'fulfillmentId' => 'X' ) ), 'total' => 1, 'next' => 'https://api.ebay.com/x?offset=1' ) ) ),
	$tcg_code( TCGiant_Sync_API::fulfillment_numbers( array( 'fulfillments' => array(), 'total' => 0, 'warnings' => array( array( 'errorId' => 1 ) ) ) ) ),
	$tcg_code( TCGiant_Sync_API::fulfillment_numbers( array( 'fulfillments' => array( array() ), 'total' => 1 ) ) ),
	$tcg_code( TCGiant_Sync_API::fulfillment_numbers( array( 'fulfillments' => array( array( 'fulfillmentId' => 'X', 'shipmentTrackingNumber' => 'LX1' ), array() ), 'total' => 5, 'next' => 'n', 'warnings' => array( 'w' ) ) ) ),
	$tcg_code( TCGiant_Sync_API::fulfillment_numbers( array( 'fulfillments' => array(), 'total' => 0 ) ) ),
	$tcg_code( TCGiant_Sync_API::fulfillment_numbers( array( 'fulfillments' => array( array( 'fulfillmentId' => 'X' ) ), 'total' => '2' ) ) ),
	$tcg_code( TCGiant_Sync_API::fulfillment_numbers( array( 'fulfillments' => array( array( 'fulfillmentId' => 'X' ) ), 'total' => 1, 'next' => '', 'warnings' => array() ) ) ),
), array( 'unreadable_fulfillments', 'unreadable_fulfillments', 'unreadable_fulfillments', 'unreadable_fulfillments', array( 'LX1' ), array(), array(), array() ) );
// The live read's shape (step 6b(a), 2026-12-07): a label bought on eBay,
// its number as the fulfillmentId too, and the package line's quantity
// null. Only the number is read; nothing reads a package line's quantity.
check( 'fulfillment_numbers(): the live shape of an eBay-bought label (fulfillmentId = number, the package line\'s quantity null) gives its number', TCGiant_Sync_API::fulfillment_numbers( array( 'fulfillments' => array( array( 'fulfillmentId' => 'ESUS000000001', 'shipmentTrackingNumber' => 'ESUS000000001', 'shippingCarrierCode' => 'eBay Standard Delivery', 'shippedDate' => '2099-01-01T00:00:00.000Z', 'lineItems' => array( array( 'lineItemId' => '10000000000001', 'quantity' => null ) ) ) ), 'total' => 1 ) ), array( 'ESUS000000001' ) );
check( 'fulfillment_numbers(): each number once, trimmed, in eBay\'s order; none for none',array( TCGiant_Sync_API::fulfillment_numbers( array( 'fulfillments' => array( array( 'shipmentTrackingNumber' => ' B2 ' ), array(), array( 'shipmentTrackingNumber' => 'A1' ), array( 'shipmentTrackingNumber' => 'B2' ) ) ) ), TCGiant_Sync_API::fulfillment_numbers( array( 'total' => 0 ) ) ), array( array( 'B2', 'A1' ), array() ) );

// A label bought there for one line of two: the other line, beside it.
shop();
$o = tracked( '21-00005-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ), array( 'lines' => array( array( 'item' => '110000000001' ), array( 'item' => '110000000002' ) ) ) );
$SHIPPED['21-00005-00001']       = array( href( '21-00005-00001', '9400111111111111111111' ) );
$SHIPPED_LINES['21-00005-00001'] = array( line_id( '21-00005-00001', 0 ) );
complete( $o );
check( 'a label bought on eBay for one line of two: the other line as an additional package, the label kept; no CompleteSale', array( posts(), $SHIPPED['21-00005-00001'], $CALLS ), array( array( array( $BASE . '21-00005-00001/shipping_fulfillment/create_additional', package( array( line_id( '21-00005-00001', 1 ) => 1 ), 'UPS', '1Z1' ) ) ), array( href( '21-00005-00001', '9400111111111111111111' ), href( '21-00005-00001', '1Z1' ) ), array() ) );

// The "already" check comes before the line items are read: an answer whose
// lines cannot be read, with this number there, is "already", not an error.
shop();
$o = tracked( '21-00006-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
$FULFIL = array( rest_answer( 200, array( 'orderId' => '21-00006-00001', 'lineItems' => 'unreadable', 'fulfillmentHrefs' => array( href( '21-00006-00001', '1Z1' ) ) ) ) );
complete( $o );
check( 'already on eBay, the line items unreadable: "already", as info, no error - asked first', array( rest(), $o->notes, lines( 'info' ), lines( 'error' ) ), array( array( 'GET ' . $BASE . '21-00006-00001' ), array( 'Tracking already on eBay: 1Z1 (UPS)' ), array( sprintf( 'Order #%d: Tracking already on eBay (1Z1), so nothing was sent.', $o->get_id() ) ), array() ) );

// ---------------------------------------------------------------------------
echo "\nF1: WHAT EBAY HOLDS - THE LINE ITEMS' STATUSES\n" . str_repeat( '=', 132 ) . "\n";

// Each: the lines (id => quantity, status), the hrefs, and what goes: the
// first package of these lines, an additional one of these, or CompleteSale.
$OTHER_HREF = array( href( '21-00007-00001', '9400111111111111111111' ) );
$statuses = array(
	'no package: every line NOT_STARTED'                           => array( array( '1' => array( 1, 'NOT_STARTED' ), '2' => array( 2, 'NOT_STARTED' ) ), array(), 'first', array( '1' => 1, '2' => 2 ), 0 ),
	'no package: no statuses'                                       => array( array( '1' => array( 1 ), '2' => array( 3 ) ), array(), 'first', array( '1' => 1, '2' => 3 ), 0 ),
	'no package: statuses eBay does not document, taken as NOT_STARTED' => array( array( '1' => array( 1, 'SHIPPED' ), '2' => array( 1, 'fulfilled' ), '3' => array( 1, 7 ), '4' => array( 1, array( 'FULFILLED' ) ), '5' => array( 1, null ) ), array(), 'first', array( '1' => 1, '2' => 1, '3' => 1, '4' => 1, '5' => 1 ), 0 ),
	'no hrefs, one FULFILLED: the NOT_STARTED one, its quantity'    => array( array( '1' => array( 1, 'FULFILLED' ), '2' => array( 2, 'NOT_STARTED' ) ), array(), 'additional', array( '2' => 2 ), 0 ),
	'no hrefs, one IN_PROGRESS: the NOT_STARTED one'                => array( array( '1' => array( 3, 'IN_PROGRESS' ), '2' => array( 1, 'NOT_STARTED' ) ), array(), 'additional', array( '2' => 1 ), 1 ),
	'no hrefs, IN_PROGRESS only'                                    => array( array( '1' => array( 3, 'IN_PROGRESS' ) ), array(), 'CompleteSale' ),
	'no hrefs, every line FULFILLED'                                => array( array( '1' => array( 1, 'FULFILLED' ), '2' => array( 1, 'FULFILLED' ) ), array(), 'CompleteSale' ),
	'no hrefs, one FULFILLED, one with no status: not sent'         => array( array( '1' => array( 1, 'FULFILLED' ), '2' => array( 1 ) ), array(), 'CompleteSale' ),
	'hrefs, every line NOT_STARTED: all of them'                    => array( array( '1' => array( 1, 'NOT_STARTED' ), '2' => array( 4, 'NOT_STARTED' ) ), $OTHER_HREF, 'additional', array( '1' => 1, '2' => 4 ), 0 ),
	'hrefs, one of each: the NOT_STARTED one alone, its quantity'   => array( array( '1' => array( 1, 'FULFILLED' ), '2' => array( 2, 'NOT_STARTED' ), '3' => array( 1, 'IN_PROGRESS' ), '4' => array( 1 ), '5' => array( 1, 'SHIPPED' ) ), $OTHER_HREF, 'additional', array( '2' => 2 ), 3 ),
	'hrefs, NOT_STARTED beside "not_started" and a number: the one, two left out' => array( array( '1' => array( 1, 'NOT_STARTED' ), '2' => array( 1, 'not_started' ), '3' => array( 1, 0 ) ), $OTHER_HREF, 'additional', array( '1' => 1 ), 2 ),
	'hrefs, no statuses: none sent'                                 => array( array( '1' => array( 1 ), '2' => array( 1 ) ), $OTHER_HREF, 'CompleteSale' ),
	'hrefs, statuses eBay does not document: none sent'             => array( array( '1' => array( 1, 'SHIPPED' ), '2' => array( 1, null ) ), $OTHER_HREF, 'CompleteSale' ),
	'hrefs, "not_started" in lower case: not exactly NOT_STARTED'   => array( array( '1' => array( 1, 'not_started' ) ), $OTHER_HREF, 'CompleteSale' ),
	'hrefs, statuses that are no word (a number, a list): none sent' => array( array( '1' => array( 1, 7 ), '2' => array( 1, array( 'NOT_STARTED' ) ) ), $OTHER_HREF, 'CompleteSale' ),
	'no hrefs, one FULFILLED, one whose status is a number: not sent' => array( array( '1' => array( 1, 'FULFILLED' ), '2' => array( 1, 0 ) ), array(), 'CompleteSale' ),
	'hrefs, IN_PROGRESS only'                                       => array( array( '1' => array( 2, 'IN_PROGRESS' ) ), $OTHER_HREF, 'CompleteSale' ),
	'hrefs, every line FULFILLED'                                   => array( array( '1' => array( 1, 'FULFILLED' ) ), $OTHER_HREF, 'CompleteSale' ),
);
foreach ( $statuses as $label => $case ) {
	shop();
	$o      = tracked( '21-00007-00001', array( '_tracking_number' => 'RM-1234-GB', '_tracking_provider' => 'Royal Mail' ) );
	$FULFIL = array( order_answer( '21-00007-00001', $case[0], $case[1] ) );
	if ( 'CompleteSale' === $case[2] ) {
		// Nothing left to send: getShippingFulfillments shows no number
		// (marked shipped without one), so CompleteSale goes.
		$FULFIL[] = fulfillments( array( null ) );
	}
	complete( $o );
	if ( 'CompleteSale' === $case[2] ) {
		check( 'F1 - ' . $label . ': nothing left to send - getOrder, getShippingFulfillments with no number, then CompleteSale as 3.51.0 sent it, counted once', array( rest(), tracking_bodies(), counted() ), array( array( 'GET ' . $BASE . '21-00007-00001', 'GET ' . $BASE . '21-00007-00001/shipping_fulfillment' ), array( tracking_body_729b184( '21-00007-00001', 'RM-1234-GB', 'Royal Mail' ) ), 1 ) );
		check( '  3.51.0\'s note, "(CompleteSale)"; the reason for the order, as info; no once-a-day line, no error', array( $o->notes, lines( 'success' ), lines( 'info' ), lines( 'error' ), get_option( $NOTED, '' ) ), array( array( 'Tracking pushed to eBay: RM-1234-GB (Royal Mail)' ), array( sprintf( 'Order #%d: Tracking pushed to eBay (RM-1234-GB) (CompleteSale).', $o->get_id() ) ), array( sprintf( 'Order #%d: eBay already shows this order shipped, or being shipped, so its tracking number was sent with CompleteSale, as before 3.52.0.', $o->get_id() ) ), array(), '' ) );
	} else {
		$url = $BASE . '21-00007-00001/shipping_fulfillment' . ( 'additional' === $case[2] ? '/create_additional' : '' );
		check( 'F1 - ' . $label . ': ' . ( 'first' === $case[2] ? 'createShippingFulfillment' : 'createAdditionalShippingFulfillment' ) . ', these lines; no CompleteSale', array( posts(), $CALLS ), array( array( array( $url, package( $case[3], 'RoyalMail', 'RM1234GB' ) ) ), array() ) );
		check( '  the note; the log; ' . ( $case[4] ? 'R3: the ' . $case[4] . ' line(s) left out said for the order, as info' : 'nothing left out, nothing more said' ), array( $o->notes, lines( 'success' ), lines( 'info' ), count( $REST ) ), array( array( 'Tracking pushed to eBay: RM1234GB (RoyalMail, from "Royal Mail")' ), array( sprintf( 'Order #%d: Tracking pushed to eBay (RM1234GB) (%s).', $o->get_id(), 'additional' === $case[2] ? 'Fulfillment API, an additional package' : 'Fulfillment API' ) ), $case[4] ? array( sprintf( 'Order #%d: %d line item(s) that eBay shows shipped in part, or with no status it documents, were left out of the additional package.', $o->get_id(), $case[4] ) ) : array(), 2 ) );
	}
}

// Nothing left to send, and CompleteSale refused: its failure named, the
// reason said all the same.
shop();
$o        = tracked( '21-00008-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
$FULFIL   = array( order_answer( '21-00008-00001', array( '1' => array( 1, 'FULFILLED' ) ), $OTHER_HREF ), fulfillments( array( null ) ) );
$COMPLETE = array( array( '21916222', 'The order is not eligible.' ) );
complete( $o );
check( 'F1 - nothing left to send, CompleteSale refused: the failure named CompleteSale, no note; the reason said', array( calls( 'CompleteSale' ), push_errors(), $o->notes, count( lines( 'info' ) ), get_option( $NOTED, '' ) ), array( 1, array( sprintf( 'Order #%d: Failed to push tracking to eBay — CompleteSale: The order is not eligible.', $o->get_id() ) ), array(), 1, '' ) );

// Nothing left to send at the soft ceiling: CompleteSale goes past it, as before.
shop();
$o = tracked( '21-00009-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
roomy( array( 'global_calls' => 40000 ) );
$SHIPPED['21-00009-00001'] = array( href( '21-00009-00001', '5000000009' ) );
$UNTRACKED                 = array( '5000000009' );
$before = counted();
complete( $o );
check( 'F1 - nothing left to send at the soft ceiling: CompleteSale goes past it, counted once', array( calls( 'CompleteSale' ), counted() - $before, $o->notes ), array( 1, 1, array( 'Tracking pushed to eBay: 1Z1 (UPS)' ) ) );

// eBay refusing an additional package for the order (403, 32900): not the
// token's scope, so no CompleteSale.
shop();
$o = tracked( '21-00010-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ), array( 'lines' => array( array( 'item' => '110000000001' ), array( 'item' => '110000000002' ) ) ) );
$SHIPPED['21-00010-00001']       = array( href( '21-00010-00001', '9400111111111111111111' ) );
$SHIPPED_LINES['21-00010-00001'] = array( line_id( '21-00010-00001', 0 ) );
$NO_UPLOAD                       = array( '21-00010-00001' );
complete( $o );
check( 'F2 - eBay\'s 403 32900 "Tracking upload is not allowed" on the additional package: no CompleteSale, the failure named', array( count( $REST ), $CALLS, $o->notes, push_errors(), get_option( $NOTED, '' ) ), array( 2, array(), array(), array( sprintf( 'Order #%d: Failed to push tracking to eBay — createAdditionalShippingFulfillment: eBay API Error 403 (Tracking upload is not allowed for this order)', $o->get_id() ) ), '' ) );

// ---------------------------------------------------------------------------
echo "\nCOMPLETING AN ORDER TWICE\n" . str_repeat( '=', 132 ) . "\n";

shop();
$o = tracked( '22-00001-00001', array( '_tracking_number' => '1Z999AA10123456784', '_tracking_provider' => 'ups' ) );
complete( $o );
check( 'the first time: the package', array( count( posts() ), $o->notes ), array( 1, array( 'Tracking pushed to eBay: 1Z999AA10123456784 (UPS, from "ups")' ) ) );
$o->update_status( 'processing' );
complete( $o );
check( 'the second time: getOrder, nothing sent; the note says it is there', array( rest(), $CALLS, $o->notes, $SHIPPED['22-00001-00001'] ), array( array( 'GET ' . $BASE . '22-00001-00001' ), array(), array( 'Tracking pushed to eBay: 1Z999AA10123456784 (UPS, from "ups")', 'Tracking already on eBay: 1Z999AA10123456784 (UPS, from "ups")' ), array( href( '22-00001-00001', '1Z999AA10123456784' ) ) ) );
$o->update_status( 'processing' );
$o->update_meta_data( '_tracking_number', 'RM123456789GB' );
$o->update_meta_data( '_tracking_provider', 'royal-mail' );
complete( $o );
check( 'R1 - completed again with another number: every line shipped already - getOrder, getShippingFulfillments, nothing sent; the first package kept', array( rest(), $CALLS, counted(), $SHIPPED['22-00001-00001'] ), array( array( 'GET ' . $BASE . '22-00001-00001', 'GET ' . $BASE . '22-00001-00001/shipping_fulfillment' ), array(), 0, array( href( '22-00001-00001', '1Z999AA10123456784' ) ) ) );
check( '  the note names eBay\'s number and the new one; the line for the order, as info; no error', array( array_slice( $o->notes, 2 ), lines( 'info' ), lines( 'error' ) ), array( array( kept_note( '1Z999AA10123456784', 'RM123456789GB' ) ), array( kept_line( $o, '1Z999AA10123456784', 'RM123456789GB' ) ), array() ) );

// ---------------------------------------------------------------------------
echo "\nD3: AN ANSWER THAT CANNOT BE READ\n" . str_repeat( '=', 132 ) . "\n";

$NONE = 'getOrder: eBay\'s answer lists no line items, so nothing was sent.';
$BAD  = 'getOrder: eBay\'s answer has a line item without a line item ID or a quantity, so nothing was sent.';
$unreadable = array(
	'no lineItems'                       => array( rest_answer( 200, array( 'orderId' => '23-00001-00001' ) ), $NONE ),
	'lineItems empty'                    => array( rest_answer( 200, array( 'orderId' => '23-00001-00001', 'lineItems' => array() ) ), $NONE ),
	'lineItems null'                     => array( rest_answer( 200, '{"orderId":"23-00001-00001","lineItems":null}' ), $NONE ),
	'lineItems a word'                   => array( rest_answer( 200, array( 'lineItems' => 'all' ) ), $NONE ),
	'lineItems a number'                 => array( rest_answer( 200, array( 'lineItems' => 3 ) ), $NONE ),
	'a body that is not JSON'            => array( rest_answer( 200, '<html>eBay</html>' ), $NONE ),
	'an empty body'                      => array( rest_answer( 200, '' ), $NONE ),
	'a JSON list'                        => array( rest_answer( 200, '[1,2]' ), $NONE ),
	'a JSON word'                        => array( rest_answer( 200, '"ok"' ), $NONE ),
	'a line with no lineItemId'          => array( rest_answer( 200, array( 'lineItems' => array( array( 'quantity' => 1 ) ) ) ), $BAD ),
	'an empty lineItemId'                => array( rest_answer( 200, array( 'lineItems' => array( array( 'lineItemId' => '', 'quantity' => 1 ) ) ) ), $BAD ),
	'a lineItemId that is a number'      => array( rest_answer( 200, array( 'lineItems' => array( array( 'lineItemId' => 10000000301, 'quantity' => 1 ) ) ) ), $BAD ),
	'a lineItemId that is a list'        => array( rest_answer( 200, array( 'lineItems' => array( array( 'lineItemId' => array( '1' ), 'quantity' => 1 ) ) ) ), $BAD ),
	'a lineItemId null'                  => array( rest_answer( 200, '{"lineItems":[{"lineItemId":null,"quantity":1}]}' ), $BAD ),
	'no quantity'                        => array( rest_answer( 200, array( 'lineItems' => array( array( 'lineItemId' => '1' ) ) ) ), $BAD ),
	'quantity 0'                         => array( rest_answer( 200, array( 'lineItems' => array( array( 'lineItemId' => '1', 'quantity' => 0 ) ) ) ), $BAD ),
	'quantity -1'                        => array( rest_answer( 200, array( 'lineItems' => array( array( 'lineItemId' => '1', 'quantity' => -1 ) ) ) ), $BAD ),
	'quantity "1", a word'               => array( rest_answer( 200, array( 'lineItems' => array( array( 'lineItemId' => '1', 'quantity' => '1' ) ) ) ), $BAD ),
	'quantity 1.5'                       => array( rest_answer( 200, '{"lineItems":[{"lineItemId":"1","quantity":1.5}]}' ), $BAD ),
	'quantity 1.0'                       => array( rest_answer( 200, '{"lineItems":[{"lineItemId":"1","quantity":1.0}]}' ), $BAD ),
	'quantity true'                      => array( rest_answer( 200, '{"lineItems":[{"lineItemId":"1","quantity":true}]}' ), $BAD ),
	'quantity null'                      => array( rest_answer( 200, '{"lineItems":[{"lineItemId":"1","quantity":null}]}' ), $BAD ),
	'a line that is a word'              => array( rest_answer( 200, array( 'lineItems' => array( '10000000301' ) ) ), $BAD ),
	'a line that is null'                => array( rest_answer( 200, '{"lineItems":[null]}' ), $BAD ),
	'lineItems keyed by name'            => array( rest_answer( 200, array( 'lineItems' => array( 'lineItemId' => '1', 'quantity' => 1 ) ) ), $BAD ),
	'one good line, then one bad'        => array( rest_answer( 200, array( 'lineItems' => array( array( 'lineItemId' => '1', 'quantity' => 1 ), array( 'lineItemId' => '2', 'quantity' => 0 ) ) ) ), $BAD ),
	'one bad line, then one good'        => array( rest_answer( 200, array( 'lineItems' => array( array( 'quantity' => 1 ), array( 'lineItemId' => '2', 'quantity' => 1 ) ) ) ), $BAD ),
);
foreach ( $unreadable as $label => $case ) {
	shop();
	$o      = tracked( '23-00001-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
	$FULFIL = array( $case[0] );
	complete( $o );
	check( 'unreadable - ' . $label . ': getOrder only, no CompleteSale, no note; the order named, as error', array( rest(), $CALLS, $o->notes, push_errors(), count( lines( 'error' ) ), get_option( $NOTED, '' ) ), array( array( 'GET ' . $BASE . '23-00001-00001' ), array(), array(), array( sprintf( 'Order #%d: Failed to push tracking to eBay — %s', $o->get_id(), $case[1] ) ), 1, '' ) );
}
check( 'fulfillment_lines(): a good answer read as sent', TCGiant_Sync_API::fulfillment_lines( array( 'lineItems' => array( array( 'lineItemId' => '5', 'quantity' => 4, 'sku' => 'X' ) ) ) ), array( array( 'lineItemId' => '5', 'quantity' => 4 ) ) );

// ---------------------------------------------------------------------------
echo "\nD4: THE TRACKING NUMBER\n" . str_repeat( '=', 132 ) . "\n";

$numbers = array(
	'spaces'                       => array( '1Z 999 AA1 012 345 6784', '1Z999AA10123456784' ),
	'hyphens'                      => array( 'RM-1234-5678-GB', 'RM12345678GB' ),
	'slashes'                      => array( 'AB/123/CD', 'AB123CD' ),
	'dots and underscores'         => array( 'AB.12_3', 'AB123' ),
	'a tab, a line break'          => array( "AB\t12\n3", 'AB123' ),
	'spaces round it'              => array( '  9400 1000 ', '94001000' ),
	'a letter that is not ASCII'   => array( 'ÄB12', 'B12' ),
	'already clean'                => array( 'LX123456789DE', 'LX123456789DE' ),
	'"00"'                         => array( '00', '00' ),
	'a number, not a word'         => array( 12345, '12345' ),
);
foreach ( $numbers as $label => $case ) {
	shop();
	$o = tracked( '24-00001-00001', array( '_tracking_number' => $case[0], '_tracking_provider' => 'UPS' ) );
	complete( $o );
	check( 'number - ' . $label . ': sent as letters and digits; the note and the log show it as sent', array( posts()[0][1] ?? null, $o->notes, $LOG[0][1] ?? null ), array( package( array( line_id( '24-00001-00001' ) => 1 ), 'UPS', $case[1] ), array( 'Tracking pushed to eBay: ' . $case[1] . ' (UPS)' ), sprintf( 'Order #%d: Tracking pushed to eBay (%s) (Fulfillment API).', $o->get_id(), $case[1] ) ) );
}

$emptied = array(
	'only hyphens'          => '---',
	'only spaces'           => '   ',
	'only punctuation'      => ' / . _ - ',
	'"0", as before'        => '0',
	'empty'                 => '',
	'a list'                => array( '1Z1' ),
	'letters not ASCII'     => 'ÄÖÜ',
);
foreach ( $emptied as $label => $raw ) {
	shop();
	$o = tracked( '24-00002-00001', array( '_tracking_number' => $raw, '_tracking_provider' => 'UPS' ) );
	complete( $o );
	check( 'no number - ' . $label . ': nothing sent, the skip as before', array( $HTTP, $o->notes, $LOG ), array( 0, array(), array( array( 'info', sprintf( 'Order #%d: No tracking number found. Skipping eBay tracking push.', $o->get_id() ) ) ) ) );
}

shop();
$o = tracked( '24-00003-00001', array( '_wc_shipment_tracking_items' => array( array( 'tracking_number' => '9400 1000 0000 0000 0000 00', 'tracking_provider' => 'usps' ), array( 'tracking_number' => 'SECOND', 'tracking_provider' => 'ups' ) ) ) );
complete( $o );
check( 'from WooCommerce Shipment Tracking\'s items: the first, normalised, its carrier mapped', array( posts()[0][1] ?? null, $o->notes ), array( package( array( line_id( '24-00003-00001' ) => 1 ), 'USPS', '9400100000000000000000' ), array( 'Tracking pushed to eBay: 9400100000000000000000 (USPS, from "usps")' ) ) );

shop();
$o = tracked( '24-00004-00001', array( '_tracking_number' => '1Z1', '_wc_shipment_tracking_items' => array( array( 'tracking_number' => 'OTHER', 'tracking_provider' => 'fedex' ) ) ) );
complete( $o );
check( '_tracking_number first, its carrier _tracking_provider (none here: Other), as before', array( posts()[0][1] ?? null, $o->notes ), array( package( array( line_id( '24-00004-00001' ) => 1 ), 'Other', '1Z1' ), array( 'Tracking pushed to eBay: 1Z1 (Other)' ) ) );

shop();
$o = tracked( '24-00005-00001', array( '_wc_shipment_tracking_items' => array( array( 'tracking_number' => '--', 'tracking_provider' => 'usps' ) ) ) );
complete( $o );
check( 'Shipment Tracking\'s number emptied: the skip', array( $HTTP, $LOG ), array( 0, array( array( 'info', sprintf( 'Order #%d: No tracking number found. Skipping eBay tracking push.', $o->get_id() ) ) ) ) );

check( 'ebay_tracking_number(): null, a list, an object give nothing', array( TCGiant_Sync_Orders::ebay_tracking_number( null ), TCGiant_Sync_Orders::ebay_tracking_number( array( 'A1' ) ), TCGiant_Sync_Orders::ebay_tracking_number( new stdClass() ) ), array( '', '', '' ) );

// ---------------------------------------------------------------------------
echo "\nD5: THE CARRIER\n" . str_repeat( '=', 132 ) . "\n";

$codes = TCGiant_Sync_Orders::EBAY_CARRIERS;
check( 'eBay\'s codes: 166 - the 167 of ShippingCarrierCodeType but CustomCode - as read 2026-12-04', array( count( $codes ), md5( implode( ',', $codes ) ) ), array( 166, '0b4e9bfcd5c1c4e6d75038e7fa5e925c' ) );
check( '  CustomCode not among them, Other is; letters and digits only; no two alike in any case', array( in_array( 'CustomCode', $codes, true ), in_array( 'Other', $codes, true ), count( preg_grep( '/^[A-Za-z0-9]+$/', $codes ) ), count( array_unique( array_map( 'strtolower', $codes ) ) ) ), array( false, true, 166, 166 ) );

$missed = array();
foreach ( $codes as $code ) {
	$forms = array( $code, strtolower( $code ), strtoupper( $code ), ' ' . $code . ' ', implode( '-', str_split( $code ) ), implode( '_', str_split( strtolower( $code ) ) ), implode( '.', str_split( $code, 2 ) ), implode( ' ', str_split( strtoupper( $code ), 3 ) ) );
	foreach ( $forms as $form ) {
		if ( TCGiant_Sync_Orders::ebay_carrier( $form ) !== $code ) {
			$missed[] = $form;
		}
	}
}
check( 'every code, in any case, with spaces, hyphens, underscores or dots: itself (8 forms each)', $missed, array() );

// The brief's aliases. dhl-express is DHLEXPRESS, eBay's own code for it:
// the exact rule comes first (notes: flagged, the brief listed it as DHL).
$aliases = array(
	'usps' => 'USPS', 'united-states-postal-service' => 'USPS', 'ups' => 'UPS', 'fedex' => 'FedEx',
	'dhl' => 'DHL', 'dhl-express' => 'DHLEXPRESS', 'dhl-ecommerce' => 'DHLGlobalMail', 'dhl-global-mail' => 'DHLGlobalMail',
	'royal-mail' => 'RoyalMail', 'parcelforce' => 'Parcelforce', 'parcel-force' => 'Parcelforce',
	'evri' => 'Hermes', 'hermes' => 'Hermes', 'hermes-uk' => 'Hermes', 'myhermes' => 'Hermes', 'yodel' => 'Yodel',
	'dpd' => 'DPD', 'dpd-uk' => 'DPD', 'australia-post' => 'AustraliaPost', 'auspost' => 'AustraliaPost',
	'deutsche-post' => 'DeutschePost', 'la-poste' => 'LAPOSTE', 'postnl' => 'PostNL', 'an-post' => 'AnPost',
	'gls' => 'GLS', 'tnt' => 'TNT', 'ontrac' => 'ONTRACK', 'canada-post' => 'Other',
);
$got = array();
foreach ( $aliases as $slug => $code ) {
	$got[ $slug ] = TCGiant_Sync_Orders::ebay_carrier( $slug );
}
check( 'every slug in the brief\'s table', $got, $aliases );

$names = array(
	'Royal Mail' => 'RoyalMail', 'United States Postal Service' => 'USPS', 'U.S.P.S.' => 'USPS', 'DHL eCommerce' => 'DHLGlobalMail',
	'DHL Express' => 'DHLEXPRESS', 'Australia Post' => 'AustraliaPost', 'Deutsche Post' => 'DeutschePost', 'La Poste' => 'LAPOSTE',
	'An Post' => 'AnPost', 'Parcel Force' => 'Parcelforce', 'Hermes UK' => 'Hermes', 'myHermes' => 'Hermes', 'Evri' => 'Hermes',
	'EVRI' => 'Hermes', 'DPD UK' => 'DPD', 'OnTrac' => 'ONTRACK', 'Canada Post' => 'Other', 'FedEx' => 'FedEx', 'U P S' => 'UPS',
	'Hermes_UK' => 'Hermes', 'AusPost' => 'AustraliaPost', 'DHL/Express' => 'DHLEXPRESS', "UPS\t" => 'UPS',
	"Royal\u{00A0}Mail" => 'RoyalMail', 'USPS®' => 'USPS', '(Royal Mail)' => 'RoyalMail', "Royal\nMail" => 'RoyalMail', 'Royal Mail™' => 'RoyalMail',
);
$got = array();
foreach ( $names as $name => $code ) {
	$got[ $name ] = TCGiant_Sync_Orders::ebay_carrier( $name );
}
check( 'the names the plugins show', $got, $names );

$other = array( 'Speedy Couriers', 'Canada Post', 'canadapost', 'Purolator', '', '   ', '-', null, false, array( 'UPS' ), new stdClass(), 'CustomCode', 'customcode', 'Custom-Code', 'custom code', 'Other', 'other', 'UPS Ground', 'Royal Mail 1st', 'usps2', 'Royal Mail (Tracked)', 'Purolator®' );
$got = array();
foreach ( $other as $p ) {
	$got[] = TCGiant_Sync_Orders::ebay_carrier( $p );
}
check( 'unknown, empty, null, false, a list, an object, CustomCode in any form, Other: Other', $got, array_fill( 0, count( $other ), 'Other' ) );

$every = array();
foreach ( array_merge( $codes, array_keys( $aliases ), array_keys( $names ), array( 'CustomCode', 'CUSTOMCODE', 'Speedy Couriers' ) ) as $p ) {
	$every[] = TCGiant_Sync_Orders::ebay_carrier( $p );
}
check( 'never CustomCode; always one of eBay\'s codes', array( in_array( 'CustomCode', $every, true ), count( array_diff( $every, $codes ) ) ), array( false, 0 ) );

$table = TCGiant_Sync_Orders::CARRIER_ALIASES;
check( 'the alias table: each key as read (lower case, letters and digits), no key a code already, each value a code', array( count( preg_grep( '/^[a-z0-9]+$/', array_keys( $table ) ) ), count( array_intersect( array_keys( $table ), array_map( 'strtolower', $codes ) ) ), count( array_diff( $table, $codes ) ), count( $table ) ), array( 8, 0, 0, 8 ) );

$shown = array(
	'UPS'             => array( 'UPS', 'UPS' ),
	'ups'             => array( 'UPS', 'UPS, from "ups"' ),
	'royal-mail'      => array( 'RoyalMail', 'RoyalMail, from "royal-mail"' ),
	'Speedy Couriers' => array( 'Other', 'Other, from "Speedy Couriers"' ),
	'Other'           => array( 'Other', 'Other' ),
	''                => array( 'Other', 'Other' ),
	'Canada Post'     => array( 'Other', 'Other, from "Canada Post"' ),
	'CustomCode'      => array( 'Other', 'Other, from "CustomCode"' ),
);
foreach ( $shown as $stored => $want ) {
	shop();
	$o = tracked( '25-00001-00001', array( '_tracking_number' => '1Z999', '_tracking_provider' => $stored ) );
	complete( $o );
	check( 'carrier stored "' . $stored . '": the code sent; the note names what was stored when it differs', array( json_decode( (string) ( posts()[0][1] ?? '' ), true )['shippingCarrierCode'] ?? null, $o->notes ), array( $want[0], array( 'Tracking pushed to eBay: 1Z999 (' . $want[1] . ')' ) ) );
}

// ---------------------------------------------------------------------------
echo "\nD6: COMPLETESALE, ONLY WHEN THE FULFILLMENT API CANNOT TAKE IT\n" . str_repeat( '=', 132 ) . "\n";

// Each: the answers (getOrder's, then the POST's), the reason the log gives,
// the REST requests sent, and whether eBay has a package already.
$fallback = array(
	'getOrder 403, eBay\'s words'                       => array( array( refusal( 403, 1100, 'Access denied', $SCOPE_WORDS ) ), 'getOrder: eBay API Error 403 (' . $SCOPE_WORDS . ')', 1 ),
	'getOrder 403, no body'                             => array( array( rest_answer( 403, '' ) ), 'getOrder: eBay API Error 403', 1 ),
	'getOrder 400, "Insufficient permissions"'          => array( array( refusal( 400, 1100, 'Access denied', $SCOPE_WORDS ) ), 'getOrder: eBay API Error 400 (' . $SCOPE_WORDS . ')', 1 ),
	'getOrder 400, "scope"'                             => array( array( refusal( 400, 1100, 'Access denied', 'The access token does not have the required scope.' ) ), 'getOrder: eBay API Error 400 (The access token does not have the required scope.)', 1 ),
	'getOrder 401, insufficient_scope'                  => array( array( refusal( 401, 1100, 'insufficient_scope', '' ) ), 'getOrder: eBay API Error 401 (insufficient_scope)', 1 ),
	'getOrder 401, "Insufficient permissions"'          => array( array( refusal( 401, 1100, 'Access denied', $SCOPE_WORDS ) ), 'getOrder: eBay API Error 401 (' . $SCOPE_WORDS . ')', 1 ),
	'getOrder 404, no body'                             => array( array( rest_answer( 404, '' ) ), 'getOrder: eBay API Error 404', 1 ),
	'getOrder 404, errorId 32100'                       => array( array( refusal( 404, 32100, 'Invalid order ID: 26-00001-00001' ) ), 'getOrder: eBay API Error 404 (Invalid order ID: 26-00001-00001)', 1 ),
	'getOrder 400, errorId 32100'                       => array( array( refusal( 400, 32100, 'Invalid order ID: 26-00001-00001' ) ), 'getOrder: eBay API Error 400 (Invalid order ID: 26-00001-00001)', 1 ),
	'getOrder 400, errorId 2002'                        => array( array( refusal( 400, 2002, 'Resource not found' ) ), 'getOrder: eBay API Error 400 (Resource not found)', 1 ),
	'getOrder 400, errorId "2002", a word'              => array( array( refusal( 400, '2002', 'Resource not found' ) ), 'getOrder: eBay API Error 400 (Resource not found)', 1 ),
	'getOrder 400, errorId 32100 the second of two'     => array( array( rest_answer( 400, array( 'errors' => array( array( 'errorId' => 32800, 'message' => 'Bad request' ), array( 'errorId' => 32100, 'message' => 'Invalid order ID' ) ) ) ) ), 'getOrder: eBay API Error 400 (Bad request)', 1 ),
	'createShippingFulfillment 403'                     => array( array( 'GOT', refusal( 403, 1100, 'Access denied', $SCOPE_WORDS ) ), 'createShippingFulfillment: eBay API Error 403 (' . $SCOPE_WORDS . ')', 2 ),
	'createShippingFulfillment 403, no body'            => array( array( 'GOT', rest_answer( 403, '' ) ), 'createShippingFulfillment: eBay API Error 403', 2 ),
	'createShippingFulfillment 400, "scopes"'           => array( array( 'GOT', refusal( 400, 1100, 'Access denied', 'Insufficient scopes for this request.' ) ), 'createShippingFulfillment: eBay API Error 400 (Insufficient scopes for this request.)', 2 ),
	'createShippingFulfillment 401, insufficient_scope' => array( array( 'GOT', refusal( 401, 1100, 'insufficient_scope' ) ), 'createShippingFulfillment: eBay API Error 401 (insufficient_scope)', 2 ),
	'createAdditionalShippingFulfillment 403'           => array( array( 'GOT', refusal( 403, 1100, 'Access denied', $SCOPE_WORDS ) ), 'createAdditionalShippingFulfillment: eBay API Error 403 (' . $SCOPE_WORDS . ')', 2, true ),
	'createShippingFulfillment 403, errorId 30499 (below the Fulfillment API\'s)' => array( array( 'GOT', refusal( 403, 30499, 'Access denied' ) ), 'createShippingFulfillment: eBay API Error 403 (Access denied)', 2 ),
	'createShippingFulfillment 403, errorId 34601 (above them)' => array( array( 'GOT', refusal( 403, 34601, 'Access denied' ) ), 'createShippingFulfillment: eBay API Error 403 (Access denied)', 2 ),
	'createShippingFulfillment 400, GSP 34300'          => array( array( 'GOT', refusal( 400, 34300, 'Mark As Shipped for multiple Global Shipping Program line items is not supported' ) ), 'createShippingFulfillment: eBay API Error 400 (Mark As Shipped for multiple Global Shipping Program line items is not supported)', 2 ),
	'createShippingFulfillment 400, GSP 34200'          => array( array( 'GOT', refusal( 400, 34200, 'Global Shipping Program line items cannot be shipped with other line items' ) ), 'createShippingFulfillment: eBay API Error 400 (Global Shipping Program line items cannot be shipped with other line items)', 2 ),
	'createShippingFulfillment 400, GSP "34300", a word, the second error' => array( array( 'GOT', rest_answer( 400, array( 'errors' => array( array( 'errorId' => 32200, 'message' => 'Invalid input' ), array( 'errorId' => '34300', 'message' => 'GSP' ) ) ) ) ), 'createShippingFulfillment: eBay API Error 400 (Invalid input)', 2 ),
	'createAdditionalShippingFulfillment 400, GSP 34300' => array( array( 'GOT', refusal( 400, 34300, 'Mark As Shipped for multiple Global Shipping Program line items is not supported' ) ), 'createAdditionalShippingFulfillment: eBay API Error 400 (Mark As Shipped for multiple Global Shipping Program line items is not supported)', 2, true ),
	'createShippingFulfillment 403, GSP 34300'          => array( array( 'GOT', refusal( 403, 34300, 'GSP' ) ), 'createShippingFulfillment: eBay API Error 403 (GSP)', 2 ),
	'createShippingFulfillment 403, 32900 beside GSP 34300 (R4: the GSP rule, not the scope rule)' => array( array( 'GOT', rest_answer( 403, array( 'errors' => array( array( 'errorId' => 32900, 'message' => 'Tracking upload is not allowed for this order' ), array( 'errorId' => 34300, 'message' => 'GSP' ) ) ) ) ), 'createShippingFulfillment: eBay API Error 403 (Tracking upload is not allowed for this order)', 2 ),
);
foreach ( $fallback as $label => $case ) {
	shop();
	$o = tracked( '26-00001-00001', array( '_tracking_number' => 'RM 1234 5678 GB', '_tracking_provider' => 'Royal Mail' ) );
	if ( ! empty( $case[3] ) ) {
		// A package eBay holds that none of this order's lines is in.
		$SHIPPED['26-00001-00001']       = array( href( '26-00001-00001', '9400111111111111111111' ) );
		$SHIPPED_LINES['26-00001-00001'] = array();
	}
	$FULFIL = array();
	foreach ( $case[0] as $answer ) {
		$FULFIL[] = 'GOT' === $answer ? got( '26-00001-00001' ) : $answer;
	}
	$day_before = gmdate( 'Y-m-d' );
	complete( $o );
	$day_after = gmdate( 'Y-m-d' );
	check( 'falls back - ' . $label . ': CompleteSale, 729b184\'s body, the number and carrier as stored; counted once', array( count( $REST ), tracking_bodies(), calls( 'CompleteSale' ), counted() ), array( $case[2], array( tracking_body_729b184( '26-00001-00001', 'RM 1234 5678 GB', 'Royal Mail' ) ), 1, 1 ) );
	check( '  the note and the log as before, "(CompleteSale)"; the once-a-day line, as info; no error', array( $o->notes, lines( 'success' ), lines( 'info' ), lines( 'error' ) ), array( array( 'Tracking pushed to eBay: RM 1234 5678 GB (Royal Mail)' ), array( sprintf( 'Order #%d: Tracking pushed to eBay (RM 1234 5678 GB) (CompleteSale).', $o->get_id() ) ), array( sprintf( 'eBay\'s Fulfillment API would not take tracking for order #%d (%s), so it was sent with CompleteSale, the Trading call it replaces.', $o->get_id(), $case[1] ) ), array() ) );
	check( '  the day kept, not autoloaded', array( in_array( get_option( $NOTED, '' ), array( $day_before, $day_after ), true ), $AUTOLOAD[ $NOTED ] ?? 'unset' ), array( true, false ) );
}

// Said once a UTC day.
shop();
$a = tracked( '26-00002-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => '' ) );
$b = tracked( '26-00003-00001', array( '_tracking_number' => '1Z2', '_tracking_provider' => 'UPS' ) );
$c = tracked( '26-00004-00001', array( '_tracking_number' => '1Z3', '_tracking_provider' => 'UPS' ) );
$FULFIL = array( rest_answer( 403, '' ) );
complete( $a );
check( 'the first fallback of the day: said; the carrier as stored - none - sent as Other, as before', array( count( lines( 'info' ) ), tracking_bodies(), $a->notes ), array( 1, array( tracking_body_729b184( '26-00002-00001', '1Z1', 'Other' ) ), array( 'Tracking pushed to eBay: 1Z1 (Other)' ) ) );
$FULFIL = array( rest_answer( 403, '' ) );
complete( $b );
check( 'a second the same day: sent, counted, not said again', array( calls( 'CompleteSale' ), counted(), lines( 'info' ), lines( 'success' ) ), array( 1, 2, array(), array( sprintf( 'Order #%d: Tracking pushed to eBay (1Z2) (CompleteSale).', $b->get_id() ) ) ) );
update_option( $NOTED, '2000-01-01', false );
$FULFIL = array( rest_answer( 403, '' ) );
complete( $c );
check( 'another day: said again', array( count( lines( 'info' ) ), get_option( $NOTED ) !== '2000-01-01' ), array( 1, true ) );

// Its own day: 3.51.0's GetUserPreferences line, said today, does not silence it.
shop();
$d = tracked( '26-00006-00001', array( '_tracking_number' => '1Z4', '_tracking_provider' => 'UPS' ) );
update_option( TCGiant_Sync_API::OOS_FALLBACK_NOTED_OPTION, gmdate( 'Y-m-d' ), false );
$FULFIL = array( rest_answer( 403, '' ) );
complete( $d );
check( 'its own day: 3.51.0\'s line said today does not silence it; the option is not 3.51.0\'s', array( count( lines( 'info' ) ), $NOTED !== TCGiant_Sync_API::OOS_FALLBACK_NOTED_OPTION ), array( 1, true ) );

// A fallback eBay refuses.
shop();
$o = tracked( '26-00005-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
$FULFIL   = array( rest_answer( 403, '' ) );
$COMPLETE = array( array( '21916222', 'The order is not eligible.' ) );
complete( $o );
check( 'CompleteSale refused: the failure named CompleteSale, no note; the line said all the same', array( calls( 'CompleteSale' ), push_errors(), $o->notes, count( lines( 'info' ) ) ), array( 1, array( sprintf( 'Order #%d: Failed to push tracking to eBay — CompleteSale: The order is not eligible.', $o->get_id() ) ), array(), 1 ) );

// Everything else: logged with eBay's words, no CompleteSale, so a parcel is
// never announced twice. Each: answers, the error, REST requests sent.
$no_fallback = array(
	'getOrder 400, other words'                           => array( array( refusal( 400, 32800, 'Invalid request', 'The request has errors.' ) ), 'getOrder: eBay API Error 400 (The request has errors.)' . $AGAIN, 1 ),
	'getOrder 400, "telescope"'                           => array( array( refusal( 400, 32800, 'Bad request', 'The telescope is not for sale.' ) ), 'getOrder: eBay API Error 400 (The telescope is not for sale.)' . $AGAIN, 1 ),
	'getOrder 401, an invalid token'                      => array( array( refusal( 401, 1001, 'Invalid access token', 'Invalid access token. Check the value of the Authorization HTTP request header.' ) ), 'getOrder: eBay API Error 401 (Invalid access token. Check the value of the Authorization HTTP request header.)' . $AGAIN, 1 ),
	'getOrder 409'                                        => array( array( refusal( 409, 32500, 'Conflict' ) ), 'getOrder: eBay API Error 409 (Conflict)' . $AGAIN, 1 ),
	'getOrder 500, three times'                           => array( array_fill( 0, 3, refusal( 500, 10500, 'System error', 'There was a problem with an eBay internal system or process.' ) ), 'getOrder: eBay API Error 500 (There was a problem with an eBay internal system or process.)' . $AGAIN, 3 ),
	'getOrder 500 naming a scope, three times'            => array( array_fill( 0, 3, refusal( 500, 10500, 'Missing scope' ) ), 'getOrder: eBay API Error 500 (Missing scope)' . $AGAIN, 3 ),
	'getOrder out of reach, three times'                  => array( array( 'timeout', 'timeout', 'timeout' ), 'getOrder: cURL error 28: Operation timed out' . $AGAIN, 3 ),
	'getOrder 429'                                        => array( array( rest_answer( 429, '' ) ), 'getOrder: eBay returned HTTP 429 (too many requests)' . $AGAIN, 1 ),
	'createShippingFulfillment 400'                       => array( array( 'GOT', refusal( 400, 32200, 'Invalid input', 'The tracking number is not valid for the shipping carrier.' ) ), 'createShippingFulfillment: eBay API Error 400 (The tracking number is not valid for the shipping carrier.)', 2 ),
	'createShippingFulfillment 400, errorId 32100'        => array( array( 'GOT', refusal( 400, 32100, 'Invalid order ID: 27-00001-00001' ) ), 'createShippingFulfillment: eBay API Error 400 (Invalid order ID: 27-00001-00001)', 2 ),
	'createShippingFulfillment 404, errorId 32100'        => array( array( 'GOT', refusal( 404, 32100, 'Invalid order ID: 27-00001-00001' ) ), 'createShippingFulfillment: eBay API Error 404 (Invalid order ID: 27-00001-00001)', 2 ),
	'createShippingFulfillment 404, no body'              => array( array( 'GOT', rest_answer( 404, '' ) ), 'createShippingFulfillment: eBay API Error 404', 2 ),
	'createShippingFulfillment 409'                       => array( array( 'GOT', refusal( 409, 32600, 'Conflict', 'The order has been fulfilled.' ) ), 'createShippingFulfillment: eBay API Error 409 (The order has been fulfilled.)', 2 ),
	'createShippingFulfillment 401, an invalid token'     => array( array( 'GOT', refusal( 401, 1001, 'Invalid access token' ) ), 'createShippingFulfillment: eBay API Error 401 (Invalid access token)', 2 ),
	'createShippingFulfillment 500, three times; getOrder again, no package' => array( array( 'GOT', refusal( 500, 10500, 'System error' ), refusal( 500, 10500, 'System error' ), refusal( 500, 10500, 'System error' ) ), 'createShippingFulfillment: eBay API Error 500 (System error)', 5 ),
	'createShippingFulfillment out of reach, three times; getOrder again, no package' => array( array( 'GOT', 'timeout', 'timeout', 'timeout' ), 'createShippingFulfillment: cURL error 28: Operation timed out', 5 ),
	'createShippingFulfillment 429'                       => array( array( 'GOT', rest_answer( 429, '' ) ), 'createShippingFulfillment: eBay returned HTTP 429 (too many requests).', 2 ),
	'createShippingFulfillment 202, not a 201'            => array( array( 'GOT', rest_answer( 202, '' ) ), 'createShippingFulfillment: eBay API Error 202', 2 ),
	'createShippingFulfillment 302'                       => array( array( 'GOT', rest_answer( 302, '' ) ), 'createShippingFulfillment: eBay API Error 302', 2 ),
	'createAdditionalShippingFulfillment 400'             => array( array( 'GOT', refusal( 400, 32200, 'Invalid input' ) ), 'createAdditionalShippingFulfillment: eBay API Error 400 (Invalid input)', 2, true ),
	'createAdditionalShippingFulfillment 404'             => array( array( 'GOT', refusal( 404, 2002, 'Resource not found' ) ), 'createAdditionalShippingFulfillment: eBay API Error 404 (Resource not found)', 2, true ),
	'createAdditionalShippingFulfillment 403, errorId 32900 (eBay\'s, refusing the order)' => array( array( 'GOT', refusal( 403, 32900, 'Tracking upload is not allowed for this order' ) ), 'createAdditionalShippingFulfillment: eBay API Error 403 (Tracking upload is not allowed for this order)', 2, true ),
	'createShippingFulfillment 403, errorId 32900'         => array( array( 'GOT', refusal( 403, 32900, 'Tracking upload is not allowed for this order' ) ), 'createShippingFulfillment: eBay API Error 403 (Tracking upload is not allowed for this order)', 2 ),
	'createShippingFulfillment 403, errorId "32900", a word' => array( array( 'GOT', refusal( 403, '32900', 'Tracking upload is not allowed for this order' ) ), 'createShippingFulfillment: eBay API Error 403 (Tracking upload is not allowed for this order)', 2 ),
	'createShippingFulfillment 403, errorId 30500 (the first of the Fulfillment API\'s)' => array( array( 'GOT', refusal( 403, 30500, 'System error' ) ), 'createShippingFulfillment: eBay API Error 403 (System error)', 2 ),
	'createShippingFulfillment 403, errorId 34600 (the last)' => array( array( 'GOT', refusal( 403, 34600, 'Total shipped quantity' ) ), 'createShippingFulfillment: eBay API Error 403 (Total shipped quantity)', 2 ),
	'createShippingFulfillment 409, GSP 34300 (R4: a 400 or a 403 only)' => array( array( 'GOT', refusal( 409, 34300, 'GSP' ) ), 'createShippingFulfillment: eBay API Error 409 (GSP)', 2 ),
	'createShippingFulfillment 202, GSP 34300'             => array( array( 'GOT', refusal( 202, 34300, 'GSP' ) ), 'createShippingFulfillment: eBay API Error 202 (GSP)', 2 ),
	'createShippingFulfillment 401, GSP 34200'             => array( array( 'GOT', refusal( 401, 34200, 'GSP' ) ), 'createShippingFulfillment: eBay API Error 401 (GSP)', 2 ),
	'createAdditionalShippingFulfillment 409, GSP 34300'   => array( array( 'GOT', refusal( 409, 34300, 'GSP' ) ), 'createAdditionalShippingFulfillment: eBay API Error 409 (GSP)', 2, true ),
	'createShippingFulfillment 401 insufficient_scope, beside 32900' => array( array( 'GOT', rest_answer( 401, array( 'errors' => array( array( 'errorId' => 1100, 'message' => 'insufficient_scope' ), array( 'errorId' => 32900, 'message' => 'Tracking upload is not allowed for this order' ) ) ) ) ), 'createShippingFulfillment: eBay API Error 401 (insufficient_scope)', 2 ),
);
foreach ( $no_fallback as $label => $case ) {
	shop();
	$o = tracked( '27-00001-00001', array( '_tracking_number' => '1Z999AA10123456784', '_tracking_provider' => 'UPS' ) );
	if ( ! empty( $case[3] ) ) {
		$SHIPPED['27-00001-00001']       = array( href( '27-00001-00001', '9400111111111111111111' ) );
		$SHIPPED_LINES['27-00001-00001'] = array();
	}
	$FULFIL = array();
	foreach ( $case[0] as $answer ) {
		$FULFIL[] = 'GOT' === $answer ? got( '27-00001-00001' ) : $answer;
	}
	complete( $o );
	check( 'no fallback - ' . $label . ': no CompleteSale, nothing counted, no note; the failure named, with eBay\'s words', array( count( $REST ), $CALLS, counted(), $o->notes, push_errors(), get_option( $NOTED, '' ) ), array( $case[2], array(), 0, array(), array( sprintf( 'Order #%d: Failed to push tracking to eBay — %s', $o->get_id(), $case[1] ) ), '' ) );
}

$fine = array(
	'200, a body'            => array( rest_answer( 200, array( 'ok' => true ) ), 2 ),
	'204, no body'           => array( rest_answer( 204, '' ), 2 ),
	'500, then 201'          => array( array( refusal( 500, 10500, 'System error' ), rest_answer( 201, '' ) ), 3 ),
);
foreach ( $fine as $label => $case ) {
	shop();
	$o      = tracked( '27-00002-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
	$FULFIL = array_merge( array( got( '27-00002-00001' ) ), isset( $case[0]['response'] ) ? array( $case[0] ) : $case[0] );
	complete( $o );
	check( 'the POST answered ' . $label . ': taken as done', array( count( $REST ), $CALLS, $o->notes, lines( 'success' ), push_errors() ), array( $case[1], array(), array( 'Tracking pushed to eBay: 1Z1 (UPS)' ), array( sprintf( 'Order #%d: Tracking pushed to eBay (1Z1) (Fulfillment API).', $o->get_id() ) ), array() ) );
}

// ---------------------------------------------------------------------------
echo "\nF4: A POST THAT MAY HAVE BEEN TAKEN - GETORDER AGAIN, NEVER COMPLETESALE\n" . str_repeat( '=', 132 ) . "\n";

$EXISTS = refusal( 409, 34500, 'A shipping fulfillment already exists for this order.' );
$FULL   = refusal( 400, 34600, 'Total shipped quantity for line item 5 equals or exceeds the ordered quantity' );
$NEW    = order_answer( '27-00003-00001', array( '5' => array( 1, 'NOT_STARTED' ) ) );
$HELD   = order_answer( '27-00003-00001', array( '5' => array( 1, 'NOT_STARTED' ) ), array( href( '27-00003-00001', 'OTHER' ) ) );
$THERE  = order_answer( '27-00003-00001', array( '5' => array( 1, 'FULFILLED' ) ), array( href( '27-00003-00001', '1Z1' ) ) );
// Each: the answers in turn, the result ('shipped', 'added' or the error), the REST requests.
$again = array(
	'out of reach, then 409 34500; getOrder again shows the number'      => array( array( $NEW, 'timeout', $EXISTS, $THERE ), 'shipped', 4 ),
	'out of reach, then 409 34500; getOrder again without it'            => array( array( $NEW, 'timeout', $EXISTS, $NEW ), 'createShippingFulfillment: eBay API Error 409 (A shipping fulfillment already exists for this order.)', 4 ),
	'409 34500 at once (another push first); getOrder again shows it'    => array( array( $NEW, $EXISTS, $THERE ), 'shipped', 3 ),
	'409 34500 at once; getOrder again without it'                       => array( array( $NEW, $EXISTS, $NEW ), 'createShippingFulfillment: eBay API Error 409 (A shipping fulfillment already exists for this order.)', 3 ),
	'out of reach three times; getOrder again shows the number'          => array( array( $NEW, 'timeout', 'timeout', 'timeout', $THERE ), 'shipped', 5 ),
	'out of reach three times; getOrder again refused'                   => array( array( $NEW, 'timeout', 'timeout', 'timeout', refusal( 404, 2002, 'Resource not found' ) ), 'createShippingFulfillment: cURL error 28: Operation timed out', 5 ),
	'500, then 201: no read again'                                       => array( array( $NEW, refusal( 500, 10500, 'System error' ), rest_answer( 201, '' ) ), 'shipped', 3 ),
	'500, then 403 for the scope: no CompleteSale after a resend'        => array( array( $NEW, refusal( 500, 10500, 'System error' ), refusal( 403, 1100, 'Access denied', $SCOPE_WORDS ), $NEW ), 'createShippingFulfillment: eBay API Error 403 (' . $SCOPE_WORDS . ')', 4 ),
	'500, then GSP 34300: no CompleteSale after a resend'                => array( array( $NEW, refusal( 500, 10500, 'System error' ), refusal( 400, 34300, 'GSP' ), $NEW ), 'createShippingFulfillment: eBay API Error 400 (GSP)', 4 ),
	'additional package 400 34600; getOrder again shows the number'      => array( array( $HELD, $FULL, $THERE ), 'added', 3 ),
	'additional package 400 34600; getOrder again without it'            => array( array( $HELD, $FULL, $HELD ), 'createAdditionalShippingFulfillment: eBay API Error 400 (Total shipped quantity for line item 5 equals or exceeds the ordered quantity)', 3 ),
	'409 with another errorId: not read again'                           => array( array( $NEW, refusal( 409, 32600, 'Conflict' ) ), 'createShippingFulfillment: eBay API Error 409 (Conflict)', 2 ),
	'400 34600 to the first package: read again, not there'              => array( array( $NEW, $FULL, $NEW ), 'createShippingFulfillment: eBay API Error 400 (Total shipped quantity for line item 5 equals or exceeds the ordered quantity)', 3 ),
	'409 34600, not 400: not read again'                                 => array( array( $NEW, refusal( 409, 34600, 'Conflict' ) ), 'createShippingFulfillment: eBay API Error 409 (Conflict)', 2 ),
	'400 34500, not 409: not read again'                                 => array( array( $NEW, refusal( 400, 34500, 'Please use PUT operation for updating shipping fulfillment' ) ), 'createShippingFulfillment: eBay API Error 400 (Please use PUT operation for updating shipping fulfillment)', 2 ),
);
foreach ( $again as $label => $case ) {
	shop();
	$o      = tracked( '27-00003-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
	$FULFIL = $case[0];
	complete( $o );
	if ( in_array( $case[1], array( 'shipped', 'added' ), true ) ) {
		check( 'F4 - ' . $label . ': taken as done, the note and the line as ever; no CompleteSale, no error line', array( count( $REST ), $CALLS, $o->notes, lines( 'success' ), lines( 'error' ), get_option( $NOTED, '' ) ), array( $case[2], array(), array( 'Tracking pushed to eBay: 1Z1 (UPS)' ), array( sprintf( 'Order #%d: Tracking pushed to eBay (1Z1) (%s).', $o->get_id(), 'added' === $case[1] ? 'Fulfillment API, an additional package' : 'Fulfillment API' ) ), array(), '' ) );
	} else {
		check( 'F4 - ' . $label . ': the failure stands, named, the only error line; no CompleteSale, no note', array( count( $REST ), $CALLS, $o->notes, lines( 'error' ), get_option( $NOTED, '' ) ), array( $case[2], array(), array(), array( sprintf( 'Order #%d: Failed to push tracking to eBay — %s', $o->get_id(), $case[1] ) ), '' ) );
	}
	if ( $case[2] > 2 && 'GET' === ( $REST[ $case[2] - 1 ]['args']['method'] ?? '' ) ) {
		$read_again = $REST[ $case[2] - 1 ];
	}
}
check( 'F4 - getOrder read again: GET of the order\'s URL, as the first, not counted', array( $read_again['args'] ?? null, $read_again['url'] ?? null ), array( array( 'method' => 'GET', 'headers' => $HEADERS, 'timeout' => 30 ), $BASE . '27-00003-00001' ) );

// R3: an additional package found by the read again, a line IN_PROGRESS left
// out of it - said for the order, as for a package taken at once.
$HELD_PART  = order_answer( '27-00003-00001', array( '5' => array( 1, 'NOT_STARTED' ), '6' => array( 2, 'IN_PROGRESS' ) ), array( href( '27-00003-00001', 'OTHER' ) ) );
$THERE_PART = order_answer( '27-00003-00001', array( '5' => array( 1, 'FULFILLED' ), '6' => array( 2, 'IN_PROGRESS' ) ), array( href( '27-00003-00001', 'OTHER' ), href( '27-00003-00001', '1Z1' ) ) );
shop();
$o      = tracked( '27-00003-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
$FULFIL = array( $HELD_PART, $FULL, $THERE_PART );
complete( $o );
check( 'F4/R3 - an additional package, 400 34600, getOrder again shows the number, a line IN_PROGRESS left out: the package said, then the line left out, as info', array( count( $REST ), $o->notes, lines( 'success' ), lines( 'info' ), lines( 'error' ) ), array( 3, array( 'Tracking pushed to eBay: 1Z1 (UPS)' ), array( sprintf( 'Order #%d: Tracking pushed to eBay (1Z1) (Fulfillment API, an additional package).', $o->get_id() ) ), array( sprintf( 'Order #%d: 1 line item(s) that eBay shows shipped in part, or with no status it documents, were left out of the additional package.', $o->get_id() ) ), array() ) );
check( '  the package itself: line 5 alone', posts(), array( array( $BASE . '27-00003-00001/shipping_fulfillment/create_additional', package( array( '5' => 1 ), 'UPS', '1Z1' ) ) ) );
shop();
$o      = tracked( '27-00003-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
$FULFIL = array( $HELD_PART, $FULL, $HELD_PART );
complete( $o );
check( 'F4/R3 - the same, getOrder again without the number: the failure alone, nothing said of the line left out', array( lines( 'info' ), count( lines( 'error' ) ) ), array( array(), 1 ) );

// R3: ship_with_tracking()'s count, asked directly - set on 'added', 0 otherwise.
$api  = TCGiant_Sync_API::instance();
$left = array();
$runs = array(
	array( $HELD_PART, rest_answer( 201, '' ) ),
	array( $HELD_PART, $FULL, $THERE_PART ),
	array( $HELD_PART, $FULL, $HELD_PART ),
	array( $THERE_PART ),
	array_fill( 0, 3, refusal( 500, 10500, 'System error' ) ),
	array( order_answer( '27-00003-00001', array( '5' => array( 1, 'NOT_STARTED' ), '6' => array( 2, 'IN_PROGRESS' ), '7' => array( 1 ) ) ), rest_answer( 201, '' ) ),
);
foreach ( $runs as $answers ) {
	shop();
	$n      = 9;
	$FULFIL = $answers;
	$r      = $api->ship_with_tracking( '27-00003-00001', '1Z1', 'UPS', $n );
	$left[] = is_wp_error( $r ) ? 'error' : $r;
	$left[] = $n;
}
check( 'R3 - $left_out: the lines left out on \'added\' (taken at once: 1; found again: 1; IN_PROGRESS beside a line of no status, no hrefs: 2), else 0 (an error after the read again, "already", getOrder failing)', $left, array( 'added', 1, 'added', 1, 'error', 0, 'already', 0, 'error', 0, 'added', 2 ) );
check( '  and called without it, as 3.51.0\'s callers would: no count asked, the same answer', ( function () use ( $api, $HELD_PART ) {
	shop();
	$GLOBALS['FULFIL'] = array( $HELD_PART, rest_answer( 201, '' ) );
	return $api->ship_with_tracking( '27-00003-00001', '1Z1', 'UPS' );
} )(), 'added' );

// ---------------------------------------------------------------------------
echo "\nD7: THE DAY'S CALLS\n" . str_repeat( '=', 132 ) . "\n";

$ceilings = array(
	'every shop at the soft ceiling'      => function () { roomy( array( 'global_calls' => 40000 ) ); },
	'every shop at the day\'s limit'      => function () { roomy( array( 'global_calls' => 50000 ) ); },
	'this site at its own allowance'      => function () { $GLOBALS['OPTIONS'][ 'tcgiant_sync_api_calls_' . gmdate( 'Y-m-d' ) ] = 1000; },
);
foreach ( $ceilings as $label => $set ) {
	shop();
	$o = tracked( '28-00001-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
	$set();
	$before = counted();
	complete( $o );
	check( $label . ': getOrder and the POST still go, not counted, not held', array( count( $REST ), counted() - $before, $o->notes ), array( 2, 0, array( 'Tracking pushed to eBay: 1Z1 (UPS)' ) ) );

	shop();
	$o = tracked( '28-00002-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
	$set();
	$before = counted();
	$FULFIL = array( rest_answer( 403, '' ) );
	complete( $o );
	check( $label . ': the CompleteSale fallback goes past it, counted once', array( calls( 'CompleteSale' ), counted() - $before, $o->notes ), array( 1, 1, array( 'Tracking pushed to eBay: 1Z1 (UPS)' ) ) );
}

// ---------------------------------------------------------------------------
echo "\nTHE OTHER CHECKS, AS BEFORE\n" . str_repeat( '=', 132 ) . "\n";

shop();
$o = tracked( '29-00002-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
$o->meta['_ebay_order_id'] = '';
complete( $o );
check( 'not an eBay order: nothing sent, nothing said', array( $HTTP, $LOG, $o->notes ), array( 0, array(), array() ) );

shop();
$o = tracked( '29-00003-00001', array( '_tracking_provider' => 'UPS' ) );
complete( $o );
check( 'no tracking number: the skip, nothing sent', array( $HTTP, $LOG ), array( 0, array( array( 'info', sprintf( 'Order #%d: No tracking number found. Skipping eBay tracking push.', $o->get_id() ) ) ) ) );

shop();
$o = tracked( '29-00004-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
foreach ( $o->items as $item ) {
	$item->meta = array();
}
complete( $o );
check( 'no item with an eBay item ID: nothing sent, nothing said', array( $HTTP, $LOG, $o->notes ), array( 0, array(), array() ) );

check( 'uninstall.php deletes the fallback\'s day', false !== strpos( (string) file_get_contents( $ROOT . '/uninstall.php' ), "'" . $NOTED . "'," ), true );

// ---------------------------------------------------------------------------
echo "\nPRIVACY: NO BUYER IN A NOTE OR A LOG LINE\n" . str_repeat( '=', 132 ) . "\n";

$PII     = array( 'Ann Buyer', '1 Main St', 'Springfield', 'ann@example.com', 'annbuyer_99', '62701', '555-0100' );
$person  = array(
	'buyer'                        => array( 'username' => 'annbuyer_99', 'buyerRegistrationAddress' => array( 'fullName' => 'Ann Buyer', 'email' => 'ann@example.com' ) ),
	'fulfillmentStartInstructions' => array( array( 'shippingStep' => array( 'shipTo' => array( 'fullName' => 'Ann Buyer', 'email' => 'ann@example.com', 'primaryPhone' => array( 'phoneNumber' => '555-0100' ), 'contactAddress' => array( 'addressLine1' => '1 Main St', 'city' => 'Springfield', 'postalCode' => '62701' ) ) ) ) ),
);
$scenes = array(
	'pushed'      => array( rest_answer( 200, array_merge( array( 'lineItems' => array( array( 'lineItemId' => '1', 'quantity' => 1 ) ) ), $person ) ) ),
	'already'     => array( rest_answer( 200, array_merge( array( 'lineItems' => array( array( 'lineItemId' => '1', 'quantity' => 1 ) ), 'fulfillmentHrefs' => array( href( '29-00005-00001', '1Z1' ) ) ), $person ) ) ),
	'additional'  => array( rest_answer( 200, array_merge( array( 'lineItems' => array( array( 'lineItemId' => '1', 'quantity' => 1, 'lineItemFulfillmentStatus' => 'NOT_STARTED' ) ), 'fulfillmentHrefs' => array( href( '29-00005-00001', 'X' ) ) ), $person ) ) ),
	'shipped on eBay' => array( rest_answer( 200, array_merge( array( 'lineItems' => array( array( 'lineItemId' => '1', 'quantity' => 1, 'lineItemFulfillmentStatus' => 'FULFILLED' ) ), 'fulfillmentHrefs' => array( href( '29-00005-00001', 'X' ) ) ), $person ) ), rest_answer( 200, array_merge( array( 'fulfillments' => array( array( 'fulfillmentId' => 'X' ) ), 'total' => 1 ), $person ) ) ),
	'eBay\'s number kept' => array( rest_answer( 200, array_merge( array( 'lineItems' => array( array( 'lineItemId' => '1', 'quantity' => 1, 'lineItemFulfillmentStatus' => 'FULFILLED' ) ), 'fulfillmentHrefs' => array( href( '29-00005-00001', 'LX1' ) ) ), $person ) ), rest_answer( 200, array_merge( array( 'fulfillments' => array( array( 'fulfillmentId' => 'LX1', 'shipmentTrackingNumber' => 'LX1', 'shipTo' => $person['fulfillmentStartInstructions'][0]['shippingStep']['shipTo'] ) ), 'total' => 1 ), $person ) ) ),
	'its numbers unread' => array( rest_answer( 200, array_merge( array( 'lineItems' => array( array( 'lineItemId' => '1', 'quantity' => 1, 'lineItemFulfillmentStatus' => 'FULFILLED' ) ), 'fulfillmentHrefs' => array( href( '29-00005-00001', 'X' ) ) ), $person ) ), rest_answer( 200, $person ) ),
	'a line left out' => array( rest_answer( 200, array_merge( array( 'lineItems' => array( array( 'lineItemId' => '1', 'quantity' => 1, 'lineItemFulfillmentStatus' => 'NOT_STARTED' ), array( 'lineItemId' => '2', 'quantity' => 1, 'lineItemFulfillmentStatus' => 'IN_PROGRESS' ) ) ), $person ) ), rest_answer( 201, '' ) ),
	'read again'  => array( rest_answer( 200, array_merge( array( 'lineItems' => array( array( 'lineItemId' => '1', 'quantity' => 1 ) ) ), $person ) ), refusal( 409, 34500, 'A shipping fulfillment already exists for this order.' ), rest_answer( 200, array_merge( array( 'lineItems' => array( array( 'lineItemId' => '1', 'quantity' => 1 ) ), 'fulfillmentHrefs' => array( href( '29-00005-00001', '1Z1' ) ) ), $person ) ) ),
	'unreadable'  => array( rest_answer( 200, $person ) ),
	'fallback'    => array( rest_answer( 200, array_merge( array( 'lineItems' => array( array( 'lineItemId' => '1', 'quantity' => 1 ) ) ), $person ) ), rest_answer( 403, '' ) ),
	'refused'     => array( rest_answer( 200, array_merge( array( 'lineItems' => array( array( 'lineItemId' => '1', 'quantity' => 1 ) ) ), $person ) ), refusal( 400, 32200, 'Invalid input' ) ),
);
foreach ( $scenes as $label => $answers ) {
	shop();
	$o      = tracked( '29-00005-00001', array( '_tracking_number' => '1Z1', '_tracking_provider' => 'UPS' ) );
	$FULFIL = $answers;
	complete( $o );
	$said = implode( "\n", array_merge( $o->notes, array_map( function ( $e ) { return $e[1]; }, $LOG ) ) );
	$hits = array();
	foreach ( $PII as $p ) {
		if ( false !== strpos( $said, $p ) ) {
			$hits[] = $p;
		}
	}
	check( $label . ': something said, nothing of the buyer\'s', array( '' !== $said, $hits ), array( true, array() ) );
}

// ---------------------------------------------------------------------------
echo "\nD9: A STAGING COPY (A CHILD RUN, TCGIANT_SYNC_IS_STAGING DEFINED)\n" . str_repeat( '=', 132 ) . "\n";

$child = array();
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --staging 2>&1', $child );
foreach ( $child as $line ) {
	if ( preg_match( '/^\s*(\d+) passed, (\d+) failed/', $line, $m ) ) {
		$pass += (int) $m[1];
		$fail += (int) $m[2];
		printf( "  (child: %d checks passed, %d failed)\n", $m[1], $m[2] );
		continue;
	}
	echo $line, "\n";
}
if ( ! preg_grep( '/passed, \d+ failed/', $child ) ) {
	$fail++;
	echo "  FAIL  the staging child gave no summary\n";
}

check( 'no PHP warning or notice', $WARNINGS, array() );

printf( "\n  %d passed, %d failed\n\n", $pass, $fail );
exit( $fail > 0 ? 1 : 0 );
