<?php
/**
 * For tests/test-unlink-guard.php (3.53.0): the sync's own links take off
 * what an Unlink kept of a live listing (_ebay_unlinked_from) - by SKU, by a
 * push's mark, over an ended listing by SKU even when the save that follows
 * dies, and a relist followed - and leave every other product's alone.
 *
 * Run in the import's world (support/renewal-world.php), which loads the
 * real mapper, importer, inventory and Listing_Link, with the exporter for
 * the link by a push's mark (TCGiant_Sync_Exporter::record_listing_made()).
 * A process of its own: those classes are played in the harness that asks.
 *
 * usage: php tests/support/unlink-guard-import.php   (prints JSON)
 *
 * @package TCGiant_Sync
 */

require __DIR__ . '/renewal-world.php';

define( 'TCGIANT_SYNC_VERSION', '3.53.0' );

// The site's address, which a push's mark is made from.
$HOME = 'https://shop.example';
function wp_load_alloptions() {
	return array( 'home' => $GLOBALS['HOME'] );
}
function get_post( $id ) {
	$post = $GLOBALS['POSTS'][ (int) $id ] ?? null;
	return null === $post ? null : (object) array( 'ID' => (int) $id, 'post_type' => $post['type'], 'post_status' => $post['status'], 'post_title' => '', 'post_modified' => '' );
}

require_once $ROOT . '/includes/class-tcgiant-sync-environment.php';
require_once $ROOT . '/includes/class-tcgiant-sync-catalog.php';
require_once $ROOT . '/includes/class-tcgiant-sync-exporter.php';

const UNLINK_SETTINGS = array( 'access_token' => 'harness', 'refresh_token' => 'harness', 'import_auctions' => '1' );

/** What an Unlink of a live listing keeps. */
$MARK = array( 'item' => '110000000999', 'site' => 'US', 'at' => 1700000000 );

function meta( $pid, $key ) { return $GLOBALS['META'][ (int) $pid ][ $key ] ?? null; }

/** A product of the shop's, with these meta. */
function shop_product( $id, array $meta ) {
	$GLOBALS['POSTS'][ $id ] = array( 'type' => 'product', 'status' => 'publish', 'product_type' => 'simple' );
	$GLOBALS['META'][ $id ]  = array_merge( array( '_name' => 'Starter motor ' . $id, '_manage_stock' => 'yes', '_stock' => 3 ), $meta );
	return $id;
}

/** The import saves a listing, as every import path does. */
function save_listing( array $listing ) {
	new_request();
	$mapper = TCGiant_Sync_Mapper::instance();
	TCGiant_Sync_Category_Memory::begin();
	$data = $mapper->map_ebay_to_woo( $listing );
	try {
		return $mapper->save_as_product( $data );
	} finally {
		TCGiant_Sync_Category_Memory::end();
	}
}

$out = array();

// Linked by its SKU: an unlinked product whose SKU the listing carries.
fresh_shop( UNLINK_SETTINGS );
shop_product( 801, array( '_sku' => 'BC-701', '_ebay_unlinked_from' => $MARK ) );
shop_product( 899, array( '_sku' => 'OTHER-1', '_ebay_unlinked_from' => $MARK ) );
$saved      = save_listing( item( 701 ) );
$out['sku'] = array( (int) $saved, meta( 801, '_ebay_item_id' ), meta( 801, '_ebay_unlinked_from' ), meta( 899, '_ebay_unlinked_from' ) );

// Over an ended listing, by its SKU: the link goes straight to the table
// before the product's save, and the save dies.
fresh_shop( UNLINK_SETTINGS );
shop_product( 802, array( '_sku' => 'BC-712', '_ebay_item_id' => '711', '_ebay_listing_status' => 'Ended', '_ebay_unlinked_from' => $MARK ) );
$GLOBALS['SAVE_THROWS'][802] = 'exception';
$died = '';
try {
	save_listing( item( 712, array( 'SKU' => 'BC-712' ) ) );
} catch ( Throwable $e ) {
	$died = get_class( $e );
}
$out['relink_died'] = array( $died, meta( 802, '_ebay_item_id' ), meta( 802, '_ebay_unlinked_from' ) );
// And the same, with the save living.
fresh_shop( UNLINK_SETTINGS );
shop_product( 803, array( '_sku' => 'BC-722', '_ebay_item_id' => '721', '_ebay_listing_status' => 'Ended', '_ebay_unlinked_from' => $MARK ) );
save_listing( item( 722, array( 'SKU' => 'BC-722' ) ) );
$out['relink'] = array( meta( 803, '_ebay_item_id' ), meta( 803, '_ebay_unlinked_from' ) );

// By a push's mark: the listing a push of the product made and did not
// live to save, linked as the push would have linked it.
fresh_shop( UNLINK_SETTINGS );
shop_product( 804, array(
	'_sku'                => '',
	'_ebay_export_status' => 'failed',
	'_ebay_export_error'  => 'The push did not finish.',
	'_ebay_push_attempt'  => time() - 3600,
	'_ebay_unlinked_from' => $MARK,
) );
shop_product( 898, array( '_ebay_unlinked_from' => $MARK ) );
$made = item( 731 );
unset( $made['SKU'] );
$made['ApplicationData']                = TCGiant_Sync_API::push_mark( 804 );
$made['ListingDetails']['StartTime']    = iso( time() - 1800 );
$made['ListingDetails']['EndTime']      = iso( time() - 1800 + 30 * DAY_IN_SECONDS );
$out['has_push_mark'] = '' !== (string) $made['ApplicationData'];
save_listing( $made );
$out['push_mark'] = array( meta( 804, '_ebay_item_id' ), meta( 804, '_ebay_export_status' ), meta( 804, '_ebay_unlinked_from' ), meta( 898, '_ebay_unlinked_from' ) );

// A relist followed (TCGiant_Sync_Inventory::follow_relist()): straight to
// the table.
fresh_shop( UNLINK_SETTINGS );
shop_product( 805, array( '_ebay_item_id' => '741', '_ebay_listing_status' => 'Ended', '_ebay_unlinked_from' => $MARK ) );
TCGiant_Sync_Inventory::follow_relist( 805, '741', '742', array( 'status' => 'Active', 'listing_type' => 'FixedPriceItem' ), 'Import' );
$out['follow'] = array( meta( 805, '_ebay_item_id' ), meta( 805, '_ebay_unlinked_from' ) );

echo json_encode( $out );
