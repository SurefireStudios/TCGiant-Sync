<?php
/**
 * Exporter Logic
 *
 * Manages pushing WooCommerce products to eBay as new or updated listings.
 *
 * @package TCGiant_Sync
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The price every push sends eBay (3.29.0).
if ( ! class_exists( 'TCGiant_Sync_Ebay_Price', false ) ) {
	require_once __DIR__ . '/class-tcgiant-sync-ebay-price.php';
}

// What a push sends eBay of a stock: "Keep back from eBay" and "Show at most
// on eBay" (3.45.0).
if ( ! class_exists( 'TCGiant_Sync_Stock_Buffer', false ) ) {
	require_once __DIR__ . '/class-tcgiant-sync-stock-buffer.php';
}

// What the delta remembers of each listing's categories, which a push makes
// out of date (3.28.4).
if ( ! class_exists( 'TCGiant_Sync_Category_Memory', false ) ) {
	require_once __DIR__ . '/class-tcgiant-sync-category-memory.php';
}

// eBay's own values for a listing, and who made it, which decide what a push
// of an imported product sends (3.28.8).
if ( ! class_exists( 'TCGiant_Sync_Ebay_Live', false ) ) {
	require_once __DIR__ . '/class-tcgiant-sync-ebay-live.php';
}

// Which category tree a category is in, and what an eBay Motors push needs
// (3.28.9).
if ( ! class_exists( 'TCGiant_Sync_Motors', false ) ) {
	require_once __DIR__ . '/class-tcgiant-sync-motors.php';
}

// The product identifiers a push sends, and eBay's "Does not apply" (3.30.3).
if ( ! class_exists( 'TCGiant_Sync_Identifiers', false ) ) {
	require_once __DIR__ . '/class-tcgiant-sync-identifiers.php';
}

// The eBay numbers the photos a push puts on eBay are known by (3.30.4).
if ( ! class_exists( 'TCGiant_Sync_Own_Photos', false ) ) {
	require_once __DIR__ . '/class-tcgiant-sync-own-photos.php';
}

// The eBay shop category a push sends a listing to (3.33.0).
if ( ! class_exists( 'TCGiant_Sync_Shop_Categories', false ) ) {
	require_once __DIR__ . '/class-tcgiant-sync-shop-categories.php';
}

// A listing's subtitle, condition note, second category, Buy It Now and
// reserve, and Brand and MPN (3.38.0).
if ( ! class_exists( 'TCGiant_Sync_Listing_Options', false ) ) {
	require_once __DIR__ . '/class-tcgiant-sync-listing-options.php';
}

/**
 * TCGiant_Sync_Exporter class
 */
class TCGiant_Sync_Exporter {

	/**
	 * Instance.
	 *
	 * @var self|null
	 */
	private static $_instance = null;

	/**
	 * Export state option key.
	 */
	const EXPORT_STATE_OPTION = 'tcgiant_export_state';

	/**
	 * Action Scheduler hook for processing a single export job.
	 */
	const PUSH_ACTION = 'tcgiant_export_push_product';

	/**
	 * What a push is called in the record PHP leaves when it kills one -
	 * "Push stopped by a PHP fatal error ..." - and in the option that record
	 * is kept under.
	 */
	const PUSH_JOB = 'Push';

	/**
	 * Seconds a push may say it is still pushing before the screens stop
	 * believing it.
	 *
	 * One push is one eBay call and a product save: well under a minute, even
	 * with eBay slow to answer. A push the host killed outright says "pushing"
	 * for ever, because nothing in the request lived to say otherwise, and
	 * Action Scheduler only notices five minutes later at the soonest - on a
	 * site with little traffic, much later than that. Fifteen minutes is well
	 * past any push that is really still going.
	 */
	const PUSH_STALE_AFTER = 900;

	/**
	 * What a product whose push did not finish says, after that push's own
	 * words, of a push after it that made nothing: refused by eBay, or
	 * stopped by an error before eBay made anything. Each such push replaces
	 * what the one before it said here, rather than adding to it.
	 */
	const REFUSED_AFTER_UNFINISHED = ' The push after it was refused: ';

	/**
	 * The transient, by eBay item ID, that holds back the push's read of an
	 * imported listing for an hour after one failed (3.28.8,
	 * read_listing_first()). Removed on uninstall with the plugin's others.
	 */
	const READ_BACKOFF = 'tcgiant_sync_live_read_failed_';

	/**
	 * The push this request is working on, while it is: which product, what
	 * it is called, the listing it was linked to when it began and whether
	 * that listing had ended, and the listing eBay created for it once that
	 * is known.
	 *
	 * Kept here, ready, so that if PHP kills the push the record of it can be
	 * written from what is already in memory.
	 *
	 * @var array|null
	 */
	private static $in_flight = null;

	/**
	 * The description the last build_item_xml() put in its item: the bytes, the
	 * template and version, and the hashes recorded once eBay accepts it.
	 *
	 * Reset at the top of every build. One exporter can push several products
	 * in one Action Scheduler run, and an item that returned early must never
	 * report the product before it.
	 *
	 * @var array|null
	 */
	private $last_render = null;

	/**
	 * The shop's own content of the item the last build_item_xml() made: its
	 * Title, its Description and, when that build sent any, its
	 * PictureDetails. For the relist of an ended imported auction an Update
	 * makes (decision 16, 3.28.8), so the shop's edits go up with it.
	 *
	 * @var string
	 */
	private $own_content_xml = '';

	/**
	 * The prices the last build_item_xml() put in its item, by the product
	 * or variation each is for (3.29.0): none for a live auction's revise,
	 * which leaves its opening bid as it is. Noted as eBay's prices once
	 * eBay has taken the item (record_listing_made()), for the import to
	 * tell eBay's own changes by (TCGiant_Sync_Ebay_Price).
	 *
	 * @var array
	 */
	private $prices_sent = array();

	/**
	 * The quantities the last build_item_xml() put in its item, of each
	 * stock it sent (3.45.0): holder, record, sku, sent and stock. Noted once
	 * eBay has taken the item (TCGiant_Sync_Inventory::note_listing_sent()),
	 * so that a figure a buffer kept below the stock is never read back as
	 * the stock.
	 *
	 * @var array
	 */
	private $quantities_sent = array();

	/**
	 * Why the item the last build_item_xml() made may not be sent for its
	 * price (3.29.0): one the eBay price rule or a product's own eBay price
	 * made, below TCGiant_Sync_Ebay_Price::MIN_PRICE. Every check after a
	 * build gives it (description_too_long()).
	 *
	 * @var WP_Error|null
	 */
	private $price_refused = null;

	/**
	 * Why the item the last build_item_xml() made may not be sent for its
	 * product identifiers (3.30.3): its category requires one, the product
	 * has none, and neither the shop's setting nor the product sends eBay's
	 * "Does not apply" (TCGiant_Sync_Identifiers::plan()). Given by every
	 * check after a build, as the price's is (description_too_long()).
	 *
	 * @var WP_Error|null
	 */
	private $identifier_refused = null;

	/**
	 * The product identifiers the last build_item_xml() put in its item
	 * (TCGiant_Sync_Identifiers::plan()), for identifier_resend() (3.30.3 fix
	 * round 1).
	 *
	 * @var array
	 */
	private $last_identifiers = array();

	/**
	 * Why the item the last build_item_xml() made for a new listing may not
	 * be sent for its photos (3.30.4): the product's main photo could not be
	 * put on eBay, and the listing would show another first. Given by every
	 * check after a build, as the price's is (description_too_long()).
	 *
	 * @var WP_Error|null
	 */
	private $main_photo_refused = null;

	/**
	 * The photos the last build_item_xml() put in its item's PictureDetails
	 * (3.30.4): 'ids' and 'urls' in the order sent, and 'shown', the photos
	 * the product showed. Null when it sent none. Recorded once eBay has
	 * taken the item (record_listing_made(), TCGiant_Sync_Own_Photos::
	 * record_push()).
	 *
	 * @var array|null
	 */
	private $photos_sent = null;

	/**
	 * What the last build_item_xml() decided of the listing's eBay shop
	 * categories (3.33.0), TCGiant_Sync_Shop_Categories::plan(): the ids its
	 * Storefront carried, for the line said once eBay has taken the item
	 * (say_shop_categories()). Null when it sent none.
	 *
	 * @var array|null
	 */
	private $shop_categories_sent = null;

	/**
	 * What the last build_item_xml() decided of the product's listing
	 * options (3.38.0, TCGiant_Sync_Listing_Options::plan()): the state the
	 * listing carries of the plugin's once eBay takes the item, recorded then
	 * (record_listing_made()); null when there is nothing to record. A relist
	 * sets it to its own (relist_ended_listing()).
	 *
	 * @var array|null
	 */
	private $options_sent = null;

	/**
	 * The DeletedField elements the last build_item_xml() made for a revise
	 * (3.38.0): '' for none, as for every product with its listing options
	 * empty. They go after the Item.
	 *
	 * @var string
	 */
	private $options_deleted = '';

	/**
	 * Why the item the last build_item_xml() made for a new listing may not
	 * be sent for its listing options (3.38.0): a Buy It Now or reserve price
	 * not above the opening bid. Given by every check after a build, as the
	 * price's is (description_too_long()).
	 *
	 * @var WP_Error|null
	 */
	private $options_refused = null;

	/**
	 * The fields the last build_item_xml() took off its listing (3.38.0 fix
	 * round 1, TCGiant_Sync_Listing_Options::plan()'s 'off'): an Update eBay
	 * refuses for one of them drops it from the record
	 * (TCGiant_Sync_Listing_Options::refused_take_off()).
	 *
	 * @var string[]
	 */
	private $options_off = array();

	/**
	 * What the last revise's build left out of the listing options, said
	 * once eBay has answered it (3.38.0 fix round 1, options_answered()):
	 * 'id' and 'notes', or null.
	 *
	 * @var array|null
	 */
	private $options_pending = null;

	/**
	 * Whether the build under way sends Brand and MPN in its item specifics
	 * (3.38.0 fix round 1), decided before its description is rendered, so
	 * the template's specifics table carries them exactly when the item does
	 * (template_specifics()). Null outside a build.
	 *
	 * @var bool|null
	 */
	private $options_specifics = null;

	/**
	 * The category's aspects as the build under way first read them, for a
	 * product with Brand or MPN filled (3.38.0 fix round 1): every item
	 * specifics map of that build uses this one read, so a failed read is
	 * not tried again in the build. Null when not read.
	 *
	 * @var array|WP_Error|null
	 */
	private $options_aspects = null;

	/**
	 * The item specifics the build under way sends without Brand and MPN, as
	 * options_go() built them for an Update (3.38.0 fix round 1), or null.
	 *
	 * @var array|null
	 */
	private $options_without = null;

	/**
	 * Whether the build under way is a push's relist's (3.38.0 fix round 1):
	 * the item is built for a revise, but goes to RelistItem, which sends no
	 * item specifics and makes its own plan of the listing options.
	 *
	 * @var bool
	 */
	private $building_relist = false;

	/**
	 * Whether the build under way is a live auction's Update of a product
	 * with Brand or MPN filled (3.38.0 fix round 2: decided first in
	 * build_item_xml(), by revise_is_auction(), for options_go()): its item
	 * specifics go exactly as 3.37.0 sent them, and the log says so with
	 * the other listing options a live auction is not sent.
	 *
	 * @var bool
	 */
	private $options_live = false;

	/**
	 * The Brand and MPN recorded as sent with the listing the build under
	 * way revises (3.38.0 fix round 4, TCGiant_Sync_Listing_Options::
	 * listed()): a live auction's Update sends them again. Name => value.
	 *
	 * @var array<string,string>
	 */
	private $options_listed = array();

	/**
	 * The item specifics eBay defines for each category this push has read,
	 * by site, tree and category (3.30.3): what
	 * find_missing_required_aspects() read, so the identifiers' requirement
	 * (TCGiant_Sync_Identifiers::required_types()) asks no second time.
	 * Begun afresh by each push.
	 *
	 * @var array
	 */
	private $aspects_read = array();

	/*
	 * Kept for anyone outside the plugin who reached for these here.
	 *
	 * The eBay vocabulary and the listing-identity helpers moved to
	 * TCGiant_Sync_Catalog and TCGiant_Sync_Listing_Link in 3.14.1, because
	 * editions that ship no exporter need them. Nothing in the plugin uses
	 * these names any more. A theme snippet or a site's own mu-plugin might,
	 * and an update must not fatal a site that was working. They forward.
	 */
	/** @deprecated 3.14.1 Use TCGiant_Sync_Catalog::CONDITIONS. */
	const CONDITIONS            = TCGiant_Sync_Catalog::CONDITIONS;
	/** @deprecated 3.14.1 Use TCGiant_Sync_Catalog::CONDITIONS_MEDIA_ONLY. */
	const CONDITIONS_MEDIA_ONLY = TCGiant_Sync_Catalog::CONDITIONS_MEDIA_ONLY;
	/** @deprecated 3.14.1 Use TCGiant_Sync_Catalog::GRADERS_TCG. */
	const GRADERS_TCG           = TCGiant_Sync_Catalog::GRADERS_TCG;
	/** @deprecated 3.14.1 Use TCGiant_Sync_Catalog::GRADERS_COINS. */
	const GRADERS_COINS         = TCGiant_Sync_Catalog::GRADERS_COINS;
	/** @deprecated 3.14.1 Use TCGiant_Sync_Catalog::GRADES_TCG. */
	const GRADES_TCG            = TCGiant_Sync_Catalog::GRADES_TCG;
	/** @deprecated 3.14.1 Use TCGiant_Sync_Catalog::GRADES_COINS. */
	const GRADES_COINS          = TCGiant_Sync_Catalog::GRADES_COINS;
	/** @deprecated 3.14.1 Use TCGiant_Sync_Catalog::UNGRADED_TCG. */
	const UNGRADED_TCG          = TCGiant_Sync_Catalog::UNGRADED_TCG;
	/** @deprecated 3.14.1 Use TCGiant_Sync_Catalog::UNGRADED_COINS. */
	const UNGRADED_COINS        = TCGiant_Sync_Catalog::UNGRADED_COINS;
	/** @deprecated 3.14.1 Use TCGiant_Sync_Catalog::CATEGORIES. */
	const CATEGORIES            = TCGiant_Sync_Catalog::CATEGORIES;
	/** @deprecated 3.14.1 Use TCGiant_Sync_Catalog::LISTING_TYPES. */
	const LISTING_TYPES         = TCGiant_Sync_Catalog::LISTING_TYPES;
	/** @deprecated 3.14.1 Use TCGiant_Sync_Catalog::LISTING_DURATIONS. */
	const LISTING_DURATIONS     = TCGiant_Sync_Catalog::LISTING_DURATIONS;
	/** @deprecated 3.14.1 Use TCGiant_Sync_Catalog::DURATIONS_BY_TYPE. */
	const DURATIONS_BY_TYPE     = TCGiant_Sync_Catalog::DURATIONS_BY_TYPE;

	/** @deprecated 3.14.1 Use TCGiant_Sync_Catalog::get_categories(). */
	public static function get_categories() {
		return TCGiant_Sync_Catalog::get_categories();
	}

	/** @deprecated 3.14.1 Use TCGiant_Sync_Listing_Link::listing_identity_meta_keys(). */
	public static function listing_identity_meta_keys() {
		return TCGiant_Sync_Listing_Link::listing_identity_meta_keys();
	}

	/** @deprecated 3.14.1 Use TCGiant_Sync_Listing_Link::duplicate_exclude_meta(). */
	public static function duplicate_exclude_meta( $exclude ) {
		return TCGiant_Sync_Listing_Link::duplicate_exclude_meta( $exclude );
	}

	/** @deprecated 3.14.1 Use TCGiant_Sync_Listing_Link::on_product_duplicated(). */
	public static function on_product_duplicated( $duplicate, $original = null ) {
		TCGiant_Sync_Listing_Link::on_product_duplicated( $duplicate, $original );
	}

	/** @deprecated 3.14.1 Use TCGiant_Sync_Listing_Link::on_third_party_duplicate(). */
	public static function on_third_party_duplicate( $new_post_id, $post = null ) {
		TCGiant_Sync_Listing_Link::on_third_party_duplicate( $new_post_id, $post );
	}

	/** @deprecated 3.14.1 Use TCGiant_Sync_Listing_Link::unlink_product_from_ebay(). */
	public static function unlink_product_from_ebay( $product_id, $reason = 'unlinked' ) {
		TCGiant_Sync_Listing_Link::unlink_product_from_ebay( $product_id, $reason );
	}

	/** @deprecated 3.14.1 Use TCGiant_Sync_Listing_Link::find_products_sharing_item_id(). */
	public static function find_products_sharing_item_id( $product_id, $ebay_item_id ) {
		return TCGiant_Sync_Listing_Link::find_products_sharing_item_id( $product_id, $ebay_item_id );
	}

	/**
	 * eBay categories that require ConditionDescriptors — Trading Cards.
	 *
	 * Exactly the three eBay's table of condition descriptor IDs for trading
	 * cards names (MIP user guide). Until 3.28.1 seven more were here, under
	 * IDs eBay files elsewhere: see TCGiant_Sync_Catalog::RETIRED_CATEGORIES.
	 */
	const DESCRIPTOR_CATEGORIES_TCG = array(
		'183050', // Non-Sport Trading Card Singles
		'183454', // CCG Individual Cards
		'261328', // Sports Trading Card Singles
	);

	/**
	 * eBay categories that require ConditionDescriptors — Coins.
	 */
	const DESCRIPTOR_CATEGORIES_COINS = array(
		'253',   // Coins: US
		'256',   // Coins: World
		'3377',  // Coins: Canada
		'4733',  // Coins: Ancient
		'18466', // Coins: Medieval
	);

	/**
	 * Maps text-based grade aliases to their canonical 'LETTER NUM' Sheldon values.
	 * Used during XML generation to resolve human-readable labels to eBay descriptor IDs.
	 */
	const TEXT_GRADE_ALIASES = array(
		'Superb Gem BU (≈MS 67)'     => 'MS/PR 67',
		'Gem BU (≈MS 65)'            => 'MS/PR 65',
		'Choice BU (≈MS 63)'         => 'MS/PR 63',
		'Superb Gem Proof (≈PR 67)'  => 'MS/PR 67',
		'Gem Proof (≈PR 65)'         => 'MS/PR 65',
		'Choice Proof (≈PR 63)'      => 'MS/PR 63',
		'Choice AU (≈AU 55)'         => 'AU 55',
		'Choice XF (≈XF 45)'         => 'XF 45',
		'Choice VF (≈VF 35)'         => 'VF 35',
	);

	/**
	 * Letter grade label => eBay conditionDescriptorValueId.
	 * Coins — Descriptor Name 3.
	 */
	const LETTER_GRADES_COINS = array(
		'MS/PR' => '18',
		'AU'    => '19',
		'XF'    => '20',
		'VF'    => '46',
		'F'     => '47',
		'VG'    => '48',
		'G'     => '49',
		'AG'    => '50',
		'FR'    => '51',
		'P'     => '52',
	);

	/**
	 * Numeric grade label => eBay conditionDescriptorValueId.
	 * Coins — Descriptor Name 4.
	 */
	const NUMERIC_GRADES_COINS = array(
		'70' => '32',
		'69' => '25',
		'68' => '26',
		'67' => '53',
		'66' => '54',
		'65' => '55',
		'64' => '56',
		'63' => '57',
		'62' => '58',
		'61' => '59',
		'60' => '60',
		'58' => '27',
		'55' => '28',
		'53' => '29',
		'50' => '61',
		'45' => '30',
		'40' => '31',
		'35' => '62',
		'30' => '63',
		'25' => '64',
		'20' => '65',
		'15' => '66',
		'12' => '67',
		'10' => '68',
		'8'  => '69',
		'6'  => '70',
		'4'  => '71',
		'3'  => '72',
		'2'  => '73',
		'1'  => '74',
	);

	/**
	 * The per-site daily cap on bulk pushes: its own option, never a key of
	 * tcgiant_sync_ebay_settings, whose forms rewrite the whole option and
	 * drop what they do not list.
	 *
	 * Every shop shares one eBay call budget, 50,000 a day, and each push costs
	 * 1 to 13 calls. Until 3.27.8 only the fleet-wide stop at 80% limited a
	 * bulk push, so a shop applying a new listing template by pushing its
	 * whole catalogue could spend the day for everyone.
	 */
	const BULK_PUSH_CAP_OPTION  = 'tcgiant_sync_bulk_push_cap';
	const BULK_PUSH_CAP_DEFAULT = 2000;
	const BULK_PUSH_CAP_MIN     = 50;
	const BULK_PUSH_CAP_MAX     = 20000;

	/** How many products bulk pushes have queued today, and which day that is. */
	const BULK_PUSHED_OPTION = 'tcgiant_sync_bulk_pushed';

	/**
	 * Stock pushes a bulk push's Updates queued to start eBay's record of
	 * sales (3.45.0 fix round 2), said once in its summary.
	 */
	const RECORD_PUSHES_OPTION = 'tcgiant_sync_record_pushes_queued';

	/**
	 * The products a bulk push counted today and queued, whichever screen
	 * pushed them (the products list, the coin update, the Listings screen):
	 * {day, ids}. A new bulk push cancels the ones still waiting and gives
	 * them back to the day's count.
	 */
	const BULK_WAITING_OPTION = 'tcgiant_sync_bulk_waiting';

	/**
	 * A description-only re-send of a product's listing that eBay refused
	 * (3.34.0, TCGiant_Sync_Template_Resend): which listing, on how many days
	 * it was tried, the last of them, eBay's words, and whether it now needs
	 * attention. Taken off when a push or a re-send of the listing succeeds.
	 */
	const RESEND_FAILED_META = '_tcgiant_resend_failed';

	/**
	 * Products the last bulk_push_products() call could not queue, because
	 * the day's cap was reached.
	 *
	 * @var int
	 */
	private $last_bulk_refused = 0;

	/**
	 * Pushes still waiting from the last bulk push, which the last
	 * bulk_push_products() call replaced and gave back to the day's count.
	 *
	 * @var int
	 */
	private $last_bulk_replaced = 0;

	/**
	 * Maximum eBay title length (hard limit).
	 */
	const MAX_TITLE_LENGTH = 80;

	/**
	 * Maximum photos a listing is sent (PictureDetails.PictureURL).
	 *
	 * eBay's Trading API takes up to 24 in almost every category, free; until
	 * this was 12, so a product's 13th to 24th photos never reached eBay. A
	 * variation's own pictures (VariationSpecificPictureSet) are limited to 12
	 * by eBay, but a push sends none: a variable product's photos go in the
	 * listing's PictureDetails like any other's.
	 */
	const MAX_IMAGES = 24;

	/**
	 * The Best Offer and GPSR keys of Settings that get_export_settings()
	 * copies for a product following the shop's defaults (3.28.9).
	 */
	const LISTING_DEFAULT_KEYS = array( 'best_offer_enabled', 'best_offer_auto_accept', 'best_offer_auto_decline', 'gpsr_enabled', 'gpsr_manufacturer_name', 'gpsr_manufacturer_address', 'gpsr_eu_responsible' );

	/**
	 * eBay's longest values for the GPSR fields a push sends (3.28.9), from
	 * AddFixedPriceItem's Item.Regulatory reference: Manufacturer and
	 * ResponsiblePerson CompanyName 100, Street1 180.
	 */
	const GPSR_NAME_MAX   = 100;
	const GPSR_STREET_MAX = 180;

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
	 * Constructor — register Action Scheduler callbacks.
	 */
	public function __construct() {
		add_action( self::PUSH_ACTION, array( $this, 'process_single_push' ), 10, 1 );

		// A push the host kills writes nothing at all. A shop pushed three
		// products, the first was killed after eBay had created its listing but
		// before the product was given the item number, and the log said
		// nothing about it - the product simply sat there unlinked, and the
		// batch reported itself complete.
		//
		// Action Scheduler is the one thing that does notice, and these are its
		// hooks for it (woocommerce/action-scheduler):
		//
		// - action_scheduler_failed_action ( $action_id, $timeout ): from the
		//   queue cleaner, in a later request, for an action still marked as
		//   running five minutes on. A request killed outright - by the host's
		//   own time limit or a process reaper - is only ever found this way.
		// - action_scheduler_unexpected_shutdown ( $action_id, $error ): from
		//   its fatal error monitor, in the dying request, after a PHP fatal.
		// - action_scheduler_failed_execution ( $action_id, $e, $context ): the
		//   action threw.
		//
		// It has no action_scheduler_failed_old_action. The cleaner's only other
		// failure hook, action_scheduler_failed_old_action_deletion, is about
		// deleting old actions, not running them.
		add_action( 'action_scheduler_failed_action', array( $this, 'on_push_action_failed' ), 10, 2 );
		add_action( 'action_scheduler_unexpected_shutdown', array( $this, 'on_push_action_shutdown' ), 10, 2 );
		add_action( 'action_scheduler_failed_execution', array( $this, 'on_push_action_threw' ), 10, 2 );

		// Each push asks whether its batch is over while Action Scheduler still
		// counts it as running - and so is any push running beside it. Two queue
		// runners finishing a batch's last two pushes at once each saw the
		// other's still running and left it, and nothing ever asked again. Once
		// a queue run is over, its own pushes are marked done.
		add_action( 'action_scheduler_after_process_queue', array( $this, 'recheck_export_completion' ) );
	}

	// -------------------------------------------------------------------------
	// State Management
	// -------------------------------------------------------------------------

	/**
	 * Get the current export state.
	 *
	 * @return array Export state data.
	 */
	public static function get_export_state() {
		return get_option( self::EXPORT_STATE_OPTION, array(
			'status'          => 'idle',   // idle, scheduling, queued, pushing, complete, incomplete, error
			'total_queued'    => 0,
			'total_pushed'    => 0,
			'total_errors'    => 0,
			'started_at'      => '',
			'last_activity'   => '',
			'last_completed'  => '',
			'last_item_title' => '',
		) );
	}

	/**
	 * Update export state.
	 *
	 * @param array $updates Key-value pairs to merge into current state.
	 */
	public static function update_export_state( $updates ) {
		$state = self::get_export_state();
		$state = array_merge( $state, $updates );
		$state['last_activity'] = current_time( 'mysql' );
		update_option( self::EXPORT_STATE_OPTION, $state );
	}

	/**
	 * Forget this request's copy of the export state, so the next read is the
	 * database's.
	 *
	 * WordPress keeps an autoloaded option for the length of a request. A
	 * request that has been at work for a while - scheduling a thousand
	 * pushes, or running a queue - holds the state as it was when it began,
	 * and writing that back would undo what the pushes in other requests have
	 * counted since.
	 */
	private static function forget_cached_export_state() {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( self::EXPORT_STATE_OPTION, 'options' );
		}
	}

	// -------------------------------------------------------------------------
	// Public Entry Points
	// -------------------------------------------------------------------------

	/**
	 * Queue a single WooCommerce product for export to eBay.
	 *
	 * @param int $product_id WooCommerce Product ID.
	 * @return bool True if queued, false if product not found.
	 */
	public function push_product( $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			TCGiant_Sync_Logger::error( sprintf( 'Export: Product ID %d not found.', $product_id ) );
			return false;
		}

		as_enqueue_async_action(
			self::PUSH_ACTION,
			array( 'product_id' => $product_id ),
			'tcgiant_sync_group'
		);

		// Clear any previous error so it doesn't linger during the new attempt.
		//
		// Not one saying an earlier push did not finish. That push may have
		// made a listing nothing here points to, and the product must go on
		// saying so until a push of it finishes or Link gives it that listing:
		// what it says is what keeps it out of Clear, Auto-Relist, Relist, the
		// bulk pushes and "Remove sold products". Written over at once, it was
		// gone for good when the push queued here never finished - cancelled
		// by any later bulk push, which cancels every push still waiting, or
		// refused before it reached eBay.
		if ( 'failed' !== (string) $product->get_meta( '_ebay_export_status' ) ) {
			$product->update_meta_data( '_ebay_export_status', 'queued' );
			$product->update_meta_data( '_ebay_export_error', '' );
		}
		// Each save here fires other plugins' save hooks: see
		// TCGiant_Sync_Runtime::guard_loops().
		TCGiant_Sync_Runtime::guard_loops();
		try {
			$product->save();
		} finally {
			TCGiant_Sync_Runtime::unguard_loops();
		}

		TCGiant_Sync_Logger::log( sprintf( 'Export: Queued "%s" (WC #%d) for push to eBay.', $product->get_name(), $product_id ) );
		return true;
	}

	/**
	 * Queue multiple WooCommerce products for export to eBay.
	 *
	 * @param int[] $product_ids Array of WooCommerce Product IDs.
	 * @return int Number of products successfully queued.
	 */
	public function bulk_push_products( $product_ids ) {
		$this->last_bulk_refused  = 0;
		$this->last_bulk_replaced = 0;

		if ( empty( $product_ids ) || ! is_array( $product_ids ) ) {
			return 0;
		}

		// On a copy every one of them would be refused, one product at a time,
		// each saving the refusal as its push error.
		$blocked = TCGiant_Sync_Environment::write_block();
		if ( $blocked ) {
			TCGiant_Sync_Environment::note_blocked( 'Bulk push', $blocked );
			return 0;
		}

		$batch = array();
		foreach ( $product_ids as $product_id ) {
			$product_id = (int) $product_id;
			if ( $product_id > 0 ) {
				$batch[] = $product_id;
			}
		}

		if ( empty( $batch ) ) {
			return 0;
		}

		// The day's cap on bulk pushes, before anything is touched: a push
		// refused by it leaves the queue exactly as it was. A bulk push still
		// waits from the last one replaces nothing yet, but once this one is
		// queued it is cancelled below, so what it counted today is given back.
		$waiting = self::waiting_bulk_pushes();
		$allowed = self::take_bulk_push_allowance( count( $batch ), $waiting );
		$this->last_bulk_refused  = count( $batch ) - $allowed;
		$this->last_bulk_replaced = $allowed > 0 ? $waiting : 0;
		if ( $this->last_bulk_replaced > 0 ) {
			TCGiant_Sync_Logger::log( sprintf(
				'Bulk push: %d push(es) still waiting from the last bulk push were replaced by this one, and no longer count towards today\'s limit.',
				$this->last_bulk_replaced
			) );
		}
		if ( $this->last_bulk_refused > 0 ) {
			TCGiant_Sync_Logger::warning( sprintf(
				'Bulk push: %1$d product(s) queued and %2$d not, because this site\'s limit of %3$d bulk pushes a day is reached. The limit resets at midnight UTC; it is set in TCGiant Sync > Listing Templates > Template settings.',
				$allowed,
				$this->last_bulk_refused,
				self::bulk_push_cap()
			) );
		}
		$batch = array_slice( $batch, 0, $allowed );

		$queued = count( $batch );
		if ( 0 === $queued ) {
			return 0;
		}

		// Clear any existing pending export jobs to prevent stacking.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::PUSH_ACTION, null, 'tcgiant_sync_group' );
		}

		// The batch's figures go in before any of its pushes exist. Written
		// after them, as they were, a push that ran at once - the first is due
		// immediately, and a thousand take seconds to schedule - counted itself
		// in figures this then reset, so a batch that had pushed everything
		// came up one short; and a request killed while scheduling left the
		// pushes it had scheduled with no batch to count them into.
		//
		// Scheduling, until every push is: the batch's pushes count themselves
		// in, but nothing ends it yet. A push still running from before, for
		// one of these products, could finish while the rest were being
		// marked - and finding nothing waiting to run and every other product
		// saying queued, it closed the batch then and there, with all of them
		// as pushes that did not finish.
		self::update_export_state( array(
			'status'       => 'scheduling',
			'total_queued' => $queued,
			'total_pushed' => 0,
			'total_errors' => 0,
			'started_at'   => current_time( 'mysql' ),
			// Which products are this batch's, so its figures count only them,
			// and its end is judged from what they say.
			'product_ids'  => $batch,
		) );

		// What waits now is this batch: what waited before is cancelled above.
		update_option( self::BULK_WAITING_OPTION, array( 'day' => gmdate( 'Y-m-d' ), 'ids' => $batch ), false );

		// Say so on each product, as a push from its own screen does. A bulk
		// push wrote nothing here, so a product whose push never ran, or never
		// finished, looked exactly like one nobody had pushed - and the end of
		// the batch had no way to tell which ones those were.
		//
		// All of them before any push is scheduled: so that this cannot land on
		// top of a push that has already begun, and so that a request killed
		// while scheduling leaves the products it never scheduled saying
		// queued - a push that never ran, which the end of the batch reports
		// as one - rather than what they said before, which reads as pushed.
		//
		// Straight to the database: a full product save for each one would run
		// every other plugin's save hooks once per product, before a single
		// push has started.
		//
		// Except one whose earlier push did not finish: see push_product().
		foreach ( $batch as $product_id ) {
			if ( 'failed' === (string) get_post_meta( $product_id, '_ebay_export_status', true ) ) {
				continue;
			}
			update_post_meta( $product_id, '_ebay_export_status', 'queued' );
			update_post_meta( $product_id, '_ebay_export_error', '' );
		}

		foreach ( $batch as $index => $product_id ) {
			// Stagger jobs by 3 seconds each to avoid rate limiting.
			as_schedule_single_action(
				time() + 3 * $index,
				self::PUSH_ACTION,
				array( 'product_id' => $product_id ),
				'tcgiant_sync_group'
			);
		}

		TCGiant_Sync_Logger::log( sprintf( 'Export: Queued %d products for bulk push to eBay.', $queued ) );

		// Every push is scheduled: the batch can end now. Read afresh, for what
		// its pushes have counted while this request was busy - and asked at
		// once, because they may all have run already. Unless another bulk
		// push has begun meanwhile: the state is that one's, still scheduling.
		self::forget_cached_export_state();
		$state = self::get_export_state();
		if ( 'scheduling' === ( $state['status'] ?? '' ) && ( $state['product_ids'] ?? null ) === $batch ) {
			self::update_export_state( array( 'status' => 'queued' ) );
			$this->check_export_completion( 0 );
		}

		return $queued;
	}

	/**
	 * Products the last bulk_push_products() call left unqueued for the day's cap.
	 *
	 * @return int
	 */
	public function last_bulk_refused() {
		return $this->last_bulk_refused;
	}

	/**
	 * Pushes still waiting from the last bulk push that the last
	 * bulk_push_products() call replaced.
	 *
	 * @return int
	 */
	public function last_bulk_replaced() {
		return $this->last_bulk_replaced;
	}

	/**
	 * Note products a bulk push counted today and queued, for a later bulk
	 * push that cancels them to give back. The products list's and the coin
	 * update's come through bulk_push_products(); the Listings screen's job
	 * queues one at a time and notes each.
	 *
	 * @param int[] $ids Products queued.
	 */
	public static function note_bulk_queued( array $ids ) {
		$record = get_option( self::BULK_WAITING_OPTION, array() );
		$today  = gmdate( 'Y-m-d' );
		$held   = is_array( $record ) && $today === (string) ( $record['day'] ?? '' ) ? array_map( 'intval', (array) ( $record['ids'] ?? array() ) ) : array();
		update_option( self::BULK_WAITING_OPTION, array(
			'day' => $today,
			'ids' => array_values( array_unique( array_merge( $held, array_map( 'intval', $ids ) ) ) ),
		), false );
	}

	/**
	 * Pushes a bulk push counted today that are still waiting to run: the
	 * ones a new bulk push cancels.
	 *
	 * @return int
	 */
	private static function waiting_bulk_pushes() {
		$record = get_option( self::BULK_WAITING_OPTION, array() );
		$ids    = is_array( $record ) && gmdate( 'Y-m-d' ) === (string) ( $record['day'] ?? '' ) ? array_flip( array_map( 'intval', (array) ( $record['ids'] ?? array() ) ) ) : array();
		if ( ! $ids || ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler_Store' ) ) {
			return 0;
		}

		// Each product once: one counted, pushed again from its own screen
		// while it waits, is still one.
		$waiting = array();
		foreach ( (array) as_get_scheduled_actions( array(
			'hook'     => self::PUSH_ACTION,
			'group'    => 'tcgiant_sync_group',
			'status'   => ActionScheduler_Store::STATUS_PENDING,
			'per_page' => -1,
		) ) as $action ) {
			$args = is_object( $action ) && method_exists( $action, 'get_args' ) ? $action->get_args() : array();
			$id   = (int) ( $args['product_id'] ?? 0 );
			if ( isset( $ids[ $id ] ) ) {
				$waiting[ $id ] = true;
			}
		}
		return count( $waiting );
	}

	/**
	 * A push has run: its product no longer waits, so a push of it queued
	 * later from its own screen, which the cap never counted, is never given
	 * back as if it were.
	 *
	 * @param int $product_id Product.
	 */
	private static function forget_bulk_queued( $product_id ) {
		$record = get_option( self::BULK_WAITING_OPTION, array() );
		if ( ! is_array( $record ) || empty( $record['ids'] ) ) {
			return;
		}
		$ids  = array_map( 'intval', (array) $record['ids'] );
		$left = array_values( array_diff( $ids, array( (int) $product_id ) ) );
		if ( count( $left ) !== count( $ids ) ) {
			update_option( self::BULK_WAITING_OPTION, array( 'day' => (string) ( $record['day'] ?? '' ), 'ids' => $left ), false );
		}
	}

	/**
	 * The most products bulk pushes may queue a day on this site.
	 *
	 * @return int
	 */
	public static function bulk_push_cap() {
		$cap = get_option( self::BULK_PUSH_CAP_OPTION, self::BULK_PUSH_CAP_DEFAULT );
		if ( ! is_numeric( $cap ) ) {
			return self::BULK_PUSH_CAP_DEFAULT;
		}
		return (int) max( self::BULK_PUSH_CAP_MIN, min( self::BULK_PUSH_CAP_MAX, (int) $cap ) );
	}

	/**
	 * Set the cap, held between 50 and 20,000.
	 *
	 * @param int $cap Products a day.
	 */
	public static function set_bulk_push_cap( $cap ) {
		update_option( self::BULK_PUSH_CAP_OPTION, (int) max( self::BULK_PUSH_CAP_MIN, min( self::BULK_PUSH_CAP_MAX, (int) $cap ) ), false );
	}

	/**
	 * Products bulk pushes have queued today.
	 *
	 * Today as the eBay call counter has it (TCGiant_Sync_API::
	 * get_daily_call_count()): the UTC date, so the cap and the calls it
	 * protects turn over together.
	 *
	 * @return int
	 */
	public static function bulk_pushed_today() {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::BULK_PUSHED_OPTION, 'options' );
		}
		$day = get_option( self::BULK_PUSHED_OPTION, array() );
		if ( ! is_array( $day ) || gmdate( 'Y-m-d' ) !== ( $day['day'] ?? '' ) ) {
			return 0;
		}
		return max( 0, (int) ( $day['count'] ?? 0 ) );
	}

	/**
	 * "Bulk pushes today: 120 of 2,000", for wherever a bulk push starts.
	 *
	 * @return string
	 */
	public static function bulk_push_line() {
		return sprintf(
			/* translators: 1: products bulk-pushed today, 2: the daily limit */
			__( 'Bulk pushes today: %1$s of %2$s', 'tcgiant-sync' ),
			number_format_i18n( self::bulk_pushed_today() ),
			number_format_i18n( self::bulk_push_cap() )
		);
	}

	/**
	 * Take up to $wanted of today's bulk pushes, and say how many were had.
	 *
	 * Counts products accepted into the queue, whatever then becomes of them.
	 * A push from a product's own screen never comes here.
	 *
	 * @param int $wanted     Products to queue.
	 * @param int $given_back Pushes counted today that taking this replaces
	 *                        (cancelled once it is taken), given back first.
	 *                        Nothing is given back when nothing may be taken.
	 * @return int How many may be queued.
	 */
	public static function take_bulk_push_allowance( $wanted, $given_back = 0 ) {
		$wanted = max( 0, (int) $wanted );
		$today  = max( 0, self::bulk_pushed_today() - max( 0, (int) $given_back ) );
		$take   = min( $wanted, max( 0, self::bulk_push_cap() - $today ) );

		if ( $take > 0 ) {
			update_option( self::BULK_PUSHED_OPTION, array(
				'day'   => gmdate( 'Y-m-d' ),
				'count' => $today + $take,
			), false );
		}

		return $take;
	}

	/**
	 * Give back part of what take_bulk_push_allowance() gave, unused (3.34.0):
	 * a batch of re-sends takes its allowance before it starts, and a listing
	 * that no longer qualifies, or a pause part way, leaves some of it unsent.
	 * Only on the day it was taken: after midnight UTC the count is a new
	 * day's.
	 *
	 * @param int    $unused How many were not used.
	 * @param string $day    The UTC day they were taken, Y-m-d.
	 */
	public static function give_back_bulk_push_allowance( $unused, $day ) {
		$unused = max( 0, (int) $unused );
		if ( 0 === $unused || gmdate( 'Y-m-d' ) !== (string) $day ) {
			return;
		}
		update_option( self::BULK_PUSHED_OPTION, array(
			'day'   => gmdate( 'Y-m-d' ),
			'count' => max( 0, self::bulk_pushed_today() - $unused ),
		), false );
	}

	// -------------------------------------------------------------------------
	// Action Scheduler Callback
	// -------------------------------------------------------------------------

	/**
	 * Process a single product push (called by Action Scheduler).
	 *
	 * @param int $product_id WooCommerce Product ID.
	 */
	public function process_single_push( $product_id ) {
		$product_id = (int) $product_id;
		self::forget_bulk_queued( $product_id );
		$product    = wc_get_product( $product_id );

		if ( ! $product ) {
			self::count_outcome( $product_id, 'total_errors' );
			TCGiant_Sync_Logger::error( sprintf( 'Export: Product ID %d not found during async push.', $product_id ) );
			$this->check_export_completion( $product_id );
			return;
		}

		$title = $product->get_name();

		// What an earlier push that did not finish said, when this one follows
		// it: its own words, without what they say of a push since that made
		// nothing. It stands unless this one finishes: see push_product().
		$unfinished = null;
		if ( 'failed' === (string) $product->get_meta( '_ebay_export_status' ) ) {
			$unfinished = (string) $product->get_meta( '_ebay_export_error' );
			$unfinished = strstr( $unfinished, self::REFUSED_AFTER_UNFINISHED, true ) ?: $unfinished;
		}

		// Watched, so that a push PHP kills says so - which product, and
		// whether it died waiting for eBay or saving what eBay said. The item
		// number is only written to the product at the save below; until then
		// it is in memory, and a request killed in between left a live eBay
		// listing that nothing in WooCommerce pointed to, and no line at all.
		self::$in_flight = array(
			'product_id' => $product_id,
			'title'      => (string) $title,
			'linked'     => (string) $product->get_meta( '_ebay_item_id' ),
			// A linked listing that has ended is not revised: eBay refuses, and
			// the push makes a new listing in its place.
			'ended'      => self::linked_listing_ended( $product_id ),
			'created'    => '',
			'unfinished' => $unfinished,
		);
		TCGiant_Sync_Runtime::watch( self::PUSH_JOB, array( __CLASS__, 'on_push_death' ) );
		TCGiant_Sync_Runtime::context( sprintf( 'WC #%d "%s"', $product_id, $title ) );

		try {
			// On the product, in the database, before eBay is asked. Written
			// straight to the table rather than with the product's own save,
			// which would hold it in memory with everything else - a request
			// killed while waiting for eBay must still leave this behind, so the
			// product shows a push that began and never came back.
			//
			// Who made its listing is judged first, and kept, for a product
			// from before 3.28.8 (TCGiant_Sync_Ebay_Live::origin()): this push
			// is about to mark it pushed.
			TCGiant_Sync_Ebay_Live::origin( $product_id, true );
			update_post_meta( $product_id, '_ebay_export_status', 'pushing' );
			update_post_meta( $product_id, '_ebay_export_pushing_since', time() );

			// And when a push of it began, kept until a push of it finishes or
			// the listing one made is linked (record_listing_made(), 3.28.7) -
			// unlike the time above, which Unlink, a refusal and a throw take
			// off. After an earlier push that did not finish, that one's time
			// stands: its listing may still be out there. An ended listing such
			// a push made is the one the import has to ask eBay about to find,
			// and it asks only about listings started since
			// (TCGiant_Sync_Importer::unfinished_push_since()).
			if ( null === $unfinished || '' === (string) get_post_meta( $product_id, '_ebay_push_attempt', true ) ) {
				update_post_meta( $product_id, '_ebay_push_attempt', time() );
			}
			// And when this push began, whatever earlier one did not finish,
			// cleared with the time above: the import reads eBay about ended
			// listings only for a week after the latest push of a product
			// that did not finish (TCGiant_Sync_Importer::PUSH_MARK_DAYS),
			// so that one pushed again a week after its first push died is
			// still read for.
			update_post_meta( $product_id, '_ebay_push_attempt_last', time() );

			// The product read its meta before those writes. Read it again,
			// so its own save below updates those rows instead of adding a
			// second row of each beside them.
			$product->read_meta_data( true );

			TCGiant_Sync_Runtime::stage( 'sending to eBay' );
			$result = $this->do_push( $product );

			if ( is_wp_error( $result ) ) {
				$error_msg = self::explain_ebay_error( $result->get_error_message() );
				$earlier   = self::$in_flight['unfinished'];

				// Refused: this push made nothing, but the one before it may
				// have. Marked error, the product read as one eBay had refused:
				// Clear was offered, Link left it as it was, and it was trashed
				// as an imported product when the listing that push made sold out.
				// It says what that one said, then why this one was refused: with
				// that one's words alone, the product looked just as it had before
				// it was pushed again, and only the log said why.
				$product->update_meta_data( '_ebay_export_status', null === $earlier ? 'error' : 'failed' );
				$product->update_meta_data( '_ebay_export_error', null === $earlier ? $error_msg : $earlier . self::REFUSED_AFTER_UNFINISHED . $error_msg );
				$product->delete_meta_data( '_ebay_export_pushing_since' );
				TCGiant_Sync_Runtime::guard_loops();
				try {
					$product->save();
				} finally {
					TCGiant_Sync_Runtime::unguard_loops();
				}

				// Still a push that did not finish, which the end of the batch
				// names as one: counted as an error too, it would be counted twice.
				if ( null === $earlier ) {
					self::count_outcome( $product_id, 'total_errors' );
				}
				TCGiant_Sync_Logger::error( sprintf(
					'Export failed for "%s" (WC #%d): %s%s',
					$title,
					$product_id,
					$error_msg,
					null === $earlier ? '' : ' Its earlier push did not finish, and it still says so: use Link if that push made a listing.'
				) );
			} else {
				$item_id = $result['item_id'];
				$action  = $result['action']; // 'created', 'updated' or 'relisted'
				// The prices the item eBay took was sent (3.29.0).
				$result['prices'] = $this->prices_sent;
				// And the photos, where it was sent any (3.30.4).
				$result['photos'] = $this->photos_sent;
				// And its listing options (3.38.0), where there is anything
				// to record.
				$result['options'] = $this->options_sent;

				// eBay has made a listing that, until the save below, only this
				// request knows the number of. If it dies now, the record of it
				// gives the number, so the shop can link it instead of pushing
				// again and listing the product twice.
				if ( 'updated' !== $action ) {
					self::$in_flight['created'] = (string) $item_id;
				}

				// Every push sends the listing's PrimaryCategory, which may not
				// be the one eBay had: what the delta remembered of the listing,
				// and of the one it replaced, is forgotten (3.28.4), so its next
				// change is asked about rather than judged by the old category.
				// After the in-flight record, which must come first.
				TCGiant_Sync_Category_Memory::forget( array( (string) $item_id, (string) ( $result['previous_item_id'] ?? '' ) ) );
				TCGiant_Sync_Runtime::stage( 'saving the link' );

				// do_push() may have written to the table since the product
				// read its meta: that the listing it replaced has ended, with
				// eBay's end (3.28.7). WooCommerce saves only what differs from
				// what the product read, so "Active" set over the "Active" it
				// read was not written, and the new live listing stayed
				// recorded as ended. Read again, as above.
				$product->read_meta_data( true );

				// What a push saves once eBay has answered, in one place: an
				// import that finds a listing a push made, when the push did not
				// live to save it, links it through the same (3.28.7).
				self::record_listing_made( $product, $result );

				// What it sent of each stock (3.45.0): a figure a buffer kept
				// below the stock is never read back as the stock.
				self::note_record_pushes( TCGiant_Sync_Stock_Buffer::note_sent( (string) $item_id, (string) $action, $this->quantities_sent ), $product_id );

				self::count_outcome( $product_id, 'total_pushed', array( 'last_item_title' => $title ) );

				TCGiant_Sync_Logger::log(
					sprintf(
						'Export %s: "%s" (WC #%d) → eBay Item ID %s.',
						$action, $title, $product_id, $item_id
					),
					'success'
				);
			}
		} catch ( Exception $e ) {
			// One that threw after eBay had made a listing did not finish, and
			// the end of the batch names it as one: counted as an error too,
			// it would be counted twice.
			if ( ! self::record_push_exception( sprintf( 'Export exception for "%s" (WC #%d): %s', $title, $product_id, $e->getMessage() ) ) ) {
				self::count_outcome( $product_id, 'total_errors' );
			}
		} catch ( Error $e ) {
			if ( ! self::record_push_exception( sprintf( 'Export fatal error for "%s" (WC #%d): %s', $title, $product_id, $e->getMessage() ) ) ) {
				self::count_outcome( $product_id, 'total_errors' );
			}
		} finally {
			TCGiant_Sync_Runtime::unwatch();
			self::$in_flight = null;
		}

		$this->check_export_completion( $product_id );
	}

	/**
	 * What a push saves on its product once eBay has answered: the item
	 * number, the export status and date, and the description it sent; for a
	 * new listing its status, site and type, with what the listing it
	 * replaced left behind taken off; then the save, and the Listings row.
	 *
	 * The push's own (process_single_push()), and since 3.28.7 the import's
	 * too. A listing whose ApplicationData says a push of a product here made
	 * it, when that push did not live to save it, is linked to the product
	 * through this, exactly as the push would have linked it
	 * (TCGiant_Sync_Mapper::link_unfinished_push()).
	 *
	 * @param WC_Product $product The product pushed.
	 * @param array      $result  What do_push() gave: item_id, action
	 *                            ('created', 'updated' or 'relisted'), and
	 *                            previous_item_id, listing_type and desc where
	 *                            it has them. An import adds the listing's
	 *                            start_time and end_time, which eBay told it.
	 */
	public static function record_listing_made( WC_Product $product, array $result ) {
		$product_id = (int) $product->get_id();
		$title      = $product->get_name();
		$item_id    = $result['item_id'];
		$action     = $result['action'];
		$start_time = (string) ( $result['start_time'] ?? '' );
		$end_time   = (string) ( $result['end_time'] ?? '' );

		$product->update_meta_data( '_ebay_item_id', $item_id );
		$product->update_meta_data( '_ebay_export_status', 'pushed' );
		$product->update_meta_data( '_ebay_export_error', '' );
		$pushed_at = current_time( 'mysql' );
		$product->update_meta_data( '_ebay_export_last_pushed', $pushed_at );
		// Dated by the import's link of a listing an unfinished push made,
		// not by a push (3.34.0): marked so, for Re-send to eBay. A push
		// that finishes takes the mark off. The key is
		// TCGiant_Sync_Listing_Link::LINK_DATED_META's.
		$link_dated = '_ebay_export_pushed_at_link';
		if ( ! empty( $result['link_dated'] ) ) {
			$product->update_meta_data( $link_dated, $pushed_at );
		} else {
			$product->delete_meta_data( $link_dated );
		}

		// A listing a push created is the shop's own: its pushes follow the
		// shop's defaults (3.28.8). So is one the import links back to the
		// push that made it (3.28.7). An Update, or a new listing in place of
		// an ended one, leaves who made it as it was.
		if ( 'created' === $action && '' === (string) $product->get_meta( TCGiant_Sync_Ebay_Live::ORIGIN_META ) ) {
			$product->update_meta_data( TCGiant_Sync_Ebay_Live::ORIGIN_META, 'push' );
			$product->update_meta_data( TCGiant_Sync_Ebay_Live::ORIGIN_BY_META, TCGiant_Sync_Ebay_Live::BY_PUSH );
		}

		// The prices eBay was sent, as eBay's own from now on (3.29.0): the
		// import tells eBay's changes by them. None from an import's link.
		TCGiant_Sync_Ebay_Price::record_sent( $product, (array) ( $result['prices'] ?? array() ) );

		// And the photos it was sent, in their places (3.30.4): eBay's copies
		// of photos sent from the website carry numbers of eBay's own, and
		// the image batch knows them by these. A revise that kept the
		// listing's own photos records that it did. None from an import's
		// link.
		if ( ! empty( $result['photos'] ) && is_array( $result['photos'] ) ) {
			TCGiant_Sync_Own_Photos::record_push( $product_id, (string) $item_id, $result['photos'] );
		}

		// And the listing options it sent, against the listing (3.38.0):
		// only a value recorded so is ever taken off eBay when its field is
		// emptied. Nothing from an import's link, or a product with none.
		TCGiant_Sync_Listing_Options::record( $product, $result['options'] ?? null, (string) $item_id );

		// Record which build sent this. Without it there is no way to tell a
		// listing carrying the right item specifics from one sent before a fix
		// that added them — the listing on eBay looks the same from here.
		$product->update_meta_data( '_ebay_export_pushed_version', TCGIANT_SYNC_VERSION );

		// And the description eBay now has: which template and version,
		// and the hashes 3.28.1's re-send compares. Only here, once eBay
		// has accepted it - never in build_item_xml(), which Verify and
		// the preview call too.
		self::record_description_sent( $product, $result['desc'] ?? null, (string) $item_id );

		// A newly created listing is live, so clear any stale "Ended"
		// state left over from the listing it replaced — otherwise the
		// product keeps showing as ended and the ended-listing cron
		// would mark it so again.
		if ( 'updated' !== $action ) {
			$product->update_meta_data( '_ebay_listing_status', 'Active' );
			// When it began and when it ends, where eBay has said: an import
			// linking a listing it has read (3.28.7), and a push that relisted
			// an imported auction as itself, with the end RelistItem gave it
			// (3.28.8). Any other push has neither until a sync reads the
			// listing.
			if ( '' !== $end_time ) {
				$product->update_meta_data( '_ebay_end_time', $end_time );
			} else {
				$product->delete_meta_data( '_ebay_end_time' );
			}
			if ( '' !== $start_time ) {
				$product->update_meta_data( '_ebay_start_time', $start_time );
			}

			// The new listing is on the shop's own site - build_item_xml()
			// sends <Site> from the same setting - whatever site the one it
			// replaced was on. Left as the old one's, the next push to find
			// this listing ended would be refused for a site it is not on,
			// for want of a sync that saves it again.
			// eBay Motors, for a listing a push made there (3.28.9).
			$product->update_meta_data( '_ebay_site', ! empty( $result['site'] ) ? (string) $result['site'] : TCGiant_Sync_API::instance()->get_marketplace_config()['site'] );

			// What was settled about the listing this replaces is spent.
			foreach ( TCGiant_Sync_Inventory::SETTLE_KEYS as $settle_key ) {
				$product->delete_meta_data( $settle_key );
			}
			delete_transient( 'tcgiant_restocked_after_sale' );

			// Record what was created. The revise path picks its eBay call from
			// this, so a product relisted as an auction that still read as
			// fixed-price would have been revised through the wrong one.
			if ( ! empty( $result['listing_type'] ) ) {
				$product->update_meta_data( '_ebay_listing_type', $result['listing_type'] );
				// Known to be this listing's: the stock push may end a
				// fixed-price one without asking eBay what it is (3.28.0).
				$product->update_meta_data( '_ebay_listing_type_item', (string) $item_id );
				if ( 'Chinese' === (string) $result['listing_type'] ) {
					TCGiant_Sync_Inventory::auctions_seen();
				}

				// An auction this push put up is the shop's own: once it
				// ends unsold, the product goes back on sale at its price.
				if ( 'Chinese' === $result['listing_type'] ) {
					$product->update_meta_data( TCGiant_Sync_Inventory::AUCTION_LISTED_KEY, (string) $item_id );
				} else {
					$product->delete_meta_data( TCGiant_Sync_Inventory::AUCTION_LISTED_KEY );
				}
			}

			// The last auction's bids and prices describe a listing
			// this one replaces.
			foreach ( TCGiant_Sync_Inventory::AUCTION_FIGURE_KEYS as $figure_key ) {
				$product->delete_meta_data( $figure_key );
			}
		}

		if ( ! empty( $result['previous_item_id'] ) ) {
			$product->update_meta_data( '_ebay_previous_item_id', $result['previous_item_id'] );
			TCGiant_Sync_Logger::log( sprintf(
				'Relisted "%s" (WC #%d): ended listing %s replaced by new listing %s.',
				$title,
				$product_id,
				$result['previous_item_id'],
				$item_id
			), 'success' );
		}

		$product->delete_meta_data( '_ebay_export_pushing_since' );
		// The push is over: there is no listing of it left to look for, nor
		// to keep order sync's sales of off the link's stock (3.28.7).
		$product->delete_meta_data( '_ebay_push_attempt' );
		$product->delete_meta_data( '_ebay_push_attempt_last' );
		$product->delete_meta_data( '_ebay_unlinked_sold' );
		// Linked, by a push that made the listing or by the import's link of
		// one: an Unlink it was given is over (3.53.0). The key is
		// TCGiant_Sync_Listing_Link::UNLINKED_META's.
		if ( ! empty( $product->get_meta( '_ebay_unlinked_from' ) ) ) {
			$product->delete_meta_data( '_ebay_unlinked_from' );
		}
		TCGiant_Sync_Runtime::guard_loops();
		try {
			$product->save();
		} finally {
			TCGiant_Sync_Runtime::unguard_loops();
		}

		// A SKU made from the ended listing's number moves to the new one.
		if ( ! empty( $result['previous_item_id'] ) ) {
			TCGiant_Sync_Inventory::follow_item_number_sku( $product_id, (string) $result['previous_item_id'], (string) $item_id );
		}

		// Put it on the Listings screen.
		//
		// Nothing here ever wrote to that table. Only the importer did, so a
		// shop that lists by pushing from WooCommerce - never importing -
		// had an empty Listings screen no matter how much it had listed,
		// which put End Listing, Relist and bulk Push out of reach for
		// exactly the products the plugin had created.
		//
		// A no-op when the table is missing, so it cannot fail a push.
		$row = array(
			'product_id'     => $product_id,
			'ebay_item_id'   => $item_id,
			'listing_status' => 'Active',
			'ebay_url'       => 'https://www.ebay.com/itm/' . $item_id,
			'ebay_title'     => $title,
			// A push creates the listing, so it started now. Without this a
			// freshly listed item would sort as though it had no start date
			// until the hourly refresh next looked at it. An import linking a
			// listing it has read gives eBay's own StartTime (3.28.7).
			'ebay_start_time' => '' !== $start_time ? $start_time : gmdate( 'Y-m-d\TH:i:s.000\Z' ),
			'last_synced'    => current_time( 'mysql' ),
			'last_pushed'    => current_time( 'mysql' ),
		);
		if ( '' !== $end_time ) {
			$row['ebay_end_time'] = $end_time;
		}

		// The type eBay gave, or none: the listings table writes a row's
		// type to the product too, and the stock push took a written
		// FixedPriceItem nobody had from eBay for eBay's word.
		if ( '' !== (string) $product->get_meta( '_ebay_listing_type' ) ) {
			$row['listing_type'] = (string) $product->get_meta( '_ebay_listing_type' );
		}

		// Price and quantity only where this product carries the real
		// figures. A variable product's live on its variations, so reading
		// them here would record 0.00 and 0 and the Listings screen would
		// show every variable listing as free and sold out. A column left
		// out keeps whatever the last import knew, which is the honest
		// answer rather than a confident wrong one.
		if ( ! $product->is_type( 'variable' ) ) {
			// The price eBay was sent, where the push sent one (3.29.0).
			$price = $result['prices'][ $product_id ] ?? $product->get_regular_price();
			if ( is_numeric( $price ) ) {
				$row['ebay_price'] = (float) $price;
			}

			$stock = $product->get_stock_quantity();
			if ( null !== $stock && '' !== $stock ) {
				$row['ebay_quantity'] = max( 0, (int) ( $product->managing_stock() ? TCGiant_Sync_Stock_Buffer::figure( $product, (int) $stock ) : $stock ) );
			}
		}

		// An auction is one item however many are in stock, and that is what
		// was sent.
		if ( isset( $row['listing_type'] ) && 'Chinese' === $row['listing_type'] ) {
			$row['ebay_quantity'] = 1;
		}

		TCGiant_Sync_DB::upsert( $row );
	}

	// -------------------------------------------------------------------------
	// A Push That Did Not Finish
	// -------------------------------------------------------------------------

	/**
	 * Count one push's outcome in the export figures.
	 *
	 * While a bulk push is running its figures are its own. A product pushed
	 * from its own screen meanwhile used to be counted into them, so a batch of
	 * three in which one push died could still add up to three and call itself
	 * complete. Outside a bulk push every push counts, as it always has: the
	 * export screen's total is made of them.
	 *
	 * Counted from the state as the database has it, not this request's
	 * copy. The count writes the whole state back, and a queue runner that
	 * began while a bulk push was still being scheduled holds it as
	 * "scheduling": written back, the batch said so again, and nothing ended
	 * it until it was fifteen minutes old.
	 *
	 * @param int    $product_id The product pushed.
	 * @param string $field      total_pushed or total_errors.
	 * @param array  $also       Other state to write with it.
	 */
	private static function count_outcome( $product_id, $field, array $also = array() ) {
		self::forget_cached_export_state();
		$state = self::get_export_state();
		$batch = isset( $state['product_ids'] ) && is_array( $state['product_ids'] ) ? array_map( 'intval', $state['product_ids'] ) : null;

		if ( null !== $batch && in_array( $state['status'] ?? '', array( 'scheduling', 'queued', 'pushing' ), true ) && ! in_array( (int) $product_id, $batch, true ) ) {
			return;
		}

		self::update_export_state( array_merge( $also, array( $field => (int) ( $state[ $field ] ?? 0 ) + 1 ) ) );
	}

	/**
	 * A push that threw: logged, and said on the product.
	 *
	 * The product's status used to be left as it was, so it went on saying
	 * "queued" for a push whose error was right there in the log - and from
	 * this version it would go on saying "pushing", and then that the push
	 * never finished.
	 *
	 * One that threw after eBay had made a listing the product does not hold
	 * is a push that did not finish, as one the host killed is, and the
	 * product is marked failed, not error. Marked error, it read as a push
	 * eBay had refused - Unlink dropped it, Link left it, and Clear was
	 * offered on it - so doing as it said, Unlink then Link, or Link, left a
	 * product whose push had made the listing looking imported, and "Remove
	 * sold products" trashed it when that listing sold out.
	 *
	 * One that threw with nothing made, after an earlier push that did not
	 * finish, leaves the product saying that one did not, in its words, and
	 * then what stopped this one.
	 *
	 * @param string $line What happened, as it is logged.
	 * @return bool Whether the product is left saying a push did not finish:
	 *              eBay had made a listing the product does not hold, or an
	 *              earlier push did not finish.
	 */
	private static function record_push_exception( $line ) {
		$push       = self::$in_flight;
		$product_id = is_array( $push ) ? (int) $push['product_id'] : 0;

		// eBay may already have made the listing, and the number is known only
		// here, in this request. Still linked to the listing it replaced, the
		// product has no Link to use until it is unlinked from that one.
		$made = $product_id && '' !== $push['created'] && (string) get_post_meta( $product_id, '_ebay_item_id', true ) !== $push['created'];
		if ( $made ) {
			$line .= '' !== $push['linked']
				? sprintf( ' eBay had already created listing %1$s for it in place of ended listing %2$s: Unlink it from listing %2$s, then use Link with item number %1$s; pushing it again would list it twice.', $push['created'], $push['linked'] )
				: sprintf( ' eBay had already created listing %s for it: use Link on the product with that item number; pushing it again would list it twice.', $push['created'] );
		}

		TCGiant_Sync_Logger::error( $line );

		// One that made nothing, after an earlier push that did not finish,
		// leaves the product saying that one did not: see push_product().
		$earlier = ( ! $made && $product_id && isset( $push['unfinished'] ) ) ? (string) $push['unfinished'] : null;

		if ( $product_id ) {
			update_post_meta( $product_id, '_ebay_export_status', ( $made || null !== $earlier ) ? 'failed' : 'error' );
			update_post_meta( $product_id, '_ebay_export_error', null !== $earlier ? $earlier . self::REFUSED_AFTER_UNFINISHED . $line : $line );
			delete_post_meta( $product_id, '_ebay_export_pushing_since' );
		}

		return $made || null !== $earlier;
	}

	/**
	 * PHP has killed a push.
	 *
	 * Runs on shutdown, after the record of the death is written, so it must
	 * allocate little. What it says is built from what the push already held,
	 * and goes straight to the log file and the product's meta.
	 *
	 * @param string $message What the record of the death said.
	 */
	public static function on_push_death( $message ) {
		$push            = self::$in_flight;
		self::$in_flight = null;

		if ( ! is_array( $push ) ) {
			return;
		}

		self::report_unfinished_push( $push['product_id'], $push['title'], $push['linked'], $push['ended'], $push['created'], 'your server stopped it', true );
	}

	/**
	 * Action Scheduler found a push still running five minutes on, and has
	 * marked it failed.
	 *
	 * Time is all its queue cleaner goes by: an action still marked as running
	 * that long after it began. Nearly always the request running it was
	 * killed outright, but a push that was only slow looks just the same, so
	 * this says what was seen. A death PHP itself saw, reported from the
	 * dying request, is the one that can say the server stopped it.
	 *
	 * @param int $action_id The action.
	 * @param int $timeout   Seconds it waited.
	 */
	public function on_push_action_failed( $action_id, $timeout = 0 ) {
		$timeout = (int) $timeout;

		if ( $timeout >= 60 ) {
			$minutes = (int) round( $timeout / 60 );
			$waited  = $minutes . ( 1 === $minutes ? ' minute' : ' minutes' );
		} else {
			$waited = $timeout > 0 ? $timeout . ( 1 === $timeout ? ' second' : ' seconds' ) : '';
		}

		$why = '' !== $waited
			? sprintf( 'Action Scheduler found it still running %s on and gave up on it, so your server most likely stopped it', $waited )
			: 'Action Scheduler found it still running and gave up on it, so your server most likely stopped it';

		$this->push_action_ended( $action_id, $why, false );
	}

	/**
	 * Action Scheduler saw a PHP fatal error end the request running a push.
	 * Runs on shutdown, in the dying request.
	 *
	 * @param int   $action_id The action.
	 * @param array $error     error_get_last().
	 */
	public function on_push_action_shutdown( $action_id, $error = array() ) {
		$this->push_action_ended( $action_id, 'your server stopped it', true );
	}

	/**
	 * A push threw past everything that catches it inside the push.
	 *
	 * @param int            $action_id The action.
	 * @param Throwable|null $exception What was thrown.
	 */
	public function on_push_action_threw( $action_id, $exception = null ) {
		$why = $exception instanceof Throwable
			? sprintf( 'it stopped with an error (%s)', $exception->getMessage() )
			: 'it stopped with an error';

		$this->push_action_ended( $action_id, $why, false );
	}

	/**
	 * One of Action Scheduler's actions ended without finishing. If it was a
	 * push, say so on the product and in the log, and see whether the batch
	 * it belonged to was waiting on anything else.
	 *
	 * @param int    $action_id The action.
	 * @param string $why       How it ended, for the log line.
	 * @param bool   $dying     Whether this request is on its way out.
	 */
	private function push_action_ended( $action_id, $why, $dying ) {
		$product_id = self::push_action_product( $action_id );
		if ( ! $product_id ) {
			return;
		}

		$push = self::$in_flight;
		$ours = is_array( $push ) && (int) $push['product_id'] === $product_id;

		// This request's own push, dying now, is left to on_push_death(): the
		// record of the death is still to be written, and saying what to do
		// about it belongs after it.
		if ( ! ( $dying && $ours ) ) {
			self::report_unfinished_push(
				$product_id,
				$ours ? $push['title'] : (string) get_post_field( 'post_title', $product_id ),
				$ours ? $push['linked'] : (string) get_post_meta( $product_id, '_ebay_item_id', true ),
				// The push died before it wrote anything back, so what the product
				// says of its listing is what the push began with.
				$ours ? $push['ended'] : self::linked_listing_ended( $product_id ),
				$ours ? $push['created'] : '',
				$why,
				$dying
			);
		}

		if ( $dying ) {
			// Last of all on the way out, after the record of the death: this
			// reads and writes the export state, which takes memory a request
			// that has just run out of it may not have.
			register_shutdown_function( array( $this, 'complete_export_after_death' ), $product_id );
			return;
		}

		$this->check_export_completion( $product_id );
	}

	/**
	 * The batch a dead push belonged to may have been waiting on nothing
	 * else, and no other push is left to say it has finished. Runs on
	 * shutdown, last.
	 *
	 * @param int $product_id The product whose push died.
	 */
	public function complete_export_after_death( $product_id ) {
		try {
			$this->check_export_completion( (int) $product_id );
		} catch ( Throwable $e ) {
			// The push's own line is written; this was only the summary.
			unset( $e );
		}
	}

	/**
	 * The product an Action Scheduler action pushes, or 0 if it is not a push.
	 *
	 * @param int $action_id The action.
	 * @return int
	 */
	private static function push_action_product( $action_id ) {
		// is_callable() rather than method_exists(): the same answer for
		// ActionScheduler::store(), which is public and static, and one PHPStan
		// can follow without stubs for Action Scheduler.
		if ( ! class_exists( 'ActionScheduler' ) || ! is_callable( array( 'ActionScheduler', 'store' ) ) ) {
			return 0;
		}

		try {
			$action = ActionScheduler::store()->fetch_action( $action_id );
		} catch ( Exception $e ) {
			return 0;
		}

		if ( ! is_object( $action ) || ! method_exists( $action, 'get_hook' ) || self::PUSH_ACTION !== $action->get_hook() ) {
			return 0;
		}

		$args = $action->get_args();
		if ( ! is_array( $args ) || ! $args ) {
			return 0;
		}

		return (int) ( isset( $args['product_id'] ) ? $args['product_id'] : reset( $args ) );
	}

	/**
	 * Say in the log and on the product that a push did not finish.
	 *
	 * Once only. Action Scheduler and the record of the death can each report
	 * the same push, and a push that has finished since - or never began - is
	 * left alone.
	 *
	 * @param int    $product_id The product.
	 * @param string $title      Its name.
	 * @param string $linked     The eBay listing it was linked to, or ''.
	 * @param bool   $ended      Whether that listing had ended.
	 * @param string $created    The listing eBay created for it, if known.
	 * @param string $why        How it ended.
	 * @param bool   $dying      Whether this request is on its way out.
	 * @return bool Whether anything was said.
	 */
	private static function report_unfinished_push( $product_id, $title, $linked, $ended, $created, $why, $dying ) {
		$product_id = (int) $product_id;
		$status     = (string) get_post_meta( $product_id, '_ebay_export_status', true );

		if ( 'pushing' !== $status && 'queued' !== $status ) {
			return false;
		}

		$message = self::unfinished_push_message( $product_id, $title, $linked, $ended, $created, $why );

		// The line first: an append to the file, and what the shop reads.
		if ( $dying ) {
			TCGiant_Sync_Logger::write_now( $message, 'error' );
		} else {
			TCGiant_Sync_Logger::error( $message );
		}

		update_post_meta( $product_id, '_ebay_export_status', 'failed' );
		update_post_meta( $product_id, '_ebay_export_error', $message );

		return true;
	}

	/**
	 * What to tell the shop about a push that did not finish.
	 *
	 * The danger is a second listing. eBay may well have created the first
	 * before the request was stopped, and the product, holding no item
	 * number, looks as if it was never pushed - so the obvious thing to do,
	 * pushing it again, lists it twice. Link is the way out.
	 *
	 * A linked product has no Link to use: the product screen offers it only
	 * to a product with no listing. Its push was revising that listing - or,
	 * if the listing had ended, making a new one in its place. The old one
	 * then looks exactly as it should, and checking it before pushing again
	 * is how the second new listing got made. Unlink, then Link, is the way
	 * out there.
	 *
	 * @param int    $product_id The product.
	 * @param string $title      Its name.
	 * @param string $linked     The eBay listing it was linked to, or ''.
	 * @param bool   $ended      Whether that listing had ended.
	 * @param string $created    The listing eBay created for it, if known.
	 * @param string $why        How it ended.
	 * @return string
	 */
	private static function unfinished_push_message( $product_id, $title, $linked, $ended, $created, $why ) {
		$head = sprintf( 'The push of "%s" (WC #%d) did not finish - %s', $title, (int) $product_id, $why );

		// Linked, and given a new listing: the old one had ended, and this was
		// its replacement.
		if ( '' !== (string) $created && '' !== (string) $linked ) {
			return $head . sprintf( ' after eBay created listing %1$s in place of ended listing %2$s. Unlink it from listing %2$s, then use Link with item number %1$s; pushing it again would list it twice.', $created, $linked );
		}

		if ( '' !== (string) $created ) {
			return $head . sprintf( ' after eBay created listing %s. Use Link on the product with that item number; pushing it again would list it twice.', $created );
		}

		if ( '' !== (string) $linked ) {
			return $head . ( $ended
				? sprintf( '. It is linked to eBay listing %s, which had ended, so this push was making a new one in its place: look on eBay for it, and if it is there, Unlink this product and Link it to the new item number - pushing it again would list it twice.', $linked )
				: sprintf( '. It is linked to eBay listing %s. If that listing had ended, this push was making a new one in its place: look on eBay for it, and if it is there, Unlink this product and Link it to the new item number - pushing it again would list it twice.', $linked ) );
		}

		return $head . '. If the listing is on eBay, use Link on the product with its item number; pushing it again would list it twice.';
	}

	/**
	 * A push that would make a new listing for a product unlinked from a
	 * listing that was still live (3.53.0, TCGiant_Sync_Listing_Link::
	 * UNLINKED_META): that listing is still for sale on eBay, and a new one
	 * would list the product twice. Asked in do_push() after the refusals
	 * it makes from what the site holds - the push's settings, no stock, a
	 * buffer that leaves nothing, the item specifics - so that a push
	 * refused for one of those spends no GetItem, and before the item is
	 * built: before a photo is uploaded or anything is sent to make the
	 * listing. Every push of a product
	 * runs through do_push() - the edit screen's Push, the products list's
	 * button and bulk action, the Listings page's bulk push and Refresh coin
	 * listings, each queued and run by process_single_push() - and its
	 * new-listing block is the only place AddItem and AddFixedPriceItem go.
	 *
	 * Only for a product with no listing: one that has a listing revises or
	 * relists it, and a link takes the mark off.
	 *
	 * Another product linked to that listing since has it: the mark is
	 * forgotten, with no call (unlinked_listing_held()). Otherwise eBay is
	 * asked once, with the GetItem Link sends (TCGiant_Sync_API::get_item(),
	 * counted and held at the day's ceiling as any is). Active: refused.
	 * Over, but relisted on eBay as another item (ListingDetails.
	 * RelistedItemID - Seller Hub's Relist, an auction's own relist): the
	 * relist is the live copy of these goods. Another product linked to the
	 * relist has it, as above; otherwise refused, and the mark moves to the
	 * relist - its site and time kept - so the eBay tab gives that number
	 * and the next push asks eBay about that one. No second GetItem, and no
	 * chain followed. Ended with no relist, or not on the account (17 or
	 * 231, as the stock push reads them): forgotten, said, and the push goes
	 * on. Anything else - no answer, a refusal to send, an answer that does
	 * not say - refused until it can be asked, the mark kept.
	 *
	 * @param WC_Product $product The product being pushed.
	 * @return WP_Error|null The refusal, or null to go on.
	 */
	private function unlinked_listing_guard( WC_Product $product ) {
		$product_id = (int) $product->get_id();
		// The key is TCGiant_Sync_Listing_Link::UNLINKED_META's.
		if ( '' !== (string) get_post_meta( $product_id, '_ebay_item_id', true ) || empty( get_post_meta( $product_id, '_ebay_unlinked_from', true ) ) ) {
			return null;
		}
		$mark = TCGiant_Sync_Listing_Link::unlinked_from( $product_id );
		if ( null === $mark ) {
			return null;
		}
		$item_id = $mark['item'];

		if ( $this->unlinked_listing_held( $product_id, $item_id ) ) {
			return null;
		}

		$response = TCGiant_Sync_API::instance()->get_item( $item_id );
		$status   = '';
		$why      = '';
		if ( is_wp_error( $response ) ) {
			if ( array_intersect( TCGiant_Sync_API::error_codes( $response ), array( '17', '231' ) ) ) {
				$status = 'NotFound';
			} else {
				$why = $response->get_error_message();
			}
		} elseif ( is_array( $response ) && ! empty( $response['Item'] ) && is_array( $response['Item'] ) ) {
			$status = TCGiant_Sync_API::scalar_value( $response['Item']['SellingStatus']['ListingStatus'] ?? '' );
			if ( '' === $status ) {
				$why = __( 'eBay did not say whether it is live', 'tcgiant-sync' );
			}
		} else {
			$why = __( 'eBay sent nothing for it', 'tcgiant-sync' );
		}

		if ( 'Active' === $status ) {
			return new WP_Error(
				'unlinked_listing_live',
				sprintf(
					/* translators: %s: eBay item number */
					__( 'Not pushed: this product was unlinked from eBay listing %s, which is still live on eBay, so pushing would list it twice. End that listing on eBay, or link this product back to it, then push again.', 'tcgiant-sync' ),
					$item_id
				)
			);
		}

		// Over, but eBay relisted it: the relist is the live copy of these
		// goods. One call, no chain - the mark moves to the relist, so the
		// tab fills that number in and the next push asks eBay about it.
		if ( is_array( $response ) && ! empty( $response['Item'] ) && is_array( $response['Item'] ) ) {
			$relist = trim( TCGiant_Sync_API::scalar_value( $response['Item']['ListingDetails']['RelistedItemID'] ?? '' ) );
			if ( 1 === preg_match( '/^[1-9]\d{0,18}\z/', $relist ) && $relist !== $item_id ) {
				if ( $this->unlinked_listing_held( $product_id, $relist ) ) {
					return null;
				}
				$mark['item'] = $relist;
				update_post_meta( $product_id, '_ebay_unlinked_from', $mark );
				return new WP_Error(
					'unlinked_listing_relisted',
					sprintf(
						/* translators: 1: eBay item number unlinked from, 2: its relist */
						__( 'Not pushed: eBay listing %1$s, which this product was unlinked from, was relisted on eBay as %2$s, so pushing could list it twice. Link this product to %2$s, or end that listing on eBay, then push again.', 'tcgiant-sync' ),
						$item_id,
						$relist
					)
				);
			}
		}
		if ( '' === $status ) {
			return new WP_Error(
				'unlinked_listing_unknown',
				sprintf(
					/* translators: 1: eBay item number, 2: why eBay could not be asked */
					__( 'Not pushed: could not check whether eBay listing %1$s, which this product was unlinked from, is still live (%2$s). Try again later.', 'tcgiant-sync' ),
					$item_id,
					'' !== $why ? $why : __( 'no answer', 'tcgiant-sync' )
				)
			);
		}

		delete_post_meta( $product_id, '_ebay_unlinked_from' );
		TCGiant_Sync_Logger::log( sprintf(
			'Push of WC #%1$d: eBay listing %2$s, which it was unlinked from, is no longer live (%3$s), so it is pushed as a new listing.',
			$product_id,
			$item_id,
			'NotFound' === $status ? 'not on this eBay account' : $status
		) );
		return null;
	}

	/**
	 * Whether another product, not in the Trash, is linked to a listing a
	 * product was unlinked from - the listing itself, or eBay's relist of it
	 * (3.53.0). That product has the listing now, so the mark is forgotten,
	 * straight to the table so it is gone whatever becomes of the push, and
	 * the push goes on. One rule for both, which change together.
	 *
	 * @param int    $product_id The product being pushed.
	 * @param string $item_id    The eBay item number.
	 * @return bool
	 */
	private function unlinked_listing_held( $product_id, $item_id ) {
		if ( ! TCGiant_Sync_Listing_Link::find_products_sharing_item_id( $product_id, $item_id ) ) {
			return false;
		}
		delete_post_meta( $product_id, '_ebay_unlinked_from' );
		return true;
	}

	/**
	 * The line Verify adds for a product unlinked from a live listing
	 * (3.53.0): what a push would be refused for, from the mark alone - no
	 * call to eBay. '' when there is no mark, or the product has a listing.
	 *
	 * @param int $product_id The product.
	 * @return string Plain text.
	 */
	public static function unlinked_verify_line( $product_id ) {
		$product_id = (int) $product_id;
		if ( '' !== (string) get_post_meta( $product_id, '_ebay_item_id', true ) || empty( get_post_meta( $product_id, '_ebay_unlinked_from', true ) ) ) {
			return '';
		}
		$mark = TCGiant_Sync_Listing_Link::unlinked_from( $product_id );
		if ( null === $mark ) {
			return '';
		}
		return sprintf(
			/* translators: %s: eBay item number */
			__( 'A push would be refused while eBay listing %s, which this product was unlinked from, is still live on eBay, so that it is not listed twice. End that listing on eBay, or link this product back to it.', 'tcgiant-sync' ),
			$mark['item']
		);
	}

	/**
	 * Whether a push of a product makes a new listing, as far as the product
	 * knows (3.28.5): it has no listing, or the one it has is over
	 * (linked_listing_ended()). Otherwise it revises the live one. The push,
	 * its button and Bulk Verify validate by this
	 * (validate_export_settings()'s $new_listing), as the eBay tab's
	 * readiness line judges; a push that then finds its listing ended checks
	 * the new listing again before making it.
	 *
	 * @param int $product_id The product.
	 * @return bool
	 */
	public static function pushes_new_listing( $product_id ) {
		return empty( get_post_meta( (int) $product_id, '_ebay_item_id', true ) ) || self::linked_listing_ended( $product_id );
	}

	/**
	 * Whether the listing a product is linked to is over, as far as the
	 * product knows: a sync marked it ended, or it runs a fixed number of days
	 * and its end time has passed (end_time_says_ended()). The
	 * same judgement as TCGiant_Sync_Admin::listing_has_ended(), which the
	 * product screens make - here because the push runs where the admin
	 * class is not loaded.
	 *
	 * @param int $product_id The product.
	 * @return bool
	 */
	public static function linked_listing_ended( $product_id ) {
		$product_id = (int) $product_id;

		if ( '' === (string) get_post_meta( $product_id, '_ebay_item_id', true ) ) {
			return false;
		}

		if ( 'Ended' === (string) get_post_meta( $product_id, '_ebay_listing_status', true ) ) {
			return true;
		}

		return self::end_time_says_ended(
			(string) get_post_meta( $product_id, '_ebay_end_time', true ),
			(string) get_post_meta( $product_id, '_ebay_listing_duration', true ),
			(string) get_post_meta( $product_id, '_ebay_listing_type', true )
		);
	}

	/**
	 * Whether a listing's recorded end time, gone by, means it is over.
	 *
	 * Only for a listing that runs a fixed number of days: a Days_ duration,
	 * or an auction, which always has one. A Good 'Til Cancelled listing's
	 * end time is its next renewal - eBay moves it on a month at a time - so
	 * once it has gone by, the listing has most likely been renewed, and only
	 * a sync reading it again can say. One with no duration recorded is not
	 * judged by its date either.
	 *
	 * @param string $end_time     Recorded end time, ISO 8601.
	 * @param string $duration     Recorded _ebay_listing_duration.
	 * @param string $listing_type Recorded _ebay_listing_type.
	 * @return bool
	 */
	public static function end_time_says_ended( $end_time, $duration = '', $listing_type = '' ) {
		$ends_at = '' !== (string) $end_time ? strtotime( (string) $end_time ) : false;

		if ( ! $ends_at || $ends_at >= time() ) {
			return false;
		}

		return 0 === strpos( (string) $duration, 'Days_' )
			|| ( '' === (string) $duration && 'Chinese' === (string) $listing_type );
	}

	/**
	 * Where a product's last push stands, for the product screens.
	 *
	 * @param int      $product_id The product.
	 * @param int|null $now        Unix time, for the harness; now if null.
	 * @return string 'pushing', 'stale' (said it was pushing for too long to
	 *                believe), 'failed' (did not finish), or ''.
	 */
	public static function push_progress( $product_id, $now = null ) {
		$status = (string) get_post_meta( $product_id, '_ebay_export_status', true );

		if ( 'failed' === $status ) {
			return 'failed';
		}

		if ( 'pushing' !== $status ) {
			return '';
		}

		$since = (int) get_post_meta( $product_id, '_ebay_export_pushing_since', true );
		$now   = null === $now ? time() : (int) $now;

		return ( $since > 0 && $now - $since > self::PUSH_STALE_AFTER ) ? 'stale' : 'pushing';
	}

	// -------------------------------------------------------------------------
	// Core Push Logic
	// -------------------------------------------------------------------------

	/**
	 * Execute the push for a single product — creates or updates the eBay listing.
	 *
	 * @param WC_Product $product The WooCommerce product.
	 * @return array|WP_Error On success, array with 'item_id' and 'action' keys.
	 */
	private function do_push( WC_Product $product ) {
		// A new push: its photos are decided afresh (get_product_image_urls()).
		$this->pictures_for = array();
		$this->grade_said   = array();
		$this->card_said    = array();
		$this->build_for    = 'Push';
		$this->read_missed  = null;
		$this->aspects_read = array();
		// And the uploads refused while deciding them (3.32.1 fix round 1),
		// and whether an upload's address without a number was said (3.49.2).
		$this->upload_refusals = array();
		$this->unnumbered_said = false;

		$settings = $this->get_export_settings( $product->get_id() );

		// An imported listing's revise that sends its category, condition or
		// business policies, and needs eBay's own value for another the
		// plugin has not read (3.28.8): the listing is read once with GetItem
		// first, and recorded, and eBay's values decide what goes. Not for a
		// price, quantity, title or description change, which needs none;
		// never again for a listing read so; not for a push refused below for
		// a reason no read changes, nor on a staging copy. A read that fails
		// refuses the push where the value it waited on decides it, as it
		// would be refused without one; one for a partial condition of the
		// product's own alone sends the rest of the Update without it
		// (goes_without_read()). Either way the listing is not read again
		// within the hour. A read that finds the listing ended, on whatever
		// site, takes the ended path below with its answer: its sales are
		// brought in, and then the site rule holds it, as when a revise is
		// refused as ended. One still live is revised on whatever site, as
		// before, and its site recorded.
		// For a shop on eBay US, a listing that has not said which site it is
		// on, or which part of eBay Motors (TCGiant_Sync_Motors::site_unknown())
		// is read first as well, which records both (3.28.9): a revise goes to
		// the listing's own site, never one its category would pick. A read
		// that fails sends the Update to the shop's own site, as before.
		$read_ended = null;
		$unread     = self::pushes_new_listing( $product->get_id() ) ? array() : self::live_unknown_groups( $settings );
		if ( ! self::pushes_new_listing( $product->get_id() ) && TCGiant_Sync_Motors::site_unknown( $settings ) ) {
			$unread[] = 'site';
		}
		if ( $unread && ! $this->refused_without_a_read( $product, $settings ) ) {
			$read = $this->read_listing_first( $product, $unread, $settings );
			if ( null === $read ) {
				$settings['_live_read_failed'] = true;
			} else {
				$settings = $this->get_export_settings( $product->get_id() );
				if ( self::read_says_ended( $read ) ) {
					$read_ended = array( 'Item' => $read );
				}
			}
		}

		// What an eBay Motors listing needs, settled before anything is
		// built or refused (3.28.9): the site the calls go to, and what eBay
		// takes there.
		$settings = $this->settle_motors( $settings, self::pushes_new_listing( $product->get_id() ) );

		// Validate required settings before hitting the API: as a new
		// listing's when there is no live listing to revise (3.28.5).
		$validation = $this->validate_export_settings( $settings, self::pushes_new_listing( $product->get_id() ) );
		if ( is_wp_error( $validation ) ) {
			return $validation;
		}

		// Refuse to list a stock-managed product with nothing available.
		// build_item_xml() floors the quantity at 1 so that Verify still
		// produces valid XML, which meant pushing an out-of-stock product
		// created a live eBay listing offering one unit that cannot be
		// fulfilled — and, with auto-end-on-zero-stock enabled, the stock
		// listener then immediately ended the listing it had just created.
		if ( ! $product->is_type( 'variable' ) && $product->managing_stock() && (int) $product->get_stock_quantity() < 1 ) {
			return new WP_Error(
				'out_of_stock',
				__( 'Cannot list on eBay: this product has no stock available. Add stock, or turn off stock management for it, then push again.', 'tcgiant-sync' )
			);
		}
		// Nor one a buffer leaves nothing of for eBay (3.45.0): treated as
		// out of stock there - never an auction, which is one item (fix round
		// 1, review 1's H1). An Update says so in its own words.
		if ( $this->buffer_leaves_nothing( $product, $settings ) ) {
			return new WP_Error(
				'out_of_stock',
				self::pushes_new_listing( $product->get_id() )
					? sprintf(
						/* translators: %d: the stock */
						__( 'Cannot list on eBay: its stock of %d, less "Keep back from eBay" (or no more than "Show at most on eBay"), leaves nothing for eBay. Change those on its eBay tab or in Settings, or add stock, then push again.', 'tcgiant-sync' ),
						(int) $product->get_stock_quantity()
					)
					: sprintf(
						/* translators: %d: the stock */
						__( 'Not updated on eBay: its stock of %d, less "Keep back from eBay" (or no more than "Show at most on eBay"), leaves nothing for eBay. eBay still shows its last figure; Send stock to eBay sets it to 0 (or ends it). Change those on its eBay tab or in Settings, or add stock, then update it again.', 'tcgiant-sync' ),
						(int) $product->get_stock_quantity()
					)
			);
		}

		// A product with a listing has its item built for the revise below.
		// That listing keeps the category it is in (3.28.1): eBay does not move
		// a live fixed-price listing to another category once it has sales, so
		// a retired ID is mapped only for a new listing - here, and for one in
		// place of an ended listing below - and Verify. The item specifics and
		// the card details follow the category sent.
		$ebay_item_id = $product->get_meta( '_ebay_item_id' );

		$kept_settings = self::keep_listing_category( $settings );
		// A revise goes to the listing's own site (3.28.9), even of a listing
		// the product holds ended, whose push was settled as a new listing's:
		// the revise that finds it ended goes where the listing is.
		if ( ! empty( $ebay_item_id ) ) {
			$kept_settings['_request_site'] = TCGiant_Sync_Motors::request_site( $kept_settings, true );
		}
		$sent_settings = ! empty( $ebay_item_id ) ? $kept_settings : $settings;

		// Fail locally with the specific missing aspects rather than sending a
		// request eBay will reject with a generic error.
		// Judged by the rule the build sends by (3.38.0 fix round 4). A
		// product held ended as the new listing the push would make in its
		// place (fix round 5).
		$judged_update   = ! empty( $ebay_item_id ) && ! self::pushes_new_listing( $product->get_id() );
		$missing_aspects = self::checks_aspects( $sent_settings, ! empty( $ebay_item_id ) ) ? $this->find_missing_required_aspects( $product, $sent_settings, $judged_update ) : array();
		if ( ! empty( $missing_aspects ) ) {
			return new WP_Error(
				'missing_required_aspects',
				sprintf(
					/* translators: %s: comma-separated list of eBay aspect names */
					__( 'eBay requires these item specifics for the selected category and they are empty: %s. Add them as product attributes (Product data → Attributes), then push again.', 'tcgiant-sync' ),
					implode( ', ', $missing_aspects )
				)
			);
		}

		// A product unlinked from a listing that was still live is not listed
		// again while that one is (3.53.0): asked here, after the refusals
		// above - its settings, no stock, a buffer that leaves nothing, the
		// item specifics - so a push refused for one of those spends no
		// GetItem; and before the item is built, so before a photo is
		// uploaded or anything is sent to make the listing.
		$unlinked = $this->unlinked_listing_guard( $product );
		if ( is_wp_error( $unlinked ) ) {
			return $unlinked;
		}

		// A product with a listing has its item built for the revise below,
		// which keeps the listing's photos when one of them would be left out.
		$item_xml = $this->build_item_xml( $product, $sent_settings, ! empty( $ebay_item_id ) );
		$held     = $this->pictures_held;

		// eBay refuses a description over 500,000 characters, tags included, and
		// a refusal is a call spent. A templated or eBay-only description is
		// measured; the plain one goes to eBay as 3.27.7 sent it.
		$too_long = $this->description_too_long();
		if ( is_wp_error( $too_long ) ) {
			return $too_long;
		}

		$api       = TCGiant_Sync_API::instance();

		// Refuse to revise a listing that more than one product claims.
		//
		// Duplicating a product used to copy _ebay_item_id, so the copy pointed
		// at the original's live listing. Revising from the copy would overwrite
		// a real listing with the copy's title, price and images. Products
		// duplicated before that was fixed still carry the stale link, so this
		// guard stays regardless.
		if ( ! empty( $ebay_item_id ) ) {
			$shared_with = TCGiant_Sync_Listing_Link::find_products_sharing_item_id( $product->get_id(), $ebay_item_id );
			if ( ! empty( $shared_with ) ) {
				$message = sprintf(
					/* translators: 1: eBay Item ID, 2: comma-separated product IDs */
					__( 'Refusing to update eBay listing %1$s: product(s) #%2$s are linked to the same listing. This usually means this product was duplicated from another one. Use "Unlink from eBay" on whichever product should not own the listing, then push again.', 'tcgiant-sync' ),
					$ebay_item_id,
					implode( ', ', $shared_with )
				);
				TCGiant_Sync_Logger::error( sprintf(
					'Blocked push for WC #%d — eBay Item %s is also claimed by WC #%s.',
					$product->get_id(), $ebay_item_id, implode( ', #', $shared_with )
				) );
				return new WP_Error( 'shared_item_id', $message );
			}
		}

		// eBay cannot change the format of a live listing, and says so in its own
		// words with nothing to suggest what to do instead. A seller moving ten
		// GTC listings to ten-day auctions pushed and got errors, ended the
		// listings by hand and pushed again, tried the bulk format action, and
		// finally republished them exactly as they had been.
		//
		// Refuse only where all three are known: a recorded format, a different
		// one asked for, and a listing recorded as Active. Anything ended, or
		// unrecorded, goes the ordinary way - the relist path below settles an
		// ended listing from eBay's own answer rather than from local state.
		// Variable products are exempt: they are always fixed-price whatever the
		// setting says, so a mismatch there means nothing.
		if ( ! empty( $ebay_item_id ) && ! $product->is_type( 'variable' ) ) {
			$live_format   = (string) $product->get_meta( '_ebay_listing_type' );
			// The format chosen FOR THIS PRODUCT, not the shop-wide default. A shop
			// whose default is Fixed Price may hold auctions imported from eBay and
			// push price changes to them all day; that must go on working. Only a
			// choice made against this product - in its eBay Listing tab, or by the
			// bulk format action - says the seller means to change the format.
			$wanted_format = (string) $product->get_meta( '_ebay_export_listing_type' );
			$is_active     = 'Active' === (string) $product->get_meta( '_ebay_listing_status' );

			if ( $is_active && '' !== $live_format && '' !== $wanted_format && $live_format !== $wanted_format ) {
				$labels = TCGiant_Sync_Catalog::LISTING_TYPES;

				return new WP_Error(
					'format_change_needs_new_listing',
					sprintf(
						/* translators: 1: current listing format, 2: requested format, 3: eBay Item ID */
						__( 'eBay cannot change a live listing from %1$s to %2$s - it needs a new listing. End listing %3$s first (TCGiant Sync, Listings, tick the products and choose End Listing), then push again: the new %2$s listing is created for you.', 'tcgiant-sync' ),
						$labels[ $live_format ] ?? $live_format,
						$labels[ $wanted_format ] ?? $wanted_format,
						$ebay_item_id
					)
				);
			}
		}

		$previous_item_id = '';
		$ended_on         = ''; // The ended listing's site, when eBay's answer said it below.
		$fixed_price      = $this->uses_fixed_price_calls( $product, $settings, $ebay_item_id );

		if ( ! empty( $ebay_item_id ) ) {
			if ( null !== $read_ended ) {
				// The read above found it ended (3.28.8): no revise, which
				// eBay would refuse, and no second GetItem below.
				$response = new WP_Error( 'listing_ended', 'The listing has ended, as eBay said when it was read for this push.' );
			} else {
				// Existing listing — revise it, on its own site (3.28.9). With
				// the listing options it takes off, after the Item (3.38.0):
				// none for a product whose options are empty.
				$full_xml = '<Item>' . "\n" . '<ItemID>' . esc_attr( $ebay_item_id ) . '</ItemID>' . "\n" . $item_xml . "\n" . '</Item>' . $this->options_deleted;
				// A whole vehicle on eBay Motors, or a listing there whose part of
				// eBay Motors is not known, is revised as before 3.28.9, and said.
				if ( TCGiant_Sync_Motors::revised_as_before( $sent_settings ) ) {
					TCGiant_Sync_Logger::log( sprintf( 'Push: eBay listing %1$s of WC #%2$d is on eBay Motors and is %3$s, so its Update goes as before 3.28.9, with the shop\'s own site. TCGiant Sync lists only eBay Motors Parts & Accessories and does not otherwise support vehicles.', $ebay_item_id, $product->get_id(), TCGiant_Sync_Motors::BRANCH_VEHICLES === (string) ( $sent_settings['_listing_branch'] ?? '' ) ? 'a vehicle listing' : 'not known to be Parts & Accessories' ) );
				}
				$revise   = function ( $xml ) use ( $api, $fixed_price, $sent_settings, $ebay_item_id, $product ) {
					return self::on_listing_site( $sent_settings, function () use ( $api, $fixed_price, $xml ) {
						return $fixed_price ? $api->revise_fixed_price_item( $xml ) : $api->revise_item( $xml );
					}, 'revise', sprintf( 'eBay listing %1$s of WC #%2$d', $ebay_item_id, $product->get_id() ), $product->get_id() );
				};
				$resends  = $this->storefront_resends();
				$response = $this->storefront_retried( $product, $revise( $full_xml ), $full_xml, $revise, $resends );
			}

			// The photos this revise was not sent, said once eBay has answered -
			// unless the listing has ended: the new listing made below says what
			// it goes without instead.
			if ( $held && ! self::is_ended_listing_error( $response ) ) {
				TCGiant_Sync_Logger::warning( self::photos_unchanged_warning( $product->get_id(), $held ) );
			}

			if ( ! is_wp_error( $response ) ) {
				// ReviseItem returns ItemID in the response.
				$returned_item_id = $response['ItemID'] ?? $ebay_item_id;
				// Its listing options, as eBay took them (3.38.0 fix round 1).
				$this->options_answered( $product->get_id(), (string) $returned_item_id, $response );
				$this->say_shop_categories( $product->get_id(), (string) $returned_item_id, $response );
				$this->say_category_kept( $product->get_id(), $kept_settings, (string) $ebay_item_id );
				self::say_policies_ignored( $product->get_id(), $settings, (string) $ebay_item_id );
				$this->say_read_missed( $product->get_id(), (string) $ebay_item_id );
				return array( 'item_id' => $returned_item_id, 'action' => 'updated', 'desc' => $this->last_render );
			}

			// An ended listing cannot be revised, and its format cannot be
			// changed — eBay requires a brand new listing. Previously this was
			// a dead end: the product kept its old Item ID, so every push tried
			// to revise again and failed the same way, with no route back to
			// being listed.
			//
			// The decision is made from eBay's own response rather than local
			// status, so a listing that is actually still live can never be
			// duplicated by mistake.
			if ( ! self::is_ended_listing_error( $response ) ) {
				// Refused while taking a listing option off (3.38.0 fix round 1).
				$this->options_answered( $product->get_id(), (string) $ebay_item_id, $response );
				return $response;
			}

			// A relist in all but name: never a new listing for an ended one on
			// another eBay site, when the shop imports only its own
			// (TCGiant_Sync_Sites). It would go up on the shop's own site at the
			// copy's figures, in the copy's currency. As for Relist, no product
			// is spared for having been pushed before: a copy revised once by
			// Push carries the same marks as the shop's own. From the site
			// recorded on the product first, before eBay is asked anything.
			$ended_site = (string) $product->get_meta( '_ebay_site' );
			if ( TCGiant_Sync_Sites::leaves_out( $ended_site ) ) {
				return $this->other_site_relist_refusal( $ended_site );
			}

			// The listing has ended, so ask eBay about it before listing anything
			// new. It may have been relisted on eBay already - by the seller, or
			// from eBay's Unsold list - and a new listing here would put a second
			// copy of the item up for sale beside that one.
			$ended = null !== $read_ended ? $read_ended : $api->get_item( $ebay_item_id );

			if ( is_wp_error( $ended ) || empty( $ended['Item'] ) ) {
				// Said as the site check says it (3.27.5) when the site is what
				// is not known, while other sites' listings are left out.
				return new WP_Error( 'relist_unchecked', sprintf(
					'' === $ended_site && TCGiant_Sync_Sites::primary_only()
						/* translators: 1: eBay item ID, 2: error */
						? __( 'could not ask eBay which site listing %1$s is on (%2$s), so it was not listed again', 'tcgiant-sync' )
						/* translators: 1: eBay item ID, 2: error */
						: __( 'could not ask eBay whether listing %1$s sold (%2$s), so it was not listed again', 'tcgiant-sync' ),
					$ebay_item_id,
					is_wp_error( $ended ) ? $ended->get_error_message() : __( 'no answer', 'tcgiant-sync' )
				) );
			}

			$ended_item = $ended['Item'];

			// eBay's own values for the listing, as this answer gives them: a
			// new listing in its place carries them (3.28.8).
			TCGiant_Sync_Ebay_Live::record( $product->get_id(), $ended_item );

			// And who made it, where nothing the product holds told: judged
			// by when this listing started, before anything is built for a
			// new one (3.28.8).
			if ( TCGiant_Sync_Ebay_Live::UNKNOWN === TCGiant_Sync_Ebay_Live::origin( $product->get_id() ) ) {
				TCGiant_Sync_Ebay_Live::learn_origin( $product->get_id(), $ended_item );
			}

			// The ended listing's own sales first, while the product still
			// follows it: see relist_ended_listing().
			if ( 'Active' !== TCGiant_Sync_API::scalar_value( $ended_item['SellingStatus']['ListingStatus'] ?? '' ) ) {
				$check = $this->ended_listing_check( $product, (string) $ebay_item_id, $ended_item );
				if ( is_wp_error( $check ) ) {
					return $check;
				}
				if ( $check ) {
					$product  = wc_get_product( $product->get_id() );
					$item_xml = $this->build_item_xml( $product, $settings );

					// Not yet a new listing: a relist made on eBay is followed
					// below, and revised, where the main photo is not asked
					// for. The new listing's own build decides (3.30.4).
					$this->main_photo_refused = null;
					// And its listing options' price rules (3.38.0 fix round
					// 2): an ended auction is relisted below, which leaves a
					// price out rather than refuse it.
					$this->options_refused = null;

					// Every item built is measured before it can be sent
					// (3.28.5), as the first was.
					$too_long = $this->description_too_long();
					if ( is_wp_error( $too_long ) ) {
						return $too_long;
					}
				}
			}

			// Then the site, from eBay's answer, before any relist of it is
			// followed: a copy on another eBay site is neither listed again
			// here nor moved on to its relist and revised there. After the
			// check, so the listing's own sales are still brought in, and
			// recorded, so the next refusal comes before any call.
			$listed_on = TCGiant_Sync_Sites::site_of( $ended_item );
			if ( TCGiant_Sync_Sites::leaves_out( $listed_on ) ) {
				TCGiant_Sync_Sites::record_site( $product->get_id(), $listed_on );
				return $this->other_site_relist_refusal( $listed_on );
			}

			$newest = $this->follow_newest_relist( $product, (string) $ebay_item_id, $ended_item, 'Push' );

			if ( is_wp_error( $newest ) ) {
				return $newest;
			}

			if ( $newest ) {
				$ebay_item_id = $newest['item_id'];
				$ended_item   = $newest['item'];
				$product      = wc_get_product( $product->get_id() );

				if ( ! $product ) {
					return new WP_Error( 'relist_unchecked', __( 'the product could not be read again', 'tcgiant-sync' ) );
				}

				// And the relist's own values (3.28.8).
				TCGiant_Sync_Ebay_Live::record( $product->get_id(), $ended_item );

				// The product follows the relist now, so this push is that
				// listing's. If PHP kills it from here on, the record of the
				// push that did not finish (3.27.4) names the listing the
				// product is linked to, and says whether the push was revising
				// it or making a new one in its place - not the listing that had
				// ended, from which it has moved on.
				if ( is_array( self::$in_flight ) && (int) self::$in_flight['product_id'] === (int) $product->get_id() ) {
					self::$in_flight['linked'] = (string) $ebay_item_id;
					self::$in_flight['ended']  = 'Active' !== TCGiant_Sync_API::scalar_value( $ended_item['SellingStatus']['ListingStatus'] ?? '' );
				}

				// The relist is live: this push belongs to it, exactly as if the
				// product had been following it all along.
				$relist_live = 'Active' === TCGiant_Sync_API::scalar_value( $ended_item['SellingStatus']['ListingStatus'] ?? '' );

				// Built again: a SKU made from the old item number has moved on
				// to the new one with the product, and the listing must not be
				// sent the old one. For the live relist, as a revise: one of its
				// photos that would be left out keeps the relist's photos as they
				// are (3.27.8), as for the listing the push began with.
				$item_xml = $this->build_item_xml( $product, $relist_live ? $kept_settings : $settings, $relist_live );

				$too_long = $this->description_too_long();
				if ( is_wp_error( $too_long ) ) {
					return $too_long;
				}

				if ( $relist_live ) {
					$full_xml = '<Item>' . "\n" . '<ItemID>' . esc_attr( $ebay_item_id ) . '</ItemID>' . "\n" . $item_xml . "\n" . '</Item>' . $this->options_deleted;
					$revise   = function ( $xml ) use ( $api, $fixed_price, $kept_settings, $ebay_item_id, $product ) {
						return self::on_listing_site( $kept_settings, function () use ( $api, $fixed_price, $xml ) {
							return $fixed_price ? $api->revise_fixed_price_item( $xml ) : $api->revise_item( $xml );
						}, 'revise', sprintf( 'eBay listing %1$s of WC #%2$d', $ebay_item_id, $product->get_id() ), $product->get_id() );
					};
					$resends  = $this->storefront_resends();
					$response = $this->storefront_retried( $product, $revise( $full_xml ), $full_xml, $revise, $resends );

					// Said once eBay has answered, as for the first revise.
					if ( $held && ! self::is_ended_listing_error( $response ) ) {
						TCGiant_Sync_Logger::warning( self::photos_unchanged_warning( $product->get_id(), $held ) );
					}

					// Its listing options, as eBay took or refused them (3.38.0
					// fix round 1).
					$this->options_answered( $product->get_id(), (string) ( is_wp_error( $response ) ? $ebay_item_id : ( $response['ItemID'] ?? $ebay_item_id ) ), $response );

					if ( is_wp_error( $response ) ) {
						return $response;
					}

					$this->say_shop_categories( $product->get_id(), (string) ( $response['ItemID'] ?? $ebay_item_id ), $response );
					$this->say_category_kept( $product->get_id(), $kept_settings, (string) $ebay_item_id );

					// With the description it sent, as any revise eBay accepts:
					// process_single_push() records it (3.27.8).
					return array( 'item_id' => $response['ItemID'] ?? $ebay_item_id, 'action' => 'updated', 'desc' => $this->last_render );
				}
			}

			// Before creating a new listing for an ended one, make sure the stock
			// it would be created with is real - see ended_listing_check(). The
			// newest listing's answer is already in hand, so eBay is not asked
			// twice.
			$check = $this->ended_listing_check( $product, (string) $ebay_item_id, $ended_item );
			if ( is_wp_error( $check ) ) {
				return $check;
			}

			// Then the site, from eBay's own answer: it covers a product with no
			// site recorded, or one recorded wrongly. After the check, so the
			// listing's own sales are still brought into the stock from that
			// answer, and recorded, so the next refusal comes first. The answer
			// is always in hand here - eBay was asked above, before any relist
			// of it was followed - so a copy that ended before 3.27.5, with no
			// site recorded and its sales already in the stock, is judged too.
			// Going ahead without an answer would put the copy back up on the
			// shop's own site, at its figures, and mark the product pushed - the
			// shop's own from then on, off Stock Review for good. Judged again
			// on the newest listing when a relist was followed.
			$listed_on = TCGiant_Sync_Sites::site_of( $ended_item );
			if ( TCGiant_Sync_Sites::leaves_out( $listed_on ) ) {
				TCGiant_Sync_Sites::record_site( $product->get_id(), $listed_on );
				return $this->other_site_relist_refusal( $listed_on );
			}
			$ended_on = $listed_on;

			// An imported auction that has ended goes up again as the same
			// auction, through RelistItem's guarded path, unless the shop chose
			// another format for it (decision 16, 3.28.8): never a Buy It Now in
			// the shop's default format at its opening bid. By eBay's answer,
			// which the relist is handed, so eBay is not asked again.
			if ( ! $product->is_type( 'variable' )
				&& 'Chinese' === TCGiant_Sync_API::scalar_value( $ended_item['ListingType'] ?? '' )
				&& '' === (string) $product->get_meta( '_ebay_export_listing_type' )
				&& ! TCGiant_Sync_Ebay_Live::follows_defaults( $product->get_id() ) ) {
				// With the shop's edits that made this push: the title,
				// description and photos of an item built for a revise, so its
				// photos go by the revise's rules - eBay's own kept while they
				// are still the product's, never a mix, none when one would be
				// left out. Its format, duration, opening bid and quantity
				// stay the auction's, as RelistItem keeps what it is not sent.
				// And the eBay shop category it maps to (3.33.0), as any new
				// listing in place of an ended one is sent: an Update of this
				// listing, live, would leave it where it is on eBay.
				$relist_settings = self::keep_listing_category( $this->get_export_settings( $product->get_id() ) );
				$relist_settings['_source']['shop_category'] = 'override';
				// Built as a relist's (3.38.0 fix round 1): RelistItem sends
				// no item specifics, so its description's table carries no
				// Brand or MPN, and the relist says its own listing options.
				$this->building_relist = true;
				try {
					$this->build_item_xml( $product, $relist_settings, true );
				} finally {
					$this->building_relist = false;
				}
				$too_long = $this->description_too_long();
				if ( is_wp_error( $too_long ) ) {
					return $too_long;
				}
				$relist_held = $this->pictures_held;

				$relisted = $this->relist_ended_listing( $product->get_id(), 'Push', $ended_item, $this->own_content_xml );
				if ( is_wp_error( $relisted ) ) {
					return $relisted;
				}
				if ( $relist_held ) {
					TCGiant_Sync_Logger::warning( self::photos_unchanged_warning( $product->get_id(), $relist_held ) );
				}

				$relisted_as = array(
					'item_id'          => $relisted['item_id'],
					'action'           => 'relisted',
					'previous_item_id' => $relisted['previous_item_id'],
					'end_time'         => $relisted['end_time'] ?? '',
					// The description it carried, recorded as a push's is.
					'desc'             => $this->last_render,
				);
				// A relist stays on the listing's site: eBay Motors' too (3.28.9).
				if ( TCGiant_Sync_Motors::SITE === $ended_on ) {
					$relisted_as['site'] = TCGiant_Sync_Motors::SITE;
				}

				return $relisted_as;
			}

			// What a new listing in place of an imported one carries is eBay's,
			// as the answer above recorded it (3.28.8): read again, and settled
			// as a new listing's (3.28.9) - with the ended listing's site as
			// eBay's answer gives it, so its category's tree is the listing's
			// own, never guessed from the category's path. Recorded only by
			// the save below, as before.
			$settings = $this->settle_motors( self::on_site_of( $this->get_export_settings( $product->get_id() ), $product->get_id(), $ended_on ), true );

			// The new listing in its place is held to what any new listing is
			// (3.28.5), before it is built: the revise was not.
			$validation = $this->validate_export_settings( $settings );
			if ( is_wp_error( $validation ) ) {
				TCGiant_Sync_Sites::record_site( $product->get_id(), $ended_on );
				// And that it has ended, as eBay has just said: the next push
				// is refused before it is revised, and the eBay tab says why.
				update_post_meta( $product->get_id(), '_ebay_listing_status', 'Ended' );
				$ended_at = TCGiant_Sync_API::scalar_value( $ended_item['ListingDetails']['EndTime'] ?? '' );
				if ( '' !== $ended_at ) {
					update_post_meta( $product->get_id(), '_ebay_end_time', $ended_at );
				}
				return $validation;
			}

			// Built again for the new listing, always (3.28.8): an item built for
			// a revise leaves out what a revise does not change - an imported
			// listing's category, condition, policies and location, a live
			// auction's price - and a new listing is sent all of it. The stock
			// may also have come down to what is really left since the first
			// build. An item built for the revise without its photos gets them:
			// a new listing goes without only the ones that cannot be put on
			// eBay, and those it has no room for, said once - here, as the
			// revise's build did not. And one built for the revise in a retired
			// category goes to the category it was meant to be (3.28.1).
			if ( $check ) {
				$product = wc_get_product( $product->get_id() );
			}
			$item_xml = $this->build_item_xml( $product, $settings );
			if ( $held && ! $this->main_photo_refused ) {
				TCGiant_Sync_Logger::warning( self::left_out_warning( $product->get_id(), $held, $this->build_for ) );
				$this->say_pictures_not_sent( $product->get_id() );
			}

			$too_long = $this->description_too_long();
			if ( is_wp_error( $too_long ) ) {
				return $too_long;
			}

			TCGiant_Sync_Logger::log( sprintf(
				'eBay listing %s has ended and cannot be revised — creating a new listing for WC #%d instead.',
				$ebay_item_id,
				$product->get_id()
			) );

			// That it has ended, as eBay has just said, recorded before eBay is
			// asked for the new listing (3.28.7). Should the host kill this
			// push once eBay has made it, the import that finds the new listing
			// knows from the product that it was made in place of this one, and
			// moves the product on to it as this push would have
			// (TCGiant_Sync_Mapper::link_unfinished_push()). If eBay lists
			// nothing, it is true all the same, as the refusal above records it.
			update_post_meta( $product->get_id(), '_ebay_listing_status', 'Ended' );
			$ended_at = TCGiant_Sync_API::scalar_value( $ended_item['ListingDetails']['EndTime'] ?? '' );
			if ( '' !== $ended_at ) {
				update_post_meta( $product->get_id(), '_ebay_end_time', $ended_at );
			}

			$previous_item_id = $ebay_item_id;
			$ebay_item_id     = '';

			// Decide the call family again, now that there is no listing to read a
			// format from. It was chosen above from the listing that has just
			// ended - whose format is precisely what the seller is changing - so a
			// fixed-price GTC listing relisted as a ten-day auction was sent
			// through AddFixedPriceItem, and eBay refused it. Ending the listing by
			// hand first changed nothing: the product keeps its Item ID until a new
			// listing replaces it, and the Item ID is what the format was read from.
			$fixed_price = $this->uses_fixed_price_calls( $product, $settings, '' );
		}

		{
			// New listing — add it. UUID prevents duplicate creation on timeout/retry.
			$uuid = TCGiant_Sync_API::generate_ebay_uuid();

			// Which product on which site the new listing is (3.28.7), kept by
			// eBay on the listing as its ApplicationData. A push the host kills
			// after eBay has made the listing, before the item number is saved
			// here, left a listing nothing pointed to, and the next sync
			// imported it as a copy of the product. The import reads this
			// first and links the listing to the product instead
			// (TCGiant_Sync_Mapper::link_unfinished_push()). Only here, on the
			// call that makes a listing: never on a revise, which leaves the
			// listing's value as it is, and never in build_item_xml(), which
			// Verify and the revises use. '' when the site has no address to
			// make it from: the listing then goes without, as before.
			$mark     = TCGiant_Sync_API::push_mark( $product->get_id() );
			$full_xml = '<Item>' . "\n" . '<UUID>' . $uuid . '</UUID>' . "\n"
				. ( '' !== $mark ? '<ApplicationData>' . $mark . '</ApplicationData>' . "\n" : '' )
				. $item_xml . "\n" . '</Item>';
			$resends  = $this->storefront_resends();
			$response = self::on_listing_site( $settings, function () use ( $api, $fixed_price, $full_xml ) {
				return $fixed_price ? $api->add_fixed_price_item( $full_xml ) : $api->add_item( $full_xml );
			} );

			// eBay refused it only for a missing UPC, EAN or ISBN (3.30.3 fix
			// round 1): learnt for the category, and the item sent once more
			// with eBay's "Does not apply" for what it named - with a UUID of
			// its own, the first having made nothing. The setting off: the
			// push's own words instead (identifier_resend()).
			$resend = $this->identifier_resend( $product, $settings, $response );
			if ( is_wp_error( $resend ) ) {
				$response = $resend;
			} elseif ( null !== $resend ) {
				$full_xml = '<Item>' . "\n" . '<UUID>' . TCGiant_Sync_API::generate_ebay_uuid() . '</UUID>' . "\n"
					. ( '' !== $mark ? '<ApplicationData>' . $mark . '</ApplicationData>' . "\n" : '' )
					. $resend . "\n" . '</Item>';
				$response = self::on_listing_site( $settings, function () use ( $api, $fixed_price, $full_xml ) {
					return $fixed_price ? $api->add_fixed_price_item( $full_xml ) : $api->add_item( $full_xml );
				} );
			}

			// eBay refused it for its shop category alone (fix round 1): with a
			// UUID of its own, the first having made nothing.
			$response = $this->storefront_retried( $product, $response, $full_xml, function ( $xml ) use ( $api, $fixed_price, $settings ) {
				$fresh = (string) preg_replace( '#<UUID>[^<]*</UUID>#', '<UUID>' . TCGiant_Sync_API::generate_ebay_uuid() . '</UUID>', $xml, 1 );
				return self::on_listing_site( $settings, function () use ( $api, $fixed_price, $fresh ) {
					return $fixed_price ? $api->add_fixed_price_item( $fresh ) : $api->add_item( $fresh );
				} );
			}, $resends );

			// eBay listed nothing, so the product stays on its ended listing,
			// and keeps that listing's site from the answer read above, as
			// Relist keeps it. Not kept, every push after eBay refused one - a
			// category it no longer takes, say - asked eBay the same question
			// again. Only here: once a listing is made, the push records the new
			// listing's site on the product itself, and a write of its own first
			// would leave a second row beside that one.
			if ( is_wp_error( $response ) || empty( $response['ItemID'] ) ) {
				TCGiant_Sync_Sites::record_site( $product->get_id(), $ended_on );
			}

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			if ( empty( $response['ItemID'] ) ) {
				return new WP_Error( 'no_item_id', __( 'eBay did not return an Item ID after AddItem. Listing may have been created — check your eBay account.', 'tcgiant-sync' ) );
			}

			$this->say_shop_categories( $product->get_id(), (string) $response['ItemID'], $response );
			// Its listing options, as eBay took them (3.38.0 fix round 1).
			$this->options_answered( $product->get_id(), (string) $response['ItemID'], $response );

			$made = array(
				'item_id'          => $response['ItemID'],
				'action'           => $previous_item_id ? 'relisted' : 'created',
				'previous_item_id' => $previous_item_id,
				// What was actually created, so the next revise reaches for the
				// matching eBay call. Without it a product relisted as an auction
				// still read as fixed-price until an import sync corrected it.
				'listing_type'     => $fixed_price ? 'FixedPriceItem' : 'Chinese',
				// The description it was made with, recorded once saved.
				'desc'             => $this->last_render,
			);
			// The site it was made on, when that is eBay Motors (3.28.9):
			// record_listing_made() records it, and its revises go there.
			if ( TCGiant_Sync_Motors::SITE === (string) ( $settings['_request_site'] ?? '' ) ) {
				$made['site'] = TCGiant_Sync_Motors::SITE;
			}

			return $made;
		}
	}

	/**
	 * Add plain words to an eBay error that does not carry any.
	 *
	 * eBay names the XML tag it did not like and stops there. For a category
	 * that is not a bottom-level one that reads as "Input data for tag
	 * &lt;Item.PrimaryCategory.CategoryID&gt; is invalid or missing", which tells a
	 * shop owner nothing at all - and it was the first thing one of them hit.
	 *
	 * The original text is kept: it is what they would quote to us, and what
	 * we would search the logs for.
	 *
	 * @param string $message eBay error message.
	 * @return string
	 */
	public static function explain_ebay_error( $message ) {
		$message = (string) $message;

		if ( false !== stripos( $message, 'PrimaryCategory.CategoryID' ) ) {
			return $message . ' ' . __( 'eBay accepts only a bottom-level category - one with nothing inside it. Open Browse eBay Categories and keep going down until there is nothing left to choose.', 'tcgiant-sync' );
		}

		return $message;
	}

	/**
	 * Does this eBay error mean the listing has ended?
	 *
	 * Ended listings cannot be revised, and their format cannot be changed, so
	 * the only way forward is a new listing. Detected from eBay's own response
	 * rather than local status, which means a listing that is genuinely still
	 * live can never be duplicated by mistake.
	 *
	 * Matched on message text because eBay returns several distinct error codes
	 * for this condition depending on the listing format.
	 *
	 * @param WP_Error $error Error returned by ReviseItem.
	 * @return bool
	 */
	public static function is_ended_listing_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}

		// Not sent at all, from a staging copy, so eBay said nothing about the
		// listing. Its wording avoids these patterns too, but a translation
		// should not be able to turn a refusal into an ended listing.
		if ( 'staging_blocked' === $error->get_error_code() ) {
			return false;
		}

		$message = strtolower( $error->get_error_message() );

		$patterns = array(
			'not allowed to revise ended listing',
			'revise ended listing',
			'listing has ended',
			'ended listing',
			'auction has already been closed',
			'already been closed',
		);

		foreach ( $patterns as $pattern ) {
			if ( false !== strpos( $message, $pattern ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build the inner <Item> XML content (without the outer <Item> tags).
	 *
	 * Always a new listing's item, photos included: Verify and Check with eBay
	 * send it to VerifyAddItem or VerifyAddFixedPriceItem, which check an add.
	 *
	 * @param WC_Product $product  The WooCommerce product.
	 * @param array      $settings Merged export settings.
	 * @return string XML string.
	 */
	public function build_item_xml_public( WC_Product $product, array $settings ) {
		// A build of its own: its photos are decided afresh.
		$this->pictures_for = array();
		$this->grade_said   = array();
		$this->card_said    = array();
		$this->build_for    = 'Verify';
		// And the uploads refused while deciding them (3.32.1 fix round 1),
		// and whether an upload's address without a number was said (3.49.2).
		$this->upload_refusals = array();
		$this->unnumbered_said = false;

		return $this->build_item_xml( $product, $settings );
	}

	/**
	 * Build the inner <Item> XML content (without the outer <Item> tags).
	 *
	 * @param WC_Product $product  The WooCommerce product.
	 * @param array      $settings Merged export settings.
	 * @return string XML string.
	 */
	/**
	 * Whether an ended listing's product may go back on eBay with the stock it
	 * holds.
	 *
	 * Before a relist, or a push that has found its listing ended and is about
	 * to create a new one:
	 *
	 * - A product the settle before 3.27.0 put back in stock after a website
	 *   sale is refused, with its order named. Relisting it would sell twice
	 *   the coin a website buyer already has.
	 * - If this listing's own sales are not in the stock yet, they are brought
	 *   in first - lowering only - and the product is refused if nothing is
	 *   left. That is a sale the sync has not reached yet.
	 * - If they are already in the stock, whatever it holds now was entered
	 *   since, and it is the shop's to list. The listing's old figures are not
	 *   applied again: they once wiped a restock and blocked relisting for good.
	 *
	 * Never removes the product. A relist or a push is a request to list it.
	 *
	 * @param WC_Product $product      Product.
	 * @param string     $ebay_item_id The ended listing.
	 * @param array|null $item         eBay's GetItem answer for it, if in hand.
	 * @param array|null $answer       Set to that answer, or the one asked for
	 *                                 here, when there was one - so a push can
	 *                                 judge the listing's site from it.
	 * @return bool|WP_Error True if the stock was brought down and should be
	 *                       read again, false if untouched, or why not.
	 */
	private function ended_listing_check( WC_Product $product, $ebay_item_id, $item = null, &$answer = null ) {
		$product_id = $product->get_id();

		// Why eBay says it ended, from the answer in hand, before anything
		// returns (3.28.5): a listing ended in Seller Hub is known so when
		// its settle had no reason to read - eBay's list of changes need not
		// carry one - and a listing settled already, or that sold nothing,
		// has no settle here.
		if ( is_array( $item ) ) {
			TCGiant_Sync_Inventory::note_ebay_end( $product_id, $item );
		}

		$order_id = TCGiant_Sync_Inventory::restocked_after_website_sale( $product_id );
		if ( $order_id ) {
			return new WP_Error( 'relist_refused', sprintf(
				/* translators: %d: order number */
				__( 'it looks as though it sold on your website (order #%d) and an older version of this plugin put it back in stock. On the Stock Review page, set it to 0 if it has gone, or keep its stock if it is real - then it can be listed again', 'tcgiant-sync' ),
				$order_id
			) );
		}

		if ( '' === (string) $ebay_item_id ) {
			return false;
		}

		// A variable product's sales are per variation, and so is its settle:
		// the listing's figures can be in the parent while a variation still
		// holds a unit eBay sold. Relisted unchecked, eBay put a variation that
		// had sold out back up at its original quantity.
		$is_variable = $product->is_type( 'variable' );
		$whole_done  = TCGiant_Sync_Inventory::listing_already_settled( $product_id, $ebay_item_id );
		$vars_done   = ! $is_variable || TCGiant_Sync_Inventory::variations_already_settled( $product_id, $ebay_item_id );

		if ( $whole_done && $vars_done ) {
			return false;
		}

		if ( null === $item ) {
			$detail = TCGiant_Sync_API::instance()->get_item( $ebay_item_id );
			if ( is_wp_error( $detail ) || empty( $detail['Item'] ) ) {
				return new WP_Error( 'relist_unchecked', sprintf(
					/* translators: 1: eBay item ID, 2: error */
					__( 'could not ask eBay whether listing %1$s sold (%2$s), so it was not listed again', 'tcgiant-sync' ),
					$ebay_item_id,
					is_wp_error( $detail ) ? $detail->get_error_message() : __( 'no answer', 'tcgiant-sync' )
				) );
			}
			$item = $detail['Item'];
			TCGiant_Sync_Inventory::note_ebay_end( $product_id, $item );
		}

		$answer = $item;

		$listed = $item['Quantity'] ?? null;
		$sold   = $item['SellingStatus']['QuantitySold'] ?? null;

		// eBay sold nothing on this listing, so there is no sale to bring in,
		// and the stock is the shop's - a website sale, or a restock since.
		if ( null !== $sold && ! is_array( $sold ) && 0 === (int) $sold ) {
			return false;
		}

		$before = $product->managing_stock() ? (int) $product->get_stock_quantity() : null;

		if ( $is_variable && ! $vars_done ) {
			$vars = TCGiant_Sync_Inventory::settle_variations( $product_id, $item + array( 'ItemID' => (string) $ebay_item_id ), 'Relist check', true );
			if ( null === $vars ) {
				return new WP_Error( 'relist_unchecked', sprintf(
					/* translators: %s: eBay item ID */
					__( 'eBay did not report the variations of listing %s, so their sales could not be checked and it was not listed again', 'tcgiant-sync' ),
					$ebay_item_id
				) );
			}
			// A variation the sale could not be written to still shows what
			// eBay sold, and would go up again at that. Refused before the
			// parent is settled, so the next attempt checks both again.
			if ( ! empty( $vars['failed'] ) ) {
				return new WP_Error( 'relist_unchecked', sprintf(
					/* translators: %s: eBay item ID */
					__( 'the sales on eBay listing %s could not be brought into the stock of every variation, so it was not listed again. The activity log says which', 'tcgiant-sync' ),
					$ebay_item_id
				) );
			}
		}

		$settled = $whole_done ? $before : TCGiant_Sync_Inventory::apply_ended_listing_stock( $product_id, $listed, $sold, $item );

		// Never list on a figure that could not be checked: eBay gave no
		// numbers, or the stock write did not take.
		if ( ! $whole_done && null === $settled ) {
			return new WP_Error( 'relist_unchecked', sprintf(
				/* translators: %s: eBay item ID */
				__( 'the sales on eBay listing %s could not be brought into the stock, so it was not listed again. The activity log says why', 'tcgiant-sync' ),
				$ebay_item_id
			) );
		}

		// A variable product's own figure is only what it sells when its
		// variations share it; otherwise their lowering is the one reported.
		if ( null !== $before && $settled < $before && ( ! $is_variable || self::shares_parent_stock( $product ) ) ) {
			TCGiant_Sync_Logger::warning( sprintf(
				'WC #%d stock lowered from %d to %d before listing it again: eBay sold %d of %d on listing %s, and the sync had not brought that in yet. If you restocked since, set the stock again and relist.',
				$product_id,
				$before,
				$settled,
				(int) $sold,
				(int) $listed,
				$ebay_item_id
			) );
		}

		$now = wc_get_product( $product_id );

		// A variable product sells while any variation has stock, whatever its
		// own figure says.
		if ( $is_variable ) {
			if ( ! $now || ! self::any_variation_in_stock( $now ) ) {
				return new WP_Error( 'relist_refused', sprintf(
					/* translators: 1: quantity listed, 2: quantity sold */
					__( 'no variation has stock left once eBay\'s sales were brought in (%1$d listed, %2$d sold on eBay)', 'tcgiant-sync' ),
					(int) $listed,
					(int) $sold
				) );
			}
			return true;
		}

		if ( ! $now || ! $now->is_in_stock() || ( $now->managing_stock() && (int) $now->get_stock_quantity() < 1 ) ) {
			return new WP_Error( 'relist_refused', sprintf(
				/* translators: 1: quantity listed, 2: quantity sold */
				__( 'it sold out on eBay (%1$d listed, %2$d sold), so its stock was set from that instead', 'tcgiant-sync' ),
				(int) $listed,
				(int) $sold
			) );
		}

		return true;
	}

	/**
	 * Whether a product has stock for eBay once "Keep back from eBay" and
	 * "Show at most on eBay" are taken off (3.45.0): a variable product's
	 * variations, else its own; one whose stock is not tracked has.
	 *
	 * @param WC_Product $product The product.
	 * @return bool
	 */
	private static function stock_for_ebay( WC_Product $product ) {
		if ( $product->is_type( 'variable' ) ) {
			return self::any_variation_in_stock( $product, true );
		}
		return ! ( $product->managing_stock() && (int) TCGiant_Sync_Stock_Buffer::figure( $product, (int) $product->get_stock_quantity() ) < 1 );
	}

	/**
	 * Whether any published variation of a variable product has stock to sell.
	 *
	 * @param WC_Product $product  Variable product.
	 * @param bool       $for_ebay Stock as eBay is sent it: what "Keep back
	 *                             from eBay" and "Show at most on eBay"
	 *                             leave of it (3.45.0).
	 * @return bool
	 */
	private static function any_variation_in_stock( WC_Product $product, $for_ebay = false ) {
		foreach ( (array) $product->get_children() as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( ! $child || 'publish' !== $child->get_status() || ! $child->is_in_stock() ) {
				continue;
			}
			if ( ! $child->managing_stock() || (int) ( $for_ebay ? TCGiant_Sync_Stock_Buffer::figure( $child, (int) $child->get_stock_quantity() ) : $child->get_stock_quantity() ) > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether any variation takes its stock from the parent's, shared.
	 *
	 * @param WC_Product $product Variable product.
	 * @return bool
	 */
	private static function shares_parent_stock( WC_Product $product ) {
		foreach ( (array) $product->get_children() as $child_id ) {
			if ( TCGiant_Sync_Inventory::stock_held_by_parent( wc_get_product( $child_id ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What decides whether a variable product can be relisted: its own stock
	 * and each variation's. A refusal for lack of sendable stock holds until
	 * this changes.
	 *
	 * @param WC_Product $product Variable product.
	 * @return string
	 */
	public static function relist_stock_state( WC_Product $product ) {
		$state = array( $product->get_stock_quantity(), $product->get_stock_status() );
		foreach ( (array) $product->get_children() as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( $child ) {
				$state[] = array( (int) $child_id, $child->get_status(), $child->get_stock_status(), $child->get_stock_quantity() );
			}
		}

		return md5( (string) wp_json_encode( $state ) );
	}

	/**
	 * The price a fixed-price relist sends eBay for a product or a variation
	 * (3.31.1): TCGiant_Sync_Ebay_Price::for_product()'s, as a push would
	 * send it, when it changed here since eBay last had the price - its
	 * price, its own eBay price, or the shop's rule or tax. Until 3.31.1 a
	 * relist sent no price, and the listing went back up at eBay's old one
	 * until its next Update.
	 *
	 * "Changed here" (fix round 1): for_product() is neither the price eBay
	 * last had (_ebay_price_seen, noted by every push and import since
	 * 3.29.0) nor what a push would have sent when that was noted
	 * (_ebay_price_basis). With Overwrite Price off an import notes eBay's
	 * price and leaves the shop's own, so a shop that keeps another price on
	 * eBay - set in Seller Hub - has seen and for_product() apart for good;
	 * the basis is the shop's price then, and the relist keeps eBay's. A note
	 * from before fix round 1 has no basis: then only with Overwrite Price on,
	 * where an import writes eBay's price into the shop's, does a difference
	 * from eBay's price mean a change here.
	 *
	 * '' keeps eBay's price, as before: the same price; not changed here;
	 * nothing noted of eBay's, so nothing known to have changed; a price
	 * changed on eBay since, that no import has read yet, which stays
	 * eBay's; or no price to send. A price the rule, tax or an own eBay
	 * price makes below TCGiant_Sync_Ebay_Price::MIN_PRICE refuses the
	 * relist before eBay, as it refuses a push (floor_refusal()); a plain
	 * price below it, which a push sends for eBay to judge, keeps eBay's
	 * (fix round 1, L1): a relist that went before must not start failing.
	 *
	 * @param WC_Product $product A simple product or a variation.
	 * @return string|WP_Error
	 */
	private static function relist_price( WC_Product $product ) {
		$seen = TCGiant_Sync_Ebay_Price::seen( $product );
		if ( '' === $seen ) {
			return '';
		}

		$price = TCGiant_Sync_Ebay_Price::for_product( $product );
		if ( ! is_numeric( $price ) || (float) $price <= 0 || TCGiant_Sync_Ebay_Price::cents( $price ) === TCGiant_Sync_Ebay_Price::cents( $seen ) ) {
			return '';
		}

		$basis = TCGiant_Sync_Ebay_Price::basis( $product );
		if ( '' !== $basis ? TCGiant_Sync_Ebay_Price::cents( $price ) === TCGiant_Sync_Ebay_Price::cents( $basis ) : ! TCGiant_Sync_Ebay_Price::overwrites_price() ) {
			return '';
		}

		if ( (float) $price < TCGiant_Sync_Ebay_Price::MIN_PRICE ) {
			$refused = TCGiant_Sync_Ebay_Price::floor_refusal( $product, $price );
			return $refused ? $refused : '';
		}

		return (string) $price;
	}

	/**
	 * What a relist's log line says of the prices it sent (3.31.1): nothing
	 * when eBay kept its own.
	 *
	 * @param array  $prices      Product or variation ID => the price sent.
	 * @param string $start_price The listing's own, for one without variations.
	 * @return string
	 */
	private static function relist_prices_said( array $prices, $start_price ) {
		if ( '' !== (string) $start_price ) {
			return sprintf( ', at %s, its eBay price changed here since eBay last had it', $start_price );
		}
		if ( ! $prices ) {
			return '';
		}
		$each = array();
		foreach ( $prices as $id => $price ) {
			$each[] = sprintf( '#%d at %s', (int) $id, $price );
		}
		return sprintf( ', with the eBay prices changed here since eBay last had them: variation %s', implode( ', ', $each ) );
	}

	/**
	 * The Variations block for relisting a variation listing.
	 *
	 * Every variation eBay has, named as eBay knows it - its SKU when it has
	 * one, its specifics always - at eBay's own price, with the shop's
	 * quantity, or, for one the shop has no variation for, what eBay had
	 * left. Never left to eBay: a variation that had none left comes back at
	 * the quantity it was first listed with unless told otherwise, and a sold
	 * card in a "pick your card" listing went back on sale. One with nothing
	 * to sell goes up at 0, which eBay drops unless out-of-stock control is on;
	 * the next import then retires its variation here, as for any variation
	 * eBay drops.
	 *
	 * The price, since 3.31.1: the shop's variation's eBay price where it
	 * changed here while the listing was ended (relist_price()) - every
	 * published variation answering for it agreeing on one - and eBay's own
	 * otherwise, as before.
	 *
	 * @param WC_Product $product      Variable product.
	 * @param array      $item         GetItem's Item for the ended listing.
	 * @param string     $ebay_item_id The ended listing.
	 * @param array      $prices       Given each variation's price that is
	 *                                 not eBay's: variation ID => price.
	 * @return string|WP_Error
	 */
	private function relist_variations_xml( WC_Product $product, array $item, $ebay_item_id, array &$prices = array() ) {
		$ebay = TCGiant_Sync_Variations::from_item( $item );
		if ( ! $ebay ) {
			return new WP_Error( 'relist_unchecked', sprintf(
				/* translators: %s: eBay item ID */
				__( 'eBay did not report the variations of listing %s, so it was not relisted', 'tcgiant-sync' ),
				$ebay_item_id
			) );
		}

		$match = TCGiant_Sync_Variations::match( $product, $ebay );
		$xml   = '';
		$total = 0;
		$none  = array();

		foreach ( $ebay as $i => $ev ) {
			if ( '' === $ev['start_price'] || null === $ev['available'] ) {
				return new WP_Error( 'relist_unchecked', sprintf(
					/* translators: %s: eBay item ID */
					__( 'eBay did not report the price and quantity of every variation of listing %s, so it was not relisted', 'tcgiant-sync' ),
					$ebay_item_id
				) );
			}

			$price = $ev['start_price'];
			if ( isset( $match['pairs'][ $i ] ) ) {
				// The price changed here, when every published variation
				// answering for it says the same (3.31.1); eBay's otherwise.
				$changed = array();
				foreach ( $match['pairs'][ $i ] as $child_id ) {
					$child = wc_get_product( $child_id );
					if ( $child && 'publish' === $child->get_status() ) {
						$one = self::relist_price( $child );
						if ( is_wp_error( $one ) ) {
							return $one;
						}
						$changed[ (int) $child_id ] = $one;
					}
				}
				if ( $changed && 1 === count( array_unique( $changed ) ) && '' !== reset( $changed ) ) {
					$price  = (string) reset( $changed );
					$prices = $prices + $changed;
				}

				// Published duplicates of one combination all answer for it;
				// the best-stocked one decides, never their sum.
				$qty = 0;
				foreach ( $match['pairs'][ $i ] as $child_id ) {
					$child = wc_get_product( $child_id );
					if ( ! $child || 'publish' !== $child->get_status() || ! $child->is_in_stock() ) {
						continue;
					}
					if ( TCGiant_Sync_Inventory::stock_held_by_parent( $child ) ) {
						// One stock shared by every variation: no more than it
						// holds, nor than eBay had left of this one - no more
						// than a buffer leaves of it either (3.45.0).
						$one = max( 0, (int) ( $child->managing_stock() ? TCGiant_Sync_Stock_Buffer::figure( $child, (int) $child->get_stock_quantity() ) : $child->get_stock_quantity() ) );
						$qty = max( $qty, min( $one, (int) $ev['available'] ) );
						$this->quantities_sent[] = array( 'holder' => (int) $child->get_stock_managed_by_id(), 'record' => (int) $child_id, 'sku' => (string) $ev['sku'], 'sent' => min( $one, (int) $ev['available'] ), 'stock' => (int) $child->get_stock_quantity() );
					} elseif ( $child->managing_stock() ) {
						$one = max( 0, (int) TCGiant_Sync_Stock_Buffer::figure( $child, (int) $child->get_stock_quantity() ) );
						$qty = max( $qty, $one );
						$this->quantities_sent[] = array( 'holder' => (int) $child_id, 'record' => (int) $child_id, 'sku' => (string) $ev['sku'], 'sent' => $one, 'stock' => (int) $child->get_stock_quantity() );
					} else {
						$qty = max( $qty, (int) $ev['available'] );
					}
				}
			} else {
				$qty = (int) $ev['available'];
			}

			$total += $qty;
			if ( 0 === $qty ) {
				$none[] = '' !== $ev['sku'] ? $ev['sku'] : implode( '/', $ev['specifics'] );
			}

			$xml .= '<Variation>'
				. ( '' !== $ev['sku'] ? '<SKU>' . esc_xml( $ev['sku'] ) . '</SKU>' : '' )
				. '<StartPrice>' . esc_xml( $price ) . '</StartPrice>'
				. '<Quantity>' . $qty . '</Quantity>'
				. TCGiant_Sync_Variations::specifics_xml( $ev['specifics'] )
				. '</Variation>';
		}

		// The checks before this found stock, so it is where a relist cannot
		// send it: on a variation eBay's listing does not have, or shared or
		// untracked stock capped at what eBay had left. Said once, and not
		// asked of eBay again until the stock or the listing changes.
		if ( $total < 1 ) {
			$memo = $ebay_item_id . '>' . self::relist_stock_state( $product );
			if ( (string) get_post_meta( $product->get_id(), '_ebay_relist_unsendable', true ) !== $memo ) {
				update_post_meta( $product->get_id(), '_ebay_relist_unsendable', $memo );
				TCGiant_Sync_Logger::warning( sprintf(
					'WC #%d was not relisted: its stock is on variations eBay listing %s does not have, or on shared or untracked stock eBay sold out of, which a relist cannot raise. Push the product to list it again.',
					$product->get_id(),
					$ebay_item_id
				) );
			}
			return new WP_Error( 'relist_refused', __( 'its stock is on variations its eBay listing does not have, or on shared or untracked stock eBay sold out of, which a relist cannot raise. Push the product to list it again', 'tcgiant-sync' ) );
		}

		if ( $none ) {
			TCGiant_Sync_Logger::log( sprintf(
				'Relisting eBay listing %s for WC #%d: these variations have none to sell and go up at 0 (eBay drops them unless out-of-stock control is on): %s.',
				$ebay_item_id,
				$product->get_id(),
				implode( ', ', $none )
			) );
		}

		return '<Variations>' . $xml . '</Variations>';
	}

	/**
	 * Relist a product's ended eBay listing - if it is right to.
	 *
	 * The one path for bulk Relist and auto-relist. Bulk Relist had no checks
	 * at all: select-all on the Ended tab relisted every coin that had sold,
	 * at its original quantity, and trashed products too. Auto-relist checked
	 * WooCommerce's stock but not eBay's, and sent no quantity, so eBay relisted
	 * at whatever it had left.
	 *
	 * Refuses unless the product is published, has stock to sell, and has no
	 * push under way or unfinished; makes sure that stock is real
	 * (ended_listing_check()); relists through the call eBay says the
	 * listing's format needs, at the shop's quantity; and records the new
	 * listing's times, so the hourly check does not mark a fresh relist ended
	 * because the old end date passed.
	 *
	 * A push of an imported auction that finds it ended relists it here
	 * (3.28.8), with the GetItem answer it already holds for the listing: eBay
	 * is not asked again, and the push under way is that push itself. It goes
	 * up with the shop's edits that made the push - its title, description
	 * and photos - and is not refused for being unpublished or having no
	 * stock: the push holds a product to its own rules, as for the new
	 * listing it would otherwise make.
	 *
	 * Any other relist - Bulk Relist, Auto-Relist - sends the product's
	 * photos when they changed here since the listing had them (3.32.1,
	 * relist_photos()), recorded as a push records them - before the call,
	 * so a lost answer leaves the record (fix round 1) - or is refused when
	 * one of them could not go, or the product shows copies of its own
	 * photos; and nothing of them otherwise, as before.
	 *
	 * Every relist carries the product's listing options (3.38.0), and one
	 * eBay refuses while it carries them goes once more without them, as
	 * 3.37.0 sent it, its relists then leaving them out until one changes
	 * (fix round 2, refused_with_options(),
	 * TCGiant_Sync_Listing_Options::RELIST_MEMO).
	 *
	 * @param int        $product_id Product.
	 * @param string     $source     For the log, e.g. "Bulk relist".
	 * @param array|null $in_hand    eBay's GetItem answer for the listing the
	 *                               product follows, from the push.
	 * @param string     $changes    The push's Title, Description and
	 *                               PictureDetails, for an auction's
	 *                               RelistItem; only with the push's answer.
	 * @return array|WP_Error item_id, previous_item_id and end_time, or why
	 *                        not - 'relist_refused' when it was right not to.
	 */
	public function relist_ended_listing( $product_id, $source, $in_hand = null, $changes = '' ) {
		$product_id = (int) $product_id;
		$product    = wc_get_product( $product_id );

		$this->relist_decided_photos = false;

		if ( ! $product ) {
			return new WP_Error( 'relist_refused', __( 'the product is not published', 'tcgiant-sync' ) );
		}

		$ebay_item_id = (string) $product->get_meta( '_ebay_item_id' );
		$from_push    = is_array( $in_hand ) && '' !== $ebay_item_id && $ebay_item_id === TCGiant_Sync_API::scalar_value( $in_hand['ItemID'] ?? '' );

		if ( ! $from_push && 'publish' !== get_post_status( $product_id ) ) {
			return new WP_Error( 'relist_refused', __( 'the product is not published', 'tcgiant-sync' ) );
		}

		if ( '' === $ebay_item_id ) {
			return new WP_Error( 'relist_refused', __( 'it has no eBay listing', 'tcgiant-sync' ) );
		}

		// Not while a push of it is under way, or did not finish. A push that
		// finds this listing ended makes a new one in its place, and one that
		// died after eBay made it leaves the product linked here, still Ended.
		// Auto-relist and bulk Relist then relisted this one too: the product
		// was live on eBay twice, and its notice - Unlink this listing, Link
		// the new one - pointed away from the listing it was now linked to.
		if ( ! $from_push && '' !== self::push_progress( $product_id ) ) {
			return new WP_Error( 'relist_refused', __( 'its last push is still under way or did not finish, and may already have made a new listing in place of this one - its eBay tab says what to do', 'tcgiant-sync' ) );
		}

		// A variable product's own figure does not rise when the shop restocks
		// one of its variations: its variations decide.
		$has_stock = $product->is_type( 'variable' )
			? self::any_variation_in_stock( $product )
			: $product->is_in_stock() && ! ( $product->managing_stock() && (int) $product->get_stock_quantity() < 1 );

		if ( ! $has_stock && ! $from_push ) {
			return new WP_Error( 'relist_refused', __( 'it has no stock to sell', 'tcgiant-sync' ) );
		}

		// Stock here, but none a buffer leaves for eBay (3.45.0): a relist
		// would send the 1 it floors at.
		// Not an auction, which is one item: by its recorded type here, and
		// by eBay's answer below.
		if ( $has_stock && 'Chinese' !== (string) $product->get_meta( '_ebay_listing_type' ) && ! self::stock_for_ebay( $product ) ) {
			return new WP_Error( 'relist_refused', __( 'what "Keep back from eBay" and "Show at most on eBay" leave of its stock for eBay is 0', 'tcgiant-sync' ), array( 'buffer' => 1 ) );
		}

		// Never put a listing back up on another eBay site, when the shop imports
		// only its own (TCGiant_Sync_Sites). Refused from the site recorded on the
		// product, before eBay is asked anything: auto-relist goes through its
		// ended products every day, and a GetItem for each other-site product,
		// every day, would spend calls every shop shares for an answer already
		// known. Then on eBay's answer below, whatever was recorded.
		//
		// Whoever's product it is, as for a push. A copy revised once by Push -
		// a select-all on the Listings screen is enough - carries the same marks
		// as a product the shop pushed itself (is_shops_own()), and sparing
		// those put the copy back up on its own site, beside the one Web
		// Interpret makes. A shop that has changed its Primary eBay Marketplace
		// is told why its old site's listings are not relisted instead.
		$recorded_site = (string) $product->get_meta( '_ebay_site' );
		if ( TCGiant_Sync_Sites::leaves_out( $recorded_site ) ) {
			return $this->other_site_relist_refusal( $recorded_site );
		}

		$api    = TCGiant_Sync_API::instance();
		$detail = $from_push ? array( 'Item' => $in_hand ) : $api->get_item( $ebay_item_id );

		if ( is_wp_error( $detail ) || empty( $detail['Item'] ) ) {
			return new WP_Error( 'relist_unchecked', sprintf(
				/* translators: 1: eBay item ID, 2: error */
				__( 'could not ask eBay whether listing %1$s sold (%2$s), so it was not relisted', 'tcgiant-sync' ),
				$ebay_item_id,
				is_wp_error( $detail ) ? $detail->get_error_message() : __( 'no answer', 'tcgiant-sync' )
			) );
		}

		$item = $detail['Item'];

		// eBay's own values for the listing, from the answer (3.28.8).
		TCGiant_Sync_Ebay_Live::record( $product_id, $item );

		// This listing's own sales first, while the product still follows it.
		// Moving on to a relist first lost them for good - nothing settles a
		// listing no product follows - so a sold coin went on to its relist
		// still in stock. And moving forgets how this listing ended, which is
		// what the check for a website sale an older version put back in stock
		// reads: that check was passed by, and the coin relisted.
		if ( 'Active' !== (string) ( $item['SellingStatus']['ListingStatus'] ?? '' ) ) {
			$check = $this->ended_listing_check( $product, $ebay_item_id, $item );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			if ( $check ) {
				$product = wc_get_product( $product_id );
			}

			// And the site, from that answer, before any relist of it is
			// followed: a copy on another eBay site is not moved on to its
			// relist any more than it is relisted (see below). Recorded, so
			// the next refusal comes before any call.
			$ended_on = TCGiant_Sync_Sites::site_of( $item );
			if ( TCGiant_Sync_Sites::leaves_out( $ended_on ) ) {
				TCGiant_Sync_Sites::record_site( $product_id, $ended_on );
				return $this->other_site_relist_refusal( $ended_on );
			}
		}

		// Never relist a listing eBay says was already relisted. eBay accepts a
		// second relist of the same one and simply makes another listing, so a
		// seller who had relisted on eBay got a second copy up for sale beside
		// theirs - and if theirs had sold, the old listing's figures said
		// nothing had, and the coin sold twice. The product moves on to the
		// newest relist, and everything below is decided from that one.
		$newest = $this->follow_newest_relist( $product, $ebay_item_id, $item, $source );

		if ( is_wp_error( $newest ) ) {
			return $newest;
		}

		if ( $newest ) {
			$ebay_item_id = $newest['item_id'];
			$item         = $newest['item'];
			$product      = wc_get_product( $product_id );

			if ( ! $product ) {
				return new WP_Error( 'relist_unchecked', __( 'the product could not be read again', 'tcgiant-sync' ) );
			}

			TCGiant_Sync_Ebay_Live::record( $product_id, $item );

			if ( 'Active' === TCGiant_Sync_API::scalar_value( $item['SellingStatus']['ListingStatus'] ?? '' ) ) {
				return new WP_Error( 'relist_refused', sprintf(
					/* translators: %s: eBay item ID */
					__( 'it was already relisted on eBay as %s; the product now follows that listing', 'tcgiant-sync' ),
					$ebay_item_id
				) );
			}
		}

		$status = (string) ( $item['SellingStatus']['ListingStatus'] ?? '' );

		if ( 'Active' === $status ) {
			update_post_meta( $product_id, '_ebay_listing_status', 'Active' );
			TCGiant_Sync_DB::upsert( array(
				'product_id'     => $product_id,
				'ebay_item_id'   => $ebay_item_id,
				'listing_status' => 'Active',
				'last_synced'    => current_time( 'mysql' ),
			) );
			return new WP_Error( 'relist_refused', __( 'its eBay listing is still live', 'tcgiant-sync' ) );
		}

		$check = $this->ended_listing_check( $product, $ebay_item_id, $item );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		if ( $check ) {
			$product = wc_get_product( $product_id );
		}

		// Ended by the seller - in Seller Hub, as eBay's answer just said, or
		// with End Listing here: Auto-Relist leaves it (3.28.5). A relist the
		// shop asks for goes.
		if ( 'Auto-Relist' === $source && TCGiant_Sync_Inventory::ended_by_shop( $product_id, $ebay_item_id ) ) {
			return new WP_Error( 'relist_refused', __( 'the seller ended it on eBay', 'tcgiant-sync' ), array( 'ended_by_shop' => (string) $ebay_item_id ) );
		}

		// The site, from eBay's answer, every time: it covers a product with no
		// site recorded, and one recorded wrongly - a product linked by hand to
		// another listing, say. No extra call; the answer is in hand. After the
		// check above, so the listing's own sales are still brought into the
		// stock from the answer already paid for, and recorded, so the next
		// refusal comes before any call and auto-relist no longer picks it.
		$listed_on = TCGiant_Sync_Sites::site_of( $item );
		TCGiant_Sync_Sites::record_site( $product_id, $listed_on );
		if ( TCGiant_Sync_Sites::leaves_out( $listed_on ) ) {
			return $this->other_site_relist_refusal( $listed_on );
		}

		// The call the listing's own format needs, as eBay reports it. Local
		// records of the format can be wrong; eBay's answer is in hand.
		$type  = TCGiant_Sync_API::scalar_value( $item['ListingType'] ?? '' );
		$fixed = '' !== $type ? 'Chinese' !== $type : $this->uses_fixed_price_calls( $product, array(), $ebay_item_id );
		$quantity = null;
		// What it sends of each stock (3.45.0), noted once eBay takes it.
		$this->quantities_sent = array();
		if ( $fixed && ( $product->is_type( 'variable' ) ? self::any_variation_in_stock( $product ) : ( $product->is_in_stock() && ! ( $product->managing_stock() && (int) $product->get_stock_quantity() < 1 ) ) ) && ! self::stock_for_ebay( $product ) ) {
			return new WP_Error( 'relist_refused', __( 'what "Keep back from eBay" and "Show at most on eBay" leave of its stock for eBay is 0', 'tcgiant-sync' ), array( 'buffer' => 1 ) );
		}

		// An auction is always one item; a variation listing carries its own
		// quantities. Otherwise the shop's figure, or its default when it does
		// not track stock.
		if ( $fixed && ! $product->is_type( 'variable' ) ) {
			$settings = $this->get_export_settings( $product_id );
			$stock    = $product->get_stock_quantity();
			$quantity = null !== $stock ? max( 1, (int) ( $product->managing_stock() ? TCGiant_Sync_Stock_Buffer::figure( $product, (int) $stock ) : $stock ) ) : max( 1, (int) ( $settings['default_quantity'] ?? 1 ) );
			if ( null !== $stock && $product->managing_stock() ) {
				$this->quantities_sent[] = array( 'holder' => (int) $product_id, 'record' => (int) $product_id, 'sku' => '', 'sent' => $quantity, 'stock' => (int) $stock );
			}
		}

		// The eBay price where it changed here while the listing was ended
		// (3.31.1): a fixed-price listing's, or each variation's. Never an
		// auction's: RelistItem keeps its opening bid, as before.
		$relist_prices  = array();
		$start_price    = '';
		$variations_xml = '';
		if ( $fixed && $product->is_type( 'variable' ) ) {
			$variations_xml = $this->relist_variations_xml( $product, $item, $ebay_item_id, $relist_prices );
			if ( is_wp_error( $variations_xml ) ) {
				return $variations_xml;
			}
		} elseif ( $fixed ) {
			$start_price = self::relist_price( $product );
			if ( is_wp_error( $start_price ) ) {
				return $start_price;
			}
			if ( '' !== $start_price ) {
				$relist_prices[ $product_id ] = $start_price;
			}
		}

		// A Parts & Accessories listing on eBay Motors is relisted there
		// (3.28.9), with the X-EBAY-API-SITEID eBay last took a relist with,
		// tried once with the other when eBay refuses it for the site
		// (TCGiant_Sync_Motors::listing_call()). Its part of eBay Motors is
		// eBay's answer's own category's: by ID, else eBay's path for it. A
		// whole vehicle, or one whose part is not known, is relisted as before
		// 3.28.9, and said: TCGiant Sync does not otherwise support vehicles.
		$motors_site = TCGiant_Sync_Motors::SITE === $listed_on && TCGiant_Sync_Motors::applies( TCGiant_Sync_OAuth::instance()->get_settings()['marketplace'] ?? '' );
		if ( $motors_site ) {
			$listed_in = TCGiant_Sync_Motors::listing_branch(
				array(
					'category_id'   => TCGiant_Sync_API::scalar_value( $item['PrimaryCategory']['CategoryID'] ?? '' ),
					'category_name' => TCGiant_Sync_API::scalar_value( $item['PrimaryCategory']['CategoryName'] ?? '' ),
				),
				''
			);
			if ( TCGiant_Sync_Motors::BRANCH_PARTS !== $listed_in ) {
				$motors_site = false;
				TCGiant_Sync_Logger::log( sprintf( '%1$s: eBay listing %2$s of WC #%3$d is on eBay Motors and is %4$s, so it is relisted as before 3.28.9, with the shop\'s own site. TCGiant Sync lists only eBay Motors Parts & Accessories and does not otherwise support vehicles.', $source, $ebay_item_id, $product_id, TCGiant_Sync_Motors::BRANCH_VEHICLES === $listed_in ? 'a vehicle listing' : 'not known to be Parts & Accessories' ) );
			}
		}

		// The product's photos, where they changed here since the listing had
		// them (3.32.1, relist_photos()), for a relist of either format. Not
		// for a push's, which sends its own item's (3.28.8). Decided last,
		// after every refusal that costs nothing, as it may upload them.
		$photos = $from_push ? null : $this->relist_photos( $product, $item, $ebay_item_id, $source );
		if ( is_wp_error( $photos ) ) {
			return $photos;
		}
		$photos_xml = is_array( $photos ) ? (string) $photos['xml'] : '';

		// The product's listing options (3.38.0): each filled field but Brand
		// and MPN - a relist sends no item specifics, and keeps the listing's
		// - judged by eBay's answer for the listing: its format, condition,
		// primary category, opening bid and reserve (fix round 1: a reserve
		// above the ended listing's, or added to one with none, and a Buy It
		// Now not above the reserve the relist carries, are left out and said,
		// and the relist goes). An emptied one this plugin sent is taken off
		// by DeletedField. Nothing for a product with none, and the relist
		// goes as before.
		$options = TCGiant_Sync_Listing_Options::plan( $product, array(
			'mode'            => 'relist',
			'auction'         => ! $fixed && ! $product->is_type( 'variable' ),
			'condition_id'    => TCGiant_Sync_API::scalar_value( $item['ConditionID'] ?? '' ),
			'descriptors'     => ! empty( $item['ConditionDescriptors'] ),
			'primary'         => TCGiant_Sync_API::scalar_value( $item['PrimaryCategory']['CategoryID'] ?? '' ),
			'vehicle'         => TCGiant_Sync_Motors::SITE === $listed_on && ! $motors_site,
			'start_price'     => $fixed ? '' : TCGiant_Sync_API::scalar_value( $item['StartPrice'] ?? '' ),
			'listing_reserve' => $fixed ? '' : TCGiant_Sync_API::scalar_value( $item['ReservePrice'] ?? '' ),
			// Fix round 2: the ended listing's Buy It Now, which the relist
			// keeps when it sends none, and its site, whose minimum a Buy It
			// Now sent must meet.
			'listing_bin'     => $fixed ? '' : TCGiant_Sync_API::scalar_value( $item['BuyItNowPrice'] ?? '' ),
			'site'            => $listed_on,
			'item_id'         => $ebay_item_id,
		) );
		$options_xml = (string) $options['xml'];
		$options_off = (array) $options['deleted'];
		// A relist eBay refused while it carried these very options goes
		// without them, as 3.37.0 sent it, until one of them changes (fix
		// round 2, TCGiant_Sync_Listing_Options::RELIST_MEMO): said, and
		// nothing of them recorded.
		$options_plain = TCGiant_Sync_Listing_Options::relist_held( $product_id, $options_xml, $options_off );
		if ( $options_plain ) {
			TCGiant_Sync_Logger::warning( TCGiant_Sync_Listing_Options::relist_held_said( $source, $product_id, $options_xml, $options_off ) );
			$options_xml = '';
			$options_off = array();
		} elseif ( $options['notes'] ) {
			$said = TCGiant_Sync_Listing_Options::notes_said( $product_id, $source, $options['notes'] );
			if ( '' !== $said ) {
				TCGiant_Sync_Logger::log( $said );
			}
		}

		// Recorded before the call, against the listing it relists (fix round
		// 1), already spent (fix round 2, TCGiant_Sync_Own_Photos::
		// record_unanswered()): if eBay makes the relist and its answer is
		// lost - a timeout and the same request sent again, a request the host
		// killed - the next import holds the new listing's pictures rather
		// than download copies of the shop's new photos. It never learns them
		// by place: the listing it reads may be the old one, eBay having made
		// nothing. Put back as it was below only when the request went once
		// and eBay, or this site, plainly refused it.
		$photos_before = null;
		$resends       = 0;
		if ( is_array( $photos ) ) {
			$photos_before = TCGiant_Sync_Own_Photos::record_state( $product_id );
			$resends       = $api->resends();
			TCGiant_Sync_Own_Photos::record_unanswered( $product_id, (string) $ebay_item_id, (array) $photos['sent'] );
		}

		// A push's relist of an auction carries the shop's edits (3.28.8).
		$changes = $from_push && ! $fixed ? (string) $changes : '';
		$relist  = function () use ( $api, $fixed, $ebay_item_id, $quantity, $variations_xml, &$changes, $start_price, $photos_xml, &$options_xml, &$options_off ) {
			return $fixed
				? $api->relist_fixed_price_item( $ebay_item_id, $quantity, $variations_xml, $start_price, $photos_xml, $options_xml, $options_off )
				: $api->relist_item( $ebay_item_id, $quantity, '' !== $changes ? $changes : $photos_xml, $options_xml, $options_off );
		};
		$send    = function () use ( $motors_site, $relist, $ebay_item_id, $product_id, $item ) {
			return $motors_site ? TCGiant_Sync_Motors::listing_call( 'relist', $relist, sprintf( 'eBay listing %1$s of WC #%2$d', $ebay_item_id, $product_id ), $product_id, TCGiant_Sync_API::scalar_value( $item['PrimaryCategory']['CategoryID'] ?? '' ) ) : $relist();
		};
		$attempt = function () use ( $from_push, $product, &$changes, $send ) {
			$sent_again = $this->storefront_resends();
			$result     = $send();

			// A push's relist refused for its shop category alone goes once more
			// without it (fix round 1): refused, the auction would stay ended.
			if ( $from_push ) {
				$result = $this->storefront_retried( $product, $result, $changes, function ( $xml ) use ( &$changes, $send ) {
					$changes = $xml;
					return $send();
				}, $sent_again );
			}

			return $result;
		};
		$went_once = $api->resends();
		$result    = $attempt();

		// Refused by eBay while it carried listing options (3.38.0 fix round
		// 2): once more in this run without them, exactly as 3.37.0 sent it,
		// through the same API path and every budget guard it has - a guard
		// that says no sends nothing. The listing goes back up, nothing of
		// the options is recorded, and a relist carrying the same options
		// goes without them from now on (RELIST_MEMO), so this costs one
		// call more per product per set of values: a refusal that had
		// nothing to do with them then costs what it did in 3.37.0.
		// Remembered before the second try for a week (fix round 3): the
		// refusal may have had nothing to do with them. Once eBay takes the
		// relist without them, they were the cause, and the memo lasts until
		// one changes.
		if ( ( '' !== $options_xml || $options_off ) && self::refused_with_options( $result, $went_once ) ) {
			$refused_with = $result;
			$carried_xml  = $options_xml;
			$carried_off  = $options_off;
			TCGiant_Sync_Listing_Options::relist_refused( $product_id, $carried_xml, $carried_off );
			$options_plain = true;
			$options_xml   = '';
			$options_off   = array();
			$result        = $attempt();
			if ( ! is_wp_error( $result ) ) {
				TCGiant_Sync_Listing_Options::relist_taken_plain( $product_id, $carried_xml, $carried_off );
			}
			TCGiant_Sync_Logger::warning( TCGiant_Sync_Listing_Options::relist_without_said( $source, $product_id, $carried_xml, $carried_off, $refused_with, $result ) );
		}

		if ( is_wp_error( $result ) ) {
			if ( null !== $photos_before && $api->resends() === $resends && self::relist_not_made( $result ) ) {
				TCGiant_Sync_Own_Photos::put_back( $product_id, $photos_before );
			}
			return $result;
		}

		$new_id = TCGiant_Sync_API::scalar_value( $result['ItemID'] ?? '' );
		if ( '' === $new_id ) {
			return new WP_Error( 'no_item_id', __( 'eBay did not return a new Item ID. The listing may have been relisted - check your eBay account.', 'tcgiant-sync' ) );
		}

		// Relisted: a refusal for its photos is over.
		delete_post_meta( $product_id, self::RELIST_PHOTOS_MEMO );

		// The listing options it carries of the plugin's, now against the new
		// listing (3.38.0), as a push records them: a push's relist hands the
		// same to record_listing_made(). Not one eBay's answer warns it
		// dropped (fix round 1). Nothing for a relist that went without them
		// (fix round 2): it carries what the ended listing had, as one made
		// on eBay does, and a record of it would let an Update take off a
		// value not sent to this listing. Fix round 4: the Brand and MPN
		// recorded for the ended listing go to the new one either way, as
		// eBay rolls the item specifics over (carried_over()).
		list( $options_state, $options_dropped ) = TCGiant_Sync_Listing_Options::accepted( TCGiant_Sync_Listing_Options::carried_over( $options_plain ? null : $options['state'], $product_id, (string) $ebay_item_id ), $result );
		TCGiant_Sync_Listing_Options::record( $product_id, $options_state, $new_id );
		$this->options_sent = $options_state;
		if ( $options_dropped ) {
			TCGiant_Sync_Logger::log( TCGiant_Sync_Listing_Options::dropped_said( $product_id, (string) $new_id, $options_dropped, $source ) );
		}
		// A relist eBay took with its options: none of them is refused now.
		if ( '' !== $options_xml || $options_off ) {
			delete_post_meta( $product_id, TCGiant_Sync_Listing_Options::RELIST_MEMO );
		}

		// RelistItem sends no category: the relist stays in the one the
		// listing was in, a retired ID's too (3.28.1). Said, with how to move it.
		$relist_kept = self::keep_listing_category( $this->get_export_settings( $product_id ) );
		if ( ! empty( $relist_kept['category_kept'] ) ) {
			TCGiant_Sync_Logger::warning( self::kept_category_warning( $product_id, $relist_kept['category_kept'], $new_id, 'relist' ) );
		}

		// An auction the shop listed from WooCommerce stays the shop's when
		// it is relisted from here; one imported from eBay stays eBay's.
		if ( (string) get_post_meta( $product_id, TCGiant_Sync_Inventory::AUCTION_LISTED_KEY, true ) === (string) $ebay_item_id ) {
			update_post_meta( $product_id, TCGiant_Sync_Inventory::AUCTION_LISTED_KEY, $new_id );
		}

		update_post_meta( $product_id, '_ebay_item_id', $new_id );
		update_post_meta( $product_id, '_ebay_listing_status', 'Active' );
		// Linked to the relist: an Unlink the product was given is over
		// (3.53.0). The key is TCGiant_Sync_Listing_Link::UNLINKED_META's.
		if ( ! empty( get_post_meta( $product_id, '_ebay_unlinked_from', true ) ) ) {
			delete_post_meta( $product_id, '_ebay_unlinked_from' );
		}
		// What it sent of each stock (3.45.0): a figure a buffer kept below
		// the stock is never read back as the stock.
		if ( $this->quantities_sent ) {
			TCGiant_Sync_Stock_Buffer::note_sent( (string) $new_id, 'relisted', $this->quantities_sent );
			$this->quantities_sent = array();
		}
		// The prices the relist sent, as eBay's last known (3.31.1), as a
		// push notes its own: the next import does not take them for a
		// change made on eBay.
		if ( $relist_prices ) {
			TCGiant_Sync_Ebay_Price::record_sent( null, $relist_prices );
		}
		// And the photos it sent, recorded exactly as a push records them
		// (3.32.1), now against the new listing: the next import knows eBay's
		// copies of them, by number or by place, and downloads none of them
		// (TCGiant_Sync_Own_Photos).
		if ( is_array( $photos ) ) {
			TCGiant_Sync_Own_Photos::record_push( $product_id, (string) $new_id, (array) $photos['sent'] );
		}
		// RelistItem keeps the listing as it was, so eBay's own values for it
		// go with the product to the new number (3.28.8): its next Update
		// leaves them alone as before. Its pictures only where the relist
		// sent none: photos it sent are the product's, not eBay's as last
		// read, and the next read records eBay's copies of them (3.32.1).
		$live = get_post_meta( $product_id, TCGiant_Sync_Ebay_Live::META, true );
		if ( is_array( $live ) && (string) ( $live['item_id'] ?? '' ) === (string) $ebay_item_id ) {
			$live['item_id'] = (string) $new_id;
			if ( is_array( $photos ) ) {
				unset( $live['pictures'] );
			}
			update_post_meta( $product_id, TCGiant_Sync_Ebay_Live::META, $live );
		}
		// RelistItem keeps the description eBay had, so the record of what was
		// sent follows the listing to its new number.
		if ( (string) get_post_meta( $product_id, '_tcgiant_tpl_item', true ) === (string) $ebay_item_id ) {
			update_post_meta( $product_id, '_tcgiant_tpl_item', $new_id );
		}

		// The type eBay gave in the answer already held, for the new listing:
		// a relist is the format the old one was. Left as it was, an auction
		// stayed recorded as fixed-price, and in a shop with no auction known
		// a hand edit to 0 ended it with no read, bids and all. An auction
		// marks the shop as having one (fix round 3).
		TCGiant_Sync_Inventory::note_listing_type( $product_id, $new_id, $type );

		// As a push that replaces an ended listing records it. The import reads
		// this to recognise a second relist of the same listing made on eBay.
		update_post_meta( $product_id, '_ebay_previous_item_id', $ebay_item_id );

		// And a SKU made from the old listing's number moves to the new one, as
		// when the product follows a relist made on eBay.
		TCGiant_Sync_Inventory::follow_item_number_sku( $product_id, $ebay_item_id, $new_id );

		$end_time = TCGiant_Sync_API::scalar_value( $result['EndTime'] ?? '' );
		if ( '' !== $end_time ) {
			update_post_meta( $product_id, '_ebay_end_time', $end_time );
		} else {
			delete_post_meta( $product_id, '_ebay_end_time' );
		}

		$start_time = TCGiant_Sync_API::scalar_value( $result['StartTime'] ?? '' );
		update_post_meta( $product_id, '_ebay_start_time', '' !== $start_time ? $start_time : gmdate( 'Y-m-d\TH:i:s.000\Z' ) );

		// A new listing: what was settled about the old one no longer applies,
		// and nor do the old auction's bids.
		TCGiant_Sync_Inventory::clear_settled_mark( $product_id );
		delete_transient( 'tcgiant_restocked_after_sale' );
		foreach ( TCGiant_Sync_Inventory::AUCTION_FIGURE_KEYS as $figure_key ) {
			delete_post_meta( $product_id, $figure_key );
		}

		TCGiant_Sync_DB::upsert( array(
			'product_id'     => $product_id,
			'ebay_item_id'   => $new_id,
			'listing_status' => 'Active',
			'last_synced'    => current_time( 'mysql' ),
		) );

		// RelistItem keeps the category, but the new listing is a new number
		// and the old one is over: neither is remembered any more (3.28.4).
		TCGiant_Sync_Category_Memory::forget( array( $new_id, (string) $ebay_item_id ) );

		// And what a push's relist carried: the photos only when it sent them.
		$photos_sent = false !== strpos( (string) substr( $changes, (int) strrpos( $changes, '</Description>' ) ), 'PictureDetails' );
		TCGiant_Sync_Logger::log( sprintf(
			'%s: WC #%d relisted on eBay as %s (was %s)%s%s%s%s%s.',
			$source,
			$product_id,
			$new_id,
			$ebay_item_id,
			null !== $quantity ? sprintf( ', quantity %d', $quantity ) : '',
			'' === $changes ? '' : ( $photos_sent ? ', with the product\'s title, description and photos' : ', with the product\'s title and description, and its photos as they were on eBay' ),
			self::relist_prices_said( $relist_prices, $start_price ),
			is_array( $photos ) ? ', with the product\'s photos, changed here since the listing had them' : '',
			TCGiant_Sync_Listing_Options::relist_said( $options_xml, $options_off )
		), 'success' );

		// And a push's relist, the shop category it was sent (3.33.0).
		if ( $from_push ) {
			$this->say_shop_categories( $product_id, (string) $new_id, $result );
		}

		return array(
			'item_id'          => $new_id,
			'previous_item_id' => $ebay_item_id,
			'end_time'         => $end_time,
		);
	}

	/**
	 * How many relists of relists follow_newest_relist() goes through.
	 */
	const RELIST_CHAIN_HOPS = 3;

	/**
	 * Move a product from an ended listing on to the newest relist of it, when
	 * eBay has one.
	 *
	 * eBay notes on an old listing the last relist made from it. A relist can
	 * be relisted in turn, so the chain is followed - three steps at most,
	 * which is more than any shop needs and stops a loop in eBay's records
	 * from running on. The product then follows the newest listing, by the
	 * same move the import makes (TCGiant_Sync_Inventory::follow_relist()).
	 *
	 * Not past a single item that sold, as the import is not: its relist is
	 * nearly always the next copy, not this one. And not for a product that
	 * looks sold on the website and put back in stock by an older version:
	 * moving forgets that, and the relist would go back on sale.
	 *
	 * Callers settle the old listing's own sales first - ended_listing_check()
	 * - while the product still follows it.
	 *
	 * @param WC_Product $product      Product following $ebay_item_id.
	 * @param string     $ebay_item_id The ended listing.
	 * @param array      $item         eBay's GetItem answer for it.
	 * @param string     $source       For the log.
	 * @return array|null|WP_Error The newest relist's item_id and item; null
	 *                             when there is none; or why it was not
	 *                             followed - 'relist_refused' when another
	 *                             product already follows it, 'relist_unchecked'
	 *                             when eBay could not be asked about it.
	 */
	private function follow_newest_relist( WC_Product $product, $ebay_item_id, array $item, $source ) {
		$original   = (string) $ebay_item_id;
		$current_id = $original;
		$current    = $item;
		$seen       = array( $original => true );

		// Asked before the product moves: moving clears the record this reads,
		// and replaces the start time the website order is compared with.
		if ( '' !== TCGiant_Sync_API::scalar_value( $item['ListingDetails']['RelistedItemID'] ?? '' ) ) {
			$order_id = TCGiant_Sync_Inventory::restocked_after_website_sale( $product->get_id() );
			if ( $order_id ) {
				return new WP_Error( 'relist_refused', sprintf(
					/* translators: %d: order number */
					__( 'it looks as though it sold on your website (order #%d) and an older version of this plugin put it back in stock. On the Stock Review page, set it to 0 if it has gone, or keep its stock if it is real - then it can be listed again', 'tcgiant-sync' ),
					$order_id
				) );
			}
		}

		for ( $hop = 0; $hop <= self::RELIST_CHAIN_HOPS; $hop++ ) {
			$next = TCGiant_Sync_API::scalar_value( $current['ListingDetails']['RelistedItemID'] ?? '' );

			if ( 1 !== preg_match( '/^[1-9]\d{0,18}$/', $next ) || isset( $seen[ $next ] ) ) {
				break;
			}

			// A single item that sold: its relist is the next copy.
			if ( isset( $current['Quantity'], $current['SellingStatus']['QuantitySold'] )
				&& (int) TCGiant_Sync_API::scalar_value( $current['Quantity'] ) <= 1
				&& (int) TCGiant_Sync_API::scalar_value( $current['SellingStatus']['QuantitySold'] ) >= 1 ) {
				break;
			}

			// Relisted again beyond what is followed. Listing anything here
			// could make one more copy beside the ones already up.
			if ( self::RELIST_CHAIN_HOPS === $hop ) {
				return new WP_Error( 'relist_unchecked', sprintf(
					/* translators: 1: eBay item ID, 2: number of relists */
					__( 'eBay says listing %1$s has been relisted more than %2$d times over, so it was not listed again. Check its newest listing on eBay', 'tcgiant-sync' ),
					$original,
					self::RELIST_CHAIN_HOPS
				) );
			}

			$others = TCGiant_Sync_Listing_Link::find_products_sharing_item_id( $product->get_id(), $next );

			if ( ! empty( $others ) ) {
				// Another product follows the relist. When this one's goods
				// have a SKU of their own, eBay is asked whether the relist is
				// the same goods: if it is another item - the old listing used
				// as a template - this product is listed on its own instead.
				if ( '' !== TCGiant_Sync_Mapper::instance()->goods_sku( $product->get_id(), $original ) ) {
					$peek = TCGiant_Sync_API::instance()->get_item( $next );
					if ( ! is_wp_error( $peek ) && ! empty( $peek['Item'] ) && is_array( $peek['Item'] )
						&& $this->names_other_goods( $product, $original, $current_id, $next, $peek['Item'], $source ) ) {
						break;
					}
				}

				// Said once, and remembered, so Auto-Relist does not ask eBay
				// again every day for the same answer - see
				// TCGiant_Sync_Cron::auto_relist_ended_items().
				$held = $original . '>' . $next;
				if ( (string) get_post_meta( $product->get_id(), '_ebay_relist_held', true ) !== $held ) {
					update_post_meta( $product->get_id(), '_ebay_relist_held', $held );
					TCGiant_Sync_Logger::warning( sprintf(
						'%1$s: WC #%2$d was not listed again. eBay item %3$s was relisted as %4$s, which WC #%5$d follows, so the two products are most likely the same item. Merge them, or remove one.',
						$source,
						$product->get_id(),
						$current_id,
						$next,
						(int) $others[0]
					) );
				}

				return new WP_Error( 'relist_refused', sprintf(
					/* translators: 1: eBay item ID, 2: product ID */
					__( 'it was already relisted on eBay as %1$s, which WC #%2$d follows', 'tcgiant-sync' ),
					$next,
					(int) $others[0]
				) );
			}

			$detail = TCGiant_Sync_API::instance()->get_item( $next );

			if ( is_wp_error( $detail ) || empty( $detail['Item'] ) ) {
				return new WP_Error( 'relist_unchecked', sprintf(
					/* translators: 1: eBay item ID, 2: eBay item ID of its relist, 3: error */
					__( 'eBay says listing %1$s was relisted as %2$s, but %2$s could not be read (%3$s), so it was not listed again', 'tcgiant-sync' ),
					$current_id,
					$next,
					is_wp_error( $detail ) ? $detail->get_error_message() : __( 'no answer', 'tcgiant-sync' )
				) );
			}

			// The same rule as the import: a relist carrying a SKU or barcode
			// the product does not have is another item, and is not followed.
			if ( $this->names_other_goods( $product, $original, $current_id, $next, $detail['Item'], $source ) ) {
				break;
			}

			$seen[ $next ] = true;
			$current_id    = $next;
			$current       = $detail['Item'];
		}

		if ( $current_id === $original ) {
			return null;
		}

		TCGiant_Sync_Inventory::follow_relist( $product->get_id(), $original, $current_id, TCGiant_Sync_Inventory::listing_facts( $current ), $source );

		return array(
			'item_id' => $current_id,
			'item'    => $current,
		);
	}

	/**
	 * Whether a relist eBay names carries a SKU of the seller's own, or a
	 * barcode, that is not the product's: the old listing used as a template
	 * for a different item. Decided by the import's own rule - see
	 * TCGiant_Sync_Mapper::other_goods_sku() - and said in the log when so.
	 *
	 * @param WC_Product $product    The product.
	 * @param string     $listing_id The listing the product follows.
	 * @param string     $from_id    The listing eBay relisted as $relist_id.
	 * @param string     $relist_id  The relist.
	 * @param array      $relist     eBay's GetItem answer for it.
	 * @param string     $source     For the log.
	 * @return bool
	 */
	private function names_other_goods( WC_Product $product, $listing_id, $from_id, $relist_id, array $relist, $source ) {
		$mapper = TCGiant_Sync_Mapper::instance();
		$mapped = $mapper->map_ebay_to_woo( $relist + array( 'ItemID' => $relist_id ) );
		$held   = $mapper->other_goods_sku(
			$product->get_id(),
			$listing_id,
			(string) ( $mapped['sku'] ?? '' ),
			(string) ( $mapped['sku_source'] ?? '' ),
			(array) ( $mapped['identifiers'] ?? array() )
		);

		if ( '' === $held ) {
			return false;
		}

		TCGiant_Sync_Logger::log( sprintf(
			'%1$s: eBay listing %2$s is a relist of %3$s, but its %4$s "%5$s" is not WC #%6$d\'s "%7$s", so it is another item and WC #%6$d is not moved on to it.',
			$source,
			$relist_id,
			$from_id,
			'barcode' === ( $mapped['sku_source'] ?? '' ) ? 'barcode' : 'SKU',
			(string) ( $mapped['sku'] ?? '' ),
			$product->get_id(),
			$held
		) );

		return true;
	}

	/**
	 * Why a listing on another eBay site is not relisted.
	 *
	 * 'relist_refused', so auto-relist counts it as passed over and bulk Relist
	 * shows the reason beside the product, as for every other right refusal.
	 *
	 * @param string $site The listing's Item.Site.
	 * @return WP_Error
	 */
	private function other_site_relist_refusal( $site ) {
		return new WP_Error( 'relist_refused', sprintf(
			/* translators: 1: an eBay site, e.g. "eBay United Kingdom", 2: the shop's own, e.g. "eBay United States" */
			__( 'its eBay listing is on %1$s, and Import listings from is set to %2$s only', 'tcgiant-sync' ),
			TCGiant_Sync_Sites::label( $site ),
			TCGiant_Sync_Sites::primary_label()
		) );
	}

	/**
	 * Whether this listing must go through eBay's fixed-price calls.
	 *
	 * @param WC_Product $product      Product being pushed.
	 * @param array      $settings     Resolved export settings.
	 * @param string     $ebay_item_id Existing listing, when there is one.
	 * @return bool
	 */
	public function uses_fixed_price_calls( WC_Product $product, array $settings = array(), $ebay_item_id = '' ) {
		// Variations only exist on fixed-price listings, and eBay will not accept
		// them through ReviseItem at all — it ignores them silently.
		if ( $product->is_type( 'variable' ) ) {
			return true;
		}

		// For a listing that already exists, what it actually is beats what we
		// would create today: the seller may have changed its format on eBay.
		if ( '' !== (string) $ebay_item_id ) {
			$actual = (string) $product->get_meta( '_ebay_listing_type' );
			if ( '' !== $actual ) {
				return 'FixedPriceItem' === $actual;
			}
		}

		return 'FixedPriceItem' === ( $settings['listing_type'] ?? 'FixedPriceItem' );
	}

	/**
	 * The Storefront of a product's item (3.33.0), kept for the line said once
	 * eBay has taken it. What was left out is said here, once a push: every
	 * build of the push decides the same, and a push may build several times.
	 *
	 * Verify asks eBay about an id even while it is held back: it sends
	 * nothing, and showing eBay's answer is what it is for.
	 *
	 * @param WC_Product $product The product.
	 * @param bool       $revise  Whether the item changes a listing eBay has.
	 * @return string
	 */
	private function storefront_xml( WC_Product $product, $revise ) {
		$plan = TCGiant_Sync_Shop_Categories::plan( $product, 'Verify' === $this->build_for );
		$xml  = TCGiant_Sync_Shop_Categories::storefront_xml( $plan['ids'], $revise );

		$this->shop_categories_sent = $plan['ids'] ? array_merge( $plan, array( 'xml' => $xml ) ) : null;

		$warning = TCGiant_Sync_Shop_Categories::left_out_warning( $this->build_for, $product->get_id(), $plan );
		if ( '' !== $warning && empty( $this->card_said[ 'shop_category:' . $product->get_id() ] ) ) {
			$this->card_said[ 'shop_category:' . $product->get_id() ] = true;
			TCGiant_Sync_Logger::warning( $warning );
		}

		return $xml;
	}

	/**
	 * How many requests have gone out again so far, read just before an item
	 * goes, for storefront_retried(). Only for an item with a Storefront: a
	 * shop with no map asks nothing new.
	 *
	 * @return int
	 */
	private function storefront_resends() {
		return null === $this->shop_categories_sent ? 0 : TCGiant_Sync_API::instance()->resends();
	}

	/**
	 * Whether what eBay answered an item makes it safe to send it again without
	 * what it refused (fix round 2): refused for its shop category alone, and
	 * the item went once. One sent again after a timeout or a 5xx may have been
	 * made by eBay, whatever it answered last (TCGiant_Sync_API::resends()).
	 *
	 * @param mixed $response eBay's answer.
	 * @param int   $resends  storefront_resends() from just before it went.
	 * @return bool
	 */
	private static function storefront_refused( $response, $resends ) {
		return TCGiant_Sync_Shop_Categories::refused_for( $response ) && TCGiant_Sync_API::instance()->resends() === $resends;
	}

	/**
	 * eBay's answer to an item, or to the same item sent once more without its
	 * Storefront, when eBay refused it for that alone (3.33.0 fix round 1): the
	 * listing, its price, its stock and an ended auction's relist matter more
	 * than where it sits in the shop. What eBay refused is held back for an
	 * hour, so a bulk push pays once. No line for a category that did not go.
	 *
	 * A refusal of the 0 of a revise is not a refusal of the category (fix
	 * round 2): the item goes once more without the 0 alone, no id is held, and
	 * no revise sends the 0 for the hour. If eBay still refuses it for the shop
	 * category it goes without its Storefront: three calls at most.
	 *
	 * Only for Add, Revise and a push's relist. Verify and Check with eBay
	 * never come here: they show eBay's answer.
	 *
	 * @param WC_Product $product  The product.
	 * @param mixed      $response eBay's answer to the item.
	 * @param string     $xml      What was sent.
	 * @param callable   $send     Sends it again, given what to send.
	 * @param int        $resends  storefront_resends() from just before it went.
	 * @return mixed eBay's last answer.
	 */
	private function storefront_retried( WC_Product $product, $response, $xml, callable $send, $resends ) {
		$sent = $this->shop_categories_sent;
		if ( null === $sent || ! self::storefront_refused( $response, $resends ) ) {
			return $response;
		}

		$kept = TCGiant_Sync_Shop_Categories::storefront_xml( $sent['ids'] );
		if ( $kept !== $sent['xml'] && TCGiant_Sync_Shop_Categories::refused_second( $response ) ) {
			TCGiant_Sync_Shop_Categories::stop_zero();

			TCGiant_Sync_Logger::warning( sprintf(
				'Push: eBay would not take the 0 sent with WC #%1$d to clear a listing\'s second shop category. Its shop category %2$s is not in question: the item was sent once more without the 0, and Updates go without it for an hour, so a second category already on a listing stays there. eBay said: %3$s',
				$product->get_id(),
				TCGiant_Sync_Shop_Categories::said( $sent['ids'], $sent ),
				$response->get_error_message()
			) );

			$xml         = TCGiant_Sync_Shop_Categories::without_storefront( $xml, $sent['xml'], $kept );
			$sent['xml'] = $kept;
			$response    = $send( $xml );
			if ( ! self::storefront_refused( $response, $resends ) ) {
				return $response;
			}
		}

		TCGiant_Sync_Shop_Categories::hold( $sent['ids'] );
		$this->shop_categories_sent = null;

		TCGiant_Sync_Logger::warning( sprintf(
			'Push: eBay refused WC #%1$d for its shop %2$s %3$s, so it was sent once more without it, and that goes unsent for an hour. eBay said: %4$s',
			$product->get_id(),
			1 === count( $sent['ids'] ) ? 'category' : 'categories',
			TCGiant_Sync_Shop_Categories::said( $sent['ids'], $sent ),
			$response->get_error_message()
		) );

		return $send( TCGiant_Sync_Shop_Categories::without_storefront( $xml, $sent['xml'] ) );
	}

	/**
	 * What became of the Storefront eBay has just taken (3.33.0): one line
	 * for the push, and what eBay warned of it. eBay answers a category it
	 * will not take with a Warning, not a refusal, and puts the listing in
	 * Other: the listing is made all the same, and nothing else changes.
	 *
	 * @param int    $product_id The product.
	 * @param string $item_id    The listing.
	 * @param mixed  $answer     eBay's answer.
	 */
	private function say_shop_categories( $product_id, $item_id, $answer ) {
		$plan = $this->shop_categories_sent;
		if ( null === $plan ) {
			return;
		}

		TCGiant_Sync_Logger::log( sprintf(
			'Push: eBay listing %1$s of WC #%2$d was sent to eBay shop %3$s %4$s.',
			$item_id,
			(int) $product_id,
			1 === count( $plan['ids'] ) ? 'category' : 'categories',
			TCGiant_Sync_Shop_Categories::said( $plan['ids'], $plan )
		) );

		foreach ( TCGiant_Sync_Shop_Categories::warnings_in( $answer ) as $said ) {
			TCGiant_Sync_Logger::warning( sprintf(
				'Push: eBay took listing %1$s of WC #%2$d but warned about its shop category, so check it is not in Other in your eBay shop. eBay said: %3$s',
				$item_id,
				(int) $product_id,
				$said
			) );
		}
	}

	/**
	 * A description as an item sends it, in CDATA. Any literal "]]>" in it is
	 * split so it cannot end the section early: unescaped, a description
	 * holding that sequence (common in code snippets) either breaks the
	 * request or puts raw XML into it.
	 *
	 * The item build_item_xml() makes, and the description-only re-send
	 * (3.34.0, TCGiant_Sync_Template_Resend), both send it this way.
	 *
	 * @param string $html The description.
	 * @return string <Description>...</Description>
	 */
	public static function description_xml( $html ) {
		return '<Description><![CDATA[' . str_replace( ']]>', ']]]]><![CDATA[>', (string) $html ) . ']]></Description>';
	}

	/**
	 * The settings an Update of a product's listing builds its item with, as
	 * do_push() settles them for the revise, without anything a push asks
	 * eBay first: no read of the listing, no eBay Motors look-up (3.34.0).
	 *
	 * For the description-only re-send (TCGiant_Sync_Template_Resend), which
	 * renders what the next push would send and asks eBay nothing to do it.
	 * The listing keeps its category (keep_listing_category()), and the
	 * request site is the listing's own, as do_push() has them.
	 *
	 * @param WC_Product $product A product with a listing.
	 * @return array
	 */
	public function resend_settings( WC_Product $product ) {
		$settings                  = self::keep_listing_category( $this->get_export_settings( $product->get_id() ) );
		$settings['_request_site'] = TCGiant_Sync_Motors::request_site( $settings, true );

		return $settings;
	}

	/**
	 * The description the next push of a product would send its listing,
	 * built exactly as build_item_xml() builds it, from resend_settings()
	 * (3.34.0). The title it is given is the one the item sends, worked out
	 * without the push's log line for a title cut to eBay's length: a count
	 * runs over every listing, and says nothing of its own.
	 *
	 * @param WC_Product $product  The product.
	 * @param array      $settings resend_settings().
	 * @return array build_listing_description()'s answer.
	 */
	public function resend_description( WC_Product $product, array $settings ) {
		return $this->build_listing_description( $product, $settings, $this->title_sent( $product->get_name() ) );
	}

	/**
	 * A title as the item sends it (sanitize_title()), without the push's
	 * log line for one cut to eBay's length (3.34.0): the re-send compares
	 * the product's with the one the Listings table has for its listing.
	 *
	 * @param string $title A title.
	 * @return string
	 */
	public function title_sent( $title ) {
		return $this->sanitize_title( (string) $title, true );
	}

	/**
	 * Build the inner <Item> XML content (without the outer <Item> tags).
	 *
	 * @param WC_Product $product  The WooCommerce product.
	 * @param array      $settings Merged export settings.
	 * @param bool       $revise   Whether the item goes to ReviseItem or
	 *                             ReviseFixedPriceItem, for a live listing.
	 * @return string XML string.
	 */
	private function build_item_xml( WC_Product $product, array $settings, $revise = false ) {
		$this->last_render = null;

		// Whether Brand and MPN go in this build's item specifics (3.38.0 fix
		// round 1), decided before the description, whose specifics table
		// carries them exactly when the item does. Nothing to decide, and
		// nothing read, for a product with neither.
		$this->options_aspects   = null;
		$this->options_without   = null;
		// A live auction's Update holds them back (fix round 2), as it does
		// the other listing options: options_go(). Fix round 4: and sends
		// again the Brand and MPN its listing was listed with, as recorded -
		// a product whose fields were emptied since too.
		$this->options_listed    = $revise && ! $this->building_relist ? TCGiant_Sync_Listing_Options::listed( $product->get_id(), (string) $product->get_meta( '_ebay_item_id' ) ) : array();
		$this->options_live      = $revise && ! $this->building_relist && ( TCGiant_Sync_Listing_Options::has_specifics( $product ) || $this->options_listed ) && $this->revise_is_auction( $product, $settings );
		$this->options_specifics = $this->options_go( $product, $settings, $revise );

		$title             = $this->sanitize_title( $product->get_name() );
		$rendered          = $this->build_listing_description( $product, $settings, $title );
		$description       = $rendered['html'];
		$this->last_render = $rendered;

		$options_specifics       = $this->options_specifics;
		$this->options_specifics = null;
		// The price eBay is sent, from one place (3.29.0): the regular price
		// as before, unless the product has an eBay price of its own, or the
		// shop has a rule, tax or postage to take off.
		$this->prices_sent   = array();
		$this->quantities_sent = array();
		$this->price_refused = null;
		$price               = TCGiant_Sync_Ebay_Price::for_product( $product );
		// And why its identifiers may not go (3.30.3), decided below.
		$this->identifier_refused = null;
		// And its main photo, and the photos it sends (3.30.4).
		$this->main_photo_refused = null;
		$this->photos_sent        = null;
		// And its eBay shop categories (3.33.0), decided below.
		$this->shop_categories_sent = null;
		// And its listing options (3.38.0), decided below.
		$this->options_sent    = null;
		$this->options_deleted = '';
		$this->options_refused = null;
		$this->options_off     = array();
		// How many to offer.
		//
		// When the shop tracks stock, that figure decides it, floored at 1 so
		// VerifyAddItem still gets valid XML for a zero-stock product. do_push()
		// blocks the real listing separately - do not rely on this clamp to
		// prevent overselling.
		//
		// When the shop does NOT track stock, get_stock_quantity() returns null,
		// which fell through the same clamp and listed exactly one unit. For a
		// card shop selling singles that is right and is why it went unnoticed.
		// For anyone holding multiples it is not: a distributor with forty
		// switches listed one and sold out immediately, with nothing to say so.
		// Worse, the out-of-stock guard in do_push() only fires when stock IS
		// managed, and its own message suggests turning stock management off as
		// the way to list - which walked people straight into this.
		//
		// The setting defaults to 1, so nothing changes for anyone until they
		// say otherwise.
		// Ask for the figure first, and only fall back when there is none.
		//
		// Branching on managing_stock() was wrong: it returns false for EVERY
		// product when the shop-wide stock option is off, even where a real
		// per-product quantity is stored. That threw away a good figure and
		// listed the fallback instead - the same fault as before, pointed at a
		// different set of shops.
		$stock = $product->get_stock_quantity();

		if ( null !== $stock && '' !== $stock ) {
			// What a buffer leaves of it for eBay (3.45.0); the stock itself
			// with none.
			$quantity = max( 1, (int) ( $product->managing_stock() ? TCGiant_Sync_Stock_Buffer::figure( $product, (int) $stock ) : $stock ) );
		} else {
			$quantity = max( 1, (int) ( $settings['default_quantity'] ?? 1 ) );
		}

		$sku         = $product->get_sku();

		// An imported listing whose photos are still the product's, each in
		// its place (TCGiant_Sync_Ebay_Live::photos_match()), keeps them as
		// they are on eBay (3.28.8): its revise is sent no PictureDetails, and
		// nothing is decided or uploaded for it - get_product_image_urls() is
		// not asked. Any other set is decided as before, all on eBay or all
		// from the website, never a mix.
		$photos_kept = $revise && ! self::sends_all( $settings, true )
			&& TCGiant_Sync_Ebay_Live::photos_match( array_merge( array( (int) $product->get_image_id() ), array_map( 'intval', (array) $product->get_gallery_image_ids() ) ), TCGiant_Sync_Ebay_Live::snapshot( $product->get_id() ) );
		$images      = $photos_kept ? array() : $this->get_product_image_urls( $product, $revise );

		// A photo left out because the listing's others are on eBay would come
		// off the live listing with a revise, which replaces the photos with
		// those it is sent. So that revise is sent none: eBay's Revise calls
		// change only what they are sent, and the listing keeps its own.
		$this->pictures_held = $revise && ! $photos_kept ? ( $this->pictures_for[ $product->get_id() ]['left_out'] ?? array() ) : array();
		if ( $this->pictures_held ) {
			$images = array();
		}

		// A new listing - and Verify, which checks one - never goes without
		// the product's main photo (3.30.4). Left out because it could not be
		// put on eBay beside the others, or with nothing to send, it made a
		// gallery photo the listing's first, which eBay shows as its main
		// photo; and the sync made that the product's main photo too, with
		// "Overwrite Images" on. The push is refused before eBay instead, and
		// the product can be pushed again once the photo can go. A revise
		// keeps the listing's photos, as before.
		if ( ! $revise ) {
			$this->main_photo_refused = $this->main_photo_left_out( $product );
		}

		// What it sends of the product's photos, for the push's record.
		if ( ! empty( $images ) ) {
			$this->photos_sent = $this->photos_sent_of( $product, $images );
		} elseif ( $photos_kept ) {
			// Or that it kept the listing's own photos, eBay's as the import
			// found them: the product follows them as an imported one does
			// (3.30.4, TCGiant_Sync_Own_Photos::record_push()).
			$this->photos_sent = array( 'kept' => true );
		}

		// Build picture URLs XML. No photos, no PictureDetails at all: an empty
		// one would tell eBay the listing has none.
		$picture_xml = self::picture_details_xml( $images );

		// Build seller profiles XML (business policies). Not for an imported
		// listing's revise unless the product sets a policy of its own: its
		// own policies stay on eBay (3.28.8). When it does, the other two are
		// eBay's, as the last read of the listing recorded them: eBay takes
		// one of each. Never the shop's in their place: a revise whose other
		// two are not known is refused before it is built
		// (validate_export_settings()), and is sent none.
		$profiles_xml = '';
		if ( self::sends( $settings, 'policies', $revise ) && ( self::sends_all( $settings, $revise ) || ! ( $settings['_policies_unknown'] ?? array() ) ) && ( ! empty( $settings['fulfillment_policy_id'] ) || ! empty( $settings['return_policy_id'] ) || ! empty( $settings['payment_policy_id'] ) ) ) {
			$profiles_xml = '<SellerProfiles>' . "\n";
			if ( ! empty( $settings['fulfillment_policy_id'] ) ) {
				$profiles_xml .= "\t<SellerShippingProfile>\n\t\t<ShippingProfileID>" . esc_attr( $settings['fulfillment_policy_id'] ) . "</ShippingProfileID>\n\t</SellerShippingProfile>\n";
			}
			if ( ! empty( $settings['return_policy_id'] ) ) {
				$profiles_xml .= "\t<SellerReturnProfile>\n\t\t<ReturnProfileID>" . esc_attr( $settings['return_policy_id'] ) . "</ReturnProfileID>\n\t</SellerReturnProfile>\n";
			}
			if ( ! empty( $settings['payment_policy_id'] ) ) {
				$profiles_xml .= "\t<SellerPaymentProfile>\n\t\t<PaymentProfileID>" . esc_attr( $settings['payment_policy_id'] ) . "</PaymentProfileID>\n\t</SellerPaymentProfile>\n";
			}
			$profiles_xml .= '</SellerProfiles>';
		}

		$xml  = '<Title>' . esc_xml( $title ) . '</Title>' . "\n";
		$xml .= self::description_xml( $description ) . "\n";

		// The eBay shop categories the product maps to (3.33.0): none for an
		// imported listing that keeps eBay's values, and none for a product
		// that maps to nothing, on a new listing or an Update.
		$storefront_xml = self::sends( $settings, 'shop_category', $revise ) ? $this->storefront_xml( $product, $revise ) : '';

		$this->own_content_xml = $xml . ( '' !== $picture_xml ? $picture_xml . "\n" : '' ) . $storefront_xml;
		// The category, unless this is an imported listing's revise and the
		// product sets none of its own: the listing stays where it is on eBay
		// (3.28.8).
		$send_category = self::sends( $settings, 'category', $revise );
		if ( $send_category ) {
			$xml .= '<PrimaryCategory><CategoryID>' . esc_attr( $settings['category_id'] ) . '</CategoryID></PrimaryCategory>' . "\n";
		}
		$xml .= $storefront_xml;

		// Sent to the category a retired ID was meant to be: said once a push
		// (get_export_settings()).
		if ( $send_category && ! empty( $settings['category_retired'] ) && empty( $this->card_said[ 'category:' . $product->get_id() ] ) ) {
			$this->card_said[ 'category:' . $product->get_id() ] = true;
			TCGiant_Sync_Logger::warning( self::retired_category_warning( $product->get_id(), $settings['category_retired'], $this->build_for ) );
		}
		
	
		// The format the item goes as (sent_format(): 3.38.0 fix round 2
		// moved it there, unchanged, for options_go()).
		list( $format, $live_auction, $live_type ) = $this->sent_format( $product, $settings, $revise );

		if ( ! $product->is_type( 'variable' ) ) {
			// Auctions are always quantity 1 on eBay.
			$is_auction = 'Chinese' === $format;
			$qty = $is_auction ? 1 : (int) $quantity;
			// A revise never changes a live auction's opening bid or quantity
			// (3.28.8): eBay refuses either once there are bids, and an auction
			// is one item.
			if ( ! ( $revise && $live_auction ) ) {
				// A pushed live auction's revise sends its opening bid only as
				// 3.28 did, the regular price: never one the eBay price rule
				// or an eBay price of its own makes (3.29.0). A new listing
				// gets that.
				if ( ! ( $revise && $is_auction ) || TCGiant_Sync_Ebay_Price::revises_auction_price( $product, $price ) ) {
					$xml .= '<StartPrice>' . esc_attr( $price ) . '</StartPrice>' . "\n";
					$this->prices_sent[ $product->get_id() ] = $price;
					$this->price_refused                     = TCGiant_Sync_Ebay_Price::floor_refusal( $product, $price );
				}
				$xml .= '<Quantity>' . $qty . '</Quantity>' . "\n";
				if ( ! $is_auction && null !== $stock && '' !== $stock && $product->managing_stock() ) {
					$this->quantities_sent[] = array( 'holder' => (int) $product->get_id(), 'record' => (int) $product->get_id(), 'sku' => '', 'sent' => $qty, 'stock' => (int) $stock );
				}
			}
			if ( ! empty( $sku ) ) {
				$xml .= '<SKU>' . esc_xml( $sku ) . '</SKU>' . "\n";
			}
		}

		if ( $send_category ) {
			$xml .= '<CategoryMappingAllowed>true</CategoryMappingAllowed>' . "\n";
		}

		// Condition: use new ConditionDescriptor system for eligible categories,
		// fall back to legacy ConditionID for everything else. Not for an
		// imported listing's revise unless the product sets a condition of its
		// own, or a category with the condition eBay has (3.28.8): a used part
		// stays 3000, a PSA 10 slab stays graded.
		// The condition the listing has once this item goes, for its
		// condition note (3.38.0): the one sent, or else eBay's as last read.
		$live_snapshot    = $revise ? TCGiant_Sync_Ebay_Live::snapshot( $product->get_id() ) : array();
		$condition_sent   = (string) ( $live_snapshot['condition_id'] ?? '' );
		$descriptors_sent = ! empty( $live_snapshot['descriptors'] );
		if ( self::sends( $settings, 'condition', $revise ) ) {
			$descriptor_xml = $this->build_condition_descriptors_xml( $settings, $product->get_id() );
			if ( ! empty( $descriptor_xml ) ) {
				// ConditionID is set inside build_condition_descriptors_xml based on type.
				$condition_id = 'graded' === $settings['condition_type'] ? '2750' : '4000';
				$xml .= '<ConditionID>' . esc_attr( $condition_id ) . '</ConditionID>' . "\n";
				// None left to send (an ungraded condition eBay does not take in
				// the category): the ConditionID alone, never an empty container.
				if ( false !== strpos( $descriptor_xml, '<ConditionDescriptor>' ) ) {
					$xml .= $descriptor_xml . "\n";
				}
				$condition_sent   = $condition_id;
				$descriptors_sent = false !== strpos( $descriptor_xml, '<ConditionDescriptor>' );
			} else {
				$xml .= '<ConditionID>' . esc_attr( $settings['condition_id'] ) . '</ConditionID>' . "\n";
				$condition_sent   = (string) $settings['condition_id'];
				$descriptors_sent = false;
			}
		}

		// The product's listing options (3.38.0): its subtitle, condition
		// note, second category, and an auction's Buy It Now and reserve,
		// each only when filled in - an empty one sends nothing, so a product
		// with none sends 3.37.0's item. None to a live auction's Update; an
		// emptied one this plugin sent taken off (TCGiant_Sync_Listing_Options::
		// plan()).
		$options = TCGiant_Sync_Listing_Options::plan( $product, array(
			'mode'         => $revise ? 'revise' : 'new',
			// An auction by the format sent, or, for a revise, by the
			// listing's own recorded format: a pushed auction revised while
			// the shop's default is fixed-price is still a live auction.
			'auction'      => ! $product->is_type( 'variable' ) && ( 'Chinese' === $format || 'Chinese' === $live_type ),
			'condition_id' => $condition_sent,
			'descriptors'  => $descriptors_sent,
			'primary'      => (string) ( $settings['category_id'] ?? '' ),
			'vehicle'      => TCGiant_Sync_Motors::BRANCH_VEHICLES === (string) ( $settings['_listing_branch'] ?? '' ),
			'start_price'  => $product->is_type( 'variable' ) ? '' : (string) $price,
			'item_id'      => $revise ? (string) $product->get_meta( '_ebay_item_id' ) : '',
		) );
		$xml                  .= $options['xml'];
		$this->options_sent    = $options['state'];
		$this->options_deleted = TCGiant_Sync_Listing_Options::deleted_xml( $options['deleted'] );
		$this->options_off     = $options['off'];
		if ( '' !== $options['refused'] ) {
			$this->options_refused = new WP_Error( 'missing_export_settings', $options['refused'] );
		}
		// A live auction's Update holds Brand and MPN back too (fix round 2,
		// options_go()): said with the rest. A WooCommerce brand only where
		// it would have filled in eBay's Brand (fix round 3). Fix round 4:
		// said with what the Update sends instead - the Brand and MPN the
		// listing was listed with, as recorded - and not where that is what
		// the fields would send.
		if ( $this->options_live ) {
			$kind  = $this->options_specifics_kind( $product, $settings );
			$words = TCGiant_Sync_Listing_Options::listed_words( $this->options_listed );
			if ( '' !== $kind ) {
				$this->options_without = $this->options_without ?? $this->build_specifics_map( $product, $settings, false, $this->options_aspects );
				$wanted = TCGiant_Sync_Listing_Options::adds( $this->options_without, $product );
				$listed = TCGiant_Sync_Listing_Options::listed_by_field( $this->options_listed );
				ksort( $wanted );
				ksort( $listed );
				if ( $wanted !== $listed ) {
					$options['notes'][] = ( 'fields' === $kind ? 'specifics:live' : 'woo_brand:live' ) . ( '' !== $words ? ':' . $words : '' );
				}
			} elseif ( '' !== $words ) {
				$this->options_without = $this->options_without ?? $this->build_specifics_map( $product, $settings, false, $this->options_aspects );
				if ( TCGiant_Sync_Listing_Options::resent( $this->options_without, $this->options_listed ) !== $this->options_without ) {
					$options['notes'][] = 'specifics:kept:' . $words;
				}
			}
		}
		// Said once a push. A revise's, once eBay has answered it, and not
		// when the listing turns out to have ended (fix round 1): a live
		// auction's "not sent", beside the line of the relist or new listing
		// that follows, contradicted it - that one says its own. Never by a
		// push's relist's build: its RelistItem says its own plan.
		$this->options_pending = null;
		if ( $options['notes'] && ! $this->building_relist ) {
			if ( $revise ) {
				$this->options_pending = array( 'id' => $product->get_id(), 'notes' => $options['notes'] );
			} else {
				$this->say_options_notes( $product->get_id(), $options['notes'] );
			}
		}

		// ItemSpecifics: the product's WooCommerce attributes, plus the
		// configured grading/coin fields. And its Brand and MPN fields
		// (3.38.0) when options_go() said they go: never as a partial set on
		// an Update (fix round 1). A product with neither filled builds them
		// once, as 3.37.0 did.
		$listed_now = null;
		if ( ! TCGiant_Sync_Listing_Options::has_specifics( $product ) ) {
			$specifics_map = $this->build_specifics_map( $product, $settings, false );
		} else {
			$specifics_map = $options_specifics ? $this->build_specifics_map( $product, $settings, true, $this->options_aspects ) : null;
			$without       = $this->options_without ?? $this->build_specifics_map( $product, $settings, false, $this->options_aspects );
			if ( $options_specifics ) {
				$this->say_specifics_cut( $product->get_id(), $without, $specifics_map );
				// Fix round 4: what of them it sends, for the record; and a
				// variable product's field its variations differ by, said.
				$listed_now = TCGiant_Sync_Listing_Options::listed_in( $this->specifics_sent( $specifics_map ), TCGiant_Sync_Listing_Options::adds( $without, $product ) );
				$this->say_axis_held( $product );
			} else {
				$specifics_map = $without;
				// Not for a live auction's Update, which said why (fix round 2).
				if ( ! $this->building_relist && ! $this->options_live && empty( $this->card_said[ 'options-specifics:' . $product->get_id() ] ) ) {
					$this->card_said[ 'options-specifics:' . $product->get_id() ] = true;
					TCGiant_Sync_Logger::log( 'woo' === $this->options_specifics_kind( $product, $settings )
						? sprintf( '%1$s: WC #%2$d - its WooCommerce brand was not sent as eBay\'s Brand: this Update sends no other item specifics, and eBay replaces all of a listing\'s item specifics with those sent, so it alone would take off any others the listing has on eBay. It goes with a new listing, or an Update that sends other item specifics.', $this->build_for, $product->get_id() )
						: sprintf( '%1$s: WC #%2$d - its Brand and MPN were not sent: this Update sends no other item specifics, and eBay replaces all of a listing\'s item specifics with those sent, so the two alone would take off any others the listing has on eBay. They go with a new listing, or an Update that sends other item specifics.', $this->build_for, $product->get_id() ) );
				}
			}
		}
		// A live auction's Update sends again the Brand and MPN its listing
		// was listed with, as recorded (fix round 4, review 4's M-1, the
		// owner's choice): eBay sees its own values, so it neither takes
		// them off nor refuses a change. Nothing recorded: the set as it was.
		if ( $this->options_live ) {
			$resent = TCGiant_Sync_Listing_Options::resent( $specifics_map, $this->options_listed );
			if ( $resent !== $specifics_map ) {
				$this->say_specifics_cut( $product->get_id(), $specifics_map, $resent, true );
				$specifics_map = $resent;
			}
		}
		// What the record keeps of them (fix round 4): what a new listing,
		// or an Update whose ItemSpecifics go, sends of the product's own
		// Brand and MPN - none clears them; an Update with no ItemSpecifics,
		// and a live auction's, leave them. Never a push's relist's build:
		// its RelistItem carries them over itself.
		if ( ! $this->building_relist ) {
			$this->options_sent = TCGiant_Sync_Listing_Options::state_with(
				$this->options_sent,
				$this->options_live || ( $revise && ! $this->specifics_sent( $specifics_map ) ) ? null : (array) $listed_now,
				$product->get_id(),
				$revise ? (string) $product->get_meta( '_ebay_item_id' ) : ''
			);
		}
		// Several WooCommerce brands that are not one line give none (fix
		// round 3): said once a push, where one would have gone.
		if ( ! $this->building_relist ) {
			$this->say_woo_brands( $product, $settings, $revise, $specifics_map );
		}
		$item_specifics_xml = $this->build_item_specifics_xml( $product, $settings, $specifics_map );
		if ( ! empty( $item_specifics_xml ) ) {
			$xml .= $item_specifics_xml . "\n";
		}

		// The product's UPC, EAN or ISBN, and eBay's own "Does not apply"
		// where its category requires one and it has none (3.30.3): on a new
		// listing and Verify only; an Update sends none, as before
		// (TCGiant_Sync_Identifiers::plan(), fix round 1). A variation
		// listing's go with each variation, below.
		$identifiers = TCGiant_Sync_Identifiers::plan( $product, $settings, $revise ? 'revise' : 'new', $specifics_map, function () use ( $settings ) {
			return $this->aspects_for_identifiers( $settings );
		} );
		$this->last_identifiers = $identifiers;
		$this->say_identifiers( $product, $settings, $identifiers );
		if ( '' !== $identifiers['refused'] ) {
			$this->identifier_refused = new WP_Error( 'missing_export_settings', $identifiers['refused'] );
		}
		$xml .= TCGiant_Sync_Identifiers::item_xml( $identifiers );

		// Derive Country, Currency, and Site from the configured marketplace.
		$marketplace = TCGiant_Sync_API::instance()->get_marketplace_config();

		// eBay's own country for an imported listing (3.28.8), which eBay's
		// reference says a Revise call carries. Where no read has recorded
		// it, an imported listing's revise sends none rather than the
		// marketplace's, which may not be the listing's: eBay keeps its own,
		// as a revise with only the ItemID showed (2026-11-02).
		$country = (string) ( $settings['country'] ?? '' );
		if ( '' === $country && self::sends_all( $settings, $revise ) ) {
			$country = (string) $marketplace['country'];
		}
		if ( '' !== $country ) {
			$xml .= '<Country>' . esc_attr( $country ) . '</Country>' . "\n";
		}
		// The location stays eBay's on an imported listing's revise (3.28.8).
		$send_location = self::sends( $settings, 'location', $revise );
		if ( $send_location && ! empty( $settings['location'] ) ) {
			$xml .= '<Location>' . esc_xml( $settings['location'] ) . '</Location>' . "\n";
		}
		if ( $send_location && ! empty( $settings['postal_code'] ) ) {
			$xml .= '<PostalCode>' . esc_xml( $settings['postal_code'] ) . '</PostalCode>' . "\n";
		}
		$xml .= '<Currency>' . esc_attr( $marketplace['currency'] ) . '</Currency>' . "\n";
		// The handling time: a new listing in place of an imported one keeps
		// eBay's (3.28.8); an imported listing's revise sends none, and its
		// shipping policy decides it anyway.
		if ( ! $revise ) {
			$dispatch = 'live' === ( $settings['_source']['location'] ?? '' ) && is_numeric( $settings['dispatch_time'] ?? '' ) ? (string) (int) $settings['dispatch_time'] : '3';
			$xml     .= '<DispatchTimeMax>' . $dispatch . '</DispatchTimeMax>' . "\n";
		} elseif ( $send_location ) {
			$xml .= '<DispatchTimeMax>3</DispatchTimeMax>' . "\n";
		}
		$xml .= $this->build_shipping_package_xml( $product, $settings );

		// Listing type and duration: default to FixedPriceItem/GTC, overridable per-product.
		$listing_type     = $settings['listing_type'] ?? 'FixedPriceItem';
		$listing_duration = $settings['listing_duration'] ?? 'GTC';

		// Validate duration is compatible with listing type.
		$valid_durations = TCGiant_Sync_Catalog::DURATIONS_BY_TYPE[ $listing_type ] ?? array( 'GTC' );
		if ( ! in_array( $listing_duration, $valid_durations, true ) ) {
			$listing_duration = $valid_durations[0]; // Fall back to first valid duration.
		}

		// Never to an imported listing's revise (3.28.8): a live auction's
		// format and duration eBay does not change, and another's are eBay's.
		// A pushed listing's revise sends them, as 3.28.6 did.
		if ( ! $revise || self::sends_all( $settings, true ) ) {
			$xml .= '<ListingDuration>' . esc_attr( $listing_duration ) . '</ListingDuration>' . "\n";
			$xml .= '<ListingType>' . esc_attr( $listing_type ) . '</ListingType>' . "\n";
		}
		// eBay Motors for a listing there (3.28.9), which the call goes to as
		// well: eBay requires the two to agree.
		$xml .= '<Site>' . esc_attr( '' !== (string) ( $settings['_request_site'] ?? '' ) ? (string) $settings['_request_site'] : $marketplace['site'] ) . '</Site>' . "\n";

		if ( $product instanceof WC_Product_Variable ) {
			$xml .= '<Variations>' . "\n";
			$xml .= "\t<VariationSpecificsSet>\n";
			foreach ( $this->variation_specifics_set( $product ) as list( $label, $values ) ) {
				$xml .= "\t\t<NameValueList>\n";
				$xml .= "\t\t\t<Name>" . esc_xml( $label ) . "</Name>\n";
				foreach ( $values as $val ) {
					$xml .= "\t\t\t<Value>" . esc_xml( $val ) . "</Value>\n";
				}
				$xml .= "\t\t</NameValueList>\n";
			}
			$xml .= "\t</VariationSpecificsSet>\n";
			
			$children_ids = $product->get_children();
			foreach ( $children_ids as $child_id ) {
				$child = wc_get_product( $child_id );
				// get_children() on a variable product yields variations, but
				// guard explicitly so get_variation_attributes() is safe.
				if ( ! $child instanceof WC_Product_Variation || 'publish' !== $child->get_status() ) continue;
				
				$xml .= "\t<Variation>\n";
				$xml .= "\t\t<SKU>" . esc_xml( $child->get_sku() ) . "</SKU>\n";
				$child_price = TCGiant_Sync_Ebay_Price::for_product( $child );
				$xml        .= "\t\t<StartPrice>" . esc_attr( $child_price ) . "</StartPrice>\n";
				$this->prices_sent[ $child_id ] = $child_price;
				$this->price_refused            = $this->price_refused ? $this->price_refused : TCGiant_Sync_Ebay_Price::floor_refusal( $child, $child_price );
				// What a buffer leaves of its stock, or of the stock the
				// variations share (3.45.0).
				$child_qty = max( 0, (int) ( $child->managing_stock() ? TCGiant_Sync_Stock_Buffer::figure( $child, (int) $child->get_stock_quantity() ) : $child->get_stock_quantity() ) );
				$xml      .= "\t\t<Quantity>" . $child_qty . "</Quantity>\n";
				if ( $child->managing_stock() && null !== $child->get_stock_quantity() ) {
					$this->quantities_sent[] = array( 'holder' => 0, 'record' => (int) $child_id, 'sku' => (string) $child->get_sku(), 'sent' => $child_qty, 'stock' => (int) $child->get_stock_quantity() );
				}
				
				$xml .= "\t\t<VariationSpecifics>\n";
				$child_attrs = $child->get_variation_attributes();
				foreach ( $child_attrs as $key => $val ) {
					$attr_name = str_replace( 'attribute_', '', $key );
					$label = wc_attribute_label( $attr_name );
					$term = self::variation_value_term( $val, $attr_name );
					$val_name = $term ? $term->name : $val;
					
					$xml .= "\t\t\t<NameValueList>\n";
					$xml .= "\t\t\t\t<Name>" . esc_xml( $label ) . "</Name>\n";
					$xml .= "\t\t\t\t<Value>" . esc_xml( $val_name ) . "</Value>\n";
					$xml .= "\t\t\t</NameValueList>\n";
				}
				$xml .= "\t\t</VariationSpecifics>\n";
				$xml .= TCGiant_Sync_Identifiers::variation_xml( $identifiers, $child_id );
				$xml .= "\t</Variation>\n";
			}
			$xml .= "</Variations>\n";
		}

		if ( $picture_xml ) {
			$xml .= $picture_xml . "\n";
		}

		if ( $profiles_xml ) {
			$xml .= $profiles_xml . "\n";
		}

		// Best Offer support (FixedPriceItem only), by the format the item is
		// sent as (3.28.8): an imported listing's own, a pushed one's as
		// 3.28.6 had it but for a recorded fixed-price listing (6B). An
		// imported listing keeps its own Best Offer terms unless the product
		// sets its own. Never with Variations (3.28.9): eBay's reference for
		// Item.BestOfferDetails says "Best Offer is not available for
		// multi-variation listings" - neither Settings' nor the product's own.
		$offer_type = $format;
		if ( in_array( $offer_type, array( 'FixedPriceItem', 'StoresFixedPrice' ), true ) && ( self::sends_all( $settings, $revise ) || '' !== (string) $product->get_meta( '_tcgiant_best_offer_enabled' ) ) ) {
			if ( ! ( $product instanceof WC_Product_Variable ) ) {
				$xml .= $this->best_offer_xml( $product, $settings, $revise, $price );
			} elseif ( ( '' !== (string) $product->get_meta( '_tcgiant_best_offer_enabled' ) ? (bool) $product->get_meta( '_tcgiant_best_offer_enabled' ) : ( ! $revise && ! empty( $settings['best_offer_enabled'] ) ) )
				&& empty( $this->card_said[ 'offer:' . $product->get_id() ] ) ) {
				$this->card_said[ 'offer:' . $product->get_id() ] = true;
				TCGiant_Sync_Logger::warning( sprintf( '%1$s: WC #%2$d goes without Best Offer: it is a listing with variations, and eBay does not allow Best Offer on those.', $this->build_for, $product->get_id() ) );
			}
		}

		// GPSR (EU General Product Safety Regulation): the shop's, so on a new
		// listing and a pushed listing's revise, never an imported listing's
		// (3.28.8). Item.Regulatory, in eBay's own element names (3.28.9).
		if ( ! empty( $settings['gpsr_enabled'] ) && self::sends_all( $settings, $revise ) ) {
			$xml .= self::regulatory_xml( $settings );
		}

		return $xml;
	}

	/**
	 * Best Offer for a fixed-price item (3.28.9): Item.BestOfferDetails and
	 * the thresholds in Item.ListingDetails, in eBay's names - auto-accept as
	 * BestOfferAutoAcceptPrice ("If a buyer submits a Best Offer that is at
	 * or above this value, the offer is automatically accepted"), auto-decline
	 * as MinimumBestOfferPrice ("below this value, the offer is automatically
	 * declined"). Until 3.28.9 the auto-accept went as MinimumBestOfferPrice
	 * and the auto-decline as BestOfferAutoDeclinePrice, which eBay does not
	 * have.
	 *
	 * The product's own _tcgiant_best_offer_enabled and thresholds go on any
	 * listing, as before. The defaults in Settings ("Enable Best Offer on new
	 * listings") go on new listings and Verify only, never into a revise. A
	 * threshold that is not above 0 and below the price, or an auto-decline
	 * not below the auto-accept, is left out and said once: eBay refuses the
	 * whole listing for one.
	 *
	 * @param WC_Product $product  Product.
	 * @param array      $settings Merged export settings.
	 * @param bool       $revise   A revise of a live listing.
	 * @param string     $price    The StartPrice sent.
	 * @return string
	 */
	private function best_offer_xml( WC_Product $product, array $settings, $revise, $price ) {
		$enabled    = ! $revise && ! empty( $settings['best_offer_enabled'] );
		$product_bo = $product->get_meta( '_tcgiant_best_offer_enabled' );
		if ( '' !== $product_bo ) {
			$enabled = (bool) $product_bo;
		}
		if ( ! $enabled ) {
			return '';
		}

		$xml  = '<BestOfferDetails>' . "\n";
		$xml .= "\t<BestOfferEnabled>true</BestOfferEnabled>\n";
		$xml .= '</BestOfferDetails>' . "\n";

		// The thresholds: the product's own, else, on a new listing, the
		// defaults in Settings. A decimal of 1 or less is a share of the price.
		$figures = array();
		foreach ( array( 'accept' => array( 'best_offer_auto_accept', '_tcgiant_bo_auto_accept' ), 'decline' => array( 'best_offer_auto_decline', '_tcgiant_bo_auto_decline' ) ) as $kind => $keys ) {
			$own   = $product->get_meta( $keys[1] );
			$value = '' !== $own ? $own : ( $revise ? '' : ( $settings[ $keys[0] ] ?? '' ) );
			if ( ! empty( $value ) && is_numeric( $value ) ) {
				$figures[ $kind ] = (float) $value > 1 ? (float) $value : round( (float) $price * (float) $value, 2 );
			}
		}

		$said = array();
		if ( isset( $figures['accept'] ) && ( $figures['accept'] <= 0 || $figures['accept'] >= (float) $price ) ) {
			$said[] = sprintf( 'the auto-accept price %1$s is not below the price %2$s', wc_format_decimal( $figures['accept'], 2 ), $price );
			unset( $figures['accept'] );
		}
		if ( isset( $figures['decline'] ) && ( $figures['decline'] <= 0 || $figures['decline'] >= ( $figures['accept'] ?? (float) $price ) ) ) {
			$said[] = sprintf( 'the auto-decline price %1$s is not below the %2$s %3$s', wc_format_decimal( $figures['decline'], 2 ), isset( $figures['accept'] ) ? 'auto-accept price' : 'price', wc_format_decimal( $figures['accept'] ?? (float) $price, 2 ) );
			unset( $figures['decline'] );
		}
		if ( $said && empty( $this->card_said[ 'offer:' . $product->get_id() ] ) ) {
			$this->card_said[ 'offer:' . $product->get_id() ] = true;
			TCGiant_Sync_Logger::warning( sprintf( '%1$s: WC #%2$d goes with Best Offer but without %3$s, which eBay would refuse: %4$s.', $this->build_for, $product->get_id(), 1 === count( $said ) ? 'one of its thresholds' : 'its thresholds', implode( '; ', $said ) ) );
		}

		$xml .= '<ListingDetails>' . "\n";
		if ( isset( $figures['accept'] ) ) {
			$xml .= "\t<BestOfferAutoAcceptPrice>" . esc_attr( wc_format_decimal( $figures['accept'], 2 ) ) . "</BestOfferAutoAcceptPrice>\n";
		}
		if ( isset( $figures['decline'] ) ) {
			$xml .= "\t<MinimumBestOfferPrice>" . esc_attr( wc_format_decimal( $figures['decline'], 2 ) ) . "</MinimumBestOfferPrice>\n";
		}
		$xml .= '</ListingDetails>' . "\n";

		return $xml;
	}

	/**
	 * GPSR as eBay's Item.Regulatory (3.28.9), which AddFixedPriceItem and the
	 * Revise and Relist calls take: Manufacturer (CompanyName and Street1:
	 * the name and the address from Settings) and ResponsiblePersons (a
	 * ResponsiblePerson with its CompanyName and Types/Type
	 * EUResponsiblePerson, "currently the only supported value"). Each field
	 * is optional in eBay's schema; the values go at eBay's longest
	 * (GPSR_NAME_MAX, GPSR_STREET_MAX). Until 3.28.9 the build made a
	 * ProductSafety of "Component" entries with Type and Value, which eBay's
	 * ProductSafety (pictograms, statements and a component text) is not.
	 *
	 * @param array $settings Merged export settings.
	 * @return string '' when nothing is set.
	 */
	public static function regulatory_xml( array $settings ) {
		$name    = trim( (string) ( $settings['gpsr_manufacturer_name'] ?? '' ) );
		$address = trim( (string) ( $settings['gpsr_manufacturer_address'] ?? '' ) );
		$rep     = trim( (string) ( $settings['gpsr_eu_responsible'] ?? '' ) );
		$cut     = function ( $text, $max ) {
			return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max, 'UTF-8' ) : substr( $text, 0, $max );
		};

		$inner = '';
		if ( '' !== $name || '' !== $address ) {
			$inner .= "\t<Manufacturer>\n";
			if ( '' !== $name ) {
				$inner .= "\t\t<CompanyName>" . esc_xml( $cut( $name, self::GPSR_NAME_MAX ) ) . "</CompanyName>\n";
			}
			if ( '' !== $address ) {
				$inner .= "\t\t<Street1>" . esc_xml( $cut( $address, self::GPSR_STREET_MAX ) ) . "</Street1>\n";
			}
			$inner .= "\t</Manufacturer>\n";
		}
		if ( '' !== $rep ) {
			$inner .= "\t<ResponsiblePersons>\n\t\t<ResponsiblePerson>\n";
			$inner .= "\t\t\t<CompanyName>" . esc_xml( $cut( $rep, self::GPSR_NAME_MAX ) ) . "</CompanyName>\n";
			$inner .= "\t\t\t<Types>\n\t\t\t\t<Type>EUResponsiblePerson</Type>\n\t\t\t</Types>\n";
			$inner .= "\t\t</ResponsiblePerson>\n\t</ResponsiblePersons>\n";
		}

		return '' === $inner ? '' : '<Regulatory>' . "\n" . $inner . '</Regulatory>' . "\n";
	}

	// -------------------------------------------------------------------------
	// Settings & Validation
	// -------------------------------------------------------------------------

	/**
	 * Get merged export settings: global defaults overridden by per-product meta.
	 *
	 * @param int $product_id WooCommerce Product ID.
	 * @return array Merged settings ready for use in build_item_xml().
	 */
	public function get_export_settings( $product_id ) {
		$global   = TCGiant_Sync_OAuth::instance()->get_settings();
		$product  = wc_get_product( $product_id );

		$settings = array(
			'category_id'           => $global['export_category_id'] ?? '',
			'category_name'         => $global['export_category_name'] ?? '',
			'condition_id'          => $global['export_condition_id'] ?? '1000',
			'condition_type'        => $global['export_condition_type'] ?? '',
			'grader_id'             => $global['export_grader_id'] ?? '',
			'grade_value'           => $global['export_grade_value'] ?? '',
			'cert_number'           => $global['export_cert_number'] ?? '',
			'coin_year'             => $global['export_coin_year'] ?? '',
			'ungraded_condition'    => $global['export_ungraded_condition'] ?? '',
			'location'              => $global['export_location'] ?? '',
			'postal_code'           => $global['export_postal_code'] ?? '',
			'fulfillment_policy_id' => $global['export_fulfillment_policy'] ?? '',
			'return_policy_id'      => $global['export_return_policy'] ?? '',
			'payment_policy_id'     => $global['export_payment_policy'] ?? '',
			'listing_type'          => $global['export_listing_type'] ?? 'FixedPriceItem',
			'listing_duration'      => $global['export_listing_duration'] ?? 'GTC',
			'default_quantity'      => max( 1, (int) ( $global['export_default_quantity'] ?? 1 ) ),
			'send_package_details'  => ! empty( $global['export_send_package_details'] ),
		);

		// Whose values fill what the product sets nothing of its own for
		// (3.28.8): the shop's defaults above, for a product with no listing
		// and one the plugin pushed; eBay's own for one imported, as the last
		// read of its listing recorded them (TCGiant_Sync_Ebay_Live). Each
		// group of fields comes whole from one or the other, so no default
		// leaks into a group eBay's values fill, and the product's own
		// settings below go over either. _source says where each group came
		// from; a revise of an imported listing sends only the groups the
		// product overrides (sends()).
		$source   = array( 'category' => 'default', 'condition' => 'default', 'policies' => 'default', 'location' => 'default', 'format' => 'default' );
		$send_all = true;
		$live     = array();
		if ( $product && '' !== (string) $product->get_meta( '_ebay_item_id' ) && ! TCGiant_Sync_Ebay_Live::follows_defaults( $product->get_id() ) ) {
			$send_all = false;
			// The shop's default coin year is no coin's in particular.
			$settings['coin_year'] = '';
			$live = $this->live_settings( $product );
			foreach ( $live as $group => $fields ) {
				$settings         = array_merge( $settings, $fields );
				$source[ $group ] = 'live';
			}
		}
		$ungraded_from = isset( $live['condition'] ) ? 'live' : 'default';

		// The Best Offer and GPSR defaults in Settings (3.28.9), which until
		// now never left Settings: for a product that follows the shop's
		// defaults - one with no listing, or one the plugin pushed - and never
		// for an imported one, which keeps eBay's (decision 15). Where each
		// goes is build_item_xml()'s: Best Offer to new listings, as its label
		// says, GPSR to new listings and to a pushed listing's revise.
		if ( $send_all ) {
			foreach ( self::LISTING_DEFAULT_KEYS as $key ) {
				if ( isset( $global[ $key ] ) && is_scalar( $global[ $key ] ) && '' !== trim( (string) $global[ $key ] ) ) {
					$settings[ $key ] = trim( (string) $global[ $key ] );
				}
			}
		}

		// The product's own settings, by group.
		$own = array();

		if ( $product ) {
			// Per-product overrides take precedence if set.
			$override_category  = $product->get_meta( '_ebay_export_category_id' );
			$override_condition = $product->get_meta( '_ebay_export_condition_id' );

			if ( ! empty( $override_category ) ) {
				$settings['category_id'] = $override_category;
				$own['category']['category_id'] = (string) $override_category;
			}
			if ( ! empty( $override_condition ) ) {
				$settings['condition_id'] = $override_condition;
				$own['condition']['condition_id'] = (string) $override_condition;
			}

			// ConditionDescriptor per-product overrides.
			$override_cond_type = $product->get_meta( '_ebay_export_condition_type' );
			if ( ! empty( $override_cond_type ) ) {
				$settings['condition_type'] = $override_cond_type;
				$own['condition']['condition_type'] = (string) $override_cond_type;
			}

			$override_item_type = $product->get_meta( '_ebay_export_item_type' );
			if ( ! empty( $override_item_type ) ) {
				$settings['item_type'] = $override_item_type;
				$own['condition']['item_type'] = (string) $override_item_type;
			}

			// The product's own category goes with its own name, or none: never
			// the shop default's, nor eBay's for the listing's category
			// (3.28.9). A name alone is never paired with another ID.
			if ( ! empty( $override_category ) ) {
				$settings['category_name'] = (string) $product->get_meta( '_ebay_export_category_name' );
			}

			$override_grader = $product->get_meta( '_ebay_export_grader_id' );
			if ( ! empty( $override_grader ) ) {
				$settings['grader_id'] = $override_grader;
				$own['condition']['grader_id'] = (string) $override_grader;
			}

			$override_grade = $product->get_meta( '_ebay_export_grade_value' );
			if ( ! empty( $override_grade ) ) {
				$settings['grade_value'] = $override_grade;
				$own['condition']['grade_value'] = (string) $override_grade;
			}

			$override_cert = $product->get_meta( '_ebay_export_cert_number' );
			if ( ! empty( $override_cert ) ) {
				$settings['cert_number'] = $override_cert;
				$own['condition']['cert_number'] = (string) $override_cert;
			}

			$override_coin_year = $product->get_meta( '_ebay_export_coin_year' );
			if ( ! empty( $override_coin_year ) ) {
				$settings['coin_year'] = $override_coin_year;
			}

			$override_ungraded = $product->get_meta( '_ebay_export_ungraded_condition' );
			if ( ! empty( $override_ungraded ) ) {
				$settings['ungraded_condition'] = $override_ungraded;
				$own['condition']['ungraded_condition'] = (string) $override_ungraded;
				$ungraded_from = 'override';
			}

			// Listing type & duration per-product overrides.
			$override_listing_type = $product->get_meta( '_ebay_export_listing_type' );
			if ( ! empty( $override_listing_type ) ) {
				$settings['listing_type'] = $override_listing_type;
				$own['format']['listing_type'] = (string) $override_listing_type;
			}

			$override_listing_duration = $product->get_meta( '_ebay_export_listing_duration' );
			if ( ! empty( $override_listing_duration ) ) {
				$settings['listing_duration'] = $override_listing_duration;
				$own['format']['listing_duration'] = (string) $override_listing_duration;
			}

			// Per-product shipping/fulfillment policy override.
			$override_fulfillment = $product->get_meta( '_ebay_export_fulfillment_policy' );
			if ( ! empty( $override_fulfillment ) ) {
				$settings['fulfillment_policy_id'] = $override_fulfillment;
				$own['policies']['fulfillment_policy_id'] = (string) $override_fulfillment;
			}

			// Item specifics filled in on the product's eBay Listing tab.
			//
			// Held apart from WooCommerce's own attributes deliberately. An
			// attribute is shop-front furniture - it shows on the product page and
			// can be an axis of a variation - and neither is what someone filling in
			// "Type" because eBay asked for it is requesting. Attributes are still
			// read; what is typed here simply beats them.
			$override_specifics = $product->get_meta( '_ebay_export_specifics' );
			if ( is_array( $override_specifics ) && ! empty( $override_specifics ) ) {
				$settings['specifics'] = $override_specifics;
			}
		}

		// The listing template the description is built with: the product's own
		// choice, its WooCommerce category's, the default, or None.
		$settings['template_id']  = 0;
		$settings['template_why'] = 'none';
		if ( $product && class_exists( 'TCGiant_Sync_Templates' ) ) {
			$resolved                 = TCGiant_Sync_Templates::resolve( $product );
			$settings['template_id']  = $resolved['template_id'];
			$settings['template_why'] = $resolved['why'];
		}

		// A category the plugin's own list once offered under an ID eBay files
		// elsewhere (3.28.1): the item goes to the category it was meant for,
		// and the push says so (build_item_xml()). What is stored is left as
		// it is, for the shop to change; one chosen from eBay's own tree is a
		// custom choice and stays.
		// An imported listing's own condition (3.28.8) is a change to send only
		// when it makes a whole one (whole_condition()) - with eBay's own for
		// the fields it leaves, when the item type is eBay's, or by itself
		// when no read has recorded the condition or it changes the item type
		// - and never with the shop's defaults filling the rest. Step 1's
		// Item Type alone, which every save of the eBay tab stores, is no
		// change at all. Anything less is neither sent nor refused: the
		// listing keeps the condition it has on eBay. Part of one over a
		// condition no read has recorded - a card condition with no Graded
		// or Ungraded, a ConditionID with no Item Type - has the push read the
		// listing first (live_unknown_groups()), and is decided with eBay's.
		$condition_partial = false;
		if ( ! $send_all && isset( $own['condition'] ) ) {
			$base    = $live['condition'] ?? array();
			$mine    = $own['condition'];
			$same    = isset( $base['item_type'] ) && ( ! isset( $mine['item_type'] ) || $mine['item_type'] === $base['item_type'] );
			$whole   = self::whole_condition( $same ? array_merge( $base, $mine ) : $mine );
			if ( $whole ) {
				$settings = array_merge( $settings, $whole );
			} else {
				unset( $own['condition'] );
				if ( $base ) {
					$settings      = array_merge( $settings, $base );
					$ungraded_from = 'live';
				} else {
					$condition_partial = (bool) array_diff_key( $mine, array( 'item_type' => true ) );
				}
			}
		}

		// And its business policies: one neither eBay's last answer nor the
		// product gives is not known, and a revise that sends the group is
		// refused rather than sent the shop's (validate_export_settings()) -
		// until the push has read the listing (live_unknown_groups()). A
		// listing read whole that still has none does not use business
		// policies: the product's own shipping policy is not applied to it,
		// the revise leaves the group out, and the push and the eBay tab say
		// so (the owner's ruling on Q11). Its price and stock still go.
		$policies_unknown = array();
		$read_whole       = ! $send_all && ! empty( TCGiant_Sync_Ebay_Live::snapshot( $product->get_id() )['full'] );
		if ( ! $send_all ) {
			foreach ( array( 'fulfillment_policy_id', 'return_policy_id', 'payment_policy_id' ) as $key ) {
				if ( ! isset( $live['policies'][ $key ] ) && ! isset( $own['policies'][ $key ] ) ) {
					$policies_unknown[] = $key;
				}
			}
			if ( $policies_unknown && $read_whole && isset( $own['policies'] ) ) {
				unset( $own['policies'] );
				// What the listing has, for what is said: none, or not all three.
				$settings['_policies_ignored'] = array_keys( $live['policies'] ?? array() );
			}
		}

		// A product setting that only repeats what eBay has is not a change
		// to send (3.28.8): an imported listing's revise leaves that group out.
		foreach ( $own as $group => $fields ) {
			if ( ! isset( $live[ $group ] ) || ! self::repeats_live( $fields, $live[ $group ] ) ) {
				$source[ $group ] = 'override';
			}
		}

		$from_product = $product && ! empty( $product->get_meta( '_ebay_export_category_id' ) );
		$saved_name   = $from_product ? (string) $product->get_meta( '_ebay_export_category_name' ) : (string) ( $global['export_category_name'] ?? '' );
		$saved_typed  = $from_product ? (string) $product->get_meta( '_ebay_export_category_typed' ) : (string) ( $global['export_category_typed'] ?? '' );
		$settings['category_typed'] = $saved_typed;

		// Which category tree the category is in, as far as its ID tells
		// without asking eBay, and the site and part of eBay Motors of the
		// listing a revise is of, from the listing itself (3.28.9):
		// TCGiant_Sync_Motors::category_fields(), listing_site(),
		// listing_branch(). A push settles what is not known
		// (settle_motors()), and reads a listing whose site is not known
		// first (do_push()).
		$settings['_motors_applies'] = TCGiant_Sync_Motors::applies( $global['marketplace'] ?? '' );
		$settings['_listing_site']   = '';
		$settings['_listing_branch'] = '';
		if ( $product && '' !== (string) $product->get_meta( '_ebay_item_id' ) ) {
			// Who made the listing only where its site or part of eBay
			// Motors turns on it, and only 'push' - with the evidence
			// origin() asks for - counts: 'import' and UNKNOWN never do.
			$listing_recorded            = (string) $product->get_meta( '_ebay_site' );
			$listing_snap                = $settings['_motors_applies'] ? TCGiant_Sync_Ebay_Live::snapshot( $product->get_id() ) : array();
			$listing_origin              = $settings['_motors_applies'] && TCGiant_Sync_Motors::needs_origin( $listing_recorded, $listing_snap ) ? TCGiant_Sync_Ebay_Live::origin( $product->get_id(), false ) : '';
			$listing_home                = $settings['_motors_applies'] ? (string) ( TCGiant_Sync_API::instance()->get_marketplace_config()['site'] ?? '' ) : '';
			$settings['_listing_site']   = TCGiant_Sync_Motors::listing_site( $listing_recorded, $listing_snap, $listing_origin, $listing_home, $settings['_motors_applies'] && TCGiant_Sync_Motors::motors_seen() );
			$settings['_listing_branch'] = TCGiant_Sync_Motors::SITE === $settings['_listing_site'] ? TCGiant_Sync_Motors::listing_branch( $listing_snap, $listing_origin ) : '';
		}
		$settings = array_merge( $settings, TCGiant_Sync_Motors::category_fields( $settings + array( '_source' => $source ), $settings['_listing_site'] ) );

		// Never eBay's own category, which is the one the listing is in, nor
		// one of eBay Motors (3.28.9): the IDs 3.28.1 retired are eBay US's.
		$retired_to   = 'live' !== $source['category'] && TCGiant_Sync_Motors::TREE !== $settings['category_tree'] ? TCGiant_Sync_Catalog::retired_category( $settings['category_id'], $saved_name, $saved_typed ) : '';
		if ( '' !== $retired_to ) {
			$settings['category_retired'] = array(
				'from'   => (string) $settings['category_id'],
				'to'     => $retired_to,
				'source' => $from_product ? 'product' : 'default',
			);
			$settings['category_id']      = $retired_to;
			$settings                     = array_merge( $settings, TCGiant_Sync_Motors::category_fields( $settings + array( '_source' => $source ), $settings['_listing_site'] ) );
		}

		// Flag category-item_type mismatch so validation can catch it.
		// e.g. user picks "Coins" but the global default category is 183050 (TCG).
		$item_type   = $settings['item_type'] ?? '';
		$category_id = $settings['category_id'] ?? '';
		if ( 'coins' === $item_type && in_array( (string) $category_id, self::DESCRIPTOR_CATEGORIES_TCG, true ) ) {
			$settings['_category_mismatch'] = 'coins_in_tcg';
		} elseif ( 'tcg' === $item_type && in_array( (string) $category_id, self::DESCRIPTOR_CATEGORIES_COINS, true ) ) {
			$settings['_category_mismatch'] = 'tcg_in_coins';
		}

		$settings['_source']        = $source;
		$settings['_send_all']      = $send_all;
		$settings['_ungraded_from'] = $ungraded_from;
		if ( ! $send_all ) {
			$settings['_policies_unknown'] = $policies_unknown;
			// Whether a push has read the listing whole with GetItem
			// (TCGiant_Sync_Ebay_Live::record_read()): what it did not give,
			// the listing does not have.
			$settings['_live_read']         = $read_whole;
			$settings['_condition_partial'] = $condition_partial;
			// Who made its listing not known yet, and the shop has not said
			// (TCGiant_Sync_Ebay_Live::UNKNOWN): kept to eBay's values, as an
			// imported one is, until the push reads when the listing started
			// (live_unknown_groups()).
			$settings['_origin_unknown'] = $product && '' === (string) $product->get_meta( TCGiant_Sync_Ebay_Live::FOLLOW_META )
				&& TCGiant_Sync_Ebay_Live::UNKNOWN === TCGiant_Sync_Ebay_Live::origin( $product->get_id() );
		}

		return $settings;
	}

	/**
	 * eBay's own values for the listing a product follows, by group, as
	 * get_export_settings() takes them (3.28.8): only the groups the last
	 * read of the listing knows (TCGiant_Sync_Ebay_Live::snapshot()), each
	 * whole.
	 *
	 * - category: category_id, category_name (eBay's path); for a listing no
	 *   read has recorded, the category the import's memory holds for it
	 *   (TCGiant_Sync_Category_Memory), with no path;
	 * - condition: item_type, condition_type, condition_id, grader_id,
	 *   grade_value, cert_number, ungraded_condition, from the ConditionID
	 *   and descriptors (live_condition());
	 * - policies: whichever of the three business policies eBay gave, or, for
	 *   a listing no read since 3.28.8 has recorded, those the import kept on
	 *   the product since 3.27.6 (_ebay_shipping_policy_id) and 3.27.8
	 *   (_ebay_return_policy_id, _ebay_payment_policy_id);
	 * - location: location, postal_code, country, dispatch_time, when both
	 *   the location and the postal code are known;
	 * - format: listing_type, listing_duration, as the import recorded them.
	 *
	 * @param WC_Product $product Product.
	 * @return array<string,array<string,string>>
	 */
	public function live_settings( WC_Product $product ) {
		$snap   = TCGiant_Sync_Ebay_Live::snapshot( $product->get_id() );
		$groups = array();

		$category_id   = (string) ( $snap['category_id'] ?? '' );
		$category_name = (string) ( $snap['category_name'] ?? '' );
		// The category the import last learnt for the listing (3.28.4), while
		// that is fresh, where no read has recorded it since 3.28.8. Kept only
		// while the shop filters its import by category, and forgotten by a
		// push of the listing.
		if ( '' === $category_id && class_exists( 'TCGiant_Sync_Category_Memory' ) ) {
			$item_id     = (string) $product->get_meta( '_ebay_item_id' );
			$remembered  = TCGiant_Sync_Category_Memory::recall( array( $item_id ) );
			$category_id = (string) ( $remembered[ $item_id ][0] ?? '' );
		}
		if ( '' !== $category_id ) {
			$groups['category'] = array(
				'category_id'   => $category_id,
				'category_name' => $category_name,
			);
		}

		$condition = self::live_condition( $snap );
		if ( $condition ) {
			$groups['condition'] = $condition;
		}

		$policies = array();
		foreach ( array( 'shipping' => 'fulfillment_policy_id', 'return' => 'return_policy_id', 'payment' => 'payment_policy_id' ) as $kind => $key ) {
			$id = isset( $snap['policies'] ) ? (string) ( $snap['policies'][ $kind ] ?? '' ) : (string) $product->get_meta( '_ebay_' . $kind . '_policy_id' );
			if ( '' !== $id ) {
				$policies[ $key ] = $id;
			}
		}
		if ( $policies ) {
			$groups['policies'] = $policies;
		}

		if ( '' !== (string) ( $snap['location'] ?? '' ) && '' !== (string) ( $snap['postal_code'] ?? '' ) ) {
			$groups['location'] = array(
				'location'      => (string) $snap['location'],
				'postal_code'   => (string) $snap['postal_code'],
				'country'       => (string) ( $snap['country'] ?? '' ),
				'dispatch_time' => (string) ( $snap['dispatch_time'] ?? '' ),
			);
		}

		$type = (string) $product->get_meta( '_ebay_listing_type' );
		if ( isset( TCGiant_Sync_Catalog::DURATIONS_BY_TYPE[ $type ] ) ) {
			$groups['format'] = array(
				'listing_type'     => $type,
				'listing_duration' => (string) $product->get_meta( '_ebay_listing_duration' ),
			);
		}

		return $groups;
	}

	/**
	 * A listing's condition, from its ConditionID and descriptors as eBay
	 * gave them, in the settings' own terms: a trading card graded (27501
	 * grader, 27502 grade, 27503 certification number) or not (40001); a coin
	 * graded (1 grader, 3 and 4 the grade, 5 certification number) or not
	 * (2); anything else by its ConditionID alone. A card's grade is kept as
	 * its label where eBay's ID has one, and a coin's as "MS/PR 65".
	 *
	 * None for a card or coin condition (2750, 4000) whose descriptors no
	 * answer has carried: what the grade is would not be known.
	 *
	 * Public for "Show eBay's condition on products" (3.50.0), which names a
	 * card's or coin's condition from the same reading
	 * (TCGiant_Sync_Mapper::write_condition_attributes()).
	 *
	 * @param array $snap TCGiant_Sync_Ebay_Live::snapshot().
	 * @return array<string,string> Empty when the condition is not known.
	 */
	public static function live_condition( array $snap ) {
		$condition_id = (string) ( $snap['condition_id'] ?? '' );
		// By descriptor name, as "n27501": a name is a number, and PHP would
		// make it an integer key.
		$by_name = array();
		foreach ( (array) ( $snap['descriptors'] ?? array() ) as $one ) {
			if ( is_array( $one ) && '' !== (string) ( $one['name'] ?? '' ) ) {
				$by_name[ 'n' . $one['name'] ] = $one;
			}
		}

		if ( '' === $condition_id && ! $by_name ) {
			return array();
		}
		if ( ! $by_name && ! array_key_exists( 'descriptors', $snap ) && in_array( $condition_id, array( '2750', '4000' ), true ) ) {
			return array();
		}

		$value = function ( $name ) use ( $by_name ) {
			return (string) ( $by_name[ 'n' . $name ]['value'] ?? '' );
		};
		$info  = function ( $name ) use ( $by_name ) {
			return (string) ( $by_name[ 'n' . $name ]['info'] ?? '' );
		};

		$out = array(
			'item_type'          => 'other',
			'condition_type'     => '',
			'condition_id'       => $condition_id,
			'grader_id'          => '',
			'grade_value'        => '',
			'cert_number'        => '',
			'ungraded_condition' => '',
		);

		if ( isset( $by_name['n27501'] ) || isset( $by_name['n27502'] ) ) {
			$grade                 = $value( '27502' );
			$label                 = array_search( $grade, TCGiant_Sync_Catalog::GRADE_IDS_TCG, true );
			$out['item_type']      = 'tcg';
			$out['condition_type'] = 'graded';
			$out['grader_id']      = $value( '27501' );
			$out['grade_value']    = false !== $label ? (string) $label : $grade;
			$out['cert_number']    = $info( '27503' );
		} elseif ( isset( $by_name['n40001'] ) ) {
			$out['item_type']          = 'tcg';
			$out['condition_type']     = 'ungraded';
			$out['ungraded_condition'] = $value( '40001' );
		} elseif ( isset( $by_name['n1'] ) || isset( $by_name['n3'] ) || isset( $by_name['n4'] ) ) {
			$letter                = array_search( $value( '3' ), self::LETTER_GRADES_COINS, true );
			$number                = array_search( $value( '4' ), self::NUMERIC_GRADES_COINS, true );
			$out['item_type']      = 'coins';
			$out['condition_type'] = 'graded';
			$out['grader_id']      = $value( '1' );
			$out['grade_value']    = ( false !== $letter && false !== $number ) ? $letter . ' ' . $number : '';
			$out['cert_number']    = $info( '5' );
		} elseif ( isset( $by_name['n2'] ) ) {
			$out['item_type']          = 'coins';
			$out['condition_type']     = 'ungraded';
			$out['ungraded_condition'] = $value( '2' );
		}

		return $out;
	}

	/**
	 * Whether a product's own settings for a group only repeat eBay's values
	 * for it: a card's grade by its eBay ID, so "10" repeats 275020.
	 *
	 * @param array<string,string> $own  The product's settings in the group.
	 * @param array<string,string> $live live_settings() for the group.
	 * @return bool
	 */
	private static function repeats_live( array $own, array $live ) {
		foreach ( $own as $field => $value ) {
			$was = (string) ( $live[ $field ] ?? '' );
			if ( 'grade_value' === $field && '' !== self::tcg_grade_id( $value ) ) {
				if ( self::tcg_grade_id( $value ) !== self::tcg_grade_id( $was ) ) {
					return false;
				}
				continue;
			}
			if ( (string) $value !== $was ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A product's own condition fields as a whole condition, with nothing of
	 * the shop's defaults in it (3.28.8), or none when they are not one:
	 *
	 * - Trading Cards or Coins, Graded, with a grader and a grade, and the
	 *   certification number when it has one: ConditionID 2750;
	 * - Trading Cards or Coins, Ungraded, with the card's or coin's
	 *   condition: ConditionID 4000;
	 * - All Other with a condition.
	 *
	 * An imported listing whose condition no read has recorded is sent the
	 * product's own only when it is one of these.
	 *
	 * @param array<string,string> $own The product's own condition fields.
	 * @return array<string,string> The whole condition group, or none.
	 */
	private static function whole_condition( array $own ) {
		$item_type = (string) ( $own['item_type'] ?? '' );
		$whole     = array(
			'item_type'          => $item_type,
			'condition_type'     => '',
			'condition_id'       => '',
			'grader_id'          => '',
			'grade_value'        => '',
			'cert_number'        => '',
			'ungraded_condition' => '',
		);

		if ( 'other' === $item_type ) {
			$whole['condition_id'] = (string) ( $own['condition_id'] ?? '' );
			return '' !== $whole['condition_id'] ? $whole : array();
		}
		if ( ! in_array( $item_type, array( 'tcg', 'coins' ), true ) ) {
			return array();
		}

		$condition_type = (string) ( $own['condition_type'] ?? '' );
		if ( 'graded' === $condition_type && '' !== (string) ( $own['grader_id'] ?? '' ) && '' !== (string) ( $own['grade_value'] ?? '' ) ) {
			return array_merge( $whole, array(
				'condition_type' => 'graded',
				'condition_id'   => '2750',
				'grader_id'      => (string) $own['grader_id'],
				'grade_value'    => (string) $own['grade_value'],
				'cert_number'    => (string) ( $own['cert_number'] ?? '' ),
			) );
		}
		if ( 'ungraded' === $condition_type && '' !== (string) ( $own['ungraded_condition'] ?? '' ) ) {
			return array_merge( $whole, array(
				'condition_type'     => 'ungraded',
				'condition_id'       => '4000',
				'ungraded_condition' => (string) $own['ungraded_condition'],
			) );
		}

		return array();
	}

	/**
	 * Whether a push checks its item specifics against the category's
	 * required aspects before eBay is asked: not for the revise of a listing
	 * imported before 3.28.8 whose category no read has recorded yet
	 * (3.28.8). The shop's default category is not that listing's, and eBay
	 * says what the listing lacks.
	 *
	 * @param array $settings get_export_settings().
	 * @param bool  $revise   Whether the item goes to a Revise call.
	 * @return bool
	 */
	public static function checks_aspects( array $settings, $revise ) {
		return self::sends_all( $settings, $revise ) || 'default' !== ( $settings['_source']['category'] ?? 'default' );
	}

	/**
	 * Whether every group of fields goes to eBay (3.28.8): any new listing,
	 * Verify, a product the plugin pushed, and settings made without
	 * get_export_settings(). Only a revise of an imported listing leaves
	 * groups out.
	 *
	 * @param array $settings get_export_settings().
	 * @param bool  $revise   Whether the item goes to a Revise call.
	 * @return bool
	 */
	public static function sends_all( array $settings, $revise ) {
		return ! $revise || ! isset( $settings['_source'] ) || ! empty( $settings['_send_all'] );
	}

	/**
	 * Whether a revise sends a group of fields (3.28.8).
	 *
	 * A revise changes only what it is sent, and a field left out keeps its
	 * value on eBay (checked live on 2026-11-02: a ReviseFixedPriceItem with
	 * only the ItemID left all 21 fields compared as they were). So the
	 * revise of an imported listing sends a group only when the product
	 * overrides it, and the condition also when the category goes and the
	 * condition is known - eBay's descriptors belong to a category. Nothing
	 * else of eBay's own is sent: not the category, condition, business
	 * policies, location or handling time the listing has, nor its format.
	 *
	 * @param array  $settings get_export_settings().
	 * @param string $group    category, condition, policies, location, format
	 *                         or shop_category (3.33.0), which no product
	 *                         overrides: only a push's relist of an imported
	 *                         auction sets it.
	 * @param bool   $revise   Whether the item goes to a Revise call.
	 * @return bool
	 */
	public static function sends( array $settings, $group, $revise ) {
		if ( self::sends_all( $settings, $revise ) ) {
			return true;
		}

		$source = (string) ( $settings['_source'][ $group ] ?? 'default' );
		if ( 'override' === $source ) {
			return true;
		}

		if ( 'condition' === $group ) {
			return 'default' !== $source && self::sends( $settings, 'category', $revise );
		}

		return false;
	}

	/**
	 * Settle, before a push, Verify or Check with eBay builds anything, what
	 * an eBay Motors listing needs (3.28.9): the category's tree where it was
	 * not known (TCGiant_Sync_Motors::resolve() - nothing asked of eBay for
	 * a category known either way, and for an ordinary one at most the item
	 * specifics the push reads anyway), the branch of a Motors category that
	 * will be sent, the site the call goes to (_request_site), and, when it
	 * is eBay Motors and a condition is sent, the conditions eBay takes in the
	 * category (_motors_conditions, or _motors_conditions_failed). What is
	 * wrong is refused by validate_export_settings(), from these. A revise's
	 * site is the listing's (TCGiant_Sync_Motors::request_site()), so a
	 * category is asked about only when it is sent.
	 *
	 * Nothing for a shop not on eBay US: the settings come back as they went.
	 *
	 * @param array $settings    get_export_settings().
	 * @param bool  $new_listing A new listing or Verify, not a revise.
	 * @return array
	 */
	public function settle_motors( array $settings, $new_listing ) {
		if ( empty( $settings['_motors_applies'] ) ) {
			return $settings;
		}

		$revise        = ! $new_listing;
		$send_category = self::sends( $settings, 'category', $revise );
		$category_id   = (string) ( $settings['category_id'] ?? '' );
		$tree          = (string) ( $settings['category_tree'] ?? '' );

		// The tree, where the category is sent: a new listing's, or one a
		// revise sends.
		$asks = $new_listing || $send_category;
		if ( '' !== $category_id && $asks && ( 'unknown' === $tree || ( TCGiant_Sync_Motors::TREE === $tree && '' === (string) ( $settings['_motors_branch'] ?? '' ) ) ) ) {
			$found                      = TCGiant_Sync_Motors::resolve( $category_id );
			$settings['category_tree']  = $found['tree'];
			$settings['_motors_branch'] = $found['branch'];
			if ( '' !== $found['wait'] ) {
				$settings['_motors_wait'] = $found['wait'];
			}
			if ( '' !== $found['said'] ) {
				TCGiant_Sync_Logger::log( $found['said'], TCGiant_Sync_Motors::TREE === $found['tree'] && '' === $found['wait'] ? 'info' : 'warning' );
			}
		} elseif ( 'unknown' === $tree ) {
			// Not asked about, and it decides nothing here: as before.
			$settings['category_tree'] = '';
		}

		$settings['_request_site'] = TCGiant_Sync_Motors::request_site( $settings, $revise );

		if ( TCGiant_Sync_Motors::SITE === $settings['_request_site'] && self::sends( $settings, 'condition', $revise ) && TCGiant_Sync_Motors::TREE === $settings['category_tree'] && '' !== $category_id
			&& TCGiant_Sync_Motors::BRANCH_PARTS === $settings['_motors_branch'] ) {
			$conditions = TCGiant_Sync_Motors::conditions( $category_id );
			if ( is_wp_error( $conditions ) ) {
				$settings['_motors_conditions_failed'] = $conditions->get_error_message();
			} else {
				$settings['_motors_conditions'] = $conditions['conditions'];
			}
		}

		return $settings;
	}

	/**
	 * Settings judged again with the listing's site as eBay has just given
	 * it (3.28.9): its site and part of eBay Motors, and the tree of its own
	 * category ('live'), as get_export_settings() judges them from a site
	 * recorded (TCGiant_Sync_Motors::listing_site()). Unchanged for no site,
	 * or the one the settings already have.
	 *
	 * @param array  $settings   get_export_settings().
	 * @param int    $product_id Product.
	 * @param string $site       Item.Site from eBay's answer.
	 * @return array
	 */
	private static function on_site_of( array $settings, $product_id, $site ) {
		$site = (string) $site;
		if ( empty( $settings['_motors_applies'] ) || '' === $site || $site === (string) ( $settings['_listing_site'] ?? '' ) ) {
			return $settings;
		}

		$snap                        = TCGiant_Sync_Ebay_Live::snapshot( $product_id );
		$settings['_listing_site']   = $site;
		$settings['_listing_branch'] = TCGiant_Sync_Motors::SITE === $site
			? TCGiant_Sync_Motors::listing_branch( $snap, TCGiant_Sync_Motors::needs_origin( $site, $snap ) ? TCGiant_Sync_Ebay_Live::origin( $product_id, false ) : '' )
			: '';

		return array_merge( $settings, TCGiant_Sync_Motors::category_fields( $settings, $site ) );
	}

	/**
	 * Make a listing call on the site the settings were settled for
	 * (settle_motors()): for a listing on eBay Motors, eBay Motors' site -
	 * a revise with the X-EBAY-API-SITEID eBay last took one with, tried once
	 * with the other when eBay refuses it for the site
	 * (TCGiant_Sync_Motors::listing_call()); the shop's own otherwise, as
	 * before (3.28.9).
	 *
	 * @param array    $settings Settings settle_motors() returned.
	 * @param callable $call     The call.
	 * @param string   $kind       'revise' for a revise; '' for a new
	 *                             listing or Verify.
	 * @param string   $label      Which listing, for the log.
	 * @param int      $product_id The product whose listing a revise is of,
	 *                             which keeps the site eBay takes it with.
	 * @return mixed What the call returns.
	 */
	public static function on_listing_site( array $settings, callable $call, $kind = '', $label = '', $product_id = 0 ) {
		if ( TCGiant_Sync_Motors::SITE !== (string) ( $settings['_request_site'] ?? '' ) ) {
			return $call();
		}

		return TCGiant_Sync_Motors::listing_call( $kind, $call, $label, $product_id, (string) ( $settings['category_id'] ?? '' ) );
	}

	/**
	 * The item specifics eBay defines for the settings' category, from the
	 * tree of the site the listing goes to (3.28.9): eBay Motors' 100 for one
	 * there, the marketplace's otherwise, as before.
	 *
	 * @param array $settings Merged export settings.
	 * @return array|WP_Error
	 */
	private static function category_aspects( array $settings ) {
		$category_id = (string) ( $settings['category_id'] ?? '' );
		if ( TCGiant_Sync_Motors::SITE === (string) ( $settings['_request_site'] ?? '' ) || ( ! isset( $settings['_request_site'] ) && TCGiant_Sync_Motors::TREE === (string) ( $settings['category_tree'] ?? '' ) ) ) {
			return TCGiant_Sync_API::instance()->get_category_aspects_in_tree( $category_id, TCGiant_Sync_Motors::TREE );
		}

		return TCGiant_Sync_API::instance()->get_category_aspects( $category_id );
	}

	/**
	 * When eBay refused a new listing, or its Verify, only for a missing UPC,
	 * EAN or ISBN (TCGiant_Sync_Identifiers::refused_for(), 3.30.3 fix round
	 * 1): eBay's word is kept for the category on the listing's site a week
	 * (TCGiant_Sync_Identifiers::learn()), and the item built again, which
	 * now sends eBay's "Does not apply" for what eBay named where the product
	 * has none - when the shop's setting or the product's own choice says so.
	 *
	 * Asked once, right after the build that was refused, so a push sends
	 * the item once more at most. Nothing again for any other refusal, nor
	 * where the build adds nothing (the product has an identifier of its
	 * own, or "Does not apply" went already): eBay's answer stands. With the
	 * setting off and the product not ticked, the push's own refusal before
	 * eBay (TCGiant_Sync_Identifiers::plan()) is given instead of eBay's, as
	 * the next push in the category will give it.
	 *
	 * @param WC_Product $product  The product.
	 * @param array      $settings The settings the refused item was built with.
	 * @param mixed      $response eBay's answer to it.
	 * @return string|WP_Error|null The item to send again (inside <Item>), the
	 *                              refusal to give instead, or null.
	 */
	public function identifier_resend( WC_Product $product, array $settings, $response ) {
		$types = TCGiant_Sync_Identifiers::refused_for( $response );
		if ( ! $types ) {
			// eBay named a missing identifier beside another error: not sent
			// again, and said with each error's severity and code (fix round
			// 2), so a live test shows what eBay's answer held.
			if ( TCGiant_Sync_Identifiers::mentions_missing( $response ) ) {
				TCGiant_Sync_Logger::log( sprintf(
					'%1$s: eBay refused WC #%2$d (%3$s), and not only for a missing UPC, EAN or ISBN, so it was not sent again.',
					$this->build_for,
					$product->get_id(),
					TCGiant_Sync_Identifiers::errors_said( $response )
				) );
			}
			return null;
		}
		$before = (array) ( $this->last_identifiers['unavailable']['types'] ?? array() );
		TCGiant_Sync_Identifiers::learn( TCGiant_Sync_Identifiers::lookup_site( $settings ), (string) ( $settings['category_id'] ?? '' ), $types );

		$item_xml = $this->build_item_xml( $product, $settings );
		$refused  = $this->description_too_long();
		if ( $refused ) {
			return $refused;
		}
		$now   = (array) ( $this->last_identifiers['unavailable'] ?? array() );
		$added = array_values( array_diff( array_intersect( $types, (array) ( $now['types'] ?? array() ) ), $before ) );
		if ( ! $added ) {
			return null;
		}

		TCGiant_Sync_Logger::log( sprintf(
			'%1$s: eBay refused WC #%2$d for a missing %3$s (%5$s), so it was sent once more with eBay\'s own "%4$s" for it.',
			$this->build_for,
			$product->get_id(),
			implode( ' and ', $added ),
			(string) ( $now['text'] ?? '' ),
			TCGiant_Sync_Identifiers::errors_said( $response )
		) );

		return $item_xml;
	}

	/**
	 * Which of category_aspects()' answers a settings array asks for: the
	 * site the listing goes to, the category's tree, and the category.
	 *
	 * @param array $settings Merged export settings.
	 * @return string
	 */
	private static function aspects_key( array $settings ) {
		return (string) ( $settings['_request_site'] ?? '' ) . '|' . (string) ( $settings['category_tree'] ?? '' ) . '|' . (string) ( $settings['category_id'] ?? '' );
	}

	/**
	 * The category's item specifics for its product identifiers' requirement
	 * (3.30.3): as this push read them already, or read now.
	 *
	 * @param array $settings Merged export settings.
	 * @return array|WP_Error
	 */
	private function aspects_for_identifiers( array $settings ) {
		$key = self::aspects_key( $settings );
		if ( ! array_key_exists( $key, $this->aspects_read ) ) {
			$this->aspects_read[ $key ] = self::category_aspects( $settings );
		}
		return $this->aspects_read[ $key ];
	}

	/**
	 * Say, once a build, what a product's identifiers came to (3.30.3): eBay's
	 * "Does not apply" sent for one its category requires, and a value that
	 * is no UPC, EAN or ISBN by its digits, which is not sent; and, once a
	 * product, a 14-digit GTIN, which is not sent either (fix round 2).
	 *
	 * @param WC_Product $product     The product.
	 * @param array      $settings    Merged export settings.
	 * @param array      $identifiers TCGiant_Sync_Identifiers::plan()'s.
	 */
	private function say_identifiers( WC_Product $product, array $settings, array $identifiers ) {
		$id = $product->get_id();
		if ( $identifiers['unavailable'] && empty( $this->card_said[ 'gtin:' . $id ] ) ) {
			$this->card_said[ 'gtin:' . $id ] = true;
			$slots = (array) ( $identifiers['unavailable']['slots'] ?? array() );
			TCGiant_Sync_Logger::log( sprintf(
				'%1$s: %2$s no UPC, EAN or ISBN, and eBay requires %3$s in category %4$s, so eBay\'s own "%5$s" was sent for it.',
				$this->build_for,
				$slots ? sprintf( 'variation%1$s #%2$s of WC #%3$d %4$s', count( $slots ) > 1 ? 's' : '', implode( ', #', $slots ), $id, count( $slots ) > 1 ? 'have' : 'has' ) : sprintf( 'WC #%d has', $id ),
				implode( ' and ', (array) $identifiers['unavailable']['types'] ),
				(string) ( $settings['category_id'] ?? '' ),
				(string) $identifiers['unavailable']['text']
			) );
		}
		// A 14-digit GTIN, none of eBay's types: not sent, and the product
		// taken as having none (fix round 2). Said once a product, a month.
		foreach ( (array) ( $identifiers['gtin14'] ?? array() ) as $slot => $value ) {
			if ( ! TCGiant_Sync_Identifiers::gtin14_unsaid( $slot ? (int) $slot : $id, (string) $value ) ) {
				continue;
			}
			TCGiant_Sync_Logger::warning( sprintf(
				'%1$s: the GTIN "%2$s" of %3$s has 14 digits, which is none of eBay\'s UPC, EAN or ISBN, so it is not sent and the product is taken as having none: enter its 12-digit UPC or 13-digit EAN under Product Identifier on the product\'s eBay tab.',
				$this->build_for,
				$value,
				$slot ? sprintf( 'variation #%1$d of WC #%2$d', $slot, $id ) : sprintf( 'WC #%d', $id )
			) );
		}
		foreach ( (array) $identifiers['unread'] as $slot => $value ) {
			if ( ! empty( $this->card_said[ 'gtin-unread:' . $id . ':' . $slot ] ) ) {
				continue;
			}
			$this->card_said[ 'gtin-unread:' . $id . ':' . $slot ] = true;
			TCGiant_Sync_Logger::warning( sprintf(
				'%1$s: the product identifier "%2$s" of %3$s is not a UPC, EAN or ISBN by its digits, so it was not sent to eBay: choose which it is under Product Identifier on the product\'s eBay tab.',
				$this->build_for,
				$value,
				$slot ? sprintf( 'variation #%1$d of WC #%2$d', $slot, $id ) : sprintf( 'WC #%d', $id )
			) );
		}
	}

	/**
	 * What is wrong with the category and condition an imported listing
	 * would have after its revise (3.28.8), when the revise sends either:
	 * the one sent, and eBay's own for the other, which eBay keeps. The pair
	 * is judged as a new listing's is - a coin parent sent, card details
	 * outside the three card categories, and those three with no card
	 * condition - and a half the plugin has not read is not guessed at with
	 * the shop's default: the push is refused, saying what to do. None for
	 * any other push.
	 *
	 * @param array $settings get_export_settings().
	 * @return array<string,string> 'category' or 'condition' => why, or none.
	 */
	public static function revise_pair_problems( array $settings ) {
		$send_category  = self::sends( $settings, 'category', true );
		$send_condition = self::sends( $settings, 'condition', true );
		if ( self::sends_all( $settings, true ) || ( ! $send_category && ! $send_condition ) ) {
			return array();
		}

		// A half not read yet is read by the push first, with one GetItem
		// (live_unknown_groups()), and judged then; refused only when that
		// read failed. A listing read whole that has no condition on eBay
		// takes the category alone, for eBay to judge.
		$pending = empty( $settings['_live_read'] ) && empty( $settings['_live_read_failed'] );
		if ( ! $send_category && 'live' !== ( $settings['_source']['category'] ?? '' ) ) {
			return $pending ? array() : array( 'category' => __( 'the plugin has not read which category this listing is in on eBay, so the condition set on this product cannot be checked against it: run Fetch Inventory so the listing is read, or choose its category with Browse eBay Categories', 'tcgiant-sync' ) );
		}
		if ( ! $send_condition ) {
			return ( $pending || ! empty( $settings['_live_read'] ) ) ? array() : array( 'condition' => __( 'the plugin has not read this listing\'s condition on eBay, and the category set on this product needs one it takes: set the whole condition on the product\'s eBay tab (Item Type, Graded or Ungraded, and the grade or the condition), or run Fetch Inventory so the listing is read', 'tcgiant-sync' ) );
		}

		// The category a revise sends keeps a retired ID (keep_listing_category()).
		$pair     = self::keep_listing_category( $settings );
		$category = (string) ( $pair['category_id'] ?? '' );

		$parent = $send_category ? TCGiant_Sync_Catalog::coin_parent_problem( $category ) : '';
		if ( '' !== $parent ) {
			return array( 'category' => $parent );
		}

		$card = self::card_category_problem( $pair );
		if ( '' !== $card ) {
			return array( 'category' => $card );
		}

		if ( in_array( $category, self::DESCRIPTOR_CATEGORIES_TCG, true ) && TCGiant_Sync_Catalog::card_leaves_verified() && ! self::takes_card_descriptors( $pair ) ) {
			return array( 'condition' => sprintf(
				/* translators: 1: category ID, 2: its name */
				__( 'eBay takes only a trading card\'s condition, Graded or Ungraded, in %1$s %2$s, and this listing\'s is not one: set Item Type to Trading Cards and the card\'s condition on the product\'s eBay tab, or choose another category', 'tcgiant-sync' ),
				$category,
				TCGiant_Sync_Catalog::CARD_CATEGORY_NAMES[ $category ] ?? ''
			) );
		}

		return array();
	}

	/**
	 * Why an imported listing's revise cannot send its business policies, if
	 * it cannot (3.28.8): it sends them only for a policy of the product's
	 * own, eBay takes the three together ("exactly one" of each, its
	 * reference says of SellerProfiles), and the plugin has not read the
	 * listing's own for the others. The shop's default is never sent in their
	 * place. '' for any other push.
	 *
	 * @param array $settings get_export_settings().
	 * @return string
	 */
	public static function policies_unknown_problem( array $settings ) {
		$unknown = (array) ( $settings['_policies_unknown'] ?? array() );
		if ( ! $unknown || self::sends_all( $settings, true ) || ! self::sends( $settings, 'policies', true ) ) {
			return '';
		}
		// Not read yet: the push reads them first (live_unknown_groups()).
		// Read whole, a listing with none is revised without them
		// (get_export_settings(), _policies_ignored), so only a read that
		// failed is refused.
		if ( empty( $settings['_live_read_failed'] ) ) {
			return '';
		}

		$names = array(
			'fulfillment_policy_id' => __( 'shipping', 'tcgiant-sync' ),
			'return_policy_id'      => __( 'return', 'tcgiant-sync' ),
			'payment_policy_id'     => __( 'payment', 'tcgiant-sync' ),
		);
		$which = array();
		foreach ( $unknown as $key ) {
			$which[] = $names[ $key ] ?? $key;
		}

		return sprintf(
			1 === count( $which )
				/* translators: %s: "return" */
				? __( 'the plugin has not read this listing\'s %s policy on eBay, and eBay changes a listing\'s business policies only with all three sent: run Fetch Inventory so the listing is read, or clear this product\'s own shipping policy to leave its policies as they are', 'tcgiant-sync' )
				/* translators: %s: "return and payment" */
				: __( 'the plugin has not read this listing\'s %s policies on eBay, and eBay changes a listing\'s business policies only with all three sent: run Fetch Inventory so the listing is read, or clear this product\'s own shipping policy to leave its policies as they are', 'tcgiant-sync' ),
			implode( ' and ', $which )
		);
	}

	/**
	 * The groups an imported listing's revise sends that need a value of
	 * eBay's the plugin has not read (3.28.8): the category, when only the
	 * condition is sent; the condition, when the category is; the business
	 * policies, when the product sets one of its own and the others are not
	 * known; and 'origin', when who made the listing is not known
	 * (_origin_unknown), whatever the Update sends. The push reads the
	 * listing once with GetItem before it decides (do_push()); once a read
	 * is recorded none of the first three is asked for again for that
	 * listing, and once the origin is judged and kept, not that. None for a
	 * push that sends none of them - a price, quantity, title or description
	 * change of a listing whose origin is known - and for a product the
	 * plugin pushed.
	 *
	 * @param array $settings get_export_settings().
	 * @return string[] Of category, condition, policies and origin.
	 */
	public static function live_unknown_groups( array $settings ) {
		if ( self::sends_all( $settings, true ) ) {
			return array();
		}

		$groups = array();
		if ( empty( $settings['_live_read'] ) ) {
			$send_category  = self::sends( $settings, 'category', true );
			$send_condition = self::sends( $settings, 'condition', true );
			if ( $send_condition && ! $send_category && 'live' !== ( $settings['_source']['category'] ?? '' ) ) {
				$groups[] = 'category';
			}
			if ( ( $send_category && ! $send_condition ) || ! empty( $settings['_condition_partial'] ) ) {
				$groups[] = 'condition';
			}
			if ( ! empty( $settings['_policies_unknown'] ) && self::sends( $settings, 'policies', true ) ) {
				$groups[] = 'policies';
			}
		}
		// Who made the listing, where nothing the product holds tells
		// (TCGiant_Sync_Ebay_Live::UNKNOWN): read for when it started,
		// whatever else is known, and judged by it (learn_origin()).
		if ( ! empty( $settings['_origin_unknown'] ) ) {
			$groups[] = 'origin';
		}

		return $groups;
	}

	/**
	 * Whether a push of this product is refused before any call for a reason
	 * no read of eBay's could change (3.28.8): a staging copy, which sends
	 * nothing; nothing in stock to sell; another product claiming the same
	 * listing; a format change eBay will not make to a live listing. The
	 * read of an unread value (live_unknown_groups()) is not made then, and
	 * do_push()'s own checks refuse it, at no call, as before.
	 *
	 * @param WC_Product $product  Product being pushed.
	 * @param array      $settings Its settings, for the format it goes as.
	 * @return bool
	 */
	private function refused_without_a_read( WC_Product $product, array $settings = array() ) {
		if ( class_exists( 'TCGiant_Sync_Environment' ) && null !== TCGiant_Sync_Environment::write_block() ) {
			return true;
		}
		if ( $this->buffer_leaves_nothing( $product, $settings ) ) {
			return true;
		}
		if ( TCGiant_Sync_Listing_Link::find_products_sharing_item_id( $product->get_id(), (string) $product->get_meta( '_ebay_item_id' ) ) ) {
			return true;
		}

		$live_format   = (string) $product->get_meta( '_ebay_listing_type' );
		$wanted_format = (string) $product->get_meta( '_ebay_export_listing_type' );

		return ! $product->is_type( 'variable' ) && 'Active' === (string) $product->get_meta( '_ebay_listing_status' )
			&& '' !== $live_format && '' !== $wanted_format && $live_format !== $wanted_format;
	}

	/**
	 * Whether the push's read of this listing failed within the hour
	 * (3.28.8): it is not read again until then (read_listing_first()), and
	 * the eBay tab says what the push does meanwhile.
	 *
	 * @param string $item_id eBay item ID.
	 * @return bool
	 */
	public static function read_held( $item_id ) {
		$item_id = (string) $item_id;

		return '' !== $item_id && (bool) get_transient( self::READ_BACKOFF . $item_id );
	}

	/**
	 * Whether an imported listing's revise still goes when the read it waits
	 * on fails, or is held for the hour (3.28.8): only when nothing it sends
	 * is refused for want of the read - that is, when the read was for a
	 * partial condition of the product's own alone, which is then left out
	 * (get_export_settings(), _condition_partial). The category or condition
	 * pair, and the business policies, are refused instead
	 * (revise_pair_problems(), policies_unknown_problem()).
	 *
	 * @param array $settings get_export_settings(), before the read.
	 * @return bool
	 */
	public static function goes_without_read( array $settings ) {
		$settings['_live_read_failed'] = true;

		return ! self::revise_pair_problems( $settings ) && '' === self::policies_unknown_problem( $settings );
	}

	/**
	 * Whether a listing eBay gave has ended: its ListingStatus is there and
	 * is not Active.
	 *
	 * @param array $item GetItem's Item.
	 * @return bool
	 */
	private static function read_says_ended( array $item ) {
		$status = TCGiant_Sync_API::scalar_value( $item['SellingStatus']['ListingStatus'] ?? '' );

		return '' !== $status && 'Active' !== $status;
	}

	/**
	 * The push's one read of an imported listing whose values it needs and
	 * has not read (3.28.8, live_unknown_groups()): GetItem, recorded whole
	 * (TCGiant_Sync_Ebay_Live::record_read()). A listing still live has its
	 * site recorded, as the import records it, and is revised on whatever
	 * site, as 3.28.6 revised it; an ended one's site is left to do_push()'s
	 * ended path, which brings its sales in first and then holds it to the
	 * site rule, as when a revise is refused as ended and the listing then
	 * read. A read that fails is not tried again for that listing within the
	 * hour (transient tcgiant_sync_live_read_failed_<ItemID>, read_held()).
	 * Where that refuses the Update the log says so now; where it goes on
	 * without the product's partial condition (goes_without_read()), it is
	 * said once eBay has taken the rest (say_condition_unread()).
	 *
	 * @param WC_Product $product  Product being pushed.
	 * @param string[]   $unread   What has not been read, for the log.
	 * @param array      $settings get_export_settings(), before the read.
	 * @return array|null The listing as eBay gave it; null when it could not
	 *                    be read.
	 */
	private function read_listing_first( WC_Product $product, array $unread, array $settings ) {
		$item_id = (string) $product->get_meta( '_ebay_item_id' );
		$backoff = self::READ_BACKOFF . $item_id;
		$goes    = self::goes_without_read( $settings );
		if ( get_transient( $backoff ) ) {
			if ( $goes ) {
				$this->read_missed = array( 'why' => '', 'unread' => $unread );
			} else {
				TCGiant_Sync_Logger::warning( sprintf(
					'Push: eBay listing %1$s of WC #%2$d could not be read in the last hour, so its %3$s could not be checked, and the Update was not sent. It is read again after the hour.',
					$item_id,
					$product->get_id(),
					self::unread_words( $unread )
				) );
			}
			return null;
		}

		$answer = TCGiant_Sync_API::instance()->get_item( $item_id );
		if ( is_wp_error( $answer ) || empty( $answer['Item'] ) || ! TCGiant_Sync_Ebay_Live::record_read( $product->get_id(), $answer['Item'] ) ) {
			set_transient( $backoff, 1, 3600 );
			$why = is_wp_error( $answer ) ? $answer->get_error_message() : 'no answer';
			if ( $goes ) {
				$this->read_missed = array( 'why' => $why, 'unread' => $unread );
			} else {
				TCGiant_Sync_Logger::warning( sprintf(
					'Push: could not read eBay listing %1$s of WC #%2$d (%3$s), so its %4$s could not be checked, and the Update was not sent.',
					$item_id,
					$product->get_id(),
					$why,
					self::unread_words( $unread )
				) );
			}
			return null;
		}

		TCGiant_Sync_Logger::log( sprintf(
			'Push: read eBay listing %1$s of WC #%2$d first, as its %3$s had not been read, so its own values decide what the Update sends.',
			$item_id,
			$product->get_id(),
			self::unread_words( $unread )
		) );

		// Who made it, where nothing the product held could tell (3.28.8):
		// judged by when the listing started, and kept, before anything is
		// built - so a listing the shop pushed is sent the shop's defaults
		// as before, and one imported only what the product sets.
		if ( in_array( 'origin', $unread, true ) ) {
			$told   = false;
			$origin = TCGiant_Sync_Ebay_Live::learn_origin( $product->get_id(), $answer['Item'], $told );
			$start  = (string) get_post_meta( $product->get_id(), '_ebay_start_time', true );
			$start  = '' !== $start ? 'started ' . $start : 'no start time given';
			if ( $told ) {
				TCGiant_Sync_Logger::log( sprintf(
					'Push: eBay listing %1$s of WC #%2$d (%3$s) is kept as %4$s.',
					$item_id,
					$product->get_id(),
					$start,
					'import' === $origin ? 'imported from eBay: its Updates leave the listing\'s own values as they are' : 'pushed from WooCommerce: its Updates send the shop\'s defaults'
				) );
			} elseif ( 'import' === $origin ) {
				// Read, and still nothing to tell by - a relist, a product
				// with no date of its own: kept as imported, which sends
				// nothing of the shop's, and not read again for it.
				TCGiant_Sync_Logger::log( sprintf(
					'Push: neither WC #%2$d nor eBay listing %1$s (%3$s) shows who made the listing - a relist, say, or a product with no date of its own - so it is kept as imported from eBay: its Updates leave the listing\'s own values as they are. Tick "Send my shop defaults" on its eBay tab if they should be sent the shop\'s defaults.',
					$item_id,
					$product->get_id(),
					$start
				) );
			}
		}

		if ( ! self::read_says_ended( $answer['Item'] ) ) {
			TCGiant_Sync_Sites::record_site( $product->get_id(), TCGiant_Sync_Sites::site_of( $answer['Item'] ) );
		}

		return $answer['Item'];
	}

	/**
	 * Say, once eBay has accepted a revise, what went without the read of
	 * the listing that failed, or was held for the hour (3.28.8,
	 * read_listing_first()): the product's partial condition, not sent; and
	 * where who made the listing was not known, that the Update went as an
	 * imported listing's.
	 *
	 * @param int    $product_id Product.
	 * @param string $item_id    The listing revised.
	 * @return void
	 */
	private function say_read_missed( $product_id, $item_id ) {
		if ( null === $this->read_missed ) {
			return;
		}

		$why    = (string) $this->read_missed['why'];
		$unread = (array) $this->read_missed['unread'];
		if ( in_array( 'condition', $unread, true ) ) {
			TCGiant_Sync_Logger::warning( '' === $why
				? sprintf(
					'Push: could not read eBay\'s condition for listing %1$s of WC #%2$d in the last hour, so the product\'s partial condition was not sent; the rest of the Update went. The listing is read again after the hour.',
					$item_id,
					(int) $product_id
				)
				: sprintf(
					'Push: could not read eBay\'s condition for listing %1$s of WC #%2$d (%3$s), so the product\'s partial condition was not sent; the rest of the Update went. The listing is read again after the hour.',
					$item_id,
					(int) $product_id,
					$why
				) );
		}
		// The site of a listing that had not said it (3.28.9): the Update
		// went with the shop's own, as before.
		if ( in_array( 'site', $unread, true ) ) {
			TCGiant_Sync_Logger::warning( sprintf(
				'Push: could not read eBay listing %1$s of WC #%2$d %3$s, so which eBay site it is on is not known: the Update went with the shop\'s own site, as before 3.28.9. The listing is read again after the hour.',
				$item_id,
				(int) $product_id,
				'' === $why ? 'in the last hour' : '(' . $why . ')'
			) );
		}
		if ( in_array( 'origin', $unread, true ) ) {
			TCGiant_Sync_Logger::warning( '' === $why
				? sprintf(
					'Push: could not read when eBay listing %1$s of WC #%2$d started, in the last hour, so who made it is not known yet: the Update went as for an imported listing, with only what this product sets of its own. The listing is read again at an Update after the hour.',
					$item_id,
					(int) $product_id
				)
				: sprintf(
					'Push: could not read when eBay listing %1$s of WC #%2$d started (%3$s), so who made it is not known yet: the Update went as for an imported listing, with only what this product sets of its own. The listing is read again at an Update after the hour.',
					$item_id,
					(int) $product_id,
					$why
				) );
		}
	}

	/**
	 * What has not been read, for the log: the groups, the origin said as
	 * the listing's start time.
	 *
	 * @param string[] $unread live_unknown_groups().
	 * @return string
	 */
	private static function unread_words( array $unread ) {
		return implode( ', ', str_replace( 'origin', 'start time', $unread ) );
	}

	/**
	 * Say, once eBay has accepted a revise, that the product's own shipping
	 * policy was not applied to a listing that does not use business
	 * policies, or has only some of them (the ruling on Q11).
	 *
	 * @param int    $product_id Product.
	 * @param array  $settings   get_export_settings().
	 * @param string $item_id    The listing revised.
	 * @return void
	 */
	private static function say_policies_ignored( $product_id, array $settings, $item_id ) {
		if ( ! isset( $settings['_policies_ignored'] ) || ! is_array( $settings['_policies_ignored'] ) ) {
			return;
		}

		$names = array( 'fulfillment_policy_id' => 'shipping', 'return_policy_id' => 'return', 'payment_policy_id' => 'payment' );
		$has   = array();
		foreach ( $settings['_policies_ignored'] as $key ) {
			$has[] = $names[ $key ] ?? $key;
		}

		TCGiant_Sync_Logger::warning( $has
			? sprintf(
				'Push: eBay listing %1$s of WC #%2$d has only a %3$s business policy, and eBay changes business policies only all three together, so the product\'s shipping policy was not applied. The Update went without it; the listing\'s policies are as they were on eBay.',
				$item_id,
				(int) $product_id,
				implode( ' and a ', $has )
			)
			: sprintf(
				'Push: eBay listing %1$s of WC #%2$d doesn\'t use business policies, so the product\'s shipping policy was not applied. The Update went without it; the listing\'s shipping and returns are as they were on eBay.',
				$item_id,
				(int) $product_id
			) );
	}

	/**
	 * Validate that the minimum required settings for a push are present.
	 *
	 * @param array $settings    Export settings array.
	 * @param bool  $new_listing Whether a new listing is made (3.28.5): an
	 *                           add, a new listing in place of an ended one,
	 *                           Verify, Check with eBay, Bulk Verify. Only then
	 *                           are a coin parent and card details outside
	 *                           their categories refused; a revise of a live
	 *                           listing sends them as until 3.28.5. A revise
	 *                           of an imported listing is held only to the
	 *                           groups it sends (3.28.8, sends()): one in a
	 *                           shop with no defaults saved goes through.
	 * @return true|WP_Error True on success, WP_Error describing what's missing.
	 */
	public function validate_export_settings( array $settings, $new_listing = true ) {
		$missing = array();

		$send_category  = self::sends( $settings, 'category', ! $new_listing );
		$send_condition = self::sends( $settings, 'condition', ! $new_listing );
		$send_location  = self::sends( $settings, 'location', ! $new_listing );
		$send_policies  = self::sends( $settings, 'policies', ! $new_listing );

		// An imported listing's revise is held to the category and condition
		// the listing will have (revise_pair_problems()). One whose category
		// the plugin has not read is not held to the shop's default, which is
		// not the listing's.
		$pair_problems    = $new_listing ? array() : self::revise_pair_problems( $settings );
		$category_unknown = ! $new_listing && ! $send_category && ! self::sends_all( $settings, true ) && 'live' !== ( $settings['_source']['category'] ?? '' );

		// Check for category-item_type mismatch (set in get_export_settings).
		if ( ( $send_category || $send_condition ) && ! $category_unknown && ! empty( $settings['_category_mismatch'] ) ) {
			if ( 'coins_in_tcg' === $settings['_category_mismatch'] ) {
				$missing[] = __( 'eBay Category — this is a Coins item but the eBay category is set to Trading Cards. Set a Coins leaf category (e.g. "Coins: US > Dollars > Silver Eagles") on this product using Browse eBay Categories in the TCGiant Sync tab', 'tcgiant-sync' );
			} elseif ( 'tcg_in_coins' === $settings['_category_mismatch'] ) {
				$missing[] = __( 'eBay Category — this is a Trading Cards item but the eBay category is set to Coins. Set a TCG leaf category on this product using Browse eBay Categories in the TCGiant Sync tab', 'tcgiant-sync' );
			}
		}

		// A coin parent, which eBay refuses as a listing's category, and card
		// details where eBay does not take them (3.28.5): refused here for a
		// new listing, as the product's eBay tab says it is not ready.
		// Not for an eBay Motors category (3.28.9): those are eBay US's IDs,
		// and Motors has its own problems below.
		$us_tree       = TCGiant_Sync_Motors::TREE !== (string) ( $settings['category_tree'] ?? '' );
		$coin_parent   = $new_listing && $us_tree ? TCGiant_Sync_Catalog::coin_parent_problem( $settings['category_id'] ?? '' ) : '';
		$card_category = $new_listing && $us_tree ? self::card_category_problem( $settings ) : '';
		foreach ( TCGiant_Sync_Motors::problems( $settings, $new_listing ) as $group => $problem ) {
			$missing[] = 'category' === $group
				/* translators: %s: why */
				? sprintf( __( 'eBay Category — %s', 'tcgiant-sync' ), $problem )
				: ( 'condition' === $group
					/* translators: %s: why */
					? sprintf( __( 'Condition — %s', 'tcgiant-sync' ), $problem )
					/* translators: %s: why */
					: sprintf( __( 'Business Policies — %s', 'tcgiant-sync' ), $problem ) );
		}
		if ( '' !== $coin_parent ) {
			/* translators: %s: why */
			$missing[] = sprintf( __( 'eBay Category — %s', 'tcgiant-sync' ), $coin_parent );
		}
		if ( '' !== $card_category ) {
			/* translators: %s: why */
			$missing[] = sprintf( __( 'eBay Category — %s', 'tcgiant-sync' ), $card_category );
		}

		if ( $send_category && empty( $settings['category_id'] ) ) {
			$missing[] = __( 'eBay Category ID (set a default in TCGiant Sync settings)', 'tcgiant-sync' );
		}
		if ( $send_location && empty( $settings['location'] ) ) {
			$missing[] = __( 'Item Location (set city/state in TCGiant Sync settings)', 'tcgiant-sync' );
		}
		if ( $send_location && empty( $settings['postal_code'] ) ) {
			$missing[] = __( 'Postal Code (set ZIP code in TCGiant Sync settings)', 'tcgiant-sync' );
		}
		// An imported listing's own policy beside ones the plugin has not
		// read (3.28.8): refused, never sent with the shop's.
		$policies_problem = $new_listing ? '' : self::policies_unknown_problem( $settings );
		if ( '' !== $policies_problem ) {
			/* translators: %s: why */
			$missing[] = sprintf( __( 'Business Policies — %s', 'tcgiant-sync' ), $policies_problem );
		}
		if ( $send_policies && empty( $settings['fulfillment_policy_id'] ) ) {
			$missing[] = __( 'Fulfillment (Shipping) Policy (fetch policies in TCGiant Sync settings)', 'tcgiant-sync' );
		}
		if ( $send_policies && empty( $settings['return_policy_id'] ) ) {
			$missing[] = __( 'Return Policy (fetch policies in TCGiant Sync settings)', 'tcgiant-sync' );
		}
		if ( $send_policies && empty( $settings['payment_policy_id'] ) ) {
			$missing[] = __( 'Payment Policy (fetch policies in TCGiant Sync settings)', 'tcgiant-sync' );
		}

		foreach ( $pair_problems as $group => $problem ) {
			$missing[] = 'category' === $group
				/* translators: %s: why */
				? sprintf( __( 'eBay Category — %s', 'tcgiant-sync' ), $problem )
				/* translators: %s: why */
				: sprintf( __( 'Condition — %s', 'tcgiant-sync' ), $problem );
		}

		// Validate ConditionDescriptor fields for eligible categories.
		$item_type = $settings['item_type'] ?? '';
		if ( $send_condition && self::is_descriptor_category( $settings['category_id'] ?? '', $item_type ) ) {
			if ( empty( $settings['condition_type'] ) ) {
				$missing[] = __( 'Condition Type (select Graded or Ungraded in TCGiant Sync settings — required for this eBay category)', 'tcgiant-sync' );
			} elseif ( 'graded' === $settings['condition_type'] ) {
				if ( empty( $settings['grader_id'] ) ) {
					$missing[] = __( 'Professional Grader (required for graded items)', 'tcgiant-sync' );
				}
				if ( empty( $settings['grade_value'] ) ) {
					$missing[] = __( 'Grade (required for graded items)', 'tcgiant-sync' );
				}
			} elseif ( 'ungraded' === $settings['condition_type'] ) {
				if ( empty( $settings['ungraded_condition'] ) ) {
					$missing[] = __( 'Ungraded Condition (required for ungraded items in this category)', 'tcgiant-sync' );
				}
			}
		}

		if ( ! empty( $missing ) ) {
			return new WP_Error(
				'missing_export_settings',
				/* translators: %s: comma-separated list of missing settings */
				sprintf( __( 'Cannot push to eBay — missing required settings: %s', 'tcgiant-sync' ), implode( ', ', $missing ) ),
				array( 'missing' => $missing )
			);
		}

		// An imported listing's revise sends no format (3.28.8).
		if ( ! self::sends_all( $settings, ! $new_listing ) ) {
			return true;
		}

		// Validate listing duration compatibility with listing type.
		$listing_type     = $settings['listing_type'] ?? 'FixedPriceItem';
		$listing_duration = $settings['listing_duration'] ?? 'GTC';
		$valid_durations  = TCGiant_Sync_Catalog::DURATIONS_BY_TYPE[ $listing_type ] ?? array( 'GTC' );

		// Fixed price has exactly one duration eBay honours, so there is nothing
		// a seller could have chosen that is worth refusing a push over. Sites
		// that saved 30 Days while the plugin still offered it are already
		// running Good 'Til Cancelled listings on eBay, whatever we recorded, so
		// the builder corrects the value on the way out and this says nothing.
		// Refusing here instead would stop every push on those sites the moment
		// they updated, over a setting that never had any effect.
		if ( 'FixedPriceItem' === $listing_type ) {
			return true;
		}

		if ( ! in_array( $listing_duration, $valid_durations, true ) ) {
			$type_label = TCGiant_Sync_Catalog::LISTING_TYPES[ $listing_type ] ?? $listing_type;
			$valid_labels = array_map( function( $d ) { return TCGiant_Sync_Catalog::LISTING_DURATIONS[ $d ] ?? $d; }, $valid_durations );
			return new WP_Error(
				'invalid_duration',
				sprintf(
					__( 'Invalid listing duration for %1$s listings. Valid options: %2$s', 'tcgiant-sync' ),
					$type_label,
					implode( ', ', $valid_labels )
				)
			);
		}

		return true;
	}

	// -------------------------------------------------------------------------
	// ItemSpecifics Methods
	// -------------------------------------------------------------------------

	/**
	 * Build <ItemSpecifics> XML for the listing.
	 *
	 * eBay Coins categories require item specifics like "Certification" (grader name)
	 * in addition to the structured ConditionDescriptors. Returns empty string for
	 * non-coin categories or if no relevant data is available.
	 *
	 * @param array $settings Merged export settings.
	 * @return string XML string or empty.
	 */
	/**
	 * eBay limits on item specifics.
	 */
	const MAX_SPECIFICS      = 30;
	const MAX_SPECIFIC_NAME  = 40;
	const MAX_SPECIFIC_VALUE = 65;

	/**
	 * What "Show eBay's condition on products" (3.50.0) wrote on a product:
	 * 'wrote', the attributes it wrote and keeps up to date, by name
	 * ("Condition", "Condition Notes"), and 'said', the names it left to the
	 * listing's own item specific or the shop's own attribute, said once in
	 * the product's sync log (TCGiant_Sync_Mapper::
	 * write_condition_attributes()); and 'condition_id', while it keeps
	 * "Condition", the ConditionID that was named from - a page without a
	 * card's descriptors leaves a grade only of that one (fix round 3). Kept
	 * when the setting is turned off.
	 */
	const CONDITION_ATTRS_META = '_tcgiant_condition_attrs';

	/**
	 * The attributes "Show eBay's condition on products" wrote on a product
	 * (3.50.0), by name in lower case: none for almost every product.
	 *
	 * @param WC_Product $product Product.
	 * @return array<string,bool> Lower-case name => true.
	 */
	public static function condition_attribute_names( $product ) {
		$marker = is_object( $product ) && method_exists( $product, 'get_meta' ) ? $product->get_meta( self::CONDITION_ATTRS_META ) : null;
		$names  = array();
		foreach ( is_array( $marker ) && is_array( $marker['wrote'] ?? null ) ? array_keys( $marker['wrote'] ) : array() as $name ) {
			$names[ strtolower( trim( (string) $name ) ) ] = true;
		}
		return $names;
	}

	/**
	 * Whether an attribute is one "Show eBay's condition on products" wrote
	 * (3.50.0): eBay's own condition, never sent back to it - not as an item
	 * specific, nor in a description or a template, nor in the content hash,
	 * so a push, a Verify, a relist and a render are as they would be
	 * without it. By the product's record of what it wrote, never by the
	 * setting: one written before the setting was turned off stays out. A
	 * custom attribute by its name, in any case; a global one only as the
	 * one this plugin made filterable of it (TCGiant_Sync_Filterable::
	 * as_custom()); a variation's never.
	 *
	 * @param WC_Product              $product   Product.
	 * @param mixed                   $attribute One of its attributes.
	 * @param array<string,bool>|null $names     condition_attribute_names(), when already read.
	 * @return bool
	 */
	public static function is_condition_attribute( $product, $attribute, $names = null ) {
		$names = null === $names ? self::condition_attribute_names( $product ) : $names;
		if ( ! $names || ! $attribute instanceof WC_Product_Attribute || $attribute->get_variation() ) {
			return false;
		}
		if ( $attribute->is_taxonomy() ) {
			$was = class_exists( 'TCGiant_Sync_Filterable' ) ? TCGiant_Sync_Filterable::as_custom( $product, $attribute ) : null;
			if ( null === $was ) {
				return false;
			}
			$name = $was['name'];
		} else {
			$name = $attribute->get_name();
		}
		return isset( $names[ strtolower( trim( (string) $name ) ) ] );
	}

	/**
	 * How many of eBay's suggested values for one aspect to offer as choices.
	 * Some categories publish hundreds; a dropdown that long is no help, and the
	 * whole list would travel to the browser on every check.
	 */
	const MAX_ASPECT_CHOICES = 60;

	/**
	 * Collect item specifics from a product's WooCommerce attributes.
	 *
	 * The importer maps eBay item specifics into product attributes, but until
	 * now nothing mapped them back on push — so listings created from
	 * WooCommerce went up with almost no item specifics, which eBay penalises
	 * in search and, for required aspects, rejects outright.
	 *
	 * @param WC_Product $product Product being listed.
	 * @return array<string,string> Name => value.
	 */
	private function collect_attribute_specifics( WC_Product $product ) {
		$specifics = array();
		$condition = self::condition_attribute_names( $product );

		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute ) {
				continue;
			}

			// eBay's own condition, shown on the product (3.50.0): never
			// sent back as an item specific.
			if ( $condition && self::is_condition_attribute( $product, $attribute, $condition ) ) {
				continue;
			}

			// Variation axes are described per-variation, not as item specifics.
			if ( $attribute->get_variation() ) {
				continue;
			}

			$name = wc_attribute_label( $attribute->get_name(), $product );
			if ( '' === trim( (string) $name ) ) {
				continue;
			}

			if ( $attribute->is_taxonomy() ) {
				$values = wc_get_product_terms( $product->get_id(), $attribute->get_name(), array( 'fields' => 'names' ) );
			} else {
				$values = $attribute->get_options();
			}

			$values = array_filter( array_map( 'trim', (array) $values ) );
			if ( empty( $values ) ) {
				continue;
			}

			// eBay accepts repeated names for multi-value aspects, but a single
			// joined value is safer across categories with MULTI disabled.
			$value = implode( ', ', $values );

			$name  = mb_substr( $name, 0, self::MAX_SPECIFIC_NAME );
			$value = mb_substr( $value, 0, self::MAX_SPECIFIC_VALUE );

			$specifics[ $name ] = $value;
		}

		return $specifics;
	}

	/**
	 * Check a product against the aspects eBay requires for its category.
	 *
	 * Item specifics go whole with every revise, so an imported listing's are
	 * checked against the category it is in on eBay (3.28.8): its settings
	 * carry it. See checks_aspects() for the one that is not checked.
	 *
	 * Not a required UPC, EAN or ISBN (3.30.3): the product identifier sends
	 * it, or eBay's "Does not apply", or the build refuses the push for it
	 * (TCGiant_Sync_Identifiers::plan()); an Update leaves eBay's as it is.
	 *
	 * 3.38.0 fix round 4 (review 4's L-3): an Update's item specifics are
	 * judged as the build sends them - Brand and MPN only where
	 * options_go() lets them go, and a live auction's with the Brand and MPN
	 * it was listed with (judged_specifics()).
	 *
	 * @param WC_Product $product  Product being listed.
	 * @param array      $settings Merged export settings.
	 * @param bool       $revise   Whether the item goes to a Revise call (an
	 *                             Update); false for a new listing and Verify.
	 * @return string[] Names of required aspects with no value. Empty when fine.
	 */
	public function find_missing_required_aspects( WC_Product $product, array $settings, $revise = false ) {
		$category_id = $settings['category_id'] ?? '';
		if ( empty( $category_id ) ) {
			return array();
		}

		$aspects = self::category_aspects( $settings );
		// Kept for the build's identifiers (3.30.3), which ask no second time.
		$this->aspects_read[ self::aspects_key( $settings ) ] = $aspects;
		if ( is_wp_error( $aspects ) || empty( $aspects ) ) {
			// Never block a push because eBay's metadata call failed — that
			// would turn an eBay outage into an inability to list anything.
			return array();
		}

		$provided = array();
		foreach ( $this->judged_specifics( $product, $settings, $revise, $aspects ) as $name => $value ) {
			$provided[ self::normalize_aspect_name( $name ) ] = $value;
		}

		$missing = array();
		foreach ( $aspects as $aspect ) {
			if ( empty( $aspect['required'] ) || empty( $aspect['name'] ) ) {
				continue;
			}
			$key = self::normalize_aspect_name( $aspect['name'] );
			// A UPC, EAN or ISBN is the product identifier's to send, or
			// eBay's "Does not apply", or to refuse for (3.30.3): not an item
			// specific to add as an attribute.
			if ( in_array( $key, array( 'upc', 'ean', 'isbn' ), true ) ) {
				continue;
			}
			if ( ! isset( $provided[ $key ] ) || '' === trim( (string) $provided[ $key ] ) ) {
				$missing[] = $aspect['name'];
			}
		}

		return $missing;
	}

	/**
	 * The item specifics find_missing_required_aspects() judges (3.38.0 fix
	 * round 4, review 4's L-3): those the build sends. A new listing and
	 * Verify: with Brand and MPN, as before. An Update of a product with
	 * them, or whose listing was recorded with them: a live auction's with
	 * the Brand and MPN it was listed with (options_live); another's with
	 * them only alongside a non-empty set (options_go()), and one that sends
	 * no ItemSpecifics at all by the Brand and MPN recorded as on its
	 * listing, which eBay keeps then (fix round 5). Any other product: as
	 * 3.37.0 built them.
	 *
	 * @param WC_Product $product  The product.
	 * @param array      $settings Its settings.
	 * @param bool       $revise   Whether the item goes to a Revise call.
	 * @param array      $aspects  The category's aspects, as read.
	 * @return array<string,string>
	 */
	private function judged_specifics( WC_Product $product, array $settings, $revise, array $aspects ) {
		$listed = $revise ? TCGiant_Sync_Listing_Options::listed( $product->get_id(), (string) $product->get_meta( '_ebay_item_id' ) ) : array();
		$own    = TCGiant_Sync_Listing_Options::has_specifics( $product );
		if ( ! $revise || ( ! $own && ! $listed ) ) {
			return $this->build_specifics_map( $product, $settings );
		}
		$without = $this->build_specifics_map( $product, $settings, false, $aspects );
		if ( $this->revise_is_auction( $product, $settings ) ) {
			return TCGiant_Sync_Listing_Options::resent( $without, $listed );
		}
		$sent = array_column( $this->specifics_sent( $without ), 1 );
		// Fix round 5 (review 5's R5-1, the owner's (a)): an Update that
		// sends no ItemSpecifics at all leaves eBay's whole set as it is, so
		// it is judged by what the record says the listing carries - the
		// Brand and MPN it was listed with. Nothing recorded: the set as it
		// is, 3.37.0's judgement.
		if ( ! $sent ) {
			return TCGiant_Sync_Listing_Options::resent( $without, $listed );
		}
		if ( ! $own || ! TCGiant_Sync_Listing_Options::specifics_go( true, $sent ) ) {
			return $without;
		}
		return $this->build_specifics_map( $product, $settings, true, $aspects );
	}

	/**
	 * Build the full name => value map of item specifics for a product.
	 *
	 * Product attributes first, then the grading/coin fields, which win on a
	 * clash because they are explicitly configured for this listing.
	 *
	 * @param WC_Product          $product  Product being listed.
	 * @param array               $settings Merged export settings.
	 * @param bool                $options  With the product's Brand and MPN
	 *                                      fields (3.38.0,
	 *                                      TCGiant_Sync_Listing_Options::
	 *                                      with_specifics()).
	 * @param array|WP_Error|null $aspects  The category's aspects as already
	 *                                      read, or null: read here when
	 *                                      needed, and given back (fix round 1).
	 * @return array<string,string>
	 */
	private function build_specifics_map( WC_Product $product, array $settings, $options = true, &$aspects = null ) {
		$specifics = array_merge(
			$this->collect_attribute_specifics( $product ),
			$this->collect_configured_specifics( $settings ),
			$this->collect_entered_specifics( $settings )
		);

		$specifics = $this->add_derived_specifics( $specifics, $settings );

		// The product's Brand and MPN fields (3.38.0), in place of any item
		// specific of the same name, before the names are made the
		// category's: named as its aspects name them (fix round 1). Nothing
		// done, and nothing read, when both are empty.
		if ( $options && TCGiant_Sync_Listing_Options::has_specifics( $product ) ) {
			if ( null === $aspects && ! empty( $settings['category_id'] ) ) {
				$aspects = self::category_aspects( $settings );
			}
			$specifics = TCGiant_Sync_Listing_Options::with_specifics( $specifics, $product, is_array( $aspects ) ? $aspects : array() );
		}

		return $this->canonicalize_specific_names( $specifics, $settings, $aspects );
	}

	/**
	 * Whether a build sends Brand and MPN in its item specifics (3.38.0 fix
	 * round 1, TCGiant_Sync_Listing_Options::specifics_go()): a new listing
	 * and Verify do; an Update, pushed or imported, only when the item
	 * specifics 3.37.0 would have sent it are not empty; a push's relist
	 * never (RelistItem sends no item specifics); a live auction's Update
	 * never (fix round 2, options_live: it sends 3.37.0's item specifics
	 * exactly, as it sends none of the other listing options - eBay
	 * refuses changed item specifics once an auction has a bid or is
	 * within 12 hours of its end, and the plugin cannot see bids). Asked
	 * once a build, before its description. A product with neither filled:
	 * true, as nothing changes, and nothing is built or read.
	 *
	 * @param WC_Product $product  The product.
	 * @param array      $settings The build's settings.
	 * @param bool       $revise   Whether the item goes to a Revise call.
	 * @return bool
	 */
	private function options_go( WC_Product $product, array $settings, $revise ) {
		if ( ! TCGiant_Sync_Listing_Options::has_specifics( $product ) ) {
			return true;
		}
		if ( $this->building_relist ) {
			return false;
		}
		if ( $this->options_live ) {
			return false;
		}
		if ( ! $revise ) {
			return true;
		}
		$this->options_without = $this->build_specifics_map( $product, $settings, false, $this->options_aspects );
		return TCGiant_Sync_Listing_Options::specifics_go( true, array_column( $this->specifics_sent( $this->options_without ), 1 ) );
	}

	/**
	 * The format an item goes as, and how a revise treats it, as
	 * build_item_xml() decides it (3.38.0 fix round 2 moved this here from
	 * there, unchanged, for revise_is_auction()): the format; whether the
	 * revise is a live auction's that sends no opening bid or quantity; and
	 * the listing's own recorded format.
	 *
	 * @param WC_Product $product  The product.
	 * @param array      $settings The build's settings.
	 * @param bool       $revise   Whether the item goes to a Revise call.
	 * @return array{0: string, 1: bool, 2: string}
	 */
	private function sent_format( WC_Product $product, array $settings, $revise ) {
		// A live listing's own format, as the import recorded it (3.28.8).
		$live_type       = $revise ? (string) $product->get_meta( '_ebay_listing_type' ) : '';
		$imported_revise = $revise && ! self::sends_all( $settings, true );
		if ( $imported_revise ) {
			// An imported listing is revised as the format it is: a recorded
			// auction as a live auction (decision 16), whose opening bid,
			// quantity and format the revise never sends. One whose format no
			// read recorded is not given an auction's one item by the shop's
			// default format: its quantity is the product's.
			$format       = '' !== $live_type ? $live_type : ( 'override' === ( $settings['_source']['format'] ?? '' ) ? ( $settings['listing_type'] ?? 'FixedPriceItem' ) : 'FixedPriceItem' );
			$live_auction = 'Chinese' === $live_type;
		} else {
			// A product the plugin pushed, and any new listing: by the
			// settings, as 3.28.6 sent it - a pushed auction's revise keeps its
			// price, quantity and format (the owner's ruling on decision 16) -
			// except a listing recorded as fixed-price, which is sent its own
			// quantity whatever the shop's default format (finding 6B). Not
			// when the auction format is the product's own choice: that goes
			// as 3.28.6 sent it.
			$format       = ( '' !== $live_type && 'Chinese' !== $live_type && 'override' !== ( $settings['_source']['format'] ?? '' ) ) ? $live_type : ( $settings['listing_type'] ?? 'FixedPriceItem' );
			$live_auction = false;
		}

		return array( $format, $live_auction, $live_type );
	}

	/**
	 * Stock pushes an Update queued to start eBay's record of sales (3.45.0
	 * fix round 2, review 2's R2-L1; TCGiant_Sync_Inventory::
	 * note_listing_sent()): said in one line - while an export's bulk push
	 * is queued or pushing, counted and said once in its summary
	 * (say_record_pushes()), a product pushed by itself meanwhile counted
	 * with them (review 3's R3-L2, accepted); for any other Update - the
	 * Listings screen's bulk Update's too - for its product,
	 * at once.
	 *
	 * @param int $queued     How many it queued.
	 * @param int $product_id The product pushed.
	 * @return void
	 */
	private static function note_record_pushes( $queued, $product_id ) {
		if ( (int) $queued < 1 ) {
			return;
		}
		$state = self::get_export_state();
		if ( in_array( $state['status'] ?? '', array( 'queued', 'pushing' ), true ) ) {
			update_option( self::RECORD_PUSHES_OPTION, (int) get_option( self::RECORD_PUSHES_OPTION, 0 ) + (int) $queued, false );
			return;
		}
		TCGiant_Sync_Logger::log( sprintf(
			'Update of WC #%d: its stock push was queued to start eBay\'s record of sales for the listing, which "Keep back from eBay" or "Show at most on eBay" sends less than the stock (one call).',
			(int) $product_id
		) );
	}

	/**
	 * A bulk push's count of those stock pushes, said once in its summary
	 * and cleared.
	 *
	 * @return void
	 */
	private static function say_record_pushes() {
		$queued = (int) get_option( self::RECORD_PUSHES_OPTION, 0 );
		if ( $queued < 1 ) {
			return;
		}
		delete_option( self::RECORD_PUSHES_OPTION );
		TCGiant_Sync_Logger::log( sprintf(
			'Export: %d stock push(es) queued to start eBay\'s record of sales, for listings "Keep back from eBay" or "Show at most on eBay" sends less than the stock (one call each).',
			$queued
		) );
	}

	/**
	 * Whether "Keep back from eBay" and "Show at most on eBay" leave nothing
	 * of a product's stock for eBay (3.45.0): a product, not a variable one,
	 * whose stock WooCommerce manages - never one that goes as an auction,
	 * which is always one item (fix round 1, review 1's H1): by the format its
	 * body is sent as, or the live listing's recorded one on an Update
	 * (sent_format(), which reads the product's own format through the push's
	 * settings). A product whose last listing was an auction, listed again as
	 * fixed price, is refused as any other.
	 *
	 * @param WC_Product $product  The product.
	 * @param array      $settings Its settings.
	 * @return bool
	 */
	private function buffer_leaves_nothing( WC_Product $product, array $settings ) {
		if ( $product->is_type( 'variable' ) || ! $product->managing_stock()
			|| (int) TCGiant_Sync_Stock_Buffer::figure( $product, (int) $product->get_stock_quantity() ) >= 1 ) {
			return false;
		}
		list( $format, , $live_type ) = $this->sent_format( $product, $settings, ! self::pushes_new_listing( $product->get_id() ) );
		return 'Chinese' !== $format && 'Chinese' !== $live_type;
	}

	/**
	 * Whether an Update of the product goes to a live auction (3.38.0 fix
	 * round 2): by the format it is sent as, or the listing's recorded one,
	 * as build_item_xml() hands the listing options' plan its 'auction'.
	 * Never a variable product.
	 *
	 * @param WC_Product $product  The product.
	 * @param array      $settings The Update's settings.
	 * @return bool
	 */
	private function revise_is_auction( WC_Product $product, array $settings ) {
		list( $format, , $live_type ) = $this->sent_format( $product, $settings, true );
		return ! $product->is_type( 'variable' ) && ( 'Chinese' === $format || 'Chinese' === $live_type );
	}

	/**
	 * The item specifics a template's table shows (3.38.0 fix round 1): the
	 * ones the item sends. In a build, with Brand and MPN exactly when its
	 * ItemSpecifics carries them (options_go()); outside one - Re-send to
	 * eBay, the template's preview - as the product's next push would: an
	 * Update's rule for a product with a listing (fix round 2: never to a
	 * live auction), a new listing's otherwise. A product with neither
	 * filled: 3.37.0's, built as 3.37.0 built it.
	 *
	 * @param WC_Product $product  The product.
	 * @param array      $settings Its settings.
	 * @return array<string,string>
	 */
	private function template_specifics( WC_Product $product, array $settings ) {
		// A live auction's Update: with the Brand and MPN it was listed with,
		// as its ItemSpecifics carries them (fix round 4). In a build, as the
		// build decided; outside one, as its next Update would.
		$listed = null !== $this->options_specifics
			? ( $this->options_live ? $this->options_listed : array() )
			: TCGiant_Sync_Listing_Options::listed( $product->get_id(), (string) $product->get_meta( '_ebay_item_id' ) );
		if ( $listed && ( null !== $this->options_specifics || $this->revise_is_auction( $product, $settings ) ) ) {
			$aspects = null !== $this->options_specifics ? $this->options_aspects : null;
			return TCGiant_Sync_Listing_Options::resent( $this->build_specifics_map( $product, $settings, false, $aspects ), $listed );
		}
		if ( ! TCGiant_Sync_Listing_Options::has_specifics( $product ) ) {
			return $this->build_specifics_map( $product, $settings );
		}
		if ( null !== $this->options_specifics ) {
			return $this->build_specifics_map( $product, $settings, $this->options_specifics, $this->options_aspects );
		}
		$aspects = null;
		$go      = '' === (string) $product->get_meta( '_ebay_item_id' )
			|| ( ! $this->revise_is_auction( $product, $settings )
				&& TCGiant_Sync_Listing_Options::specifics_go( true, array_column( $this->specifics_sent( $this->build_specifics_map( $product, $settings, false, $aspects ) ), 1 ) ) );
		return $this->build_specifics_map( $product, $settings, $go, $aspects );
	}

	/**
	 * Said once a push (3.38.0 fix round 1): the item specifics Brand and MPN
	 * pushed past eBay's thirty, which the item no longer sends - and an
	 * Update's whole replace takes off the listing.
	 *
	 * @param int   $product_id The product.
	 * @param array $without    The item specifics without the two.
	 * @param array $with       With them.
	 * @param bool  $listed     Whether they are the ones a live auction was
	 *                          listed with, sent again (fix round 4).
	 */
	private function say_specifics_cut( $product_id, array $without, array $with, $listed = false ) {
		$sent = array_column( $this->specifics_sent( $with ), 0 );
		$cut  = array();
		foreach ( $this->specifics_sent( $without ) as $pair ) {
			if ( ! in_array( $pair[0], $sent, true ) && ! TCGiant_Sync_Listing_Options::names_field( 'brand', $pair[0] ) && ! TCGiant_Sync_Listing_Options::names_field( 'mpn', $pair[0] ) ) {
				$cut[] = $pair[0];
			}
		}
		if ( ! $cut || ! empty( $this->card_said[ 'options-cut:' . $product_id ] ) ) {
			return;
		}
		$this->card_said[ 'options-cut:' . $product_id ] = true;
		$values = TCGiant_Sync_Listing_Options::values( (int) $product_id );
		TCGiant_Sync_Logger::warning( sprintf(
			$listed
				// Fix round 4: a live auction's, sent again as listed.
				? '%1$s: WC #%2$d - the Brand and MPN its live auction was listed with go first among its item specifics again, and eBay takes %3$d at most, so these were left out: %4$s.'
				: ( '' !== $values['brand'] . $values['mpn']
				? '%1$s: WC #%2$d - its Brand and MPN fields go first among its item specifics, and eBay takes %3$d at most, so these were left out: %4$s.'
				// Fix round 3: the WooCommerce brand alone.
				: '%1$s: WC #%2$d - its WooCommerce brand goes first among its item specifics as eBay\'s Brand, and eBay takes %3$d at most, so these were left out: %4$s.' ),
			$this->build_for,
			(int) $product_id,
			self::MAX_SPECIFICS,
			implode( ', ', $cut )
		) );
	}

	/**
	 * Said once a push (3.38.0 fix round 4, review 4's L-2): a variable
	 * product whose variations differ by Brand or MPN, where its field, or
	 * its WooCommerce brand, would otherwise have gone among the item's own
	 * item specifics. eBay takes it in each variation, and refuses a name in
	 * both.
	 *
	 * @param WC_Product $product The product.
	 */
	private function say_axis_held( WC_Product $product ) {
		$held = TCGiant_Sync_Listing_Options::axis_held( $product );
		if ( ! $held || ! empty( $this->card_said[ 'options-axis:' . $product->get_id() ] ) ) {
			return;
		}
		$this->card_said[ 'options-axis:' . $product->get_id() ] = true;
		TCGiant_Sync_Logger::log( TCGiant_Sync_Listing_Options::axis_said( $this->build_for, $product->get_id(), $held ) );
	}

	/**
	 * What a build's Brand and MPN come from, for what it says (3.38.0 fix
	 * round 3): 'fields' when the Brand or MPN field is filled; 'woo' when
	 * the product's WooCommerce brand alone would fill in eBay's Brand - the
	 * item specifics without it carry none (built here once a build, and
	 * kept for the build: options_without); '' for nothing of the shop's to
	 * add, a Brand its item specifics carry already.
	 *
	 * @param WC_Product $product  The product.
	 * @param array      $settings The build's settings.
	 * @return string
	 */
	private function options_specifics_kind( WC_Product $product, array $settings ) {
		$values = TCGiant_Sync_Listing_Options::values( $product );
		if ( '' !== $values['brand'] . $values['mpn'] ) {
			return 'fields';
		}
		if ( '' === TCGiant_Sync_Listing_Options::woo_brand( $product ) ) {
			return '';
		}
		$this->options_without = $this->options_without ?? $this->build_specifics_map( $product, $settings, false, $this->options_aspects );
		return '' !== TCGiant_Sync_Listing_Options::fills_brand( $this->options_without, $product ) ? 'woo' : '';
	}

	/**
	 * Said once a push (3.38.0 fix round 3): a product with several
	 * WooCommerce brands that are not one line sends none as eBay's Brand,
	 * where one would have gone - its Brand field empty, its item specifics
	 * carrying no Brand, and going: a new listing, Verify, or an Update
	 * with other item specifics that is not a live auction's. Nothing read
	 * when the setting is off.
	 *
	 * @param WC_Product $product       The product.
	 * @param array      $settings      The build's settings.
	 * @param bool       $revise        Whether the item goes to a Revise call.
	 * @param array      $specifics_map The item specifics the build sends.
	 */
	private function say_woo_brands( WC_Product $product, array $settings, $revise, array $specifics_map ) {
		if ( ! TCGiant_Sync_Listing_Options::woo_brand_on() || ! empty( $this->card_said[ 'woo-brands:' . $product->get_id() ] ) || '' !== TCGiant_Sync_Listing_Options::values( $product )['brand'] ) {
			return;
		}
		$read = TCGiant_Sync_Listing_Options::woo_brand_read( $product );
		if ( ! $read['several'] ) {
			return;
		}
		foreach ( $specifics_map as $name => $value ) {
			if ( TCGiant_Sync_Listing_Options::names_field( 'brand', (string) $name ) && '' !== trim( (string) $value ) ) {
				return;
			}
		}
		if ( $revise && ( $this->revise_is_auction( $product, $settings ) || ! TCGiant_Sync_Listing_Options::specifics_go( true, array_column( $this->specifics_sent( $specifics_map ), 1 ) ) ) ) {
			return;
		}
		$this->card_said[ 'woo-brands:' . $product->get_id() ] = true;
		TCGiant_Sync_Logger::log( TCGiant_Sync_Listing_Options::woo_brands_said( $this->build_for, $product->get_id(), $read['several'] ) );
	}

	/**
	 * eBay's answer to an item built by build_item_xml(), for its listing
	 * options (3.38.0 fix round 1). Taken: a field eBay's answer warns it
	 * dropped is not recorded as sent (TCGiant_Sync_Listing_Options::
	 * accepted()). An Update refused while it was taking a recorded field
	 * off, for that field (10031, 10039): the entry leaves the record, and
	 * the log says so once (refused_take_off()). Nothing for a product with
	 * none, and nothing is sent again.
	 *
	 * @param int    $product_id The product.
	 * @param string $item_id    The listing.
	 * @param mixed  $answer     eBay's answer.
	 */
	private function options_answered( $product_id, $item_id, $answer ) {
		// What the revise left out, now that eBay has answered it - unless
		// the listing has ended (fix round 1).
		$pending               = $this->options_pending;
		$this->options_pending = null;
		if ( $pending && ! self::is_ended_listing_error( $answer ) ) {
			$this->say_options_notes( (int) $pending['id'], $pending['notes'] );
		}

		if ( is_wp_error( $answer ) ) {
			$said = TCGiant_Sync_Listing_Options::refused_take_off( $product_id, $item_id, $this->options_off, $answer, $this->build_for );
			if ( '' !== $said ) {
				TCGiant_Sync_Logger::warning( $said );
			}
			return;
		}
		list( $this->options_sent, $dropped ) = TCGiant_Sync_Listing_Options::accepted( $this->options_sent, $answer );
		if ( $dropped ) {
			TCGiant_Sync_Logger::log( TCGiant_Sync_Listing_Options::dropped_said( $product_id, $item_id, $dropped, $this->build_for ) );
		}
	}

	/**
	 * What a build left out of the listing options, said once a push
	 * (3.38.0).
	 *
	 * @param int      $product_id The product.
	 * @param string[] $notes      TCGiant_Sync_Listing_Options::plan()'s.
	 */
	private function say_options_notes( $product_id, array $notes ) {
		if ( ! empty( $this->card_said[ 'options:' . $product_id ] ) ) {
			return;
		}
		$this->card_said[ 'options:' . $product_id ] = true;
		$said = TCGiant_Sync_Listing_Options::notes_said( $product_id, $this->build_for, $notes );
		if ( '' !== $said ) {
			TCGiant_Sync_Logger::log( $said );
		}
	}

	/**
	 * Item specifics typed into the product's eBay Listing tab.
	 *
	 * Last in the merge, so a value entered against this listing beats both a
	 * product attribute of the same name and anything derived from the grading
	 * fields. Someone typing into the box eBay's own rejection pointed them at
	 * means it.
	 *
	 * @param array $settings Merged export settings.
	 * @return array<string,string>
	 */
	private function collect_entered_specifics( array $settings ) {
		$entered = $settings['specifics'] ?? array();
		if ( ! is_array( $entered ) ) {
			return array();
		}

		$out = array();
		foreach ( $entered as $name => $value ) {
			if ( is_array( $value ) ) {
				continue;
			}
			$name  = trim( (string) $name );
			$value = trim( (string) $value );
			if ( '' === $name || '' === $value ) {
				continue;
			}
			$out[ mb_substr( $name, 0, self::MAX_SPECIFIC_NAME ) ] = mb_substr( $value, 0, self::MAX_SPECIFIC_VALUE );
		}

		return $out;
	}

	/**
	 * What eBay wants for this category, and what we would send it.
	 *
	 * The plugin has always known this and never shown it. A merchant selling
	 * networking gear was told by eBay that the item specific Type was missing,
	 * and wrote back: not sure where I would find what type is missing, do not
	 * see that in the settings or product when editing the product. There was
	 * nowhere to look. The answer was one cached API call away and no screen
	 * ever asked for it. This is that screen's data.
	 *
	 * A failed lookup is its own status rather than "nothing required". The
	 * push deliberately treats those two the same, so that an eBay outage
	 * cannot stop anyone listing - but a panel doing the same would be telling
	 * merchants everything was fine at the one moment it cannot know.
	 *
	 * @param WC_Product $product  Product being described.
	 * @param array      $settings Merged export settings.
	 * @return array
	 */
	public function describe_aspects( WC_Product $product, array $settings ) {
		$category_id = (string) ( $settings['category_id'] ?? '' );

		// A retired ID still on the screen is asked about as the category a
		// push sends it to (get_export_settings()).
		$retired_to = TCGiant_Sync_Catalog::retired_category( $category_id, $settings['category_name'] ?? '', $settings['category_typed'] ?? '' );
		if ( '' !== $retired_to ) {
			$category_id = $retired_to;
		}

		if ( '' === trim( $category_id ) ) {
			return array(
				'status'      => 'no_category',
				'message'     => __( 'Choose an eBay category first - which item specifics are required depends on it.', 'tcgiant-sync' ),
				'category_id' => '',
				'aspects'     => array(),
				'extra'       => array(),
			);
		}

		// From the tree of the site a push would list it on (3.28.9): the
		// eBay tab asks about an eBay Motors category in tree 100, settling
		// first what a push would. A category on the screen and not saved
		// was judged afresh by the eBay tab's request (TCGiant_Sync_Admin::
		// ajax_category_aspects()); a retired ID is eBay US's.
		$aspects = self::category_aspects( $this->settle_motors( array( 'category_id' => $category_id ) + $settings, self::pushes_new_listing( $product->get_id() ) ) );

		if ( is_wp_error( $aspects ) ) {
			return array(
				'status'      => 'lookup_failed',
				'message'     => $aspects->get_error_message(),
				'category_id' => $category_id,
				'aspects'     => array(),
				'extra'       => array(),
			);
		}

		// Where each value would come from, so the panel can say so rather than
		// leaving someone to wonder why a box they never filled in is satisfied.
		$buckets = array(
			'attribute' => $this->collect_attribute_specifics( $product ),
			'listing'   => $this->collect_configured_specifics( $settings ),
			'entered'   => $this->collect_entered_specifics( $settings ),
		);

		$sources = array();
		foreach ( $buckets as $source => $bucket ) {
			foreach ( $bucket as $name => $value ) {
				if ( '' === trim( (string) $value ) ) {
					continue;
				}
				// Later buckets win, matching the merge order in build_specifics_map().
				$sources[ self::normalize_aspect_name( $name ) ] = array( $source, $name );
			}
		}

		$provided = array();
		$display  = array();
		foreach ( $this->build_specifics_map( $product, $settings ) as $name => $value ) {
			$key              = self::normalize_aspect_name( $name );
			$provided[ $key ] = (string) $value;
			// The name as it would be sent. Without this, anything no bucket owns
			// - a derived value, say - was reported under its comparison key,
			// so the panel offered the merchant "circulateduncirculated".
			$display[ $key ]  = (string) $name;
		}

		$required = array();
		$optional = array();
		$listed   = array();

		foreach ( $aspects as $aspect ) {
			if ( empty( $aspect['name'] ) ) {
				continue;
			}

			$key            = self::normalize_aspect_name( $aspect['name'] );
			$listed[ $key ] = true;
			$value          = isset( $provided[ $key ] ) ? $provided[ $key ] : '';
			$origin         = ( '' !== trim( $value ) && isset( $sources[ $key ] ) ) ? $sources[ $key ] : array( '', '' );
			$offered        = array_values( (array) ( $aspect['values'] ?? array() ) );

			$row = array(
				'name'      => (string) $aspect['name'],
				'required'  => ! empty( $aspect['required'] ),
				'mode'      => (string) ( $aspect['mode'] ?? 'FREE_TEXT' ),
				'multi'     => ! empty( $aspect['multi'] ),
				'choices'   => array_slice( $offered, 0, self::MAX_ASPECT_CHOICES ),
				// A closed list we had to cut is not a closed list any more. The
				// panel offers free text in that case rather than a dropdown that
				// cannot reach the value the seller needs.
				'truncated' => count( $offered ) > self::MAX_ASPECT_CHOICES,
				'value'     => $value,
				'source'    => $origin[0],
				'from'      => $origin[1],
			);

			if ( $row['required'] ) {
				$required[] = $row;
			} else {
				$optional[] = $row;
			}
		}

		// Specifics we would send that eBay does not list for this category. Not
		// an error, eBay accepts them - but worth showing, because a misspelled
		// attribute name turns up here instead of against the aspect it was meant
		// for, which is the whole explanation for a listing eBay keeps refusing.
		$extra   = array();
		$entered = array();
		foreach ( $provided as $key => $value ) {
			if ( '' === trim( $value ) || isset( $listed[ $key ] ) ) {
				continue;
			}
			$name           = isset( $display[ $key ] ) ? $display[ $key ] : $key;
			$extra[ $name ] = $value;

			// Reported separately when it was typed on this product, because those
			// are the only ones the merchant can edit - and a value that can be
			// stored but never shown in a box again is one that can never be
			// corrected or removed.
			if ( isset( $sources[ $key ] ) && 'entered' === $sources[ $key ][0] ) {
				$entered[ $name ] = $value;
			}
		}

		return array(
			'status'        => 'ok',
			'message'       => '',
			'category_id'   => $category_id,
			'aspects'       => array_merge( $required, $optional ),
			'extra'         => $extra,
			'entered_extra' => $entered,
		);
	}

	/**
	 * Reduce an aspect name to a comparable form.
	 *
	 * eBay's names are not typeable without ambiguity — "Circulated/Uncirculated"
	 * gets entered as "Circulated / Uncirculated" or "Circulated-Uncirculated"
	 * and the listing was then rejected for a specific the seller had plainly
	 * supplied. Comparing on letters and digits alone makes those equivalent.
	 *
	 * @param string $name Aspect or attribute name.
	 * @return string
	 */
	private static function normalize_aspect_name( $name ) {
		return preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $name ) );
	}

	/**
	 * Fill in item specifics the plugin can work out for itself.
	 *
	 * eBay wants Circulated/Uncirculated as an item specific for most coin
	 * categories, but the plugin only ever sent the equivalent information as a
	 * ConditionDescriptor. The seller had already chosen the condition, so
	 * asking them to repeat it as a product attribute on every coin was busywork
	 * that also left the push blocked until they did.
	 *
	 * @param array $specifics Specifics gathered so far.
	 * @param array $settings  Resolved export settings.
	 * @return array
	 */
	private function add_derived_specifics( array $specifics, array $settings ) {
		if ( ! self::is_coins_category( $settings['category_id'] ?? '', $settings['item_type'] ?? '', $settings['category_name'] ?? '' ) ) {
			return $specifics;
		}

		$derived = self::derive_circulation( $settings );
		if ( '' === $derived ) {
			return $specifics;
		}

		// Anything the seller set explicitly wins over what we inferred.
		$target = self::normalize_aspect_name( 'Circulated/Uncirculated' );
		foreach ( array_keys( $specifics ) as $name ) {
			if ( self::normalize_aspect_name( $name ) === $target ) {
				return $specifics;
			}
		}

		$specifics['Circulated/Uncirculated'] = $derived;

		return $specifics;
	}

	/**
	 * Work out whether a coin is circulated from the condition already chosen.
	 *
	 * @param array $settings Resolved export settings.
	 * @return string "Uncirculated", "Circulated", or empty when undetermined.
	 */
	private static function derive_circulation( array $settings ) {
		$condition_type = $settings['condition_type'] ?? '';

		if ( 'ungraded' === $condition_type ) {
			$value = (string) ( $settings['ungraded_condition'] ?? '' );
			if ( '' === $value ) {
				return '';
			}

			// Only value 7 is Uncirculated. Value 8 reads "Extremely Fine to
			// About Uncirculated", which is a circulated grade despite the name.
			return ( '7' === $value ) ? 'Uncirculated' : 'Circulated';
		}

		if ( 'graded' === $condition_type ) {
			$grade = strtoupper( trim( (string) ( $settings['grade_value'] ?? '' ) ) );
			if ( '' === $grade ) {
				return '';
			}

			// Mint State, Proof and Specimen grades are uncirculated by
			// definition. Every other scale (AU, XF, VF, F, VG, G) grades wear.
			// The trailing class stands in for a word boundary: it has to match
			// "MS 65" and "MS/PR 69" while rejecting a longer word starting MS.
			return preg_match( '/^(MS|PR|PF|SP)([^A-Z]|$)/', $grade ) ? 'Uncirculated' : 'Circulated';
		}

		return '';
	}

	/**
	 * Rename specifics to the exact aspect names eBay publishes for the category.
	 *
	 * Applied to what is actually sent, not just to validation — passing our own
	 * pre-flight check and then being rejected by eBay for the same field would
	 * be worse than not checking at all.
	 *
	 * @param array               $specifics Specifics to send.
	 * @param array               $settings  Resolved export settings.
	 * @param array|WP_Error|null $aspects   The category's aspects as
	 *                                       already read, or null: read here,
	 *                                       and given back (3.38.0 fix round 1).
	 * @return array
	 */
	private function canonicalize_specific_names( array $specifics, array $settings, &$aspects = null ) {
		$category_id = $settings['category_id'] ?? '';
		if ( empty( $category_id ) || empty( $specifics ) ) {
			return $specifics;
		}

		if ( null === $aspects ) {
			$aspects = self::category_aspects( $settings );
		}
		if ( is_wp_error( $aspects ) || empty( $aspects ) ) {
			return $specifics;
		}

		$canonical = array();
		foreach ( $aspects as $aspect ) {
			if ( empty( $aspect['name'] ) ) {
				continue;
			}
			$canonical[ self::normalize_aspect_name( $aspect['name'] ) ] = $aspect['name'];
		}

		$out = array();
		foreach ( $specifics as $name => $value ) {
			$key = self::normalize_aspect_name( $name );
			$out[ isset( $canonical[ $key ] ) ? $canonical[ $key ] : $name ] = $value;
		}

		return $out;
	}

	/**
	 * Item specifics derived from the per-product grading/coin configuration.
	 *
	 * @param array $settings Merged export settings.
	 * @return array<string,string>
	 */
	private function collect_configured_specifics( array $settings ) {
		$item_type = $settings['item_type'] ?? '';

		// Only generate ItemSpecifics for Coins categories.
		if ( ! self::is_coins_category( $settings['category_id'] ?? '', $item_type, $settings['category_name'] ?? '' ) ) {
			return array();
		}

		$specifics = array();

		// An imported listing's condition is eBay's (3.28.8), and so are the
		// specifics that say it: the import brought them as attributes, and
		// made again from the settings they would put "MS/PR 65" over eBay's
		// "MS 65". Only a condition the product sets is said here.
		$condition_ours = ! isset( $settings['_source'] ) || ! empty( $settings['_send_all'] ) || 'override' === ( $settings['_source']['condition'] ?? '' );

		if ( ! $condition_ours ) {
			$specifics = array();
		} elseif ( 'graded' === ( $settings['condition_type'] ?? '' ) ) {
			// Certification — the grader name (e.g. "NGC", "PCGS").
			if ( ! empty( $settings['grader_id'] ) ) {
				$grader_name = self::get_grader_name_by_id( $settings['grader_id'], 'coins' );
				if ( $grader_name ) {
					$specifics['Certification'] = $grader_name;
				}
			}

			// Grade (e.g. "MS/PR 69").
			if ( ! empty( $settings['grade_value'] ) ) {
				$specifics['Grade'] = $settings['grade_value'];
			}

			// Certification Number.
			if ( ! empty( $settings['cert_number'] ) ) {
				$specifics['Certification Number'] = $settings['cert_number'];
			}
		} elseif ( 'ungraded' === ( $settings['condition_type'] ?? '' ) ) {
			// Ungraded coins should indicate they are not certified.
			$specifics['Certification'] = 'Uncertified';
		}

		// Year: required by eBay for all Coins & Paper Money categories.
		if ( ! empty( $settings['coin_year'] ) ) {
			$specifics['Year'] = $settings['coin_year'];
		}

		return $specifics;
	}

	/**
	 * Build <ItemSpecifics> XML for the listing.
	 *
	 * @param WC_Product $product   Product being listed.
	 * @param array      $settings  Merged export settings.
	 * @param array|null $specifics build_specifics_map()'s, when the caller
	 *                              has it (3.30.3).
	 * @return string XML, or '' when there is nothing to send.
	 */
	private function build_item_specifics_xml( WC_Product $product, array $settings, $specifics = null ) {
		if ( ! is_array( $specifics ) ) {
			$specifics = $this->build_specifics_map( $product, $settings );
		}

		if ( empty( $specifics ) ) {
			return '';
		}

		$xml = '<ItemSpecifics>' . "\n";
		foreach ( $this->specifics_sent( $specifics ) as $pair ) {
			$xml .= "\t<NameValueList>\n";
			$xml .= "\t\t<Name>" . esc_xml( $pair[0] ) . "</Name>\n";
			$xml .= "\t\t<Value>" . esc_xml( $pair[1] ) . "</Value>\n";
			$xml .= "\t</NameValueList>\n";
		}
		$xml .= '</ItemSpecifics>';

		return $xml;
	}

	/**
	 * The item specifics exactly as the item sends them: after eBay's cut to
	 * thirty, without the empty ones, each name and value cut to eBay's
	 * lengths. The template's specifics table is made from this same list, so
	 * the table and the specifics eBay shows beside it never disagree.
	 *
	 * @param array $specifics build_specifics_map()'s name => value.
	 * @return array[] Each array( name, value ).
	 */
	private function specifics_sent( array $specifics ) {
		// eBay caps the number of name/value pairs per listing.
		$specifics = array_slice( $specifics, 0, self::MAX_SPECIFICS, true );

		$sent = array();
		foreach ( $specifics as $name => $value ) {
			if ( '' === trim( (string) $value ) ) {
				continue;
			}
			$sent[] = array(
				mb_substr( (string) $name, 0, self::MAX_SPECIFIC_NAME ),
				mb_substr( (string) $value, 0, self::MAX_SPECIFIC_VALUE ),
			);
		}

		return $sent;
	}

	/**
	 * A variable product's options, as VariationSpecificsSet sends them: each
	 * attribute's label, and its values by term name where it is a taxonomy.
	 *
	 * A list, one entry per attribute, rather than keyed by label: a global
	 * "Color" and a custom one share a label, and 3.27.7 sent both.
	 *
	 * @param WC_Product_Variable $product Variable product.
	 * @return array<int, array{0: string, 1: string[]}> Label and values.
	 */
	private function variation_specifics_set( WC_Product_Variable $product ) {
		$set = array();
		foreach ( $product->get_variation_attributes() as $attr_name => $options ) {
			$label  = wc_attribute_label( $attr_name );
			$values = array();
			foreach ( $options as $opt ) {
				$term     = self::variation_value_term( $opt, $attr_name );
				$values[] = $term ? $term->name : $opt;
			}
			$set[] = array( $label, $values );
		}
		return $set;
	}

	/**
	 * The term a variation's value under a global attribute is (3.32.0 fix
	 * round 1): the one whose slug it is, or whose name it is, case aside.
	 * get_term_by( 'slug' ) runs sanitize_title() on the value first, so a
	 * value an import kept as eBay's - the attribute has no term for it,
	 * "1/2" say - was read as the term whose slug it gives, "1-2", and sent as it. A value
	 * that is a term's slug, as WooCommerce keeps them, is that term, as
	 * before.
	 *
	 * @param string $value    A variation's value.
	 * @param string $taxonomy The attribute's name (a taxonomy, or not).
	 * @return object|false The term, or false.
	 */
	private static function variation_value_term( $value, $taxonomy ) {
		$term = get_term_by( 'slug', $value, $taxonomy );
		if ( ! is_object( $term ) ) {
			return false;
		}

		$fields = (array) $term;
		$slug   = (string) ( $fields['slug'] ?? '' );
		$name   = strtolower( html_entity_decode( (string) ( $fields['name'] ?? '' ), ENT_QUOTES, 'UTF-8' ) );

		return $slug === (string) $value || $name === strtolower( trim( (string) $value ) ) ? $term : false;
	}

	/**
	 * Reverse-lookup a grader's display name from its eBay conditionDescriptorValueId.
	 *
	 * @param string $value_id The numeric value ID stored in settings.
	 * @param string $type     Either 'coins' or 'tcg'.
	 * @return string|false The grader display name, or false if not found.
	 */
	public static function get_grader_name_by_id( $value_id, $type = 'coins' ) {
		$map = 'coins' === $type ? TCGiant_Sync_Catalog::GRADERS_COINS : TCGiant_Sync_Catalog::GRADERS_TCG;

		foreach ( $map as $name => $id ) {
			if ( (string) $id === (string) $value_id ) {
				return $name;
			}
		}

		return false;
	}

	/**
	 * eBay's value ID for a trading card's grade (descriptor 27502).
	 *
	 * From the grade as the product or the settings hold it ("8", "9.5",
	 * "Authentic"), or a stored value that is one of eBay's IDs already, which
	 * goes as it is.
	 *
	 * @param string $grade Grade label, or eBay's ID for one.
	 * @return string The ID, or '' when the value is neither.
	 */
	public static function tcg_grade_id( $grade ) {
		$grade = trim( (string) $grade );

		if ( isset( TCGiant_Sync_Catalog::GRADE_IDS_TCG[ $grade ] ) ) {
			return TCGiant_Sync_Catalog::GRADE_IDS_TCG[ $grade ];
		}

		if ( in_array( $grade, TCGiant_Sync_Catalog::GRADE_IDS_TCG, true ) ) {
			return $grade;
		}

		return '';
	}

	// -------------------------------------------------------------------------
	// ConditionDescriptor Methods
	// -------------------------------------------------------------------------

	/**
	 * Check if a category ID requires ConditionDescriptors.
	 *
	 * @param string $category_id eBay category ID.
	 * @return bool True if the category requires descriptors.
	 */
	public static function is_descriptor_category( $category_id, $item_type = '' ) {
		// "All Other" items never use ConditionDescriptors.
		if ( 'other' === $item_type ) {
			return false;
		}
		if ( in_array( $item_type, array( 'tcg', 'coins' ), true ) ) {
			return true;
		}
		return in_array( (string) $category_id, self::DESCRIPTOR_CATEGORIES_TCG, true )
		    || in_array( (string) $category_id, self::DESCRIPTOR_CATEGORIES_COINS, true );
	}

	/**
	 * Check if a category is a Coins category (vs TCG).
	 *
	 * @param string $category_id eBay category ID.
	 * @param string $item_type Optional item type override.
	 * @return bool True if the category is a Coins category.
	 */
	/**
	 * Version in which coin categories began to be recognised by their path.
	 *
	 * Anything pushed before this, in a coin category, went to eBay without its
	 * grading descriptors, Certification, Grade, Year or Circulated/Uncirculated,
	 * because the category was not recognised as a coin category at all.
	 */
	const COIN_SPECIFICS_FIXED_IN = '3.5.6';

	/**
	 * Coin listings that were pushed before the fix and are still live.
	 *
	 * Reads stored meta only — no eBay calls — so it is cheap enough to check on
	 * an admin page load. The listings on eBay are wrong until they are pushed
	 * again; fixing the code did nothing for what had already been sent.
	 *
	 * @param int $limit Maximum number of products to return.
	 * @return int[] Product IDs.
	 */
	public static function find_coin_listings_needing_refresh( $limit = 500 ) {
		global $wpdb;

		// Pushed, or pushed before and now queued for a push, under way, or in
		// a push that did not finish - which is what a bulk refresh of these
		// very listings leaves them saying until each one is done. Only a push
		// that succeeded writes _ebay_export_last_pushed, or Link completing
		// one that did not finish. The banner counts only those still saying
		// pushed: the rest are on their way, or carry their own notice.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$candidates = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT p.ID
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} st ON p.ID = st.post_id AND st.meta_key = '_ebay_export_status'
			 LEFT JOIN {$wpdb->postmeta} lp ON p.ID = lp.post_id AND lp.meta_key = '_ebay_export_last_pushed'
			 WHERE p.post_type = 'product'
			   AND p.post_status = 'publish'
			   AND ( st.meta_value = 'pushed'
			         OR ( st.meta_value IN ( 'queued', 'pushing', 'failed' ) AND lp.meta_value != '' ) )
			 LIMIT %d",
			(int) $limit
		) );

		if ( empty( $candidates ) ) {
			return array();
		}

		$global = get_option( 'tcgiant_sync_ebay_settings', array() );
		$stale  = array();

		foreach ( $candidates as $product_id ) {
			$product_id = (int) $product_id;

			// version_compare, not a string comparison: '3.5.10' sorts below
			// '3.5.6' lexically and would hide listings that are actually current.
			$pushed_with = (string) get_post_meta( $product_id, '_ebay_export_pushed_version', true );
			if ( '' !== $pushed_with && version_compare( $pushed_with, self::COIN_SPECIFICS_FIXED_IN, '>=' ) ) {
				continue;
			}

			$category_id = (string) get_post_meta( $product_id, '_ebay_export_category_id', true );
			if ( '' === $category_id ) {
				$category_id = (string) ( $global['export_category_id'] ?? '' );
			}

			$category_name = (string) get_post_meta( $product_id, '_ebay_export_category_name', true );
			if ( '' === $category_name ) {
				$category_name = (string) ( $global['export_category_name'] ?? '' );
			}

			$item_type = (string) get_post_meta( $product_id, '_ebay_export_item_type', true );

			if ( self::is_coins_category( $category_id, $item_type, $category_name ) ) {
				$stale[] = $product_id;
			}
		}

		return $stale;
	}

	public static function is_coins_category( $category_id, $item_type = '', $category_name = '' ) {
		$cat_str = (string) $category_id;

		// The actual eBay category is authoritative. If the category is in a
		// known list, use that — regardless of what item_type the user selected.
		// This prevents sending Coins descriptors to a TCG category (or vice versa).
		if ( in_array( $cat_str, self::DESCRIPTOR_CATEGORIES_COINS, true ) ) {
			return true;
		}
		if ( in_array( $cat_str, self::DESCRIPTOR_CATEGORIES_TCG, true ) ) {
			return false;
		}

		// Those lists hold eBay's top-level coin and card categories, but nobody
		// lists at the top level — a real coin goes in a leaf such as 526,
		// "Coins & Paper Money > Coins: US > Mint Sets". Every check above then
		// missed, and coin handling silently did not apply unless the seller had
		// also set Item Type on the product by hand.
		//
		// The category browser already records the full path it was chosen from,
		// so the answer is on the product. No extra eBay call needed.
		//
		// But not for a product set to All Other, as is_descriptor_category()
		// already has it. The path covers the whole of Coins & Paper Money, so
		// share certificates, bonds and banknotes counted as coins and were
		// sent the coin defaults - Certification, Grade, Year and
		// Circulated/Uncirculated - although the shop had said they were not.
		if ( 'other' !== $item_type && '' !== $category_name && false !== stripos( (string) $category_name, 'Coins & Paper Money' ) ) {
			return true;
		}

		// For custom/unknown categories, fall back to item_type.
		return 'coins' === $item_type;
	}

	/**
	 * Get the appropriate ungraded conditions for a category.
	 *
	 * @param string $category_id eBay category ID.
	 * @return array Value ID => label.
	 */
	public static function get_ungraded_conditions( $category_id, $item_type = '', $category_name = '' ) {
		if ( self::is_coins_category( $category_id, $item_type, $category_name ) ) {
			return TCGiant_Sync_Catalog::UNGRADED_COINS;
		}
		return TCGiant_Sync_Catalog::UNGRADED_TCG;
	}

	/**
	 * The products whose trading-card grade has no eBay ID and was said so in
	 * this push, by product ID: a relist builds its item twice, and says it
	 * once. Cleared with $pictures_for.
	 *
	 * @var array<int,bool>
	 */
	private $grade_said = array();

	/**
	 * What this push has said about a product's card category or card
	 * condition, by 'category:ID' and 'ungraded:ID': a relist builds its
	 * item twice, and says it once. Cleared with $pictures_for.
	 *
	 * @var array<string,bool>
	 */
	private $card_said = array();

	/**
	 * This push's read of the listing that did not happen, where the Update
	 * goes on without it (3.28.8): why ('' when it was held for the hour, or
	 * eBay's error) and what it was for (live_unknown_groups()); null when
	 * nothing was missed. Said once eBay takes the revise
	 * (say_read_missed()).
	 *
	 * @var array{why: string, unread: string[]}|null
	 */
	private $read_missed = null;

	/**
	 * Whose build this is, for its warnings: 'Push' (do_push()) or 'Verify'
	 * (build_item_xml_public(): Verify, Check with eBay, the template
	 * preview), which lists nothing. While a relist decides the photos it
	 * sends (3.32.1, relist_photos()), the relist's source, "Bulk relist" or
	 * "Auto-Relist", which the photo warnings use (said_for()).
	 *
	 * @var string
	 */
	private $build_for = 'Push';

	/**
	 * The warning for a product, or the default, saved with a retired
	 * category ID (TCGiant_Sync_Catalog::RETIRED_CATEGORIES), on a new
	 * listing's item.
	 *
	 * @param int    $product_id Product.
	 * @param array  $retired    get_export_settings()'s category_retired: from, to, source.
	 * @param string $for        'Push' or 'Verify'.
	 * @return string
	 */
	public static function retired_category_warning( $product_id, array $retired, $for = 'Push' ) {
		$from = (string) ( $retired['from'] ?? '' );
		$to   = (string) ( $retired['to'] ?? '' );
		$note = TCGiant_Sync_Catalog::retired_category_note( $from );

		return sprintf(
			'Verify' === $for
				? 'Verify: WC #%1$d is saved with eBay category %2$s ("%3$s"), an ID TCGiant Sync\'s category list had wrong until 3.28.1, so the item was checked in %4$s, %5$s, where eBay files those cards and a new listing goes. Choose the category again on %6$s to stop this message.'
				: 'Push: WC #%1$d is saved with eBay category %2$s ("%3$s"), an ID TCGiant Sync\'s category list had wrong until 3.28.1, so the listing went to %4$s, %5$s, where eBay files those cards. Choose the category again on %6$s to stop this message.',
			(int) $product_id,
			$from,
			TCGiant_Sync_Catalog::RETIRED_CATEGORY_LABELS[ $from ] ?? $from,
			$to,
			TCGiant_Sync_Catalog::CARD_CATEGORY_NAMES[ $to ] ?? $to,
			'product' === ( $retired['source'] ?? '' ) ? 'the product\'s eBay tab' : 'Settings, Push to eBay (the default eBay category)'
		) . ( '' !== $note ? ' ' . $note : '' );
	}

	/**
	 * The settings a revise of a live listing is built with (3.28.1): a
	 * retired ID is not mapped there, as eBay does not move a live
	 * fixed-price listing to another category once it has sales. The stored
	 * ID goes as it is, under category_kept, and the card details follow it.
	 *
	 * @param array $settings get_export_settings().
	 * @return array
	 */
	public static function keep_listing_category( array $settings ) {
		if ( empty( $settings['category_retired']['from'] ) ) {
			return $settings;
		}

		$settings['category_kept'] = $settings['category_retired'];
		$settings['category_id']   = (string) $settings['category_retired']['from'];
		unset( $settings['category_retired'] );

		return $settings;
	}

	/**
	 * The warning for a live listing left in a retired category, by a revise
	 * or a relist.
	 *
	 * @param int    $product_id Product.
	 * @param array  $kept       keep_listing_category()'s category_kept: from, to, source.
	 * @param string $item_id    The listing revised, or the relist made.
	 * @param string $action     'revise' or 'relist'.
	 * @return string
	 */
	public static function kept_category_warning( $product_id, array $kept, $item_id, $action = 'revise' ) {
		$from = (string) ( $kept['from'] ?? '' );
		$to   = (string) ( $kept['to'] ?? '' );

		return sprintf(
			'relist' === $action
				? 'Relist: WC #%1$d is saved with eBay category %2$s ("%3$s"), an ID TCGiant Sync\'s category list had wrong until 3.28.1, and eBay US does not file single trading cards under it. Its listing was relisted as %4$s in the category it was in, as a relist keeps it. To move it to %5$s, %6$s, end the listing and push the product again, which makes a new listing there.'
				: 'Push: WC #%1$d is saved with eBay category %2$s ("%3$s"), an ID TCGiant Sync\'s category list had wrong until 3.28.1, and eBay US does not file single trading cards under it. Its eBay listing %4$s was revised in that category as it is: eBay does not move a live listing to another category once it has sales. To move it to %5$s, %6$s, end the listing and push the product again, which makes a new listing there.',
			(int) $product_id,
			$from,
			TCGiant_Sync_Catalog::RETIRED_CATEGORY_LABELS[ $from ] ?? $from,
			(string) $item_id,
			$to,
			TCGiant_Sync_Catalog::CARD_CATEGORY_NAMES[ $to ] ?? $to
		);
	}

	/**
	 * Say that a revise eBay accepted left a live listing in its retired
	 * category (keep_listing_category()). A push makes one such revise at
	 * most, so it is said once.
	 *
	 * @param int    $product_id Product.
	 * @param array  $kept       The settings the revise was built with.
	 * @param string $item_id    The listing revised.
	 */
	private function say_category_kept( $product_id, array $kept, $item_id ) {
		if ( ! empty( $kept['category_kept'] ) && self::sends( $kept, 'category', true ) ) {
			TCGiant_Sync_Logger::warning( self::kept_category_warning( (int) $product_id, $kept['category_kept'], $item_id, 'revise' ) );
		}
	}

	/**
	 * Whether an ungraded card condition (descriptor 40001) is one eBay's
	 * table lists for a category, for the three single-card categories
	 * (TCGiant_Sync_Catalog::UNGRADED_TCG_CATEGORIES). In any other category
	 * the table says nothing. One it does not list is sent all the same, and
	 * said: the table is a documentation page, behind eBay's own data.
	 *
	 * @param string $value       Descriptor value ID.
	 * @param string $category_id eBay category ID.
	 * @return bool
	 */
	public static function ungraded_valid_in( $value, $category_id ) {
		$category_id = (string) $category_id;
		if ( ! in_array( $category_id, self::DESCRIPTOR_CATEGORIES_TCG, true ) ) {
			return true;
		}

		return in_array( $category_id, TCGiant_Sync_Catalog::UNGRADED_TCG_CATEGORIES[ (string) $value ] ?? array(), true );
	}

	/**
	 * The warning for an ungraded card condition eBay does not take in the
	 * product's category.
	 *
	 * @param int    $product_id  Product.
	 * @param string $value       Descriptor value ID.
	 * @param string $category_id eBay category ID.
	 * @param string $for         'Push' or 'Verify'.
	 * @return string
	 */
	public static function ungraded_invalid_warning( $product_id, $value, $category_id, $for = 'Push' ) {
		$takes = array();
		foreach ( TCGiant_Sync_Catalog::UNGRADED_TCG_CATEGORIES as $id => $categories ) {
			if ( in_array( (string) $category_id, $categories, true ) ) {
				$takes[] = TCGiant_Sync_Catalog::UNGRADED_TCG[ $id ];
			}
		}

		return sprintf(
			'%6$s: the card condition "%2$s" of WC #%1$d is not one eBay\'s table of trading-card conditions lists for category %3$s, %4$s, where it lists %5$s. It was sent as it is: if eBay refuses it, choose the condition again in the product\'s eBay Listing tab.',
			(int) $product_id,
			TCGiant_Sync_Catalog::UNGRADED_TCG[ $value ] ?? $value,
			$category_id,
			TCGiant_Sync_Catalog::CARD_CATEGORY_NAMES[ $category_id ] ?? $category_id,
			implode( ', ', $takes ),
			'Verify' === $for ? 'Verify' : 'Push'
		);
	}

	/**
	 * The ungraded card condition sent in place of the shop's default, when
	 * that default is not one eBay's table lists for the category and its
	 * pair there is (decision 17, 3.28.8): TCGiant_Sync_Catalog::
	 * UNGRADED_TCG_PAIRS. '' otherwise - for a condition the product or eBay
	 * set, which goes as it is (3.28.1), and in any other category.
	 *
	 * @param array $settings get_export_settings(), with the category sent.
	 * @return string The pair's value ID, or ''.
	 */
	public static function ungraded_pair( array $settings ) {
		$value    = (string) ( $settings['ungraded_condition'] ?? '' );
		$category = (string) ( $settings['category_id'] ?? '' );
		if ( 'default' !== ( $settings['_ungraded_from'] ?? '' ) || '' === $value || self::ungraded_valid_in( $value, $category ) ) {
			return '';
		}

		$pair = (string) ( TCGiant_Sync_Catalog::UNGRADED_TCG_PAIRS[ $value ] ?? '' );

		return ( '' !== $pair && self::ungraded_valid_in( $pair, $category ) ) ? $pair : '';
	}

	/**
	 * The warning for the shop's default card condition sent as its pair.
	 *
	 * @param int    $product_id  Product.
	 * @param string $value       The default's value ID.
	 * @param string $pair        The pair's.
	 * @param string $category_id eBay category ID.
	 * @param string $for         'Push' or 'Verify'.
	 * @return string
	 */
	public static function ungraded_pair_warning( $product_id, $value, $pair, $category_id, $for = 'Push' ) {
		return sprintf(
			'Verify' === $for
				? 'Verify: the default card condition "%2$s" in Settings is not one eBay\'s table of trading-card conditions lists for category %4$s, %5$s, so WC #%1$d was checked with its pair there, "%3$s".'
				: 'Push: the default card condition "%2$s" in Settings is not one eBay\'s table of trading-card conditions lists for category %4$s, %5$s, so WC #%1$d was sent its pair there, "%3$s". Choose a condition on the product\'s eBay tab to send another.',
			(int) $product_id,
			TCGiant_Sync_Catalog::UNGRADED_TCG[ $value ] ?? $value,
			TCGiant_Sync_Catalog::UNGRADED_TCG[ $pair ] ?? $pair,
			$category_id,
			TCGiant_Sync_Catalog::CARD_CATEGORY_NAMES[ $category_id ] ?? $category_id
		);
	}

	/**
	 * Whether these settings take eBay's trading-card ConditionDescriptors
	 * (27501-27503, 40001): a descriptor category or Item Type, a condition
	 * type, and not a coin. What build_condition_descriptors_xml() decides,
	 * for the product's eBay tab to say the same.
	 *
	 * @param array $settings Merged export settings.
	 * @return bool
	 */
	public static function takes_card_descriptors( array $settings ) {
		$item_type   = (string) ( $settings['item_type'] ?? '' );
		$category_id = (string) ( $settings['category_id'] ?? '' );

		return self::is_descriptor_category( $category_id, $item_type )
			&& ! empty( $settings['condition_type'] )
			&& ! self::is_coins_category( $category_id, $item_type, $settings['category_name'] ?? '' );
	}

	/**
	 * Why these settings' trading-card details cannot go where they would
	 * (3.28.5): a trading card in a category other than the three eBay
	 * takes them in, for a shop on a site whose single-card categories are
	 * those three (TCGiant_Sync_Catalog::CARD_LEAF_SITES: eBay US, UK,
	 * Australia, Canada). '' when they can, or on another site. A new
	 * listing and Verify refuse it in these words, before any call, and the
	 * product's eBay tab says it is not ready; a revise of a live listing,
	 * and any push on another site, sends the item without them, said
	 * (card_category_warning()), as until 3.28.5.
	 *
	 * @param array $settings Merged export settings.
	 * @return string
	 */
	public static function card_category_problem( array $settings ) {
		if ( ! self::takes_card_descriptors( $settings ) || in_array( (string) ( $settings['category_id'] ?? '' ), self::DESCRIPTOR_CATEGORIES_TCG, true )
			|| ! TCGiant_Sync_Catalog::card_leaves_verified() ) {
			return '';
		}

		return __( 'eBay takes card grading and condition details only in 183454 CCG Individual Cards, 183050 Non-Sport Trading Card Singles and 261328 Sports Trading Card Singles: choose one of them with Browse eBay Categories, or set Item Type to All Other', 'tcgiant-sync' );
	}

	/**
	 * The warning for a trading card whose category is not one eBay takes its
	 * card details in.
	 *
	 * @param int    $product_id  Product.
	 * @param string $category_id eBay category ID.
	 * @param string $for         'Push' or 'Verify'.
	 * @return string
	 */
	public static function card_category_warning( $product_id, $category_id, $for = 'Push' ) {
		return sprintf(
			'%3$s: WC #%1$d is a trading card in eBay category %2$s, and eBay takes card grading and condition details (grader, grade, certification number, card condition) only in 183454 CCG Individual Cards, 183050 Non-Sport Trading Card Singles and 261328 Sports Trading Card Singles. So none were sent, only its condition. Choose one of those categories on the product\'s eBay tab, or set its Item Type to All Other.',
			(int) $product_id,
			$category_id,
			'Verify' === $for ? 'Verify' : 'Push'
		);
	}

	/**
	 * Whether a professional grader (descriptor 27501) is one eBay's table
	 * lists for a category, for the three single-card categories
	 * (TCGiant_Sync_Catalog::GRADER_TCG_CATEGORIES). A grader the table does
	 * not list at all is unknown to it. One it does not list for the category
	 * is sent all the same, and said.
	 *
	 * @param string $grader      Descriptor value ID.
	 * @param string $category_id eBay category ID.
	 * @return bool
	 */
	public static function grader_valid_in( $grader, $category_id ) {
		$grader      = (string) $grader;
		$category_id = (string) $category_id;
		if ( ! in_array( $category_id, self::DESCRIPTOR_CATEGORIES_TCG, true ) || ! isset( TCGiant_Sync_Catalog::GRADER_TCG_CATEGORIES[ $grader ] ) ) {
			return true;
		}

		return in_array( $category_id, TCGiant_Sync_Catalog::GRADER_TCG_CATEGORIES[ $grader ], true );
	}

	/**
	 * The warning for a grader eBay does not take in the product's category.
	 *
	 * @param int    $product_id  Product.
	 * @param string $grader      Descriptor value ID.
	 * @param string $category_id eBay category ID.
	 * @param string $for         'Push' or 'Verify'.
	 * @return string
	 */
	public static function grader_invalid_warning( $product_id, $grader, $category_id, $for = 'Push' ) {
		$name  = array_search( (string) $grader, TCGiant_Sync_Catalog::GRADERS_TCG, true );
		$takes = array();
		foreach ( TCGiant_Sync_Catalog::GRADER_TCG_CATEGORIES[ (string) $grader ] ?? array() as $id ) {
			$takes[] = $id . ' ' . ( TCGiant_Sync_Catalog::CARD_CATEGORY_NAMES[ $id ] ?? $id );
		}

		return sprintf(
			'%6$s: the grader "%2$s" of WC #%1$d is not one eBay\'s table of trading-card graders lists for category %3$s, %4$s; it lists it only in %5$s. It was sent as it is: if eBay refuses it, choose the grader again in the product\'s eBay Listing tab.',
			(int) $product_id,
			false !== $name ? $name : $grader,
			$category_id,
			TCGiant_Sync_Catalog::CARD_CATEGORY_NAMES[ $category_id ] ?? $category_id,
			implode( ', ', $takes ),
			'Verify' === $for ? 'Verify' : 'Push'
		);
	}

	/**
	 * Build <ConditionDescriptors> XML for the listing.
	 *
	 * Returns empty string if the category does not require descriptors
	 * or if the condition_type is not set.
	 *
	 * @param array $settings   Merged export settings.
	 * @param int   $product_id The product, for the log.
	 * @return string XML string or empty.
	 */
	private function build_condition_descriptors_xml( array $settings, $product_id = 0 ) {
		$item_type = $settings['item_type'] ?? '';
		// None on eBay Motors (3.28.9), whose categories are not the trading
		// card and coin categories of eBay US's tree that the descriptor IDs
		// are for: a push refuses a card or coin Item Type there before this.
		if ( ! self::is_descriptor_category( $settings['category_id'], $item_type ) || TCGiant_Sync_Motors::SITE === (string) ( $settings['_request_site'] ?? '' ) ) {
			return '';
		}

		if ( empty( $settings['condition_type'] ) ) {
			return '';
		}

		// Trading-card details go only in the three categories eBay's table
		// names (3.28.1). Elsewhere - Item Type "Trading Cards" in a category
		// of the shop's own - none is sent, said once a push, and the item
		// keeps its Graded or Ungraded ConditionID.
		if ( self::takes_card_descriptors( $settings ) && ! in_array( (string) $settings['category_id'], self::DESCRIPTOR_CATEGORIES_TCG, true ) ) {
			if ( empty( $this->card_said[ 'outside:' . (int) $product_id ] ) ) {
				$this->card_said[ 'outside:' . (int) $product_id ] = true;
				TCGiant_Sync_Logger::warning( self::card_category_warning( (int) $product_id, (string) $settings['category_id'], $this->build_for ) );
			}
			return '<ConditionDescriptors>' . "\n" . '</ConditionDescriptors>';
		}

		$xml = '<ConditionDescriptors>' . "\n";

		if ( 'graded' === $settings['condition_type'] ) {
			if ( self::is_coins_category( $settings['category_id'], $item_type, $settings['category_name'] ?? '' ) ) {
				// ---- COINS: Graded ----
				// Professional Grader (Descriptor Name 1) — value must be a numeric ID.
				if ( ! empty( $settings['grader_id'] ) ) {
					$xml .= "\t<ConditionDescriptor>\n";
					$xml .= "\t\t<Name>1</Name>\n";
					$xml .= "\t\t<Value>" . esc_attr( $settings['grader_id'] ) . "</Value>\n";
					$xml .= "\t</ConditionDescriptor>\n";
				}

				// Grade (split into Letter [Descriptor 3] and Numeric [Descriptor 4])
				// User selects e.g. "MS/PR 65" — split into letter "MS/PR" and number "65",
				// then look up the eBay conditionDescriptorValueId for each.
				// Text aliases like "Gem BU (≈MS 65)" are resolved to their canonical
				// Sheldon-scale value before splitting.
				if ( ! empty( $settings['grade_value'] ) ) {
					$grade_raw = $settings['grade_value'];

					// Resolve text-based aliases to canonical Sheldon grades.
					if ( isset( self::TEXT_GRADE_ALIASES[ $grade_raw ] ) ) {
						$grade_raw = self::TEXT_GRADE_ALIASES[ $grade_raw ];
					}

					$parts = explode( ' ', $grade_raw, 2 );
					if ( count( $parts ) === 2 ) {
						$letter_label = $parts[0];
						$number_label = $parts[1];

						// Look up Letter Grade value ID.
						$letter_value_id = self::LETTER_GRADES_COINS[ $letter_label ] ?? '';
						if ( $letter_value_id ) {
							$xml .= "\t<ConditionDescriptor>\n";
							$xml .= "\t\t<Name>3</Name>\n";
							$xml .= "\t\t<Value>" . esc_attr( $letter_value_id ) . "</Value>\n";
							$xml .= "\t</ConditionDescriptor>\n";
						}

						// Look up Numeric Grade value ID.
						$numeric_value_id = self::NUMERIC_GRADES_COINS[ $number_label ] ?? '';
						if ( $numeric_value_id ) {
							$xml .= "\t<ConditionDescriptor>\n";
							$xml .= "\t\t<Name>4</Name>\n";
							$xml .= "\t\t<Value>" . esc_attr( $numeric_value_id ) . "</Value>\n";
							$xml .= "\t</ConditionDescriptor>\n";
						}
					}
				}

				// Certification Number (Descriptor Name 5) — free text, max 20 chars.
				if ( ! empty( $settings['cert_number'] ) ) {
					$xml .= "\t<ConditionDescriptor>\n";
					$xml .= "\t\t<Name>5</Name>\n";
					$xml .= "\t\t<AdditionalInfo>" . esc_attr( substr( $settings['cert_number'], 0, 20 ) ) . "</AdditionalInfo>\n";
					$xml .= "\t</ConditionDescriptor>\n";
				}
			} else {
				// ---- TCG: Graded ----
				// Professional Grader (required) for TCG. One eBay's table does not
				// list for the category goes all the same, and is said once a push:
				// the table is a documentation page, behind eBay's own data.
				if ( ! empty( $settings['grader_id'] ) ) {
					$xml .= "\t<ConditionDescriptor>\n";
					$xml .= "\t\t<Name>27501</Name>\n";
					$xml .= "\t\t<Value>" . esc_attr( $settings['grader_id'] ) . "</Value>\n";
					$xml .= "\t</ConditionDescriptor>\n";
					if ( ! self::grader_valid_in( $settings['grader_id'], $settings['category_id'] ) && empty( $this->card_said[ 'grader:' . (int) $product_id ] ) ) {
						$this->card_said[ 'grader:' . (int) $product_id ] = true;
						TCGiant_Sync_Logger::warning( self::grader_invalid_warning( (int) $product_id, (string) $settings['grader_id'], (string) $settings['category_id'], $this->build_for ) );
					}
				}
	
				// Grade (required) for TCG: eBay's value ID for it, never the grade
				// as it reads. "8" was refused: "Condition descriptor value 8 is not
				// valid for condition descriptor 27502". A grade with no ID is not
				// sent, and said once a push: eBay then asks for the grade, which
				// says more than a value it cannot read.
				if ( ! empty( $settings['grade_value'] ) ) {
					$grade_id = self::tcg_grade_id( $settings['grade_value'] );
					if ( '' !== $grade_id ) {
						$xml .= "\t<ConditionDescriptor>\n";
						$xml .= "\t\t<Name>27502</Name>\n";
						$xml .= "\t\t<Value>" . esc_attr( $grade_id ) . "</Value>\n";
						$xml .= "\t</ConditionDescriptor>\n";
					} elseif ( empty( $this->grade_said[ (int) $product_id ] ) ) {
						$this->grade_said[ (int) $product_id ] = true;
						TCGiant_Sync_Logger::warning( sprintf(
							'%3$s: the grade "%2$s" of WC #%1$d is not one eBay takes for a graded trading card, so it was not sent and eBay will ask for it. Choose the grade again in the product\'s eBay Listing tab.',
							(int) $product_id,
							$settings['grade_value'],
							'Verify' === $this->build_for ? 'Verify' : 'Push'
						) );
					}
				}

				// Certification Number (optional) for TCG — free text, max 30 chars.
				if ( ! empty( $settings['cert_number'] ) ) {
					$xml .= "\t<ConditionDescriptor>\n";
					$xml .= "\t\t<Name>27503</Name>\n";
					$xml .= "\t\t<AdditionalInfo>" . esc_attr( substr( $settings['cert_number'], 0, 30 ) ) . "</AdditionalInfo>\n";
					$xml .= "\t</ConditionDescriptor>\n";
				}
			}
		} elseif ( 'ungraded' === $settings['condition_type'] ) {
			if ( ! empty( $settings['ungraded_condition'] ) ) {
				if ( self::is_coins_category( $settings['category_id'], $item_type, $settings['category_name'] ?? '' ) ) {
					// Coins: Descriptor Name 2 ("Coin Condition").
					$xml .= "\t<ConditionDescriptor>\n";
					$xml .= "\t\t<Name>2</Name>\n";
					$xml .= "\t\t<Value>" . esc_attr( $settings['ungraded_condition'] ) . "</Value>\n";
					$xml .= "\t</ConditionDescriptor>\n";
				} else {
					// TCG: Descriptor Name 40001 ("Card Condition"). One eBay's table
					// does not list for the category goes all the same, and is said
					// once a push: the table is behind eBay's own data. But the
					// shop's default, when it is not one eBay lists for the
					// category, goes as its pair there - Excellent as Lightly
					// Played (Excellent) in CCG Individual Cards, and back - said
					// once a push (decision 17, 3.28.8).
					$ungraded = (string) $settings['ungraded_condition'];
					$pair     = self::ungraded_pair( $settings );
					if ( '' !== $pair ) {
						if ( empty( $this->card_said[ 'pair:' . (int) $product_id ] ) ) {
							$this->card_said[ 'pair:' . (int) $product_id ] = true;
							TCGiant_Sync_Logger::warning( self::ungraded_pair_warning( (int) $product_id, $ungraded, $pair, (string) $settings['category_id'], $this->build_for ) );
						}
						$ungraded = $pair;
					}
					$xml .= "\t<ConditionDescriptor>\n";
					$xml .= "\t\t<Name>40001</Name>\n";
					$xml .= "\t\t<Value>" . esc_attr( $ungraded ) . "</Value>\n";
					$xml .= "\t</ConditionDescriptor>\n";
					if ( ! self::ungraded_valid_in( $ungraded, $settings['category_id'] ) && empty( $this->card_said[ 'ungraded:' . (int) $product_id ] ) ) {
						$this->card_said[ 'ungraded:' . (int) $product_id ] = true;
						TCGiant_Sync_Logger::warning( self::ungraded_invalid_warning( (int) $product_id, $ungraded, (string) $settings['category_id'], $this->build_for ) );
					}
				}
			}
		}

		$xml .= '</ConditionDescriptors>';

		return $xml;
	}

	// -------------------------------------------------------------------------
	// Helper Methods
	// -------------------------------------------------------------------------

	/**
	 * Package weight and size for the listing, when the shop has asked for it.
	 *
	 * Nothing was ever sent. A shop that set a weight in WooCommerce saw eBay
	 * reject the listing for having none, and there was no setting anywhere
	 * that would have changed it - it simply did not travel.
	 *
	 * OFF BY DEFAULT, deliberately. Every shop that has ever pushed did so
	 * without weights, and their listings work: flat-rate postage needs none.
	 * Switching this on for them would rewrite every live listing on the next
	 * bulk push. They can choose it; a shop on calculated postage will want to.
	 *
	 * ROUNDING IS TO NEAREST, NOT UP, AND THIS MATTERS. The importer writes
	 * weights back from eBay on every scheduled sync, so what goes out comes
	 * back in and goes out again. Rounding up looks safe - the shop, not the
	 * buyer, pays for an under-declared parcel - but it ratchets: a 3 oz card
	 * in a gram-unit shop went 3, 4, 5, 6, 7, 8 oz, one more each cycle, with
	 * no fixed point. Nearest rounding is stable in all four store units.
	 * Measured, not reasoned.
	 *
	 * A variable product has one package for every variation, so the heaviest
	 * published one is used - never the first, whose order is arbitrary.
	 *
	 * Known limit: a weight cannot be REMOVED from a live listing this way.
	 * Leaving the field blank sends nothing, and on a revise eBay keeps what it
	 * had. To change a wrong weight, set the right one.
	 *
	 * @param WC_Product $product  The product being listed.
	 * @param array      $settings Merged export settings.
	 * @return string XML, or empty when there is nothing to send.
	 */
	private function build_shipping_package_xml( WC_Product $product, array $settings ) {
		if ( empty( $settings['send_package_details'] ) ) {
			return '';
		}

		$source = $this->package_source_product( $product );
		$weight = (float) $source->get_weight();

		if ( $weight <= 0 ) {
			return '';
		}

		$system    = $this->export_measurement_system();
		$is_metric = ( 'Metric' === $system );
		$w_unit    = get_option( 'woocommerce_weight_unit', 'kg' );
		$d_unit    = get_option( 'woocommerce_dimension_unit', 'cm' );

		list( $major, $minor ) = self::weight_to_ebay( $weight, $w_unit, $system );

		// MeasurementUnit is the load-bearing field: it fixes what Major and Minor
		// mean. The unit attributes are for anyone reading the payload in a log.
		$xml  = '<ShippingPackageDetails>' . "\n";
		$xml .= "\t<MeasurementUnit>" . $system . "</MeasurementUnit>\n";
		$xml .= "\t<WeightMajor unit=\"" . ( $is_metric ? 'kg' : 'lbs' ) . "\">" . $major . "</WeightMajor>\n";
		$xml .= "\t<WeightMinor unit=\"" . ( $is_metric ? 'g' : 'oz' ) . "\">" . $minor . "</WeightMinor>\n";

		$dims = array(
			'PackageLength' => $source->get_length(),
			'PackageWidth'  => $source->get_width(),
			'PackageDepth'  => $source->get_height(),
		);

		foreach ( $dims as $tag => $raw ) {
			$value = self::dimension_to_ebay( (float) $raw, $d_unit, $system );
			if ( '' !== $value ) {
				$xml .= "\t<" . $tag . " unit=\"" . ( $is_metric ? 'cm' : 'in' ) . "\">" . $value . "</" . $tag . ">\n";
			}
		}

		$xml .= '</ShippingPackageDetails>' . "\n";

		return $xml;
	}

	/**
	 * The product whose weight and size describe the parcel.
	 *
	 * @param WC_Product $product
	 * @return WC_Product
	 */
	private function package_source_product( WC_Product $product ) {
		if ( ! $product->is_type( 'variable' ) ) {
			return $product;
		}

		$heaviest = $product;
		$max      = (float) $product->get_weight();

		foreach ( $product->get_children() as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( ! $child || 'publish' !== $child->get_status() ) {
				continue;
			}
			$w = (float) $child->get_weight();
			if ( $w > $max ) {
				$max      = $w;
				$heaviest = $child;
			}
		}

		return $heaviest;
	}

	/**
	 * Which system the listing site expects. Mirrors the importer's reading of
	 * a listing: the United States is English, everything else is Metric.
	 *
	 * @return string 'English' or 'Metric'.
	 */
	private function export_measurement_system() {
		$site = TCGiant_Sync_API::instance()->get_marketplace_config()['site'];
		return in_array( $site, array( 'US', 'eBayMotors' ), true ) ? 'English' : 'Metric';
	}

	/**
	 * A WooCommerce weight as eBay wants it: whole major units and whole minor.
	 *
	 * Everything goes through grams with exact constants, then to nearest whole
	 * minor unit, then split. A weight that is set but rounds to nothing is sent
	 * as one minor unit rather than as nothing at all.
	 *
	 * @param float  $weight Value in the store unit.
	 * @param string $unit   Store unit: kg, g, lbs or oz.
	 * @param string $system 'English' (lbs + oz) or 'Metric' (kg + g).
	 * @return int[] Major and minor.
	 */
	public static function weight_to_ebay( $weight, $unit, $system ) {
		$grams_per = array( 'kg' => 1000.0, 'g' => 1.0, 'lbs' => 453.59237, 'oz' => 28.349523125 );
		$grams     = (float) $weight * ( $grams_per[ $unit ] ?? 1000.0 );

		if ( 'Metric' === $system ) {
			$n         = (int) round( $grams );
			$per_major = 1000;
		} else {
			$n         = (int) round( $grams / 28.349523125 );
			$per_major = 16;
		}

		if ( $grams > 0 && $n < 1 ) {
			$n = 1;
		}

		return array( intdiv( $n, $per_major ), $n % $per_major );
	}

	/**
	 * A WooCommerce dimension in the unit the listing site expects.
	 *
	 * @param float  $value  Value in the store unit.
	 * @param string $unit   Store unit: mm, cm, m, in or yd.
	 * @param string $system 'English' (inches) or 'Metric' (centimetres).
	 * @return string Up to two decimals, or '' when there is nothing to send.
	 */
	public static function dimension_to_ebay( $value, $unit, $system ) {
		if ( $value <= 0 ) {
			return '';
		}

		$cm_per = array( 'mm' => 0.1, 'cm' => 1.0, 'm' => 100.0, 'in' => 2.54, 'yd' => 91.44 );
		$cm     = (float) $value * ( $cm_per[ $unit ] ?? 1.0 );
		$out    = round( ( 'Metric' === $system ) ? $cm : $cm / 2.54, 2 );

		if ( $out <= 0 ) {
			$out = 0.01;
		}

		return rtrim( rtrim( number_format( $out, 2, '.', '' ), '0' ), '.' );
	}

	/**
	 * Sanitize a product title to eBay's 80-character limit.
	 *
	 * @param string $title Raw WooCommerce product name.
	 * @param bool   $quiet Leave the log line for a title cut short out:
	 *                      the re-send's count (3.34.0).
	 * @return string Sanitized, truncated title.
	 */
	private function sanitize_title( $title, $quiet = false ) {
		// Angle brackets only.
		//
		// This stripped < > & " ' ! @ # and * on the grounds that eBay
		// disallows them. eBay does not: they are ordinary characters in a
		// title, and the ones that matter to XML are already handled where the
		// title is placed in the payload, which runs it through esc_xml().
		// So they were being removed twice over, and the second removal was
		// destructive rather than protective.
		//
		// The cost fell hardest on exactly the sellers this was written for. A
		// card number is written "Base Set #4", and stripping the hash left
		// "Base Set 4". Apostrophes and ampersands went the same way out of
		// brand names, and asterisks out of part numbers.
		//
		// Angle brackets stay out. Nothing legitimate in a product title has
		// them, and eBay treats markup in a title as a policy matter rather
		// than escaping it away.
		$title = preg_replace( '/[<>]/', '', $title );
		$title = trim( $title );

		if ( mb_strlen( $title ) > self::MAX_TITLE_LENGTH ) {
			if ( $quiet ) {
				return mb_substr( $title, 0, self::MAX_TITLE_LENGTH );
			}
			TCGiant_Sync_Logger::log( sprintf(
				'Export: Title truncated from %d to %d chars: "%s..."',
				mb_strlen( $title ),
				self::MAX_TITLE_LENGTH,
				mb_substr( $title, 0, 40 )
			), 'warning' );
			$title = mb_substr( $title, 0, self::MAX_TITLE_LENGTH );
		}

		return $title;
	}

	/**
	 * Build the HTML description for an eBay listing.
	 *
	 * Falls back to a simple formatted block if no WC description exists.
	 *
	 * @param WC_Product $product The WooCommerce product.
	 * @return string HTML description string.
	 */
	private function build_description( WC_Product $product ) {
		$desc = $product->get_description();

		if ( empty( trim( $desc ) ) ) {
			$desc = $product->get_short_description();
		}

		if ( empty( trim( $desc ) ) ) {
			// Auto-generate a minimal description from product attributes.
			$attrs = $product->get_attributes();
			if ( ! empty( $attrs ) ) {
				$lines     = array();
				$condition = self::condition_attribute_names( $product );
				foreach ( $attrs as $attr ) {
					// Not eBay's own condition (3.50.0).
					if ( $condition && self::is_condition_attribute( $product, $attr, $condition ) ) {
						continue;
					}
					$name  = wc_attribute_label( $attr->get_name() );
					// One made filterable from an item specific (3.35.0) by its
					// values, as the custom attribute it was; any other global
					// one by its term IDs, as ever.
					$was   = class_exists( 'TCGiant_Sync_Filterable' ) ? TCGiant_Sync_Filterable::as_custom( $product, $attr ) : null;
					$value = implode( ', ', null !== $was ? $was['options'] : $attr->get_options() );
					if ( $name && $value ) {
						$lines[] = '<strong>' . esc_html( $name ) . ':</strong> ' . esc_html( $value );
					}
				}
				if ( ! empty( $lines ) ) {
					$desc = implode( '<br>', $lines );
				}
			}
		}

		if ( empty( trim( $desc ) ) ) {
			$desc = esc_html( $product->get_name() );
		}

		// Apply WP content filters (shortcodes, etc.) for a clean HTML output.
		return apply_filters( 'the_content', $desc );
	}

	/**
	 * The description a listing is sent with.
	 *
	 * With no template - None as the default, a product set to None, a
	 * template since deleted - exactly build_description(), as every release
	 * before templates sent it, unless the product has an eBay-only
	 * description: that goes through the_content and then the sanitiser,
	 * template or not, since it is new and there is no old output to keep.
	 *
	 * A product linked to a listing on another eBay site is sent the plain
	 * description whatever its rules say, and the log says why: this shop's
	 * template, in this shop's language, must never reach an eBay.de or
	 * eBay.co.uk copy.
	 *
	 * Push, Verify and the template preview all come here, so the preview shows
	 * the bytes a push sends.
	 *
	 * @param WC_Product  $product  Product being listed.
	 * @param array       $settings get_export_settings(): template_id (or the
	 *                              editor's template_draft), and the policies the
	 *                              item attaches.
	 * @param string|null $title    The title the item sends; worked out here when
	 *                              not given.
	 * @return array html, none, template_id, version, hash, tpl_hash,
	 *               content_hash, chars, warnings, removed.
	 */
	public function build_listing_description( WC_Product $product, array $settings, $title = null ) {
		$templates = class_exists( 'TCGiant_Sync_Templates' );
		$draft     = $templates && isset( $settings['template_draft'] ) && is_array( $settings['template_draft'] );
		$tpl_id    = $templates ? (int) ( $settings['template_id'] ?? 0 ) : 0;
		$ebay_only = $templates ? trim( (string) $product->get_meta( TCGiant_Sync_Templates::EBAY_DESCRIPTION_META ) ) : '';
		$warnings  = array();

		if ( $tpl_id > 0 || $draft || '' !== $ebay_only ) {
			$site = (string) $product->get_meta( '_ebay_site' );
			$here = TCGiant_Sync_API::instance()->get_marketplace_config();
			if ( '' !== $site && TCGiant_Sync_Sites::marketplace_of( $site ) !== $here['marketplace_id'] ) {
				$tpl_id    = 0;
				$draft     = false;
				$ebay_only = '';
				$warnings[] = sprintf(
					/* translators: %s: an eBay site, e.g. "eBay Germany" */
					__( 'This product\'s eBay listing is on %s, not your Primary eBay Marketplace, so it is sent the plain description: no template and no eBay-only description.', 'tcgiant-sync' ),
					TCGiant_Sync_Sites::label( $site )
				);
				if ( empty( $settings['_preview'] ) ) {
					TCGiant_Sync_Logger::log( sprintf(
						'Listing template not used for WC #%1$d: its eBay listing is on %2$s, not the shop\'s %3$s, so it was sent the plain description.',
						$product->get_id(),
						TCGiant_Sync_Sites::label( $site ),
						'eBay ' . ( TCGiant_Sync_API::MARKETPLACES[ $here['marketplace_id'] ]['label'] ?? $here['marketplace_id'] )
					), 'info' );
				}
			}
		}

		$render = array();
		if ( $tpl_id > 0 || $draft ) {
			if ( null === $title ) {
				$title = $this->sanitize_title( $product->get_name() );
			}
			$render = TCGiant_Sync_Templates::render( $product, $settings, $this->template_facts( $product, $settings, $title, $ebay_only ) );
		}

		if ( empty( $render ) ) {
			$removed = array();
			if ( '' !== $ebay_only ) {
				$clean    = TCGiant_Sync_Template_Sanitiser::clean( (string) apply_filters( 'the_content', $ebay_only ), array(
					'home_host'  => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
					'site_https' => TCGiant_Sync_Templates::site_https(),
				) );
				$html     = $clean['html'];
				$removed  = TCGiant_Sync_Templates::count_removed( $clean['removed'] );
				$warnings = array_merge( $warnings, $clean['warnings'], TCGiant_Sync_Template_Sanitiser::lint( $html ) );
			} else {
				$html = $this->build_description( $product );
			}

			$render = array(
				'html'         => $html,
				'none'         => true,
				// 3.27.7's own description, built as it built it.
				'plain'        => '' === $ebay_only,
				'template_id'  => 0,
				'version'      => 0,
				'name'         => '',
				'tpl_hash'     => '',
				'content_hash' => sha1( (string) $html ),
				'region_hash'  => '',
				'warnings'     => $warnings,
				'removed'      => $removed,
				'nested'       => false,
			);
		} elseif ( $warnings ) {
			$render['warnings'] = array_merge( $warnings, $render['warnings'] );
		}

		/**
		 * Filters the description a listing is sent with.
		 *
		 * With no callbacks it changes nothing: the plain description stays
		 * byte for byte what it was.
		 *
		 * @since 3.27.8
		 *
		 * @param string     $html    The description.
		 * @param WC_Product $product The product being listed.
		 * @param array      $render  What built it: template_id, version, none.
		 */
		$render['html']  = (string) apply_filters( 'tcgiant_sync_ebay_description', $render['html'], $product, $render );
		$render['hash']  = sha1( $render['html'] );
		$render['chars'] = function_exists( 'mb_strlen' ) ? mb_strlen( $render['html'], 'UTF-8' ) : strlen( $render['html'] );

		return $render;
	}

	/**
	 * Why the description the last build put in its item cannot be sent, if
	 * it cannot: eBay's 500,000-character ceiling.
	 *
	 * Only for a description a template or the eBay-only description made.
	 * The plain description is sent exactly as 3.27.7 sent it, and eBay
	 * decides, so a shop that picks no template sees no change.
	 *
	 * Every build is checked here before it can be sent, so its price is
	 * too (3.29.0): one the eBay price rule, tax or an eBay price of its own
	 * made below TCGiant_Sync_Ebay_Price::MIN_PRICE stops it first. And a
	 * new listing with no product identifier where its category requires
	 * one, which the shop does not send "Does not apply" for (3.30.3).
	 *
	 * @return WP_Error|null
	 */
	public function description_too_long() {
		if ( $this->price_refused ) {
			return $this->price_refused;
		}
		// And its product identifiers (3.30.3).
		if ( $this->identifier_refused ) {
			return $this->identifier_refused;
		}
		// And a new listing's main photo (3.30.4).
		if ( $this->main_photo_refused ) {
			return $this->main_photo_refused;
		}
		// And its listing options (3.38.0).
		if ( $this->options_refused ) {
			return $this->options_refused;
		}
		$chars = (int) ( $this->last_render['chars'] ?? 0 );
		if ( $chars <= 500000 || ! empty( $this->last_render['plain'] ) ) {
			return null;
		}
		return new WP_Error(
			'description_too_long',
			sprintf(
				/* translators: 1: characters, 2: the limit */
				__( 'This product\'s eBay description is %1$s characters long, and eBay takes up to %2$s, tags included. Shorten the description, or choose a smaller listing template, then push again. Nothing was sent to eBay.', 'tcgiant-sync' ),
				number_format_i18n( $chars ),
				number_format_i18n( 500000 )
			)
		);
	}

	/**
	 * The description the last build_item_xml() put in its item.
	 *
	 * @return array|null
	 */
	public function last_render() {
		return $this->last_render;
	}

	/**
	 * The record of the description a listing holds, for a listing an import
	 * links to the product whose push made it, when that push did not live to
	 * record it (3.28.7, TCGiant_Sync_Mapper::link_unfinished_push()): what
	 * record_description_sent() keeps once eBay accepts a push.
	 *
	 * Made from the listing's own description - the bytes that push sent, as
	 * eBay holds and gives them back - not from the item rendered again. A new
	 * render could ask eBay's Taxonomy API for the category's item specifics,
	 * which a template's facts include, once their week in the cache is over,
	 * and it could differ from what was sent if the template has changed since.
	 * What reads the record - the import's region cut and its "came back as
	 * sent" check (TCGiant_Sync_Mapper) - needs the template, the listing and
	 * the hashes of what the listing holds, which this gives exactly. The
	 * template is the one the listing's own <!--tcg:tpl=ID.VERSION--> names,
	 * or, if eBay dropped that comment, the one the product is set to now.
	 * The two hashes that only say what a push was built from are left empty,
	 * so a later push of the product sends its description again.
	 *
	 * @param WC_Product $product     The product.
	 * @param string     $description The listing's Description, as eBay gave it.
	 * @return array|null For record_description_sent(); null with no description.
	 */
	public static function description_record_from( WC_Product $product, $description ) {
		$description = (string) $description;
		if ( '' === $description ) {
			return null;
		}

		$tpl_id  = 0;
		$version = 0;
		if ( preg_match( '#<!--tcg:tpl=(\d+)\.(\d+)-->#', $description, $m ) ) {
			$tpl_id  = (int) $m[1];
			$version = (int) $m[2];
		} elseif ( class_exists( 'TCGiant_Sync_Templates' ) ) {
			$settings = self::instance()->get_export_settings( $product->get_id() );
			$tpl_id   = (int) ( $settings['template_id'] ?? 0 );
		}

		return array(
			'template_id'  => $tpl_id,
			'version'      => $version,
			'tpl_hash'     => '',
			'content_hash' => '',
			'hash'         => sha1( $description ),
			'region_hash'  => $tpl_id > 0 && class_exists( 'TCGiant_Sync_Templates' ) ? sha1( TCGiant_Sync_Templates::content_region( $description, true ) ) : '',
		);
	}

	/**
	 * Record on a product the description eBay has just accepted.
	 *
	 * A re-send of its description that eBay refused (3.34.0,
	 * TCGiant_Sync_Template_Resend) is put right by this send: its record,
	 * and "needs attention", go.
	 *
	 * @param WC_Product $product Product, saved by the caller.
	 * @param array|null $desc    build_listing_description()'s answer.
	 * @param string     $item_id The listing it was sent to.
	 */
	private static function record_description_sent( WC_Product $product, $desc, $item_id = '' ) {
		if ( ! is_array( $desc ) || ! isset( $desc['hash'] ) ) {
			return;
		}
		foreach ( self::description_record( $desc, $item_id ) as $key => $value ) {
			$product->update_meta_data( $key, $value );
		}
		$product->delete_meta_data( self::RESEND_FAILED_META );
	}

	/**
	 * Record what a description-only re-send has just put on eBay (3.34.0):
	 * the same record a push keeps, written to the table as it is, with no
	 * save of the product. A save would move the product's date_modified,
	 * and the re-send's own rule for a listing with no content hash reads
	 * that as the product changing after its last push.
	 *
	 * Not _ebay_export_last_pushed or _ebay_export_pushed_version: this is
	 * not a push, and nothing else of the listing was sent.
	 *
	 * @param int    $product_id The product.
	 * @param array  $desc       resend_description()'s answer, as sent.
	 * @param string $item_id    The listing it was sent to.
	 */
	public static function record_resend( $product_id, array $desc, $item_id ) {
		if ( ! isset( $desc['hash'] ) ) {
			return;
		}
		foreach ( self::description_record( $desc, $item_id ) as $key => $value ) {
			update_post_meta( (int) $product_id, $key, $value );
		}
		delete_post_meta( (int) $product_id, self::RESEND_FAILED_META );
	}

	/**
	 * The record of a description eBay has accepted, by meta key.
	 *
	 * @param array  $desc    build_listing_description()'s answer.
	 * @param string $item_id The listing it was sent to.
	 * @return array<string, string>
	 */
	private static function description_record( array $desc, $item_id ) {
		// As strings, which is how post meta comes back.
		return array(
			'_tcgiant_tpl_id'        => (string) (int) ( $desc['template_id'] ?? 0 ),
			'_tcgiant_tpl_ver'       => (string) (int) ( $desc['version'] ?? 0 ),
			'_tcgiant_tpl_hash_sent' => (string) ( $desc['tpl_hash'] ?? '' ),
			'_tcgiant_content_hash'  => (string) ( $desc['content_hash'] ?? '' ),
			'_tcgiant_desc_hash'     => (string) $desc['hash'],
			'_tcgiant_region_hash'   => (string) ( $desc['region_hash'] ?? '' ),
			// Which listing: a re-import cuts a content region only for the
			// listing the record is of (TCGiant_Sync_Mapper::sent_with_template()).
			'_tcgiant_tpl_item'      => (string) $item_id,
			'_tcgiant_desc_sent_at'  => (string) time(),
		);
	}

	/**
	 * What a template may say about a product, taken from what the item sends.
	 *
	 * @param WC_Product $product   Product being listed.
	 * @param array      $settings  Export settings.
	 * @param string     $title     The title the item sends.
	 * @param string     $ebay_only The eBay-only description, or ''.
	 * @return array
	 */
	private function template_facts( WC_Product $product, array $settings, $title, $ebay_only ) {
		$attributes = $this->attribute_rows( $product );

		$by_slug = array();
		foreach ( $attributes as $row ) {
			$by_slug[ $row['slug'] ] = $row['value'];
			// {{attr.brand}} as well as {{attr.pa_brand}} for a global attribute.
			if ( 0 === strpos( $row['slug'], 'pa_' ) && ! isset( $by_slug[ substr( $row['slug'], 3 ) ] ) ) {
				$by_slug[ substr( $row['slug'], 3 ) ] = $row['value'];
			}
		}

		return array(
			'title'             => (string) $title,
			'content_source'    => '' !== $ebay_only ? $ebay_only : $this->content_source( $product, $attributes ),
			'short_description' => (string) $product->get_short_description(),
			'sku'               => (string) $product->get_sku(),
			'attributes'        => $by_slug,
			'condition_name'    => $this->condition_name( $settings ),
			'grading'           => $this->grading_facts( $settings ),
			'specifics'         => $this->specifics_sent( $this->template_specifics( $product, $settings ) ),
			'variations'        => $product instanceof WC_Product_Variable ? $this->variation_specifics_set( $product ) : array(),
			'images'            => $this->description_image_urls( $product ),
		);
	}

	/**
	 * The website description, by build_description()'s fallback chain - long,
	 * short, attributes, name - but with attributes by their term names.
	 * build_description() lists a global attribute's term IDs, which the None
	 * path keeps so that it stays byte for byte what it was.
	 *
	 * @param WC_Product $product    Product.
	 * @param array      $attributes attribute_rows().
	 * @return string
	 */
	private function content_source( WC_Product $product, array $attributes ) {
		$desc = (string) $product->get_description();

		if ( '' === trim( $desc ) ) {
			$desc = (string) $product->get_short_description();
		}

		if ( '' === trim( $desc ) ) {
			$lines = array();
			foreach ( $attributes as $row ) {
				if ( '' !== $row['label'] && '' !== $row['value'] ) {
					$lines[] = '<strong>' . esc_html( $row['label'] ) . ':</strong> ' . esc_html( $row['value'] );
				}
			}
			$desc = implode( '<br>', $lines );
		}

		if ( '' === trim( $desc ) ) {
			$desc = esc_html( $product->get_name() );
		}

		return $desc;
	}

	/**
	 * Every attribute of the product - variation axes too - with its values by
	 * name, as build_specifics_map() reads them; not eBay's own condition
	 * (3.50.0, is_condition_attribute()).
	 *
	 * @param WC_Product $product Product.
	 * @return array[] slug, label, value.
	 */
	private function attribute_rows( WC_Product $product ) {
		$rows      = array();
		$condition = self::condition_attribute_names( $product );
		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute ) {
				continue;
			}
			// Not eBay's own condition (3.50.0): a template, and the
			// content hash, are as without it.
			if ( $condition && self::is_condition_attribute( $product, $attribute, $condition ) ) {
				continue;
			}
			if ( $attribute->is_taxonomy() ) {
				$values = wc_get_product_terms( $product->get_id(), $attribute->get_name(), array( 'fields' => 'names' ) );
			} else {
				$values = $attribute->get_options();
			}
			$values = array_filter( array_map( 'trim', array_map( 'strval', (array) $values ) ), function ( $value ) {
				return '' !== $value;
			} );

			// One made filterable from an item specific (3.35.0) keeps the
			// slug its custom attribute had: {{attr.brand}}, and the content
			// hash, as before.
			$was = class_exists( 'TCGiant_Sync_Filterable' ) ? TCGiant_Sync_Filterable::as_custom( $product, $attribute ) : null;

			$rows[] = array(
				'slug'  => sanitize_title( null !== $was ? $was['name'] : $attribute->get_name() ),
				'label' => (string) wc_attribute_label( $attribute->get_name(), $product ),
				'value' => implode( ', ', $values ),
			);
		}
		return $rows;
	}

	/**
	 * eBay's name for the condition the item sends.
	 *
	 * In a card or coin category with a condition type, build_item_xml() sends
	 * ConditionID 2750 (graded) or 4000 (ungraded) with descriptors; otherwise
	 * the condition chosen, named from the catalogue.
	 *
	 * @param array $settings Export settings.
	 * @return string
	 */
	private function condition_name( array $settings ) {
		$item_type = $settings['item_type'] ?? '';
		if ( self::is_descriptor_category( $settings['category_id'] ?? '', $item_type ) && ! empty( $settings['condition_type'] ) ) {
			if ( 'graded' === $settings['condition_type'] ) {
				return __( 'Graded', 'tcgiant-sync' );
			}
			$ungraded = self::get_ungraded_conditions( $settings['category_id'] ?? '', $item_type, $settings['category_name'] ?? '' );
			$value    = (string) ( $settings['ungraded_condition'] ?? '' );
			return isset( $ungraded[ $value ] ) ? __( 'Ungraded', 'tcgiant-sync' ) . ' - ' . $ungraded[ $value ] : __( 'Ungraded', 'tcgiant-sync' );
		}

		return (string) ( TCGiant_Sync_Catalog::CONDITIONS[ (string) ( $settings['condition_id'] ?? '' ) ] ?? '' );
	}

	/**
	 * The grading line, for a graded card or coin only: the same grader, grade
	 * and certificate number as the ConditionDescriptors.
	 *
	 * @param array $settings Export settings.
	 * @return array|false grader, grade, cert.
	 */
	private function grading_facts( array $settings ) {
		$item_type = $settings['item_type'] ?? '';
		if ( ! self::is_descriptor_category( $settings['category_id'] ?? '', $item_type ) || 'graded' !== ( $settings['condition_type'] ?? '' ) ) {
			return false;
		}

		$coins  = self::is_coins_category( $settings['category_id'] ?? '', $item_type, $settings['category_name'] ?? '' );
		$grader = ! empty( $settings['grader_id'] ) ? self::get_grader_name_by_id( $settings['grader_id'], $coins ? 'coins' : 'tcg' ) : '';
		$cert   = (string) ( $settings['cert_number'] ?? '' );

		$grading = array(
			'grader' => false !== $grader ? (string) $grader : '',
			'grade'  => (string) ( $settings['grade_value'] ?? '' ),
			// The first 20 characters for coins, 30 for cards: the descriptors' limits.
			'cert'   => substr( $cert, 0, $coins ? 20 : 30 ),
		);

		return '' === implode( '', $grading ) ? false : $grading;
	}

	/**
	 * Image addresses for the description: the site's own https attachment
	 * URLs, never eBay-hosted ones. Pictures eBay hosts expire when unused, and
	 * the listing's photos are shown above the description by eBay itself.
	 *
	 * @param WC_Product $product Product.
	 * @return string[]
	 */
	private function description_image_urls( WC_Product $product ) {
		$urls = array();
		foreach ( array_merge( array( (int) $product->get_image_id() ), array_map( 'intval', (array) $product->get_gallery_image_ids() ) ) as $id ) {
			if ( $id <= 0 || count( $urls ) >= TCGiant_Sync_Templates::MAX_IMAGE_N ) {
				continue;
			}
			$url = TCGiant_Sync_Templates::image_url( $id );
			if ( '' !== $url ) {
				$urls[] = $url;
			}
		}
		return array_values( array_unique( $urls ) );
	}

	/**
	 * How long an uploaded eBay Picture Services URL stays valid for reuse.
	 *
	 * eBay keeps unreferenced pictures for a limited period, so the cache is
	 * refreshed well inside that window rather than kept indefinitely. Since
	 * 3.49.2 eBay says when (the Media API's expirationDate): a copy eBay
	 * removes sooner is cached until a day before then, an hour at least
	 * (eps_picture_url()).
	 */
	const EPS_URL_TTL = 20 * DAY_IN_SECONDS;

	/**
	 * The photos each product's item was given in this push, by product ID:
	 * 'urls', the addresses it sends; 'left_out', the photos left out of them
	 * because the listing's others are on eBay (attachment ID => why);
	 * 'past_cap', how many of the product's photos are not sent for want of
	 * room; 'too_long', whether that room ran out by the addresses'
	 * length together (MAX_PICTURE_CHARS) rather than by their number; and
	 * 'no_address', the photos left out with nothing to send (3.28.5);
	 * 'ids', the photos 'urls' are, in the same order; and 'missing', why
	 * each photo before the limit that is not among them was left out
	 * (3.30.4).
	 *
	 * A relist builds its item twice in one push, and the second build sends
	 * what the first decided: nothing is uploaded again, or said again.
	 * Cleared at the start of every push, and of every build for Verify.
	 *
	 * @var array<int,array{urls:string[],left_out:array<int,string>,past_cap:int,too_long:bool,no_address:int[],ids:int[],missing:array<int,string>}>
	 */
	private $pictures_for = array();

	/**
	 * How long a listing's photo addresses may be together, as sent.
	 *
	 * eBay refuses a listing whose PictureURLs come to more than about 3975
	 * characters in all (PictureDetailsType; not verified here, and a seller
	 * reports about 4000). Twelve addresses never reached it; 24 long ones can
	 * - a CDN's, say, with the long names imported photos are given - so a
	 * listing stops short of it, with room to spare.
	 */
	const MAX_PICTURE_CHARS = 3900;

	/**
	 * The photos the last build held back from a revise, attachment ID => why.
	 *
	 * When any would be left out, a revise is sent no PictureDetails at all
	 * (build_item_xml()), and do_push() says so once eBay has answered.
	 * Empty when the build sent its photos as decided.
	 *
	 * @var array<int,string>
	 */
	private $pictures_held = array();

	/**
	 * Why a photo has no eBay copy when there is no file here to upload.
	 */
	const PICTURE_NOT_HERE = 'its file is not on this server';

	/**
	 * Whether a picture address is eBay's own (EPS, ebayimg.com): an imported
	 * photo kept on eBay by "Keep eBay-hosted URLs", or a copy uploaded here.
	 *
	 * @param string $url Picture address.
	 * @return bool
	 */
	private static function is_ebay_picture( $url ) {
		return 1 === preg_match( '#^https?://(?:[a-z0-9-]+\.)*ebayimg\.com(?::[0-9]+)?(?:[/?\#]|$)#i', (string) $url );
	}

	/**
	 * An attachment's eBay-hosted (EPS) copy: the cached one while it is
	 * fresh, otherwise uploaded now and cached.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $reason        Set, in plain words, when there is none.
	 * @return string The EPS URL, or '' when the photo could not be put on eBay.
	 */
	private function eps_picture_url( $attachment_id, &$reason ) {
		$reason = '';

		// Reuse a previous upload while it is still fresh, keyed to the file so
		// replacing the image invalidates it.
		$file       = get_attached_file( $attachment_id );
		$stamp      = $file && file_exists( $file ) ? (string) filemtime( $file ) : '0';
		$cached     = get_post_meta( $attachment_id, '_tcgiant_eps_url', true );
		$cached_key = get_post_meta( $attachment_id, '_tcgiant_eps_key', true );
		$cached_at  = (int) get_post_meta( $attachment_id, '_tcgiant_eps_time', true );

		if ( $cached && $cached_key === $stamp && ( time() - $cached_at ) < self::EPS_URL_TTL ) {
			// Its number kept on the photo, for one cached before 3.30.4.
			TCGiant_Sync_Own_Photos::remember( $attachment_id, (string) $cached );
			return (string) $cached;
		}

		// A cached copy past its time, or of a file since replaced, is still a
		// picture a listing may show: its number is kept on the photo before
		// the cache is written over (3.30.4).
		if ( $cached ) {
			TCGiant_Sync_Own_Photos::remember( $attachment_id, (string) $cached );
		}

		// Offloaded to a CDN, or deleted: nothing here to upload.
		if ( ! $file || ! file_exists( $file ) ) {
			$reason = self::PICTURE_NOT_HERE;
			return '';
		}

		// A staging copy puts nothing on eBay (3.28.0): the upload is not asked
		// for, and the photo is decided as one eBay would not take, for the
		// copy's reason. A copy cloned from the live shop still uses the
		// copies the live shop cached, above.
		$blocked = TCGiant_Sync_Environment::write_block();
		if ( $blocked ) {
			$reason                  = rtrim( $blocked->get_error_message(), '. ' );
			$this->upload_refusals[] = (string) $blocked->get_error_code();
			return '';
		}

		$api      = TCGiant_Sync_API::instance();
		$uploaded = $api->upload_picture( $file, get_the_title( $attachment_id ) );

		if ( is_wp_error( $uploaded ) ) {
			$reason                  = rtrim( $uploaded->get_error_message(), '. ' );
			$this->upload_refusals[] = (string) $uploaded->get_error_code();
			return '';
		}

		// Cached EPS_URL_TTL from now - unless eBay removes an unused copy
		// sooner (the Media API's expirationDate, 3.49.2): then dated back so
		// the copy is stale a day before eBay removes it, and the next push
		// uploads it again rather than send an address eBay no longer has.
		// One eBay says it removes in under a day, or already has, is kept an
		// hour all the same (fix round 1): the listing call that follows uses
		// it at once, and a used picture stays; stale at once, every build
		// would upload the photo again. The clock read once.
		$now     = time();
		$at      = $now;
		$expires = $api->picture_expires();
		if ( $expires > 0 ) {
			$at = max( min( $now, $expires - DAY_IN_SECONDS - self::EPS_URL_TTL ), $now - self::EPS_URL_TTL + HOUR_IN_SECONDS );
		}

		update_post_meta( $attachment_id, '_tcgiant_eps_url', $uploaded );
		update_post_meta( $attachment_id, '_tcgiant_eps_key', $stamp );
		update_post_meta( $attachment_id, '_tcgiant_eps_time', $at );

		// And its number, kept beside any earlier one (3.30.4): the cache keeps
		// the latest upload only, and a listing may still show an earlier one.
		// The image batch knows the photo by every one of them.
		TCGiant_Sync_Own_Photos::remember( $attachment_id, $uploaded );

		// Without a number the next sync may download the copy back as a new
		// photo - what 3.30.4 stopped - so an address it cannot be read from
		// is said, naming it, once a push (3.49.2: the Media API's addresses
		// are not shown in eBay's documentation).
		if ( '' === TCGiant_Sync_Own_Photos::number( $uploaded ) && ! $this->unnumbered_said ) {
			$this->unnumbered_said = true;
			TCGiant_Sync_Logger::log( sprintf(
				'%s: photo #%d was put on eBay at %s, an address TCGiant Sync cannot read eBay\'s picture number from, so a sync may download it back from eBay as a new photo.',
				self::said_for( $this->build_for ),
				$attachment_id,
				$uploaded
			), 'warning' );
		}

		return $uploaded;
	}

	/**
	 * Whether this push has said that an upload's address carries no picture
	 * number it can read (eps_picture_url(), 3.49.2): once a push.
	 *
	 * @var bool
	 */
	private $unnumbered_said = false;

	/**
	 * The photos a listing sends: the featured image, then the gallery, up to
	 * MAX_IMAGES.
	 *
	 * eBay refuses a whole listing whose photos mix its own (EPS) addresses
	 * with addresses on another site ("A mixture of Self Hosted and EPS
	 * pictures are not allowed"), so a listing's photos are never a mix,
	 * whatever the settings:
	 *
	 * - No photo already on eBay, "Host listing images on eBay?" off: each
	 *   photo's own address, exactly as 3.27.7 sent them.
	 * - No photo already on eBay, the setting on: each goes as its eBay copy,
	 *   uploaded in order or taken from the cache. At the first that cannot be
	 *   put on eBay - its upload failed, or its file is not on this server -
	 *   nothing more is uploaded, and every photo goes as its own address, with
	 *   one warning.
	 * - A photo already on eBay, with any setting - an imported photo kept there
	 *   by "Keep eBay-hosted URLs", whose own address is eBay's: the listing
	 *   goes all on eBay. Each other photo goes as its eBay copy, uploaded or
	 *   from the cache, even with the setting off; one that cannot be put on
	 *   eBay is left out. A new listing goes without it, with one warning a
	 *   push naming each. A revise would take it off the live listing, so
	 *   build_item_xml() sends that one no PictureDetails at all, and the push
	 *   warns once eBay has answered (do_push()).
	 *
	 * A photo with no address at all is left out, as it always was. The copies
	 * uploaded stay cached for later pushes.
	 *
	 * Every item built for eBay gets its PictureDetails from here: AddItem and
	 * AddFixedPriceItem, the two Revise calls, a new listing for an ended one,
	 * and both Verify calls. RelistItem and RelistFixedPriceItem send the
	 * product's photos only when they changed here since the listing had them
	 * (3.32.1), decided the same way (relist_photos(), through
	 * decide_pictures()); otherwise none, and eBay keeps the listing's own.
	 *
	 * A product with more photos than a listing has room for - MAX_IMAGES of
	 * them, MAX_PICTURE_CHARS of their addresses together - sends the first
	 * that fit, with one warning a push saying how many were not sent, and why.
	 *
	 * Decided once a push (the memo), and said once: here, for an item that is
	 * sent its photos. A revise sent none says so once eBay has answered, and a
	 * new listing made for an ended one says the rest (do_push()).
	 *
	 * @param WC_Product $product The WooCommerce product.
	 * @param bool       $revise  Whether the item goes to a Revise call.
	 * @return string[] Array of image URLs.
	 */
	private function get_product_image_urls( WC_Product $product, $revise = false ) {
		// A relist's second build sends what the first decided.
		$product_id = $product->get_id();
		if ( isset( $this->pictures_for[ $product_id ] ) ) {
			return $this->pictures_for[ $product_id ]['urls'];
		}

		$urls     = $this->decide_pictures( $product );
		$left_out = $this->pictures_for[ $product_id ]['left_out'];

		// A new listing whose main photo is not among them is not sent at all
		// (3.30.4): its refusal says why, and nothing more is said here.
		if ( ( ! $revise || ! $left_out ) && ! ( ! $revise && $this->main_photo_left_out( $product ) ) ) {
			if ( $left_out ) {
				TCGiant_Sync_Logger::warning( self::left_out_warning( $product_id, $left_out, $this->build_for ) );
			}
			$this->say_pictures_not_sent( $product_id );
		}

		return $urls;
	}

	/**
	 * get_product_image_urls()'s decision, made and kept for the push
	 * ($pictures_for), with nothing said: its caller says what it must.
	 * Split out in 3.32.1 for a relist, which is refused, with its own words,
	 * where a push's photo would be left out (relist_photos()).
	 *
	 * @param WC_Product $product The WooCommerce product.
	 * @return string[] The addresses to send.
	 */
	private function decide_pictures( WC_Product $product ) {
		$product_id = $product->get_id();
		$left_out   = array();
		$past_cap   = 0;
		$no_address = array();
		$sent_ids   = array();
		$missing    = array();
		$urls       = $this->decide_product_image_urls( $product, $left_out, $past_cap, $no_address, $sent_ids, $missing );

		// The addresses' length together, as sent: the list stops before the
		// first that would take it past MAX_PICTURE_CHARS, and the rest are not
		// sent either. Website addresses can reach it; eBay's are short.
		$too_long = false;
		$chars    = 0;
		foreach ( $urls as $i => $url ) {
			$chars += strlen( esc_url( $url ) );
			if ( $chars > self::MAX_PICTURE_CHARS ) {
				$past_cap += count( $urls ) - $i;
				$urls      = array_slice( $urls, 0, $i );
				$sent_ids  = array_slice( $sent_ids, 0, $i );
				$too_long  = true;
				break;
			}
		}

		$this->pictures_for[ $product_id ] = array( 'urls' => $urls, 'left_out' => $left_out, 'past_cap' => $past_cap, 'too_long' => $too_long, 'no_address' => $no_address, 'ids' => $sent_ids, 'missing' => $missing );

		return $urls;
	}

	/**
	 * A listing's PictureDetails for the addresses decided, the first
	 * MAX_IMAGES of them; '' for none - no photos, no PictureDetails at all:
	 * an empty one would tell eBay the listing has none. The one builder, for
	 * a push's item and a relist's alike.
	 *
	 * @param string[] $images Addresses, in order.
	 * @return string
	 */
	private static function picture_details_xml( array $images ) {
		if ( empty( $images ) ) {
			return '';
		}

		$picture_xml = '<PictureDetails>' . "\n";
		foreach ( array_slice( $images, 0, self::MAX_IMAGES ) as $url ) {
			$picture_xml .= "\t<PictureURL>" . esc_url( $url ) . "</PictureURL>\n";
		}
		return $picture_xml . '</PictureDetails>';
	}

	/**
	 * What an item sends of a product's photos, as a push records it once
	 * eBay has taken it (TCGiant_Sync_Own_Photos::record_push()): 'ids', the
	 * photos sent, in order; 'urls', their addresses as sent; 'shown', the
	 * photos the product shows, main photo first.
	 *
	 * @param WC_Product $product The product.
	 * @param string[]   $images  The addresses decided (get_product_image_urls()).
	 * @return array
	 */
	private function photos_sent_of( WC_Product $product, array $images ) {
		$sent_urls = array_values( array_slice( $images, 0, self::MAX_IMAGES ) );

		return array(
			'ids'   => array_slice( array_values( array_map( 'intval', (array) ( $this->pictures_for[ $product->get_id() ]['ids'] ?? array() ) ) ), 0, count( $sent_urls ) ),
			'urls'  => $sent_urls,
			'shown' => array_values( array_filter( array_merge( array( (int) $product->get_image_id() ), array_map( 'intval', (array) $product->get_gallery_image_ids() ) ) ) ),
		);
	}

	/**
	 * Whose words a photo warning is in: Verify's, a relist's own (3.32.1:
	 * "Bulk relist", "Auto-Relist"), or a push's.
	 *
	 * @param string $for build_for, or a warning's own.
	 * @return string
	 */
	private static function said_for( $for ) {
		$for = (string) $for;

		return 'Verify' === $for || false !== stripos( $for, 'relist' ) ? $for : 'Push';
	}

	/**
	 * The pictures of a listing as GetItem gives them, in eBay's order:
	 * PictureDetails.PictureURL, read as the import reads it
	 * (TCGiant_Sync_Ebay_Live::from_item(), TCGiant_Sync_Mapper's images). A
	 * variation's own pictures are not among them.
	 *
	 * @param array $item GetItem's Item.
	 * @return string[]
	 */
	private static function listing_pictures_of( array $item ) {
		if ( ! isset( $item['PictureDetails']['PictureURL'] ) ) {
			return array();
		}

		$pictures = array();
		foreach ( (array) $item['PictureDetails']['PictureURL'] as $url ) {
			$url = trim( TCGiant_Sync_API::scalar_value( $url ) );
			if ( '' !== $url ) {
				$pictures[] = $url;
			}
		}

		return $pictures;
	}

	/**
	 * The first picture's original address on the website, where GetItem
	 * gives one (PictureDetails.ExternalPictureURL): a listing sent its
	 * photos from the website. '' for none.
	 *
	 * @param array $item GetItem's Item.
	 * @return string
	 */
	private static function listing_external_of( array $item ) {
		if ( ! isset( $item['PictureDetails']['ExternalPictureURL'] ) ) {
			return '';
		}

		foreach ( (array) $item['PictureDetails']['ExternalPictureURL'] as $url ) {
			$url = trim( TCGiant_Sync_API::scalar_value( $url ) );
			if ( '' !== $url ) {
				return $url;
			}
		}

		return '';
	}

	/**
	 * A product's photos as a push sends them: the featured image, then the
	 * gallery, the first MAX_IMAGES.
	 *
	 * @param WC_Product $product The product.
	 * @return int[]
	 */
	private static function relist_photo_ids( WC_Product $product ) {
		$photos = array();
		foreach ( array_merge( array( (int) $product->get_image_id() ), array_map( 'intval', (array) $product->get_gallery_image_ids() ) ) as $id ) {
			if ( $id > 0 ) {
				$photos[] = $id;
			}
		}

		return array_slice( $photos, 0, self::MAX_IMAGES );
	}

	/**
	 * Whether an ended listing's pictures are the product's photos, each in
	 * its place (3.32.1): the featured image, then the gallery, up to
	 * MAX_IMAGES, as a push sends them, and as many of them as the listing
	 * has pictures. A picture is a photo's when its number is one the photo
	 * is on eBay as (TCGiant_Sync_Own_Photos::numbers_of(): an upload's, one
	 * learnt by place for this product, a cached copy's), or the number of
	 * the address the photo was downloaded from (_tcgiant_source_url: an
	 * imported photo, or an eBay stand-in; see TCGiant_Sync_Ebay_Live::
	 * photos_match()) - and its file has not changed since (fix round 1,
	 * relist_photo_changed()).
	 *
	 * A listing whose only picture GetItem gives as its original on the
	 * website (ExternalPictureURL, no PictureURL: GetItem's other possible
	 * shape for a listing sent from the website, see TCGiant_Sync_Own_Photos::
	 * learn_by_place()) is the same when the product has one photo, at that
	 * address (fix round 1).
	 *
	 * Null when it cannot be told: no pictures in eBay's answer, no photos on
	 * the product, or a picture whose address carries no number.
	 *
	 * @param WC_Product $product  The product.
	 * @param string[]   $pictures The listing's (listing_pictures_of()).
	 * @param string     $external Its ExternalPictureURL (listing_external_of()).
	 * @return bool|null
	 */
	private static function relist_photos_same( WC_Product $product, array $pictures, $external = '' ) {
		if ( ! $pictures && '' !== (string) $external ) {
			$photos = self::relist_photo_ids( $product );
			if ( ! $photos ) {
				return null;
			}
			$own = (string) wp_get_attachment_image_url( $photos[0], 'full' );

			return 1 === count( $photos ) && '' !== $own && preg_replace( '/\?.*$/', '', $own ) === preg_replace( '/\?.*$/', '', (string) $external );
		}

		$numbers = array_map( array( 'TCGiant_Sync_Own_Photos', 'number' ), array_values( $pictures ) );
		if ( ! $numbers || in_array( '', $numbers, true ) ) {
			return null;
		}

		$photos = self::relist_photo_ids( $product );
		if ( ! $photos ) {
			return null;
		}

		if ( count( $numbers ) !== count( $photos ) ) {
			return false;
		}

		foreach ( $photos as $i => $photo ) {
			$kind = TCGiant_Sync_Own_Photos::kind_of( $photo, $product->get_id(), $numbers[ $i ] );
			if ( '' === $kind || self::relist_photo_changed( $photo, $product->get_id(), $kind ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a photo's file changed under the same attachment since eBay was
	 * given the picture its number names (3.32.1 fix round 1), by the kind of
	 * number it matched (TCGiant_Sync_Own_Photos::kind_of()):
	 *
	 * - an upload's: the file is here and is not the one last uploaded - its
	 *   modified time is not the cache's key (_tcgiant_eps_key), exactly as a
	 *   push decides to upload it again (eps_picture_url()). Edited in
	 *   WordPress, or replaced in place by a plugin;
	 * - learnt by place, from a push from the website: its address is not
	 *   the one that push sent (the record's), as after an edit in WordPress,
	 *   which names a new file;
	 * - downloaded from the picture (an imported photo): edited in WordPress
	 *   since, as TCGiant_Sync_Ebay_Live::photos_match() tells it - the
	 *   original's sizes kept (_wp_attachment_backup_sizes), or the file named
	 *   "-e" and 13 digits.
	 *
	 * A file replaced in place that leaves no such trace - one a push from
	 * the website sent, or an imported one - is not seen, as photos_match()
	 * does not see it either.
	 *
	 * @param int    $photo      Photo.
	 * @param int    $product_id Product.
	 * @param string $kind       'upload', 'place' or 'source'.
	 * @return bool
	 */
	private static function relist_photo_changed( $photo, $product_id, $kind ) {
		if ( 'upload' === $kind ) {
			$key  = (string) get_post_meta( $photo, '_tcgiant_eps_key', true );
			$file = get_attached_file( $photo );

			return '' !== $key && $file && file_exists( $file ) && (string) filemtime( $file ) !== $key;
		}

		if ( 'place' === $kind ) {
			$record = get_post_meta( (int) $product_id, TCGiant_Sync_Own_Photos::PUSHED_META, true );
			$ids    = is_array( $record ) ? array_values( array_map( 'intval', (array) ( $record['ids'] ?? array() ) ) ) : array();
			$urls   = is_array( $record ) ? array_values( array_map( 'strval', (array) ( $record['urls'] ?? array() ) ) ) : array();
			$at     = array_search( (int) $photo, $ids, true );
			if ( false === $at || ! isset( $urls[ $at ] ) ) {
				return false;
			}

			return (string) wp_get_attachment_image_url( $photo, 'full' ) !== $urls[ $at ];
		}

		$backup = get_post_meta( $photo, '_wp_attachment_backup_sizes', true );

		return ! empty( $backup ) || 1 === preg_match( '/-e\d{13}\.[a-z0-9]+$/i', (string) get_post_meta( $photo, '_wp_attached_file', true ) );
	}

	/**
	 * What a product's photos are now, for the memo of a relist refused for
	 * them (RELIST_PHOTOS_MEMO): the photos a push would send, each with its
	 * file's modified time, and the photo-hosting setting. Any change - a
	 * photo added, taken off, moved or edited - is a new state.
	 *
	 * @param WC_Product $product The product.
	 * @return string
	 */
	public static function relist_photos_state( WC_Product $product ) {
		$state = array();
		foreach ( self::relist_photo_ids( $product ) as $id ) {
			$file    = get_attached_file( $id );
			$state[] = array( $id, $file && file_exists( $file ) ? (string) filemtime( $file ) : '0' );
		}
		$settings = get_option( 'tcgiant_sync_ebay_settings', array() );
		$state[]  = ! empty( $settings['host_images_on_ebay'] );

		return md5( (string) wp_json_encode( $state ) );
	}

	/**
	 * Whether a product's relist was refused for its photos as they are now,
	 * of this listing, within RELIST_PHOTOS_MEMO_DAYS (RELIST_PHOTOS_MEMO):
	 * Auto-Relist leaves it until then (TCGiant_Sync_Cron::
	 * auto_relist_ended_items()).
	 *
	 * @param WC_Product $product      The product.
	 * @param string     $ebay_item_id Its ended listing.
	 * @return bool
	 */
	public static function relist_photos_refused( WC_Product $product, $ebay_item_id ) {
		$memo = explode( '>', (string) get_post_meta( $product->get_id(), self::RELIST_PHOTOS_MEMO, true ) );

		return 3 === count( $memo )
			&& (string) $ebay_item_id === $memo[0]
			&& self::relist_photos_state( $product ) === $memo[1]
			&& (int) $memo[2] > time() - self::RELIST_PHOTOS_MEMO_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * On a product whose relist was refused for its photos (3.32.1 fix round
	 * 1): "<listing>><relist_photos_state()>><when>". Auto-Relist does not
	 * ask eBay again for it - no GetItem, no upload - until the listing or
	 * its photos change, or RELIST_PHOTOS_MEMO_DAYS pass (fix round 2,
	 * relist_photos_refused()). Not written when an upload failed for a
	 * reason that passes - the day's calls, the token, eBay out of reach -
	 * which the next run tries again.
	 */
	const RELIST_PHOTOS_MEMO = '_ebay_relist_photos_refused';

	/**
	 * How long Auto-Relist leaves a product refused for its photos, its
	 * photos unchanged, before it asks again (3.32.1 fix round 2): a
	 * refusal remembered by mistake stops it no longer than this.
	 */
	const RELIST_PHOTOS_MEMO_DAYS = 7;

	/**
	 * Upload refusals that stay as they are until the photo changes: eBay
	 * refused the picture itself (upload_failed: TCGiant_Sync_API::
	 * upload_picture() gives its call limit, a token it will not take and a
	 * failure on its side codes of their own since fix round 2; since
	 * 3.49.2, on the Media API, upload_failed is an HTTP 413, 415 or 422, or
	 * a 400 carrying the Media API's own error, and never getImage's answer -
	 * TCGiant_Sync_API::upload_refusal()), or there is no file to read. Any
	 * other - the day's calls spent, no token, eBay out of reach - passes.
	 */
	const LASTING_UPLOAD_REFUSALS = array( 'upload_failed', 'file_missing' );

	/**
	 * The error codes of the uploads refused while a relist decided its
	 * photos (eps_picture_url()).
	 *
	 * @var string[]
	 */
	private $upload_refusals = array();

	/**
	 * Whether the last relist_ended_listing() decided photos to send, which
	 * may upload: Bulk Relist ends its request after such a product
	 * (TCGiant_Sync_Jobs::ajax_process_batch(), 3.32.1 fix round 1).
	 *
	 * @var bool
	 */
	private $relist_decided_photos = false;

	/**
	 * Whether the last relist_ended_listing() decided photos to send.
	 *
	 * @return bool
	 */
	public function relist_decided_photos() {
		return $this->relist_decided_photos;
	}

	/**
	 * What a relist sends of the product's photos (3.32.1). Until 3.32.1 a
	 * relist sent none, and eBay put the listing back up with the photos it
	 * had. A shop that reuses a product for a new coin - new photos, a new
	 * price - relisted it with the sold coin's photos; the next import read
	 * them back as the old photos, still in the Media Library, and the
	 * product showed the old coin again.
	 *
	 * Now, when the listing's pictures are not the product's photos
	 * (relist_photos_same()), the product's photos go, decided exactly as a
	 * push decides them (decide_pictures(): all on eBay or all from the
	 * website, never a mix; uploaded with "Host listing images on eBay?" on,
	 * each upload's number kept on its photo; on a staging copy, nothing
	 * uploaded), and they are recorded as a push records them
	 * (relist_ended_listing()), so the next import knows eBay's copies of
	 * them and downloads nothing.
	 *
	 * Refused before eBay, never relisted with the old photos:
	 *
	 * - before anything is decided or uploaded, when the product shows
	 *   copies of its own photos that a sync downloaded from eBay after a push
	 *   from the website before 3.30.4 (fix round 1,
	 *   TCGiant_Sync_Own_Photos::copies_shown()): sent, they would go on the
	 *   live listing beside the photos they copy. The refusal names the
	 *   copies (fix round 2): Image Cleanup's list of such products is made
	 *   once and may not have it. A product showing such copies in place of
	 *   its photos is the same as its listing (each copy is the download of
	 *   the picture in its place), so nothing is sent for it, as before;
	 * - when a photo would be left out because the others are on eBay, the
	 *   main photo cannot go (main_photo_left_out()), or nothing can go.
	 *
	 * Said in the log and in the refusal, with what to do; and kept on the
	 * product (RELIST_PHOTOS_MEMO) unless an upload failed for a reason that
	 * passes.
	 *
	 * The listing's own pictures only: a variation listing's
	 * VariationSpecificPictureSet is not sent, and stays as eBay has it.
	 *
	 * @param WC_Product $product      The product.
	 * @param array      $item         GetItem's Item for the ended listing.
	 * @param string     $ebay_item_id The ended listing.
	 * @param string     $source       For the log, e.g. "Bulk relist".
	 * @return array|null|WP_Error Null to send none, as before 3.32.1; or
	 *                             'xml', the PictureDetails, and 'sent', for
	 *                             the record; or the refusal.
	 */
	private function relist_photos( WC_Product $product, array $item, $ebay_item_id, $source ) {
		$pictures = self::listing_pictures_of( $item );
		if ( false !== self::relist_photos_same( $product, $pictures, self::listing_external_of( $item ) ) ) {
			return null;
		}

		$product_id = $product->get_id();

		// Copies of its own photos, left by the sync before 3.30.4: refused
		// before anything is decided or uploaded, the copies named (fix round
		// 2) - the last of the photos it shows - as Image Cleanup's list of
		// them may not name the product.
		$shown_ids = self::relist_photo_ids( $product );
		$copies    = $pictures ? TCGiant_Sync_Own_Photos::copies_shown( $product_id, $pictures, $shown_ids ) : 0;
		if ( $copies > 0 ) {
			$named = array();
			foreach ( array_slice( $shown_ids, -$copies ) as $id ) {
				$named[] = '#' . (int) $id;
			}
			return $this->refuse_relist_photos(
				$product,
				$ebay_item_id,
				$source,
				sprintf(
					/* translators: 1: the copies' attachment IDs, e.g. "photos #8003, #8004" */
					__( 'it shows copies of its own photos that a sync downloaded from eBay (%1$s), and a relist would put them on eBay beside the photos they copy. Remove the copies from its photos, then use Update eBay Listing', 'tcgiant-sync' ),
					1 === count( $named )
						/* translators: 1: an attachment ID, e.g. "#8004" */
						? sprintf( __( 'photo %1$s', 'tcgiant-sync' ), $named[0] )
						/* translators: 1: attachment IDs, e.g. "#8003, #8004" */
						: sprintf( __( 'photos %1$s', 'tcgiant-sync' ), implode( ', ', $named ) )
				),
				true
			);
		}

		// Decided afresh (decide_pictures() writes the push's memo over any
		// kept), and said in the relist's own words.
		$this->relist_decided_photos = true;
		$this->upload_refusals       = array();
		$this->unnumbered_said       = false;
		$was                         = $this->build_for;
		$this->build_for             = (string) $source;

		$images  = $this->decide_pictures( $product );
		$decided = $this->pictures_for[ $product_id ];
		$main    = $this->main_photo_left_out( $product );

		$why  = '';
		$then = __( 'Use Update eBay Listing to list it with its photos as they are now', 'tcgiant-sync' );
		if ( $decided['left_out'] ) {
			$named = array();
			foreach ( $decided['left_out'] as $id => $reason ) {
				$named[] = sprintf( '#%d (%s)', (int) $id, $reason );
			}
			$why = 1 === count( $named )
				/* translators: 1: a photo's ID, with why */
				? sprintf( __( 'photo %1$s could not be put on eBay, and its other photos are on eBay, which does not accept a mix', 'tcgiant-sync' ), $named[0] )
				/* translators: 1: photo IDs, each with why */
				: sprintf( __( 'photos %1$s could not be put on eBay, and its other photos are on eBay, which does not accept a mix', 'tcgiant-sync' ), implode( ', ', $named ) );
		} elseif ( $main ) {
			$main_id = (int) $product->get_image_id();
			$reason  = (string) ( $decided['missing'][ $main_id ] ?? '' );
			$why     = sprintf(
				/* translators: 1: attachment ID, 2: why */
				__( 'its main photo (#%1$d) could not be put on eBay (%2$s)', 'tcgiant-sync' ),
				$main_id,
				'' !== $reason ? $reason : __( 'it could not be sent', 'tcgiant-sync' )
			);
			$then    = __( 'Use Update eBay Listing to list it with its photos as they are now, once the main photo can be put on eBay, or choose another main photo', 'tcgiant-sync' );
		} elseif ( ! $images ) {
			$why = __( 'none of them could be sent to eBay', 'tcgiant-sync' );
		}

		$this->build_for = $was;

		if ( '' !== $why ) {
			return $this->refuse_relist_photos(
				$product,
				$ebay_item_id,
				$source,
				sprintf(
					/* translators: 1: eBay item ID, 2: what could not go, 3: what to do */
					__( 'its photos changed here since eBay listing %1$s had them, but %2$s, so a relist would put it back up with its old photos. %3$s', 'tcgiant-sync' ),
					$ebay_item_id,
					$why,
					$then
				),
				! array_diff( $this->upload_refusals, self::LASTING_UPLOAD_REFUSALS )
			);
		}

		// Going: what a push says of the photos it had no room or nothing
		// to send for.
		$this->build_for = (string) $source;
		$this->say_pictures_not_sent( $product_id );
		$this->build_for = $was;

		return array(
			'xml'  => self::picture_details_xml( $images ),
			'sent' => $this->photos_sent_of( $product, $images ),
		);
	}

	/**
	 * Whether a relist call's error says eBay did not make the relist (3.32.1
	 * fix round 1): this site sent nothing - a staging copy, the day's calls,
	 * no token - or eBay answered and refused it. Not when eBay may have made
	 * it with its answer lost: no answer at all, one that could not be read,
	 * or eBay saying the request was a second sending of one it has already
	 * taken (a UUID used before, error 488, DuplicateInvocationDetails) - which
	 * is what a timeout and the same request sent again
	 * (TCGiant_Sync_API::request_with_retry()) comes back as. Asked only of a
	 * request that went once (fix round 2): one sent again may have been
	 * made by eBay whatever its last answer says (TCGiant_Sync_API::
	 * resends()). Also what TCGiant_Sync_Shop_Categories::refused_for() asks
	 * of any item (3.33.0 fix round 2).
	 *
	 * @param WP_Error $error The relist call's error.
	 * @return bool
	 */
	public static function relist_not_made( WP_Error $error ) {
		$code = (string) $error->get_error_code();
		if ( in_array( $code, array( 'staging_blocked', 'rate_limited', 'no_token' ), true ) ) {
			return true;
		}
		if ( 'api_error' !== $code ) {
			return false;
		}

		$data = $error->get_error_data();
		if ( is_array( $data ) && isset( $data['DuplicateInvocationDetails'] ) ) {
			return false;
		}
		$errors = is_array( $data ) && isset( $data['Errors'] ) ? (array) $data['Errors'] : array();
		if ( isset( $errors['ErrorCode'] ) || isset( $errors['ShortMessage'] ) || isset( $errors['LongMessage'] ) ) {
			$errors = array( $errors );
		}
		foreach ( $errors as $one ) {
			if ( is_array( $one ) && '488' === TCGiant_Sync_API::scalar_value( $one['ErrorCode'] ?? '' ) ) {
				return false;
			}
		}

		return false === stripos( $error->get_error_message(), 'UUID' );
	}

	/**
	 * Whether eBay refused a relist in a way its listing options may have
	 * caused, so that it may go once more without them (3.38.0 fix round 2,
	 * relist_ended_listing()): eBay answered and refused it (api_error, and
	 * never a second sending of one it already took - relist_not_made()),
	 * the request went once (one sent again after a timeout or a 5xx may
	 * have been made by eBay - TCGiant_Sync_API::resends()), and not as a
	 * listing that has ended. Not a refusal this site made itself - the
	 * day's calls, a staging copy, no token - nor no answer at all: nothing
	 * about the listing options there.
	 *
	 * @param mixed $result  The relist call's answer.
	 * @param int   $resends TCGiant_Sync_API::resends() from just before it went.
	 * @return bool
	 */
	private static function refused_with_options( $result, $resends ) {
		return is_wp_error( $result )
			&& 'api_error' === $result->get_error_code()
			&& self::relist_not_made( $result )
			&& TCGiant_Sync_API::instance()->resends() === (int) $resends
			&& ! self::is_ended_listing_error( $result );
	}

	/**
	 * Refuse a relist for its photos: logged as a warning, in the reason's
	 * own words, and remembered for Auto-Relist (RELIST_PHOTOS_MEMO) when it
	 * lasts until the photos change.
	 *
	 * @param WC_Product $product      The product.
	 * @param string     $ebay_item_id The ended listing.
	 * @param string     $source       For the log.
	 * @param string     $refusal      Why, in plain words.
	 * @param bool       $lasting      Whether it lasts until the photos change.
	 * @return WP_Error
	 */
	private function refuse_relist_photos( WC_Product $product, $ebay_item_id, $source, $refusal, $lasting ) {
		TCGiant_Sync_Logger::warning( sprintf( '%1$s: WC #%2$d was not relisted: %3$s.', $source, $product->get_id(), $refusal ) );
		if ( $lasting ) {
			update_post_meta( $product->get_id(), self::RELIST_PHOTOS_MEMO, (string) $ebay_item_id . '>' . self::relist_photos_state( $product ) . '>' . time() );
		} else {
			delete_post_meta( $product->get_id(), self::RELIST_PHOTOS_MEMO );
		}

		return new WP_Error( 'relist_refused', $refusal );
	}

	/**
	 * Why a new listing built from this push's decision would go without the
	 * product's main photo (3.30.4), as the push's refusal: the main photo is
	 * not the first photo decided. Null when it is there, or when the
	 * product has no main photo of its own to go without.
	 *
	 * @param WC_Product $product The product.
	 * @return WP_Error|null
	 */
	private function main_photo_left_out( WC_Product $product ) {
		$main    = (int) $product->get_image_id();
		$decided = $this->pictures_for[ $product->get_id() ] ?? null;

		if ( $main < 1 || ! is_array( $decided ) || $main === (int) ( $decided['ids'][0] ?? 0 ) ) {
			return null;
		}

		$why = (string) ( $decided['missing'][ $main ] ?? '' );
		if ( '' === $why ) {
			$why = __( 'it could not be sent', 'tcgiant-sync' );
		}

		$then = self::PICTURE_NOT_HERE === $why
			? __( 'Push it again once the photo\'s file is back on this server, or choose another main photo.', 'tcgiant-sync' )
			: __( 'Push it again once the photo can be put on eBay, or choose another main photo.', 'tcgiant-sync' );

		return new WP_Error(
			'main_photo_left_out',
			sprintf(
				/* translators: 1: attachment ID, 2: why, 3: what to do */
				__( 'Cannot list on eBay: this product\'s main photo (#%1$d) could not be put on eBay (%2$s), and a new listing without it would show another photo first. Nothing was sent to eBay. %3$s', 'tcgiant-sync' ),
				$main,
				$why,
				$then
			)
		);
	}

	/**
	 * Logs the warning for the photos this push's decision had no room for,
	 * when it had any: past MAX_IMAGES, or past MAX_PICTURE_CHARS together.
	 * And the one for those it had nothing to send for (3.28.5): no address
	 * on the website and no copy on eBay, which a revise takes off the live
	 * listing.
	 *
	 * @param int $product_id Product.
	 */
	private function say_pictures_not_sent( $product_id ) {
		$decided = $this->pictures_for[ (int) $product_id ] ?? null;
		if ( $decided && $decided['past_cap'] > 0 ) {
			TCGiant_Sync_Logger::warning( self::past_cap_warning( (int) $product_id, $decided['past_cap'], count( $decided['urls'] ), $decided['too_long'], $this->build_for ) );
		}
		if ( $decided && ! empty( $decided['no_address'] ) ) {
			TCGiant_Sync_Logger::warning( self::no_address_warning( (int) $product_id, $decided['no_address'], $this->build_for ) );
		}
	}

	/**
	 * The one warning a push gives for the photos it left out because there
	 * was nothing to send: no address on the website - an attachment since
	 * deleted, say - and no copy on eBay.
	 *
	 * @param int    $product_id Product.
	 * @param int[]  $ids        Attachment IDs.
	 * @param string $for        'Push' or 'Verify', or a relist's source
	 *                           (3.32.1, said_for()).
	 * @return string
	 */
	private static function no_address_warning( $product_id, array $ids, $for = 'Push' ) {
		$for = self::said_for( $for );

		if ( 1 === count( $ids ) ) {
			return sprintf(
				'%3$s: photo #%1$d of WC #%2$d was left out of the listing: it has no address on your website and no copy on eBay. If it was deleted, take it off the product.',
				reset( $ids ),
				$product_id,
				$for
			);
		}

		return sprintf(
			'%3$s: photos %1$s of WC #%2$d were left out of the listing: they have no address on your website and no copy on eBay. If they were deleted, take them off the product.',
			'#' . implode( ', #', array_map( 'intval', $ids ) ),
			$product_id,
			$for
		);
	}

	/**
	 * The decision get_product_image_urls() describes, made afresh.
	 *
	 * @param WC_Product        $product  The WooCommerce product.
	 * @param array<int,string> $left_out Set to the photos left out because the
	 *                                    listing's others are on eBay, ID => why.
	 * @param int               $past_cap Set to how many photos come after the
	 *                                    first MAX_IMAGES, not sent.
	 * @param int[]             $no_address Set to the photos within them left
	 *                                    out with nothing to send: no address
	 *                                    on the website, no copy on eBay.
	 * @param int[]             $sent_ids Set to the photos the addresses
	 *                                    returned are, in the same order.
	 * @param array<int,string> $missing  Set to why each photo before the
	 *                                    limit that is not among them was
	 *                                    left out (3.30.4).
	 * @return string[]
	 */
	private function decide_product_image_urls( WC_Product $product, &$left_out, &$past_cap, &$no_address = array(), &$sent_ids = array(), &$missing = array() ) {
		$ids = array();

		// Featured image, then the gallery.
		$thumb_id = (int) $product->get_image_id();
		if ( $thumb_id ) {
			$ids[] = $thumb_id;
		}
		foreach ( $product->get_gallery_image_ids() as $img_id ) {
			$ids[] = (int) $img_id;
		}

		// Each photo's own address, as 3.27.7 sent them with the setting off.
		$site_past = 0;
		$site_none = array();
		$site_ids  = array();
		$site      = $this->site_picture_urls( $ids, $site_past, $site_none, $site_ids );
		$sent_ids  = array();
		$missing   = array();
		$no_site   = array_fill_keys( $site_none, __( 'it has no address on your website and no copy on eBay', 'tcgiant-sync' ) );

		$on_ebay = false;
		foreach ( $site as $url ) {
			if ( self::is_ebay_picture( $url ) ) {
				$on_ebay = true;
				break;
			}
		}

		$settings = get_option( 'tcgiant_sync_ebay_settings', array() );
		if ( ! $on_ebay && empty( $settings['host_images_on_ebay'] ) ) {
			$past_cap   = $site_past;
			$no_address = $site_none;
			$sent_ids   = $site_ids;
			$missing    = $no_site;
			return $site;
		}

		$product_id = $product->get_id();
		$urls       = array();
		$reason     = '';
		foreach ( $ids as $id ) {
			// Already on eBay: its own address is eBay's.
			$own = (string) wp_get_attachment_image_url( $id, 'full' );

			// Past eBay's limit: not sent, and counted for the warning.
			if ( count( $urls ) >= self::MAX_IMAGES ) {
				if ( '' !== $own ) {
					$past_cap++;
				}
				continue;
			}

			if ( self::is_ebay_picture( $own ) ) {
				$urls[]     = $own;
				$sent_ids[] = $id;
				continue;
			}

			$eps = $this->eps_picture_url( $id, $reason );
			if ( '' !== $eps ) {
				$urls[]     = $eps;
				$sent_ids[] = $id;
				continue;
			}

			// No copy on eBay and no address on the website either - an
			// attachment since deleted, say: there is nothing to send, so it is
			// left out, as it always was. When eBay refused its upload, the log
			// says so, as 3.27.7's did; when there was no file to upload, one
			// warning a push names them all (3.28.5).
			if ( '' === $own ) {
				if ( self::PICTURE_NOT_HERE !== $reason ) {
					TCGiant_Sync_Logger::log( sprintf(
						'eBay picture upload failed for attachment #%d (%s). It has no address on this site either, so it is left out of the listing.',
						$id,
						$reason
					) );
					$missing[ $id ] = $reason;
				} else {
					$no_address[]   = $id;
					$missing[ $id ] = __( 'it has no address on your website and no copy on eBay', 'tcgiant-sync' );
				}
				continue;
			}

			// Other photos of this listing are on eBay already, so this one
			// cannot go as its own address beside them.
			if ( $on_ebay ) {
				$left_out[ $id ] = $reason;
				$missing[ $id ]  = $reason;
				continue;
			}

			TCGiant_Sync_Logger::warning( sprintf(
				'%4$s: photo #%1$d of WC #%2$d could not be put on eBay (%3$s), so this listing\'s photos are all sent from your website. eBay does not accept a mix.',
				$id,
				$product_id,
				$reason,
				self::said_for( $this->build_for )
			) );

			$past_cap   = $site_past;
			$no_address = $site_none;
			$sent_ids   = $site_ids;
			$missing    = $no_site;
			return $site;
		}

		return $urls;
	}

	/**
	 * The one warning a push gives when a product has more photos than a
	 * listing has room for.
	 *
	 * @param int  $product_id Product.
	 * @param int  $not_sent   How many were not sent.
	 * @param int  $sent       How many were.
	 * @param bool   $too_long   Whether the addresses' length together, rather
	 *                           than their number, left no room.
	 * @param string $for        'Push' or 'Verify', or a relist's source
	 *                           (3.32.1, said_for()).
	 * @return string
	 */
	private static function past_cap_warning( $product_id, $not_sent, $sent, $too_long, $for = 'Push' ) {
		$for = self::said_for( $for );

		if ( $too_long ) {
			if ( 1 === (int) $not_sent ) {
				return sprintf(
					'%4$s: the photo addresses of WC #%1$d are too long together for eBay, which takes about 4,000 characters of them in one listing, so the one after the first %2$d was not sent.',
					$product_id,
					$sent,
					$not_sent,
					$for
				);
			}

			return sprintf(
				'%4$s: the photo addresses of WC #%1$d are too long together for eBay, which takes about 4,000 characters of them in one listing, so the %3$d after the first %2$d were not sent.',
				$product_id,
				$sent,
				$not_sent,
				$for
			);
		}

		if ( 1 === (int) $not_sent ) {
			return sprintf(
				'%4$s: WC #%1$d has more photos than the %2$d eBay takes in one listing, so the one after the first %2$d was not sent.',
				$product_id,
				self::MAX_IMAGES,
				$not_sent,
				$for
			);
		}

		return sprintf(
			'%4$s: WC #%1$d has more photos than the %2$d eBay takes in one listing, so the %3$d after the first %2$d were not sent.',
			$product_id,
			self::MAX_IMAGES,
			$not_sent,
			$for
		);
	}

	/**
	 * The one warning a push gives for the photos it left out of a listing
	 * whose other photos are on eBay.
	 *
	 * @param int                $product_id Product.
	 * @param array<int,string>  $left_out   Attachment ID => why.
	 * @param string             $for        'Push' or 'Verify'.
	 * @return string
	 */
	private static function left_out_warning( $product_id, array $left_out, $for = 'Push' ) {
		$for    = 'Verify' === $for ? 'Verify' : 'Push';
		$names  = array();
		$detail = array();
		foreach ( $left_out as $id => $reason ) {
			$names[]  = '#' . $id;
			$detail[] = '#' . $id . ': ' . $reason;
		}

		if ( 1 === count( $names ) ) {
			return sprintf(
				'%4$s: photo %1$s of WC #%2$d was left out of the listing: it could not be put on eBay (%3$s), and the listing\'s other photos are on eBay, which does not accept a mix.',
				$names[0],
				$product_id,
				reset( $left_out ),
				$for
			);
		}

		return sprintf(
			'%4$s: photos %1$s of WC #%2$d were left out of the listing: they could not be put on eBay (%3$s), and the listing\'s other photos are on eBay, which does not accept a mix.',
			implode( ', ', $names ),
			$product_id,
			implode( '; ', $detail ),
			$for
		);
	}

	/**
	 * The one warning a push gives when its revise was sent no photos, so that
	 * none came off the live listing (build_item_xml()).
	 *
	 * It says when the listing's photos will change again. For an upload that
	 * failed, with the next push that can upload it. For a photo whose file is
	 * not on this server - an offloader moved it, say - no push can, so the
	 * listing's photos, the shop's own changes to them included, stay as they
	 * are until the file is back or the photo is taken off the product.
	 *
	 * @param int               $product_id Product.
	 * @param array<int,string> $held       Attachment ID => why.
	 * @return string
	 */
	private static function photos_unchanged_warning( $product_id, array $held ) {
		$names  = array();
		$detail = array();
		$absent = array();
		foreach ( $held as $id => $reason ) {
			$names[]  = '#' . $id;
			$detail[] = '#' . $id . ': ' . $reason;
			if ( self::PICTURE_NOT_HERE === $reason ) {
				$absent[] = '#' . $id;
			}
		}

		if ( ! $absent ) {
			$then = 1 === count( $names )
				? 'It goes on the listing with the next push that can upload it.'
				: 'They go on the listing with the next push that can upload them.';
		} elseif ( 1 === count( $absent ) ) {
			$then = sprintf( 'The listing\'s photos stay as they are until the file of %s is back on this server or that photo is taken off the product.', $absent[0] );
		} else {
			$then = sprintf( 'The listing\'s photos stay as they are until the files of %s are back on this server or those photos are taken off the product.', implode( ', ', $absent ) );
		}

		if ( 1 === count( $names ) ) {
			return sprintf(
				'Push: photo %s of WC #%d could not be put on eBay (%s), so the listing\'s photos were not changed this time: its other photos are on eBay, which does not accept a mix. %s',
				$names[0],
				$product_id,
				reset( $held ),
				$then
			);
		}

		return sprintf(
			'Push: photos %s of WC #%d could not be put on eBay (%s), so the listing\'s photos were not changed this time: its other photos are on eBay, which does not accept a mix. %s',
			implode( ', ', $names ),
			$product_id,
			implode( '; ', $detail ),
			$then
		);
	}

	/**
	 * The photos' own addresses, as a listing sends them with "Host listing
	 * images on eBay?" off and none of them on eBay.
	 *
	 * @param int[] $ids      Attachment IDs, the featured image first.
	 * @param int   $past_cap Set to how many with an address come after the
	 *                        first MAX_IMAGES, and so are not among them.
	 * @param int[] $none     Set to those with no address, before that.
	 * @param int[] $sent     Set to the photos the addresses are, in order (3.30.4).
	 * @return string[]
	 */
	private function site_picture_urls( array $ids, &$past_cap = 0, &$none = array(), &$sent = array() ) {
		$urls     = array();
		$past_cap = 0;
		$none     = array();
		$sent     = array();
		foreach ( $ids as $id ) {
			$src = wp_get_attachment_image_url( $id, 'full' );
			if ( ! $src ) {
				if ( count( $urls ) < self::MAX_IMAGES ) {
					$none[] = (int) $id;
				}
				continue;
			}
			if ( count( $urls ) >= self::MAX_IMAGES ) {
				$past_cap++;
				continue;
			}
			$urls[] = $src;
			$sent[] = (int) $id;
		}
		return $urls;
	}

	/**
	 * Get cached business policies, or fetch fresh from eBay.
	 *
	 * Policies are stored permanently in wp_options. They only refresh when
	 * the user explicitly clicks "Fetch eBay Policies" (which calls clear_policy_cache()).
	 *
	 * @param string $type One of 'fulfillment', 'return', 'payment'.
	 * @return array|WP_Error Array of policy objects, or WP_Error on failure.
	 */
	public static function get_policies( $type ) {
		$option_key = 'tcgiant_export_policies_' . $type;
		$cached     = get_option( $option_key, false );

		if ( false !== $cached && is_array( $cached ) && ! empty( $cached ) ) {
			return $cached;
		}

		$api = TCGiant_Sync_API::instance();

		switch ( $type ) {
			case 'fulfillment':
				$response = $api->get_fulfillment_policies();
				$key      = 'fulfillmentPolicies';
				$id_field = 'fulfillmentPolicyId';
				break;
			case 'return':
				$response = $api->get_return_policies();
				$key      = 'returnPolicies';
				$id_field = 'returnPolicyId';
				break;
			case 'payment':
				$response = $api->get_payment_policies();
				$key      = 'paymentPolicies';
				$id_field = 'paymentPolicyId';
				break;
			default:
				return new WP_Error( 'invalid_policy_type', 'Invalid policy type: ' . $type );
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$policies = array();
		if ( isset( $response[ $key ] ) && is_array( $response[ $key ] ) ) {
			foreach ( $response[ $key ] as $policy ) {
				$row = array(
					'id'   => $policy[ $id_field ] ?? '',
					'name' => $policy['name'] ?? 'Unknown Policy',
				);

				// What a listing template's policy blocks say, kept from this same
				// answer, so they cost no call of their own and a description
				// never asks eBay anything (TCGiant_Sync_Template_Policies). The
				// field names are eBay's Account API v1 ReturnPolicy and
				// FulfillmentPolicy, checked against its specification:
				// https://developer.ebay.com/api-docs/master/sell/account/openapi/3/sell_account_v1_oas3.json
				if ( 'return' === $type ) {
					$row['returns_accepted']  = isset( $policy['returnsAccepted'] ) ? (bool) $policy['returnsAccepted'] : null;
					$row['return_period']     = self::time_duration( $policy['returnPeriod'] ?? null );
					$row['return_cost_payer'] = is_string( $policy['returnShippingCostPayer'] ?? null ) ? $policy['returnShippingCostPayer'] : '';
				} elseif ( 'fulfillment' === $type ) {
					$row['handling_time'] = self::time_duration( $policy['handlingTime'] ?? null );
				}

				// Which listings the policy is for, where eBay says (3.28.9):
				// categoryTypes' names, MOTORS_VEHICLES and/or
				// ALL_EXCLUDING_MOTORS_VEHICLES. An eBay Motors Parts &
				// Accessories push refuses one for motor vehicles only
				// (TCGiant_Sync_Motors::problems()), and since 3.29.2 an
				// ordinary push from a shop on eBay US does too.
				$types = array();
				foreach ( is_array( $policy['categoryTypes'] ?? null ) ? $policy['categoryTypes'] : array() as $category_type ) {
					if ( is_array( $category_type ) && is_string( $category_type['name'] ?? null ) ) {
						$types[] = $category_type['name'];
					}
				}
				if ( $types ) {
					$row['category_types'] = $types;
				}

				$policies[] = $row;
			}
		}

		// Store permanently — only refreshed when user clicks "Fetch eBay Policies".
		update_option( $option_key, $policies, false );
		update_option( 'tcgiant_export_policies_fetched', time(), false );

		return $policies;
	}

	/**
	 * An Account API TimeDuration - {"value": 30, "unit": "DAY"} - as stored.
	 *
	 * @param mixed $duration From eBay's answer.
	 * @return array|null value and unit, or null when there is none.
	 */
	private static function time_duration( $duration ) {
		if ( ! is_array( $duration ) || ! isset( $duration['value'] ) || ! is_numeric( $duration['value'] ) ) {
			return null;
		}
		return array(
			'value' => (int) $duration['value'],
			'unit'  => is_string( $duration['unit'] ?? null ) ? strtoupper( $duration['unit'] ) : '',
		);
	}

	/**
	 * Bust the cached business policies (called after user clicks "Refresh Policies").
	 */
	public static function clear_policy_cache() {
		delete_option( 'tcgiant_export_policies_fulfillment' );
		delete_option( 'tcgiant_export_policies_return' );
		delete_option( 'tcgiant_export_policies_payment' );
	}

	// -------------------------------------------------------------------------
	// Completion Check
	// -------------------------------------------------------------------------

	/**
	 * A queue run is over: ask again whether the bulk push is.
	 *
	 * Every push asks as it ends, while Action Scheduler still counts it as
	 * running, along with any push running beside it in another queue
	 * runner. Two runners finishing the batch's last two pushes together
	 * each saw the other's still running, and the batch never ended. By the
	 * time a runner's queue run is over, the pushes it ran are marked done.
	 *
	 * Asked only while a batch is open, and then of the database, not of
	 * this request's copy: the other runner may have ended it since.
	 */
	public function recheck_export_completion() {
		if ( ! in_array( self::get_export_state()['status'] ?? '', array( 'scheduling', 'queued', 'pushing' ), true ) ) {
			return;
		}

		self::forget_cached_export_state();
		$state = self::get_export_state();

		// Still being scheduled. Long after it began, the request scheduling it
		// was stopped part way, and what it scheduled is all there will be:
		// the batch ends when those have run, and names the products it never
		// got to - still saying queued - as pushes that did not finish.
		if ( 'scheduling' === ( $state['status'] ?? '' ) ) {
			$began = strtotime( (string) ( $state['started_at'] ?? '' ) );
			if ( ! $began || strtotime( current_time( 'mysql' ) ) - $began <= self::PUSH_STALE_AFTER ) {
				return;
			}
			self::update_export_state( array( 'status' => 'queued' ) );
		}

		$this->check_export_completion( 0 );
	}

	/**
	 * Check if the bulk export is complete and update state accordingly.
	 *
	 * Every push that reports back - pushed, or refused by eBay - is counted,
	 * and the batch is over when they add up. When they do not, it is over
	 * once Action Scheduler has nothing left to run for it. That used to be
	 * the end of it too, and it was reported exactly like a clean batch:
	 * "Export complete!", with one added to the pushed figure "for the
	 * current item", which had already been counted. A clean batch of three
	 * said four, and a batch of three whose first push the host had killed
	 * said three, as if nothing had happened.
	 *
	 * Which pushes did not finish is read from the batch's products, not the
	 * figures. Each push reads the figures, adds one and writes them all
	 * back, so two queue runners at once - each with its own copy - write
	 * over each other's, and a batch that pushed every product said one had
	 * not finished. Each product's status is written by its own push alone.
	 *
	 * @param int $current_id The product whose push is calling, if one is.
	 *                        Action Scheduler still counts it as running.
	 */
	private function check_export_completion( $current_id = 0 ) {
		$state = self::get_export_state();

		// Not while the batch is still being scheduled: bulk_push_products()
		// asks itself once every push is.
		if ( ! in_array( $state['status'], array( 'queued', 'pushing' ), true ) ) {
			return;
		}

		// Kept by every batch since 3.27.4. One started before that has only
		// its figures to go by.
		$batch = isset( $state['product_ids'] ) && is_array( $state['product_ids'] ) ? array_map( 'intval', $state['product_ids'] ) : null;

		// Any push may end the batch, one of its own or not. A push from a
		// product's own screen, or left over from the batch before, is not
		// counted into it, but it may be the last push Action Scheduler runs:
		// the queue cleaner fails a batch's dead push five minutes on, and if
		// another push is waiting just then, ending the batch is left to that
		// one.

		// Written once, not by every push: each write is the whole state, from
		// this request's copy of it.
		if ( 'pushing' !== $state['status'] ) {
			self::update_export_state( array( 'status' => 'pushing' ) );
		}

		$queued = (int) $state['total_queued'];
		$pushed = (int) $state['total_pushed'];
		$errors = (int) $state['total_errors'];
		$asked  = false;

		if ( $pushed + $errors < $queued || $queued <= 0 ) {
			// Not every push has said how it went. Not over while one is still
			// waiting to run - or still running: a push the host killed goes
			// on looking like that until Action Scheduler gives up on it, and
			// calling the batch done before then would leave it out unsaid.
			if ( ! function_exists( 'as_get_scheduled_actions' ) || self::push_still_running( $current_id ) ) {
				return;
			}
			$asked = true;
		}

		if ( null === $batch ) {
			$names      = array();
			$unfinished = max( 0, $queued - $pushed - $errors );
		} else {
			$names = self::unfinished_in_batch( $batch );

			// The figures can add up with one of the batch's pushes still to
			// run: a product of the batch pushed again from its own screen
			// meanwhile is counted twice.
			if ( $names && ! $asked && ( ! function_exists( 'as_get_scheduled_actions' ) || self::push_still_running( $current_id ) ) ) {
				return;
			}

			$unfinished = count( $names );
			$pushed     = max( 0, $queued - $errors - $unfinished );
		}

		self::update_export_state( array(
			'status'         => $unfinished > 0 ? 'incomplete' : 'complete',
			'last_completed' => current_time( 'mysql' ),
			// What the products say, so the Export screen agrees with the line.
			'total_pushed'   => $pushed,
			// Nothing reads the batch's list once it is over, and the state is
			// an autoloaded option: up to a whole products page of IDs, loaded
			// on every request, and sent with every answer to the Export
			// screen, until the next bulk push.
			'product_ids'    => null,
		) );

		self::say_record_pushes();

		if ( 0 === $unfinished ) {
			TCGiant_Sync_Logger::log( sprintf(
				'Export complete! %d pushed, %d errors out of %d total.',
				$pushed,
				$errors,
				$queued
			), 'success' );
			return;
		}

		$shown = array_slice( $names, 0, 20 );
		$which = $shown ? ' (WC #' . implode( ', #', $shown ) . ( count( $names ) > count( $shown ) ? sprintf( ' and %d more', count( $names ) - count( $shown ) ) : '' ) . ')' : '';

		TCGiant_Sync_Logger::warning( sprintf(
			'Export finished: %1$d of %2$d pushed, %3$d errors, %4$d did not finish%5$s. A push that did not finish may still have reached eBay: check eBay, and where the listing is there, use Link on the product with its item number - pushing it again would list it twice.',
			$pushed,
			$queued,
			$errors,
			$unfinished,
			$which
		) );
	}

	/**
	 * Whether Action Scheduler still has a push to run, or is running one,
	 * other than the one calling.
	 *
	 * @param int $current_id The product whose push is calling, or 0.
	 * @return bool
	 */
	private static function push_still_running( $current_id ) {
		$pending = as_get_scheduled_actions( array(
			'hook'     => self::PUSH_ACTION,
			'group'    => TCGiant_Sync_Importer::GROUP_SCAN,
			'status'   => ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 1,
		) );
		if ( ! empty( $pending ) ) {
			return true;
		}

		// Two are enough to know: the caller's own is one of them at most.
		$running = as_get_scheduled_actions( array(
			'hook'     => self::PUSH_ACTION,
			'group'    => TCGiant_Sync_Importer::GROUP_SCAN,
			'status'   => ActionScheduler_Store::STATUS_RUNNING,
			'per_page' => 2,
		) );
		foreach ( (array) $running as $action ) {
			$args = is_object( $action ) && method_exists( $action, 'get_args' ) ? $action->get_args() : array();
			if ( (int) ( $args['product_id'] ?? 0 ) !== (int) $current_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The batch's products whose push did not finish: still queued, still
	 * saying they are pushing, or reported as not having finished.
	 *
	 * Read at the end of every batch, and in a request a push has just died
	 * in, so asked of the database in one query per 500 products rather than
	 * through get_post_meta(), which loads every meta row of each product -
	 * of a thousand products - to read one.
	 *
	 * @param int[] $batch The batch's products.
	 * @return int[] In the batch's order.
	 */
	private static function unfinished_in_batch( array $batch ) {
		global $wpdb;

		$batch = array_values( array_unique( array_filter( array_map( 'intval', $batch ) ) ) );
		$found = array();

		foreach ( array_chunk( $batch, 500 ) as $chunk ) {
			// Safe to interpolate: every id has been through intval().
			$in = implode( ',', $chunk );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$ids = $wpdb->get_col(
				"SELECT DISTINCT post_id FROM {$wpdb->postmeta}
				 WHERE meta_key = '_ebay_export_status'
				   AND meta_value IN ( 'queued', 'pushing', 'failed' )
				   AND post_id IN ( {$in} )"
			);

			foreach ( (array) $ids as $id ) {
				$found[ (int) $id ] = true;
			}
		}

		$names = array();
		foreach ( $batch as $product_id ) {
			if ( isset( $found[ $product_id ] ) ) {
				$names[] = $product_id;
			}
		}

		return $names;
	}
}
