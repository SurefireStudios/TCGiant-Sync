<?php
/**
 * For tests/test-bin-location-orders.php (3.53.0): the Settings list of bin
 * fields - TCGiant_Sync_Bin_Location::choices()'s one query, run for real on
 * SQLite - and the Listings screen's Sold view with the bin under each
 * product.
 *
 * Run in the Sold view's world (support/sold-world.php: posts, post meta,
 * the listings table and WooCommerce's lookup table in SQLite), with the
 * classes test-sold-view.php loads. A process of its own: that world plays
 * WordPress's hooks as nothing, and the harness that asks plays them for real.
 *
 * usage: php tests/support/bin-location-sold.php   (prints JSON)
 *
 * @package TCGiant_Sync
 */

require __DIR__ . '/sold-world.php';

class TCGiant_Sync_Logger {
	public static $lines = array();
	public static function log( $message, $level = 'info' ) { self::$lines[] = $message; }
	public static function warning( $message ) { self::log( $message, 'warning' ); }
	public static function error( $message ) { self::log( $message, 'error' ); }
}
function is_admin() { return false; }
function wp_doing_cron() { return false; }

require $ROOT . '/includes/class-tcgiant-sync-runtime.php';
require $ROOT . '/includes/class-tcgiant-sync-api.php';
require $ROOT . '/includes/class-tcgiant-sync-db.php';
require $ROOT . '/includes/class-tcgiant-sync-inventory.php';
require $ROOT . '/includes/class-tcgiant-sync-exporter.php';
require $ROOT . '/includes/class-tcgiant-sync-catalog.php';
require $ROOT . '/includes/class-tcgiant-sync-listing-link.php';
require $ROOT . '/admin/class-tcgiant-sync-admin.php';

/** A post that is not a product, with this meta. */
function bin_post( $id, $type, $status, array $meta ) {
	sold_product( $id, $meta, false, $status, false, $type );
}

/** The list, read afresh, and the queries that read it. */
function bin_choices() {
	global $wpdb;
	$GLOBALS['TRANSIENTS'] = array();
	$before = count( $wpdb->queries );
	$list   = TCGiant_Sync_Bin_Location::choices();
	$asked  = array_slice( $wpdb->queries, $before );
	$again  = TCGiant_Sync_Bin_Location::choices();
	return array( $list, count( $asked ), count( $wpdb->queries ) - $before - count( $asked ), $again === $list, $wpdb->errors, $asked );
}

$out = array();

// --- the list of fields -------------------------------------------------------
$wpdb->reset();
sold_forget_tables();
$GLOBALS['OPTIONS'] = array();
// TCGiant's own field: two products with a value, one empty.
sold_product( 201, array( '_bin_location' => 'R2S3B2', '_wc_bin' => 'A-12', 'Shelf_No' => 'S1' ), false );
sold_product( 202, array( '_bin_location' => 'A1', '_wc_bin' => 'A-13', 'Shelf_No' => 'S2' ), false );
sold_product( 203, array( '_bin_location' => '', '_wc_bin' => 'A-14' ), false );
// Another plugin's field on many: the most used.
foreach ( array( 204, 205, 206 ) as $id ) {
	sold_product( $id, array( '_wc_bin' => 'B-' . $id ), false );
}
// A variation's own field.
sold_product( 207, array( 'aisle' => '7' ), false, 'publish', false, 'product_variation' );
// A long value, and one serialized.
sold_product( 208, array( 'long_location' => str_repeat( 'Warehouse two, ', 5 ), '_serial_bin' => serialize( array( 'row' => 3 ) ) ), false );
// HTML in a value: escaped where it is printed.
sold_product( 209, array( 'pick_rack' => '<b>R9</b>' ), false );
// Only on a trashed product, a post, or a draft page: never offered or counted.
sold_product( 210, array( '_rack_pos' => 'T1', '_wc_bin' => 'TRASHED' ), false, 'trash' );
bin_post( 211, 'post', 'publish', array( 'bin_on_post' => 'P1', '_wc_bin' => 'POST' ) );
// The plugin's own keys, and keys holding none of the words.
sold_product( 212, array( '_ebay_location_seen' => 'x', '_tcgiant_bin_x' => 'y', '_tpl_rack' => 'z', 'colour' => 'red', '_sku' => 'SKU-1' ), false );
$out['list'] = bin_choices();

// More than twenty: the twenty most used, most used first.
$wpdb->reset();
for ( $k = 1; $k <= 25; $k++ ) {
	for ( $p = 1; $p <= $k; $p++ ) {
		$wpdb->db->exec( sprintf( "INSERT INTO wp_postmeta ( post_id, meta_key, meta_value ) VALUES ( %d, 'bin_k%02d', 'v%d' )", 300 + $p, $k, $p ) );
	}
}
for ( $p = 1; $p <= 25; $p++ ) {
	$wpdb->db->exec( sprintf( "INSERT INTO wp_posts ( ID, post_type, post_status, post_title ) VALUES ( %d, 'product', 'publish', 'P' )", 300 + $p ) );
}
$out['many'] = bin_choices();

// --- the Sold view ------------------------------------------------------------
$wpdb->reset();
sold_forget_tables();
$GLOBALS['OPTIONS'] = array();
// Sold, with TCGiant's own field.
sold_product( 101, array( '_ebay_item_id' => '9101', '_ebay_listing_status' => 'Ended', '_manage_stock' => 'yes', '_stock' => 0, '_stock_status' => 'outofstock', '_bin_location' => 'R2S3B2', '_wc_bin' => 'W-101' ) );
// Sold, its bin with HTML in it.
sold_product( 102, array( '_ebay_item_id' => '9102', '_ebay_listing_status' => 'Ended', '_manage_stock' => 'yes', '_stock' => 0, '_stock_status' => 'outofstock', '_bin_location' => '<i>Q1</i>' ) );
// Sold, no bin.
sold_product( 103, array( '_ebay_item_id' => '9103', '_ebay_listing_status' => 'Ended', '_manage_stock' => 'yes', '_stock' => 0, '_stock_status' => 'outofstock' ) );
// Ended unsold, in stock, with a bin: not the Sold view.
sold_product( 104, array( '_ebay_item_id' => '9104', '_ebay_listing_status' => 'Ended', '_manage_stock' => 'yes', '_stock' => 2, '_stock_status' => 'instock', '_bin_location' => 'E-104' ) );
// Live, with a bin: not the Sold view either.
sold_product( 105, array( '_ebay_item_id' => '9105', '_ebay_listing_status' => 'Active', '_manage_stock' => 'yes', '_stock' => 2, '_stock_status' => 'instock', '_bin_location' => 'A-105' ) );

/** The Listings screen, as WordPress would draw it for $get. */
function bin_listings_page( array $get ) {
	$_GET = $get;
	ob_start();
	include $GLOBALS['ROOT'] . '/admin/views/listings.php';
	return (string) ob_get_clean();
}
/** The bins a page shows, in order. */
function bin_lines( $page ) {
	preg_match_all( '#<span class="tc-bin-location"[^>]*>([^<]*)</span>#', $page, $m );
	return $m[1];
}

$out['sold_own']   = bin_lines( bin_listings_page( array( 'listing_status' => 'Sold' ) ) );
$out['ended']      = bin_lines( bin_listings_page( array( 'listing_status' => 'Ended' ) ) );
$out['active']     = bin_lines( bin_listings_page( array( 'listing_status' => 'Active' ) ) );
$GLOBALS['OPTIONS']['tcgiant_sync_ebay_settings'] = array( 'bin_location_field' => '_wc_bin' );
$out['sold_other'] = bin_lines( bin_listings_page( array( 'listing_status' => 'Sold' ) ) );
$out['errors']     = $wpdb->errors;

echo json_encode( $out );
