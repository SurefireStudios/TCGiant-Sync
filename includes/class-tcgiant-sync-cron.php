<?php
/**
 * Cron Tasks
 *
 * Handles scheduled synchronization tasks, rate limiting, and daily maintenance.
 *
 * @package TCGiant_Sync
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * TCGiant_Sync_Cron class
 */
class TCGiant_Sync_Cron {

	/**
	 * Minimum seconds between cron runs to prevent rapid-fire stacking.
	 */
	const MIN_INTERVAL_SECONDS = 120;

	/**
	 * Post meta: when Auto-Relist last took the product's row, in Unix
	 * seconds (3.28.5). Rows are taken in turn by it.
	 */
	const RELIST_TRIED_KEY = '_ebay_relist_tried';

	/**
	 * "Every 5 minutes" (3.49.0): the Auto-Sync Interval for paid plans, so
	 * an eBay sale reaches the website within minutes. It runs every 15
	 * minutes on the free plan, and while every shop's eBay calls today are
	 * near the 80% ceiling (poll_schedule()). Order import follows it
	 * (orders_schedule()). Every other interval is as before.
	 */
	const FIVE_MINUTES = 'tcgiant_5mins';

	/** What "Every 5 minutes" runs at when it cannot run at 5 (3.49.0). */
	const FIFTEEN_MINUTES = 'tcgiant_15mins';

	/**
	 * The UTC day "Every 5 minutes" slowed to every 15 minutes because every
	 * shop's eBay calls today were near the 80% ceiling (3.49.0); absent
	 * while it runs at 5. Written and deleted only by check_five_minutes(),
	 * at a poll of a site set to "Every 5 minutes"; read by poll_schedule().
	 */
	const SLOWED_OPTION = 'tcgiant_sync_five_minutes_slowed';

	/**
	 * How near the 80% ceiling every shop's calls must come for "Every 5
	 * minutes" to slow to 15 (3.49.0): this share of the fleet's daily limit
	 * left under it - at 75% of the limit, 37,500 of 50,000, which is 2,500
	 * calls before the API refuses calls at 40,000.
	 */
	const SLOW_MARGIN = 0.05;

	/**
	 * The hold an order run takes at "Every 5 minutes" (3.49.0), so that a
	 * run still at work is never met by the next one five minutes on: the
	 * option's name, then the run - 'orders' (order import) or 'order_sync'.
	 * A run at any other interval takes none, but steps aside while one is
	 * held (fix round 1, review 1's M2: live_hold()).
	 */
	const RUN_HOLD_PREFIX = 'tcgiant_sync_running_';

	/**
	 * How long a hold lasts with no sign of its run (3.49.0; ten minutes
	 * since fix round 1, review 1's M3). Order import renews it as it goes
	 * (beat(): at each page, each order and each follow-up call), so a long
	 * run keeps it; order sync's one read of eBay's orders never needs to.
	 * The longest wait between two renewals is one Trading call - three
	 * tries of 45 seconds and their pauses, a token refresh before it, and
	 * all of that once more for an expired token - about six minutes, with
	 * the minute between renewals. A run PHP stops lets go at once
	 * (let_go_all() at the request's end); only one whose request is killed
	 * outright holds it until this has passed.
	 */
	const RUN_HOLD_SECONDS = 600;

	/**
	 * "Every 5 minutes" saved when the plugin was deactivated (fix round 1,
	 * review 1's M4): deactivate() stored Every 15 Minutes in its place, so
	 * that an older version installed meanwhile schedules a sync it knows,
	 * and this key of the settings says what it was; the first request
	 * after 3.49 or later is active again puts 5 back on a paid plan
	 * (schedule_events()). A key of the settings, which every request has
	 * read already, so the other intervals read nothing more for it (fix
	 * round 2, review 2's R2-4); an older version keeps a key it does not
	 * know. Absent unless set.
	 */
	const RESTORE_KEY = 'sync_interval_was';

	/**
	 * The holds this request took (3.49.0): run => array( value, when it was
	 * last renewed ).
	 *
	 * @var array
	 */
	private static $holds = array();

	/**
	 * Whether let_go_all() is set to run at this request's end (fix round 1).
	 *
	 * @var bool
	 */
	private static $let_go_at_end = false;

	/**
	 * Whether the last renewal failed on a database error - the query's
	 * false - rather than finding the hold gone (review 3's LOW).
	 *
	 * @var bool
	 */
	private static $renew_error = false;

	/**
	 * Instance.
	 *
	 * @var self|null
	 */
	private static $_instance = null;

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
	 * Constructor.
	 */
	public function __construct() {
		add_filter( 'cron_schedules', array( $this, 'add_cron_intervals' ) );
		add_action( 'tcgiant_sync_poll_ebay_cron', array( $this, 'poll_ebay' ) );
		add_action( 'tcgiant_sync_poll_ebay_cron', array( $this, 'sync_orders' ) );
		add_action( 'tcgiant_sync_daily_maintenance', array( $this, 'daily_maintenance' ) );
		add_action( 'tcgiant_sync_daily_maintenance', array( $this, 'auto_relist_ended_items' ) );

		// Hourly ended-listing detection. This must be registered outside the
		// admin class: TCGiant_Sync_Admin is only instantiated when is_admin(),
		// and wp-cron.php requests are not is_admin(), so the event fired with
		// no callback attached and the check never ran.
		add_action( 'tcgiant_sync_check_ended_listings', array( $this, 'check_ended_listings' ) );
		add_action( 'tcgiant_sync_weekly_full', array( $this, 'run_weekly_full_sync' ) );
		// The weekly full sync tried again when it was turned away (3.30.1).
		add_action( 'tcgiant_sync_weekly_full_retry', array( $this, 'run_weekly_full_retry' ) );
		
		// One-time listing type backfill on upgrade.
		add_action( 'admin_init', array( $this, 'maybe_backfill_listing_type' ) );

		// One-time "Import eBay auctions" decision on upgrade (3.28.0). The
		// hourly check as well as admin_init, so a site nobody opens the admin
		// of still decides - and says so in its log.
		add_action( 'admin_init', array( 'TCGiant_Sync_Mapper', 'upgrade_auction_import' ) );
		add_action( 'tcgiant_sync_check_ended_listings', array( 'TCGiant_Sync_Mapper', 'upgrade_auction_import' ), 5 );

		// One-time pass at upgrade (3.28.8): who made the listing each product
		// from before 3.28.8 follows, kept while what it holds is freshest.
		// From the hourly check, and from admin pages at most once a minute,
		// never from AJAX or the heartbeat.
		add_action( 'admin_init', array( 'TCGiant_Sync_Ebay_Live', 'sweep_origins_from_admin' ) );
		add_action( 'tcgiant_sync_check_ended_listings', array( 'TCGiant_Sync_Ebay_Live', 'sweep_origins' ), 5 );

		// Keep background work moving on hosts where WP-Cron is disabled or
		// unreliable — admin page views act as the heartbeat.
		add_action( 'admin_init', array( __CLASS__, 'maybe_dispatch_overdue' ) );

		add_action( 'init', array( $this, 'schedule_events' ) );
	}

	/**
	 * Schedule cron events after init to avoid early translation loading.
	 */
	public function schedule_events() {
		$settings = TCGiant_Sync_OAuth::instance()->get_settings();
		$interval = $settings['sync_interval'] ?? 'tcgiant_hourly';

		// Active again after a deactivation that stored Every 15 Minutes in
		// place of "Every 5 minutes" (fix round 1, review 1's M4): a key of
		// the settings just read, so no read more (fix round 2).
		if ( is_array( $settings ) && ! empty( $settings['sync_interval_was'] ) ) {
			$interval                  = self::restore_five_minutes( $interval, (string) $settings['sync_interval_was'] );
			$settings['sync_interval'] = $interval;
		}

		$scheduled_hook = wp_get_schedule( 'tcgiant_sync_poll_ebay_cron' );

		// "Every 5 minutes" (3.49.0) runs every 15 minutes on the free plan
		// and while it is slowed (poll_schedule()). A move between the two
		// keeps the next run's time (move()); anything else is as below.
		if ( 'tcgiant_5mins' === $interval ) {
			$interval = self::poll_schedule( $settings );
			if ( self::move( 'tcgiant_sync_poll_ebay_cron', $interval ) ) {
				$scheduled_hook = $interval;
				self::say_schedule( $interval );
			} elseif ( ! wp_next_scheduled( 'tcgiant_sync_poll_ebay_cron' ) || $scheduled_hook !== $interval ) {
				self::say_schedule( $interval );
			}
		}

		if ( 'disabled' === $interval ) {
			wp_clear_scheduled_hook( 'tcgiant_sync_poll_ebay_cron' );
		} else {
			if ( ! wp_next_scheduled( 'tcgiant_sync_poll_ebay_cron' ) || $scheduled_hook !== $interval ) {
				wp_clear_scheduled_hook( 'tcgiant_sync_poll_ebay_cron' );
				wp_schedule_event( time(), $interval, 'tcgiant_sync_poll_ebay_cron' );
			}
		}

		// Schedule daily maintenance if not already scheduled.
		if ( ! wp_next_scheduled( 'tcgiant_sync_daily_maintenance' ) ) {
			// Run at 3 AM server time to avoid peak hours.
			$next_3am = strtotime( 'tomorrow 03:00:00' );
			wp_schedule_event( $next_3am, 'daily', 'tcgiant_sync_daily_maintenance' );
		}

		// Hourly ended-listing detection.
		if ( ! wp_next_scheduled( 'tcgiant_sync_check_ended_listings' ) ) {
			wp_schedule_event( time(), 'hourly', 'tcgiant_sync_check_ended_listings' );
		}

		// A full sweep once a week, for everything the ordinary sync cannot see.
		//
		// The scheduled sync asks eBay what changed in the last 48 hours, so a
		// listing that ended while a site was unreachable is never mentioned
		// again. One store lost a fortnight that way and would have gone on
		// offering sold goods indefinitely. Only a full scan walks the whole
		// account, and until now only a person pressing a button ever ran one.
		//
		// Weekly rather than monthly because the fault this guards against is a
		// sold item still showing in stock, and a month of that is a month of
		// overselling. A scan pages eBay two hundred listings at a time, so even
		// a large account is a couple of dozen calls.
		//
		// Someone who has turned the automatic sync off has said they want
		// nothing running on its own, and that applies here too.
		if ( 'disabled' === $interval ) {
			wp_clear_scheduled_hook( 'tcgiant_sync_weekly_full' );
			// Its retry too (3.30.1): one turned away before the change does
			// not start a full sync an hour after it.
			if ( wp_next_scheduled( 'tcgiant_sync_weekly_full_retry' ) ) {
				TCGiant_Sync_Importer::end_weekly_retries();
			}
		} elseif ( ! wp_next_scheduled( 'tcgiant_sync_weekly_full' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', 'tcgiant_sync_weekly_full' );
		}
	}

	/**
	 * Hourly cron: detect ended eBay listings.
	 *
	 * Marks products whose _ebay_end_time has passed as 'Ended'.
	 *
	 * Moved here from TCGiant_Sync_Admin, which is only loaded on admin
	 * requests — the scheduled event fires from wp-cron.php, so the callback
	 * was never registered when it ran.
	 */
	const ENDED_VERIFY_PER_RUN = 40;

	/**
	 * Mark listings whose end time has passed as Ended.
	 */
	/**
	 * The weekly full sweep.
	 *
	 * A wrapper so the schedule has something to call that cannot take an
	 * argument by accident, and so a failure here is reported as itself rather
	 * than as a mysterious cron error.
	 */
	public function run_weekly_full_sync() {
		TCGiant_Sync_Logger::log( 'Weekly full sync: starting a complete scan to catch anything the ordinary sync could not see.' );

		// A full sync whose import phase is over that nothing has completed -
		// its last import's request killed outright, say - would turn this
		// sweep away for the week. Completed first, as the hourly sync
		// completes one (3.30.0); like that one, with no clean-up of its own:
		// this sweep's is the one that runs.
		TCGiant_Sync_Importer::complete_sync( 'poll' );

		$result = TCGiant_Sync_Importer::instance()->start_full_sync();

		// Turned away - a delta part way through a window, say: tried again
		// hourly, for a day at most (3.30.1). A full sync that starts ends
		// the retries.
		if ( is_wp_error( $result ) ) {
			TCGiant_Sync_Logger::warning( 'Weekly full sync did not start: ' . $result->get_error_message() );
			TCGiant_Sync_Importer::weekly_full_refused( $result );
		}
	}

	/**
	 * The weekly full sync tried again, an hour after it was turned away
	 * (3.30.1): see TCGiant_Sync_Importer::weekly_full_refused(). Not once
	 * automatic sync is turned off, which wants nothing running on its own.
	 */
	public function run_weekly_full_retry() {
		$settings = TCGiant_Sync_OAuth::instance()->get_settings();
		if ( 'disabled' === ( is_array( $settings ) ? ( $settings['sync_interval'] ?? '' ) : '' ) ) {
			TCGiant_Sync_Importer::end_weekly_retries();
			return;
		}

		TCGiant_Sync_Logger::log( 'Weekly full sync: trying again, as it was turned away.' );

		// When it was first turned away: a completion below deletes it.
		$since = (int) get_option( TCGiant_Sync_Importer::WEEKLY_RETRY_OPTION, 0 );

		TCGiant_Sync_Importer::complete_sync( 'poll' );

		// A full sync that has completed since then - the one that seemed
		// dead, say, or the one just completed - was the week's (3.30.2).
		if ( TCGiant_Sync_Importer::weekly_full_done( $since ) ) {
			return;
		}

		$result = TCGiant_Sync_Importer::instance()->start_full_sync();

		if ( is_wp_error( $result ) ) {
			TCGiant_Sync_Logger::warning( 'Weekly full sync did not start: ' . $result->get_error_message() );
			TCGiant_Sync_Importer::weekly_full_refused( $result, true );
		}
	}

	public function check_ended_listings() {
		global $wpdb;

		$now_utc = gmdate( 'Y-m-d\TH:i:s.000\Z' );

		// Find products with end time in the past that aren't already marked Ended.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT p.ID, pm_dur.meta_value AS duration
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm_end ON p.ID = pm_end.post_id AND pm_end.meta_key = '_ebay_end_time'
			 LEFT JOIN {$wpdb->postmeta} pm_dur ON p.ID = pm_dur.post_id AND pm_dur.meta_key = '_ebay_listing_duration'
			 LEFT JOIN {$wpdb->postmeta} pm_status ON p.ID = pm_status.post_id AND pm_status.meta_key = '_ebay_listing_status'
			 WHERE p.post_type = 'product'
			   AND p.post_status != 'trash'
			   AND pm_end.meta_value != ''
			   AND pm_end.meta_value < %s
			   AND (pm_status.meta_value IS NULL OR pm_status.meta_value != 'Ended')
			 LIMIT 500",
			$now_utc
		) );

		if ( empty( $rows ) ) {
			return;
		}

		$ended    = 0;
		$active   = 0;
		$verified = 0;

		foreach ( $rows as $row ) {
			$pid      = (int) $row->ID;
			$duration = (string) $row->duration;
			$answer   = null;

			// A fixed-length listing genuinely is over once its end time passes,
			// so the stored value can be trusted and costs nothing to act on.
			if ( '' !== $duration && 0 === strpos( $duration, 'Days_' ) ) {
				// A listing that has run its course may equally have sold out, and
				// once this product is marked Ended it drops out of this query and
				// never gets another chance to have its stock put right. So settle
				// it first, and only for a product still showing stock: there is
				// nothing to settle otherwise and no call worth spending.
				//
				// is_in_stock() rather than a quantity, so a product with stock
				// management switched off is covered as well: it has no number to
				// compare but it can still be sitting there for sale.
				$stock_product = wc_get_product( $pid );

				// A variable product's own figure can be 0 while a variation
				// still sells, so its variations decide whether to look.
				if ( $stock_product && ( $stock_product->is_type( 'variable' ) || $stock_product->is_in_stock() ) ) {
					// Out of budget for this run. Leave the product unmarked so it
					// comes back round next hour rather than being lost with its
					// stock still wrong.
					if ( $verified >= self::ENDED_VERIFY_PER_RUN ) {
						continue;
					}

					$expired_id = get_post_meta( $pid, '_ebay_item_id', true );

					if ( ! empty( $expired_id ) ) {
						$verified++;
						$expired = TCGiant_Sync_API::instance()->get_item( $expired_id );

						if ( ! is_wp_error( $expired ) && isset( $expired['Item'] ) ) {
							$answer = $expired['Item'];

							// Each variation from its own figures, before the
							// parent takes the listing's.
							if ( $stock_product->is_type( 'variable' )
								&& null === TCGiant_Sync_Inventory::settle_variations( $pid, $answer + array( 'ItemID' => (string) $expired_id ), 'Ended listing check' ) ) {
								TCGiant_Sync_Logger::warning( sprintf(
									'Ended listing check: eBay did not report the variations of listing %s, so the variations of WC #%d were not settled. Check their stock by hand.',
									$expired_id,
									$pid
								) );
							}

							// The listing's eBay site, from the answer in hand
							// (TCGiant_Sync_Sites). Settled here, an ended listing is
							// never read by a sync again, so this is the one chance
							// to note a copy from another site.
							TCGiant_Sync_Sites::record_site( $pid, TCGiant_Sync_Sites::site_of( $expired['Item'] ) );

							$settled = TCGiant_Sync_Inventory::apply_ended_listing_stock(
								$pid,
								isset( $expired['Item']['Quantity'] ) ? $expired['Item']['Quantity'] : null,
								isset( $expired['Item']['SellingStatus']['QuantitySold'] ) ? $expired['Item']['SellingStatus']['QuantitySold'] : null,
								$expired['Item']
							);

							if ( null !== $settled ) {
								TCGiant_Sync_Logger::log( sprintf(
									'Ended listing check: WC #%d stock now %d after its listing finished (eBay: %d listed, %d sold).',
									$pid, $settled,
									(int) ( $expired['Item']['Quantity'] ?? 0 ),
									(int) ( $expired['Item']['SellingStatus']['QuantitySold'] ?? 0 )
								) );
							}

							// And decide whether the product should still be here.
							//
							// This path used to settle the stock and stop, while the delta sync
							// made the removal decision for the very same event - so whichever
							// noticed the ending first decided whether a sold-out product was
							// ever removed. The query above excludes anything already marked
							// Ended, so a product gets one pass and never another: if this one
							// won the race, the removal never happened at all.
							if ( TCGiant_Sync_Inventory::maybe_remove_sold_out(
								$pid,
								isset( $expired['Item']['Quantity'] ) ? $expired['Item']['Quantity'] : null,
								isset( $expired['Item']['SellingStatus']['QuantitySold'] ) ? $expired['Item']['SellingStatus']['QuantitySold'] : null
							) ) {
								TCGiant_Sync_Logger::log( sprintf(
									'Ended listing check: WC #%d sold out on eBay and has been moved to the trash.',
									$pid
								) );
							}
						} else {
							// eBay drops old listings, so this can fail for good.
							// Mark it ended regardless rather than retry forever,
							// but say so: leaving the stock alone is safer than
							// zeroing it on no evidence, and the seller may need
							// to correct it by hand.
							TCGiant_Sync_Logger::log( sprintf(
								'Ended listing check: WC #%d listing has finished but eBay would not report its quantities, so stock is unchanged. Check this product by hand.',
								$pid
							), 'warning' );
						}
					}
				}

				update_post_meta( $pid, '_ebay_listing_status', 'Ended' );
				$ended++;

				// After the Ended write, which would otherwise land on the relist.
				if ( is_array( $answer ) ) {
					self::follow_relist_of( $pid, $answer );
				}
				continue;
			}

			// Good 'Til Cancelled is different. eBay renews it about every 30
			// days and moves the end time forward each time, so the stored value
			// is only ever a snapshot of the next renewal — not an end. Treating
			// it as authoritative marked live listings as Ended and offered a
			// "Relist" that would have created a duplicate of a listing already
			// running. The same applies when the duration is unknown, which is
			// the case for anything imported before it was recorded.
			if ( $verified >= self::ENDED_VERIFY_PER_RUN ) {
				continue;
			}

			$item_id = get_post_meta( $pid, '_ebay_item_id', true );
			if ( empty( $item_id ) ) {
				continue;
			}

			$verified++;
			$response = TCGiant_Sync_API::instance()->get_item( $item_id );

			// Never conclude "ended" from a failed call — an eBay outage would
			// otherwise mark the whole catalogue as ended.
			if ( is_wp_error( $response ) || ! isset( $response['Item'] ) ) {
				continue;
			}

			$item   = $response['Item'];
			$status = $item['SellingStatus']['ListingStatus'] ?? '';

			// Refresh the snapshot so a renewed listing drops out of this query
			// until its next renewal, rather than being re-checked every hour.
			if ( ! empty( $item['ListingDetails']['EndTime'] ) ) {
				update_post_meta( $pid, '_ebay_end_time', $item['ListingDetails']['EndTime'] );
			}

			// The same answer already contains it, so this is where listings that
			// pre-date the column get one without anybody re-importing anything.
			if ( ! empty( $item['ListingDetails']['StartTime'] ) ) {
				update_post_meta( $pid, '_ebay_start_time', $item['ListingDetails']['StartTime'] );
			}
			if ( ! empty( $item['ListingDuration'] ) ) {
				update_post_meta( $pid, '_ebay_listing_duration', $item['ListingDuration'] );
			}

			// And its eBay site, from the same answer: a listing found ended
			// here is not read by a sync again either.
			TCGiant_Sync_Sites::record_site( $pid, TCGiant_Sync_Sites::site_of( $item ) );

			// And its type, for the listing it is about: a stock push may then
			// end it without asking eBay what it is (3.28.0).
			TCGiant_Sync_Inventory::note_listing_type( $pid, (string) $item_id, $item['ListingType'] ?? '' );

			if ( 'Active' === $status ) {
				update_post_meta( $pid, '_ebay_listing_status', 'Active' );

				// Back on sale, so any earlier settlement is spent: if this
				// listing ends badly the product must be reviewable again.
				TCGiant_Sync_Inventory::clear_settled_mark( $pid );

				$active++;
				continue;
			}

			if ( '' !== $status ) {
				update_post_meta( $pid, '_ebay_listing_status', 'Ended' );
				$ended++;

				// And settle the stock. Recording the status and stopping there
				// left sold goods showing as available, the same fault the hourly
				// sync had in the other place a listing is seen to end. The item
				// is already in hand here, so this costs nothing. A variation
				// listing's variations first, each from its own figures.
				$variable = wc_get_product( $pid );
				if ( $variable && $variable->is_type( 'variable' )
					&& null === TCGiant_Sync_Inventory::settle_variations( $pid, $item + array( 'ItemID' => (string) $item_id ), 'Ended listing check' ) ) {
					TCGiant_Sync_Logger::warning( sprintf(
						'Ended listing check: eBay did not report the variations of listing %s, so the variations of WC #%d were not settled. Check their stock by hand.',
						$item_id,
						$pid
					) );
				}

				$settled = TCGiant_Sync_Inventory::apply_ended_listing_stock(
					$pid,
					isset( $item['Quantity'] ) ? $item['Quantity'] : null,
					isset( $item['SellingStatus']['QuantitySold'] ) ? $item['SellingStatus']['QuantitySold'] : null,
					$item
				);

				if ( null !== $settled ) {
					TCGiant_Sync_Logger::log( sprintf(
						'Ended listing check: WC #%d stock now %d after its listing finished (eBay: %d listed, %d sold).',
						$pid, $settled,
						(int) ( $item['Quantity'] ?? 0 ),
						(int) ( $item['SellingStatus']['QuantitySold'] ?? 0 )
					) );
				}

				// And decide whether the product should still be here.
				//
				// This path used to settle the stock and stop, while the delta sync
				// made the removal decision for the very same event - so whichever
				// noticed the ending first decided whether a sold-out product was
				// ever removed. The query above excludes anything already marked
				// Ended, so a product gets one pass and never another: if this one
				// won the race, the removal never happened at all.
				if ( TCGiant_Sync_Inventory::maybe_remove_sold_out(
					$pid,
					isset( $item['Quantity'] ) ? $item['Quantity'] : null,
					isset( $item['SellingStatus']['QuantitySold'] ) ? $item['SellingStatus']['QuantitySold'] : null
				) ) {
					TCGiant_Sync_Logger::log( sprintf(
						'Ended listing check: WC #%d sold out on eBay and has been moved to the trash.',
						$pid
					) );
				}

				self::follow_relist_of( $pid, $item );
			}
		}

		if ( $ended > 0 || $active > 0 ) {
			TCGiant_Sync_Logger::log( sprintf(
				'Ended listing check: %d marked Ended, %d confirmed still active on eBay (%d verified via GetItem).',
				$ended, $active, $verified
			) );
		}
	}

	/**
	 * Move a product on to the relist eBay's answer for its ended listing
	 * names, now rather than at the next delta sync.
	 *
	 * Settled and left on the old listing, a product listed at auction from
	 * WooCommerce went back on sale on the website while the relist ran on
	 * eBay, and a website sale of anything sent its stock change to the
	 * listing that had ended, so the relist stayed up. Moved on, it follows
	 * the live listing. The per-sale stock check does the move, with every
	 * check the import makes, handed the old listing's answer so eBay is not
	 * asked for it again.
	 *
	 * @param int   $pid  Product.
	 * @param array $item eBay's GetItem answer for its ended listing.
	 * @return void
	 */
	private static function follow_relist_of( $pid, array $item ) {
		$relisted_as = TCGiant_Sync_API::scalar_value( $item['ListingDetails']['RelistedItemID'] ?? '' );

		if ( 1 !== preg_match( '/^[1-9]\d{0,18}$/', $relisted_as ) || 'trash' === get_post_status( $pid )
			|| TCGiant_Sync_Importer::find_any_product_for_item( $relisted_as ) ) {
			return;
		}

		// A single item that sold is never moved on to its relist - see
		// TCGiant_Sync_Mapper::relist_parent_product() - so eBay is not asked
		// about the relist only to be told so. The prune skips it the same way.
		if ( isset( $item['Quantity'], $item['SellingStatus']['QuantitySold'] )
			&& (int) $item['Quantity'] <= 1 && (int) $item['SellingStatus']['QuantitySold'] >= 1 ) {
			return;
		}

		// Nor one on another eBay site, when the shop imports only its own:
		// its relist is on that site too, and no product is moved on to it -
		// see TCGiant_Sync_Mapper::adopt_relist() - so eBay is not asked.
		if ( TCGiant_Sync_Sites::leaves_out( TCGiant_Sync_Sites::site_of( $item ) ) ) {
			return;
		}

		$old = (string) get_post_meta( $pid, '_ebay_item_id', true );
		if ( '' === $old ) {
			return;
		}

		TCGiant_Sync_Importer::instance()->settle_item( $relisted_as, 'Ended listing check', $item + array( 'ItemID' => $old ) );
	}

	/**
	 * Add custom cron intervals.
	 */
	public function add_cron_intervals( $schedules ) {
		// "Every 5 minutes" (3.49.0). Known to WP-Cron on every site, so an
		// event of it is never refused or dropped; which site runs at it is
		// poll_schedule()'s to say.
		$schedules[ self::FIVE_MINUTES ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => did_action( 'wp_loaded' ) ? esc_html__( 'Every 5 Minutes', 'tcgiant-sync' ) : 'Every 5 Minutes',
		);
		$schedules['tcgiant_15mins'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => did_action( 'wp_loaded' ) ? esc_html__( 'Every 15 Minutes', 'tcgiant-sync' ) : 'Every 15 Minutes',
		);
		$schedules['tcgiant_hourly'] = array(
			'interval' => HOUR_IN_SECONDS,
			'display'  => did_action( 'wp_loaded' ) ? esc_html__( 'Hourly', 'tcgiant-sync' ) : 'Hourly',
		);
		return $schedules;
	}

	// ───────────────────────────────────────────────────────────────────────────
	// "Every 5 minutes" (3.49.0)
	// ───────────────────────────────────────────────────────────────────────────

	/**
	 * Whether "Every 5 minutes" may run at 5 minutes here: a paid plan, by
	 * the plugin's own entitlement check, as the free limit asks it. An
	 * edition without a licence has nothing to restrict it with.
	 *
	 * @return bool
	 */
	public static function five_minutes_allowed() {
		return class_exists( 'TCGiant_Sync_Entitlements' ) && TCGiant_Sync_Entitlements::instance()->is_pro();
	}

	/**
	 * What the scheduled sync runs at: the Auto-Sync Interval as set, but
	 * "Every 5 minutes" runs every 15 minutes on the free plan - saved before
	 * the site moved to it, or brought in some other way - and while it is
	 * slowed near the day's ceiling (SLOWED_OPTION).
	 *
	 * @param array|null $settings The settings, or null to read them.
	 * @return string A WP-Cron schedule's name, or 'disabled'.
	 */
	public static function poll_schedule( $settings = null ) {
		if ( null === $settings ) {
			$settings = TCGiant_Sync_OAuth::instance()->get_settings();
		}
		$interval = is_array( $settings ) ? ( $settings['sync_interval'] ?? 'tcgiant_hourly' ) : 'tcgiant_hourly';

		if ( self::FIVE_MINUTES !== $interval ) {
			return $interval;
		}

		return self::five_minutes_allowed() && '' === (string) get_option( self::SLOWED_OPTION, '' ) ? self::FIVE_MINUTES : self::FIFTEEN_MINUTES;
	}

	/**
	 * What order import runs at: every 5 minutes while the sync runs every
	 * 5, every 15 otherwise, as before 3.49.0.
	 *
	 * @return string
	 */
	public static function orders_schedule() {
		return self::FIVE_MINUTES === self::poll_schedule() ? self::FIVE_MINUTES : self::FIFTEEN_MINUTES;
	}

	/**
	 * Move the sync's event, or order import's, between every 5 and every 15
	 * minutes, keeping its next run's time: no run brought forward and none
	 * lost, and one event, never two. Only between those two: any other
	 * schedule is left to the code that has always set it.
	 *
	 * @param string $hook  tcgiant_sync_poll_ebay_cron or tcgiant_sync_import_orders.
	 * @param string $every FIVE_MINUTES or FIFTEEN_MINUTES.
	 * @return bool Whether it was moved.
	 */
	public static function move( $hook, $every ) {
		if ( ! in_array( $hook, array( 'tcgiant_sync_poll_ebay_cron', 'tcgiant_sync_import_orders' ), true ) ) {
			return false;
		}

		$ours = array( self::FIVE_MINUTES, self::FIFTEEN_MINUTES );
		$next = wp_next_scheduled( $hook );
		$now  = wp_get_schedule( $hook );
		if ( ! $next || $now === $every || ! in_array( $now, $ours, true ) || ! in_array( $every, $ours, true ) ) {
			return false;
		}

		wp_clear_scheduled_hook( $hook );
		if ( 'tcgiant_sync_import_orders' === $hook ) {
			wp_schedule_event( $next, $every, 'tcgiant_sync_import_orders' );
		} else {
			wp_schedule_event( $next, $every, 'tcgiant_sync_poll_ebay_cron' );
		}

		return true;
	}

	/**
	 * Say, once, what a site set to "Every 5 minutes" is now scheduled at.
	 * The slowing and its end say their own (check_five_minutes()).
	 *
	 * @param string $interval FIVE_MINUTES or FIFTEEN_MINUTES.
	 * @return void
	 */
	private static function say_schedule( $interval ) {
		if ( self::FIVE_MINUTES === $interval ) {
			TCGiant_Sync_Logger::log( 'Auto-Sync: every 5 minutes, and order import with it.' );
		} elseif ( ! self::five_minutes_allowed() ) {
			TCGiant_Sync_Logger::log( 'Auto-Sync: "Every 5 minutes" is for paid plans, so this site syncs every 15 minutes, and order import with it.' );
		}
	}

	/**
	 * At each poll of a site set to "Every 5 minutes", on a paid plan: slow
	 * it to every 15 minutes, order import with it, once every shop's eBay
	 * calls today have come within SLOW_MARGIN of the 80% ceiling; bring it
	 * back once they are clear by a figure the relay gave in the last two
	 * hours, or once the UTC day has turned. One log line each way; the
	 * events move at the next request (schedule_events(), and order
	 * import's schedule_cron()), each keeping its next run's time.
	 *
	 * The figures are the API's own: the calls left under the ceiling
	 * (get_remaining_daily_budget(): the relay's count for every shop, with
	 * this site's calls since, or this site's own count when the relay has
	 * given none) and the fleet's daily limit. So it slows when the gate
	 * every call meets is near, and comes back only on evidence: a stale
	 * figure from the relay never brings it back. It asks eBay nothing, and
	 * every call it makes, at 5 or at 15, meets that gate as before.
	 *
	 * @return void
	 */
	private static function check_five_minutes() {
		$settings = TCGiant_Sync_OAuth::instance()->get_settings();
		if ( ! is_array( $settings ) || self::FIVE_MINUTES !== ( $settings['sync_interval'] ?? '' ) || ! self::five_minutes_allowed() ) {
			return;
		}

		$api     = TCGiant_Sync_API::instance();
		$relay   = $api->get_relay_budget();
		$limit   = false !== $relay ? (int) $relay['daily_limit'] : TCGiant_Sync_API::DAILY_CALL_LIMIT;
		$left    = (int) $api->get_remaining_daily_budget();
		$near    = $left <= (int) floor( $limit * self::SLOW_MARGIN );
		$today   = gmdate( 'Y-m-d' );
		$since   = (string) get_option( self::SLOWED_OPTION, '' );
		$ceiling = (int) round( TCGiant_Sync_API::DAILY_CALL_SOFT_CEILING * 100 );

		if ( '' === $since ) {
			if ( $near ) {
				update_option( self::SLOWED_OPTION, $today, true );
				TCGiant_Sync_Logger::warning( sprintf(
					'Auto-Sync: eBay\'s calls today for every shop together are near the %d%% ceiling (%d left under it), so "Every 5 minutes" runs every 15 minutes, and order import with it, until they are clear or the UTC day ends.',
					$ceiling,
					$left
				) );
			}
			return;
		}

		if ( ! $near && ( false !== $relay || $since !== $today ) ) {
			delete_option( self::SLOWED_OPTION );
			TCGiant_Sync_Logger::log( sprintf(
				'Auto-Sync: every 5 minutes again, and order import with it: %s',
				false !== $relay
					? sprintf( 'eBay\'s calls today for every shop together are clear of the %d%% ceiling (%d left under it).', $ceiling, $left )
					: 'a new UTC day has begun.'
			) );
		}
	}

	/**
	 * Run an order run - order import, or order sync's - on its own. At
	 * "Every 5 minutes" one that takes longer than five minutes would meet
	 * the next: the order import could create an eBay order twice, order
	 * sync take a sale off twice. So there it takes a hold first, and a run
	 * that finds the hold taken - or cannot take it - steps aside, said in
	 * the log.
	 *
	 * At any other interval it takes none, but steps aside the same way
	 * while one is held (fix round 1, review 1's M2): a 5-minute run still
	 * at work when the site was slowed to 15, lost its paid plan, or was set
	 * to another interval. One read of the row; no eBay request, no
	 * schedule, nothing else is changed by it.
	 *
	 * @param string   $run  'orders' or 'order_sync'.
	 * @param string   $what Its name in the log.
	 * @param callable $fn   The run.
	 * @return void
	 */
	public static function run_alone( $run, $what, callable $fn ) {
		if ( self::FIVE_MINUTES !== self::poll_schedule() ) {
			if ( self::live_hold( $run ) ) {
				TCGiant_Sync_Logger::log( sprintf( '%s: the last run is still at work, so this one is skipped; the next comes as scheduled.', $what ) );
				return;
			}
			$fn();
			return;
		}

		if ( ! self::hold( $run, $what ) ) {
			return;
		}

		try {
			$fn();
		} finally {
			self::let_go( $run );
		}
	}

	/**
	 * Whether a hold's value is a run at work: a time to come, no further
	 * on than twice a hold lasts. One dated further on - the server's clock
	 * put back since - is taken for a run that died (fix round 1, review 1's
	 * L2). Twice, not once (fix round 2, review 2's R2-1): a hold just taken
	 * or renewed by a web server whose clock runs a little ahead of this
	 * one's is dated a little more than a hold's length on, and is a run at
	 * work; up to ten minutes of difference between two clocks is allowed.
	 *
	 * @param string $held The value read.
	 * @param int    $now  Now.
	 * @return bool
	 */
	private static function at_work( $held, $now ) {
		return (int) $held > $now && (int) $held <= $now + 2 * self::RUN_HOLD_SECONDS;
	}

	/**
	 * Whether another run holds $run now, its earliest row read as hold()
	 * reads it (fix round 1, review 1's M2).
	 *
	 * @param string $run The run.
	 * @return bool
	 */
	private static function live_hold( $run ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s ORDER BY option_id ASC LIMIT 1", self::RUN_HOLD_PREFIX . $run ) );

		return null !== $held && self::at_work( (string) $held, time() );
	}

	/**
	 * Take a run's hold, as the follow-through's take_lock() takes its own
	 * (fix round 1, review 1's M1): a plain INSERT of its row, which the
	 * options table's unique name lets in for one request only; then the
	 * row read back, earliest first, so that on a table that has lost its
	 * unique key only the request whose row came first goes on, and one
	 * whose row came later takes its own row back out. A hold past its time
	 * is a run that died, and is taken over by deleting exactly the value
	 * read. Nothing read back - the database would not take the row, or
	 * will not say - and the run does not go on: the next comes as
	 * scheduled. Each way it does not go on is said in the log.
	 *
	 * @param string $run  The run.
	 * @param string $what Its name in the log.
	 * @return bool Whether the run may go on.
	 */
	private static function hold( $run, $what ) {
		global $wpdb;

		$name  = self::RUN_HOLD_PREFIX . $run;
		$now   = time();
		$value = ( $now + self::RUN_HOLD_SECONDS ) . '|' . wp_generate_uuid4();
		$first = "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s ORDER BY option_id ASC LIMIT 1";

		for ( $try = 0; $try < 2; $try++ ) {
			$quiet = $wpdb->suppress_errors( true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$took = $wpdb->query( $wpdb->prepare(
				"INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )",
				$name,
				$value
			) );
			$wpdb->suppress_errors( $quiet );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$held = $wpdb->get_var( $wpdb->prepare( $first, $name ) );

			if ( $took && $value === $held ) {
				self::$holds[ $run ] = array( $value, $now );
				// A run PHP stops - its time limit, a fatal error - never
				// reaches its finally: it lets go at the request's end.
				if ( ! self::$let_go_at_end ) {
					self::$let_go_at_end = true;
					register_shutdown_function( array( __CLASS__, 'let_go_all' ) );
				}
				return true;
			}

			if ( $took ) {
				// Another request's row came first: this one goes back out.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $value ) );
			}

			if ( null === $held ) {
				TCGiant_Sync_Logger::warning( sprintf( '%s: no hold could be read back from the database, so this run is skipped. The next tries again.', $what ) );
				return false;
			}

			$held = (string) $held;
			if ( self::at_work( $held, $now ) ) {
				TCGiant_Sync_Logger::log( sprintf( '%s: the last run is still at work, so this one is skipped; the next comes as scheduled.', $what ) );
				return false;
			}

			TCGiant_Sync_Logger::warning( sprintf(
				'%s: the run before showed no sign of work for %d minutes and is taken to have stopped, so this one takes over.',
				$what,
				(int) ( self::RUN_HOLD_SECONDS / MINUTE_IN_SECONDS )
			) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $held ) );
		}

		return false;
	}

	/**
	 * A run at work renews its hold, at most once a minute, by writing over
	 * exactly the value it holds: so a run longer than RUN_HOLD_SECONDS is
	 * never taken for one that died. Nothing without a hold.
	 *
	 * False when the hold was this run's and is no longer: another run took
	 * it over (fix round 2, review 2's R2-2), and this one must stop - the
	 * order import's loops do.
	 *
	 * @param string $run The run.
	 * @return bool Whether the run may go on.
	 */
	public static function beat( $run ) {
		if ( ! isset( self::$holds[ $run ] ) || time() - (int) self::$holds[ $run ][1] < MINUTE_IN_SECONDS ) {
			return true;
		}

		return self::renew( $run );
	}

	/**
	 * Whether a run's hold is still its own, asked just before something
	 * that must not be done twice - an order's save (fix round 2, review 2's
	 * R2-2). It renews the hold at once, as beat() does but with no minute's
	 * wait: the hold is still the run's, and no other run can take it over
	 * for RUN_HOLD_SECONDS - so not during the save that follows - or it is
	 * lost. The database puts a takeover's DELETE and this UPDATE one after
	 * the other, so a takeover can come only after a further ten minutes -
	 * inside the save itself, at the most. True with no hold to lose (a run
	 * at another interval), with no query.
	 *
	 * @param string $run The run.
	 * @return bool
	 */
	public static function still_held( $run ) {
		if ( ! isset( self::$holds[ $run ] ) ) {
			return true;
		}

		return self::renew( $run );
	}

	/**
	 * Renew a hold this request has, by writing over exactly the value it
	 * holds: one row, renewed; none, another run took it over (fix round 2)
	 * - this request's record of it goes. A database error (false) is not
	 * a takeover: the record stays, so the run's let-go deletes its row
	 * (review 3's LOW; renew_failed()).
	 *
	 * @param string $run The run.
	 * @return bool Whether the hold is still the run's.
	 */
	private static function renew( $run ) {
		global $wpdb;

		$now   = time();
		$value = ( $now + self::RUN_HOLD_SECONDS ) . '|' . wp_generate_uuid4();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$done = $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
			$value,
			self::RUN_HOLD_PREFIX . $run,
			self::$holds[ $run ][0]
		) );

		self::$renew_error = false === $done;
		if ( 1 === (int) $done ) {
			self::$holds[ $run ] = array( $value, $now );
			return true;
		}

		if ( ! self::$renew_error ) {
			unset( self::$holds[ $run ] );
		}
		return false;
	}

	/**
	 * Whether the last renewal (beat(), still_held()) failed on a database
	 * error, not a hold taken over (review 3's LOW).
	 *
	 * @return bool
	 */
	public static function renew_failed() {
		return self::$renew_error;
	}

	/**
	 * Let go of a run's hold: this request's own, never one taken over since.
	 *
	 * @param string $run The run.
	 * @return void
	 */
	private static function let_go( $run ) {
		if ( ! isset( self::$holds[ $run ] ) ) {
			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::RUN_HOLD_PREFIX . $run, self::$holds[ $run ][0] ) );
		unset( self::$holds[ $run ] );
	}

	/**
	 * At the request's end, every hold this request still has (fix round 1,
	 * review 1's M3): a run PHP stopped - its time limit, a fatal error, an
	 * exit - lets go at once, so the next runs on time. Only a request
	 * killed outright, with no shutdown at all, leaves its hold to pass
	 * (RUN_HOLD_SECONDS).
	 *
	 * @return void
	 */
	public static function let_go_all() {
		foreach ( array_keys( self::$holds ) as $run ) {
			self::let_go( $run );
		}
	}

	/**
	 * Put "Every 5 minutes" back after the plugin is active again (fix round
	 * 1, review 1's M4): on a paid plan, and only while the interval is still
	 * the Every 15 Minutes deactivate() stored - one chosen since stands.
	 * The mark (RESTORE_KEY) goes either way, said once; the settings are
	 * written onto their row as the database holds it now, as
	 * TCGiant_Sync_Inventory::save_settings_keys() writes them.
	 *
	 * @param string $interval The interval as stored now.
	 * @param string $was      The mark: the interval before the deactivation.
	 * @return string The interval to schedule.
	 */
	private static function restore_five_minutes( $interval, $was ) {
		$back = self::FIVE_MINUTES === $was && self::FIFTEEN_MINUTES === $interval && self::five_minutes_allowed();

		$row = TCGiant_Sync_Inventory::settings_row();
		unset( $row[ self::RESTORE_KEY ] );
		if ( $back ) {
			$row['sync_interval'] = self::FIVE_MINUTES;
		}
		TCGiant_Sync_Inventory::forget_settings_copy();
		update_option( 'tcgiant_sync_ebay_settings', $row );

		if ( $back ) {
			TCGiant_Sync_Logger::log( 'Auto-Sync: "Every 5 minutes" is back, as it was set when TCGiant Sync was deactivated (it was stored as Every 15 Minutes meanwhile, for an older version).' );
			return self::FIVE_MINUTES;
		}
		if ( self::FIVE_MINUTES === $was && self::FIFTEEN_MINUTES === $interval ) {
			TCGiant_Sync_Logger::log( 'Auto-Sync: "Every 5 minutes" was set when TCGiant Sync was deactivated; it is for paid plans, so Every 15 Minutes stays.' );
		}

		return $interval;
	}

	// ───────────────────────────────────────────────────────────────────────────
	// Cron dispatch — works where WordPress's own spawn_cron() does not
	// ───────────────────────────────────────────────────────────────────────────

	/**
	 * Whether a loopback dispatch has been queued for this request.
	 *
	 * @var bool
	 */
	private static $dispatch_queued = false;

	/**
	 * Plugin cron hooks that background work depends on.
	 */
	const BACKGROUND_HOOKS = array(
		'tcgiant_sync_scan_resume',
		'tcgiant_sync_localize_images',
		'tcgiant_sync_poll_ebay_cron',
		'tcgiant_sync_import_orders',
		'tcgiant_sync_check_ended_listings',
		'tcgiant_sync_photo_cleanup',
		'tcgiant_sync_size_trim',
	);

	/**
	 * Ask for WP-Cron to be poked at the end of this request.
	 *
	 * WordPress's spawn_cron() returns immediately when DOING_CRON is defined,
	 * which is precisely the situation the page scanner is in when it chains
	 * its next batch — so the kick never happened and resumption waited for the
	 * next natural tick. It also does nothing useful mid-request, because
	 * wp-cron.php would just hit the still-held "doing_cron" lock.
	 *
	 * Deferring to shutdown solves both: by then the current cron run has
	 * released its lock, so the loopback is actually able to pick up work.
	 *
	 * @return void
	 */
	public static function request_dispatch() {
		if ( self::$dispatch_queued ) {
			return;
		}
		self::$dispatch_queued = true;
		add_action( 'shutdown', array( __CLASS__, 'dispatch_now' ), 100 );
	}

	/**
	 * Fire a non-blocking loopback request at wp-cron.php.
	 *
	 * Unlike spawn_cron(), this works with DISABLE_WP_CRON set: that constant
	 * only stops WordPress spawning cron automatically on page loads, it does
	 * not stop wp-cron.php running when something asks it to.
	 *
	 * @return void
	 */
	public static function dispatch_now() {
		self::$dispatch_queued = false;

		// Respect the same lock core uses, so we never stampede an in-flight run.
		$now  = microtime( true );
		$lock = (float) get_transient( 'doing_cron' );
		$timeout = defined( 'WP_CRON_LOCK_TIMEOUT' ) ? WP_CRON_LOCK_TIMEOUT : 60;

		if ( $lock > $now + 10 * MINUTE_IN_SECONDS ) {
			$lock = 0; // Nonsensical future value; treat as stale.
		}
		if ( $lock + $timeout > $now ) {
			return; // A cron run is already in progress.
		}

		$doing_wp_cron = sprintf( '%.22F', $now );
		set_transient( 'doing_cron', $doing_wp_cron );

		$cron_request = apply_filters(
			'cron_request',
			array(
				'url'  => add_query_arg( 'doing_wp_cron', $doing_wp_cron, site_url( 'wp-cron.php' ) ),
				'key'  => $doing_wp_cron,
				'args' => array(
					'timeout'   => 0.01,
					'blocking'  => false,
					'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
				),
			),
			$doing_wp_cron
		);

		wp_remote_post( $cron_request['url'], $cron_request['args'] );
	}

	/**
	 * Opportunistically poke cron when the plugin has overdue background work.
	 *
	 * Hosts that set DISABLE_WP_CRON without configuring a replacement system
	 * cron leave every scheduled task stranded — most visibly image
	 * localization, so products keep pointing at eBay-hosted images that die
	 * when the listing ends. Admin page views are a reliable source of requests
	 * on an active store, so they are used to keep things moving.
	 *
	 * Throttled, and only when something is actually overdue.
	 *
	 * @return void
	 */
	public static function maybe_dispatch_overdue() {
		if ( wp_doing_ajax() || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return;
		}

		if ( get_transient( 'tcgiant_cron_heartbeat' ) ) {
			return;
		}
		set_transient( 'tcgiant_cron_heartbeat', 1, MINUTE_IN_SECONDS );

		$now = time();
		foreach ( self::BACKGROUND_HOOKS as $hook ) {
			$next = wp_next_scheduled( $hook );
			if ( $next && $next <= $now ) {
				self::request_dispatch();
				return;
			}
		}
	}

	/**
	 * Run every plugin cron event that is currently due, in this request.
	 *
	 * Used by the "Process Queue" button, which promises to run pending
	 * background work immediately. Action Scheduler's queue runner only covers
	 * Action Scheduler; the page-scan resume and image localization are WP-Cron
	 * events, so on a host with broken cron — precisely when someone reaches
	 * for that button — draining Action Scheduler alone achieves nothing.
	 *
	 * @return array{ran:string[], due:int} Hooks executed, and how many were due.
	 */
	public static function run_due_events_now() {
		TCGiant_Sync_Runtime::raise_time_limit( 300 );

		$ran = array();
		$now = time();

		foreach ( self::BACKGROUND_HOOKS as $hook ) {
			$timestamp = wp_next_scheduled( $hook );
			if ( ! $timestamp || $timestamp > $now ) {
				continue;
			}

			// Take the event off the schedule before running it, so a crash
			// cannot leave it looping, and re-entrant scheduling inside the
			// callback still works.
			wp_unschedule_event( $timestamp, $hook );

			try {
				do_action( $hook );
				$ran[] = $hook;
			} catch ( Exception $e ) {
				TCGiant_Sync_Logger::error( sprintf( 'Manual queue run: %s failed — %s', $hook, $e->getMessage() ) );
			} catch ( Error $e ) {
				TCGiant_Sync_Logger::error( sprintf( 'Manual queue run: %s fatal — %s', $hook, $e->getMessage() ) );
			}
		}

		return array( 'ran' => $ran, 'due' => count( $ran ) );
	}

	/**
	 * Human-readable label for a plugin cron hook.
	 *
	 * @param string $hook Hook name.
	 * @return string
	 */
	public static function describe_hook( $hook ) {
		$labels = array(
			'tcgiant_sync_scan_resume'          => __( 'continued the eBay scan', 'tcgiant-sync' ),
			'tcgiant_sync_localize_images'      => __( 'downloaded pending images', 'tcgiant-sync' ),
			'tcgiant_sync_poll_ebay_cron'       => __( 'ran the scheduled eBay sync', 'tcgiant-sync' ),
			'tcgiant_sync_import_orders'        => __( 'imported eBay orders', 'tcgiant-sync' ),
			'tcgiant_sync_check_ended_listings' => __( 'checked for ended listings', 'tcgiant-sync' ),
			'tcgiant_sync_photo_cleanup'        => __( 'removed photos of deleted products', 'tcgiant-sync' ),
			'tcgiant_sync_size_trim'            => __( 'removed old large copies of downloaded photos', 'tcgiant-sync' ),
		);
		return $labels[ $hook ] ?? $hook;
	}

	/**
	 * Report on how healthy scheduled background work looks.
	 *
	 * @return array{disabled:bool, overdue:string[], alternate:bool}
	 */
	public static function get_cron_health() {
		$overdue = array();
		$now     = time();

		foreach ( self::BACKGROUND_HOOKS as $hook ) {
			$next = wp_next_scheduled( $hook );
			// More than 15 minutes late is well beyond normal cron jitter.
			if ( $next && ( $now - $next ) > 15 * MINUTE_IN_SECONDS ) {
				$overdue[] = $hook;
			}
		}

		return array(
			'disabled'  => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'overdue'   => $overdue,
			'alternate' => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
		);
	}

	/**
	 * Rate limiter: prevent rapid-fire cron runs.
	 *
	 * @return bool True if OK to proceed, false if too soon.
	 */
	private function rate_limit_check() {
		$transient_key = 'tcgiant_sync_last_cron_run';
		$last_run = get_transient( $transient_key );

		if ( false !== $last_run ) {
			$elapsed = time() - (int) $last_run;
			if ( $elapsed < self::MIN_INTERVAL_SECONDS ) {
				TCGiant_Sync_Logger::log( sprintf(
					'WP-Cron: Rate limited — last run %d seconds ago (minimum %d). Skipping.',
					$elapsed, self::MIN_INTERVAL_SECONDS
				) );
				return false;
			}
		}

		set_transient( $transient_key, time(), self::MIN_INTERVAL_SECONDS );
		return true;
	}

	/**
	 * Run the polling task.
	 *
	 * Uses delta sync to only fetch items modified since the last successful sync.
	 * If no previous sync exists, it automatically falls back to a full sync.
	 */
	public function poll_ebay() {
		if ( ! $this->rate_limit_check() ) {
			return;
		}

		// "Every 5 minutes" (3.49.0): slowed to 15 near the day's ceiling,
		// and back. It asks eBay nothing.
		self::check_five_minutes();

		TCGiant_Sync_Logger::log( 'WP-Cron: Starting scheduled eBay poll (delta sync)...' );
		TCGiant_Sync_Importer::instance()->start_delta_sync();
	}

	/**
	 * Run the order syncing task.
	 */
	public function sync_orders() {
		// Every connected shop. Each eBay sale of a product linked to a listing
		// gets a stock check, which only ever lowers stock - 3.27.0 added that,
		// but left it behind the "Reduce WooCommerce stock on eBay sale?"
		// setting, which defaults to No, so most shops never ran it. That
		// setting now governs only what its label and hint describe: products
		// that are not linked to a listing - see sync_recent_orders().
		if ( ! TCGiant_Sync_OAuth::instance()->is_authenticated() ) {
			return;
		}
		
		TCGiant_Sync_Logger::log( 'WP-Cron: Starting scheduled eBay Order Sync...' );

		// On its own at "Every 5 minutes" (3.49.0): see run_alone().
		self::run_alone( 'order_sync', 'Order Sync', function () {
			TCGiant_Sync_Importer::instance()->sync_recent_orders();
		} );
	}

	/**
	 * Daily maintenance task — runs at 3 AM.
	 *
	 * Cleans up old logs, stale sync state, and orphaned AS entries.
	 */
	public function daily_maintenance() {
		TCGiant_Sync_Logger::log( 'Daily maintenance: Starting...' );
		$this->clean_old_logs();
		$this->clean_stale_sync_state();
		$this->warn_if_delta_behind();
		$this->clean_orphaned_as_entries();
		$this->log_daily_summary();
		TCGiant_Sync_Logger::log( 'Daily maintenance: Complete.' );
	}

	/**
	 * Remove log files older than 30 days.
	 */
	private function clean_old_logs() {
		// The logger writes to wp-content/uploads/tcgiant-sync/, not to a
		// "logs" directory inside the plugin folder. Pointing at the wrong
		// path meant this rotation task had never deleted anything.
		$log_dir = trailingslashit( TCGiant_Sync_Logger::get_log_dir() );
		if ( ! is_dir( $log_dir ) ) {
			return;
		}

		$cutoff = time() - ( 30 * DAY_IN_SECONDS );
		$cleaned = 0;

		foreach ( glob( $log_dir . '*.log' ) as $file ) {
			if ( filemtime( $file ) < $cutoff ) {
				@unlink( $file );
				$cleaned++;
			}
		}

		if ( $cleaned > 0 ) {
			TCGiant_Sync_Logger::log( sprintf( 'Daily maintenance: Cleaned %d old log file(s).', $cleaned ) );
		}
	}

	/**
	 * Reset syncs stuck in "scanning" for 24+ hours.
	 */
	private function clean_stale_sync_state() {
		$state = TCGiant_Sync_Importer::get_sync_state();
		if ( ! in_array( $state['status'], array( 'scanning', 'importing' ), true ) ) {
			return;
		}

		// last_activity is local time, and strtotime() read it as UTC, so this
		// was out by the site's offset: a stuck sync in Sydney was reset after
		// 35 hours rather than 24, and one in Los Angeles after 17.
		$idle = TCGiant_Sync_Importer::sync_idle_seconds( $state );
		if ( null !== $idle && $idle > DAY_IN_SECONDS ) {
			TCGiant_Sync_Logger::warning( sprintf(
				'Daily maintenance: Sync stuck in "%s" since %s. Resetting to idle.',
				$state['status'], $state['last_activity']
			) );
			TCGiant_Sync_Importer::update_sync_state( array(
				'status' => 'idle',
			) );
		}
	}

	/**
	 * Say so, once a day, when eBay's changes have not been read for a day.
	 *
	 * The reset above never fires on a sync that restarts every hour - it is
	 * never idle for a day, only stuck - so two shops sat on one window for
	 * days without a single line saying anything was wrong.
	 */
	private function warn_if_delta_behind() {
		$behind = TCGiant_Sync_Importer::delta_behind_seconds();

		if ( $behind <= TCGiant_Sync_Importer::delta_behind_threshold() ) {
			return;
		}

		$state = TCGiant_Sync_Importer::get_sync_state();

		TCGiant_Sync_Logger::error( sprintf(
			'eBay changes have not been read since %s, %s ago. Sales, ended listings and new listings since then have not reached WooCommerce. The lines above from the sync say why.',
			(string) ( $state['last_successful_sync_at'] ?? '' ),
			human_time_diff( time() - $behind, time() )
		) );
	}

	/**
	 * Clean up completed/failed AS entries older than 7 days.
	 */
	private function clean_orphaned_as_entries() {
		if ( ! class_exists( 'ActionScheduler_DBStore' ) ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'actionscheduler_actions';

		// Check if the table exists.
		if ( ! TCGiant_Sync_DB::table_exists() ) {
			return;
		}

		$cutoff    = gmdate( 'Y-m-d H:i:s', time() - ( 7 * DAY_IN_SECONDS ) );
		$logs_table = $wpdb->prefix . 'actionscheduler_logs';

		// Collect the ids first so the matching log rows can go too. Deleting
		// only from the actions table left orphaned log rows accumulating
		// forever, which is the larger of the two tables.
		$action_ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT action_id FROM {$table}
			 WHERE hook LIKE %s
			   AND status IN ('complete', 'failed', 'canceled')
			   AND scheduled_date_gmt < %s
			 LIMIT 5000",
			'tcgiant_sync_%',
			$cutoff
		) );

		if ( empty( $action_ids ) ) {
			return;
		}

		$placeholders = implode( ',', array_fill( 0, count( $action_ids ), '%d' ) );

		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$logs_table} WHERE action_id IN ({$placeholders})",
			$action_ids
		) );

		$deleted = $wpdb->query( $wpdb->prepare(
			"DELETE FROM {$table} WHERE action_id IN ({$placeholders})",
			$action_ids
		) );

		if ( $deleted > 0 ) {
			TCGiant_Sync_Logger::log( sprintf( 'Daily maintenance: Cleaned %d old AS entries.', $deleted ) );
		}
	}

	/**
	 * Log a daily summary of sync activity.
	 */
	private function log_daily_summary() {
		$state = TCGiant_Sync_Importer::get_sync_state();
		// The day's count itself (3.28.0). This read a setting nothing writes, so said 0.
		$api_calls = TCGiant_Sync_API::instance()->get_daily_call_count();

		TCGiant_Sync_Logger::log( sprintf(
			'Daily summary: Status=%s, Total found=%d, Processed=%d, Errors=%d, API calls today=%d',
			$state['status'], $state['total_found'], $state['total_processed'], $state['total_errors'], $api_calls
		) );
	}

	// ───────────────────────────────────────────────────────────────────────────
	// Auto-Relist Scheduler
	// ───────────────────────────────────────────────────────────────────────────

	/**
	 * Auto-relist ended eBay items that still have stock.
	 * Runs daily as part of maintenance. Disabled by default.
	 */
	public function auto_relist_ended_items() {
		$settings = get_option( 'tcgiant_sync_ebay_settings', array() );
		if ( empty( $settings['auto_relist_enabled'] ) ) {
			return;
		}

		// Every relist would be refused on a staging copy, but only after a
		// GetItem each to check it - up to fifty a day spent for nothing.
		$blocked = TCGiant_Sync_Environment::write_block();
		if ( $blocked ) {
			TCGiant_Sync_Environment::note_blocked( 'Auto-Relist', $blocked );
			return;
		}

		TCGiant_Sync_Logger::log( 'Auto-Relist: Checking for ended listings with stock > 0...' );

		global $wpdb;
		$table = TCGiant_Sync_DB::table_name();

		// Products recorded on another eBay site never come up, when the shop
		// imports only its own (TCGiant_Sync_Sites). Each would be refused, every
		// day, and fifty of them would take every place below - so no listing on
		// the shop's own site would ever be relisted again.
		$product_column  = TCGiant_Sync_DB::table_exists() ? 'l.product_id' : 'pm1.post_id';
		$other_sites_out = TCGiant_Sync_Sites::sql_keeps_out_other_sites( $product_column );

		// Nor a sold one - out of stock in WooCommerce, the Listings screen's
		// Sold view. Each was refused for having no stock, every day, and fifty
		// of them took every place below just as other sites' did: a shop
		// whose listings mostly sell had its unsold ones never relisted.
		// A flag, never a status compared across tables - see
		// TCGiant_Sync_DB::out_of_stock_sql().
		list( $stock_join, $out_of_stock ) = TCGiant_Sync_DB::out_of_stock_sql( $product_column );
		$sold_out                          = " AND {$out_of_stock} = 0";

		// Nor one the shop ended itself from WordPress - End Listing on the
		// product or on the Listings screen, _ebay_end_reason by_shop
		// (TCGiant_Sync_Inventory::END_BY_SHOP) for the very listing the
		// product follows. It was taken off eBay on purpose, stock and all.
		// With the sold rows out of the way, Auto-Relist would otherwise reach
		// it and put it straight back up, fees and all. A relist the shop
		// asks for by hand still goes. An end made in Seller Hub carries the
		// same mark once eBay's reason for it is read (3.28.5): at its settle,
		// or by the GetItem relist_ended_listing() makes of each row below,
		// which then leaves it in the same run. The mark is spent when a new listing starts
		// (SETTLE_KEYS). The listing is compared within
		// wp_postmeta, never with the listings table's column: two tables can
		// differ in collation (TCGiant_Sync_DB::out_of_stock_sql()).
		$shop_ended = " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} er
				   INNER JOIN {$wpdb->postmeta} eri ON eri.post_id = er.post_id AND eri.meta_key = '_ebay_end_reason_item'
				   INNER JOIN {$wpdb->postmeta} eci ON eci.post_id = er.post_id AND eci.meta_key = '_ebay_item_id' AND eci.meta_value = eri.meta_value
				   WHERE er.post_id = {$product_column} AND er.meta_key = '_ebay_end_reason' AND er.meta_value = 'by_shop' )";

		// The 50 in turn (3.28.5): never tried first, then the one tried
		// longest ago, by the mark each row taken gets below. A row refused
		// every day for a reason of its own - eBay no longer has the item, a
		// relist another product follows, stock only on variations a relist
		// cannot send, a push under way - took a place every day in table
		// order, and 50 of them left every other row waiting for good. A
		// number, compared as one in MySQL and in SQLite alike.
		$in_turn = " ORDER BY COALESCE( ( SELECT MAX( CAST( rt.meta_value AS UNSIGNED ) ) FROM {$wpdb->postmeta} rt
				   WHERE rt.post_id = {$product_column} AND rt.meta_key = '" . self::RELIST_TRIED_KEY . "' ), 0 ) ASC, {$product_column} ASC";

		// Check if custom table exists.
		if ( ! TCGiant_Sync_DB::table_exists() ) {
			// Fall back to post meta query.
			$ended_products = $wpdb->get_results(
				"SELECT pm1.post_id, pm1.meta_value AS ebay_item_id
				 FROM {$wpdb->postmeta} pm1
				 INNER JOIN {$wpdb->postmeta} pm2 ON pm1.post_id = pm2.post_id AND pm2.meta_key = '_ebay_listing_status'
				 INNER JOIN {$wpdb->posts} p ON pm1.post_id = p.ID{$stock_join}
				 WHERE pm1.meta_key = '_ebay_item_id'
				   AND pm2.meta_value = 'Ended'
				   AND p.post_status = 'publish'{$other_sites_out}{$sold_out}{$shop_ended}{$in_turn}
				 LIMIT 50",
				ARRAY_A
			);
		} else {
			// Published products only, matching the post-meta branch above. This
			// branch never filtered on post status, which did not matter while the
			// table was never created and the fallback always ran. It matters now:
			// without it, trashed and draft products whose listings had ended would
			// be relisted on eBay, live, where their owner cannot see them.
			$ended_products = $wpdb->get_results(
				"SELECT l.product_id, l.ebay_item_id
				 FROM {$table} l
				 INNER JOIN {$wpdb->posts} p ON p.ID = l.product_id{$stock_join}
				 WHERE l.listing_status = 'Ended'
				   AND p.post_status = 'publish'{$other_sites_out}{$sold_out}{$shop_ended}{$in_turn}
				 LIMIT 50",
				ARRAY_A
			);
		}

		if ( empty( $ended_products ) ) {
			TCGiant_Sync_Logger::log( 'Auto-Relist: No ended listings found.' );
			return;
		}

		$api = TCGiant_Sync_API::instance();
		$relisted = 0;
		$skipped = 0;
		// The listings left this run as ended by the seller on eBay (3.28.5):
		// each said once.
		$left_by_shop = array();
		// Those left because "Keep back from eBay" or "Show at most on eBay"
		// leaves eBay nothing of their stock (3.45.0 fix round 1, review 1's
		// L5): counted for the summary.
		$kept_back = 0;

		foreach ( $ended_products as $row ) {
			$product_id   = (int) ( $row['product_id'] ?? $row['post_id'] ?? 0 );
			$ebay_item_id = $row['ebay_item_id'] ?? '';

			if ( empty( $ebay_item_id ) || ! $product_id ) {
				continue;
			}

			// Its turn taken, whatever comes of it: to the back of the queue.
			update_post_meta( $product_id, self::RELIST_TRIED_KEY, time() );

			// A listing eBay no longer has: a relist would only fail, every day.
			if ( (string) $ebay_item_id === (string) get_post_meta( $product_id, '_ebay_unreadable_item', true ) ) {
				$skipped++;
				continue;
			}

			// eBay relisted it as a listing another product follows, which the
			// log has said. Asked again only once that product lets go of it,
			// or this one moves on: until then the answer is the same.
			$held = explode( '>', (string) get_post_meta( $product_id, '_ebay_relist_held', true ) );
			if ( 2 === count( $held ) && (string) $ebay_item_id === $held[0]
				&& TCGiant_Sync_Listing_Link::find_products_sharing_item_id( $product_id, $held[1] ) ) {
				$skipped++;
				continue;
			}

			// Its stock is only where a relist cannot send it, which the log
			// has said. Asked again once the stock or the listing changes.
			$unsendable = (string) get_post_meta( $product_id, '_ebay_relist_unsendable', true );
			if ( '' !== $unsendable ) {
				$variable = wc_get_product( $product_id );
				if ( $variable && $variable->is_type( 'variable' )
					&& $unsendable === (string) $ebay_item_id . '>' . TCGiant_Sync_Exporter::relist_stock_state( $variable ) ) {
					$skipped++;
					continue;
				}
			}

			// Refused for its photos (3.32.1 fix round 1), which the log has
			// said: asked again only once its photos or its listing change, or
			// after a week (fix round 2) - no GetItem and no upload every day
			// until then.
			if ( '' !== (string) get_post_meta( $product_id, TCGiant_Sync_Exporter::RELIST_PHOTOS_MEMO, true ) ) {
				$pictured = wc_get_product( $product_id );
				if ( $pictured && TCGiant_Sync_Exporter::relist_photos_refused( $pictured, (string) $ebay_item_id ) ) {
					$skipped++;
					continue;
				}
			}

			// Every check - stock, whether eBay says it sold out, the right call
			// for its format, the quantity - is in the exporter, shared with bulk
			// Relist. This used to check WooCommerce's stock only and send no
			// quantity, so eBay relisted at whatever it had left.
			$result = TCGiant_Sync_Exporter::instance()->relist_ended_listing( $product_id, 'Auto-Relist' );

			if ( is_wp_error( $result ) && 'relist_refused' === $result->get_error_code() ) {
				$skipped++;

				// Ended by the seller - in Seller Hub, as eBay's answer said, or
				// with End Listing here: said, once a listing a run, as nothing
				// else in the log would say why it stays ended.
				$ended = $result->get_error_data();
				if ( is_array( $ended ) && ! empty( $ended['buffer'] ) ) {
					$kept_back++;
				}
				if ( is_array( $ended ) && ! empty( $ended['ended_by_shop'] ) && ! isset( $left_by_shop[ (string) $ended['ended_by_shop'] ] ) ) {
					$left_by_shop[ (string) $ended['ended_by_shop'] ] = true;
					TCGiant_Sync_Logger::log( sprintf(
						'Auto-Relist: Did not relist eBay #%s (WC #%d): %s. Relist it by hand to put it back up.',
						$ended['ended_by_shop'], $product_id, $result->get_error_message()
					) );
				}
				continue;
			}

			if ( is_wp_error( $result ) ) {
				TCGiant_Sync_Logger::error( sprintf(
					'Auto-Relist: Failed to relist eBay #%s (WC #%d): %s',
					$ebay_item_id, $product_id, $result->get_error_message()
				) );
				continue;
			}

			$relisted++;
		}

		TCGiant_Sync_Logger::log( sprintf(
			'Auto-Relist: Complete. %d relisted, %d not relisted (no stock, sold out on eBay, ended by you on eBay, already live, on another eBay site, or its last push is still under way or did not finish).',
			$relisted, $skipped
		) . ( $kept_back > 0 ? sprintf(
			' %d of them not relisted because "Keep back from eBay" or "Show at most on eBay" leaves eBay none of its stock.',
			$kept_back
		) : '' ), $relisted > 0 ? 'success' : 'info' );
	}

	// ───────────────────────────────────────────────────────────────────────────
	// Listing Type Meta Backfill
	// ───────────────────────────────────────────────────────────────────────────

	/**
	 * One-time migration: backfill _ebay_listing_type for products that have
	 * _ebay_item_id but no listing type set.
	 */
	public function maybe_backfill_listing_type() {
		if ( get_option( 'tcgiant_listing_type_backfilled', false ) ) {
			return;
		}

		global $wpdb;

		// Find all products with _ebay_item_id but no _ebay_listing_type.
		$products = $wpdb->get_col(
			"SELECT pm.post_id FROM {$wpdb->postmeta} pm
			 LEFT JOIN {$wpdb->postmeta} pm2 ON pm.post_id = pm2.post_id AND pm2.meta_key = '_ebay_listing_type'
			 WHERE pm.meta_key = '_ebay_item_id'
			   AND pm.meta_value != ''
			   AND pm2.meta_id IS NULL
			 LIMIT 500"
		);

		$batch_size = 500;

		if ( ! empty( $products ) ) {
			foreach ( $products as $product_id ) {
				update_post_meta( (int) $product_id, '_ebay_listing_type', 'FixedPriceItem' );
			}
			TCGiant_Sync_Logger::log( sprintf(
				'Listing type backfill: Set %d products to FixedPriceItem (default).',
				count( $products )
			) );
		}

		// Only declare the migration finished once a batch comes back short.
		// Marking it done after the first 500 rows left every store with more
		// than 500 eBay-linked products permanently half-backfilled — the
		// remainder never got a listing type, so they were excluded from the
		// listing-type filters and the auto-relist query.
		if ( count( $products ) < $batch_size ) {
			update_option( 'tcgiant_listing_type_backfilled', true );
		}
	}

	/**
	 * Deactivation hook to clear cron.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'tcgiant_sync_poll_ebay_cron' );
		wp_clear_scheduled_hook( 'tcgiant_sync_daily_maintenance' );
		wp_clear_scheduled_hook( 'tcgiant_sync_check_ended_listings' );
		wp_clear_scheduled_hook( 'tcgiant_sync_weekly_full' );
		wp_clear_scheduled_hook( 'tcgiant_sync_weekly_full_retry' );   // 3.30.1.
		delete_option( 'tcgiant_sync_weekly_retry_since' );   // Its first refusal, 3.30.1.
		wp_clear_scheduled_hook( 'tcgiant_sync_reconcile_inventory' );
		wp_clear_scheduled_hook( 'tcgiant_sync_reconcile_stall' );   // The weekly check's stall check, 3.28.0.
		wp_clear_scheduled_hook( 'tcgiant_sync_import_orders' );
		wp_clear_scheduled_hook( 'tcgiant_sync_scan_resume' );
		TCGiant_Sync_Image_Localizer::deactivate();
		TCGiant_Sync_Photo_Cleanup::deactivate();
		TCGiant_Sync_Size_Trim::deactivate();

		// "Every 5 minutes" stored as Every 15 Minutes while the plugin is
		// off, with a mark to put it back (fix round 1, review 1's M4): an
		// older version installed meanwhile knows no 5-minute schedule, and
		// WordPress would refuse it, leaving no scheduled sync at all.
		// WordPress deactivates a plugin silently before it updates one, so
		// an update never comes here.
		$settings = get_option( 'tcgiant_sync_ebay_settings', array() );
		if ( is_array( $settings ) && self::FIVE_MINUTES === ( $settings['sync_interval'] ?? '' ) ) {
			$settings['sync_interval']     = self::FIFTEEN_MINUTES;
			$settings[ self::RESTORE_KEY ] = self::FIVE_MINUTES;
			update_option( 'tcgiant_sync_ebay_settings', $settings );
		}
	}
}
