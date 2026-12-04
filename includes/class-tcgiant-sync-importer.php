<?php
/**
 * Importer Logic
 *
 * Manages the batch import process from eBay to WooCommerce.
 *
 * @package TCGiant_Sync
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The listings' categories, which the delta and the full sync read and write
// (3.28.4).
if ( ! class_exists( 'TCGiant_Sync_Category_Memory', false ) ) {
	require_once __DIR__ . '/class-tcgiant-sync-category-memory.php';
}

// And the coin parents its filter takes the subcategories of (3.28.5).
if ( ! class_exists( 'TCGiant_Sync_Catalog', false ) ) {
	require_once __DIR__ . '/class-tcgiant-sync-catalog.php';
}

// The eBay shop's categories, which the filter reads by name (3.33.0).
if ( ! class_exists( 'TCGiant_Sync_Shop_Categories', false ) ) {
	require_once __DIR__ . '/class-tcgiant-sync-shop-categories.php';
}

// "Keep back from eBay" and "Show at most on eBay" (3.45.0): eBay's figure is
// then not the stock. Where it is not there, eBay's figure is read as ever.
if ( ! class_exists( 'TCGiant_Sync_Stock_Buffer', false ) && file_exists( __DIR__ . '/class-tcgiant-sync-stock-buffer.php' ) ) {
	require_once __DIR__ . '/class-tcgiant-sync-stock-buffer.php';
}

// The new listings the free limit held back, kept for a move to Pro (3.36.0).
if ( ! class_exists( 'TCGiant_Sync_Limit_Held', false ) ) {
	require_once __DIR__ . '/class-tcgiant-sync-limit-held.php';
}

/**
 * TCGiant_Sync_Importer class
 */
class TCGiant_Sync_Importer {

	/**
	 * Instance.
	 *
	 * @var self|null
	 */
	private static $_instance = null;

	/**
	 * Sync state option key.
	 */
	const STATE_OPTION = 'tcgiant_sync_state';

	/**
	 * Action Scheduler group names.
	 *
	 * The three queues run in parallel so that page scanning is never stuck
	 * behind item imports or image downloads. Cancelling or querying an action
	 * requires the RIGHT group — passing the wrong one silently matches nothing,
	 * which is how "Emergency Stop" came to cancel neither imports nor images.
	 * Use these constants rather than repeating the literals.
	 */
	const GROUP_SCAN    = 'tcgiant_sync_group';
	const GROUP_IMPORTS = 'tcgiant_sync_imports';
	const GROUP_IMAGES  = 'tcgiant_sync_images';

	/**
	 * Per-listing stock checks.
	 *
	 * A group of their own because starting a sync clears the scan and import
	 * groups, and a stock check queued for a sale must survive that: it is the
	 * one thing that takes a sold item off the site while the delta is behind.
	 */
	const GROUP_SETTLE  = 'tcgiant_sync_settle';

	/**
	 * Option holding the eBay Item IDs seen during the current scan.
	 */
	const ACTIVE_IDS_OPTION = 'tcgiant_sync_active_ids';

	/**
	 * Append eBay Item IDs to the running active-ID list for this scan.
	 *
	 * Written with autoload = false. WordPress decides autoload when an option
	 * is first created, and update_option() never revisits that decision — so
	 * because page 1 creates a small option, a 10,000-item scan used to leave a
	 * ~300 KB serialized array being loaded into memory on every front-end and
	 * admin request until the scan finished and the pruner deleted it.
	 *
	 * Written over, never deleted first. It was deleted and added again, page
	 * after page, and a request that died between the two - out of memory in
	 * the add, say - lost every page read before it. Since 3.27.6 a scan
	 * carries on after a death, so it would have finished, clean, and the
	 * clean-up after it trashed the products of every page lost. update_option()
	 * sets autoload too when the value changes, as it always does here (since
	 * WordPress 4.2; the plugin needs 5.8), and start_full_sync() deletes the
	 * list before a scan, so it is created with autoload off.
	 *
	 * A write the database refuses leaves this page's listings off the list:
	 * the scan is noted as not clean (scan_ids_lost), and finalize_scan()
	 * authorises no clean-up after it.
	 *
	 * @param array $ids eBay Item IDs seen on this page.
	 * @return void
	 */
	private static function append_active_ids( array $ids ) {
		if ( empty( $ids ) ) {
			return;
		}

		$existing = get_option( self::ACTIVE_IDS_OPTION, array() );
		$existing = is_array( $existing ) ? $existing : array();

		$merged = array_values( array_unique( array_merge( $existing, $ids ) ) );

		if ( count( $merged ) === count( $existing ) ) {
			return; // Nothing new.
		}

		// False only when the database would not take it: the value changed.
		if ( ! update_option( self::ACTIVE_IDS_OPTION, $merged, false ) ) {
			$state = self::state_from_table();
			TCGiant_Sync_Logger::error( sprintf(
				'Full sync: the list of live eBay listings could not be saved (%d listings), so the clean-up after this sync is cancelled: it would take listings left off the list for gone.',
				count( $merged )
			) );
			self::update_sync_state( array( 'scan_ids_lost' => self::scan_key( $state ) ), true );
		}
	}

	/**
	 * Cancel every queued sync job and clear all sync-related cron events.
	 *
	 * Used by the "Emergency Stop" button. Also releases the concurrency lock
	 * and clears the WP-Cron scan-resume event, without which the scan simply
	 * picks up again on the next cron tick.
	 *
	 * Image localization is deliberately left running: it finishes downloading
	 * images for products that were already imported, and is not part of the
	 * scan/import pipeline being stopped.
	 *
	 * @return void
	 */
	public static function stop_all() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'tcgiant_sync_fetch_listings', null, self::GROUP_SCAN );
			as_unschedule_all_actions( 'tcgiant_sync_scan_all_pages', null, self::GROUP_SCAN );
			as_unschedule_all_actions( 'tcgiant_sync_fetch_delta_events', null, self::GROUP_SCAN );
			as_unschedule_all_actions( 'tcgiant_sync_prune_orphans', null, self::GROUP_SCAN );
			as_unschedule_all_actions( 'tcgiant_sync_process_item_import', null, self::GROUP_IMPORTS );
			as_unschedule_all_actions( 'tcgiant_sync_download_images', null, self::GROUP_IMAGES );
		}

		// The scan resumes itself through WP-Cron, not Action Scheduler.
		wp_clear_scheduled_hook( 'tcgiant_sync_scan_resume' );

		// Nor does a weekly full sync turned away before Stop start an hour
		// after it (3.30.1): the next weekly one does.
		self::end_weekly_retries();

		// A stopped sync starts its next window cleanly.
		self::clear_delta_progress();

		// And a stopped prune does not pick up where it was.
		delete_option( self::PRUNE_QUEUE_OPTION );

		// Otherwise the next sync is blocked until the lock goes stale.
		self::release_lock();
	}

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
	 * TCGiant_Sync_Importer Constructor.
	 */
	public function __construct() {
		// Two arguments: the listing, and how often eBay has already answered
		// for it with an error it reads as a rate limit that is not the call
		// allowance (3.30.0; see process_item_import()).
		add_action( 'tcgiant_sync_process_item_import', array( $this, 'process_item_import' ), 10, 2 );
		add_action( 'tcgiant_sync_scan_all_pages', array( $this, 'scan_all_pages' ) );
		add_action( 'tcgiant_sync_scan_resume', array( $this, 'scan_all_pages' ) ); // WP-Cron resume hook.
		add_action( 'tcgiant_sync_fetch_delta_events', array( $this, 'fetch_delta_events' ) );
		add_action( 'tcgiant_sync_prune_orphans', array( $this, 'prune_orphaned_items' ) );
		add_action( 'tcgiant_sync_settle_item', array( $this, 'settle_queued' ), 10, 2 );

		// Note: 'tcgiant_sync_fetch_listings' (per-page scanning, superseded by
		// scan_all_pages in 2.0.0) and 'tcgiant_sync_download_images' (the
		// synchronous image downloader, superseded by the background localizer
		// in 3.0.0) no longer have handlers. Both are still unscheduled in
		// stop_all() and when a sync starts, so any actions left queued on an
		// upgraded site are cleared rather than retried forever.
	}

	/**
	 * Get the current sync state.
	 *
	 * @return array Sync state data.
	 */
	public static function get_sync_state() {
		return get_option( self::STATE_OPTION, array(
			'status'                  => 'idle',       // idle, scanning, importing, complete, stopped, error, rate_limited
			'sync_mode'               => 'full',       // full or delta
			'delta_mod_from'          => '',           // ISO 8601 timestamp for delta sync ModTimeFrom
			'total_found'             => 0,
			'total_queued'            => 0,
			'total_processed'         => 0,
			'total_errors'            => 0,
			'current_page'            => 0,
			'total_pages'             => 0,
			'filter_name'             => '',
			'started_at'              => '',
			'last_activity'           => '',
			'last_completed'          => '',
			'last_item_title'         => '',
			'last_successful_sync_at' => '',           // ISO 8601 UTC timestamp of last successful sync (used as ModTimeFrom for next delta)
			'rate_limit_retries'      => 0,            // Number of consecutive rate limit hits (for escalating backoff)
			'scan_complete_clean'     => false,        // True only when every page was scanned without error — gates orphan pruning
			'last_error'              => '',           // Why the last run stopped, so the dashboard can say rather than show a red dot
		) );
	}

	/**
	 * Maximum share of eBay-linked products the pruner may trash in one run.
	 *
	 * A correct scan rarely retires more than a few percent of a catalogue at
	 * once. Anything above this threshold almost certainly means the scan was
	 * incomplete, so we refuse and ask for a human decision rather than
	 * trashing the store.
	 */
	const PRUNE_MAX_RATIO = 0.20;

	/**
	 * The pruner's list of products to ask eBay about in the run under way,
	 * and how far it has got. Never autoloaded. Holds: scan, items ([product,
	 * ItemID] pairs), pos, counts, asked (GetItem calls this run), left (those
	 * eBay did not answer about), round (0, or which follow-up run),
	 * candidates, linked, known_ended.
	 */
	const PRUNE_QUEUE_OPTION = 'tcgiant_sync_prune_queue';

	/**
	 * Listings checked before the share still live may stop a prune, and that
	 * share. A list of live listings this wrong is not worth paying to read
	 * through; nothing is changed for a live listing either way.
	 */
	const PRUNE_STOP_SAMPLE     = 40;
	const PRUNE_STOP_LIVE_SHARE = 0.9;

	/**
	 * Failed answers in a row that stop a prune run: eBay is down, or the
	 * relay is. What is left is asked about again by the follow-up run.
	 */
	const PRUNE_UNREAD_STOP = 5;

	/**
	 * eBay's "This item cannot be accessed because the listing has been deleted
	 * or you are not the seller."
	 */
	const EBAY_ITEM_NOT_ACCESSIBLE = '17';

	/**
	 * GetItem calls a prune run may make: one for each product the full sync
	 * did not see, and one more for the relist of one eBay says was relisted
	 * (check_prune_candidate()). Every call the pruner makes counts, from an
	 * allowance every shop shares. The rest are kept, and wait for a run of
	 * their own an hour on.
	 */
	const PRUNE_CONFIRM_PER_RUN = 300;

	/**
	 * Products a prune run left because eBay was not asked, or did not answer,
	 * about their listings: rows (post ID => item ID), round, and scan - the
	 * full sync whose clean-up it was (full_started_at). Never autoloaded.
	 * Deleted by the next full run, by a full sync's start, and by a
	 * follow-up that finds that sync no longer the last.
	 */
	const PRUNE_PENDING_OPTION = 'tcgiant_sync_prune_pending';

	/**
	 * When the follow-up run takes them up, and how many follow-up runs there
	 * may be before the rest wait for the next full sync's clean-up.
	 */
	const PRUNE_FOLLOW_UP_SECONDS = 3600;
	const PRUNE_FOLLOW_UP_ROUNDS  = 24;

	/**
	 * Whether the free-limit notice has already been logged this request, so a
	 * store over the limit gets one line rather than one per listing.
	 *
	 * @var bool
	 */
	private static $limit_reported = false;

	/**
	 * How many changed items one delta run may process.
	 *
	 * Every item can cost a GetItem call, and on some accounts every single one
	 * does. Processing an unbounded list in a single request is what stalled the
	 * sync outright: a busy window returns hundreds of items, the request dies
	 * part way through, and because the run never reaches its own completion the
	 * position is never advanced and the state is never cleared.
	 *
	 * Since 3.28.6 it counts the listings that may need eBay: an unchanged
	 * monthly renewal recorded without asking (record_renewal()) is not one of
	 * them, and neither is a row left out before that check - another site's
	 * listing, one held back by the free limit or by the category filter
	 * without a GetItem. The rows a run looks at are DELTA_ROWS_PER_RUN, and
	 * the time and memory budget before each.
	 */
	const DELTA_ITEMS_PER_RUN = 40;

	/**
	 * The most rows of its window one delta run looks at (3.28.6).
	 */
	const DELTA_ROWS_PER_RUN = 500;

	/**
	 * The fewest rows of a window that came with no category, are not
	 * remembered and end within SWEEP_GAP_SECONDS of one another, for the
	 * delta to read eBay's list of the listings ending then for their
	 * categories, rather than ask GetItem about each (3.30.1). See
	 * plan_category_sweep().
	 */
	const SWEEP_MIN_ROWS = 3;

	/**
	 * Two such rows whose listings end further apart than this, in seconds,
	 * fall to different ranges of end times: an hour (3.30.1). A monthly
	 * renewal moves a listing's end a month on, so the listings renewed
	 * together end together, as do the ones listed together.
	 */
	const SWEEP_GAP_SECONDS = 3600;

	/**
	 * The widest range of end times read, in seconds: 30 days, inside the
	 * 120 eBay allows (3.30.1).
	 */
	const SWEEP_SPAN_SECONDS = 2592000;

	/**
	 * A range is read past a page only while its rows still to come, at the
	 * share of its rows answered so far that the filter left out, come to
	 * at least this many for each of its pages still to read (3.30.1): each
	 * page must stand in for two GetItem calls. A row the filter takes still
	 * costs its GetItem, so it does not count. The share is the range's own
	 * rows' - the window's rows its pages carried - not the listings on them
	 * (run_category_sweep()): a band of listings the filter leaves out could
	 * hold rows it takes, and was read to its end for them.
	 */
	const SWEEP_ROWS_PER_PAGE = 2;

	/**
	 * Most ranges a window reads (3.30.1), the ones holding the most rows.
	 */
	const SWEEP_RANGES_MAX = 10;

	/**
	 * Most pages one delta run reads (3.30.1). At least one, then within
	 * the run's time and memory.
	 */
	const SWEEP_PAGES_PER_RUN = 25;

	/**
	 * When eBay last refused a page of the list itself, rather than being
	 * out of reach or out of calls (3.30.1). For SWEEP_RETRY_SECONDS after,
	 * no window reads one, and asks GetItem as before. Under the category
	 * memory's prefix, which uninstall sweeps. Never autoloaded.
	 */
	const SWEEP_REFUSED_OPTION = 'tcgiant_sync_category_memory_sweep_refused';

	/**
	 * Six hours (3.30.1). See SWEEP_REFUSED_OPTION.
	 */
	const SWEEP_RETRY_SECONDS = 21600;

	/**
	 * eBay out of reach for the list this many times in a row, the window's
	 * plan goes and its rows are asked about with GetItem, as before
	 * (3.30.1). The list alone can fail that way - eBay's 10007 on it, a
	 * proxy's timeouts - while GetItem answers. Out of calls, or no token,
	 * is not counted: GetItem meets the same, and the window waits for it;
	 * a window that pauses for either starts the count again (3.30.2: not
	 * a pause for anything else). Nor is a failure in a run whose listings
	 * then paused the window for a passing failure of any kind - eBay, or
	 * the way to it, out for both (3.30.2, as 3.30.1): it is counted once
	 * the run's listings are done (run_delta_events()).
	 */
	const SWEEP_FAILS_MAX = 2;

	/**
	 * Ranges of end times read lately and left after their first page,
	 * because they held too few rows the filter leaves out for their pages
	 * (3.30.1): from, to, pages, and when. Listings put up together end
	 * together in a band dense enough that every window would read its
	 * first page again for a few rows; a range inside one is not read again
	 * for SWEEP_BAND_SECONDS unless it holds enough rows for those pages. Under the category
	 * memory's prefix, which uninstall sweeps. Never autoloaded.
	 */
	const SWEEP_BANDS_OPTION = 'tcgiant_sync_category_memory_sweep_bands';

	/** A day (3.30.1). See SWEEP_BANDS_OPTION. */
	const SWEEP_BAND_SECONDS = 86400;

	/** Most bands kept (3.30.1), the latest. See SWEEP_BANDS_OPTION. */
	const SWEEP_BANDS_MAX = 20;

	/**
	 * What the pages of ranges of new listings (SWEEP_NEW_SECONDS) answered,
	 * carried from window to window for SWEEP_TALLY_SECONDS (3.30.2): the
	 * window's rows they answered, how many of those the filter left out, and
	 * since when. A shop that keeps listing in the categories it imports had
	 * each window read the first page of its new listings, which saved
	 * nothing, every window: a page an hour, or four. A window takes it once,
	 * at most SWEEP_TALLY_ROWS of it, for the ranges of new listings it has
	 * not begun. The GetItem answers of a range it held back teach it too
	 * (3.30.2 fix round 1): it learnt only from pages, so a day begun with
	 * new listings the filter takes held back every later range of new
	 * listings it leaves out. A tally of new listings left out reads, at
	 * most, the first page of a range of new listings the window's own
	 * answers would have skipped: one page a range. Under the category
	 * memory's prefix, which uninstall sweeps. Never autoloaded.
	 */
	const SWEEP_TALLY_OPTION = 'tcgiant_sync_category_memory_sweep_tally';

	/** A day (3.30.2). See SWEEP_TALLY_OPTION. */
	const SWEEP_TALLY_SECONDS = 86400;

	/**
	 * The most answered rows the carried tally counts as, its share kept
	 * (3.30.2): a range of new listings of more than twice this many still
	 * has its first page read, whatever the last day said.
	 */
	const SWEEP_TALLY_ROWS = 20;

	/**
	 * A range is of new listings when eBay says each of its rows started
	 * within this many seconds (3.30.2): three days. A renewal keeps the
	 * listing's first start, so renewals are never judged by the tally.
	 */
	const SWEEP_NEW_SECONDS = 259200;

	/**
	 * Most rows a delta run settles past the host-memory stop (3.30.1, the
	 * owner's ruling): rows the category memory decides, with no call to
	 * eBay and next to no memory of their own. Time and Emergency Stop still
	 * stop them; a row that needs eBay still stops at the memory guard.
	 */
	const DELTA_PAST_GUARD_MAX = 400;

	/**
	 * The weekly full sync turned away (3.30.1, the owner's ruling): when
	 * the first refusal was, while it is tried again hourly
	 * (WEEKLY_RETRY_HOOK) for at most WEEKLY_RETRY_FOR. Written afresh by
	 * each weekly event that is turned away, read only by its retries.
	 * Deleted when a full sync starts, when automatic sync is turned off,
	 * on Emergency Stop and on deactivation. Never autoloaded.
	 */
	const WEEKLY_RETRY_OPTION = 'tcgiant_sync_weekly_retry_since';

	/** The weekly full sync's retry, a single WP-Cron event (3.30.1). */
	const WEEKLY_RETRY_HOOK = 'tcgiant_sync_weekly_full_retry';

	/** A day (3.30.1). See WEEKLY_RETRY_OPTION. */
	const WEEKLY_RETRY_FOR = 86400;

	/**
	 * How far a listing's end time must have moved on since its last full
	 * read for the change to be taken for its monthly renewal (3.28.6): 20
	 * days. eBay renews a Good 'Til Cancelled listing on the same day of the
	 * next month, 28 to 31 days on; a revision does not move it at all.
	 */
	const DELTA_RENEWAL_MIN_ADVANCE = 1728000;

	/**
	 * A window read longer than this after its start records no renewals
	 * without a full read (3.28.6): 48 hours, eBay's widest window. Behind
	 * by more, a revision eBay's list of changes does not show is the more
	 * likely to have landed in the same window as a renewal.
	 */
	const DELTA_LIGHT_MAX_LAG = self::DELTA_WINDOW_MAX_MINUTES * 60;

	/**
	 * A listing last read in full longer ago than this is read in full again
	 * at its next renewal (3.28.6): 90 days.
	 */
	const DELTA_LIGHT_MAX_AGE = 7776000;

	/**
	 * When the delta last stepped over changes it could not read (3.28.6). A
	 * record of a full read from before then is not trusted: what the listing
	 * did in the gap was never seen.
	 */
	const DELTA_LIGHT_AFTER_OPTION = 'tcgiant_sync_light_after';

	/**
	 * The seller's Out-of-Stock control preference as eBay last gave it
	 * (3.28.6): pref ("true", "false", or "" when eBay did not say), ok
	 * (false when the call failed) and at (when it was asked). Asked at most
	 * once in OOS_PREF_SECONDS, and only when a renewal needs it. Never
	 * autoloaded.
	 *
	 * A failure keeps pref "true" when what it replaces said "true" (3.51.0),
	 * so the next off is still confirmed (out_of_stock_control_off()); its
	 * ok is false, and every reader - out_of_stock_control_off() and
	 * TCGiant_Sync_Inventory::oos_control_known_on() - requires ok before it
	 * trusts pref, so it reads as the failure it is. Before 3.51.0 a failure
	 * always kept "".
	 *
	 * One more key since 3.51.0, on (true): written only when an answer that
	 * is neither on nor off - eBay did not say, or a confirmation that left
	 * it out - replaces a record that said "true" or carried on; pref, ok
	 * and at are as they always were. Only the guard that confirms an off
	 * reads it, so the next off is still confirmed; no reader does. A fresh
	 * on, a failure (which keeps pref "true") or a confirmed off writes none.
	 *
	 * GetSellerEvents leaves Quantity out at 0 and at 1 alike. With the
	 * control off a listing of one at 0 has ended, so a renewal row without
	 * Quantity is a listing of one with one left; with it on, or not known,
	 * it may be one the seller set to 0 in Seller Hub, and is read in full.
	 */
	const OOS_PREF_OPTION  = 'tcgiant_sync_oos_control';
	const OOS_PREF_SECONDS = 86400;

	/**
	 * Where the delta is inside the window it is working through.
	 *
	 * Written before every listing, in an option of its own and never
	 * autoloaded: the sync state is autoloaded, and rewriting it once a listing
	 * would rewrite every autoloaded option in a persistent object cache with
	 * it. Holds: from, to, cursor (last ItemID finished), done, in_flight (the
	 * ItemID being worked on), kills, kill_item, body_bytes, ts.
	 */
	const DELTA_PROGRESS_OPTION = 'tcgiant_sync_delta_progress';

	/**
	 * The listings in the window being worked through, in brief, so that later
	 * runs need not ask eBay for all of them again. Never autoloaded.
	 */
	const DELTA_WINDOW_CACHE_OPTION = 'tcgiant_sync_delta_window';

	/**
	 * Listings the delta had to step over because importing them kept killing
	 * the request. Never autoloaded; shown on Stock Review.
	 */
	const DELTA_HELD_OPTION = 'tcgiant_sync_delta_held';

	/**
	 * Runs that may die on the same listing before it is stepped over.
	 *
	 * Two: one death can be bad luck - a slow eBay answer, a busy server - and
	 * the retry costs one listing. A second on the same listing is the listing.
	 */
	const DELTA_SLICE_KILLS = 2;

	/**
	 * Runs in a row the delta may stop on one listing eBay will not hand over
	 * before it moves past it.
	 *
	 * A stop keeps the place and tries again later, because the cause is
	 * usually eBay or the way to it - a timeout, a token that will not
	 * refresh, the relay down. A listing that fails this way run after run is
	 * moved past in the end, so one bad listing cannot hold the sync for good.
	 * Running out of calls never counts against a listing.
	 */
	const DELTA_READ_STOPS = 3;

	/**
	 * The name the delta is watched under, and its deaths recorded under.
	 */
	const DELTA_JOB = 'Delta sync';

	/**
	 * Share of the memory limit already in use at which a run hands the read
	 * to a fresh request rather than start it here. Once per window.
	 */
	const DELTA_START_MEMORY_SHARE = 0.5;

	/**
	 * Most listings held back on the review list at once.
	 */
	const DELTA_HELD_MAX = 50;

	/**
	 * Why a listing is on the held-back list, for Stock Review: importing it
	 * stopped the sync each time; eBay could not be read for it, run after
	 * run, while it answered other calls; its stock check gave up after the
	 * last of SETTLE_RETRY_DELAYS; or the day's eBay calls ran out on its
	 * stock check SETTLE_OUT_DAYS days running. One held back by 3.27 has no
	 * reason. The last two are the stock checks' own, kept to DELTA_HELD_MAX
	 * apart from the delta's, so neither can push the other off the list.
	 */
	const HELD_KILLED     = 'killed';
	const HELD_UNREAD     = 'unread';
	const HELD_SALE_CHECK = 'sale_check';
	const HELD_NO_CALLS   = 'no_calls';

	/**
	 * Stock checks being tried again, and where each has got to - see
	 * settle_chains(). Rewritten whole by every failed check, so not
	 * autoloaded.
	 */
	const SETTLE_CHAINS_OPTION = 'tcgiant_sync_settle_chains';

	/**
	 * Followed by an ItemID: when the last failed check of the listing that
	 * relies on its waiting try - the one that started the chain, or one that
	 * found the try waiting - gave up on reading eBay. A row of its own, so
	 * that another listing's check rewriting the chains option from an older
	 * copy cannot take it back: see settle_chain_answered().
	 */
	const SETTLE_JOINED_PREFIX = 'tcgiant_sync_settle_joined_';

	/**
	 * How long a stock check may go on waiting for eBay to answer at all,
	 * from its first try, before it is given up on anyway.
	 */
	const SETTLE_CHAIN_DAYS = 3;

	/**
	 * A chain with no try waiting - its action deleted, say - is forgotten
	 * once it is this many days old. One with a try waiting never is: the
	 * try ends it.
	 */
	const SETTLE_ORPHAN_DAYS = 5;

	/**
	 * Whether eBay answers at all, as GeteBayOfficialTime last said, before a
	 * stock check is given up on: kept for EBAY_ANSWERS_SECONDS and shared by
	 * every check, so a long outage asks once every five minutes rather than
	 * once per waiting sale.
	 */
	const EBAY_ANSWERS_TRANSIENT = 'tcgiant_sync_ebay_answers';
	const EBAY_ANSWERS_SECONDS   = 300;

	/**
	 * eBay's 518 last met, and until when nothing waiting on it is sent
	 * (note_ebay_518(); 3.28.0 release fix round 2).
	 */
	const EBAY_518_TRANSIENT = 'tcgiant_sync_ebay_518';

	/**
	 * Days a stock check may wait for the day's calls to start again before
	 * it is given up on.
	 */
	const SETTLE_OUT_DAYS = 3;

	/**
	 * When a stock check eBay could not be read for is tried again, after each
	 * failed try in turn: 15 minutes, an hour, 4 hours, 12 hours. It gives up
	 * when the try after the last of these fails too.
	 */
	const SETTLE_RETRY_DELAYS = array( 900, 3600, 14400, 43200 );

	/**
	 * A stock check stopped by the day's own call budget, or eBay's 518, waits
	 * for the next UTC day: until this many seconds past midnight, 00:05:30.
	 */
	const SETTLE_AFTER_MIDNIGHT = 330;

	/**
	 * Whether the delta is part way through importing a listing, for the
	 * shutdown handler.
	 *
	 * @var bool
	 */
	private static $slice_in_flight = false;

	/**
	 * Why the last ended listing's variations could not be read from eBay,
	 * when it is a failure that passes - for the delta to stop on.
	 *
	 * @var WP_Error|null
	 */
	private static $ended_read_error = null;

	/**
	 * Widest delta window, in minutes. eBay refuses more than 48 hours.
	 */
	const DELTA_WINDOW_MAX_MINUTES = 2880;

	/**
	 * Narrowest the window may be squeezed before we stop trying.
	 *
	 * eBay also refuses any window whose answer would exceed 3000 records,
	 * however short it is. A busy seller can breach that well inside 48 hours,
	 * and the only remedy eBay offers is to ask for less time — its own error
	 * says exactly that. Halving reaches a quarter of an hour in eight steps,
	 * which is far enough for any plausible volume.
	 */
	const DELTA_WINDOW_MIN_MINUTES = 15;

	/**
	 * The most listings eBay will put in one GetSellerEvents answer.
	 *
	 * It does not always refuse when there are more. Its documentation says
	 * that an answer of this many means some may be missing and a shorter
	 * period should be asked for - with no error, no warning and no flag. The
	 * count is the only sign, and a full answer used to be trusted and the
	 * whole period marked read, so whatever eBay left out was never seen.
	 */
	const DELTA_EBAY_MAX_ITEMS = 3000;

	/**
	 * How far each window reaches back over the end of the last one, to allow
	 * for eBay recording a change a little after it happened.
	 */
	const DELTA_OVERLAP_SECONDS = 300;

	/**
	 * How far behind the clock a window's end may be, when eBay is read for
	 * it, for the next window still to reach back DELTA_OVERLAP_SECONDS over
	 * it. A change recorded late is recorded minutes late, not hours, so a
	 * window already this far in the past when it was read missed nothing at
	 * its end. On a catch-up the overlap read a third of every 15-minute
	 * window again, and the windows went forward 10 minutes at a time: half
	 * as many GetSellerEvents again, and up to a third more GetItems.
	 */
	const DELTA_OVERLAP_NEAR_SECONDS = 3600;

	/**
	 * How far the window after one wholly in the past reaches back over it.
	 * eBay does not say whether ModTimeFrom and ModTimeTo are themselves in
	 * the period, so a listing changed on the boundary is read whichever way.
	 */
	const DELTA_BOUNDARY_SECONDS = 1;

	/**
	 * How many windows one sync may read back to back before leaving the rest
	 * of a backlog to the next scheduled run.
	 *
	 * A finished window used to stop there and wait for the next run. Each one
	 * reaches back five minutes, so once a window has to be narrow that could
	 * mean reading forty minutes of changes an hour on an hourly schedule, and
	 * falling further behind every hour. So a window that was cut short goes
	 * straight on to the next, up to this many in a row.
	 */
	const DELTA_CHAIN_MAX = 24;

	/**
	 * Share of the day's eBay calls that must be left before a sync goes on to
	 * the next window by itself. The allowance is shared by every shop using
	 * the plugin, so one catching up on a long backlog must not spend it all.
	 */
	const DELTA_CHASE_BUDGET_SHARE = 0.25;

	/**
	 * How many times a request for the shortest window may be stopped before
	 * that window is stepped over.
	 *
	 * Once is not enough to go on. Hosts recycle their workers and sites are
	 * redeployed, and a request caught by either looks exactly like one that
	 * ran out of memory - but only the second kind happens every time.
	 */
	const DELTA_FLOOR_KILLS = 3;

	/**
	 * After a request is stopped while reading, how far the size ceiling is
	 * lowered (by half each time, to no less than this) and for how long.
	 */
	const DELTA_LEARNED_CEILING_MIN  = 1048576;
	const DELTA_LEARNED_CEILING_DAYS = 7;

	/**
	 * How long a sync may show no progress before it is presumed dead.
	 *
	 * The file lock has always broken itself after ten minutes, but the "already
	 * in progress" status had no such release. A run that died left that status
	 * behind for good, and every later run was turned away by it — the guard
	 * outlived the thing it was guarding.
	 */
	const SYNC_STALL_MINUTES = 30;

	/**
	 * Which full sync was last completed: its completion_key(), when it
	 * began. Claimed by compare-and-swap (claim_full_completion()), so that of
	 * two requests finishing the same full sync at once - its last two
	 * imports, or one and the dashboard - only one completes it and queues
	 * the clean-up. Never autoloaded (3.30.0).
	 */
	const FULL_COMPLETED_OPTION = 'tcgiant_sync_full_completed';

	/**
	 * How long a sync in its import phase must have recorded nothing before
	 * the dashboard's poll or the hourly sync completes it, with no import
	 * left (complete_sync()): five minutes.
	 */
	const COMPLETE_IDLE_SECONDS = 300;

	/**
	 * Tries, in all, of one listing's queued import that eBay answers with a
	 * rate-limit error that is not the call allowance - its 10007, say -
	 * before it is counted as an error (process_item_import(); 3.30.0).
	 */
	const IMPORT_SOFT_TRIES = 3;

	/**
	 * How long a full sync whose pages are all read may hold the hourly sync
	 * and the weekly full sync off while an import of its own waits to run,
	 * with nothing recorded meanwhile (full_imports_waiting()): a day.
	 */
	const IMPORTS_WAIT_SECONDS = 86400;

	/**
	 * How long after a full sync completes the hourly sync waits for the
	 * clean-up it queued to begin before starting the delta, which would
	 * leave the clean-up nothing to run on (start_delta_sync()): two hours.
	 */
	const PRUNE_FIRST_WAIT_SECONDS = 7200;

	/**
	 * A full sync whose pages were read longer ago than this is completed
	 * with no clean-up: its list of live listings is too old to prune
	 * against (complete_sync()). Eight days, a weekly full sync and a day.
	 */
	const PRUNE_MAX_SCAN_AGE = 691200;

	/**
	 * Update sync state.
	 *
	 * @param array $updates Key-value pairs to merge into current state.
	 * @param bool  $fresh   Merge into the state as the table holds it now,
	 *                       not as this request first read it. For the full
	 *                       sync's scan, which writes its counts while the
	 *                       imports it queued write theirs in other requests:
	 *                       merged into its own copy, it put back their old
	 *                       figures, and an Emergency Stop pressed meanwhile.
	 * @param bool  $keep_stop Keep an Emergency Stop the table has even over
	 *                       a status this write gives (3.30.0): for the
	 *                       scan's last write and an import's retry, which a
	 *                       Stop pressed while they worked must stand against.
	 */
	public static function update_sync_state( $updates, $fresh = false, $keep_stop = false ) {
		// Other requests change the state while this one runs, and this one
		// writes back its own copy, read before they did. Two things are taken
		// from the table unless this write says otherwise:
		// - Emergency Stop. A write that does not say what the status is now
		//   keeps a Stop the table already has; one that does - a sync being
		//   started, a window finished - decides for itself.
		// - Which full sync is running. Only starting one sets it, and a batch
		//   of an older scan, overtaken by a newer one, used to put its own
		//   back - after which nothing could tell the two apart.
		$table = self::state_from_table();
		if ( ( $keep_stop || ! array_key_exists( 'status', $updates ) ) && 'stopped' === ( $table['status'] ?? '' ) ) {
			$updates['status'] = 'stopped';
		}
		if ( ! array_key_exists( 'full_started_at', $updates ) && isset( $table['full_started_at'] ) ) {
			$updates['full_started_at'] = $table['full_started_at'];
		}

		$state = $fresh ? $table : self::get_sync_state();

		// When the delta last moved its position, for telling a sync working
		// through a backlog from one that has stopped.
		if ( isset( $updates['last_successful_sync_at'] )
			&& (string) $updates['last_successful_sync_at'] !== (string) ( $state['last_successful_sync_at'] ?? '' ) ) {
			$updates['delta_moved_at'] = time();
		}

		$state = array_merge( $state, $updates );
		$state['last_activity'] = current_time( 'mysql' );
		// The same moment as a plain timestamp, for working out how long ago it
		// was. The line above is local time, for showing to the shop owner.
		$state['last_activity_ts'] = time();
		update_option( self::STATE_OPTION, $state );
	}

	/**
	 * How long the sync has gone without recording any progress, in seconds.
	 *
	 * This was worked out from last_activity, which is the site's local time,
	 * read back with mysql2date( 'U' ) - and that adds the site's UTC offset a
	 * second time. WordPress's own source says the format "should never be
	 * used". So the age was wrong by exactly the site's offset: on any site in
	 * the Americas a sync looked stale the moment it started, and every cron
	 * tick tore down a healthy one and began its window again from the top,
	 * while in Sydney a sync that had died was waited on for eleven and a half
	 * hours instead of thirty minutes. Only a site set to UTC behaved as meant.
	 * A plain timestamp has no timezone to get wrong.
	 *
	 * @param array $state Sync state.
	 * @return int|null Null when the state has never recorded any activity.
	 */
	public static function sync_idle_seconds( $state ) {
		// The delta notes its place before every listing without touching the
		// state, so a run working steadily through a long batch is not idle.
		// So does the full sync's scan, since 3.27.6.
		$latest   = (int) ( $state['last_activity_ts'] ?? 0 );
		$progress = get_option( self::DELTA_PROGRESS_OPTION, array() );

		if ( is_array( $progress ) && ! empty( $progress['ts'] ) ) {
			$latest = max( $latest, (int) $progress['ts'] );
		}

		$latest = max( $latest, self::scan_progress_ts( is_array( $state ) ? $state : array() ) );

		if ( $latest > 0 ) {
			return time() - $latest;
		}

		// Written before the timestamp existed, so convert the local time
		// properly. Anything at all written after the update adds the
		// timestamp, so this only ever reads a state from the old version. A
		// date it cannot read comes back as 1970, which reads as stalled - as
		// it did before.
		foreach ( array( 'last_activity', 'started_at' ) as $key ) {
			if ( ! empty( $state[ $key ] ) ) {
				return time() - (int) get_gmt_from_date( (string) $state[ $key ], 'U' );
			}
		}

		return null;
	}

	// ───────────────────────────────────────────────────────────────────────────
	// Concurrent execution lock — file-based with stale detection.
	// ───────────────────────────────────────────────────────────────────────────

	/**
	 * Lock file path.
	 */
	private static function get_lock_file_path() {
		$upload_dir = wp_upload_dir();
		return trailingslashit( $upload_dir['basedir'] ) . 'tcgiant_sync.lock';
	}

	/**
	 * Acquire the sync lock.
	 *
	 * @param string $operation Label for which operation is acquiring (for diagnostics).
	 * @return bool True if lock acquired, false if already locked.
	 */
	/**
	 * Whether a sync claiming to be running has actually stopped making progress.
	 *
	 * @param array $state Current sync state.
	 * @return bool
	 */
	/**
	 * Whether eBay refused a request because the answer would be too large.
	 *
	 * Matched on the wording rather than an error number: eBay returns this from
	 * several different calls and the number is not consistent between them, but
	 * the sentence about a smaller result set is.
	 *
	 * @param WP_Error $error Error returned by the API layer.
	 * @return bool
	 */
	/**
	 * Is there already a product for this eBay listing?
	 *
	 * Used to tell importing a new product from updating one already imported,
	 * which the free limit treats very differently.
	 *
	 * @param string $item_id eBay Item ID.
	 * @return bool
	 */
		private static function product_exists_for_item( $item_id ) {
		global $wpdb;

		if ( empty( $item_id ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->get_var( $wpdb->prepare(
			"SELECT pm.post_id FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
			 WHERE pm.meta_key = '_ebay_item_id' AND pm.meta_value = %s
			   AND p.post_type IN ( 'product', 'product_variation' )
			   AND p.post_status != 'trash'
			 LIMIT 1",
			$item_id
		) );
	}

	private static function is_result_set_too_large( $error ) {
		$message = strtolower( $error->get_error_message() );

		foreach ( array( 'smaller complete result set', 'results are supported at a time' ) as $phrase ) {
			if ( false !== strpos( $message, $phrase ) ) {
				return true;
			}
		}

		return false;
	}

	private static function sync_has_stalled( $state ) {
		$idle = self::sync_idle_seconds( $state );

		// No timestamp at all means the state predates this check. Treat it as
		// stalled rather than letting it block every future run for ever.
		if ( null === $idle ) {
			return true;
		}

		return $idle > ( self::SYNC_STALL_MINUTES * MINUTE_IN_SECONDS );
	}

	private static function acquire_lock( $operation = 'sync' ) {
		$lock_file = self::get_lock_file_path();

		if ( file_exists( $lock_file ) ) {
			$lock_time = (int) file_get_contents( $lock_file );
			$age = time() - $lock_time;

			// Stale detection: if lock is older than 10 minutes, break it.
			if ( $age > 600 ) {
				TCGiant_Sync_Logger::warning( sprintf(
					'Lock: Stale lock detected (%d minutes old). Breaking lock for "%s".',
					round( $age / 60 ), $operation
				) );
				@unlink( $lock_file );
			} else {
				TCGiant_Sync_Logger::log( sprintf(
					'Lock: Cannot acquire for "%s" — already held (%d seconds ago).',
					$operation, $age
				) );
				return false;
			}
		}

		// Write lock file with current timestamp.
		$written = @file_put_contents( $lock_file, (string) time() );
		if ( false === $written ) {
			TCGiant_Sync_Logger::warning( 'Lock: Failed to write lock file — proceeding without lock.' );
			return true; // Proceed anyway; lock is advisory.
		}

		return true;
	}

	/**
	 * Keep the sync lock fresh, while the sync holding it is still working.
	 *
	 * Only a lock that is there: one Emergency Stop has released is not
	 * taken back by a batch that was still running.
	 */
	private static function refresh_lock() {
		$lock_file = self::get_lock_file_path();
		if ( file_exists( $lock_file ) ) {
			@file_put_contents( $lock_file, (string) time() );
		}
	}

	/**
	 * Hold the sync lock for a full sync's scan, whether or not it is there.
	 *
	 * For the batch that has just taken the scan's place (claim_scan_batch()),
	 * and for one PHP killed as it hands the scan on (on_scan_death()): either
	 * is the sync at work. refresh_lock() alone left a scan without one for
	 * good once a batch had died and let it go, so Fetch Inventory or the
	 * hourly sync could start over it as soon as it paused for anything but
	 * "scanning" - an import of its put off by eBay's rate limit, say.
	 */
	private static function take_lock() {
		@file_put_contents( self::get_lock_file_path(), (string) time() );
	}

	/**
	 * Release the sync lock.
	 */
	private static function release_lock() {
		$lock_file = self::get_lock_file_path();
		if ( file_exists( $lock_file ) ) {
			@unlink( $lock_file );
		}
	}

	/**
	 * Start a full sync.
	 *
	 * @param bool $force If true, bypass the "already running" guard.
	 */
	public function start_full_sync( $force = false ) {
		// License check: can the user import more products?
		$license = TCGiant_Sync_Entitlements::instance();
		// The limit caps how many products a store may hold, not whether the
		// ones it already has stay in step with eBay.
		//
		// This is the fault 3.7.12 set out to fix and did not. That release
		// corrected the per-item checks inside the import loops, but every way
		// INTO those loops still refused at the door — so the loops it fixed
		// were never reached and nothing changed. A store over the limit went
		// on receiving nothing at all: no stock, no prices, no ended listings,
		// and no pruning either, since pruning only follows a scan that ran.
		//
		// The per-item checks hold back listings that would create a new
		// product. Everything already imported carries on.
		if ( ! $license->can_import() ) {
			TCGiant_Sync_Logger::log(
				sprintf(
					'Free tier limit reached (%d/%d active products). Products already imported carry on syncing; only new listings are held back. Upgrade to TCGiant Sync Pro for unlimited imports.',
					$license->get_active_product_count(),
					$license->get_free_limit()
				),
				'warning'
			);
		}

		// Guard: don't restart if a sync is already in progress (prevents cron overlap).
		//
		// Nor, since 3.30.0, over a full sync whose pages are all read and
		// whose imports are still to run, whatever it says: "rate_limited"
		// when eBay put one off, which this started again from page 1,
		// cancelling it (full_imports_waiting()).
		//
		// But a delta sync that has died - no progress for SYNC_STALL_MINUTES,
		// no run of it queued - is taken over, as the hourly sync takes one
		// over (delta_has_died()). Its "scanning" turned the weekly full sync
		// away week after week, on the shops whose deltas died most. Its place
		// in its window (DELTA_PROGRESS_OPTION) is kept: should this full sync
		// not complete, the next delta carries on from there.
		if ( ! $force ) {
			$current    = self::get_sync_state();
			$dead_delta = self::delta_has_died( $current );
			if ( ! $dead_delta && ( in_array( $current['status'], array( 'scanning', 'importing' ), true ) || self::scan_still_running( $current ) || self::full_imports_waiting( $current ) ) ) {
				TCGiant_Sync_Logger::log( 'Sync already in progress - skipping duplicate request.' );
				return new WP_Error(
					'already_running',
					__( 'A sync is already running.', 'tcgiant-sync' )
				);
			}
			if ( $dead_delta ) {
				TCGiant_Sync_Logger::warning( sprintf(
					'The delta sync has shown no progress for over %d minutes and no run of it is queued, so the full sync takes it over. Its place in the window it was reading is kept.',
					self::SYNC_STALL_MINUTES
				) );
			}
		}

		// Forced, as Fetch Inventory and Prune Inventory are, but not over a
		// sync that is still working. Pressed once the lock looked stale, ten
		// minutes into a full sync's scan, it started that scan again from
		// page 1 and cancelled the imports it had queued, so a large
		// catalogue fetched again every half hour never got past its first
		// pages; pressed once the scan was done, it cancelled the imports
		// still waiting all the same. A sync that has recorded nothing for as
		// long as the hourly sync waits before presuming it dead can still be
		// started again, and so can one with no import left waiting.
		//
		// A scan is judged by the page it last began, scan_page_at, which only
		// the scan writes. The imports it queued keep last_activity_ts fresh
		// long after the host has killed the scan itself, and judged by that,
		// a scan dead for hours could not be started again.
		//
		// And, since 3.27.6, by the listing it last began: one page can take a
		// scan many requests now, each one stopping in good time and handing
		// on to the next, and scan_page_at is written only as a page begins.
		if ( $force ) {
			$current   = self::get_sync_state();
			$status    = (string) ( $current['status'] ?? '' );
			$scan_idle = time() - self::scan_heartbeat( $current );
			$stall     = self::SYNC_STALL_MINUTES * MINUTE_IN_SECONDS;
			if ( in_array( $status, array( 'scanning', 'limit_reached' ), true ) && 'full' === ( $current['sync_mode'] ?? 'full' ) && $scan_idle <= $stall
				&& self::scan_has_stalled( $current ) ) {
				// It has stopped, but not for long enough to be given up on:
				// Resume Import carries on from the listing it stopped at, and
				// starting again would read every page from the first.
				TCGiant_Sync_Logger::log( sprintf(
					'Full sync not started again: the one running has made no progress for %d seconds (page %d). Resume Import carries it on from where it stopped.',
					$scan_idle,
					(int) ( $current['current_page'] ?? 0 )
				) );
				return new WP_Error(
					'scan_stalled',
					sprintf(
						/* translators: 1: the page the scan has reached, 2: minutes without progress, 3: minutes */
						__( 'A full sync is still reading your eBay listings (page %1$d so far), but has made no progress for %2$d minutes, so it was not started again from page 1. Press Resume Import to carry it on from where it stopped. If it shows no progress for %3$d minutes, you can start it again.', 'tcgiant-sync' ),
						(int) ( $current['current_page'] ?? 0 ),
						(int) floor( $scan_idle / MINUTE_IN_SECONDS ),
						self::SYNC_STALL_MINUTES
					)
				);
			}
			// Since 3.27.6, whatever it says - "rate_limited" or "limit_reached"
			// as well as "scanning" - and by its queued next batch or its
			// backstop as well as by its progress: see scan_still_running().
			if ( self::scan_still_running( $current ) ) {
				TCGiant_Sync_Logger::log( 'scanning' === $status
					? sprintf(
						'Full sync not started again: the one running is still scanning (page %d, its last progress %d seconds ago).',
						(int) ( $current['current_page'] ?? 0 ),
						$scan_idle
					)
					: sprintf(
						'Full sync not started again: the one running is still reading pages, though it says "%s" (page %d, its last progress %d seconds ago).',
						$status,
						(int) ( $current['current_page'] ?? 0 ),
						$scan_idle
					) );
				if ( $scan_idle <= $stall ) {
					return new WP_Error(
						'scan_running',
						sprintf(
							/* translators: 1: the page the scan has reached, 2: minutes */
							__( 'A full sync is still reading your eBay listings (page %1$d so far), so it was not started again from page 1. Press Process Queue to run what it has waiting. If it shows no progress for %2$d minutes, you can start it again.', 'tcgiant-sync' ),
							(int) ( $current['current_page'] ?? 0 ),
							self::SYNC_STALL_MINUTES
						)
					);
				}
				return new WP_Error(
					'scan_waiting',
					sprintf(
						/* translators: %d: the page the scan has reached */
						__( 'A full sync is part way through reading your eBay listings (page %d so far) and its next batch is waiting to run, so it was not started again from page 1. Press Resume Import to carry it on now, or Emergency Stop first to start again.', 'tcgiant-sync' ),
						(int) ( $current['current_page'] ?? 0 )
					)
				);
			}

			if ( 'importing' === $status && ! self::sync_has_stalled( $current ) && self::item_imports_pending() ) {
				TCGiant_Sync_Logger::log( sprintf(
					'Full sync not started again: the last sync is still importing the listings it queued (last progress %d seconds ago), and starting again would cancel them.',
					(int) self::sync_idle_seconds( $current )
				) );
				return new WP_Error(
					'imports_running',
					sprintf(
						/* translators: %d: minutes */
						__( 'The last sync is still importing the listings it queued, so a new one was not started: that would cancel them. Press Process Queue to run what it has waiting. If it shows no progress for %d minutes, you can start it again.', 'tcgiant-sync' ),
						self::SYNC_STALL_MINUTES
					)
				);
			}
		}

		// File lock: prevent concurrent execution from overlapping cron triggers.
		//
		// This is why "force" is not absolute: a scan holding the lock keeps it
		// until it finishes or the lock goes stale, so the caller has to be told
		// the request was declined rather than shown a success message.
		if ( ! self::acquire_lock( 'full_sync' ) ) {
			return new WP_Error(
				'sync_locked',
				__( 'Another sync is currently running. Wait for it to finish, or use Emergency Stop first.', 'tcgiant-sync' )
			);
		}

		// A full sync that starts - Fetch Inventory, the weekly one or its
		// retry - ends the weekly full sync's retries (3.30.1).
		self::end_weekly_retries();

		// Clear any previous pending sync jobs to prevent stacking.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'tcgiant_sync_fetch_listings', null, 'tcgiant_sync_group' );
			as_unschedule_all_actions( 'tcgiant_sync_scan_all_pages', null, 'tcgiant_sync_group' );
			wp_clear_scheduled_hook( 'tcgiant_sync_scan_resume' );
			as_unschedule_all_actions( 'tcgiant_sync_fetch_delta_events', null, 'tcgiant_sync_group' );
			as_unschedule_all_actions( 'tcgiant_sync_process_item_import', null, 'tcgiant_sync_imports' );
			as_unschedule_all_actions( 'tcgiant_sync_download_images', null, 'tcgiant_sync_images' );
			// The clean-up's follow-up for the last sync: its products are
			// this sync's clean-up's to decide (PRUNE_PENDING_OPTION, below).
			as_unschedule_all_actions( 'tcgiant_sync_prune_orphans', array( 'follow_up' => true ), 'tcgiant_sync_group' );
		}

		$settings = TCGiant_Sync_OAuth::instance()->get_settings();
		$filter_name = ! empty( $settings['category_ids'] ) ? $settings['category_ids'] : 'All Categories';

		// Clear cached category ID transient so we get fresh resolution.
		self::refresh_category_filter( $settings );

		// Where the delta picks up once this finishes - see full_sync_position().
		// It is also what this scan is known by: a batch queued for another
		// scan, or one still running when this replaced it, stops on seeing it.
		$scan_started = gmdate( 'Y-m-d\TH:i:s.000\Z' );

		// The last scan's place in its pages goes with it.
		self::clear_scan_progress();

		// Reset sync state.
		self::update_sync_state( array(
			'status'              => 'scanning',
			'sync_mode'           => 'full',
			'delta_mod_from'      => '',
			'total_found'         => 0,
			'total_queued'        => 0,
			'total_processed'     => 0,
			'total_errors'        => 0,
			// Of the totals above, what the scan imported itself, for telling
			// the queued imports' progress apart from it.
			'scan_inline'         => 0,
			'scan_inline_errors'  => 0,
			'scan_flushed'        => '',
			'current_page'        => 1,
			'total_pages'         => 0,
			'filter_name'         => $filter_name,
			'started_at'          => current_time( 'mysql' ),
			'full_started_at'     => $scan_started,
			'last_item_title'     => '',
			'rate_limit_retries'  => 0,
			'scan_complete_clean' => false,
			'delta_paused_for'    => '',
			'delta_paused_code'   => '',
			'delta_paused_until'  => 0,
			// Listings seen on the primary eBay site and on others, for the
			// warning finalize_scan() gives when the marketplace looks wrong.
			'site_primary_seen'   => 0,
			'site_other_seen'     => 0,
			'site_other_sites'    => array(),
			// The scan's own heartbeat: see the refusal above.
			'scan_page_at'        => time(),
		) );

		// Clear active IDs list for pruning orphaned items, and any prune still
		// working through the last scan's list: this scan makes a new one.
		delete_option( self::ACTIVE_IDS_OPTION );
		delete_option( self::PRUNE_QUEUE_OPTION );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'tcgiant_sync_prune_orphans', null, self::GROUP_SCAN );
		}
		// And what the last clean-up kept to ask eBay about again: this sync's decides afresh.
		delete_option( self::PRUNE_PENDING_OPTION );

		$api = TCGiant_Sync_API::instance();
		TCGiant_Sync_Logger::log( sprintf(
			'Starting full sync for: %s (API budget: %d/%d calls remaining today)',
			$filter_name, $api->get_remaining_today(), $api->get_today_limit()
		) );
		self::queue_scan_batch( $scan_started );

		return true;
	}

	/**
	 * Start a delta sync — only import items modified since the last successful sync.
	 *
	 * Falls back to a full sync if there is no previous sync timestamp (e.g., first run).
	 */
	public function start_delta_sync() {
		// A sync whose import phase is over that nothing has completed - its
		// last import's request killed outright, with nobody at the dashboard
		// - is completed first, as the dashboard's poll would (complete_sync(),
		// 3.30.0). A full sync then hands on to this delta from when it began.
		// It used to say "importing" until it was taken for dead below and
		// replaced, with no position moved and no clean-up; on a shop with no
		// position yet, the full sync it fell back to was refused over it.
		self::complete_sync( 'poll' );

		$state = self::get_sync_state();

		// A full sync whose pages are all read, with imports of its own still
		// to run: they complete it. Under "importing", as below; and since
		// 3.30.0 under "rate_limited", which was taken for idle - the full sync
		// replaced, or on a shop with no position yet started again, and the
		// import eBay had put off cancelled (full_imports_waiting()).
		if ( self::full_imports_waiting( $state ) ) {
			TCGiant_Sync_Logger::log( 'Sync already in progress — skipping delta sync request.' );
			return;
		}

		// A full sync that has just completed, with its clean-up queued: the
		// clean-up runs on the state that sync left, and a delta started
		// first leaves it nothing to run on (build_prune_queue()). So the
		// delta waits for it, at most PRUNE_FIRST_WAIT_SECONDS (3.30.0), and
		// then starts from when that full sync began.
		if ( self::prune_first_waiting( $state ) ) {
			TCGiant_Sync_Logger::log( 'Delta sync not started yet: the inventory pruning queued when the full sync completed has still to run, and a delta started first would leave it nothing to run on. The delta starts at a later scheduled sync, from when that full sync began.' );
			return;
		}

		$last_sync = ! empty( $state['last_successful_sync_at'] ) ? $state['last_successful_sync_at'] : '';

		// No previous sync? Fall back to full sync.
		if ( empty( $last_sync ) ) {
			TCGiant_Sync_Logger::log( 'No previous sync timestamp found — falling back to full sync.' );
			$this->start_full_sync();
			return;
		}

		// No licence check here. Being over the limit holds back new listings,
		// which the per-item check in run_delta_events() does; it is not a
		// reason to stop updating the products a store already has.

		// Guard: don't restart if a sync is already in progress.
		//
		// Nor if its next run is waiting in the queue, however long that has
		// taken. On a quiet site whose scheduled tasks only run when someone
		// visits, or behind a long queue of image downloads, a live sync can
		// go well past thirty minutes between runs - and tearing it down then
		// begins its window again from the top, so a large one never finished.
		//
		// Nor if it is a full sync whose scan is done and an import of which is
		// still queued - one eBay's rate limit put off for up to two hours, say.
		// It records nothing meanwhile, but that import is what completes it,
		// moving the delta sync's position and queuing the pruner. The delta is
		// an Action Scheduler job too, so this waits on nothing it would not.
		//
		// Nor, since 3.27.6, a full sync's scan still at work under another
		// status - "rate_limited" when an import it queued met eBay's limit,
		// "limit_reached" on the free tier - or waiting for its next batch or
		// its backstop: see scan_still_running(). The delta took it over,
		// cancelled its next batch and left it unfinished.
		if ( self::scan_still_running( $state ) ) {
			TCGiant_Sync_Logger::log( 'Sync already in progress — skipping delta sync request.' );
			return;
		}
		if ( in_array( $state['status'], array( 'scanning', 'importing' ), true ) ) {
			$imports_waiting = 'importing' === $state['status']
				&& 'full' === ( $state['sync_mode'] ?? 'full' )
				&& self::item_imports_pending();
			if ( ! self::sync_has_stalled( $state ) || self::delta_run_queued() || $imports_waiting ) {
				TCGiant_Sync_Logger::log( 'Sync already in progress — skipping delta sync request.' );
				return;
			}

			TCGiant_Sync_Logger::warning( sprintf(
				'Previous sync has shown no progress for over %d minutes and is presumed to have failed. Starting a fresh one.',
				self::SYNC_STALL_MINUTES
			) );
			self::release_lock();
			// A full sync's place in its pages goes with it. A batch of it
			// still running, against every sign, finds its place gone and stops.
			self::clear_scan_progress();
		}

		// File lock: prevent concurrent execution.
		if ( ! self::acquire_lock( 'delta_sync' ) ) {
			return;
		}

		// Clear any previous pending sync jobs.
		//
		// But not the item imports a full sync queued. Each is a listing eBay's
		// list gave too little detail for, a new product or an update to one
		// already here (see process_item_import()), and a delta sync reads
		// only what changed since its last window: one cancelled here was not
		// imported until the next full sync. Left queued, an import and this
		// delta can reach the same listing, and both save it the same way:
		// save_as_product(), which finds its product by item number, from
		// eBay's own figures, with its photos handed to the same image batch,
		// which takes one product at a time under its lease and does not
		// fetch again photos it already has. Both are Action Scheduler jobs,
		// run one after the other, so the second finds the product the first
		// saved, and leaves what eBay said when it read the listing.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'tcgiant_sync_fetch_listings', null, 'tcgiant_sync_group' );
			as_unschedule_all_actions( 'tcgiant_sync_scan_all_pages', null, 'tcgiant_sync_group' );
			wp_clear_scheduled_hook( 'tcgiant_sync_scan_resume' );
			as_unschedule_all_actions( 'tcgiant_sync_fetch_delta_events', null, 'tcgiant_sync_group' );
			as_unschedule_all_actions( 'tcgiant_sync_download_images', null, 'tcgiant_sync_images' );
		}

		$settings = TCGiant_Sync_OAuth::instance()->get_settings();
		$filter_name = ! empty( $settings['category_ids'] ) ? $settings['category_ids'] : 'All Categories';

		// Back over the end of the last window: five minutes if it was read
		// near the present, a second if it was wholly in the past - see
		// delta_start_after(). From the state alone, so a restart of the same
		// window starts it at the same moment and keeps its place.
		$mod_from_iso = self::delta_start_after( $last_sync, (string) ( $state['delta_settled_end'] ?? '' ) );

		// Restarting the same window keeps its place. A restart used to begin
		// again from the first listing, so a window whose runs kept dying was
		// worked from the top every hour and never got further.
		$progress = self::delta_progress();
		if ( ! empty( $progress ) && (string) ( $progress['from'] ?? '' ) !== $mod_from_iso ) {
			self::clear_delta_progress();
		}

		self::update_sync_state( array(
			'status'          => 'scanning',
			'sync_mode'       => 'delta',
			'delta_mod_from'  => $mod_from_iso,
			'total_found'     => 0,
			'total_queued'    => 0,
			'total_processed' => 0,
			'total_errors'    => 0,
			'current_page'    => 1,
			'total_pages'     => 0,
			'filter_name'     => $filter_name,
			'started_at'      => current_time( 'mysql' ),
			'last_item_title' => '',
			// A delta sync never builds a complete active-ID list, so it must
			// never leave the pruner authorised.
			'scan_complete_clean' => false,
			// Start of a new window, so start of the item list.
			'delta_offset'        => 0,
			'delta_cursor'        => '',
			'delta_window_from'   => '',
			'delta_window_to'     => '',
			'delta_chain'         => 0,
			'delta_paused_for'    => '',
			'delta_paused_code'   => '',
			'delta_paused_until'  => 0,
			// delta_attempt is deliberately kept. It is how the first run of a
			// restarted sync learns that the last one died reading this window.
			'last_activity'       => current_time( 'mysql' ),
		) );

		TCGiant_Sync_Logger::log( sprintf(
			'Starting delta sync for: %s (changes since %s)',
			$filter_name,
			$mod_from_iso
		) );
		as_enqueue_async_action( 'tcgiant_sync_fetch_delta_events', array(), 'tcgiant_sync_group' );
	}

	/**
	 * Start a sync for specific item IDs.
	 *
	 * @param array $item_ids List of eBay Item IDs to sync.
	 */
	public function start_specific_sync( $item_ids ) {
		// No licence check here either. Someone asking for particular items by
		// hand is usually asking about ones they already have, and refusing
		// outright meant they could not refresh anything at all.

		$state = self::get_sync_state();
		$new_queued = $state['total_queued'] + count( $item_ids );

		$update = array(
			'total_queued' => $new_queued,
			// Syncing a hand-picked set of items says nothing about which
			// listings are still active, so it must not authorise pruning.
			'scan_complete_clean' => false,
		);

		// Marked as its own kind of sync, unless one is already running - in
		// which case these items simply join it. Taking over a running delta
		// sync's status let check_sync_completion() finish it early, part way
		// through a window, and a scheduled run then started that window again
		// from the top.
		//
		// A full sync in its import phase under "rate_limited" or
		// "limit_reached" is still running too (in_import_phase(), 3.30.0):
		// taken over, it would complete as these items alone.
		if ( ! in_array( $state['status'], array( 'scanning', 'importing' ), true ) && ! self::in_import_phase( $state ) ) {
			$update['status']    = 'importing';
			$update['sync_mode'] = 'specific';
		}

		self::update_sync_state( $update );

		foreach ( $item_ids as $item_id ) {
			// Asked for by number: an auction left out of the import says why
			// again, and a relist is looked at afresh, rather than staying
			// quiet because a sync met it earlier.
			delete_transient( 'tcgiant_auction_skip_' . $item_id );
			delete_transient( 'tcgiant_relist_declined_' . $item_id );
			// Asked for by hand, so a listing on another eBay site says why it
			// is not imported, even if it said so in the last few days.
			delete_transient( TCGiant_Sync_Sites::SKIP_TRANSIENT . $item_id );
			as_enqueue_async_action( 'tcgiant_sync_process_item_import', array( 'item_id' => $item_id ), 'tcgiant_sync_imports' );
		}

		TCGiant_Sync_Logger::log( sprintf( 'Manually queued %d specific item(s) for sync.', count( $item_ids ) ), 'success' );
	}

	/**
	 * Re-sync images only for specific eBay Item IDs.
	 *
	 * Fetches image URLs from eBay via GetItem but does NOT update
	 * product data (title, price, stock, etc). Only re-downloads images.
	 *
	 * @param array $item_ids List of eBay Item IDs.
	 */
	public function start_images_only_sync( $item_ids ) {
		$api = TCGiant_Sync_API::instance();
		$mapper = TCGiant_Sync_Mapper::instance();
		$queued = 0;

		foreach ( $item_ids as $item_id ) {
			$item_id = trim( $item_id );
			if ( empty( $item_id ) ) {
				continue;
			}

			// Find the existing WooCommerce product for this eBay item.
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$product_id = $wpdb->get_var( $wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_ebay_item_id' AND meta_value = %s LIMIT 1",
				$item_id
			) );

			if ( ! $product_id ) {
				TCGiant_Sync_Logger::warning( sprintf( 'Images-only sync: No WooCommerce product found for eBay Item %s. Skipping.', $item_id ) );
				continue;
			}

			// Fetch the item from eBay to get current image URLs.
			$ebay_response = $api->get_item( $item_id );
			if ( is_wp_error( $ebay_response ) || ! isset( $ebay_response['Item'] ) ) {
				$msg = is_wp_error( $ebay_response ) ? $ebay_response->get_error_message() : 'No item data returned';
				TCGiant_Sync_Logger::error( sprintf( 'Images-only sync: Failed to fetch eBay Item %s: %s', $item_id, $msg ) );
				continue;
			}

			$ebay_item = $ebay_response['Item'];

			// Extract main product images.
			$all_images = array();
			if ( isset( $ebay_item['PictureDetails']['PictureURL'] ) ) {
				$pics = $ebay_item['PictureDetails']['PictureURL'];
				$all_images = is_array( $pics ) ? $pics : array( $pics );
			}

			// Extract variation-specific images — map them to WC variation IDs.
			if ( isset( $ebay_item['Variations'] ) ) {
				$product_data = $mapper->map_ebay_to_woo( $ebay_item );
				// We need to call save_as_product to get variation_ids populated,
				// but we don't want to update product data.
				// Instead, match existing variations by SKU.
				if ( ! empty( $product_data['variations'] ) ) {
					foreach ( $product_data['variations'] as $var ) {
						if ( ! empty( $var['image_url'] ) && ! empty( $var['sku'] ) ) {
							$var_wc_id = wc_get_product_id_by_sku( $var['sku'] );
							if ( $var_wc_id ) {
								$all_images[] = array( $var['image_url'], $var_wc_id );
							}
						}
					}
				}
			}

			if ( empty( $all_images ) ) {
				TCGiant_Sync_Logger::log( sprintf( 'Images-only sync: No images found on eBay for Item %s.', $item_id ) );
				continue;
			}

			// Pictures held for the product, which may be photos the shop
			// changed on eBay, are let go: asked for by item, they come in
			// (3.30.4, TCGiant_Sync_Own_Photos::release()).
			if ( class_exists( 'TCGiant_Sync_Own_Photos' ) && TCGiant_Sync_Own_Photos::release( (int) $product_id ) ) {
				TCGiant_Sync_Logger::log( sprintf( 'Images-only sync: WC #%d\'s eBay pictures, held before, are let go and downloaded.', $product_id ) );
			}

			// Set external eBay image URLs — localized in background.
			TCGiant_Sync_Image_Localizer::set_external_images( (int) $product_id, $all_images );

			$queued++;
			TCGiant_Sync_Logger::log( sprintf(
				'Images-only sync: Queued %d image(s) for WC #%d (eBay %s).',
				count( $all_images ), $product_id, $item_id
			) );
		}

		TCGiant_Sync_Logger::log( sprintf( 'Images-only sync: Queued image downloads for %d product(s).', $queued ), 'success' );
	}

	/**
	 * Fetch modified items via GetSellerEvents and process them directly.
	 *
	 * Wrapper only. start_delta_sync() takes the lock and then hands off to this
	 * asynchronously, so this is where it has to be given back — on every exit,
	 * including the early returns and anything thrown. It never was, so each run
	 * left the file behind for the next one to report stale and break. That was
	 * merely noisy at a 15 minute interval, but on a shorter one every run after
	 * the first was refused the lock and skipped in silence, and a manual Fetch
	 * Inventory within ten minutes of a delta sync was refused for the same
	 * reason.
	 */
	public function fetch_delta_events() {
		// A run PHP kills leaves a line saying how, and on which listing, where
		// it used to leave nothing at all - the lines that would have said so
		// were still in the log buffer.
		TCGiant_Sync_Runtime::watch( self::DELTA_JOB, array( __CLASS__, 'on_delta_death' ) );
		// Another plugin whose work on a product save saves the product again,
		// round and round, is stopped after a few rounds - rather than taking
		// this run down with it in the first listing it saves.
		TCGiant_Sync_Runtime::guard_loops();
		TCGiant_Sync_Runtime::guard_cache();

		try {
			$this->run_delta_events();
		} finally {
			TCGiant_Sync_Runtime::unguard_cache();
			TCGiant_Sync_Runtime::unguard_loops();
			// What the run learnt of its listings' categories (3.28.4).
			TCGiant_Sync_Category_Memory::end();
			TCGiant_Sync_Runtime::unwatch();
			self::$slice_in_flight = false;
			self::release_lock();
		}
	}

	/**
	 * PHP has killed a delta run. Runs on shutdown, so it must allocate little.
	 *
	 * The `finally` above never runs after a fatal, so the lock is released
	 * here. And a run killed while importing a listing hands straight on to the
	 * next, instead of leaving the sync to sit until the hourly poll decides it
	 * is dead: that run finds the listing it died on, tries it once more, and
	 * steps over it if it dies again, so this cannot go round for ever.
	 *
	 * @param string $message What the death record said.
	 */
	public static function on_delta_death( $message ) {
		self::release_lock();

		if ( ! self::$slice_in_flight || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		// Not after Emergency Stop, which the dying run may not have seen.
		if ( self::stop_pressed() ) {
			return;
		}

		// Pending, not merely queued: Action Scheduler still counts the action
		// this request was running. When the host ends a request without a
		// PHP error - a time limit of its own - nothing marks that action
		// finished for five minutes, so "queued" was true, nothing was handed
		// on, and the sync sat until the hourly poll found it idle.
		if ( ! self::delta_run_pending() ) {
			as_enqueue_async_action( 'tcgiant_sync_fetch_delta_events', array(), self::GROUP_SCAN );
		}
	}

	/**
	 * Fetch modified items via GetSellerEvents and process them directly.
	 *
	 * GetSellerEvents says which listings changed in a period, but in practice
	 * without their item specifics or full pictures, so most changed listings
	 * still cost a GetItem each - see the fallback in the loop. Max time window
	 * is 48 hours per eBay API rules.
	 */
	private function run_delta_events() {
		// Raised before the fetch, which is the slow part. It used to be raised
		// a hundred lines further down, after the download and the parse had
		// already run under whatever limit the host set.
		TCGiant_Sync_Runtime::raise_time_limit( 300 );

		$state = self::get_sync_state();
		$mod_from = $state['delta_mod_from'] ?? '';

		if ( empty( $mod_from ) ) {
			TCGiant_Sync_Logger::error( 'Delta events: No delta_mod_from timestamp in state.' );
			self::distrust_event_records();
			self::update_sync_state( array(
				'status'                  => 'complete',
				'last_completed'          => current_time( 'mysql' ),
				'last_successful_sync_at' => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
			) );
			return;
		}

		// How much time to ask for. Starts at eBay's maximum and is cut down
		// whenever the answer would be too large — see the handling below.
		$window_minutes = (int) ( $state['delta_window_minutes'] ?? self::DELTA_WINDOW_MAX_MINUTES );
		$window_minutes = max( self::DELTA_WINDOW_MIN_MINUTES, min( self::DELTA_WINDOW_MAX_MINUTES, $window_minutes ) );

		// The last run to ask for exactly this window never came back.
		//
		// A request that runs out of memory or time is stopped dead: no error
		// reaches this code, nothing is written, and the next run asked for the
		// same window and died the same way, for ever. That is what a shop on
		// WordPress.com was seeing - the action failing after several minutes,
		// over and over, with its newest listings never arriving. So every fetch
		// notes what it is about to ask for and clears the note once eBay has
		// answered. Finding the note still here means the request was killed
		// while reading, and the only cure in our hands is to ask for less. The
		// size ceiling comes down with it, for a while: whatever stopped the
		// host, it stopped it below the ceiling we had set, and otherwise the
		// window would widen straight back into the same wall.
		$kills         = 0;
		$died_on_floor = false;

		if ( self::delta_attempt_key( $mod_from, $window_minutes ) === (string) ( $state['delta_attempt'] ?? '' ) ) {
			$kills = (int) ( $state['delta_attempt_kills'] ?? 0 ) + 1;

			if ( $window_minutes > self::DELTA_WINDOW_MIN_MINUTES ) {
				$asked    = min( $window_minutes, max( 1, (int) ( $state['delta_attempt_span'] ?? $window_minutes ) ) );
				$narrower = self::narrower_delta_window( $window_minutes, $asked );
				$ceiling  = max( self::DELTA_LEARNED_CEILING_MIN, (int) floor( self::delta_byte_ceiling( $state ) / 2 ) );

				TCGiant_Sync_Logger::warning( sprintf(
					'The last attempt to read %d minutes of changes from eBay was stopped before it finished, usually by the host for using too much memory or time. Asking for %d minutes instead, and reading no more than %d MB at a time for the next %d days — the sync position is unchanged, so nothing is skipped.',
					$asked,
					$narrower,
					max( 1, (int) round( $ceiling / 1048576 ) ),
					self::DELTA_LEARNED_CEILING_DAYS
				) );

				self::update_sync_state( array_merge( self::fresh_delta_window(), array(
					'delta_window_minutes'     => $narrower,
					'delta_byte_ceiling'       => $ceiling,
					'delta_byte_ceiling_until' => time() + self::DELTA_LEARNED_CEILING_DAYS * DAY_IN_SECONDS,
				) ) );

				$window_minutes = $narrower;
				$kills          = 0;
				$state          = self::get_sync_state();
			} elseif ( $kills >= self::DELTA_FLOOR_KILLS ) {
				$died_on_floor = true;
			} else {
				TCGiant_Sync_Logger::warning( sprintf(
					'The last attempt to read the %d minutes of changes from %s was stopped before it finished. Trying again (attempt %d of %d) before stepping over them.',
					self::DELTA_WINDOW_MIN_MINUTES,
					$mod_from,
					$kills + 1,
					self::DELTA_FLOOR_KILLS
				) );
			}
		}

		// Carrying on through a window keeps the end it started with. It used to
		// become "now" again on every run, so the window grew between runs while
		// the place in it was still counted from the top. The window's start is
		// stored with its end, so a place belonging to some other window is
		// never applied to this one. A sync updated part way through a window
		// has no record of it either way, and carries on exactly as it did.
		//
		// The place is kept per listing, not per batch of forty, and outlives a
		// restart of the same window. Before, a run that died anywhere in its
		// batch had saved nothing, the hourly restart wiped what an earlier
		// batch had saved, and the next run began the window again from its
		// first listing - every hour, for ever. Two shops sat on one window
		// that way, one for eleven days.
		$progress = self::delta_progress();

		if ( empty( $progress ) ) {
			$progress = self::legacy_delta_progress( $state, $mod_from );
		}

		$resuming = (string) ( $progress['from'] ?? '' ) === $mod_from && '' !== (string) ( $progress['to'] ?? '' );

		if ( ! $resuming && ! empty( $progress ) ) {
			self::clear_delta_progress();
			$progress = array();
		}

		// The last run died while importing a listing - after eBay had
		// answered, so the read note above says nothing about it.
		if ( $resuming && '' !== (string) ( $progress['in_flight'] ?? '' ) ) {
			$progress = self::after_slice_death( $progress, $mod_from );
		}

		$cursor    = $resuming ? (string) ( $progress['cursor'] ?? '' ) : '';
		$offset    = $resuming ? max( 0, (int) ( $progress['done'] ?? 0 ) ) : 0;
		$pinned_to = $resuming ? (string) $progress['to'] : '';

		// A sync updated from 3.25 part way through a window kept only a count,
		// and no record of which window. It carries on by that count, as it
		// always did.
		if ( ! $resuming && '' === (string) ( $state['delta_window_from'] ?? '' ) ) {
			$offset = max( 0, (int) ( $state['delta_offset'] ?? 0 ) );
		}

		// Carrying on through a window already read: its listings were kept,
		// in brief, the first time, so eBay is not asked for all of them again.
		// Every run used to re-download and re-parse the whole window to work
		// on forty of it.
		$cached     = $resuming ? self::cached_delta_rows( $mod_from, $pinned_to ) : null;
		$from_cache = null !== $cached;

		// A request already heavy before eBay has even been asked - the hourly
		// poll shares its request with the order sync and anything else due -
		// hands the read to a fresh one. Once per window, so it cannot bounce.
		if ( ! $from_cache
			&& TCGiant_Sync_Runtime::memory_share() > self::DELTA_START_MEMORY_SHARE
			&& $mod_from !== (string) ( $state['delta_fresh_request_for'] ?? '' ) ) {
			TCGiant_Sync_Logger::log( sprintf(
				'This request was already using %d%% of the memory limit before reading eBay, so the read moves to a fresh request.',
				(int) round( TCGiant_Sync_Runtime::memory_share() * 100 )
			) );
			self::continue_delta( array( 'delta_fresh_request_for' => $mod_from ) );
			return;
		}

		$from_ts = strtotime( $mod_from );
		$window  = $window_minutes * 60;

		if ( $resuming ) {
			$mod_to = $pinned_to;
		} else {
			$mod_to = gmdate( 'Y-m-d\TH:i:s.000\Z' );

			if ( ( strtotime( $mod_to ) - $from_ts ) > $window ) {
				$mod_to = gmdate( 'Y-m-d\TH:i:s.000\Z', $from_ts + $window );
				TCGiant_Sync_Logger::log( sprintf(
					'Reading changes from %s to %s this run (a %d minute window); the next sync resumes from there.',
					$mod_from, $mod_to, $window_minutes
				), 'warning' );
			}
		}

		// How much time this run actually asks for, which is less than the
		// window whenever the sync is nearly caught up. Narrowing halves this,
		// not the window: a shop polled hourly with a 48-hour window used to
		// need six refusals, each one downloaded in full, before the window was
		// shorter than the hour it was actually asking about.
		$span_minutes = max( 1, (int) ceil( ( strtotime( $mod_to ) - $from_ts ) / 60 ) );

		// Cut short by the window rather than reaching the present, so there is
		// more after it still to read.
		$clamped = ( strtotime( $mod_to ) - $from_ts ) >= $window;

		// Already at the shortest window, and the request reading it has been
		// killed every time it was tried - without a size ceiling, so trying
		// again would only die again. Refusing to move would stop the sync for
		// good, which is worse than stepping over fifteen minutes and saying
		// so, as the refusal below does when eBay will not answer at all.
		if ( $died_on_floor ) {
			TCGiant_Sync_Logger::error( sprintf(
				'The changes between %s and %s could not be read even %d minutes at a time; each of %d attempts was stopped before it finished. Moving past them so syncing continues — run Fetch Inventory to pick up anything altered during that period.',
				$mod_from,
				$mod_to,
				self::DELTA_WINDOW_MIN_MINUTES,
				$kills
			) );

			self::distrust_event_records();
			self::update_sync_state( array_merge( self::fresh_delta_window(), array(
				'status'                  => 'complete',
				'last_completed'          => current_time( 'mysql' ),
				'last_successful_sync_at' => $mod_to,
				'delta_attempt'           => '',
				'delta_attempt_kills'     => 0,
			) ) );
			return;
		}

		$api = TCGiant_Sync_API::instance();

		// No ceiling once the window is as short as it goes. There is nothing
		// narrower to ask for, so the choice is between trying and skipping,
		// and the ceiling sits well below what would actually fail.
		$ceiling    = self::delta_byte_ceiling( $state );
		$byte_limit = $window_minutes > self::DELTA_WINDOW_MIN_MINUTES ? $ceiling : 0;

		if ( $from_cache ) {
			// Shaped as eBay's answer, so everything below reads it the same way.
			$response   = array( 'Ack' => 'Success', 'ItemArray' => array( 'Item' => $cached ) );
			$body_bytes = (int) ( $progress['body_bytes'] ?? 0 );
			$settled    = ! empty( $progress['settled'] );
			// When eBay was read for it. A window kept by 3.28.4 has no time,
			// and records no renewal without a full read (3.28.6).
			$read_ts    = (int) ( $progress['read_at'] ?? 0 );
			unset( $cached );
		} else {
			self::update_sync_state( array(
				'delta_attempt'       => self::delta_attempt_key( $mod_from, $window_minutes ),
				'delta_attempt_kills' => $kills,
				'delta_attempt_span'  => $span_minutes,
			) );

			$response   = $api->get_seller_events( $mod_from, $mod_to, $byte_limit );
			$body_bytes = $api->get_last_body_bytes();

			// Whether this window was wholly in the past as eBay was read for
			// it, so the next one need not reach back five minutes over its
			// end - by eBay's clock, the Timestamp of its answer, as this
			// server's can be wrong; by the server's only when the answer has
			// none. A window read near the present before stays near it: its
			// listings already done came from that read.
			$read_at = is_array( $response ) && isset( $response['Timestamp'] ) && is_string( $response['Timestamp'] ) ? strtotime( $response['Timestamp'] ) : false;

			// A window whose end eBay's clock had not reached - this server's
			// clock ahead of eBay's - holds only what eBay had recorded by its
			// now, so it is taken as read that far, and the next starts from
			// there. It was taken as read to its end, and whatever eBay
			// recorded in between was never read: with a clock 90 minutes
			// fast, every change. Even when eBay's now is before the window's
			// start - the first window after the update, starting from where
			// 3.27 took its last as read - so the next reaches back over the
			// changes that one never read.
			if ( false !== $read_at && $read_at < strtotime( $mod_to ) ) {
				$mod_to  = gmdate( 'Y-m-d\TH:i:s.000\Z', $read_at );
				$clamped = ( strtotime( $mod_to ) - $from_ts ) >= $window;
			}

			$settled = ( ( false !== $read_at ? $read_at : time() ) - strtotime( $mod_to ) ) >= self::DELTA_OVERLAP_NEAR_SECONDS
				&& ( ! $resuming || ! empty( $progress['settled'] ) );

			// When eBay was read for it, kept with the place so that later
			// runs of the window know (3.28.6): by eBay's clock, as above.
			$read_ts = false !== $read_at ? (int) $read_at : time();

			// Answered, one way or another, so this request was not killed reading it.
			$answered = array(
				'delta_attempt'       => '',
				'delta_attempt_kills' => 0,
			);

			// Stop pressed while eBay was being read - the slow part of a run.
			// This request's copy of the state predates it, and writing the
			// note above into that copy put "scanning" back over the Stop.
			// The note is cleared in the same write: left behind, the next
			// run would take the read for one the host had killed.
			if ( self::stop_pressed() ) {
				$answered['status'] = 'stopped';
				self::update_sync_state( $answered );
				TCGiant_Sync_Logger::log( 'Delta sync stopped as requested. It starts again at the next scheduled sync.' );
				return;
			}

			self::update_sync_state( $answered );
		}

		// Handle rate limiting.
		if ( is_wp_error( $response ) && 'rate_limited' === $response->get_error_code() ) {
			$state_for_retry = self::get_sync_state();
			$paused_code     = self::is_out_of_calls( $response ) ? 'out_of_calls' : 'rate_limited';
			$retries         = self::pauses_in_a_row( $state_for_retry, $paused_code, false );
			$retry_delay     = $this->get_rate_limit_backoff_delay( $retries );
			self::update_sync_state( array(
				'status'             => 'rate_limited',
				'rate_limit_retries' => $retries + 1,
				'delta_paused_for'   => $response->get_error_message(),
				'delta_paused_code'  => $paused_code,
				'delta_paused_until' => time() + $retry_delay,
			) );
			TCGiant_Sync_Logger::log( sprintf(
				'eBay API rate limit hit during delta events fetch (attempt %d). Auto-retry in %d minutes.',
				$retries + 1, $retry_delay / 60
			), 'warning' );
			as_schedule_single_action( time() + $retry_delay, 'tcgiant_sync_fetch_delta_events', array(), 'tcgiant_sync_group' );
			return;
		}

		// More than this site can safely read at once - or so much that eBay
		// could not send it before the request timed out, which used to retry
		// the identical window for ever. The remedy for both is the same as for
		// eBay's own refusal below - ask for less time - but kept apart from it,
		// because that branch steps over the period once the window can narrow
		// no further, and that must never happen to changes that are sitting
		// there to be read. At the shortest window, which is fetched without a
		// ceiling, a timeout falls to the general error handling instead, which
		// holds the position and tries again on the next run.
		$too_large = is_wp_error( $response ) && 'response_too_large' === $response->get_error_code();
		$timed_out = is_wp_error( $response ) && 'http_request_failed' === $response->get_error_code()
			&& false !== stripos( $response->get_error_message(), 'timed out' );

		if ( ( $too_large || $timed_out ) && $window_minutes > self::DELTA_WINDOW_MIN_MINUTES ) {
			$narrower = self::narrower_delta_window( $window_minutes, $span_minutes );

			if ( $too_large ) {
				TCGiant_Sync_Logger::log( sprintf(
					'The changes for those %d minutes come to more than %d MB, which is more than this site can safely read at once with a %s memory limit. Asking for %d minutes instead and trying again — the sync position is unchanged, so nothing is skipped.',
					$span_minutes,
					max( 1, (int) round( $byte_limit / 1048576 ) ),
					(string) ini_get( 'memory_limit' ),
					$narrower
				), 'warning' );
			} else {
				TCGiant_Sync_Logger::log( sprintf(
					'eBay did not finish sending the changes for those %d minutes before the request timed out. Asking for %d minutes instead and trying again — the sync position is unchanged, so nothing is skipped.',
					$span_minutes,
					$narrower
				), 'warning' );
			}

			self::continue_delta( array_merge( self::fresh_delta_window(), array(
				'status'               => 'complete',
				'last_completed'       => current_time( 'mysql' ),
				'delta_window_minutes' => $narrower,
			) ) );
			return;
		}

		// eBay refuses any window whose answer would exceed 3000 records, and
		// says to ask for less time. Retrying the same window can only ever earn
		// the same refusal, so a busy period stopped the sync outright: the
		// position is held (rightly — nothing may be skipped), the window is
		// recalculated identically, and eBay says no again. One seller sat five
		// days behind exactly this way, with no new listings arriving at all.
		//
		// So halve the window and try again.
		if ( is_wp_error( $response ) && self::is_result_set_too_large( $response ) ) {

			if ( $window_minutes > self::DELTA_WINDOW_MIN_MINUTES ) {
				$narrower = self::narrower_delta_window( $window_minutes, $span_minutes );

				TCGiant_Sync_Logger::log( sprintf(
					'eBay will not return that many changes at once. Asking for %d minutes instead of %d and trying again — the sync position is unchanged, so nothing is skipped.',
					$narrower,
					$span_minutes
				), 'warning' );

				self::continue_delta( array_merge( self::fresh_delta_window(), array(
					'status'               => 'complete',
					'last_completed'       => current_time( 'mysql' ),
					'last_activity'        => current_time( 'mysql' ),
					'delta_window_minutes' => $narrower,
				) ) );
				return;
			}

			// Already at the shortest window we are prepared to ask for, and
			// still too much. Refusing to move would deadlock for ever, which is
			// worse than stepping over it and saying so plainly.
			TCGiant_Sync_Logger::error( sprintf(
				'eBay will not return the changes between %s and %s even at a %d minute window. Moving past it so syncing continues — run Fetch Inventory to pick up anything altered during that period.',
				$mod_from,
				$mod_to,
				self::DELTA_WINDOW_MIN_MINUTES
			) );

			self::distrust_event_records();
			self::update_sync_state( array_merge( self::fresh_delta_window(), array(
				'status'                  => 'complete',
				'last_completed'          => current_time( 'mysql' ),
				'last_activity'           => current_time( 'mysql' ),
				'last_successful_sync_at' => $mod_to,
			) ) );
			return;
		}

		if ( is_wp_error( $response ) ) {
			TCGiant_Sync_Logger::error( sprintf(
				'Delta events API error: %s. Keeping the sync position at %s so this window is retried — nothing changed on eBay meanwhile will be missed.',
				$response->get_error_message(),
				$mod_from
			) );

			// Deliberately does NOT advance last_successful_sync_at. It used to,
			// which meant every failed run moved the start of the next window
			// past a period that had never been read. Anything listed or changed
			// on eBay during an outage — an expired token, a relay problem — fell
			// into a gap that no later delta sync would ever look at again, and
			// only a full Fetch Inventory could recover.
			//
			// Why, for the notice, when eBay or the way to it was out of
			// action: a token that has died shows here first on a shop that
			// is up to date, hour after hour, and the notice had no reason to
			// give - nor the pointer to reconnect.
			$passing = self::is_passing_read_failure( $response );
			self::update_sync_state( array(
				'status'            => 'complete',
				'last_completed'    => current_time( 'mysql' ),
				'delta_paused_for'  => $passing ? $response->get_error_message() : '',
				'delta_paused_code' => $passing ? (string) $response->get_error_code() : '',
			) );
			return;
		}

		// A window read more than DELTA_LIGHT_MAX_LAG after its start is a
		// backlog's (3.28.6). A listing changed in it, and changed again
		// before it was read, is only in a later window - where its renewal
		// would look like nothing else had changed. So no record of a full
		// read made before now is trusted, as after a step-over. On eBay's
		// answer only, empty or not: later runs of the window, read from the
		// rows kept in brief, must not distrust the records its own full
		// reads have written since.
		if ( ! $from_cache && $read_ts > 0 && ( $read_ts - $from_ts ) > self::DELTA_LIGHT_MAX_LAG ) {
			self::distrust_event_records();
		}

		// Parse items from response.
		$items = array();
		if ( isset( $response['ItemArray']['Item'] ) ) {
			$items = $response['ItemArray']['Item'];
			if ( isset( $items['ItemID'] ) ) {
				$items = array( $items ); // Single item — normalize to array.
			}
		}

		// Only this run's slice of the items is kept below. The rest of the
		// answer used to stay held through the whole import loop, the largest
		// single thing in memory while forty products were saved.
		unset( $response );

		if ( empty( $items ) ) {
			TCGiant_Sync_Logger::log( 'Delta sync complete. No items modified since last sync.' );

			$chase = self::delta_chase_state( $state, $mod_to, $clamped, $settled );

			// fresh_delta_window() matters here: a window can come back empty
			// part way through, once everything left in it has changed again
			// and moved on to a later one, and its place must not carry over.
			self::update_sync_state( array_merge( self::fresh_delta_window(), array(
				'status'                  => 'complete',
				'last_completed'          => current_time( 'mysql' ),
				'last_successful_sync_at' => $mod_to,
				'delta_settled_end'       => $settled ? $mod_to : '',
				'delta_window_minutes'    => self::next_delta_window_minutes( $window_minutes, $mod_to, 0, $body_bytes, $ceiling ),
				'rate_limit_retries'      => 0,
			), $chase ) );

			if ( $chase ) {
				as_enqueue_async_action( 'tcgiant_sync_fetch_delta_events', array(), self::GROUP_SCAN );
			}
			return;
		}

		$total_items = count( $items );
		$first_run   = '' === $cursor && 0 === $offset;

		// eBay's answer was full, so it may not be all of it - see
		// DELTA_EBAY_MAX_ITEMS. Read the period again in shorter pieces rather
		// than mark it done. This copies the narrowing in the refusal branch
		// above but not the step-over beneath it: there, eBay sent nothing,
		// while here every one of these listings is real and in hand.
		if ( $total_items >= self::DELTA_EBAY_MAX_ITEMS ) {
			if ( $window_minutes > self::DELTA_WINDOW_MIN_MINUTES ) {
				$narrower = self::narrower_delta_window( $window_minutes, $span_minutes );

				TCGiant_Sync_Logger::log( sprintf(
					'eBay sent its maximum of %d changed listings for those %d minutes, which means some may have been left out. Asking for %d minutes instead and reading them again — the sync position is unchanged, so nothing is skipped.',
					$total_items,
					$span_minutes,
					$narrower
				), 'warning' );

				self::continue_delta( array_merge( self::fresh_delta_window(), array(
					'status'               => 'complete',
					'last_completed'       => current_time( 'mysql' ),
					'delta_window_minutes' => $narrower,
				) ) );
				return;
			}

			// Nothing shorter to ask for. Import what eBay did send and say
			// plainly that there may be more - once, not on every run through.
			if ( $first_run ) {
				self::distrust_event_records();
				TCGiant_Sync_Logger::warning( sprintf(
					'eBay sent its maximum of %d changed listings even for the %d minutes from %s, so some changes in that period may not have been sent. Importing the ones that were — run Fetch Inventory to pick up the rest.',
					$total_items,
					self::DELTA_WINDOW_MIN_MINUTES,
					$mod_from
				) );
			}
		}

		// Work through the window a slice at a time, resuming where the last run
		// finished. A single request cannot be relied on to get through hundreds
		// of items when each one may need its own eBay lookup.
		//
		// Resuming by position only works if the list is in the same order every
		// time, and eBay does not promise that — the same window queried twice may
		// come back arranged differently. Sorting by Item ID makes the order ours
		// rather than theirs.
		//
		// Sorting fixes the order but not the membership. A listing that changes
		// again while its window is being worked through - another sale, say -
		// moves on to a later window, and everything after it in this one moves
		// up a place. Counting from the top then jumped over one listing, which
		// no later window would ever include. So a run resumes after the last
		// listing it finished, by its ID, which nothing can move.
		usort( $items, function ( $a, $b ) {
			return strcmp( (string) ( $a['ItemID'] ?? '' ), (string) ( $b['ItemID'] ?? '' ) );
		} );

		if ( ! $from_cache ) {
			self::cache_delta_rows( $mod_from, $mod_to, $items );

			// How many of eBay's changed listings carry this site's push mark
			// in their ApplicationData (3.28.7), at debug level. GetSellerEvents
			// does not give it back, by eBay's call reference, so the import
			// reads it from GetItem; a count above 0 here would say otherwise.
			TCGiant_Sync_Logger::log( sprintf(
				'Delta: %1$d of %2$d changed listings read carry this site\'s push mark (ApplicationData).',
				TCGiant_Sync_API::count_push_marks( $items ),
				$total_items
			), 'debug' );
		}

		if ( '' !== $cursor ) {
			$remaining = array_values( array_filter( $items, function ( $item ) use ( $cursor ) {
				return strcmp( (string) ( $item['ItemID'] ?? '' ), $cursor ) > 0;
			} ) );
		} else {
			// A sync updated part way through a window, which kept only a count.
			if ( $offset >= $total_items ) {
				$offset = 0;
			}
			$remaining = array_slice( $items, $offset );
		}

		// Which of the rest of the window's listings to learn the categories
		// of from eBay's list of listings, a page at a time, rather than with
		// a GetItem each (3.30.1). Once a window: on its first run, or on the
		// first run of 3.30.1 part way through one.
		if ( ! isset( $progress['sweep'] ) || ! is_array( $progress['sweep'] ) ) {
			$progress['sweep'] = self::plan_category_sweep( $remaining );
		}
		// The rows the plan's pages may answer, by which what each page
		// saves is counted (fix round 2).
		$sweep_rows = self::sweep_rows( $remaining, $progress['sweep'] );

		// Up to DELTA_ROWS_PER_RUN rows, of which DELTA_ITEMS_PER_RUN may need
		// eBay: see the loop.
		$done  = $total_items - count( $remaining );
		$items = array_slice( $remaining, 0, self::DELTA_ROWS_PER_RUN );
		$more  = count( $remaining ) > count( $items );
		unset( $remaining );

		// Pinned before any listing is touched, so that a first batch which dies
		// still leaves its window behind for the next run to carry on with.
		$progress = array_merge( $progress, array(
			'from'       => $mod_from,
			'to'         => $mod_to,
			'cursor'     => $cursor,
			'done'       => $done,
			'in_flight'  => '',
			'body_bytes' => $body_bytes,
			'settled'    => $settled,
			'read_at'    => $read_ts,
			'ts'         => time(),
		) );
		self::save_delta_progress( $progress );

		// Whether this run may record an unchanged monthly renewal without a
		// full read (3.28.6): only while the window was read within
		// DELTA_LIGHT_MAX_LAG of its start, under the import settings each
		// listing's record was made with, and from a record made after the
		// last changes the delta stepped over. Photos must be downloaded,
		// unless the shop keeps eBay-hosted photos. Never while "Include
		// shipping in the price" is on: the website's price then depends on
		// the shipping cost, which eBay's list of changes leaves out.
		$light_settings = TCGiant_Sync_OAuth::instance()->get_settings();
		$light          = array(
			'on'     => $read_ts > 0 && ( $read_ts - strtotime( $mod_from ) ) <= self::DELTA_LIGHT_MAX_LAG
				&& ! ( is_array( $light_settings ) && '1' === (string) ( $light_settings['bake_shipping_into_price'] ?? '' ) ),
			'fp'     => TCGiant_Sync_Mapper::settings_fingerprint(),
			'after'  => (int) get_option( self::DELTA_LIGHT_AFTER_OPTION, 0 ),
			'photos' => ! is_array( $light_settings ) || empty( $light_settings['disable_image_localization'] ),
		);

		// Category filtering (same logic as process_page_items).
		$settings = TCGiant_Sync_OAuth::instance()->get_settings();
		$is_custom_filtering = ! empty( $settings['category_ids'] );
		$standard_cats       = ! empty( $settings['import_standard_category_ids'] ) && is_array( $settings['import_standard_category_ids'] ) ? $settings['import_standard_category_ids'] : array();
		$is_filtering        = $is_custom_filtering || ! empty( $standard_cats );
		
		$valid_custom_ids = $is_custom_filtering ? $this->get_allowed_category_ids() : array();

		$mapper = TCGiant_Sync_Mapper::instance();
		$license = TCGiant_Sync_Entitlements::instance();
		$processed = 0;
		$errors = 0;
		$skipped = 0;
		// New listings the free limit held back (3.36.0). Not in $skipped,
		// which the log calls the category filter's.
		$limit_held = 0;
		$fallback_count = 0;
		// Skipped by the category filter on what TCGiant_Sync_Category_Memory
		// remembered, with no GetItem. Not in $skipped, or among the fallbacks.
		$remembered_skips = 0;
		$other_site = 0; // Listings on other eBay sites left out - see TCGiant_Sync_Sites.
		$sites_on   = TCGiant_Sync_Sites::primary_only();
		// Unchanged monthly renewals recorded without a full read, and the
		// rows that went on to one - which may need eBay (3.28.6).
		$renewals  = 0;
		$ebay_rows = 0;

		// The whole window, not this run's slice of it: "40 found" on every run
		// of a 2,000 item window made it impossible to see how far along it was.
		//
		// Scanning, not importing. "Importing" belongs to the full sync's queue
		// of item imports, and two things finish a sync by watching that queue
		// run dry - the dashboard, whenever it is open, and the end of every
		// item import. A delta sync works through its batch itself and queues
		// none, so to both of them it looked finished the moment it started.
		// The dashboard marked it complete mid-batch, logging "Sync complete!
		// ... out of 0 total", and the next scheduled run began the window
		// again from the top; a shop with fifteen thousand products, watching
		// its dashboard, saw its sales never reached. A batch that died left
		// the same status behind, and was "completed" the same way.
		//
		// And not over an Emergency Stop pressed while eBay was being read.
		// This write is what erased it, so the run went on to queue the next
		// one as though nobody had pressed anything.
		$update = array( 'total_found' => $total_items );
		// Written either way: this request's copy of the state may still say
		// "scanning" from before Stop was pressed, and leaving the status out
		// wrote that copy's back.
		$update['status'] = self::stop_pressed() ? 'stopped' : 'scanning';
		self::update_sync_state( $update );

		TCGiant_Sync_Logger::log( sprintf(
			'Delta events: %d modified items found. Processing %d to at most %d [delta].',
			$total_items,
			$done + 1,
			$done + count( $items )
		) );

		$handled      = 0;
		$last_handled = $cursor;
		$current      = null;
		$stopped_for  = '';
		$memory_stop  = false;
		$read_stop    = null;
		// Rows settled past the memory stop (3.30.1), and whether a row
		// stopped the run to wait for the plan's pages.
		$past_guard   = 0;
		$waiting      = false;
		// What held ranges' GetItem answers said, for the tally, and whether
		// one of them was let go back to its page this run (3.30.2 fix
		// round 1).
		$held_asked   = 0;
		$held_saved   = 0;
		$unheld       = false;

		// The categories the batch's GetItem answers carry, written once, after
		// it, rather than once for each: by fetch_delta_events(), however this
		// run ends.
		TCGiant_Sync_Category_Memory::begin();

		// The categories of the window's listings that came with none and
		// are not remembered, from eBay's list of the listings ending when
		// they do, written before the first listing (3.30.1). Each one it
		// learns is then judged as remembered: skipped with no GetItem when
		// the filter does not take it, and asked for in full, as before,
		// when it does. The plan's place is saved with the window's, before
		// the first listing below.
		$swept = self::run_category_sweep( $progress, $standard_cats, $valid_custom_ids, $sweep_rows );
		unset( $sweep_rows );

		// Reading the window is not the first listing's doing.
		TCGiant_Sync_Runtime::cache_guard_take();

		foreach ( $items as $ebay_item ) {
			// The listing before this one is finished, whichever way it went:
			// every `continue` below lands here.
			if ( null !== $current ) {
				if ( '' !== $current ) {
					$last_handled = $current;
				}
				$handled++;
				self::report_cache_guard( $current );
				$current = null;
			}

			// The last listing's answers, and what the object cache kept of
			// it, are done with - before every listing, not every tenth. A run
			// that died on its first listing never got to release anything.
			unset( $full_response, $product_data, $full_for_filter );
			TCGiant_Sync_Runtime::release_memory();

			// Stop starting listings well short of whatever this host allows,
			// and hand the rest to a fresh request - rather than run on until
			// the host kills the request part way through one. Always at least
			// one listing, so every run moves the window on.
			//
			// But not for a row the category memory settles (3.30.1, the
			// owner's ruling): skipped with no call to eBay and next to no
			// memory, it goes on past the memory stop, up to
			// DELTA_PAST_GUARD_MAX a run - never past the time budget or an
			// Emergency Stop. On a host already over the line before its
			// first listing, a window of thousands took a request a row.
			if ( $handled > 0 ) {
				$stopped_for = TCGiant_Sync_Runtime::over_budget();
				if ( '' !== $stopped_for ) {
					$memory_stop = '' === TCGiant_Sync_Runtime::over_time_budget();
					if ( $memory_stop && $is_filtering && $past_guard < self::DELTA_PAST_GUARD_MAX
						&& self::memory_settles( $ebay_item, $standard_cats, $valid_custom_ids ) && ! self::stop_pressed() ) {
						$past_guard++;
						$stopped_for = '';
						$memory_stop = false;
					} else {
						break;
					}
				}
			}

			// Forty listings that may need eBay a run, as before 3.28.6: the
			// rest of the slice is the next run's.
			if ( $ebay_rows >= self::DELTA_ITEMS_PER_RUN ) {
				break;
			}

			$current = (string) ( $ebay_item['ItemID'] ?? '' );

			// Before the work, so that if this request dies on this listing the
			// next one knows which, and where to carry on from.
			self::save_delta_progress( array_merge( $progress, array(
				'cursor'    => $last_handled,
				'done'      => $done + $handled,
				'in_flight' => $current,
				'ts'        => time(),
			) ) );
			TCGiant_Sync_Runtime::context( sprintf(
				'eBay item %s (%d of %d in the changes from %s)',
				$current,
				$done + $handled + 1,
				$total_items,
				$mod_from
			) );
			self::$slice_in_flight = true;

			// Whether $ebay_item is eBay's whole answer for the listing rather
			// than the brief row from the list of changes.
			$whole_item = false;
			// Whether the row has been past the renewal check (3.28.6).
			$asks_ebay = false;

			try {
				// A listing on another eBay site, when the shop imports only its
				// own (TCGiant_Sync_Sites). First, before any GetItem - so these
				// cost nothing, which matters to a seller with seven copies of
				// every listing - and before the licence check, so a shop at the
				// free limit is not told it reached it by a listing it would never
				// have imported. One with a product already linked to it goes on
				// as before: that product keeps syncing, and an ended one is still
				// settled.
				//
				// Every product a row is linked to has its site recorded here,
				// whichever site it is on, since the category filter below may yet
				// keep it from being saved: Stock Review finds other sites'
				// products, and counts those not checked yet, by what is recorded.
				// A row without a site takes the one eBay gave before, if any.
				//
				// Recorded whatever "Import listings from" says (3.34.0): with
				// All eBay sites, a listing a push made before 3.27.5, and never
				// saved by a sync since, had no site, and Re-send to eBay leaves
				// a listing with none out. Only the leaving out turns on the
				// setting.
				$row_site    = TCGiant_Sync_Sites::site_of( $ebay_item );
				$row_product = 0;
				if ( $sites_on && '' === $row_site ) {
					$row_site = TCGiant_Sync_Sites::remembered_site( $current );
					if ( '' !== $row_site ) {
						$ebay_item['Site'] = $row_site;
					}
				}
				TCGiant_Sync_Sites::note( $row_site );
				if ( '' !== $row_site && '' !== $current ) {
					$row_product = self::find_live_product_for_item( $current );
					if ( $sites_on && ! $row_product && TCGiant_Sync_Sites::leaves_out( $row_site ) ) {
						$other_site++;
						continue;
					}
					TCGiant_Sync_Sites::record_site( $row_product, $row_site );
				}

				// License check.
				//
				// The free limit caps how many products a store may hold, not
				// whether the ones it already has stay in step with eBay. This
				// stopped the loop outright, so a store that went over stopped
				// syncing altogether — no stock, no prices, no ended listings
				// — while the seller carried on trading from figures that were
				// no longer true. Only listings that would create a new product
				// are held back now.
				//
				// Cheap lookup first, and the verdict is remembered. can_import()
				// runs an uncached COUNT over every product on the store, and it
				// used to run once per listing; asking it only about listings that
				// have no product yet, and only until it has said no once, takes
				// that from thousands of counts a sync down to at most one. Once a
				// store is over the limit it stays over, because nothing further
				// is imported. A product found above is not looked up again.
				if ( ! $row_product && ! self::product_exists_for_item( isset( $ebay_item['ItemID'] ) ? $ebay_item['ItemID'] : '' )
					&& ( self::$limit_reported || ! $license->can_import() ) ) {
					if ( ! self::$limit_reported ) {
						self::$limit_reported = true;
						// The delta's status stays "scanning" while it runs,
						// and the limit is a flag of its own, when it last
						// held one back (3.36.0). "limit_reached" stays the
						// full sync's.
						self::update_sync_state( array( 'limit_held' => time() ) );
						TCGiant_Sync_Logger::log( sprintf(
							'Import limit reached (%d/%d products). New listings will not be imported; products already imported carry on syncing normally.',
							$license->get_active_product_count(),
							$license->get_free_limit()
						), 'warning' );
					}
					// Written down, so a move to Pro imports it (3.36.0): the
					// delta's window moves on and never reads it again. Only
					// one the category filter takes (limit_hold_kept()).
					if ( self::limit_hold_kept( $ebay_item, $is_filtering, $standard_cats, $valid_custom_ids ) ) {
						TCGiant_Sync_Limit_Held::note( isset( $ebay_item['ItemID'] ) ? $ebay_item['ItemID'] : '' );
					}
					$limit_held++;
					continue;
				}

				$item_id = $ebay_item['ItemID'] ?? '';
				if ( empty( $item_id ) ) {
					continue;
				}

				// Category pre-filter.
				if ( $is_filtering ) {
					$primary_cat = $ebay_item['PrimaryCategory']['CategoryID'] ?? '';
					$store_cat1  = $ebay_item['Storefront']['StoreCategoryID'] ?? '';
					$store_cat2  = $ebay_item['Storefront']['StoreCategory2ID'] ?? '';

					// GetSellerEvents frequently returns a partial item — that is
					// the entire reason the GetItem fallback below exists. But the
					// filter ran first and judged the item on whatever happened to
					// be present, so an item that arrived without any category
					// information at all was silently discarded before the call
					// that would have identified it. Newly listed items are the
					// ones that suffer: they never reach WooCommerce, and the only
					// trace is the "skipped (category filter)" tally.
					//
					// Only pay for the lookup when there is genuinely nothing to
					// judge by; an item that did arrive with categories is filtered
					// as before, at no extra cost.
					if ( '' === (string) $primary_cat && '' === (string) $store_cat1 && '' === (string) $store_cat2 ) {
						// What the last full sync, or the last GetItem of it,
						// said its categories were (3.28.4). Learnt within
						// FRESH_SECONDS (35 days since 3.30.1) and not taken by
						// the filter, it is skipped
						// here exactly as it would be after the GetItem below,
						// which is all that call was for. Taken by the filter,
						// not remembered, or remembered too long ago: asked
						// about as before.
						$known = TCGiant_Sync_Category_Memory::recall( array( $item_id ) );
						$known = $known[ $item_id ] ?? null;
						if ( null !== $known && ! self::category_filter_takes( $known[0], $known[1], $known[2], $standard_cats, $valid_custom_ids ) ) {
							// Its change is not read, so a product linked to it
							// has no record to trust once the filter takes it
							// again (3.28.6).
							self::forget_event_record( $item_id );
							$remembered_skips++;
							continue;
						}

						// Not remembered, and the window's plan has a range
						// still to read that takes in its end: it waits for
						// the next run, which reads more of the plan first,
						// rather than pay a GetItem a page may make needless
						// (3.30.1). Only once this run has read a page, so
						// every run moves the plan on. Not a listing with a
						// product here: its change - a sale, say - is read
						// now, as before.
						if ( null === $known && ( $swept['pages'] > 0 || $unheld ) && self::sweep_covers( $progress['sweep'] ?? array(), $ebay_item )
							&& ! ( $row_product ? $row_product : self::find_live_product_for_item( $item_id ) ) ) {
							$waiting = true;
							$current = null;
							break;
						}

						// An unchanged monthly renewal of a product here: its
						// new end date is recorded before the GetItem, which
						// would only have said its category (3.28.6).
						$asks_ebay = true;
						if ( self::record_renewal( $ebay_item, $light ) ) {
							$renewals++;
							continue;
						}
						$ebay_rows++;

						// A new listing in a range held back by the tally,
						// with no product here (3.30.2 fix round 1).
						$held_at = null === $known ? self::sweep_held_at( $progress['sweep_held'] ?? array(), $ebay_item ) : -1;
						if ( $held_at >= 0 && ( $row_product ? $row_product : self::find_live_product_for_item( $item_id ) ) ) {
							$held_at = -1;
						}

						TCGiant_Sync_Runtime::stage( 'asking eBay for its category (GetItem)' );
						$full_for_filter = TCGiant_Sync_API::instance()->get_item( $item_id );
						if ( ! is_wp_error( $full_for_filter ) && isset( $full_for_filter['Item'] ) ) {
							$ebay_item   = $full_for_filter['Item'];
							$whole_item  = true;
							$fallback_count++;
							TCGiant_Sync_Category_Memory::note( $ebay_item );
							if ( $sites_on && '' === $row_site ) {
								TCGiant_Sync_Sites::remember_site( $item_id, TCGiant_Sync_Sites::site_of( $ebay_item ) );
							}
							$primary_cat = $ebay_item['PrimaryCategory']['CategoryID'] ?? '';
							$store_cat1  = $ebay_item['Storefront']['StoreCategoryID'] ?? '';
							$store_cat2  = $ebay_item['Storefront']['StoreCategory2ID'] ?? '';

							// What it says goes into the tally; and once its
							// range's answers so far show the filter leaving
							// out enough of the rest for a page to save two
							// calls, the rest wait for that page.
							if ( $held_at >= 0 ) {
								$left_out = ! self::category_filter_takes( $primary_cat, $store_cat1, $store_cat2, $standard_cats, $valid_custom_ids, $ebay_item['PrimaryCategory']['CategoryName'] ?? '' );
								$held_asked++;
								$held_saved += $left_out ? 1 : 0;
								$unheld = self::weigh_held( $progress, $held_at, $left_out ) || $unheld;
							}
						} else {
							// Could not find out. Letting it through is the safer
							// error: a product that should have been filtered is
							// visible and can be removed, one that was wrongly
							// dropped is invisible and never comes back.
							TCGiant_Sync_Logger::warning( sprintf(
								'Delta: no category data for eBay item %s and GetItem failed — importing it rather than dropping it.',
								$item_id
							) );
							$primary_cat = '';
							$store_cat1  = '';
							$store_cat2  = '';
						}
					}

					// Nothing to judge by even after asking eBay — import it.
					$match = '' === (string) $primary_cat && '' === (string) $store_cat1 && '' === (string) $store_cat2;

					if ( ! $match && ! self::category_filter_takes( $primary_cat, $store_cat1, $store_cat2, $standard_cats, $valid_custom_ids, $ebay_item['PrimaryCategory']['CategoryName'] ?? '' ) ) {
						self::forget_event_record( $item_id ); // As above (3.28.6).
						$skipped++;
						continue;
					}
				}

				// An unchanged monthly renewal: its new end date is all there
				// is to record, without a GetItem or a save (3.28.6). Checked
				// above, before the category filter's GetItem, when the filter
				// had to ask.
				if ( ! $asks_ebay ) {
					$asks_ebay = true;
					if ( self::record_renewal( $ebay_item, $light ) ) {
						$renewals++;
						continue;
					}
					$ebay_rows++;
				}

				// Don't create products for listings that have already ended.
				//
				// A sale IS a modification, so GetSellerEvents reports the item
				// on the very next delta sync — meaning the items most likely to
				// arrive here are the ones that just sold and ended. Importing
				// those created a fresh product for something no longer for sale,
				// and for a merchant who had deleted the product after the sale
				// it looked like deleted items rising from the dead.
				//
				// An existing product still gets its status updated, so ended
				// listings are still reflected; only creation is prevented.
				$listing_status = $ebay_item['SellingStatus']['ListingStatus'] ?? '';
				if ( '' !== $listing_status && 'Active' !== $listing_status ) {
					$existing_id = self::find_live_product_for_item( $item_id );
					// Whether $ebay_item is still eBay's row, not GetItem's
					// answer: the relist check below may read it (3.46.0 fix
					// round 1).
					$asked_before = $fallback_count;

					// Nothing follows it - but it may be a relist of a listing
					// something does, made and sold since the last sync. Then
					// that product moves on to it and is settled from it here,
					// rather than staying in stock for a coin eBay has sold.
					if ( ! $existing_id ) {
						$existing_id = self::adopt_unseen_relist( $ebay_item, $whole_item ? '' : $mod_from, 'Delta', $fallback_count, $read_error, $read_item );

						// eBay could not say whether it is a relist, or how the
						// old listing ended. Passed by, a relist that sold would
						// leave its coin on sale here for good - nothing reads
						// a finished window again - so pause, as for any listing
						// that could not be read.
						if ( null !== $read_error ) {
							$read_stop = self::delta_read_stop( $read_error, $item_id, $progress, $mod_from, $read_item );
							if ( null !== $read_stop ) {
								$current = null;
								break;
							}
							$errors++;
							continue;
						}

						// Nor a relist: a listing a push of one of our products made,
						// ended before any sync read it, whose push did not live to
						// save it (3.28.7) - by eBay's answer the relist check above
						// just read, at no further cost.
						if ( ! $existing_id ) {
							$existing_id = self::link_ended_push( $ebay_item );
						}

						if ( $existing_id ) {
							$listing_status = (string) ( $ebay_item['SellingStatus']['ListingStatus'] ?? $listing_status );
						}
					}

					self::$ended_read_error = null;
					if ( $existing_id && '' !== $listing_status && 'Active' !== $listing_status
						&& self::settle_ended_listing( $existing_id, $ebay_item, $listing_status, 'Delta', ! $whole_item && $asked_before === $fallback_count ) ) {
						$fallback_count++;
					}

					// Its variations could not be read: pause on it, as for any
					// listing that could not be read. The parent is settled, so
					// only they are asked for again.
					if ( null !== self::$ended_read_error ) {
						$read_stop              = self::delta_read_stop( self::$ended_read_error, $item_id, $progress, $mod_from );
						self::$ended_read_error = null;
						if ( null !== $read_stop ) {
							$current = null;
							break;
						}
						$errors++;
						continue;
					}

					$skipped++;
					continue;
				}

				// Fallback: if critical data is missing, fetch via GetItem.
				$needs_fallback = false;
				if ( ! isset( $ebay_item['Title'] ) || ! isset( $ebay_item['SellingStatus'] ) ) {
					$needs_fallback = true;
				}
				// If specs or images are missing, we need GetItem to fetch the full data.
				// Test PictureURL rather than the PictureDetails container: a summary
				// response can carry PictureDetails holding only a GalleryURL, which
				// looked complete here but yields no importable images at all.
				if ( ! isset( $ebay_item['ItemSpecifics'] ) || ! isset( $ebay_item['PictureDetails']['PictureURL'] ) ) {
					$needs_fallback = true;
				}
				// Check for variations that should exist but are missing.
				if ( isset( $ebay_item['Variations'] ) && empty( $ebay_item['Variations']['Variation'] ) ) {
					$needs_fallback = true;
				}
				// No site to judge it by, while other sites' listings are being
				// left out, and nothing on the website from it yet: GetItem always
				// says. Rows a window kept in brief before 3.27.5 carry no site, and
				// they lack a title and item specifics anyway, so this costs next to
				// nothing. What it says is remembered, so a listing is asked about
				// once, not every time it changes.
				if ( $sites_on && '' === TCGiant_Sync_Sites::site_of( $ebay_item )
					&& ! self::product_exists_for_item( $item_id ) ) {
					$needs_fallback = true;
				}

				if ( $needs_fallback ) {
					$fallback_count++;
					$api = TCGiant_Sync_API::instance();
					TCGiant_Sync_Runtime::stage( 'asking eBay for the listing (GetItem)' );
					$full_response = $api->get_item( $item_id );
					if ( ! is_wp_error( $full_response ) && isset( $full_response['Item'] ) ) {
						$ebay_item  = $full_response['Item'];
						$whole_item = true;
						TCGiant_Sync_Category_Memory::note( $ebay_item );
						if ( $sites_on && '' === $row_site ) {
							TCGiant_Sync_Sites::remember_site( $item_id, TCGiant_Sync_Sites::site_of( $ebay_item ) );
						}
						TCGiant_Sync_Logger::log( sprintf( 'Delta fallback: Used GetItem for %s (missing data in events response).', $item_id ) );
					} else {
						// eBay, or the way to it, was out of action - which says
						// nothing about this listing. Moving past it lost its
						// changes, since nothing reads a finished window again,
						// and with every call failing a whole window went that
						// way in seconds. So stop here and keep the place.
						if ( self::is_passing_read_failure( $full_response ) ) {
							$read_stop = self::delta_read_stop( $full_response, $item_id, $progress, $mod_from );
							if ( null !== $read_stop ) {
								// Not handled, so the next run starts with it.
								$current = null;
								break;
							}
							$errors++;
							continue;
						}

						$errors++;
						self::forget_event_record( $item_id );
						TCGiant_Sync_Logger::error( sprintf( 'Delta fallback failed for item %s. Skipping.', $item_id ) );
						continue;
					}

					// What eBay says now, not what the window said. A window can take
					// hours to work through, and a listing that was live when it was
					// read may have sold or ended since - on the website, say, with the
					// plugin ending the eBay listing. Saved as live, its stock would be
					// set from eBay's figures and a sold coin put back on sale.
					$now_status = (string) ( $ebay_item['SellingStatus']['ListingStatus'] ?? '' );
					if ( '' !== $now_status && 'Active' !== $now_status ) {
						$existing_id = self::find_live_product_for_item( $item_id );

						// A relist that ended since the window was read, before
						// anything followed it: as above, with eBay's answer
						// already in hand.
						if ( ! $existing_id ) {
							$existing_id = self::adopt_unseen_relist( $ebay_item, '', 'Delta', $fallback_count, $read_error, $read_item );

							if ( null !== $read_error ) {
								$read_stop = self::delta_read_stop( $read_error, $item_id, $progress, $mod_from, $read_item );
								if ( null !== $read_stop ) {
									$current = null;
									break;
								}
								$errors++;
								continue;
							}

							// Or a listing a push that did not finish made (3.28.7).
							if ( ! $existing_id ) {
								$existing_id = self::link_ended_push( $ebay_item );
							}
						}

						if ( $existing_id ) {
							self::settle_ended_listing( $existing_id, $ebay_item, $now_status, 'Delta' );
						}
						$skipped++;
						continue;
					}
				}

				// Judged again on eBay's own answer, when one was asked for above:
				// a row that arrived without a site now has one.
				if ( TCGiant_Sync_Sites::leaves_out( TCGiant_Sync_Sites::site_of( $ebay_item ) )
					&& ! $row_product && ! self::find_live_product_for_item( $item_id ) ) {
					$other_site++;
					continue;
				}

				// Map and save — same flow as process_item_import but without the GetItem call.
				$title = $ebay_item['Title'] ?? 'Unknown';
				TCGiant_Sync_Runtime::stage( 'reading eBay\'s answer into a product' );
				// GetItem's answer is a full read; the list of changes' own
				// row is not, and changes no attribute of eBay's condition
				// (3.50.0).
				$product_data = $mapper->map_ebay_to_woo( $ebay_item, $whole_item );
				TCGiant_Sync_Runtime::stage( 'saving the product' );
				$product_id = $mapper->save_as_product( $product_data );

				// A relist, whose old listing eBay could not be asked about -
				// out of calls, or no token. Saved now, it would be a product
				// of its own for good; it waits with the rest instead.
				if ( ! $product_id && TCGiant_Sync_Mapper::$last_deferred ) {
					$read_stop = self::delta_read_stop( TCGiant_Sync_Mapper::$last_deferred, $item_id, $progress, $mod_from );
					if ( null !== $read_stop ) {
						$current = null;
						break;
					}
					$errors++;
					continue;
				}

				if ( $product_id ) {
					// Append variation images to the download queue
					if ( ! empty( $product_data['variations'] ) ) {
						foreach ( $product_data['variations'] as $var ) {
							if ( ! empty( $var['image_url'] ) && ! empty( $var['variation_id'] ) ) {
								$product_data['images'][] = array( $var['image_url'], $var['variation_id'] );
							}
						}
					}

					// Set external eBay image URLs — localized in background.
					if ( ! empty( $product_data['images'] ) ) {
						TCGiant_Sync_Runtime::stage( 'setting its photos' );
						TCGiant_Sync_Image_Localizer::set_external_images( $product_id, $product_data['images'] );
					}
					TCGiant_Sync_Runtime::stage( 'after the listing' );
					$processed++;

					$price_display = ! empty( $product_data['price'] ) ? '$' . $product_data['price'] : 'No price';
					$attr_count = count( $product_data['attributes'] );
					TCGiant_Sync_Logger::log( sprintf(
						'Delta imported: "%s" → WC #%d (%s, Qty: %d, %d attrs)',
						$title, $product_id, $price_display, $product_data['stock_quantity'], $attr_count
					), 'success' );
				} elseif ( ! TCGiant_Sync_Mapper::$last_skipped ) {
					$errors++;
					self::forget_event_record( $item_id );
					TCGiant_Sync_Logger::error( sprintf( 'Delta: Failed to save product for eBay Item: %s (%s)', $item_id, $title ) );
				}

			} catch ( Exception $e ) {
				$errors++;
				self::forget_event_record( $current );
				TCGiant_Sync_Logger::error( 'Delta import exception: ' . $e->getMessage() );
			} catch ( Error $e ) {
				$errors++;
				self::forget_event_record( $current );
				TCGiant_Sync_Logger::error( 'Delta import fatal: ' . $e->getMessage() );
			}
		}

		// The last listing reached finished too, unless the budget stopped the
		// loop before it began.
		if ( null !== $current ) {
			if ( '' !== $current ) {
				$last_handled = $current;
			}
			$handled++;
			self::report_cache_guard( $current );
		}

		self::$slice_in_flight = false;
		TCGiant_Sync_Runtime::context( '' );

		// Held ranges' GetItem answers teach the tally (3.30.2 fix round 1).
		if ( $held_asked > 0 ) {
			self::note_sweep_tally( $held_asked, $held_saved );
		}

		// A failure of the list counts towards SWEEP_FAILS_MAX only when it
		// was the list's own (3.30.2, the coordinator's ruling): not when the
		// run's listings then paused the window for a passing failure of any
		// kind - a timeout, invalid XML, eBay out of reach or out of calls -
		// an outage shared by both, which 3.30.1 never counted either. eBay's
		// 10007 on the list while the run's GetItem calls answer still counts.
		$list_failed = (string) ( $swept['failed'] ?? '' );
		$run_paused  = null !== $read_stop
			&& in_array( (string) $read_stop['code'], array( 'out_of_calls', 'rate_limited', 'no_token', 'http_request_failed', 'invalid_xml' ), true );
		if ( '' !== $list_failed && ! $run_paused ) {
			$progress['sweep_fails'] = (int) ( $progress['sweep_fails'] ?? 0 ) + 1;
			if ( (int) $progress['sweep_fails'] >= self::SWEEP_FAILS_MAX ) {
				$progress['sweep'] = array();
				unset( $progress['sweep_fails'], $progress['sweep_held'] );
				TCGiant_Sync_Logger::warning( sprintf(
					'Delta: eBay\'s list of listings for their categories could not be read %d times in a row (%s), so the rest of this window\'s changed listings are asked about one at a time with GetItem, as before.',
					self::SWEEP_FAILS_MAX,
					(string) ( $swept['failed_message'] ?? '' )
				) );
			}
		}

		$more     = $more || $handled < count( $items );
		$progress = array_merge( $progress, array(
			'cursor'    => $last_handled,
			'done'      => $done + $handled,
			'in_flight' => '',
			'kills'     => 0,
			'kill_item' => '',
			'stops'     => null !== $read_stop ? $read_stop['stops'] : 0,
			'stop_item' => null !== $read_stop ? $read_stop['item'] : '',
			'ts'        => time(),
		) );

		// Log summary. "Complete" only when the window is: it was said after
		// every batch of forty, so a sync two weeks behind read as finished.
		$limit_label  = $limit_held > 0 ? sprintf( ', %d new held back by the free licence limit', $limit_held ) : '';
		$filter_label = $skipped > 0 ? sprintf( ', %d skipped (category filter)', $skipped ) : '';
		$remembered_label = $remembered_skips > 0 ? sprintf( ', %d skipped (category filter, remembered)', $remembered_skips ) : '';
		$site_label = $other_site > 0 ? sprintf( ', %d left out (on other eBay sites)', $other_site ) : '';
		$fallback_label = $fallback_count > 0 ? sprintf( ', %d GetItem fallbacks', $fallback_count ) : '';
		$renewal_label  = $renewals > 0 ? sprintf( ', %d renewals (end date moved, nothing else changed)', $renewals ) : '';
		$sweep_label    = $swept['pages'] > 0 ? sprintf( ', %d %s of eBay\'s listings read for their categories (GetSellerList; %d %s learnt)', $swept['pages'], 1 === $swept['pages'] ? 'page' : 'pages', $swept['listings'], 1 === $swept['listings'] ? 'listing' : 'listings' ) : '';
		TCGiant_Sync_Logger::log( sprintf(
			$more || null !== $read_stop
				? 'Delta batch done: %d imported, %d errors out of %d modified items%s%s%s%s%s%s%s.'
				: 'Delta sync complete! %d imported, %d errors out of %d modified items%s%s%s%s%s%s%s.',
			$processed, $errors, $handled, $renewal_label, $limit_label, $filter_label, $remembered_label, $site_label, $fallback_label, $sweep_label
		), 'success' );

		// eBay could not be read. Keep the window and the place, stay running
		// with the next run queued for later - the hourly poll leaves a sync
		// with a queued run alone - and back off: 15 minutes, doubling to two
		// hours. Not the "rate_limited" status, whose Resume button starts a
		// full sync instead.
		if ( null !== $read_stop ) {
			// Out of calls, or no token: the list did not fail alone, so its
			// count starts again (3.30.1). Not for any other pause (3.30.2):
			// a list that fails on its own, run after run, while GetItem
			// pauses now and then for reasons of its own, still drops the
			// plan after SWEEP_FAILS_MAX.
			if ( in_array( (string) $read_stop['code'], array( 'out_of_calls', 'no_token' ), true ) ) {
				unset( $progress['sweep_fails'] );
			}
			self::save_delta_progress( $progress );

			if ( self::stop_pressed() ) {
				TCGiant_Sync_Logger::log( 'Delta sync stopped as requested. It starts again at the next scheduled sync.' );
				return;
			}

			$retries = self::pauses_in_a_row( self::get_sync_state(), $read_stop['code'], $handled > 0 );
			$delay   = $this->get_rate_limit_backoff_delay( $retries );

			self::update_sync_state( array(
				'status'             => 'scanning',
				'rate_limit_retries' => $retries + 1,
				'delta_offset'       => $done + $handled,
				'delta_cursor'       => $last_handled,
				'delta_window_from'  => $mod_from,
				'delta_window_to'    => $mod_to,
				'total_found'        => $total_items,
				'total_processed'    => (int) ( $state['total_processed'] ?? 0 ) + $processed,
				'total_errors'       => (int) ( $state['total_errors'] ?? 0 ) + $errors,
				'delta_paused_for'   => $read_stop['reason'],
				'delta_paused_code'  => $read_stop['code'],
				'delta_paused_until' => time() + $delay,
			) );

			TCGiant_Sync_Logger::warning( sprintf(
				'Delta sync: paused at eBay item %s with %d of %d changed listings done, because eBay could not be read just now (%s). The place is kept and nothing is skipped; it tries again in %d minutes.',
				$read_stop['item'],
				$done + $handled,
				$total_items,
				$read_stop['reason'],
				(int) round( $delay / 60 )
			) );

			if ( ! self::delta_run_pending() ) {
				as_schedule_single_action( time() + $delay, 'tcgiant_sync_fetch_delta_events', array(), self::GROUP_SCAN );
			}

			return;
		}

		if ( $waiting ) {
			TCGiant_Sync_Logger::log( sprintf(
				'Delta sync: %d listing(s) done this run; the rest wait for eBay\'s list of listings, which the next run reads first.',
				$handled
			) );
		}

		if ( '' !== $stopped_for ) {
			TCGiant_Sync_Logger::log( sprintf(
				'Delta sync: stopped this batch after %d listing(s) to stay within this host\'s limits (%s). The rest carries on in a fresh request.',
				$handled,
				$stopped_for
			) );
		}

		// The next run is queued below. Picked up by the queue runner in this
		// same request, it would start where this one stopped: short of
		// memory. So after a stop for memory; and after a run that went on
		// past the memory stop on rows the memory settles, or that stops to
		// wait for the plan's pages over the line (fix round 2), however it
		// ended. A stop for time needs nothing: the runner's own time limit
		// has ended its batch by now.
		if ( $memory_stop || $past_guard > 0 || ( $waiting && '' !== TCGiant_Sync_Runtime::over_budget() ) ) {
			TCGiant_Sync_Runtime::end_queue_runs();
		}

		// More of this window still to go: record where we got to, keep the sync
		// marked as running, and pick up from here on the next pass. The position
		// is deliberately not advanced until the whole window is done, so an
		// interruption costs a repeat rather than a hole.
		if ( $more ) {
			self::save_delta_progress( $progress );

			TCGiant_Sync_Logger::log( sprintf(
				'Delta sync: %d of %d changed items done. Continuing with the rest.',
				$done + $handled,
				$total_items
			) );

			// The state keeps a copy of the place for a site that goes back to
			// 3.26 mid-window; the progress option is what this version reads.
			self::continue_delta( array(
				'status'             => 'scanning',
				'delta_offset'       => $done + $handled,
				'delta_cursor'       => $last_handled,
				'delta_window_from'  => $mod_from,
				'delta_window_to'    => $mod_to,
				'total_found'        => $total_items,
				'total_processed'    => (int) ( $state['total_processed'] ?? 0 ) + $processed,
				'total_errors'       => (int) ( $state['total_errors'] ?? 0 ) + $errors,
				'last_activity'      => current_time( 'mysql' ),
				'rate_limit_retries' => 0,
				'delta_paused_for'   => '',
				'delta_paused_code'  => '',
				'delta_paused_until' => 0,
			) );

			return;
		}

		// The end of the window actually queried, not the clock. When the window
		// is clamped to eBay's 48 hour maximum, "now" is beyond what was read —
		// so the backlog the clamp exists to work through incrementally was
		// skipped instead, despite the log promising the next sync would
		// continue. It also closes a small gap where anything modified between
		// the API call and this line was stepped over.
		$chase = self::delta_chase_state( $state, $mod_to, $clamped, $settled );

		self::update_sync_state( array_merge( self::fresh_delta_window(), array(
			'status'                  => 'complete',
			'delta_settled_end'       => $settled ? $mod_to : '',
			'delta_window_minutes'    => self::next_delta_window_minutes( $window_minutes, $mod_to, $total_items, $body_bytes, $ceiling ),
			'total_found'             => $total_items,
			'total_queued'            => $processed + $errors,
			'total_processed'         => (int) ( $state['total_processed'] ?? 0 ) + $processed,
			'total_errors'            => (int) ( $state['total_errors'] ?? 0 ) + $errors,
			'last_completed'          => current_time( 'mysql' ),
			'last_activity'           => current_time( 'mysql' ),
			'last_successful_sync_at' => $mod_to,
			'rate_limit_retries'      => 0,
			'delta_paused_for'        => '',
			'delta_paused_code'       => '',
			'delta_paused_until'      => 0,
		), $chase ) );

		if ( $chase ) {
			as_enqueue_async_action( 'tcgiant_sync_fetch_delta_events', array(), self::GROUP_SCAN );
		}
	}

	/**
	 * The note a delta fetch leaves while it is waiting on eBay.
	 *
	 * @param string $mod_from       Start of the window.
	 * @param int    $window_minutes Width of the window.
	 * @return string
	 */
	private static function delta_attempt_key( $mod_from, $window_minutes ) {
		return $mod_from . '|' . (int) $window_minutes;
	}

	/**
	 * The delta's place in its window, read fresh.
	 *
	 * @return array
	 */
	private static function delta_progress() {
		// Another request may have moved it on since this one first read it.
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::DELTA_PROGRESS_OPTION, 'options' );
		}

		$progress = get_option( self::DELTA_PROGRESS_OPTION, array() );

		return is_array( $progress ) ? $progress : array();
	}

	/**
	 * Write the delta's place in its window.
	 *
	 * @param array $progress Place.
	 */
	private static function save_delta_progress( array $progress ) {
		update_option( self::DELTA_PROGRESS_OPTION, $progress, false );
	}

	/**
	 * Forget the delta's place and the window it was kept for.
	 */
	private static function clear_delta_progress() {
		delete_option( self::DELTA_PROGRESS_OPTION );
		delete_option( self::DELTA_WINDOW_CACHE_OPTION );
	}

	/**
	 * A place kept by 3.26, which held it in the sync state.
	 *
	 * @param array  $state    Sync state.
	 * @param string $mod_from Start of the window being read.
	 * @return array Progress, or empty if there is none for this window.
	 */
	private static function legacy_delta_progress( array $state, $mod_from ) {
		$from   = (string) ( $state['delta_window_from'] ?? '' );
		$to     = (string) ( $state['delta_window_to'] ?? '' );
		$cursor = (string) ( $state['delta_cursor'] ?? '' );
		$done   = (int) ( $state['delta_offset'] ?? 0 );

		if ( $from !== $mod_from || '' === $to || ( '' === $cursor && $done <= 0 ) ) {
			return array();
		}

		return array(
			'from'   => $from,
			'to'     => $to,
			'cursor' => $cursor,
			'done'   => $done,
		);
	}

	/**
	 * The last run died while importing a listing: try it once more, or step
	 * over it if it has killed a run before.
	 *
	 * Stepping over is not dropping. The listing is queued for a stock check of
	 * its own - which reads eBay's figures without the import that died - and
	 * listed on Stock Review, because for a quantity-1 coin or card a sale the
	 * sync never saw is an oversell waiting to happen.
	 *
	 * @param array  $progress Place, with in_flight set.
	 * @param string $mod_from Start of the window.
	 * @return array Place, updated and saved.
	 */
	private static function after_slice_death( array $progress, $mod_from ) {
		$dead_on = (string) $progress['in_flight'];
		$kills   = (string) ( $progress['kill_item'] ?? '' ) === $dead_on
			? (int) ( $progress['kills'] ?? 0 ) + 1
			: 1;

		if ( $kills >= self::DELTA_SLICE_KILLS ) {
			TCGiant_Sync_Logger::error( sprintf(
				'The delta sync was stopped %d times in a row while importing eBay item %s (in the changes from %s). Moving past it so the rest can be read. It is queued for a stock check of its own and listed on the Stock Review page; the error line before this one says what stopped it, where PHP said.',
				$kills,
				$dead_on,
				$mod_from
			) );

			self::hold_back_listing( $dead_on, $mod_from, self::HELD_KILLED );
			self::forget_event_record( $dead_on );
			self::queue_settle( $dead_on );

			$progress['cursor']    = $dead_on;
			$progress['done']      = (int) ( $progress['done'] ?? 0 ) + 1;
			$progress['kills']     = 0;
			$progress['kill_item'] = '';
		} else {
			TCGiant_Sync_Logger::warning( sprintf(
				'The last delta run stopped while importing eBay item %s. Trying it once more before moving past it.',
				$dead_on
			) );

			$progress['kills']     = $kills;
			$progress['kill_item'] = $dead_on;
		}

		$progress['in_flight'] = '';
		self::save_delta_progress( $progress );

		return $progress;
	}

	/**
	 * What the delta does about a listing eBay could not be read for.
	 *
	 * eBay, or the way to it, was out of action - which says nothing about
	 * this listing. Moving past it lost its changes, since nothing reads a
	 * finished window again, and with every call failing a whole window went
	 * that way in seconds. So the delta stops on it and keeps its place.
	 * Only a listing that fails DELTA_READ_STOPS runs in a row, while eBay
	 * answers otherwise, is moved past - held back for the Stock Review page
	 * and queued for a stock check of its own.
	 *
	 * @param WP_Error $error     The failed call.
	 * @param string   $item_id   The listing.
	 * @param array    $progress  The delta's record of where it stopped before.
	 * @param string   $mod_from  Start of the window it is in.
	 * @param string   $read_item The listing that could not be read, when not
	 *                            $item_id itself - the one it was relisted from.
	 * @return array|null Where to stop, or null when it has been moved past.
	 */
	private static function delta_read_stop( WP_Error $error, $item_id, array $progress, $mod_from, $read_item = '' ) {
		// Never this listing's doing: out of calls, or no token to ask with -
		// decided before eBay is asked.
		$out_of_calls = self::is_out_of_calls( $error );
		$not_its_own  = $out_of_calls || 'no_token' === $error->get_error_code();
		$before       = (string) ( $progress['stop_item'] ?? '' ) === (string) $item_id ? (int) ( $progress['stops'] ?? 0 ) : 0;
		$stops        = $not_its_own ? $before : $before + 1;

		// A timeout or an eBay error page, run after run, may be eBay or the
		// way to it being down rather than this listing. Before blaming the
		// listing, see whether eBay answers anything at all.
		if ( ! $not_its_own && $stops >= self::DELTA_READ_STOPS
			&& self::is_passing_read_failure( TCGiant_Sync_API::instance()->get_official_time() ) ) {
			$stops = self::DELTA_READ_STOPS - 1;
		}

		if ( $not_its_own || $stops < self::DELTA_READ_STOPS ) {
			return array(
				'item'   => (string) $item_id,
				'stops'  => $stops,
				'reason' => $error->get_error_message(),
				'code'   => $out_of_calls ? 'out_of_calls' : (string) $error->get_error_code(),
			);
		}

		if ( '' !== (string) $read_item && (string) $read_item !== (string) $item_id ) {
			TCGiant_Sync_Logger::error( sprintf(
				'Delta: eBay item %1$s is a relist of %2$s, and %2$s could not be read %3$d runs in a row (%4$s). Moving past %1$s so the rest can be read. It is queued for a stock check of its own and listed on the Stock Review page.',
				$item_id,
				$read_item,
				$stops,
				$error->get_error_message()
			) );
		} else {
			TCGiant_Sync_Logger::error( sprintf(
				'Delta: eBay item %s could not be read %d runs in a row (%s). Moving past it so the rest can be read. It is queued for a stock check of its own and listed on the Stock Review page.',
				$item_id,
				$stops,
				$error->get_error_message()
			) );
		}
		self::hold_back_listing( $item_id, $mod_from, self::HELD_UNREAD );
		self::forget_event_record( $item_id );
		self::queue_settle( $item_id );

		return null;
	}

	/**
	 * Add a listing to the held-back list.
	 *
	 * A stock check giving up on a listing the delta has already stepped over
	 * keeps the delta's entry - its reason, its window - and adds that the
	 * check gave up too (check, check_at).
	 *
	 * @param string $item_id  eBay ItemID.
	 * @param string $mod_from Start of the window it was in, or '' for a stock check's.
	 * @param string $why      HELD_KILLED, HELD_UNREAD, HELD_SALE_CHECK or HELD_NO_CALLS.
	 * @param array  $more     More to keep: product and parent, for a relist.
	 */
	private static function hold_back_listing( $item_id, $mod_from, $why = '', array $more = array() ) {
		$held    = self::held_back_listings();
		$item_id = (string) $item_id;

		if ( self::is_check_reason( $why ) && isset( $held[ $item_id ] ) && ! self::is_check_reason( $held[ $item_id ]['why'] ?? '' ) ) {
			$held[ $item_id ]['check']    = (string) $why;
			$held[ $item_id ]['check_at'] = time();
			$held[ $item_id ]            += $more;
		} else {
			$held[ $item_id ] = array_merge( array(
				'item_id' => $item_id,
				'from'    => (string) $mod_from,
				'at'      => time(),
				'why'     => (string) $why,
			), $more );
		}

		// Each kind kept to DELTA_HELD_MAX, the newest, in the list's order.
		$checks = array_filter( $held, function ( $entry ) {
			return self::is_check_reason( $entry['why'] ?? '' );
		} );
		$keep   = array_slice( $checks, -self::DELTA_HELD_MAX, null, true )
			+ array_slice( array_diff_key( $held, $checks ), -self::DELTA_HELD_MAX, null, true );
		$held   = array_intersect_key( $held, $keep );

		update_option( self::DELTA_HELD_OPTION, $held, false );
	}

	/**
	 * Whether a held-back reason is a stock check's own.
	 *
	 * @param mixed $why An entry's why.
	 * @return bool
	 */
	public static function is_check_reason( $why ) {
		return in_array( $why, array( self::HELD_SALE_CHECK, self::HELD_NO_CALLS ), true );
	}

	/**
	 * Seconds since the delta last finished reading eBay's changes, or 0 when
	 * that is not a question worth asking - syncing switched off, or no sync yet.
	 *
	 * @return int
	 */
	public static function delta_behind_seconds() {
		$settings = get_option( 'tcgiant_sync_ebay_settings', array() );
		$interval = is_array( $settings ) && ! empty( $settings['sync_interval'] ) ? $settings['sync_interval'] : 'tcgiant_hourly';

		// Nothing to fall behind on with syncing switched off or no eBay account.
		if ( 'disabled' === $interval || ! TCGiant_Sync_OAuth::instance()->is_authenticated() ) {
			return 0;
		}

		$last = (string) ( self::get_sync_state()['last_successful_sync_at'] ?? '' );
		$ts   = '' !== $last ? strtotime( $last ) : false;

		return $ts ? max( 0, time() - (int) $ts ) : 0;
	}

	/**
	 * How far behind the delta may be before that is worth saying.
	 *
	 * Two sync intervals, and never less than a day - a shop syncing daily is
	 * a day behind as a matter of course.
	 *
	 * @return int Seconds.
	 */
	public static function delta_behind_threshold() {
		return max( DAY_IN_SECONDS, 2 * self::sync_interval_seconds() );
	}

	/**
	 * The scheduled sync's interval, in seconds, from WP-Cron's schedules:
	 * an hour when it is not one WP-Cron knows.
	 *
	 * @return int
	 */
	private static function sync_interval_seconds() {
		$settings  = get_option( 'tcgiant_sync_ebay_settings', array() );
		$interval  = is_array( $settings ) && ! empty( $settings['sync_interval'] ) ? $settings['sync_interval'] : 'tcgiant_hourly';
		$schedules = function_exists( 'wp_get_schedules' ) ? wp_get_schedules() : array();

		return isset( $schedules[ $interval ]['interval'] ) ? (int) $schedules[ $interval ]['interval'] : HOUR_IN_SECONDS;
	}

	/**
	 * Listings the delta had to step over, keyed by ItemID.
	 *
	 * @return array
	 */
	public static function held_back_listings() {
		$held = get_option( self::DELTA_HELD_OPTION, array() );

		return is_array( $held ) ? $held : array();
	}

	/**
	 * Take listings off the held-back list.
	 *
	 * @param string[] $item_ids ItemIDs, or empty for all of them.
	 */
	public static function forget_held_back( array $item_ids = array() ) {
		if ( empty( $item_ids ) ) {
			delete_option( self::DELTA_HELD_OPTION );
			return;
		}

		$held = self::held_back_listings();

		foreach ( $item_ids as $id ) {
			unset( $held[ (string) $id ] );
		}

		update_option( self::DELTA_HELD_OPTION, $held, false );
	}

	/**
	 * Keep the window's listings in brief.
	 *
	 * Only what the loop reads before it decides whether to ask eBay for the
	 * whole listing: its ID, status, type, quantities, times and categories.
	 * Nothing a GetItem would not supply again - which it does, because a
	 * brief row carries no item specifics or pictures, and in practice eBay's
	 * events answer did not either. And the renewal check's signature of the
	 * row as eBay sent it (TCGiant_Sync_Mapper::event_signature(), 3.28.6),
	 * which needs the title and price the brief row leaves out.
	 *
	 * @param string $from  Start of the window.
	 * @param string $to    End of the window.
	 * @param array  $items Listings, as eBay sent them.
	 */
	private static function cache_delta_rows( $from, $to, array $items ) {
		$rows = array();

		foreach ( $items as $item ) {
			if ( is_array( $item ) && ! empty( $item['ItemID'] ) ) {
				$rows[] = self::compact_delta_item( $item );
			}
		}

		update_option( self::DELTA_WINDOW_CACHE_OPTION, array( 'key' => $from . '|' . $to, 'rows' => $rows ), false );
	}

	/**
	 * The listings kept for this window, or null if there are none.
	 *
	 * @param string $from Start of the window.
	 * @param string $to   End of the window.
	 * @return array|null
	 */
	private static function cached_delta_rows( $from, $to ) {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::DELTA_WINDOW_CACHE_OPTION, 'options' );
		}

		$cache = get_option( self::DELTA_WINDOW_CACHE_OPTION, array() );

		if ( ! is_array( $cache ) || (string) ( $cache['key'] ?? '' ) !== $from . '|' . $to
			|| ! isset( $cache['rows'] ) || ! is_array( $cache['rows'] ) || empty( $cache['rows'] ) ) {
			return null;
		}

		return $cache['rows'];
	}

	/**
	 * One listing, reduced to what the loop reads before a GetItem.
	 *
	 * @param array $item Listing as eBay sent it.
	 * @return array
	 */
	private static function compact_delta_item( array $item ) {
		$row = array( 'ItemID' => (string) $item['ItemID'] );

		if ( isset( $item['Quantity'] ) && ! is_array( $item['Quantity'] ) ) {
			$row['Quantity'] = $item['Quantity'];
		}

		// What the renewal check reads (3.28.6): the type, and the signature
		// of the whole row, made now - the brief row has no title or price
		// to make it from later. The import settings are compared when the
		// row is, not baked in here, so a change made part way through the
		// window still counts.
		if ( isset( $item['ListingType'] ) && ! is_array( $item['ListingType'] ) ) {
			$row['ListingType'] = (string) $item['ListingType'];
		}
		$row['_sig'] = TCGiant_Sync_Mapper::event_signature( $item );

		foreach ( array( 'ListingStatus', 'QuantitySold' ) as $key ) {
			if ( isset( $item['SellingStatus'][ $key ] ) && ! is_array( $item['SellingStatus'][ $key ] ) ) {
				$row['SellingStatus'][ $key ] = $item['SellingStatus'][ $key ];
			}
		}

		// And why it ended, when the row says (3.28.5): the ended settle reads it.
		foreach ( array( 'StartTime', 'EndTime', 'EndingReason' ) as $key ) {
			if ( ! empty( $item['ListingDetails'][ $key ] ) && ! is_array( $item['ListingDetails'][ $key ] ) ) {
				$row['ListingDetails'][ $key ] = $item['ListingDetails'][ $key ];
			}
		}

		if ( isset( $item['PrimaryCategory']['CategoryID'] ) && ! is_array( $item['PrimaryCategory']['CategoryID'] ) ) {
			$row['PrimaryCategory']['CategoryID'] = $item['PrimaryCategory']['CategoryID'];
		}

		foreach ( array( 'StoreCategoryID', 'StoreCategory2ID' ) as $key ) {
			if ( isset( $item['Storefront'][ $key ] ) && ! is_array( $item['Storefront'][ $key ] ) ) {
				$row['Storefront'][ $key ] = $item['Storefront'][ $key ];
			}
		}

		// Marks it as a variation listing, which makes the loop fetch it whole.
		if ( ! empty( $item['Variations'] ) ) {
			$row['Variations'] = array( 'Variation' => array() );
		}

		// The listing this one was relisted from. eBay does not document it in
		// the list of changes, so nothing relies on it being here - but when it
		// is, a relist that started long before the window is still looked at.
		if ( ! empty( $item['RelistParentID'] ) && ! is_array( $item['RelistParentID'] ) ) {
			$row['RelistParentID'] = (string) $item['RelistParentID'];
		}

		// The listing's site, so a window carried on from here can still leave
		// out other sites' listings without asking eBay about each one.
		$site = TCGiant_Sync_Sites::site_of( $item );
		if ( '' !== $site ) {
			$row['Site'] = $site;
		}

		return $row;
	}

	/**
	 * Which of a window's listings to learn the categories of from eBay's
	 * list of listings, rather than with a GetItem each (3.30.1).
	 *
	 * eBay's list of changes sends no category, and a shop that imports only
	 * some categories had the delta ask GetItem about every changed listing
	 * the category memory did not hold, only to skip most of them. Before
	 * 3.30.1 the memory held a listing for 8 days after a full sync's page or
	 * a GetItem taught it, but a monthly renewal comes round every 30, so a
	 * renewal was skipped without a call only while the weekly full sync was
	 * on time. When it was not - and before the first one after the update
	 * - a shop's whole monthly renewal cost a GetItem a listing: on the
	 * live-test shop on 2026-11-03, 4,627 of them, for 8 imports.
	 *
	 * A renewal moves a listing's end a month on, and the list of changes
	 * says each listing's end. The listings renewed together, or listed
	 * together, end together. So the rows with no category that the memory
	 * cannot answer for are put in ranges of end times - a new range where
	 * two are more than SWEEP_GAP_SECONDS apart, or one would span more
	 * than SWEEP_SPAN_SECONDS - and each range of SWEEP_MIN_ROWS or more is
	 * read from eBay's list of listings (TCGiant_Sync_API::
	 * get_listing_categories()), 200 listings a call, by run_category_sweep().
	 * A range inside a band read lately and found too large for its rows
	 * (SWEEP_BANDS_OPTION) is left to GetItem.
	 *
	 * Rows judged before the filter never get this far, and are not counted:
	 * another site's listing the shop leaves out, and - at the free limit -
	 * a listing with nothing here, which is held back first. So at the
	 * limit nothing is planned. Nor is a listing with a product here: an
	 * imported listing is one the filter took, and its change - a sale, say
	 * - is read with its GetItem whatever a page says, so a page read for it
	 * saves nothing.
	 *
	 * @param array $rows The rows of the window still to do.
	 * @return array Ranges, the most rows first: from and to (Unix times,
	 *               a minute either side of the rows' own), rows, and the
	 *               page to read next. Empty for none.
	 */
	private static function plan_category_sweep( array $rows ) {
		if ( ! TCGiant_Sync_Category_Memory::in_use() ) {
			return array();
		}

		// eBay refused a page of the list lately: GetItem, as before.
		$refused = (int) get_option( self::SWEEP_REFUSED_OPTION, 0 );
		if ( $refused > 0 && $refused <= time() && time() - $refused < self::SWEEP_RETRY_SECONDS ) {
			return array();
		}

		if ( self::$limit_reported || ! TCGiant_Sync_Entitlements::instance()->can_import() ) {
			return array();
		}

		$sites_on = TCGiant_Sync_Sites::primary_only();
		$ends     = array();
		// The rows that are new listings (SWEEP_NEW_SECONDS, 3.30.2).
		$new      = array();
		$listed   = time() - self::SWEEP_NEW_SECONDS;

		foreach ( $rows as $row ) {
			$end = is_array( $row ) ? self::sweep_row_end( $row, $sites_on ) : 0;
			if ( $end > 0 ) {
				$item_id          = TCGiant_Sync_API::scalar_value( $row['ItemID'] ?? '' );
				$ends[ $item_id ] = $end;
				$start            = strtotime( TCGiant_Sync_API::scalar_value( $row['ListingDetails']['StartTime'] ?? '' ) );
				if ( false !== $start && $start >= $listed ) {
					$new[ $item_id ] = true;
				}
			}
		}

		if ( count( $ends ) < self::SWEEP_MIN_ROWS ) {
			return array();
		}

		// The ones the memory answers for are judged by it, as before.
		foreach ( array_keys( TCGiant_Sync_Category_Memory::recall( array_map( 'strval', array_keys( $ends ) ) ) ) as $item_id ) {
			unset( $ends[ $item_id ] );
		}

		// A listing with a product here gets its GetItem, as before,
		// whatever a page says (fix round 2).
		foreach ( array_keys( $ends ) as $item_id ) {
			if ( self::find_live_product_for_item( (string) $item_id ) ) {
				unset( $ends[ $item_id ] );
			}
		}

		asort( $ends, SORT_NUMERIC );

		$ranges = array();
		$range  = null;

		foreach ( $ends as $item_id => $end ) {
			if ( null === $range || $end - $range['to'] > self::SWEEP_GAP_SECONDS || $end - $range['from'] > self::SWEEP_SPAN_SECONDS ) {
				if ( null !== $range ) {
					$ranges[] = $range;
				}
				$range = array( 'from' => $end, 'to' => $end, 'rows' => 0, 'new' => true );
			}
			$range['to'] = $end;
			$range['rows']++;
			$range['new'] = $range['new'] && isset( $new[ $item_id ] );
		}
		if ( null !== $range ) {
			$ranges[] = $range;
		}

		$bands = self::sweep_bands();
		$plan  = array();
		foreach ( $ranges as $range ) {
			if ( $range['rows'] < self::SWEEP_MIN_ROWS ) {
				continue;
			}

			// eBay's end times are to the second: a minute either side.
			$from = $range['from'] - 60;
			$to   = $range['to'] + 60;

			// Within an hour of a band read lately that held too many
			// listings for its rows: its first page again would only cost
			// a call for rows like these.
			foreach ( $bands as $band ) {
				if ( $band[0] - self::SWEEP_GAP_SECONDS <= $to && $from <= $band[1] + self::SWEEP_GAP_SECONDS
					&& $band[2] * self::SWEEP_ROWS_PER_PAGE > $range['rows'] ) {
					continue 2;
				}
			}

			$entry = array(
				'from' => $from,
				'to'   => $to,
				'rows' => $range['rows'],
				'page' => 1,
			);
			if ( $range['new'] ) {
				$entry['new'] = 1;
			}
			$plan[] = $entry;
		}

		// The most rows first; the earliest first among equals.
		usort( $plan, function ( $a, $b ) {
			return $b['rows'] !== $a['rows'] ? $b['rows'] - $a['rows'] : $a['from'] - $b['from'];
		} );
		$plan = array_slice( $plan, 0, self::SWEEP_RANGES_MAX );

		if ( $plan ) {
			TCGiant_Sync_Logger::log( sprintf(
				'Delta: %1$d of the changed listings still to do came with no category, are not remembered and have no product here; %2$d of them end close enough together to read eBay\'s list of the listings that end when they do (%3$d %4$s of end times, up to 200 listings a call) for their categories, rather than asking GetItem about each.',
				count( $ends ),
				array_sum( array_column( $plan, 'rows' ) ),
				count( $plan ),
				1 === count( $plan ) ? 'range' : 'ranges'
			) );
		}

		return $plan;
	}

	/**
	 * A row's end, when plan_category_sweep() may plan for it (3.30.1): it
	 * came with no category, is not another site's listing the shop leaves
	 * out, and eBay gave its end. 0 otherwise.
	 *
	 * @param array $row      A row of the window.
	 * @param bool  $sites_on TCGiant_Sync_Sites::primary_only().
	 * @return int Unix time, or 0.
	 */
	private static function sweep_row_end( array $row, $sites_on ) {
		if ( '' === TCGiant_Sync_API::scalar_value( $row['ItemID'] ?? '' ) ) {
			return 0;
		}

		// A row that came with a category is judged by it, as before.
		if ( '' !== TCGiant_Sync_API::scalar_value( $row['PrimaryCategory']['CategoryID'] ?? '' )
			|| '' !== TCGiant_Sync_API::scalar_value( $row['Storefront']['StoreCategoryID'] ?? '' )
			|| '' !== TCGiant_Sync_API::scalar_value( $row['Storefront']['StoreCategory2ID'] ?? '' ) ) {
			return 0;
		}

		if ( $sites_on && TCGiant_Sync_Sites::leaves_out( TCGiant_Sync_Sites::site_of( $row ) ) ) {
			return 0;
		}

		$end = strtotime( TCGiant_Sync_API::scalar_value( $row['ListingDetails']['EndTime'] ?? '' ) );

		return false === $end || $end <= 0 ? 0 : (int) $end;
	}

	/**
	 * The window's rows the plan's pages may answer, by ItemID (fix round
	 * 2): still to do, ones plan_category_sweep() plans for, ending in a
	 * range of the plan, and not remembered. run_category_sweep() counts by
	 * them what each page saves; a row with a product here, which the plan
	 * leaves out, is passed over there.
	 *
	 * @param array $rows The rows of the window still to do.
	 * @param mixed $plan The plan (DELTA_PROGRESS_OPTION['sweep']).
	 * @return array ItemID => true.
	 */
	private static function sweep_rows( array $rows, $plan ) {
		if ( empty( $plan ) || ! is_array( $plan ) ) {
			return array();
		}

		$sites_on = TCGiant_Sync_Sites::primary_only();
		$ids      = array();

		foreach ( $rows as $row ) {
			if ( is_array( $row ) && self::sweep_row_end( $row, $sites_on ) > 0 && self::sweep_covers( $plan, $row ) ) {
				$ids[ TCGiant_Sync_API::scalar_value( $row['ItemID'] ?? '' ) ] = true;
			}
		}

		if ( $ids ) {
			foreach ( array_keys( TCGiant_Sync_Category_Memory::recall( array_map( 'strval', array_keys( $ids ) ) ) ) as $item_id ) {
				unset( $ids[ $item_id ] );
			}
		}

		return $ids;
	}

	/**
	 * The bands of end times read lately and left after their first page
	 * (SWEEP_BANDS_OPTION), still within SWEEP_BAND_SECONDS: from, to, pages.
	 *
	 * @return array
	 */
	private static function sweep_bands() {
		$raw   = get_option( self::SWEEP_BANDS_OPTION, array() );
		$bands = array();

		foreach ( is_array( $raw ) ? $raw : array() as $band ) {
			if ( is_array( $band ) && 4 === count( $band ) && (int) $band[3] <= time() && time() - (int) $band[3] < self::SWEEP_BAND_SECONDS ) {
				$bands[] = array( (int) $band[0], (int) $band[1], (int) $band[2], (int) $band[3] );
			}
		}

		return $bands;
	}

	/**
	 * Note a band read and left after its first page (SWEEP_BANDS_OPTION).
	 *
	 * @param int $from  Unix time.
	 * @param int $to    Unix time.
	 * @param int $pages eBay's TotalNumberOfPages for it.
	 * @return void
	 */
	private static function note_sweep_band( $from, $to, $pages ) {
		$bands   = self::sweep_bands();
		$bands[] = array( (int) $from, (int) $to, (int) $pages, time() );

		update_option( self::SWEEP_BANDS_OPTION, array_slice( $bands, -self::SWEEP_BANDS_MAX ), false );
	}

	/**
	 * What the last day's ranges of new listings answered (SWEEP_TALLY_OPTION),
	 * as the window rule counts it: answered rows and how many the filter left
	 * out, at most SWEEP_TALLY_ROWS of them, the share kept (3.30.2). None when
	 * the tally is older than SWEEP_TALLY_SECONDS, dated ahead, or not one.
	 *
	 * @return array asked, saved.
	 */
	private static function sweep_tally() {
		$raw = get_option( self::SWEEP_TALLY_OPTION, array() );
		if ( ! is_array( $raw ) || 3 !== count( $raw ) ) {
			return array( 0, 0 );
		}

		list( $asked, $saved, $since ) = array_map( 'intval', array_values( $raw ) );
		if ( $asked <= 0 || $since <= 0 || $since > time() || time() - $since >= self::SWEEP_TALLY_SECONDS ) {
			return array( 0, 0 );
		}

		$saved = max( 0, min( $saved, $asked ) );
		if ( $asked > self::SWEEP_TALLY_ROWS ) {
			$saved = (int) round( $saved * self::SWEEP_TALLY_ROWS / $asked );
			$asked = self::SWEEP_TALLY_ROWS;
		}

		return array( $asked, $saved );
	}

	/**
	 * Add a run's answers from ranges of new listings to the tally
	 * (SWEEP_TALLY_OPTION, 3.30.2), begun afresh once it is a day old.
	 *
	 * @param int $asked The window's rows the pages answered.
	 * @param int $saved Of those, how many the filter left out.
	 * @return void
	 */
	private static function note_sweep_tally( $asked, $saved ) {
		$raw   = get_option( self::SWEEP_TALLY_OPTION, array() );
		$tally = is_array( $raw ) && 3 === count( $raw ) ? array_map( 'intval', array_values( $raw ) ) : array();
		if ( ! $tally || $tally[2] <= 0 || $tally[2] > time() || time() - $tally[2] >= self::SWEEP_TALLY_SECONDS ) {
			$tally = array( 0, 0, time() );
		}

		update_option( self::SWEEP_TALLY_OPTION, array( $tally[0] + (int) $asked, $tally[1] + (int) $saved, $tally[2] ), false );
	}

	/**
	 * Whether a row's end falls in a range of the window's plan still to be
	 * read (3.30.1).
	 *
	 * @param mixed $plan The plan (DELTA_PROGRESS_OPTION['sweep']).
	 * @param array $row  The row.
	 * @return bool
	 */
	private static function sweep_covers( $plan, array $row ) {
		$end = strtotime( TCGiant_Sync_API::scalar_value( $row['ListingDetails']['EndTime'] ?? '' ) );
		if ( false === $end || ! is_array( $plan ) ) {
			return false;
		}

		foreach ( $plan as $range ) {
			if ( is_array( $range ) && $end >= (int) ( $range['from'] ?? 0 ) && $end <= (int) ( $range['to'] ?? 0 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Which held range of new listings (3.30.2 fix round 1) a row's end
	 * falls in: its index in DELTA_PROGRESS_OPTION['sweep_held'], or -1.
	 *
	 * @param mixed $held The held ranges.
	 * @param array $row  The row.
	 * @return int
	 */
	private static function sweep_held_at( $held, array $row ) {
		if ( ! is_array( $held ) || ! $held ) {
			return -1;
		}

		$end = strtotime( TCGiant_Sync_API::scalar_value( $row['ListingDetails']['EndTime'] ?? '' ) );
		if ( false === $end ) {
			return -1;
		}

		foreach ( $held as $at => $range ) {
			if ( is_array( $range ) && $end >= (int) ( $range['from'] ?? 0 ) && $end <= (int) ( $range['to'] ?? 0 ) ) {
				return (int) $at;
			}
		}

		return -1;
	}

	/**
	 * Count a held range's row as asked about with GetItem, and left out by
	 * the filter or not (3.30.2 fix round 1). Once its rows answered so far
	 * show it leaving out enough of the rest for a page to save
	 * SWEEP_ROWS_PER_PAGE calls - rows still to come x left out >= 2 x
	 * answered - the range goes back on the plan, first, for its rest:
	 * read next run whatever the tally says.
	 *
	 * @param array $progress The delta's place.
	 * @param int   $at       The range's index in 'sweep_held'.
	 * @param bool  $left_out Whether the filter leaves the row out.
	 * @return bool Whether the range went back on the plan.
	 */
	private static function weigh_held( array &$progress, $at, $left_out ) {
		$range = $progress['sweep_held'][ $at ] ?? null;
		if ( ! is_array( $range ) ) {
			return false;
		}

		$range['asked'] = (int) ( $range['asked'] ?? 0 ) + 1;
		$range['saved'] = (int) ( $range['saved'] ?? 0 ) + ( $left_out ? 1 : 0 );
		$rest           = max( 0, (int) ( $range['rows'] ?? 0 ) - $range['asked'] );

		if ( $range['saved'] < 1 || $rest * $range['saved'] < self::SWEEP_ROWS_PER_PAGE * $range['asked'] ) {
			$progress['sweep_held'][ $at ] = $range;
			return false;
		}

		array_splice( $progress['sweep_held'], $at, 1 );
		$plan = isset( $progress['sweep'] ) && is_array( $progress['sweep'] ) ? array_values( $progress['sweep'] ) : array();
		array_unshift( $plan, array(
			'from'  => (int) $range['from'],
			'to'    => (int) $range['to'],
			'rows'  => $rest,
			'page'  => 1,
			'new'   => 1,
			'tried' => 1,
		) );
		$progress['sweep'] = $plan;

		TCGiant_Sync_Logger::log( sprintf(
			'Delta: of %1$d new listings asked about with GetItem, the filter left out %2$d, so the other %3$d that end with them wait for eBay\'s list of listings, read next.',
			$range['asked'],
			$range['saved'],
			$rest
		) );

		return true;
	}

	/**
	 * Whether the category memory settles a row with no call to eBay: it came
	 * with no category, the memory holds it fresh, and the filter does not
	 * take what it holds - skipped as remembered (3.30.1). Every other way
	 * such a row can go before that, another site's listing left out or a
	 * new listing held back by the free limit, needs no call either.
	 *
	 * @param array $row              The row.
	 * @param array $standard_cats    The filter's eBay categories.
	 * @param array $valid_custom_ids The filter's store categories.
	 * @return bool
	 */
	private static function memory_settles( array $row, array $standard_cats, array $valid_custom_ids ) {
		$item_id = TCGiant_Sync_API::scalar_value( $row['ItemID'] ?? '' );
		if ( '' === $item_id
			|| '' !== (string) ( $row['PrimaryCategory']['CategoryID'] ?? '' )
			|| '' !== (string) ( $row['Storefront']['StoreCategoryID'] ?? '' )
			|| '' !== (string) ( $row['Storefront']['StoreCategory2ID'] ?? '' ) ) {
			return false;
		}

		$known = TCGiant_Sync_Category_Memory::recall( array( $item_id ) );
		$known = $known[ $item_id ] ?? null;

		return null !== $known && ! self::category_filter_takes( $known[0], $known[1], $known[2], $standard_cats, $valid_custom_ids );
	}

	/**
	 * Read the pages plan_category_sweep() planned, into the category
	 * memory, before the run's first listing (3.30.1).
	 *
	 * At least one page a run, as a run does at least one listing; then
	 * while the run has time and memory left, up to SWEEP_PAGES_PER_RUN.
	 *
	 * What a page saves is counted by the window's rows it carries ($rows,
	 * fix round 2): each one the filter leaves out is a GetItem saved, and
	 * each one it takes still costs its GetItem. A range is read past a
	 * page only while
	 * - its pages so far have saved at least a GetItem each - so a range
	 *   never costs more than one page over the GetItem calls it stands in
	 *   for, but where the free limit is reached after its pages were read
	 *   (its rows with nothing here are then held back with no call), or
	 *   PHP kills the run before its pages are written - and
	 * - its rows not yet answered, at the share of its answered rows the
	 *   filter left out, come to SWEEP_ROWS_PER_PAGE for each page still to
	 *   read.
	 * Otherwise it is left, and what its pages did not teach is asked about
	 * with GetItem, as before; left after its first page, its band is noted
	 * (SWEEP_BANDS_OPTION). A range not yet begun is left to GetItem when
	 * its rows, at the share of the window's answered rows the filter left
	 * out - counted with one more left out and one more taken, so that a
	 * share of none still lets a range of many rows try a page - would not
	 * save SWEEP_ROWS_PER_PAGE GetItem calls even in one page. For a range
	 * of new listings, the last day's ranges of new listings count too
	 * (SWEEP_TALLY_OPTION, 3.30.2). A row whose end is in a range still to
	 * be read waits for it (the loop's sweep_covers()).
	 *
	 * eBay out of reach (is_passing_read_failure()): the page is read again
	 * next run, and SWEEP_FAILS_MAX such failures in a row of the list's
	 * own drop the plan: counted by run_delta_events() once the run's
	 * listings are done, and not when they paused the window for a passing
	 * failure of any kind (3.30.2). Out of calls (is_out_of_calls()), or no
	 * token, is not counted: the run's listings meet the same and pause the
	 * window, as before, and that pause starts the count again. A range of
	 * new listings the window rule skips is held (DELTA_PROGRESS_OPTION
	 * 'sweep_held'): its rows' GetItem answers teach the tally, and bring it
	 * back for its page once they show enough left out (weigh_held()). Its
	 * cost over a page read at once is the GetItem calls before that: one,
	 * for a range the filter leaves out whole. Anything else is eBay
	 * refusing the question itself: the plan goes, and no window plans one
	 * for SWEEP_RETRY_SECONDS. A run PHP kills while it reads a page hands
	 * on at once, as one killed on a listing does, and the next run drops
	 * the window's plan rather than be killed by the same page again. The
	 * free limit reached since the plan was made drops it too: every row
	 * with nothing here is now held back before its category is asked.
	 *
	 * A listing on a page is kept only when the answer says all the filter
	 * may judge it by (keeps_listing()), and written to the memory learnt
	 * now, as a full sync's page is, before the first listing, so the run's
	 * own rows find what it taught. A page with listings and none such
	 * says the answer leaves out what the filter needs: the plan goes, noted
	 * as a refusal for SWEEP_RETRY_SECONDS. An empty page ends its range.
	 *
	 * @param array $progress         The delta's place: its plan ('sweep')
	 *                                is moved on here.
	 * @param array $standard_cats    The filter's eBay categories.
	 * @param array $valid_custom_ids The filter's store categories.
	 * @param array $rows             The window's rows the pages may answer
	 *                                (sweep_rows()): ItemID => true.
	 * @return array pages (read this run) and listings (kept from them).
	 */
	private static function run_category_sweep( array &$progress, array $standard_cats = array(), array $valid_custom_ids = array(), array $rows = array() ) {
		$plan     = isset( $progress['sweep'] ) && is_array( $progress['sweep'] ) ? array_values( $progress['sweep'] ) : array();
		$pages    = 0;
		$listings = 0;

		// The last run was stopped dead while it read a page - out of
		// memory or time. Read again, the page could stop every run the
		// same way, so this window asks GetItem, as before.
		if ( ! empty( $progress['sweep_reading'] ) ) {
			unset( $progress['sweep_reading'], $progress['sweep_held'] );
			if ( $plan ) {
				$plan = array();
				TCGiant_Sync_Logger::warning( 'Delta: the last run was stopped while it read eBay\'s list of listings for their categories, so the rest of this window\'s changed listings are asked about one at a time with GetItem, as before.' );
			}
		}

		// The free limit reached since the window was planned.
		if ( $plan && ( self::$limit_reported || ! TCGiant_Sync_Entitlements::instance()->can_import() ) ) {
			$plan = array();
			unset( $progress['sweep_held'] );
		}

		// What the filter may judge a listing by: see keeps_listing().
		$settings = $plan ? TCGiant_Sync_OAuth::instance()->get_settings() : array();
		$needs    = array(
			'store' => is_array( $settings ) && ! empty( $settings['category_ids'] ),
			'coin'  => (bool) array_intersect( array_map( 'strval', $standard_cats ), array_map( 'strval', array_keys( TCGiant_Sync_Catalog::COIN_PARENT_CATEGORIES ) ) ),
		);
		// Whether the seller may have an eBay store, by what the memory
		// holds: looked at once, and only for a page that does not say.
		$has_store = null;

		// A failure of the list this run that may count (3.30.2 fix round 1).
		$failed         = '';
		$failed_message = '';

		// The window's rows its pages have answered, and how many of those
		// the filter leaves out: what a range not yet begun is judged by.
		$asked_all = (int) ( $progress['sweep_asked'] ?? 0 );
		$saved_all = (int) ( $progress['sweep_saved'] ?? 0 );

		// And, for a range of new listings, what the last day's ranges of
		// new listings answered (SWEEP_TALLY_OPTION, 3.30.2): taken once a
		// window, so the window's own answers are not counted twice.
		if ( $plan && ! isset( $progress['sweep_seed'] ) ) {
			$progress['sweep_seed'] = self::sweep_tally();
		}
		$seed      = isset( $progress['sweep_seed'] ) && is_array( $progress['sweep_seed'] ) ? array_values( $progress['sweep_seed'] ) : array( 0, 0 );
		$new_asked = 0;
		$new_saved = 0;

		while ( ! empty( $plan ) ) {
			if ( $pages > 0 && ( $pages >= self::SWEEP_PAGES_PER_RUN || '' !== TCGiant_Sync_Runtime::over_budget() ) ) {
				break;
			}

			if ( self::stop_pressed() ) {
				break;
			}

			$range = $plan[0];

			// A range not yet begun whose rows, at the share of the window's
			// answered rows the filter left out (one more each way), would not
			// save SWEEP_ROWS_PER_PAGE GetItem calls even in one page: left
			// to GetItem.
			$asked_by = $asked_all;
			$saved_by = $saved_all;
			if ( ! empty( $range['new'] ) ) {
				$asked_by += (int) ( $seed[0] ?? 0 );
				$saved_by += (int) ( $seed[1] ?? 0 );
			}
			if ( 1 === max( 1, (int) ( $range['page'] ?? 1 ) ) && $asked_by > 0 && empty( $range['tried'] )
				&& (int) ( $range['rows'] ?? 0 ) * ( $saved_by + 1 ) < self::SWEEP_ROWS_PER_PAGE * ( $asked_by + 2 ) ) {
				// A range of new listings is held, not dropped (3.30.2 fix
				// round 1): its rows' GetItem answers are weighed as they
				// come, and once they show the filter leaving enough of them
				// out, the rest wait for its page after all (the loop).
				if ( ! empty( $range['new'] ) ) {
					$progress['sweep_held']   = isset( $progress['sweep_held'] ) && is_array( $progress['sweep_held'] ) ? $progress['sweep_held'] : array();
					$progress['sweep_held'][] = array(
						'from' => (int) ( $range['from'] ?? 0 ),
						'to'   => (int) ( $range['to'] ?? 0 ),
						'rows' => (int) ( $range['rows'] ?? 0 ),
					);
				}
				array_shift( $plan );
				continue;
			}

			$page  = max( 1, (int) ( $range['page'] ?? 1 ) );

			// Noted before the page is asked for, and cleared once what it
			// carried is held: a run PHP kills in between hands on at once
			// (on_delta_death()), and the next drops the plan, above.
			$progress['sweep_reading'] = 1;
			self::save_delta_progress( $progress );
			self::$slice_in_flight = true;

			TCGiant_Sync_Runtime::stage( 'reading eBay\'s list of listings for their categories (GetSellerList)' );
			$answer = TCGiant_Sync_API::instance()->get_listing_categories( (int) ( $range['from'] ?? 0 ), (int) ( $range['to'] ?? 0 ), $page );

			if ( is_wp_error( $answer ) || ! is_array( $answer ) ) {
				unset( $progress['sweep_reading'] );
				self::$slice_in_flight = false;
				if ( self::is_passing_read_failure( $answer ) ) {
					// Out of calls, or no token: GetItem meets the same, and
					// the window waits for it. The list has not failed alone.
					// Anything else is counted once the run's listings are
					// done (3.30.2 fix round 1): not when they met the same
					// failure (run_delta_events()).
					if ( ! self::is_out_of_calls( $answer ) && 'no_token' !== $answer->get_error_code() ) {
						$failed         = (string) $answer->get_error_code();
						$failed_message = $answer->get_error_message();
					}
				} else {
					$plan = array();
					unset( $progress['sweep_held'] );
					update_option( self::SWEEP_REFUSED_OPTION, time(), false );
					TCGiant_Sync_Logger::warning( sprintf(
						'Delta: eBay would not send its list of listings for their categories (%s), so the changed listings are asked about one at a time with GetItem, as before. It is not asked again for %d hours.',
						is_wp_error( $answer ) ? $answer->get_error_message() : 'no answer',
						(int) round( self::SWEEP_RETRY_SECONDS / 3600 )
					) );
				}
				break;
			}

			unset( $progress['sweep_fails'] );
			$pages++;

			$items = $answer['ItemArray']['Item'] ?? array();
			if ( is_array( $items ) && isset( $items['ItemID'] ) ) {
				$items = array( $items );
			}
			$items = is_array( $items ) ? array_values( array_filter( $items, 'is_array' ) ) : array();

			// A store category on any listing of the page says the seller has
			// an eBay store. Failing that, a listing with none is kept only
			// when what is remembered shows the seller has no store: listings
			// remembered, and not one with a store category. Kept otherwise,
			// it would read as in no store category to a store filter set
			// within FRESH_SECONDS.
			$page_store = false;
			foreach ( $items as $item ) {
				if ( ! in_array( TCGiant_Sync_API::scalar_value( $item['Storefront']['StoreCategoryID'] ?? '' ), array( '', '0' ), true ) ) {
					$page_store = true;
					break;
				}
			}
			if ( ! $needs['store'] && ! $page_store && $items && null === $has_store ) {
				$has_store = 'none' !== TCGiant_Sync_Category_Memory::store_evidence();
			}
			$store = $needs['store'] || $page_store || true === $has_store;

			// Kept; and the window's rows among them, and how many of those
			// the filter leaves out: the GetItem calls the page saves.
			$kept  = array();
			$asked = 0;
			$saves = 0;
			foreach ( $items as $item ) {
				if ( ! self::keeps_listing( $item, $store, $needs['coin'] ) ) {
					continue;
				}
				$kept[] = $item;

				$item_id = TCGiant_Sync_API::scalar_value( $item['ItemID'] ?? '' );
				if ( ! isset( $rows[ $item_id ] ) ) {
					continue;
				}
				unset( $rows[ $item_id ] );

				// Its GetItem is paid whatever the page says: not planned.
				if ( self::find_live_product_for_item( $item_id ) ) {
					continue;
				}

				$asked++;
				if ( ! self::category_filter_takes(
					$item['PrimaryCategory']['CategoryID'] ?? '',
					$item['Storefront']['StoreCategoryID'] ?? '',
					$item['Storefront']['StoreCategory2ID'] ?? '',
					$standard_cats,
					$valid_custom_ids,
					$item['PrimaryCategory']['CategoryName'] ?? ''
				) ) {
					$saves++;
				}
			}
			$asked_all  += $asked;
			$saved_all  += $saves;
			if ( ! empty( $range['new'] ) ) {
				$new_asked += $asked;
				$new_saved += $saves;
			}
			$range_asked = (int) ( $range['asked'] ?? 0 ) + $asked;
			$range_saved = (int) ( $range['saved'] ?? 0 ) + $saves;

			TCGiant_Sync_Category_Memory::note_page( $kept );
			$listings += count( $kept );

			unset( $progress['sweep_reading'] );
			self::$slice_in_flight = false;

			$total = max( 1, (int) ( $answer['PaginationResult']['TotalNumberOfPages'] ?? 1 ) );

			if ( empty( $kept ) && $items ) {
				// Listings, and not one it could keep: the answer leaves out
				// what this shop's filter judges by, and every page of every
				// range would. The plan goes, and no window reads the list for
				// SWEEP_RETRY_SECONDS, as when eBay refuses it.
				$plan = array();
				unset( $progress['sweep_held'] );
				update_option( self::SWEEP_REFUSED_OPTION, time(), false );
				TCGiant_Sync_Logger::warning( sprintf(
					'Delta: eBay\'s list of listings did not say everything your import settings judge a listing by (%d listings on the page, none kept), so the changed listings are asked about one at a time with GetItem, as before. It is not asked again for %d hours.',
					count( $items ),
					(int) round( self::SWEEP_RETRY_SECONDS / 3600 )
				) );
			} elseif ( empty( $kept ) ) {
				// An empty page: the range ends there.
				array_shift( $plan );
			} elseif ( $page >= $total ) {
				array_shift( $plan );
			} elseif ( $range_saved < $page
				|| max( 0, (int) ( $range['rows'] ?? 0 ) - $range_asked ) * $range_saved < self::SWEEP_ROWS_PER_PAGE * ( $total - $page ) * $range_asked ) {
				// Its pages so far have not saved a GetItem each, or its rows
				// still to come would not save two for each page left: read
				// on, it would cost more than their GetItem calls.
				array_shift( $plan );
				if ( 1 === $page ) {
					self::note_sweep_band( (int) ( $range['from'] ?? 0 ), (int) ( $range['to'] ?? 0 ), $total );
				}
			} else {
				$plan[0]['page']  = $page + 1;
				$plan[0]['asked'] = $range_asked;
				$plan[0]['saved'] = $range_saved;
			}

			unset( $answer, $items, $kept );
		}

		// Written now, not with the batch's end: the run's listings look
		// them up.
		TCGiant_Sync_Category_Memory::flush();

		$progress['sweep']       = $plan;
		$progress['sweep_asked'] = $asked_all;
		$progress['sweep_saved'] = $saved_all;
		if ( $new_asked > 0 ) {
			self::note_sweep_tally( $new_asked, $new_saved );
		}
		if ( ! $plan ) {
			unset( $progress['sweep_fails'] );
		}

		return array(
			'pages'          => $pages,
			'listings'       => $listings,
			'failed'         => $failed,
			'failed_message' => $failed_message,
		);
	}

	/**
	 * Whether a listing from a page of eBay's list says all the filter may
	 * judge it by (3.30.1). Anything less and it is not kept: its row gets
	 * its GetItem, as before, rather than be skipped on what the answer left
	 * out.
	 *
	 * - Its eBay category, always.
	 * - Its store category, when the filter names store categories or the
	 *   seller has an eBay store ($store): the memory outlives a change of
	 *   filter, and a store seller's listing without one would read as in
	 *   no store category to a store filter set later.
	 * - When a ticked coin parent decides (3.28.5, $coin): eBay's full path
	 *   for its category, which names the parent - or says it is under none
	 *   - whether or not a parent was learnt for that category before (fix
	 *   round 2): a sweep's answer is trusted on what it says itself.
	 *
	 * eBay's call reference gives PrimaryCategory and Storefront at Coarse;
	 * the path's place there is not spelled out. Without it, a shop with a
	 * coin parent ticked keeps nothing from the list, and pays GetItem as
	 * before. A shop that ticks one later relies on it too: a listing kept
	 * without its path, under another filter, has no parent learnt, and is
	 * judged by the memory as under none until a GetItem or the weekly full
	 * sync reads its path.
	 *
	 * @param array $item  A listing as the page carries it.
	 * @param bool  $store Whether its store category is needed.
	 * @param bool  $coin  Whether a coin parent is ticked.
	 * @return bool
	 */
	private static function keeps_listing( array $item, $store, $coin ) {
		$category = TCGiant_Sync_API::scalar_value( $item['PrimaryCategory']['CategoryID'] ?? '' );
		if ( '' === $category ) {
			return false;
		}

		if ( $store && '' === TCGiant_Sync_API::scalar_value( $item['Storefront']['StoreCategoryID'] ?? '' ) ) {
			return false;
		}

		if ( $coin && false === strpos( TCGiant_Sync_API::scalar_value( $item['PrimaryCategory']['CategoryName'] ?? '' ), ':' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * The weekly full sync was turned away (3.30.1, the owner's ruling): try
	 * again in an hour, and hourly after, for at most WEEKLY_RETRY_FOR from
	 * the first refusal. One retry waits at most. A delta part way through a
	 * window turned it away until the next week: the category memory, the
	 * full sync's clean-up and its imports all waited with it.
	 *
	 * The weekly event's refusal is always a first one: only a retry carries
	 * on from the first refusal noted, so a note left behind - its retry
	 * cleared by a cron clean-up, say - never makes a later week's refusal
	 * give up at once. Turned away by a full sync already at work, nothing
	 * is tried again: that one is the week's full sync. Not by one that has
	 * died (full_sync_has_died(), 3.30.2): it is tried again as before -
	 * unless nothing can carry the dead one on (no delta position yet), or
	 * the scheduled sync has had a sync interval and an hour to take it over
	 * and has not - and a full sync that completes ends the retries too
	 * (complete_sync(), weekly_full_done()).
	 *
	 * @param mixed $refusal start_full_sync()'s WP_Error.
	 * @param bool  $retry   Whether a retry was turned away, not the weekly event.
	 * @return void
	 */
	public static function weekly_full_refused( $refusal = null, $retry = false ) {
		$state = self::get_sync_state();
		if ( is_wp_error( $refusal ) && 'already_running' === $refusal->get_error_code()
			&& 'full' === (string) ( $state['sync_mode'] ?? 'full' ) ) {
			if ( ! self::full_sync_has_died( $state ) ) {
				self::end_weekly_retries();
				TCGiant_Sync_Logger::log( 'Weekly full sync: a full sync is already at work, and stands for this week\'s; it is not tried again.' );
				return;
			}

			// Dead: the scheduled sync takes it over as a delta, and a
			// retry then starts the week's full sync. Not on a shop with no
			// delta position yet: the scheduled sync starts a full sync
			// there, which this one turns away (3.30.2).
			if ( '' === (string) ( $state['last_successful_sync_at'] ?? '' ) ) {
				self::end_weekly_retries();
				TCGiant_Sync_Logger::warning( 'Weekly full sync: the full sync before it stopped part way, and on a shop with no sync completed yet nothing can carry it on, so it is not tried again. Fetch Inventory starts a new one.' );
				return;
			}

			// Nor once the scheduled sync has had a run of its own to take
			// it over - a sync interval, at least an hour, after it was
			// judged dead, and an hour more - and it is still dead:
			// something keeps the scheduled sync from it, and trying again
			// would find the same (3.30.2). On a "Twice Daily" or "Daily"
			// shop the retries first wait for that run.
			$idle = self::sync_idle_seconds( $state );
			$wait = self::SYNC_STALL_MINUTES * MINUTE_IN_SECONDS + max( HOUR_IN_SECONDS, self::sync_interval_seconds() ) + HOUR_IN_SECONDS;
			if ( $retry && null !== $idle && $idle >= $wait ) {
				self::end_weekly_retries();
				TCGiant_Sync_Logger::warning( sprintf(
					'Weekly full sync: the full sync before it stopped part way, and the scheduled sync has not taken it over in %d hours, so it is not tried again. Fetch Inventory starts a new one.',
					(int) floor( $idle / HOUR_IN_SECONDS )
				) );
				return;
			}
		}

		$since = $retry ? (int) get_option( self::WEEKLY_RETRY_OPTION, 0 ) : 0;
		if ( $since <= 0 || $since > time() ) {
			$since = time();
			update_option( self::WEEKLY_RETRY_OPTION, $since, false );
		}

		if ( time() - $since >= self::WEEKLY_RETRY_FOR ) {
			self::end_weekly_retries();
			TCGiant_Sync_Logger::warning( 'Weekly full sync: tried hourly for a day and never started, so it waits for next week. Fetch Inventory runs one now.' );
			return;
		}

		if ( ! wp_next_scheduled( self::WEEKLY_RETRY_HOOK ) ) {
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::WEEKLY_RETRY_HOOK );
		}

		TCGiant_Sync_Logger::log( 'Weekly full sync: tries again in an hour.' );
	}

	/**
	 * For the weekly full sync's retry (3.30.2): whether a full sync has
	 * completed since the weekly one was first turned away - the one that
	 * seemed dead, or the one the retry itself just completed. If so, that
	 * was the week's full sync: the retries end, and the retry starts no
	 * other. One completed before the refusal is not counted.
	 *
	 * @param int $since The first refusal (WEEKLY_RETRY_OPTION), read before
	 *                   the retry's own completion, which deletes it.
	 * @return bool
	 */
	public static function weekly_full_done( $since ) {
		$since = (int) $since;
		$at    = (int) ( self::get_sync_state()['last_completed_ts'] ?? 0 );
		if ( $since <= 0 || $at < $since || $at > time() ) {
			return false;
		}

		self::end_weekly_retries();
		TCGiant_Sync_Logger::log( 'Weekly full sync: a full sync has completed since it was turned away, and stands for this week\'s; it is not tried again.' );

		return true;
	}

	/**
	 * End the weekly full sync's retries: a full sync has started (3.30.1),
	 * or completed (3.30.2 fix round 1).
	 *
	 * @return void
	 */
	public static function end_weekly_retries() {
		wp_clear_scheduled_hook( self::WEEKLY_RETRY_HOOK );
		delete_option( self::WEEKLY_RETRY_OPTION );
	}

	/**
	 * A monthly Good 'Til Cancelled renewal of a listing on which nothing else
	 * eBay's list of changes shows has changed since its last full read: its
	 * new end date is recorded, and nothing else - no GetItem, no product
	 * save (3.28.6).
	 *
	 * eBay counts each renewal as a change to the listing, so a shop with
	 * 15,000 fixed-price listings had about 450 a day, each read in full and
	 * saved again for nothing; one window held 1,795. The row is compared
	 * with what eBay showed at the product's last full read
	 * (TCGiant_Sync_Mapper::EVENT_RECORD_META) - eBay's own figures, not the
	 * product's, which settings and the shop's own edits make different.
	 *
	 * Never while "Include shipping in the price" is on, whose price eBay's
	 * list of changes cannot show, nor for a window read more than
	 * DELTA_LIGHT_MAX_LAG after its start, after which no record from
	 * before it is trusted.
	 *
	 * Everything else takes the full path, as before: a row with any of its
	 * fields changed, or whose end has not moved on DELTA_RENEWAL_MIN_ADVANCE
	 * (a revision); an auction, a variation listing, one ended or settled, one
	 * with nothing left to sell; a product whose stock is not eBay's figure,
	 * with a stock change on its way to eBay, whose record of eBay's sales
	 * (3.28.0) is not eBay's figure, whose photos are not downloaded (unless
	 * the shop keeps eBay-hosted photos), or whose Listings row is not Active;
	 * a record made under other import settings, before the last changes the
	 * delta stepped over, or longer ago than DELTA_LIGHT_MAX_AGE; a row with
	 * no Quantity unless eBay said in the last day that Out-of-Stock control
	 * is off (out_of_stock_control_off()); and every row of a window read
	 * more than DELTA_LIGHT_MAX_LAG after its start.
	 *
	 * Never written here: stock, status, price, title, photos, the record of
	 * eBay's sales, the stock push's marks, the settle marks, the product's
	 * sync log or the category memory. The row can be hours old; what eBay
	 * says now about stock and status comes from the sale check and the
	 * listing's next change, as for any row.
	 *
	 * @param array $row   The listing as the window holds it.
	 * @param array $light This run's: on, fp (the import settings) and after.
	 * @return int The product whose end date was recorded, or 0 to read the
	 *             listing in full.
	 */
	private static function record_renewal( array $row, array $light ) {
		if ( empty( $light['on'] ) ) {
			return 0;
		}

		$item_id = TCGiant_Sync_API::scalar_value( $row['ItemID'] ?? '' );
		$status  = TCGiant_Sync_API::scalar_value( $row['SellingStatus']['ListingStatus'] ?? '' );
		$type    = TCGiant_Sync_API::scalar_value( $row['ListingType'] ?? '' );
		$end     = TCGiant_Sync_API::scalar_value( $row['ListingDetails']['EndTime'] ?? '' );
		$sold    = TCGiant_Sync_API::scalar_value( $row['SellingStatus']['QuantitySold'] ?? '' );
		// eBay leaves Quantity out of this answer for a listing of one.
		$listed  = isset( $row['Quantity'] ) ? TCGiant_Sync_API::scalar_value( $row['Quantity'] ) : '1';

		if ( '' === $item_id || 'Active' !== $status
			|| ! in_array( $type, array( 'FixedPriceItem', 'StoresFixedPrice' ), true )
			|| ! empty( $row['Variations'] ) || '' === $end
			|| ! is_numeric( $sold ) || ! is_numeric( $listed ) ) {
			return 0;
		}

		$available = (int) $listed - (int) $sold;
		if ( $available <= 0 ) {
			return 0;
		}

		$sig = isset( $row['_sig'] ) && is_string( $row['_sig'] ) ? $row['_sig'] : TCGiant_Sync_Mapper::event_signature( $row );
		if ( '' === $sig ) {
			return 0;
		}

		$pid = self::find_live_product_for_item( $item_id );
		if ( ! $pid ) {
			return 0;
		}

		// eBay's fields as the last full read saw them, under the same import
		// settings, since the last gap, and not too long ago.
		$record = get_post_meta( $pid, TCGiant_Sync_Mapper::EVENT_RECORD_META, true );
		if ( ! is_array( $record )
			|| TCGiant_Sync_Mapper::EVENT_RECORD_SCHEMA !== (int) ( $record['v'] ?? 0 )
			|| $item_id !== (string) ( $record['item'] ?? '' )
			|| $sig !== (string) ( $record['sig'] ?? '' )
			|| (string) $light['fp'] !== (string) ( $record['fp'] ?? '' ) ) {
			return 0;
		}

		// A read time in the future - a server clock since put back - says
		// nothing about how old the record is.
		$read = (int) ( $record['read'] ?? 0 );
		if ( $read <= 0 || $read > time() || $read < (int) $light['after'] || time() - $read > self::DELTA_LIGHT_MAX_AGE ) {
			return 0;
		}

		// A month on: a renewal. From the record's end, not the product's,
		// which the hourly ended-listing check moves on by itself.
		$was = strtotime( (string) ( $record['end'] ?? '' ) );
		$now = strtotime( $end );
		if ( false === $was || false === $now || $now - $was < self::DELTA_RENEWAL_MIN_ADVANCE ) {
			return 0;
		}

		// Live and not settled here, with no stock change on its way to eBay.
		if ( 'Active' !== (string) get_post_meta( $pid, '_ebay_listing_status', true )
			|| TCGiant_Sync_Inventory::listing_already_settled( $pid, $item_id )
			|| TCGiant_Sync_Mapper::push_pending( $pid ) ) {
			return 0;
		}

		// Holding eBay's figure, with eBay's sales so far recorded as taken
		// off it: a full read would write the same.
		// eBay sent less than the stock (3.45.0 fix round 1, review 1's M6):
		// eBay's figure is what the buffer leaves of the stock.
		$product = wc_get_product( $pid );
		if ( ! $product || ! $product->is_type( 'simple' ) || ! $product->managing_stock()
			|| null === $product->get_stock_quantity() || self::stock_as_sent( $product, $item_id ) !== $available
			|| TCGiant_Sync_Inventory::sold_seen( $pid, $item_id ) !== (int) $sold ) {
			return 0;
		}

		// Its photos downloaded: the full path is where a product without
		// them heals. Not asked of a shop that keeps eBay-hosted photos,
		// whose products never have downloaded ones.
		if ( ! empty( $light['photos'] )
			&& ( 1 !== (int) get_post_meta( $pid, '_tcgiant_images_localized', true )
				|| ! TCGiant_Sync_Image_Localizer::has_local_thumbnail( $pid ) ) ) {
			return 0;
		}

		// Active on the Listings screen too, for this listing - a product in
		// its Sold or Ended view is never touched - with a row to mark rather
		// than one to make.
		$has_table = TCGiant_Sync_DB::table_exists();
		$listing   = $has_table ? TCGiant_Sync_DB::get_by_product( $pid ) : null;
		if ( $has_table && ( ! is_array( $listing )
			|| 'Active' !== (string) ( $listing['listing_status'] ?? '' )
			|| $item_id !== (string) ( $listing['ebay_item_id'] ?? '' ) ) ) {
			return 0;
		}

		// No Quantity: eBay's 0 or 1. Taken for 1 only while eBay says the
		// seller's Out-of-Stock control is off - asked last, so that a delta
		// with no renewal to record asks nothing.
		if ( ! isset( $row['Quantity'] ) && ! self::out_of_stock_control_off() ) {
			return 0;
		}

		// The end date, which the Listings row follows, and the record's.
		update_post_meta( $pid, '_ebay_end_time', $end );

		$record['end']   = $end;
		$record['light'] = (int) ( $record['light'] ?? 0 ) + 1;
		update_post_meta( $pid, TCGiant_Sync_Mapper::EVENT_RECORD_META, $record );

		if ( $has_table ) {
			TCGiant_Sync_DB::upsert( array(
				'product_id'  => $pid,
				'last_synced' => current_time( 'mysql' ),
			) );
		}

		TCGiant_Sync_Logger::log( sprintf(
			'Delta: eBay item %1$s renewed to %2$s with nothing else changed - WC #%3$d\'s end date moved, without a GetItem.',
			$item_id,
			$end,
			$pid
		), 'debug' );

		return $pid;
	}

	/**
	 * A listing whose full read failed, or was stepped over: its next change
	 * takes the full path, renewal or not (3.28.6). Its record would otherwise
	 * still match, and a change the failed read was for be passed by again.
	 *
	 * @param string $item_id eBay ItemID.
	 * @return void
	 */
	private static function forget_event_record( $item_id ) {
		if ( '' === (string) $item_id ) {
			return;
		}

		$pid = self::find_live_product_for_item( (string) $item_id );
		if ( $pid ) {
			delete_post_meta( $pid, TCGiant_Sync_Mapper::EVENT_RECORD_META );
		}
	}

	/**
	 * The delta stepped over changes it could not read: no record of a full
	 * read made before now is trusted at a renewal (3.28.6). Every product
	 * takes the full path once more, at its next change.
	 *
	 * @return void
	 */
	private static function distrust_event_records() {
		update_option( self::DELTA_LIGHT_AFTER_OPTION, time(), false );
	}

	/**
	 * Whether eBay said, within OOS_PREF_SECONDS, that the seller's
	 * Out-of-Stock control is off (3.28.6). See OOS_PREF_OPTION.
	 *
	 * Asked with one getOptedInPrograms, eBay's Account API (3.51.0; until
	 * then the Trading call GetUserPreferences, which it falls back to when
	 * eBay refuses the token's scope - TCGiant_Sync_API::
	 * get_out_of_stock_preference()), when what eBay last said is older than
	 * that, dated in the future, or was never asked - at most once in
	 * OOS_PREF_SECONDS (a request killed during the call asks again),
	 * whatever the answer, a failure included. Not asked with no eBay
	 * connection: then, as with the control on, an answer that did not say,
	 * a failure or an answer gone stale, the answer is no.
	 *
	 * Asked at the day's call ceiling too, since 3.51.0: getOptedInPrograms
	 * is not a Trading call, and is not counted against the day's calls, and
	 * an answer of off saves the GetItem of every renewal it lets take the
	 * light path - most worth having when the day's calls are short. The
	 * fallback, a Trading call, is still held there by trading_api_request()
	 * itself, and its refusal is then the failure kept for the day.
	 *
	 * On to off is confirmed (3.51.0): when what eBay last said - however
	 * long ago - is on, an off from getOptedInPrograms is asked again of
	 * GetUserPreferences, the Trading call it replaces, before anything is
	 * kept, and what that says is kept: on, off, did not say, or its
	 * failure - at the ceiling too - never off. One counted call, only when
	 * an answer would turn a shop from on to off: a day at a time, while the
	 * two disagree. An ask that fails after an on - getOptedInPrograms, the
	 * confirmation, or its refusal at the ceiling - keeps that on in its
	 * failure (ok false, pref "true"), so the next day's off is confirmed
	 * too, rather than taken because the day between failed; an answer
	 * after an on that is neither on nor off - did not say, or a
	 * confirmation that left it out - keeps it too, in its own key, on,
	 * which only this guard reads (OOS_PREF_OPTION).
	 *
	 * @return bool
	 */
	private static function out_of_stock_control_off() {
		$known = get_option( self::OOS_PREF_OPTION, array() );
		// Asked in the future - a server clock since put back - is stale.
		$age = is_array( $known ) && isset( $known['at'] ) ? time() - (int) $known['at'] : -1;

		if ( $age >= 0 && $age < self::OOS_PREF_SECONDS ) {
			return ! empty( $known['ok'] ) && 'false' === (string) ( $known['pref'] ?? '' );
		}

		if ( ! TCGiant_Sync_OAuth::instance()->is_authenticated() ) {
			return false;
		}

		// On when eBay was last asked, or before the asks since that failed
		// (their failures keep it, ok false) or were neither on nor off (they
		// keep it as 'on'): an off now is confirmed first.
		$was_on = is_array( $known ) && ( 'true' === (string) ( $known['pref'] ?? '' ) || ! empty( $known['on'] ) );

		TCGiant_Sync_Runtime::stage( 'asking eBay whether Out-of-Stock control is on (getOptedInPrograms)' );
		$answer = TCGiant_Sync_API::instance()->get_out_of_stock_preference( $was_on );
		$ok     = ! is_wp_error( $answer ) && is_string( $answer );
		// A failure keeps an on it could not confirm away; ok false, so no
		// reader takes it for on.
		$pref = $ok ? $answer : ( $was_on ? 'true' : '' );

		$kept = array(
			'pref' => $pref,
			'ok'   => $ok,
			'at'   => time(),
		);
		// An answer after an on that is neither on nor off - eBay did not
		// say, or the confirmation left it out - keeps the on, as 'on', for
		// $was_on above alone: no reader reads it. A fresh on (in pref) or a
		// confirmed off drops it.
		if ( $was_on && 'true' !== $pref && 'false' !== $pref ) {
			$kept['on'] = true;
		}
		update_option( self::OOS_PREF_OPTION, $kept, false );

		if ( ! $ok ) {
			TCGiant_Sync_Logger::log( sprintf(
				'eBay could not say whether your Out-of-Stock control is on (%s), so renewals of listings of one are read in full until it is asked again, tomorrow.',
				is_wp_error( $answer ) ? $answer->get_error_message() : 'no answer'
			), 'warning' );
		} elseif ( 'false' !== $pref ) {
			TCGiant_Sync_Logger::log( 'true' === $pref
				? 'eBay says your Out-of-Stock control is on, so renewals of listings of one are read in full: eBay\'s list of changes shows 0 and 1 alike.'
				: 'eBay did not say whether your Out-of-Stock control is on, so renewals of listings of one are read in full.' );
		} else {
			// Said too since 3.51.0, so every answer can be read in the log.
			TCGiant_Sync_Logger::log( 'eBay says your Out-of-Stock control is off, so renewals of listings of one with nothing else changed move their end date without a GetItem.' );
		}

		return $ok && 'false' === $pref;
	}

	/**
	 * State that forgets where the sync was inside a window.
	 *
	 * Every path that finishes a window or changes its width writes this, so
	 * a place in one window can never be carried into another.
	 *
	 * @return array
	 */
	private static function fresh_delta_window() {
		self::clear_delta_progress();

		return array(
			'delta_offset'       => 0,
			'delta_cursor'       => '',
			'delta_window_from'  => '',
			'delta_window_to'    => '',
			'delta_paused_for'   => '',
			'delta_paused_code'  => '',
			'delta_paused_until' => 0,
		);
	}

	/**
	 * How many pauses in a row came before this one, for the back-off and for
	 * the notice: only pauses of the same kind, with nothing read between.
	 *
	 * Running out of calls is one kind, everything else - a timeout, a token,
	 * eBay down - the other, so a long wait for the day's calls never makes a
	 * single timeout afterwards look like an outage. A run that got through
	 * listings before it paused starts the count again.
	 *
	 * @param array  $state    Sync state.
	 * @param string $code     The kind of pause about to be recorded.
	 * @param bool   $read_any Whether this run read any listings first.
	 * @return int
	 */
	private static function pauses_in_a_row( array $state, $code, $read_any ) {
		$before = (string) ( $state['delta_paused_code'] ?? '' );

		if ( $read_any || '' === $before || ( 'out_of_calls' === $before ) !== ( 'out_of_calls' === (string) $code ) ) {
			return 0;
		}

		return (int) ( $state['rate_limit_retries'] ?? 0 );
	}

	/**
	 * Half the time actually asked for, or the shortest window allowed.
	 *
	 * @param int $window_minutes Width of the window.
	 * @param int $span_minutes   How much of it the request covered.
	 * @return int
	 */
	private static function narrower_delta_window( $window_minutes, $span_minutes ) {
		return max( self::DELTA_WINDOW_MIN_MINUTES, (int) floor( min( $window_minutes, max( 1, $span_minutes ) ) / 2 ) );
	}

	/**
	 * Largest eBay answer this site should read just now, in bytes.
	 *
	 * The memory limit decides it, unless a request has recently been stopped
	 * while reading, in which case the lower figure learned from that holds
	 * for a while - see run_delta_events().
	 *
	 * @param array $state Sync state.
	 * @return int
	 */
	private static function delta_byte_ceiling( $state ) {
		$ceiling = TCGiant_Sync_API::get_events_byte_limit();
		$learned = (int) ( $state['delta_byte_ceiling'] ?? 0 );

		if ( $learned > 0 && time() < (int) ( $state['delta_byte_ceiling_until'] ?? 0 ) ) {
			$ceiling = min( $ceiling, $learned );
		}

		return $ceiling;
	}

	/**
	 * Say so when the cache guard had to empty the object cache part way
	 * through a listing: the memory went into something reading posts by the
	 * thousand while the product was saved, which the shop can look for.
	 *
	 * @param string $item_id The listing just finished.
	 */
	private static function report_cache_guard( $item_id, $source = 'Delta' ) {
		$seen = TCGiant_Sync_Runtime::cache_guard_take();
		if ( '' === (string) $item_id || $seen['freed'] <= 0 ) {
			return;
		}

		TCGiant_Sync_Logger::warning( sprintf(
			'%s: eBay item %s - memory ran short while this listing was saved, and emptying the object cache\'s copies part way through gave back %d MB (%d cache reads; one listing on its own makes a few hundred). Something on this site reads posts by the thousand when a product is saved - another plugin, usually.',
			$source,
			$item_id,
			(int) round( $seen['freed'] / 1048576 ),
			$seen['reads']
		) );
	}

	/**
	 * Record where the delta sync has got to and queue its next run - unless
	 * it has been stopped in the meantime.
	 *
	 * Emergency Stop clears the queue and marks the sync stopped, but a run
	 * already under way when it was pressed went on to queue the next one, and
	 * the sync carried on regardless.
	 *
	 * @param array $updates State to write.
	 */
	private static function continue_delta( array $updates ) {
		if ( self::stop_pressed() ) {
			// Said outright: this request's copy of the state may predate the
			// Stop, and merging into it wrote "scanning" back over it.
			$updates['status'] = 'stopped';
			self::update_sync_state( $updates );
			TCGiant_Sync_Logger::log( 'Delta sync stopped as requested. It starts again at the next scheduled sync.' );
			return;
		}

		self::update_sync_state( $updates );
		as_enqueue_async_action( 'tcgiant_sync_fetch_delta_events', array(), self::GROUP_SCAN );
	}

	/**
	 * Whether the delta sync's next run is waiting in the queue, or running.
	 *
	 * @return bool
	 */
	private static function delta_run_queued() {
		return function_exists( 'as_next_scheduled_action' )
			&& false !== as_next_scheduled_action( 'tcgiant_sync_fetch_delta_events', null, self::GROUP_SCAN );
	}

	/**
	 * Whether a delta run is waiting in the queue, not counting one running.
	 *
	 * @return bool
	 */
	private static function delta_run_pending( $since = null ) {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return self::delta_run_queued();
		}

		$query = array(
			'hook'     => 'tcgiant_sync_fetch_delta_events',
			'group'    => self::GROUP_SCAN,
			'status'   => 'pending',
			'per_page' => 1,
		);

		// Only one due since then, or due later: a run queued long ago that
		// the queue never got round to is not a sync that is moving.
		if ( null !== $since ) {
			$query['date']         = (int) $since;
			$query['date_compare'] = '>=';
		}

		return ! empty( as_get_scheduled_actions( $query, 'ids' ) );
	}

	/**
	 * Whether Emergency Stop has been pressed, read from the table.
	 *
	 * A run's own copy of the state is the one from when it read it, and a
	 * Stop pressed since is not in it. Reloading every autoloaded option to
	 * refresh it is too much to ask - of a request that has run out of memory
	 * above all - so the one row is read directly.
	 *
	 * @return bool
	 */
	private static function stop_pressed() {
		$state = self::state_from_table();

		return 'stopped' === ( $state['status'] ?? '' );
	}

	/**
	 * Whether a failed eBay read says nothing about the listing asked for:
	 * out of calls, timed out, no token, the relay or eBay down. Trying again
	 * later should work.
	 *
	 * An error from eBay about the listing itself - ended long ago, not this
	 * seller's - is not one of these. Waiting would not change it.
	 *
	 * @param mixed $error What the call returned.
	 * @return bool
	 */
	private static function is_passing_read_failure( $error ) {
		return is_wp_error( $error )
			&& in_array( $error->get_error_code(), array( 'rate_limited', 'no_token', 'http_request_failed', 'invalid_xml' ), true );
	}

	/**
	 * Whether a failed call ran into a call allowance - this shop's, every
	 * shop's together, or eBay's own - rather than anything about the
	 * listing. eBay's 10007 is reported as a rate limit too, but it is an
	 * error inside eBay that one listing can keep hitting, so it is not this.
	 *
	 * @param mixed $error What the call returned.
	 * @return bool
	 */
	public static function is_out_of_calls( $error ) {
		if ( ! is_wp_error( $error ) || 'rate_limited' !== $error->get_error_code() ) {
			return false;
		}

		$data = $error->get_error_data();
		if ( ! is_array( $data ) ) {
			return false;
		}

		// The plugin's own budget, and eBay's HTTP 429.
		if ( ! empty( $data['daily_budget'] ) || array_key_exists( 'retry_after', $data ) ) {
			return true;
		}

		// eBay's 518, "exceeded the call limit".
		$errors = $data['Errors'] ?? array();
		if ( is_array( $errors ) && isset( $errors['ErrorCode'] ) ) {
			$errors = array( $errors );
		}
		foreach ( (array) $errors as $one ) {
			if ( is_array( $one ) && '518' === (string) ( $one['ErrorCode'] ?? '' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The shop has just connected to eBay again.
	 *
	 * A delta paused because eBay would not take the old token is told so,
	 * and its next run - which may be two hours off - is brought forward.
	 * Until then the notice went on saying to reconnect, as though doing it
	 * had not worked.
	 */
	public static function after_reconnect() {
		$state = self::get_sync_state();

		if ( 'delta' !== ( $state['sync_mode'] ?? '' ) || 'no_token' !== ( $state['delta_paused_code'] ?? '' ) ) {
			return;
		}

		self::update_sync_state( array(
			'rate_limit_retries' => 0,
			'delta_paused_for'   => '',
			'delta_paused_code'  => '',
			'delta_paused_until' => 0,
		) );

		// Only a run waiting for later; one running now uses the new token
		// on its next call.
		if ( 'scanning' === ( $state['status'] ?? '' ) && self::delta_run_pending()
			&& function_exists( 'as_unschedule_all_actions' ) && function_exists( 'as_enqueue_async_action' ) ) {
			as_unschedule_all_actions( 'tcgiant_sync_fetch_delta_events', null, self::GROUP_SCAN );
			as_enqueue_async_action( 'tcgiant_sync_fetch_delta_events', array(), self::GROUP_SCAN );
		}
	}

	/**
	 * Where the delta has got to while it works through a backlog, or null
	 * when it is not moving.
	 *
	 * Moving means a run is waiting in the queue, or the sync did some work
	 * recently: started a listing, or finished a window. Recently is two sync
	 * intervals, and never less than an hour, because a sync working through
	 * a long backlog rests between scheduled syncs once it has read a batch
	 * of windows.
	 *
	 * @return array|null done, total, from (the window being worked through,
	 *                    or empty between windows), paused_for and
	 *                    paused_until (a pause because eBay could not be read).
	 */
	public static function delta_catch_up() {
		$state = self::get_sync_state();

		// A Fetch Inventory that is moving brings eBay's listings in too, and
		// the delta waits for it.
		if ( 'full' === ( $state['sync_mode'] ?? '' ) ) {
			$idle   = self::sync_idle_seconds( $state );
			$moving = in_array( $state['status'] ?? '', array( 'scanning', 'importing' ), true )
				&& null !== $idle && $idle <= self::SYNC_STALL_MINUTES * MINUTE_IN_SECONDS;

			return $moving ? array( 'done' => 0, 'total' => 0, 'from' => '', 'paused_for' => '', 'paused_until' => 0, 'paused_code' => '' ) : null;
		}

		if ( 'stopped' === ( $state['status'] ?? '' ) || 'delta' !== ( $state['sync_mode'] ?? '' ) ) {
			return null;
		}

		$settings  = get_option( 'tcgiant_sync_ebay_settings', array() );
		$interval  = is_array( $settings ) && ! empty( $settings['sync_interval'] ) ? $settings['sync_interval'] : 'tcgiant_hourly';
		$schedules = function_exists( 'wp_get_schedules' ) ? wp_get_schedules() : array();
		$seconds   = isset( $schedules[ $interval ]['interval'] ) ? (int) $schedules[ $interval ]['interval'] : HOUR_IN_SECONDS;
		$recent    = max( HOUR_IN_SECONDS, 2 * $seconds );

		$progress  = self::delta_progress();
		$worked_at = max( (int) ( $progress['ts'] ?? 0 ), (int) ( $state['delta_moved_at'] ?? 0 ) );

		if ( ( time() - $worked_at ) > $recent && ! self::delta_run_pending( time() - $recent ) ) {
			return null;
		}

		// Paused three runs in a row - an hour and three quarters - for
		// anything but the day's calls running out is not a passing outage,
		// whatever the queue says: a token that will not refresh, say.
		$paused_code = (string) ( $state['delta_paused_code'] ?? '' );
		if ( '' !== (string) ( $state['delta_paused_for'] ?? '' ) && 'out_of_calls' !== $paused_code
			&& (int) ( $state['rate_limit_retries'] ?? 0 ) >= self::DELTA_READ_STOPS ) {
			return null;
		}

		$in_window = ! empty( $progress ) && (string) ( $progress['from'] ?? '' ) === (string) ( $state['delta_mod_from'] ?? '' )
			&& in_array( $state['status'] ?? '', array( 'scanning', 'importing' ), true );
		$paused    = (int) ( $state['delta_paused_until'] ?? 0 ) > time() ? (string) ( $state['delta_paused_for'] ?? '' ) : '';

		return array(
			'done'         => $in_window ? (int) ( $progress['done'] ?? 0 ) : 0,
			'total'        => $in_window ? (int) ( $state['total_found'] ?? 0 ) : 0,
			'from'         => $in_window ? (string) $progress['from'] : '',
			'paused_for'   => $paused,
			'paused_until' => '' !== $paused ? (int) $state['delta_paused_until'] : 0,
			'paused_code'  => '' !== $paused ? $paused_code : '',
		);
	}

	/**
	 * How wide the next delta window should be, judged by how the last went.
	 *
	 * A narrowed window used to widen again only once the sync had caught up
	 * with the present - which a narrow window may never manage, since it is
	 * narrow precisely because there is a lot to read. Once narrowed it could
	 * stay that way for good, reading slivers of time long after the busy
	 * period had passed. So a window that came back comfortably small doubles
	 * as well. "Comfortably" means under a quarter of both limits, so a
	 * doubling cannot carry it straight back over either and set it see-sawing.
	 *
	 * @param int    $window_minutes Width of the window just read.
	 * @param string $mod_to         End of the window just read.
	 * @param int    $item_count     Listings eBay sent for it.
	 * @param int    $body_bytes     Size of eBay's answer.
	 * @param int    $ceiling        The size ceiling in force.
	 * @return int
	 */
	private static function next_delta_window_minutes( $window_minutes, $mod_to, $item_count, $body_bytes, $ceiling ) {
		// Back to the widest window once the backlog is gone. A store in step
		// with eBay has little in any given window, so there is no reason to
		// keep asking for slivers of time for ever.
		if ( ( time() - strtotime( $mod_to ) ) < ( 2 * MINUTE_IN_SECONDS ) ) {
			return self::DELTA_WINDOW_MAX_MINUTES;
		}

		$comfortable = ( $item_count * 4 ) < self::DELTA_EBAY_MAX_ITEMS
			&& ( $body_bytes * 4 ) < $ceiling;

		if ( $comfortable ) {
			return min( self::DELTA_WINDOW_MAX_MINUTES, $window_minutes * 2 );
		}

		return $window_minutes;
	}

	/**
	 * State that sends the sync straight on to the next window, or nothing.
	 *
	 * Written in the same update that finishes the window, so there is no
	 * moment at which the sync reads as finished while the next window is
	 * already on its way - a scheduled run arriving then would start a second
	 * one alongside it.
	 *
	 * @param array  $state   Sync state as this run found it.
	 * @param string $mod_to  End of the window just finished.
	 * @param bool   $clamped Whether that window stopped short of the present.
	 * @param bool   $settled Whether it was wholly in the past when read.
	 * @return array
	 */
	private static function delta_chase_state( $state, $mod_to, $clamped, $settled = false ) {
		if ( ! $clamped ) {
			return array();
		}

		// Stopped while this window was being read. The next scheduled sync
		// carries on; this one does not. Read from the table: this request's
		// copy of the state predates the Stop, and chased straight past it.
		if ( self::stop_pressed() ) {
			return array();
		}

		$chain = (int) ( $state['delta_chain'] ?? 0 );

		if ( $chain >= self::DELTA_CHAIN_MAX ) {
			TCGiant_Sync_Logger::log( sprintf(
				'Read %d windows of changes in a row. The rest of the backlog carries on from %s at the next scheduled sync.',
				$chain + 1,
				$mod_to
			) );
			return array();
		}

		$reserve = (int) ( TCGiant_Sync_API::DAILY_CALL_LIMIT * TCGiant_Sync_API::DAILY_CALL_SOFT_CEILING * self::DELTA_CHASE_BUDGET_SHARE );

		if ( TCGiant_Sync_API::instance()->get_remaining_daily_budget() < $reserve ) {
			TCGiant_Sync_Logger::log( sprintf(
				'Most of today\'s eBay allowance is used, so the rest of the backlog carries on from %s at the next scheduled sync rather than straight away.',
				$mod_to
			) );
			return array();
		}

		return array(
			'status'         => 'scanning',
			// Exactly where start_delta_sync() would put it, overlap included.
			'delta_mod_from' => self::delta_start_after( $mod_to, $settled ? $mod_to : '' ),
			'delta_chain'    => $chain + 1,
		);
	}

	/**
	 * Where the window after one that ended at $end starts.
	 *
	 * Five minutes back over it (DELTA_OVERLAP_SECONDS), for eBay recording a
	 * change a little after it happened - unless that window was wholly in
	 * the past when eBay was read for it (DELTA_OVERLAP_NEAR_SECONDS), which
	 * the state records as delta_settled_end. Then a second back
	 * (DELTA_BOUNDARY_SECONDS). An end with no such record - a window read
	 * near the present, anything else that moved the position, a sync updated
	 * from 3.27 - keeps the five minutes.
	 *
	 * @param string $end         End of the last window, ISO 8601 UTC.
	 * @param string $settled_end delta_settled_end: the end of the last
	 *                            window read wholly in the past, or ''.
	 * @return string ISO 8601 UTC.
	 */
	private static function delta_start_after( $end, $settled_end ) {
		$back = '' !== (string) $settled_end && (string) $settled_end === (string) $end
			? self::DELTA_BOUNDARY_SECONDS
			: self::DELTA_OVERLAP_SECONDS;

		return gmdate( 'Y-m-d\TH:i:s.000\Z', strtotime( $end ) - $back );
	}

	/**
	 * Calculate the retry delay for rate-limited operations using exponential backoff.
	 *
	 * Starts at 15 minutes and doubles on each consecutive rate limit hit,
	 * capped at 2 hours. This prevents burning through the daily API budget
	 * when eBay is actively throttling the account.
	 *
	 * @param int $retry_count Number of consecutive rate limit retries so far.
	 * @return int Delay in seconds before the next retry.
	 */
	private function get_rate_limit_backoff_delay( $retry_count ) {
		$base_delay = 900;  // 15 minutes
		$max_delay  = 7200; // 2 hours
		$delay = $base_delay * pow( 2, min( $retry_count, 4 ) );
		return min( $delay, $max_delay );
	}

	/**
	 * Resume a sync that was paused due to API rate limiting.
	 *
	 * Unlike start_full_sync(), this preserves existing totals and continues
	 * from the last scanned page or re-queues pending item imports.
	 *
	 * Also, since 3.27.6, a full sync whose scan has stopped part way with
	 * nothing left to carry it on - still saying it is scanning, with no
	 * progress for SCAN_STALL_MINUTES (scan_has_stalled()). It carries on from
	 * the listing it stopped at, with the imports it queued kept. Refused, the
	 * shop's only way on was Fetch Inventory, which began again from page 1.
	 */
	public function resume_sync() {
		// As the table has it: a batch may have written since this request
		// first read the state.
		$state = self::state_from_table();

		// Only from rate_limited, stopped, error, or a scan that has stalled.
		if ( ! self::can_resume( $state ) ) {
			TCGiant_Sync_Logger::log( 'Cannot resume: sync is not in a paused/limited state.', 'warning' );
			return;
		}

		// No licence check here. A scan that stopped part way through has
		// products of its own still to update, and refusing to resume left it
		// stranded with no way to finish.

		// A delta resumes as a delta. It has no pages, so the code below
		// started a full scan for it - one that read only the listings changed
		// since the delta's window, and then authorised the pruner on that.
		if ( 'delta' === ( $state['sync_mode'] ?? 'full' ) ) {
			self::update_sync_state( array(
				'status'              => 'scanning',
				'rate_limit_retries'  => 0,
				'scan_complete_clean' => false,
				'delta_paused_for'    => '',
				'delta_paused_code'   => '',
				'delta_paused_until'  => 0,
			) );
			// A retry waiting for later is brought forward - Resume means now.
			// One running now carries on, and no second is queued beside it.
			if ( self::delta_run_pending() && function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( 'tcgiant_sync_fetch_delta_events', null, self::GROUP_SCAN );
			}
			if ( ! self::delta_run_queued() ) {
				as_enqueue_async_action( 'tcgiant_sync_fetch_delta_events', array(), self::GROUP_SCAN );
			}
			TCGiant_Sync_Logger::log( 'Resuming the delta sync where it stopped.', 'success' );
			return;
		}

		// Clear any stale scheduled actions.
		//
		// Not the item imports the scan has queued: this carries on with them.
		// Cancelled here, they were gone - including the ones eBay's rate
		// limit had put off - while the sync went on to say they were pending.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'tcgiant_sync_fetch_listings', null, 'tcgiant_sync_group' );
			as_unschedule_all_actions( 'tcgiant_sync_scan_all_pages', null, 'tcgiant_sync_group' );
			wp_clear_scheduled_hook( 'tcgiant_sync_scan_resume' );
		}

		$key = self::scan_key( $state );

		// Every page was read already: what was paused is the import phase -
		// one of the queued imports hit eBay's rate limit, say. The sync goes
		// back to where finalize_scan() left it, so the imports still queued
		// complete it as before. Queued again, the scan found nothing to read
		// and left the sync "scanning", for good. With none left - the last
		// ran while it was paused - it is complete now (3.30.0).
		if ( '' !== $key && $key === (string) ( $state['scan_finished'] ?? '' ) ) {
			self::update_sync_state( array(
				'status'             => 'importing',
				'rate_limit_retries' => 0,
			), true );
			TCGiant_Sync_Logger::log( 'Resuming import phase: every page was read already, and the listings the scan queued carry on importing.', 'success' );
			self::complete_sync( 'resume' );
			return;
		}

		$stalled     = in_array( (string) ( $state['status'] ?? '' ), array( 'scanning', 'limit_reached' ), true );
		$resume_page = max( 1, (int) $state['current_page'] );
		$total_pages = (int) $state['total_pages'];

		// Where the scan stopped, to the listing, kept since 3.27.6. The batch
		// that held it is let go of, unless it has written in the last few
		// minutes: one still at work keeps its place, and hands on itself.
		$progress = self::scan_progress();
		$at_item  = 0;
		if ( $key === (string) ( $progress['scan'] ?? '' ) && (int) ( $progress['page'] ?? 0 ) > 0 ) {
			$resume_page = (int) $progress['page'];
			$at_item     = (int) ( $progress['next'] ?? 0 );
			if ( ! self::scan_batch_live( $progress ) ) {
				$progress['owner'] = '';
				self::save_scan_progress( $progress );
			}
		} elseif ( $stalled ) {
			// A scan begun before 3.27.6 kept only the page it last began, and
			// died part way through it, most likely. That page is read again
			// from its first listing, not skipped: its listings were to go on
			// the list of live listings only once it was done, and the clean-up
			// after the sync would have taken every one of them for gone.
			$progress         = self::fresh_scan_progress( $key );
			$progress['page'] = $resume_page;
			self::save_scan_progress( $progress );
		}

		// Reset backoff counter on manual resume.
		self::update_sync_state( array( 'rate_limit_retries' => 0 ), true );

		// If we still have pages to scan, resume scanning. A scan that stalled
		// always has: its last page is only done once finalize_scan() says so.
		if ( $stalled || $total_pages === 0 || $resume_page <= $total_pages ) {
			self::update_sync_state( array(
				'status'       => 'scanning',
				'scan_page_at' => time(),
			), true );
			TCGiant_Sync_Logger::log( sprintf(
				'Resuming sync from page %d%s%s. Progress so far: %d found, %d queued, %d imported.',
				$resume_page,
				$total_pages ? '/' . $total_pages : '',
				$at_item > 0 ? sprintf( ', at listing %d of it', $at_item + 1 ) : '',
				$state['total_found'],
				$state['total_queued'],
				$state['total_processed']
			), 'success' );
			self::queue_scan_batch( $key );
		} else {
			// All pages were scanned - by a sync 3.27.5 began, which marked
			// nothing - but the import phase was interrupted. Back to
			// importing: the imports still queued complete it, and with none,
			// it is complete now (complete_sync(), 3.30.0). Not by the counts,
			// which measured the listings the scan imported itself against the
			// imports it queued (see check_sync_completion()): they said
			// complete with imports still queued, and, complete, it moved no
			// position and queued no clean-up.
			self::update_sync_state( array( 'status' => 'importing' ), true );
			TCGiant_Sync_Logger::log( 'Resuming import phase: every page was read already.', 'success' );
			self::complete_sync( 'resume' );
		}
	}

	/**
	 * The scan's place: the page it is on, and the listing on that page.
	 *
	 * Written before every listing, in an option of its own and never
	 * autoloaded, as the delta's place is (DELTA_PROGRESS_OPTION). Holds: scan
	 * (scan_key()), page, next (the listing on the page to do next, by its
	 * place in SCAN_PAGE_OPTION's list), in_flight (the ItemID being worked
	 * on), kills and kill_item, reading, read_page and read_kills (a page being
	 * read), owner and ts (the batch working on it, and when it last wrote),
	 * add and seq (counts not yet in the sync state), and tally (this page's
	 * counts, for its line in the log).
	 */
	const SCAN_PROGRESS_OPTION = 'tcgiant_sync_scan_progress';

	/**
	 * The ItemIDs of the page the scan is on, in the order it works through
	 * them: scan, page, ids. Written when the page is read. Never autoloaded.
	 */
	const SCAN_PAGE_OPTION = 'tcgiant_sync_scan_page';

	/**
	 * The name the scan is watched under, and its deaths recorded under.
	 */
	const SCAN_JOB = 'Full sync scan';

	/**
	 * Batches that may die on the same listing before it is stepped over.
	 *
	 * Three, not the delta's two: a scan batch saves listing after listing,
	 * and a host that ends requests at a time of its own can end two batches
	 * on the same one by chance. A third in a row is the listing.
	 */
	const SCAN_ITEM_KILLS = 3;

	/**
	 * Batches that may die reading the same page before the scan stops and
	 * says so, rather than hand on for ever.
	 */
	const SCAN_READ_KILLS = 3;

	/**
	 * Listings between the scan's writes of its counts to the sync state.
	 * Not every listing: the state is autoloaded - see DELTA_PROGRESS_OPTION.
	 */
	const SCAN_FLUSH_EVERY = 20;

	/**
	 * How long a batch may write nothing before it is taken to be gone.
	 *
	 * A batch writes before every listing and every page it reads, and stops
	 * starting them once its time budget is used (a minute at most - see
	 * TCGiant_Sync_Runtime::time_budget()). Three minutes without a word is a
	 * batch the host killed.
	 */
	const SCAN_LIVE_SECONDS = 180;

	/**
	 * When the WP-Cron backstop carries the scan on, counted from the start
	 * of the batch that arms it. Later than SCAN_LIVE_SECONDS, so it finds a
	 * batch killed outright already taken to be gone.
	 */
	const SCAN_BACKSTOP_SECONDS = 300;

	/**
	 * Share of the memory limit at which a scan batch hands on, whatever it
	 * began with. Below it, from the runtime's own share up, it hands on once
	 * memory has grown by SCAN_MEMORY_GROWTH since the page was read: see
	 * scan_over_budget().
	 */
	const SCAN_MEMORY_CEILING = 0.80;
	const SCAN_MEMORY_GROWTH  = 0.10;

	/**
	 * Batches the host ended from outside, twice at about the same time into
	 * their requests: the batches after them hand on by this share of it, and
	 * never earlier than SCAN_MIN_CAP seconds in, nor than the time a page
	 * takes to read and SCAN_CAP_FLOOR_SAVES listings to save. See
	 * learn_scan_cap().
	 */
	const SCAN_CAP_SHARE       = 0.8;
	const SCAN_MIN_CAP         = 10;
	const SCAN_CAP_FLOOR_SAVES = 3;

	/**
	 * Two kills are at about the same time when they are this many seconds,
	 * or this share of the later, apart. The last SCAN_CAP_KILLS_KEPT are kept.
	 */
	const SCAN_CAP_SIMILAR_SECONDS = 5;
	const SCAN_CAP_SIMILAR_SHARE   = 0.25;
	const SCAN_CAP_KILLS_KEPT      = 4;

	/**
	 * After this many batches in a row that hand on cleanly, the cap rises by
	 * SCAN_CAP_RISE; each time it has to come down again after rising, twice
	 * as many are needed. See hand_off_scan().
	 */
	const SCAN_CAP_RISE_AFTER = 5;
	const SCAN_CAP_RISE       = 1.25;

	/**
	 * Listings a batch works through of a page it has read before its time
	 * budget may end it - one GetSellerList call a page read, every page read
	 * again after each hand-on - unless memory ends it, or it comes within
	 * SCAN_HARD_SHARE of the request's own time limit, or the host's cap.
	 */
	const SCAN_MIN_PER_READ = 50;
	const SCAN_HARD_SHARE   = 0.8;

	/**
	 * Seconds, past its request's own time limit, that a batch saving a
	 * listing may write nothing and still be taken to be at work: see
	 * scan_batch_live().
	 */
	const SCAN_LIVE_GRACE = 30;

	/**
	 * How long a scan may make no progress before Resume Import is offered
	 * for it, and Fetch Inventory points to that. A scan carries itself on
	 * within SCAN_BACKSTOP_SECONDS, so one this quiet has nothing left to.
	 */
	const SCAN_STALL_MINUTES = 10;

	/**
	 * Seconds the scan waits between pages, so as not to hammer eBay. A test
	 * seam: the harnesses read many pages.
	 *
	 * @var int
	 */
	public static $page_pause = 2;

	/**
	 * The scan a batch was queued for, from its Action Scheduler action.
	 *
	 * @var string
	 */
	private static $scan_asked = '';

	/**
	 * The batch this request is running, for the shutdown handler: token,
	 * key, handled (listings begun in this batch). Null when none.
	 *
	 * @var array|null
	 */
	private static $scan_batch = null;

	/**
	 * Scan eBay listing pages, a batch at a time.
	 *
	 * A batch reads pages and imports their listings until this request has
	 * used the time or memory TCGiant_Sync_Runtime::over_budget() allows it,
	 * as the delta sync's runs do, then hands the rest to a fresh request -
	 * part way through a page if need be. It used to read ten pages whatever
	 * they cost: listings eBay sends in full are saved as they are read, so a
	 * page of two hundred could take minutes, and a host that stopped the
	 * request part way left the scan saying "scanning" with nothing to carry
	 * it on, and Resume Import refusing it.
	 *
	 * The scan's place, to the listing, is kept before each one
	 * (SCAN_PROGRESS_OPTION), so whatever ends a batch, the next carries on
	 * from the listing it stopped at:
	 *
	 * - Out of time or memory, it hands on, to an Action Scheduler action for
	 *   this scan (queue_scan_batch()), with WP-Cron's tcgiant_sync_scan_resume
	 *   as a backstop.
	 * - Killed by PHP, on_scan_death() hands on at once.
	 * - Killed from outside, with nothing run, the backstop armed as the batch
	 *   began carries the scan on, SCAN_LIVE_SECONDS having shown the batch
	 *   to be gone.
	 *
	 * One batch at a time (claim_scan_batch()). A listing that has killed
	 * SCAN_ITEM_KILLS batches in a row is stepped over, as the delta steps
	 * over one (after_slice_death()), and a batch queued for a scan that a
	 * newer one has replaced does nothing.
	 *
	 * @param string $scan The scan this batch was queued for (scan_key()).
	 *                     Empty from WP-Cron, and from a batch queued before
	 *                     3.27.6: the scan the state says is running.
	 */
	public function scan_all_pages( $scan = '' ) {
		self::$scan_asked = is_string( $scan ) ? $scan : '';
		// What the batch's pages carry of their listings' categories, written
		// once, as it ends, rather than once a page (3.28.4).
		TCGiant_Sync_Category_Memory::begin();
		// A batch PHP kills leaves a line saying how, and on which page - and
		// hands the scan on to the next.
		TCGiant_Sync_Runtime::watch( self::SCAN_JOB, array( __CLASS__, 'on_scan_death' ) );
		// Its listings are saved here too, as the delta's are.
		TCGiant_Sync_Runtime::guard_loops();
		TCGiant_Sync_Runtime::guard_cache();

		try {
			$this->run_scan_all_pages();
		} finally {
			TCGiant_Sync_Runtime::unguard_cache();
			TCGiant_Sync_Runtime::unguard_loops();
			TCGiant_Sync_Category_Memory::end();
			TCGiant_Sync_Runtime::unwatch();
			self::let_go_of_scan();
		}
	}

	/**
	 * The batch is over. Its place is let go of, if it still holds it: every
	 * way a batch ends has let go already, but one that something threw past
	 * kept it, and the backstop would have waited for it to look gone. Where
	 * it was is kept, the listing in flight with it, so the next batch tries
	 * that listing again and steps over it if it does this every time.
	 */
	private static function let_go_of_scan() {
		$batch            = self::$scan_batch;
		self::$scan_batch = null;

		if ( null === $batch ) {
			return;
		}

		$progress = self::scan_progress_from_table();
		if ( $batch['token'] === (string) ( $progress['owner'] ?? '' ) ) {
			$progress['owner'] = '';
			self::save_scan_progress( $progress );
		}
	}

	/**
	 * PHP has killed a scan batch. Runs on shutdown, so it must allocate little.
	 *
	 * Modelled on on_delta_death(), with one difference: the scan is handed
	 * straight on, and so keeps the lock (take_lock()) rather than release
	 * it - released, nothing took it again, and the rest of the scan ran
	 * without one. The lock goes only with a scan that has stopped. The
	 * next batch finds the listing this one died on (in_flight), tries it
	 * again, and steps over it once it has killed SCAN_ITEM_KILLS in a row
	 * (after_scan_death()), so this cannot go round for ever.
	 *
	 * @param string $message What the death record said.
	 */
	public static function on_scan_death( $message ) {
		// Before it took the scan's place, the lock was not this batch's: it
		// may be the batch at work that this one found there.
		$batch = self::$scan_batch;
		if ( null === $batch || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		// Not after Emergency Stop, which the dying batch may not have seen,
		// nor once the scan is no longer one that reads pages. Let go of.
		$table = self::state_from_table();
		if ( ! in_array( (string) ( $table['status'] ?? '' ), array( 'scanning', 'rate_limited', 'limit_reached' ), true ) ) {
			self::release_lock();
			return;
		}

		// Nor for a scan another has replaced meanwhile: the lock is the new
		// one's now.
		if ( self::scan_key( $table ) !== $batch['key'] ) {
			return;
		}

		// Let go of its place, so the next batch need not wait for this one
		// to look gone. Only if it is still this batch's.
		$progress = self::scan_progress_from_table();
		if ( $batch['token'] === (string) ( $progress['owner'] ?? '' ) ) {
			$progress['owner'] = '';
			self::save_scan_progress( $progress );
		}

		// Handed on, the scan is still at work: it keeps the lock, fresh, as a
		// batch that hands on in good time does. Let go of here, it ran the
		// rest of the scan without one.
		self::take_lock();

		// Pending, not merely queued: Action Scheduler still counts the action
		// this request was running.
		if ( ! self::scan_run_pending() ) {
			as_enqueue_async_action( 'tcgiant_sync_scan_all_pages', array( 'scan' => $batch['key'] ), self::GROUP_SCAN, false, 5 );
		}
	}

	/**
	 * The body of scan_all_pages(), watched by it.
	 */
	private function run_scan_all_pages() {
		// Try to extend the time limit, but don't rely on it.
		TCGiant_Sync_Runtime::raise_time_limit( 300 );

		// As the table has it. Emergency Stop, or a newer full sync, may have
		// been written since this request first read the state.
		$state = self::state_from_table();
		$key   = self::scan_key( $state );
		$asked = self::$scan_asked;
		$mode  = (string) ( $state['sync_mode'] ?? 'full' );

		if ( '' !== $asked && $asked !== $key ) {
			TCGiant_Sync_Logger::log( 'Full sync scan: this batch was queued for a scan that has since been replaced, so it leaves the new one alone.' );
			return;
		}

		// Only a scan under way reads pages: not one stopped by hand, or by an
		// error until Resume Import, nor one whose pages are all read.
		if ( ! in_array( (string) ( $state['status'] ?? '' ), array( 'scanning', 'rate_limited', 'limit_reached' ), true ) ) {
			return;
		}
		if ( '' !== $key && $key === (string) ( $state['scan_finished'] ?? '' ) ) {
			// Saying "scanning" with every page read can only be a sync put
			// back to scanning by mistake: nothing would ever read a page for
			// it again. Back to where finalize_scan() leaves it: importing,
			// and complete once nothing it queued is left (3.30.0).
			if ( 'scanning' === $state['status'] ) {
				self::update_sync_state( array( 'status' => 'importing' ), true );
				TCGiant_Sync_Logger::warning( 'Full sync scan: every page had been read already, so the sync goes back to importing what it queued.' );
				self::complete_sync( 'scan' );
			}
			return;
		}

		// "Scanning" in delta mode is also the delta sync at work, which
		// queues its own runs. Only Resume Import's page scan of a delta, from
		// before the delta read eBay's changes itself, comes this way.
		if ( 'delta' === $mode && self::delta_run_queued() ) {
			return;
		}

		// One batch at a time: the Action Scheduler action that carries the
		// scan on and the WP-Cron backstop can both come due.
		$token    = self::new_scan_token();
		$progress = self::claim_scan_batch( $token, $key );
		if ( null === $progress ) {
			TCGiant_Sync_Logger::log( 'Full sync scan: another batch of it is still at work, so this one leaves it to carry on.' );
			// Back when that batch, if it has gone, would be taken to have:
			// no later than the usual backstop, no sooner than a minute on.
			$held = self::scan_progress();
			self::arm_scan_backstop( max( time() + 60, min( time() + self::SCAN_BACKSTOP_SECONDS, self::scan_batch_dead_at( $held ) + 5 ) ) );
			return;
		}

		self::$scan_batch = array(
			'token'   => $token,
			'key'     => $key,
			'handled' => 0,
			// What the request held before any page, to judge growth from.
			'share'   => TCGiant_Sync_Runtime::memory_share(),
		);

		// In case this request is killed outright, when nothing in it runs:
		// this is what carries the scan on then. Moved on as each batch starts.
		self::arm_scan_backstop();

		// What a batch that died had counted, but not yet written.
		self::flush_scan_counts( $progress );

		// A batch that died reading a page, or on a listing.
		if ( ! self::after_scan_read_death( $progress ) ) {
			return;
		}
		if ( '' !== (string) ( $progress['in_flight'] ?? '' ) ) {
			self::after_scan_death( $progress );
		}

		$start_page = (int) ( $progress['page'] ?? 0 );
		$start_item = (int) ( $progress['next'] ?? 0 );
		if ( $start_page < 1 ) {
			// Nothing read yet, or a scan begun before 3.27.6, which kept only
			// the page it last began.
			$start_page = max( 1, (int) ( $state['current_page'] ?? 1 ) );
			$start_item = 0;

			// If resuming, start from the NEXT page (current_page was already processed).
			//
			// Only for a scan 3.27.5 began (scan_inline is 3.27.6's): its next
			// batch, queued as a batch ended, started there. A scan begun since
			// writes the page it begins, and with its place lost - written
			// over, say - reads that page again rather than skip it.
			if ( $start_page > 1 && in_array( $state['status'] ?? '', array( 'scanning', 'rate_limited' ), true )
				&& ! array_key_exists( 'scan_inline', $state ) ) {
				$start_page++;
			}
		}

		$api           = TCGiant_Sync_API::instance();
		$mod_time_from = ( 'delta' === $mode ) ? ( $state['delta_mod_from'] ?? '' ) : '';
		$end_time_from = ( 'delta' === $mode ) ? '' : self::scan_end_from( $state );

		TCGiant_Sync_Logger::log( sprintf(
			'Scan batch starting at page %d%s. API budget: %d/%d.',
			$start_page,
			$start_item > 0 ? sprintf( ', listing %d', $start_item + 1 ) : '',
			$api->get_remaining_today(),
			$api->get_today_limit()
		) );

		$total_pages = (int) ( $state['total_pages'] ?? 0 );

		for ( $current_page = $start_page; ; $current_page++ ) {
			if ( $current_page > $start_page ) {
				TCGiant_Sync_Runtime::release_memory();
			}
			TCGiant_Sync_Runtime::context( sprintf( 'page %d of %s', $current_page, $total_pages > 0 ? (string) $total_pages : 'an unknown number' ) );

			$why = self::scan_interrupted( $progress );
			if ( '' !== $why ) {
				self::scan_left( $progress, $why, sprintf( 'before page %d', $current_page ) );
				return;
			}

			// Not a page this request may not have the time or memory left to
			// work through: the rest goes to a fresh one. Never before anything
			// is done, so that every batch moves the scan on.
			if ( self::scan_batch_handled() > 0 ) {
				$over = self::scan_over_budget( (float) self::$scan_batch['share'], (int) ( $progress['cap'] ?? 0 ) );
				if ( '' !== $over ) {
					self::hand_off_scan( $progress, $over );
					return;
				}
			}

			self::update_sync_state( array(
				'status'              => 'scanning',
				'current_page'        => $current_page,
				'rate_limit_retries'  => 0,
				'scan_page_at'        => time(),
			), true );
			// Written once, when the sync began, the lock read as stale ten
			// minutes into a healthy scan, and Fetch Inventory broke it and
			// started the scan again from page 1.
			self::refresh_lock();

			// Noted before eBay is asked, so that a batch killed while reading
			// is known to have been (after_scan_read_death()).
			if ( (int) ( $progress['page'] ?? 0 ) !== $current_page ) {
				$progress['page']  = $current_page;
				$progress['next']  = 0;
				$progress['tally'] = array();
			}
			$progress['reading']   = $current_page;
			$progress['in_flight'] = '';
			$progress['ts']        = time();
			$progress['elapsed']   = (int) TCGiant_Sync_Runtime::elapsed();
			self::save_scan_progress( $progress );

			$read_from = TCGiant_Sync_Runtime::elapsed();
			$response  = $api->get_active_listings( $current_page, 200, $mod_time_from, $end_time_from );

			$progress['reading'] = 0;
			// How long a page takes to read: the cap a host's kills teach is
			// never less than that and a few listings (learn_scan_cap()).
			$progress['read_secs'] = round( TCGiant_Sync_Runtime::elapsed() - $read_from, 1 );

			// Stop pressed while eBay was being read - the slow part of a page.
			$why = self::scan_interrupted( $progress );
			if ( '' !== $why ) {
				self::scan_left( $progress, $why, sprintf( 'while page %d was being read', $current_page ) );
				return;
			}

			// Handle rate limiting — pause and schedule via WP-Cron.
			if ( is_wp_error( $response ) && 'rate_limited' === $response->get_error_code() ) {
				$retries = (int) ( self::state_from_table()['rate_limit_retries'] ?? 0 );
				$retry_delay = $this->get_rate_limit_backoff_delay( $retries );
				self::update_sync_state( array(
					'status'             => 'rate_limited',
					'current_page'       => $current_page - 1, // Last successful page.
					'rate_limit_retries' => $retries + 1,
				), true );
				TCGiant_Sync_Logger::log( sprintf(
					'eBay API rate limit hit on page %d (attempt %d). Auto-retry in %d minutes.',
					$current_page, $retries + 1, $retry_delay / 60
				), 'warning' );
				$progress['owner'] = '';
				self::save_scan_progress( $progress );
				// The retry is the scan's next batch, in place of the backstop.
				wp_clear_scheduled_hook( 'tcgiant_sync_scan_resume' );
				wp_schedule_single_event( time() + $retry_delay, 'tcgiant_sync_scan_resume' );
				return;
			}

			// A failed request is NOT the same as "no more pages".
			// Treating it as end-of-scan used to hand a half-populated
			// active-ID list to the pruner, which then trashed every product
			// belonging to the pages we never reached.
			if ( is_wp_error( $response ) ) {
				TCGiant_Sync_Logger::error( sprintf(
					'Scan aborted on page %d: %s. Progress kept — use "Resume Import" to continue. Orphan pruning skipped.',
					$current_page,
					$response->get_error_message()
				) );
				self::update_sync_state( array(
					'status'              => 'error',
					'current_page'        => max( 1, $current_page - 1 ), // Last page we actually completed.
					'scan_complete_clean' => false,
					// Kept so the dashboard can say what went wrong. It showed a
					// red dot and the word "Error", and the reason lived only in
					// the log where nobody thought to look.
					'last_error'          => sprintf(
						'Stopped on page %d: %s',
						$current_page,
						$response->get_error_message()
					),
				), true );
				$progress['owner'] = '';
				self::save_scan_progress( $progress );
				self::disarm_scan_backstop();
				self::release_lock();
				return;
			}

			// Genuinely empty page — we have reached the end of the listings.
			if ( ! isset( $response['ItemArray']['Item'] ) ) {
				self::save_scan_progress( $progress );
				$this->finalize_scan( true, $key );
				return;
			}

			// Parse items from the response.
			$items = $response['ItemArray']['Item'];
			if ( ! isset( $items[0] ) ) {
				$items = array( $items );
			}

			$total_pages = isset( $response['PaginationResult']['TotalNumberOfPages'] ) ? (int) $response['PaginationResult']['TotalNumberOfPages'] : 1;
			self::update_sync_state( array( 'total_pages' => $total_pages ), true );
			unset( $response );

			// Process all items on this page inline - from the listing the
			// scan stopped at, when it stopped on this page.
			$stopped = $this->process_page_items( $items, $current_page, $total_pages, $progress );
			unset( $items );

			if ( '' !== $stopped ) {
				if ( in_array( $stopped, array( 'stopped', 'replaced', 'taken' ), true ) ) {
					self::scan_left( $progress, $stopped, sprintf( 'on page %d', $current_page ) );
				} else {
					self::hand_off_scan( $progress, $stopped );
				}
				return;
			}

			TCGiant_Sync_Logger::log( sprintf( 'Page %d/%d scanned.', $current_page, $total_pages ) );

			// Check if we've reached the last page.
			if ( $current_page >= $total_pages ) {
				$this->finalize_scan( true, $key );
				return;
			}

			// Rate-limit pause between pages — 2 seconds to avoid hammering eBay.
			sleep( self::$page_pause );
		}
	}

	/**
	 * Which scan a state is: the moment a full sync began, or for Resume
	 * Import's page scan of a delta, the window it reads from.
	 *
	 * @param array $state Sync state.
	 * @return string
	 */
	private static function scan_key( array $state ) {
		if ( 'delta' === ( $state['sync_mode'] ?? 'full' ) ) {
			return 'delta:' . (string) ( $state['delta_mod_from'] ?? '' );
		}

		return (string) ( $state['full_started_at'] ?? '' );
	}

	/**
	 * The end time a full scan asks eBay for listings from: when it began.
	 *
	 * It was "now", worked out again for every page. eBay pages a seller's
	 * listings in the order they end, and a listing that sold or was ended
	 * between two pages then dropped out of the answer: every listing after it
	 * moved up a place, and one the scan had not read slipped onto a page it
	 * had. The scan never saw that listing, and the clean-up that follows a
	 * full sync took its product for one whose listing had gone. Asked from
	 * when the scan began, a listing that ends while it runs stays in the
	 * answer, ended (process_page_items() leaves it out), and moves nothing.
	 * A scan now goes back to a page part way through, after a hand-on, so
	 * this matters on every page, not only between them.
	 *
	 * Not for a scan begun more than 60 days ago - resumed after a long stop,
	 * say. eBay answers no more than 120 days of end times, and listings live
	 * now could end beyond that.
	 *
	 * @param array $state Sync state.
	 * @return string ISO 8601 UTC, or '' for now.
	 */
	private static function scan_end_from( array $state ) {
		$began = strtotime( (string) ( $state['full_started_at'] ?? '' ) );

		if ( false === $began || $began < time() - 60 * DAY_IN_SECONDS || $began > time() ) {
			return '';
		}

		return gmdate( 'Y-m-d\TH:i:s.000\Z', $began );
	}

	/**
	 * The sync state as the table holds it now, not as this request first
	 * read it. One row, read directly: reloading every autoloaded option to
	 * refresh it is too much to ask - of a request that is dying above all.
	 *
	 * @return array
	 */
	private static function state_from_table() {
		global $wpdb;

		$state = null;
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) && isset( $wpdb->options ) ) {
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::STATE_OPTION ) );
			if ( is_string( $raw ) ) {
				$state = maybe_unserialize( $raw );
			}
		}

		return is_array( $state ) ? $state : self::get_sync_state();
	}

	/**
	 * The scan's place, read fresh.
	 *
	 * @return array
	 */
	private static function scan_progress() {
		// Another request may have moved it on since this one first read it.
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::SCAN_PROGRESS_OPTION, 'options' );
		}

		$progress = get_option( self::SCAN_PROGRESS_OPTION, array() );

		return is_array( $progress ) ? $progress : array();
	}

	/**
	 * The scan's place as the table holds it, and the stored row as it is.
	 *
	 * @param string|null $raw Set to the row's value, or null where the
	 *                         database cannot be read directly.
	 * @return array
	 */
	private static function scan_progress_from_table( &$raw = null ) {
		global $wpdb;

		$raw = null;
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) && isset( $wpdb->options ) ) {
			$read = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::SCAN_PROGRESS_OPTION ) );
			if ( is_string( $read ) ) {
				$raw      = $read;
				$progress = maybe_unserialize( $read );
				return is_array( $progress ) ? $progress : array();
			}
		}

		return self::scan_progress();
	}

	/**
	 * Write the scan's place.
	 *
	 * @param array $progress Place.
	 */
	private static function save_scan_progress( array $progress ) {
		update_option( self::SCAN_PROGRESS_OPTION, $progress, false );
	}

	/**
	 * Forget the scan's place, and its page's listings.
	 */
	private static function clear_scan_progress() {
		delete_option( self::SCAN_PROGRESS_OPTION );
		delete_option( self::SCAN_PAGE_OPTION );
	}

	/**
	 * A new place for a scan that has read nothing yet.
	 *
	 * @param string $key scan_key().
	 * @return array
	 */
	private static function fresh_scan_progress( $key ) {
		return array(
			'scan'       => (string) $key,
			'page'       => 0,
			'next'       => 0,
			'in_flight'  => '',
			'kills'      => 0,
			'kill_item'  => '',
			'reading'    => 0,
			'read_page'  => 0,
			'read_kills' => 0,
			'owner'      => '',
			'ts'         => 0,
			'add'        => array(),
			'seq'        => 0,
			'tally'      => array(),
		);
	}

	/**
	 * Listings this request's batch has begun, 0 when it runs none. Read here,
	 * not off the property where it is used: process_page_items() counts them.
	 *
	 * @return int
	 */
	private static function scan_batch_handled() {
		return null === self::$scan_batch ? 0 : (int) self::$scan_batch['handled'];
	}

	/**
	 * A token for one batch.
	 *
	 * @return string
	 */
	private static function new_scan_token() {
		return function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'scan', true );
	}

	/**
	 * Whether a batch is working on the scan: one holds its place and has
	 * written in the last SCAN_LIVE_SECONDS - or, saving a listing, has not
	 * yet reached the end of its request's own time limit (its place keeps
	 * when the request began, and that limit), and SCAN_LIVE_GRACE more.
	 *
	 * A batch writes before each listing, not during it. A save that ran
	 * past four minutes - one listing's, on a slow host - was taken for a
	 * batch the host had killed, and the backstop's batch saved the same
	 * listing alongside it and counted it a death towards stepping over it.
	 *
	 * @param array $progress Place.
	 * @return bool
	 */
	private static function scan_batch_live( array $progress ) {
		return '' !== (string) ( $progress['owner'] ?? '' ) && time() < self::scan_batch_dead_at( $progress );
	}

	/**
	 * When a batch that holds the scan's place, and has written nothing since,
	 * is taken to be gone: see scan_batch_live().
	 *
	 * @param array $progress Place.
	 * @return int Unix time.
	 */
	private static function scan_batch_dead_at( array $progress ) {
		$ts      = (int) ( $progress['ts'] ?? 0 );
		$dead_at = $ts + self::SCAN_LIVE_SECONDS;
		$limit   = (int) ( $progress['limit'] ?? 0 );

		if ( '' !== (string) ( $progress['in_flight'] ?? '' ) && $limit > 0 ) {
			$dead_at = max( $dead_at, $ts - (int) ( $progress['elapsed'] ?? 0 ) + $limit + self::SCAN_LIVE_GRACE );
		}

		return $dead_at;
	}

	/**
	 * Take the scan's place for this batch, unless another batch is working
	 * on it.
	 *
	 * Taken by writing the place back only where it is still exactly what was
	 * read, so of two batches that start together only one gets it - as the
	 * photo cleanup takes its holds. A place belonging to another scan, or
	 * none, is begun afresh.
	 *
	 * @param string $token This batch.
	 * @param string $key   The scan, scan_key().
	 * @return array|null The place, now this batch's; null if another has it.
	 */
	private static function claim_scan_batch( $token, $key ) {
		global $wpdb;

		$sql = isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options )
			&& method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' );

		for ( $try = 0; $try < 2; $try++ ) {
			$raw  = null;
			$held = self::scan_progress_from_table( $raw );

			$learned = 0;
			if ( (string) $key !== (string) ( $held['scan'] ?? '' ) ) {
				$held = self::fresh_scan_progress( $key );
			} elseif ( self::scan_batch_live( $held ) ) {
				return null;
			} else {
				$learned = self::learn_scan_cap( $held );
			}

			$held['owner'] = $token;
			$held['ts']    = time();

			if ( ! $sql ) {
				// No database to make it certain: played in a harness.
				self::save_scan_progress( $held );
				self::said_scan_cap( $learned, $held );
				self::take_lock();
				return $held;
			}

			$value = maybe_serialize( $held );

			if ( null === $raw ) {
				// No place written yet. A plain INSERT goes in for one request
				// only: the options table's names are unique.
				$quiet = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$took = $wpdb->query( $wpdb->prepare(
					"INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )",
					self::SCAN_PROGRESS_OPTION,
					$value
				) );
				if ( method_exists( $wpdb, 'suppress_errors' ) ) {
					$wpdb->suppress_errors( $quiet );
				}
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$took = $wpdb->query( $wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
					$value,
					self::SCAN_PROGRESS_OPTION,
					$raw
				) );
			}

			self::forget_cached_option( self::SCAN_PROGRESS_OPTION );

			if ( 1 === (int) $took ) {
				self::said_scan_cap( $learned, $held );
				// The scan's batch at work holds the lock, whatever let it go:
				// a batch PHP killed, or a lock gone stale between batches.
				self::take_lock();
				return $held;
			}

			// Another batch wrote first. Look again: it may have been a
			// batch letting go.
		}

		return null;
	}

	/**
	 * The batch before this one held the scan and was ended from outside,
	 * with nothing run - no hand-on, no death record: its place is still its
	 * own. How far into its request it got is how long this host lets one
	 * run, near enough, though PHP could not see it: a limit of PHP-FPM's,
	 * LiteSpeed's or the host's own - once a second batch has been ended at
	 * about the same time. So the batches after them hand on by
	 * SCAN_CAP_SHARE of that, rather than each be ended there in turn, five
	 * minutes apart, and the listing each was on stepped over as though it
	 * were the listing's doing. Learnt only from batches ended on a listing;
	 * never below a page read and SCAN_CAP_FLOOR_SAVES listings; raised again
	 * after clean batches (hand_off_scan()).
	 *
	 * @param array $held The place, as the batch before left it; given its cap.
	 * @return int Seconds the batch before had got to, when the cap came down; 0 otherwise.
	 */
	private static function learn_scan_cap( array &$held ) {
		if ( '' === (string) ( $held['owner'] ?? '' ) || '' === (string) ( $held['in_flight'] ?? '' ) ) {
			return 0;
		}

		$lived = (int) ( $held['elapsed'] ?? 0 );
		if ( $lived <= 0 ) {
			return 0;
		}

		// Once is not a limit: an FPM reload, the out-of-memory killer, a
		// restart. Learnt from a single early kill, a cap of ten seconds held
		// for the rest of the scan, and every batch read its page again for a
		// handful of listings. Two at about the same time are.
		$seen    = array_map( 'intval', (array) ( $held['kill_at'] ?? array() ) );
		$similar = array();
		foreach ( $seen as $at ) {
			if ( abs( $at - $lived ) <= max( self::SCAN_CAP_SIMILAR_SECONDS, self::SCAN_CAP_SIMILAR_SHARE * max( $at, $lived ) ) ) {
				$similar[] = $at;
			}
		}
		$seen[]          = $lived;
		$held['kill_at'] = array_slice( $seen, -self::SCAN_CAP_KILLS_KEPT );
		if ( empty( $similar ) ) {
			return 0;
		}

		// Never below a page read and a few listings: a cap shorter than that
		// would hand on before a batch had done anything worth its read.
		$floor = (int) ceil( (float) ( $held['read_secs'] ?? 0 ) + self::SCAN_CAP_FLOOR_SAVES * (float) ( $held['save_secs'] ?? 0 ) );
		$cap   = max( self::SCAN_MIN_CAP, (int) floor( min( $lived, min( $similar ) ) * self::SCAN_CAP_SHARE ), $floor );
		$was   = (int) ( $held['cap'] ?? 0 );
		if ( $was > 0 && $was <= $cap ) {
			return 0;
		}

		// Down again after rising: the host's limit is what it was taken
		// for, so it is tried higher only after twice as many clean batches.
		if ( ! empty( $held['cap_rose'] ) ) {
			$held['rise_after'] = 2 * max( self::SCAN_CAP_RISE_AFTER, (int) ( $held['rise_after'] ?? 0 ) );
		}
		$held['cap']      = $cap;
		$held['cap_rose'] = false;
		$held['clean']    = 0;

		return $lived;
	}

	/**
	 * Say that the scan's batches now hand on sooner, once the place is taken.
	 *
	 * @param int   $lived What learn_scan_cap() said.
	 * @param array $held  The place.
	 */
	private static function said_scan_cap( $lived, array $held ) {
		if ( $lived > 0 ) {
			TCGiant_Sync_Logger::warning( sprintf(
				'Full sync scan: the last batch was ended from outside, with nothing run, about %d s into its request, while importing eBay item %s - as an earlier one was at about the same time. The host does not let a request run longer than that, so from now on each batch hands on by %d s.',
				$lived,
				(string) ( $held['in_flight'] ?? '' ),
				(int) $held['cap']
			) );
		}
	}

	/**
	 * Why a scan batch should hand on before its next listing or page, or ''.
	 *
	 * The delta's budget (TCGiant_Sync_Runtime::over_budget()), with two
	 * differences for a scan:
	 *
	 * - Memory is judged by how far it has grown since the page was read,
	 *   up to SCAN_MEMORY_CEILING. A batch holds a page of 200 listings in
	 *   memory, and on a site whose requests already use most of the runtime's
	 *   share before that, every batch handed on after one listing - and the
	 *   next asked eBay for the whole page again: a GetSellerList call for
	 *   each listing. Growth is what a batch adds; what it starts with is not.
	 * - A host that ended batches from outside sets a time of its own
	 *   (learn_scan_cap()).
	 * - Past the time budget, a batch that has read a page does
	 *   SCAN_MIN_PER_READ of its listings before it hands on, within the
	 *   limits below.
	 *
	 * @param float $from_share Memory share when the page was read.
	 * @param int   $cap        Seconds into the request to hand on by, or 0.
	 * @param int   $begun_here Listings this batch has begun of the page it
	 *                          read; left out between pages, where a batch
	 *                          past its budget reads no further page.
	 * @param float $save_secs  What a listing has taken to save, lately.
	 * @return string
	 */
	private static function scan_over_budget( $from_share, $cap, $begun_here = PHP_INT_MAX, $save_secs = 0.0 ) {
		$elapsed = TCGiant_Sync_Runtime::elapsed();

		// Past the time budget, a batch that has read a page works through
		// SCAN_MIN_PER_READ of its listings first: every hand-on reads its
		// page again, so a batch that stopped after a listing or two cost a
		// GetSellerList call for each - a page read in 14 s of a 15 s budget,
		// half as many calls as listings. Never within a listing's time of
		// SCAN_HARD_SHARE of the limit PHP holds the request to, nor past the
		// host's cap. Memory, below, ends it all the same.
		$late = TCGiant_Sync_Runtime::over_time_budget();
		if ( '' !== $late ) {
			$hard = min( self::SCAN_HARD_SHARE * TCGiant_Sync_Runtime::effective_time_limit(), (float) TCGiant_Sync_Runtime::BUDGET_CAP_SECONDS );
			if ( $cap > 0 ) {
				$hard = min( $hard, (float) $cap );
			}
			if ( $begun_here >= self::SCAN_MIN_PER_READ || $elapsed + max( 0.0, (float) $save_secs ) >= $hard ) {
				return $late;
			}
		}

		if ( $cap > 0 && $elapsed >= $cap ) {
			return sprintf( '%d s of this request used, where the host ended a batch from outside', (int) $elapsed );
		}

		$share = TCGiant_Sync_Runtime::memory_share();
		if ( $share >= self::SCAN_MEMORY_CEILING
			|| ( $share >= TCGiant_Sync_Runtime::BUDGET_MEMORY_SHARE && $share - (float) $from_share >= self::SCAN_MEMORY_GROWTH ) ) {
			return sprintf( '%d%% of the memory limit in use', (int) round( $share * 100 ) );
		}

		return '';
	}

	/**
	 * Drop this request's copy of an option written straight to the table.
	 *
	 * @param string $name Option.
	 */
	private static function forget_cached_option( $name ) {
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			return;
		}

		wp_cache_delete( $name, 'options' );

		// WordPress remembers options it found missing, too.
		if ( function_exists( 'wp_cache_get' ) && function_exists( 'wp_cache_set' ) ) {
			$missing = wp_cache_get( 'notoptions', 'options' );
			if ( is_array( $missing ) && isset( $missing[ $name ] ) ) {
				unset( $missing[ $name ] );
				wp_cache_set( 'notoptions', $missing, 'options' );
			}
		}
	}

	/**
	 * Why this batch must stop now, or '' to carry on: Emergency Stop
	 * ('stopped'), a newer scan ('replaced'), or another batch has its place
	 * ('taken').
	 *
	 * @param array $progress Place, as this batch holds it.
	 * @return string
	 */
	private static function scan_interrupted( array $progress ) {
		$table = self::state_from_table();

		if ( 'stopped' === ( $table['status'] ?? '' ) ) {
			return 'stopped';
		}

		if ( self::scan_key( $table ) !== (string) ( $progress['scan'] ?? '' ) ) {
			return 'replaced';
		}

		$held = self::scan_progress_from_table();
		if ( null === self::$scan_batch || (string) ( $held['owner'] ?? '' ) !== self::$scan_batch['token'] ) {
			return 'taken';
		}

		return '';
	}

	/**
	 * This batch is leaving its scan to someone else, or to no one.
	 *
	 * Stopped by hand: the place is kept for Resume Import, and let go of.
	 * Replaced by a newer scan, or taken by another batch: nothing is
	 * written, since what is in the table is theirs now.
	 *
	 * @param array  $progress Place.
	 * @param string $why      scan_interrupted().
	 * @param string $where    For the log, e.g. "on page 3".
	 */
	private static function scan_left( array $progress, $why, $where ) {
		if ( 'stopped' === $why ) {
			$progress['in_flight'] = '';
			$progress['owner']     = '';
			self::flush_scan_counts( $progress );
			self::disarm_scan_backstop();
			// Emergency Stop released it; a batch that took the scan's place
			// as Stop was pressed had taken it again.
			self::release_lock();
			TCGiant_Sync_Logger::log( sprintf( 'Full sync scan stopped as requested, %s.', $where ) );
			return;
		}

		TCGiant_Sync_Logger::log( 'replaced' === $why
			? sprintf( 'Full sync scan: a newer full sync has started, so this one stops %s.', $where )
			: sprintf( 'Full sync scan: another batch has taken it over, so this one stops %s.', $where ) );
	}

	/**
	 * This batch has used what this request allows: hand the rest of the
	 * scan to a fresh one, from the listing it stopped before.
	 *
	 * @param array  $progress Place.
	 * @param string $why      What over_budget() said.
	 */
	private static function hand_off_scan( array $progress, $why ) {
		// Not a scan that is no longer this batch's: Emergency Stop, a newer
		// scan, or another batch, since it last looked.
		$interrupted = self::scan_interrupted( $progress );
		if ( '' !== $interrupted ) {
			self::scan_left( $progress, $interrupted, sprintf( 'on page %d', (int) $progress['page'] ) );
			return;
		}

		$progress['in_flight'] = '';
		$progress['owner']     = '';
		$progress['ts']        = time();

		// A cap the host's kills taught rises again once enough batches in a
		// row have handed on cleanly: learnt from two kills that happened to
		// fall together, it would have held for the rest of the scan.
		$cap = (int) ( $progress['cap'] ?? 0 );
		if ( $cap > 0 ) {
			$progress['clean'] = (int) ( $progress['clean'] ?? 0 ) + 1;
			if ( $progress['clean'] >= max( self::SCAN_CAP_RISE_AFTER, (int) ( $progress['rise_after'] ?? 0 ) ) ) {
				$raised               = (int) ceil( $cap * self::SCAN_CAP_RISE );
				$progress['cap']      = $raised >= (int) TCGiant_Sync_Runtime::time_budget() ? 0 : $raised;
				$progress['cap_rose'] = true;
				$progress['clean']    = 0;
				TCGiant_Sync_Logger::log( $progress['cap'] > 0
					? sprintf( 'Full sync scan: %d batches in a row have handed on in good time, so each now hands on by %d s rather than %d s.', max( self::SCAN_CAP_RISE_AFTER, (int) ( $progress['rise_after'] ?? 0 ) ), $progress['cap'], $cap )
					: sprintf( 'Full sync scan: %d batches in a row have handed on in good time, so the batches go back to the usual time budget.', max( self::SCAN_CAP_RISE_AFTER, (int) ( $progress['rise_after'] ?? 0 ) ) ) );
			}
		}

		self::flush_scan_counts( $progress );

		// The heartbeat Fetch Inventory and Resume Import judge the scan by.
		self::update_sync_state( array( 'scan_page_at' => time() ), true );

		TCGiant_Sync_Logger::log( sprintf(
			'Full sync scan: stopped this batch on page %d, before listing %d, to stay within this host\'s limits (%s). The rest carries on in a fresh request.',
			(int) $progress['page'],
			(int) $progress['next'] + 1,
			$why
		) );

		self::queue_scan_batch( (string) $progress['scan'] );
		TCGiant_Sync_Cron::request_dispatch();

		// The next batch is queued above. Picked up by the queue runner in
		// this same request, it would start where this one stopped: short of
		// memory, or of time, if the site lets Action Scheduler run longer
		// than this batch's budget. Unlike the delta's next run, it would then
		// ask eBay for its page again to handle one listing, over and over.
		TCGiant_Sync_Runtime::end_queue_runs();
	}

	/**
	 * Queue the scan's next batch, as an Action Scheduler action for this
	 * scan, unless one is waiting, and arm the WP-Cron backstop.
	 *
	 * Ahead of the item imports it queued, where Action Scheduler can put it
	 * there (3.6 and later): a scan with a thousand imports waiting used to
	 * wait behind them. Earlier versions take the first three arguments.
	 *
	 * @param string $key The scan, scan_key().
	 */
	private static function queue_scan_batch( $key ) {
		if ( ! self::scan_run_pending() ) {
			as_enqueue_async_action( 'tcgiant_sync_scan_all_pages', array( 'scan' => (string) $key ), self::GROUP_SCAN, false, 5 );
		}

		self::arm_scan_backstop();
	}

	/**
	 * Whether a scan batch is waiting in the queue, not counting one running.
	 *
	 * @return bool
	 */
	private static function scan_run_pending() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return function_exists( 'as_next_scheduled_action' )
				&& false !== as_next_scheduled_action( 'tcgiant_sync_scan_all_pages', null, self::GROUP_SCAN );
		}

		return ! empty( as_get_scheduled_actions( array(
			'hook'     => 'tcgiant_sync_scan_all_pages',
			'group'    => self::GROUP_SCAN,
			'status'   => 'pending',
			'per_page' => 1,
		), 'ids' ) );
	}

	/**
	 * The WP-Cron event that carries the scan on if nothing else does.
	 */
	private static function arm_scan_backstop( $at = 0 ) {
		// Cleared first: WordPress refuses a second event for the same hook
		// within ten minutes of one already scheduled.
		wp_clear_scheduled_hook( 'tcgiant_sync_scan_resume' );
		wp_schedule_single_event( $at > 0 ? (int) $at : time() + self::SCAN_BACKSTOP_SECONDS, 'tcgiant_sync_scan_resume' );
	}

	/**
	 * The scan is over, or waits for Resume Import: no backstop.
	 */
	private static function disarm_scan_backstop() {
		wp_clear_scheduled_hook( 'tcgiant_sync_scan_resume' );
	}

	/**
	 * Count one thing about a listing, towards the state and the page's line.
	 *
	 * @param array  $progress Place.
	 * @param string $key      found, inline, inline_errors, queued, primary,
	 *                         other or other_left.
	 * @param int    $by       How many.
	 */
	private static function scan_count( array &$progress, $key, $by = 1 ) {
		$progress['add'][ $key ]   = (int) ( $progress['add'][ $key ] ?? 0 ) + $by;
		$progress['tally'][ $key ] = (int) ( $progress['tally'][ $key ] ?? 0 ) + $by;
	}

	/**
	 * Whether there are counts to write.
	 *
	 * @param array $add Counts.
	 * @return bool
	 */
	private static function has_scan_counts( array $add ) {
		foreach ( $add as $value ) {
			if ( ( is_array( $value ) && ! empty( $value ) ) || ( is_string( $value ) && '' !== $value ) || ( is_int( $value ) && 0 !== $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Add the scan's counts to the sync state's totals.
	 *
	 * Added to the totals as the table has them, since the imports the scan
	 * queued add theirs from other requests meanwhile. With a mark, counts
	 * already added under that mark are not added again: a batch killed after
	 * writing them, but before noting that it had, leaves them to the next.
	 *
	 * @param array  $add  Counts.
	 * @param string $mark Which counts these are, or ''.
	 */
	private static function apply_scan_counts( array $add, $mark = '' ) {
		$state = self::state_from_table();

		if ( '' !== $mark && $mark === (string) ( $state['scan_flushed'] ?? '' ) ) {
			return;
		}

		$sites   = array_keys( (array) ( $add['sites'] ?? array() ) );
		$updates = array(
			'total_found'        => (int) ( $state['total_found'] ?? 0 ) + (int) ( $add['found'] ?? 0 ),
			'total_queued'       => (int) ( $state['total_queued'] ?? 0 ) + (int) ( $add['queued'] ?? 0 ),
			'total_processed'    => (int) ( $state['total_processed'] ?? 0 ) + (int) ( $add['inline'] ?? 0 ),
			'total_errors'       => (int) ( $state['total_errors'] ?? 0 ) + (int) ( $add['inline_errors'] ?? 0 ),
			'scan_inline'        => (int) ( $state['scan_inline'] ?? 0 ) + (int) ( $add['inline'] ?? 0 ),
			'scan_inline_errors' => (int) ( $state['scan_inline_errors'] ?? 0 ) + (int) ( $add['inline_errors'] ?? 0 ),
			'site_primary_seen'  => (int) ( $state['site_primary_seen'] ?? 0 ) + (int) ( $add['primary'] ?? 0 ),
			'site_other_seen'    => (int) ( $state['site_other_seen'] ?? 0 ) + (int) ( $add['other'] ?? 0 ),
			'site_other_sites'   => array_values( array_unique( array_merge( (array) ( $state['site_other_sites'] ?? array() ), $sites ) ) ),
		);

		if ( '' !== (string) ( $add['title'] ?? '' ) ) {
			$updates['last_item_title'] = (string) $add['title'];
		}
		if ( '' !== $mark ) {
			$updates['scan_flushed'] = $mark;
		}

		self::update_sync_state( $updates, true );
	}

	/**
	 * Write what the scan has counted since it last did, and note that it has.
	 *
	 * @param array $progress Place, saved here.
	 */
	private static function flush_scan_counts( array &$progress ) {
		$add = (array) ( $progress['add'] ?? array() );

		if ( self::has_scan_counts( $add ) ) {
			self::apply_scan_counts( $add, (string) ( $progress['scan'] ?? '' ) . '#' . (int) ( $progress['seq'] ?? 0 ) );
			$progress['seq'] = (int) ( $progress['seq'] ?? 0 ) + 1;
		}

		$progress['add'] = array();
		self::save_scan_progress( $progress );
		self::refresh_lock();
	}

	/**
	 * The last batch died while reading a page: read it again, or stop with
	 * an error once SCAN_READ_KILLS batches in a row have died reading it,
	 * rather than hand on for ever.
	 *
	 * @param array $progress Place, updated and saved.
	 * @return bool False when the scan has stopped.
	 */
	private static function after_scan_read_death( array &$progress ) {
		$reading = (int) ( $progress['reading'] ?? 0 );

		if ( $reading < 1 ) {
			return true;
		}

		$kills = $reading === (int) ( $progress['read_page'] ?? 0 ) ? (int) ( $progress['read_kills'] ?? 0 ) + 1 : 1;

		$progress['reading'] = 0;

		if ( $kills >= self::SCAN_READ_KILLS ) {
			$progress['read_page']  = 0;
			$progress['read_kills'] = 0;
			$progress['owner']      = '';
			self::save_scan_progress( $progress );

			TCGiant_Sync_Logger::error( sprintf(
				'Full sync scan: each of the last %d attempts to read page %d of your eBay listings was stopped before it finished, usually by the host, for using too much memory or time. The scan has stopped there, with its place kept; Resume Import tries the page again.',
				$kills,
				$reading
			) );
			self::update_sync_state( array(
				'status'              => 'error',
				'current_page'        => max( 1, $reading - 1 ),
				'scan_complete_clean' => false,
				'last_error'          => sprintf( 'Stopped on page %d: each of the last %d attempts to read it was stopped before it finished, usually by the host.', $reading, $kills ),
			), true );
			self::disarm_scan_backstop();
			self::release_lock();
			return false;
		}

		TCGiant_Sync_Logger::warning( sprintf(
			'Full sync scan: the last attempt to read page %d was stopped before it finished. Trying again (attempt %d of %d).',
			$reading,
			$kills + 1,
			self::SCAN_READ_KILLS
		) );

		$progress['read_page']  = $reading;
		$progress['read_kills'] = $kills;
		self::save_scan_progress( $progress );

		return true;
	}

	/**
	 * The last batch died while importing a listing: try it again, or step
	 * over it once it has killed SCAN_ITEM_KILLS batches in a row.
	 *
	 * Stepping over is not dropping, as for the delta (after_slice_death()):
	 * the listing is queued for a stock check of its own and listed on Stock
	 * Review. It stays on the list of live listings, so the clean-up after
	 * this sync leaves its product alone.
	 *
	 * @param array $progress Place, with in_flight set; updated and saved.
	 */
	private static function after_scan_death( array &$progress ) {
		$dead_on = (string) $progress['in_flight'];
		$kills   = (string) ( $progress['kill_item'] ?? '' ) === $dead_on
			? (int) ( $progress['kills'] ?? 0 ) + 1
			: 1;
		$page    = (int) ( $progress['page'] ?? 0 );

		if ( $kills >= self::SCAN_ITEM_KILLS ) {
			TCGiant_Sync_Logger::error( sprintf(
				'The full sync was stopped %d times in a row while importing eBay item %s (page %d). Moving past it so the rest can be read. It is queued for a stock check of its own and listed on the Stock Review page; the error line before this one says what stopped it, where PHP said.',
				$kills,
				$dead_on,
				$page
			) );

			self::hold_back_listing( $dead_on, (string) ( $progress['scan'] ?? '' ) );
			self::queue_settle( $dead_on );

			// It is the listing the place was at, written before its work.
			$ids = self::scan_page_ids( $progress );
			$at  = array_search( $dead_on, $ids, true );
			if ( false !== $at && $at >= (int) $progress['next'] ) {
				$progress['next'] = (int) $at + 1;
			}
			self::scan_count( $progress, 'inline_errors' );

			$progress['kills']     = 0;
			$progress['kill_item'] = '';
		} else {
			TCGiant_Sync_Logger::warning( sprintf(
				'The last full sync batch stopped while importing eBay item %s (page %d). Trying it again (attempt %d of %d) before moving past it.',
				$dead_on,
				$page,
				$kills + 1,
				self::SCAN_ITEM_KILLS
			) );

			$progress['kills']     = $kills;
			$progress['kill_item'] = $dead_on;
		}

		$progress['in_flight'] = '';
		self::save_scan_progress( $progress );
	}

	/**
	 * The ItemIDs of the page the scan is on, as last read.
	 *
	 * @param array $progress Place.
	 * @return string[]
	 */
	private static function scan_page_ids( array $progress ) {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::SCAN_PAGE_OPTION, 'options' );
		}

		$page = get_option( self::SCAN_PAGE_OPTION, array() );

		if ( ! is_array( $page )
			|| (string) ( $page['scan'] ?? '' ) !== (string) ( $progress['scan'] ?? '' )
			|| (int) ( $page['page'] ?? 0 ) !== (int) ( $progress['page'] ?? 0 ) ) {
			return array();
		}

		return array_values( array_map( 'strval', (array) ( $page['ids'] ?? array() ) ) );
	}

	/**
	 * The order this page's listings are worked through in, and the page's
	 * listings recorded for the next batch.
	 *
	 * A page read again after a hand-on can differ from the first read: a
	 * listing added, one moved by its end time changing. So the place on it is
	 * kept by ItemID, not by position. The listings already done keep their
	 * place at the front; after them come the rest, as eBay now sends them.
	 * One done already that has moved onto this page from the one before is
	 * worked through again, which costs a save; one still to do that has
	 * moved off it onto the page before is said in the log - its listing is
	 * on the list of live listings from the first read, so its product is not
	 * taken for one whose listing has gone.
	 *
	 * @param array    $progress Place.
	 * @param int      $page     Page number.
	 * @param string[] $ids      This read's ItemIDs, in eBay's order.
	 * @return string[]
	 */
	private static function scan_page_order( array $progress, $page, array $ids ) {
		$stored = self::scan_page_ids( $progress );
		$next   = (int) ( $progress['next'] ?? 0 );

		if ( $next > 0 && ! empty( $stored ) ) {
			$done  = array_slice( $stored, 0, $next );
			$order = array_merge( $done, array_values( array_diff( $ids, $done ) ) );
			$gone  = array_diff( array_slice( $stored, $next ), $ids );

			if ( ! empty( $gone ) ) {
				TCGiant_Sync_Logger::log( sprintf(
					'Full sync scan: page %d has changed on eBay since this scan first read it, and %d listing(s) it had still to do are no longer on it (%s). They stay on the list of live listings, so the clean-up after this sync keeps their products; the next sync picks up any change to them.',
					$page,
					count( $gone ),
					implode( ', ', array_slice( $gone, 0, 10 ) )
				) );
			}
		} else {
			$order = $ids;
		}

		update_option( self::SCAN_PAGE_OPTION, array(
			'scan' => (string) ( $progress['scan'] ?? '' ),
			'page' => (int) $page,
			'ids'  => $order,
		), false );

		return $order;
	}

	/**
	 * Whether a listing in eBay's answer is live. The scan asks for listings
	 * ending from when it began (scan_end_from()), so one that has ended
	 * since is in it too.
	 *
	 * @param array $item eBay listing.
	 * @return bool
	 */
	private static function is_live_listing( array $item ) {
		$status = (string) ( $item['SellingStatus']['ListingStatus'] ?? '' );

		return '' === $status || 'Active' === $status;
	}

	/**
	 * When the scan last showed it was at work: the page it last began, or
	 * the listing, whichever is later.
	 *
	 * @param array $state Sync state.
	 * @return int Unix time, or 0.
	 */
	public static function scan_heartbeat( array $state ) {
		return max( (int) ( $state['scan_page_at'] ?? 0 ), self::scan_progress_ts( $state ) );
	}

	/**
	 * When the scan last wrote its place, if it is this state's scan.
	 *
	 * @param array $state Sync state.
	 * @return int Unix time, or 0.
	 */
	private static function scan_progress_ts( array $state ) {
		$progress = self::scan_progress();

		if ( empty( $progress['ts'] ) || '' === (string) ( $progress['scan'] ?? '' )
			|| (string) $progress['scan'] !== self::scan_key( $state ) ) {
			return 0;
		}

		return (int) $progress['ts'];
	}

	/**
	 * Whether a full sync's scan has stopped part way, with nothing to carry
	 * it on: still scanning, with no progress for SCAN_STALL_MINUTES.
	 *
	 * @param array $state Sync state.
	 * @return bool
	 */
	public static function scan_has_stalled( array $state ) {
		return in_array( (string) ( $state['status'] ?? '' ), array( 'scanning', 'limit_reached' ), true )
			&& 'full' === ( $state['sync_mode'] ?? 'full' )
			&& ( time() - self::scan_heartbeat( $state ) ) > self::SCAN_STALL_MINUTES * MINUTE_IN_SECONDS;
	}

	/**
	 * Whether a full sync's scan has pages still to read: not marked finished
	 * (finalize_scan()), nor, for one 3.27.5 began, which marked nothing, at
	 * its last page.
	 *
	 * @param array $state Sync state.
	 * @return bool
	 */
	private static function scan_unfinished( array $state ) {
		if ( 'full' !== (string) ( $state['sync_mode'] ?? 'full' ) ) {
			return false;
		}

		$key = self::scan_key( $state );
		if ( '' !== $key && $key === (string) ( $state['scan_finished'] ?? '' ) ) {
			return false;
		}

		return array_key_exists( 'scan_inline', $state )
			|| (int) ( $state['total_pages'] ?? 0 ) < 1
			|| (int) ( $state['current_page'] ?? 0 ) < (int) $state['total_pages'];
	}

	/**
	 * Whether a full sync's scan is still at work, whatever its status says.
	 *
	 * "scanning" is not all a live scan can say. One of the GetItem imports it
	 * queued that meets eBay's rate limit says "rate_limited", a shop over its
	 * free limit "limit_reached", and the scan reads on under either. Judged
	 * by the status alone, Fetch Inventory started such a scan again from page
	 * 1, cancelling the imports it had queued, and the hourly sync took it
	 * over and left it unfinished - the lock was all that kept them off, and a
	 * scan between batches, or one a batch death had left without it, had
	 * none to show.
	 *
	 * At work: progress in the last SYNC_STALL_MINUTES (scan_heartbeat()), or
	 * its next batch queued in Action Scheduler, or its WP-Cron backstop still
	 * to come - the retry after eBay's rate limit among them - or no more than
	 * SCAN_STALL_MINUTES overdue. Later than that, WP-Cron is not running it,
	 * and as before a scan quiet for SYNC_STALL_MINUTES can be begun again.
	 * Emergency Stop clears both, so a scan stopped by hand, or by an error,
	 * never counts.
	 *
	 * @param array $state Sync state.
	 * @return bool
	 */
	private static function scan_still_running( array $state ) {
		if ( ! in_array( (string) ( $state['status'] ?? '' ), array( 'scanning', 'rate_limited', 'limit_reached' ), true )
			|| ! self::scan_unfinished( $state ) ) {
			return false;
		}

		$stall = self::SYNC_STALL_MINUTES * MINUTE_IN_SECONDS;
		if ( time() - self::scan_heartbeat( $state ) <= $stall ) {
			return true;
		}

		if ( self::scan_run_pending() ) {
			return true;
		}

		$backstop = function_exists( 'wp_next_scheduled' ) ? wp_next_scheduled( 'tcgiant_sync_scan_resume' ) : false;

		return false !== $backstop && (int) $backstop > time() - self::SCAN_STALL_MINUTES * MINUTE_IN_SECONDS;
	}

	/**
	 * Whether Resume Import has a sync to carry on.
	 *
	 * @param array $state Sync state.
	 * @return bool
	 */
	public static function can_resume( array $state ) {
		return in_array( (string) ( $state['status'] ?? '' ), array( 'rate_limited', 'stopped', 'error' ), true )
			|| self::scan_has_stalled( $state );
	}

	/**
	 * Since when the scan's next batch has been waiting to start, or 0 while
	 * one is at work or the sync is not scanning.
	 *
	 * @param array $state Sync state.
	 * @return int Unix time.
	 */
	public static function scan_waiting_since( array $state ) {
		if ( 'scanning' !== ( $state['status'] ?? '' ) || 'full' !== ( $state['sync_mode'] ?? 'full' ) ) {
			return 0;
		}

		$progress = self::scan_progress();
		if ( '' === (string) ( $progress['scan'] ?? '' ) || (string) $progress['scan'] !== self::scan_key( $state )
			|| empty( $progress['ts'] ) || self::scan_batch_live( $progress ) ) {
			return 0;
		}

		return (int) $progress['ts'];
	}

	/**
	 * What the Import screen and the Dashboard show of a sync's progress.
	 *
	 * The queued imports' progress is their own: total_processed counts the
	 * listings the scan imported itself as well, which used to be measured
	 * against total_queued, the GetItem imports alone - "38000/1400 items",
	 * and a bar past 100%.
	 *
	 * @param array $state Sync state.
	 * @return array inline, queued_done, queued_pct, waiting_since,
	 *               stalled, since_text, can_resume.
	 */
	public static function screen_progress( array $state ) {
		$queued = (int) ( $state['total_queued'] ?? 0 );
		$done   = max( 0, (int) ( $state['total_processed'] ?? 0 ) - (int) ( $state['scan_inline'] ?? 0 ) )
			+ max( 0, (int) ( $state['total_errors'] ?? 0 ) - (int) ( $state['scan_inline_errors'] ?? 0 ) );
		$done   = $queued > 0 ? min( $done, $queued ) : 0;
		// A sync 3.27.5 began kept no count of what its scan imported itself
		// (scan_inline), so the above took those for queued imports done:
		// "6/6 (100%)" with all six still queued. What is still queued says
		// how many are done.
		if ( $queued > 0 && ! array_key_exists( 'scan_inline', $state ) ) {
			$done = max( 0, $queued - self::item_imports_waiting( $queued ) );
		}
		$since   = self::scan_waiting_since( $state );
		$stalled = self::scan_has_stalled( $state );
		// Since when: the next batch has waited, or nothing has happened.
		$at      = $since > 0 ? $since : ( $stalled ? self::scan_heartbeat( $state ) : 0 );
		$format  = (string) get_option( 'time_format', 'H:i' );

		return array(
			'inline'        => (int) ( $state['scan_inline'] ?? 0 ),
			'queued_done'   => $done,
			'queued_pct'    => $queued > 0 ? (int) round( $done / $queued * 100 ) : 0,
			'waiting_since' => $since,
			'stalled'       => $stalled,
			'since_text'    => $at > 0 ? (string) ( function_exists( 'wp_date' ) ? wp_date( '' !== $format ? $format : 'H:i', $at ) : gmdate( 'H:i', $at ) ) : '',
			'can_resume'    => self::can_resume( $state ),
		);
	}

	/**
	 * Where the delta sync should pick up after a full sync: when it STARTED.
	 *
	 * A full sync reads a page at a time over minutes or hours. A listing on a
	 * page already read that sold before the scan finished was recorded as
	 * read up to the moment the scan finished, so the delta started after the
	 * sale and never saw it - and on a quantity-1 shop a missed sale is an
	 * oversell. Starting from the scan's own start re-reads anything that
	 * changed during it, which costs a little and misses nothing.
	 *
	 * @param array $state Sync state.
	 * @return string ISO 8601 UTC.
	 */
	private static function full_sync_position( array $state ) {
		$started = (string) ( $state['full_started_at'] ?? '' );

		if ( '' !== $started && false !== strtotime( $started ) ) {
			return $started;
		}

		// A full sync begun before 3.27, which kept no start, leaves the
		// position where the delta has it, if it has one (3.30.0): "now"
		// skipped every change on eBay since then.
		$kept = (string) ( $state['last_successful_sync_at'] ?? '' );

		return '' !== $kept && false !== strtotime( $kept ) ? $kept : gmdate( 'Y-m-d\TH:i:s.000\Z' );
	}

	/**
	 * Finalize the scan: every page is read. The sync goes to importing, and
	 * is completed at once if no import it queued is still waiting
	 * (complete_sync()); otherwise the last of them completes it.
	 *
	 * Until 3.30.0 a scan that had imported listings went to importing and
	 * stopped there whenever none was still queued - every one imported as
	 * the pages were read, or its queued imports all run while the scan read
	 * on - and only the dashboard's poll ever said it was complete: no
	 * position moved, no clean-up.
	 *
	 * @param bool        $clean True when every page was scanned without error. Only a
	 *                           clean scan may authorise orphan pruning, since the
	 *                           pruner trashes anything absent from the active-ID list.
	 * @param string|null $key   The scan this batch belongs to (scan_key()).
	 */
	private function finalize_scan( $clean = false, $key = null ) {
		$state = self::state_from_table();

		// Stopped by hand while the last page was read: nothing is finished.
		if ( 'stopped' === ( $state['status'] ?? '' ) ) {
			self::release_lock();
			return;
		}

		// Overtaken by a newer scan: that one finishes, and the lock is its own.
		if ( null !== $key && '' !== (string) $key && (string) $key !== self::scan_key( $state ) ) {
			TCGiant_Sync_Logger::log( 'Full sync scan: a newer full sync has started, so this one ends without finishing.' );
			return;
		}

		// Only a full scan has a complete list of live listings. Resume
		// Import's page scan of a delta reads only what changed since its
		// window began, and authorised the pruner on that.
		$clean = $clean && 'full' === ( $state['sync_mode'] ?? 'full' );

		// Nor one whose list of live listings the database would not keep in
		// full (append_active_ids()).
		if ( $clean && '' !== self::scan_key( $state ) && self::scan_key( $state ) === (string) ( $state['scan_ids_lost'] ?? '' ) ) {
			$clean = false;
			TCGiant_Sync_Logger::warning( 'Inventory Pruning: will not run after this full sync. Its list of live eBay listings could not be saved in full, and pruning against it would take live listings for gone.' );
		}

		// The categories remembered for listings this scan did not see - every
		// page of it read, so they have ended or gone - are dropped.
		if ( $clean ) {
			TCGiant_Sync_Category_Memory::after_full_scan( (string) ( $state['full_started_at'] ?? '' ) );
		}

		$finished = null !== $key && '' !== (string) $key ? array( 'scan_finished' => (string) $key ) : array();

		// An Emergency Stop pressed while this worked stands (3.30.0): the
		// write keeps it, and nothing below completes a stopped sync. Written
		// over, the sync completed and its clean-up ran.
		self::update_sync_state( array_merge( array(
			'status'              => 'importing',
			'scan_complete_clean' => (bool) $clean,
			// When every page had been read, for complete_sync()'s age limit.
			'scan_finished_at'    => time(),
		), $finished ), true, true );
		if ( self::stop_pressed() ) {
			self::update_sync_state( array( 'scan_complete_clean' => false ), true );
			TCGiant_Sync_Logger::log( 'Full sync scan: Emergency Stop was pressed as it read its last page, so it stays stopped. Every page was read: Resume Import completes it.' );
			self::release_lock();
			return;
		}

		if ( $state['total_queued'] > 0 || $state['total_processed'] > 0 ) {
			TCGiant_Sync_Logger::log( sprintf(
				'Scan complete. %d found, %d imported inline, %d queued for GetItem across %d pages.',
				$state['total_found'], $state['total_processed'], $state['total_queued'], $state['total_pages']
			) );
		} else {
			TCGiant_Sync_Logger::log( 'Scan complete. No matching items found.' );
		}

		// A full sync that read the whole account and found nothing on the
		// Primary eBay Marketplace, while listings from other sites are being
		// left out, has almost certainly been given the wrong marketplace - and
		// is importing nothing new. Said here, where every page has been read.
		if ( $clean && 'full' === ( $state['sync_mode'] ?? 'full' ) ) {
			TCGiant_Sync_Sites::after_full_scan(
				(int) ( $state['site_primary_seen'] ?? 0 ),
				(int) ( $state['site_other_seen'] ?? 0 ),
				(array) ( $state['site_other_sites'] ?? array() )
			);
		}

		// Every page read: nothing to carry on.
		self::disarm_scan_backstop();
		self::clear_scan_progress();

		// Release the concurrent execution lock.
		self::release_lock();

		// Complete now, unless an import it queued is still waiting: the last
		// of those to run completes it. The position, and the clean-up after
		// a clean scan, come with the completion.
		self::complete_sync( 'scan' );
	}

	/**
	 * Process all items from a single page of eBay listings.
	 *
	 * Called from the page-scanning loop in scan_all_pages(), with the scan's
	 * place: it starts at the listing the place is at, writes the place before
	 * each listing, and stops starting listings once this request has used
	 * what TCGiant_Sync_Runtime::over_budget() allows, or the scan has been
	 * stopped, replaced or taken over (scan_interrupted()). Called without a
	 * place, it works through the whole page and adds its counts at the end,
	 * as it always did.
	 *
	 * @param array      $items       Array of eBay item arrays.
	 * @param int        $page_number Current page number.
	 * @param int        $total_pages Total pages available.
	 * @param array|null $progress    The scan's place, updated here.
	 * @return string '' when the page is done, or why it stopped: what
	 *                over_budget() said, or scan_interrupted()'s answer.
	 */
	private function process_page_items( $items, $page_number, $total_pages, &$progress = null ) {
		$settings = TCGiant_Sync_OAuth::instance()->get_settings();
		$is_custom_filtering = ! empty( $settings['category_ids'] );
		$standard_cats       = ! empty( $settings['import_standard_category_ids'] ) && is_array( $settings['import_standard_category_ids'] ) ? $settings['import_standard_category_ids'] : array();
		$is_filtering        = $is_custom_filtering || ! empty( $standard_cats );

		$valid_custom_ids = $is_custom_filtering ? $this->get_allowed_category_ids() : array();

		$in_scan = is_array( $progress );
		if ( ! $in_scan ) {
			$progress = self::fresh_scan_progress( '' );
		}

		// The page's listings by ItemID, in eBay's order.
		$by_id = array();
		foreach ( $items as $item ) {
			if ( is_array( $item ) && ! empty( $item['ItemID'] ) ) {
				$by_id[ (string) $item['ItemID'] ] = $item;
			}
		}

		// Every listing on the page goes on the list of live listings before
		// a single one is saved - the ones before the scan's place on it as
		// well, and ones that ended while the scan ran. Saving two hundred
		// can take longer than the host allows, and a request killed part way
		// used to leave the page off the list: the pruner then took every
		// listing on it for gone. A page read again adds only what is new on
		// it: the list is rewritten whole each time, and is large.
		$ids_here = array_map( 'strval', array_keys( $by_id ) );
		$known    = $in_scan ? self::scan_page_ids( $progress ) : array();
		$new_here = array_values( array_diff( $ids_here, $known ) );
		self::append_active_ids( $new_here );

		// How many listings new on the page carry this site's push mark in
		// their ApplicationData (3.28.7), at debug level: eBay's call
		// reference says GetSellerList gives it back at ReturnAll, and a
		// shop that has pushed can see here whether it does.
		if ( $new_here ) {
			TCGiant_Sync_Logger::log( sprintf(
				'Full sync page %1$d: %2$d of %3$d listings read carry this site\'s push mark (ApplicationData).',
				$page_number,
				TCGiant_Sync_API::count_push_marks( array_values( array_intersect_key( $by_id, array_flip( $new_here ) ) ) ),
				count( $new_here )
			), 'debug' );
		}

		// And their categories, matched by the filter or not, for the delta
		// (TCGiant_Sync_Category_Memory): written as the batch ends, by
		// scan_all_pages(). Nothing while the shop does not filter.
		//
		// A page read again is noted whole as well (3.30.1, the owner's
		// ruling), but only what this scan has not written already is
		// written: a batch PHP killed before its end lost what the page
		// taught, and the page's listings were never learnt in that scan -
		// and then dropped by after_full_scan() as not seen.
		TCGiant_Sync_Category_Memory::note_page( array_values( array_intersect_key( $by_id, array_flip( $new_here ) ) ) );
		$seen_here = array_values( array_diff( $ids_here, $new_here ) );
		if ( $seen_here ) {
			$scan_began = strtotime( (string) ( self::get_sync_state()['full_started_at'] ?? '' ) );
			TCGiant_Sync_Category_Memory::note_page( array_values( array_intersect_key( $by_id, array_flip( $seen_here ) ) ), false !== $scan_began ? (int) $scan_began : 0 );
		}

		$order = $in_scan ? self::scan_page_order( $progress, $page_number, $ids_here ) : $ids_here;
		$first = $in_scan ? min( (int) ( $progress['next'] ?? 0 ), count( $order ) ) : 0;

		// Debug: log resolved category IDs on the first page.
		if ( $page_number === 1 && $is_filtering && 0 === $first ) {
			TCGiant_Sync_Logger::log( sprintf(
				'Category filter active. Custom IDs: [%s]. Standard IDs: [%s].',
				implode( ', ', $valid_custom_ids ),
				implode( ', ', $standard_cats )
			) );
			if ( ! empty( $items[0] ) ) {
				$sample = $items[0];
				TCGiant_Sync_Logger::log( sprintf(
					'Sample item "%s": PrimaryCat=%s, StoreCat1=%s, StoreCat2=%s',
					$sample['Title'] ?? '?',
					$sample['PrimaryCategory']['CategoryID'] ?? 'n/a',
					$sample['Storefront']['StoreCategoryID'] ?? 'n/a',
					$sample['Storefront']['StoreCategory2ID'] ?? 'n/a'
				) );
			}
		}

		$mapper = TCGiant_Sync_Mapper::instance();
		$license = TCGiant_Sync_Entitlements::instance();

		// Listings on other eBay sites - see TCGiant_Sync_Sites.
		$sites_on = TCGiant_Sync_Sites::primary_only();

		$scan_last   = '';
		$stopped_for = '';
		$since_flush = 0;
		$count       = count( $order );
		// What the request holds with the page read, to judge growth from:
		// see scan_over_budget().
		$page_share  = TCGiant_Sync_Runtime::memory_share();
		// Listings begun of the page this batch has read, and since when.
		$begun_here  = 0;
		$saves_from  = TCGiant_Sync_Runtime::elapsed();

		for ( $i = $first; $i < $count; $i++ ) {
			$item_id = (string) $order[ $i ];

			if ( $in_scan ) {
				// Emergency Stop, a newer scan, another batch: as they happen,
				// not at the end of the page. First, so that a batch whose
				// scan is no longer its own never hands it on.
				if ( null !== self::$scan_batch ) {
					$stopped_for = self::scan_interrupted( $progress );
					if ( '' !== $stopped_for ) {
						$progress['next'] = $i;
						break;
					}
				}

				// Stop starting listings well short of whatever this host
				// allows, and hand the rest to a fresh request - rather than
				// run on until the host kills the request part way through
				// one. Always at least one listing, so every batch moves on.
				if ( self::scan_batch_handled() > 0 ) {
					$stopped_for = self::scan_over_budget( $page_share, (int) ( $progress['cap'] ?? 0 ), $begun_here, (float) ( $progress['save_secs'] ?? 0 ) );
					if ( '' !== $stopped_for ) {
						$progress['next'] = $i;
						break;
					}
				}

				// The totals, every few listings: the screens show them.
				if ( $since_flush >= self::SCAN_FLUSH_EVERY ) {
					self::flush_scan_counts( $progress );
					$since_flush = 0;
				}

				// Before the work, so that if this request dies on this
				// listing the next one knows which, and where to carry on -
				// and, if the host ended it from outside, how far into its
				// request it got (learn_scan_cap()).
				$progress['next']      = $i;
				$progress['in_flight'] = $item_id;
				$progress['ts']        = time();
				$progress['elapsed']   = (int) TCGiant_Sync_Runtime::elapsed();
				// The limit PHP holds this request to, for how long a save of
				// it may run (scan_batch_live()), and what a listing takes.
				$progress['limit']     = (int) TCGiant_Sync_Runtime::effective_time_limit();
				if ( $begun_here > 0 ) {
					$progress['save_secs'] = round( ( TCGiant_Sync_Runtime::elapsed() - $saves_from ) / $begun_here, 2 );
				}
				$begun_here++;
				self::save_scan_progress( $progress );
				if ( null !== self::$scan_batch ) {
					self::$scan_batch['handled']++;
				}
				$since_flush++;
			}

			if ( ! isset( $by_id[ $item_id ] ) ) {
				// Done on an earlier read of this page, and gone from it now.
				continue;
			}
			$item = $by_id[ $item_id ];

			// Each listing its own item: the cache guard measures from its
			// start, and a death names it and its step.
			self::report_cache_guard( $scan_last, 'Full sync' );
			$scan_last = (string) $item_id;
			TCGiant_Sync_Runtime::release_memory();
			TCGiant_Sync_Runtime::context( sprintf( 'eBay item %s (page %d of %s)', $item_id, $page_number, $total_pages > 0 ? (string) $total_pages : 'an unknown number' ) );

			// A listing that has ended since the scan began. It is in eBay's
			// answer because the scan asks for listings ending from then
			// (scan_end_from()). Not saved - as live, its stock would be set
			// from eBay's listed-minus-sold, putting a coin sold on the
			// website back up for sale - nor counted. Its product is settled
			// here, as the delta settles every ended listing. Its ItemID is on
			// the list of live listings above, so this sync's clean-up leaves
			// its product alone.
			if ( ! self::is_live_listing( $item ) ) {
				$existing_id = self::find_live_product_for_item( $item_id );
				// One a push that did not finish made (3.28.7), by the page's
				// own ApplicationData: no call.
				if ( ! $existing_id ) {
					$existing_id = self::link_ended_push( $item );
				}
				if ( $existing_id ) {
					self::settle_ended_listing( $existing_id, $item, (string) $item['SellingStatus']['ListingStatus'], 'Full sync', true );
				}
				continue;
			}

			self::scan_count( $progress, 'found' );
			$progress['add']['title'] = (string) ( $item['Title'] ?? '' );

			// A listing on another eBay site, when the shop imports only its own.
			//
			// After the list of live listings above, on purpose. The ID is on
			// it, so the pruner still counts the listing as live and never
			// trashes a product imported from it before the shop chose this -
			// those keep syncing until the shop removes them, from Stock Review.
			// One whose product exists goes on for the same reason.
			//
			// Every product a listing here is linked to has its site recorded
			// now, whichever site it is on: the category filter below may yet
			// keep it from being saved, and Stock Review finds other sites'
			// products, and counts those not checked yet, by what is recorded.
			// Recorded only on the other sites, a product on the shop's own site
			// outside the filter stayed "not checked yet" for good. And
			// recorded whatever "Import listings from" says (3.34.0): with All
			// eBay sites, a product the category filter keeps from being saved
			// never learnt its site, and Re-send to eBay leaves a listing with
			// none out. Only the leaving out, and its tallies, turn on the
			// setting.
			$item_site    = TCGiant_Sync_Sites::site_of( $item );
			$item_product = 0;
			TCGiant_Sync_Sites::note( $item_site );
			if ( '' !== $item_site ) {
				$item_product = self::find_live_product_for_item( $item_id );
				if ( $sites_on && TCGiant_Sync_Sites::leaves_out( $item_site ) ) {
					self::scan_count( $progress, 'other' );
					$progress['add']['sites'][ $item_site ]   = true;
					$progress['tally']['sites'][ $item_site ] = true;
					if ( ! $item_product ) {
						self::scan_count( $progress, 'other_left' );
						continue;
					}
				} elseif ( $sites_on ) {
					self::scan_count( $progress, 'primary' );
				}
				TCGiant_Sync_Sites::record_site( $item_product, $item_site );
			}

			// Category pre-filter.
			if ( $is_filtering && ! self::category_filter_takes(
				$item['PrimaryCategory']['CategoryID'] ?? '',
				$item['Storefront']['StoreCategoryID'] ?? '',
				$item['Storefront']['StoreCategory2ID'] ?? '',
				$standard_cats,
				$valid_custom_ids,
				$item['PrimaryCategory']['CategoryName'] ?? ''
			) ) {
				continue;
			}

			// License check per item.
			//
			// The free limit caps how many products a store may hold, not
			// whether the ones it already has stay in step with eBay. This
			// stopped the loop outright, so a store that went over stopped
			// syncing altogether — no stock, no prices, no ended listings
			// — while the seller carried on trading from figures that were
			// no longer true. Only listings that would create a new product
			// are held back now. A product found above is not looked up again.
			if ( ! $item_product && ! self::product_exists_for_item( isset( $item['ItemID'] ) ? $item['ItemID'] : '' )
				&& ( self::$limit_reported || ! $license->can_import() ) ) {
				if ( ! self::$limit_reported ) {
					self::$limit_reported = true;
					// Not over an Emergency Stop pressed while the page was
					// being saved.
					if ( ! self::stop_pressed() ) {
						self::update_sync_state( array( 'status' => 'limit_reached' ), true );
					}
					TCGiant_Sync_Logger::log( sprintf(
						'Import limit reached (%d/%d products). New listings will not be imported; products already imported carry on syncing normally.',
						$license->get_active_product_count(),
						$license->get_free_limit()
					), 'warning' );
				}
				// Written down for a move to Pro (3.36.0).
				TCGiant_Sync_Limit_Held::note( isset( $item['ItemID'] ) ? $item['ItemID'] : '' );
				continue;
			}

			// Determine if this item needs a GetItem fallback.
			$has_variations = isset( $item['Variations'] );
			$missing_critical = ! isset( $item['Title'] ) || ! isset( $item['SellingStatus'] );
			// PictureURL, not the PictureDetails container — see fetch_delta_events().
			$missing_specs_or_images = ! isset( $item['ItemSpecifics'] ) || ! isset( $item['PictureDetails']['PictureURL'] );

			$can_inline = ! $missing_critical && ! $missing_specs_or_images;
			if ( $has_variations && $can_inline ) {
				$can_inline = isset( $item['Variations']['Variation'] ) && ! empty( $item['Variations']['Variation'] );
			}

			if ( $can_inline ) {
				try {
					$title = $item['Title'] ?? 'Unknown';
					// GetSellerList at ReturnAll: a full read, a page's - it
					// adds or updates eBay's condition, never takes it off
					// (3.50.0).
					$product_data = $mapper->map_ebay_to_woo( $item, TCGiant_Sync_Mapper::READ_PAGE );
					$product_id = $mapper->save_as_product( $product_data );

					// A relist whose old listing eBay could not be asked
					// about yet: imported on its own, where a rate limit
					// waits and tries again - once, as for any queued import.
					if ( ! $product_id && TCGiant_Sync_Mapper::$last_deferred ) {
						if ( ! self::import_queued( $item_id ) ) {
							$delay = min( (int) ( $progress['tally']['queued'] ?? 0 ), 60 );
							as_schedule_single_action( time() + $delay, 'tcgiant_sync_process_item_import', array( 'item_id' => $item_id ), 'tcgiant_sync_imports' );
							self::scan_count( $progress, 'queued' );
						}
						continue;
					}

					if ( $product_id ) {
						if ( ! empty( $product_data['variations'] ) ) {
							foreach ( $product_data['variations'] as $var ) {
								if ( ! empty( $var['image_url'] ) && ! empty( $var['variation_id'] ) ) {
									$product_data['images'][] = array( $var['image_url'], $var['variation_id'] );
								}
							}
						}

						// Set external eBay image URLs — localized in background.
						if ( ! empty( $product_data['images'] ) ) {
							TCGiant_Sync_Image_Localizer::set_external_images( $product_id, $product_data['images'] );
						}

						self::scan_count( $progress, 'inline' );
						$price_display = ! empty( $product_data['price'] ) ? '$' . $product_data['price'] : 'No price';
						$attr_count = count( $product_data['attributes'] );
						$weight_display = ! empty( $product_data['weight'] ) ? ', ' . $product_data['weight'] . get_option( 'woocommerce_weight_unit', 'lbs' ) : '';
						$var_label = $has_variations ? ' [inline+vars]' : ' [inline]';
						TCGiant_Sync_Logger::log( sprintf(
							'Imported: "%s" -> WC #%d (%s, Qty: %d, %d attrs%s)%s',
							$title, $product_id, $price_display, $product_data['stock_quantity'], $attr_count, $weight_display, $var_label
						), 'success' );
					} elseif ( ! TCGiant_Sync_Mapper::$last_skipped ) {
						self::scan_count( $progress, 'inline_errors' );
						TCGiant_Sync_Logger::error( sprintf( 'Failed to save product for eBay Item: %s [inline]', $item_id ) );
					}
				} catch ( Exception $e ) {
					self::scan_count( $progress, 'inline_errors' );
					TCGiant_Sync_Logger::error( 'Inline import exception for ' . $item_id . ': ' . $e->getMessage() );
				} catch ( Error $e ) {
					self::scan_count( $progress, 'inline_errors' );
					TCGiant_Sync_Logger::error( 'Inline import fatal for ' . $item_id . ': ' . $e->getMessage() );
				}
			} else {
				// Queue for GetItem fallback.
				//
				// Unless its import is already waiting. Resume Import reads again
				// the page it stopped on, and leaves the imports the scan had
				// queued to run, so that page's were queued a second time.
				if ( self::import_queued( $item_id ) ) {
					continue;
				}
				$delay = min( (int) ( $progress['tally']['queued'] ?? 0 ), 60 );
				as_schedule_single_action( time() + $delay, 'tcgiant_sync_process_item_import', array( 'item_id' => $item_id ), 'tcgiant_sync_imports' );
				self::scan_count( $progress, 'queued' );
			}
		}
		self::report_cache_guard( $scan_last, 'Full sync' );
		TCGiant_Sync_Runtime::context( sprintf( 'page %d of %s', $page_number, $total_pages > 0 ? (string) $total_pages : 'an unknown number' ) );

		// Stopped part way: the place says where; whoever carries on writes.
		if ( '' !== $stopped_for ) {
			return $stopped_for;
		}

		// The page is done. Called on its own, its counts go straight into
		// the totals, as they always did.
		if ( $in_scan ) {
			$progress['next']      = $count;
			$progress['in_flight'] = '';
			$progress['ts']        = time();
			self::flush_scan_counts( $progress );
		} else {
			self::apply_scan_counts( (array) $progress['add'] );
		}

		// Log summary.
		$tally = (array) $progress['tally'];
		if ( $page_number <= $total_pages ) {
			$inline        = (int) ( $tally['inline'] ?? 0 );
			$queued        = (int) ( $tally['queued'] ?? 0 );
			$other_left    = (int) ( $tally['other_left'] ?? 0 );
			$matched_label = $is_filtering ? sprintf( ', %d matched filter', $inline + $queued ) : '';
			$inline_label  = $inline > 0 ? sprintf( ', %d imported inline', $inline ) : '';
			$queued_label  = $queued > 0 ? sprintf( ', %d queued for GetItem', $queued ) : '';
			$filter_label  = $other_left > 0 ? sprintf( ', %d on other eBay sites left out', $other_left ) : '';
			TCGiant_Sync_Logger::log( sprintf(
				'Page %d/%d: Scanned %d items%s%s%s%s.',
				$page_number, $total_pages, (int) ( $tally['found'] ?? 0 ), $matched_label, $inline_label, $queued_label, $filter_label
			) );
		}

		if ( ! $in_scan ) {
			$progress = null;
			return '';
		}

		// On to the next page.
		$progress['page']  = $page_number + 1;
		$progress['next']  = 0;
		$progress['tally'] = array();
		self::save_scan_progress( $progress );

		return '';
	}



	/**
	 * Whether a row the free limit held back on the delta is one to import on
	 * a move to Pro (3.36.0, TCGiant_Sync_Limit_Held). The delta holds a row
	 * back before its category filter, so the filter is asked here, at no
	 * call: by the categories the row has, else by what the category memory
	 * learnt of it. One the filter does not take, or that neither says, is
	 * not written down - the import it would be replayed through does not
	 * filter, and the next full sync judges it.
	 *
	 * @param array    $row              The delta's row.
	 * @param bool     $is_filtering     Whether any category filter is set.
	 * @param string[] $standard_cats    "eBay Standard Categories to Import".
	 * @param string[] $valid_custom_ids get_allowed_category_ids().
	 * @return bool
	 */
	private static function limit_hold_kept( array $row, $is_filtering, array $standard_cats, array $valid_custom_ids ) {
		if ( ! $is_filtering ) {
			return true;
		}

		$primary = (string) ( $row['PrimaryCategory']['CategoryID'] ?? '' );
		$store1  = (string) ( $row['Storefront']['StoreCategoryID'] ?? '' );
		$store2  = (string) ( $row['Storefront']['StoreCategory2ID'] ?? '' );

		if ( '' === $primary && '' === $store1 && '' === $store2 ) {
			$item_id = (string) ( $row['ItemID'] ?? '' );
			$known   = TCGiant_Sync_Category_Memory::recall( array( $item_id ) );
			$known   = $known[ $item_id ] ?? null;
			if ( null === $known ) {
				return false;
			}
			return self::category_filter_takes( $known[0], $known[1], $known[2], $standard_cats, $valid_custom_ids );
		}

		return self::category_filter_takes( $primary, $store1, $store2, $standard_cats, $valid_custom_ids, $row['PrimaryCategory']['CategoryName'] ?? '' );
	}

	/**
	 * Whether the category filter takes a listing with these categories.
	 *
	 * The one test, for the full sync, the delta, and the delta's reading of
	 * TCGiant_Sync_Category_Memory, so the three can never judge a listing
	 * differently. A standard category must be the primary category; a custom
	 * one may be the primary category or either store category.
	 *
	 * Or, for a ticked coin parent (3.28.5), under which eBay files no
	 * listing, the primary category one of its subcategories: by eBay's path
	 * for it when the answer has one, or by what the category memory learnt
	 * of that category (TCGiant_Sync_Category_Memory::coin_parent()).
	 *
	 * @param mixed    $primary_cat      PrimaryCategory.CategoryID.
	 * @param mixed    $store_cat1       Storefront.StoreCategoryID.
	 * @param mixed    $store_cat2       Storefront.StoreCategory2ID.
	 * @param string[] $standard_cats    "eBay Standard Categories to Import".
	 * @param string[] $valid_custom_ids get_allowed_category_ids().
	 * @param mixed    $primary_path     PrimaryCategory.CategoryName, eBay's path, if in hand.
	 * @return bool
	 */
	private static function category_filter_takes( $primary_cat, $store_cat1, $store_cat2, $standard_cats, $valid_custom_ids, $primary_path = '' ) {
		if ( in_array( (string) $primary_cat, $standard_cats, true )
			|| in_array( (string) $primary_cat, $valid_custom_ids, true )
			|| in_array( (string) $store_cat1, $valid_custom_ids, true )
			|| in_array( (string) $store_cat2, $valid_custom_ids, true ) ) {
			return true;
		}

		$parents = array_intersect( array_map( 'strval', (array) $standard_cats ), array_map( 'strval', array_keys( TCGiant_Sync_Catalog::COIN_PARENT_CATEGORIES ) ) );

		return $parents && in_array( TCGiant_Sync_Category_Memory::coin_parent( $primary_cat, $primary_path ), $parents, true );
	}

	/**
	 * Resolves User Category String Settings into eBay Category IDs.
	 */
	private function get_allowed_category_ids() {
		$settings = TCGiant_Sync_OAuth::instance()->get_settings();
		$raw_category_setting = $settings['category_ids'] ?? '';
		
		$transient_key = 'tcgiant_sync_cats_' . md5( $raw_category_setting );
		$valid_ids = get_transient( $transient_key );
		if ( false !== $valid_ids ) {
			return $valid_ids;
		}

		$allowed_strings = ! empty( $raw_category_setting ) ? explode( ',', $raw_category_setting ) : array();
		
		if ( empty( $allowed_strings ) ) {
			return array();
		}

		$allowed_strings = array_map( 'strtolower', array_map( 'trim', $allowed_strings ) );
		$valid_ids = array();

		// Hard global numeric IDs.
		foreach ( $allowed_strings as $str ) {
			if ( is_numeric( $str ) ) {
				$valid_ids[] = (string) $str;
			}
		}

		// Every entry a number: a failed read loses no id, so no minute's retry
		// (below). The tree is still read: the Settings screen stores names, and
		// a number can be one, a year, say.
		$numbers = count( $valid_ids ) === count( $allowed_strings );

		// The shop's categories, from the one cached read of them (3.33.0).
		$tree = TCGiant_Sync_Shop_Categories::tree();
		foreach ( $tree['categories'] as $row ) {
			$name = strtolower( trim( $row['name'] ) );
			if ( $name && in_array( $name, $allowed_strings, true ) ) {
				$valid_ids[] = (string) $row['id'];
			}
		}

		$valid_ids = array_unique( $valid_ids );

		// Only briefly when the names could not be read: it is an allow-list,
		// and a read that failed would otherwise hold back listings the shop
		// wants for an hour. An hour for a filter of numbers (fix round 2), or
		// an account with no Store would ask GetStore on every sync run.
		set_transient( $transient_key, $valid_ids, $numbers || TCGiant_Sync_Shop_Categories::usable( $tree ) ? 3600 : 60 );
		return $valid_ids;
	}

	/**
	 * What a Full Sync's start does for the filter by shop category: the ids it
	 * resolved are dropped, and, when it names categories, eBay is read afresh
	 * (3.33.0 fix round 1), as a Full Sync always did: the tree may be an hour
	 * old, and a category just added on eBay would be missing from it.
	 *
	 * @param array $settings The shop's settings.
	 */
	public static function refresh_category_filter( array $settings ) {
		$filter = (string) ( $settings['category_ids'] ?? '' );
		if ( '' === $filter ) {
			return;
		}

		delete_transient( 'tcgiant_sync_cats_' . md5( $filter ) );

		foreach ( explode( ',', $filter ) as $entry ) {
			if ( ! is_numeric( trim( $entry ) ) ) {
				TCGiant_Sync_Shop_Categories::tree( true );
				return;
			}
		}
	}

	/**
	 * The live (non-trashed) product linked to an eBay listing, if any.
	 *
	 * @param string $item_id eBay ItemID.
	 * @return int Product ID, or 0.
	 */
	public static function find_live_product_for_item( $item_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT pm.post_id FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
			 WHERE pm.meta_key = '_ebay_item_id' AND pm.meta_value = %s
			   AND p.post_status != 'trash'
			 LIMIT 1",
			(string) $item_id
		) );
	}

	/**
	 * Any product linked to an eBay listing, the trash included.
	 *
	 * A product in the trash for a listing was deleted on purpose, so it still
	 * answers "this listing has a product": nothing may move another product on
	 * to that listing, or bring it back.
	 *
	 * @param string $item_id eBay ItemID.
	 * @return int Product ID, or 0.
	 */
	public static function find_any_product_for_item( $item_id ) {
		global $wpdb;

		if ( '' === (string) $item_id ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT pm.post_id FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
			 WHERE pm.meta_key = '_ebay_item_id' AND pm.meta_value = %s
			   AND p.post_type = 'product'
			 LIMIT 1",
			(string) $item_id
		) );
	}

	/**
	 * Only for a product whose latest push began within this many days is an
	 * ended listing read on that chance (3.28.7): the next sync reads a
	 * listing a dead push made within hours, live or ended. A product left
	 * saying its push did not finish would otherwise keep those reads going
	 * for good.
	 */
	const PUSH_MARK_DAYS = 7;

	/**
	 * At most this many ended listings older than the relist check's day are
	 * read in one request on the chance a push that did not finish made them
	 * (3.28.7, unfinished_push_could_have_made()).
	 */
	const PUSH_MARK_READS = 10;

	/**
	 * The earliest time a push of one of our products began that is still
	 * under way or did not finish, or 0: read once a request.
	 *
	 * @var int|null
	 */
	private static $push_since = null;

	/**
	 * Ended listings read this request on that chance.
	 *
	 * @var int
	 */
	private static $mark_reads = 0;

	/**
	 * An ended listing no product holds, which a push of one of our products
	 * made and did not live to save (3.28.7): linked to that product, as the
	 * push would have linked it, so that the caller settles it through the
	 * product and eBay's sales of it reach its stock - once: the link takes
	 * them off (TCGiant_Sync_Mapper::link_stock()), and the settle only lowers
	 * the stock to what eBay has left. The same rules as the import's link
	 * (TCGiant_Sync_Mapper::link_by_mark()). Only from an answer that carries
	 * ApplicationData - GetItem's, a GetSellerList page's - so it asks eBay
	 * nothing itself.
	 *
	 * @param array $ebay_item eBay's answer for the listing.
	 * @return int The product linked, or 0.
	 */
	private static function link_ended_push( array $ebay_item ) {
		if ( empty( $ebay_item['ApplicationData'] ) ) {
			return 0;
		}

		TCGiant_Sync_Runtime::stage( 'linking an ended listing a push made' );

		return (int) TCGiant_Sync_Mapper::instance()->link_by_mark( $ebay_item );
	}

	/**
	 * Whether to read, on the chance an unfinished push made it, an ended
	 * listing no product holds that started more than a day before the
	 * changes being read - which the relist check leaves unread (3.28.7).
	 *
	 * A listing such a push made and that ended before any sync saw it is
	 * found only from eBay's answer for it: GetSellerEvents carries no
	 * ApplicationData. The relist check already reads every such listing that
	 * started within a day of the changes, so the common case costs nothing
	 * more. This is for the rest - the sync behind, or a listing it met live
	 * and could not link then - and it costs nothing in normal running:
	 *
	 * - only while some product says a push of it is under way or did not
	 *   finish, with the time that push began (_ebay_push_attempt, written by
	 *   TCGiant_Sync_Exporter::process_single_push()), when the latest push
	 *   of it began within the last PUSH_MARK_DAYS - one query a request;
	 * - only for a listing that started no earlier than
	 *   TCGiant_Sync_API::PUSH_MARK_SLACK before the earliest such push, as
	 *   the link itself (TCGiant_Sync_Mapper::link_unfinished_push());
	 * - at most PUSH_MARK_READS a request - a PHP request, which may run
	 *   one sync's changes or several; rows past it are not read, and are
	 *   not read later either: a finished window is not read again;
	 * - never on a copy of the site (TCGiant_Sync_Environment): a copy's
	 *   key is not the live shop's, so no listing the live shop pushed is
	 *   ever its own, and it makes none of its own.
	 *
	 * @param int $started The listing's StartTime, Unix seconds.
	 * @return bool
	 */
	private static function unfinished_push_could_have_made( $started ) {
		if ( ! class_exists( 'TCGiant_Sync_Environment', false ) || '' !== TCGiant_Sync_Environment::reason() ) {
			return false;
		}

		$since = self::unfinished_push_since();
		if ( $since <= 0 || (int) $started < $since - TCGiant_Sync_API::PUSH_MARK_SLACK || self::$mark_reads >= self::PUSH_MARK_READS ) {
			return false;
		}

		self::$mark_reads++;
		return true;
	}

	/**
	 * The earliest time a push began, of the products that say they are
	 * still pushing or that their push did not finish and whose latest push
	 * began within the last PUSH_MARK_DAYS, or 0 when none does (3.28.7).
	 *
	 * The earliest unfinished push of a product (_ebay_push_attempt), which
	 * any listing its pushes since may have made started after; the latest
	 * (_ebay_push_attempt_last, or the earliest where there is none) for the
	 * week, so that a product pushed again a week after its first push died
	 * is read for while its new push is recent.
	 *
	 * @return int
	 */
	private static function unfinished_push_since() {
		if ( null === self::$push_since ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			self::$push_since = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT MIN( CAST( a.meta_value AS UNSIGNED ) ) FROM {$wpdb->postmeta} s
				 INNER JOIN {$wpdb->postmeta} a ON a.post_id = s.post_id AND a.meta_key = '_ebay_push_attempt'
				 LEFT JOIN {$wpdb->postmeta} l ON l.post_id = s.post_id AND l.meta_key = '_ebay_push_attempt_last'
				 WHERE s.meta_key = '_ebay_export_status' AND s.meta_value IN ( 'pushing', 'failed' )
				   AND CAST( COALESCE( l.meta_value, a.meta_value ) AS UNSIGNED ) >= %d",
				time() - self::PUSH_MARK_DAYS * DAY_IN_SECONDS
			) );
		}

		return self::$push_since;
	}

	/**
	 * Note a sale order sync took off a product no listing points to, by the
	 * listing that sold (3.28.7): only for a product that says a push of it is
	 * under way or did not finish, which an import may yet link to that very
	 * listing (TCGiant_Sync_Mapper::link_unfinished_push()). Its stock then
	 * has those sales in it already, and the link does not take them off
	 * again. Nothing is kept for any other product.
	 *
	 * @param int    $product_id The product whose stock came down.
	 * @param string $item_id    The listing that sold.
	 * @param int    $quantity   How many.
	 */
	private static function note_unlinked_sale( $product_id, $item_id, $quantity ) {
		if ( '' === (string) $item_id || ! in_array( (string) get_post_meta( $product_id, '_ebay_export_status', true ), array( 'pushing', 'failed' ), true ) ) {
			return;
		}

		$taken = get_post_meta( $product_id, '_ebay_unlinked_sold', true );
		$taken = is_array( $taken ) ? $taken : array();

		$taken[ (string) $item_id ] = (int) ( $taken[ (string) $item_id ] ?? 0 ) + max( 0, (int) $quantity );
		update_post_meta( $product_id, '_ebay_unlinked_sold', $taken );
	}

	/**
	 * Move a product on to an ended listing the sync never saw live, when that
	 * listing is a relist of the one the product follows.
	 *
	 * A coin relisted on eBay and sold before the next delta sync is only ever
	 * seen ended. No product follows the new listing, so it used to be passed
	 * over - and the product following the old listing stayed in stock for a
	 * coin eBay had already sold.
	 *
	 * Costs at most one GetItem, and only for an ended listing nothing follows
	 * that started no more than a day before the changes being read. One that
	 * started earlier than that cannot be a relist made since the last sync,
	 * and is left alone, as before - unless eBay's row itself names the
	 * listing it was relisted from, which it is not documented to do.
	 *
	 * @param array  $ebay_item The listing. Replaced with eBay's whole answer
	 *                          when one is fetched, so nothing asks again.
	 * @param string $since     Start of the changes being read, or '' when
	 *                          $ebay_item is already eBay's whole answer.
	 * @param string $source    For the log.
	 * @param int    $asked     Counts the GetItem, when one is made.
	 * @param mixed  $read_error Set to the failed call when eBay could not
	 *                           be read - this listing, or the one it was
	 *                           relisted from - for a reason that may pass;
	 *                           null otherwise.
	 * @param string $read_item  Set to the listing that could not be read.
	 * @return int The product now following the listing, or 0.
	 */
	private static function adopt_unseen_relist( array &$ebay_item, $since, $source, &$asked, &$read_error = null, &$read_item = '' ) {
		$read_error = null;
		$read_item  = '';
		$item_id    = (string) ( $ebay_item['ItemID'] ?? '' );

		if ( '' === $item_id || self::find_any_product_for_item( $item_id ) ) {
			return 0;
		}

		if ( '' !== (string) $since ) {
			// eBay's list of changes does not say what a listing was relisted
			// from, so only the start time can rule one out without asking.
			$started = $ebay_item['ListingDetails']['StartTime'] ?? '';
			$started = is_scalar( $started ) ? strtotime( (string) $started ) : false;
			$from    = strtotime( (string) $since );

			// Unless a push of one of our products that did not finish could
			// have made it (3.28.7): see unfinished_push_could_have_made().
			if ( empty( $ebay_item['RelistParentID'] ) && $started && $from && $started < $from - DAY_IN_SECONDS
				&& ! self::unfinished_push_could_have_made( $started ) ) {
				return 0;
			}

			$asked++;
			TCGiant_Sync_Runtime::stage( 'asking eBay whether the ended listing is a relist (GetItem)' );
			$detail = TCGiant_Sync_API::instance()->get_item( $item_id );

			if ( is_wp_error( $detail ) || empty( $detail['Item'] ) ) {
				if ( self::is_passing_read_failure( $detail ) ) {
					$read_error = $detail;
					$read_item  = $item_id;
				}
				return 0;
			}

			$ebay_item = $detail['Item'];
			TCGiant_Sync_Category_Memory::note( $ebay_item );
		}

		if ( empty( $ebay_item['RelistParentID'] ) ) {
			return 0;
		}

		$mapper  = TCGiant_Sync_Mapper::instance();
		TCGiant_Sync_Runtime::stage( 'moving a product on to it from the listing it was relisted from' );
		$adopted = (int) $mapper->adopt_relist( $ebay_item, $source );

		if ( ! $adopted && self::is_passing_read_failure( $mapper->relist_parent_error ) ) {
			$read_error = $mapper->relist_parent_error;
			$read_item  = (string) $ebay_item['RelistParentID'];
		}

		return $adopted;
	}

	/**
	 * Record that a product's eBay listing is over, settle its stock, and decide
	 * whether the product should still be here.
	 *
	 * Shared by the delta sync and the per-listing stock check, so the two can
	 * never disagree about what an ended listing means.
	 *
	 * Products are never CREATED for ended listings - a sale is a modification,
	 * so the items most likely to arrive here are the ones that just sold, and
	 * importing them looked like deleted products rising from the dead. Only an
	 * existing product is brought up to date.
	 *
	 * A listing with one of something ends the moment it sells, so this - not
	 * the ordinary import - is where a sale of a single item is seen. eBay's own
	 * figures decide: sold out leaves nothing, a listing ended by hand still
	 * reports what went unsold. And they can only lower WooCommerce's stock, never
	 * raise it - see apply_ended_listing_stock().
	 *
	 * @param int    $existing_id    Product linked to the listing.
	 * @param array  $ebay_item      The listing as eBay sent it.
	 * @param string $listing_status eBay's ListingStatus.
	 * @param string $source         Prefix for the log lines.
	 * @param bool   $from_row       $ebay_item is a row of eBay's list of
	 *                               changes (the delta) or of the full sync's
	 *                               pages, not GetItem's answer: neither
	 *                               carries why a listing ended (3.46.0 fix
	 *                               round 1).
	 * @return bool Whether a GetItem call was needed for the figures.
	 */
	private static function settle_ended_listing( $existing_id, array $ebay_item, $listing_status, $source, $from_row = false ) {
		TCGiant_Sync_Runtime::stage( 'settling the ended listing\'s stock' );

		$existing_id = (int) $existing_id;
		$item_id     = (string) ( $ebay_item['ItemID'] ?? '' );
		$used_get    = false;
		$read_error  = null;

		update_post_meta( $existing_id, '_ebay_listing_status', 'Ended' );
		if ( ! empty( $ebay_item['ListingDetails']['EndTime'] ) ) {
			update_post_meta( $existing_id, '_ebay_end_time', $ebay_item['ListingDetails']['EndTime'] );
		}

		// Over on eBay: a website sale whose push never got there can no
		// longer sell twice, so imports need not be held back for it.
		TCGiant_Sync_Inventory::forget_unsent_sale( $existing_id );

		// Its type, from the answer in hand, for the listing it is about.
		TCGiant_Sync_Inventory::note_listing_type( $existing_id, $item_id, $ebay_item['ListingType'] ?? '' );

		// Its site too, when eBay said. An ended listing is settled here and
		// never saved again, so this is the only place a product whose listing
		// ended before 3.27.5 learns where it was listed - and Stock Review's
		// list of other sites' products is drawn from that.
		TCGiant_Sync_Sites::record_site( $existing_id, TCGiant_Sync_Sites::site_of( $ebay_item ) );

		// Recorded on the way past even though the listing is over: a seller
		// rotating unsold stock wants to know how long the last attempt ran.
		if ( ! empty( $ebay_item['ListingDetails']['StartTime'] ) ) {
			update_post_meta( $existing_id, '_ebay_start_time', $ebay_item['ListingDetails']['StartTime'] );
		}

		// This listing's ending is already in the stock - settled by the sale
		// check, or when the plugin ended it at 0. Whatever the product holds
		// now was entered since, and applying the old figures again would wipe
		// a restock.
		// A variable product's variations are settled on their own: the
		// listing's figures can be in the parent while a variation still holds
		// a unit eBay sold - as every settle before 3.28.0 left it.
		$product     = wc_get_product( $existing_id );
		$is_variable = $product && $product->is_type( 'variable' );
		$whole_done  = TCGiant_Sync_Inventory::listing_already_settled( $existing_id, $item_id );
		$vars_done   = ! $is_variable || TCGiant_Sync_Inventory::variations_already_settled( $existing_id, $item_id );

		if ( $whole_done && $vars_done ) {
			TCGiant_Sync_Logger::log( sprintf(
				'%s: eBay item %s is %s — WC #%d marked ended; its sales were already in the stock, so the stock is left as it is.',
				$source, $item_id, $listing_status, $existing_id
			) );
			return false;
		}

		$listed = $ebay_item['Quantity'] ?? null;
		$sold   = $ebay_item['SellingStatus']['QuantitySold'] ?? null;

		// The events feed is often partial, and never carries a variation's
		// figures. Ask for the item outright rather than guess at a quantity.
		$for_figures = null === $listed || null === $sold || ( $is_variable && ! $vars_done && empty( $ebay_item['Variations']['Variation'] ) );

		// Nor why it ended: only GetItem's answer says the seller ended it.
		// With "When you end a listing on eBay, set its website stock to 0?"
		// Yes, a row that may be the seller's end of a listing this product
		// still holds stock for is read once (3.46.0 fix round 1) - see
		// TCGiant_Sync_Inventory::end_zero_ask_reason(). With No, never.
		$for_reason = ! $for_figures && $from_row && self::end_zero_asks( $existing_id, $ebay_item );

		if ( $for_figures || $for_reason ) {
			$ended_detail = TCGiant_Sync_API::instance()->get_item( $item_id );
			if ( ! is_wp_error( $ended_detail ) && isset( $ended_detail['Item'] ) && is_array( $ended_detail['Item'] ) ) {
				$used_get  = true;
				$ebay_item = $ended_detail['Item'] + array( 'ItemID' => $item_id );
				TCGiant_Sync_Category_Memory::note( $ebay_item );
				$listed    = $ebay_item['Quantity'] ?? null;
				$sold      = $ebay_item['SellingStatus']['QuantitySold'] ?? null;
			} elseif ( $for_reason ) {
				// Refused or failed: settled from the row, as before, with no
				// reason - so the stock is left. Never asked again.
				TCGiant_Sync_Logger::warning( sprintf(
					'%s: eBay item %s is %s — eBay could not be asked why it ended (%s), so the website stock of WC #%d was left as it is: "When you end a listing on eBay, set its website stock to 0?" acts only on eBay\'s word that you ended it.',
					$source,
					$item_id,
					$listing_status,
					is_wp_error( $ended_detail ) ? $ended_detail->get_error_message() : 'eBay returned nothing',
					$existing_id
				) );
			} elseif ( is_wp_error( $ended_detail ) ) {
				$read_error = $ended_detail;
			}
		}

		// Each variation from its own figures, before the parent: a variation
		// keeps its own stock, and WooCommerce sells it whatever the parent says.
		if ( $is_variable && ! $vars_done
			&& null === TCGiant_Sync_Inventory::settle_variations( $existing_id, $ebay_item, $source ) ) {
			if ( null !== $read_error ) {
				// Out of calls, no token, a timeout: the delta stops here and
				// comes back to it - nothing else settles an ended listing's
				// variations once it is passed.
				if ( self::is_passing_read_failure( $read_error ) ) {
					self::$ended_read_error = $read_error;
				}
				TCGiant_Sync_Logger::warning( sprintf(
					'%s: eBay item %s is %s — its variations could not be read from eBay (%s), so the variations of WC #%d are not settled yet.',
					$source, $item_id, $listing_status, $read_error->get_error_message(), $existing_id
				) );
			} else {
				TCGiant_Sync_Logger::warning( sprintf(
					'%s: eBay item %s is %s — eBay did not report its variations, so the variations of WC #%d were not settled.',
					$source, $item_id, $listing_status, $existing_id
				) );
			}
		}

		// The parent was settled already - by 3.27, before its variations were.
		if ( $whole_done ) {
			return $used_get;
		}

		$remaining = TCGiant_Sync_Inventory::apply_ended_listing_stock( (int) $existing_id, $listed, $sold, $ebay_item );

		if ( null === $remaining ) {
			TCGiant_Sync_Logger::log( sprintf(
				'%s: eBay item %s is %s — marked WC #%d as ended. Its stock could not be settled, so it is unchanged; the preceding line says why.',
				$source, $item_id, $listing_status, $existing_id
			), 'warning' );
			return $used_get;
		}

		// Settle the stock first and decide afterwards whether the product should
		// still be here at all. In that order, because a removal that is refused
		// must still leave the quantity correct.
		if ( TCGiant_Sync_Inventory::maybe_remove_sold_out( (int) $existing_id, $listed, $sold ) ) {
			TCGiant_Sync_Logger::log( sprintf(
				'%s: eBay item %s sold out — WC #%d moved to the trash (%d listed, %d sold).',
				$source, $item_id, $existing_id, (int) $listed, (int) $sold
			) );
			return $used_get;
		}

		TCGiant_Sync_Logger::log( sprintf(
			'%s: eBay item %s is %s — WC #%d marked ended, stock now %d (eBay: %d listed, %d sold).',
			$source, $item_id, $listing_status, $existing_id, $remaining, (int) $listed, (int) $sold
		) );

		return $used_get;
	}

	/**
	 * Whether a row of eBay's list of changes, or of the full sync's pages,
	 * for an ended listing is to be read with GetItem for eBay's reason it
	 * ended (3.46.0 fix round 1): only with "When you end a listing on eBay,
	 * set its website stock to 0?" Yes - its key, end_zeroes_stock
	 * (TCGiant_Sync_Inventory::END_ZERO_SETTING), read here first, so with
	 * No nothing else is asked - and as
	 * TCGiant_Sync_Inventory::end_zero_ask_reason() decides.
	 *
	 * @param int   $product_id Product linked to the listing.
	 * @param array $row        The row.
	 * @return bool
	 */
	private static function end_zero_asks( $product_id, array $row ) {
		$settings = get_option( 'tcgiant_sync_ebay_settings', array() );
		$on       = is_array( $settings ) ? ( $settings['end_zeroes_stock'] ?? '' ) : '';

		return is_scalar( $on ) && '1' === (string) $on && TCGiant_Sync_Inventory::end_zero_ask_reason( $product_id, $row );
	}

	/**
	 * Settle an ended listing from an answer the caller already holds.
	 *
	 * For the stock push, which reads the listing with GetItem before it
	 * sends anything and finds it over: it goes through the same settle as
	 * the delta and the sale check - only lowering stock, short-circuited
	 * when already settled, variations one by one, sold-out removal - and a
	 * second GetItem is not spent asking again.
	 *
	 * @param int    $product_id Product linked to the listing.
	 * @param array  $item       GetItem's Item.
	 * @param string $source     For the log.
	 * @return void
	 */
	public static function settle_ended_from_item( $product_id, array $item, $source ) {
		$status = TCGiant_Sync_API::scalar_value( $item['SellingStatus']['ListingStatus'] ?? '' );

		self::settle_ended_listing( (int) $product_id, $item, '' !== $status ? $status : 'Completed', (string) $source );
	}

	/**
	 * Queue a stock check for one eBay listing, unless one is already waiting.
	 *
	 * Waiting means pending, not running (3.28.0 fix round 3).
	 * as_next_scheduled_action() counts a running check too, so a sale seen
	 * while its listing's check was running - its GetItem already answered,
	 * without that sale - was refused, and its order line marked processed:
	 * the sale never reached the website. That was so since 3.27.
	 *
	 * @param string $item_id eBay ItemID.
	 * @return bool Whether one was queued.
	 */
	public static function queue_settle( $item_id ) {
		$item_id = (string) $item_id;

		if ( '' === $item_id || ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}

		if ( function_exists( 'as_get_scheduled_actions' ) ) {
			$waiting = as_get_scheduled_actions( array(
				'hook'     => 'tcgiant_sync_settle_item',
				'args'     => array( $item_id ),
				'group'    => self::GROUP_SETTLE,
				'status'   => 'pending',
				'per_page' => 1,
			), 'ids' );

			if ( ! empty( $waiting ) ) {
				return false;
			}
		} elseif ( function_exists( 'as_next_scheduled_action' )
			&& false !== as_next_scheduled_action( 'tcgiant_sync_settle_item', array( $item_id ), self::GROUP_SETTLE ) ) {
			return false;
		}

		as_enqueue_async_action( 'tcgiant_sync_settle_item', array( $item_id ), self::GROUP_SETTLE );

		return true;
	}

	/**
	 * A queued stock check, as Action Scheduler runs it.
	 *
	 * A later try whose listing a check read eBay for after the last failed
	 * check that relies on this try ends here, quietly: that read had eBay's
	 * figures after every sale this try is for, and asking again would only
	 * spend a call. See settle_chain_answered().
	 *
	 * @param string $item_id eBay ItemID.
	 * @param int    $try     Which try this is. One queued by queue_settle(),
	 *                        or by 3.27, carries none: a first check.
	 */
	public function settle_queued( $item_id, $try = 0 ) {
		$try = (int) $try;

		if ( $try > 0 && self::settle_chain_answered( (string) $item_id ) ) {
			return;
		}

		$this->settle_item( $item_id, 'Sale check', null, $try );
	}

	/**
	 * Where the stock checks being tried again have got to, by ItemID: since
	 * (when the chain began), out (days waited for the day's calls to start
	 * again), out_day (the UTC day the last of those waited for) and
	 * answered (when a first check of the listing sent the read eBay
	 * answered, while the chain was waiting).
	 *
	 * Every failed check rewrites the option whole, so two at once can lose
	 * one's change, or put back an older copy of another listing's chain.
	 * Neither can end a try quietly that is still needed: a chain lost runs
	 * its try, which starts the chain again if it fails, and the join that
	 * decides a quiet end has a row of its own (SETTLE_JOINED_PREFIX).
	 *
	 * @return array
	 */
	private static function settle_chains() {
		$chains = get_option( self::SETTLE_CHAINS_OPTION, array() );

		return is_array( $chains ) ? $chains : array();
	}

	/**
	 * Write the chains, forgetting any over SETTLE_ORPHAN_DAYS old with no try
	 * waiting. A chain whose try waits stays until that try ends it, however
	 * old: forgetting it would start it again, past its three days.
	 *
	 * @param array $chains By ItemID.
	 */
	private static function save_settle_chains( array $chains ) {
		$oldest = time() - self::SETTLE_ORPHAN_DAYS * DAY_IN_SECONDS;

		foreach ( $chains as $id => $chain ) {
			if ( (int) ( $chain['since'] ?? 0 ) < $oldest && ! self::settle_check_waiting( (string) $id ) ) {
				unset( $chains[ $id ] );
				self::forget_settle_join( (string) $id );
			}
		}

		if ( empty( $chains ) ) {
			delete_option( self::SETTLE_CHAINS_OPTION );
			return;
		}

		update_option( self::SETTLE_CHAINS_OPTION, $chains, false );
	}

	/**
	 * A failed check of this listing that relies on its chain's waiting try:
	 * the one that starts the chain, or one that finds the try waiting and
	 * so queues nothing of its own. Kept as the latest such time.
	 *
	 * Written in one statement that keeps the later of the two times, so two
	 * checks of the listing failing at once cannot leave the earlier: read
	 * and then written, the slower one wrote its time over the other's
	 * (fix round 3). GREATEST() with the time given twice, rather than
	 * VALUES(), which MySQL 8.0.20+ deprecates, and the row alias, which
	 * MariaDB lacks: the same statement on MySQL 5.7, 8 and MariaDB. The row
	 * is read and written past the options cache, as the call counter's is;
	 * the cache's entry for it is dropped after, for anything that reads it
	 * with get_option().
	 *
	 * @param string $item_id eBay ItemID.
	 */
	private static function note_settle_join( $item_id ) {
		global $wpdb;

		$name = self::SETTLE_JOINED_PREFIX . $item_id;
		$now  = time();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %d, 'no' )
			 ON DUPLICATE KEY UPDATE option_value = GREATEST( option_value + 0, %d )",
			$name,
			$now,
			$now
		) );

		wp_cache_delete( $name, 'options' );
	}

	/**
	 * When the last failed check that relies on the listing's waiting try
	 * was noted (note_settle_join()), read from the table; null for none.
	 *
	 * @param string $item_id eBay ItemID.
	 * @return int|null
	 */
	private static function settle_join( $item_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$joined = $wpdb->get_var( $wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
			self::SETTLE_JOINED_PREFIX . $item_id
		) );

		return null === $joined ? null : (int) $joined;
	}

	/**
	 * The chain is over: its join is no longer needed.
	 *
	 * @param string $item_id eBay ItemID.
	 */
	private static function forget_settle_join( $item_id ) {
		global $wpdb;

		$name = self::SETTLE_JOINED_PREFIX . $item_id;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $name ) );

		wp_cache_delete( $name, 'options' );
	}

	/**
	 * Whether a waiting try of this listing can end without asking eBay: a
	 * first check sent a read eBay answered after the last failed check that
	 * relies on the try (note_settle_join()). Then the chain is over.
	 *
	 * A failed check that finds the try waiting queues nothing of its own and
	 * relies on it, so a read before that check - however recent - is not
	 * enough: the sale it was for may have come after the read. With no join
	 * noted, it always asks.
	 *
	 * @param string $item_id eBay ItemID.
	 * @return bool
	 */
	private static function settle_chain_answered( $item_id ) {
		$chains = self::settle_chains();
		$chain  = $chains[ $item_id ] ?? null;
		$joined = self::settle_join( $item_id );

		if ( ! is_array( $chain ) || empty( $chain['answered'] ) || null === $joined || (int) $chain['answered'] <= $joined ) {
			return false;
		}

		unset( $chains[ $item_id ] );
		self::save_settle_chains( $chains );
		self::forget_settle_join( $item_id );

		TCGiant_Sync_Logger::log( sprintf(
			'Sale check: eBay item %s was read and settled by a later check, so the one waiting to try again is not needed.',
			$item_id
		) );

		return true;
	}

	/**
	 * eBay answered for this listing. A chain still waiting to try again is
	 * told when the read was sent (settle_chain_answered()); one this check
	 * was a try of is over.
	 *
	 * @param string $item_id eBay ItemID.
	 * @param bool   $fresh   Whether this was a first check rather than a try of a chain.
	 * @param int    $asked   When the read eBay answered was sent.
	 */
	private static function settle_check_answered( $item_id, $fresh, $asked ) {
		$chains = self::settle_chains();

		// A try that read ends its chain. With no chain, a join noted is a
		// stray - left by a check that found a first check waiting - and
		// without it a try still waiting simply asks.
		if ( ! $fresh || ! isset( $chains[ $item_id ] ) ) {
			self::forget_settle_join( $item_id );
		}

		if ( ! isset( $chains[ $item_id ] ) ) {
			return;
		}

		if ( $fresh ) {
			$chains[ $item_id ]['answered'] = max( (int) $asked, (int) ( $chains[ $item_id ]['answered'] ?? 0 ) );
		} else {
			unset( $chains[ $item_id ] );
		}

		self::save_settle_chains( $chains );
	}

	/**
	 * Whether a stock check out of calls waits for the next 00:05:30 UTC: the
	 * plugin's own day budget, or eBay's 518. Not HTTP 429, a moment's
	 * throttle, which is tried again as any other failure is.
	 *
	 * Also asked by a stock push before it gives up (3.28.0 release fix
	 * round 1).
	 *
	 * @param WP_Error $error What the read returned.
	 * @return bool
	 */
	public static function out_for_the_day( $error ) {
		if ( ! self::is_out_of_calls( $error ) ) {
			return false;
		}

		$data = $error->get_error_data();

		return ! empty( $data['daily_budget'] ) || ! array_key_exists( 'retry_after', $data );
	}

	/**
	 * Whether a call met eBay's own call limit, its 518: not the plugin's
	 * day budget, and not HTTP 429. eBay's limit lifts when it lifts, not
	 * at 00:05:30 UTC: a check, a push or the weekly pass waiting on it is
	 * tried again hourly (after_ebay_518()), each time only once the shared
	 * question says it has lifted (ebay_limit_lifted(); 3.28.0 release fix
	 * round 2).
	 *
	 * @param mixed $error What the call returned.
	 * @return bool
	 */
	public static function ebay_out_of_calls( $error ) {
		if ( ! self::is_out_of_calls( $error ) ) {
			return false;
		}

		$data = $error->get_error_data();

		return empty( $data['daily_budget'] ) && ! array_key_exists( 'retry_after', $data );
	}

	/**
	 * Whether this listing's stock check is waiting on eBay's 518, within
	 * SETTLE_CHAIN_DAYS of its chain's start.
	 *
	 * @param string $item_id eBay ItemID.
	 * @return bool
	 */
	private static function settle_waits_on_518( $item_id ) {
		$chains = self::settle_chains();
		$chain  = $chains[ (string) $item_id ] ?? null;

		return is_array( $chain ) && ! empty( $chain['e518'] )
			&& time() - (int) ( $chain['since'] ?? 0 ) < self::SETTLE_CHAIN_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * When something that met eBay's 518 is tried again: every 15 minutes in
	 * the hour after 00:05:30 UTC, when the day's calls start again; hourly
	 * otherwise, and never later than that next 00:05:30.
	 *
	 * @return int
	 */
	public static function after_ebay_518() {
		$reset = gmmktime( 0, 0, 0, (int) gmdate( 'n' ), (int) gmdate( 'j' ), (int) gmdate( 'Y' ) ) + self::SETTLE_AFTER_MIDNIGHT;

		if ( time() >= $reset && time() < $reset + HOUR_IN_SECONDS ) {
			return time() + self::SETTLE_RETRY_DELAYS[0];
		}

		return min( time() + HOUR_IN_SECONDS, self::after_budget_resets() );
	}

	/**
	 * eBay's 518 was met: nothing waiting on it is sent before $until - one
	 * question in that time for every check, push and pass together.
	 *
	 * @param int $until When to ask again.
	 * @return void
	 */
	public static function note_ebay_518( $until ) {
		$until = max( time() + MINUTE_IN_SECONDS, (int) $until );
		set_transient( self::EBAY_518_TRANSIENT, array( 'until' => $until ), $until - time() );
	}

	/**
	 * Until when a check, push or pass waiting on eBay's 518 sends nothing:
	 * the time the last 518 was met for, or the next slot.
	 *
	 * @return int
	 */
	public static function ebay_518_until() {
		$kept = get_transient( self::EBAY_518_TRANSIENT );

		return is_array( $kept ) && (int) ( $kept['until'] ?? 0 ) > time() ? (int) $kept['until'] : self::after_ebay_518();
	}

	/**
	 * Whether eBay's 518 has lifted, asked by a check, a push or the weekly
	 * pass that is waiting on it, before it sends anything. Never before the
	 * time the last 518 was met for (note_ebay_518()); then GeteBayOfficialTime,
	 * past the 80% ceiling, asks once for all of them. A 518 to that too is
	 * kept till the next slot, and nothing else is sent meanwhile. Anything
	 * else it gets - an answer, the plugin's own budget, a timeout - lets the
	 * waiting call go, and that call's own answer decides.
	 *
	 * An answer is kept too, for the slot it was asked in: the rest waiting
	 * in that slot go without asking again - one question as the limit lifts,
	 * not one each (3.28.0 release fix round 3). A 518 any of them meets
	 * replaces it (note_ebay_518()).
	 *
	 * @return bool
	 */
	public static function ebay_limit_lifted() {
		$kept = get_transient( self::EBAY_518_TRANSIENT );
		if ( is_array( $kept ) && time() < (int) ( $kept['until'] ?? 0 ) ) {
			return false;
		}
		if ( is_array( $kept ) && time() < (int) ( $kept['lifted'] ?? 0 ) ) {
			return true;
		}

		$api   = TCGiant_Sync_API::instance();
		$probe = $api->with_stock_priority( function () use ( $api ) {
			return $api->get_official_time();
		} );

		if ( self::ebay_out_of_calls( $probe ) ) {
			self::note_ebay_518( self::after_ebay_518() );
			return false;
		}

		if ( ! is_wp_error( $probe ) ) {
			$slot = self::after_ebay_518();
			set_transient( self::EBAY_518_TRANSIENT, array( 'lifted' => $slot ), max( MINUTE_IN_SECONDS, $slot - time() ) );
		}

		return true;
	}

	/**
	 * Whether eBay is not answering at all, before a stock check is given up
	 * on: GeteBayOfficialTime, as the delta asks before it moves past a
	 * listing.
	 *
	 * Only "not answering" is kept, for EBAY_ANSWERS_SECONDS and every check:
	 * it only ever makes a check wait, and it is what spares a long outage a
	 * question per waiting sale. "Answering" is never kept, so a check is
	 * only given up on after a question of its own (fix round 3) - a check
	 * failing just as eBay goes down is not given up on by an answer from
	 * before.
	 *
	 * Refused by this plugin's own ceiling, the question was never put: that
	 * is not eBay down, and the check gives up as it would have.
	 *
	 * Also asked by a stock push before it gives up (3.28.0 release fix
	 * round 1).
	 *
	 * @return bool
	 */
	public static function ebay_not_answering() {
		$kept = get_transient( self::EBAY_ANSWERS_TRANSIENT );

		if ( is_array( $kept ) && ! empty( $kept['down'] ) && isset( $kept['at'] )
			&& time() >= (int) $kept['at'] && time() - (int) $kept['at'] < self::EBAY_ANSWERS_SECONDS ) {
			return true;
		}

		// Past the 80% ceiling too: it stops a sold item staying for sale
		// (TCGiant_Sync_API::STOCK_PRIORITY_CALLS, 3.28.0 release fix round 1).
		$api   = TCGiant_Sync_API::instance();
		$probe = $api->with_stock_priority( function () use ( $api ) {
			return $api->get_official_time();
		} );

		if ( is_wp_error( $probe ) ) {
			$data = $probe->get_error_data();
			if ( is_array( $data ) && ! empty( $data['daily_budget'] ) ) {
				return false;
			}
		}

		if ( ! self::is_passing_read_failure( $probe ) ) {
			return false;
		}

		set_transient( self::EBAY_ANSWERS_TRANSIENT, array( 'at' => time(), 'down' => true ), self::EBAY_ANSWERS_SECONDS );

		return true;
	}

	/**
	 * A stock check eBay could not be read for, for a reason that passes - the
	 * calls used up, no token, a timeout, an answer that was not eBay's (see
	 * is_passing_read_failure()): queue it again.
	 *
	 * It used to say the delta would settle the sale when it reached it, and
	 * stop. A delta that is behind - one shop's was eleven days behind - does
	 * not reach it, and the item stayed for sale on the website.
	 *
	 * - Tried again after each of SETTLE_RETRY_DELAYS in turn.
	 * - Before the last try is given up on, eBay is asked whether it answers
	 *   at all (ebay_not_answering()), as the delta does before it moves past
	 *   a listing. If it does not, the check waits again, uncounted, for up to
	 *   SETTLE_CHAIN_DAYS from the chain's start.
	 * - Out of calls for the day - the day's own budget, or eBay's 518
	 *   (out_for_the_day()) - it waits for the next 00:05:30 UTC, uncounted;
	 *   blocked again within the hour after that, 15 minutes. After
	 *   SETTLE_OUT_DAYS such days it gives up. HTTP 429 is tried again as
	 *   any other failure is.
	 * - Giving up says so, naming the product and the listing, and lists the
	 *   listing on Stock Review (HELD_SALE_CHECK, or HELD_NO_CALLS).
	 * - A check is never queued while another of the same listing is waiting;
	 *   one that finds it waiting is noted as relying on it
	 *   (note_settle_join()).
	 *
	 * @param string   $item_id    eBay ItemID.
	 * @param int      $try        The try that failed (a first check is 1).
	 * @param bool     $fresh      Whether it was a first check, which starts a chain.
	 * @param WP_Error $error      What the read returned.
	 * @param int      $product_id The product it is for; 0 when none follows the listing.
	 * @param string   $source     For the log.
	 * @param array    $relist     For a relist whose old listing could not be
	 *                             read: parent, holder (the product that
	 *                             follows it) and sold.
	 * @return void
	 */
	private static function retry_settle( $item_id, $try, $fresh, WP_Error $error, $product_id, $source, array $relist = array() ) {
		$item_id = (string) $item_id;
		$try     = max( 1, (int) $try );
		$for     = $product_id > 0 ? sprintf( ' for WC #%d', $product_id ) : ' for the product it may be a relist of';
		$tries   = count( self::SETTLE_RETRY_DELAYS ) + 1;
		$why     = $error->get_error_message();

		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			TCGiant_Sync_Logger::warning( sprintf(
				'%1$s: could not read eBay item %2$s%3$s (%4$s), and without Action Scheduler it cannot be tried again by itself.',
				$source,
				$item_id,
				$for,
				$why
			) );
			return;
		}

		if ( self::settle_check_waiting( $item_id ) ) {
			// This sale is now the waiting try's to settle too: it may end
			// quietly only after a read sent from now on.
			self::note_settle_join( $item_id );

			TCGiant_Sync_Logger::log( sprintf(
				'%1$s: could not read eBay item %2$s%3$s (%4$s). A check of it is already waiting.',
				$source,
				$item_id,
				$for,
				$why
			) );
			return;
		}

		$chains = self::settle_chains();
		$chain  = ! $fresh && isset( $chains[ $item_id ] ) && is_array( $chains[ $item_id ] )
			? $chains[ $item_id ]
			: null;

		// A chain starts: with a first check, or with a try whose chain was
		// lost (a rewrite of the option from an older copy) - which then
		// counts its three days from now.
		if ( null === $chain ) {
			$chain = array( 'since' => time(), 'out' => 0, 'out_day' => '' );
			self::note_settle_join( $item_id );
		}

		$next = $try;

		// Anything but a 518: no longer waiting on it, so the next try asks
		// nothing first.
		if ( ! self::ebay_out_of_calls( $error ) ) {
			unset( $chain['e518'] );
		}

		if ( self::ebay_out_of_calls( $error ) ) {
			// eBay's own 518: it lifts when it lifts. Hourly, uncounted, for up
			// to SETTLE_CHAIN_DAYS from the chain's start; each try asks the
			// shared question first (ebay_limit_lifted(); release fix round 2).
			if ( time() - (int) $chain['since'] >= self::SETTLE_CHAIN_DAYS * DAY_IN_SECONDS ) {
				self::give_up_settle( $item_id, $for, $source, sprintf( 'after eBay\'s call limit held for %d days (%s)', self::SETTLE_CHAIN_DAYS, $why ), $why, self::HELD_NO_CALLS, $relist, $chains );
				return;
			}
			$data          = $error->get_error_data();
			$kept          = is_array( $data ) ? (int) ( $data['kept_until'] ?? 0 ) : 0;
			$when          = $kept > time() ? $kept : self::after_ebay_518();
			$chain['e518'] = 1;
			// The kept slot noted again is the same slot.
			self::note_ebay_518( $when );
			$again          = sprintf( 'in %d minutes, once eBay\'s call limit (518) has lifted', (int) round( ( $when - time() ) / MINUTE_IN_SECONDS ) );
		} elseif ( self::out_for_the_day( $error ) ) {
			$today = gmdate( 'Y-m-d' );
			$reset = gmmktime( 0, 0, 0, (int) gmdate( 'n' ), (int) gmdate( 'j' ), (int) gmdate( 'Y' ) ) + self::SETTLE_AFTER_MIDNIGHT;

			if ( $today === (string) ( $chain['out_day'] ?? '' ) && time() < $reset + HOUR_IN_SECONDS ) {
				// Waited for today's start, and blocked again just after it.
				$when  = time() + self::SETTLE_RETRY_DELAYS[0];
				$again = 'in 15 minutes: the day\'s eBay calls have only just started again';
			} elseif ( (int) ( $chain['out'] ?? 0 ) >= self::SETTLE_OUT_DAYS ) {
				self::give_up_settle( $item_id, $for, $source, sprintf( 'after the day\'s eBay calls ran out %d days running (%s)', (int) $chain['out'], $why ), $why, self::HELD_NO_CALLS, $relist, $chains );
				return;
			} else {
				$when             = self::after_budget_resets();
				$chain['out']     = (int) ( $chain['out'] ?? 0 ) + 1;
				$chain['out_day'] = gmdate( 'Y-m-d', $when );
				$again            = 'just after 00:05 UTC, once the day\'s eBay calls start again';
			}
		} elseif ( $try >= $tries ) {
			// Before giving up on the listing, see whether eBay answers at all.
			if ( time() - (int) $chain['since'] < self::SETTLE_CHAIN_DAYS * DAY_IN_SECONDS
				&& self::ebay_not_answering() ) {
				$when  = time() + self::SETTLE_RETRY_DELAYS[ $tries - 2 ];
				$again = 'in 12 hours: eBay is not answering other calls either';
			} else {
				self::give_up_settle( $item_id, $for, $source, sprintf( 'after %d tries: eBay could not be read for it (%s)', $try, $why ), $why, self::HELD_SALE_CHECK, $relist, $chains );
				return;
			}
		} else {
			$next  = $try + 1;
			$delay = self::SETTLE_RETRY_DELAYS[ $try - 1 ];
			$when  = time() + $delay;
			$again = sprintf( 'in %s (try %d of %d)', $delay >= HOUR_IN_SECONDS ? sprintf( '%d hour%s', $delay / HOUR_IN_SECONDS, HOUR_IN_SECONDS === $delay ? '' : 's' ) : sprintf( '%d minutes', $delay / MINUTE_IN_SECONDS ), $next, $tries );
		}

		$chains[ $item_id ] = $chain;
		self::save_settle_chains( $chains );

		as_schedule_single_action( $when, 'tcgiant_sync_settle_item', array( $item_id, $next ), self::GROUP_SETTLE );

		TCGiant_Sync_Logger::warning( sprintf(
			'%1$s: could not read eBay item %2$s%3$s (%4$s). Trying again %5$s.',
			$source,
			$item_id,
			$for,
			$why,
			$again
		) );
	}

	/**
	 * A stock check given up on: said, and listed on Stock Review.
	 *
	 * @param string $item_id eBay ItemID.
	 * @param string $for     " for WC #n", or the relist's wording.
	 * @param string $source  For the log.
	 * @param string $how     How it came to this, for the log.
	 * @param string $error   What the last read returned.
	 * @param string $why     HELD_SALE_CHECK or HELD_NO_CALLS.
	 * @param array  $relist  See retry_settle().
	 * @param array  $chains  settle_chains(), to end this listing's.
	 */
	private static function give_up_settle( $item_id, $for, $source, $how, $error, $why, array $relist, array $chains ) {
		unset( $chains[ $item_id ] );
		self::save_settle_chains( $chains );
		self::forget_settle_join( $item_id );

		$holder = (int) ( $relist['holder'] ?? 0 );

		if ( $holder > 0 ) {
			// A relist that sold, whose old listing - the one a product follows - could not be read.
			TCGiant_Sync_Logger::warning( sprintf(
				'%1$s: eBay listing %2$s sold %3$d. It was relisted from %4$s, which WC #%5$d follows, but %4$s could not be read to confirm they are the same item (%6$s), so the stock of WC #%5$d is unchanged. If they are, set that stock on the website. It is listed on the Stock Review page.',
				$source,
				$item_id,
				(int) ( $relist['sold'] ?? 0 ),
				(string) ( $relist['parent'] ?? '' ),
				$holder,
				$error
			) );
		} else {
			TCGiant_Sync_Logger::warning( sprintf(
				'%1$s: gave up on eBay item %2$s%3$s %4$s. The stock here is unchanged. It is listed on the Stock Review page; check the listing on eBay.',
				$source,
				$item_id,
				$for,
				$how
			) );
		}

		self::hold_back_listing( $item_id, '', $why, $holder > 0 ? array( 'product' => $holder, 'parent' => (string) ( $relist['parent'] ?? '' ) ) : array() );
	}

	/**
	 * Whether a stock check of this listing is waiting to run: the first, or
	 * a later try. Not the one running now, which Action Scheduler marks as
	 * running rather than pending.
	 *
	 * @param string $item_id eBay ItemID.
	 * @return bool
	 */
	private static function settle_check_waiting( $item_id ) {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}

		$shapes = array( array( (string) $item_id ) );
		for ( $try = 1; $try <= count( self::SETTLE_RETRY_DELAYS ) + 1; $try++ ) {
			$shapes[] = array( (string) $item_id, $try );
		}

		foreach ( $shapes as $args ) {
			$waiting = as_get_scheduled_actions( array(
				'hook'     => 'tcgiant_sync_settle_item',
				'args'     => $args,
				'group'    => self::GROUP_SETTLE,
				'status'   => 'pending',
				'per_page' => 1,
			), 'ids' );

			if ( ! empty( $waiting ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The next 00:05:30 UTC: the day's call budget is counted by the UTC day.
	 * Also a stock push's, out of calls (3.28.0 release fix round 1).
	 *
	 * @return int
	 */
	public static function after_budget_resets() {
		$today = gmmktime( 0, 0, 0, (int) gmdate( 'n' ), (int) gmdate( 'j' ), (int) gmdate( 'Y' ) ) + self::SETTLE_AFTER_MIDNIGHT;

		return $today > time() ? $today : $today + DAY_IN_SECONDS;
	}

	/**
	 * Bring one product into line with its eBay listing, now.
	 *
	 * Queued for every eBay sale of a linked product, and for a listing the delta
	 * had to step over. Order sync used to skip linked products altogether, on
	 * the grounds that the delta sync sets their stock from eBay - true while the
	 * delta keeps up, and nothing at all while it is behind. A shop whose delta
	 * had been stuck for eleven days saw no eBay sale reach the site in that
	 * time, and removed sold items by hand.
	 *
	 * An ended listing is settled exactly as the delta would settle it. A live
	 * one only has its stock lowered to what eBay says is left, never raised -
	 * the delta and the mapper own everything else about a live listing.
	 *
	 * A listing no product follows costs one GetItem: if it is a relist of a
	 * listing a product does follow, that product moves on to it first.
	 *
	 * Its reads stop an oversell on the website, so they go past the shared
	 * 80% ceiling, as a sale's stock push does (with_stock_priority()); eBay's
	 * own limit still applies. eBay not answering for a reason that passes -
	 * see retry_settle() - queues the check again, later each time, rather
	 * than leaving the sale to a delta that may be days behind.
	 *
	 * @param string     $item_id     eBay ItemID.
	 * @param string     $source      For the log.
	 * @param array|null $parent_item eBay's answer for the listing it was
	 *                                relisted from, when the caller has it.
	 * @param int        $try         Which try of a chain this is; 0 for a
	 *                                first check.
	 */
	public function settle_item( $item_id, $source = 'Sale check', $parent_item = null, $try = 0 ) {
		$source      = (string) $source;
		$item_id     = (string) $item_id;
		$fresh       = (int) $try < 1;
		$try         = max( 1, (int) $try );
		$api         = TCGiant_Sync_API::instance();
		$existing_id = self::find_live_product_for_item( $item_id );
		$detail      = null;
		$asked       = time(); // When the read that answered was sent - see settle_chain_answered().

		// A try again waiting on eBay's 518: nothing is sent until the
		// shared question says it has lifted (3.28.0 release fix round 2).
		if ( ! $fresh && self::settle_waits_on_518( $item_id ) && ! self::ebay_limit_lifted() ) {
			// Put off to the slot already kept for every waiting one, not a
			// new one of its own, which moved everyone's question later
			// (release fix round 3).
			self::retry_settle( $item_id, $try, false, new WP_Error( 'rate_limited', 'eBay\'s call limit (518) has not lifted yet.', array( 'Errors' => array( 'ErrorCode' => '518' ), 'kept_until' => self::ebay_518_until() ) ), (int) $existing_id, $source );
			return;
		}

		if ( ! $existing_id ) {
			// A product in the trash for it was deleted on purpose.
			if ( '' === $item_id || self::find_any_product_for_item( $item_id ) ) {
				return;
			}

			// Nothing follows this listing, but it may be a relist of one that
			// something does: order sync queues the listing that sold, and a
			// seller SKU can tie that sale to the product of the listing before
			// it. Then the product moves on to it, and is checked against it
			// below. Anything else is no business of ours, and is left without
			// a word.
			$asked  = time();
			$detail = $api->with_stock_priority( function () use ( $api, $item_id ) {
				return $api->get_item( $item_id );
			} );

			// eBay could not be read just now, which says nothing about the
			// listing - and if it is a relist of a followed product, this is
			// that product's sale.
			if ( self::is_passing_read_failure( $detail ) ) {
				self::retry_settle( $item_id, $try, $fresh, $detail, 0, $source );
				return;
			}

			if ( is_wp_error( $detail ) || empty( $detail['Item'] ) || empty( $detail['Item']['RelistParentID'] ) ) {
				if ( ! is_wp_error( $detail ) && ! empty( $detail['Item'] ) ) {
					self::settle_check_answered( $item_id, $fresh, $asked );
					TCGiant_Sync_Category_Memory::note( $detail['Item'] + array( 'ItemID' => $item_id ) );
				}
				return;
			}

			// The old listing is read in there: past the ceiling too.
			$mapper      = TCGiant_Sync_Mapper::instance();
			$existing_id = (int) $api->with_stock_priority( function () use ( $mapper, $detail, $source, $parent_item ) {
				return $mapper->adopt_relist( $detail['Item'], $source, is_array( $parent_item ) ? $parent_item : null );
			} );

			if ( ! $existing_id ) {
				// eBay could not say how the old listing ended, so the product
				// that follows it was not moved on - but if the relist sold, the
				// shop has to hear it, or the item stays for sale here.
				$parent_id = (string) $detail['Item']['RelistParentID'];
				$sold      = (int) TCGiant_Sync_API::scalar_value( $detail['Item']['SellingStatus']['QuantitySold'] ?? '0' );
				$holder    = is_wp_error( $mapper->relist_parent_error ) && $sold > 0 ? self::find_live_product_for_item( $parent_id ) : 0;

				// The old listing could not be read just now: tried again as
				// the listing itself is, and the shop told only if that gives up.
				if ( self::is_passing_read_failure( $mapper->relist_parent_error ) ) {
					self::retry_settle( $item_id, $try, $fresh, $mapper->relist_parent_error, 0, $source, array(
						'parent' => $parent_id,
						'holder' => (int) $holder,
						'sold'   => $sold,
					) );
					return;
				}

				if ( $holder ) {
					TCGiant_Sync_Logger::warning( sprintf(
						'%1$s: eBay listing %2$s sold %3$d. It was relisted from %4$s, which WC #%5$d follows, but %4$s could not be read to confirm they are the same item (%6$s), so the stock of WC #%5$d is unchanged. If they are, set that stock on the website.',
						$source,
						$item_id,
						$sold,
						$parent_id,
						$holder,
						$mapper->relist_parent_error->get_error_message()
					) );
				}
				return;
			}
		}

		if ( null === $detail ) {
			$asked  = time();
			$detail = $api->with_stock_priority( function () use ( $api, $item_id ) {
				return $api->get_item( $item_id );
			} );
		}

		if ( self::is_passing_read_failure( $detail ) ) {
			self::retry_settle( $item_id, $try, $fresh, $detail, (int) $existing_id, $source );
			return;
		}

		// eBay answered, without the listing: the delta settles it when it
		// reaches the sale, as before.
		if ( is_wp_error( $detail ) || empty( $detail['Item'] ) ) {
			TCGiant_Sync_Logger::warning( sprintf(
				'%s: could not read eBay item %s for WC #%d (%s). The delta sync will settle it when it reaches the sale.',
				$source,
				$item_id,
				$existing_id,
				is_wp_error( $detail ) ? $detail->get_error_message() : 'eBay returned nothing'
			) );
			return;
		}

		self::settle_check_answered( $item_id, $fresh, $asked );

		$item   = $detail['Item'];
		$status = (string) ( $item['SellingStatus']['ListingStatus'] ?? '' );
		TCGiant_Sync_Category_Memory::note( $item + array( 'ItemID' => $item_id ) );

		// Its type, from this answer, for the listing it is about (3.28.0).
		TCGiant_Sync_Inventory::note_listing_type( $existing_id, $item_id, $item['ListingType'] ?? '' );

		if ( '' !== $status && 'Active' !== $status ) {
			self::settle_ended_listing( $existing_id, $item, $status, $source );
			return;
		}

		$listed = $item['Quantity'] ?? null;
		$sold   = $item['SellingStatus']['QuantitySold'] ?? null;

		// A variation listing: each variation from its own figures. The item's
		// Quantity is the whole listing's, which only the parent takes, as the
		// import gives it the listing's total.
		if ( ! empty( $item['Variations'] ) ) {
			TCGiant_Sync_Inventory::settle_variations( $existing_id, $item + array( 'ItemID' => $item_id ), $source, false, true );
		}

		if ( null === $listed || null === $sold ) {
			return;
		}

		// A website sale's push still on its way, and no record of eBay's
		// sales for this product: the stock here is already lower by that
		// sale, which eBay's figure does not have yet, so eBay's figure cannot
		// say which of its own sales the stock has not taken off. Lowered to
		// it, both took the same sales (3.28.0 release fix round 1). The push
		// reads eBay itself and takes them off; with a record, they are known.
		// Only a live sale's push (TCGiant_Sync_Inventory::sale_hold_of()): a sale
		// that never got there, its unsent mark, held the stock up for 30
		// days. Its units come off eBay's figure instead, as the import takes
		// them (release fix round 2).
		$hold = TCGiant_Sync_Inventory::sale_hold_of( $existing_id );
		if ( 'sale' === $hold && null === TCGiant_Sync_Inventory::sold_seen( $existing_id, $item_id ) ) {
			TCGiant_Sync_Logger::log( sprintf( '%s: eBay item %s - WC #%d left at its stock: a website sale of it is on its way to eBay, and its push takes off eBay\'s sales.', $source, $item_id, $existing_id ) );
			return;
		}
		$unsent    = is_int( $hold ) ? max( 0, $hold ) : 0;
		$ebay_left = max( 0, (int) $listed - (int) $sold );

		$was = wc_get_product( $existing_id );
		$was = $was && $was->managing_stock() ? (int) $was->get_stock_quantity() : null;
		// What this takes off is eBay's sales reaching the stock: the stock
		// push must not take them off again (TCGiant_Sync_Inventory::sold_seen()).
		// Written with the stock, and once: absorbing is relative (3.28.0
		// release fix round 4).
		$done   = (object) array( 'absorbed' => false );
		$absorb = function ( $now ) use ( $done, $existing_id, $item_id, $sold, $was, $ebay_left ) {
			$done->absorbed = true;
			TCGiant_Sync_Inventory::absorb_sold( $existing_id, $item_id, '', (int) $sold, (int) $was - (int) $now, $ebay_left );
		};
		// eBay was sent less than the stock (3.45.0): its figure is not the
		// stock - only its sales since the record come off, and a website
		// sale is already in the stock.
		$buffered = null !== $was ? self::stock_beside_buffer( $existing_id, $item_id, '', $ebay_left, (int) $sold ) : null;
		$now      = TCGiant_Sync_Inventory::lower_stock_to( $existing_id, null !== $buffered ? $buffered : max( 0, $ebay_left - $unsent ), null === $was ? null : $absorb );

		if ( null !== $now ) {
			// Nothing to lower: the record moves on all the same.
			if ( null !== $was && ! $done->absorbed ) {
				$absorb( $now );
			}

			// eBay still above WooCommerce with a sale that never got there:
			// the push that tells it, as the import queues (fix round 4) -
			// whether or not this lowered anything. WooCommerce may already be
			// lower for another change eBay never got, an edit whose push gave
			// up (release fix round 3). Above what a buffer leaves of it
			// (3.45.0).
			if ( $unsent > 0 && $ebay_left > ( null !== $buffered ? self::sent_of( $existing_id, (int) $now ) : $now ) ) {
				TCGiant_Sync_Inventory::queue_after_ebay_sale( $existing_id );
			} elseif ( null !== $buffered && null !== $was && $now < $was && $ebay_left < self::sent_of( $existing_id, (int) $now ) ) {
				// eBay's sales came off where "Show at most on eBay" leaves
				// more than eBay shows (fix round 1, review 1's H3): one push
				// tops eBay up - a raise (fix round 2, review 2's R2-M1).
				TCGiant_Sync_Inventory::queue_top_up( $existing_id );
			}

			TCGiant_Sync_Logger::log( sprintf(
				'%s: eBay item %s - WC #%d stock now %d (eBay: %d listed, %d sold).',
				$source, $item_id, $existing_id, $now, (int) $listed, (int) $sold
			) );
		}
	}

	/**
	 * The stock eBay's figure leaves a product at where eBay was sent less
	 * than its stock (3.45.0, TCGiant_Sync_Stock_Buffer::stock_beside()), or
	 * null: eBay's figure is the stock - and null where the buffer is not
	 * loaded.
	 *
	 * @param int|object $product   The product whose stock it is.
	 * @param string     $item_id   The listing read.
	 * @param string     $sku       eBay's variation SKU, or ''.
	 * @param int        $available What eBay has available.
	 * @param int|null   $sold      eBay's QuantitySold.
	 * @return int|null
	 */
	private static function stock_beside_buffer( $product, $item_id, $sku, $available, $sold ) {
		return class_exists( 'TCGiant_Sync_Stock_Buffer' ) ? TCGiant_Sync_Stock_Buffer::stock_beside( $product, $item_id, $sku, $available, $sold ) : null;
	}

	/**
	 * A product's stock as eBay shows it when nothing has changed (fix round
	 * 1, review 1's M6): what "Keep back from eBay" and "Show at most on
	 * eBay" leave of it where eBay was sent that, else the stock itself.
	 *
	 * @param WC_Product $product The product.
	 * @param string     $item_id The listing.
	 * @return int
	 */
	private static function stock_as_sent( $product, $item_id ) {
		$stock = (int) $product->get_stock_quantity();
		return class_exists( 'TCGiant_Sync_Stock_Buffer' ) && TCGiant_Sync_Stock_Buffer::marked( (int) $product->get_id(), (string) $item_id )
			? (int) TCGiant_Sync_Stock_Buffer::figure( $product, $stock )
			: $stock;
	}

	/**
	 * What eBay is sent of a stock (3.45.0): never below 0, the stock itself
	 * with no buffer.
	 *
	 * @param int $product_id The product.
	 * @param int $stock      Its stock.
	 * @return int
	 */
	private static function sent_of( $product_id, $stock ) {
		return max( 0, (int) ( class_exists( 'TCGiant_Sync_Stock_Buffer' ) ? TCGiant_Sync_Stock_Buffer::figure( (int) $product_id, (int) $stock ) : $stock ) );
	}

	/**
	 * Sync recent orders and reduce stock.
	 */
	public function sync_recent_orders() {
		$api = TCGiant_Sync_API::instance();
		$response = $api->get_orders();

		if ( is_wp_error( $response ) ) {
			TCGiant_Sync_Logger::error( 'Order Sync failed: ' . $response->get_error_message() );
			return;
		}

		if ( empty( $response['orders'] ) ) {
			TCGiant_Sync_Logger::log( 'No recent orders found on eBay.' );
			return;
		}

		$order_count  = 0;
		$settle_count = 0;
		$other_sales  = 0; // Sales of listings on other eBay sites left alone - see below.

		// "Reduce WooCommerce stock on eBay sale?" - for products NOT linked to
		// a listing. Linked products get a stock check whatever it says.
		$sync_settings   = get_option( 'tcgiant_sync_ebay_settings', array() );
		$reduce_unlinked = is_array( $sync_settings ) && '1' === (string) ( $sync_settings['enable_order_sync'] ?? '' );
		foreach ( $response['orders'] as $order ) {
			if ( empty( $order['lineItems'] ) ) {
				continue;
			}
			
			foreach ( $order['lineItems'] as $line ) {
				$sku = $line['sku'] ?? '';
				$legacy_item_id = $line['legacyItemId'] ?? '';

				if ( empty( $sku ) && ! empty( $legacy_item_id ) ) {
					$sku = 'EBAY-' . $legacy_item_id;
				}

				$quantity = isset( $line['quantity'] ) ? (int) $line['quantity'] : 1;
				$line_item_id = $line['lineItemId'] ?? '';

				if ( empty( $sku ) || empty( $line_item_id ) ) {
					continue;
				}

				$product_id = wc_get_product_id_by_sku( $sku );

				if ( ! $product_id && ! empty( $legacy_item_id ) ) {
					global $wpdb;
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$fallback_id = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_ebay_item_id' AND meta_value = %s LIMIT 1", $legacy_item_id ) );
					if ( $fallback_id ) {
						$product_id = (int) $fallback_id;
					}
				}

				if ( ! $product_id ) {
					continue;
				}

				// A variation carries no link of its own: its parent holds the
				// listing. Treated as unlinked, a variation sale was taken off
				// here, and again by the delta, which sets it from eBay. The
				// same rule the stock push routes a variation by.
				$found       = wc_get_product( $product_id );
				$link_owner  = $found ? TCGiant_Sync_Inventory::link_owner( $found ) : (int) $product_id;
				$linked_item = (string) get_post_meta( $link_owner, '_ebay_item_id', true );
				$sku_found   = $product_id;

				// The SKU found a product that is not on eBay, but the listing that
				// sold is linked to one: a SKU the import had to make unique, or
				// one the shop also gave a product of its own. The sale is the
				// listing's, not that product's.
				if ( '' === $linked_item && '' !== (string) $legacy_item_id ) {
					$by_listing = self::find_live_product_for_item( (string) $legacy_item_id );
					if ( $by_listing ) {
						$product_id  = $by_listing;
						$linked_item = (string) $legacy_item_id;
					}
				}

				$processed = get_post_meta( $product_id, '_ebay_order_processed_' . $line_item_id, true );
				if ( $processed ) {
					continue;
				}

				// Products linked to an eBay listing have their quantity set outright
				// from eBay on every sync ("Stock is ALWAYS managed by eBay" in the
				// mapper), and eBay's figure already excludes what has sold. Taking
				// another unit off here deducted the same sale twice. Products with no
				// eBay link are not touched by that path, so they still need this.
				//
				// But only while the delta keeps up, and a delta that is behind
				// brought no eBay sale to the site at all. So each sale of a linked
				// product now queues a stock check for its listing: it reads eBay's
				// own figures and only ever lowers stock, so it cannot deduct twice.
				if ( '' !== $linked_item ) {
					// The listing that sold, which is not always the one this
					// product's SKU happened to match.
					$sold_item = '' !== (string) $legacy_item_id ? (string) $legacy_item_id : $linked_item;

					// A copy on another eBay site, when the shop imports only its
					// own (TCGiant_Sync_Sites): its SKU is the eBay.com listing's,
					// so it finds that product, but nothing follows the copy. Its
					// sale is not taken off here - not even off stock a variation
					// shares with its parent - and no stock check is queued for it,
					// which would only ask eBay whether the copy is a relist to
					// move a product on to (3.28.0). A product linked to the copy
					// itself, imported from it before the shop chose this, is
					// checked as before. Left unmarked, as an unlinked product's
					// is below, so going back to all sites still reduces it.
					if ( $sold_item !== $linked_item && TCGiant_Sync_Sites::leaves_out_marketplace( $line['listingMarketplaceId'] ?? '' ) ) {
						$other_sales++;
						continue;
					}

					// A variation whose stock is its parent's, shared with the
					// others: see below.
					$pooled = $found && $found->get_parent_id() && (int) $found->get_id() === (int) $product_id
						&& TCGiant_Sync_Inventory::stock_held_by_parent( $found );

					if ( ! $pooled && self::queue_settle( $sold_item ) ) {
						$settle_count++;
					}
					update_post_meta( $product_id, '_ebay_order_processed_' . $line_item_id, current_time( 'mysql' ) );

					// Marked on the product the SKU found too: once the listing's
					// product is trashed or moves to a relist, the line is no longer
					// sent there, and that product would take the sale off itself.
					if ( (int) $sku_found !== (int) $product_id ) {
						update_post_meta( $sku_found, '_ebay_order_processed_' . $line_item_id, current_time( 'mysql' ) );
					}

					// A variation whose stock is its parent's, shared with the
					// others: every read of the listing takes its eBay sales off
					// that shared stock (TCGiant_Sync_Inventory::settle_pool()),
					// from the variation's record. Taken off here as well, a sale
					// a read had already seen came off twice (3.28.0 release fix
					// round 1); left to the check, the website went on offering
					// it until eBay could be read - for a day and more in an
					// outage. Now it is taken off here at once, but only when the
					// record says by eBay's own clock that no read has seen it
					// yet (take_order_sale(); release fix round 2). Marked first,
					// so a request that dies part way can only ever take a sale
					// off twice, never not at all. Its check is queued after the
					// take, even one that throws: a check already running
					// elsewhere could otherwise read eBay between the take's
					// read of the record and its write, and have its record
					// written over (release fix round 3).
					if ( $pooled ) {
						try {
							$created = isset( $order['creationDate'] ) && is_string( $order['creationDate'] ) ? strtotime( $order['creationDate'] ) : false;
							if ( TCGiant_Sync_Inventory::take_order_sale( $link_owner, $product_id, $sold_item, (string) ( $line['sku'] ?? '' ), $quantity, false === $created ? 0 : (int) $created ) ) {
								TCGiant_Sync_Logger::log( sprintf( 'Reduced the stock WC #%d shares with its variations by %d (eBay order of variation #%d), and queued the push that tells eBay\'s other variations.', $link_owner, $quantity, $product_id ), 'success' );
								$order_count++;
							} else {
								TCGiant_Sync_Logger::log( sprintf( 'eBay order of %d of variation #%d, whose stock WC #%d shares with its variations: its stock check takes it off the shared stock.', $quantity, $product_id, $link_owner ) );
							}
						} finally {
							if ( self::queue_settle( $sold_item ) ) {
								$settle_count++;
							}
						}
					}
					continue;
				}

				// Not linked, and the shop has not asked for these to be reduced.
				// Left unmarked, so switching the setting on later still reduces
				// a recent sale.
				if ( ! $reduce_unlinked ) {
					continue;
				}

				// A sale of a listing on another eBay site, when the shop imports
				// only its own (TCGiant_Sync_Sites), is left alone, as the shop
				// asked. A copy on eBay.de keeps the eBay.com listing's SKUs, so its
				// sale would otherwise come off whatever on the website has that
				// SKU: a variation of the eBay.com listing - which the delta sets
				// from eBay's own figures, where a service keeping the copies in
				// step has already put the sale - or a product of the shop's own
				// that has nothing to do with eBay.de at all. The listing's
				// marketplace decides, never purchaseMarketplaceId: a buyer abroad
				// who found an eBay.com listing is buying an eBay.com listing. Left
				// unmarked, like the line above, so going back to all sites still
				// reduces it.
				if ( TCGiant_Sync_Sites::leaves_out_marketplace( $line['listingMarketplaceId'] ?? '' ) ) {
					$other_sales++;
					continue;
				}

				// eBay already decremented its own quantity when the order was
				// placed — suppress the WC → eBay push so we don't echo it back.
				TCGiant_Sync_Inventory::begin_ebay_origin();
				// The write saves the product: see guard_loops().
				TCGiant_Sync_Runtime::guard_loops();
				try {
					$stock_reduced = wc_update_product_stock( $product_id, $quantity, 'decrease' );
				} finally {
					TCGiant_Sync_Runtime::unguard_loops();
					TCGiant_Sync_Inventory::end_ebay_origin();
				}

				if ( ! is_wp_error( $stock_reduced ) ) {
					update_post_meta( $product_id, '_ebay_order_processed_' . $line_item_id, current_time( 'mysql' ) );
					if ( is_numeric( $stock_reduced ) ) {
						self::note_unlinked_sale( (int) $product_id, (string) $legacy_item_id, $quantity );
					}
					TCGiant_Sync_Logger::log( sprintf( 'Reduced stock for WC Product %d by %d (eBay order).', $product_id, $quantity ), 'success' );
					$order_count++;
				}
			}
		}

		TCGiant_Sync_Logger::log( sprintf(
			'Order sync complete. Processed %d new line items; %d eBay sales of linked products queued for a stock check%s.',
			$order_count,
			$settle_count,
			$other_sales > 0 ? sprintf( '; %d sales of listings on other eBay sites left alone', $other_sales ) : ''
		) );
	}

	/**
	 * Process a single eBay Item ID.
	 *
	 * @param string $item_id    The eBay Item ID to import.
	 * @param int    $soft_tries How many times eBay has already answered for
	 *                           it with a rate-limit error that is not the
	 *                           call allowance (is_out_of_calls()), in the
	 *                           retries IMPORT_SOFT_TRIES allows (3.30.0).
	 */
	public function process_item_import( $item_id, $soft_tries = 0 ) {
		try {
			// Per-item license check.
			//
			// Only for listings that would create a new product. An item already
			// imported is queued here because eBay's list response was short of
			// detail, and refusing to finish it would freeze that product at
			// whatever it last held. The queue is no longer cleared for the same
			// reason: it holds updates to existing products as well as new ones,
			// and this returns before spending an API call anyway.
			$license = TCGiant_Sync_Entitlements::instance();
			if ( ! self::product_exists_for_item( $item_id )
				&& ( self::$limit_reported || ! $license->can_import() ) ) {
				if ( ! self::$limit_reported ) {
					self::$limit_reported = true;
					if ( ! self::stop_pressed() ) {
						self::update_sync_state( array( 'status' => 'limit_reached' ), true );
					}
					TCGiant_Sync_Logger::log(
						sprintf(
							'Import limit reached (%d/%d products). New listings will not be imported; products already imported carry on syncing normally. Upgrade to Pro for unlimited.',
							$license->get_active_product_count(),
							$license->get_free_limit()
						),
						'warning'
					);
				}
				// Written down for a move to Pro (3.36.0).
				TCGiant_Sync_Limit_Held::note( $item_id );
				// Held back, it is still one of the imports the sync waits on:
				// the last to run completes the sync, "limit_reached" or not
				// (3.30.0). Before, nothing ever did.
				self::complete_sync( 'limit' );
				return;
			}

			$api = TCGiant_Sync_API::instance();
			$ebay_response = $api->get_item( $item_id );

			// Handle rate limiting: reschedule this item for later with escalating backoff.
			//
			// Not for ever for an answer that is not a call allowance, this
			// shop's, every shop's or eBay's (is_out_of_calls()): eBay's 10007,
			// "Internal error to the application", comes back as a rate limit
			// too, and one listing can keep giving it. Retried for ever, it
			// kept the full sync in its import phase, and with it the delta,
			// which waits for that import (3.30.0). Tried IMPORT_SOFT_TRIES
			// times in all, it is counted as an error, and the sync completes;
			// the next full sync tries it again.
			if ( is_wp_error( $ebay_response ) && 'rate_limited' === $ebay_response->get_error_code() ) {
				$soft_tries = max( 0, (int) $soft_tries );
				if ( ! self::is_out_of_calls( $ebay_response ) ) {
					$soft_tries++;
					if ( $soft_tries >= self::IMPORT_SOFT_TRIES ) {
						self::count_import( 'total_errors' );
						TCGiant_Sync_Logger::error( sprintf(
							'Import failed for eBay Item ID: %s. eBay answered %d times with an error that is not its call limit (last: %s), so it is counted as an error and the sync goes on without it. The next full sync tries it again.',
							$item_id,
							$soft_tries,
							$ebay_response->get_error_message()
						) );
						$this->check_sync_completion();
						return;
					}
				}
				$this->retry_import_later( $item_id, $soft_tries );
				return;
			}

			if ( is_wp_error( $ebay_response ) || ! isset( $ebay_response['Item'] ) ) {
				self::count_import( 'total_errors' );
				TCGiant_Sync_Logger::error( 'Import failed for eBay Item ID: ' . $item_id );
				$this->check_sync_completion();
				return;
			}

			$ebay_item = $ebay_response['Item'];
			$title = $ebay_item['Title'] ?? 'Unknown';
			TCGiant_Sync_Category_Memory::note( $ebay_item + array( 'ItemID' => $item_id ) );

			// What eBay says now. An import queued by a scan runs minutes or
			// hours later, and "Sync specific items" takes whatever it is given:
			// a listing that has ended since is settled, never saved as live.
			if ( ! self::is_live_listing( $ebay_item ) ) {
				$existing_id = self::find_live_product_for_item( $item_id );
				$ended_item  = $ebay_item + array( 'ItemID' => $item_id );

				// A relist that ended before any sync saw it live: the product
				// following the listing it was relisted from moves on to it, as
				// the delta and the stock check would have, from eBay's answer
				// already in hand. A relist the delta moved past because that
				// old listing could not be read is retried this way.
				if ( ! $existing_id && ! empty( $ended_item['RelistParentID'] ) ) {
					$asked       = 0;
					$existing_id = self::adopt_unseen_relist( $ended_item, '', 'Import', $asked );
				}

				// Or one a push that did not finish made (3.28.7), from the
				// answer in hand.
				if ( ! $existing_id ) {
					$existing_id = self::link_ended_push( $ended_item );
				}

				if ( $existing_id ) {
					self::settle_ended_listing( $existing_id, $ended_item, (string) $ebay_item['SellingStatus']['ListingStatus'], 'Import' );
				} else {
					TCGiant_Sync_Logger::log( sprintf(
						'Import: eBay item %s ("%s") has ended (%s), so no product was created for it.',
						$item_id,
						$title,
						(string) $ebay_item['SellingStatus']['ListingStatus']
					), 'warning' );
				}
				self::count_import( 'total_processed' );
				$this->check_sync_completion();
				return;
			}

			$mapper = TCGiant_Sync_Mapper::instance();
			// GetItem's answer: a full read (3.50.0).
			$product_data = $mapper->map_ebay_to_woo( $ebay_item, true );

			// The same save as the delta's, with the same guards on the object
			// cache and on save loops while it runs.
			TCGiant_Sync_Runtime::guard_loops();
			TCGiant_Sync_Runtime::release_memory();
			TCGiant_Sync_Runtime::guard_cache();
			try {
				$product_id = $mapper->save_as_product( $product_data );
			} finally {
				self::report_cache_guard( (string) $item_id, 'Import' );
				TCGiant_Sync_Runtime::unguard_cache();
				TCGiant_Sync_Runtime::unguard_loops();
			}

			// A relist whose old listing eBay could not be asked about - out
			// of calls, or no token: tried again later, as for a rate limit.
			if ( ! $product_id && TCGiant_Sync_Mapper::$last_deferred ) {
				$this->retry_import_later( $item_id, (int) $soft_tries );
				return;
			}

			if ( $product_id ) {
				// Append variation images to the download queue
				if ( ! empty( $product_data['variations'] ) ) {
					foreach ( $product_data['variations'] as $var ) {
						if ( ! empty( $var['image_url'] ) && ! empty( $var['variation_id'] ) ) {
							$product_data['images'][] = array( $var['image_url'], $var['variation_id'] );
						}
					}
				}

				// Set external eBay image URLs — localized in background.
				if ( ! empty( $product_data['images'] ) ) {
					TCGiant_Sync_Image_Localizer::set_external_images( $product_id, $product_data['images'] );
				}

				self::count_import( 'total_processed', array( 'last_item_title' => $title ) );

				$price_display = ! empty( $product_data['price'] ) ? '$' . $product_data['price'] : 'No price';
				$attr_count = count( $product_data['attributes'] );
				$weight_display = ! empty( $product_data['weight'] ) ? ', ' . $product_data['weight'] . get_option( 'woocommerce_weight_unit', 'lbs' ) : '';
				TCGiant_Sync_Logger::log( sprintf(
					'Imported: "%s" -> WC #%d (%s, Qty: %d, %d attrs%s)',
					$title, $product_id, $price_display, $product_data['stock_quantity'], $attr_count, $weight_display
				), 'success' );
			} elseif ( ! TCGiant_Sync_Mapper::$last_skipped ) {
				self::count_import( 'total_errors' );
				TCGiant_Sync_Logger::error( sprintf( 'Failed to save product for eBay Item: %s (%s)', $item_id, $title ) );
			}

			$this->check_sync_completion();
			
		} catch ( Exception $e ) {
			self::count_import( 'total_errors' );
			TCGiant_Sync_Logger::error( 'Exception importing item ' . $item_id . ': ' . $e->getMessage() );
			$this->check_sync_completion();
		} catch ( Error $e ) {
			self::count_import( 'total_errors' );
			TCGiant_Sync_Logger::error( 'Fatal error importing item ' . $item_id . ': ' . $e->getMessage() );
			$this->check_sync_completion();
		}
	}

	/**
	 * Queue one listing's import again, later each time the call limit stops
	 * it, and say so.
	 *
	 * @param string $item_id    eBay ItemID.
	 * @param int    $soft_tries Errors so far that were not the call
	 *                           allowance, carried in the action's arguments.
	 */
	private function retry_import_later( $item_id, $soft_tries = 0 ) {
		$state_for_retry = self::state_from_table();
		$retries = (int) ( $state_for_retry['rate_limit_retries'] ?? 0 );
		$retry_delay = $this->get_rate_limit_backoff_delay( $retries );
		$paused = array( 'rate_limit_retries' => $retries + 1 );
		// Not the sync's status while its scan still has pages to read:
		// this import is put off, the scan is not. Said "rate_limited",
		// the scan read on under it, and nothing kept Fetch Inventory or
		// the hourly sync off a scan at work. Once every page is read,
		// it is what the sync is waiting on, as before.
		if ( ! ( in_array( (string) ( $state_for_retry['status'] ?? '' ), array( 'scanning', 'limit_reached' ), true )
			&& self::scan_unfinished( $state_for_retry ) ) ) {
			$paused['status'] = 'rate_limited';
		}
		// An Emergency Stop pressed while this import ran stands (3.30.0),
		// and nothing is queued again: the "rate_limited" written here used
		// to be written over it, with the retry queued.
		self::update_sync_state( $paused, true, true );
		if ( self::stop_pressed() ) {
			TCGiant_Sync_Logger::log( sprintf(
				'eBay put off the import of item %s, but Emergency Stop has been pressed, so it is not tried again.',
				$item_id
			), 'warning' );
			return;
		}
		TCGiant_Sync_Logger::log( sprintf(
			'eBay API rate limit hit while importing item %s (attempt %d). Rescheduled for %d minutes later.',
			$item_id,
			$retries + 1,
			$retry_delay / 60
		), 'warning' );
		// The listing alone, as the scan queues it, until eBay has given an
		// error that is not the call allowance; then with that count.
		$args = (int) $soft_tries > 0 ? array( 'item_id' => $item_id, 'soft_tries' => (int) $soft_tries ) : array( 'item_id' => $item_id );
		as_schedule_single_action( time() + $retry_delay, 'tcgiant_sync_process_item_import', $args, 'tcgiant_sync_imports' );
	}

	/**
	 * Whether an item import is still waiting for Action Scheduler to run it.
	 *
	 * @return bool
	 */
	private static function item_imports_pending() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}

		$pending = as_get_scheduled_actions( array(
			'hook'     => 'tcgiant_sync_process_item_import',
			'group'    => self::GROUP_IMPORTS,
			'status'   => ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 1,
		) );

		return ! empty( $pending );
	}

	/**
	 * How many item imports are waiting to run, or running, up to $most.
	 *
	 * @param int $most No more than this many are counted.
	 * @return int
	 */
	private static function item_imports_waiting( $most ) {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler_Store' ) ) {
			return 0;
		}

		$waiting = 0;
		foreach ( array( ActionScheduler_Store::STATUS_PENDING, ActionScheduler_Store::STATUS_RUNNING ) as $status ) {
			$waiting += count( (array) as_get_scheduled_actions( array(
				'hook'     => 'tcgiant_sync_process_item_import',
				'group'    => self::GROUP_IMPORTS,
				'status'   => $status,
				'per_page' => max( 1, (int) $most ),
			), 'ids' ) );
		}

		return min( $waiting, max( 0, (int) $most ) );
	}

	/**
	 * Whether this listing's import is already waiting, or running: queued
	 * with the listing alone, as the scan queues it, or as a retry carrying
	 * a count of eBay errors that are not the call allowance (3.30.0; see
	 * process_item_import()). Action Scheduler matches the arguments
	 * exactly, so each shape is asked for: a page read again used to queue a
	 * listing whose 10007 retry was waiting a second time.
	 *
	 * @param string $item_id eBay ItemID.
	 * @return bool
	 */
	private static function import_queued( $item_id ) {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return false;
		}

		if ( false !== as_next_scheduled_action( 'tcgiant_sync_process_item_import', array( 'item_id' => $item_id ), self::GROUP_IMPORTS ) ) {
			return true;
		}

		for ( $tries = 1; $tries < self::IMPORT_SOFT_TRIES; $tries++ ) {
			if ( false !== as_next_scheduled_action( 'tcgiant_sync_process_item_import', array( 'item_id' => $item_id, 'soft_tries' => $tries ), self::GROUP_IMPORTS ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an item import is running now.
	 *
	 * @return bool
	 */
	private static function item_imports_running() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler_Store' ) ) {
			return false;
		}

		return ! empty( as_get_scheduled_actions( array(
			'hook'     => 'tcgiant_sync_process_item_import',
			'group'    => self::GROUP_IMPORTS,
			'status'   => ActionScheduler_Store::STATUS_RUNNING,
			'per_page' => 1,
		), 'ids' ) );
	}

	/**
	 * Add one to a total for an import that has ended, merged into the state
	 * as the table holds it now (3.30.0).
	 *
	 * Imports run in requests of their own, beside one another and the scan,
	 * and each wrote back its own copy of the state, read when its request
	 * began: one that began before another completed the sync put back
	 * "importing" and the delta's old position, and of two at once, one
	 * count was lost.
	 *
	 * @param string $total total_processed or total_errors.
	 * @param array  $more  Anything else to write with it.
	 */
	private static function count_import( $total, array $more = array() ) {
		$state = self::state_from_table();

		self::update_sync_state( array_merge( $more, array( $total => (int) ( $state[ $total ] ?? 0 ) + 1 ) ), true );
	}

	/**
	 * Check if the sync is complete, as each import ends: see
	 * complete_sync().
	 *
	 * Not from the counters. total_processed counts the listings the scan
	 * imported inline as well as the GetItem imports, and total_queued only
	 * the GetItem imports, so the first import to finish after the scan found
	 * the count met: the sync said complete with the rest still queued, and
	 * the next hourly run started a delta sync, which cancelled them.
	 */
	private function check_sync_completion() {
		self::complete_sync( 'import' );
	}

	/**
	 * Complete a sync whose import phase is over: the one way a sync that
	 * imports is finished, once its scan, if it has one, has read every page
	 * (3.30.0).
	 *
	 * Called by everything that can finish one:
	 * - 'scan': finalize_scan(), as the scan reads its last page, and a batch
	 *   that finds a sync put back to "scanning" with every page read;
	 * - 'import': each import the scan queued, as it ends
	 *   (check_sync_completion());
	 * - 'limit': each one the free limit holds back;
	 * - 'resume': Resume Import, once every page has been read;
	 * - 'dashboard': the dashboard's status poll, and 'poll': the hourly
	 *   sync and the weekly full sync - for a sync nothing else finished,
	 *   its last import's request killed outright, say. Those two only with
	 *   no import running either, and the sync quiet for
	 *   COMPLETE_IDLE_SECONDS, and they queue no clean-up.
	 *
	 * Only in its import phase (in_import_phase()), and never while an item
	 * import is still waiting to run: the last one to run completes it. A
	 * sync stopped by hand or by an error is not completed here, nor a delta
	 * at work, which completes its own windows.
	 *
	 * A full sync, completed:
	 * - says complete, with last_completed;
	 * - moves the delta sync's position to when it began
	 *   (full_sync_position()), so a shop's first full sync hands on to the
	 *   delta, and a sale made while it ran is still read;
	 * - queues the clean-up (prune_orphaned_items()) once, and only after a
	 *   clean scan of every page: scan_complete_clean, which finalize_scan()
	 *   gives only a full scan, and its list of live listings kept in full
	 *   (scan_ids_lost); only when finished by the sync's own work, not by
	 *   the dashboard or the hourly sync (start_delta_sync() then starts the
	 *   delta, which the clean-up refuses to run after); and only on a list
	 *   read in the last PRUNE_MAX_SCAN_AGE. build_prune_queue() checks
	 *   again, with its own guards.
	 * Until 3.30.0 one whose every listing was imported as the scan read the
	 * pages - most of them - said "importing" until the dashboard's poll
	 * marked it complete, with neither: the clean-up never ran, and a new
	 * shop's hourly sync started a full sync again rather than a delta.
	 *
	 * Once. Two requests can finish the same full sync together - its last
	 * two imports, or one and the dashboard - so its completion is claimed
	 * first (claim_full_completion()), and only the request that claims it
	 * writes the completion and queues the clean-up. One that finds it
	 * claimed already, with the sync put back in its import phase since by a
	 * request writing an older copy of the state, puts back "complete" and
	 * the position, and queues nothing.
	 *
	 * Items synced by hand on their own, and a delta from before 3.27 that
	 * said "importing", complete as they did: no position moved, no clean-up.
	 *
	 * @param string $by Who is finishing it: scan, import, limit, resume,
	 *                   dashboard or poll.
	 * @return bool Whether this call wrote the sync complete.
	 */
	public static function complete_sync( $by = 'import' ) {
		$state = self::state_from_table();

		if ( ! self::in_import_phase( $state ) ) {
			return false;
		}

		$outside = in_array( (string) $by, array( 'dashboard', 'poll' ), true );

		// From outside the sync, only once it has gone quiet.
		if ( $outside ) {
			$idle = self::sync_idle_seconds( $state );
			if ( null !== $idle && $idle < self::COMPLETE_IDLE_SECONDS ) {
				return false;
			}
		}

		// The last import to run completes it. One running is the caller,
		// for an import; from outside, one running has not finished yet.
		if ( self::item_imports_pending() || ( $outside && self::item_imports_running() ) ) {
			return false;
		}

		$mode = (string) ( $state['sync_mode'] ?? 'full' );

		// Only a full sync has read everything up to now, so only a full
		// sync may say so. Finishing a few hand-picked items moved the
		// position the delta sync reads from to the present as well, and
		// every change on eBay since its last window - an hour's worth on a
		// shop in step, far more on one catching up - was never read.
		if ( 'full' !== $mode ) {
			self::update_sync_state( array(
				'status'             => 'complete',
				'last_completed'     => current_time( 'mysql' ),
				'rate_limit_retries' => 0,
			), true );
			TCGiant_Sync_Logger::log( sprintf(
				'%s complete! %d imported, %d errors out of %d total.',
				'delta' === $mode ? 'Delta sync' : 'Sync',
				(int) ( $state['total_processed'] ?? 0 ),
				(int) ( $state['total_errors'] ?? 0 ),
				(int) ( $state['total_queued'] ?? 0 )
			), 'success' );
			return true;
		}

		$key  = self::completion_key( $state );
		$done = array(
			'status'                  => 'complete',
			'last_successful_sync_at' => self::full_sync_position( $state ),
			'rate_limit_retries'      => 0,
		);

		$claimed = self::claim_full_completion( $key );

		// As the table has it now. A newer full sync started since this was
		// read is its own; Emergency Stop pressed since stands, and nothing
		// is queued - Resume Import completes it, with no clean-up.
		$state = self::state_from_table();
		if ( self::completion_key( $state ) !== $key ) {
			return false;
		}
		if ( 'stopped' === (string) ( $state['status'] ?? '' ) ) {
			if ( $claimed ) {
				TCGiant_Sync_Logger::log( 'Full sync: Emergency Stop was pressed as it completed, so it stays stopped. Resume Import completes it.' );
			}
			return false;
		}

		// Completed already, by another request. Only put back as it was
		// left where something has put it back in its import phase since.
		if ( ! $claimed ) {
			if ( ! self::in_import_phase( $state ) ) {
				return false;
			}
			self::update_sync_state( $done, true );
			return true;
		}

		$scan  = self::scan_key( $state );
		$clean = ! empty( $state['scan_complete_clean'] )
			&& ! ( '' !== $scan && $scan === (string) ( $state['scan_ids_lost'] ?? '' ) );

		self::update_sync_state( array_merge( $done, array(
			'last_completed'    => current_time( 'mysql' ),
			// For start_delta_sync()'s wait for the clean-up, as a plain
			// timestamp: last_completed is the site's local time.
			'last_completed_ts' => time(),
		) ), true );

		// That was the week's full sync: the weekly one's retries, if it
		// was turned away while this one seemed dead, end (3.30.2 fix
		// round 1), as they do when a full sync starts.
		self::end_weekly_retries();

		$inline = (int) ( $state['scan_inline'] ?? 0 );
		TCGiant_Sync_Logger::log( sprintf(
			'Sync complete! %d listings found, %d imported (%d as the scan read them, %d of the %d it queued for GetItem), %d errors. The delta sync carries on from when this full sync began, %s.',
			(int) ( $state['total_found'] ?? 0 ),
			(int) ( $state['total_processed'] ?? 0 ),
			$inline,
			max( 0, (int) ( $state['total_processed'] ?? 0 ) - $inline ),
			(int) ( $state['total_queued'] ?? 0 ),
			(int) ( $state['total_errors'] ?? 0 ),
			$done['last_successful_sync_at']
		), 'success' );

		if ( ! $clean ) {
			// finalize_scan() has said why, for a list that could not be kept.
			if ( '' === $scan || $scan !== (string) ( $state['scan_ids_lost'] ?? '' ) ) {
				TCGiant_Sync_Logger::log( 'Inventory pruning: not run after this full sync. Its list of live eBay listings is not known to be whole - Emergency Stop was pressed while it imported, or items synced by hand joined it - and pruning against it could take live listings for gone. It runs after the next full sync that completes without either.' );
			}
			return true;
		}

		// Not when the dashboard or the hourly sync (or the weekly full
		// sync, before it starts its own) finishes a sync that nothing in it
		// did: the hourly sync starts the delta straight after, which leaves
		// the clean-up nothing to run on, and a shop's first clean-up stays
		// with its weekly full sync rather than all on the day it updates.
		if ( $outside ) {
			TCGiant_Sync_Logger::log( 'Inventory pruning: runs after the next full sync that finishes on its own, not after this one, which was finished for it.' );
			return true;
		}

		// Nor against a list of live listings read more than
		// PRUNE_MAX_SCAN_AGE ago - a sync paused for weeks, with the
		// automatic sync off: listings have ended and been listed since.
		$read_at = (int) ( $state['scan_finished_at'] ?? 0 );
		if ( $read_at <= 0 ) {
			$read_at = (int) strtotime( (string) ( $state['full_started_at'] ?? '' ) );
		}
		if ( $read_at <= 0 || time() - $read_at > self::PRUNE_MAX_SCAN_AGE ) {
			TCGiant_Sync_Logger::log( sprintf(
				'Inventory pruning: not run after this full sync, which read your eBay listings more than %d days ago: its list of them is too old to prune against. It runs after the next full sync.',
				(int) ( self::PRUNE_MAX_SCAN_AGE / 86400 )
			) );
			return true;
		}

		// Once: not beside one already waiting.
		if ( ! function_exists( 'as_next_scheduled_action' )
			|| false === as_next_scheduled_action( 'tcgiant_sync_prune_orphans', array(), self::GROUP_SCAN ) ) {
			as_enqueue_async_action( 'tcgiant_sync_prune_orphans', array(), self::GROUP_SCAN );
		}
		TCGiant_Sync_Logger::log( sprintf(
			'Inventory pruning: queued. It asks eBay about each linked product whose listing this full sync did not see, at most %d calls a run, and changes a product only to match eBay: stock is only ever lowered, never raised, to what the listing has left, live or ended; a listing eBay no longer has, or will not describe, is marked ended with its stock unchanged; a sold-out product goes to the trash only if "Remove products when their eBay listing sells out?" is Yes (the default), never one pushed from here or in a preserved category. Nothing changes if more than %d%% of linked products would need checking.',
			self::PRUNE_CONFIRM_PER_RUN,
			(int) round( self::PRUNE_MAX_RATIO * 100 )
		) );

		return true;
	}

	/**
	 * Whether a sync is in its import phase, where complete_sync() may
	 * finish it: "importing" - or, for any but a delta, "rate_limited" (an
	 * import put off by eBay's rate limit) or "limit_reached" (one held back
	 * by the free limit), once a full sync's scan has read every page. Under
	 * those two a scan still reading pages is at work. A delta says either
	 * of them of itself, and completes its own windows; one from before 3.27
	 * said "importing" as it imported.
	 *
	 * @param array $state Sync state.
	 * @return bool
	 */
	private static function in_import_phase( array $state ) {
		$status = (string) ( $state['status'] ?? '' );

		if ( 'importing' === $status ) {
			return true;
		}

		$mode = (string) ( $state['sync_mode'] ?? 'full' );
		if ( 'delta' === $mode || ! in_array( $status, array( 'rate_limited', 'limit_reached' ), true ) ) {
			return false;
		}

		return 'full' !== $mode || ! self::scan_unfinished( $state );
	}

	/**
	 * Whether a full sync has read every page and has imports of its own
	 * still to run, which complete it. Neither the hourly sync nor the
	 * weekly full sync starts over one (3.30.0): they waited only on one
	 * saying "importing", and one an import's rate limit had made
	 * "rate_limited" was replaced, the import eBay had put off cancelled.
	 *
	 * For no longer than IMPORTS_WAIT_SECONDS with nothing recorded: an
	 * import that never runs - Action Scheduler stopped, say - must not hold
	 * the delta off for good. After that they treat it as 3.29.2 did.
	 *
	 * @param array $state Sync state.
	 * @return bool
	 */
	private static function full_imports_waiting( array $state ) {
		if ( 'full' !== (string) ( $state['sync_mode'] ?? 'full' ) || ! self::in_import_phase( $state ) ) {
			return false;
		}

		$idle = self::sync_idle_seconds( $state );
		if ( null === $idle || $idle >= self::IMPORTS_WAIT_SECONDS ) {
			return false;
		}

		return self::item_imports_pending();
	}

	/**
	 * Whether the clean-up a full sync's completion queued has still to
	 * begin its first run, or is in it (not a follow-up run), within
	 * PRUNE_FIRST_WAIT_SECONDS of the completion. After that the delta does
	 * not wait: Action Scheduler not running at all must not hold it off.
	 *
	 * @param array $state Sync state.
	 * @return bool
	 */
	private static function prune_first_waiting( array $state ) {
		if ( 'full' !== (string) ( $state['sync_mode'] ?? 'full' ) || 'complete' !== (string) ( $state['status'] ?? '' ) ) {
			return false;
		}

		// One in the future - the server's clock put back since - counts as
		// over too: it would hold the delta off for as long.
		$at = (int) ( $state['last_completed_ts'] ?? 0 );
		if ( $at <= 0 || $at > time() || time() - $at >= self::PRUNE_FIRST_WAIT_SECONDS ) {
			return false;
		}

		return function_exists( 'as_next_scheduled_action' )
			&& false !== as_next_scheduled_action( 'tcgiant_sync_prune_orphans', array(), self::GROUP_SCAN );
	}

	/**
	 * Whether a delta sync has died, as the hourly sync judges it: still
	 * saying it is at work, with no progress for SYNC_STALL_MINUTES and no
	 * run of it queued.
	 *
	 * @param array $state Sync state.
	 * @return bool
	 */
	private static function delta_has_died( array $state ) {
		return 'delta' === (string) ( $state['sync_mode'] ?? '' )
			&& in_array( (string) ( $state['status'] ?? '' ), array( 'scanning', 'importing' ), true )
			&& self::sync_has_stalled( $state )
			&& ! self::delta_run_queued();
	}

	/**
	 * Whether a full sync has died (3.30.2): "scanning" or "importing", no
	 * progress for SYNC_STALL_MINUTES (sync_has_stalled()), and nothing of it
	 * still to run - no scan batch queued or its backstop due
	 * (scan_still_running()), no import waiting - as delta_has_died() judges
	 * a delta. The weekly full sync's retry does not stand down for one: it
	 * is not the week's full sync.
	 *
	 * @param array $state Sync state.
	 * @return bool
	 */
	private static function full_sync_has_died( array $state ) {
		return 'full' === (string) ( $state['sync_mode'] ?? 'full' )
			&& in_array( (string) ( $state['status'] ?? '' ), array( 'scanning', 'importing' ), true )
			&& self::sync_has_stalled( $state )
			&& ! self::scan_still_running( $state )
			&& ! self::item_imports_pending();
	}

	/**
	 * Which full sync a completion is of: when it began (scan_key()), or, for
	 * a sync from before that was kept, when it started by the site's clock.
	 *
	 * @param array $state Sync state.
	 * @return string
	 */
	private static function completion_key( array $state ) {
		$key = self::scan_key( $state );

		return '' !== $key ? $key : 'started ' . (string) ( $state['started_at'] ?? '' );
	}

	/**
	 * Claim the completion of a full sync for this request: true for the one
	 * request that records it as the full sync last completed
	 * (FULL_COMPLETED_OPTION), false where that is recorded already.
	 *
	 * Written only where the record is still exactly what was read - or,
	 * with none yet, by a plain INSERT, which only one request gets in - as
	 * claim_scan_batch() takes the scan's place. Of two requests that read it
	 * together, one writes it and the other finds it written. Where the
	 * database cannot be written straight to (a harness), or will not take
	 * either write, it is read and written as an option: a completion is
	 * never lost for want of the claim.
	 *
	 * @param string $key completion_key().
	 * @return bool
	 */
	private static function claim_full_completion( $key ) {
		global $wpdb;

		$key = (string) $key;

		if ( isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options )
			&& method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_var' ) ) {
			for ( $try = 0; $try < 3; $try++ ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::FULL_COMPLETED_OPTION ) );

				if ( is_string( $raw ) && $key === (string) maybe_unserialize( $raw ) ) {
					return false;
				}

				if ( null === $raw ) {
					$quiet = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$took = $wpdb->query( $wpdb->prepare(
						"INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )",
						self::FULL_COMPLETED_OPTION,
						$key
					) );
					if ( method_exists( $wpdb, 'suppress_errors' ) ) {
						$wpdb->suppress_errors( $quiet );
					}
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$took = $wpdb->query( $wpdb->prepare(
						"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
						$key,
						self::FULL_COMPLETED_OPTION,
						(string) $raw
					) );
				}

				self::forget_cached_option( self::FULL_COMPLETED_OPTION );

				if ( 1 === (int) $took ) {
					return true;
				}
			}
		}

		if ( $key === (string) get_option( self::FULL_COMPLETED_OPTION, '' ) ) {
			return false;
		}
		update_option( self::FULL_COMPLETED_OPTION, $key, false );

		return true;
	}

	/**
	 * Settle the listings a clean full sync did not see - after asking eBay.
	 *
	 * A product whose listing is missing from the full scan's list is a
	 * question, not an answer. The scan misses live listings: eBay sorts it by
	 * end time, and a Good 'Til Cancelled listing that renews while the scan
	 * runs moves to the back, pulling one the scan had not read onto a page it
	 * already had. On a large catalogue that is dozens a week, and every one of
	 * them used to be trashed while it was still selling on eBay. So each
	 * product is asked about with GetItem first, and only what eBay says is
	 * over is touched.
	 *
	 * What is over is settled exactly as the delta, the hourly check and the
	 * sale check settle an ended listing - settle_ended_listing(): stock is
	 * only ever lowered, to what eBay says the listing has left, and a product leaves only when its
	 * listing sold out and "Remove products when their eBay listing sells out"
	 * allows it, which it never does for a product the shop pushed or one in a
	 * Preserve category. The pruner used to trash everything missing, pushed
	 * or not, setting or not, and zero and unlink preserved products. It has
	 * no trash of its own now.
	 *
	 * Not asked about: products already recorded as ended. Something has
	 * already settled those, or the shop ended them, and a listing that ended
	 * unsold keeps its product and its stock. Nor a product given its listing
	 * since the full sync began, which its scan could not have seen.
	 *
	 * Runs as a chain of short requests, at most PRUNE_CONFIRM_PER_RUN GetItem
	 * calls a run (3.27.6); what a run leaves - not asked yet, or eBay did not
	 * answer - is asked about again by a follow-up run an hour on, up to
	 * PRUNE_FOLLOW_UP_ROUNDS of them. Gated as before on a clean scan, a
	 * non-empty list and the PRUNE_MAX_RATIO share - now of the products it
	 * would have to ask about.
	 *
	 * Called with $follow_up by its own Action Scheduler action, for the
	 * products an earlier run left (PRUNE_PENDING_OPTION).
	 *
	 * @param bool $follow_up Whether this is a follow-up run.
	 */
	public function prune_orphaned_items( $follow_up = false ) {
		TCGiant_Sync_Runtime::raise_time_limit( 300 );
		TCGiant_Sync_Runtime::watch( 'Inventory pruning', array( __CLASS__, 'on_prune_death' ) );
		// Products are saved here - settled, trashed when sold out, or moved
		// on to a relist - as the delta saves them, so the save-loop breaker
		// (3.27.4) and the cache guard (3.27.3) are on for all of it.
		TCGiant_Sync_Runtime::guard_loops();
		TCGiant_Sync_Runtime::guard_cache();

		try {
			$this->run_prune( (bool) $follow_up );
		} finally {
			TCGiant_Sync_Runtime::unguard_cache();
			TCGiant_Sync_Runtime::unguard_loops();
			TCGiant_Sync_Runtime::unwatch();
		}
	}

	/**
	 * PHP has killed a prune. Its list is saved before every check, so the
	 * next request carries on from the listing after the one it died on.
	 *
	 * @param string $message What the death record said.
	 */
	public static function on_prune_death( $message ) {
		$queue = get_option( self::PRUNE_QUEUE_OPTION, array() );

		if ( ! is_array( $queue ) || empty( $queue['items'] ) || self::stop_pressed() || self::prune_superseded( $queue ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		// Step over the one it died on: a listing that kills a request once
		// will do so again, and the sync settles it when it next changes.
		$queue['pos'] = (int) $queue['pos'] + 1;
		$queue['counts']['unread'] = (int) ( $queue['counts']['unread'] ?? 0 ) + 1;
		self::save_prune_queue( $queue );
		as_enqueue_async_action( 'tcgiant_sync_prune_orphans', array(), self::GROUP_SCAN );
	}

	/**
	 * The body of prune_orphaned_items(), watched by it.
	 *
	 * @param bool $follow_up Whether this is a follow-up run.
	 */
	private function run_prune( $follow_up = false ) {
		$queue = get_option( self::PRUNE_QUEUE_OPTION, array() );

		// A list from an earlier full sync, one a newer full sync has since
		// replaced, is not carried on: this one makes its own.
		if ( is_array( $queue ) && isset( $queue['items'], $queue['pos'] ) && self::prune_superseded( $queue ) ) {
			delete_option( self::PRUNE_QUEUE_OPTION );
			$queue = array();
		}

		// Waiting for its follow-up run an hour on (finish_prune()): only that
		// run carries it on. Any other - a sync's completion, say - leaves it.
		if ( is_array( $queue ) && isset( $queue['items'], $queue['pos'] ) && ! empty( $queue['waiting'] ) ) {
			if ( ! $follow_up ) {
				return;
			}
			$queue['waiting'] = 0;
			self::save_prune_queue( $queue );
			TCGiant_Sync_Logger::log( sprintf(
				'Inventory pruning: checking again what an earlier run left (follow-up %d of at most %d): %d listings.',
				(int) ( $queue['round'] ?? 0 ),
				self::PRUNE_FOLLOW_UP_ROUNDS,
				count( (array) $queue['items'] )
			) );
		}

		// Whether this request has moved the list on. Each one must before it
		// may hand on: a request that started over its budget - late in a busy
		// cron run, or on a host already near its memory limit - used to hand
		// on at once, and the next did the same, round and round with nothing
		// checked. As in the delta, every request does at least one.
		$progressed = false;

		if ( ! is_array( $queue ) || ! isset( $queue['items'], $queue['pos'] ) ) {
			// Nothing under way. A follow-up takes up what an earlier run
			// left; any other run decides afresh.
			$queue = $follow_up ? $this->follow_up_prune_queue() : $this->build_prune_queue();
			if ( null === $queue ) {
				return;
			}
			$progressed = true;
		}

		$api     = TCGiant_Sync_API::instance();
		$reserve = (int) ( TCGiant_Sync_API::DAILY_CALL_LIMIT * TCGiant_Sync_API::DAILY_CALL_SOFT_CEILING * self::DELTA_CHASE_BUDGET_SHARE );
		$total   = count( $queue['items'] );

		while ( $queue['pos'] < $total ) {
			if ( self::stop_pressed() ) {
				TCGiant_Sync_Logger::log( sprintf( 'Inventory pruning: stopped as requested after checking %d of %d.', $queue['pos'], $total ) );
				delete_option( self::PRUNE_QUEUE_OPTION );
				return;
			}

			if ( self::prune_superseded( $queue ) ) {
				TCGiant_Sync_Logger::log( 'Inventory pruning: a newer full sync has started, which makes its own list. This one stops here.' );
				return;
			}

			$why = '';
			if ( $progressed ) {
				TCGiant_Sync_Runtime::release_memory();
				$why = TCGiant_Sync_Runtime::over_budget();
			}
			if ( '' !== $why ) {
				self::save_prune_queue( $queue );
				as_enqueue_async_action( 'tcgiant_sync_prune_orphans', array(), self::GROUP_SCAN );
				TCGiant_Sync_Logger::log( sprintf( 'Inventory pruning: %d of %d checked; carrying on in a fresh request (%s).', $queue['pos'], $total, $why ) );
				return;
			}

			if ( $api->get_remaining_daily_budget() < $reserve ) {
				TCGiant_Sync_Logger::warning( sprintf(
					'Inventory pruning: stopped with %d of %d still to check, to leave the day\'s eBay calls for the sync itself. They are checked after the next full sync.',
					$total - $queue['pos'],
					$total
				) );
				$this->finish_prune( $queue );
				return;
			}

			// So many GetItem calls a run, every one the pruner makes counted;
			// the rest wait for a run of their own an hour on.
			if ( (int) ( $queue['asked'] ?? 0 ) >= self::PRUNE_CONFIRM_PER_RUN ) {
				$this->finish_prune( $queue, sprintf( 'eBay is asked about %d a run', self::PRUNE_CONFIRM_PER_RUN ) );
				return;
			}

			list( $product_id, $item_id ) = $queue['items'][ $queue['pos'] ];
			TCGiant_Sync_Runtime::context( sprintf( 'eBay item %s, WC #%d', $item_id, $product_id ) );

			// Saved before the call, so a request killed during it is known.
			self::save_prune_queue( $queue );

			$calls   = 0;
			$verdict = $this->check_prune_candidate( (int) $product_id, (string) $item_id, $calls );
			self::report_cache_guard( (string) $item_id, 'Inventory pruning' );

			$queue['asked'] = (int) ( $queue['asked'] ?? 0 ) + $calls;

			// eBay's call limit or the day's budget, or no token to ask with:
			// nothing more is asked this run. This one and the rest are asked
			// about again by the follow-up an hour on.
			if ( 'halt' === $verdict || 'no_token' === $verdict ) {
				TCGiant_Sync_Logger::warning( sprintf(
					'halt' === $verdict
						? 'Inventory pruning: eBay\'s call limit reached after %d of %d.'
						: 'Inventory pruning: there is no valid eBay token, after %d of %d.',
					$queue['pos'],
					$total
				) );
				$this->finish_prune( $queue, 'halt' === $verdict ? 'eBay\'s call limit, or the day\'s API budget, was reached' : 'there is no valid eBay token' );
				return;
			}

			$progressed = true;
			$queue['pos']++;
			$queue['counts'][ $verdict ] = ( $queue['counts'][ $verdict ] ?? 0 ) + 1;
			$queue['unread_run']         = 'unread' === $verdict ? (int) ( $queue['unread_run'] ?? 0 ) + 1 : 0;

			// eBay did not answer about it: kept, and asked about again by the
			// follow-up an hour on.
			if ( 'unread' === $verdict ) {
				$queue['left'][] = array( (int) $product_id, (string) $item_id );
			}

			// Live, missed by the scan: the first few named in what the run
			// says (3.27.6), so the shop can look one up on eBay.
			if ( 'live' === $verdict && count( (array) ( $queue['live_ids'] ?? array() ) ) < 5 ) {
				$queue['live_ids'][] = (string) $item_id;
			}

			if ( $queue['unread_run'] >= self::PRUNE_UNREAD_STOP ) {
				TCGiant_Sync_Logger::warning( sprintf(
					'Inventory pruning: stopped after eBay failed to answer %d times in a row. Nothing was changed for those.',
					$queue['unread_run']
				) );
				$this->finish_prune( $queue, sprintf( 'eBay did not answer %d times in a row', $queue['unread_run'] ) );
				return;
			}

			$live  = (int) ( $queue['counts']['live'] ?? 0 );
			$asked = $queue['pos'] - (int) ( $queue['counts']['skipped'] ?? 0 );

			if ( $asked >= self::PRUNE_STOP_SAMPLE && $live >= $asked * self::PRUNE_STOP_LIVE_SHARE ) {
				// A large Good 'Til Cancelled store sees this most weeks: the
				// scan misses listings that renew while it runs, and they are
				// all still live. Listings missed scan after scan - the ones
				// that have really ended - are asked about first, so stopping
				// here costs little. Not an error.
				TCGiant_Sync_Logger::log( sprintf(
					'Inventory pruning: %d of the first %d listings the full sync did not see are still live on eBay - the scan missed them while it ran - so the rest are left for a later full sync rather than spending eBay calls on them now.',
					$live,
					$asked
				) );
				$this->finish_prune( $queue );
				return;
			}
		}

		$this->finish_prune( $queue, '' );
	}

	/**
	 * Work out which products to ask eBay about, or null when there is nothing
	 * the pruner may do.
	 *
	 * @return array|null
	 */
	private function build_prune_queue() {
		$state = self::get_sync_state();

		// A full run decides afresh: what a 3.27.6 clean-up left to ask about
		// again goes with it (PRUNE_PENDING_OPTION).
		delete_option( self::PRUNE_PENDING_OPTION );

		if ( empty( $state['scan_complete_clean'] ) || 'full' !== ( $state['sync_mode'] ?? 'full' ) ) {
			TCGiant_Sync_Logger::warning(
				'Inventory Pruning: Skipped — the last scan did not complete cleanly. '
				. 'Run a full sync to completion before orphaned products can be retired.'
			);
			return null;
		}

		$active_ids = get_option( self::ACTIVE_IDS_OPTION, array() );
		if ( ! is_array( $active_ids ) || empty( $active_ids ) ) {
			TCGiant_Sync_Logger::warning(
				'Inventory Pruning: Skipped — no active eBay Item IDs were recorded during the scan. '
				. 'Refusing to prune, since an empty list is indistinguishable from a failed scan.'
			);
			return null;
		}

		// O(1) membership test. in_array() over a 10k-element list, once per
		// product, is 100M string comparisons on a large catalogue.
		$active_lookup = array_flip( array_map( 'strval', $active_ids ) );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// One row per product and listing, however many copies of each meta
		// key a product has collected: MAX() picks the one value
		// update_post_meta() writes to them all.
		$rows = $wpdb->get_results(
			"SELECT pm.post_id, pm.meta_value AS ebay_id,
			        COALESCE( MAX( st.meta_value ), '' ) AS listing_status,
			        COALESCE( MAX( ss.meta_value ), '' ) AS stock_status,
			        COALESCE( MAX( ck.meta_value ), '0' ) AS checked,
			        COALESCE( MAX( mi.meta_value ), '0' ) AS missed
			 FROM {$wpdb->postmeta} pm
			 JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 LEFT JOIN {$wpdb->postmeta} st ON st.post_id = pm.post_id AND st.meta_key = '_ebay_listing_status'
			 LEFT JOIN {$wpdb->postmeta} ss ON ss.post_id = pm.post_id AND ss.meta_key = '_stock_status'
			 LEFT JOIN {$wpdb->postmeta} ck ON ck.post_id = pm.post_id AND ck.meta_key = '_ebay_prune_checked'
			 LEFT JOIN {$wpdb->postmeta} mi ON mi.post_id = pm.post_id AND mi.meta_key = '_ebay_prune_missed'
			 WHERE pm.meta_key = '_ebay_item_id' AND pm.meta_value != ''
			   AND p.post_type = 'product' AND p.post_status NOT IN ( 'trash', 'auto-draft' )
			 GROUP BY pm.post_id, pm.meta_value"
		);

		$total_linked = count( $rows );
		$candidates   = array();
		$known_ended  = 0;

		foreach ( $rows as $row ) {
			if ( isset( $active_lookup[ (string) $row->ebay_id ] ) ) {
				// Seen this time: a miss last time was the scan's, not eBay's.
				if ( (int) $row->missed > 0 ) {
					delete_post_meta( (int) $row->post_id, '_ebay_prune_missed' );
				}
				continue;
			}
			if ( 'Ended' === (string) $row->listing_status ) {
				$known_ended++;
				continue;
			}
			$candidates[] = $row;
		}

		$count = count( $candidates );

		if ( 0 === $count ) {
			TCGiant_Sync_Logger::log( sprintf(
				'Inventory Pruning: No orphaned products found. Every linked product\'s listing was seen live, or is already recorded as ended (%d), so eBay is not asked about any.',
				$known_ended
			) );
			delete_option( self::ACTIVE_IDS_OPTION );
			return null;
		}

		/** Documented at its first use; the share is now of the products asked about. */
		$max_ratio = (float) apply_filters( 'tcgiant_sync_prune_max_ratio', self::PRUNE_MAX_RATIO, $count, $total_linked );

		if ( $total_linked > 0 && $max_ratio > 0 && ( $count / $total_linked ) > $max_ratio ) {
			TCGiant_Sync_Logger::error( sprintf(
				'Inventory Pruning: ABORTED — the full sync did not see the listings of %d of %d eBay-linked products (%.1f%%, limit %.0f%%). '
				. 'This normally means the scan was incomplete. Nothing was changed and eBay was not asked about them. '
				. 'Re-run a full sync; if that many really have ended, raise the limit with the tcgiant_sync_prune_max_ratio filter.',
				$count,
				$total_linked,
				( $count / $total_linked ) * 100,
				$max_ratio * 100
			) );
			return null;
		}

		// Not a product given its listing since this full sync began (3.27.5).
		// The pruner runs once the last import the sync queued has run, hours
		// after the scan on a large catalogue, and the active list holds only
		// what the scan's pages held: a product pushed, relisted by hand or by
		// Auto-Relist, or linked to a new listing in the meantime - or during
		// the scan, after its page was read - has an item number that list
		// never saw. Left alone, without a call: its listing is new.
		//
		// Kept by when it was listed, _ebay_start_time against the sync's
		// start in UTC (full_started_at), or pushed, _ebay_export_last_pushed
		// against started_at - both the site's local time, as WordPress writes
		// them - from an hour before, for the hour a clock going back repeats.
		// A product with neither date is judged as before.
		$kept_new     = 0;
		$listed_since = strtotime( (string) ( $state['full_started_at'] ?? '' ) );
		$local_start  = date_create( (string) ( $state['started_at'] ?? '' ), new DateTimeZone( 'UTC' ) );
		$pushed_since = ( '' !== (string) ( $state['started_at'] ?? '' ) && $local_start ) ? $local_start->modify( '-1 hour' )->format( 'Y-m-d H:i:s' ) : '';
		foreach ( $candidates as $key => $row ) {
			$listed = strtotime( (string) get_post_meta( (int) $row->post_id, '_ebay_start_time', true ) );
			$pushed = (string) get_post_meta( (int) $row->post_id, '_ebay_export_last_pushed', true );
			if ( ( false !== $listed_since && false !== $listed && $listed >= $listed_since )
				|| ( '' !== $pushed_since && '' !== $pushed && $pushed >= $pushed_since ) ) {
				unset( $candidates[ $key ] );
				$kept_new++;
			}
		}
		$candidates = array_values( $candidates );

		if ( empty( $candidates ) ) {
			TCGiant_Sync_Logger::log( sprintf(
				'Inventory pruning: nothing to check. Kept %d listed or pushed since the full sync began, which its scan could not have seen.',
				$kept_new
			) );
			delete_option( self::ACTIVE_IDS_OPTION );
			return null;
		}

		// When each product's current run of misses began. A listing the scan
		// misses because it renewed mid-scan is seen again next time; one that
		// has really ended is missed every time.
		foreach ( $candidates as $row ) {
			if ( (int) $row->missed <= 0 ) {
				$row->missed = time();
				update_post_meta( (int) $row->post_id, '_ebay_prune_missed', $row->missed );
			}
		}

		// In stock first: those are the ones that can be sold on the website
		// after eBay has sold them. Then those not yet checked during their
		// run of misses, longest run first - so a listing missed scan after
		// scan, which has most likely ended, is asked about before one the
		// scan missed once while it renewed. Then least recently checked.
		usort( $candidates, function ( $a, $b ) {
			$a_out = 'outofstock' === (string) $a->stock_status ? 1 : 0;
			$b_out = 'outofstock' === (string) $b->stock_status ? 1 : 0;
			if ( $a_out !== $b_out ) {
				return $a_out <=> $b_out;
			}
			$a_done = (int) $a->checked >= (int) $a->missed ? 1 : 0;
			$b_done = (int) $b->checked >= (int) $b->missed ? 1 : 0;
			if ( $a_done !== $b_done ) {
				return $a_done <=> $b_done;
			}
			if ( 0 === $a_done && (int) $a->missed !== (int) $b->missed ) {
				return (int) $a->missed <=> (int) $b->missed;
			}
			$by_check = (int) $a->checked <=> (int) $b->checked;
			return 0 !== $by_check ? $by_check : ( (int) $a->post_id <=> (int) $b->post_id );
		} );

		$queue = array(
			'scan'        => (string) ( $state['full_started_at'] ?? '' ),
			'items'       => array_map( function ( $row ) {
				return array( (int) $row->post_id, (string) $row->ebay_id );
			}, $candidates ),
			'pos'         => 0,
			'counts'      => array(),
			'unread_run'  => 0,
			'asked'       => 0,
			'left'        => array(),
			'round'       => 0,
			'waiting'     => 0,
			'candidates'  => count( $candidates ),
			'linked'      => $total_linked,
			'known_ended' => $known_ended,
		);

		self::save_prune_queue( $queue );
		delete_option( self::ACTIVE_IDS_OPTION );

		TCGiant_Sync_Logger::log( sprintf(
			'Inventory pruning: the full sync did not see the listings of %d of %d linked products (%d more are already recorded as ended). Asking eBay about %d before anything is changed, %d a run.%s',
			$count,
			$total_linked,
			$known_ended,
			count( $queue['items'] ),
			self::PRUNE_CONFIRM_PER_RUN,
			$kept_new > 0 ? sprintf( ' Kept %d listed or pushed since the full sync began, which its scan could not have seen.', $kept_new ) : ''
		) );

		return $queue;
	}

	/**
	 * Ask eBay about one product the full sync did not see, and act on the
	 * answer.
	 *
	 * Every GetItem it makes is added to $calls - the candidate's own, which
	 * is also the old listing's answer an adoption needs (handed to
	 * adopt_relist(), so eBay is not asked again), and its relist's - for the
	 * run's PRUNE_CONFIRM_PER_RUN.
	 *
	 * @param int    $product_id Product.
	 * @param string $item_id    The listing it was linked to when the list was made.
	 * @param int    $calls      GetItem calls made, added to.
	 * @return string skipped|live|ended|relisted|gone|unread|halt|no_token
	 */
	private function check_prune_candidate( $product_id, $item_id, &$calls = 0 ) {
		// The list was made at the start; things move while it is worked
		// through. A product trashed, relinked or settled since is not ours.
		if ( 'trash' === get_post_status( $product_id )
			|| (string) get_post_meta( $product_id, '_ebay_item_id', true ) !== $item_id
			|| 'Ended' === (string) get_post_meta( $product_id, '_ebay_listing_status', true ) ) {
			return 'skipped';
		}

		TCGiant_Sync_Runtime::stage( 'asking eBay about the listing (GetItem)' );
		$calls++;
		$response = TCGiant_Sync_API::instance()->get_item( $item_id );

		if ( is_wp_error( $response ) ) {
			// The day's calls, or eBay's limit: try this one again later. Not
			// eBay's 10007, which comes back as a rate limit too but can be
			// one listing's for good, and waiting for it would hold the prune
			// on the same listing until the next full sync.
			if ( self::is_out_of_calls( $response ) ) {
				return 'halt';
			}

			// No token to ask with: every other call would fail the same way.
			if ( 'no_token' === $response->get_error_code() ) {
				return 'no_token';
			}

			// eBay never answered about this listing - no token, no connection,
			// an error page - so it has not really been checked, and keeps its
			// place near the front for next time.
			if ( ! in_array( $response->get_error_code(), array( 'no_token', 'http_request_failed', 'invalid_xml' ), true ) ) {
				update_post_meta( $product_id, '_ebay_prune_checked', time() );
			}

			// 17: "This item cannot be accessed because the listing has been
			// deleted or you are not the seller." Anything else may be passing.
			if ( self::EBAY_ITEM_NOT_ACCESSIBLE !== self::ebay_error_code( $response ) ) {
				return 'unread';
			}

			return $this->retire_unreadable( $product_id, $item_id, 'eBay says the listing has been deleted or is not this seller\'s' );
		}

		$item = isset( $response['Item'] ) && is_array( $response['Item'] ) ? $response['Item'] : null;
		update_post_meta( $product_id, '_ebay_prune_checked', time() );

		if ( null === $item ) {
			return 'unread';
		}

		$status = (string) ( $item['SellingStatus']['ListingStatus'] ?? '' );

		// Live. The scan missed it while it ran. Note when it next renews, as
		// the hourly check does - and, since a scan that missed it may have
		// missed a sale on it too, lower the stock to what eBay says is left,
		// never raise it, as the sale check does. A variation listing's
		// figures cover the whole listing, so those are left to the delta.
		if ( 'Active' === $status ) {
			if ( ! empty( $item['ListingDetails']['EndTime'] ) ) {
				update_post_meta( $product_id, '_ebay_end_time', $item['ListingDetails']['EndTime'] );
			}
			TCGiant_Sync_Inventory::note_listing_type( $product_id, $item_id, $item['ListingType'] ?? '' );
			if ( empty( $item['Variations'] ) && isset( $item['Quantity'], $item['SellingStatus']['QuantitySold'] ) ) {
				TCGiant_Sync_Runtime::stage( 'bringing the stock down to what eBay has left' );
				$before = wc_get_product( $product_id );
				$before = $before ? $before->get_stock_quantity() : null;
				// eBay's sales reaching the stock, as order sync's settle: the
				// stock push must not take them off again (3.28.0). Written
				// with the stock, and once (release fix round 4).
				$left   = max( 0, (int) $item['Quantity'] - (int) $item['SellingStatus']['QuantitySold'] );
				$sold_n = (int) $item['SellingStatus']['QuantitySold'];
				$done   = (object) array( 'absorbed' => false );
				$absorb = function ( $now ) use ( $done, $product_id, $item_id, $sold_n, $before, $left ) {
					$done->absorbed = true;
					TCGiant_Sync_Inventory::absorb_sold( $product_id, $item_id, '', $sold_n, (int) $before - (int) $now, $left );
				};
				// Not to eBay's figure where eBay was sent less than the stock
				// (3.45.0): its sales since the record only.
				$buffer = null !== $before ? self::stock_beside_buffer( $product_id, $item_id, '', $left, $sold_n ) : null;
				$now    = TCGiant_Sync_Inventory::lower_stock_to( $product_id, null !== $buffer ? $buffer : (int) $item['Quantity'] - (int) $item['SellingStatus']['QuantitySold'], null === $before ? null : $absorb );
				if ( null !== $before && null !== $now && ! $done->absorbed ) {
					$absorb( $now );
				}
				// A cap topped up after eBay's sales (fix round 1, H3): a
				// raise (fix round 2, R2-M1).
				if ( null !== $buffer && null !== $before && null !== $now && $now < (int) $before && $left < self::sent_of( $product_id, (int) $now ) ) {
					TCGiant_Sync_Inventory::queue_top_up( $product_id );
				}
				if ( null !== $before && null !== $now && $now < (int) $before ) {
					TCGiant_Sync_Logger::log( sprintf(
						'Inventory pruning: WC #%d lowered from %d to %d, which is what eBay item %s has left.',
						$product_id,
						(int) $before,
						$now,
						$item_id
					) );
				}
			}
			return 'live';
		}

		// Relisted on eBay as a new listing. If no product has the relist yet -
		// the scan did not see it, or it has not been imported - the product
		// is moved on to it here, with the same checks as anywhere else, and
		// then checked against it, as the sale check would. If the relist
		// cannot be read, the product is left for the next full sync.
		//
		// Otherwise nothing will ever move this product on to the relist:
		// another product has it, or the checks decline it. Then its own
		// listing is settled below, like any other that ended. So is a single
		// item that sold, without asking about the relist at all: one of those
		// is never moved on - see TCGiant_Sync_Mapper::relist_parent_product().
		$new_id      = ! empty( $item['ListingDetails']['RelistedItemID'] ) && is_scalar( $item['ListingDetails']['RelistedItemID'] )
			? (string) $item['ListingDetails']['RelistedItemID']
			: '';
		$sold_single = isset( $item['Quantity'], $item['SellingStatus']['QuantitySold'] )
			&& (int) $item['Quantity'] <= 1 && (int) $item['SellingStatus']['QuantitySold'] >= 1;

		// Nor for a listing on another eBay site, when the shop imports only
		// its own: its relist is on that site too, and nothing is moved on to
		// it (TCGiant_Sync_Mapper::adopt_relist()), so it is not asked about.
		if ( '' !== $new_id && TCGiant_Sync_Sites::leaves_out( TCGiant_Sync_Sites::site_of( $item ) ) ) {
			$new_id = '';
		}

		if ( '' !== $new_id && ! $sold_single ) {
			$holder = self::find_any_product_for_item( $new_id );

			if ( ! $holder ) {
				TCGiant_Sync_Runtime::stage( 'asking eBay about its relist (GetItem)' );
				$calls++;
				$relist = TCGiant_Sync_API::instance()->get_item( $new_id );

				if ( is_wp_error( $relist ) || empty( $relist['Item'] ) || ! is_array( $relist['Item'] ) ) {
					if ( self::is_out_of_calls( $relist ) ) {
						return 'halt';
					}

					TCGiant_Sync_Logger::log( sprintf(
						'Inventory pruning: eBay item %s was relisted as %s, which could not be read (%s). WC #%d is left as it is for now.',
						$item_id,
						$new_id,
						is_wp_error( $relist ) ? $relist->get_error_message() : 'eBay returned nothing',
						$product_id
					) );
					return 'unread';
				}

				$new     = $relist['Item'] + array( 'ItemID' => $new_id );
				TCGiant_Sync_Runtime::stage( 'moving the product on to its relist' );
				$adopted = (int) TCGiant_Sync_Mapper::instance()->adopt_relist( $new, 'Inventory pruning', $item + array( 'ItemID' => $item_id ) );

				if ( $adopted ) {
					if ( ! self::is_live_listing( $new ) ) {
						self::settle_ended_listing( $adopted, $new, (string) $new['SellingStatus']['ListingStatus'], 'Inventory pruning' );
					} elseif ( empty( $new['Variations'] ) && isset( $new['Quantity'], $new['SellingStatus']['QuantitySold'] ) ) {
						// Not to eBay's figure where the relist carries a buffer's
						// (3.45.0): its sales since its record only.
						$buffer = self::stock_beside_buffer( $adopted, (string) $new_id, '', max( 0, (int) $new['Quantity'] - (int) $new['SellingStatus']['QuantitySold'] ), (int) $new['SellingStatus']['QuantitySold'] );
						// Its record moves on with the sales it takes off (fix
						// round 1, review 1's M3), as the live listing's above:
						// the sale check after it does not take them again.
						$new_sold = (int) $new['SellingStatus']['QuantitySold'];
						$new_left = max( 0, (int) $new['Quantity'] - $new_sold );
						$new_was  = wc_get_product( $adopted );
						$new_was  = $new_was && $new_was->managing_stock() ? (int) $new_was->get_stock_quantity() : null;
						$new_rec  = null !== $buffer && null !== $new_was
							? function ( $now ) use ( $adopted, $new_id, $new_sold, $new_was, $new_left ) {
								TCGiant_Sync_Inventory::absorb_sold( $adopted, (string) $new_id, '', $new_sold, (int) $new_was - (int) $now, $new_left );
							}
							: null;
						$now    = TCGiant_Sync_Inventory::lower_stock_to( $adopted, null !== $buffer ? $buffer : (int) $new['Quantity'] - (int) $new['SellingStatus']['QuantitySold'], $new_rec );
						if ( null !== $now ) {
							TCGiant_Sync_Logger::log( sprintf(
								'Inventory pruning: eBay item %s - WC #%d stock now %d (eBay: %d listed, %d sold).',
								$new_id,
								$adopted,
								$now,
								(int) $new['Quantity'],
								(int) $new['SellingStatus']['QuantitySold']
							) );
						}
					}
					return 'relisted';
				}
			} else {
				TCGiant_Sync_Logger::log( sprintf(
					'Inventory pruning: eBay item %s was relisted as %s, which WC #%d follows, so WC #%d is settled from its own listing.',
					$item_id,
					$new_id,
					$holder,
					$product_id
				) );
			}
		}

		// eBay keeps a listing's details for 90 days after it ends, then
		// answers without them.
		if ( '' === $status ) {
			return $this->retire_unreadable( $product_id, $item_id, 'eBay no longer reports its details, which it drops 90 days after a listing ends' );
		}

		// Over, but without the figures to settle it: asking again would only
		// spend another call for the same answer.
		if ( ! isset( $item['Quantity'], $item['SellingStatus']['QuantitySold'] ) ) {
			return $this->retire_unreadable( $product_id, $item_id, 'eBay no longer reports how many sold' );
		}

		$item['ItemID'] = $item_id;
		self::settle_ended_listing( $product_id, $item, $status, 'Inventory pruning' );

		return 'ended';
	}

	/**
	 * A listing eBay will not describe: recorded as ended, stock untouched.
	 *
	 * With no figures there is nothing to settle, and the hourly check makes
	 * the same call for the same answer. In stock, it shows on Stock Review.
	 *
	 * @param int    $product_id Product.
	 * @param string $item_id    Listing.
	 * @param string $because    For the log.
	 * @return string 'gone'
	 */
	private function retire_unreadable( $product_id, $item_id, $because ) {
		update_post_meta( $product_id, '_ebay_listing_status', 'Ended' );
		// Which listing it was, so Auto-Relist does not try a listing eBay no
		// longer has, every day. A relist or relink changes _ebay_item_id, and
		// the mark no longer matches.
		update_post_meta( $product_id, '_ebay_unreadable_item', (string) $item_id );

		TCGiant_Sync_Logger::warning( sprintf(
			'Inventory pruning: WC #%d is linked to eBay item %s, which the full sync did not see and %s. Marked ended with its stock unchanged; if it is still in stock, Stock Review lists it.',
			$product_id,
			$item_id,
			$because
		) );

		return 'gone';
	}

	/**
	 * The first eBay error number in an API error, or ''.
	 *
	 * @param WP_Error $error From TCGiant_Sync_API.
	 * @return string
	 */
	private static function ebay_error_code( $error ) {
		$data   = $error->get_error_data();
		$errors = is_array( $data ) && isset( $data['Errors'] ) ? $data['Errors'] : array();

		if ( isset( $errors[0] ) && is_array( $errors[0] ) ) {
			$errors = $errors[0];
		}

		return isset( $errors['ErrorCode'] ) ? (string) $errors['ErrorCode'] : '';
	}

	/**
	 * Say what a prune run did, and either forget its list or keep what it
	 * left for the follow-up run an hour on (3.27.6).
	 *
	 * Left: the products not asked about yet, when the run stopped for its
	 * PRUNE_CONFIRM_PER_RUN, eBay's call limit, no token or eBay not
	 * answering, and those eBay did not answer about. They stay in the list,
	 * waiting for the follow-up, while there are PRUNE_FOLLOW_UP_ROUNDS left;
	 * after that, for the next full sync's clean-up. A run stopped to keep the
	 * day's calls for the sync, or because nearly everything it asked about
	 * was live, leaves the rest to the next full sync.
	 *
	 * @param array       $queue The prune's list and counts.
	 * @param string|null $why   Why the run stopped with some left - '' when
	 *                           it reached the end of its list - or null when
	 *                           the rest wait for the next full sync.
	 */
	private function finish_prune( array $queue, $why = null ) {
		$c      = isset( $queue['counts'] ) && is_array( $queue['counts'] ) ? $queue['counts'] : array();
		$items  = isset( $queue['items'] ) && is_array( $queue['items'] ) ? array_values( $queue['items'] ) : array();
		$pos    = min( count( $items ), (int) ( $queue['pos'] ?? 0 ) );
		$unread = isset( $queue['left'] ) && is_array( $queue['left'] ) ? array_values( $queue['left'] ) : array();
		$round  = (int) ( $queue['round'] ?? 0 );

		$left = array();
		if ( null !== $why ) {
			$left = array_merge( array_slice( $items, $pos ), $unread );
			if ( '' === $why ) {
				$why = 'eBay did not answer for some';
			}
		}
		$again = ! empty( $left ) && $round < self::PRUNE_FOLLOW_UP_ROUNDS && function_exists( 'as_schedule_single_action' );

		// Live listings the scan missed, kept: said as 3.27.6 says it, with
		// the first few item numbers.
		$live = (int) ( $c['live'] ?? 0 );
		if ( $live > 0 ) {
			$named = array_slice( (array) ( $queue['live_ids'] ?? array() ), 0, 5 );
			TCGiant_Sync_Logger::warning( sprintf(
				'Inventory Pruning: %d listings missing from the scan are still live on eBay (%s%s), so their products are kept. A listing that renews while a full sync reads the listings can drop out of its pages.',
				$live,
				implode( ', ', $named ),
				$live > count( $named ) ? ', ...' : ''
			) );
		}

		TCGiant_Sync_Logger::log( sprintf(
			'Inventory pruning%s: asked eBay about %d of the %d listings %s. %d had ended and were settled as any ended listing is; %d still live (missed by the scan while it ran) and kept, their stock lowered where eBay had fewer left; %d no longer on eBay, marked ended with stock unchanged; %d relisted; %d could not be read; %d changed since the list was made. %s',
			$round > 0 ? sprintf( ' (follow-up %d of at most %d)', $round, self::PRUNE_FOLLOW_UP_ROUNDS ) : '',
			$pos,
			count( $items ),
			$round > 0 ? 'an earlier run left to check again' : 'the full sync did not see',
			(int) ( $c['ended'] ?? 0 ),
			(int) ( $c['live'] ?? 0 ),
			(int) ( $c['gone'] ?? 0 ),
			(int) ( $c['relisted'] ?? 0 ),
			(int) ( $c['unread'] ?? 0 ),
			(int) ( $c['skipped'] ?? 0 ),
			$again
				? sprintf( '%d are asked about again in an hour.', count( $left ) )
				: sprintf( '%d wait for the next full sync.', count( $items ) - $pos + count( $unread ) )
		), 'success' );

		if ( $again ) {
			$queue = array_merge( $queue, array(
				'items'      => $left,
				'pos'        => 0,
				'counts'     => array(),
				'unread_run' => 0,
				'asked'      => 0,
				'left'       => array(),
				'live_ids'   => array(),
				'round'      => $round + 1,
				'waiting'    => time() + self::PRUNE_FOLLOW_UP_SECONDS,
				'candidates' => count( $left ),
			) );
			self::save_prune_queue( $queue );
			as_schedule_single_action( time() + self::PRUNE_FOLLOW_UP_SECONDS, 'tcgiant_sync_prune_orphans', array( 'follow_up' => true ), self::GROUP_SCAN );

			TCGiant_Sync_Logger::warning( sprintf(
				'Inventory Pruning: %d products kept for now, their listings not yet confirmed as ended on eBay (%s). They are checked again in an hour.',
				count( $left ),
				$why
			) );
			return;
		}

		if ( ! empty( $left ) ) {
			TCGiant_Sync_Logger::warning( sprintf(
				'Inventory Pruning: %d products kept for now, their listings not yet confirmed as ended on eBay (%s). They are left for the clean-up after the next full sync.',
				count( $left ),
				$why
			) );
		}

		delete_option( self::PRUNE_QUEUE_OPTION );
	}

	/**
	 * A follow-up run's list, from what a 3.27.6 clean-up left to ask eBay
	 * about again (PRUNE_PENDING_OPTION), or null.
	 *
	 * 3.28.0 keeps what a run leaves in its own list (finish_prune()); this
	 * takes up what an update from 3.27.6 found waiting, with its follow-up
	 * still queued. Only for the full sync whose clean-up left them, while it
	 * is still the last one and every page of it is read: its list of live
	 * listings is the one these were missing from. Any other, they are
	 * dropped, and that sync's own clean-up decides.
	 *
	 * @return array|null
	 */
	private function follow_up_prune_queue() {
		$pending = get_option( self::PRUNE_PENDING_OPTION, array() );
		if ( ! is_array( $pending ) || empty( $pending['rows'] ) ) {
			return null;
		}

		$state   = self::state_from_table();
		$made_by = (string) ( $pending['scan'] ?? '' );
		if ( '' === $made_by || $made_by !== (string) ( $state['full_started_at'] ?? '' ) || $made_by !== (string) ( $state['scan_finished'] ?? '' ) ) {
			delete_option( self::PRUNE_PENDING_OPTION );
			TCGiant_Sync_Logger::log( 'Inventory Pruning: the products an earlier clean-up left to check again were from a full sync since replaced, so they are left to the newer one\'s clean-up.' );
			return null;
		}

		// Products that run left, still linked to the listing it asked about.
		// The checks it passed - a clean scan, the ratio guard, nothing listed
		// since - stand; eBay's answer decides.
		$rows = self::pending_prune_rows( $pending );
		delete_option( self::PRUNE_PENDING_OPTION );
		if ( empty( $rows ) ) {
			return null;
		}

		$queue = array(
			'scan'        => $made_by,
			'items'       => array_map( function ( $row ) {
				return array( (int) $row->post_id, (string) $row->ebay_id );
			}, $rows ),
			'pos'         => 0,
			'counts'      => array(),
			'unread_run'  => 0,
			'asked'       => 0,
			'left'        => array(),
			'round'       => (int) ( $pending['round'] ?? 0 ) + 1,
			'waiting'     => 0,
			'candidates'  => count( $rows ),
			'linked'      => 0,
			'known_ended' => 0,
		);
		self::save_prune_queue( $queue );

		TCGiant_Sync_Logger::log( sprintf(
			'Inventory pruning: checking again what an earlier run left (follow-up %d of at most %d): %d listings.',
			$queue['round'],
			self::PRUNE_FOLLOW_UP_ROUNDS,
			count( $queue['items'] )
		) );

		return $queue;
	}

	/**
	 * The products an earlier prune run left, as rows like its own, for those
	 * still on the same listing and not in the trash. One linked to another
	 * listing since, or trashed, is no longer the pruner's to retire.
	 *
	 * @param array $pending PRUNE_PENDING_OPTION: rows (post ID => item ID), round.
	 * @return array Objects with post_id and ebay_id.
	 */
	private static function pending_prune_rows( array $pending ) {
		$rows = array();
		foreach ( (array) ( $pending['rows'] ?? array() ) as $post_id => $item_id ) {
			$post_id = (int) $post_id;
			$status  = get_post_status( $post_id );
			if ( $post_id < 1 || false === $status || 'trash' === $status
				|| (string) get_post_meta( $post_id, '_ebay_item_id', true ) !== (string) $item_id ) {
				continue;
			}
			$rows[] = (object) array(
				'post_id' => $post_id,
				'ebay_id' => (string) $item_id,
			);
		}

		return $rows;
	}

	/**
	 * Whether a newer full sync has started since this list was made.
	 *
	 * @param array $queue The prune's list.
	 * @return bool
	 */
	private static function prune_superseded( array $queue ) {
		$started = (string) ( self::state_from_table()['full_started_at'] ?? '' );

		return '' !== $started && (string) ( $queue['scan'] ?? '' ) !== $started;
	}

	/**
	 * Keep the prune's list, never autoloaded.
	 *
	 * @param array $queue The prune's list and counts.
	 */
	private static function save_prune_queue( array $queue ) {
		delete_option( self::PRUNE_QUEUE_OPTION );
		add_option( self::PRUNE_QUEUE_OPTION, $queue, '', false );
	}
}
