<?php
/**
 * Core Plugin Class
 *
 * @package TCGiant_Sync
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * TCGiant_Sync class
 */
final class TCGiant_Sync {

	/**
	 * Instance of this class.
	 *
	 * @var TCGiant_Sync
	 */
	private static $_instance = null;

	/**
	 * Main TCGiant_Sync Instance.
	 *
	 * Insures that only one instance of TCGiant_Sync exists in memory at any one
	 * time. Also prevents needing to define globals all over the place.
	 *
	 * @static
	 * @return TCGiant_Sync - Main instance.
	 */
	public static function instance() {
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}
		return self::$_instance;
	}

	/**
	 * TCGiant_Sync Constructor.
	 */
	public function __construct() {
		$this->autoloader_init();
		$this->init_hooks();
	}

	/**
	 * Initialize autoloader.
	 */
	private function autoloader_init() {
		spl_autoload_register( array( $this, 'autoload' ) );
	}

	/**
	 * Autoloader.
	 *
	 * @param string $class Class name.
	 */
	public function autoload( $class ) {
		$prefix = 'TCGiant_Sync_';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}

		$class_name = str_replace( $prefix, '', $class );
		$file = strtolower( str_replace( '_', '-', $class_name ) );
		
		// Sanitize file name to prevent path traversal
		$file = preg_replace( '/[^a-z0-9\-]/', '', $file );

		$path = TCGIANT_SYNC_PATH . 'includes/class-tcgiant-sync-' . $file . '.php';
		if ( 'admin' === $file ) {
			$path = TCGIANT_SYNC_PATH . 'admin/class-tcgiant-sync-' . $file . '.php';
		}

		if ( file_exists( $path ) ) {
			// nosemgrep: audit.php.lang.security.file.inclusion-arg
			include_once $path;
		}
	}

	/**
	 * Initialize hooks.
	 */
	private function init_hooks() {
		add_action( 'plugins_loaded', array( $this, 'init_subsystems' ), 20 );
	}

	/**
	 * Initialize subsystems.
	 */
	public function init_subsystems() {
		// Initialize Logger.
		TCGiant_Sync_Logger::instance();

		// Initialize Database Manager (custom tables).
		TCGiant_Sync_DB::instance();

		// Initialize OAuth.
		TCGiant_Sync_OAuth::instance();

		// Initialize API.
		TCGiant_Sync_API::instance();

		// "eBay Prices Include Tax" for a shop that has never saved it: Auto on
		// a new install, No on a shop updated from an earlier version -
		// decided once, at the first request of 3.31.1, on any request.
		add_action( 'init', array( 'TCGiant_Sync_Ebay_Price', 'decide_tax_default' ), 1 );
		// What 3.30.3 kept of GetCategoryFeatures' answers, which nothing
		// reads since 3.31.1: deleted once.
		add_action( 'init', array( 'TCGiant_Sync_Identifiers', 'forget_category_features' ) );
		// And of GeteBayDetails' "no identifier" text, which nothing reads
		// since 3.51.0: deleted once.
		add_action( 'init', array( 'TCGiant_Sync_Identifiers', 'forget_unavailable_texts' ) );

		// Initialize Admin.
		if ( is_admin() ) {
			TCGiant_Sync_Admin::instance();
			// A newer TCGiant Sync on its own pages, and one-click automatic
			// updates (3.47.0): read from what WordPress already knows.
			TCGiant_Sync_Updates::register_admin();
			// The eBay price fields on products and variations (3.29.0).
			TCGiant_Sync_Ebay_Price::register_admin();
			// And their product identifiers (3.30.3).
			TCGiant_Sync_Identifiers::register_admin();
			// And their listing options (3.38.0).
			TCGiant_Sync_Listing_Options::register_admin();
			// And their "Keep back from eBay" and "Show at most on eBay"
			// (3.45.0): a change saved is a stock change of the product.
			TCGiant_Sync_Stock_Buffer::register_admin();
			// And the eBay fields of many products at once, in WooCommerce's
			// own Bulk Edit (3.39.0).
			TCGiant_Sync_Bulk_Edit::register_admin();
		}

		// Initialize entitlements - the licence where this build has one (must be before Importer).
		TCGiant_Sync_Entitlements::instance();

		// Initialize Inventory Sync.
		TCGiant_Sync_Inventory::instance();
		
		// Initialize Importer.
		TCGiant_Sync_Importer::instance();

		// Initialize Image Localizer (background image download).
		TCGiant_Sync_Image_Localizer::instance();

		// Removes the downloaded photos of products deleted for good. On every
		// request: products are deleted by WP-Cron emptying the Trash, by the
		// REST API and by WP-CLI, not only from the admin.
		TCGiant_Sync_Photo_Cleanup::instance();

		// Takes the 1,536 px copies WordPress made of downloaded photos before
		// 3.27.4 off them, when the shop asks on Image Cleanup. On every
		// request too: it runs from WP-Cron, and a photo whose copy waits for
		// its day can be deleted by any request.
		TCGiant_Sync_Size_Trim::instance();

		// Initialize Exporter.
		TCGiant_Sync_Exporter::instance();

		// eBay listing templates: their private post types, on every request,
		// since pushes run from WP-Cron and Action Scheduler as well as the admin.
		if ( class_exists( 'TCGiant_Sync_Templates' ) ) {
			TCGiant_Sync_Templates::instance();
		}
		// Initialize listing-identity protection (every edition; the importer relies on it).
		TCGiant_Sync_Listing_Link::instance();

		// Filterable item specifics (3.35.0): its batches, on every request,
		// since Action Scheduler runs them outside the admin; and its form.
		TCGiant_Sync_Filterable::register();

		// Initialize Cron.
		TCGiant_Sync_Cron::instance();
		// Initialize telemetry (Pro only; the file is absent from other editions).
		if ( class_exists( 'TCGiant_Sync_Telemetry' ) ) {
			TCGiant_Sync_Telemetry::instance();
		}

		// Initialize Webhooks.
		TCGiant_Sync_Webhooks::instance();

		// Initialize Order Import.
		TCGiant_Sync_Orders::instance();

		// Feedback for eBay buyers, and eBay's refunds recorded on the orders
		// imported from it (3.37.0). On every request: Action Scheduler runs
		// them, and an order is completed from the admin, the REST API and
		// other plugins.
		TCGiant_Sync_Order_Followthrough::register();

		// The bin a sold product is picked from, stored on each new order
		// line and shown on the order screen (3.53.0). On every request: an
		// order is made at checkout, by the REST API, by the eBay import from
		// WP-Cron and in the admin.
		TCGiant_Sync_Bin_Location::register();

		// Initialize Job Queue.
		TCGiant_Sync_Jobs::instance();

		// Initialize REST API.
		TCGiant_Sync_REST::instance();
	}

	/**
	 * Cloning is forbidden.
	 */
	public function __clone() {
		wc_doing_it_wrong( __FUNCTION__, __( 'Cloning is forbidden.', 'tcgiant-sync' ), '1.0.0' );
	}

	/**
	 * Unserializing instances of this class is forbidden.
	 */
	public function __wakeup() {
		wc_doing_it_wrong( __FUNCTION__, __( 'Unserializing instances of this class is forbidden.', 'tcgiant-sync' ), '1.0.0' );
	}
}
