<?php
/**
 * Harness: a photo is put on eBay through eBay's Media API (3.49.2).
 *
 * With "Host listing images on eBay?" on, or beside a photo already on eBay,
 * a push uploads each photo and sends eBay's address for it. Until 3.49.2 it
 * used the Trading call UploadSiteHostedPictures, which eBay decommissioned
 * (30 September 2026, by its API Deprecation Status page) and by 28 October
 * answered with HTTP 404 - not XML, so every upload came back "invalid_xml",
 * and a push's photos went from the website, a listing with eBay-hosted
 * photos went without them, a new listing whose main photo needed an upload
 * was not sent, and a relist with changed photos was refused, Auto-Relist
 * trying again every run. Now: the Media API's createImageFromFile.
 *
 * Loaded for real: TCGiant_Sync_API's upload_picture(), request_with_retry()
 * and upload_refusal() down to the HTTP call, wp_remote_request() played as
 * eBay's Media API; the exporter's item build (Verify's, which decides and
 * uploads a listing's photos as a push does) and TCGiant_Sync_Own_Photos, on
 * template-world; the photos' files are real files in this run's TMP. Only
 * the day's call budget is played (is_daily_budget_exhausted(); the real one
 * is test-call-budget.php's), and the day's count is read from its one
 * statement (fix round 1: each Media API request is counted, as
 * UploadSiteHostedPictures was); a staging copy is test-staging-detect.php's.
 *
 * @package TCGiant_Sync
 */

require __DIR__ . '/support/template-world.php';

// What a push needs of the plugin's other classes, played as
// test-picture-hosting.php plays them.
class TCGiant_Sync_Runtime {
	public static function __callStatic( $name, $args ) { return null; }
}
class TCGiant_Sync_Inventory {
	const SETTLE_KEYS = array();
	public static function note_ebay_end( $product_id, array $item ) {}
	public static function ended_by_shop( $product_id, $item_id ) { return false; }
	public static function restocked_after_website_sale( $product_id ) { return 0; }
	public static function listing_already_settled( $product_id, $item_id ) { return false; }
	public static function apply_ended_listing_stock( $product_id, $listed, $sold ) { return 1; }
}
class TCGiant_Sync_DB {
	public static function upsert( $row ) { return 1; }
}
class TCGiant_Sync_Listing_Link {
	public static function find_products_sharing_item_id( $product_id, $item_id ) { return array(); }
}
function get_attached_file( $id ) { return $GLOBALS['W']['files'][ (int) $id ] ?? false; }
function get_the_title( $id ) { return 'Photo ' . (int) $id; }
if ( ! function_exists( 'wp_rand' ) ) {
	function wp_rand( $min = 0, $max = 0 ) { return (int) $min; }
}
if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( $length = 12, $special = true, $extra = false ) { return str_repeat( 'k', (int) $length ); }
}

const MEDIA     = 'https://apim.ebay.com/commerce/media/v1_beta/image/';
const BOUNDARY  = 'TCGIANTkkkkkkkkkkkkkkkk';
const NUMBERED  = '_tcgiant_ebay_number';
const TTL       = 20 * 86400;

/** eBay's picture number for a photo, and its address as the Media API gives it (the modern EPS form). */
function media_number( $id ) { return sprintf( 'mdAAOSw%05d', (int) $id ); }
function media_url( $id ) { return 'https://i.ebayimg.com/images/g/' . media_number( $id ) . '/s-l1600.jpg'; }
/** The older EPS form, as UploadSiteHostedPictures gave it. */
function z_form( $id ) { return 'https://i.ebayimg.com/00/s/MTYwMFgxNjAw/z/' . media_number( $id ) . '/$_1.JPG?set_id=8800005007'; }

/** An HTTP answer. */
function answer( $code, $body = '', array $headers = array() ) {
	return array( 'response' => array( 'code' => $code ), 'headers' => $headers, 'body' => is_string( $body ) ? $body : json_encode( $body ) );
}
/** eBay's 201 for a picture: its address, when an unused one is removed, and where getImage reads it. */
function created( $url, $expires = null, $image_id = 'IMG-1' ) {
	$body = array( 'imageUrl' => $url, 'maxDimensionImageUrl' => str_replace( 's-l1600', 's-l5000', (string) $url ) );
	if ( null !== $expires ) {
		$body['expirationDate'] = $expires;
	}
	return answer( 201, $body, array( 'location' => MEDIA . $image_id ) );
}
/** eBay's REST error answer. */
function refused( $code, $error_id, $message, $long = null, $category = 'REQUEST' ) {
	$error = array( 'errorId' => $error_id, 'domain' => 'API_MEDIA', 'category' => $category, 'message' => $message );
	if ( null !== $long ) {
		$error['longMessage'] = $long;
	}
	return answer( $code, array( 'errors' => array( $error ) ) );
}
/** eBay's expirationDate, $seconds from $base. */
function iso( $base, $seconds ) { return gmdate( 'Y-m-d\TH:i:s.000\Z', (int) $base + (int) $seconds ); }

/**
 * eBay's Media API, played. Every request is recorded, its URL and its
 * arguments, and answered from $REPLIES in order; with none left, a 201 for
 * the photo the body names (its digits), an unused copy removed in 60 days.
 */
$GLOBALS['WIRE']    = array();
$GLOBALS['REPLIES'] = array();
function wp_remote_request( $url, $args ) {
	$GLOBALS['WIRE'][] = array( 'url' => $url, 'args' => $args );
	if ( $GLOBALS['REPLIES'] ) {
		return array_shift( $GLOBALS['REPLIES'] );
	}
	$id = preg_match( '/filename="[^"0-9]*(\d+)/', (string) ( $args['body'] ?? '' ), $m ) ? (int) $m[1] : 0;
	return created( media_url( $id ), iso( time(), 60 * 86400 ) );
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

/**
 * The real upload, the day's call budget played: spent, or (fix round 1)
 * spent after $budget_checks_left more checks - for the getImage that
 * follows an upload.
 */
class Media_API extends Template_World_API {
	public $budget_spent       = false;
	public $budget_checks_left = null;
	public function is_daily_budget_exhausted() {
		if ( null !== $this->budget_checks_left ) {
			return $this->budget_checks_left-- <= 0;
		}
		return $this->budget_spent;
	}
}

/**
 * The day's call count as the real API class writes it, by its one
 * statement, INSERT ... ON DUPLICATE KEY UPDATE, counted here (fix round 1);
 * the day's tidy finds no row.
 */
class Media_World_DB extends Template_World_DB {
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
$GLOBALS['wpdb']    = new Media_World_DB();
$GLOBALS['COUNTED'] = 0;
$GLOBALS['API'] = new Media_API();
$API            = $GLOBALS['API'];
$tcg_slot       = new ReflectionProperty( 'TCGiant_Sync_API', '_instance' );
if ( PHP_VERSION_ID < 80100 ) {
	$tcg_slot->setAccessible( true );
}
$tcg_slot->setValue( null, $API );
TCGiant_Sync_OAuth::$settings['export_category_id'] = '29223';

$DIR = sys_get_temp_dir() . '/tcg-media-upload-' . getmypid();
if ( ! is_dir( $DIR ) ) {
	mkdir( $DIR, 0777, true );
}
register_shutdown_function( function () use ( $DIR ) {
	foreach ( (array) glob( $DIR . '/*' ) as $file ) {
		@unlink( $file );
	}
	@rmdir( $DIR );
} );

/** A photo's file here. */
function picture_file( $name, $bytes = null ) {
	$file = $GLOBALS['DIR'] . '/' . $name;
	file_put_contents( $file, null === $bytes ? 'JPEG ' . $name : $bytes );
	return $file;
}

/** An upload of a file: its result, the requests it made, in order; counted() how many of the day's calls it counted. */
function upload( $file, array $replies = array() ) {
	$GLOBALS['WIRE']    = array();
	$GLOBALS['REPLIES'] = $replies;
	$before             = $GLOBALS['wpdb']->counted;
	$got                = $GLOBALS['API']->upload_picture( $file, 'Some picture name' );
	$GLOBALS['COUNTED'] = $GLOBALS['wpdb']->counted - $before;
	return array( $got, $GLOBALS['WIRE'] );
}
function counted() { return $GLOBALS['COUNTED']; }
function code_of( $got ) { return is_wp_error( $got ) ? $got->get_error_code() : 'url'; }
function said( $got ) { return is_wp_error( $got ) ? $got->get_error_message() : (string) $got; }

/** A product whose photos (the featured image first) each have a file here and an address on the website. */
function photographed( $product_id, array $photo_ids ) {
	foreach ( $photo_ids as $id ) {
		$GLOBALS['W']['images'][ $id ] = 'https://shop.example/wp-content/uploads/2026/12/coin-' . $id . '.jpg';
		$GLOBALS['W']['files'][ $id ]  = picture_file( 'coin-' . $id . '.jpg' );
	}
	return new WC_Product( $product_id, array(
		'name'        => 'Morgan Dollar ' . $product_id,
		'description' => 'A Morgan dollar.',
		'sku'         => 'MDU-' . $product_id,
		'image_id'    => $photo_ids[0],
		'gallery'     => array_slice( $photo_ids, 1 ),
	) );
}
function hosting( $on ) { update_option( 'tcgiant_sync_ebay_settings', array( 'host_images_on_ebay' => $on ? '1' : '0' ) ); }

/** Verify's build of a product (it decides and uploads photos as a push does): its PictureURLs, the requests, the warnings. */
function built( WC_Product $product, array $replies = array() ) {
	$GLOBALS['WIRE']    = array();
	$GLOBALS['REPLIES'] = $replies;
	$from               = count( $GLOBALS['W']['log'] );
	$xml                = item_xml( $product, push_settings( $product ) );
	preg_match_all( '#<PictureURL>(.*?)</PictureURL>#', (string) $xml, $m );
	$warned = array();
	foreach ( array_slice( $GLOBALS['W']['log'], $from ) as $row ) {
		if ( 'warning' === $row[0] ) {
			$warned[] = $row[1];
		}
	}
	return array( $m[1], $GLOBALS['WIRE'], $warned );
}
function unnumbered_warning( $photo, $url ) {
	return sprintf( 'Verify: photo #%d was put on eBay at %s, an address TCGiant Sync cannot read eBay\'s picture number from, so a sync may download it back from eBay as a new photo.', $photo, $url );
}

/**
 * A file the file system here cannot name - a quote, a line break - held in
 * memory, so the upload's own handling of its name is what is checked.
 */
class Mem_Stream {
	public static $files = array();
	/** Files there by their check, gone by their read (fix round 1). */
	public static $gone = array();
	public $context;
	private $data = '';
	private $pos  = 0;
	public function stream_open( $path, $mode, $options, &$opened ) {
		if ( ! isset( self::$files[ $path ] ) || isset( self::$gone[ $path ] ) ) {
			return false;
		}
		$this->data = self::$files[ $path ];
		$this->pos  = 0;
		return true;
	}
	public function stream_read( $count ) {
		$out        = (string) substr( $this->data, $this->pos, $count );
		$this->pos += strlen( $out );
		return $out;
	}
	public function stream_eof() { return $this->pos >= strlen( $this->data ); }
	public function stream_stat() { return array( 'size' => strlen( $this->data ), 'mode' => 0100644 ); }
	public function url_stat( $path, $flags ) { return isset( self::$files[ $path ] ) ? array( 'size' => strlen( self::$files[ $path ] ), 'mode' => 0100644 ) : false; }
}
stream_wrapper_register( 'mem', 'Mem_Stream' );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nTHE REQUEST: THE MEDIA API'S createImageFromFile, COUNTED AS THE TRADING UPLOAD WAS\n" . str_repeat( '=', 124 ) . "\n";

$coin = picture_file( 'coin-1.jpg', "\xFF\xD8\xFF JPEG bytes 1" );
list( $got, $wire ) = upload( $coin );
check( 'a photo uploaded: eBay\'s address for it, one request', array( $got, count( $wire ) ), array( media_url( 1 ), 1 ) );
check( '  to createImageFromFile, a POST, waiting up to 60 seconds, following no redirect (fix round 1) - and no other argument', array( $wire[0]['url'] ?? null, $wire[0]['args']['method'] ?? null, $wire[0]['args']['timeout'] ?? null, $wire[0]['args']['redirection'] ?? null, array_keys( (array) ( $wire[0]['args'] ?? array() ) ) ), array( 'https://apim.ebay.com/commerce/media/v1_beta/image/create_image_from_file', 'POST', 60, 0, array( 'method', 'headers', 'body', 'timeout', 'redirection' ) ) );
check( '  counted as one of the day\'s calls, as UploadSiteHostedPictures was (fix round 1)', counted(), 1 );
check( '  its headers: the user token as a Bearer token, multipart/form-data with its boundary, JSON back - and nothing else', $wire[0]['args']['headers'] ?? null, array(
	'Authorization' => 'Bearer world-token',
	'Content-Type'  => 'multipart/form-data; boundary=' . BOUNDARY,
	'Accept'        => 'application/json',
) );
check( '  no Trading header: no X-EBAY-API-CALL-NAME, IAF token, site or compatibility level', preg_grep( '/^X-EBAY-/i', array_keys( (array) ( $wire[0]['args']['headers'] ?? array() ) ) ), array() );
check( '  its body: one part, the form field "image", with the file name and an image type, the file\'s bytes as they are', $wire[0]['args']['body'] ?? null,
	'--' . BOUNDARY . "\r\n"
	. 'Content-Disposition: form-data; name="image"; filename="coin-1.jpg"' . "\r\n"
	. 'Content-Type: image/jpeg' . "\r\n\r\n"
	. "\xFF\xD8\xFF JPEG bytes 1\r\n"
	. '--' . BOUNDARY . "--\r\n" );
check( '  no JSON payload, no picture name - the name a caller passes goes nowhere', array( substr_count( (string) ( $wire[0]['args']['body'] ?? '' ), 'Content-Disposition' ), strpos( (string) ( $wire[0]['args']['body'] ?? '' ), 'Some picture name' ) ), array( 1, false ) );

$types = array();
foreach ( array( 'a.jpeg', 'b.JPE', 'c.png', 'd.gif', 'e.bmp', 'f.tif', 'g.TIFF', 'h.avif', 'i.heic', 'j.webp', 'k.svg', 'l' ) as $name ) {
	list( , $wire ) = upload( picture_file( $name ) );
	$types[ $name ] = preg_match( '/\r\nContent-Type: ([^\r]*)\r\n/', (string) ( $wire[0]['args']['body'] ?? '' ), $m ) ? $m[1] : null;
}
check( 'each format eBay takes by its type, whatever the extension\'s case; any other as application/octet-stream, for eBay to judge', $types, array(
	'a.jpeg' => 'image/jpeg',
	'b.JPE'  => 'image/jpeg',
	'c.png'  => 'image/png',
	'd.gif'  => 'image/gif',
	'e.bmp'  => 'image/bmp',
	'f.tif'  => 'image/tiff',
	'g.TIFF' => 'image/tiff',
	'h.avif' => 'image/avif',
	'i.heic' => 'image/heic',
	'j.webp' => 'image/webp',
	'k.svg'  => 'application/octet-stream',
	'l'      => 'application/octet-stream',
) );

Mem_Stream::$files['mem://pics/co"in' . "\r\n" . 'x.jpg'] = 'JPEG quoted';
list( $got, $wire ) = upload( 'mem://pics/co"in' . "\r\n" . 'x.jpg' );
check( 'a file name with a quote and a line break: kept out of the header\'s quoting', array( $got, preg_match( '/filename="([^"]*)"\r\n/', (string) ( $wire[0]['args']['body'] ?? '' ), $m ) ? $m[1] : null ), array( media_url( 0 ), 'coinx.jpg' ) );
Mem_Stream::$files['mem://pics/gone-between.jpg'] = 'JPEG gone';
Mem_Stream::$gone['mem://pics/gone-between.jpg']  = true;
set_error_handler( function () { return true; } );
list( $got, $wire ) = upload( 'mem://pics/gone-between.jpg' );
restore_error_handler();
check( 'a file there at its check and gone by its read (fix round 1): file_missing, nothing sent, nothing counted - not an empty picture for eBay to refuse', array( code_of( $got ), said( $got ), count( $wire ), counted() ), array( 'file_missing', 'Image file could not be read.', 0, 0 ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nTHE ANSWER: 201, ITS imageUrl, AND getImage WHEN IT HAS NONE\n" . str_repeat( '=', 124 ) . "\n";

$t0 = time();
list( $got, $wire ) = upload( $coin, array( created( media_url( 11 ), '2027-01-30T10:15:30.000Z' ) ) );
check( 'a 201: its imageUrl, and when eBay removes it unused (expirationDate) as picture_expires()', array( $got, $API->picture_expires(), count( $wire ) ), array( media_url( 11 ), (int) strtotime( '2027-01-30T10:15:30.000Z' ), 1 ) );
list( $got, $wire ) = upload( $coin, array( created( media_url( 12 ) ) ) );
check( '  none said: 0, the last upload\'s not kept', array( $got, $API->picture_expires() ), array( media_url( 12 ), 0 ) );
list( $got, $wire ) = upload( $coin, array( created( media_url( 13 ), 'not a date' ) ) );
check( '  one that cannot be read: 0', array( $got, $API->picture_expires() ), array( media_url( 13 ), 0 ) );
$tcg_fractions = array();
foreach ( array( '2027-01-30T10:15:30Z', '2027-01-30T10:15:30.123456Z', '2027-01-30T10:15:30.123456789Z' ) as $tcg_date ) {
	upload( $coin, array( created( media_url( 26 ), $tcg_date ) ) );
	$tcg_fractions[ $tcg_date ] = $API->picture_expires();
}
check( '  nine digits of a second (fix round 1): the same time as six or none - PHP 7.4\'s strtotime() reads no date past six', $tcg_fractions, array( '2027-01-30T10:15:30Z' => (int) gmmktime( 10, 15, 30, 1, 30, 2027 ), '2027-01-30T10:15:30.123456Z' => (int) gmmktime( 10, 15, 30, 1, 30, 2027 ), '2027-01-30T10:15:30.123456789Z' => (int) gmmktime( 10, 15, 30, 1, 30, 2027 ) ) );
list( $got, $wire ) = upload( $coin, array( answer( 200, array( 'imageUrl' => z_form( 14 ) ) ) ) );
check( '  a 200 is as good, its address taken as eBay gives it, in the older form too', $got, z_form( 14 ) );

list( $got, $wire ) = upload( $coin, array(
	answer( 201, array( 'expirationDate' => '2027-01-01T00:00:00.000Z' ), array( 'Location' => MEDIA . 'v1%7C1234%7C0' ) ),
	answer( 200, array( 'imageUrl' => media_url( 15 ), 'expirationDate' => '2027-02-01T00:00:00.000Z' ) ),
) );
check( 'a 201 without imageUrl: getImage, by the ID in the Location eBay gave - one call more, counted too - and its address and expirationDate', array( $got, $API->picture_expires(), count( $wire ), counted() ), array( media_url( 15 ), (int) strtotime( '2027-02-01T00:00:00.000Z' ), 2, 2 ) );
check( '  getImage exactly: a GET of the image, the ID as eBay wrote it, the same Bearer token, JSON back, no body, 30 seconds, no redirect followed', array( $wire[1]['url'] ?? null, $wire[1]['args'] ?? null ), array( MEDIA . 'v1%7C1234%7C0', array( 'method' => 'GET', 'headers' => array( 'Authorization' => 'Bearer world-token', 'Accept' => 'application/json' ), 'timeout' => 30, 'redirection' => 0 ) ) );
$API->budget_checks_left = 1;
list( $got, $wire ) = upload( $coin, array( answer( 201, array(), array( 'location' => MEDIA . 'IMG-27' ) ) ) );
$API->budget_checks_left = null;
check( '  the day\'s calls spent between the upload and getImage (fix round 1): getImage not sent - rate_limited, one request, one counted', array( code_of( $got ), said( $got ), count( $wire ), counted() ), array( 'rate_limited', 'Daily API call budget exhausted.', 1, 1 ) );
list( $got, $wire ) = upload( $coin, array(
	answer( 201, '', array( 'location' => '/commerce/media/v1_beta/image/IMG-16' ) ),
	answer( 200, array( 'imageUrl' => media_url( 16 ) ) ),
) );
check( '  a Location given as a path, and a 201 with no body at all: the same', array( $got, $wire[1]['url'] ?? null ), array( media_url( 16 ), MEDIA . 'IMG-16' ) );
list( $got, $wire ) = upload( $coin, array(
	answer( 201, array(), array( 'location' => array( MEDIA . 'IMG-17', MEDIA . 'IMG-99' ) ) ),
	answer( 200, array( 'imageUrl' => media_url( 17 ) ) ),
) );
check( '  a Location sent twice: the first', array( $got, $wire[1]['url'] ?? null ), array( media_url( 17 ), MEDIA . 'IMG-17' ) );

$tcg_no_url = array();
foreach ( array(
	'no Location'                              => array( answer( 201, array( 'maxDimensionImageUrl' => media_url( 18 ) ) ) ),
	'a Location on another host'               => array( answer( 201, array(), array( 'location' => 'https://elsewhere.example/commerce/media/v1_beta/image/IMG-18' ) ) ),
	'a Location of another kind'               => array( answer( 201, array(), array( 'location' => MEDIA . 'IMG-18/extra' ) ) ),
	'an empty imageUrl'                        => array( answer( 201, array( 'imageUrl' => '' ) ) ),
	'getImage without one either'              => array( answer( 201, array(), array( 'location' => MEDIA . 'IMG-18' ) ), answer( 200, array( 'imageId' => 'IMG-18' ) ) ),
) as $tcg_case => $tcg_replies ) {
	list( $got, $wire ) = upload( $coin, $tcg_replies );
	$tcg_no_url[ $tcg_case ] = array( code_of( $got ), said( $got ), count( $wire ), $API->picture_expires() );
}
check( 'made but no address to be had - no Location, one elsewhere or of another kind, an empty one, getImage without one - no_url, as before; the token never sent elsewhere', $tcg_no_url, array(
	'no Location'                 => array( 'no_url', 'eBay did not return a picture URL.', 1, 0 ),
	'a Location on another host'  => array( 'no_url', 'eBay did not return a picture URL.', 1, 0 ),
	'a Location of another kind'  => array( 'no_url', 'eBay did not return a picture URL.', 1, 0 ),
	'an empty imageUrl'           => array( 'no_url', 'eBay did not return a picture URL.', 1, 0 ),
	'getImage without one either' => array( 'no_url', 'eBay did not return a picture URL.', 2, 0 ),
) );
list( $got, $wire ) = upload( $coin, array( answer( 201, 'Created' ) ) );
list( $got2, $wire2 ) = upload( $coin, array( answer( 201, array(), array( 'location' => MEDIA . 'IMG-19' ) ), answer( 200, '<html>OK</html>' ) ) );
check( '  a 201, or getImage\'s 200, that is not JSON: upload_unavailable, eBay\'s answer not read', array( code_of( $got ), said( $got ), count( $wire ), code_of( $got2 ), count( $wire2 ) ), array( 'upload_unavailable', 'eBay\'s answer to the picture upload could not be read.', 1, 'upload_unavailable', 2 ) );
// getImage's refusals never last (fix round 1): eBay has the picture by then.
$tcg_leg = array();
foreach ( array(
	'403'                          => array( refused( 403, 1100, 'Access denied', 'Insufficient permissions to fulfill the request.' ), 'no_token' ),
	'401'                          => array( answer( 401, '' ), 'no_token' ),
	'429'                          => array( answer( 429, '' ), 'rate_limited' ),
	'400, 2001'                    => array( refused( 400, 2001, 'Too many requests.' ), 'rate_limited' ),
	'400, a picture error'         => array( refused( 400, 190203, 'The image format is not supported.' ), 'upload_unavailable' ),
	'400, the ID'                  => array( refused( 400, 190100, 'The image ID is not valid.' ), 'upload_unavailable' ),
	'413'                          => array( answer( 413, '' ), 'upload_unavailable' ),
	'415'                          => array( answer( 415, '' ), 'upload_unavailable' ),
	'422'                          => array( refused( 422, 190210, 'Unprocessable.' ), 'upload_unavailable' ),
	'404'                          => array( refused( 404, 190404, 'Image not found.' ), 'upload_unavailable' ),
	'409, a limit in words'        => array( refused( 409, 190300, 'Daily image quota used.' ), 'upload_unavailable' ),
	'302, a redirect'              => array( answer( 302, '', array( 'location' => 'https://elsewhere.example/image' ) ), 'upload_unavailable' ),
) as $tcg_case => $tcg_c ) {
	list( $got, $wire ) = upload( $coin, array( answer( 201, array(), array( 'location' => MEDIA . 'IMG-20' ) ), $tcg_c[0] ) );
	$tcg_leg[ $tcg_case ] = array( code_of( $got ), count( $wire ), counted() );
	$tcg_want[ $tcg_case ] = array( $tcg_c[1], 2, 2 );
}
check( '  getImage refused (fix round 1): 401 and 403 no_token, 429 and 2001 rate_limited, anything else - a picture error, the ID, 413, 415, 422, 404, a limit in words, a redirect not followed - upload_unavailable; never upload_failed; both requests counted', $tcg_leg, array_intersect_key( $tcg_want, $tcg_leg ) );
list( $got, $wire ) = upload( $coin, array( answer( 201, array(), array( 'location' => MEDIA . 'IMG-21' ) ), new WP_Error( 'http_request_failed', 'cURL error 28' ), new WP_Error( 'http_request_failed', 'cURL error 28' ), new WP_Error( 'http_request_failed', 'cURL error 28' ) ) );
check( '  getImage out of reach, three times: its own error, as before; every request counted', array( code_of( $got ), count( $wire ), counted() ), array( 'http_request_failed', 4, 4 ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nTHE REFUSALS, CODED AS BEFORE: ONLY THE PICTURE ITSELF REFUSED IS upload_failed\n" . str_repeat( '=', 124 ) . "\n";

/** A 400's (or another status's) one error, as given. */
function said_by( $code, array $error ) { return answer( $code, array( 'errors' => array( $error ) ) ); }

$tcg_reconnect = ' If this site\'s eBay connection is missing the permission to upload pictures, reconnect eBay on the Settings screen.';
$tcg_said      = array();
$tcg_want      = array();
foreach ( array(
	'400, 190203 (a format eBay does not take)'   => array( array( refused( 400, 190203, 'The image format is not supported.', 'The image format is not supported. Supported formats: JPG, GIF, PNG, BMP, TIFF, AVIF, HEIC, WEBP.', 'BUSINESS' ) ), 'upload_failed', 'The image format is not supported. Supported formats: JPG, GIF, PNG, BMP, TIFF, AVIF, HEIC, WEBP.', 1 ),
	'400, a message and no longMessage'           => array( array( refused( 400, 190202, 'The image is too small.' ) ), 'upload_failed', 'The image is too small.', 1 ),
	'400, two errors: the first\'s words'         => array( array( answer( 400, array( 'errors' => array( array( 'errorId' => 190204, 'message' => 'The image is animated.' ), array( 'errorId' => 190205, 'message' => 'Other.' ) ) ) ) ), 'upload_failed', 'The image is animated.', 1 ),
	'403, access (1100)'                           => array( array( refused( 403, 1100, 'Access denied', 'Insufficient permissions to fulfill the request.', 'REQUEST' ) ), 'no_token', 'Insufficient permissions to fulfill the request.' . $tcg_reconnect, 1 ),
	'401, a token eBay will not take (1001)'      => array( array( refused( 401, 1001, 'Invalid access token', 'Invalid access token. Check the value of the Authorization HTTP request header.' ) ), 'no_token', 'Invalid access token. Check the value of the Authorization HTTP request header.' . $tcg_reconnect, 1 ),
	'401, nothing said'                            => array( array( answer( 401, '' ) ), 'no_token', 'eBay\'s picture service answered HTTP 401.' . $tcg_reconnect, 1 ),
	'403 as a page, not JSON'                      => array( array( answer( 403, '<html>Forbidden</html>' ) ), 'no_token', 'eBay\'s picture service answered HTTP 403.' . $tcg_reconnect, 1 ),
	'400, Too many requests (2001)'                => array( array( refused( 400, 2001, 'Too many requests.', 'The request limit has been reached for the resource.' ) ), 'rate_limited', 'The request limit has been reached for the resource.', 1 ),
	'400, 2001 by its ID alone'                    => array( array( refused( 400, '2001', 'The request was refused.' ) ), 'rate_limited', 'The request was refused.', 1 ),
	'409, a limit in words: too many requests'     => array( array( refused( 409, 190999, 'Too many requests for this user.' ) ), 'rate_limited', 'Too many requests for this user.', 1 ),
	'403, a limit in words: the call limit'        => array( array( refused( 403, 190998, 'You have exceeded the call limit for images.' ) ), 'rate_limited', 'You have exceeded the call limit for images.', 1 ),
	'409, a limit in words: the rate limit'        => array( array( refused( 409, 190997, 'Rate limit reached.' ) ), 'rate_limited', 'Rate limit reached.', 1 ),
	'409, a limit in words: a quota'               => array( array( refused( 409, 190996, 'Daily image quota used.' ) ), 'rate_limited', 'Daily image quota used.', 1 ),
	'409, a limit in words: throttled'             => array( array( refused( 409, 190995, 'Request throttled.' ) ), 'rate_limited', 'Request throttled.', 1 ),
	'409, a limit in its longMessage only'         => array( array( refused( 409, 190994, 'Refused.', 'The request limit for this resource was reached.' ) ), 'rate_limited', 'The request limit for this resource was reached.', 1 ),
	'400, a limit in its second error (2001)'      => array( array( answer( 400, array( 'errors' => array( array( 'errorId' => 190203, 'message' => 'The image format is not supported.' ), array( 'errorId' => 2001, 'message' => 'Too many requests.' ) ) ) ) ), 'rate_limited', 'The image format is not supported.', 1 ),
	'400, a picture size limit: still the picture' => array( array( refused( 400, 190206, 'The image file size limit is exceeded.' ) ), 'upload_failed', 'The image file size limit is exceeded.', 1 ),
	'409 saying "size limit": not a call limit'    => array( array( refused( 409, 190206, 'The image file size limit is exceeded.' ) ), 'upload_unavailable', 'The image file size limit is exceeded.', 1 ),
	// Fix round 1: a limit in words never overrides 400, 413, 415 or 422.
	'400 saying "request limit": the picture'      => array( array( refused( 400, 190207, 'The image exceeds the maximum request size limit; request limit is 12 MB.' ) ), 'upload_failed', 'The image exceeds the maximum request size limit; request limit is 12 MB.', 1 ),
	'400 saying "quota": the picture'              => array( array( refused( 400, 190208, 'The image is over its size quota.' ) ), 'upload_failed', 'The image is over its size quota.', 1 ),
	'400 saying "too many requests": the picture'  => array( array( refused( 400, 190211, 'Too many requests for this picture\'s pixels.' ) ), 'upload_failed', 'Too many requests for this picture\'s pixels.', 1 ),
	'413 as a page: the picture'                   => array( array( answer( 413, '<html>Request Entity Too Large</html>' ) ), 'upload_failed', 'eBay\'s picture service answered HTTP 413', 1 ),
	'413 saying "request limit": the picture'      => array( array( refused( 413, 190209, 'Request limit of 12 MB exceeded.' ) ), 'upload_failed', 'Request limit of 12 MB exceeded.', 1 ),
	'415, nothing said: the picture'               => array( array( answer( 415, '' ) ), 'upload_failed', 'eBay\'s picture service answered HTTP 415', 1 ),
	'422 with errors: the picture'                 => array( array( refused( 422, 190210, 'The image could not be processed.' ) ), 'upload_failed', 'The image could not be processed.', 1 ),
	'422 saying "throttled": the picture'          => array( array( refused( 422, 190212, 'Throttled resampling failed.' ) ), 'upload_failed', 'Throttled resampling failed.', 1 ),
	// Fix round 1: a 400 is the picture's only by the Media API's own error.
	'400 from eBay\'s gateway (2004, API_GATEWAY)' => array( array( said_by( 400, array( 'errorId' => 2004, 'domain' => 'API_GATEWAY', 'category' => 'REQUEST', 'message' => 'Invalid request' ) ) ), 'upload_unavailable', 'Invalid request', 1 ),
	'400, 190203 but category APPLICATION'         => array( array( said_by( 400, array( 'errorId' => 190203, 'domain' => 'API_MEDIA', 'category' => 'APPLICATION', 'message' => 'Internal error.' ) ) ), 'upload_unavailable', 'Internal error.', 1 ),
	'400, domain API_MEDIA, an ID outside 190xxx'  => array( array( said_by( 400, array( 'errorId' => 1234, 'domain' => 'API_MEDIA', 'category' => 'REQUEST', 'message' => 'Bad picture.' ) ) ), 'upload_failed', 'Bad picture.', 1 ),
	'400, 190000, another domain'                  => array( array( said_by( 400, array( 'errorId' => 190000, 'domain' => 'API_OTHER', 'category' => 'BUSINESS', 'message' => 'Picture refused.' ) ) ), 'upload_failed', 'Picture refused.', 1 ),
	'400, 190999, another domain'                  => array( array( said_by( 400, array( 'errorId' => '190999', 'domain' => 'API_OTHER', 'category' => 'BUSINESS', 'message' => 'Picture refused.' ) ) ), 'upload_failed', 'Picture refused.', 1 ),
	'400, 189999, another domain'                  => array( array( said_by( 400, array( 'errorId' => 189999, 'domain' => 'API_OTHER', 'category' => 'BUSINESS', 'message' => 'Refused.' ) ) ), 'upload_unavailable', 'Refused.', 1 ),
	'400, 191000, another domain'                  => array( array( said_by( 400, array( 'errorId' => 191000, 'domain' => 'API_OTHER', 'category' => 'BUSINESS', 'message' => 'Refused.' ) ) ), 'upload_unavailable', 'Refused.', 1 ),
	'400, an error with neither'                   => array( array( said_by( 400, array( 'message' => 'Bad request.' ) ) ), 'upload_unavailable', 'Bad request.', 1 ),
	'400, eBay\'s fault beside the picture\'s'     => array( array( answer( 400, array( 'errors' => array( array( 'errorId' => 190001, 'domain' => 'API_MEDIA', 'category' => 'APPLICATION', 'message' => 'Internal error.' ), array( 'errorId' => 190203, 'domain' => 'API_MEDIA', 'category' => 'REQUEST', 'message' => 'The image format is not supported.' ) ) ) ) ), 'upload_failed', 'Internal error.', 1 ),
	'301, a redirect not followed'                 => array( array( answer( 301, '', array( 'location' => 'https://elsewhere.example/upload' ) ) ), 'upload_unavailable', 'eBay\'s picture service answered HTTP 301', 1 ),
	'400 that is not JSON'                         => array( array( answer( 400, '<html>Bad Request</html>' ) ), 'upload_unavailable', 'eBay\'s picture service answered HTTP 400', 1 ),
	'400, JSON without errors'                     => array( array( answer( 400, array( 'message' => 'Bad request' ) ) ), 'upload_unavailable', 'eBay\'s picture service answered HTTP 400', 1 ),
	'404 as a page (the old call\'s answer)'       => array( array( answer( 404, '<html>Not Found</html>' ) ), 'upload_unavailable', 'eBay\'s picture service answered HTTP 404', 1 ),
	'404 with eBay\'s errors'                      => array( array( refused( 404, 2002, 'Resource not found.' ) ), 'upload_unavailable', 'Resource not found.', 1 ),
	'409, a status eBay does not document'         => array( array( refused( 409, 190300, 'Conflict.' ) ), 'upload_unavailable', 'Conflict.', 1 ),
	'500 three times, eBay\'s words'               => array( array( refused( 500, 190001, 'There was a problem with an eBay internal system or process. Contact eBay developer support for assistance.', null, 'APPLICATION' ), answer( 500, '' ), refused( 500, 190001, 'There was a problem with an eBay internal system or process. Contact eBay developer support for assistance.', null, 'APPLICATION' ) ), 'upload_unavailable', 'There was a problem with an eBay internal system or process. Contact eBay developer support for assistance.', 3 ),
	'503 three times, nothing said'                => array( array( answer( 503, '' ), answer( 503, '' ), answer( 503, '<html>Unavailable</html>' ) ), 'upload_unavailable', 'eBay\'s picture service answered HTTP 503', 3 ),
	'no status at all'                             => array( array( array( 'response' => array(), 'headers' => array(), 'body' => '' ) ), 'upload_unavailable', 'eBay\'s picture service gave no answer that could be read', 1 ),
) as $tcg_case => $tcg_c ) {
	list( $got, $wire ) = upload( $coin, $tcg_c[0] );
	$tcg_said[ $tcg_case ] = array( code_of( $got ), said( $got ), count( $wire ), $API->picture_expires(), counted() );
	$tcg_want[ $tcg_case ] = array( $tcg_c[1], $tcg_c[2], $tcg_c[3], 0, $tcg_c[3] );
}
check( 'each refusal, in eBay\'s words: 413, 415, 422 and a 400 with the Media API\'s own error upload_failed; 401 and 403 no_token, with what to do; 429, 2001, or a limit in words at another status rate_limited; 5xx, any other 400, a body not JSON, a redirect or a status eBay does not give upload_unavailable; every request counted', $tcg_said, $tcg_want );
foreach ( $tcg_said as $tcg_case => $tcg_got ) {
	if ( $tcg_got !== $tcg_want[ $tcg_case ] ) {
		echo '        ' . $tcg_case . ': got ' . var_export( $tcg_got, true ) . "\n";
	}
}

$W['log'] = array();
list( $got, $wire ) = upload( $coin, array( answer( 429, refused( 429, 2001, 'Too many requests.' )['body'], array( 'Retry-After' => '30' ) ) ) );
check( '429 with Retry-After: rate_limited, sent once - not again at once - and counted once, eBay\'s wait kept, and said in the log', array( code_of( $got ), $got->get_error_data(), count( $wire ), counted(), $W['log'] ), array( 'rate_limited', array( 'retry_after' => 30 ), 1, 1, array( array( 'warning', 'eBay returned HTTP 429 (rate limited), Retry-After: 30s.' ) ) ) );
$tcg_resends = $API->resends();
list( $got, $wire ) = upload( $coin, array( answer( 500, '' ), created( media_url( 22 ) ) ) );
check( 'a 500, then a 201: sent again, counted as a request sent again (resends()) and as two of the day\'s calls, the picture\'s address', array( $got, count( $wire ), $API->resends() - $tcg_resends, counted() ), array( media_url( 22 ), 2, 1, 2 ) );
list( $got, $wire ) = upload( $coin, array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 60001 milliseconds' ), new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 60001 milliseconds' ), new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 60001 milliseconds' ) ) );
check( 'out of reach three times (WP_Error): its own error, as before - not upload_failed; each attempt counted, as eBay may have had it', array( code_of( $got ), said( $got ), count( $wire ), counted() ), array( 'http_request_failed', 'cURL error 28: Operation timed out after 60001 milliseconds', 3, 3 ) );
list( $got, $wire ) = upload( $coin, array( new WP_Error( 'http_request_failed', 'cURL error 6' ), created( media_url( 23 ) ) ) );
check( '  once, then a 201: the address', array( $got, count( $wire ) ), array( media_url( 23 ), 2 ) );
$got = upload( $coin, array( refused( 400, 190203, 'The image format is not supported.' ) ) )[0];
check( 'a refusal\'s data: eBay\'s answer and the HTTP status', $got->get_error_data(), array( 'errors' => array( array( 'errorId' => 190203, 'domain' => 'API_MEDIA', 'category' => 'REQUEST', 'message' => 'The image format is not supported.' ) ), 'status' => 400 ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nBEFORE ANY REQUEST\n" . str_repeat( '=', 124 ) . "\n";

upload( $coin, array( created( media_url( 24 ), '2027-03-01T00:00:00.000Z' ) ) );
list( $got, $wire ) = upload( $DIR . '/gone.jpg' );
check( 'no file: file_missing, nothing sent or counted; the last upload\'s expirationDate not kept', array( code_of( $got ), said( $got ), count( $wire ), counted(), $API->picture_expires() ), array( 'file_missing', 'Image file could not be read.', 0, 0, 0 ) );
TCGiant_Sync_OAuth::$token = '';
list( $got, $wire ) = upload( $coin );
TCGiant_Sync_OAuth::$token = 'world-token';
check( 'no token: no_token, nothing sent or counted', array( code_of( $got ), said( $got ), count( $wire ), counted() ), array( 'no_token', 'No valid eBay token.', 0, 0 ) );
$API->budget_spent = true;
list( $got, $wire ) = upload( $coin );
$API->budget_spent = false;
check( 'the day\'s calls spent: rate_limited, nothing sent or counted', array( code_of( $got ), said( $got ), count( $wire ), counted() ), array( 'rate_limited', 'Daily API call budget exhausted.', 0, 0 ) );
$api_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-tcgiant-sync-api.php' );
$up_src  = substr( $api_src, (int) strpos( $api_src, 'public function upload_picture(' ), (int) strpos( $api_src, 'private static function media_answer(' ) - (int) strpos( $api_src, 'public function upload_picture(' ) );
$tcg_block = strpos( $up_src, "\$blocked = \$this->blocked_write( 'createImageFromFile' );" );
check( 'a staging copy\'s refusal first, named for the new call (a copy is test-staging-detect.php\'s); no Trading endpoint, call name or site left in the upload', array( false !== $tcg_block && $tcg_block < (int) strpos( $up_src, 'file_exists(' ), substr_count( $up_src, 'api.dll' ), substr_count( $up_src, 'X-EBAY-API' ), substr_count( $up_src, 'UploadSiteHostedPicturesRequest' ) ), array( true, 0, 0, 0 ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nupload_refusal(): THE MEDIA API'S ANSWERS, AND A TRADING ANSWER AS BEFORE\n" . str_repeat( '=', 124 ) . "\n";

// A Trading answer (UploadSiteHostedPictures', as 3.32.1 fix round 2 coded
// it): what anything still holding one gets, unchanged.
$tcg_trading = array();
$tcg_want    = array();
foreach ( array(
	array( array( array( '518', 'RequestError', 'Calls to this call have exceeded the call limit.' ) ), 'rate_limited' ),
	array( array( array( '10007', 'SystemError', 'Internal error to the application.' ) ), 'rate_limited' ),
	array( array( array( '931', 'RequestError', 'Validation of the authentication token in API request failed.' ) ), 'no_token' ),
	array( array( array( '21917053', 'RequestError', 'IAF token supplied is expired.' ) ), 'no_token' ),
	array( array( array( '10000', 'SystemError', 'The picture service is temporarily unavailable.' ) ), 'upload_unavailable' ),
	array( array( array( '21919137', 'RequestError', 'The picture file is not a supported image.' ) ), 'upload_failed' ),
	array( array( array( '21919138', 'RequestError', 'The picture is too small.' ), array( '10000', 'SystemError', 'Also unavailable.' ) ), 'upload_failed' ),
	array( array( array( '10000', 'SystemError', 'Unavailable.' ), array( '518', 'RequestError', 'Calls to this call have exceeded the call limit.' ) ), 'rate_limited' ),
	array( array( array( '21919300', 'RequestError', 'You have exceeded the call limit for this call.' ) ), 'rate_limited' ),
	array( array( array( '21919301', 'RequestError', 'The rate limit for picture uploads was reached.' ) ), 'rate_limited' ),
	array( array( array( '21919302', 'RequestError', 'Daily limit exceeded.' ) ), 'rate_limited' ),
	array( array( array( '21919303', 'RequestError', 'Your quota exceeded for today.' ) ), 'rate_limited' ),
	array( array( array( '21919304', 'RequestError', 'The token you sent was revoked.' ) ), 'no_token' ),
	array( array( array( '17470', 'RequestError', 'Please login again now. Your security session has expired.' ) ), 'no_token' ),
	array( array( array( '932', 'RequestError', 'Your authorization has been hard expired.' ) ), 'no_token' ),
) as $tcg_case ) {
	$tcg_errors = array();
	foreach ( $tcg_case[0] as $e ) {
		$tcg_errors[] = array( 'ShortMessage' => $e[2], 'LongMessage' => $e[2], 'ErrorCode' => $e[0], 'SeverityCode' => 'Error', 'ErrorClassification' => $e[1] );
	}
	$tcg_refusal   = TCGiant_Sync_API::upload_refusal( array( 'Ack' => 'Failure', 'Errors' => 1 === count( $tcg_errors ) ? $tcg_errors[0] : $tcg_errors ) );
	$tcg_trading[] = array( $tcg_refusal->get_error_code(), $tcg_refusal->get_error_message() );
	$tcg_want[]    = array( $tcg_case[1], $tcg_case[0][0][2] );
}
check( 'a Trading answer (Ack Failure, no status): coded as 3.32.1 coded it, in the first error\'s words', $tcg_trading, $tcg_want );
$tcg_json = TCGiant_Sync_API::upload_refusal( array( 'errors' => array( array( 'errorId' => 190203, 'message' => 'The image format is not supported.' ) ) ) );
check( 'the Media API\'s errors without a status: read as the Media API\'s, not as a Trading answer - no status, so not the picture for certain: upload_unavailable', array( $tcg_json->get_error_code(), $tcg_json->get_error_message(), $tcg_json->get_error_data()['status'] ?? null ), array( 'upload_unavailable', 'The image format is not supported.', 0 ) );
$tcg_json = TCGiant_Sync_API::upload_refusal( array( 'errors' => array( array( 'errorId' => 190203, 'message' => 'The image format is not supported.' ) ) ), 400 );
check( '  with its 400: upload_failed', $tcg_json->get_error_code(), 'upload_failed' );
$tcg_json = TCGiant_Sync_API::upload_refusal( array(), 429 );
check( '  a 429 alone: rate_limited, its status said', array( $tcg_json->get_error_code(), $tcg_json->get_error_message() ), array( 'rate_limited', 'eBay\'s picture service answered HTTP 429' ) );
$tcg_json = TCGiant_Sync_API::upload_refusal( array( 'errors' => array( 'not an error', array( 'errorId' => '190203', 'longMessage' => array( 'value' => 'Format.' ) ) ) ), 400 );
check( '  an entry that is not an error passed over; an errorId as a string and words as eBay\'s converter may give them read', array( $tcg_json->get_error_code(), $tcg_json->get_error_message() ), array( 'upload_failed', 'Format.' ) );
$tcg_leg = array();
foreach ( array( array( array( 'errors' => array( array( 'errorId' => 190203, 'message' => 'Format.' ) ) ), 400 ), array( array(), 413 ), array( array( 'errors' => array( array( 'errorId' => 2001, 'message' => 'Too many.' ) ) ), 400 ), array( array(), 403 ) ) as $tcg_c ) {
	$tcg_leg[] = TCGiant_Sync_API::upload_refusal( $tcg_c[0], $tcg_c[1], false )->get_error_code();
}
check( '  getImage\'s leg ($picture false, fix round 1): a 400 with a picture error, a 413 upload_unavailable; 2001 rate_limited; 403 no_token', $tcg_leg, array( 'upload_unavailable', 'upload_unavailable', 'rate_limited', 'no_token' ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nTHE PUSH: THE CACHE, eBay's expirationDate, AND THE PICTURE NUMBER\n" . str_repeat( '=', 124 ) . "\n";

hosting( true );
$p = photographed( 701, array( 101, 102 ) );
$t0 = time();
list( $pics, $wire, $warned ) = built( $p );
$t1 = time();
check( 'hosting on: each photo uploaded, the listing sent eBay\'s addresses, no warning', array( $pics, count( $wire ), $warned ), array( array( media_url( 101 ), media_url( 102 ) ), 2, array() ) );
check( '  the cache written: the address, the file\'s time as its key, and now as its time - eBay removes an unused copy in 60 days, past the 20 kept', array( get_post_meta( 101, '_tcgiant_eps_url', true ), get_post_meta( 101, '_tcgiant_eps_key', true ), get_post_meta( 101, '_tcgiant_eps_time', true ) >= $t0 && get_post_meta( 101, '_tcgiant_eps_time', true ) <= $t1 ), array( media_url( 101 ), (string) filemtime( $W['files'][101] ), true ) );
check( '  Own Photos learnt each picture\'s number from its /images/g/<number>/s-l1600.jpg address', array( get_post_meta( 101, NUMBERED, false ), get_post_meta( 102, NUMBERED, false ), TCGiant_Sync_Own_Photos::number( media_url( 101 ) ) ), array( array( media_number( 101 ) ), array( media_number( 102 ) ), media_number( 101 ) ) );
list( $pics, $wire, $warned ) = built( $p );
check( '  built again: both from the cache, nothing sent', array( $pics, count( $wire ) ), array( array( media_url( 101 ), media_url( 102 ) ), 0 ) );

// eBay removing an unused copy within the 20 days: the cache dated back, so
// the copy goes stale a day before eBay removes it.
$p  = photographed( 702, array( 111 ) );
$t0 = time();
$tcg_expires = $t0 + 5 * 86400;
list( $pics, $wire ) = built( $p, array( created( media_url( 111 ), iso( $tcg_expires, 0 ) ) ) );
check( 'eBay removes it unused in 5 days: sent, and cached as from 21 days before eBay removes it - stale a day before', array( $pics, (int) get_post_meta( 111, '_tcgiant_eps_time', true ) ), array( array( media_url( 111 ) ), $tcg_expires - 86400 - TTL ) );
list( $pics, $wire ) = built( $p );
check( '  built again within those 4 days: from the cache, nothing sent', array( $pics, count( $wire ) ), array( array( media_url( 111 ) ), 0 ) );
// Fix round 1: one eBay removes in under a day, or already has, is kept an
// hour - not stale at once, uploaded again at every build. (Until fix round 1
// the 12-hour case was dated so: stale at once.)
$tcg_floor = array();
$tcg_want  = array();
$tcg_id    = 120;
foreach ( array( 'removed an hour ago' => -3600, 'in 30 minutes' => 1800, 'in 12 hours' => 12 * 3600, 'in 23 hours' => 23 * 3600 ) as $tcg_case => $tcg_ahead ) {
	$tcg_id += 10;
	$p       = photographed( 700 + $tcg_id, array( $tcg_id ) );
	$t0      = time();
	list( $pics, $wire ) = built( $p, array( created( media_url( $tcg_id ), iso( $t0, $tcg_ahead ) ) ) );
	$t1      = time();
	$tcg_at  = (int) get_post_meta( $tcg_id, '_tcgiant_eps_time', true );
	list( $pics2, $wire2 ) = built( $p );
	update_post_meta( $tcg_id, '_tcgiant_eps_time', $tcg_at - 3601 );
	list( $pics3, $wire3 ) = built( $p, array( created( media_url( $tcg_id + 1 ) ) ) );
	$tcg_floor[ $tcg_case ] = array( $pics, $tcg_at >= $t0 - TTL + 3600 && $tcg_at <= $t1 - TTL + 3600, $pics2, count( $wire2 ), $pics3, count( $wire3 ) );
	$tcg_want[ $tcg_case ]  = array( array( media_url( $tcg_id ) ), true, array( media_url( $tcg_id ) ), 0, array( media_url( $tcg_id + 1 ) ), 1 );
}
check( 'eBay removes it unused an hour ago, in 30 minutes, in 12 hours, in 23 hours (fix round 1): sent, kept an hour (cached as from 20 days less an hour ago), reused within it, uploaded again after it', $tcg_floor, $tcg_want );
$p  = photographed( 704, array( 131 ) );
$t0 = time();
built( $p, array( created( media_url( 131 ), iso( $t0, TTL + 86400 - 3600 ) ) ) );
check( 'eBay removes it an hour inside 21 days: dated back that hour, so still stale a day before', (int) get_post_meta( 131, '_tcgiant_eps_time', true ), $t0 - 3600 );
$p  = photographed( 705, array( 141 ) );
$t0 = time();
built( $p, array( created( media_url( 141 ), iso( $t0, TTL + 86400 + 3600 ) ) ) );
$t1 = time();
check( '  an hour past 21 days: now, as with none - the 20 days end more than a day before', get_post_meta( 141, '_tcgiant_eps_time', true ) >= $t0 && get_post_meta( 141, '_tcgiant_eps_time', true ) <= $t1, true );
$p  = photographed( 706, array( 151 ) );
$t0 = time();
built( $p, array( created( media_url( 151 ) ) ) );
$t1 = time();
check( '  none said: now', get_post_meta( 151, '_tcgiant_eps_time', true ) >= $t0 && get_post_meta( 151, '_tcgiant_eps_time', true ) <= $t1, true );

// The picture number, whatever form the address comes in.
$p = photographed( 707, array( 161 ) );
list( $pics, $wire, $warned ) = built( $p, array( created( z_form( 161 ) ) ) );
check( 'an address in the older EPS form (/z/<number>/$_1.JPG?set_id=...): its number learnt, no warning', array( $pics, get_post_meta( 161, NUMBERED, false ), $warned ), array( array( z_form( 161 ) ), array( media_number( 161 ) ), array() ) );
$p = photographed( 708, array( 171, 172, 173 ) );
$tcg_odd = array( 'https://i.ebayimg.com/images/x/171.jpg', 'https://i.ebayimg.com/images/g/short/s-l1600.jpg', media_url( 173 ) );
list( $pics, $wire, $warned ) = built( $p, array( created( $tcg_odd[0] ), created( $tcg_odd[1] ), created( $tcg_odd[2] ) ) );
check( 'two addresses no number can be read from, then one it can: sent all the same; one warning a push, naming the first', array( $pics, $warned ), array( $tcg_odd, array( unnumbered_warning( 171, $tcg_odd[0] ) ) ) );
check( '  no number kept for those two; the third\'s kept', array( get_post_meta( 171, NUMBERED, false ), get_post_meta( 172, NUMBERED, false ), get_post_meta( 173, NUMBERED, false ) ), array( array(), array(), array( media_number( 173 ) ) ) );
$p = photographed( 709, array( 181 ) );
list( , , $warned ) = built( $p, array( created( 'https://i.ebayimg.com/images/x/181.jpg' ) ) );
check( '  the next push says it again', $warned, array( unnumbered_warning( 181, 'https://i.ebayimg.com/images/x/181.jpg' ) ) );
$p = photographed( 710, array( 191 ) );
list( , , $warned ) = built( $p, array( created( 'https://cdn.example.com/images/g/' . media_number( 191 ) . '/s-l1600.jpg' ) ) );
check( '  an address not on eBay\'s photo servers: no number, said', $warned, array( unnumbered_warning( 191, 'https://cdn.example.com/images/g/' . media_number( 191 ) . '/s-l1600.jpg' ) ) );
// A push (do_push()) after that build: said again, in the push's words, and
// the listing sent the address.
$p    = photographed( 712, array( 211 ) );
$from = count( $W['log'] );
$API->calls         = array();
$GLOBALS['WIRE']    = array();
$GLOBALS['REPLIES'] = array( created( 'https://i.ebayimg.com/images/x/211.jpg' ) );
$tcg_pushed         = private_method( 'TCGiant_Sync_Exporter', 'do_push' )->invoke( exporter(), $p );
$warned             = array();
foreach ( array_slice( $W['log'], $from ) as $row ) {
	if ( 'warning' === $row[0] ) {
		$warned[] = $row[1];
	}
}
preg_match_all( '#<PictureURL>(.*?)</PictureURL>#', (string) ( $API->calls[0][1] ?? '' ), $m );
check( '  a push after it: said again, in the push\'s words; its listing call sent the address', array( $API->calls[0][0] ?? null, $m[1], $warned, is_wp_error( $tcg_pushed ) ), array( 'AddFixedPriceItem', array( 'https://i.ebayimg.com/images/x/211.jpg' ), array( str_replace( 'Verify:', 'Push:', unnumbered_warning( 211, 'https://i.ebayimg.com/images/x/211.jpg' ) ) ), false ) );

// An upload refused while a push decides its photos: the photos go from the
// website, with the push's one warning (test-picture-hosting.php's rules),
// the refusal's own words the reason - eBay's, not "invalid_xml".
$p = photographed( 711, array( 201, 202 ) );
list( $pics, $wire, $warned ) = built( $p, array( created( media_url( 201 ) ), refused( 400, 190203, 'The image format is not supported.' ) ) );
check( 'the second photo refused by eBay (190203): every photo from the website, one warning in eBay\'s words', array( $pics, count( $wire ), $warned ), array( array( 'https://shop.example/wp-content/uploads/2026/12/coin-201.jpg', 'https://shop.example/wp-content/uploads/2026/12/coin-202.jpg' ), 2, array( 'Verify: photo #202 of WC #711 could not be put on eBay (The image format is not supported), so this listing\'s photos are all sent from your website. eBay does not accept a mix.' ) ) );

hosting( false );
done();
