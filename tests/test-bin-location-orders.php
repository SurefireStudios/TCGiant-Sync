<?php
/**
 * Harness: the bin a sold product is picked from, on WooCommerce's order
 * screen (3.53.0).
 *
 * A shop asked for the bin under each sold item on the order screen, beside
 * the SKU. Its bins are kept in another plugin's field, not in TCGiant's own
 * BIN field (_bin_location), so Settings says which field holds them:
 *
 * - "Bin Location Field": the fields it offers (one query, kept an hour,
 *   only when Settings is drawn), saving it, and a typed key's rule;
 * - each new product line of an order is given the bin at the sale
 *   (_tcgiant_bin_location), the variation's own before its product's, on
 *   each way a line is made this world can drive - checkout, an eBay order
 *   imported (TCGiant_Sync_Orders' own line), the admin's Add product(s),
 *   the REST API - and nothing is saved twice;
 * - the order screen prints "Bin location: %s", escaped, or for a line
 *   without one the product's now, "Bin location (now): %s";
 * - nothing of it reaches a customer;
 * - the plugin's own item meta is hidden there, and an eBay order's
 *   _ebay_item_id reads "eBay item number";
 * - the Listings screen's Sold view shows each product's bin.
 *
 * Loaded for real: WordPress's hooks and escaping (tests/wordpress),
 * TCGiant_Sync_Bin_Location, and TCGiant_Sync_Orders' line for an eBay order.
 * WooCommerce's order items are played in WC_Data::save()'s order: the
 * woocommerce_before_order_item_object_save action, then the item and its
 * meta written. The Settings screen and its saves run in
 * support/bin-location-settings.php (the admin class and the Settings view,
 * for real), and the list's query and the Sold view on SQLite in
 * support/bin-location-sold.php. Nothing here reaches eBay.
 *
 * @package TCGiant_Sync
 */

$ROOT = dirname( __DIR__ );
$pass = 0;
$fail = 0;

function check( $label, $got, $want ) {
	global $pass, $fail;
	$ok = ( $got === $want );
	if ( $ok ) { $pass++; } else { $fail++; }
	printf( "  %s  %-104s got %s\n", $ok ? 'PASS' : 'FAIL', $label, substr( str_replace( "\n", ' ', var_export( $got, true ) ), 0, 160 ) );
	if ( ! $ok ) {
		printf( "        want %s\n", substr( str_replace( "\n", ' ', var_export( $want, true ) ), 0, 400 ) );
	}
}

define( 'ABSPATH', $ROOT . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'TCGIANT_SYNC_PATH', $ROOT . '/' );

// --- WordPress ------------------------------------------------------------------

$GLOBALS['OPTIONS']    = array();
$GLOBALS['TRANSIENTS'] = array();
$GLOBALS['TTL']        = array();
$GLOBALS['META']       = array();   // post ID => key => value, as get_post_meta() gives it back.
$GLOBALS['IS_ADMIN']   = true;

function __( $text, $domain = null ) { return $text; }
function _n( $one, $many, $n, $domain = null ) { return 1 === (int) $n ? $one : $many; }
function number_format_i18n( $n ) { return number_format( (float) $n ); }
function get_option( $name, $default = false ) {
	if ( 'blog_charset' === $name ) {
		return 'UTF-8';
	}
	return array_key_exists( $name, $GLOBALS['OPTIONS'] ) ? $GLOBALS['OPTIONS'][ $name ] : $default;
}
function get_transient( $name ) { return $GLOBALS['TRANSIENTS'][ $name ] ?? false; }
function set_transient( $name, $value, $ttl = 0 ) { $GLOBALS['TRANSIENTS'][ $name ] = $value; $GLOBALS['TTL'][ $name ] = $ttl; return true; }
function is_admin() { return (bool) $GLOBALS['IS_ADMIN']; }
function get_post_meta( $id, $key = '', $single = false ) {
	if ( ! empty( $GLOBALS['META_THROWS'][ (int) $id ] ) ) {
		throw new RuntimeException( 'the database went away' );
	}
	$value = $GLOBALS['META'][ (int) $id ][ $key ] ?? null;
	if ( null === $value ) {
		return $single ? '' : array();
	}
	return $single ? $value : array( $value );
}

require $ROOT . '/tests/wordpress/plugin.php';
require $ROOT . '/tests/wordpress/kses.php';
require $ROOT . '/tests/wordpress/utf8.php';
require $ROOT . '/tests/wordpress/compat-utf8.php';
require $ROOT . '/tests/wordpress/escaping.php';

/** The database: an eBay order line's product, by its listing; the list's query, counted. */
class Bin_Orders_DB {
	public $postmeta = 'wp_postmeta';
	public $posts    = 'wp_posts';
	public $prefix   = 'wp_';
	public $queries  = array();
	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ] ?? '';
			return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, $sql );
	}
	public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }
	public function get_var( $sql ) {
		$this->queries[] = $sql;
		if ( preg_match( "/meta_key = '_ebay_item_id' AND meta_value = '([^']*)'/", $sql, $m ) ) {
			foreach ( $GLOBALS['META'] as $id => $meta ) {
				if ( isset( $meta['_ebay_item_id'] ) && (string) $meta['_ebay_item_id'] === $m[1] ) {
					return (string) $id;
				}
			}
		}
		return null;
	}
	public function get_results( $sql, $output = null ) {
		$this->queries[] = $sql;
		return array_map( function ( $row ) { return (object) $row; }, $GLOBALS['BIN_ROWS'] ?? array() );
	}
}
$GLOBALS['wpdb'] = new Bin_Orders_DB();

// --- the plugin, around what is loaded ------------------------------------------

class TCGiant_Sync_Logger {
	public static $lines = array();
	public static function log( $message, $level = 'info' ) { self::$lines[] = array( $level, $message ); }
	public static function warning( $message ) { self::log( $message, 'warning' ); }
	public static function error( $message ) { self::log( $message, 'error' ); }
}
class TCGiant_Sync_Inventory {
	public static $marked = array();
	public static function mark_ebay_origin( $product_id ) { self::$marked[] = (int) $product_id; }
}

// --- WooCommerce ----------------------------------------------------------------

class WC_Product {
	private $id;
	private $type;
	private $parent;
	private $sku;
	public function __construct( $id, $type = 'simple', $parent = 0, $sku = '' ) { $this->id = $id; $this->type = $type; $this->parent = $parent; $this->sku = $sku; }
	public function get_id() { return $this->id; }
	public function get_parent_id() { return $this->parent; }
	public function is_type( $type ) { return $type === $this->type; }
	public function get_name() { return 'Product ' . $this->id; }
	public function get_sku() { return $this->sku; }
}
function wc_get_product( $id ) { return $GLOBALS['PRODUCTS'][ (int) $id ] ?? false; }

$GLOBALS['NEXT_ITEM_ID']  = 7000;
$GLOBALS['NEXT_META_ID']  = 90000;
$GLOBALS['NEXT_ORDER_ID'] = 300;
$GLOBALS['ITEM_TABLE']    = array();   // item ID => its meta as written.
$GLOBALS['META_SAVES']    = array();   // items whose meta was saved on its own.

/**
 * WooCommerce's WC_Order_Item, as far as its meta and its save go. save() is
 * WC_Data::save(): the before-save action, then the data store's create() or
 * update(), which writes the item's meta with it.
 */
class WC_Order_Item {
	protected $id       = 0;
	protected $order_id = 0;
	protected $meta     = array();
	public $saves       = 0;
	public function get_id() { return $this->id; }
	public function get_type() { return 'line_item'; }
	public function is_type( $type ) { return $type === $this->get_type(); }
	public function set_order_id( $id ) { $this->order_id = (int) $id; }
	public function get_order_id() { return $this->order_id; }
	public function get_meta( $key = '', $single = true ) {
		foreach ( $this->meta as $m ) {
			if ( $m->key === $key ) {
				return $m->value;
			}
		}
		return '';
	}
	public function add_meta_data( $key, $value, $unique = false ) {
		if ( $unique ) {
			$this->delete_meta_data( $key );
		}
		$this->meta[] = (object) array( 'id' => null, 'key' => $key, 'value' => $value );
	}
	public function update_meta_data( $key, $value ) {
		foreach ( $this->meta as $m ) {
			if ( $m->key === $key ) {
				$m->value = $value;
				return;
			}
		}
		$this->add_meta_data( $key, $value );
	}
	public function delete_meta_data( $key ) {
		$this->meta = array_values( array_filter( $this->meta, function ( $m ) use ( $key ) { return $m->key !== $key; } ) );
	}
	public function save() {
		do_action( 'woocommerce_before_order_item_object_save', $this, null );
		$this->saves++;
		if ( ! $this->id ) {
			$this->id = ++$GLOBALS['NEXT_ITEM_ID'];
		}
		$this->write_meta();
		do_action( 'woocommerce_after_order_item_object_save', $this, null );
		return $this->id;
	}
	public function save_meta_data() {
		$GLOBALS['META_SAVES'][] = $this->id;
		$this->write_meta();
	}
	private function write_meta() {
		$row = array();
		foreach ( $this->meta as $m ) {
			if ( null === $m->id ) {
				$m->id = ++$GLOBALS['NEXT_META_ID'];
			}
			$row[ $m->key ] = $m->value;
		}
		$GLOBALS['ITEM_TABLE'][ $this->id ] = $row;
	}
	/**
	 * WC_Order_Item::get_formatted_meta_data(): the meta to show, each with
	 * its label and value through WooCommerce's filters. A key starting with
	 * $hideprefix is left out ('_' for customers; '' on the admin screen,
	 * where woocommerce_hidden_order_itemmeta decides).
	 */
	public function get_formatted_meta_data( $hideprefix = '_', $include_all = false ) {
		$out = array();
		$len = strlen( $hideprefix );
		foreach ( $this->meta as $m ) {
			if ( empty( $m->id ) || '' === $m->value || ! is_scalar( $m->value ) || ( $len && substr( $m->key, 0, $len ) === $hideprefix ) ) {
				continue;
			}
			$out[ $m->id ] = (object) array(
				'key'           => $m->key,
				'value'         => $m->value,
				'display_key'   => apply_filters( 'woocommerce_order_item_display_meta_key', $m->key, $m, $this ),
				'display_value' => apply_filters( 'woocommerce_order_item_display_meta_value', $m->value, $m, $this ),
			);
		}
		return apply_filters( 'woocommerce_order_item_get_formatted_meta_data', $out, $this );
	}
}
class WC_Order_Item_Product extends WC_Order_Item {
	protected $product_id   = 0;
	protected $variation_id = 0;
	protected $name         = '';
	protected $quantity     = 1;
	public function set_product( $product ) {
		$this->product_id   = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		$this->variation_id = $product->is_type( 'variation' ) ? $product->get_id() : 0;
		$this->name         = $product->get_name();
	}
	public function set_props( array $props ) {
		foreach ( $props as $key => $value ) {
			if ( property_exists( $this, $key ) ) {
				$this->$key = $value;
			}
		}
	}
	public function set_product_id( $id ) { $this->product_id = (int) $id; }
	public function set_variation_id( $id ) { $this->variation_id = (int) $id; }
	public function get_product_id() { return $this->product_id; }
	public function get_variation_id() { return $this->variation_id; }
	public function set_name( $name ) { $this->name = (string) $name; }
	public function set_quantity( $qty ) { $this->quantity = (int) $qty; }
	public function set_subtotal( $v ) {}
	public function set_total( $v ) {}
	public function get_product() { return wc_get_product( $this->variation_id ? $this->variation_id : $this->product_id ); }
}
class WC_Order_Item_Shipping extends WC_Order_Item {
	public function get_type() { return 'shipping'; }
}
class WC_Order {
	private $id    = 0;
	private $items = array();
	public function get_id() { return $this->id; }
	public function add_item( $item ) { $this->items[] = $item; }
	public function get_items() { return $this->items; }
	/** WC_Order::save(): the order, then save_items() - each item given the order and saved. */
	public function save() {
		if ( ! $this->id ) {
			$this->id = ++$GLOBALS['NEXT_ORDER_ID'];
		}
		foreach ( $this->items as $item ) {
			$item->set_order_id( $this->id );
			$item->save();
		}
		return $this->id;
	}
	/** WC_Abstract_Order::add_product(), the admin's "Add product(s)": the line made, saved, then added. */
	public function add_product( $product, $qty = 1 ) {
		$item = new WC_Order_Item_Product();
		$item->set_props( array(
			'name'         => $product->get_name(),
			'product_id'   => $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id(),
			'variation_id' => $product->is_type( 'variation' ) ? $product->get_id() : 0,
			'quantity'     => $qty,
		) );
		$item->set_order_id( $this->get_id() );
		$item->save();
		$this->add_item( $item );
		return $item->get_id();
	}
}

require $ROOT . '/includes/class-tcgiant-sync-bin-location.php';
require $ROOT . '/includes/class-tcgiant-sync-api.php';
require $ROOT . '/includes/class-tcgiant-sync-orders.php';

// --- the shop -------------------------------------------------------------------

function shop() {
	$GLOBALS['OPTIONS']    = array();
	$GLOBALS['TRANSIENTS'] = array();
	$GLOBALS['ITEM_TABLE'] = array();
	$GLOBALS['META_SAVES'] = array();
	$GLOBALS['META_THROWS'] = array();
	TCGiant_Sync_Logger::$lines = array();
	$GLOBALS['PRODUCTS'] = array(
		501 => new WC_Product( 501, 'simple', 0, 'SKU-501' ),
		510 => new WC_Product( 510, 'variable', 0, 'SKU-510' ),
		511 => new WC_Product( 511, 'variation', 510, 'SKU-511' ),
		512 => new WC_Product( 512, 'variation', 510, '' ),
		520 => new WC_Product( 520 ),
		530 => new WC_Product( 530 ),
		540 => new WC_Product( 540 ),
		550 => new WC_Product( 550 ),
		560 => new WC_Product( 560 ),
		570 => new WC_Product( 570, 'simple', 0, 'SKU-570' ),
	);
	$GLOBALS['META'] = array(
		// TCGiant's own field, and another plugin's.
		501 => array( '_bin_location' => 'R2S3B2', '_wc_bin' => 'A-12' ),
		510 => array( '_bin_location' => 'P-510', '_wc_bin' => 'B-510' ),
		511 => array( '_bin_location' => 'V-511' ),
		512 => array( '_bin_location' => '' ),
		520 => array(),
		530 => array( '_bin_location' => '<script>alert(1)</script> & "R1"' ),
		540 => array( '_bin_location' => array( 'row' => 1 ) ),
		550 => array( '_bin_location' => '  R5  ' ),
		560 => array( '_bin_location' => 'R6' ),
		// Linked to an eBay listing.
		570 => array( '_bin_location' => 'E-570', '_ebay_item_id' => '110000000570' ),
	);
}

/** A checkout's line (WC_Checkout::create_order_line_items()): made, added to the order. */
function checkout_line( WC_Order $order, $product_id, $variation_id = 0 ) {
	$item = new WC_Order_Item_Product();
	$item->set_props( array( 'quantity' => 1, 'product_id' => $product_id, 'variation_id' => $variation_id ) );
	$order->add_item( $item );
	return $item;
}
/** The bin a saved line holds, or null. */
function bin_of( $item ) {
	return $GLOBALS['ITEM_TABLE'][ $item->get_id() ][ TCGiant_Sync_Bin_Location::ITEM_META ] ?? null;
}
/** A line saved before 3.53.0: no snapshot. */
function old_line( $product_id, $variation_id = 0, array $meta = array() ) {
	remove_action( 'woocommerce_before_order_item_object_save', array( 'TCGiant_Sync_Bin_Location', 'snapshot' ), 10 );
	$item = new WC_Order_Item_Product();
	$item->set_props( array( 'product_id' => $product_id, 'variation_id' => $variation_id ) );
	foreach ( $meta as $key => $value ) {
		$item->add_meta_data( $key, $value );
	}
	$item->save();
	add_action( 'woocommerce_before_order_item_object_save', array( 'TCGiant_Sync_Bin_Location', 'snapshot' ), 10, 1 );
	return $item;
}

/**
 * WooCommerce's admin order items template for one line
 * (includes/admin/meta-boxes/views/html-order-item.php and
 * html-order-item-meta.php): the SKU, the variation, the
 * woocommerce_before_order_itemmeta action, the meta not hidden, the
 * woocommerce_after_order_itemmeta action.
 */
function order_screen( $item ) {
	$product = method_exists( $item, 'get_product' ) ? $item->get_product() : null;
	ob_start();
	echo '<div class="view">';
	if ( $product && $product->get_sku() ) {
		echo '<div class="wc-order-item-sku"><strong>SKU:</strong> ' . esc_html( $product->get_sku() ) . '</div>';
	}
	if ( method_exists( $item, 'get_variation_id' ) && $item->get_variation_id() ) {
		echo '<div class="wc-order-item-variation"><strong>Variation ID:</strong> ' . (int) $item->get_variation_id() . '</div>';
	}
	do_action( 'woocommerce_before_order_itemmeta', $item->get_id(), $item, $product );
	$hidden = apply_filters( 'woocommerce_hidden_order_itemmeta', array( '_qty', '_tax_class', '_product_id', '_variation_id', '_line_subtotal', '_line_subtotal_tax', '_line_total', '_line_tax', 'method_id', 'cost', '_reduced_stock', '_restock_refunded_items' ) );
	$meta   = $item->get_formatted_meta_data( '' );
	if ( $meta ) {
		echo '<table cellspacing="0" class="display_meta">';
		foreach ( $meta as $m ) {
			if ( in_array( $m->key, $hidden, true ) ) {
				continue;
			}
			echo '<tr><th>' . esc_html( $m->display_key ) . ':</th><td>' . esc_html( $m->display_value ) . '</td></tr>';
		}
		echo '</table>';
	}
	do_action( 'woocommerce_after_order_itemmeta', $item->get_id(), $item, $product );
	echo '</div>';
	return (string) ob_get_clean();
}
/** What a customer's views list of a line: wc_display_item_meta() and the hooks around it. */
function customer_view( $item ) {
	ob_start();
	do_action( 'woocommerce_order_item_meta_start', $item->get_id(), $item, null, false );
	foreach ( $item->get_formatted_meta_data() as $m ) {
		echo '<li><strong>' . esc_html( $m->display_key ) . ':</strong> ' . esc_html( $m->display_value ) . '</li>';
	}
	do_action( 'woocommerce_order_item_meta_end', $item->get_id(), $item, null, false );
	return (string) ob_get_clean();
}
/** The bin line(s) an order screen shows. */
function bin_lines( $html ) {
	preg_match_all( '#<div class="wc-order-item-sku tc-bin-location">([^<]*)</div>#', $html, $m );
	return $m[1];
}

/** A support script's JSON, or what it printed instead. */
function run_support( $script ) {
	$out = array();
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/support/' . $script ) . ' 2>&1', $out, $code );
	$text = implode( "\n", $out );
	$json = json_decode( $text, true );
	return is_array( $json ) ? $json : $text;
}

TCGiant_Sync_Bin_Location::register();

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nWHERE IT IS HOOKED\n" . str_repeat( '=', 140 ) . "\n";

check( 'a new order line is given its bin before WooCommerce writes it (WC_Data::save()\'s before-save action)', has_action( 'woocommerce_before_order_item_object_save', array( 'TCGiant_Sync_Bin_Location', 'snapshot' ) ), 10 );
check( 'the order screen prints it under the SKU (woocommerce_before_order_itemmeta, admin template only)', has_action( 'woocommerce_before_order_itemmeta', array( 'TCGiant_Sync_Bin_Location', 'print_admin_line' ) ), 10 );
check( 'the plugin\'s item meta is hidden there', has_filter( 'woocommerce_hidden_order_itemmeta', array( 'TCGiant_Sync_Bin_Location', 'hidden_item_meta' ) ), 10 );
check( '_ebay_item_id is relabelled there', has_filter( 'woocommerce_order_item_display_meta_key', array( 'TCGiant_Sync_Bin_Location', 'display_meta_key' ) ), 10 );
$customer_hooks = array( 'woocommerce_order_item_meta_start', 'woocommerce_order_item_meta_end', 'woocommerce_display_item_meta', 'woocommerce_order_item_get_formatted_meta_data', 'woocommerce_order_item_display_meta_value', 'woocommerce_email_order_items_args', 'woocommerce_checkout_create_order_line_item', 'woocommerce_new_order_item', 'woocommerce_after_order_itemmeta', 'woocommerce_after_order_item_object_save' );
check( 'nothing on a hook a customer\'s view, an email or the checkout runs, nor a second save', array_values( array_filter( $customer_hooks, 'has_filter' ) ), array() );
$main = (string) file_get_contents( $ROOT . '/includes/class-tcgiant-sync.php' );
$admin_block_end = strpos( $main, 'TCGiant_Sync_Bulk_Edit::register_admin();' );
check( 'registered on every request, not only in the admin (checkout, REST, the eBay import from WP-Cron)', array( substr_count( $main, 'TCGiant_Sync_Bin_Location::register();' ), strpos( $main, 'TCGiant_Sync_Bin_Location::register();' ) > strpos( $main, 'TCGiant_Sync_Order_Followthrough::register();' ), strpos( $main, 'TCGiant_Sync_Bin_Location::register();' ) > $admin_block_end ), array( 1, true, true ) );
$class_src = (string) file_get_contents( $ROOT . '/includes/class-tcgiant-sync-bin-location.php' );
check( 'the class never saves an item or its meta itself: no second save', array( substr_count( $class_src, '->save(' ), substr_count( $class_src, 'save_meta_data(' ), substr_count( $class_src, 'update_meta_data(' ) ), array( 0, 0, 0 ) );

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nTHE BIN AT THE SALE, ON EACH WAY A LINE IS MADE\n" . str_repeat( '=', 140 ) . "\n";

shop();
$order = new WC_Order();
$c501  = checkout_line( $order, 501 );
$c511  = checkout_line( $order, 510, 511 );
$c512  = checkout_line( $order, 510, 512 );
$c520  = checkout_line( $order, 520 );
$c530  = checkout_line( $order, 530 );
$c540  = checkout_line( $order, 540 );
$c550  = checkout_line( $order, 550 );
$ship  = new WC_Order_Item_Shipping();
$order->add_item( $ship );
$order->save();
check( 'checkout, a simple product: its bin', bin_of( $c501 ), 'R2S3B2' );
check( '  a variation with a bin of its own: the variation\'s, not its product\'s', bin_of( $c511 ), 'V-511' );
check( '  a variation with none (empty): its product\'s', bin_of( $c512 ), 'P-510' );
check( '  a product with none: nothing stored, not even an empty value', array_key_exists( TCGiant_Sync_Bin_Location::ITEM_META, $GLOBALS['ITEM_TABLE'][ $c520->get_id() ] ), false );
check( '  stored as the field holds it (escaped where it is printed)', bin_of( $c530 ), '<script>alert(1)</script> & "R1"' );
check( '  a field holding an array (serialized data): nothing', bin_of( $c540 ), null );
check( '  spaces around it are trimmed', bin_of( $c550 ), 'R5' );
check( '  a shipping line: nothing', $GLOBALS['ITEM_TABLE'][ $ship->get_id() ], array() );
check( '  each line saved once, its bin written with it: no second save, no meta saved on its own', array( array_values( array_unique( array_map( function ( $i ) { return $i->saves; }, $order->get_items() ) ) ), $GLOBALS['META_SAVES'] ), array( array( 1 ), array() ) );

// An eBay order the plugin imports: TCGiant_Sync_Orders' own line, then the order's save.
$orders   = ( new ReflectionClass( 'TCGiant_Sync_Orders' ) )->newInstanceWithoutConstructor();
$add_line = new ReflectionMethod( 'TCGiant_Sync_Orders', 'add_line_item' );
if ( PHP_VERSION_ID < 80100 ) {
	$add_line->setAccessible( true );
}
$ebay_order = new WC_Order();
$add_line->invoke( $orders, $ebay_order, array( 'Item' => array( 'ItemID' => '110000000570', 'Title' => 'Starter motor' ), 'QuantityPurchased' => '1', 'TransactionPrice' => '12.50' ) );
$add_line->invoke( $orders, $ebay_order, array( 'Item' => array( 'ItemID' => '110000000999', 'Title' => 'Not in the shop' ), 'QuantityPurchased' => '1', 'TransactionPrice' => '3.00' ) );
$ebay_order->save();
list( $e570, $e999 ) = $ebay_order->get_items();
check( 'an eBay order imported: its line, matched to the product by its listing, has the bin', array( bin_of( $e570 ), $GLOBALS['ITEM_TABLE'][ $e570->get_id() ]['_ebay_item_id'] ?? null, TCGiant_Sync_Inventory::$marked ), array( 'E-570', '110000000570', array( 570 ) ) );
check( '  a line no product holds: its listing, and no bin', $GLOBALS['ITEM_TABLE'][ $e999->get_id() ], array( '_ebay_item_id' => '110000000999' ) );
check( '  each saved once', array( $e570->saves, $e999->saves, $GLOBALS['META_SAVES'] ), array( 1, 1, array() ) );

// The admin's Add product(s): WC_Abstract_Order::add_product() saves the line itself.
$admin_order = new WC_Order();
$admin_order->save();
$admin_order->add_product( wc_get_product( 511 ) );
list( $a511 ) = $admin_order->get_items();
check( 'an order made in the admin (Add product(s)): the variation\'s bin, saved once', array( bin_of( $a511 ), $a511->saves ), array( 'V-511', 1 ) );

// The REST API: a line given its product and variation, then the order saved.
$rest_order = new WC_Order();
$r512       = new WC_Order_Item_Product();
$r512->set_product_id( 510 );
$r512->set_variation_id( 512 );
$rest_order->add_item( $r512 );
$rest_order->save();
check( 'an order made by the REST API: the product\'s bin for a variation with none', array( bin_of( $r512 ), $r512->saves ), array( 'P-510', 1 ) );

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nONCE, AT THE SALE\n" . str_repeat( '=', 140 ) . "\n";

$GLOBALS['META'][501]['_bin_location'] = 'MOVED';
$order->save();
check( 'the product moves, the order is saved again: the line keeps the bin it was sold from', array( bin_of( $c501 ), $c501->saves, $GLOBALS['META_SAVES'] ), array( 'R2S3B2', 2, array() ) );
$copy = new WC_Order_Item_Product();
$copy->set_props( array( 'product_id' => 501 ) );
$copy->add_meta_data( TCGiant_Sync_Bin_Location::ITEM_META, 'COPIED' );
$copy->save();
check( 'a new line that already carries a bin (a copy of another) keeps it', bin_of( $copy ), 'COPIED' );
$refund_line = new WC_Order_Item_Product();
$refund_line->set_props( array( 'product_id' => 501 ) );
$refund_line->add_meta_data( '_refunded_item_id', (string) $c501->get_id() );
$refund_line->save();
check( 'a refund\'s line takes none', bin_of( $refund_line ), null );
$o5   = new WC_Order();
$e520 = checkout_line( $o5, 520 );
$o5->save();
$GLOBALS['META'][520]['_bin_location'] = 'LATER';
$o5->save();
check( 'a line sold with no bin is given none when the order is saved again, though the product has one by then', array( bin_of( $e520 ), $e520->saves ), array( null, 2 ) );
$GLOBALS['META'][520] = array();

$GLOBALS['OPTIONS']['tcgiant_sync_ebay_settings'] = array( 'bin_location_field' => '_wc_bin' );
$o2 = new WC_Order();
$n501 = checkout_line( $o2, 501 );
$n511 = checkout_line( $o2, 510, 511 );
$o2->save();
check( 'the shop chooses another plugin\'s field: a new line takes that field\'s value', bin_of( $n501 ), 'A-12' );
check( '  a variation without that field: its product\'s', bin_of( $n511 ), 'B-510' );
check( '  the lines sold before keep theirs', bin_of( $c511 ), 'V-511' );
foreach ( array( 'an array' => array( 'x' ), 'a control character' => "_bin\nx", 'an empty one' => '' ) as $what => $bad ) {
	$GLOBALS['OPTIONS']['tcgiant_sync_ebay_settings'] = array( 'bin_location_field' => $bad );
	check( '  a stored field that cannot be a key (' . $what . '): TCGiant\'s own BIN field', TCGiant_Sync_Bin_Location::field(), '_bin_location' );
}
$GLOBALS['OPTIONS'] = array();
check( '  never chosen: TCGiant\'s own BIN field', TCGiant_Sync_Bin_Location::field(), '_bin_location' );

$GLOBALS['META_THROWS'][560] = true;
$o3   = new WC_Order();
$t560 = checkout_line( $o3, 560 );
$t501 = checkout_line( $o3, 501 );
$threw = '';
try {
	$o3->save();
} catch ( Throwable $e ) {
	$threw = get_class( $e );
}
check( 'reading the bin fails: the order is still saved, the line without a bin, and it is logged', array( $threw, $t560->get_id() > 0, bin_of( $t560 ), bin_of( $t501 ), TCGiant_Sync_Logger::$lines ), array( '', true, null, 'MOVED', array( array( 'warning', 'Bin location: not stored on an order line (the database went away).' ) ) ) );

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nON THE ORDER SCREEN\n" . str_repeat( '=', 140 ) . "\n";

shop();
$GLOBALS['IS_ADMIN'] = true;
$o4   = new WC_Order();
$s501 = checkout_line( $o4, 501 );
$s501->add_meta_data( 'Size', 'L' );
$s501->add_meta_data( '_reduced_stock', '1' );
$s530 = checkout_line( $o4, 530 );
$o4->save();
// What the stock push to eBay and feedback write on a line, after the sale.
$s501->update_meta_data( '_tcgiant_ebay_push_queued', 'sale-7f3a' );
$s501->update_meta_data( '_tcgiant_ebay_push', '1796655675' );
$s501->update_meta_data( '_tcgiant_ebay_feedback', array( 'state' => 'left' ) );
$s501->save_meta_data();
$screen = order_screen( $s501 );
check( 'a website sale: "Bin location: R2S3B2" under its SKU', bin_lines( $screen ), array( 'Bin location: R2S3B2' ) );
$sku_at = strpos( $screen, '<strong>SKU:</strong>' );
$bin_at = strpos( $screen, 'tc-bin-location' );
check( '  right after the SKU, before the item\'s meta', array( false !== $sku_at && $bin_at > $sku_at, $bin_at < strpos( $screen, '<table' ) ), array( true, true ) );
check( '  the push bookkeeping and the stored bin are not shown raw', array( substr_count( $screen, '_tcgiant_ebay_push_queued' ), substr_count( $screen, '_tcgiant_ebay_push' ), substr_count( $screen, '_tcgiant_bin_location' ), substr_count( $screen, 'sale-7f3a' ), substr_count( $screen, '1796655675' ) ), array( 0, 0, 0, 0, 0 ) );
check( '  the shop\'s own item meta still is', false !== strpos( $screen, '<tr><th>Size:</th><td>L</td></tr>' ), true );
check( 'its value escaped', array( bin_lines( order_screen( $s530 ) ), substr_count( order_screen( $s530 ), '<script>' ) ), array( array( 'Bin location: &lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;R1&quot;' ), 0 ) );
$GLOBALS['META'][501]['_bin_location'] = 'MOVED';
check( 'the product moved since: the line still says where it was sold from', bin_lines( order_screen( $s501 ) ), array( 'Bin location: R2S3B2' ) );

$old = old_line( 501 );
check( 'a line from before 3.53.0, with no bin stored: the product\'s now, labelled so', bin_lines( order_screen( $old ) ), array( 'Bin location (now): MOVED' ) );
$old_var = old_line( 510, 511 );
check( '  a variation\'s: its own first', bin_lines( order_screen( $old_var ) ), array( 'Bin location (now): V-511' ) );
$old_none = old_line( 520 );
check( '  a product with none: nothing printed', array( bin_lines( order_screen( $old_none ) ), substr_count( order_screen( $old_none ), 'Bin location' ) ), array( array(), 0 ) );
$GLOBALS['OPTIONS']['tcgiant_sync_ebay_settings'] = array( 'bin_location_field' => '_wc_bin' );
check( '  another field chosen since: that field\'s value now', bin_lines( order_screen( $old ) ), array( 'Bin location (now): A-12' ) );
check( '  but a line that has a bin stored shows it, from the field it was sold under', bin_lines( order_screen( $s501 ) ), array( 'Bin location: R2S3B2' ) );
$GLOBALS['OPTIONS'] = array();
$old_gone = old_line( 999 );
check( '  a product deleted since: nothing', bin_lines( order_screen( $old_gone ) ), array() );
ob_start();
do_action( 'woocommerce_before_order_itemmeta', 1, new WC_Order_Item_Shipping(), null );
check( 'a shipping line: nothing', ob_get_clean(), '' );

$ebay_order = new WC_Order();
$add_line->invoke( $orders, $ebay_order, array( 'Item' => array( 'ItemID' => '110000000570', 'Title' => 'Starter motor' ), 'QuantityPurchased' => '1', 'TransactionPrice' => '12.50' ) );
$ebay_order->save();
list( $e570 ) = $ebay_order->get_items();
$ebay_screen = order_screen( $e570 );
check( 'an eBay order\'s line: its bin, and its listing as "eBay item number"', array( bin_lines( $ebay_screen ), false !== strpos( $ebay_screen, '<tr><th>eBay item number:</th><td>110000000570</td></tr>' ), substr_count( $ebay_screen, '_ebay_item_id' ) ), array( array( 'Bin location: E-570' ), true, 0 ) );

$keys_out = apply_filters( 'woocommerce_hidden_order_itemmeta', array( '_qty', '_reduced_stock' ) );
check( 'the hidden keys: WooCommerce\'s, then the plugin\'s four', $keys_out, array( '_qty', '_reduced_stock', '_tcgiant_bin_location', '_tcgiant_ebay_push_queued', '_tcgiant_ebay_push', '_tcgiant_ebay_feedback' ) );
check( '  from a filter that was given something else: the four', TCGiant_Sync_Bin_Location::hidden_item_meta( 'not a list' ), array( '_tcgiant_bin_location', '_tcgiant_ebay_push_queued', '_tcgiant_ebay_push', '_tcgiant_ebay_feedback' ) );
// Every item meta key the plugin writes on a line is hidden, or relabelled.
$written = array();
foreach ( array_merge( glob( $ROOT . '/includes/*.php' ), glob( $ROOT . '/admin/*.php' ) ) as $file ) {
	$src = (string) file_get_contents( $file );
	if ( preg_match_all( '/\$item->(?:update|add)_meta_data\(\s*([^,]+),/', $src, $m ) ) {
		foreach ( $m[1] as $key ) {
			$key = trim( $key );
			if ( 'self::FEEDBACK_META' === $key ) {
				$key = "'_tcgiant_ebay_feedback'";
			} elseif ( 'self::ITEM_META' === $key ) {
				$key = "'_tcgiant_bin_location'";
			}
			$written[] = trim( $key, "'" );
		}
	}
}
$written = array_values( array_unique( $written ) );
sort( $written );
check( 'every item meta key the plugin writes on an order line', $written, array( '_ebay_item_id', '_tcgiant_bin_location', '_tcgiant_ebay_feedback', '_tcgiant_ebay_push', '_tcgiant_ebay_push_queued' ) );
check( '  is hidden on the order screen, but _ebay_item_id, which is relabelled', array_values( array_diff( $written, TCGiant_Sync_Bin_Location::HIDDEN_ITEM_META ) ), array( '_ebay_item_id' ) );
check( 'the relabel is _ebay_item_id\'s alone', array( TCGiant_Sync_Bin_Location::display_meta_key( '_ebay_item_id', (object) array( 'key' => '_ebay_item_id' ) ), TCGiant_Sync_Bin_Location::display_meta_key( 'Size', (object) array( 'key' => 'Size' ) ), TCGiant_Sync_Bin_Location::display_meta_key( 'x', null ) ), array( 'eBay item number', 'Size', 'x' ) );

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nNEVER TO A CUSTOMER\n" . str_repeat( '=', 140 ) . "\n";

$GLOBALS['IS_ADMIN'] = false;
check( 'a customer\'s order (emails, My Account, the thank-you page): the shop\'s meta only', array( customer_view( $s501 ), customer_view( $e570 ) ), array( '<li><strong>Size:</strong> L</li>', '' ) );
check( '  WooCommerce leaves out every key starting "_" (the Store API too): no bin, no push, no listing', array_values( array_map( function ( $m ) { return $m->key; }, $s501->get_formatted_meta_data() + $e570->get_formatted_meta_data() ) ), array( 'Size' ) );
check( 'off the admin, the line is never printed, even by its own hook', array( TCGiant_Sync_Bin_Location::admin_line( $s501 ), TCGiant_Sync_Bin_Location::admin_line( $old ), order_screen( $old_none ) === order_screen( $old_none ) && array() === bin_lines( order_screen( $s501 ) ) ), array( '', '', true ) );
check( '  and _ebay_item_id is not relabelled', TCGiant_Sync_Bin_Location::display_meta_key( '_ebay_item_id', (object) array( 'key' => '_ebay_item_id' ) ), '_ebay_item_id' );
$GLOBALS['IS_ADMIN'] = true;

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nTHE FIELDS SETTINGS OFFERS\n" . str_repeat( '=', 140 ) . "\n";

$sold = run_support( 'bin-location-sold.php' );
if ( is_string( $sold ) && false !== strpos( $sold, 'sqlite3 extension is not loaded' ) ) {
	echo "      (PHP's sqlite3 extension is not loaded: the list's query and the Sold view are not run here)\n";
	$sold = null;
} elseif ( ! is_array( $sold ) ) {
	check( 'support/bin-location-sold.php ran', $sold, 'JSON' );
	$sold = null;
}
if ( null !== $sold ) {
	list( $list, $asked, $asked_again, $same, $errors, $sql ) = $sold['list'];
	check( 'the fields products and variations hold, most used first: key, products with a value, an example', $list, array(
		array( 'key' => '_wc_bin', 'count' => 6, 'example' => 'A-12' ),
		array( 'key' => 'Shelf_No', 'count' => 2, 'example' => 'S1' ),
		array( 'key' => '_bin_location', 'count' => 2, 'example' => 'A1' ),
		array( 'key' => '_serial_bin', 'count' => 1, 'example' => '' ),
		array( 'key' => 'aisle', 'count' => 1, 'example' => '7' ),
		array( 'key' => 'long_location', 'count' => 1, 'example' => 'Warehouse two, Warehouse two, Warehouse …' ),
		array( 'key' => 'pick_rack', 'count' => 1, 'example' => '<b>R9</b>' ),
	) );
	check( '  an empty value is not counted; the word in any case (Shelf_No); a variation\'s own field (aisle)', array( $list[2]['count'], $list[1]['key'], $list[4]['key'] ), array( 2, 'Shelf_No', 'aisle' ) );
	check( '  left out: a field only a trashed product has, a post\'s, the plugin\'s own, one with none of the words, WooCommerce\'s', array_values( array_intersect( array_column( $list, 'key' ), array( '_rack_pos', 'bin_on_post', '_ebay_location_seen', '_tcgiant_bin_x', '_tpl_rack', 'colour', '_sku' ) ) ), array() );
	check( '  the trashed product and the post are not counted', $list[0]['count'], 6 );
	check( '  a serialized value is no example; a long one is cut to 40 characters', array( $list[3]['example'], mb_strlen( $list[5]['example'] ) ), array( '', 41 ) );
	check( 'one query, kept: asking again asks the database nothing', array( $asked, $asked_again, $same, $errors ), array( 1, 0, true, array() ) );
	check( '  the query: products and variations not in the Trash, grouped by key, the 20 most used', array( false !== strpos( $sql[0], "p.post_type IN ( 'product', 'product_variation' )" ), false !== strpos( $sql[0], "p.post_status <> 'trash'" ), false !== strpos( $sql[0], 'GROUP BY pm.meta_key' ), false !== strpos( $sql[0], 'ORDER BY filled DESC' ), false !== strpos( $sql[0], 'LIMIT 20' ) ), array( true, true, true, true, true ) );
	check( '  the plugin\'s own keys and WooCommerce\'s left out by the query itself', array( false !== strpos( $sql[0], "SUBSTR( pm.meta_key, 1, 6 ) <> '_ebay_'" ), false !== strpos( $sql[0], "SUBSTR( pm.meta_key, 1, 9 ) <> '_tcgiant_'" ), false !== strpos( $sql[0], "pm.meta_key NOT IN ( '_sku'" ) ), array( true, true, true ) );
	list( $many, $many_asked ) = $sold['many'];
	check( 'twenty-five fields: the twenty most used, most used first', array( count( $many ), $many[0]['key'], $many[0]['count'], $many[19]['key'], $many[19]['count'], $many_asked ), array( 20, 'bin_k25', 25, 'bin_k06', 6, 1 ) );
}

check( 'a key is offered when it holds a word and is not the plugin\'s or WooCommerce\'s', array_map( array( 'TCGiant_Sync_Bin_Location', 'offered' ), array( '_bin_location', 'Aisle_3', '_ebay_bin', '_tcgiant_rack', '_tpl_location', '_blk_shelf', 'colour', "bin\nx", '', str_repeat( 'b', 192 ), ' bin' ) ), array( true, true, false, false, false, false, false, false, false, false, false ) );
check( '  none of WooCommerce\'s or WordPress\'s own product keys is ever offered', array_values( array_filter( TCGiant_Sync_Bin_Location::CORE_KEYS, array( 'TCGiant_Sync_Bin_Location', 'offered' ) ) ), array() );
$hand = TCGiant_Sync_Bin_Location::filter_rows( array( array( 'meta_key' => '_ebay_bin', 'filled' => '9', 'example' => 'x' ), array( 'meta_key' => 'bin_a', 'filled' => '2', 'example' => 'a' ), array( 'meta_key' => 'bin_b', 'filled' => '5', 'example' => 'b' ), (object) array( 'meta_key' => 'bin_c', 'filled' => '2', 'example' => 'c' ), array( 'meta_key' => 'bin_a', 'filled' => '1', 'example' => 'z' ) ) );
check( '  rows the query gives are checked again, and sorted: most used, then by key', array_column( $hand, 'key' ), array( 'bin_b', 'bin_a', 'bin_c' ) );
check( '  ties by key whatever order the database gave them in', array_column( TCGiant_Sync_Bin_Location::filter_rows( array( array( 'meta_key' => 'bin_z', 'filled' => '4', 'example' => 'z' ), array( 'meta_key' => 'bin_y', 'filled' => '4', 'example' => 'y' ), array( 'meta_key' => 'bin_x', 'filled' => '4', 'example' => 'x' ) ) ), 'key' ), array( 'bin_x', 'bin_y', 'bin_z' ) );
check( 'an example: serialized data of any kind is none', array_map( array( 'TCGiant_Sync_Bin_Location', 'example' ), array( 'a:1:{s:3:"row";i:3;}', 's:3:"abc";', 'i:5;', 'b:1;', 'N;', 'O:8:"stdClass":0:{}', 'a:2:{i:0;s:4:"cut', array( 1 ), true ) ), array( '', '', '', '', '', '', '', '', '1' ) );
check( '  cut to 40 characters, counted as characters; one line; trimmed', array( TCGiant_Sync_Bin_Location::example( str_repeat( 'é', 45 ) ), TCGiant_Sync_Bin_Location::example( "R2\nS3\tB2" ), TCGiant_Sync_Bin_Location::example( '  R2  ' ), TCGiant_Sync_Bin_Location::example( str_repeat( 'x', 40 ) ) ), array( str_repeat( 'é', 40 ) . '…', 'R2 S3 B2', 'R2', str_repeat( 'x', 40 ) ) );

$GLOBALS['TRANSIENTS'] = array();
$GLOBALS['BIN_ROWS']   = array( array( 'meta_key' => '_wc_bin', 'filled' => '3', 'example' => 'A-1' ) );
$before                = count( $wpdb->queries );
$got                   = TCGiant_Sync_Bin_Location::choices();
check( 'the list is kept for an hour', array( $got, count( $wpdb->queries ) - $before, $GLOBALS['TTL']['tcgiant_sync_bin_fields'] ), array( array( array( 'key' => '_wc_bin', 'count' => 3, 'example' => 'A-1' ) ), 1, 3600 ) );
// SQLite's LIKE ignores case, as MySQL's _ci collations do; a database whose
// postmeta keys use a binary or _cs collation would not, so the key is
// lowered before it is matched, and each word is given in lower case.
$list_sql = (string) end( $wpdb->queries );
check( '  the words matched in any case on any collation: the key lowered first, each word in lower case', array( substr_count( $list_sql, 'LOWER( pm.meta_key ) LIKE ' ), substr_count( $list_sql, "LIKE '%bin%'" ), substr_count( $list_sql, "LIKE '%location%'" ) ), array( 5, 1, 1 ) );
$GLOBALS['TRANSIENTS'] = array();
$before                = count( $wpdb->queries );
TCGiant_Sync_Bin_Location::sanitize_choice( 'Bin Location', '', '' );
TCGiant_Sync_Bin_Location::current_value( 501 );
check( '  a save, a sale and the order screen never ask for it: only the Settings screen does', count( $wpdb->queries ) - $before, 0 );
$callers = array();
foreach ( array_merge( glob( $ROOT . '/includes/*.php' ), glob( $ROOT . '/admin/*.php' ), glob( $ROOT . '/admin/views/*.php' ) ) as $file ) {
	$own_file = 'class-tcgiant-sync-bin-location.php' === basename( $file );
	$n        = preg_match_all( $own_file ? '/(?:TCGiant_Sync_Bin_Location|self)::(?:choices|read_choices)\(/' : '/TCGiant_Sync_Bin_Location::(?:choices|read_choices)\(/', (string) file_get_contents( $file ), $m );
	if ( $n ) {
		$callers[ basename( $file ) ] = $n;
	}
}
check( '  read only by the Settings field (render_setting()), and choices() itself', $callers, array( 'class-tcgiant-sync-bin-location.php' => 2 ) );
check( '  render_setting() is drawn by the Settings view alone', array( substr_count( (string) file_get_contents( $ROOT . '/admin/views/settings.php' ), 'TCGiant_Sync_Bin_Location::render_setting(' ), substr_count( $class_src, 'self::choices()' ) ), array( 1, 1 ) );

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nSAVING IT\n" . str_repeat( '=', 140 ) . "\n";

check( 'a typed key: letters, numbers, _ and - only, 1 to 191', array_map( function ( $typed ) { return TCGiant_Sync_Bin_Location::sanitize_choice( '*other*', $typed, '_bin_location' )['value']; }, array( 'my-bin_2', ' my-bin_2 ', 'bad key!', '', str_repeat( 'b', 191 ), str_repeat( 'b', 192 ), 'bin.loc', "bin\tx", 'ключ', array( 'x' ) ) ), array( 'my-bin_2', 'my-bin_2', '_bin_location', '_bin_location', str_repeat( 'b', 191 ), '_bin_location', '_bin_location', '_bin_location', '_bin_location', '_bin_location' ) );
$GLOBALS['TRANSIENTS']['tcgiant_sync_bin_fields'] = array( array( 'key' => 'Bin Location', 'count' => 4, 'example' => 'C3' ) );
check( 'a choice from the list: a plain key, or one the list offered, or the field stored', array( TCGiant_Sync_Bin_Location::sanitize_choice( '_wc_bin', '', '' ), TCGiant_Sync_Bin_Location::sanitize_choice( 'Bin Location', '', '' ), TCGiant_Sync_Bin_Location::sanitize_choice( 'Shelf No', '', 'Shelf No' ) ), array( array( 'value' => '_wc_bin', 'refused' => '' ), array( 'value' => 'Bin Location', 'refused' => '' ), array( 'value' => 'Shelf No', 'refused' => '' ) ) );
check( '  anything else is refused, and the field stored stays', array( TCGiant_Sync_Bin_Location::sanitize_choice( 'Other Key', '', '_wc_bin' ), TCGiant_Sync_Bin_Location::sanitize_choice( '', '', '' ), TCGiant_Sync_Bin_Location::sanitize_choice( array( 'x' ), '', '_wc_bin' )['value'] ), array( array( 'value' => '_wc_bin', 'refused' => 'that field is no longer in the list; choose it again' ), array( 'value' => '', 'refused' => 'no field was chosen' ), '_wc_bin' ) );
check( 'a final line break is no part of a key: the pattern refuses "_bin_x\n", and the list\'s choice is read trimmed, as a typed key is', array( preg_match( TCGiant_Sync_Bin_Location::KEY_PATTERN, "_bin_x\n" ), TCGiant_Sync_Bin_Location::sanitize_choice( "_bin_x\n", '', '_wc_bin' ), TCGiant_Sync_Bin_Location::sanitize_choice( '*other*', "_bin_x\n", '_wc_bin' )['value'] ), array( 0, array( 'value' => '_bin_x', 'refused' => '' ), '_bin_x' ) );
check( '  a line break inside one: refused, and the field stored stays', TCGiant_Sync_Bin_Location::sanitize_choice( "_bin\nx", '', '_wc_bin' ), array( 'value' => '_wc_bin', 'refused' => 'that field is no longer in the list; choose it again' ) );

$set = run_support( 'bin-location-settings.php' );
if ( ! is_array( $set ) ) {
	check( 'support/bin-location-settings.php ran', $set, 'JSON' );
} else {
	check( 'the Settings screen: TCGiant\'s BIN field first and chosen, the list, then "Another field (type its key)"', $set['default']['options'], array(
		array( '_bin_location', true, 'TCGiant&#039;s BIN field (_bin_location) - 2 products, e.g. A1' ),
		array( '_wc_bin', false, '_wc_bin - 6 products, e.g. A-12' ),
		array( 'Bin Location', false, 'Bin Location - 4 products, e.g. C3' ),
		array( 'pick_rack', false, 'pick_rack - 1 product, e.g. &lt;b&gt;R9&lt;/b&gt;' ),
		array( '*other*', false, 'Another field (type its key)' ),
	) );
	check( '  an example escaped; the plugin\'s own key the query let through, left out', array( $set['page_raw_tag'], in_array( '_ebay_bin_seen', array_column( $set['default']['options'], 0 ), true ) ), array( false, false ) );
	check( '  in the import settings\' form, beside "eBay SKU Maps To", with its text box and its hint', array( $set['default']['form'], $set['default']['names'], $set['default']['typed'], $set['default']['hint'] ), array( 'import', array( 'bin_location_field', 'bin_location_field_typed' ), '', true ) );
	check( '  the list read once, and the page drawn again from the hour\'s copy', array( $set['asked'], $set['asked_again'], $set['stored_list'] ), array( 1, 1, array( '_wc_bin', 'Bin Location', '_bin_location', 'pick_rack' ) ) );
	check( '  a field chosen from the list is chosen', array_values( array_filter( $set['listed']['options'], function ( $o ) { return $o[1]; } ) )[0][0] ?? null, '_wc_bin' );
	check( '  a field typed before: "Another field", its key in the box', array( array_values( array_filter( $set['custom']['options'], function ( $o ) { return $o[1]; } ) )[0][0] ?? null, $set['custom']['typed'] ), array( '*other*', '_my_custom' ) );
	check( 'saved: a field from the list; the box is never stored', $set['save_listed'], array( 'field' => '_wc_bin', 'typed' => false, 'errors' => array(), 'log' => array() ) );
	check( '  "Another field" with a key typed, trimmed', $set['save_typed'], array( 'field' => 'my-bin_2', 'typed' => false, 'errors' => array(), 'log' => array() ) );
	$refusal = '"Bin Location Field" was not saved: "bad key!" is not a field key (letters, numbers, _ and - only, up to 191). It stays as it was.';
	check( '  a key it cannot take: not saved, the field stays, the screen and the log say why', $set['save_bad'], array( 'field' => 'my-bin_2', 'typed' => false, 'errors' => array( esc_html( $refusal ) ), 'log' => array( 'Settings: ' . $refusal ) ) );
	check( '  nothing typed, or 192 characters: refused; 191: taken', array( $set['save_empty']['field'], $set['save_empty']['errors'], $set['save_long']['field'], $set['save_191']['field'] ), array( 'my-bin_2', array( '&quot;Bin Location Field&quot; was not saved: no field key was typed for &quot;Another field&quot;. It stays as it was.' ), 'my-bin_2', str_repeat( 'b', 191 ) ) );
	check( '  HTML typed: refused, and the message escaped', array( $set['save_html']['field'], substr_count( implode( '', $set['save_html']['errors'] ), '<script>' ), substr_count( implode( '', $set['save_html']['errors'] ), '&lt;script&gt;' ) ), array( str_repeat( 'b', 191 ), 0, 1 ) );
	check( '  a field the list offered with a space in its key: taken; saved again when the list has expired: kept', array( $set['save_spaced']['field'], $set['save_kept']['field'], $set['save_kept']['errors'] ), array( 'Bin Location', 'Bin Location', array() ) );
	check( '  one it never offered: refused', array( $set['save_unoffered']['field'], count( $set['save_unoffered']['errors'] ) ), array( 'Bin Location', 1 ) );
	check( '  back to TCGiant\'s BIN field', $set['save_default']['field'], '_bin_location' );
	check( 'the Push to eBay form\'s save leaves it, and so does a token refresh', array( $set['save_export']['field'], $set['other_write'] ), array( '_bin_location', '_bin_location' ) );
	check( 'both fields are the import form\'s own (TCGiant_Sync_Admin::SETTINGS_FORMS), and not the push form\'s', $set['forms'], array( true, true, false ) );
}

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nTHE SOLD VIEW\n" . str_repeat( '=', 140 ) . "\n";

if ( null !== $sold ) {
	$own = $sold['sold_own'];
	sort( $own );
	check( 'each sold product\'s bin, escaped; nothing for one with none', $own, array( 'Bin location: &lt;i&gt;Q1&lt;/i&gt;', 'Bin location: R2S3B2' ) );
	check( '  not on the Ended or Active views', array( $sold['ended'], $sold['active'] ), array( array(), array() ) );
	check( '  from the field Settings names', $sold['sold_other'], array( 'Bin location: W-101' ) );
	check( '  no query refused', $sold['errors'], array() );
}

// ═══════════════════════════════════════════════════════════════════════════════
echo "\nUNINSTALL, AND EBAY\n" . str_repeat( '=', 140 ) . "\n";

$uninstall = (string) file_get_contents( $ROOT . '/uninstall.php' );
$gate      = strpos( $uninstall, "if ( empty( \$tcgiant_settings['delete_data_on_uninstall'] ) )" );
$list_at   = strpos( $uninstall, "'_transient_tcgiant_sync_bin_fields', '_transient_timeout_tcgiant_sync_bin_fields'" );
check( 'deleting the plugin with its data deletes the list kept for an hour, and the setting with the settings', array( false !== $list_at && $list_at > $gate, false !== strpos( $uninstall, "'tcgiant_sync_ebay_settings',      // Settings" ) ), array( true, true ) );
check( '  the bin on each order line is the shop\'s order data, and stays', substr_count( $uninstall, "'_tcgiant_bin_location'" ), 0 );
check( 'the class sends nothing to eBay', array( substr_count( $class_src, 'TCGiant_Sync_API' ), substr_count( $class_src, 'wp_remote_' ) ), array( 0, 0 ) );
$senders = '';
foreach ( array( 'class-tcgiant-sync-api.php', 'class-tcgiant-sync-exporter.php', 'class-tcgiant-sync-inventory.php', 'class-tcgiant-sync-template-renderer.php', 'class-tcgiant-sync-listing-options.php' ) as $file ) {
	$senders .= (string) file_get_contents( $ROOT . '/includes/' . $file );
}
check( '  and nothing that builds an eBay request reads the setting or the stored bin', array( substr_count( $senders, 'bin_location_field' ), substr_count( $senders, '_tcgiant_bin_location' ), substr_count( $senders, 'TCGiant_Sync_Bin_Location' ) ), array( 0, 0, 0 ) );

echo "\n  $pass passed, $fail failed\n\n";
exit( $fail > 0 ? 1 : 0 );
