<?php
/**
 * Harness: "Show eBay's condition on products" (3.50.0) - eBay's condition
 * and the seller's note about it as the product's own "Condition" and
 * "Condition Notes" attributes, never sent back to eBay.
 *
 * Held to the owner's decisions (D1-D9 of the release's brief):
 *
 * - Off by default; off, an import writes nothing and the settings
 *   fingerprint is 3.49.2's, so updating sends no listing down the full path.
 * - On, every full read (GetItem, GetSellerList at ReturnAll) writes both,
 *   visible and not for variations, whatever Overwrite Attributes says, and
 *   only these two; only when a value changed; a note removed on eBay is
 *   taken off; a read that does not carry the fields (GetSellerEvents' row)
 *   changes nothing. A "|" in a note is kept as one value, as "/".
 * - The listing's own item specific of the name, and an attribute the shop
 *   made itself, are left as they are, said once in the sync log.
 * - A card's or coin's condition by the catalogue's names: "Near Mint or
 *   Better", "Graded - PSA 9"; anything unknown by eBay's own name.
 * - Never sent back: Add, Update, Verify, a relist and a template render
 *   are byte for byte what they are without them, the content hash with
 *   them; the import's write queues no push. By the product's record of
 *   them, so turning the setting off keeps them, and keeps them out.
 * - Filterable item specifics (3.35.0): "Condition" can be chosen, and
 *   becomes a global attribute, still kept out.
 *
 * Loaded for real: the mapper (map_ebay_to_woo(), save_as_product()), the
 * exporter, the templates and their render, the re-send's judge, Filterable.
 * WordPress's terms and WooCommerce's attributes are played as they keep
 * them (tests/support/filterable-world.php), and the stock side's
 * Inventory is played here, recording what an import asks of it.
 *
 * @package TCGiant_Sync
 */

/**
 * The stock side, played: whether pushes are held back (an import's save
 * holds them, TCGiant_Sync_Inventory::begin_ebay_origin()), and every other
 * call an import makes of it, by name.
 */
class TCGiant_Sync_Inventory {
	const SETTLE_KEYS         = array();
	const AUCTION_LISTED_KEY  = '_ebay_auction_listed_item';
	const AUCTION_FIGURE_KEYS = array();
	public static $depth = 0;
	public static $calls = array();
	public static function begin_ebay_origin() { self::$depth++; }
	public static function end_ebay_origin() { self::$depth--; }
	public static function is_push_suppressed() { return self::$depth > 0; }
	public static function __callStatic( $name, $args ) { self::$calls[] = $name; return null; }
	public static function restocked_after_website_sale( $product_id ) { return 0; }
	public static function listing_already_settled( $product_id, $item_id ) { return false; }
	public static function ended_by_shop( $product_id, $item_id ) { return false; }
}

require __DIR__ . '/support/filterable-world.php';

/**
 * A product of the shop's that says, at each save, whether pushes were held
 * back and what attributes it was saved with, and counts set_attributes().
 */
class CA_Product extends FW_Product {
	public function set_attributes( $raw ) {
		$GLOBALS['CA']['set'][ $this->id ] = ( $GLOBALS['CA']['set'][ $this->id ] ?? 0 ) + 1;
		parent::set_attributes( $raw );
	}
	public function save() {
		$GLOBALS['CA']['saved'][] = array( $this->id, TCGiant_Sync_Inventory::is_push_suppressed(), null !== $this->pending ? array_keys( $this->pending ) : null );
		return parent::save();
	}
}
$GLOBALS['CA'] = array( 'set' => array(), 'saved' => array() );

/** One of the shop's products (fw_listing()), as a CA_Product. */
function ca_listing( $id, array $attributes, array $data = array(), array $meta = array() ) {
	$was     = fw_listing( $id, $attributes, $data, $meta );
	$product = new CA_Product( $id, $was->data );
	return $product;
}

/** The setting, on or off, and Overwrite Attributes. */
function ca_set( $on, $overwrite = false ) {
	TCGiant_Sync_OAuth::$settings['import_condition_attrs'] = $on ? '1' : '0';
	TCGiant_Sync_OAuth::$settings['overwrite_attributes']   = $overwrite ? '1' : '0';
}

/** The setting alone, nothing else touched (the fingerprint checks). */
function ca_only( $value ) {
	TCGiant_Sync_OAuth::$settings['import_condition_attrs'] = $value;
}

/** An import of a listing: a full read (GetItem, GetSellerList at ReturnAll) unless said otherwise. */
function ca_import( array $item, $full = true ) {
	$mapper = new TCGiant_Sync_Mapper();
	$data   = $mapper->map_ebay_to_woo( $item, $full );
	return $mapper->save_as_product( $data );
}

/** A listing as GetItem answers it: these item specifics, this condition and note. */
function ca_item( $id, array $specifics, $condition = array(), array $more = array() ) {
	$fields = array();
	foreach ( array( 'ConditionID' => 0, 'ConditionDisplayName' => 1, 'ConditionDescription' => 2 ) as $field => $at ) {
		if ( isset( $condition[ $at ] ) && null !== $condition[ $at ] ) {
			$fields[ $field ] = $condition[ $at ];
		}
	}
	return fw_ebay_item( (string) ( 110000000000 + $id ), $specifics, array_merge( array( 'SKU' => 'SKU-' . $id, 'Title' => 'Card ' . $id ), $fields, $more ) );
}

/** A listing's condition descriptors, as eBay's answer turned into an array carries them. */
function ca_descriptors( array $pairs ) {
	$list = array();
	foreach ( $pairs as $name => $value ) {
		$list[] = 0 === strpos( (string) $value, '#' ) ? array( 'Name' => (string) $name, 'AdditionalInfo' => substr( $value, 1 ) ) : array( 'Name' => (string) $name, 'Value' => (string) $value );
	}
	return array( 'ConditionDescriptors' => array( 'ConditionDescriptor' => 1 === count( $list ) ? $list[0] : $list ) );
}

/** The record of what the setting wrote. */
function ca_marker( $id ) { return $GLOBALS['W']['meta'][ $id ][ TCGiant_Sync_Exporter::CONDITION_ATTRS_META ] ?? null; }

/** The sync log's lines about eBay's condition, every entry's, newest first. */
function ca_said( $id ) {
	$out = array();
	foreach ( (array) ( $GLOBALS['W']['meta'][ $id ]['_tcgiant_sync_log'] ?? array() ) as $entry ) {
		foreach ( (array) ( $entry['decisions'] ?? array() ) as $line ) {
			if ( 0 === strpos( (string) $line, 'Condition' ) ) {
				$out[] = $line;
			}
		}
	}
	return $out;
}

/** The ItemSpecifics a push of a product sends. */
function ca_specifics( $id ) {
	$product = wc_get_product( $id );
	preg_match( '#<ItemSpecifics>.*?</ItemSpecifics>#s', item_xml( $product, push_settings( $product ) ), $m );
	return $m[0] ?? '';
}

$NEAR_MINT = ca_descriptors( array( 40001 => '400010' ) );
$PSA_9     = ca_descriptors( array( 27501 => '275010', 27502 => '275022' ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nOFF, AS IT IS UNTIL A SHOP TURNS IT ON: NOTHING WRITTEN, THE FINGERPRINT 3.49.2'S\n" . str_repeat( '=', 124 ) . "\n";

fw_fresh();
unset( TCGiant_Sync_OAuth::$settings['import_condition_attrs'] );

/**
 * The fingerprint as 3.49.2 made it, from its own parts: its list of import
 * settings as it shipped (14a3740), never today's, so a key added to
 * IMPORT_SETTING_KEYS would show.
 */
function ca_fingerprint_3492() {
	$settings = TCGiant_Sync_OAuth::$settings;
	$picked   = array();
	foreach ( array( 'bake_shipping_into_price', 'import_specs_as_tags', 'marketplace', 'overwrite_attributes', 'overwrite_desc', 'overwrite_price', 'overwrite_taxonomy', 'overwrite_title', 'overwrite_weight_dims', 'sku_maps_to', 'sku_prefix', 'overwrite_images', 'import_image_width', 'disable_image_localization', 'import_auctions', 'import_sites' ) as $key ) {
		$picked[ $key ] = $settings[ $key ] ?? null;
	}
	$price_rule = TCGiant_Sync_Ebay_Price::fingerprint_part( $settings );
	if ( '' !== $price_rule ) {
		$picked['ebay_price_rule'] = $price_rule;
	}
	$picked['woocommerce_weight_unit']    = get_option( 'woocommerce_weight_unit', 'lbs' );
	$picked['woocommerce_dimension_unit'] = get_option( 'woocommerce_dimension_unit', 'in' );
	return md5( serialize( $picked ) );
}
unset( TCGiant_Sync_OAuth::$settings['import_condition_attrs'] );
$fp_none = TCGiant_Sync_Mapper::settings_fingerprint();
$fp_3492 = ca_fingerprint_3492();
ca_only( '0' );
$fp_off = TCGiant_Sync_Mapper::settings_fingerprint();
ca_only( '1' );
$fp_on = TCGiant_Sync_Mapper::settings_fingerprint();
ca_set( false );
check( 'the fingerprint with the setting never saved, and saved No: 3.49.2\'s, so no listing goes down the full path for it', array( $fp_none === $fp_3492, $fp_off === $fp_none ), array( true, true ) );
check( '  turned on, another: each listing\'s next change is read in full once', $fp_on !== $fp_off, true );
check( 'the key is not one of the import settings every fingerprint carries', in_array( 'import_condition_attrs', TCGiant_Sync_Mapper::IMPORT_SETTING_KEYS, true ), false );
$ca_admin = (string) file_get_contents( dirname( __DIR__ ) . '/admin/class-tcgiant-sync-admin.php' );
$ca_forms = preg_match( "/'import' => array\\((.*?)\n\t\t\\),/s", $ca_admin, $ca_m ) ? $ca_m[1] : '';
check( 'and it is on the Import form, which saves it (test-push-switch.php holds the form to the list)', false !== strpos( $ca_forms, "'import_condition_attrs'" ), true );

$used = ca_item( 601, array( 'Brand' => 'Acme' ), array( '3000', 'Used', 'Light wear on the bracket.' ) );
$mapper    = new TCGiant_Sync_Mapper();
$as_full   = $mapper->map_ebay_to_woo( $used, true );
$as_before = $mapper->map_ebay_to_woo( $used );
unset( $as_full['meta']['_ebay_event_sig']['read'], $as_before['meta']['_ebay_event_sig']['read'] );
check( 'off: a full read maps exactly as before - nothing of the condition in what it hands the save', array( $as_full === $as_before, array_key_exists( 'condition', $as_full ) ), array( true, false ) );
$new = ca_import( $used );
check( 'off: a listing imported new has only its item specifics, and no record', array( fw_attrs( $new ), ca_marker( $new ) ), array( array( 'brand' => 'Brand: Acme @0' ), null ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nON: BOTH WRITTEN AT EACH FULL READ, WHATEVER OVERWRITE ATTRIBUTES SAYS, AND ONLY THESE TWO\n" . str_repeat( '=', 124 ) . "\n";

fw_fresh();
ca_set( true );
$new = ca_import( ca_item( 602, array( 'Brand' => 'Acme', 'Material' => 'Steel' ), array( '3000', 'Used', 'Light wear on the bracket.' ) ) );
check( 'a listing imported new: its item specifics, then Condition and Condition Notes, visible, not for variations', fw_attrs( $new ), array( 'brand' => 'Brand: Acme @0', 'material' => 'Material: Steel @1', 'condition' => 'Condition: Used @2', 'condition-notes' => 'Condition Notes: Light wear on the bracket. @3' ) );
check( '  recorded as written by it', ca_marker( $new ), array( 'wrote' => array( 'Condition' => true, 'Condition Notes' => true ), 'condition_id' => '3000' ) );
check( '  and said in its sync log', ca_said( $new ), array( 'Condition from eBay: Used', 'Condition Notes from eBay added' ) );

// A product of the shop's, imported before, with Overwrite Attributes No: its
// own attributes as they are - eBay's Brand not written over the shop's - and
// eBay's condition written all the same.
ca_listing( 603, array( array( 'Brand', 'Acme Tools', 0 ), array( 'Colour', 'Red', 1, 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
$GLOBALS['CA']['set'] = array();
ca_import( ca_item( 603, array( 'Brand' => 'Acme', 'Material' => 'Steel' ), array( '3000', 'Used', 'Missing lid, no original box' ) ) );
check( 'an existing product, Overwrite Attributes No: its own attributes untouched, eBay\'s condition and note added after them', fw_attrs( 603 ), array( 'brand' => 'Brand: Acme Tools @0', 'colour' => 'Colour: Red @1 [hidden]', 'condition' => 'Condition: Used @2', 'condition-notes' => 'Condition Notes: Missing lid, no original box @3' ) );
check( '  the item specifics still skipped as before, the condition said', array_values( array_filter( $GLOBALS['W']['meta'][603]['_tcgiant_sync_log'][0]['decisions'], function ( $line ) { return false !== strpos( $line, 'Attributes' ) || 0 === strpos( $line, 'Condition' ); } ) ), array( 'Attributes skipped (WooCommerce won)', 'Condition from eBay: Used', 'Condition Notes from eBay added' ) );
check( '  the attributes set once, in the import\'s one save, with pushes held back', array( $GLOBALS['CA']['set'][603] ?? 0, end( $GLOBALS['CA']['saved'] ) ), array( 1, array( 603, true, array( 'brand', 'colour', 'condition', 'condition-notes' ) ) ) );

ca_set( true, true );
ca_listing( 604, array( array( 'Brand', 'Acme Tools', 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 604, array( 'Brand' => 'Acme' ), array( '1000', 'New', null ) ) );
check( 'Overwrite Attributes Yes: eBay\'s Brand over the shop\'s, as ever, and eBay\'s condition; no note, none written', array( fw_attrs( 604 ), ca_marker( 604 ) ), array( array( 'brand' => 'Brand: Acme @0', 'condition' => 'Condition: New @1' ), array( 'wrote' => array( 'Condition' => true ), 'condition_id' => '1000' ) ) );
ca_set( true );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nWRITTEN ONLY WHEN IT CHANGED; A NOTE REMOVED ON EBAY TAKEN OFF; A READ WITHOUT THE FIELDS CHANGES NOTHING\n" . str_repeat( '=', 124 ) . "\n";

$GLOBALS['CA']['set'] = array();
$marker               = ca_marker( 603 );
$lines                = count( ca_said( 603 ) );
ca_import( ca_item( 603, array( 'Brand' => 'Acme', 'Material' => 'Steel' ), array( '3000', 'Used', 'Missing lid, no original box' ) ) );
check( 'read again unchanged: the attributes not set, the record not written, nothing said', array( $GLOBALS['CA']['set'][603] ?? 0, ca_marker( 603 ) === $marker, count( ca_said( 603 ) ) === $lines, end( $GLOBALS['CA']['saved'] )[2] ), array( 0, true, true, null ) );

ca_import( ca_item( 603, array( 'Brand' => 'Acme', 'Material' => 'Steel' ), array( '3000', 'Used', 'Missing lid' ) ) );
check( 'the note changed on eBay: the note follows, in its place', fw_attrs( 603 )['condition-notes'], 'Condition Notes: Missing lid @3' );
check( '  said as updated', ca_said( 603 )[0], 'Condition Notes from eBay updated' );

$GLOBALS['W']['meta'][603]['_product_attributes']['condition']['is_visible'] = 0;
$GLOBALS['W']['meta'][603]['_product_attributes']['condition']['position']   = 9;
ca_import( ca_item( 603, array( 'Brand' => 'Acme', 'Material' => 'Steel' ), array( '3000', 'Pre-owned', 'Missing lid' ) ) );
check( 'eBay\'s condition changed: written, and where the shop hid and moved it, it stays hidden and moved', fw_attrs( 603 )['condition'], 'Condition: Pre-owned @9 [hidden]' );

$GLOBALS['CA']['set'] = array();
ca_import( ca_item( 603, array( 'Brand' => 'Acme', 'Material' => 'Steel' ), array( '3000', 'Pre-owned', null ) ) );
check( 'a full read with no note: the seller removed it on eBay, so Condition Notes is taken off', array( isset( fw_attrs( 603 )['condition-notes'] ), ca_marker( 603 ), ca_said( 603 )[0] ), array( false, array( 'wrote' => array( 'Condition' => true ), 'condition_id' => '3000' ), 'Condition Notes removed: eBay has none for the listing now' ) );

ca_import( ca_item( 603, array( 'Brand' => 'Acme', 'Material' => 'Steel' ), array( '3000', 'Pre-owned', 'Box dented' ) ) );
$before = array( fw_attrs( 603 ), ca_marker( 603 ) );
$GLOBALS['CA']['set'] = array();
// GetSellerEvents' row: no condition, no note - and so not a full read.
$row = array( 'ItemID' => '110000000603', 'Title' => 'Card 603', 'SKU' => 'SKU-603', 'Site' => 'US', 'Quantity' => '3', 'ListingType' => 'FixedPriceItem', 'SellingStatus' => array( 'ListingStatus' => 'Active', 'QuantitySold' => '0', 'CurrentPrice' => '25.0' ), 'ListingDetails' => array( 'StartTime' => '2026-01-05T10:00:00.000Z', 'EndTime' => '2026-12-05T10:00:00.000Z' ), 'ItemSpecifics' => array( 'NameValueList' => array( array( 'Name' => 'Brand', 'Value' => 'Acme' ) ) ), 'PictureDetails' => array( 'PictureURL' => 'https://i.ebayimg.com/images/g/AAA/s-l1600.jpg' ) );
ca_import( $row, false );
check( 'a read that does not carry the fields (the list of changes\' row): note and condition as they were, nothing set', array( fw_attrs( 603 ) === $before[0], ca_marker( 603 ) === $before[1], $GLOBALS['CA']['set'][603] ?? 0 ), array( true, true, 0 ) );
// A read that is not full but does carry them (as the mapper's own reads of a
// relist followed or a link by mark may): still not eBay's word on it.
$light = ca_item( 603, array( 'Brand' => 'Acme', 'Material' => 'Steel' ), array( '3000', 'Used', 'Scuffed corner' ) );
check( 'a read that is not full but carries them: nothing of the condition in its map', array_key_exists( 'condition', $mapper->map_ebay_to_woo( $light ) ), false );
ca_import( $light, false );
check( '  nothing set, note and condition as they were', array( fw_attrs( 603 ) === $before[0], ca_marker( 603 ) === $before[1], $GLOBALS['CA']['set'][603] ?? 0 ), array( true, true, 0 ) );
ca_import( ca_item( 603, array( 'Brand' => 'Acme', 'Material' => 'Steel' ), array( null, null, null ) ) );
check( 'a full read naming no condition at all: Condition left as it is (never taken off for it), the note taken off', array( fw_attrs( 603 )['condition'] ?? null, isset( fw_attrs( 603 )['condition-notes'] ) ), array( 'Condition: Pre-owned @9 [hidden]', false ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nGETITEM IS EBAY'S WORD; A PAGE OF THE FULL SYNC'S GETSELLERLIST ADDS OR UPDATES, NEVER TAKES OFF\n" . str_repeat( '=', 124 ) . "\n";

fw_fresh();
ca_set( true );
$page = TCGiant_Sync_Mapper::READ_PAGE;
ca_listing( 606, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 606, array( 'Brand' => 'Acme' ), array( '3000', 'Used', 'Corner ding.' ) ) );
$before               = array( fw_attrs( 606 ), ca_marker( 606 ), ca_said( 606 ) );
$GLOBALS['CA']['set'] = array();
ca_import( ca_item( 606, array( 'Brand' => 'Acme' ), array( '3000', 'Used', null ) ), $page );
ca_import( ca_item( 606, array( 'Brand' => 'Acme' ), array( '3000', 'Used', '' ) ), $page );
check( 'Fetch Inventory after GetItem: a page without the note, or with it empty, leaves it - nothing set, the record as it was, nothing said', array( fw_attrs( 606 ) === $before[0], ca_marker( 606 ) === $before[1], ca_said( 606 ) === $before[2], $GLOBALS['CA']['set'][606] ?? 0 ), array( true, true, true, 0 ) );
check( '  (the note there all along)', fw_attrs( 606 )['condition-notes'] ?? null, 'Condition Notes: Corner ding. @2' );
ca_import( ca_item( 606, array( 'Brand' => 'Acme' ), array( '3000', 'Pre-owned', 'Corner ding, crease.' ) ), $page );
check( '  a page with another condition and note: both updated, in their places, said', array( fw_attrs( 606 )['condition'], fw_attrs( 606 )['condition-notes'], array_slice( ca_said( 606 ), 0, 2 ) ), array( 'Condition: Pre-owned @1', 'Condition Notes: Corner ding, crease. @2', array( 'Condition from eBay: Pre-owned', 'Condition Notes from eBay updated' ) ) );
ca_listing( 607, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 607, array( 'Brand' => 'Acme' ), array( '3000', 'Used', 'Box worn.' ) ), $page );
check( '  a page adds both to a product without them', array( fw_attrs( 607 ), ca_marker( 607 ) ), array( array( 'brand' => 'Brand: Acme @0', 'condition' => 'Condition: Used @1', 'condition-notes' => 'Condition Notes: Box worn. @2' ), array( 'wrote' => array( 'Condition' => true, 'Condition Notes' => true ), 'condition_id' => '3000' ) ) );
ca_import( ca_item( 606, array( 'Brand' => 'Acme' ), array( '3000', 'Pre-owned', null ) ) );
check( 'then GetItem without the note: eBay\'s word, so taken off, and said', array( isset( fw_attrs( 606 )['condition-notes'] ), ca_marker( 606 ), ca_said( 606 )[0] ), array( false, array( 'wrote' => array( 'Condition' => true ), 'condition_id' => '3000' ), 'Condition Notes removed: eBay has none for the listing now' ) );

// A card's condition is named by its descriptors, which a page may not carry:
// without them a page leaves a grade, or a card condition, named from the
// read's own ConditionID; one named from another - the card revised on eBay
// since - it names afresh by eBay's own name, refined by the next read that
// carries them (fix round 3).
$card = ca_import( ca_item( 608, array(), array( '2750', 'Graded', null ), $PSA_9 ) );
check( 'a graded card read by GetItem: "Condition" by its grade, recorded with the ConditionID it was named from', array( fw_attrs( $card )['condition'] ?? null, ca_marker( $card ) ), array( 'Condition: Graded - PSA 9 @0', array( 'wrote' => array( 'Condition' => true ), 'condition_id' => '2750' ) ) );
$GLOBALS['CA']['set'] = array();
ca_import( ca_item( 608, array(), array( '2750', 'Graded', null ) ), $page );
check( '  a page of the same condition without its descriptors: the grade left as it is, eBay\'s "Graded" never in its place, nothing set or said', array( fw_attrs( $card )['condition'] ?? null, ca_said( $card ), $GLOBALS['CA']['set'][ $card ] ?? 0 ), array( 'Condition: Graded - PSA 9 @0', array( 'Condition from eBay: Graded - PSA 9' ), 0 ) );
ca_import( ca_item( 608, array(), array( '4000', 'Ungraded', null ) ), $page );
check( '  revised to ungraded on eBay, a page without its descriptors: eBay\'s "Ungraded" in place of a grade the card no longer has, said, recorded', array( fw_attrs( $card )['condition'] ?? null, ca_said( $card )[0], ca_marker( $card ) ), array( 'Condition: Ungraded @0', 'Condition from eBay: Ungraded', array( 'wrote' => array( 'Condition' => true ), 'condition_id' => '4000' ) ) );
$GLOBALS['CA']['set'] = array();
ca_import( ca_item( 608, array(), array( '4000', 'Ungraded', null ) ), $page );
check( '  the next page without them: named from its own ConditionID, so left as it is, nothing set', array( fw_attrs( $card )['condition'] ?? null, $GLOBALS['CA']['set'][ $card ] ?? 0 ), array( 'Condition: Ungraded @0', 0 ) );
ca_import( ca_item( 608, array(), array( '4000', 'Ungraded', null ), $NEAR_MINT ) );
check( '  then GetItem with them: refined to the card condition', fw_attrs( $card )['condition'] ?? null, 'Condition: Near Mint or Better @0' );
ca_import( ca_item( 608, array(), array( '2750', 'Graded', null ) ), $page );
check( '  graded on eBay again, a page without its descriptors: eBay\'s "Graded" in place of the card condition, said', array( fw_attrs( $card )['condition'] ?? null, ca_said( $card )[0] ), array( 'Condition: Graded @0', 'Condition from eBay: Graded' ) );
ca_import( ca_item( 608, array(), array( '2750', 'Graded', null ), ca_descriptors( array( 27501 => '275010', 27502 => '275024' ) ) ) );
check( '  then GetItem with them: refined to its grade', fw_attrs( $card )['condition'] ?? null, 'Condition: Graded - PSA 8 @0' );
ca_import( ca_item( 608, array(), array( '2750', 'Graded', null ), $PSA_9 ), $page );
check( '  regraded on eBay, a page with its descriptors: follows', fw_attrs( $card )['condition'] ?? null, 'Condition: Graded - PSA 9 @0' );
$plain = ca_import( ca_item( 610, array(), array( '3000', 'Used', null ) ), $page );
ca_import( ca_item( 610, array(), array( '1000', 'New', null ) ), $page );
check( '  any other condition, which has no descriptors: a page names it', fw_attrs( $plain )['condition'] ?? null, 'Condition: New @0' );

// A product with no "Condition" yet (Fetch Inventory after turning it on): a
// page names a card even without its descriptors - by those recorded at an
// earlier read of the same condition, else by eBay's own name, refined at the
// listing's next read that carries them (fix round 2).
ca_listing( 6081, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 6081, array( 'Brand' => 'Acme' ), array( '2750', 'Graded', null ) ), $page );
check( 'no "Condition" yet, a page naming a graded card without its descriptors, none recorded: eBay\'s own name written, recorded, said', array( fw_attrs( 6081 ), ca_marker( 6081 ), ca_said( 6081 ) ), array( array( 'brand' => 'Brand: Acme @0', 'condition' => 'Condition: Graded @1' ), array( 'wrote' => array( 'Condition' => true ), 'condition_id' => '2750' ), array( 'Condition from eBay: Graded' ) ) );
$GLOBALS['CA']['set'] = array();
ca_import( ca_item( 6081, array( 'Brand' => 'Acme' ), array( '2750', 'Graded', null ) ), $page );
check( '  the next page without them: an existing grade, so left as it is, nothing set or said', array( fw_attrs( 6081 )['condition'] ?? null, count( ca_said( 6081 ) ), $GLOBALS['CA']['set'][6081] ?? 0 ), array( 'Condition: Graded @1', 1, 0 ) );
ca_import( ca_item( 6081, array( 'Brand' => 'Acme' ), array( '2750', 'Graded', null ), ca_descriptors( array( 27501 => '275010', 27502 => '275022' ) ) ) );
check( '  then GetItem with them: refined to the catalogue\'s name, in its place, said', array( fw_attrs( 6081 )['condition'] ?? null, ca_said( 6081 )[0] ), array( 'Condition: Graded - PSA 9 @1', 'Condition from eBay: Graded - PSA 9' ) );
ca_import( ca_item( 6081, array( 'Brand' => 'Acme' ), array( '2750', 'Graded', null ) ), $page );
check( '  and a page without them after that: the grade kept, never "Graded" again', fw_attrs( 6081 )['condition'] ?? null, 'Condition: Graded - PSA 9 @1' );
ca_listing( 6082, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import', '_ebay_live' => array( 'item_id' => '110000006082', 'condition_id' => '4000', 'descriptors' => array( array( 'name' => '40001', 'value' => '400010' ) ) ) ) );
ca_import( ca_item( 6082, array( 'Brand' => 'Acme' ), array( '4000', 'Ungraded', null ) ), $page );
check( 'no "Condition" yet, a page without descriptors, the record holding them from an earlier read of the same condition: the catalogue\'s name', array( fw_attrs( 6082 )['condition'] ?? null, ca_marker( 6082 ) ), array( 'Condition: Near Mint or Better @1', array( 'wrote' => array( 'Condition' => true ), 'condition_id' => '4000' ) ) );
ca_listing( 6083, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import', '_ebay_live' => array( 'item_id' => '110000006083', 'condition_id' => '4000', 'descriptors' => array( array( 'name' => '40001', 'value' => '400010' ) ) ) ) );
ca_import( ca_item( 6083, array( 'Brand' => 'Acme' ), array( '2750', 'Graded', null ) ), $page );
check( '  the record\'s of another condition (ungraded then, graded now): not used - eBay\'s own name', fw_attrs( 6083 )['condition'] ?? null, 'Condition: Graded @1' );
// GetItem is eBay's word, with its descriptors or without: a card graded
// since, its descriptors not given, is "Graded", never its old condition.
$card2 = ca_import( ca_item( 6084, array(), array( '4000', 'Ungraded', null ), $NEAR_MINT ) );
ca_import( ca_item( 6084, array(), array( '2750', 'Graded', null ) ) );
check( 'a product with a card condition, then GetItem naming it graded without descriptors: eBay\'s own name in its place', fw_attrs( $card2 )['condition'] ?? null, 'Condition: Graded @0' );
// What a page compares is the ConditionID "Condition" was named from, never
// eBay's record of the listing, which every read moves - the list of
// changes' row and a relist's GetItem too, which write no attribute (fix
// round 3).
$moved = ca_import( ca_item( 6085, array(), array( '2750', 'Graded', null ), $PSA_9 ) );
ca_import( ca_item( 6085, array(), array( '4000', 'Ungraded', null ) ), false );
check( 'a graded card revised to ungraded, read first by a read that is not full: eBay\'s record says 4000, "Condition" as it was', array( $GLOBALS['W']['meta'][ $moved ][ TCGiant_Sync_Ebay_Live::META ]['condition_id'] ?? null, fw_attrs( $moved )['condition'] ?? null ), array( '4000', 'Condition: Graded - PSA 9 @0' ) );
ca_import( ca_item( 6085, array(), array( '4000', 'Ungraded', null ) ), $page );
check( '  then a page without its descriptors: "Ungraded" all the same', fw_attrs( $moved )['condition'] ?? null, 'Condition: Ungraded @0' );
$regraded = ca_import( ca_item( 6086, array(), array( '4000', 'Ungraded', null ), $NEAR_MINT ) );
ca_import( ca_item( 6086, array(), array( '2750', 'Graded', null ), $PSA_9 ), false );
ca_import( ca_item( 6086, array(), array( '2750', 'Graded', null ) ), $page );
check( 'a card graded since, its descriptors recorded by a read that is not full: a page without them names its grade by the record', fw_attrs( $regraded )['condition'] ?? null, 'Condition: Graded - PSA 9 @0' );
// Ours recorded without the ConditionID it was named from: left as it is, as
// before (never eBay's own name over a grade), until a read names it.
$unknown = ca_import( ca_item( 6087, array(), array( '2750', 'Graded', null ), $PSA_9 ) );
unset( $GLOBALS['W']['meta'][ $unknown ][ TCGiant_Sync_Exporter::CONDITION_ATTRS_META ]['condition_id'] );
ca_import( ca_item( 6087, array(), array( '4000', 'Ungraded', 'Corner ding.' ) ), $page );
check( 'ours recorded without the ConditionID it was named from, a page of another condition without descriptors: "Condition" left as it is, unsaid, still recorded without one (the note it brings added)', array( fw_attrs( $unknown )['condition'] ?? null, ca_said( $unknown ), ca_marker( $unknown ) ), array( 'Condition: Graded - PSA 9 @0', array( 'Condition Notes from eBay added', 'Condition from eBay: Graded - PSA 9' ), array( 'wrote' => array( 'Condition' => true, 'Condition Notes' => true ) ) ) );
$GLOBALS['CA']['set'] = array();
ca_import( ca_item( 6087, array(), array( '2750', 'Graded', 'Corner ding.' ), $PSA_9 ) );
check( '  then a read naming it as it is: nothing set, and the ConditionID recorded with it', array( $GLOBALS['CA']['set'][ $unknown ] ?? 0, ca_marker( $unknown ) ), array( 0, array( 'wrote' => array( 'Condition' => true, 'Condition Notes' => true ), 'condition_id' => '2750' ) ) );
ca_listing( 6088, array( array( 'Condition', 'Mint', 0 ) ), array(), array( '_ebay_origin' => 'import', '_ebay_live' => array( 'item_id' => '110000006088', 'condition_id' => '2750' ) ) );
ca_import( ca_item( 6088, array(), array( '4000', 'Ungraded', null ) ), $page );
check( 'the shop\'s own "Condition", a page of another condition without descriptors: left as it is, nothing recorded or said', array( fw_attrs( 6088 )['condition'] ?? null, ca_marker( 6088 ), ca_said( 6088 ) ), array( 'Condition: Mint @0', null, array() ) );
// GetItem is eBay's word without descriptors too: the grade recorded for its
// ConditionID names the card, where a page of the same condition leaves it.
$refine = ca_import( ca_item( 6089, array(), array( '2750', 'Graded', null ) ), $page );
ca_import( ca_item( 6089, array(), array( '2750', 'Graded', null ), $PSA_9 ), false );
ca_import( ca_item( 6089, array(), array( '2750', 'Graded', null ) ) );
check( 'a card named "Graded" by a page, its grade recorded since by a read that is not full: GetItem without descriptors names it by the record', fw_attrs( $refine )['condition'] ?? null, 'Condition: Graded - PSA 9 @0' );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nA \"|\" IN A NOTE: ONE VALUE, AS \"/\"\n" . str_repeat( '=', 124 ) . "\n";

$piped = ca_import( ca_item( 605, array(), array( '3000', 'Used', 'Box worn | cards mint|sleeved' ) ) );
check( 'kept as one value, the separator WooCommerce splits a value at made "/"', fw_attrs( $piped )['condition-notes'], 'Condition Notes: Box worn / cards mint/sleeved @1' );
check( '  read back by WooCommerce as one option', array_values( wc_get_product( $piped )->get_attributes()['condition-notes']->get_options() ), array( 'Box worn / cards mint/sleeved' ) );
$GLOBALS['CA']['set'] = array();
ca_listing( 609, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
$GLOBALS['CA']['set'] = array();
foreach ( array( 1, 2, 3 ) as $n ) {
	ca_import( ca_item( 609, array( 'Brand' => 'Acme' ), array( '3000', 'Used', 'Box &amp; lid worn' ) ) );
}
check( 'a note eBay sent with an HTML entity: decoded, as WooCommerce reads it back - three identical reads, one write', array( fw_attrs( 609 )['condition-notes'] ?? null, array_values( wc_get_product( 609 )->get_attributes()['condition-notes']->get_options() ), $GLOBALS['CA']['set'][609] ?? 0 ), array( 'Condition Notes: Box & lid worn @2', array( 'Box & lid worn' ), 1 ) );
$GLOBALS['CA']['set'] = array();

// ─────────────────────────────────────────────────────────────────────────────
echo "\nAS STORED, NOT AS A FILTER SHOWS THEM: ONE HIDDEN FROM VIEW KEPT, ONE ADDED FOR VIEW NOT SAVED\n" . str_repeat( '=', 124 ) . "\n";

fw_fresh();
ca_set( true );
// A plugin on woocommerce_product_get_attributes, played: it hides the
// shop's "Internal Code" from view, and shows one of its own.
$GLOBALS['FW']['view_attributes'] = function ( array $stored ) {
	unset( $stored['internal-code'] );
	$shown = new WC_Product_Attribute();
	$shown->set_id( 0 );
	$shown->set_name( 'Shown Only' );
	$shown->set_options( array( 'display' ) );
	$shown->set_position( 50 );
	$shown->set_visible( true );
	$shown->set_variation( false );
	$stored['shown-only'] = $shown;
	return $stored;
};
ca_listing( 618, array( array( 'Brand', 'Acme', 0 ), array( 'Internal Code', 'X-9', 1, 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
check( 'the filter, played: the view hides "Internal Code" and shows "Shown Only"; as stored, as it is', array( array_keys( wc_get_product( 618 )->get_attributes() ), array_keys( wc_get_product( 618 )->get_attributes( 'edit' ) ) ), array( array( 'brand', 'shown-only' ), array( 'brand', 'internal-code' ) ) );
ca_import( ca_item( 618, array( 'Brand' => 'Acme' ), array( '3000', 'Used', 'Corner ding.' ) ) );
check( 'a full read, the setting on: "Internal Code" kept, "Shown Only" not saved, eBay\'s two after the stored ones', fw_attrs( 618 ), array( 'brand' => 'Brand: Acme @0', 'internal-code' => 'Internal Code: X-9 @1 [hidden]', 'condition' => 'Condition: Used @2', 'condition-notes' => 'Condition Notes: Corner ding. @3' ) );
unset( $GLOBALS['FW']['view_attributes'] );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nCOLLISIONS: THE LISTING'S OWN ITEM SPECIFIC, THE SHOP'S OWN ATTRIBUTE - LEFT AS THEY ARE, SAID ONCE\n" . str_repeat( '=', 124 ) . "\n";

fw_fresh();
ca_set( true );
$own = ca_import( ca_item( 611, array( 'Brand' => 'Acme', 'condition' => 'Graded, sealed' ), array( '3000', 'Used', 'Corner ding.' ) ) );
check( 'the listing\'s own item specific "condition" (any case): kept under its name as today; eBay\'s condition not written, its note is', fw_attrs( $own ), array( 'brand' => 'Brand: Acme @0', 'condition' => 'condition: Graded, sealed @1', 'condition-notes' => 'Condition Notes: Corner ding. @2' ) );
check( '  recorded: the note written, the condition left to the listing', ca_marker( $own ), array( 'wrote' => array( 'Condition Notes' => true ), 'said' => array( 'Condition' => 'listing' ) ) );
check( '  said in the sync log', ca_said( $own ), array( 'Condition from eBay not written: the listing has its own item specific "Condition", kept as before', 'Condition Notes from eBay added' ) );
ca_import( ca_item( 611, array( 'Brand' => 'Acme', 'condition' => 'Graded, sealed' ), array( '3000', 'Used', 'Corner ding.' ) ) );
check( '  read again: said once, not at each read', count( ca_said( $own ) ), 2 );
ca_set( false );
$own_off = ca_import( ca_item( 612, array( 'Brand' => 'Acme', 'condition' => 'Graded, sealed' ), array( '3000', 'Used', 'Corner ding.' ) ) );
check( '  pushed: its item specifics exactly as with the setting off - its "condition" sent as ever, the note not', array( ca_specifics( $own ) === ca_specifics( $own_off ), false !== strpos( ca_specifics( $own ), '<Value>Graded, sealed</Value>' ), false !== strpos( ca_specifics( $own ), 'Corner' ) ), array( true, true, false ) );
ca_set( true );

ca_listing( 613, array( array( 'Brand', 'Acme', 0 ), array( 'Condition Notes', 'Checked by the shop', 1 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 613, array( 'Brand' => 'Acme' ), array( '3000', 'Used', 'Corner ding.' ) ) );
check( 'the shop\'s own "Condition Notes", made by hand: never written over; eBay\'s condition added beside it', fw_attrs( 613 ), array( 'brand' => 'Brand: Acme @0', 'condition-notes' => 'Condition Notes: Checked by the shop @1', 'condition' => 'Condition: Used @2' ) );
check( '  recorded and said once', array( ca_marker( 613 ), ca_said( 613 ) ), array( array( 'wrote' => array( 'Condition' => true ), 'said' => array( 'Condition Notes' => 'shop' ), 'condition_id' => '3000' ), array( 'Condition from eBay: Used', 'Condition Notes from eBay not written: the product has its own attribute "Condition Notes", left as it is' ) ) );
ca_import( ca_item( 613, array( 'Brand' => 'Acme' ), array( '3000', 'Used', 'Corner ding, and a crease.' ) ) );
check( '  read again with another note: still the shop\'s, not said again', array( fw_attrs( 613 )['condition-notes'], count( ca_said( 613 ) ) ), array( 'Condition Notes: Checked by the shop @1', 2 ) );
check( '  pushed: the shop\'s own goes as an item specific, as any attribute of the shop\'s; eBay\'s condition does not', array( false !== strpos( ca_specifics( 613 ), '<Value>Checked by the shop</Value>' ), false !== strpos( ca_specifics( 613 ), '<Value>Used</Value>' ) ), array( true, false ) );

$pa  = fw_global_attribute( 'condition', 'Condition' );
$pam = fw_shop_term( $pa, 'Mint' );
ca_listing( 614, array( array( 'Brand', 'Acme', 0 ), array( $pa, array( $pam ), 1 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 614, array( 'Brand' => 'Acme' ), array( '3000', 'Used', null ) ) );
check( 'the shop\'s own global attribute labelled "Condition": its term as it was, nothing added, said once', array( fw_attrs( 614 ), ca_marker( 614 ), ca_said( 614 ) ), array( array( 'brand' => 'Brand: Acme @0', 'pa_condition' => 'pa_condition: Mint @1' ), array( 'said' => array( 'Condition' => 'shop' ) ), array( 'Condition from eBay not written: the product has its own attribute "Condition", left as it is' ) ) );

// eBay's condition written; then the listing gains an item specific of the
// name. Overwrite Attributes No: the shop's attributes stay; eBay's
// condition, the feature's by the record, is taken off, so nothing out of
// date is left (fix round 1).
$GLOBALS['CA']['set'] = array();
ca_listing( 615, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 615, array( 'Brand' => 'Acme' ), array( '3000', 'Used', null ) ) );
ca_import( ca_item( 615, array( 'Brand' => 'Acme', 'Condition' => 'Graded' ), array( '3000', 'Used', null ) ) );
check( 'then the listing has its own "Condition", Overwrite Attributes No: eBay\'s taken off, no longer recorded, said once', array( fw_attrs( 615 ), ca_marker( 615 ), ca_said( 615 ) ), array( array( 'brand' => 'Brand: Acme @0' ), array( 'said' => array( 'Condition' => 'listing' ) ), array( 'Condition from eBay removed: the listing has its own item specific "Condition"', 'Condition from eBay: Used' ) ) );
check( '  so not pushed', strpos( ca_specifics( 615 ), 'Condition' ), false );
ca_set( true, true );
ca_import( ca_item( 615, array( 'Brand' => 'Acme', 'Condition' => 'Graded' ), array( '3000', 'Used', null ) ) );
check( '  Overwrite Attributes Yes: the listing\'s own item specific in its place, as today, no longer the feature\'s - and pushed, as today', array( fw_attrs( 615 ), ca_marker( 615 ), false !== strpos( ca_specifics( 615 ), '<Value>Graded</Value>' ) ), array( array( 'brand' => 'Brand: Acme @0', 'condition' => 'Condition: Graded @1' ), array( 'said' => array( 'Condition' => 'listing' ) ), true ) );
ca_set( true );

// A global attribute of the shop's beside eBay's condition: still the
// shop's, and sent as ever - only a global Filterable made from one of the
// two names is the feature's.
$pc  = fw_global_attribute( 'colour', 'Colour' );
$pcr = fw_shop_term( $pc, 'Red' );
ca_listing( 616, array( array( 'Brand', 'Acme', 0 ), array( $pc, array( $pcr ), 1 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 616, array( 'Brand' => 'Acme' ), array( '3000', 'Used', null ) ) );
check( 'the shop\'s own global attribute of another name beside eBay\'s condition: sent as an item specific, as ever; eBay\'s condition not', array( ca_marker( 616 ), false !== strpos( ca_specifics( 616 ), '<Value>Red</Value>' ), false !== strpos( ca_specifics( 616 ), '<Value>Used</Value>' ) ), array( array( 'wrote' => array( 'Condition' => true ), 'condition_id' => '3000' ), true, false ) );

// The listing's own "Condition" taken off on eBay: eBay's written from then
// on, and the record of the clash cleared, so a later one is said again.
ca_listing( 617, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 617, array( 'Brand' => 'Acme', 'Condition' => 'Graded' ), array( '3000', 'Used', null ) ) );
ca_import( ca_item( 617, array( 'Brand' => 'Acme' ), array( '3000', 'Used', null ) ) );
check( 'the listing\'s own "Condition" taken off on eBay: eBay\'s condition written, the record of the clash cleared', array( fw_attrs( 617 )['condition'] ?? null, ca_marker( 617 ) ), array( 'Condition: Used @1', array( 'wrote' => array( 'Condition' => true ), 'condition_id' => '3000' ) ) );

// Ours written; then the listing gains its own "Condition Notes" and eBay's
// note changes, Overwrite Attributes No: ours, by the record, taken off -
// nothing out of date left - and said once.
ca_listing( 619, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 619, array( 'Brand' => 'Acme' ), array( '3000', 'Used', 'Corner ding.' ) ) );
ca_import( ca_item( 619, array( 'Brand' => 'Acme', 'Condition Notes' => 'Checked' ), array( '3000', 'Used', 'Corner ding, crease.' ) ) );
check( 'then the listing has its own "Condition Notes" and eBay\'s note changed, Overwrite Attributes No: ours taken off, said', array( fw_attrs( 619 ), ca_marker( 619 ), ca_said( 619 )[0] ), array( array( 'brand' => 'Brand: Acme @0', 'condition' => 'Condition: Used @1' ), array( 'wrote' => array( 'Condition' => true ), 'said' => array( 'Condition Notes' => 'listing' ), 'condition_id' => '3000' ), 'Condition Notes from eBay removed: the listing has its own item specific "Condition Notes"' ) );
ca_import( ca_item( 619, array( 'Brand' => 'Acme', 'Condition Notes' => 'Checked' ), array( '3000', 'Used', 'Corner ding, crease, and a tear.' ) ) );
check( '  read again: nothing more said or written, and nothing of it pushed', array( count( ca_said( 619 ) ), isset( fw_attrs( 619 )['condition-notes'] ), strpos( ca_specifics( 619 ), 'Corner' ) ), array( 3, false, false ) );

// Ours written; then the listing has its own "Condition" and Overwrite
// Attributes is Yes: the import writes the listing's own in its place, which
// is kept - not taken off as ours - and no longer recorded.
ca_listing( 6151, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 6151, array( 'Brand' => 'Acme' ), array( '3000', 'Used', null ) ) );
ca_set( true, true );
ca_import( ca_item( 6151, array( 'Brand' => 'Acme', 'Condition' => 'Graded' ), array( '3000', 'Used', null ) ) );
ca_set( true );
check( 'ours, then the listing\'s own "Condition" with Overwrite Attributes Yes: the listing\'s written in its place and kept, no longer recorded, said, pushed', array( fw_attrs( 6151 ), ca_marker( 6151 ), ca_said( 6151 )[0], false !== strpos( ca_specifics( 6151 ), '<Value>Graded</Value>' ) ), array( array( 'brand' => 'Brand: Acme @0', 'condition' => 'Condition: Graded @1' ), array( 'said' => array( 'Condition' => 'listing' ) ), 'Condition from eBay not written: the listing has its own item specific "Condition", kept as before', true ) );

// Ours written; then the shop adds its own global "Condition" beside it:
// the shop's kept and sent, ours taken off, said once.
$pac = fw_shop_term( $pa, 'Excellent' );
ca_listing( 620, array( array( 'Brand', 'Acme', 0 ), array( 'Condition', 'Used', 1 ), array( $pa, array( $pac ), 2 ) ), array(), array( '_ebay_origin' => 'import', TCGiant_Sync_Exporter::CONDITION_ATTRS_META => array( 'wrote' => array( 'Condition' => true ) ) ) );
ca_import( ca_item( 620, array( 'Brand' => 'Acme' ), array( '3000', 'Pre-owned', null ) ) );
check( 'ours, then the shop\'s own global "Condition" beside it: the shop\'s kept, ours taken off, said once', array( fw_attrs( 620 ), ca_marker( 620 ), ca_said( 620 ) ), array( array( 'brand' => 'Brand: Acme @0', 'pa_condition' => 'pa_condition: Excellent @2' ), array( 'said' => array( 'Condition' => 'shop' ) ), array( 'Condition from eBay removed: the product has its own attribute "Condition"' ) ) );
ca_import( ca_item( 620, array( 'Brand' => 'Acme' ), array( '3000', 'Pre-owned', null ) ) );
check( '  read again: nothing more said; the shop\'s sent as an item specific, as any of the shop\'s', array( count( ca_said( 620 ) ), false !== strpos( ca_specifics( 620 ), '<Value>Excellent</Value>' ), strpos( ca_specifics( 620 ), 'Pre-owned' ) ), array( 1, true, false ) );

// Ours, the shop's own global "Condition" added beside it, and the listing's
// own "Condition" with Overwrite Attributes Yes, all in one read: the item
// specifics' merge keeps the shop's in place of the listing's, as before
// 3.50.0, so ours was not written over - taken off, the shop's alone, after
// ours or before it in the list (review 2's X3, X3b; fix round 2).
foreach ( array( 711 => 'after', 713 => 'before' ) as $id => $where ) {
	$list = 'after' === $where
		? array( array( 'Brand', 'Acme', 0 ), array( 'Condition', 'Used', 1 ), array( $pa, array( $pac ), 2 ) )
		: array( array( $pa, array( $pac ), 0 ), array( 'Brand', 'Acme', 1 ), array( 'Condition', 'Used', 2 ) );
	ca_listing( $id, $list, array(), array( '_ebay_origin' => 'import', TCGiant_Sync_Exporter::CONDITION_ATTRS_META => array( 'wrote' => array( 'Condition' => true ) ) ) );
	ca_set( true, true );
	ca_import( ca_item( $id, array( 'Brand' => 'Acme', 'Condition' => 'Graded' ), array( '3000', 'Used', null ) ) );
	ca_set( true );
	$x3 = fw_attrs( $id );
	unset( $x3['brand'] );
	check( 'ours, the shop\'s global "Condition" ' . $where . ' it, and the listing\'s own "Condition" under Overwrite Yes in one read: the shop\'s alone, ours taken off, said; the shop\'s sent', array( $x3, ca_marker( $id ), ca_said( $id ), false !== strpos( ca_specifics( $id ), '<Value>Excellent</Value>' ), strpos( ca_specifics( $id ), 'Used' ), strpos( ca_specifics( $id ), 'Graded' ) ), array( array( 'pa_condition' => 'pa_condition: Excellent @' . ( 'after' === $where ? 2 : 0 ) ), array( 'said' => array( 'Condition' => 'listing' ) ), array( 'Condition from eBay removed: the listing has its own item specific "Condition"' ), true, false, false ) );
}

// A read with nothing to say of it says nothing, even where the listing has
// its own.
ca_listing( 610, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 610, array( 'Brand' => 'Acme', 'Condition' => 'Graded' ), array( null, null, null ) ) );
check( 'the listing\'s own "Condition", and a read naming no condition: nothing said of it, nothing recorded', array( ca_said( 610 ), ca_marker( 610 ) ), array( array(), null ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nTRADING CARDS AND COINS: THE CATALOGUE'S NAMES, ELSE EBAY'S\n" . str_repeat( '=', 124 ) . "\n";

fw_fresh();
ca_set( true );
$c = array(
	'graded card'            => array( 621, '2750', 'Graded', array( 27501 => '275010', 27502 => '275022', 27503 => '#12345678' ) ),
	'graded card, 9.5'       => array( 622, '2750', 'Graded', array( 27501 => '275013', 27502 => '275021' ) ),
	'ungraded card'          => array( 623, '4000', 'Ungraded', array( 40001 => '400010' ) ),
	'graded coin'            => array( 624, '2750', 'Graded', array( 1 => '15', 3 => '18', 4 => '32' ) ),
	'ungraded coin'          => array( 625, '4000', 'Ungraded', array( 2 => '7' ) ),
	'unknown card condition' => array( 626, '4000', 'Ungraded', array( 40001 => '400099' ) ),
	'unknown grader'         => array( 627, '2750', 'Graded', array( 27501 => '279999', 27502 => '275022' ) ),
	'unknown grade'          => array( 628, '2750', 'Graded', array( 27501 => '275010', 27502 => '279999' ) ),
	'no descriptors'         => array( 629, '2750', 'Graded', array() ),
	'a grader named in full' => array( 630, '2750', 'Graded', array( 27501 => '2750126', 27502 => '275020' ) ),
);
$got = array();
$ids = array();
foreach ( $c as $label => $one ) {
	$id            = ca_import( ca_item( $one[0], array(), array( $one[1], $one[2], null ), $one[3] ? ca_descriptors( $one[3] ) : array() ) );
	$got[ $label ] = fw_attrs( $id )['condition'] ?? null;
	$ids[ $label ] = $id;
}
check( 'each as the catalogue names it, or eBay\'s own name where it names none', $got, array(
	'graded card'            => 'Condition: Graded - PSA 9 @0',
	'graded card, 9.5'       => 'Condition: Graded - BGS 9.5 @0',
	'ungraded card'          => 'Condition: Near Mint or Better @0',
	'graded coin'            => 'Condition: Graded - NGC MS/PR 70 @0',
	'ungraded coin'          => 'Condition: Uncirculated @0',
	'unknown card condition' => 'Condition: Ungraded @0',
	'unknown grader'         => 'Condition: Graded @0',
	'unknown grade'          => 'Condition: Graded @0',
	'no descriptors'         => 'Condition: Graded @0',
	'a grader named in full' => 'Condition: Graded - ' . array_search( '2750126', TCGiant_Sync_Catalog::GRADERS_TCG, true ) . ' 10 @0',
) );
// A page of GetSellerList may answer without the descriptors: "Condition"
// left as it is. GetItem without them would keep the ones recorded
// (TCGiant_Sync_Ebay_Live::merge()), and so the name.
ca_import( ca_item( 621, array(), array( '2750', 'Graded', null ) ), TCGiant_Sync_Mapper::READ_PAGE );
check( 'a page of GetSellerList without its descriptors: the name the last read gave kept, not "Graded"', fw_attrs( $ids['graded card'] )['condition'] ?? null, 'Condition: Graded - PSA 9 @0' );
ca_import( ca_item( 621, array(), array( '2750', 'Graded', null ) ) );
check( '  GetItem without them: the recorded ones kept, and so the name', fw_attrs( $ids['graded card'] )['condition'] ?? null, 'Condition: Graded - PSA 9 @0' );
ca_import( ca_item( 621, array(), array( '2750', 'Graded', null ), ca_descriptors( array( 27501 => '275016', 27502 => '275024' ) ) ) );
check( '  regraded on eBay: follows', fw_attrs( $ids['graded card'] )['condition'] ?? null, 'Condition: Graded - SGC 8 @0' );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nNEVER SENT BACK: ADD, UPDATE, VERIFY, A RELIST AND A TEMPLATE'S RENDER BYTE FOR BYTE WITHOUT THEM\n" . str_repeat( '=', 124 ) . "\n";

/** A push (do_push()). */
function ca_push( WC_Product $product ) {
	return private_method( 'TCGiant_Sync_Exporter', 'do_push' )->invoke( exporter(), $product );
}

/** Every Trading call since the last asked, its UUID taken out. */
function ca_bodies() {
	$out = array();
	foreach ( $GLOBALS['API']->calls as $call ) {
		$out[] = array( $call[0], preg_replace( '#<UUID>[0-9a-fA-F]+</UUID>\n?#', '', (string) $call[1] ) );
	}
	$GLOBALS['API']->calls = array();
	return $out;
}

/**
 * The same shop pushed, its products carrying eBay's condition and note as
 * the setting writes them, or not: every Trading call's body, each Verify
 * body, each description's render and content hash, each aspects panel.
 */
function ca_pushed( $with, $template, $global = false ) {
	fw_fresh();
	ca_set( true );
	if ( $template ) {
		$tpl                             = make_template( array( 'name' => 'Clean', 'html' => '<h1>{{title}}</h1><p>{{attr.brand}} / {{attr.condition}} / {{attr.condition-notes}} / {{attr.pa_condition}}</p>{{{description}}}{{{specifics_table}}}', 'css' => 'h1{font-size:20px}' ) );
		$settings                        = TCGiant_Sync_Templates::default_settings();
		$settings['default_template_id'] = $tpl;
		update_option( TCGiant_Sync_Templates::SETTINGS_OPTION, $settings );
	}
	foreach ( array( 921, 922, 923, 924, 925 ) as $id ) {
		$GLOBALS['W']['images'][ 9000 + $id ] = 'https://shop.example/wp-content/uploads/item-' . $id . '.jpg';
	}
	$ours = function ( $at ) use ( $with ) {
		return $with ? array( array( 'Condition', 'Used', $at ), array( 'Condition Notes', 'Corner ding / crease', $at + 1 ) ) : array();
	};
	$mark     = $with ? array( TCGiant_Sync_Exporter::CONDITION_ATTRS_META => array( 'wrote' => array( 'Condition' => true, 'Condition Notes' => true ) ) ) : array();
	$imported = array( '_ebay_origin' => 'import', '_ebay_live' => array( 'item_id' => '110000000923', 'category_id' => '183454', 'condition_id' => '3000', 'condition_description' => 'Corner ding | crease', 'policies' => array( 'shipping' => '1', 'return' => '2', 'payment' => '3' ), 'location' => 'Columbus, OH' ) );
	$products = array();
	// A new listing; an Update of a pushed one; an Update of an imported one
	// that keeps eBay's values; one with no description of its own.
	$products[] = fw_listing( 921, array_merge( array( array( 'Brand', 'Pokemon', 0 ), array( 'Card Name', 'Charizard', 1 ) ), $ours( 2 ) ), array( 'image_id' => 9921 ), $mark + array( '_ebay_item_id' => null, '_ebay_listing_status' => null, '_ebay_export_last_pushed' => null, '_ebay_origin' => null, '_ebay_site' => null ) );
	$products[] = fw_listing( 922, array_merge( $ours( 0 ), array( array( 'Card Name', 'Pikachu', 2 ), array( 'Brand', 'Pokemon', 3 ) ) ), array( 'image_id' => 9922 ), $mark );
	$products[] = fw_listing( 923, array_merge( array( array( 'Brand', 'Wizards', 0 ) ), $ours( 1 ) ), array( 'image_id' => 9923 ), $mark + $imported );
	$products[] = fw_listing( 924, array_merge( array( array( 'Set', 'Base Set', 0 ) ), $ours( 1 ), array( array( 'Brand', 'Pokemon', 3 ) ) ), array( 'image_id' => 9924, 'description' => '' ), $mark );
	// An imported auction that has ended: the push relists it, with its
	// title, description and photos (RelistItem).
	fw_listing( 925, array_merge( array( array( 'Brand', 'Wizards', 0 ) ), $ours( 1 ) ), array( 'image_id' => 9925, 'description' => '' ), $mark + array( '_ebay_listing_type' => 'Chinese', '_ebay_origin' => 'import', '_ebay_live' => array( 'item_id' => '110000000925', 'category_id' => '183454', 'condition_id' => '3000' ) ) );
	if ( $global ) {
		fw_count();
		fw_choose( array( 'Brand', 'Condition' ) );
	}
	$GLOBALS['API']->calls = array();
	foreach ( $products as $product ) {
		ca_push( wc_get_product( $product->get_id() ) );
	}
	$GLOBALS['API']->answers['ReviseItem'] = new WP_Error( 'api_error', 'Auction has already been closed.' );
	$GLOBALS['API']->answers['GetItem']    = array( 'Ack' => 'Success', 'Item' => array( 'ItemID' => '110000000925', 'ListingType' => 'Chinese', 'Quantity' => '1', 'ConditionID' => '3000', 'StartPrice' => '20.0', 'SellingStatus' => array( 'QuantitySold' => '0', 'ListingStatus' => 'Completed' ), 'Site' => 'US', 'PrimaryCategory' => array( 'CategoryID' => '183454' ) ) );
	ca_push( wc_get_product( 925 ) );
	unset( $GLOBALS['API']->answers['ReviseItem'], $GLOBALS['API']->answers['GetItem'] );
	$out = array( 'calls' => ca_bodies() );
	foreach ( array( 921, 922, 923, 924, 925 ) as $id ) {
		$product               = wc_get_product( $id );
		$render                = described( $product );
		$out['verify'][ $id ]  = item_xml( $product, push_settings( $product ) );
		$out['render'][ $id ]  = array( $render['html'], $render['content_hash'] );
		$out['warned'][ $id ]  = (array) ( $render['warnings'] ?? array() );
		$out['aspects'][ $id ] = exporter()->describe_aspects( $product, push_settings( $product ) );
		$out['resend'][ $id ]  = exporter()->resend_description( $product, exporter()->resend_settings( $product ) )['content_hash'];
	}
	$out['attrs'] = fw_attrs( 922 );
	return $out;
}
foreach ( array( 'no template' => array( false, false ), 'a template as the default' => array( true, false ), 'Condition chosen as a filterable item specific, with the template' => array( true, true ) ) as $label => $how ) {
	$without = ca_pushed( false, $how[0], $how[1] );
	$with    = ca_pushed( true, $how[0], $how[1] );
	check( $label . ': Add, three Updates, and the relist\'s Revise, GetItem and RelistItem, byte for byte', array( array_column( $with['calls'], 0 ), $with['calls'] === $without['calls'] ), array( array( 'AddFixedPriceItem', 'ReviseFixedPriceItem', 'ReviseFixedPriceItem', 'ReviseFixedPriceItem', 'ReviseItem', 'GetItem', 'RelistItem' ), true ) );
	check( '  five Verify bodies, renders and content hashes, aspects panels, re-send hashes: each the same', array( $with['verify'] === $without['verify'], $with['render'] === $without['render'], $with['aspects'] === $without['aspects'], $with['resend'] === $without['resend'] ), array( true, true, true, true ) );
	check( '  the imported one\'s Update, its record holding eBay\'s note as TCGiant_Sync_Ebay_Live keeps it: sends no note, so eBay keeps its own, with them or without', array( TCGiant_Sync_Ebay_Live::from_item( array( 'ItemID' => '1', 'ConditionDescription' => 'x' ) )['condition_description'] ?? null, strpos( $with['calls'][2][1], 'ConditionDescription' ), strpos( $with['calls'][2][1], 'Corner' ), $with['calls'][2][1] === $without['calls'][2][1] ), array( 'x', false, false, true ) );
	check( '  and the products did carry them', array_values( array_intersect_key( $with['attrs'], array( 'condition' => 1, 'pa_condition' => 1, 'condition-notes' => 1 ) ) ), $how[1] ? array( 'pa_condition: Used @0', 'Condition Notes: Corner ding / crease @1' ) : array( 'Condition: Used @0', 'Condition Notes: Corner ding / crease @1' ) );
	if ( ! $how[0] ) {
		check( '  the plain description of a product with none: its attributes by value, as before, the condition not among them', array( false !== strpos( $with['calls'][3][1], '<strong>Set:</strong> Base Set<br><strong>Brand:</strong> Pokemon' ), false !== strpos( $with['calls'][3][1], 'Used' ) ), array( true, false ) );
	} else {
		check( '  the template\'s {{attr.brand}} as before; {{attr.condition}} and {{attr.condition-notes}} empty, as without them', false !== strpos( $with['calls'][1][1], '<p>Pokemon /  /  / </p>' ), true );
		check( '  the render\'s warning says why: eBay\'s own condition, on the product only - {{attr.pa_condition}} too, once Filterable made it global (fix round 2); without them, that there is none', array(
			in_array( 'This product\'s "condition" is eBay\'s own condition, shown on the product only and never sent to eBay, so {{attr.condition}} rendered empty.', $with['warned'][922], true ),
			in_array( 'This product\'s "condition-notes" is eBay\'s own condition, shown on the product only and never sent to eBay, so {{attr.condition-notes}} rendered empty.', $with['warned'][922], true ),
			in_array( 'This product has no attribute "condition", so {{attr.condition}} rendered empty.', $without['warned'][922], true ),
			in_array( $how[1] ? 'This product\'s "pa_condition" is eBay\'s own condition, shown on the product only and never sent to eBay, so {{attr.pa_condition}} rendered empty.' : 'This product has no attribute "pa_condition", so {{attr.pa_condition}} rendered empty.', $with['warned'][922], true ),
			in_array( 'This product has no attribute "pa_condition", so {{attr.pa_condition}} rendered empty.', $without['warned'][922], true ),
		), array( true, true, true, true, true ) );
	}
}

// The re-send's judge (3.34.0): a listing sent its template, then given
// eBay's condition by an import's write - judged as before.
fw_fresh();
roomy();
ca_set( true );
$tpl                             = make_template( array( 'name' => 'Clean', 'html' => '<h1>{{title}}</h1><p>{{attr.brand}} {{attr.condition}}</p>{{{description}}}{{{specifics_table}}}' ) );
$settings                        = TCGiant_Sync_Templates::default_settings();
$settings['default_template_id'] = $tpl;
update_option( TCGiant_Sync_Templates::SETTINGS_OPTION, $settings );
$a = fw_listing( 941, array( array( 'Brand', 'Pokemon', 0 ) ) );
sent_now( $a );
$judged = TCGiant_Sync_Template_Resend::judge( 941 );
$hash   = (string) $GLOBALS['W']['meta'][941]['_tcgiant_content_hash'];
$GLOBALS['W']['meta'][941]['_product_attributes']['condition'] = array( 'name' => 'Condition', 'value' => 'Used', 'position' => 1, 'is_visible' => 1, 'is_variation' => 0, 'is_taxonomy' => 0 );
$GLOBALS['W']['meta'][941][ TCGiant_Sync_Exporter::CONDITION_ATTRS_META ] = array( 'wrote' => array( 'Condition' => true ) );
$a = wc_get_product( 941 );
check( 'the re-send\'s judge: as before, and the content hash the listing was sent with is its render\'s now', array( TCGiant_Sync_Template_Resend::judge( 941 ), exporter()->resend_description( $a, exporter()->resend_settings( $a ) )['content_hash'] ), array( $judged, $hash ) );
check( '  (judged "unchanged"; the product did carry it)', array( $judged['verdict'], fw_attrs( 941 )['condition'] ), array( 'unchanged', 'Condition: Used @1' ) );

// A variable product carrying them: its Add, Verify and Variations as
// without them.
function ca_variable( $with ) {
	fw_fresh();
	ca_set( true );
	$GLOBALS['W']['images'][9971] = 'https://shop.example/wp-content/uploads/item-971.jpg';
	$ours = $with ? array( array( 'Condition', 'Used', 2 ), array( 'Condition Notes', 'Corner ding', 3 ) ) : array();
	$mark = $with ? array( TCGiant_Sync_Exporter::CONDITION_ATTRS_META => array( 'wrote' => array( 'Condition' => true, 'Condition Notes' => true ) ) ) : array();
	$was  = fw_listing( 971, array_merge( array( array( 'Brand', 'Pokemon', 0 ), array( 'Size', 'S | M', 1, 1, 1 ) ), $ours ), array( 'image_id' => 9971, 'type' => 'variable' ), $mark + array( '_ebay_item_id' => null, '_ebay_listing_status' => null, '_ebay_export_last_pushed' => null, '_ebay_origin' => null, '_ebay_site' => null ) );
	$parent                       = new FW_Product_Variable( 971, $was->data );
	$parent->variation_attributes = array( 'Size' => array( 'S', 'M' ) );
	$parent->children             = array( 972, 973 );
	foreach ( array( 972 => 'S', 973 => 'M' ) as $id => $size ) {
		new FW_Product_Variation( $id, array( 'name' => 'Card 971 - ' . $size, 'parent' => 971, 'size' => $size, 'sku' => 'SKU-971-' . $size, 'regular_price' => '5.00', 'stock' => 2, 'type' => 'variation' ) );
		$GLOBALS['W']['posts'][ $id ] = new WP_Post( array( 'ID' => $id, 'post_type' => 'product_variation', 'post_status' => 'publish' ) );
	}
	$GLOBALS['API']->calls = array();
	ca_push( wc_get_product( 971 ) );
	$product = wc_get_product( 971 );
	return array( 'calls' => ca_bodies(), 'verify' => item_xml( $product, push_settings( $product ) ), 'attrs' => fw_attrs( 971 ) );
}
$without = ca_variable( false );
$with    = ca_variable( true );
check( 'a variable product carrying them: its Add and its Verify byte for byte as without them', array( array_column( $with['calls'], 0 ), $with['calls'] === $without['calls'], $with['verify'] === $without['verify'] ), array( array( 'AddFixedPriceItem' ), true, true ) );
check( '  its variations sent, by their Size; the product did carry them', array( substr_count( $with['calls'][0][1] ?? '', '<Variation>' ), false !== strpos( $with['calls'][0][1] ?? '', '<VariationSpecificsSet>' ), false !== strpos( $with['calls'][0][1] ?? '', 'Corner' ), array_values( array_intersect_key( $with['attrs'], array( 'condition' => 1, 'condition-notes' => 1 ) ) ) ), array( 2, true, false, array( 'Condition: Used @2', 'Condition Notes: Corner ding @3' ) ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nTHE IMPORT'S WRITE QUEUES NO PUSH\n" . str_repeat( '=', 124 ) . "\n";

/** The same imports, the setting on or off: what they asked of the stock side, queued, fired, and how each save was made. */
function ca_queued( $on ) {
	fw_fresh();
	ca_set( $on );
	TCGiant_Sync_Inventory::$calls = array();
	$GLOBALS['CA']['saved']        = array();
	$fired                         = $GLOBALS['wp_actions'] ?? array();
	ca_listing( 631, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
	ca_import( ca_item( 631, array( 'Brand' => 'Acme' ), array( '3000', 'Used', 'Corner ding.' ) ) );
	ca_import( ca_item( 631, array( 'Brand' => 'Acme' ), array( '3000', 'Pre-owned', null ) ) );
	ca_import( ca_item( 632, array( 'Brand' => 'Acme' ), array( '3000', 'Used', 'Corner ding.' ) ) );
	$now = $GLOBALS['wp_actions'] ?? array();
	foreach ( $now as $hook => $count ) {
		$now[ $hook ] = $count - ( $fired[ $hook ] ?? 0 );
	}
	return array(
		'stock side' => TCGiant_Sync_Inventory::$calls,
		'queued'     => array_values( array_map( function ( $action ) { return array( $action['hook'], $action['args'] ); }, $GLOBALS['AS']['actions'] ) ),
		'fired'      => array_filter( $now ),
		'held back'  => array_values( array_unique( array_map( function ( $save ) { return $save[1]; }, $GLOBALS['CA']['saved'] ) ) ),
		'depth'      => TCGiant_Sync_Inventory::$depth,
	);
}
$off = ca_queued( false );
$on  = ca_queued( true );
check( 'with the setting on, the imports asked of the stock side, queued and fired exactly what they do with it off', $on, $off );
check( '  every save of the shop\'s product made with pushes held back (begin_ebay_origin()), and released after', array( $on['held back'], $on['depth'] ), array( array( true ), 0 ) );
check( '  and the write did happen', fw_attrs( 631 )['condition'], 'Condition: Pre-owned @1' );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nTURNED OFF: THE ATTRIBUTES AND THE RECORD KEPT, NO LONGER UPDATED, STILL KEPT OUT\n" . str_repeat( '=', 124 ) . "\n";

fw_fresh();
ca_set( true );
ca_listing( 641, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 641, array( 'Brand' => 'Acme' ), array( '3000', 'Used', 'Corner ding.' ) ) );
$was = array( fw_attrs( 641 ), ca_marker( 641 ) );
ca_set( false );
$GLOBALS['CA']['set'] = array();
ca_import( ca_item( 641, array( 'Brand' => 'Acme' ), array( '3000', 'Pre-owned', null ) ) );
check( 'off, then a full read with another condition and no note: both kept as they were, the record too, nothing set', array( fw_attrs( 641 ) === $was[0], ca_marker( 641 ) === $was[1], $GLOBALS['CA']['set'][641] ?? 0 ), array( true, true, 0 ) );
check( '  still kept out of a push, by the record: no condition among its item specifics', array( strpos( ca_specifics( 641 ), 'Condition' ), strpos( ca_specifics( 641 ), '<Value>Acme</Value>' ) > 0 ), array( false, true ) );
check( '  the help text says so', false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/admin/views/settings.php' ), 'Turned off, they stay as they are and stop updating.' ), true );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nFILTERABLE ITEM SPECIFICS (3.35.0): \"CONDITION\" CAN BE CHOSEN, AND IS STILL KEPT OUT\n" . str_repeat( '=', 124 ) . "\n";

fw_fresh();
ca_set( true );
$d6a   = ca_import( ca_item( 651, array( 'Brand' => 'Acme' ), array( '3000', 'Used', 'Corner ding.' ) ) );
$d6b   = ca_import( ca_item( 652, array( 'Brand' => 'Acme' ), array( '1000', 'New', null ) ) );
$names = fw_count();
check( 'counted: "Condition" offered, on 2 products, 2 values', $names['Condition'] ?? null, array( 'products' => 2, 'converted' => 0, 'values' => 2, 'over' => false ) );
$said = fw_choose( array( 'Condition' ) );
check( 'chosen and run: the condition a global attribute in its place; the note as it was', array( $said['ok'], fw_attrs( $d6a ), fw_attrs( $d6b ) ), array( true, array( 'brand' => 'Brand: Acme @0', 'pa_condition' => 'pa_condition: Used @1', 'condition-notes' => 'Condition Notes: Corner ding. @2' ), array( 'brand' => 'Brand: Acme @0', 'pa_condition' => 'pa_condition: New @1' ) ) );
check( '  recorded by Filterable as made from "Condition"; the setting\'s record unchanged', array( TCGiant_Sync_Filterable::record( $d6a )['pa_condition']['name'] ?? null, ca_marker( $d6a ) ), array( 'Condition', array( 'wrote' => array( 'Condition' => true, 'Condition Notes' => true ), 'condition_id' => '3000' ) ) );
$p = wc_get_product( $d6a );
check( '  still kept out: the global is eBay\'s condition (by Filterable\'s record), and a push sends neither', array( TCGiant_Sync_Exporter::is_condition_attribute( $p, $p->get_attributes()['pa_condition'] ), strpos( ca_specifics( $d6a ), 'Condition' ), strpos( ca_specifics( $d6a ), '<Value>Used</Value>' ) ), array( true, false, false ) );
$sets = count( $GLOBALS['FW']['term_sets'] );
ca_import( ca_item( 651, array( 'Brand' => 'Acme' ), array( '3000', 'Used', 'Corner ding.' ) ) );
check( 'read again unchanged: no term written, nothing moved', array( count( $GLOBALS['FW']['term_sets'] ), fw_attrs( $d6a )['pa_condition'] ), array( $sets, 'pa_condition: Used @1' ) );
ca_import( ca_item( 651, array( 'Brand' => 'Acme' ), array( '3000', 'Pre-owned', 'Corner ding.' ) ) );
check( 'eBay\'s condition changed: the term follows, the attribute in its place', array( fw_attrs( $d6a )['pa_condition'], fw_terms( 'pa_condition' ) ), array( 'pa_condition: Pre-owned @1', array( 'used' => 'Used', 'new' => 'New', 'pre-owned' => 'Pre-owned' ) ) );
$d6c = ca_import( ca_item( 653, array( 'Brand' => 'Acme' ), array( '3000', 'Used', null ) ) );
check( 'a listing imported new: its condition global from the start, kept out', array( fw_attrs( $d6c ), strpos( ca_specifics( $d6c ), 'Condition' ) ), array( array( 'brand' => 'Brand: Acme @0', 'pa_condition' => 'pa_condition: Used @1' ), false ) );
ca_set( false );
ca_import( ca_item( 653, array( 'Brand' => 'Acme' ), array( '3000', 'Pre-owned', null ) ) );
check( '  turned off: the global kept as it was, still kept out', array( fw_attrs( $d6c )['pa_condition'], strpos( ca_specifics( $d6c ), 'Condition' ) ), array( 'pa_condition: Used @1', false ) );

// Filterable's record of the global lost: no longer known as eBay's
// condition, so the shop's from then on - Filterable's record is its own to
// keep (3.35.0) - and at the next read dropped from this one, said once.
ca_set( true );
unset( $GLOBALS['W']['meta'][ $d6a ][ TCGiant_Sync_Filterable::META ] );
check( 'Filterable\'s record of the global lost: no longer known as eBay\'s condition, so sent as the shop\'s', false !== strpos( ca_specifics( $d6a ), '<Value>Pre-owned</Value>' ), true );
ca_import( ca_item( 651, array( 'Brand' => 'Acme' ), array( '3000', 'Used', 'Corner ding.' ) ) );
check( '  the next read: left as it is, dropped from the record, said once', array( fw_attrs( $d6a )['pa_condition'], ca_marker( $d6a ), ca_said( $d6a )[0] ), array( 'pa_condition: Pre-owned @1', array( 'wrote' => array( 'Condition Notes' => true ), 'said' => array( 'Condition' => 'shop' ) ), 'Condition from eBay not written: the product has its own attribute "Condition", left as it is' ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nDRIFT: THE RECORD AND THE ATTRIBUTES OUT OF STEP\n" . str_repeat( '=', 124 ) . "\n";

fw_fresh();
ca_set( true );
$page = TCGiant_Sync_Mapper::READ_PAGE;

// The record without the attribute: the shop took ours off by hand.
ca_listing( 661, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 661, array( 'Brand' => 'Acme' ), array( '3000', 'Used', 'Corner ding.' ) ) );
unset( $GLOBALS['W']['meta'][661]['_product_attributes']['condition-notes'] );
ca_import( ca_item( 661, array( 'Brand' => 'Acme' ), array( '3000', 'Used', null ) ), $page );
check( 'ours taken off by the shop: the next read, with nothing to say of the note, drops it from the record', array( ca_marker( 661 ), isset( fw_attrs( 661 )['condition-notes'] ) ), array( array( 'wrote' => array( 'Condition' => true ), 'condition_id' => '3000' ), false ) );
$GLOBALS['W']['meta'][661]['_product_attributes']['condition-notes'] = array( 'name' => 'Condition Notes', 'value' => 'Checked by the shop', 'position' => 5, 'is_visible' => 1, 'is_variation' => 0, 'is_taxonomy' => 0 );
check( '  one of the name the shop makes after that is the shop\'s: sent to eBay', false !== strpos( ca_specifics( 661 ), '<Value>Checked by the shop</Value>' ), true );
ca_listing( 664, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 664, array( 'Brand' => 'Acme' ), array( '3000', 'Used', null ) ) );
unset( $GLOBALS['W']['meta'][664]['_product_attributes']['condition'] );
ca_import( ca_item( 664, array( 'Brand' => 'Acme' ), array( null, null, null ) ) );
check( '  ours "Condition" taken off, then a read naming no condition: dropped from the record all the same', array( ca_marker( 664 ), fw_attrs( 664 ) ), array( null, array( 'brand' => 'Brand: Acme @0' ) ) );

// The setting off, the shop puts its own "Condition" in place of ours before
// any read: kept out, by its name in the record - so the help text says to
// give a condition of the shop's own another name, which is sent.
ca_listing( 662, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 662, array( 'Brand' => 'Acme' ), array( '3000', 'Used', null ) ) );
ca_set( false );
$GLOBALS['W']['meta'][662]['_product_attributes']['condition'] = array( 'name' => 'Condition', 'value' => 'Shop graded: Excellent', 'position' => 1, 'is_visible' => 1, 'is_variation' => 0, 'is_taxonomy' => 0 );
$ca_hint = (string) file_get_contents( dirname( __DIR__ ) . '/admin/views/settings.php' );
check( 'off, the shop\'s own "Condition" in place of ours: kept out by the record\'s name, and the help text says to give it another name', array( strpos( ca_specifics( 662 ), 'Shop graded' ), false !== strpos( $ca_hint, 'to send your own condition to eBay, give it a different name' ) ), array( false, true ) );
unset( $GLOBALS['W']['meta'][662]['_product_attributes']['condition'] );
$GLOBALS['W']['meta'][662]['_product_attributes']['shop-condition'] = array( 'name' => 'Shop Condition', 'value' => 'Shop graded: Excellent', 'position' => 1, 'is_visible' => 1, 'is_variation' => 0, 'is_taxonomy' => 0 );
check( '  by another name: sent', false !== strpos( ca_specifics( 662 ), '<Value>Shop graded: Excellent</Value>' ), true );
ca_set( true );

// The attribute without the record: taken for the shop's own from then on.
ca_listing( 663, array( array( 'Brand', 'Acme', 0 ) ), array(), array( '_ebay_origin' => 'import' ) );
ca_import( ca_item( 663, array( 'Brand' => 'Acme' ), array( '3000', 'Used', null ) ) );
unset( $GLOBALS['W']['meta'][663][ TCGiant_Sync_Exporter::CONDITION_ATTRS_META ] );
ca_import( ca_item( 663, array( 'Brand' => 'Acme' ), array( '3000', 'Pre-owned', null ) ) );
check( 'the record lost, the attribute kept: the shop\'s from then on - left as it is, said once, and sent as any of the shop\'s', array( fw_attrs( 663 )['condition'] ?? null, ca_marker( 663 ), ca_said( 663 )[0], false !== strpos( ca_specifics( 663 ), '<Value>Used</Value>' ) ), array( 'Condition: Used @1', array( 'said' => array( 'Condition' => 'shop' ) ), 'Condition from eBay not written: the product has its own attribute "Condition", left as it is', true ) );


// ─────────────────────────────────────────────────────────────────────────────
echo "\nWHICH READS ARE FULL: THE IMPORTER SAYS, BY THE KIND OF READ\n" . str_repeat( '=', 124 ) . "\n";

$imp = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-tcgiant-sync-importer.php' );
preg_match_all( '/->map_ebay_to_woo\( (.*?) \);/', $imp, $ca_calls );
check( 'the importer\'s maps: the images-only sync\'s not full; the delta\'s by what it holds; the full sync\'s inline import a page (GetSellerList at ReturnAll); a single item\'s (GetItem: Sync Specific Items, a queued import) full', $ca_calls[1], array( '$ebay_item', '$ebay_item, $whole_item', '$item, TCGiant_Sync_Mapper::READ_PAGE', '$ebay_item, true' ) );
check( '  the delta\'s whole: false for its row, true after each of its GetItems, and nowhere else', array(
	substr_count( $imp, '$whole_item = false;' ),
	1 === preg_match( '/\$full_for_filter = TCGiant_Sync_API::instance\(\)->get_item\( \$item_id \);\n\t+if \( ! is_wp_error\( \$full_for_filter \) && isset\( \$full_for_filter\[\'Item\'\] \) \) \{\n\t+\$ebay_item   = \$full_for_filter\[\'Item\'\];\n\t+\$whole_item  = true;\n/', $imp ),
	1 === preg_match( '/\$full_response = \$api->get_item\( \$item_id \);\n\t+if \( ! is_wp_error\( \$full_response \) && isset\( \$full_response\[\'Item\'\] \) \) \{\n\t+\$ebay_item  = \$full_response\[\'Item\'\];\n\t+\$whole_item = true;\n/', $imp ),
	preg_match_all( '/\$whole_item\s+= true;/', $imp ),
), array( 1, true, true, 2 ) );
$ca_full = preg_match( '/if \( \$can_inline \) \{.*?->map_ebay_to_woo\( \$item, TCGiant_Sync_Mapper::READ_PAGE \);/s', $imp );
$ca_one  = preg_match( '/public function process_item_import\(.*?\$ebay_response = \$api->get_item\( \$item_id \);.*?->map_ebay_to_woo\( \$ebay_item, true \);/s', $imp );
check( '  the full sync\'s is its inline import of a GetSellerList page; the single item\'s follows its GetItem', array( $ca_full, $ca_one ), array( 1, 1 ) );
check( '  the delta\'s whole is a bool, never the page\'s mark, so its GetItem is eBay\'s word', array( TCGiant_Sync_Mapper::READ_PAGE, preg_match_all( '/\$whole_item\s+= (true|false);/', $imp ), substr_count( $imp, '$whole_item' ) - preg_match_all( '/\$whole_item\s+= (true|false);/', $imp ) ), array( 'page', 3, 3 ) );
$ca_mapper = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-tcgiant-sync-mapper.php' );
check( '  and the mapper\'s own reads (a relist followed, a link by the push\'s mark) and the exporter\'s are not full', array( preg_match_all( '/\$this->map_ebay_to_woo\( \$ebay_item \);/', $ca_mapper ), substr_count( (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-tcgiant-sync-exporter.php' ), '->map_ebay_to_woo( $relist + array( \'ItemID\' => $relist_id ) );' ) ), array( 2, 1 ) );

done();
