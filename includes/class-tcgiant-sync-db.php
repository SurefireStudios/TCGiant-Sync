<?php
/**
 * Database Manager
 *
 * Manages the custom tcgiant_listings table for tracking eBay-linked products.
 * Provides high-performance queries for the Listings admin page.
 *
 * @package TCGiant_Sync
 * @license GPL-2.0-or-later
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * TCGiant_Sync_DB class
 */
class TCGiant_Sync_DB {

	/**
	 * Table version for schema migrations.
	 */
	const TABLE_VERSION = '1.2.0';

	/**
	 * Columns that must exist before the schema counts as installed.
	 *
	 * Not the whole table - the ones added by a migration, which are the ones
	 * that can quietly fail to arrive and then be read by an ORDER BY.
	 */
	const REQUIRED_COLUMNS = array( 'ebay_start_time', 'ebay_end_time' );

	/**
	 * Version marker for the postmeta index migration.
	 */
	const POSTMETA_INDEX_VERSION = '1';

	/**
	 * Option key recording which postmeta index migration has run.
	 */
	const POSTMETA_INDEX_OPTION = 'tcgiant_postmeta_index_version';

	/**
	 * Name of the index added to wp_postmeta.
	 */
	const POSTMETA_INDEX_NAME = 'tcgiant_key_value';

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
	 * Get the full table name.
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'tcgiant_listings';
	}

	/**
	 * Cached result of the table-existence check.
	 *
	 * @var bool|null
	 */
	private static $table_exists = null;

	/**
	 * Backfill state. The table version says the table exists; these say how far
	 * the one-time copy from post meta has got. They are separate on purpose - a
	 * backfill that runs out of time must not make the table look uncreated.
	 */
	/**
	 * Cached name of WooCommerce's lookup table, '' when absent, null when
	 * it has not been looked for yet.
	 *
	 * @var string|null
	 */
	private static $lookup_table = null;

	/**
	 * Cached column list for the listings table, null until looked up.
	 *
	 * @var array|null
	 */
	private static $columns = null;

	const BACKFILL_OPTION  = 'tcgiant_listings_backfill';
	const BACKFILL_VERSION = '3';
	const BACKFILL_CURSOR  = 'tcgiant_listings_backfill_cursor';
	const BACKFILL_BATCH   = 500;
	const BACKFILL_SECONDS = 1.5;

	/** Set while we are writing post meta ourselves, so the mirror does not echo. */
	private static $mirroring = false;

	/**
	 * Whether the custom listings table exists.
	 *
	 * Cached per request: this is consulted once per imported product, so an
	 * uncached SHOW TABLES would add one round-trip per item.
	 *
	 * @return bool
	 */
	public static function table_exists() {
		if ( null !== self::$table_exists ) {
			return self::$table_exists;
		}

		global $wpdb;
		$table = self::table_name();
		self::$table_exists = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table );

		return self::$table_exists;
	}

	/**
	 * WooCommerce's own product lookup table, if this store has one.
	 *
	 * WooCommerce has maintained this since 3.6 and keys it on product_id,
	 * which is what makes reading live stock on a listings screen cheap. It is
	 * still checked for rather than assumed: a store that has never run the
	 * lookup-table regeneration, or one restored from a partial dump, would
	 * otherwise turn every Listings page into a database error.
	 *
	 * @return string Table name, or '' when there is none to join.
	 */
	/**
	 * Whether a column this code knows about is actually in the table.
	 *
	 * Cheap insurance against the fault that made this necessary. A migration
	 * can fail silently, and a sort on a column that is not there does not
	 * degrade - the query errors and the seller is shown an empty list with
	 * nothing to explain it. One query per request, then cached.
	 *
	 * @param string $column Column name.
	 * @return bool
	 */
	public static function has_column( $column ) {
		if ( null === self::$columns ) {
			global $wpdb;
			$found = self::table_exists() ? $wpdb->get_col( 'SHOW COLUMNS FROM ' . self::table_name() ) : array();
			self::$columns = is_array( $found ) ? $found : array();
		}

		return in_array( $column, self::$columns, true );
	}

	public static function lookup_table() {
		if ( null !== self::$lookup_table ) {
			return self::$lookup_table;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wc_product_meta_lookup';
		self::$lookup_table = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) ? $table : '';

		return self::$lookup_table;
	}

	/**
	 * Constructor — create or upgrade the table, and add the index.
	 *
	 * Called directly. These were two add_action( 'plugins_loaded', ..., 5 )
	 * and ( ..., 6 ) registrations - added from inside a constructor that is
	 * itself reached from plugins_loaded at priority 20. WordPress will not
	 * run a callback registered at a priority the pass in progress has
	 * already gone by, so neither ever ran, on any site, since the table was
	 * introduced.
	 *
	 * Nothing said so. The table simply did not exist, table_exists() was
	 * false everywhere, every upsert() returned false without writing, and
	 * the Listings screen showed "No eBay-linked products found" to everyone
	 * for ever. A coin dealer told us: "there are no products listed to tick".
	 *
	 * Only where the table is used, and where a one-off migration of every
	 * linked product may take its time: admin screens, admin-ajax, cron and
	 * WP-CLI. A shopper's page load pays nothing for this.
	 */
	public function __construct() {
		add_action( 'added_post_meta', array( $this, 'mirror_meta_to_row' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'mirror_meta_to_row' ), 10, 4 );

		if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}

		$this->maybe_create_table();
		$this->maybe_backfill_listings();
		$this->maybe_add_postmeta_index();
	}

	/**
	 * Keep the table in step with the product it describes.
	 *
	 * The row is a mirror, and a mirror that only some writers know about goes
	 * stale. The ended-listing check, the stock listener, the End Listing
	 * button and the bulk job all mark a listing ended by writing post meta;
	 * none of them knew about this table, so the Listings screen would have gone
	 * on showing every one of them as Active, and the auto-relist scheduler -
	 * which reads this table when it exists - would have found nothing to
	 * relist. One listener beats seven call sites and the next one somebody
	 * forgets.
	 *
	 * Existing rows only. This never creates one, so it cannot invent rows for
	 * posts that are not linked listings.
	 *
	 * @param int    $meta_id    Unused.
	 * @param int    $post_id    Product the meta belongs to.
	 * @param string $meta_key   Meta key written.
	 * @param mixed  $meta_value Value written.
	 * @return void
	 */
	public function mirror_meta_to_row( $meta_id, $post_id, $meta_key, $meta_value ) {
		$columns = array(
			'_ebay_listing_status' => 'listing_status',
			'_ebay_listing_type'   => 'listing_type',
			'_ebay_item_id'        => 'ebay_item_id',
			'_ebay_start_time'     => 'ebay_start_time',
			'_ebay_end_time'       => 'ebay_end_time',
		);

		if ( self::$mirroring || ! isset( $columns[ $meta_key ] ) || is_array( $meta_value ) ) {
			return;
		}

		if ( ! self::table_exists() ) {
			return;
		}

		global $wpdb;

		$wpdb->update(
			self::table_name(),
			array( $columns[ $meta_key ] => (string) $meta_value ),
			array( 'product_id' => (int) $post_id )
		);
	}

	/**
	 * Add a composite index to wp_postmeta for our meta lookups.
	 *
	 * WordPress indexes postmeta.meta_key but not meta_value, so a query like
	 *
	 *     meta_key = '_tcgiant_source_url' AND meta_value = '<url>'
	 *
	 * scans every row carrying that key. The image localizer runs exactly that
	 * lookup once per image, so a 10,000-product store with eight images each
	 * performs ~80,000 lookups, each scanning the full set of source-URL rows.
	 * The same shape is used for _ebay_item_id and _ebay_sku.
	 *
	 * Runs once, guarded by an option, and is deliberately non-fatal: if the
	 * database user lacks ALTER rights, or the table is too large to alter on
	 * this request, the plugin still works — just more slowly.
	 */
	public function maybe_add_postmeta_index() {
		if ( get_option( self::POSTMETA_INDEX_OPTION ) === self::POSTMETA_INDEX_VERSION ) {
			return;
		}

		global $wpdb;

		// Never attempt this mid-import; an ALTER on a large table plus a
		// running scan is a bad combination on shared hosting.
		$state = get_option( 'tcgiant_sync_state', array() );
		if ( is_array( $state ) && in_array( $state['status'] ?? '', array( 'scanning', 'importing' ), true ) ) {
			return;
		}

		// Already present (possibly added by hand or by another install)?
		$existing = $wpdb->get_results( $wpdb->prepare(
			"SHOW INDEX FROM {$wpdb->postmeta} WHERE Key_name = %s",
			self::POSTMETA_INDEX_NAME
		) );

		if ( ! empty( $existing ) ) {
			update_option( self::POSTMETA_INDEX_OPTION, self::POSTMETA_INDEX_VERSION, false );
			return;
		}

		// meta_value is LONGTEXT, so it must be prefix-indexed. 191 characters
		// is the safe maximum under utf8mb4 with a 767-byte index limit.
		$wpdb->hide_errors();
		$result = $wpdb->query(
			"ALTER TABLE {$wpdb->postmeta}
			 ADD INDEX " . self::POSTMETA_INDEX_NAME . " (meta_key(32), meta_value(191))"
		);
		$wpdb->show_errors();

		if ( false === $result ) {
			// Record the attempt anyway so we do not retry on every request.
			update_option( self::POSTMETA_INDEX_OPTION, self::POSTMETA_INDEX_VERSION, false );
			TCGiant_Sync_Logger::warning(
				'Could not add the tcgiant_key_value index to wp_postmeta (' . $wpdb->last_error . '). '
				. 'Image deduplication and eBay ID lookups will be slower on large stores. '
				. 'A database administrator can add it manually.'
			);
			return;
		}

		update_option( self::POSTMETA_INDEX_OPTION, self::POSTMETA_INDEX_VERSION, false );
		TCGiant_Sync_Logger::log( 'Added the tcgiant_key_value index to wp_postmeta.', 'success' );
	}

	/**
	 * Create or upgrade the listings table.
	 */
	public function maybe_create_table() {
		$installed_version = get_option( 'tcgiant_listings_table_version', '' );
		if ( self::TABLE_VERSION === $installed_version ) {
			return;
		}

		global $wpdb;
		$table = self::table_name();
		$charset = $wpdb->get_charset_collate();

		/*
		 * Nothing but definitions below this line. No comments, blank lines or
		 * prose of any kind inside the statement.
		 *
		 * dbDelta does not parse SQL. It splits the field block on newlines and
		 * takes the first word of each line as a column name, so an ordinary
		 * SQL comment becomes a column called "--", every ALTER built from it is
		 * invalid, and the real columns beside it are not added either. That
		 * happened in 3.21.0: nine comment lines went in here, ebay_end_time was
		 * never created, and the first seller to sort by the new column put a
		 * column that did not exist into ORDER BY and got an empty screen.
		 *
		 * The two text dates are text on purpose. eBay sends ISO 8601 in UTC and
		 * the rest of the plugin stores and reads that string; it is fixed
		 * width, so it sorts correctly as text, and copying it verbatim means no
		 * conversion can go wrong in either direction. Every other date here is
		 * about our own record-keeping and none of them could tell a seller when
		 * a listing started or finished.
		 */
		$sql = "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			product_id BIGINT(20) UNSIGNED NOT NULL,
			ebay_item_id VARCHAR(20) NOT NULL DEFAULT '',
			listing_type VARCHAR(30) NOT NULL DEFAULT 'FixedPriceItem',
			listing_status VARCHAR(20) NOT NULL DEFAULT 'Active',
			ebay_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
			ebay_quantity INT NOT NULL DEFAULT 0,
			ebay_url VARCHAR(512) NOT NULL DEFAULT '',
			ebay_title VARCHAR(255) NOT NULL DEFAULT '',
			ebay_start_time VARCHAR(32) NOT NULL DEFAULT '',
			ebay_end_time VARCHAR(32) NOT NULL DEFAULT '',
			last_synced DATETIME NULL,
			last_pushed DATETIME NULL,
			variation_cache LONGTEXT,
			sync_error TEXT,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY product_id (product_id),
			KEY ebay_item_id (ebay_item_id),
			KEY listing_status (listing_status),
			KEY listing_type (listing_type),
			KEY ebay_start_time (ebay_start_time),
			KEY ebay_end_time (ebay_end_time),
			KEY last_synced (last_synced)
		) {$charset};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		// The table may have just been created, so drop any cached "missing".
		self::$table_exists = null;

		// Recorded now, before any copying. This used to be written only after a
		// per-row migration of every linked product had finished, inside the same
		// request - so on a large catalogue the request died first, nothing was
		// recorded, and the next admin page load started the whole thing again.
		// Only once the columns are actually there.
		//
		// This used to be written straight after dbDelta, which reports nothing
		// and whose ALTERs can fail silently. A migration that did not happen
		// was therefore recorded as finished and never attempted again - which
		// is why 3.21.0's missing column stayed missing. Checking costs one
		// query, once, and turns a silent failure into one that retries.
		$present = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
		$present = is_array( $present ) ? $present : array();
		$missing = array_diff( self::REQUIRED_COLUMNS, $present );

		if ( ! empty( $missing ) ) {
			TCGiant_Sync_Logger::error( sprintf(
				'Listings table is missing column(s) after the upgrade: %s. It will be attempted again on the next admin page.',
				implode( ', ', $missing )
			) );

			return;
		}

		update_option( 'tcgiant_listings_table_version', self::TABLE_VERSION );

		// Copying what is already linked is the backfill's job, in batches.
		if ( empty( $installed_version ) ) {
			update_option( self::BACKFILL_OPTION, 'pending', false );
		}
	}

	/**
	 * Copy products that are already linked to eBay into the table.
	 *
	 * Runs once, in batches, and stops when it has had its share of the
	 * request. What it replaced was a single unbounded pass: one query for the
	 * whole catalogue, then per row a $wpdb->replace() AND a get_the_title() -
	 * an uncached post read each, since the ids came from raw SQL and nothing
	 * primed the cache. Around 80,000 queries and every product object held in
	 * memory at once for a forty-thousand product shop, inside the admin request
	 * that happened to arrive first, with the "done" flag written only at the
	 * end - so a request that ran out of time recorded nothing and the next one
	 * started again from the beginning, for ever.
	 *
	 * Now: two queries per five hundred products, the title taken in SQL, a
	 * cursor saved after every batch, and a time budget. A small shop finishes
	 * on the first admin page load; a large one gets there over several, and
	 * neither ever pays more than about a second and a half at a time.
	 *
	 * INSERT IGNORE, so a row a push or an import has already written is never
	 * replaced by older post meta.
	 *
	 * @return void
	 */
	public function maybe_backfill_listings() {
		if ( self::BACKFILL_VERSION === get_option( self::BACKFILL_OPTION, '' ) ) {
			return;
		}

		if ( ! self::table_exists() ) {
			return;
		}

		global $wpdb;

		$table   = self::table_name();
		$cursor  = (int) get_option( self::BACKFILL_CURSOR, 0 );
		$started = microtime( true );
		$done    = 0;

		do {
			$ids = $wpdb->get_col( $wpdb->prepare(
				"SELECT DISTINCT p.ID
					FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_ebay_item_id'
					WHERE p.post_type = 'product'
						AND p.ID > %d
						AND pm.meta_value <> ''
					ORDER BY p.ID ASC
					LIMIT %d",
				$cursor,
				self::BACKFILL_BATCH
			) );

			if ( empty( $ids ) ) {
				update_option( self::BACKFILL_OPTION, self::BACKFILL_VERSION, false );
				delete_option( self::BACKFILL_CURSOR );

				if ( $done > 0 ) {
					TCGiant_Sync_Logger::log( sprintf(
						'Listings table: added %d product(s) that were already linked to eBay.',
						$done
					), 'success' );
				}

				return;
			}

			// Safe to interpolate: every id has been through intval().
			$in = implode( ',', array_map( 'intval', $ids ) );

			$wpdb->query( $wpdb->prepare(
				"INSERT INTO {$table}
					(product_id, ebay_item_id, listing_type, listing_status, ebay_price, ebay_quantity, ebay_title, ebay_start_time, ebay_end_time, last_synced, created_at)
				SELECT p.ID,
					MAX(CASE WHEN pm.meta_key = '_ebay_item_id' THEN pm.meta_value END),
					COALESCE(NULLIF(MAX(CASE WHEN pm.meta_key = '_ebay_listing_type' THEN pm.meta_value END), ''), 'FixedPriceItem'),
					COALESCE(NULLIF(MAX(CASE WHEN pm.meta_key = '_ebay_listing_status' THEN pm.meta_value END), ''), 'Active'),
					COALESCE(MAX(CASE WHEN pm.meta_key = '_price' THEN pm.meta_value END) + 0, 0),
					COALESCE(MAX(CASE WHEN pm.meta_key = '_stock' THEN pm.meta_value END) + 0, 0),
					LEFT(MAX(p.post_title), 255),
					COALESCE(LEFT(MAX(CASE WHEN pm.meta_key = '_ebay_start_time' THEN pm.meta_value END), 32), ''),
				COALESCE(LEFT(MAX(CASE WHEN pm.meta_key = '_ebay_end_time' THEN pm.meta_value END), 32), ''),
					%s, %s
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
				WHERE p.ID IN ({$in})
					AND pm.meta_key IN ('_ebay_item_id', '_ebay_listing_type', '_ebay_listing_status', '_price', '_stock', '_ebay_start_time', '_ebay_end_time')
				GROUP BY p.ID
				HAVING MAX(CASE WHEN pm.meta_key = '_ebay_item_id' THEN pm.meta_value END) <> ''
				ON DUPLICATE KEY UPDATE ebay_start_time = VALUES(ebay_start_time), ebay_end_time = VALUES(ebay_end_time)",
				current_time( 'mysql' ),
				current_time( 'mysql' )
			) );

			$cursor = (int) max( $ids );
			$done  += count( $ids );

			update_option( self::BACKFILL_CURSOR, $cursor, false );
		} while ( ( microtime( true ) - $started ) < self::BACKFILL_SECONDS );
	}

	// ───────────────────────────────────────────────────────────────────────────
	// CRUD Operations (dual-write: custom table + post meta)
	// ───────────────────────────────────────────────────────────────────────────

	/**
	 * Upsert a listing record (insert or update).
	 *
	 * @param array $data Listing data.
	 * @return int|false Row ID on success, false on failure.
	 */
	public static function upsert( $data ) {
		global $wpdb;
		$table = self::table_name();

		// Check if the table exists (cached — this runs once per imported
		// product, and a SHOW TABLES per product is thousands of wasted
		// round-trips on a large sync).
		if ( ! self::table_exists() ) {
			return false; // Table not yet created.
		}

		$product_id = (int) ( $data['product_id'] ?? 0 );
		if ( ! $product_id ) {
			return false;
		}

		// Only the columns the caller actually supplied.
		//
		// This used to fill every column from a list of defaults and hand the lot
		// to \$wpdb->update(), which writes whatever it is given. So a caller
		// saying no more than "this listing is Active again" also wrote
		// listing_type 'FixedPriceItem', price 0.00, quantity 0 and an empty
		// title over whatever was there - and dual-wrote that invented type onto
		// the product. The auto-relist scheduler does exactly that, so relisting
		// an auction stamped it as fixed price and the next push refused to run,
		// telling the seller to re-create an auction that already was one.
		$columns = array(
			'ebay_item_id',
			'listing_type',
			'listing_status',
			'ebay_price',
			'ebay_quantity',
			'ebay_url',
			'ebay_title',
			'ebay_start_time',
			'ebay_end_time',
			'last_synced',
			'last_pushed',
			'variation_cache',
			'sync_error',
		);

		$row = array();
		foreach ( $columns as $column ) {
			if ( array_key_exists( $column, $data ) ) {
				$row[ $column ] = $data[ $column ];
			}
		}

		if ( empty( $row ) ) {
			return false;
		}

		$existing = $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$table} WHERE product_id = %d",
			$product_id
		) );

		if ( $existing ) {
			$wpdb->update( $table, $row, array( 'product_id' => $product_id ) );
		} else {
			$row['product_id'] = $product_id;
			$row['created_at'] = current_time( 'mysql' );
			if ( ! isset( $row['last_synced'] ) ) {
				$row['last_synced'] = current_time( 'mysql' );
			}
			$wpdb->insert( $table, $row );
		}

		// Dual-write to post meta for backward compatibility. Guarded so the
		// mirror listener does not turn round and rewrite the row we just wrote.
		self::$mirroring = true;

		if ( ! empty( $row['ebay_item_id'] ) ) {
			update_post_meta( $product_id, '_ebay_item_id', $row['ebay_item_id'] );
			// Linked: an Unlink the product was given is over (3.53.0). The
			// key is TCGiant_Sync_Listing_Link::UNLINKED_META's.
			if ( ! empty( get_post_meta( $product_id, '_ebay_unlinked_from', true ) ) ) {
				delete_post_meta( $product_id, '_ebay_unlinked_from' );
			}
		}
		if ( ! empty( $row['listing_type'] ) ) {
			update_post_meta( $product_id, '_ebay_listing_type', $row['listing_type'] );
		}
		if ( ! empty( $row['listing_status'] ) ) {
			update_post_meta( $product_id, '_ebay_listing_status', $row['listing_status'] );
		}

		self::$mirroring = false;

		return $wpdb->insert_id ?: $existing;
	}

	/**
	 * Get a listing by product ID.
	 *
	 * @param int $product_id WooCommerce product ID.
	 * @return array|null Listing row or null.
	 */
	public static function get_by_product( $product_id ) {
		global $wpdb;
		$table = self::table_name();

		if ( ! TCGiant_Sync_DB::table_exists() ) {
			return null;
		}

		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE product_id = %d",
			$product_id
		), ARRAY_A );
	}

	/**
	 * Get a listing by eBay Item ID.
	 *
	 * @param string $ebay_item_id eBay Item ID.
	 * @return array|null Listing row or null.
	 */
	public static function get_by_ebay_id( $ebay_item_id ) {
		global $wpdb;
		$table = self::table_name();

		if ( ! TCGiant_Sync_DB::table_exists() ) {
			return null;
		}

		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE ebay_item_id = %s",
			$ebay_item_id
		), ARRAY_A );
	}

	/**
	 * Whether a row's product is out of stock in WooCommerce, as SQL - a flag,
	 * 1 or 0, never NULL - and the join it needs: from the lookup table where
	 * the store has one, and the product's own _stock_status where it has
	 * not, or where the lookup table has no row for it.
	 *
	 * A flag, not the status. Each column is compared with the literal on its
	 * own side, and only the two answers are merged:
	 *
	 *   COALESCE( lk.stock_status = 'outofstock', ( SELECT ss.meta_value = 'outofstock' ... ), 0 )
	 *
	 * The status itself, COALESCE( lk.stock_status, ( SELECT ss.meta_value ... ) ),
	 * compared with 'outofstock' afterwards, fails on a site whose lookup
	 * table and wp_postmeta are in different collations - a shop older than
	 * WordPress 4.2 with its postmeta converted to utf8mb4_unicode_ci beside
	 * WooCommerce's table made in utf8mb4_unicode_520_ci, or a MySQL 8 server
	 * default of utf8mb4_0900_ai_ci. MySQL and MariaDB merge COALESCE's
	 * arguments into one collation; two columns of the same character set and
	 * different collations merge to no collation at all (derivation NONE),
	 * which is allowed inside COALESCE, and then refused by the comparison:
	 * "Illegal mix of collations ... for operation '='". The statement fails
	 * whatever the data, so every Listings view would be empty, every count
	 * 0, and Auto-Relist would find nothing to do. A column compared with a
	 * literal takes the column's collation, and integers have none to mix.
	 * SQLite has no collation merging, so the harness checks the shape
	 * (tests/test-sold-view.php).
	 *
	 * @param string $product_column The column holding the product id.
	 * @return array [ join, flag ]
	 */
	public static function out_of_stock_sql( $product_column = 'l.product_id' ) {
		global $wpdb;

		$meta   = "(SELECT ss.meta_value = 'outofstock' FROM {$wpdb->postmeta} ss WHERE ss.post_id = {$product_column} AND ss.meta_key = '_stock_status' LIMIT 1)";
		$lookup = self::lookup_table();

		if ( $lookup ) {
			return array( " LEFT JOIN {$lookup} lk ON lk.product_id = {$product_column}", "COALESCE(lk.stock_status = 'outofstock', {$meta}, 0)" );
		}

		return array( '', "COALESCE({$meta}, 0)" );
	}

	/**
	 * The Listings screen's three views, each as an SQL condition over the
	 * out-of-stock flag above. Active is eBay's word for the listing. The
	 * other two are both over on eBay, and told apart by WooCommerce: Sold
	 * when the product is out of stock, Ended when it still has something to
	 * sell - in stock, or on backorder.
	 *
	 * Ended used to be the exact status "Ended", so a coin that sold sat
	 * beside one that ran out unsold, and the only way to find the sold ones
	 * was to open each.
	 *
	 * The one place a row is put in a view: the filter, the counts and the
	 * view each row says it is in are all built from these, so a count
	 * cannot disagree with the rows its link shows.
	 *
	 * @param string $out_of_stock From out_of_stock_sql().
	 * @return array View => condition.
	 */
	private static function view_conditions( $out_of_stock ) {
		$over = "l.listing_status <> 'Active'";

		return array(
			'Active' => "l.listing_status = 'Active'",
			'Ended'  => "( {$over} AND {$out_of_stock} = 0 )",
			'Sold'   => "( {$over} AND {$out_of_stock} = 1 )",
		);
	}

	/**
	 * What every listings query reads from: the table, its products - never
	 * a row that has outlived its product, nor one in the trash or an
	 * auto-draft - and the lookup table where there is one.
	 *
	 * The count and the rows used to read the table alone, so a trashed
	 * product stayed on the screen and in "All", for ever.
	 *
	 * @return string
	 */
	private static function from_sql() {
		global $wpdb;

		list( $join ) = self::out_of_stock_sql( 'l.product_id' );

		return self::table_name() . " l INNER JOIN {$wpdb->posts} p ON p.ID = l.product_id AND p.post_status NOT IN ( 'trash', 'auto-draft' ){$join}";
	}

	/**
	 * The filter half of a listings query, shared so that a bulk action acting
	 * on "everything matching" cannot drift from what the screen displayed.
	 *
	 * Columns are qualified because the row query joins WooCommerce's lookup
	 * table, and product_id exists on both sides of that join. Read with
	 * from_sql(), which supplies the joins the views need.
	 *
	 * @param array $args status (a view, or a stored status from an older
	 *                    link), type, search, ended_only (the Ended view's
	 *                    rows only, whatever the status), and origin
	 *                    (TCGiant_Sync_Ebay_Live::filter_sql(), 3.29.1).
	 * @return array [ where clause, parameters ]
	 */
	private static function build_where( array $args ) {
		global $wpdb;

		$where  = array( '1=1' );
		$params = array();

		list( , $out_of_stock ) = self::out_of_stock_sql( 'l.product_id' );
		$views           = self::view_conditions( $out_of_stock );

		if ( ! empty( $args['status'] ) && isset( $views[ $args['status'] ] ) ) {
			$where[] = $views[ $args['status'] ];
		} elseif ( ! empty( $args['status'] ) ) {
			// A link from before the views, to a status no view is named
			// for: that status, as it always was.
			$where[]  = 'l.listing_status = %s';
			$params[] = $args['status'];
		}

		// What a Relist of "everything matching" may take: neither the Sold
		// view, which has nothing left to sell, nor the Active one, which is
		// live - Relist asks eBay before it finds that out, and a select-all
		// on All spent a GetItem on every live listing to relist nothing.
		if ( ! empty( $args['ended_only'] ) ) {
			$where[] = $views['Ended'];
		}

		if ( ! empty( $args['type'] ) ) {
			$where[]  = 'l.listing_type = %s';
			$params[] = $args['type'];
		}

		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[]  = '(l.ebay_title LIKE %s OR l.ebay_item_id LIKE %s OR l.product_id = %d)';
			$params[] = $like;
			$params[] = $like;
			$params[] = (int) $args['search'];
		}

		// Who made the listing, and whose values its Updates send (3.29.1):
		// one of TCGiant_Sync_Ebay_Live::FILTERS, read from the products'
		// meta in the query itself.
		if ( ! empty( $args['origin'] ) && class_exists( 'TCGiant_Sync_Ebay_Live' ) ) {
			$origin = TCGiant_Sync_Ebay_Live::filter_sql( (string) $args['origin'], 'l.product_id' );
			if ( '' !== $origin ) {
				$where[] = $origin;
			}
		}

		return array( implode( ' AND ', $where ), $params );
	}

	/**
	 * Every product matching a set of filters, ignoring pagination.
	 *
	 * What "select all" resolves to. The page cannot post thousands of ids
	 * through a form without meeting max_input_vars, and posting only the
	 * twenty it has drawn is how a bulk action silently does a twentieth of
	 * what was asked. So the screen names the filters and the server runs the
	 * same query again without a LIMIT.
	 *
	 * @param array $args status, type, search and origin - as passed to
	 *                    query() - and ended_only.
	 * @return int[] Product ids.
	 */
	public static function find_product_ids( array $args ) {
		global $wpdb;

		if ( ! self::table_exists() ) {
			return array();
		}

		list( $where_clause, $params ) = self::build_where( wp_parse_args( $args, array(
			'status'     => '',
			'type'       => '',
			'search'     => '',
			'origin'     => '',
			'ended_only' => false,
		) ) );

		// Joined to the posts table so that a row outliving its product - or a
		// product in the trash - is never acted on by "everything matching".
		$from = self::from_sql();
		$sql  = "SELECT l.product_id FROM {$from}
			WHERE {$where_clause} ORDER BY l.product_id ASC";

		$ids = $params
			? $wpdb->get_col( $wpdb->prepare( $sql, $params ) )
			: $wpdb->get_col( $sql );

		return array_values( array_filter( array_map( 'absint', (array) $ids ) ) );
	}

	/**
	 * How many listings match a set of filters, in one query over the rows
	 * the Listings screen shows (3.29.1): the count its page would give.
	 *
	 * @param array $args status, type, search and origin, as query() takes them.
	 * @return int
	 */
	public static function count( array $args ) {
		global $wpdb;

		if ( ! self::table_exists() ) {
			return 0;
		}

		list( $where_clause, $params ) = self::build_where( wp_parse_args( $args, array(
			'status' => '',
			'type'   => '',
			'search' => '',
			'origin' => '',
		) ) );

		$sql = 'SELECT COUNT(*) FROM ' . self::from_sql() . " WHERE {$where_clause}";

		return (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $sql, $params ) ) : $wpdb->get_var( $sql ) );
	}

	/**
	 * Query listings with filters, pagination, and sorting.
	 *
	 * Used by the Listings admin page. Each row says which view it is in, as
	 * listing_view.
	 *
	 * @param array $args Query args.
	 * @return array { items: array, total: int }
	 */
	public static function query( $args = array() ) {
		global $wpdb;

		if ( ! TCGiant_Sync_DB::table_exists() ) {
			return array( 'items' => array(), 'total' => 0 );
		}

		$defaults = array(
			'status'   => '',      // Active, Ended or Sold (view_conditions()); another stored status matches exactly
			'type'     => '',      // FixedPriceItem, Chinese
			'search'   => '',      // Search by title, eBay ID, or product ID
			'origin'   => '',      // TCGiant_Sync_Ebay_Live::FILTERS (3.29.1)
			'orderby'  => 'updated_at',
			'order'    => 'DESC',
			'per_page' => 20,
			'page'     => 1,
		);

		$args = wp_parse_args( $args, $defaults );

		list( $where_clause, $params ) = self::build_where( $args );

		$lookup = self::lookup_table();

		// Stock and price as WooCommerce holds them right now, not as we recorded
		// them when we last pushed. The stored columns are written by a push, an
		// import or a manual link and by nothing else - so a sale left them
		// showing goods that had already gone, which is exactly what a seller
		// looking at the Ended tab notices first. A derived number cannot drift.
		$live_qty   = $lookup ? 'COALESCE(lk.stock_quantity, l.ebay_quantity)' : 'l.ebay_quantity';
		$live_price = $lookup ? 'COALESCE(lk.min_price, l.ebay_price)' : 'l.ebay_price';

		// Which view the row is in, from the same conditions as the filter.
		list( , $out_of_stock ) = self::out_of_stock_sql( 'l.product_id' );
		$views           = self::view_conditions( $out_of_stock );
		$in_view         = "CASE WHEN {$views['Active']} THEN 'Active' WHEN {$views['Sold']} THEN 'Sold' ELSE 'Ended' END";
		$from            = self::from_sql();

		// Whitelist orderby to prevent SQL injection. The value never reaches SQL;
		// it only chooses one of these expressions.
		$allowed_orderby = array(
			'product_id'     => 'l.product_id',
			'ebay_item_id'   => 'l.ebay_item_id',
			'listing_status' => 'l.listing_status',
			'listing_type'   => 'l.listing_type',
			'ebay_title'     => 'l.ebay_title',
			'last_synced'    => 'l.last_synced',
			'updated_at'     => 'l.updated_at',

			// Sorted on the same figure the column shows. Sorting by a stored
			// number while displaying a live one puts the rows in an order the
			// screen appears to contradict.
			'ebay_price'     => $live_price,
			'ebay_quantity'  => $live_qty,

			// The two dates about the listing rather than about our record of it:
			// when eBay started it, and when it ends or ended. Every other date
			// here is bookkeeping and could answer neither question.
			'ebay_start_time' => 'l.ebay_start_time',
			'ebay_end_time'  => 'l.ebay_end_time',
		);

		// A migration that did not arrive must cost a sort, not the whole list.
		// Sorting on a column the table does not have fails the query outright
		// and shows the seller nothing at all, which is how 3.21.0's missing
		// column was found - by a merchant, on the day.
		foreach ( self::REQUIRED_COLUMNS as $late_column ) {
			if ( ! self::has_column( $late_column ) ) {
				unset( $allowed_orderby[ $late_column ] );
			}
		}

		$orderby = isset( $allowed_orderby[ $args['orderby'] ] ) ? $allowed_orderby[ $args['orderby'] ] : 'l.updated_at';
		$order = strtoupper( $args['order'] ) === 'ASC' ? 'ASC' : 'DESC';

		$offset = ( max( 1, (int) $args['page'] ) - 1 ) * (int) $args['per_page'];
		$limit = (int) $args['per_page'];

		// Count total, from the same rows as the page: the views go by
		// WooCommerce's stock, and a trashed product is in none of them.
		$count_sql = "SELECT COUNT(*) FROM {$from} WHERE {$where_clause}";
		if ( ! empty( $params ) ) {
			$total = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) );
		} else {
			$total = (int) $wpdb->get_var( $count_sql );
		}

		// Fetch rows.
		$query_sql = "SELECT l.*, {$live_qty} AS live_quantity, {$live_price} AS live_price, {$in_view} AS listing_view
			FROM {$from}
			WHERE {$where_clause}
			ORDER BY {$orderby} {$order}
			LIMIT {$limit} OFFSET {$offset}";
		if ( ! empty( $params ) ) {
			$items = $wpdb->get_results( $wpdb->prepare( $query_sql, $params ), ARRAY_A );
		} else {
			$items = $wpdb->get_results( $query_sql, ARRAY_A );
		}

		return array(
			'items' => $items ?: array(),
			'total' => $total,
		);
	}

	/**
	 * Delete a listing record.
	 *
	 * @param int $product_id WooCommerce product ID.
	 */
	public static function delete( $product_id ) {
		global $wpdb;
		$table = self::table_name();

		if ( ! TCGiant_Sync_DB::table_exists() ) {
			return;
		}

		$wpdb->delete( $table, array( 'product_id' => (int) $product_id ) );
	}

	/**
	 * The Listings screen's counts: every view's, and all of them together,
	 * in one query over the rows the views show.
	 *
	 * Trashed and auto-draft products are in none of them, so "All" no
	 * longer counts them.
	 *
	 * @return array active, ended, sold and total.
	 */
	public static function get_stats() {
		global $wpdb;

		$stats = array( 'active' => 0, 'ended' => 0, 'sold' => 0, 'total' => 0 );

		if ( ! TCGiant_Sync_DB::table_exists() ) {
			return $stats;
		}

		list( , $out_of_stock ) = self::out_of_stock_sql( 'l.product_id' );
		$views           = self::view_conditions( $out_of_stock );
		$from            = self::from_sql();

		$row = $wpdb->get_row(
			"SELECT COUNT(*) AS total,
				SUM(CASE WHEN {$views['Active']} THEN 1 ELSE 0 END) AS active,
				SUM(CASE WHEN {$views['Ended']} THEN 1 ELSE 0 END) AS ended,
				SUM(CASE WHEN {$views['Sold']} THEN 1 ELSE 0 END) AS sold
			FROM {$from}",
			ARRAY_A
		);

		foreach ( array_keys( $stats ) as $key ) {
			$stats[ $key ] = is_array( $row ) ? (int) ( $row[ $key ] ?? 0 ) : 0;
		}

		return $stats;
	}

	/**
	 * Drop the table on plugin uninstall.
	 */
	public static function uninstall() {
		global $wpdb;
		$table = self::table_name();
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		delete_option( 'tcgiant_listings_table_version' );
	}
}
