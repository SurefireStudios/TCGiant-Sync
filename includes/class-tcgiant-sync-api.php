<?php
/**
 * eBay API Wrapper
 *
 * Provides methods to interact with eBay Inventory and Fulfillment APIs.
 *
 * @package TCGiant_Sync
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * TCGiant_Sync_API class
 */
class TCGiant_Sync_API {

	/**
	 * Instance of this class.
	 *
	 * @var self|null
	 */
	private static $_instance = null;

	/**
	 * eBay REST Base URLs.
	 */
	const BASE_URL_PRODUCTION = 'https://api.ebay.com/';

	/**
	 * Default daily Trading API call limit.
	 *
	 * eBay approved our Application Growth Check on 2026-07-21, raising
	 * the Trading API limit from 5K to 50K calls/day for our production
	 * AppID. The fleet shares it.
	 *
	 * Past 80% of it - the soft ceiling - calls are refused here before they
	 * are sent, so that what is left goes to the calls that stop a sale
	 * happening twice. Until 3.28.0 nothing was kept back: the ceiling
	 * refused every call alike, a website sale's EndItem included, and a coin
	 * sold on the website stayed for sale on eBay until the next day. Now
	 * these go past it:
	 *
	 * - CompleteSale, which tells eBay a real buyer's order has shipped
	 *   (since 3.52.0 only when eBay's Fulfillment API will not take the
	 *   tracking - ship_with_tracking(), whose requests are not Trading calls
	 *   and so are neither counted nor held here);
	 * - the reads and writes of a stock push that prevents an oversell - a
	 *   website sale, a manual push, anything going to 0 - made inside
	 *   with_stock_priority().
	 *
	 * A hand edit or a CSV import raising stock still waits for the next day.
	 * eBay's own limit (518, HTTP 429) is never bypassed.
	 */
	const DAILY_CALL_LIMIT = 50000;
	const DAILY_CALL_SOFT_CEILING = 0.80;

	/**
	 * The calls a stock push may make past the soft ceiling, inside
	 * with_stock_priority(). GeteBayOfficialTime is the outage question a
	 * sale check or a push asks before it gives up - one call per five
	 * minutes, shared (3.28.0 release fix round 1).
	 */
	const STOCK_PRIORITY_CALLS = array( 'GetItem', 'ReviseInventoryStatus', 'EndItem', 'GeteBayOfficialTime' );

	/**
	 * The reads that bring eBay's sales into WooCommerce: the order import's
	 * GetOrders and the delta's GetSellerEvents (3.31.1 fix round 1). Past
	 * this site's own daily allowance they still go, up to
	 * sales_reads_margin() calls more, while the fleet is under its ceiling;
	 * every other call waits for 00:00 UTC. The stock push covers a website
	 * sale on eBay; these cover an eBay sale here, which would otherwise stay
	 * in stock on the website until the day turns.
	 */
	const SALES_READS = array( 'GetOrders', 'GetSellerEvents' );

	/**
	 * How far past its own allowance a site's sales reads may go: a tenth
	 * of the allowance, and never less than SALES_READS_MARGIN_MIN.
	 */
	const SALES_READS_MARGIN_SHARE = 0.1;

	/** The least margin: a day of 15-minute order imports and hourly deltas, twice over. */
	const SALES_READS_MARGIN_MIN = 200;

	/** The UTC day the log last said only the sales reads go (3.31.1 fix round 1). */
	const ALLOWANCE_NOTED_OPTION = 'tcgiant_sync_allowance_noted';

	/**
	 * Whether the call budget_refuses() just let through is a sales read past
	 * this site's own allowance, for the day's one log line.
	 *
	 * @var bool
	 */
	private $past_own_allowance = false;

	/**
	 * Depth of with_stock_priority() calls under way.
	 *
	 * @var int
	 */
	private $stock_priority = 0;

	/**
	 * The X-EBAY-API-SITEID the Trading calls made inside with_site() go
	 * with, '' outside one (3.28.9): eBay Motors' 100 for a listing a push
	 * makes, verifies, revises or relists there. The shop's marketplace
	 * setting is never changed.
	 *
	 * @var string
	 */
	private $site_id_override = '';

	/**
	 * eBay's own Timestamp on the latest Trading answer this request read,
	 * as a Unix time; 0 before any. Stamps a record of eBay's sales, so
	 * order sync can tell whether a read has seen a sale yet by eBay's clock
	 * alone (3.28.0 release fix round 2). Never the server's clock.
	 *
	 * @var int
	 */
	private $ebay_time = 0;

	/**
	 * How large a GetSellerEvents answer may be, as a share of the memory limit.
	 *
	 * The call has no pagination: it returns every listing changed in the
	 * period asked for, in full, in one response. A shop on WordPress.com with
	 * a 512 MB limit ran out of memory reading one, every time, so its newest
	 * listings never arrived.
	 *
	 * Reading a response costs a multiple of its size, measured at 2 to 4 times
	 * for most listings, nearer 7 for ones with many item specifics and little
	 * description, and up to 9.5 for ones with many variations. A twentieth of
	 * the limit keeps even that worst case under half of it, leaving the rest
	 * for WordPress, WooCommerce and the import that follows. At 512 MB that is about 25 MB, which is more than eBay's own
	 * ceiling of 3000 ordinary listings, so most shops never meet it.
	 */
	const EVENTS_BYTES_DIVISOR = 20;

	/**
	 * Bounds on that figure. The upper one also applies when PHP has no memory
	 * limit at all, because the host's container still does.
	 */
	const EVENTS_BYTES_MIN = 4194304;
	const EVENTS_BYTES_MAX = 33554432;

	/**
	 * Size of the last Trading API response body, in bytes.
	 *
	 * @var int
	 */
	private $last_body_bytes = 0;

	/**
	 * How many times, in this request to the site, a request went to eBay
	 * again after an attempt eBay may have had (3.32.1 fix round 2): see
	 * resends().
	 *
	 * @var int
	 */
	protected $resends = 0;

	/**
	 * Set while a description is rendered to be counted for, or sent by, the
	 * description-only re-send (3.34.0, cached_only()): a counter, as
	 * with_stock_priority() keeps one, so a nested call cannot end the
	 * outer one's.
	 *
	 * @var int
	 */
	private $cache_only = 0;

	/**
	 * Look-ups cached_only() answered with nothing, because nothing was kept.
	 *
	 * @var int
	 */
	private $cache_misses = 0;

	/**
	 * Supported Marketplaces.
	 */
	const MARKETPLACES = array(
		'EBAY_US' => array( 'label' => 'United States',  'site_id' => '0',   'country' => 'US', 'currency' => 'USD', 'site' => 'US' ),
		'EBAY_GB' => array( 'label' => 'United Kingdom', 'site_id' => '3',   'country' => 'GB', 'currency' => 'GBP', 'site' => 'UK' ),
		'EBAY_CA' => array( 'label' => 'Canada',         'site_id' => '2',   'country' => 'CA', 'currency' => 'CAD', 'site' => 'Canada' ),
		'EBAY_AU' => array( 'label' => 'Australia',      'site_id' => '15',  'country' => 'AU', 'currency' => 'AUD', 'site' => 'Australia' ),
		'EBAY_DE' => array( 'label' => 'Germany',        'site_id' => '77',  'country' => 'DE', 'currency' => 'EUR', 'site' => 'Germany' ),
		'EBAY_FR' => array( 'label' => 'France',         'site_id' => '71',  'country' => 'FR', 'currency' => 'EUR', 'site' => 'France' ),
		'EBAY_IT' => array( 'label' => 'Italy',          'site_id' => '101', 'country' => 'IT', 'currency' => 'EUR', 'site' => 'Italy' ),
		'EBAY_ES' => array( 'label' => 'Spain',          'site_id' => '186', 'country' => 'ES', 'currency' => 'EUR', 'site' => 'Spain' ),
	);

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
	 * Largest GetSellerEvents response this site should try to read, in bytes.
	 *
	 * @return int
	 */
	public static function get_events_byte_limit() {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		if ( $limit <= 0 ) {
			return self::EVENTS_BYTES_MAX;
		}

		return (int) max( self::EVENTS_BYTES_MIN, min( self::EVENTS_BYTES_MAX, (int) floor( $limit / self::EVENTS_BYTES_DIVISOR ) ) );
	}

	/**
	 * Size of the last Trading API response body, in bytes.
	 *
	 * @return int
	 */
	public function get_last_body_bytes() {
		return $this->last_body_bytes;
	}

	/**
	 * How many times, in this request to the site, request_with_retry() has
	 * sent a request to eBay again, the same body, after an attempt whose
	 * outcome it could not know - a timeout, a connection error, an HTTP
	 * 5xx (3.32.1 fix round 2). eBay may have acted on the earlier attempt,
	 * whatever it answers the later one: a relist read before and after its
	 * call knows whether its request was one of them
	 * (TCGiant_Sync_Exporter::relist_ended_listing()). A call sent again
	 * after eBay refused an expired token is not counted: eBay plainly did
	 * nothing with the first.
	 *
	 * @return int
	 */
	public function resends() {
		return $this->resends;
	}

	/**
	 * Get configured marketplace settings.
	 */
	public function get_marketplace_config() {
		$settings = TCGiant_Sync_OAuth::instance()->get_settings();
		$marketplace_id = ! empty( $settings['marketplace'] ) ? $settings['marketplace'] : 'EBAY_US';
		
		if ( ! isset( self::MARKETPLACES[ $marketplace_id ] ) ) {
			$marketplace_id = 'EBAY_US';
		}
		
		return array(
			'marketplace_id' => $marketplace_id,
			'site_id'        => self::MARKETPLACES[ $marketplace_id ]['site_id'],
			'country'        => self::MARKETPLACES[ $marketplace_id ]['country'],
			'currency'       => self::MARKETPLACES[ $marketplace_id ]['currency'],
			'site'           => self::MARKETPLACES[ $marketplace_id ]['site'],
		);
	}

	/**
	 * Send request to eBay API.
	 *
	 * @param string  $endpoint   API Endpoint.
	 * @param string  $method     HTTP Method.
	 * @param array   $body       Request body.
	 * @param array   $params     Query parameters.
	 * @param boolean $log_errors Whether to log errors automatically.
	 */
	public function request( $endpoint, $method = 'GET', $body = array(), $params = array(), $log_errors = true ) {
		// Anything but a read changes something on eBay - the Inventory API's
		// quantity update is a PUT that eBay applies to the live listing at
		// once - so a staging copy stops here. Before the token, so a refused
		// write never sets off a token refresh either.
		$method = strtoupper( (string) $method );
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			$path    = explode( '?', (string) $endpoint, 2 );
			$blocked = $this->blocked_write( $method . ' ' . $path[0] );
			if ( $blocked ) {
				return $blocked;
			}
		}

		$token = TCGiant_Sync_OAuth::instance()->get_access_token();

		if ( ! $token ) {
			TCGiant_Sync_Logger::error( 'eBay API Error: No valid access token found.' );
			return new WP_Error( 'no_token', __( 'No valid eBay token.', 'tcgiant-sync' ) );
		}

		$url = self::BASE_URL_PRODUCTION . $endpoint;
		if ( ! empty( $params ) ) {
			$url = add_query_arg( $params, $url );
		}

		$args = array(
			'method'  => $method,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
			'timeout' => 30,
		);

		if ( 'GET' !== $method && ! empty( $body ) ) {
			$args['body'] = json_encode( $body );
		}

		$response = $this->request_with_retry( $url, $args );

		if ( is_wp_error( $response ) ) {
			if ( 'rate_limited' !== $response->get_error_code() ) {
				TCGiant_Sync_Logger::error( 'eBay API Request Failed: ' . $response->get_error_message() );
			}
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code > 299 ) {
			if ( $log_errors ) {
				TCGiant_Sync_Logger::error( sprintf( 'eBay API Error (%d): %s', $code, wp_remote_retrieve_body( $response ) ) );
			}
			return new WP_Error( 'api_error', sprintf( 'eBay API Error %d', $code ), $body );
		}

		return $body;
	}

	/**
	 * Send XML request to eBay Trading API.
	 *
	 * @param string $call_name   Name of the Trading API call.
	 * @param string $xml_body    The inner XML body.
	 * @param bool   $allow_retry Whether to allow a single retry on token expiration.
	 * @param int    $max_body_bytes Refuse a response larger than this, before reading it. 0 for no limit.
	 * @return array|WP_Error Parsed API response or error.
	 */
	public function trading_api_request( $call_name, $xml_body, $allow_retry = true, $max_body_bytes = 0 ) {
		// A staging copy may read from eBay but not change anything there.
		//
		// Every call that is not plainly a read is treated as a write, rather
		// than writes being listed: a list has to be remembered whenever a new
		// call is added, and the one that is forgotten - as CompleteSale once
		// was, which marks a real buyer's order shipped - goes out from every
		// copy. First in the method, ahead of the budget check and the call
		// counter, so a refused call is not counted against the day's budget.
		if ( ! self::is_read_call( $call_name ) ) {
			$blocked = $this->blocked_write( $call_name );
			if ( $blocked ) {
				return $blocked;
			}
		}

		// Pre-flight: check if we're approaching the daily call limit. What
		// stops an oversell goes past it - see DAILY_CALL_LIMIT - and the
		// reads that bring eBay's sales in go past this site's own allowance,
		// within a margin (SALES_READS).
		if ( ! $this->bypasses_soft_ceiling( $call_name ) && $this->budget_refuses( $call_name ) ) {
			// The figure that stopped it: every shop's, when the relay's is
			// in use, or this site's own.
			$relay = $this->get_relay_budget();
			$own   = $this->site_daily_allowance();

			// This site has used its own daily allowance - the relay said so
			// at the last refresh (fix round 1), or this site's own count has
			// reached it since (3.31.1): say that, not that every shop
			// together has.
			if ( $own > 0 && ( $this->get_daily_call_count() >= $own || ( false !== $relay && ! empty( $relay['site_capped'] ) ) ) ) {
				TCGiant_Sync_Logger::log( sprintf(
					'eBay daily API budget reached: this site has used its own daily allowance of %d eBay calls (%d calls today). Blocking %s until 00:00 UTC.',
					$own,
					$this->get_daily_call_count(),
					$call_name
				), 'warning' );
				return new WP_Error( 'rate_limited', 'Daily API call budget exhausted. Will resume tomorrow.', array( 'daily_budget' => true ) );
			}

			TCGiant_Sync_Logger::log( sprintf(
				'eBay daily API budget reached (%d/%d calls used today %s, %d%% ceiling). Blocking %s to preserve remaining quota.',
				false !== $relay ? $this->fleet_calls_now( $relay ) : $this->get_daily_call_count(),
				false !== $relay ? (int) $relay['daily_limit'] : self::DAILY_CALL_LIMIT,
				false !== $relay ? 'by every shop together' : 'by this site',
				(int) ( self::DAILY_CALL_SOFT_CEILING * 100 ),
				$call_name
			), 'warning' );
			return new WP_Error( 'rate_limited', 'Daily API call budget exhausted. Will resume tomorrow.', array( 'daily_budget' => true ) );
		}

		// A sales read past this site's own allowance: said once a UTC day.
		if ( $this->past_own_allowance ) {
			$this->past_own_allowance = false;
			$this->note_sales_reads_only();
		}

		$token = TCGiant_Sync_OAuth::instance()->get_access_token();

		if ( ! $token ) {
			TCGiant_Sync_Logger::error( 'eBay API Error: No valid access token found for Trading API.' );
			return new WP_Error( 'no_token', __( 'No valid eBay token.', 'tcgiant-sync' ) );
		}

		$url = 'https://api.ebay.com/ws/api.dll';

		$xml_envelope = '<?xml version="1.0" encoding="utf-8"?>
<' . $call_name . 'Request xmlns="urn:ebay:apis:eBLBaseComponents">
' . $xml_body . '
</' . $call_name . 'Request>';

		$args = array(
			'method'  => 'POST',
			'headers' => array(
				'X-EBAY-API-SITEID'              => $this->request_site_id(),
				'X-EBAY-API-COMPATIBILITY-LEVEL' => '1323',
				'X-EBAY-API-CALL-NAME'           => $call_name,
				'X-EBAY-API-IAF-TOKEN'           => $token,
				'Content-Type'                   => 'text/xml',
			),
			'body'    => $xml_envelope,
			// A push waits on GetStore, inside its build, for a category it can
			// go without; every other call as before.
			'timeout' => 'GetStore' === $call_name ? 15 : 45,
		);

		// Stop keeping the answer once it passes the ceiling, rather than hold
		// all of something that is about to be refused. One byte over is enough
		// to know.
		if ( $max_body_bytes > 0 ) {
			$args['limit_response_size'] = $max_body_bytes + 1;
		}

		$this->last_body_bytes = 0;

		// Counted by request_with_retry(), once for each time it is sent
		// (3.31.0).
		$response = $this->request_with_retry( $url, $args );

		// request_with_retry() surfaces HTTP 429 as a rate_limited error so the
		// importer's existing backoff handling picks it up.
		if ( is_wp_error( $response ) && 'rate_limited' === $response->get_error_code() ) {
			return $response;
		}

		if ( is_wp_error( $response ) ) {
			TCGiant_Sync_Logger::error( 'eBay Trading API Request Failed: ' . $response->get_error_message() );
			return $response;
		}

		// The answer is read through four forms - the raw text, an XML tree, a
		// JSON string and finally the array - and every one of them used to be
		// kept until this function returned, along with a second copy of the
		// raw text inside the response. For a large answer that alone was
		// enough to exhaust a 512 MB limit. Each form is now let go as soon as
		// the next exists, which roughly halves the peak and returns most of
		// the memory before the import that follows begins. None of it changes
		// the array handed back.
		$body = wp_remote_retrieve_body( $response );
		unset( $response );

		$this->last_body_bytes = strlen( $body );

		if ( $max_body_bytes > 0 && $this->last_body_bytes > $max_body_bytes ) {
			unset( $body );
			return new WP_Error(
				'response_too_large',
				sprintf( 'eBay\'s answer to %s was larger than %d MB.', $call_name, (int) round( $max_body_bytes / 1048576 ) ),
				array( 'limit' => $max_body_bytes )
			);
		}

		$xml = simplexml_load_string( $body, 'SimpleXMLElement', LIBXML_NOCDATA );
		unset( $body );
		if ( ! $xml ) {
			TCGiant_Sync_Logger::error( 'eBay Trading API Error: Invalid XML Response.' );
			return new WP_Error( 'invalid_xml', 'Invalid XML from eBay Trading API.' );
		}

		// Unescaped, because escaping every non-Latin character as \uXXXX made
		// the same listing cost a German or Russian shop more to read than an
		// English one. It decodes to exactly the same array either way.
		$json = wp_json_encode( $xml, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		unset( $xml );
		$array = json_decode( $json, true );
		unset( $json );

		if ( is_array( $array ) && isset( $array['Timestamp'] ) && is_string( $array['Timestamp'] ) ) {
			$stamp = strtotime( $array['Timestamp'] );
			if ( false !== $stamp && $stamp > $this->ebay_time ) {
				$this->ebay_time = (int) $stamp;
			}
		}

		if ( isset( $array['Ack'] ) && 'Failure' === $array['Ack'] ) {
			// Normalize: eBay may return a single error object or an indexed array of errors.
			if ( isset( $array['Errors'][0] ) ) {
				$first_error = $array['Errors'][0];
				$error_parts = array();
				foreach ( $array['Errors'] as $err ) {
					// Prefer LongMessage (detailed) over ShortMessage (generic).
					$msg = $err['LongMessage'] ?? $err['ShortMessage'] ?? '';
					if ( ! empty( $msg ) ) {
						$error_parts[] = $msg;
					}
				}
				$error_msg  = ! empty( $error_parts ) ? implode( ' | ', $error_parts ) : 'Unknown Trading API Error';
				$error_code = isset( $first_error['ErrorCode'] ) ? (string) $first_error['ErrorCode'] : '';
			} else {
				$error_msg  = $array['Errors']['LongMessage'] ?? $array['Errors']['ShortMessage'] ?? 'Unknown Trading API Error';
				$error_code = isset( $array['Errors']['ErrorCode'] ) ? (string) $array['Errors']['ErrorCode'] : '';
			}

			// Check for token expiration / invalid token errors:
			// 21916013 / 21917053 = "IAF token expired" or "Token expiration time exceeded"
			$token_error_codes = array( '21916013', '21917053', '21916017', '21917054' );
			$error_str = is_string( $error_msg ) ? strtolower( $error_msg ) : '';
			$is_token_expired = in_array( $error_code, $token_error_codes, true )
				|| false !== strpos( $error_str, 'token expiration' )
				|| false !== strpos( $error_str, 'token expired' )
				|| false !== strpos( $error_str, 'iaf token' );

			if ( $is_token_expired ) {
				if ( $allow_retry ) {
					TCGiant_Sync_Logger::log( sprintf( 'eBay token expired during %s (%s). Refreshing token and retrying...', $call_name, $error_msg ), 'info' );
					$new_token = TCGiant_Sync_OAuth::instance()->refresh_access_token();
					if ( $new_token ) {
						return $this->trading_api_request( $call_name, $xml_body, false, $max_body_bytes );
					}
				}

				// eBay will not take the token, and no fresh one could be had.
				// That says nothing about what was asked for, so it is reported
				// as no token - which the delta waits out - rather than as an
				// error about the listing, which it moved past.
				TCGiant_Sync_Logger::error( sprintf( 'eBay Trading API Error (%s): %s - the eBay token could not be refreshed.', $call_name, is_string( $error_msg ) ? $error_msg : 'token rejected' ) );
				return new WP_Error( 'no_token', is_string( $error_msg ) ? $error_msg : __( 'No valid eBay token.', 'tcgiant-sync' ), $array );
			}

			// eBay rate limit error codes:
			// 518   = "Calls to this call have exceeded the call limit."
			// 10007 = "Internal error to the application." (daily limit)
			$rate_limit_codes = array( '518', '10007' );
			$is_rate_limited = false;

			if ( in_array( $error_code, $rate_limit_codes, true ) ) {
				$is_rate_limited = true;
			} elseif ( isset( $array['Errors'][0] ) ) {
				// Multiple errors returned as indexed array.
				foreach ( $array['Errors'] as $err ) {
					if ( isset( $err['ErrorCode'] ) && in_array( (string) $err['ErrorCode'], $rate_limit_codes, true ) ) {
						$is_rate_limited = true;
						$error_msg = $err['ShortMessage'] ?? $error_msg;
						break;
					}
				}
			}

			// Also detect rate limiting from HTTP 429 or specific rate limit error messages.
			// Note: Do not match plain "exceeded" as it causes false positives on token/item errors.
			if ( ! $is_rate_limited ) {
				if ( false !== strpos( $error_str, 'call limit' ) || false !== strpos( $error_str, 'rate limit' ) || false !== strpos( $error_str, 'limit exceeded' ) || false !== strpos( $error_str, 'quota exceeded' ) ) {
					$is_rate_limited = true;
				}
			}

			if ( $is_rate_limited ) {
				$daily_count = $this->get_daily_call_count();
				TCGiant_Sync_Logger::log( sprintf(
					'eBay API rate limit reached during %s (%d calls today). Will retry later.',
					$call_name, $daily_count
				), 'warning' );
				return new WP_Error( 'rate_limited', is_string( $error_msg ) ? $error_msg : 'API call limit exceeded', $array );
			}

			TCGiant_Sync_Logger::error( sprintf( 'eBay Trading API Error (%s): %s', $call_name, is_string( $error_msg ) ? $error_msg : wp_json_encode( $error_msg ) ) );
			return new WP_Error( 'api_error', is_string( $error_msg ) ? $error_msg : 'API Error', $array );
		}

		return $array;
	}

	/**
	 * The X-EBAY-API-SITEID a Trading call made now goes with: the one
	 * with_site() set, else the shop's marketplace's (3.28.9).
	 *
	 * @return string
	 */
	public function request_site_id() {
		if ( '' !== $this->site_id_override ) {
			return $this->site_id_override;
		}

		return (string) $this->get_marketplace_config()['site_id'];
	}

	/**
	 * Make the Trading calls inside $fn on another eBay site (3.28.9).
	 *
	 * eBay's guide to eBay Motors listings: "To list any item in US eBay
	 * Motors categories, the Site ID must be set to '100', instead of '0'";
	 * and AddFixedPriceItem's reference: Item.Site "must be consistent with
	 * the numeric site ID that you specify in ... the X-EBAY-API-SITEID
	 * header". A push decides it per listing (TCGiant_Sync_Motors); the shop's
	 * marketplace setting, and every call outside $fn, are left as they are.
	 * What was set before is put back however $fn ends, an exception
	 * included, so a call made after it never goes to the wrong site.
	 *
	 * The staging guard, the day's budget and the call counter are the same
	 * for these calls as for any (trading_api_request()).
	 *
	 * @param string   $site_id X-EBAY-API-SITEID, e.g. '100'.
	 * @param callable $fn      The calls.
	 * @return mixed What $fn returns.
	 */
	public function with_site( $site_id, callable $fn ) {
		$before                 = $this->site_id_override;
		$this->site_id_override = (string) $site_id;
		try {
			return $fn();
		} finally {
			$this->site_id_override = $before;
		}
	}

	/**
	 * Whether a Trading API call only reads.
	 *
	 * eBay names every call that only reads Get... or Verify... (VerifyAddItem
	 * checks a listing and quotes its fees without creating it). Anything else
	 * may change the seller's account.
	 *
	 * @param string $name Trading API call name.
	 * @return bool
	 */
	public static function is_read_call( $name ) {
		return 1 === preg_match( '/^(Get|Verify)[A-Za-z]+$/', (string) $name );
	}

	/**
	 * eBay's own Timestamp on the latest Trading answer this request read,
	 * as a Unix time; 0 before any (3.28.0 release fix round 2).
	 *
	 * @return int
	 */
	public function ebay_time() {
		return $this->ebay_time;
	}

	/**
	 * Run a stock push's calls with the soft ceiling lifted for them.
	 *
	 * For the pushes that stop an oversell: a website sale, a manual push,
	 * and anything going to 0. Only the calls in STOCK_PRIORITY_CALLS go
	 * past it; any other call made inside is gated as usual, and eBay's own
	 * limit still applies to all of them. The staging guard comes before
	 * any of this.
	 *
	 * A counter, not a flag, so a nested call cannot end the outer one's
	 * priority; and parameters are not added to trading_api_request() or
	 * get_item(), which harnesses and other plugins override.
	 *
	 * @param callable $fn What to run.
	 * @return mixed What it returns.
	 */
	public function with_stock_priority( callable $fn ) {
		$this->stock_priority++;

		try {
			return $fn();
		} finally {
			$this->stock_priority--;
		}
	}

	/**
	 * Run something that must ask eBay nothing (3.34.0): the re-send's count
	 * and its render before each send. The one look-up a description reaches,
	 * eBay's item specifics for a category (get_category_aspects_in_tree(),
	 * which names the specifics as eBay spells them), is answered from what
	 * this site keeps, a week from the last push or product screen that
	 * asked, and otherwise with an error, as an eBay outage answers a push:
	 * the specifics keep the names the product gives them.
	 *
	 * @param callable $fn     What to run.
	 * @param int      $missed Set to how many look-ups found nothing kept.
	 * @return mixed What it returns.
	 */
	public function cached_only( callable $fn, &$missed = 0 ) {
		$this->cache_only++;
		$before = $this->cache_misses;

		try {
			return $fn();
		} finally {
			$this->cache_only--;
			$missed = $this->cache_misses - $before;
		}
	}

	/**
	 * Whether a call goes past the 80% soft ceiling.
	 *
	 * @param string $call_name Trading API call.
	 * @return bool
	 */
	private function bypasses_soft_ceiling( $call_name ) {
		return 'CompleteSale' === $call_name
			|| ( $this->stock_priority > 0 && in_array( $call_name, self::STOCK_PRIORITY_CALLS, true ) );
	}

	/**
	 * eBay's error codes in a Trading API refusal.
	 *
	 * trading_api_request() hands back eBay's decoded answer as the error's
	 * data; Errors holds one error, or a list of them.
	 *
	 * @param mixed $error WP_Error from a Trading call.
	 * @return string[] ErrorCode of each, in eBay's order.
	 */
	public static function error_codes( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return array();
		}

		$data   = $error->get_error_data();
		$errors = is_array( $data ) && isset( $data['Errors'] ) && is_array( $data['Errors'] ) ? $data['Errors'] : array();

		if ( isset( $errors['ErrorCode'] ) || isset( $errors['ShortMessage'] ) || isset( $errors['LongMessage'] ) ) {
			$errors = array( $errors );
		}

		$codes = array();
		foreach ( $errors as $one ) {
			if ( is_array( $one ) && isset( $one['ErrorCode'] ) ) {
				$code = self::scalar_value( $one['ErrorCode'] );
				if ( '' !== $code ) {
					$codes[] = $code;
				}
			}
		}

		return $codes;
	}

	/**
	 * Whether a failed call is worth trying again later, as opposed to an
	 * answer from eBay about the listing.
	 *
	 * Out of calls, no token, a timeout, an answer that could not be read,
	 * or anything that never reached eBay at all. A copy's refusal
	 * (staging_blocked) is final: it will be refused again, and is never
	 * tried again.
	 *
	 * @param mixed $error WP_Error.
	 * @return bool
	 */
	public static function is_transient_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}

		$code = (string) $error->get_error_code();

		if ( 'staging_blocked' === $code ) {
			return false;
		}

		if ( in_array( $code, array( 'rate_limited', 'no_token', 'invalid_xml', 'http_request_failed', 'response_too_large' ), true ) ) {
			return true;
		}

		$codes = self::error_codes( $error );

		// No answer from eBay at all: the request did not get through.
		if ( ! $codes ) {
			$data = $error->get_error_data();
			return ! ( is_array( $data ) && isset( $data['Errors'] ) );
		}

		return (bool) array_intersect( $codes, array( '518', '10007' ) );
	}

	/**
	 * The refusal for a change this site may not send to eBay, or null.
	 *
	 * @param string $what What was asked for, for the log.
	 * @return WP_Error|null
	 */
	private function blocked_write( $what ) {
		$blocked = TCGiant_Sync_Environment::write_block();
		if ( $blocked ) {
			TCGiant_Sync_Environment::note_blocked( $what, $blocked );
		}
		return $blocked;
	}

	/**
	 * Whether an HTTP request on its way to eBay would change something there.
	 *
	 * A Trading API call is always a POST, reads included, so it is judged by
	 * the call it names; judging it by its method would stop every read.
	 *
	 * @param array $args wp_remote_request() arguments.
	 * @return bool
	 */
	private static function is_write_request( $args ) {
		if ( isset( $args['headers']['X-EBAY-API-CALL-NAME'] ) ) {
			return ! self::is_read_call( $args['headers']['X-EBAY-API-CALL-NAME'] );
		}

		$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		return 'GET' !== $method && 'HEAD' !== $method;
	}

	/**
	 * The day's eBay call count - Trading calls, and since 3.49.2 fix round 1
	 * the Media API's picture requests, as the Trading upload they replaced
	 * was: one wp_options row per UTC day, named this and the date, never
	 * autoloaded (3.28.0).
	 *
	 * It was a transient, _transient_tcgiant_api_calls_<date>. A transient is
	 * fair game for any clean-up - WP Rocket's, LiteSpeed's, WP-Optimize's,
	 * `wp transient delete --all` - and once its row was deleted on a host
	 * with a persistent object cache, add_option() found the value it had
	 * cached and refused to add the row again: the count read 0 until UTC
	 * midnight.
	 */
	const CALL_COUNT_PREFIX = 'tcgiant_sync_api_calls_';

	/**
	 * 3.27's name for the count, for carrying the update's day over and
	 * clearing what it left.
	 */
	const CALL_COUNT_OLD_PREFIX = '_transient_tcgiant_api_calls_';

	/**
	 * The UTC day the counts were last tidied - see tidy_call_counts().
	 */
	const CALL_COUNT_TIDIED_OPTION = 'tcgiant_sync_call_count_tidied';

	/**
	 * Days' counts kept before the day of the call that tidies. A week: the
	 * rows are tiny, and a server clock running up to a week ahead, even for
	 * one call, then cannot take today's count with the old ones.
	 */
	const CALL_COUNT_KEEP_DAYS = 7;

	/**
	 * Get the number of the day's counted eBay calls: Trading calls, and the
	 * Media API's picture requests (3.49.2 fix round 1).
	 *
	 * Read from the row increment_daily_call_count() writes, in the table
	 * itself. It was read with get_transient(), which on a site with a
	 * persistent object cache - Redis, Memcached, LiteSpeed's, WordPress.com -
	 * reads the cache and never the table, and the increment empties that
	 * cache key: those sites counted 0 all day, reported 0 to the relay, and
	 * their own 80% ceiling never came into play. The day is the UTC day, as
	 * the increment's.
	 *
	 * Only Trading API calls are counted: they are what the 50,000 a day the
	 * fleet shares, and the relay's allowance for each site, are measured in
	 * (DAILY_CALL_LIMIT). The Media API's picture upload and getImage are too
	 * (3.49.2 fix round 1), as the Trading upload they replaced was: their
	 * limits are the app's, shared by every shop. Any other REST call - the
	 * Inventory, Account, Fulfillment and Taxonomy APIs - is not, and nor is
	 * the token refresh, which this site sends to the relay rather than to
	 * eBay.
	 *
	 * @param string $date The UTC day, Y-m-d; today when not given. The token
	 *                     refresh names the day it reports, so the count it
	 *                     sends and the day it sends it for are one day, even
	 *                     at midnight (3.31.0).
	 * @return int Number of calls made that day.
	 */
	public function get_daily_call_count( $date = '' ) {
		global $wpdb;

		if ( ! is_string( $date ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $date ) ) {
			$date = gmdate( 'Y-m-d' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
			self::CALL_COUNT_PREFIX . $date
		) );
	}

	/**
	 * Increment the day's eBay call counter (Trading calls, and the Media
	 * API's picture requests since 3.49.2 fix round 1).
	 *
	 * One statement, which the database makes atomic whoever else is counting:
	 * a new row at 1 for the first call of the day, or 1 more. It never asks
	 * the object cache, so neither a value cached elsewhere nor a row deleted
	 * under it can stop it counting. The first call of the day used to try an
	 * UPDATE and then add_option(), and two workers there at once each wrote
	 * 1, losing a call.
	 *
	 * Called by request_with_retry() just before each counted request goes
	 * out - each Trading request, and each Media API picture request - so
	 * the day is the UTC day the request was sent on (3.31.0).
	 */
	private function increment_daily_call_count() {
		global $wpdb;

		$date = gmdate( 'Y-m-d' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, '1', 'no' )
			 ON DUPLICATE KEY UPDATE option_value = option_value + 1",
			self::CALL_COUNT_PREFIX . $date
		) );

		if ( get_option( self::CALL_COUNT_TIDIED_OPTION, '' ) !== $date ) {
			$this->tidy_call_counts( $date );
		}
	}

	/**
	 * Once a day, at its first call: carry over the count 3.27 kept for the
	 * day the plugin was updated, and delete counts no longer read - those
	 * older than CALL_COUNT_KEEP_DAYS, and every one 3.27 kept. On a host with
	 * a persistent object cache WordPress never deletes an expired transient's
	 * rows, so 3.27's counts piled up there, two rows a day.
	 *
	 * @param string $date Today, UTC, Y-m-d.
	 * @return void
	 */
	private function tidy_call_counts( $date ) {
		global $wpdb;

		// First, so the requests after this one have nothing to do.
		update_option( self::CALL_COUNT_TIDIED_OPTION, $date, true );

		// Taken out of 3.27's row in one statement, only while the row still
		// holds at least what was read: so two requests tidying at once
		// cannot both add it, nor one add a row 3.27 started again. A 3.27
		// job still counting into the row meanwhile no longer stops the
		// carry: it used to make the DELETE match nothing, and the whole
		// count was lost with the row below. Only its own calls since the
		// read are left in the row (fix round 2).
		$old = self::CALL_COUNT_OLD_PREFIX . $date;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$kept = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $old ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $kept > 0 && $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value - %d WHERE option_name = %s AND option_value + 0 >= %d", $kept, $old, $kept ) ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = option_value + %d WHERE option_name = %s",
				(int) $kept,
				self::CALL_COUNT_PREFIX . $date
			) );
		}

		$oldest = gmdate( 'Y-m-d', (int) strtotime( $date . ' 00:00:00 UTC' ) - self::CALL_COUNT_KEEP_DAYS * DAY_IN_SECONDS );

		// The LIKE patterns escaped as wpdb::esc_like() escapes them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options}
			 WHERE ( option_name LIKE %s AND option_name < %s )
			    OR option_name LIKE %s
			    OR option_name LIKE %s",
			addcslashes( self::CALL_COUNT_PREFIX, '_%\\' ) . '%',
			self::CALL_COUNT_PREFIX . $oldest,
			addcslashes( self::CALL_COUNT_OLD_PREFIX, '_%\\' ) . '%',
			addcslashes( '_transient_timeout_tcgiant_api_calls_', '_%\\' ) . '%'
		) );
	}

	/**
	 * Perform an HTTP request with retries for transient failures.
	 *
	 * A single DNS blip, connection reset or 5xx used to fail the whole job,
	 * because the caller returned immediately on is_wp_error(). eBay's 429
	 * responses were not recognised at all.
	 *
	 * Every Trading API request is counted against the day here, once each
	 * time it is sent, just before it goes (3.31.0). Until then it was
	 * counted once by its caller after the last attempt: a call retried after
	 * a 5xx reached eBay up to three times and was counted once, a request
	 * killed while it waited for eBay was not counted at all, and a call sent
	 * at 23:59:59 and answered after midnight was put on the new day. Each
	 * site's count is what the relay holds it to (1,000 calls a day free,
	 * 10,000 paid), so a count that is low lets one shop spend the others'.
	 * The Media API's picture upload and getImage are counted the same way
	 * (3.49.2 fix round 1, $counted): one each time it is sent, as the
	 * Trading upload it replaced was, so the site's allowance caps uploads
	 * and the relay sees them.
	 *
	 * @param string    $url     Request URL.
	 * @param array     $args    wp_remote_request() arguments.
	 * @param bool|null $counted Whether each attempt counts against the day;
	 *                           null: when it names a Trading call.
	 * @return array|WP_Error Response array, or WP_Error after the final attempt.
	 */
	private function request_with_retry( $url, $args, $counted = null ) {
		// The last door to eBay. Every method that changes something already
		// asks before it gets here, and logs why; this only makes sure a method
		// added later that forgets to cannot send from a staging copy.
		if ( self::is_write_request( $args ) ) {
			$blocked = TCGiant_Sync_Environment::write_block();
			if ( $blocked ) {
				return $blocked;
			}
		}

		// A Trading call names itself in this header, reads and writes alike;
		// a REST call never does. The Media API's picture calls say so.
		$counted = null === $counted ? isset( $args['headers']['X-EBAY-API-CALL-NAME'] ) : (bool) $counted;

		$max_attempts = 3;
		$response     = null;

		for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
			if ( $counted ) {
				$this->increment_daily_call_count();
			}
			if ( $attempt > 1 ) {
				++$this->resends;
			}

			$response = wp_remote_request( $url, $args );

			if ( ! is_wp_error( $response ) ) {
				$code = (int) wp_remote_retrieve_response_code( $response );

				// Explicit throttling — honour Retry-After when eBay sends it.
				if ( 429 === $code ) {
					$retry_after = (int) wp_remote_retrieve_header( $response, 'retry-after' );
					TCGiant_Sync_Logger::warning( sprintf(
						'eBay returned HTTP 429 (rate limited)%s.',
						$retry_after ? sprintf( ', Retry-After: %ds', $retry_after ) : ''
					) );
					return new WP_Error(
						'rate_limited',
						'eBay returned HTTP 429 (too many requests).',
						array( 'retry_after' => $retry_after )
					);
				}

				// Retry server-side failures; anything else is the caller's to handle.
				if ( $code < 500 || $attempt === $max_attempts ) {
					return $response;
				}

				TCGiant_Sync_Logger::log( sprintf(
					'eBay returned HTTP %d — attempt %d of %d, retrying.',
					$code, $attempt, $max_attempts
				), 'warning' );
			} elseif ( $attempt === $max_attempts ) {
				return $response;
			} else {
				TCGiant_Sync_Logger::log( sprintf(
					'eBay request failed (%s) — attempt %d of %d, retrying.',
					$response->get_error_message(), $attempt, $max_attempts
				), 'warning' );
			}

			// Exponential backoff with jitter, capped so we never stall a
			// worker for long: ~1s, ~2s.
			usleep( ( ( 2 ** ( $attempt - 1 ) ) * 1000000 ) + wp_rand( 0, 250000 ) );
		}

		return $response;
	}

	/**
	 * Check if the daily API call budget is exhausted.
	 *
	 * Checks this site's own daily allowance first, then the relay-provided
	 * global budget (all client sites combined). Falls back to local-only
	 * tracking when relay data is unavailable.
	 *
	 * @return bool True if the daily budget is exhausted.
	 */
	public function is_daily_budget_exhausted() {
		// 0. This site's own daily allowance (3.31.1): its own calls today
		// have reached the figure the relay gave it at the last token
		// refresh. Until 3.31.1 only the relay held a site to it, at its
		// next refresh, up to two hours on - a site at 990 of 1,000 could
		// spend thousands more before then.
		$own = $this->site_daily_allowance();
		if ( $own > 0 && $this->get_daily_call_count() >= $own ) {
			return true;
		}

		// 1. Check global budget from relay (preferred — covers all client sites).
		$relay = $this->get_relay_budget();
		if ( false !== $relay ) {
			$global_ceiling   = (int) ( $relay['daily_limit'] * self::DAILY_CALL_SOFT_CEILING );
			$global_used      = $this->fleet_calls_now( $relay );
			return $global_used >= $global_ceiling;
		}

		// 2. Fallback: local-only tracking (no relay data available).
		$count   = $this->get_daily_call_count();
		$ceiling = (int) ( self::DAILY_CALL_LIMIT * self::DAILY_CALL_SOFT_CEILING );
		return $count >= $ceiling;
	}

	/**
	 * Get remaining daily API call budget.
	 *
	 * Uses relay-provided global data when available, otherwise local estimate.
	 *
	 * @return int Estimated remaining calls before soft ceiling.
	 */
	public function get_remaining_daily_budget() {
		// 1. Relay-informed global budget.
		$relay = $this->get_relay_budget();
		if ( false !== $relay ) {
			$ceiling = (int) ( $relay['daily_limit'] * self::DAILY_CALL_SOFT_CEILING );
			$used    = $this->fleet_calls_now( $relay );
			return max( 0, $ceiling - $used );
		}

		// 2. Fallback: local-only.
		$count   = $this->get_daily_call_count();
		$ceiling = (int) ( self::DAILY_CALL_LIMIT * self::DAILY_CALL_SOFT_CEILING );
		return max( 0, $ceiling - $count );
	}

	/**
	 * The calls left today, for the log and the screens (3.31.1 fix round 1):
	 * get_remaining_daily_budget(), or this site's own room under its
	 * allowance where that is less. The importer's reserves still read
	 * get_remaining_daily_budget(), which is fleet-sized.
	 *
	 * @return int
	 */
	public function get_remaining_today() {
		return $this->today_budget()[0];
	}

	/**
	 * The limit get_remaining_today() is counted against, for the same log
	 * lines (3.32.1): this site's own daily allowance where its room under
	 * that is what is left, else the fleet's soft ceiling - DAILY_CALL_SOFT_
	 * CEILING of the relay's daily limit, or of DAILY_CALL_LIMIT with none
	 * known (fix round 1), which is what get_remaining_daily_budget() counts
	 * down to: so the limit less the calls left is the calls used. Until
	 * 3.32.1 the log always gave the fleet's 50,000, so a site with an
	 * allowance of 10,000 read "9997/50000", and a site with none, 5 calls
	 * in, "39995/50000".
	 *
	 * @return int
	 */
	public function get_today_limit() {
		return $this->today_budget()[1];
	}

	/**
	 * The calls left today and the limit they are counted against: see
	 * get_remaining_today() and get_today_limit().
	 *
	 * @return int[] [ left, limit ]
	 */
	private function today_budget() {
		$left  = $this->get_remaining_daily_budget();
		$relay = $this->get_relay_budget();
		$limit = (int) ( ( false !== $relay ? (int) $relay['daily_limit'] : self::DAILY_CALL_LIMIT ) * self::DAILY_CALL_SOFT_CEILING );
		$own   = $this->site_daily_allowance();
		if ( $own > 0 ) {
			$room = max( 0, $own - $this->get_daily_call_count() );
			if ( $room < $left ) {
				$left  = $room;
				$limit = $own;
			}
		}
		return array( $left, $limit );
	}

	/**
	 * Whether the budget refuses a Trading call (3.31.1 fix round 1): as
	 * is_daily_budget_exhausted() says, except for the sales reads
	 * (SALES_READS).
	 *
	 * Those still go once this site's own calls today have reached its own
	 * allowance, up to sales_reads_margin() calls past it - every call
	 * counting, so nothing else can spend the margin and nothing past it
	 * goes - and only while the fleet is under its ceiling. A relay answer
	 * that says this site is capped reports the fleet as spent to stop older
	 * plugins, so the fleet's figure is then the last true one it gave today
	 * (fleet_calls, kept by the token refresh), with this site's own calls
	 * since; none known, and the sales reads wait as well.
	 *
	 * The worst case for a site in a day: its allowance and the margin -
	 * 1,200 calls free, 11,000 paid - besides what stops an oversell, which
	 * the soft ceiling never held back.
	 *
	 * @param string $call_name Trading API call.
	 * @return bool
	 */
	private function budget_refuses( $call_name ) {
		$own = in_array( $call_name, self::SALES_READS, true ) ? $this->site_daily_allowance() : 0;
		if ( $own <= 0 ) {
			return $this->is_daily_budget_exhausted();
		}

		$count = $this->get_daily_call_count();
		if ( $count < $own ) {
			return $this->is_daily_budget_exhausted();
		}
		if ( $count >= $own + self::sales_reads_margin( $own ) ) {
			return true;
		}

		$ceiling = (int) ( self::DAILY_CALL_LIMIT * self::DAILY_CALL_SOFT_CEILING );
		$relay   = $this->get_relay_budget();
		if ( false === $relay ) {
			// After UTC midnight, on the allowance the last refresh gave:
			// no fleet figure yet today, so the site's own 40,000, as for
			// every call with none.
			$refused = $count >= $ceiling;
		} elseif ( empty( $relay['site_capped'] ) ) {
			$refused = $this->fleet_calls_now( $relay ) >= (int) ( $relay['daily_limit'] * self::DAILY_CALL_SOFT_CEILING );
		} elseif ( isset( $relay['fleet_calls'], $relay['fleet_local'] ) ) {
			$refused = (int) $relay['fleet_calls'] + max( 0, $count - (int) $relay['fleet_local'] ) >= (int) ( $relay['daily_limit'] * self::DAILY_CALL_SOFT_CEILING );
		} else {
			$refused = true;
		}

		$this->past_own_allowance = ! $refused;
		return $refused;
	}

	/**
	 * How many calls past its own allowance a site's sales reads may make in
	 * a day: SALES_READS_MARGIN_SHARE of it, at least SALES_READS_MARGIN_MIN.
	 *
	 * @param int $own The allowance.
	 * @return int
	 */
	public static function sales_reads_margin( $own ) {
		return max( self::SALES_READS_MARGIN_MIN, (int) floor( (int) $own * self::SALES_READS_MARGIN_SHARE ) );
	}

	/**
	 * Say, once a UTC day, that this site is past its own allowance and only
	 * the sales reads go (3.31.1 fix round 1).
	 *
	 * @return void
	 */
	private function note_sales_reads_only() {
		$day = gmdate( 'Y-m-d' );
		if ( get_option( self::ALLOWANCE_NOTED_OPTION, '' ) === $day ) {
			return;
		}
		update_option( self::ALLOWANCE_NOTED_OPTION, $day, true );

		$own = $this->site_daily_allowance();
		TCGiant_Sync_Logger::log( sprintf(
			'eBay daily API budget: this site has used its own daily allowance of %1$d eBay calls (%2$d calls today). Until 00:00 UTC only the reads that bring eBay\'s orders and sales into WooCommerce go (GetOrders, GetSellerEvents), up to %3$d calls past the allowance; syncs, scans, look-ups and relists wait. A website sale\'s stock update still goes to eBay.',
			$own,
			$this->get_daily_call_count(),
			self::sales_reads_margin( $own )
		), 'warning' );
	}

	/**
	 * Every shop's calls today as far as this site can tell: the relay's
	 * figure from the last token refresh, plus this site's own calls since.
	 *
	 * The relay's figure can be two hours old, and a busy site spent
	 * thousands of calls in that time with nothing counting them against the
	 * ceiling. The refresh keeps this site's own count at the moment it was
	 * sent (local_calls). A figure kept by 3.27, without it, is used as it was.
	 *
	 * @param array $relay get_relay_budget()'s answer.
	 * @return int
	 */
	private function fleet_calls_now( array $relay ) {
		$used = (int) $relay['global_calls'];

		if ( isset( $relay['local_calls'] ) ) {
			$used += max( 0, $this->get_daily_call_count() - (int) $relay['local_calls'] );
		}

		return $used;
	}

	/**
	 * Get the relay-provided global API budget data.
	 *
	 * Returns the cached budget array from the last token refresh, or false
	 * if no relay data is available or the data is older than 2 hours.
	 *
	 * @return array|false Budget array with keys: remaining, global_calls, daily_limit, updated_at.
	 */
	public function get_relay_budget() {
		$date_key = gmdate( 'Y-m-d' );
		$budget   = get_transient( 'tcgiant_relay_budget_' . $date_key );

		if ( ! is_array( $budget ) || empty( $budget['updated_at'] ) ) {
			return false;
		}

		// Treat relay data as stale after 2 hours to avoid acting on outdated info.
		if ( ( time() - (int) $budget['updated_at'] ) > 2 * HOUR_IN_SECONDS ) {
			return false;
		}

		return $budget;
	}

	/**
	 * This site's own daily allowance of eBay calls, as the relay gave it at
	 * the last token refresh (site_daily_cap, kept as site_cap since 3.31.0),
	 * or 0 when none is known: a relay that does not send it, no refresh in
	 * the last two hours, or none ever.
	 *
	 * The relay's answer is kept under the UTC day the refresh reported.
	 * Unlike the fleet's figures, the allowance is not the day's but the
	 * site's own, so the answer of a refresh made just before midnight still
	 * gives it after midnight, against the new day's count, until the next
	 * refresh (3.31.1). Two hours, as for the fleet's figures: by then the
	 * token has been refreshed, and the relay has answered again.
	 *
	 * @return int
	 */
	public function site_daily_allowance() {
		$now = time();
		foreach ( array( gmdate( 'Y-m-d', $now ), gmdate( 'Y-m-d', $now - DAY_IN_SECONDS ) ) as $date_key ) {
			$budget = get_transient( 'tcgiant_relay_budget_' . $date_key );
			if ( is_array( $budget ) && ! empty( $budget['updated_at'] ) && ( $now - (int) $budget['updated_at'] ) <= 2 * HOUR_IN_SECONDS ) {
				return max( 0, (int) ( $budget['site_cap'] ?? 0 ) );
			}
		}

		return 0;
	}

	/**
	 * Get all active listings via Trading API.
	 *
	 * @param int    $page_number     Page number (1-indexed).
	 * @param int    $entries_per_page Limit per page.
	 * @param string $mod_time_from   Optional ISO 8601 timestamp. When provided, uses
	 *                                ModTimeFrom/ModTimeTo to only return items modified
	 *                                since this time (delta sync mode). When omitted,
	 *                                uses EndTimeFrom/EndTimeTo for a full scan.
	 * @param string $end_time_from   Optional ISO 8601 timestamp: for a full scan, the
	 *                                listings ending from then on, rather than from now.
	 *                                The importer passes the moment its scan began.
	 */
	public function get_active_listings( $page_number = 1, $entries_per_page = 200, $mod_time_from = '', $end_time_from = '' ) {
		// Use GetSellerList instead of GetMyeBaySelling because only GetSellerList
		// returns Storefront (StoreCategoryID) data needed for store category filtering.

		// GetSellerList requires either EndTime or ModTime range — they are mutually exclusive.
		if ( ! empty( $mod_time_from ) ) {
			// Delta sync mode: only items modified since the given timestamp.
			$xml = '
<ModTimeFrom>' . $mod_time_from . '</ModTimeFrom>
<ModTimeTo>' . gmdate( 'Y-m-d\TH:i:s.000\Z' ) . '</ModTimeTo>';
		} else {
			// Full scan mode: all active listings.
			// eBay limits EndTimeFrom to EndTimeTo range to a maximum of 120 days.
			// Active GTC listings renew every 30 days, so +120 days captures all active items.
			//
			// From when the scan began, when the importer says so: the same
			// window on every page, so a listing that ends between two reads
			// stays in the answer, ended, rather than dropping out and moving
			// every listing after it up a place - see scan_end_from().
			$from_ts  = '' !== (string) $end_time_from ? strtotime( (string) $end_time_from ) : false;
			$from_ts  = false === $from_ts ? time() : $from_ts;
			$end_from = gmdate( 'Y-m-d\TH:i:s.000\Z', $from_ts );
			$end_to   = gmdate( 'Y-m-d\TH:i:s.000\Z', $from_ts + 120 * DAY_IN_SECONDS );
			$xml = '
<EndTimeFrom>' . $end_from . '</EndTimeFrom>
<EndTimeTo>' . $end_to . '</EndTimeTo>';
		}

		$xml .= '
<DetailLevel>ReturnAll</DetailLevel>
<Pagination>
	<EntriesPerPage>' . (int) $entries_per_page . '</EntriesPerPage>
	<PageNumber>' . (int) $page_number . '</PageNumber>
</Pagination>
<IncludeItemSpecifics>true</IncludeItemSpecifics>
<IncludeVariationSpecifics>true</IncludeVariationSpecifics>
<HideVariations>false</HideVariations>';

		return $this->trading_api_request( 'GetSellerList', $xml );
	}

	/**
	 * A page of the seller's listings ending in a period, each with its
	 * categories and little else (3.30.1): GetSellerList at GranularityLevel
	 * Coarse, 200 a page.
	 *
	 * eBay's list of changes, GetSellerEvents, sends no listing's categories
	 * at any DetailLevel, and its OutputSelector can only leave fields out.
	 * GetSellerList sends PrimaryCategory and Storefront (StoreCategoryID,
	 * StoreCategory2ID) at Coarse, its smallest level, with ItemID and Site,
	 * by eBay's call reference, and takes an end time range of under 120
	 * days. One page answers for up to 200 listings, where GetItem answers
	 * for one. The delta asks for the listings that end when the changed
	 * ones it has no category for end - see the importer's
	 * plan_category_sweep().
	 *
	 * @param int $end_from    Unix time: the earliest end time.
	 * @param int $end_to      Unix time: the latest, under 120 days on.
	 * @param int $page_number Page, from 1.
	 * @return array|WP_Error Parsed response or error.
	 */
	public function get_listing_categories( $end_from, $end_to, $page_number = 1 ) {
		$xml = '<ErrorLanguage>en_US</ErrorLanguage>
<EndTimeFrom>' . gmdate( 'Y-m-d\TH:i:s.000\Z', (int) $end_from ) . '</EndTimeFrom>
<EndTimeTo>' . gmdate( 'Y-m-d\TH:i:s.000\Z', (int) $end_to ) . '</EndTimeTo>
<GranularityLevel>Coarse</GranularityLevel>
<Pagination>
	<EntriesPerPage>200</EntriesPerPage>
	<PageNumber>' . max( 1, (int) $page_number ) . '</PageNumber>
</Pagination>';

		return $this->trading_api_request( 'GetSellerList', $xml );
	}

	/**
	 * The listings changed in a period, via GetSellerEvents (Trading API).
	 *
	 * In brief: each listing's ItemID, Title, ListingType, ListingDetails
	 * (StartTime, EndTime), SellingStatus (CurrentPrice, QuantitySold,
	 * ListingStatus), Quantity only when it is more than 1, and Variations.
	 * No Description, ItemSpecifics, PictureDetails, SKU or category, so the
	 * delta reads a listing it imports with GetItem. IncludeItemSpecifics is
	 * not one of this call's inputs, and is not sent (3.28.6).
	 *
	 * @param string $mod_time_from ISO 8601 UTC timestamp (start of window).
	 * @param string $mod_time_to   ISO 8601 UTC timestamp (end of window). Max 48hr span.
	 * @param int    $max_body_bytes Refuse an answer larger than this rather than read it. 0 for no limit.
	 * @return array|WP_Error Parsed response or error.
	 */
	public function get_seller_events( $mod_time_from, $mod_time_to, $max_body_bytes = 0 ) {
		// In English, as the listing calls already ask. The importer knows
		// eBay's "too many results" refusal by its wording, and eBay answers in
		// the language of the seller's own site - so for a shop on eBay.de or
		// eBay.fr the refusal went unrecognised and the window never narrowed.
		$xml = '<ErrorLanguage>en_US</ErrorLanguage>
<ModTimeFrom>' . $mod_time_from . '</ModTimeFrom>
<ModTimeTo>' . $mod_time_to . '</ModTimeTo>
<DetailLevel>ReturnAll</DetailLevel>
<IncludeVariationSpecifics>true</IncludeVariationSpecifics>
<HideVariations>false</HideVariations>';

		return $this->trading_api_request( 'GetSellerEvents', $xml, true, $max_body_bytes );
	}

	/**
	 * Get full item details via Trading API.
	 *
	 * @param string $item_id The Item ID.
	 */
	/**
	 * eBay's clock: the cheapest call there is, for finding out whether eBay
	 * answers at all.
	 *
	 * @return array|WP_Error
	 */
	public function get_official_time() {
		return $this->trading_api_request( 'GeteBayOfficialTime', '' );
	}

	/**
	 * The seller's Out-of-Stock control, as eBay's Account API gives it
	 * (3.51.0): "true" when getOptedInPrograms lists OUT_OF_STOCK_CONTROL
	 * among the seller's programs, "false" when it answers with a list of
	 * programs without it - none at all included - and "" when its answer
	 * holds no such list, cannot be read, or carries eBay's errors or
	 * warnings beside a list without it. Until 3.51.0 this was the Trading
	 * call GetUserPreferences (3.28.6), which eBay retires with the rest of
	 * the Trading API on 2027-06-30.
	 *
	 * eBay's docs: "If a seller's account is opted in to the out-of-stock
	 * control program, active fixed-price listings will be kept 'alive' (but
	 * not surfaced in search results) even when the quantity for the listing
	 * has been depleted to 0", and "An empty array is returned if the seller
	 * is not opted in to any of the seller programs." So "false", the only
	 * answer that lets a renewal take the light path, comes from nothing but
	 * a readable answer whose programs is a list of programs, with none of
	 * eBay's errors or warnings beside it.
	 *
	 * Sent by request(), as the policy reads are, with the shop's token (its
	 * scope sell.account or sell.account.readonly, which they already need):
	 * a GET, so a staging copy makes it too; not a Trading call, so not
	 * counted against the day's calls and not held at their ceiling
	 * (request() never asks request_with_retry() to count, and on its own
	 * that counts only a request naming a Trading call).
	 *
	 * Refused for the token's scope - HTTP 403, or, with a 400 or a 401,
	 * eBay's words saying the token lacks the scope or the permission - it
	 * asks GetUserPreferences once instead, as 3.28.6 did, until the Trading
	 * API is gone: that call is counted and held at the ceiling as every
	 * Trading call is, and the log says so once a UTC day. Any other failure
	 * - an HTTP error, a 404 or a 500 included, whatever its words, eBay out
	 * of reach, no token - comes back as its WP_Error, its message naming
	 * the call.
	 *
	 * $confirm_off: eBay said on when it was last asked, or before the asks
	 * since that failed or said neither on nor off
	 * (TCGiant_Sync_Importer::OOS_PREF_OPTION). Then an off from
	 * getOptedInPrograms is not taken on its word while the Trading call it
	 * replaces still answers: GetUserPreferences is asked too, the
	 * same way (counted, held at the ceiling), and its answer is the one
	 * given back - on, off, did not say, or its failure, so a failed
	 * confirmation is never off. When it says on, the log says the two calls
	 * disagree, once a UTC day: that is what the move off the Trading API
	 * needs to know. Not asked for an off that came from GetUserPreferences
	 * itself.
	 *
	 * @param bool $confirm_off Whether eBay said on when it was last asked, or before the asks since that failed or said neither on nor off.
	 * @return string|WP_Error
	 */
	public function get_out_of_stock_preference( $confirm_off = false ) {
		$answer = $this->request( self::OPTED_IN_PROGRAMS_ENDPOINT, 'GET', array(), array(), false );
		if ( ! is_wp_error( $answer ) ) {
			$pref = self::opted_in_oos( $answer );
			if ( 'false' !== $pref || ! $confirm_off ) {
				return $pref;
			}

			$old = $this->asked_with_get_user_preferences();
			if ( 'true' === $old ) {
				self::say_once_a_day( self::OOS_DISAGREEMENT_NOTED_OPTION, 'eBay\'s Account API says your Out-of-Stock control is off (getOptedInPrograms does not list OUT_OF_STOCK_CONTROL), but GetUserPreferences, the Trading call it replaces, says it is on, as eBay said before: on is kept. Said once a day.' );
			}
			return $old;
		}
		if ( ! self::lacks_scope( $answer ) ) {
			return self::named_error( 'getOptedInPrograms', $answer );
		}

		self::say_once_a_day( self::OOS_FALLBACK_NOTED_OPTION, sprintf(
			'eBay\'s Account API would not say whether your Out-of-Stock control is on (getOptedInPrograms: %s), so it is asked with GetUserPreferences, the Trading call it replaces, instead. Said once a day.',
			self::rest_words( $answer )
		) );

		return $this->asked_with_get_user_preferences();
	}

	/**
	 * The seller's Out-of-Stock control as GetUserPreferences, the Trading
	 * call getOptedInPrograms replaces, gives it (3.28.6): its
	 * OutOfStockControlPreference lower-cased, "" when it leaves it out, or
	 * its failure, named. A Trading call: counted, and held at the day's
	 * ceiling.
	 *
	 * @return string|WP_Error
	 */
	private function asked_with_get_user_preferences() {
		$old = $this->trading_api_request( 'GetUserPreferences', '<ShowOutOfStockControlPreference>true</ShowOutOfStockControlPreference>' );
		if ( is_wp_error( $old ) ) {
			return self::named_error( 'GetUserPreferences', $old );
		}

		return strtolower( self::scalar_value( $old['OutOfStockControlPreference'] ?? '' ) );
	}

	/**
	 * eBay's Account API path for the seller programs an account is opted in
	 * to (getOptedInPrograms, 3.51.0): no parameters and no body.
	 */
	const OPTED_IN_PROGRAMS_ENDPOINT = 'sell/account/v1/program/get_opted_in_programs';

	/**
	 * The UTC day the log last said getOptedInPrograms was refused and
	 * GetUserPreferences asked instead (3.51.0). Never autoloaded.
	 */
	const OOS_FALLBACK_NOTED_OPTION = 'tcgiant_sync_oos_fallback_noted';

	/**
	 * The UTC day the log last said getOptedInPrograms' off and
	 * GetUserPreferences' on disagree (3.51.0). Never autoloaded.
	 */
	const OOS_DISAGREEMENT_NOTED_OPTION = 'tcgiant_sync_oos_disagreement_noted';

	/**
	 * Out-of-Stock control as getOptedInPrograms' answer says it: "true" when
	 * any program in its list is OUT_OF_STOCK_CONTROL; "false" when programs
	 * is a list - eBay's array, not an object - of programs each naming its
	 * type, none of them that, and the answer carries none of eBay's errors
	 * or warnings; else "". On wins over a program that cannot be read, and
	 * over eBay's errors or warnings: off never comes from an answer only
	 * partly read, or one eBay says it only partly gave.
	 *
	 * @param mixed $answer The decoded answer: request()'s.
	 * @return string
	 */
	public static function opted_in_oos( $answer ) {
		if ( ! is_array( $answer ) || ! isset( $answer['programs'] ) || ! is_array( $answer['programs'] )
			|| array_values( $answer['programs'] ) !== $answer['programs'] ) {
			return '';
		}

		$readable = true;
		foreach ( $answer['programs'] as $program ) {
			$type = is_array( $program ) && isset( $program['programType'] ) && is_string( $program['programType'] ) ? strtoupper( trim( $program['programType'] ) ) : '';
			if ( 'OUT_OF_STOCK_CONTROL' === $type ) {
				return 'true';
			}
			if ( '' === $type ) {
				$readable = false;
			}
		}
		if ( ! empty( $answer['errors'] ) || ! empty( $answer['warnings'] ) ) {
			return '';
		}

		return $readable ? 'false' : '';
	}

	/**
	 * Whether eBay refused getOptedInPrograms for the token's scope (since
	 * 3.52.0 the tracking push's getOrder and its POST too, post_json()'s
	 * errors made as request()'s): HTTP 403
	 * (request()'s "eBay API Error 403"), or a 400 or a 401 - the other two
	 * statuses eBay gives a token's grant - with an error in eBay's answer
	 * whose words say so: "scope" or "scopes" as a word ("insufficient_scope"
	 * included, "telescope" not), or eBay's "Insufficient permissions". No
	 * other status, whatever its words: a 500 that mentions a scope is an
	 * outage.
	 *
	 * @param WP_Error $error What request() gave back.
	 * @return bool
	 */
	private static function lacks_scope( WP_Error $error ) {
		if ( 'api_error' !== $error->get_error_code() ) {
			return false;
		}
		$status = $error->get_error_message();
		if ( 'eBay API Error 403' === $status ) {
			return true;
		}
		if ( 'eBay API Error 400' !== $status && 'eBay API Error 401' !== $status ) {
			return false;
		}

		$data = $error->get_error_data();
		foreach ( is_array( $data ) && isset( $data['errors'] ) && is_array( $data['errors'] ) ? $data['errors'] : array() as $one ) {
			$words = is_array( $one ) ? strtolower( self::scalar_value( $one['message'] ?? '' ) . ' ' . self::scalar_value( $one['longMessage'] ?? '' ) ) : '';
			if ( preg_match( '/(?<![a-z])scopes?(?![a-z])/', $words ) || false !== strpos( $words, 'insufficient permission' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A failed Out-of-Stock read's error, its message naming the call, with
	 * eBay's own words for a REST answer: "getOptedInPrograms: eBay API Error
	 * 404 (Resource not found.)". Its code and data as they were.
	 *
	 * @param string   $call  The call.
	 * @param WP_Error $error Its error.
	 * @return WP_Error
	 */
	private static function named_error( $call, WP_Error $error ) {
		return new WP_Error( $error->get_error_code(), $call . ': ' . self::rest_words( $error ), $error->get_error_data() );
	}

	/**
	 * An error's message, with eBay's words for its first REST error when it
	 * has any: that error's longMessage when it says something, else its
	 * message - an empty longMessage hides nothing.
	 *
	 * @param WP_Error $error An error.
	 * @return string
	 */
	private static function rest_words( WP_Error $error ) {
		$data  = $error->get_error_data();
		$first = is_array( $data ) && isset( $data['errors'][0] ) && is_array( $data['errors'][0] ) ? $data['errors'][0] : array();
		$words = trim( self::scalar_value( $first['longMessage'] ?? '' ) );
		if ( '' === $words ) {
			$words = trim( self::scalar_value( $first['message'] ?? '' ) );
		}

		return $error->get_error_message() . ( '' === $words ? '' : ' (' . $words . ')' );
	}

	/**
	 * Say a line in the log, as info, once a UTC day: the day kept in
	 * $option, never autoloaded (3.51.0). Public since 3.52.0: the tracking
	 * push says its CompleteSale fallback with it
	 * (TCGiant_Sync_Orders::TRACKING_FALLBACK_NOTED_OPTION).
	 *
	 * @param string $option The option that keeps the day it was last said.
	 * @param string $line   The line.
	 * @return void
	 */
	public static function say_once_a_day( $option, $line ) {
		$day = gmdate( 'Y-m-d' );
		if ( get_option( $option, '' ) === $day ) {
			return;
		}
		update_option( $option, $day, false );

		TCGiant_Sync_Logger::log( $line );
	}

	public function get_item( $item_id ) {
		$xml = '
<ItemID>' . esc_attr( $item_id ) . '</ItemID>
<DetailLevel>ReturnAll</DetailLevel>
<IncludeItemSpecifics>true</IncludeItemSpecifics>';

		return $this->trading_api_request( 'GetItem', $xml );
	}

	/**
	 * The eBay account these credentials belong to.
	 *
	 * Cached for a day. Used to prove that a listing somebody is linking a
	 * product to is actually theirs: GetItem answers for any public listing on
	 * eBay, so without this the plugin would cheerfully attach a product to a
	 * stranger's item and then try to revise it on every push.
	 *
	 * Returns '' when it cannot be determined, which callers should treat as
	 * "unknown", not as "no match".
	 *
	 * @return string
	 */
	public function get_seller_user_id() {
		$cached = get_transient( 'tcgiant_ebay_user_id' );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$response = $this->trading_api_request( 'GetUser', '<DetailLevel>ReturnSummary</DetailLevel>' );

		if ( is_wp_error( $response ) || empty( $response['User']['UserID'] ) ) {
			return '';
		}

		$user_id = (string) $response['User']['UserID'];
		set_transient( 'tcgiant_ebay_user_id', $user_id, DAY_IN_SECONDS );

		return $user_id;
	}

	/**
	 * Get user's eBay Store Details and Categories via Trading API.
	 */
	public function get_store() {
		$xml = '<DetailLevel>ReturnAll</DetailLevel><CategoryStructureOnly>true</CategoryStructureOnly>';
		return $this->trading_api_request( 'GetStore', $xml );
	}

	/**
	 * Get all active inventory items.
	 *
	 * @param int $limit  Results per page.
	 * @param int $offset Offset.
	 */
	public function get_inventory_items( $limit = 100, $offset = 0 ) {
		return $this->request( 'sell/inventory/v1/inventory_item', 'GET', array(), array(
			'limit'  => $limit,
			'offset' => $offset,
		) );
	}

	/**
	 * Get inventory item by SKU.
	 *
	 * @param string  $sku        The SKU.
	 * @param boolean $log_errors Whether to log errors automatically.
	 */
	public function get_inventory_item( $sku, $log_errors = true ) {
		return $this->request( 'sell/inventory/v1/inventory_item/' . rawurlencode( $sku ), 'GET', array(), array(), $log_errors );
	}

	/**
	 * Get offers for a specific SKU.
	 *
	 * @param string $sku The SKU.
	 */
	public function get_offers( $sku ) {
		// add_query_arg() does not encode what it is given: a SKU with a space,
		// a plus or an ampersand would ask for another SKU, or for nothing.
		return $this->request( 'sell/inventory/v1/offer', 'GET', array(), array(
			'sku' => rawurlencode( (string) $sku ),
		) );
	}

	/**
	 * Update inventory item quantity.
	 * 
	 * Note: Inventory API uses SKU to manage availability.
	 *
	 * @deprecated 3.28.0 The plugin no longer calls this: stock changes go
	 *             through TCGiant_Sync_Inventory::process_stock_push(), which
	 *             finds the listing from the product itself. Kept for other
	 *             code that calls it, including its old end-at-0 behaviour.
	 *
	 * @param string $sku      The SKU eBay knows the product by.
	 * @param int    $quantity New quantity.
	 * @param string $item_id  The listing the product follows, when the caller
	 *                         knows it.
	 */
	public function update_inventory_item_availability( $sku, $quantity, $item_id = '' ) {
		// Check if this is a Trading API listing (EBAY-{ItemID} SKU pattern).
		// These listings don't exist in the Inventory (REST) API and will always 404.
		//
		// The number names the listing the SKU was made from. A product that
		// has moved on to a relist can still carry it - eBay copies the SKU on
		// to the relist, and the import writes eBay's SKU back - and the change
		// then went to the listing that had ended. The listing the product
		// follows decides: the one the caller names, else the one the product
		// with this SKU follows (its parent's, for a variation), and the number
		// in the SKU only when no product has it.
		if ( preg_match( '/^EBAY-(\d+)$/', $sku, $matches ) ) {
			$item_id = (string) $item_id;
			if ( 1 !== preg_match( '/^[1-9]\d{0,18}$/', $item_id ) ) {
				$item_id = (string) $this->resolve_ebay_item_id_from_sku( $sku );
			}
			return $this->update_trading_api_stock( 1 === preg_match( '/^[1-9]\d{0,18}$/', $item_id ) ? $item_id : $matches[1], $quantity, $sku );
		}

		// Try the Inventory API first.
		$item = $this->get_inventory_item( $sku, false );

		// If 404, the listing was created via Trading API with a custom SKU.
		// Fall back to ReviseInventoryStatus using the stored eBay Item ID.
		if ( is_wp_error( $item ) ) {
			$error_data = $item->get_error_data();
			$is_not_found = ( isset( $error_data['errors'][0]['errorId'] ) && 25710 === $error_data['errors'][0]['errorId'] );

			if ( $is_not_found ) {
				// The listing the caller names, else the one the product with
				// this SKU follows.
				$item_id = 1 === preg_match( '/^[1-9]\d{0,18}$/', (string) $item_id ) ? (string) $item_id : $this->resolve_ebay_item_id_from_sku( $sku );
				if ( $item_id ) {
					return $this->update_trading_api_stock( $item_id, $quantity, $sku );
				}
				
				return new WP_Error( 'not_found_on_ebay', __( 'Item not found on eBay. It may not be linked.', 'tcgiant-sync' ) );
			}
			return $item;
		}

		$item['availability']['shipToLocationAvailability']['quantity'] = (int) $quantity;
		
		return $this->request( 'sell/inventory/v1/inventory_item/' . rawurlencode( $sku ), 'PUT', $item );
	}

	/**
	 * Update stock quantity via the Trading API's ReviseInventoryStatus.
	 *
	 * This works for listings created through the Trading API (legacy listings)
	 * that don't exist in the Inventory (REST) API.
	 *
	 * @deprecated 3.28.0 Use revise_inventory_status(), which never turns 0
	 *             into EndItem and leaves the caller to say which variation.
	 *             Kept, with its end-at-0 behaviour, for other code calling it.
	 *
	 * @param string $item_id  The eBay Item ID (numeric).
	 * @param int    $quantity New stock quantity.
	 * @param string $sku      The SKU, sent only for a variation.
	 * @return array|WP_Error API response or error.
	 */
	public function update_trading_api_stock( $item_id, $quantity, $sku = '' ) {
		// eBay's ReviseInventoryStatus rejects qty = 0.
		// When stock is depleted, the correct action is to end the listing.
		if ( (int) $quantity <= 0 ) {
			return $this->end_item( $item_id );
		}

		// An Item ID alone identifies a listing, but not which variation within
		// one. eBay requires both for a listing that has variations, and without
		// the SKU it cannot tell which quantity is being set — so stock changes on
		// a variable product had nothing to land on.
		//
		// The SKU is only sent when the product really is a variation. On an
		// ordinary listing eBay only accepts a SKU if the listing was created to
		// be tracked that way, so sending one regardless would break the plain
		// case to fix the awkward one.
		$sku_xml = '';
		if ( '' !== (string) $sku && self::sku_belongs_to_variation( $sku ) ) {
			$sku_xml = "\t" . '<SKU>' . esc_xml( (string) $sku ) . '</SKU>' . "\n";
		}

		$xml = '
<InventoryStatus>
	<ItemID>' . esc_attr( $item_id ) . '</ItemID>
' . $sku_xml . '	<Quantity>' . (int) $quantity . '</Quantity>
</InventoryStatus>';

		return $this->trading_api_request( 'ReviseInventoryStatus', $xml );
	}

	/**
	 * Set what a listing, or one variation of it, has available.
	 *
	 * One ReviseInventoryStatus. Quantity is what is AVAILABLE, not the total
	 * listed. 0 is sent as 0: eBay keeps the listing at 0, hidden from search,
	 * when the seller has Out-of-Stock control on, and refuses it otherwise -
	 * the caller reads the listing back to find out which, rather than
	 * trusting any one error code. Nothing here decides to end a listing.
	 *
	 * A SKU is sent only when the caller gives one: a variation listing needs
	 * it to say which variation, and a listing tracked by SKU needs it too.
	 *
	 * @param string $item_id  The listing.
	 * @param int    $quantity Available quantity; below 0 is sent as 0.
	 * @param string $sku      eBay's SKU for the variation, or ''.
	 * @return array|WP_Error
	 */
	public function revise_inventory_status( $item_id, $quantity, $sku = '' ) {
		$sku_xml = '' !== (string) $sku ? "\t<SKU>" . esc_xml( (string) $sku ) . "</SKU>\n" : '';

		$xml = '
<InventoryStatus>
	<ItemID>' . esc_attr( $item_id ) . '</ItemID>
' . $sku_xml . '	<Quantity>' . max( 0, (int) $quantity ) . '</Quantity>
</InventoryStatus>';

		return $this->trading_api_request( 'ReviseInventoryStatus', $xml );
	}

	/**
	 * Set what several variations of one listing have available, in one
	 * call: eBay takes up to four InventoryStatus entries in a
	 * ReviseInventoryStatus.
	 *
	 * @param string $item_id    The listing.
	 * @param array  $quantities eBay variation SKU => available quantity; at
	 *                           most four (the rest are not sent).
	 * @return array|WP_Error
	 */
	public function revise_inventory_statuses( $item_id, array $quantities ) {
		$xml = '';
		foreach ( array_slice( $quantities, 0, 4, true ) as $sku => $quantity ) {
			$xml .= '
<InventoryStatus>
	<ItemID>' . esc_attr( $item_id ) . '</ItemID>
	<SKU>' . esc_xml( (string) $sku ) . '</SKU>
	<Quantity>' . max( 0, (int) $quantity ) . '</Quantity>
</InventoryStatus>';
		}

		return $this->trading_api_request( 'ReviseInventoryStatus', $xml );
	}

	/**
	 * Whether a SKU belongs to a product variation rather than a whole product.
	 *
	 * @param string $sku WooCommerce SKU.
	 * @return bool
	 */
	private static function sku_belongs_to_variation( $sku ) {
		if ( ! function_exists( 'wc_get_product_id_by_sku' ) ) {
			return false;
		}

		$product_id = wc_get_product_id_by_sku( $sku );

		return $product_id && 'product_variation' === get_post_type( $product_id );
	}

	/**
	 * End (close) an eBay listing via Trading API EndItem.
	 *
	 * Used when WooCommerce stock hits 0 — eBay does not allow setting
	 * quantity to 0 via ReviseInventoryStatus, so we end the listing instead.
	 *
	 * @param string $item_id The eBay Item ID (numeric).
	 * @return array|WP_Error API response or error.
	 */
	public function end_item( $item_id ) {
		$xml = '
<ItemID>' . esc_attr( $item_id ) . '</ItemID>
<EndingReason>NotAvailable</EndingReason>';

		// Marked before it is sent (3.46.0): eBay gives the plugin's own end
		// the reason a seller gives, and an answer lost on the way leaves no
		// other sign of whose end it was. See own_end().
		self::note_own_end( $item_id );

		$result = $this->trading_api_request( 'EndItem', $xml );

		if ( ! is_wp_error( $result ) ) {
			TCGiant_Sync_Logger::log(
				sprintf( 'eBay listing %s ended (stock = 0).', $item_id ),
				'success'
			);
		}

		return $result;
	}

	/**
	 * "When you end a listing on eBay, set its website stock to 0?" (3.46.0):
	 * its key in tcgiant_sync_ebay_settings, as
	 * TCGiant_Sync_Inventory::END_ZERO_SETTING.
	 */
	const END_ZERO_SETTING = 'end_zeroes_stock';

	/**
	 * The listings the plugin asked eBay to end while that setting is Yes,
	 * item => when: not autoloaded, the last 30 days' and at most
	 * OWN_ENDS_KEPT of them. Deleted when it is switched to No.
	 */
	const OWN_ENDS_OPTION = 'tcgiant_sync_own_ends';

	/** How many of the plugin's own ends are kept. */
	const OWN_ENDS_KEPT = 1000;

	/** How long one is kept, in seconds: 30 days. */
	const OWN_ENDS_FOR = 2592000;

	/**
	 * Mark a listing the plugin is about to ask eBay to end (end_item()), so
	 * the setting never sets the stock to 0 for it: an end at 0 by a stock
	 * push, an auction's, eBay refusing 0, End Listing on the product or the
	 * Listings screen - every EndItem the plugin sends goes through
	 * end_item(). eBay says NotAvailable for each, as for the seller's own,
	 * and an answer lost on the way is settled before anything else records
	 * whose end it was. Only while the setting is Yes: an end before it was
	 * switched on is never set to 0 anyway.
	 *
	 * @param string $item_id The listing.
	 * @return void
	 */
	public static function note_own_end( $item_id ) {
		$item_id  = (string) $item_id;
		$settings = get_option( 'tcgiant_sync_ebay_settings', array() );
		$on       = is_array( $settings ) ? ( $settings[ self::END_ZERO_SETTING ] ?? '' ) : '';

		if ( '' === $item_id || ! is_scalar( $on ) || '1' !== (string) $on ) {
			return;
		}

		$ends = get_option( self::OWN_ENDS_OPTION, array() );
		$ends = is_array( $ends ) ? $ends : array();
		$now  = time();

		$ends[ $item_id ] = $now;
		$ends             = array_filter( $ends, function ( $at ) use ( $now ) {
			return is_numeric( $at ) && (int) $at > $now - self::OWN_ENDS_FOR;
		} );
		arsort( $ends );

		update_option( self::OWN_ENDS_OPTION, array_slice( $ends, 0, self::OWN_ENDS_KEPT, true ), false );
	}

	/**
	 * Whether the plugin asked eBay to end this listing (note_own_end()).
	 *
	 * @param string $item_id The listing.
	 * @return bool
	 */
	public static function own_end( $item_id ) {
		$ends = get_option( self::OWN_ENDS_OPTION, array() );

		return '' !== (string) $item_id && is_array( $ends ) && isset( $ends[ (string) $item_id ] );
	}

	/**
	 * Forget the plugin's own ends: the setting was switched to No.
	 *
	 * @return void
	 */
	public static function forget_own_ends() {
		delete_option( self::OWN_ENDS_OPTION );
	}

	/**
	 * Verify an item before listing (dry run).
	 *
	 * Calls VerifyAddItem to check for errors and return estimated fees
	 * without actually creating the listing.
	 *
	 * @param string $item_xml The <Item> XML body (same as AddItem).
	 * @return array|WP_Error Fees array on success, WP_Error on failure.
	 */
	public function verify_add_item( $item_xml ) {
		return $this->verify_answer( $this->trading_api_request( 'VerifyAddItem', $item_xml ) );
	}

	/**
	 * Verify a fixed-price item before listing (dry run).
	 *
	 * The fixed-price twin of verify_add_item(), for what a push would send
	 * through AddFixedPriceItem. A listing with variations can only be made
	 * that way, and VerifyAddItem ignores them, so a variation listing checked
	 * through it was checked without the variations that make it what it is.
	 *
	 * @param string $item_xml The <Item> XML body (same as AddFixedPriceItem).
	 * @return array|WP_Error Fees array on success, WP_Error on failure.
	 */
	public function verify_add_fixed_price_item( $item_xml ) {
		return $this->verify_answer( $this->trading_api_request( 'VerifyAddFixedPriceItem', $item_xml ) );
	}

	/**
	 * The fees and warnings in a Verify call's answer.
	 *
	 * @param array|WP_Error $result The call's answer.
	 * @return array|WP_Error
	 */
	private function verify_answer( $result ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Parse fees from response.
		$fees = array();
		if ( isset( $result['Fees']['Fee'] ) ) {
			$fee_list = isset( $result['Fees']['Fee']['Name'] ) ? array( $result['Fees']['Fee'] ) : $result['Fees']['Fee'];
			foreach ( $fee_list as $fee ) {
				$name   = $fee['Name'] ?? 'Unknown';
				$amount = $fee['Fee'] ?? '0.0';
				if ( is_array( $amount ) ) {
					$amount = $amount['_'] ?? $amount['#'] ?? '0.0';
				}
				$fees[ $name ] = (float) $amount;
			}
		}

		return array(
			'success'  => true,
			'fees'     => $fees,
			'warnings' => $result['Errors'] ?? array(),
		);
	}

	/**
	 * Normalise a scalar value out of eBay's XML→JSON conversion.
	 *
	 * An element carrying attributes (for example
	 * `<CurrentPrice currencyID="USD">29.99</CurrentPrice>`) does not survive
	 * the round-trip as a plain string — depending on the converter it arrives
	 * as an array keyed by '#text', '__text', 'value', or SimpleXML's numeric
	 * '0'. Casting such an array straight to float silently yields 1.0, which
	 * is how eBay orders were being imported with a $1.00 total.
	 *
	 * @param mixed $raw Raw value from a decoded eBay response.
	 * @return string Scalar string, or '' when nothing usable is present.
	 */
	public static function scalar_value( $raw ) {
		if ( is_string( $raw ) || is_numeric( $raw ) ) {
			return (string) $raw;
		}

		if ( is_array( $raw ) ) {
			foreach ( array( '#text', '__text', 'value', 0, '0' ) as $key ) {
				if ( isset( $raw[ $key ] ) && ( is_string( $raw[ $key ] ) || is_numeric( $raw[ $key ] ) ) ) {
					return (string) $raw[ $key ];
				}
			}
		}

		return '';
	}

	/**
	 * Normalise an eBay monetary value to a float.
	 *
	 * @param mixed $raw Raw value from a decoded eBay response.
	 * @return float Amount, or 0.0 when absent/unparseable.
	 */
	public static function money_value( $raw ) {
		$value = self::scalar_value( $raw );
		return ( '' === $value ) ? 0.0 : (float) $value;
	}

	/**
	 * Generate a UUID in the format eBay accepts.
	 *
	 * eBay requires exactly 32 hexadecimal characters. wp_generate_uuid4()
	 * returns 36 characters with hyphens, which is rejected with
	 * "The UUID can only contain Numbers and Letters from A to F".
	 *
	 * @return string 32-character hex UUID.
	 */
	public static function generate_ebay_uuid() {
		return str_replace( '-', '', wp_generate_uuid4() );
	}

	/**
	 * How a push mark begins (3.28.7): see push_mark(). Not "tcgprobe-",
	 * which the probe plugin writes, and not anything a seller would type.
	 * The 1 is the format's version.
	 */
	const PUSH_MARK_PREFIX = 'tcgsync1.';

	/**
	 * eBay keeps at most 32 characters of ApplicationData.
	 */
	const PUSH_MARK_MAX = 32;

	/**
	 * How long before a push began a listing it made may say it started:
	 * eBay's clock against this server's (3.28.7). The listing an unfinished
	 * push made started after that push began, less this; an older listing
	 * carrying the same mark is one an earlier push of the product made.
	 * Ten minutes: a server and eBay keep time to within seconds, and the
	 * wider this is, the more of an older listing of the product that started
	 * just before the push gets in. A server further out loses only the link,
	 * and the listing is imported as before 3.28.7.
	 */
	const PUSH_MARK_SLACK = 600;

	/**
	 * The ApplicationData a new listing pushed from this site carries
	 * (3.28.7): "tcgsync1.", this site's key (push_site_key()), ".", and the
	 * product's ID - "tcgsync1.3fa9c2d1.4717". ASCII letters, digits and
	 * dots, so it needs no escaping, and at most 32 characters, as eBay
	 * keeps: an ID too long to fit gives none rather than a cut one.
	 *
	 * eBay stores it with the listing and gives it back in GetItem, and,
	 * by its call references, in GetSellerList at DetailLevel ReturnAll. It
	 * is not in GetSellerEvents' answer.
	 *
	 * @param int $product_id The product being pushed.
	 * @return string '' when there is no site key or no product.
	 */
	public static function push_mark( $product_id ) {
		$key = self::push_site_key();
		$id  = (int) $product_id;

		if ( '' === $key || $id <= 0 ) {
			return '';
		}

		$mark = self::PUSH_MARK_PREFIX . $key . '.' . $id;

		return strlen( $mark ) <= self::PUSH_MARK_MAX ? $mark : '';
	}

	/**
	 * This site's key in a push mark: 8 hex characters of a hash of the
	 * site's own address - TCGiant_Sync_Environment::address() of its
	 * current_url(), the home address the staging guard goes by, the same in
	 * a web request, WP-CLI and system cron. Made from the address each
	 * time, never stored, so a copy of the database at another address - a
	 * staging site - has a key of its own, and does not take the live shop's
	 * listings for its own pushes. Moving to https, or between www and the
	 * bare domain, keeps it.
	 *
	 * @return string '' when the site has no address to make it from.
	 */
	public static function push_site_key() {
		if ( ! class_exists( 'TCGiant_Sync_Environment', false ) ) {
			return '';
		}

		$address = TCGiant_Sync_Environment::address( TCGiant_Sync_Environment::current_url() );

		return '' === $address ? '' : substr( md5( 'tcgiant-sync push mark|' . $address ), 0, 8 );
	}

	/**
	 * A listing's ApplicationData read as a push mark: the site key and the
	 * product it names - or null when it is not one: empty, the probe
	 * plugin's, a seller's own, or anything not exactly in push_mark()'s
	 * form.
	 *
	 * @param mixed $raw Item.ApplicationData as eBay's answer gave it.
	 * @return array|null array( 'site' => key, 'product' => ID ), or null.
	 */
	public static function read_push_mark( $raw ) {
		$value = self::scalar_value( $raw );

		if ( ! preg_match( '/^' . preg_quote( self::PUSH_MARK_PREFIX, '/' ) . '([0-9a-f]{8})\.([1-9][0-9]{0,13})$/D', $value, $m ) ) {
			return null;
		}

		return array(
			'site'    => $m[1],
			'product' => (int) $m[2],
		);
	}

	/**
	 * The product a listing's ApplicationData says a push from this site
	 * made it for, or 0: not a push mark, or another site's.
	 *
	 * @param mixed $raw Item.ApplicationData as eBay's answer gave it.
	 * @return int
	 */
	public static function marked_product( $raw ) {
		$mark = self::read_push_mark( $raw );
		if ( null === $mark ) {
			return 0;
		}

		$key = self::push_site_key();

		return ( '' !== $key && hash_equals( $key, $mark['site'] ) ) ? $mark['product'] : 0;
	}

	/**
	 * How many of these listings carry this site's push mark: for the debug
	 * line that says whether a list call gives ApplicationData back.
	 *
	 * @param array $items Listings, as eBay's answer gave them.
	 * @return int
	 */
	public static function count_push_marks( array $items ) {
		$count = 0;

		foreach ( $items as $item ) {
			if ( is_array( $item ) && self::marked_product( $item['ApplicationData'] ?? '' ) > 0 ) {
				$count++;
			}
		}

		return $count;
	}

	/**
	 * Relist an ended eBay listing.
	 *
	 * @param string $item_id eBay Item ID of the ended listing.
	 * @return array|WP_Error Response on success, WP_Error on failure.
	 */
	/**
	 * Relist an ended fixed-price listing.
	 *
	 * Carries the same restriction as revising: a listing with variations
	 * cannot go through RelistItem. eBay does not treat that as an error — it
	 * relists the item and drops the variations, so an auto-relist would quietly
	 * turn a multi-variation listing into an empty one.
	 *
	 * @param string   $item_id        Ended eBay Item ID.
	 * @param int|null $quantity       The shop's quantity, for a listing
	 *                                 without variations.
	 * @param string   $variations_xml A Variations block giving every
	 *                                 variation's quantity, for one with.
	 * @param string   $start_price    The eBay price, for a listing without
	 *                                 variations whose price changed here
	 *                                 while it was ended (3.31.1); '' keeps
	 *                                 eBay's.
	 * @param string   $pictures_xml   The listing's PictureDetails, when the
	 *                                 product's photos changed here since
	 *                                 the listing had them (3.32.1), as the
	 *                                 exporter builds it for a push; '' keeps
	 *                                 eBay's.
	 * @param string   $options_xml    The product's listing options (3.38.0,
	 *                                 TCGiant_Sync_Listing_Options::plan()),
	 *                                 each element on its line; '' keeps
	 *                                 eBay's.
	 * @param string[] $deleted        DeletedField values, the options this
	 *                                 plugin sent and the product emptied
	 *                                 (3.38.0).
	 * @return array|WP_Error
	 */
	public function relist_fixed_price_item( $item_id, $quantity = null, $variations_xml = '', $start_price = '', $pictures_xml = '', $options_xml = '', array $deleted = array() ) {
		// Without a quantity eBay relists at the quantity the listing was
		// first given, whatever sold since, so the shop's own figure is sent
		// when there is one.
		//
		// A variation listing takes its quantities per variation instead: a
		// variation that had none left when the listing ended comes back at
		// the quantity it was first listed with unless one is sent.
		//
		// eBay keeps the listing's price unless one is sent: the exporter
		// sends one only when it changed here
		// (TCGiant_Sync_Exporter::relist_price()). And its photos, the same
		// (TCGiant_Sync_Exporter::relist_photos()): after the Variations, as
		// a push's item has them.
		$xml = '
<Item>
<ItemID>' . esc_attr( $item_id ) . '</ItemID>
<UUID>' . self::generate_ebay_uuid() . '</UUID>'
			. ( null !== $quantity ? "\n<Quantity>" . max( 1, (int) $quantity ) . '</Quantity>' : '' )
			. ( '' !== (string) $start_price ? "\n<StartPrice>" . esc_xml( (string) $start_price ) . '</StartPrice>' : '' )
			. ( '' !== (string) $variations_xml ? "\n" . $variations_xml : '' )
			. ( '' !== (string) $pictures_xml ? "\n" . $pictures_xml : '' )
			. ( '' !== (string) $options_xml ? "\n" . rtrim( (string) $options_xml ) : '' ) . '
</Item>' . self::deleted_fields_xml( $deleted );

		$result = $this->trading_api_request( 'RelistFixedPriceItem', $xml );

		if ( ! is_wp_error( $result ) ) {
			$new_item_id = $result['ItemID'] ?? $item_id;
			TCGiant_Sync_Logger::log(
				sprintf( 'eBay listing %s relisted → new Item ID: %s', $item_id, $new_item_id ),
				'success'
			);
		}

		return $result;
	}

	/**
	 * Relist an ended auction.
	 *
	 * @param string   $item_id  The ended listing.
	 * @param int|null $quantity The quantity, or none to keep eBay's.
	 * @param string   $changes  Item fields the relist changes, as XML: a
	 *                           push's title, description and photos
	 *                           (3.28.8), or the product's photos alone,
	 *                           changed here since the listing had them
	 *                           (3.32.1). eBay keeps everything it is not
	 *                           sent.
	 * @param string   $options_xml The product's listing options (3.38.0),
	 *                              after them; '' keeps eBay's.
	 * @param string[] $deleted     DeletedField values (3.38.0).
	 * @return array|WP_Error
	 */
	public function relist_item( $item_id, $quantity = null, $changes = '', $options_xml = '', array $deleted = array() ) {
		$xml = '
<Item>
<ItemID>' . esc_attr( $item_id ) . '</ItemID>
<UUID>' . self::generate_ebay_uuid() . '</UUID>'
			. ( null !== $quantity ? "\n<Quantity>" . max( 1, (int) $quantity ) . '</Quantity>' : '' )
			. ( '' !== (string) $changes ? "\n" . rtrim( (string) $changes ) : '' )
			. ( '' !== (string) $options_xml ? "\n" . rtrim( (string) $options_xml ) : '' ) . '
</Item>' . self::deleted_fields_xml( $deleted );

		$result = $this->trading_api_request( 'RelistItem', $xml );

		if ( ! is_wp_error( $result ) ) {
			$new_item_id = $result['ItemID'] ?? $item_id;
			TCGiant_Sync_Logger::log(
				sprintf( 'eBay listing %s relisted → new Item ID: %s', $item_id, $new_item_id ),
				'success'
			);
		}

		return $result;
	}

	/**
	 * DeletedField elements for a relist, after its Item (3.38.0): '' for
	 * none, as for every relist before 3.38.0.
	 *
	 * @param string[] $deleted Field paths, e.g. Item.SubTitle.
	 * @return string
	 */
	private static function deleted_fields_xml( array $deleted ) {
		$xml = '';
		foreach ( $deleted as $field ) {
			$xml .= "\n<DeletedField>" . esc_xml( (string) $field ) . '</DeletedField>';
		}
		return $xml;
	}

	/**
	 * Look up the eBay Item ID from a WooCommerce product by its SKU.
	 *
	 * A variation's listing is its parent's: only the parent holds the link.
	 *
	 * @deprecated 3.28.0 Only update_inventory_item_availability() uses it. A
	 *             SKU two products share finds either; stock pushes are now
	 *             routed by the product they are about.
	 *
	 * @param string $sku The product SKU.
	 * @return string|false The eBay Item ID, or false if not found.
	 */
	private function resolve_ebay_item_id_from_sku( $sku ) {
		if ( ! function_exists( 'wc_get_product_id_by_sku' ) ) {
			return false;
		}

		$product_id = wc_get_product_id_by_sku( $sku );
		if ( ! $product_id ) {
			return false;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return false;
		}

		$item_id = $product->get_meta( '_ebay_item_id' );
		if ( empty( $item_id ) && $product->get_parent_id() ) {
			$item_id = get_post_meta( (int) $product->get_parent_id(), '_ebay_item_id', true );
		}

		return ! empty( $item_id ) ? $item_id : false;
	}
	/**
	 * Get recent orders from eBay Fulfillment API.
	 *
	 * @param int $limit  Results per page.
	 * @param int $offset Offset.
	 */
	public function get_orders( $limit = 50, $offset = 0 ) {
		return $this->request( 'sell/fulfillment/v1/order', 'GET', array(), array(
			'limit'  => $limit,
			'offset' => $offset,
			'filter' => 'creationdate:[' . gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '-24 hours' ) ) . '..]'
		) );
	}

	/**
	 * eBay's Fulfillment API path for one order, its ID added (3.52.0):
	 * getOrder is a GET of it, and the order's shipping fulfillments are made
	 * under it. On request()'s host, api.ebay.com, which answers
	 * get_orders()' reads of the same API today; eBay's newer pages print
	 * apiz.ebay.com.
	 */
	const FULFILLMENT_ORDER_ENDPOINT = 'sell/fulfillment/v1/order/';

	/**
	 * eBay's errorIds for an order the Fulfillment API cannot find (3.52.0):
	 * 32100 "Invalid order ID", 2002 "Resource not found".
	 */
	const FULFILLMENT_NOT_FOUND_IDS = array( '32100', '2002' );

	/**
	 * A line item's lineItemFulfillmentStatus values that say eBay holds a
	 * package for it already (3.52.0): IN_PROGRESS (part of it shipped) and
	 * FULFILLED. NOT_STARTED is the third.
	 */
	const FULFILLMENT_HELD_STATUSES = array( 'IN_PROGRESS', 'FULFILLED' );

	/**
	 * eBay's errorIds for a Global Shipping Program order the Fulfillment API
	 * will not ship as one package (3.52.0): 34200, GSP line items with
	 * others; 34300, several GSP line items. eBay's validation refuses them
	 * before it takes anything, so CompleteSale may go in their place - with
	 * a 400 or a 403 only (gsp_refusal()).
	 */
	const FULFILLMENT_GSP_IDS = array( '34200', '34300' );

	/**
	 * Tell eBay an order has shipped, with its tracking, by the Fulfillment
	 * API (3.52.0), in place of the Trading call CompleteSale, which eBay
	 * deprecated on 13 Nov 2026 and retires with the rest of the Trading API
	 * on 2027-06-30. The scope is sell.fulfillment, which every shop's token
	 * already has (the order reads use it), so no shop reconnects.
	 *
	 * One getOrder (GET FULFILLMENT_ORDER_ENDPOINT + the order's ID, through
	 * request(), as get_orders() reads), then at most one POST, or one
	 * getShippingFulfillments:
	 *
	 * - a shipping fulfillment of eBay's whose ID - the last segment of its
	 *   URI in the order's fulfillmentHrefs - is this tracking number (eBay:
	 *   with tracking, "the resulting fulfillment's ID ... is the tracking
	 *   number"): 'already', and nothing is sent. Asked first, before the
	 *   line items are read; holds_number();
	 * - eBay holds no package - no fulfillmentHrefs, and no line item
	 *   IN_PROGRESS or FULFILLED (a line with no status, or one eBay does not
	 *   document, is taken as NOT_STARTED here): createShippingFulfillment
	 *   with every line item eBay lists, each with its quantity, as
	 *   CompleteSale with the order's ID marked the whole order shipped;
	 *   'shipped';
	 * - eBay holds a package (a label bought on eBay, "mark as shipped" in
	 *   Seller Hub, a package sent before): createAdditionalShippingFulfillment
	 *   with the line items whose status is exactly NOT_STARTED, each with
	 *   its quantity, beside eBay's - never createShippingFulfillment, which
	 *   eBay refuses (409, 34500) or takes as replacing them; 'added'. The
	 *   lines left out that eBay shows neither FULFILLED nor NOT_STARTED
	 *   (IN_PROGRESS, no status, one eBay does not document) are counted in
	 *   $left_out, for the caller to say;
	 * - eBay holds a package and no line item is NOT_STARTED (every line
	 *   shipped or being shipped, or of a status eBay does not document):
	 *   no POST - eBay refuses another package of lines it has shipped (400,
	 *   34600) - and shipped_on_ebay() reads getShippingFulfillments: this
	 *   number there is 'already'; another number there is the WP_Error
	 *   'tracking_on_ebay', and nothing is sent, as CompleteSale would replace
	 *   it; no number there (marked shipped without one) is the WP_Error
	 *   'shipped_on_ebay', for the caller to send CompleteSale as 3.51.0 did;
	 *   the read failing, or unreadable, sends nothing.
	 *
	 * No shippedDate: eBay uses now, as CompleteSale did. An answer whose
	 * lineItems cannot be read sends nothing (fulfillment_lines()).
	 *
	 * No request here is a Trading call: none is counted against the day's
	 * calls nor held at their ceiling (request_with_retry() counts only a
	 * request naming a Trading call, and only trading_api_request() asks the
	 * budget). A staging copy is refused the POST (post_json()), as request()
	 * refuses any write; the tracking push itself asks before this.
	 *
	 * Failures come back as a WP_Error whose message names the call -
	 * "getOrder: eBay API Error 500 (...)", with eBay's first error's words -
	 * its code and data as they came; getOrder's adds that nothing was sent,
	 * and that the order may be set to Processing and then to Completed
	 * again later, or its tracking added in Seller Hub (no CompleteSale:
	 * with nothing read, it could replace a number eBay holds). Some come
	 * back with the code
	 * 'use_complete_sale' instead, for the caller to send CompleteSale while
	 * the Trading API answers, exactly as before 3.52.0: getOrder refused for
	 * the token's scope (lacks_scope(), 3.51.0's rule) or unable to find the
	 * order (HTTP 404, or errorId 32100 or 2002 - FULFILLMENT_NOT_FOUND_IDS);
	 * the POST refused for the scope with no Fulfillment API errorId in
	 * eBay's answer (fulfillment_refusal(): 32900, "Tracking upload is not
	 * allowed for this order", is eBay refusing the order, not the token);
	 * and the POST refused with a 400 or a 403 for a Global Shipping Program
	 * order (gsp_refusal()).
	 *
	 * A POST that failed after it was sent again (resends() went up: eBay
	 * may have taken an earlier attempt), or that eBay answers 409 34500 or
	 * 400 34600 (a package there already), is followed by getOrder once
	 * more: a package with this tracking number there now is 'shipped' or
	 * 'added', as asked; else the failure stands. CompleteSale never follows
	 * such a POST, and no other failure of the POST - a 400 or a 404 for any
	 * other reason, a 409, a 5xx, eBay out of reach - is a reason for it:
	 * eBay may have taken the package, and a second announcement must not
	 * follow.
	 *
	 * @param string $order_id        eBay's order ID (_ebay_order_id).
	 * @param string $tracking_number The tracking number, letters and digits only.
	 * @param string $carrier_code    eBay's ShippingCarrierCodeType value.
	 * @param int    $left_out        Set to the line items an 'added' package left out that eBay shows neither FULFILLED nor NOT_STARTED; else 0.
	 * @return string|WP_Error 'already', 'shipped' or 'added'.
	 */
	public function ship_with_tracking( $order_id, $tracking_number, $carrier_code, &$left_out = 0 ) {
		$left_out = 0;
		$path  = self::FULFILLMENT_ORDER_ENDPOINT . rawurlencode( (string) $order_id );
		$order = $this->request( $path, 'GET', array(), array(), false );
		if ( is_wp_error( $order ) ) {
			if ( self::lacks_scope( $order ) || self::order_not_found( $order ) ) {
				return new WP_Error( 'use_complete_sale', 'getOrder: ' . self::rest_words( $order ), $order->get_error_data() );
			}
			return self::with_words( self::named_error( 'getOrder', $order ), 'Nothing was sent: to send it later, set the order to Processing and then to Completed again, or add the tracking number in Seller Hub.' );
		}

		if ( self::holds_number( $order, $tracking_number ) ) {
			return 'already';
		}

		$lines = self::fulfillment_lines( $order );
		if ( is_wp_error( $lines ) ) {
			return $lines;
		}

		$hrefs    = isset( $order['fulfillmentHrefs'] ) ? array_filter( (array) $order['fulfillmentHrefs'] ) : array();
		$statuses = self::line_statuses( $order );
		$added    = ! empty( $hrefs ) || array_intersect( $statuses, self::FULFILLMENT_HELD_STATUSES );
		$skipped  = 0;
		if ( $added ) {
			$unsent = array();
			foreach ( $lines as $i => $line ) {
				if ( 'NOT_STARTED' === $statuses[ $i ] ) {
					$unsent[] = $line;
				} elseif ( 'FULFILLED' !== $statuses[ $i ] ) {
					++$skipped;
				}
			}
			if ( ! $unsent ) {
				return $this->shipped_on_ebay( $path, $tracking_number );
			}
			$lines = $unsent;
		}

		$call    = $added ? 'createAdditionalShippingFulfillment' : 'createShippingFulfillment';
		$resends = $this->resends();
		$sent    = $this->post_json( $path . '/shipping_fulfillment' . ( $added ? '/create_additional' : '' ), array(
			'lineItems'           => $lines,
			'shippingCarrierCode' => (string) $carrier_code,
			'trackingNumber'      => (string) $tracking_number,
		) );
		if ( is_wp_error( $sent ) ) {
			if ( $this->resends() > $resends || self::answer_says( $sent, 409, '34500' ) || self::answer_says( $sent, 400, '34600' ) ) {
				$again = $this->request( $path, 'GET', array(), array(), false );
				if ( ! is_wp_error( $again ) && self::holds_number( $again, $tracking_number ) ) {
					$left_out = $skipped;
					return $added ? 'added' : 'shipped';
				}
				return self::named_error( $call, $sent );
			}
			$ids = self::error_ids( $sent );
			if ( self::gsp_refusal( $sent ) || ( self::lacks_scope( $sent ) && ! self::fulfillment_refusal( $ids ) ) ) {
				return new WP_Error( 'use_complete_sale', $call . ': ' . self::rest_words( $sent ), $sent->get_error_data() );
			}
			return self::named_error( $call, $sent );
		}

		$left_out = $skipped;
		return $added ? 'added' : 'shipped';
	}

	/**
	 * What to do for an order eBay shows shipped with no line item left to
	 * ship (3.52.0). Only CompleteSale could still send the number, and
	 * eBay's reference for it says "The old number and carrier are deleted
	 * and the new ones are added", so getShippingFulfillments (GET the
	 * order's path + /shipping_fulfillment, through request(), as getOrder: a
	 * read, not counted) is asked first which tracking numbers eBay holds:
	 *
	 * - this number (everything but letters and digits taken out, case
	 *   ignored): 'already';
	 * - another: the WP_Error 'tracking_on_ebay', eBay's numbers as its data
	 *   ('numbers'), and nothing is sent - eBay's number is never replaced;
	 * - none (eBay's shipping fulfillments carry no tracking number: marked
	 *   shipped without one): the WP_Error 'shipped_on_ebay', for the caller
	 *   to send CompleteSale as 3.51.0 did;
	 * - the read failing, or its answer unreadable or, with no number in it,
	 *   partial (fulfillment_numbers()): its error, naming
	 *   getShippingFulfillments, and nothing is sent - with eBay's numbers
	 *   unread, CompleteSale might replace one.
	 *
	 * @param string $path            The order's path: FULFILLMENT_ORDER_ENDPOINT and its ID, encoded.
	 * @param string $tracking_number The tracking number, letters and digits only.
	 * @return string|WP_Error 'already', or a WP_Error.
	 */
	private function shipped_on_ebay( $path, $tracking_number ) {
		$answer  = $this->request( $path . '/shipping_fulfillment', 'GET', array(), array(), false );
		$numbers = is_wp_error( $answer ) ? self::named_error( 'getShippingFulfillments', $answer ) : self::fulfillment_numbers( $answer );
		if ( is_wp_error( $numbers ) ) {
			return self::with_words( $numbers, 'Nothing was sent: eBay shows this order shipped, and with its tracking numbers unread, one sent now could replace eBay\'s. Add the tracking number in Seller Hub.' );
		}

		foreach ( $numbers as $number ) {
			if ( 0 === strcasecmp( (string) preg_replace( '/[^A-Za-z0-9]/', '', $number ), (string) $tracking_number ) ) {
				return 'already';
			}
		}
		if ( $numbers ) {
			return new WP_Error( 'tracking_on_ebay', 'getShippingFulfillments: eBay holds another tracking number for the order, which CompleteSale would replace.', array( 'numbers' => $numbers ) );
		}

		return new WP_Error( 'shipped_on_ebay', 'getOrder: eBay shows no line item of the order left to ship, and getShippingFulfillments no tracking number on it.' );
	}

	/**
	 * The tracking numbers on an order's shipping fulfillments, from
	 * getShippingFulfillments' answer (3.52.0): each fulfillment's
	 * shipmentTrackingNumber that says something, trimmed, as eBay holds it,
	 * each once, in eBay's order. A fulfillment with none - absent, null or
	 * blank: marked shipped without a number - adds nothing. Nothing is
	 * guessed: an answer that is no object, a fulfillments that is no list, a
	 * fulfillment that is no object, or a shipmentTrackingNumber that is
	 * neither a word nor null, is a WP_Error ('unreadable_fulfillments');
	 * fulfillments absent or null is no fulfillment only beside eBay's total
	 * of 0. With no number found, an answer that says it is partial or does
	 * not hold together is the same WP_Error (3.52.0 fix round 3), since
	 * CompleteSale could replace a number it left out: a next page (next), a
	 * warning (warnings), an integer total above the fulfillments listed,
	 * or a fulfillment without a fulfillmentId (eBay requires one) that is
	 * a non-empty word, spaces aside. Whether eBay lists a package marked
	 * shipped in Seller Hub without a number is not read against getOrder's
	 * hrefs: that waits for a live read.
	 *
	 * @param mixed $answer getShippingFulfillments' decoded answer.
	 * @return string[]|WP_Error
	 */
	public static function fulfillment_numbers( $answer ) {
		$unread = new WP_Error( 'unreadable_fulfillments', 'getShippingFulfillments: eBay\'s answer could not be read.' );
		if ( ! is_array( $answer ) ) {
			return $unread;
		}

		$list = $answer['fulfillments'] ?? null;
		if ( null === $list ) {
			if ( ! isset( $answer['total'] ) || 0 !== $answer['total'] ) {
				return $unread;
			}
			$list = array();
		}
		if ( ! is_array( $list ) || array_values( $list ) !== $list ) {
			return $unread;
		}

		$numbers = array();
		$unnamed = false;
		foreach ( $list as $one ) {
			$number = is_array( $one ) ? ( $one['shipmentTrackingNumber'] ?? null ) : false;
			if ( null !== $number && ! is_string( $number ) ) {
				return $unread;
			}
			$id = $one['fulfillmentId'] ?? null;
			if ( ! is_string( $id ) || '' === trim( $id ) ) {
				$unnamed = true;
			}
			$number = trim( (string) $number );
			if ( '' !== $number && ! in_array( $number, $numbers, true ) ) {
				$numbers[] = $number;
			}
		}

		// No number, and an answer that may have left one out (fix round 3).
		if ( ! $numbers && ( $unnamed || ! empty( $answer['next'] ) || ! empty( $answer['warnings'] )
			|| ( isset( $answer['total'] ) && is_int( $answer['total'] ) && $answer['total'] > count( $list ) ) ) ) {
			return $unread;
		}

		return $numbers;
	}

	/**
	 * Whether eBay refused the POST for a Global Shipping Program order
	 * (3.52.0): a 400 - the status eBay documents them with - or a 403,
	 * carrying errorId 34200 or 34300 (FULFILLMENT_GSP_IDS). The same
	 * errorId at another status (a 409; a 202 eBay may have acted on) is no
	 * reason for CompleteSale.
	 *
	 * @param WP_Error $sent What post_json() gave back.
	 * @return bool
	 */
	private static function gsp_refusal( WP_Error $sent ) {
		foreach ( self::FULFILLMENT_GSP_IDS as $id ) {
			if ( self::answer_says( $sent, 400, $id ) || self::answer_says( $sent, 403, $id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * An error with words added to its message (3.52.0): what came of it,
	 * after a full stop (fix round 3: the message's own last one kept, not
	 * doubled). Its code and data as they were.
	 *
	 * @param WP_Error $error An error.
	 * @param string   $words The words.
	 * @return WP_Error
	 */
	private static function with_words( WP_Error $error, $words ) {
		return new WP_Error( $error->get_error_code(), rtrim( $error->get_error_message(), '.' ) . '. ' . $words, $error->get_error_data() );
	}

	/**
	 * Whether getOrder's answer lists a shipping fulfillment with this
	 * tracking number (3.52.0): a fulfillmentHrefs URI whose last path
	 * segment - query and fragment dropped, a trailing slash ignored, its
	 * %-encoding read, and everything but letters and digits taken out, as
	 * the number was - is the number, without regard to case. So a number
	 * eBay keeps with spaces or hyphens, as CompleteSale sent it before
	 * 3.52.0, is found too.
	 *
	 * @param mixed  $order           getOrder's decoded answer.
	 * @param string $tracking_number The tracking number, letters and digits only.
	 * @return bool
	 */
	private static function holds_number( $order, $tracking_number ) {
		$hrefs = is_array( $order ) && isset( $order['fulfillmentHrefs'] ) ? (array) $order['fulfillmentHrefs'] : array();
		foreach ( $hrefs as $href ) {
			$uri  = is_string( $href ) ? (string) preg_replace( '/[?#].*$/s', '', $href ) : '';
			$last = (string) preg_replace( '/[^A-Za-z0-9]/', '', rawurldecode( substr( (string) strrchr( '/' . rtrim( $uri, '/' ), '/' ), 1 ) ) );
			if ( '' !== $last && 0 === strcasecmp( $last, (string) $tracking_number ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Each line item's lineItemFulfillmentStatus, in the order
	 * fulfillment_lines() reads them (3.52.0); '' for one that has none or
	 * that is no word. Read only once fulfillment_lines() has.
	 *
	 * @param array $order getOrder's decoded answer.
	 * @return string[]
	 */
	private static function line_statuses( array $order ) {
		$statuses = array();
		foreach ( $order['lineItems'] as $item ) {
			$status     = $item['lineItemFulfillmentStatus'] ?? '';
			$statuses[] = is_string( $status ) ? $status : '';
		}

		return $statuses;
	}

	/**
	 * The errorIds in eBay's REST answer to a failed request, as words
	 * (3.52.0).
	 *
	 * @param WP_Error $error What request() or post_json() gave back.
	 * @return string[]
	 */
	private static function error_ids( WP_Error $error ) {
		$ids  = array();
		$data = $error->get_error_data();
		foreach ( is_array( $data ) && isset( $data['errors'] ) && is_array( $data['errors'] ) ? $data['errors'] : array() as $one ) {
			if ( is_array( $one ) ) {
				$ids[] = self::scalar_value( $one['errorId'] ?? '' );
			}
		}

		return $ids;
	}

	/**
	 * Whether eBay answered with this HTTP status and this errorId among its
	 * errors (3.52.0).
	 *
	 * @param WP_Error $error  What post_json() gave back.
	 * @param int      $status The HTTP status.
	 * @param string   $id     The errorId.
	 * @return bool
	 */
	private static function answer_says( WP_Error $error, $status, $id ) {
		return 'api_error' === $error->get_error_code()
			&& sprintf( 'eBay API Error %d', $status ) === $error->get_error_message()
			&& in_array( $id, self::error_ids( $error ), true );
	}

	/**
	 * Whether eBay's answer carries one of the Fulfillment API's own errorIds
	 * (3.52.0): eBay documents them from 30500 to 34600 - 32900 "Tracking
	 * upload is not allowed for this order" among them, which it gives with a
	 * 403 too. Such an answer is eBay refusing the order or the package, not
	 * the token's scope, whatever its status. The Global Shipping Program's
	 * (FULFILLMENT_GSP_IDS) are not counted here: they have their own rule.
	 *
	 * @param string[] $ids error_ids().
	 * @return bool
	 */
	private static function fulfillment_refusal( array $ids ) {
		foreach ( $ids as $id ) {
			if ( ctype_digit( $id ) && (int) $id >= 30500 && (int) $id <= 34600 && ! in_array( $id, self::FULFILLMENT_GSP_IDS, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The package's lineItems from getOrder's answer (3.52.0): every line item
	 * eBay lists, each as { lineItemId, quantity }, in eBay's order. Nothing
	 * is guessed: an answer with no lineItems list, an empty one, or a line
	 * without a lineItemId that is a non-empty string or a quantity that is a
	 * whole number above 0, is a WP_Error ('unreadable_order'), and nothing
	 * is sent.
	 *
	 * @param mixed $order getOrder's decoded answer.
	 * @return array|WP_Error
	 */
	public static function fulfillment_lines( $order ) {
		$items = is_array( $order ) && isset( $order['lineItems'] ) && is_array( $order['lineItems'] ) ? $order['lineItems'] : array();
		if ( ! $items ) {
			return new WP_Error( 'unreadable_order', 'getOrder: eBay\'s answer lists no line items, so nothing was sent.' );
		}

		$lines = array();
		foreach ( $items as $item ) {
			$id       = is_array( $item ) && isset( $item['lineItemId'] ) ? $item['lineItemId'] : null;
			$quantity = is_array( $item ) && isset( $item['quantity'] ) ? $item['quantity'] : null;
			if ( ! is_string( $id ) || '' === $id || ! is_int( $quantity ) || $quantity < 1 ) {
				return new WP_Error( 'unreadable_order', 'getOrder: eBay\'s answer has a line item without a line item ID or a quantity, so nothing was sent.' );
			}
			$lines[] = array(
				'lineItemId' => $id,
				'quantity'   => $quantity,
			);
		}

		return $lines;
	}

	/**
	 * Whether getOrder's failure says eBay's REST API has no such order
	 * (3.52.0): HTTP 404, or an error in eBay's answer with errorId 32100 or
	 * 2002 (FULFILLMENT_NOT_FOUND_IDS), whatever its status.
	 *
	 * @param WP_Error $error What request() gave back.
	 * @return bool
	 */
	private static function order_not_found( WP_Error $error ) {
		if ( 'api_error' !== $error->get_error_code() ) {
			return false;
		}
		if ( 'eBay API Error 404' === $error->get_error_message() ) {
			return true;
		}

		$data = $error->get_error_data();
		foreach ( is_array( $data ) && isset( $data['errors'] ) && is_array( $data['errors'] ) ? $data['errors'] : array() as $one ) {
			if ( is_array( $one ) && in_array( self::scalar_value( $one['errorId'] ?? '' ), self::FULFILLMENT_NOT_FOUND_IDS, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * POST a JSON body to a REST path, as request() sends one, for an answer
	 * request() cannot read (3.52.0): a shipping fulfillment's 201 Created,
	 * which has no body. request() hands back only the decoded body - null
	 * for that - so it cannot be told from other answers; this hands back the
	 * status. 200, 201 and 204 are taken as done; any other status, an
	 * unexpected 2xx included, is a WP_Error as request() makes one - code
	 * api_error, "eBay API Error <status>", eBay's decoded answer as its data
	 * - so lacks_scope() and rest_words() read it as they read request()'s.
	 *
	 * Sent as request() sends a write: refused on a staging copy before the
	 * token is read, the shop's token as Bearer, JSON both ways, 30 seconds,
	 * through request_with_retry() (not counted: no Trading call is named).
	 * Unlike request(), it logs nothing itself: the caller logs the failure,
	 * once, naming the call.
	 *
	 * @param string $endpoint Path under BASE_URL_PRODUCTION.
	 * @param array  $body     The body, sent as JSON.
	 * @return int|WP_Error The status, or the failure.
	 */
	private function post_json( $endpoint, array $body ) {
		$blocked = $this->blocked_write( 'POST ' . $endpoint );
		if ( $blocked ) {
			return $blocked;
		}

		$token = TCGiant_Sync_OAuth::instance()->get_access_token();
		if ( ! $token ) {
			return new WP_Error( 'no_token', __( 'No valid eBay token.', 'tcgiant-sync' ) );
		}

		$response = $this->request_with_retry( self::BASE_URL_PRODUCTION . $endpoint, array(
			'method'  => 'POST',
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
			'timeout' => 30,
			'body'    => json_encode( $body ),
		) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $code, array( 200, 201, 204 ), true ) ) {
			return $code;
		}

		return new WP_Error( 'api_error', sprintf( 'eBay API Error %d', $code ), json_decode( wp_remote_retrieve_body( $response ), true ) );
	}

	/**
	 * Create a new eBay listing via Trading API AddItem.
	 *
	 * A UUID (v4) is injected into the request to prevent duplicate listings.
	 * If the same UUID is sent twice (e.g. due to network timeout + retry),
	 * eBay will return the original ItemID instead of creating a duplicate.
	 *
	 * @param string $item_xml The <Item>...</Item> XML block to wrap in the request.
	 * @return array|WP_Error Parsed API response or error. On success, contains 'ItemID'.
	 */
	public function add_item( $item_xml ) {
		// Inject UUID for duplicate prevention — insert right after <Item>.
		// Callers that supply their own are left alone: adding a second one gave
		// eBay two <UUID> elements in the same item, which defeats the point of
		// having one at all.
		if ( false === strpos( $item_xml, '<UUID>' ) ) {
			$uuid_tag = '<UUID>' . self::generate_ebay_uuid() . '</UUID>' . "\n";
			$item_xml = preg_replace( '/(<Item>\s*\n?)/', '$1' . $uuid_tag, $item_xml, 1 );
		}

		$xml = '<ErrorLanguage>en_US</ErrorLanguage>
<WarningLevel>High</WarningLevel>
' . $item_xml;
		return $this->trading_api_request( 'AddItem', $xml );
	}

	/**
	 * Revise an existing eBay listing via Trading API ReviseItem.
	 *
	 * @param string $item_xml The <Item>...</Item> XML block to wrap in the request.
	 *                         Must include <ItemID> inside the block.
	 * @return array|WP_Error Parsed API response or error.
	 */
	/**
	 * Create a fixed-price listing.
	 *
	 * eBay treats fixed-price listings as their own kind of call, and a listing
	 * with variations can only be created this way — AddItem has no concept of
	 * them.
	 *
	 * @param string $item_xml Item body, including its own UUID.
	 * @return array|WP_Error
	 */
	public function add_fixed_price_item( $item_xml ) {
		if ( false === strpos( $item_xml, '<UUID>' ) ) {
			$uuid_tag = '<UUID>' . self::generate_ebay_uuid() . '</UUID>' . "\n";
			$item_xml = preg_replace( '/(<Item>\s*\n?)/', '$1' . $uuid_tag, $item_xml, 1 );
		}

		$xml = '<ErrorLanguage>en_US</ErrorLanguage>
<WarningLevel>High</WarningLevel>
' . $item_xml;

		return $this->trading_api_request( 'AddFixedPriceItem', $xml );
	}

	/**
	 * Revise a fixed-price listing.
	 *
	 * Required for anything with variations. eBay states plainly that ReviseItem
	 * does not support multiple-variation listings, and it does not report this
	 * as a failure — the variations are simply ignored while the rest of the
	 * revision goes through, so a seller sees prices update and new variations
	 * never appear.
	 *
	 * @param string $item_xml Item body including ItemID.
	 * @return array|WP_Error
	 */
	public function revise_fixed_price_item( $item_xml ) {
		$xml = '<ErrorLanguage>en_US</ErrorLanguage>
<WarningLevel>High</WarningLevel>
' . $item_xml;

		return $this->trading_api_request( 'ReviseFixedPriceItem', $xml );
	}

	public function revise_item( $item_xml ) {
		$xml = '<ErrorLanguage>en_US</ErrorLanguage>
<WarningLevel>High</WarningLevel>
' . $item_xml;
		return $this->trading_api_request( 'ReviseItem', $xml );
	}

	/**
	 * Fetch fulfillment (shipping) policies from eBay Account API.
	 *
	 * @param string $marketplace_id eBay marketplace ID, default EBAY_US.
	 * @return array|WP_Error List of fulfillment policies or error.
	 */
	public function get_fulfillment_policies( $marketplace_id = null ) {
		if ( null === $marketplace_id ) {
			$config = $this->get_marketplace_config();
			$marketplace_id = $config['marketplace_id'];
		}
		return $this->request( 'sell/account/v1/fulfillment_policy', 'GET', array(), array(
			'marketplace_id' => $marketplace_id,
		) );
	}

	/**
	 * Fetch return policies from eBay Account API.
	 *
	 * @param string $marketplace_id eBay marketplace ID, default EBAY_US.
	 * @return array|WP_Error List of return policies or error.
	 */
	public function get_return_policies( $marketplace_id = null ) {
		if ( null === $marketplace_id ) {
			$config = $this->get_marketplace_config();
			$marketplace_id = $config['marketplace_id'];
		}
		return $this->request( 'sell/account/v1/return_policy', 'GET', array(), array(
			'marketplace_id' => $marketplace_id,
		) );
	}

	/**
	 * Fetch payment policies from eBay Account API.
	 *
	 * @param string $marketplace_id eBay marketplace ID, default EBAY_US.
	 * @return array|WP_Error List of payment policies or error.
	 */
	public function get_payment_policies( $marketplace_id = null ) {
		if ( null === $marketplace_id ) {
			$config = $this->get_marketplace_config();
			$marketplace_id = $config['marketplace_id'];
		}
		return $this->request( 'sell/account/v1/payment_policy', 'GET', array(), array(
			'marketplace_id' => $marketplace_id,
		) );
	}

	// =========================================================================
	// Category Tree (Taxonomy API)
	// =========================================================================

	/**
	 * eBay marketplace ID → Taxonomy API category_tree_id mapping.
	 */
	const CATEGORY_TREE_IDS = array(
		'EBAY_US' => '0',
		'EBAY_GB' => '3',
		'EBAY_CA' => '2',
		'EBAY_AU' => '15',
		'EBAY_DE' => '77',
		'EBAY_FR' => '71',
		'EBAY_IT' => '101',
		'EBAY_ES' => '186',
	);

	/**
	 * Get top-level eBay categories (root children) from the Taxonomy API.
	 * Cached in a transient for 7 days since eBay's tree rarely changes.
	 *
	 * @return array|WP_Error Array of categories [{ id, name, leaf }] or error.
	 */
	public function get_category_tree_root() {
		$config  = $this->get_marketplace_config();
		$tree_id = self::CATEGORY_TREE_IDS[ $config['marketplace_id'] ] ?? '0';

		$transient_key = 'tcgiant_cat_tree_root_' . $tree_id;
		$cached = get_transient( $transient_key );
		if ( false !== $cached ) {
			return $cached;
		}

		$response = $this->request(
			'commerce/taxonomy/v1/category_tree/' . $tree_id,
			'GET',
			array(),
			array(),
			false
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$categories = array();
		if ( ! empty( $response['rootCategoryNode']['childCategoryTreeNodes'] ) ) {
			foreach ( $response['rootCategoryNode']['childCategoryTreeNodes'] as $node ) {
				$categories[] = array(
					'id'   => $node['category']['categoryId'] ?? '',
					'name' => $node['category']['categoryName'] ?? '',
					'leaf' => empty( $node['childCategoryTreeNodes'] ),
				);
			}
		}

		set_transient( $transient_key, $categories, 7 * DAY_IN_SECONDS );
		return $categories;
	}

	/**
	 * Get children of a specific eBay category via the Taxonomy API.
	 *
	 * @param string $category_id The parent category ID.
	 * @return array|WP_Error Array of categories [{ id, name, leaf }] or error.
	 */
	public function get_category_subtree( $category_id ) {
		$config  = $this->get_marketplace_config();
		$tree_id = self::CATEGORY_TREE_IDS[ $config['marketplace_id'] ] ?? '0';

		$transient_key = 'tcgiant_cat_sub_' . $tree_id . '_' . $category_id;
		$cached = get_transient( $transient_key );
		if ( false !== $cached ) {
			return $cached;
		}

		$response = $this->request(
			'commerce/taxonomy/v1/category_tree/' . $tree_id . '/get_category_subtree',
			'GET',
			array(),
			array( 'category_id' => $category_id ),
			false
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$categories = array();
		if ( ! empty( $response['categorySubtreeNode']['childCategoryTreeNodes'] ) ) {
			foreach ( $response['categorySubtreeNode']['childCategoryTreeNodes'] as $node ) {
				$categories[] = array(
					'id'   => $node['category']['categoryId'] ?? '',
					'name' => $node['category']['categoryName'] ?? '',
					'leaf' => empty( $node['childCategoryTreeNodes'] ),
				);
			}
		}

		set_transient( $transient_key, $categories, 7 * DAY_IN_SECONDS );
		return $categories;
	}

	/**
	 * eBay's Media API, which puts a picture on eBay Picture Services (EPS)
	 * since eBay decommissioned the Trading call UploadSiteHostedPictures
	 * (3.49.2): createImageFromFile is this with create_image_from_file
	 * after it, and getImage this with the image's ID.
	 */
	const MEDIA_IMAGE_URL = 'https://apim.ebay.com/commerce/media/v1_beta/image/';

	/**
	 * The Content-Type a picture file is sent with, by its file name's
	 * extension: the formats createImageFromFile takes (JPG, GIF, PNG, BMP,
	 * TIFF, AVIF, HEIC, WEBP). Any other goes as application/octet-stream,
	 * for eBay to judge.
	 */
	const MEDIA_TYPES = array(
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'jpe'  => 'image/jpeg',
		'gif'  => 'image/gif',
		'png'  => 'image/png',
		'bmp'  => 'image/bmp',
		'tif'  => 'image/tiff',
		'tiff' => 'image/tiff',
		'avif' => 'image/avif',
		'heic' => 'image/heic',
		'webp' => 'image/webp',
	);

	/**
	 * When eBay removes the picture the last upload_picture() put on eBay if
	 * no listing uses it by then - the Media API's expirationDate - as a
	 * Unix time; 0 when eBay did not say, or the upload did not succeed
	 * (3.49.2). TCGiant_Sync_Exporter::eps_picture_url() keeps its cached
	 * copy no longer than this.
	 *
	 * @var int
	 */
	private $picture_expires = 0;

	/**
	 * When eBay removes the picture the last upload_picture() put on eBay if
	 * no listing uses it by then, as a Unix time; 0 when not known.
	 *
	 * @return int
	 */
	public function picture_expires() {
		return $this->picture_expires;
	}

	/**
	 * Upload an image to eBay Picture Services (EPS) and return its eBay URL.
	 *
	 * Listings normally reference PictureURL values pointing back at the
	 * WooCommerce site, which requires eBay's fetcher to reach it. That fails
	 * on password-protected sites and behind Cloudflare bot protection, and
	 * breaks retroactively whenever the domain changes. Hosting the picture
	 * on eBay removes that dependency entirely.
	 *
	 * Through the Media API's createImageFromFile (3.49.2): eBay
	 * decommissioned the Trading call UploadSiteHostedPictures, which this
	 * used until then (30 September 2026, by eBay's API Deprecation Status
	 * page), and by 28 October answered it with HTTP 404. The picture
	 * goes as the one part of a multipart/form-data body, named "image",
	 * with the user's token as a Bearer token; eBay answers 201 with the
	 * picture's address (imageUrl), the EPS address a listing's PictureURL
	 * takes as before, and when it removes the picture if no listing uses it
	 * (expirationDate, picture_expires()). An answer without the address
	 * is read again with getImage, the Location eBay gave: one call more.
	 * Neither is a Trading call, but each request is counted against the
	 * day's calls as UploadSiteHostedPictures was (fix round 1): the Media
	 * API's limits are the app's, shared by every shop, and the site's own
	 * allowance is what keeps one shop from spending them. Neither follows a
	 * redirect, so the token goes nowhere but apim.ebay.com. A refusal is
	 * coded as before (upload_refusal()); getImage's never lasts, as eBay
	 * has already taken the picture. An expired token is not refreshed and
	 * tried again here, as request() does not.
	 *
	 * Never asked for from a staging copy, which puts nothing on eBay: the
	 * exporter decides the photo there without it (TCGiant_Sync_Exporter::
	 * eps_picture_url()), and a call that came here would be refused below.
	 *
	 * @param string $file_path Absolute path to a local image file.
	 * @param string $name      Not used since 3.49.2: the Media API takes no
	 *                          picture name. Kept for callers.
	 * @return string|WP_Error The picture's EPS URL on success.
	 */
	public function upload_picture( $file_path, $name = '' ) {
		$this->picture_expires = 0;

		// Uploading puts a picture into the seller's eBay account. First, so a
		// staging copy does not read the file or spend a token refresh on it.
		// The exporter does not ask on a copy at all: it decides the photo as
		// one eBay would not take (TCGiant_Sync_Exporter::eps_picture_url()) -
		// with the setting on and no photo on eBay, the listing's photos all go
		// as their addresses on the site; beside a photo already on eBay, a new
		// listing goes without it and a revise keeps the listing's own.
		$blocked = $this->blocked_write( 'createImageFromFile' );
		if ( $blocked ) {
			return $blocked;
		}

		if ( ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
			return new WP_Error( 'file_missing', __( 'Image file could not be read.', 'tcgiant-sync' ) );
		}

		$token = TCGiant_Sync_OAuth::instance()->get_access_token();
		if ( ! $token ) {
			return new WP_Error( 'no_token', __( 'No valid eBay token.', 'tcgiant-sync' ) );
		}

		// The upload is one of the day's calls (fix round 1), and the listing
		// call that follows it another: neither goes once the day's calls are
		// spent.
		if ( $this->is_daily_budget_exhausted() ) {
			return new WP_Error( 'rate_limited', 'Daily API call budget exhausted.' );
		}

		// Read before anything is sent: a file gone since the check above is
		// no file, not an empty picture for eBay to refuse (fix round 1).
		$bytes = file_get_contents( $file_path );
		if ( false === $bytes ) {
			return new WP_Error( 'file_missing', __( 'Image file could not be read.', 'tcgiant-sync' ) );
		}

		$file     = basename( (string) $file_path );
		$type     = self::MEDIA_TYPES[ strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) ) ] ?? 'application/octet-stream';
		$boundary = 'TCGIANT' . wp_generate_password( 16, false );

		// One part, the picture, as the form field "image", with its file name
		// (kept out of the header's quoting) and its type.
		$eol  = "\r\n";
		$body = '--' . $boundary . $eol
			. 'Content-Disposition: form-data; name="image"; filename="' . str_replace( array( '"', '\\', "\r", "\n" ), '', $file ) . '"' . $eol
			. 'Content-Type: ' . $type . $eol . $eol
			. $bytes . $eol
			. '--' . $boundary . '--' . $eol;

		$response = $this->request_with_retry( self::MEDIA_IMAGE_URL . 'create_image_from_file', array(
			'method'      => 'POST',
			'headers'     => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
				'Accept'        => 'application/json',
			),
			'body'        => $body,
			'timeout'     => 60,
			'redirection' => 0,
		), true );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		list( $code, $answer ) = self::media_answer( $response );
		if ( $code < 200 || $code > 299 ) {
			return self::upload_refusal( (array) $answer, $code );
		}

		// Made, but its address not given: getImage, by the image's ID in
		// the Location eBay gave, answers with the same fields.
		$url = self::scalar_value( $answer['imageUrl'] ?? '' );
		if ( '' === $url ) {
			$location = wp_remote_retrieve_header( $response, 'location' );
			$location = is_array( $location ) ? (string) reset( $location ) : (string) $location;
			if ( preg_match( '#^(?:https://apim\.ebay\.com)?/commerce/media/v1_beta/image/([^/?\#\s]+)$#', $location, $image ) ) {
				$response = $this->media_image( $image[1], $token );
				if ( is_wp_error( $response ) ) {
					return $response;
				}

				// eBay has the picture already: whatever getImage answers is
				// not a refusal of it, and never lasts (fix round 1).
				list( $code, $answer ) = self::media_answer( $response );
				if ( $code < 200 || $code > 299 ) {
					return self::upload_refusal( (array) $answer, $code, false );
				}
				$url = self::scalar_value( $answer['imageUrl'] ?? '' );
			}
		}

		if ( '' === $url ) {
			return null === $answer
				? new WP_Error( 'upload_unavailable', 'eBay\'s answer to the picture upload could not be read.' )
				: new WP_Error( 'no_url', 'eBay did not return a picture URL.' );
		}

		// Past microseconds PHP 7.4's strtotime() reads no date at all; PHP 8
		// does (fix round 1).
		$expires = strtotime( (string) preg_replace( '/(\.\d{6})\d+/', '$1', self::scalar_value( $answer['expirationDate'] ?? '' ) ) );
		if ( false !== $expires && $expires > 0 ) {
			$this->picture_expires = (int) $expires;
		}

		return $url;
	}

	/**
	 * getImage for an image createImageFromFile made (3.49.2): a call of the
	 * day's like any other (fix round 1) - the budget asked first, counted
	 * each time it is sent - with the same Bearer token, following no
	 * redirect.
	 *
	 * @param string $id    The image's ID, as eBay wrote it in the Location.
	 * @param string $token The user token.
	 * @return array|WP_Error
	 */
	private function media_image( $id, $token ) {
		if ( $this->is_daily_budget_exhausted() ) {
			return new WP_Error( 'rate_limited', 'Daily API call budget exhausted.' );
		}

		return $this->request_with_retry( self::MEDIA_IMAGE_URL . $id, array(
			'method'      => 'GET',
			'headers'     => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
			),
			'timeout'     => 30,
			'redirection' => 0,
		), true );
	}

	/**
	 * A Media API answer's HTTP status and its JSON, decoded; null for a body
	 * that is not JSON (3.49.2).
	 *
	 * @param array $response wp_remote_request()'s answer.
	 * @return array{0:int,1:array|null}
	 */
	private static function media_answer( $response ) {
		$answer = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return array( (int) wp_remote_retrieve_response_code( $response ), is_array( $answer ) ? $answer : null );
	}

	/**
	 * The error for an upload eBay refused, coded by what it was refused for,
	 * so the exporter and a relist read it as they always have
	 * (TCGiant_Sync_Exporter::LASTING_UPLOAD_REFUSALS).
	 *
	 * With an HTTP status, or eBay's REST errors ({"errors": [...]}), it is
	 * an answer of the Media API's (3.49.2, media_refusal()). Without, it is
	 * an answer of the Trading call UploadSiteHostedPictures, which
	 * upload_picture() used until then, and is coded as it was (3.32.1 fix
	 * round 2): in its first error's words, 'rate_limited', its call limit
	 * (518, 10007, or said in words), and 'no_token', a token it will not
	 * take - each as trading_api_request() says them; 'upload_unavailable', a
	 * failure on eBay's side (every error a SystemError); otherwise
	 * 'upload_failed', the picture itself refused. Until then every one was
	 * 'upload_failed', which a relist takes for a refusal that lasts until
	 * the photo changes.
	 *
	 * @param array    $parsed  eBay's answer, decoded.
	 * @param int|null $status  The Media API's HTTP status; null for a Trading answer.
	 * @param bool     $picture Whether the answer is to the picture itself
	 *                          (createImageFromFile); false for getImage, whose
	 *                          refusals never last (3.49.2 fix round 1).
	 * @return WP_Error
	 */
	public static function upload_refusal( array $parsed, $status = null, $picture = true ) {
		if ( null !== $status || isset( $parsed['errors'] ) ) {
			return self::media_refusal( $parsed, (int) $status, (bool) $picture );
		}

		$errors = $parsed['Errors'] ?? array();
		$errors = is_array( $errors ) ? ( isset( $errors[0] ) ? $errors : array( $errors ) ) : array();
		$first  = is_array( $errors[0] ?? null ) ? $errors[0] : array();
		$msg    = $first['LongMessage'] ?? $first['ShortMessage'] ?? 'Unknown upload error';
		$msg    = is_string( $msg ) ? $msg : 'Picture upload failed.';

		$codes  = array();
		$words  = '';
		$system = (bool) $errors;
		foreach ( $errors as $error ) {
			$error   = is_array( $error ) ? $error : array();
			$codes[] = self::scalar_value( $error['ErrorCode'] ?? '' );
			$words  .= ' ' . strtolower( self::scalar_value( $error['LongMessage'] ?? '' ) . ' ' . self::scalar_value( $error['ShortMessage'] ?? '' ) );
			if ( 'SystemError' !== self::scalar_value( $error['ErrorClassification'] ?? '' ) ) {
				$system = false;
			}
		}

		if ( array_intersect( $codes, array( '518', '10007' ) ) || false !== strpos( $words, 'call limit' ) || false !== strpos( $words, 'rate limit' ) || false !== strpos( $words, 'limit exceeded' ) || false !== strpos( $words, 'quota exceeded' ) ) {
			$code = 'rate_limited';
		} elseif ( array_intersect( $codes, array( '21916013', '21917053', '21916017', '21917054', '21916984', '931', '932', '16110', '17470' ) ) || false !== strpos( $words, 'token' ) ) {
			$code = 'no_token';
		} else {
			$code = $system ? 'upload_unavailable' : 'upload_failed';
		}

		return new WP_Error( $code, $msg, $parsed );
	}

	/**
	 * HTTP statuses that refuse what was sent - its size (413), its type
	 * (415), its content (400, 422) - rather than say a limit; a limit said
	 * in words under one of them is not read as eBay's call limit (3.49.2 fix
	 * round 1).
	 */
	const MEDIA_CONTENT_STATUSES = array( 400, 413, 415, 422 );

	/**
	 * The error for a Media API answer that is not a picture (3.49.2), in
	 * eBay's words - its first error's longMessage, else its message - coded
	 * as upload_refusal() codes a Trading answer:
	 *
	 * - 'rate_limited': HTTP 429 (request_with_retry() gives that one before
	 *   it comes here) or eBay's "Too many requests" (errorId 2001), at any
	 *   status; or a limit said in words, at a status that does not refuse
	 *   the content (not MEDIA_CONTENT_STATUSES), on the upload only;
	 * - 'no_token': HTTP 401 or 403 - eBay not taking the token, or the token
	 *   not carrying the permission - with what to do;
	 * - 'upload_failed', the picture itself refused, which a relist
	 *   remembers until the photo changes - only for the upload, never for
	 *   getImage (eBay has the picture by then): HTTP 413, 415 or 422,
	 *   whatever the body; HTTP 400 with an error of the Media API's own
	 *   about the picture - errorId 190000-190999 or domain API_MEDIA, not
	 *   category APPLICATION (eBay's own fault) - such as 190203, an image
	 *   format eBay does not take (fix round 1: any 400 with errors was);
	 * - 'upload_unavailable': anything else - HTTP 5xx, any other 400, an
	 *   answer that could not be read, a redirect (none is followed), a
	 *   status eBay's documentation does not give - none of them about the
	 *   picture itself, so tried again later.
	 *
	 * @param array $answer  eBay's answer, decoded; empty when it could not be.
	 * @param int   $status  HTTP status.
	 * @param bool  $picture Whether the answer is to the upload itself.
	 * @return WP_Error
	 */
	private static function media_refusal( array $answer, $status, $picture = true ) {
		$errors = array();
		foreach ( (array) ( $answer['errors'] ?? array() ) as $error ) {
			if ( is_array( $error ) ) {
				$errors[] = $error;
			}
		}

		$ids   = array();
		$words = '';
		$media = false;
		foreach ( $errors as $error ) {
			$id     = self::scalar_value( $error['errorId'] ?? '' );
			$ids[]  = $id;
			$words .= ' ' . strtolower( self::scalar_value( $error['longMessage'] ?? '' ) . ' ' . self::scalar_value( $error['message'] ?? '' ) );
			if ( ( ( ctype_digit( $id ) && (int) $id >= 190000 && (int) $id <= 190999 ) || 'API_MEDIA' === self::scalar_value( $error['domain'] ?? '' ) )
				&& 'APPLICATION' !== self::scalar_value( $error['category'] ?? '' ) ) {
				$media = true;
			}
		}

		$said = '';
		if ( $errors ) {
			$said = self::scalar_value( $errors[0]['longMessage'] ?? '' );
			if ( '' === $said ) {
				$said = self::scalar_value( $errors[0]['message'] ?? '' );
			}
		}

		$content = in_array( $status, self::MEDIA_CONTENT_STATUSES, true );
		$limited = false;
		if ( $picture && ! $content ) {
			foreach ( array( 'too many requests', 'request limit', 'call limit', 'rate limit', 'quota', 'throttl' ) as $limit ) {
				if ( false !== strpos( $words, $limit ) ) {
					$limited = true;
				}
			}
		}

		if ( 429 === $status || in_array( '2001', $ids, true ) || $limited ) {
			$code = 'rate_limited';
		} elseif ( 401 === $status || 403 === $status ) {
			$code = 'no_token';
		} elseif ( $picture && $content && ( 400 !== $status || $media ) ) {
			$code = 'upload_failed';
		} else {
			$code = 'upload_unavailable';
		}

		if ( '' === $said ) {
			$said = $status > 0
				/* translators: %d: an HTTP status code, e.g. 500 */
				? sprintf( __( 'eBay\'s picture service answered HTTP %d', 'tcgiant-sync' ), $status )
				: __( 'eBay\'s picture service gave no answer that could be read', 'tcgiant-sync' );
		}
		if ( 'no_token' === $code ) {
			$said = rtrim( $said, '. ' ) . '. ' . __( 'If this site\'s eBay connection is missing the permission to upload pictures, reconnect eBay on the Settings screen.', 'tcgiant-sync' );
		}

		return new WP_Error( $code, $said, array_merge( $answer, array( 'status' => $status ) ) );
	}

	/**
	 * Get the item aspects (item specifics) eBay defines for a category.
	 *
	 * eBay rejects or downranks listings that omit an aspect marked REQUIRED,
	 * and until now the exporter sent whatever specifics a product happened to
	 * carry with no idea which were mandatory. This is the Taxonomy API
	 * equivalent of the Trading API's GetCategorySpecifics.
	 *
	 * Cached for 7 days — eBay's aspect definitions change rarely, and this is
	 * consulted on every product edit screen.
	 *
	 * @param string $category_id eBay leaf category ID.
	 * @return array|WP_Error List of aspects, each with name/required/cardinality/values.
	 */
	public function get_category_aspects( $category_id ) {
		$config = $this->get_marketplace_config();

		return $this->get_category_aspects_in_tree( $category_id, self::CATEGORY_TREE_IDS[ $config['marketplace_id'] ] ?? '0' );
	}

	/**
	 * The same, in a category tree named here (3.28.9): eBay Motors' is 100
	 * (TCGiant_Sync_Motors::TREE). Cached by tree and category, so the same
	 * ID in two trees is two entries and can never be read for the other.
	 *
	 * @param string $category_id eBay leaf category ID.
	 * @param string $tree_id     Taxonomy API category_tree_id.
	 * @return array|WP_Error
	 */
	public function get_category_aspects_in_tree( $category_id, $tree_id ) {
		$category_id = trim( (string) $category_id );
		$tree_id     = (string) $tree_id;
		if ( '' === $category_id ) {
			return new WP_Error( 'no_category', __( 'No eBay category set.', 'tcgiant-sync' ) );
		}

		$transient_key = 'tcgiant_aspects_' . $tree_id . '_' . $category_id;
		$cached = get_transient( $transient_key );
		if ( false !== $cached ) {
			return $cached;
		}

		// Inside cached_only() (3.34.0): eBay is not asked.
		if ( $this->cache_only > 0 ) {
			$this->cache_misses++;
			return new WP_Error( 'not_cached', __( 'The item specifics eBay defines for this category are not kept on this site yet.', 'tcgiant-sync' ) );
		}

		$response = $this->request(
			'commerce/taxonomy/v1/category_tree/' . $tree_id . '/get_item_aspects_for_category',
			'GET',
			array(),
			array( 'category_id' => $category_id ),
			// Logged. This passed false, so a failed lookup left no trace and was
			// indistinguishable from 'nothing required' - which is how a merchant
			// came to hear about a missing aspect from eBay instead of from us.
			true
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$aspects = array();
		foreach ( $response['aspects'] ?? array() as $aspect ) {
			$constraint = $aspect['aspectConstraint'] ?? array();

			// Suggested values, where eBay provides a closed or guided list.
			$values = array();
			foreach ( $aspect['aspectValues'] ?? array() as $value ) {
				if ( ! empty( $value['localizedValue'] ) ) {
					$values[] = $value['localizedValue'];
				}
			}

			$aspects[] = array(
				'name'        => $aspect['localizedAspectName'] ?? '',
				'required'    => ! empty( $constraint['aspectRequired'] ),
				'multi'       => ( 'MULTI' === ( $constraint['itemToAspectCardinality'] ?? '' ) ),
				'mode'        => $constraint['aspectMode'] ?? 'FREE_TEXT',
				'selection'   => $constraint['aspectUsage'] ?? '',
				'values'      => $values,
			);
		}

		set_transient( $transient_key, $aspects, 7 * DAY_IN_SECONDS );
		return $aspects;
	}

	/**
	 * Get condition policies for a category via the Metadata API.
	 *
	 * Returns the full condition descriptor schema including valid
	 * conditionDescriptorIds and conditionDescriptorValueIds.
	 *
	 * Nothing in the plugin calls this: eBay Motors' conditions are read with
	 * get_condition_policies_for(), and the condition lists are the plugin's
	 * own (TCGiant_Sync_Catalog::CONDITIONS). Its filter is eBay's own since
	 * 3.29.2 - "filter=categoryIds:{100|101|102}", URL-encoded, as the
	 * Metadata reference has it for getItemConditionPolicies - where it sent
	 * categoryId:{...}, not encoded.
	 *
	 * @param string $category_id eBay category ID.
	 * @return array|WP_Error Parsed JSON response or error.
	 */
	public function get_condition_policies( $category_id ) {
		$config = $this->get_marketplace_config();
		$marketplace_id = $config['marketplace_id'];

		return $this->request(
			'sell/metadata/v1/marketplace/' . $marketplace_id . '/get_item_condition_policies',
			'GET',
			array(),
			array( 'filter' => rawurlencode( 'categoryIds:{' . (string) $category_id . '}' ) )
		);
	}

	/**
	 * The item conditions eBay takes in one category of a marketplace named
	 * here (3.28.9): Metadata getItemConditionPolicies, as eBay documents it -
	 * "filter=categoryIds:{100|101|102}", URL-encoded. For eBay Motors the
	 * marketplace is EBAY_MOTORS_US, as eBay's Metadata reference says for
	 * its Motors calls ("To return policy information for eBay US Motors
	 * categories, specify marketplace_id as EBAY_MOTORS_US"). Not logged as
	 * an error here: the caller says what it means for the push.
	 *
	 * @param string $category_id    eBay category ID.
	 * @param string $marketplace_id e.g. EBAY_MOTORS_US.
	 * @return array|WP_Error eBay's answer.
	 */
	public function get_condition_policies_for( $category_id, $marketplace_id ) {
		return $this->request(
			'sell/metadata/v1/marketplace/' . rawurlencode( (string) $marketplace_id ) . '/get_item_condition_policies',
			'GET',
			array(),
			array( 'filter' => rawurlencode( 'categoryIds:{' . (string) $category_id . '}' ) ),
			false
		);
	}

	/**
	 * One category's own node in a category tree (3.28.9): Taxonomy
	 * getCategorySubtree, which eBay answers with 62005 ("The specified
	 * category ID does not belong to the specified category tree") for a
	 * category of another tree. For a leaf the answer is the node alone; its
	 * parent's ID is read from parentCategoryTreeNodeHref, which eBay gives
	 * for every node but the root. Not cached and not logged as an error
	 * here: TCGiant_Sync_Motors keeps what it learns.
	 *
	 * @param string $category_id eBay category ID.
	 * @param string $tree_id     Taxonomy category_tree_id.
	 * @return array|WP_Error id, name, leaf, level, parent ('' at the top).
	 */
	public function get_category_node( $category_id, $tree_id ) {
		$response = $this->request(
			'commerce/taxonomy/v1/category_tree/' . rawurlencode( (string) $tree_id ) . '/get_category_subtree',
			'GET',
			array(),
			array( 'category_id' => rawurlencode( (string) $category_id ) ),
			false
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$node   = is_array( $response['categorySubtreeNode'] ?? null ) ? $response['categorySubtreeNode'] : array();
		$parent = '';
		if ( is_string( $node['parentCategoryTreeNodeHref'] ?? null ) && preg_match( '/[?&]category_id=(\d+)/', $node['parentCategoryTreeNodeHref'], $m ) ) {
			$parent = $m[1];
		}

		return array(
			'id'     => (string) ( $node['category']['categoryId'] ?? '' ),
			'name'   => (string) ( $node['category']['categoryName'] ?? '' ),
			'leaf'   => ! empty( $node['leafCategoryTreeNode'] ),
			'level'  => (int) ( $node['categoryTreeNodeLevel'] ?? 0 ),
			'parent' => $parent,
		);
	}

	/**
	 * The children of a category in a category tree named here (3.28.9), for
	 * the category browser's eBay Motors entry: as get_category_subtree(),
	 * cached by tree as it is.
	 *
	 * @param string $category_id The parent category ID.
	 * @param string $tree_id     Taxonomy category_tree_id.
	 * @return array|WP_Error Array of categories [{ id, name, leaf }] or error.
	 */
	public function get_category_children_in_tree( $category_id, $tree_id ) {
		$tree_id       = (string) $tree_id;
		$transient_key = 'tcgiant_cat_sub_' . $tree_id . '_' . $category_id;
		$cached        = get_transient( $transient_key );
		if ( false !== $cached ) {
			return $cached;
		}

		$response = $this->request(
			'commerce/taxonomy/v1/category_tree/' . rawurlencode( $tree_id ) . '/get_category_subtree',
			'GET',
			array(),
			array( 'category_id' => rawurlencode( (string) $category_id ) ),
			false
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$categories = array();
		foreach ( (array) ( $response['categorySubtreeNode']['childCategoryTreeNodes'] ?? array() ) as $node ) {
			$categories[] = array(
				'id'   => $node['category']['categoryId'] ?? '',
				'name' => $node['category']['categoryName'] ?? '',
				'leaf' => empty( $node['childCategoryTreeNodes'] ),
			);
		}

		set_transient( $transient_key, $categories, 7 * DAY_IN_SECONDS );
		return $categories;
	}

	/**
	 * Category suggestions in a category tree named here, with each one's
	 * ancestors by ID (3.28.9): Taxonomy getCategorySuggestions, whose
	 * categoryTreeNodeAncestors eBay documents as "An ordered list of
	 * category references that describes the location of the suggested
	 * category in the specified category tree". The query is URL-encoded,
	 * so a name with "&" in it is asked for whole.
	 *
	 * @param string $query   Keywords: a title, or a category's name.
	 * @param string $tree_id Taxonomy category_tree_id.
	 * @return array|WP_Error Up to 10 of: id, name (the path, root first, joined by " > "), ancestors (IDs, nearest first).
	 */
	public function get_category_suggestions_in_tree( $query, $tree_id ) {
		$response = $this->request(
			'commerce/taxonomy/v1/category_tree/' . rawurlencode( (string) $tree_id ) . '/get_category_suggestions',
			'GET',
			array(),
			array( 'q' => rawurlencode( (string) $query ) ),
			false
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$out = array();
		foreach ( (array) ( $response['categorySuggestions'] ?? array() ) as $s ) {
			$id = (string) ( $s['category']['categoryId'] ?? '' );
			if ( '' === $id ) {
				continue;
			}
			$path      = array();
			$ancestors = array();
			foreach ( (array) ( $s['categoryTreeNodeAncestors'] ?? array() ) as $a ) {
				$ancestors[] = (string) ( $a['categoryId'] ?? '' );
				$path[]      = (string) ( $a['categoryName'] ?? '' );
			}
			$path   = array_reverse( $path );
			$path[] = (string) ( $s['category']['categoryName'] ?? '' );
			$out[]  = array(
				'id'        => $id,
				'name'      => implode( ' > ', array_filter( $path, function ( $p ) { return '' !== $p; } ) ),
				'ancestors' => $ancestors,
			);
			if ( count( $out ) >= 10 ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Get suggested categories for a query string (product title) via the Taxonomy API.
	 *
	 * Uses the getCategorySuggestions endpoint to return leaf-level categories
	 * that eBay thinks are the best match for the given title.
	 *
	 * The title is URL-encoded (3.29.2), as get_category_suggestions_in_tree()
	 * encodes its query: add_query_arg() puts a value into the URL as it is
	 * given, so a title with "&", "#", "+" or "%" in it was cut there or read
	 * as other words, and eBay suggested categories for those.
	 *
	 * @param string $title The product title to find categories for.
	 * @return array|WP_Error Array of suggestions [{ id, name }] or error.
	 */
	public function get_suggested_categories( $title ) {
		$config  = $this->get_marketplace_config();
		$tree_id = self::CATEGORY_TREE_IDS[ $config['marketplace_id'] ] ?? '0';

		$response = $this->request(
			'commerce/taxonomy/v1/category_tree/' . $tree_id . '/get_category_suggestions',
			'GET',
			array(),
			array( 'q' => rawurlencode( (string) $title ) ),
			false
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$suggestions = array();
		if ( ! empty( $response['categorySuggestions'] ) ) {
			foreach ( $response['categorySuggestions'] as $s ) {
				$cat = $s['category'] ?? array();
				if ( empty( $cat['categoryId'] ) ) {
					continue;
				}
				// Build the full path name from ancestors if available.
				$name = $cat['categoryName'] ?? '';
				if ( ! empty( $s['categoryTreeNodeAncestors'] ) ) {
					$ancestors = array_reverse( $s['categoryTreeNodeAncestors'] );
					$path      = array();
					foreach ( $ancestors as $a ) {
						$path[] = $a['categoryName'] ?? '';
					}
					$path[] = $name;
					$name   = implode( ' > ', array_filter( $path ) );
				}
				$suggestions[] = array(
					'id'   => $cat['categoryId'],
					'name' => $name,
				);
				if ( count( $suggestions ) >= 5 ) {
					break;
				}
			}
		}

		return $suggestions;
	}
}
