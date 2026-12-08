<?php
/**
 * Admin Logic
 *
 * @package TCGiant_Sync
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The eBay price fields on the Settings screen, a product's eBay tab and the
// Listings screen (3.29.0).
if ( ! class_exists( 'TCGiant_Sync_Ebay_Price', false ) ) {
	require_once dirname( __DIR__ ) . '/includes/class-tcgiant-sync-ebay-price.php';
}

// The product identifier fields on a product's eBay tab and its variations
// (3.30.3).
if ( ! class_exists( 'TCGiant_Sync_Identifiers', false ) ) {
	require_once dirname( __DIR__ ) . '/includes/class-tcgiant-sync-identifiers.php';
}

// The listing options on a product's eBay tab: subtitle, condition note,
// second category, Buy It Now and reserve, Brand and MPN (3.38.0).
if ( ! class_exists( 'TCGiant_Sync_Listing_Options', false ) ) {
	require_once dirname( __DIR__ ) . '/includes/class-tcgiant-sync-listing-options.php';
}

// "Keep back from eBay" and "Show at most on eBay", on the Settings screen
// and a product's eBay tab (3.45.0).
if ( ! class_exists( 'TCGiant_Sync_Stock_Buffer', false ) ) {
	require_once dirname( __DIR__ ) . '/includes/class-tcgiant-sync-stock-buffer.php';
}

// "Bin Location Field" on the Settings screen, and the bin on the Listings
// screen's Sold view (3.53.0).
if ( ! class_exists( 'TCGiant_Sync_Bin_Location', false ) ) {
	require_once dirname( __DIR__ ) . '/includes/class-tcgiant-sync-bin-location.php';
}

/**
 * TCGiant_Sync_Admin class
 */
class TCGiant_Sync_Admin {

	/**
	 * Settings never sent to the browser: the eBay tokens, the relay's key
	 * for this site, and an eBay Cert ID (a developer key's secret half),
	 * kept from an older version that let a shop use its own keys. The
	 * Settings screen's forms do not carry them, and a save from one keeps
	 * them as stored (sanitize_settings()). Since 3.28.0 a form carries only
	 * its own settings (SETTINGS_FORMS), so the App ID, the redirect address
	 * and the token's expiry stay out of the page too.
	 */
	const SECRET_SETTINGS = array( 'access_token', 'refresh_token', 'relay_secret', 'cert_id' );

	/** The field each Settings form posts, so that a save from one is known. */
	const SETTINGS_FORM_MARKER = '_tcg_form';

	/**
	 * The field naming each checkbox list a form drew. A list with every box
	 * unticked sends nothing at all, so this is how a save tells "all
	 * unticked" from "not on this form" (SETTINGS_LISTS).
	 */
	const SETTINGS_LISTS_MARKER = '_tcg_lists';

	/**
	 * The settings each form on the Settings screen holds, by the name its
	 * marker posts (3.28.0). A save from one changes these and nothing else:
	 * every other stored setting is kept as it is - the other form's, the
	 * connection, and the plugin's own records (last_order_import,
	 * last_reconciliation). Until 3.28.0 each form replaced the whole option,
	 * and the other form's settings went with it unless the page carried
	 * them back in hidden fields; one that was missed was reset. A field
	 * added to a form must be added here, or its save is ignored
	 * (tests/test-push-switch.php compares the two).
	 */
	const SETTINGS_FORMS = array(
		'import' => array(
			'marketplace', 'custom_saved_categories', 'import_sites', 'category_ids', 'import_standard_category_ids',
			'woo_category_ids', 'import_specs_as_tags', 'bake_shipping_into_price', 'import_auctions', 'sku_maps_to',
			'sku_prefix', 'preserve_woo_category_ids', 'sync_interval', 'host_images_on_ebay', 'import_image_width',
			'log_level', 'push_stock_to_ebay', 'push_stock_to_ebay_drawn', 'enable_order_sync', 'enable_reconciliation', 'enable_order_import',
			'auto_end_zero_stock', 'disable_image_localization', 'remove_sold_products', 'auto_relist_enabled',
			'overwrite_title', 'overwrite_desc', 'overwrite_price', 'overwrite_images', 'overwrite_taxonomy',
			'overwrite_attributes', 'overwrite_weight_dims', 'delete_data_on_uninstall',
			// A variation's new value added to a global attribute (3.32.0).
			'add_variation_terms',
			// Feedback for eBay buyers, and eBay's refunds recorded on their
			// orders (3.37.0, TCGiant_Sync_Order_Followthrough).
			'feedback_buyers', 'feedback_comment', 'record_ebay_refunds',
			// WooCommerce's emails to eBay buyers (3.43.0,
			// TCGiant_Sync_Order_Followthrough::EMAILS_SETTING).
			'ebay_buyer_emails',
			// "Keep back from eBay" and "Show at most on eBay" (3.45.0,
			// TCGiant_Sync_Stock_Buffer::KEEP_SETTING and CAP_SETTING).
			'stock_keep_back', 'stock_show_at_most',
			// "When you end a listing on eBay, set its website stock to 0?"
			// (3.46.0, TCGiant_Sync_Inventory::END_ZERO_SETTING).
			'end_zeroes_stock',
			// "Show eBay's condition on products" (3.50.0,
			// TCGiant_Sync_Mapper::CONDITION_ATTRS_SETTING).
			'import_condition_attrs',
			// "Bin Location Field", and the key typed for its "Another
			// field", which is read with it and never stored (3.53.0,
			// TCGiant_Sync_Bin_Location::SETTING and TYPED_SETTING).
			'bin_location_field', 'bin_location_field_typed',
		),
		'export' => array(
			'export_category_id', 'export_category_name', 'export_category_typed', 'export_condition_type', 'export_grader_id', 'export_grade_value',
			'export_cert_number', 'export_ungraded_condition', 'export_condition_id', 'export_location', 'export_postal_code',
			'export_fulfillment_policy', 'export_return_policy', 'export_payment_policy', 'export_listing_type',
			'export_listing_duration', 'export_default_quantity', 'export_send_package_details', 'best_offer_enabled',
			'best_offer_auto_accept', 'best_offer_auto_decline', 'gpsr_enabled', 'gpsr_manufacturer_name',
			'gpsr_manufacturer_address', 'gpsr_eu_responsible',
			// The eBay price rule and tax (3.29.0, TCGiant_Sync_Ebay_Price).
			'ebay_price_rule', 'ebay_price_percent', 'ebay_price_fixed', 'ebay_price_rounding', 'ebay_price_tax',
			// eBay's "Does not apply" for a product with no identifier (3.30.3,
			// TCGiant_Sync_Identifiers::SETTING).
			'export_identifier_unavailable',
			// A product's WooCommerce brand as eBay's Brand (3.38.0,
			// TCGiant_Sync_Listing_Options::WOO_BRAND_SETTING).
			'export_woo_brand',
		),
	);

	/**
	 * A setting a form draws from a default when it was never chosen, and
	 * the hidden field that posts the value it was drawn with (never stored).
	 * Left as drawn, it is not stored, so the shop stays decided by the
	 * release: "Send website stock changes to eBay?" follows FLIP_LEGACY_ZERO
	 * until the shop changes it once.
	 */
	const DRAWN_SETTINGS = array( 'push_stock_to_ebay' => 'push_stock_to_ebay_drawn' );

	/** The settings a form draws as a list of checkboxes. */
	const SETTINGS_LISTS = array( 'import_standard_category_ids', 'woo_category_ids', 'preserve_woo_category_ids' );

	/**
	 * Settings a form never sets, whatever it posts: the connection and the
	 * plugin's own records. A page drawn by 3.27 or earlier, saved after the
	 * update, still carries some of them in hidden fields - old tokens among
	 * them, from before a reconnect - and the rest of its fields are taken
	 * without these.
	 */
	const NEVER_FROM_POST = array(
		'access_token', 'refresh_token', 'token_expiry', 'relay_secret', 'cert_id', 'app_id', 'redirect_uri',
		'store_name', 'store_username', 'store_id', 'import_status', 'last_order_import', 'last_reconciliation',
		'last_reconciliation_mismatches',
	);

	/**
	 * Instance of this class.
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
	 * TCGiant_Sync_Admin Constructor.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu_pages' ) );
		add_action( 'admin_init', array( $this, 'handle_oauth_callback' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_tcgiant_oauth_start', array( $this, 'handle_oauth_start' ) );
		add_action( 'wp_ajax_tcgiant_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'admin_post_tcgiant_sync_now', array( $this, 'handle_manual_sync' ) );
		add_action( 'admin_post_tcgiant_sync_specific', array( $this, 'handle_sync_specific' ) );
		add_action( 'admin_post_tcgiant_force_queue', array( $this, 'handle_force_queue' ) );
		add_action( 'admin_post_tcgiant_prune_now', array( $this, 'handle_prune_now' ) );
		add_action( 'admin_post_tcgiant_resume_sync', array( $this, 'handle_resume_sync' ) );
		add_action( 'wp_ajax_tcgiant_sync_order_to_ebay', array( $this, 'ajax_sync_order_to_ebay' ) );
		add_action( 'admin_post_tcgiant_stop_sync', array( $this, 'handle_stop_sync' ) );
		add_action( 'admin_post_tcgiant_forget_held', array( $this, 'handle_forget_held' ) );
		add_action( 'admin_post_tcgiant_forget_push_failures', array( $this, 'handle_forget_push_failures' ) );
		add_action( 'admin_post_tcgiant_clear_log', array( $this, 'handle_clear_log' ) );
		add_action( 'admin_post_tcgiant_clear_recent_sales', array( $this, 'handle_clear_recent_sales' ) );
		add_action( 'admin_post_tcgiant_sync_disconnect', array( $this, 'handle_disconnect' ) );
		add_action( 'admin_post_tcgiant_wizard_save_import', array( $this, 'handle_wizard_save_import' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		
		// AJAX endpoints — Import.
		add_action( 'wp_ajax_tcgiant_sync_status', array( $this, 'ajax_sync_status' ) );
		add_action( 'wp_ajax_tcgiant_get_logs', array( $this, 'ajax_get_logs' ) );
		add_action( 'wp_ajax_tcgiant_get_store_categories', array( $this, 'ajax_get_store_categories' ) );
		add_action( 'wp_ajax_tcgiant_activate_license', array( $this, 'ajax_activate_license' ) );
		add_action( 'wp_ajax_tcgiant_deactivate_license', array( $this, 'ajax_deactivate_license' ) );

		// AJAX endpoints — Export.
		add_action( 'wp_ajax_tcgiant_push_product', array( $this, 'ajax_push_product' ) );
		add_action( 'wp_ajax_tcgiant_verify_product', array( $this, 'ajax_verify_product' ) );
		add_action( 'wp_ajax_tcgiant_end_listing', array( $this, 'ajax_end_listing' ) );
		add_action( 'wp_ajax_tcgiant_fetch_policies', array( $this, 'ajax_fetch_policies' ) );
		add_action( 'wp_ajax_tcgiant_export_status', array( $this, 'ajax_export_status' ) );
		add_action( 'wp_ajax_tcgiant_browse_categories', array( $this, 'ajax_browse_categories' ) );
		add_action( 'wp_ajax_tcgiant_clear_export_error', array( $this, 'ajax_clear_export_error' ) );
		add_action( 'wp_ajax_tcgiant_suggest_category', array( $this, 'ajax_suggest_category' ) );
		add_action( 'wp_ajax_tcgiant_unlink_ebay', array( $this, 'ajax_unlink_ebay' ) );
		add_action( 'wp_ajax_tcgiant_category_aspects', array( $this, 'ajax_category_aspects' ) );
		add_action( 'wp_ajax_tcgiant_link_ebay', array( $this, 'ajax_link_ebay' ) );

		// Warn when several products claim one eBay listing (duplicated products).
		add_action( 'admin_notices', array( $this, 'shared_listing_admin_notice' ) );

		// A variation enabled again that eBay no longer lists (3.44.0).
		add_action( 'admin_notices', array( $this, 'zeroed_variation_notice' ) );

		// eBay column on WooCommerce Orders list (HPOS-compatible).
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_order_ebay_column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_order_ebay_column' ), 10, 2 );
		// Legacy order table support.
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_order_ebay_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_order_ebay_column_legacy' ), 10, 2 );

		// Bulk action on WooCommerce Products list.
		add_filter( 'bulk_actions-edit-product', array( $this, 'register_bulk_push_action' ) );
		add_filter( 'handle_bulk_actions-edit-product', array( $this, 'handle_bulk_push_action' ), 10, 3 );
		add_action( 'admin_notices', array( $this, 'bulk_push_admin_notice' ) );
		// Whose values each listing's Updates send, in bulk (3.29.1).
		add_filter( 'bulk_actions-edit-product', array( $this, 'register_follow_bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-product', array( $this, 'handle_follow_bulk_action' ), 10, 3 );
		add_action( 'admin_notices', array( $this, 'follow_bulk_notice' ) );
		// Send each chosen product's stock to eBay, as a stock change would (3.40.0).
		add_filter( 'bulk_actions-edit-product', array( $this, 'register_send_stock_bulk_action' ) );
		add_filter( 'handle_bulk_actions-edit-product', array( $this, 'handle_send_stock_bulk_action' ), 10, 3 );
		add_action( 'admin_notices', array( $this, 'send_stock_notice' ) );
		// And one product's, from its row on Stock Review's list of pushes eBay refused (3.42.0).
		add_action( 'admin_post_tcgiant_send_stock_one', array( $this, 'handle_send_stock_one' ) );
		// Products judged imported at 3.28.8's upgrade with a push on record (3.29.1).
		add_action( 'admin_notices', array( $this, 'origin_upgrade_notice' ) );
		add_action( 'admin_post_tcgiant_dismiss_origin_notice', array( $this, 'handle_dismiss_origin_notice' ) );
		add_action( 'admin_notices', array( $this, 'staging_admin_notice' ) );
		add_action( 'admin_notices', array( $this, 'environment_change_notice' ) );
		add_action( 'admin_post_tcgiant_confirm_live', array( $this, 'handle_confirm_live' ) );
		add_action( 'admin_post_tcgiant_dismiss_env_notice', array( $this, 'handle_dismiss_env_notice' ) );
		add_action( 'admin_init', array( 'TCGiant_Sync_Environment', 'record_verdict' ) );
		add_action( 'admin_notices', array( $this, 'stale_coin_listings_notice' ) );
		add_action( 'admin_notices', array( $this, 'unsettled_stock_notice' ) );
		add_action( 'admin_notices', array( $this, 'sync_health_notice' ) );
		add_action( 'admin_notices', array( $this, 'connect_failed_notice' ) );
		add_action( 'admin_notices', array( $this, 'push_switch_notice' ) );
		add_action( 'admin_post_tcgiant_dismiss_push_notice', array( $this, 'handle_dismiss_push_notice' ) );
		add_action( 'admin_notices', array( $this, 'auction_import_notice' ) );
		add_action( 'admin_post_tcgiant_dismiss_auction_notice', array( $this, 'handle_dismiss_auction_notice' ) );
		add_action( 'admin_notices', array( $this, 'other_sites_notice' ) );
		add_action( 'admin_post_tcgiant_dismiss_sites_notice', array( $this, 'handle_dismiss_sites_notice' ) );
		add_action( 'admin_post_tcgiant_refresh_coin_listings', array( $this, 'handle_refresh_coin_listings' ) );

		// Save per-product export overrides.
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_export_meta' ) );

		// WooCommerce Product Metabox Hooks - unified eBay Listing tab.
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_sync_log_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render_ebay_listing_panel' ) );

		// Custom Bin Location Field.
		add_action( 'woocommerce_product_options_sku', array( $this, 'add_bin_location_field' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_bin_location_field' ) );
		add_action( 'woocommerce_variation_options_pricing', array( $this, 'add_variation_bin_location_field' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation_bin_location_field' ), 10, 2 );



		// eBay column on WooCommerce Products list.
		add_filter( 'manage_edit-product_columns', array( $this, 'add_ebay_column' ) );
		add_action( 'manage_product_posts_custom_column', array( $this, 'render_ebay_column' ), 10, 2 );
		add_action( 'admin_footer-edit.php', array( $this, 'render_product_list_inline_assets' ) );

		// Sortable eBay column + filter dropdown.
		add_filter( 'manage_edit-product_sortable_columns', array( $this, 'make_ebay_column_sortable' ) );
		add_action( 'restrict_manage_posts', array( $this, 'render_ebay_status_filter' ) );
		add_action( 'pre_get_posts', array( $this, 'handle_ebay_status_filter' ) );

		// Listing templates: their screen's saves, AJAX and bulk actions.
		if ( class_exists( 'TCGiant_Sync_Template_Admin' ) ) {
			TCGiant_Sync_Template_Admin::instance();
		}

		// The Shop Categories screen's Save and Refresh from eBay (3.33.0).
		TCGiant_Sync_Shop_Categories::register_admin();

		// Ended-listing detection lives in TCGiant_Sync_Cron. Registering it
		// here meant the callback only existed on admin requests, while the
		// event fires from wp-cron.php — which is not is_admin() — so it never
		// actually ran.
	}

	/**
	 * Enqueue admin assets.
	 */
	public function enqueue_admin_assets( $hook ) {
		$tc_pages = array(
			'toplevel_page_tcgiant-sync',
			'tcgiant-sync_page_tcgiant-import',
			'tcgiant-sync_page_tcgiant-export',
			'tcgiant-sync_page_tcgiant-settings',
			'tcgiant-sync_page_tcgiant-logs',

			// These three draw the same dashboard chrome - the tab bar, the cards,
			// the buttons - out of admin.css, and were never on this list, so they
			// rendered unstyled while claiming the classes that style them.
			'tcgiant-sync_page_tcgiant-listings',
			'tcgiant-sync_page_tcgiant-stock-review',
			'tcgiant-sync_page_tcgiant-image-cleanup',
			'tcgiant-sync_page_tcgiant-shop-categories',
			'tcgiant-sync_page_tcgiant-templates',
		);
		if ( ! in_array( $hook, $tc_pages, true ) ) {
			return;
		}

		$css_ver = filemtime( TCGIANT_SYNC_PATH . 'admin/assets/css/admin.css' );
		$js_ver  = filemtime( TCGIANT_SYNC_PATH . 'admin/assets/js/admin.js' );
		wp_enqueue_style( 'tcgiant-sync-admin', TCGIANT_SYNC_URL . 'admin/assets/css/admin.css', array(), $css_ver );
		wp_enqueue_script( 'tcgiant-sync-admin', TCGIANT_SYNC_URL . 'admin/assets/js/admin.js', array( 'jquery' ), $js_ver, true );

		$license = TCGiant_Sync_Entitlements::instance();

		// Only enable AJAX polling on pages that display live status/logs.
		$polling_pages = array(
			'toplevel_page_tcgiant-sync',
			'tcgiant-sync_page_tcgiant-import',
		);
		$enable_polling = in_array( $hook, $polling_pages, true );

		wp_localize_script( 'tcgiant-sync-admin', 'tcgiantSync', array(
			'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
			'nonce'         => wp_create_nonce( 'tcgiant_sync_ajax' ),
			'license'       => $license->get_status_for_ui(),
			'enablePolling' => $enable_polling,
		) );
	}

	/**
	 * Handle manual sync request.
	 */
	public function handle_manual_sync() {
		check_admin_referer( 'tcgiant_sync_now' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		// The shop starting the sync again lets feedback for eBay buyers go
		// after an Emergency Stop (3.37.0).
		if ( class_exists( 'TCGiant_Sync_Order_Followthrough' ) ) {
			TCGiant_Sync_Order_Followthrough::resume( 'Fetch Inventory was pressed' );
		}

		// Report what actually happened. A sync already holding the lock makes
		// this a no-op, and the old unconditional "sync queued" message meant
		// the button looked like it worked while doing nothing.
		$result = TCGiant_Sync_Importer::instance()->start_full_sync( true );

		$args = is_wp_error( $result )
			? array( 'sync_failed' => rawurlencode( $result->get_error_message() ) )
			: array( 'sync_started' => 1 );

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=tcgiant-import' ) ) );
		exit;
	}

	/**
	 * Handle the "Prune Inventory" request.
	 *
	 * Removing products that are no longer on eBay requires knowing what IS on
	 * eBay, so this necessarily runs a fresh scan first and prunes at the end.
	 *
	 * It previously posted the same action as "Fetch Inventory", so the button
	 * silently started a full import instead of a prune — same outcome
	 * eventually, but nothing said so, and the two buttons were
	 * indistinguishable in the logs.
	 */
	public function handle_prune_now() {
		check_admin_referer( 'tcgiant_prune_now' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		TCGiant_Sync_Logger::log( 'Prune Inventory requested — running a full scan first so retired listings can be identified.' );

		$result = TCGiant_Sync_Importer::instance()->start_full_sync( true );

		$args = is_wp_error( $result )
			? array( 'sync_failed' => rawurlencode( $result->get_error_message() ) )
			: array( 'prune_started' => 1 );

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=tcgiant-import' ) ) );
		exit;
	}

	/**
	 * Handle specific items sync request.
	 */
	public function handle_sync_specific() {
		check_admin_referer( 'tcgiant_sync_specific' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		$item_ids_str  = isset( $_POST['tcgiant_item_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['tcgiant_item_ids'] ) ) : '';
		$images_only   = ! empty( $_POST['tcgiant_images_only'] );

		if ( ! empty( $item_ids_str ) ) {
			$item_ids = array_map( 'trim', explode( ',', $item_ids_str ) );
			$item_ids = array_filter( $item_ids );

			if ( ! empty( $item_ids ) ) {
				$importer = TCGiant_Sync_Importer::instance();
				if ( $images_only ) {
					$importer->start_images_only_sync( $item_ids );
				} else {
					$importer->start_specific_sync( $item_ids );
				}
			}
		}

		wp_safe_redirect( admin_url( 'admin.php?page=tcgiant-import&sync_started=1' ) );
		exit;
	}

	/**
	 * Handle manual processing of the Action Scheduler queue.
	 */
	public function handle_force_queue() {
		check_admin_referer( 'tcgiant_force_queue' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		// Action Scheduler side: item imports, pruning, stock pushes.
		$as_processed = 0;
		if ( class_exists( 'ActionScheduler_QueueRunner' ) ) {
			$result = ActionScheduler_QueueRunner::instance()->run();
			// Older Action Scheduler releases return null rather than a count.
			$as_processed = is_numeric( $result ) ? (int) $result : 0;
		}

		// WP-Cron side: continuing the page scan and downloading images.
		//
		// This is the half that was missing. Those are WP-Cron events, not
		// Action Scheduler actions, so draining Action Scheduler alone left
		// them untouched — on a host with broken cron, which is exactly when
		// someone presses this button, it achieved nothing at all.
		$cron = TCGiant_Sync_Cron::run_due_events_now();

		TCGiant_Sync_Logger::log( sprintf(
			'Manual queue run: %d Action Scheduler job(s), %d scheduled task(s).',
			$as_processed,
			$cron['due']
		) );

		// Return to whichever screen the button was pressed on, rather than
		// always bouncing to the Dashboard.
		$referer = wp_get_referer();
		$target  = $referer ? $referer : admin_url( 'admin.php?page=tcgiant-import' );

		wp_safe_redirect( add_query_arg(
			array(
				'queue_processed' => 1,
				'queue_as'        => $as_processed,
				'queue_cron'      => $cron['due'],
			),
			remove_query_arg( array( 'queue_processed', 'queue_as', 'queue_cron' ), $target )
		) );
		exit;
	}

	/**
	 * Handle resuming a paused/rate-limited sync.
	 */
	public function handle_resume_sync() {
		check_admin_referer( 'tcgiant_resume_sync' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		TCGiant_Sync_Importer::instance()->resume_sync();
		// And feedback for eBay buyers, held since an Emergency Stop (3.37.0).
		if ( class_exists( 'TCGiant_Sync_Order_Followthrough' ) ) {
			TCGiant_Sync_Order_Followthrough::resume( 'Resume Import was pressed' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=tcgiant-import&sync_resumed=1' ) );
		exit;
	}

	/**
	 * AJAX: Sync a specific WooCommerce order's stock directly to eBay.
	 *
	 * This bypasses Action Scheduler and WP-Cron entirely — each line of the
	 * order is pushed in this request, the same way a queued push is
	 * (TCGiant_Sync_Inventory::push_now()): by the listing the product itself
	 * follows, never more than eBay already has, and nothing for a product
	 * whose stock WooCommerce does not track - which used to read as 0 and
	 * end its listing.
	 */
	public function ajax_sync_order_to_ebay() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		if ( ! $order_id ) {
			wp_send_json_error( array( 'message' => 'Invalid order ID.' ) );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => 'Order not found.' ) );
		}

		$results = array();

		foreach ( $order->get_items() as $item ) {
			// get_items() defaults to line items, but shipping/fee/tax rows are
			// plain WC_Order_Item objects with no get_product().
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! $product ) {
				continue;
			}

			TCGiant_Sync_Logger::log( sprintf(
				'Manual order sync: pushing the stock of WC #%d (Order #%d) to eBay.',
				$product->get_id(),
				$order_id
			) );

			// The push's own rules decide - an auction among them: no quantity
			// sent, and ended at 0 only when nobody has bid.
			$pushed = TCGiant_Sync_Inventory::instance()->push_now( $product, 'manual' );

			$results[] = array(
				'product' => $product->get_name(),
				'sku'     => (string) $product->get_sku(),
				'status'  => (string) $pushed['status'],
				'message' => (string) $pushed['message'],
			);
		}

		$has_errors = false;
		$has_success_or_skip = false;
		foreach ( $results as $res ) {
			if ( 'error' === $res['status'] ) {
				$has_errors = true;
			}
			if ( in_array( $res['status'], array( 'success', 'skipped' ), true ) ) {
				$has_success_or_skip = true;
			}
		}

		if ( ! $has_errors && $has_success_or_skip ) {
			$order->update_meta_data( '_tcgiant_sync_pushed', '1' );
			$order->save_meta_data();
		}

		wp_send_json_success( array( 'results' => $results ) );
	}

	/**
	 * Handle stopping the sync completely.
	 */
	/**
	 * Clear the list of listings the delta had to step over.
	 *
	 * Only the list: each was queued for its own stock check when it was
	 * stepped over, and that stands.
	 */
	public function handle_forget_held() {
		check_admin_referer( 'tcgiant_forget_held' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		TCGiant_Sync_Importer::forget_held_back();

		wp_safe_redirect( admin_url( 'admin.php?page=tcgiant-stock-review' ) );
		exit;
	}

	/**
	 * Clear Stock Review's list of stock pushes eBay never took. Only the
	 * list: nothing is sent to eBay, and no product changes.
	 */
	public function handle_forget_push_failures() {
		check_admin_referer( 'tcgiant_forget_push_failures' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		TCGiant_Sync_Inventory::forget_push_failures();

		wp_safe_redirect( admin_url( 'admin.php?page=tcgiant-stock-review' ) );
		exit;
	}

	public function handle_stop_sync() {
		check_admin_referer( 'tcgiant_stop_sync' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		// Cancels every queue with its correct group, clears the WP-Cron
		// scan-resume event and releases the concurrency lock. Doing this
		// inline with the wrong group names meant Stop reported success while
		// imports and image downloads carried on.
		TCGiant_Sync_Importer::stop_all();

		TCGiant_Sync_Importer::update_sync_state( array(
			'status'              => 'stopped',
			'scan_complete_clean' => false,
		) );

		// And Re-send to eBay's Re-send all (3.34.0): a batch part way
		// through reads this before each listing, and ends there.
		if ( class_exists( 'TCGiant_Sync_Template_Resend' ) ) {
			TCGiant_Sync_Template_Resend::stop( 'emergency' );
		}
		// And feedback for eBay buyers and the eBay refund sweep (3.37.0):
		// held for six hours, a run under way stopped before its next call.
		if ( class_exists( 'TCGiant_Sync_Order_Followthrough' ) ) {
			TCGiant_Sync_Order_Followthrough::stop();
		}
		TCGiant_Sync_Logger::log( 'Emergency Stop: All sync jobs cleared.', 'warning' );

		wp_safe_redirect( admin_url( 'admin.php?page=tcgiant-sync' ) );
		exit;
	}

	/**
	 * Handle clearing the log file.
	 */
	public function handle_clear_log() {
		check_admin_referer( 'tcgiant_clear_log' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		TCGiant_Sync_Logger::clear();
		wp_safe_redirect( admin_url( 'admin.php?page=tcgiant-sync&log_cleared=1' ) );
		exit;
	}

	/**
	 * Handle clearing recent sales from the dashboard.
	 */
	public function handle_clear_recent_sales() {
		check_admin_referer( 'tcgiant_clear_recent_sales' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		$recent_orders = wc_get_orders( array(
			'limit'      => 10,
			'orderby'    => 'date',
			'order'      => 'DESC',
			'status'     => array( 'wc-completed', 'wc-processing' ),
			'meta_query' => array(
				array(
					'key'     => '_tcgiant_sync_pushed',
					'compare' => 'NOT EXISTS',
				),
			),
		) );

		foreach ( $recent_orders as $order ) {
			$order->update_meta_data( '_tcgiant_sync_pushed', 'cleared' );
			$order->save_meta_data();
		}

		wp_safe_redirect( admin_url( 'admin.php?page=tcgiant-sync&sales_cleared=1' ) );
		exit;
	}

	/**
	 * Handle disconnecting eBay account (clearing stored OAuth tokens).
	 */
	public function handle_disconnect() {
		check_admin_referer( 'tcgiant_sync_disconnect' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		$settings = get_option( 'tcgiant_sync_ebay_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();
		// And an eBay Cert ID an older version kept, which nothing reads now.
		unset( $settings['access_token'], $settings['refresh_token'], $settings['token_expiry'], $settings['store_name'], $settings['store_username'], $settings['store_id'], $settings['cert_id'] );
		update_option( 'tcgiant_sync_ebay_settings', $settings );

		// The pending handshake has to go as well, or "disconnect and reconnect"
		// does not do what it says: a stale or half-spent state token is what
		// makes the next attempt come back refused, and clearing the tokens
		// alone left it sitting there to do it again.
		delete_transient( TCGiant_Sync_OAuth::STATE_TRANSIENT );
		delete_transient( 'tcgiant_connect_started_at' );
		delete_transient( 'tcgiant_connect_error' );

		// And the shop categories it read: the next account has another Store.
		TCGiant_Sync_Shop_Categories::forget_tree();

		TCGiant_Sync_Logger::log( 'eBay connection cleared by user, including any handshake still in progress.', 'warning' );

		wp_safe_redirect( admin_url( 'admin.php?page=tcgiant-settings&disconnected=1' ) );
		exit;
	}

	/**
	 * Register menu pages.
	 */
	public function add_menu_pages() {
		add_menu_page(
			__( 'TCGiant Sync', 'tcgiant-sync' ),
			__( 'TCGiant Sync', 'tcgiant-sync' ),
			'manage_options',
			'tcgiant-sync',
			array( $this, 'render_dashboard_page' ),
			'dashicons-update',
			56
		);

		add_submenu_page(
			'tcgiant-sync',
			__( 'Dashboard', 'tcgiant-sync' ),
			__( 'Dashboard', 'tcgiant-sync' ),
			'manage_options',
			'tcgiant-sync',
			array( $this, 'render_dashboard_page' )
		);

		add_submenu_page(
			'tcgiant-sync',
			__( 'Import from eBay', 'tcgiant-sync' ),
			__( 'Import from eBay', 'tcgiant-sync' ),
			'manage_options',
			'tcgiant-import',
			array( $this, 'render_import_page' )
		);

		add_submenu_page(
			'tcgiant-sync',
			__( 'Listings', 'tcgiant-sync' ),
			__( 'Listings', 'tcgiant-sync' ),
			'manage_options',
			'tcgiant-listings',
			array( $this, 'render_listings_page' )
		);

		add_submenu_page(
			'tcgiant-sync',
			__( 'Stock Review', 'tcgiant-sync' ),
			__( 'Stock Review', 'tcgiant-sync' ),
			'manage_options',
			'tcgiant-stock-review',
			array( $this, 'render_stock_review_page' )
		);

		add_submenu_page(
			'tcgiant-sync',
			__( 'Image Cleanup', 'tcgiant-sync' ),
			__( 'Image Cleanup', 'tcgiant-sync' ),
			'manage_options',
			'tcgiant-image-cleanup',
			array( $this, 'render_image_cleanup_page' )
		);

		add_submenu_page(
			'tcgiant-sync',
			__( 'Push to eBay', 'tcgiant-sync' ),
			__( 'Push to eBay', 'tcgiant-sync' ),
			'manage_options',
			'tcgiant-export',
			array( $this, 'render_export_page' )
		);

		add_submenu_page(
			'tcgiant-sync',
			__( 'Shop Categories', 'tcgiant-sync' ),
			__( 'Shop Categories', 'tcgiant-sync' ),
			'manage_options',
			'tcgiant-shop-categories',
			array( $this, 'render_shop_categories_page' )
		);

		add_submenu_page(
			'tcgiant-sync',
			__( 'Listing Templates', 'tcgiant-sync' ),
			__( 'Listing Templates', 'tcgiant-sync' ),
			'manage_options',
			'tcgiant-templates',
			array( $this, 'render_templates_page' )
		);

		add_submenu_page(
			'tcgiant-sync',
			__( 'Settings', 'tcgiant-sync' ),
			__( 'Settings', 'tcgiant-sync' ),
			'manage_options',
			'tcgiant-settings',
			array( $this, 'render_settings_page' )
		);

		add_submenu_page(
			'tcgiant-sync',
			__( 'Logs', 'tcgiant-sync' ),
			__( 'Logs', 'tcgiant-sync' ),
			'manage_options',
			'tcgiant-logs',
			array( $this, 'render_logs_page' )
		);

		// Setup Wizard (hidden from menu).
		add_submenu_page(
			'', // Hidden from the menu; still reachable by URL. Passing null
			    // here is deprecated and emits a notice on PHP 8.1+.
			__( 'Setup Wizard', 'tcgiant-sync' ),
			__( 'Setup Wizard', 'tcgiant-sync' ),
			'manage_options',
			'tcgiant-wizard',
			array( $this, 'render_wizard_page' )
		);
	}

	/**
	 * Render the horizontal tab navigation.
	 */
	public function render_tabs( $active_tab = 'dashboard' ) {
		// Same pages as the sidebar, in the same order. Two of them were
		// missing here, so the row of tabs and the menu beside it disagreed
		// about what the plugin contains, and the two pages left out had no
		// tabs of their own to get back from.
		$tabs = array(
			'dashboard'     => array( 'title' => __( 'Dashboard', 'tcgiant-sync' ), 'icon' => 'dashicons-dashboard', 'page' => 'tcgiant-sync' ),
			'import'        => array( 'title' => __( 'Import from eBay', 'tcgiant-sync' ), 'icon' => 'dashicons-download', 'page' => 'tcgiant-import' ),
			'listings'      => array( 'title' => __( 'Listings', 'tcgiant-sync' ), 'icon' => 'dashicons-products', 'page' => 'tcgiant-listings' ),
			'stock_review'  => array( 'title' => __( 'Stock Review', 'tcgiant-sync' ), 'icon' => 'dashicons-clipboard', 'page' => 'tcgiant-stock-review' ),
			'image_cleanup' => array( 'title' => __( 'Image Cleanup', 'tcgiant-sync' ), 'icon' => 'dashicons-images-alt2', 'page' => 'tcgiant-image-cleanup' ),
			'export'        => array( 'title' => __( 'Push to eBay', 'tcgiant-sync' ), 'icon' => 'dashicons-upload', 'page' => 'tcgiant-export' ),
			'shop_categories' => array( 'title' => __( 'Shop Categories', 'tcgiant-sync' ), 'icon' => 'dashicons-category', 'page' => 'tcgiant-shop-categories' ),
			'templates'     => array( 'title' => __( 'Listing Templates', 'tcgiant-sync' ), 'icon' => 'dashicons-layout', 'page' => 'tcgiant-templates' ),
			'settings'      => array( 'title' => __( 'Settings', 'tcgiant-sync' ), 'icon' => 'dashicons-admin-settings', 'page' => 'tcgiant-settings' ),
			'logs'          => array( 'title' => __( 'Logs', 'tcgiant-sync' ), 'icon' => 'dashicons-list-view', 'page' => 'tcgiant-logs' ),
		);

		echo '<div class="tc-nav-tabs">';
		foreach ( $tabs as $id => $tab ) {
			$active_class = ( $active_tab === $id ) ? ' tc-nav-tab-active' : '';
			$url = admin_url( 'admin.php?page=' . $tab['page'] );
			printf(
				'<a href="%s" class="tc-nav-tab%s"><span class="dashicons %s"></span> %s</a>',
				esc_url( $url ),
				esc_attr( $active_class ),
				esc_attr( $tab['icon'] ),
				esc_html( $tab['title'] )
			);
		}
		echo '</div>';
	}

	/**
	 * Render Dashboard.
	 */
	public function render_dashboard_page() {
		include_once TCGIANT_SYNC_PATH . 'admin/views/dashboard.php';
	}

	/**
	 * Render Import from eBay page.
	 */
	public function render_import_page() {
		include_once TCGIANT_SYNC_PATH . 'admin/views/import.php';
	}

	/**
	 * Render Listings management page.
	 */
	public function render_listings_page() {
		include_once TCGIANT_SYNC_PATH . 'admin/views/listings.php';
	}

	/**
	 * Render the Stock Review page.
	 */
	/**
	 * AJAX: report what answers our endpoints from this server.
	 */
	public function ajax_test_connection() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'tcgiant-sync' ) ) );
		}

		$results = TCGiant_Sync_OAuth::instance()->run_connection_test();

		$connect_ok = false;
		$report_ok  = false;
		$control_ok = false;
		$cert_ok    = false;

		foreach ( $results as $result ) {
			if ( 'ok' !== $result['state'] ) {
				continue;
			}
			// Match the role by name rather than falling through to "connect".
			// The name lookup is a reading, not a route, and letting it land in
			// the else branch would have reported a reachable connection
			// service on the strength of a successful DNS query.
			if ( 'report' === $result['role'] ) {
				$report_ok = true;
			} elseif ( 'control' === $result['role'] ) {
				$control_ok = true;
			} elseif ( 'connect' === $result['role'] ) {
				$connect_ok = true;
			} elseif ( 'tls' === $result['role'] ) {
				$cert_ok = true;
			}
		}

		$reachable = $connect_ok;

		// Three different answers, and the middle one is the one worth naming.
		// A server that can reach the reporting address but not the connection
		// address is not cut off from us at all: something is reading its
		// requests and stopping those particular ones. That is a far more
		// useful thing to hand a hosting provider than "it will not connect",
		// and it is the difference between a rule that can be lifted and a
		// network that cannot get out.
		if ( $connect_ok ) {
			$summary = __( 'This server can reach the connection service. If connecting still fails, the problem is later in the handshake — the activity log will say where.', 'tcgiant-sync' );
		} elseif ( $report_ok ) {
			$summary = __( 'This server can reach us, but not on the addresses used to connect your eBay account — those are being answered by something else before they arrive. So the network itself is fine and a rule is singling out these particular requests. Your host can lift that; the detail below names the server doing it.', 'tcgiant-sync' );
		} elseif ( $control_ok && $cert_ok ) {
			// The certificate settles what nothing else could.
			//
			// Every request the plugin makes checks the encryption. So a reply
			// arriving at all proves the thing that answered held a certificate
			// this server trusts for our name — and a certificate cannot be
			// held without the private key that goes with it, which exists only
			// on our own equipment. Whatever produced that page is therefore
			// inside our encryption rather than in front of it, which puts it
			// on our side of the wire.
			//
			// One thing would overturn this: a certificate whose fingerprint is
			// not the one we publish, which would mean an authority installed
			// on this machine is impersonating us. That is why the fingerprint
			// is quoted in full above rather than summarised.
			$summary = __( 'This is ours, not yours. Your requests are reaching our address over an encrypted connection that your server checked and accepted, presenting our own certificate — so whatever is answering with that security page is inside our hosting, not on your network. Please send us the result below and we will take it up with our provider. There is nothing for you or your host to change. The one thing that would change this conclusion is the certificate fingerprint above differing from the one we publish; if it matches, the fault is at our end.', 'tcgiant-sync' );
		} elseif ( $control_ok ) {
			// The one that says whose problem it is. This server is not cut off
			// from the internet, so nothing is wrong with its connection in
			// general: something objects to us in particular, by address rather
			// than by anything in the request.
			$summary = __( 'This server reaches unrelated sites perfectly well, but every one of our addresses is answered by the same security page. So nothing is wrong with this site or its connection generally: something is stopping traffic between this server and ours in particular, and it decides that before it has seen what is being asked. That can sit at either end — a rule here about where this server may connect, or one at our end about which visitors we accept — and this test cannot tell which. Send us the detail below before approaching your host: we can check our own end immediately, and it would be unfair to send you arguing with them over something that may be ours.', 'tcgiant-sync' );
		} else {
			$summary = __( 'Nothing this server sends is getting out untouched, including a request to a completely unrelated site. So this is not about us at all: something on this server\'s network is intercepting its outgoing traffic generally. That is for your host to resolve, and the detail below names what is answering.', 'tcgiant-sync' );
		}

		foreach ( $results as $result ) {
			TCGiant_Sync_Logger::log(
				sprintf( 'Connection test — %s: %s', $result['label'], $result['detail'] ),
				'ok' === $result['state'] ? 'info' : 'warning'
			);
		}

		wp_send_json_success( array(
			'results'   => $results,
			'reachable' => $reachable,
			'partial'   => ( ! $connect_ok && $report_ok ),
			'summary'   => $summary,
		) );
	}

	public function render_stock_review_page() {
		// What a row's "Send stock to eBay" did, for the notice at the list
		// (3.42.0): shown once.
		$tc_send_said = $this->take_send_stock_row_said();
		include_once TCGIANT_SYNC_PATH . 'admin/views/stock-review.php';
	}

	/**
	 * Render the Image Cleanup page.
	 */
	public function render_image_cleanup_page() {
		include_once TCGIANT_SYNC_PATH . 'admin/views/image-cleanup.php';
	}

	/**
	 * Render Push to eBay page.
	 */
	public function render_export_page() {
		include_once TCGIANT_SYNC_PATH . 'admin/views/export.php';
	}

	/**
	 * Render the Shop Categories page (3.33.0).
	 */
	public function render_shop_categories_page() {
		include_once TCGIANT_SYNC_PATH . 'admin/views/shop-categories.php';
	}

	/**
	 * Render the Listing Templates page.
	 */
	public function render_templates_page() {
		TCGiant_Sync_Template_Admin::instance()->render_page();
	}

	/**
	 * Render Settings page.
	 */
	public function render_settings_page() {
		require_once TCGIANT_SYNC_PATH . 'admin/views/settings.php';
	}

	/**
	 * Render logs page.
	 */
	public function render_logs_page() {
		require_once TCGIANT_SYNC_PATH . 'admin/views/logs.php';
	}

	/**
	 * Render setup wizard page.
	 */
	public function render_wizard_page() {
		require_once TCGIANT_SYNC_PATH . 'admin/views/wizard.php';
	}

	/**
	 * Handle wizard step 2 import settings save.
	 */
	public function handle_wizard_save_import() {
		check_admin_referer( 'tcgiant_wizard_save_import' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		// Only the step's own settings, onto the settings as the database
		// holds them now.
		$fields = array();
		foreach ( array( 'marketplace', 'sync_interval', 'enable_order_import', 'disable_image_localization' ) as $field ) {
			if ( isset( $_POST[ $field ] ) ) {
				$fields[ $field ] = sanitize_text_field( wp_unslash( $_POST[ $field ] ) );
			}
		}

		TCGiant_Sync_Inventory::save_settings_keys( $fields );

		wp_safe_redirect( admin_url( 'admin.php?page=tcgiant-wizard&step=3' ) );
		exit;
	}

	/**
	 * AJAX: Sever a product's link to an eBay listing.
	 *
	 * Local only — the eBay listing itself is untouched. Used to clean up
	 * products duplicated before the duplication fix, which inherited the
	 * original's eBay Item ID and so appeared already listed.
	 */
	public function ajax_unlink_ebay() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
		}

		$product_id = absint( $_POST['product_id'] ?? 0 );
		if ( ! $product_id || 'product' !== get_post_type( $product_id ) ) {
			wp_send_json_error( array( 'message' => 'Invalid product.' ) );
		}

		$was = get_post_meta( $product_id, '_ebay_item_id', true );

		// Whether the listing is still live, judged from what the product
		// holds as the products list judges it, with no call to eBay (3.53.0).
		// A product unlinked from a live listing is pushed as a new listing
		// only once that one has ended, or is linked to a product again:
		// what it was unlinked from is kept for the push to ask eBay about
		// (TCGiant_Sync_Listing_Link::UNLINKED_META). Not when another
		// product is still linked to the listing - a copy made before
		// copies were kept from it, whose Unlink is what the button was for.
		$unlinked_from = null;
		if ( '' !== (string) $was ) {
			$live = ! self::listing_has_ended(
				$was,
				get_post_meta( $product_id, '_ebay_listing_status', true ),
				get_post_meta( $product_id, '_ebay_end_time', true ),
				get_post_meta( $product_id, '_ebay_listing_duration', true ),
				get_post_meta( $product_id, '_ebay_listing_type', true )
			);
			if ( $live && ! TCGiant_Sync_Listing_Link::find_products_sharing_item_id( $product_id, (string) $was ) ) {
				$unlinked_from = array(
					'item' => (string) $was,
					'site' => (string) get_post_meta( $product_id, '_ebay_site', true ),
					'at'   => time(),
				);
			}
		}

		// A push that did not finish, on a product still linked to the listing
		// it was replacing, tells the shop to Unlink it and Link the new one.
		// Unlink took what the push said with the rest of the link, so the Link
		// that followed found nothing to say the listing was that push's, left
		// the product looking imported, and "Remove sold products" trashed it
		// when the listing sold out. Kept across the unlink, for that Link:
		// that the push did not finish, what it said, and when the product was
		// last pushed. Failed rather than pushing, because the push's start
		// time goes with the link, and a push with no start time to judge it by
		// would look as if it were under way for good. And, for the sync that
		// links the listing that push made by its mark (3.28.7), when the
		// push began - a listing that started before is not that push's - and
		// when the latest push of it began, and what order sync took off by
		// listing meanwhile, which the link does not take off again.
		$unfinished  = in_array( (string) get_post_meta( $product_id, '_ebay_export_status', true ), array( 'failed', 'pushing' ), true );
		$error       = (string) get_post_meta( $product_id, '_ebay_export_error', true );
		$last_pushed = (string) get_post_meta( $product_id, '_ebay_export_last_pushed', true );
		$attempt     = get_post_meta( $product_id, '_ebay_push_attempt', true );
		$latest      = get_post_meta( $product_id, '_ebay_push_attempt_last', true );
		$taken       = get_post_meta( $product_id, '_ebay_unlinked_sold', true );

		TCGiant_Sync_Listing_Link::unlink_product_from_ebay( $product_id, 'unlinked by admin' );

		if ( $unfinished ) {
			update_post_meta( $product_id, '_ebay_export_status', 'failed' );
			update_post_meta( $product_id, '_ebay_export_error', $error );
			if ( '' !== $last_pushed ) {
				update_post_meta( $product_id, '_ebay_export_last_pushed', $last_pushed );
			}
			if ( '' !== (string) $attempt ) {
				update_post_meta( $product_id, '_ebay_push_attempt', $attempt );
			}
			if ( '' !== (string) $latest ) {
				update_post_meta( $product_id, '_ebay_push_attempt_last', $latest );
			}
			if ( is_array( $taken ) && $taken ) {
				update_post_meta( $product_id, '_ebay_unlinked_sold', $taken );
			}
		}

		// After the unlink, which took any earlier one with the rest of the link.
		if ( null !== $unlinked_from ) {
			update_post_meta( $product_id, TCGiant_Sync_Listing_Link::UNLINKED_META, $unlinked_from );
		}

		wp_send_json_success( array(
			'message' => $was
				? sprintf( __( 'Unlinked from eBay listing %s. The eBay listing itself was not changed.', 'tcgiant-sync' ), $was )
				: __( 'This product was not linked to an eBay listing.', 'tcgiant-sync' ),
		) );
	}

	/**
	 * On a product's edit screen (3.44.0): each of its variations the shop
	 * has enabled that eBay no longer lists - removed when it was set to 0
	 * before it had ever sold, with Out-of-Stock control off
	 * (TCGiant_Sync_Mapper::ZEROED_META) - is named, with what adds it back.
	 * No stock push can reach it until then
	 * (TCGiant_Sync_Inventory::zeroed_variation_lines()).
	 *
	 * @return void
	 */
	public function zeroed_variation_notice() {
		if ( ! current_user_can( 'edit_products' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || 'product' !== $screen->id ) {
			return;
		}

		$post       = $GLOBALS['post'] ?? null;
		$product_id = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : absint( $_GET['post'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which product's screen, read only.
		$lines      = $product_id > 0 ? TCGiant_Sync_Inventory::zeroed_variation_lines( $product_id ) : array();
		if ( ! $lines ) {
			return;
		}

		echo '<div class="notice notice-warning">';
		foreach ( $lines as $line ) {
			echo '<p><strong>' . esc_html__( 'TCGiant Sync:', 'tcgiant-sync' ) . '</strong> ' . esc_html( $line ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Warn when more than one product claims the same eBay listing.
	 *
	 * Duplicating a product used to copy _ebay_item_id, leaving the copy
	 * pointing at the original's live listing. Products duplicated before that
	 * was fixed still carry the stale link, and pushing or ending either one
	 * would act on the original's listing.
	 */
	public function shared_listing_admin_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'edit-product', 'product', 'plugins' ), true )
			&& strpos( (string) $screen->id, 'tcgiant' ) === false ) {
			return;
		}

		$duplicates = get_transient( 'tcgiant_shared_item_ids' );
		if ( false === $duplicates ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$duplicates = $wpdb->get_results(
				"SELECT pm.meta_value AS item_id, COUNT(*) AS n, GROUP_CONCAT(pm.post_id) AS ids
				 FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
				 WHERE pm.meta_key = '_ebay_item_id'
				   AND pm.meta_value != ''
				   AND p.post_type = 'product'
				   AND p.post_status != 'trash'
				 GROUP BY pm.meta_value
				 HAVING n > 1
				 LIMIT 20"
			);
			set_transient( 'tcgiant_shared_item_ids', $duplicates, 10 * MINUTE_IN_SECONDS );
		}

		if ( empty( $duplicates ) ) {
			return;
		}

		echo '<div class="notice notice-warning"><p><strong>'
			. esc_html__( 'TCGiant Sync: some products share an eBay listing', 'tcgiant-sync' )
			. '</strong></p><p>'
			. esc_html__( 'These products are each linked to the same eBay Item ID, which happens when a product is duplicated. Pushing or ending a listing from the copy would change the original\'s live eBay listing, so those actions are blocked until it is resolved. Open the copy, go to the eBay Listing tab and choose "Unlink from eBay".', 'tcgiant-sync' )
			. '</p><ul style="list-style:disc;margin-left:20px;">';

		foreach ( $duplicates as $row ) {
			$ids   = array_map( 'absint', explode( ',', $row->ids ) );
			$links = array();
			foreach ( $ids as $id ) {
				$links[] = '<a href="' . esc_url( get_edit_post_link( $id ) ) . '">'
					. esc_html( get_the_title( $id ) ?: '#' . $id ) . '</a>';
			}
			printf(
				'<li>%s: %s</li>',
				esc_html( sprintf( __( 'eBay Item %s', 'tcgiant-sync' ), $row->item_id ) ),
				wp_kses_post( implode( ', ', $links ) )
			);
		}

		echo '</ul></div>';
	}

	/**
	 * Begin the eBay OAuth handshake.
	 *
	 * Records a one-time state token, then redirects out to the relay. This is
	 * the only supported entry point into the connect flow — handle_oauth_callback()
	 * refuses to store tokens unless this ran first.
	 */
	public function handle_oauth_start() {
		check_admin_referer( 'tcgiant_oauth_start' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		$oauth = TCGiant_Sync_OAuth::instance();

		// Records the pending handshake locally. Nothing is appended to the
		// relay URL — see get_relay_authorization_url() for why doing so broke
		// connecting entirely.
		$oauth->begin_authorization();

		// Leave a mark. When someone reports that pressing Connect "does
		// nothing", the first thing worth knowing is whether the press reached
		// the site at all — a stale nonce, a caching layer or a dead link all
		// look identical from the outside, and none of them left any trace
		// here before.
		TCGiant_Sync_Logger::log( 'Connect to eBay: sending the browser to the connection service to sign in.' );
		set_transient( 'tcgiant_connect_started_at', time(), 20 * MINUTE_IN_SECONDS );

		// External host, so wp_redirect() rather than wp_safe_redirect().
		wp_redirect( $oauth->get_relay_authorization_url() ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Handle OAuth Callback.
	 *
	 * Runs on admin_init, which fires for every authenticated user on every
	 * wp-admin request and executes BEFORE WordPress performs the per-page
	 * capability check. Everything here is therefore gated explicitly:
	 *
	 *   1. The current user must be able to manage options.
	 *   2. This site must have started a handshake within the last 15 minutes
	 *      (proved by the state transient set in handle_oauth_start()).
	 *   3. If the relay echoed a state value back, it must match.
	 *
	 * Without these, any logged-in subscriber — or CSRF against an administrator
	 * — could plant arbitrary eBay credentials and a forged relay signing key.
	 */
	public function handle_oauth_callback() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['page'] ) || ! in_array( $_GET['page'], array( 'tcgiant-sync', 'tcgiant-settings' ), true ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$claim_code = isset( $_GET['tcgiant_claim'] ) ? sanitize_text_field( wp_unslash( $_GET['tcgiant_claim'] ) ) : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tokens_in_url = isset( $_GET['ebay_access_token'], $_GET['ebay_refresh_token'], $_GET['ebay_expires_in'] );

		// eBay and the connection service both report failure by sending the
		// browser back with an error on the address instead of a code. Nothing
		// read these, so a refused or abandoned sign-in returned to a page that
		// looked exactly as it had before: no message, no log line, nothing to
		// act on. That is the "clicking Connect does nothing" report.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$oauth_error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';

		if ( '' !== $oauth_error && current_user_can( 'manage_options' ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$described = isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : '';

			TCGiant_Sync_Logger::error( sprintf(
				'Connecting to eBay was refused: %s%s',
				$oauth_error,
				'' !== $described ? ' — ' . $described : ''
			) );

			set_transient( 'tcgiant_connect_error', array(
				'error'       => $oauth_error,
				'description' => $described,
			), 10 * MINUTE_IN_SECONDS );

			delete_transient( 'tcgiant_connect_started_at' );
		}

		if ( '' === $claim_code && ! $tokens_in_url ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			TCGiant_Sync_Logger::warning( sprintf(
				'Rejected eBay OAuth callback from user #%d: insufficient capability.',
				get_current_user_id()
			) );
			return;
		}

		$oauth = TCGiant_Sync_OAuth::instance();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$returned_state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';

		if ( ! $oauth->consume_authorization_state( $returned_state ) ) {
			TCGiant_Sync_Logger::warning(
				'Rejected eBay OAuth callback: no pending authorization request for this site. '
				. 'Start the connection from the Settings page.'
			);
			wp_safe_redirect( admin_url( 'admin.php?page=tcgiant-settings&auth=invalid_state' ) );
			exit;
		}

		if ( '' !== $claim_code ) {
			// Collect the tokens over a direct request instead of reading them out
			// of the address bar. Everything in a URL is written to the browser's
			// history and to this server's access log, and a refresh token is good
			// for months.
			$data = $oauth->claim_tokens_from_relay( $claim_code );

			if ( is_wp_error( $data ) ) {
				TCGiant_Sync_Logger::error( 'Could not collect the eBay tokens: ' . $data->get_error_message() );
				wp_safe_redirect( admin_url( 'admin.php?page=tcgiant-sync&auth=failed' ) );
				exit;
			}

			// Announced only once it has actually happened. This used to be
			// logged the moment the attempt was made, so a failed connection
			// reported success and failure one after the other.
			TCGiant_Sync_Logger::log(
				'Collected the eBay tokens over a direct request. Nothing sensitive passed through the browser.'
			);
		} else {
			// The connection service handed the tokens back in the web address. That
			// works, but they are now in this browser's history and this server's
			// access log, and a refresh token stays valid for months. Say so, rather
			// than let it pass unremarked.
			TCGiant_Sync_Logger::warning(
				'Connected, but the eBay tokens arrived in the web address rather than over a direct request, '
				. 'so they are recorded in this browser history and this server access log. '
				. 'The connection service is running an older version.'
			);

			// phpcs:disable WordPress.Security.NonceVerification.Recommended
			$data = array(
				'access_token'  => sanitize_text_field( wp_unslash( $_GET['ebay_access_token'] ) ),
				'refresh_token' => sanitize_text_field( wp_unslash( $_GET['ebay_refresh_token'] ) ),
				'expires_in'    => sanitize_text_field( wp_unslash( $_GET['ebay_expires_in'] ) ),
				'relay_key'     => isset( $_GET['ebay_relay_key'] ) ? sanitize_text_field( wp_unslash( $_GET['ebay_relay_key'] ) ) : '',
			);
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
		}

		if ( $oauth->save_tokens_from_relay( $data ) ) {
			TCGiant_Sync_Logger::log( 'eBay account connected successfully.', 'success' );
			// The connection belongs to this address (3.31.0): a copy of the
			// shop made at any other sends nothing until it is confirmed.
			TCGiant_Sync_Environment::bind( 'connect', get_current_user_id() );
			TCGiant_Sync_Importer::after_reconnect();
			wp_safe_redirect( admin_url( 'admin.php?page=tcgiant-sync&auth=success' ) );
			exit;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=tcgiant-sync&auth=failed' ) );
		exit;
	}

	/**
	 * Register settings.
	 */
	public function register_settings() {
		register_setting( 'tcgiant_sync_ebay_group', 'tcgiant_sync_ebay_settings', array(
			'type'              => 'array',
			'sanitize_callback' => array( $this, 'sanitize_settings' ),
		) );
	}

	public function sanitize_settings( $input ) {
		$sanitized  = array();
		$bin_posted = array();

		// A save from one of the Settings screen's forms, which never hold the
		// eBay tokens or the relay's key: those stay as they are stored, and
		// one posted is ignored, so a form can neither show nor set them.
		// Every other write of the option - the connection, a token refresh,
		// Disconnect - carries no marker and is kept exactly as written.
		$from_form = is_array( $input ) && isset( $input[ self::SETTINGS_FORM_MARKER ] );

		// Which form, and the checkbox lists it drew. A save from a form
		// changes that form's settings only, and keeps every other as stored
		// (SETTINGS_FORMS). A page drawn by 3.27 or earlier and saved after
		// the update says neither, but comes from options.php: what it sent
		// is taken, but never the connection or the plugin's own records.
		$form  = $from_form && is_string( $input[ self::SETTINGS_FORM_MARKER ] ) ? sanitize_key( $input[ self::SETTINGS_FORM_MARKER ] ) : '';
		$lists = is_array( $input ) && isset( $input[ self::SETTINGS_LISTS_MARKER ] ) ? array_map( 'sanitize_key', array_filter( (array) $input[ self::SETTINGS_LISTS_MARKER ], 'is_string' ) ) : array();
		$merge = $from_form || self::is_settings_form_post( $input );

		if ( $from_form ) {
			unset( $input[ self::SETTINGS_FORM_MARKER ] );
		}

		if ( $merge ) {
			$input = self::form_settings( $input, $form );
		}

		if ( is_array( $input ) ) {
			foreach ( $input as $key => $value ) {
				$clean_key = sanitize_key( $key );
				// Judged by the key as it is stored: ACCESS_TOKEN, "access_token "
				// and the like all become access_token.
				if ( $from_form && in_array( $clean_key, self::SECRET_SETTINGS, true ) ) {
					continue;
				}
				if ( is_array( $value ) ) {
					// map_deep() recurses; array_map( 'sanitize_text_field' )
					// raised a TypeError on any nested array value.
					$sanitized[ $clean_key ] = map_deep( $value, 'sanitize_text_field' );
				} elseif ( 'custom_saved_categories' === $clean_key ) {
					$sanitized[ $clean_key ] = sanitize_textarea_field( $value );
				} elseif ( TCGiant_Sync_Stock_Buffer::KEEP_SETTING === $clean_key || TCGiant_Sync_Stock_Buffer::CAP_SETTING === $clean_key ) {
					// A whole number of 0 or more, or none (3.45.0). A figure
					// it cannot take is not saved - the setting stays as it
					// was - and said (fix round 1, review 1's L6).
					$typed_raw = trim( sanitize_text_field( (string) $value ) );
					$typed_now = TCGiant_Sync_Stock_Buffer::typed( $typed_raw );
					if ( '' !== $typed_raw && '' === $typed_now ) {
						$stored_now              = get_option( 'tcgiant_sync_ebay_settings', array() );
						$sanitized[ $clean_key ] = TCGiant_Sync_Stock_Buffer::typed( is_array( $stored_now ) ? ( $stored_now[ $clean_key ] ?? '' ) : '' );
						$refused_line            = sprintf( '"%s" was not saved: %s. It stays as it was.', TCGiant_Sync_Stock_Buffer::KEEP_SETTING === $clean_key ? 'Keep back from eBay' : 'Show at most on eBay', TCGiant_Sync_Stock_Buffer::refused_words( $typed_raw ) );
						if ( function_exists( 'add_settings_error' ) ) {
							add_settings_error( 'tcgiant_sync_ebay_settings', 'tcgiant_stock_buffer_' . $clean_key, $refused_line );
						}
						TCGiant_Sync_Logger::warning( 'Settings: ' . $refused_line );
					} else {
						$sanitized[ $clean_key ] = $typed_now;
					}
				} elseif ( TCGiant_Sync_Sites::SETTING === $clean_key ) {
					// A closed set: anything but "only my Primary eBay
					// Marketplace" is all sites, which is what a shop that
					// never chose gets.
					$sanitized[ $clean_key ] = TCGiant_Sync_Sites::PRIMARY === $value ? TCGiant_Sync_Sites::PRIMARY : TCGiant_Sync_Sites::ALL;
				} elseif ( TCGiant_Sync_Bin_Location::SETTING === $clean_key || TCGiant_Sync_Bin_Location::TYPED_SETTING === $clean_key ) {
					// "Bin Location Field" and its typed key: read together
					// below (3.53.0). A meta key is kept as it is, not run
					// through sanitize_text_field().
					$bin_posted[ $clean_key ] = $value;
				} else {
					$sanitized[ $clean_key ] = sanitize_text_field( $value );
				}
			}

			// "Bin Location Field" (3.53.0): the list's choice, or for
			// "Another field" the key typed. One it cannot take is not saved -
			// the field stays as it was - and the screen says so. The typed
			// key itself is never stored.
			if ( array_key_exists( TCGiant_Sync_Bin_Location::SETTING, $bin_posted ) ) {
				$stored_now = get_option( 'tcgiant_sync_ebay_settings', array() );
				$bin_was    = is_array( $stored_now ) && isset( $stored_now[ TCGiant_Sync_Bin_Location::SETTING ] ) && is_string( $stored_now[ TCGiant_Sync_Bin_Location::SETTING ] ) ? $stored_now[ TCGiant_Sync_Bin_Location::SETTING ] : '';
				$bin_choice = TCGiant_Sync_Bin_Location::sanitize_choice( $bin_posted[ TCGiant_Sync_Bin_Location::SETTING ], $bin_posted[ TCGiant_Sync_Bin_Location::TYPED_SETTING ] ?? '', $bin_was );
				if ( '' !== $bin_choice['value'] ) {
					$sanitized[ TCGiant_Sync_Bin_Location::SETTING ] = $bin_choice['value'];
				}
				if ( '' !== $bin_choice['refused'] ) {
					$refused_line = sprintf( '"Bin Location Field" was not saved: %s. It stays as it was.', $bin_choice['refused'] );
					if ( function_exists( 'add_settings_error' ) ) {
						add_settings_error( 'tcgiant_sync_ebay_settings', 'tcgiant_bin_location_field', esc_html( $refused_line ) );
					}
					TCGiant_Sync_Logger::warning( 'Settings: ' . $refused_line );
				}
			}

			// (3.28.0: S1's skip above and restore below now guard nothing - the
			// form's whitelist keeps the secrets out, and the merge takes them
			// from the row. Kept as they are, as defence in depth.)
			if ( $from_form ) {
				$stored = get_option( 'tcgiant_sync_ebay_settings', array() );
				foreach ( self::SECRET_SETTINGS as $key ) {
					if ( is_array( $stored ) && isset( $stored[ $key ] ) ) {
						$sanitized[ $key ] = $stored[ $key ];
					}
				}
			}

			if ( $merge ) {
				// Everything the form does not set, as the database holds it now:
				// the connection and the records always from the row, never from
				// this request's copy, so a save that began before a token
				// refresh does not put the old token back.
				$kept      = self::kept_settings( $form, $lists );
				$sanitized = array_replace( $kept, array_diff_key( self::left_as_drawn( $sanitized ), array_flip( self::NEVER_FROM_POST ) ) );

				// The shop has seen "Send website stock changes to eBay?" and
				// saved it as it wants it.
				if ( 'import' === $form ) {
					TCGiant_Sync_Inventory::dismiss_push_notice();
					// The order settings saved: feedback for eBay buyers,
					// held since an Emergency Stop, goes again (3.37.0).
					if ( class_exists( 'TCGiant_Sync_Order_Followthrough' ) ) {
						TCGiant_Sync_Order_Followthrough::resume( 'the order settings were saved' );
					}
					// "Keep back from eBay" or "Show at most on eBay" changed
					// (3.45.0): nothing is sent, and the screen says so once.
					if ( TCGiant_Sync_Stock_Buffer::shop_limits( $kept ) !== TCGiant_Sync_Stock_Buffer::shop_limits( $sanitized ) ) {
						set_transient( self::BUFFER_SAID, 1, 300 );
						list( $tc_keep, $tc_cap ) = TCGiant_Sync_Stock_Buffer::shop_limits( $sanitized );
						TCGiant_Sync_Logger::log( sprintf( 'Settings: "Keep back from eBay" is now %s and "Show at most on eBay" %s. Nothing was sent to eBay: each listing takes the new figure at its next stock change, or at once with Send stock to eBay.', $tc_keep > 0 ? (string) $tc_keep : 'none', $tc_cap > 0 ? (string) $tc_cap : 'none' ) );
					}
				}

				// The eBay price rule's figures: a markup it can read, or the
				// rule as it was, and the reason on screen (3.29.0).
				if ( 'import' !== $form ) {
					$sanitized = TCGiant_Sync_Ebay_Price::check_settings( $sanitized, $kept );
				}
			}

			// A new marketplace, or a new choice of sites, answers the warning
			// that the last full sync found nothing on the old one.
			TCGiant_Sync_Sites::settings_changed( get_option( 'tcgiant_sync_ebay_settings', array() ), $sanitized );
		}
		return $sanitized;
	}

	/**
	 * Whether this is options.php saving the posted Settings form: the value
	 * it hands the option is the form's, unslashed, as it unslashes it. It has
	 * checked the nonce and the capability by then. Any other write of the
	 * option - in the same request, or anywhere else: the connection, a token
	 * refresh, Disconnect, the wizard, order import - is not, and is kept
	 * exactly as written.
	 *
	 * @param mixed $input What the option is being set to.
	 * @return bool
	 */
	private static function is_settings_form_post( $input ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- options.php checked the nonce; compared here, never stored.
		return is_array( $input )
			&& isset( $_POST['option_page'], $_POST['tcgiant_sync_ebay_settings'] )
			&& 'tcgiant_sync_ebay_group' === $_POST['option_page']
			&& wp_unslash( $_POST['tcgiant_sync_ebay_settings'] ) === $input;
		// phpcs:enable
	}

	/**
	 * What a form's save may change, keyed as stored: a known form's own
	 * settings; for a form that does not say which it is, everything it sent
	 * but the lists marker. (The connection and the plugin's records,
	 * NEVER_FROM_POST, the merge in sanitize_settings() takes from the row
	 * for every form's save.)
	 *
	 * @param array  $input What the form sent, its marker taken off.
	 * @param string $form  The form's name, or ''.
	 * @return array
	 */
	private static function form_settings( array $input, $form ) {
		$own = self::SETTINGS_FORMS[ $form ] ?? null;
		$out = array();

		foreach ( $input as $key => $value ) {
			$key = sanitize_key( $key );
			$ok  = null !== $own
				? in_array( $key, $own, true )
				: self::SETTINGS_LISTS_MARKER !== $key;
			if ( $ok ) {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}

	/**
	 * The stored settings a form's save keeps, as the database holds them
	 * now (TCGiant_Sync_Inventory::settings_row()): all of them, but for the
	 * lists the form drew, which are what it sent - nothing at all for a list
	 * with every box unticked. A list it did not draw (no WooCommerce
	 * categories to show, say) is kept.
	 *
	 * @param string $form  The form's name, or ''.
	 * @param array  $lists The lists it drew.
	 * @return array
	 */
	private static function kept_settings( $form, array $lists ) {
		$stored = TCGiant_Sync_Inventory::settings_row();

		if ( isset( self::SETTINGS_FORMS[ $form ] ) ) {
			foreach ( array_intersect( $lists, self::SETTINGS_LISTS, self::SETTINGS_FORMS[ $form ] ) as $list ) {
				unset( $stored[ $list ] );
			}
		}

		return $stored;
	}

	/**
	 * A setting the shop left as the form drew it is not written
	 * (DRAWN_SETTINGS): never chosen, it stays unstored; chosen before, its
	 * stored value stands. Changed, it is stored as posted. The drawn values
	 * themselves are never stored.
	 *
	 * @param array $posted What the form sent, sanitised.
	 * @return array
	 */
	private static function left_as_drawn( array $posted ) {
		foreach ( self::DRAWN_SETTINGS as $key => $drawn ) {
			if ( ( $posted[ $key ] ?? null ) === ( $posted[ $drawn ] ?? null ) ) {
				unset( $posted[ $key ] );
			}
			unset( $posted[ $drawn ] );
		}
		return $posted;
	}

	/**
	 * AJAX: Get live sync status (polled by dashboard JS).
	 */
	public function ajax_sync_status() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
		}
		
		$state = TCGiant_Sync_Importer::get_sync_state();

		// Self-heal: a sync whose import phase is over, that nothing else has
		// completed - its last import's request killed outright, say - is
		// completed here, as the importer completes any: with no item import
		// pending or running, and the sync quiet for a few minutes. A full
		// sync then gets the delta sync's position and, after a clean scan,
		// the clean-up, once. Until 3.30.0 this marked a full sync complete
		// itself, at once and with neither. A delta batch, which never says
		// "importing" now, is never touched. See
		// TCGiant_Sync_Importer::complete_sync().
		if ( TCGiant_Sync_Importer::complete_sync( 'dashboard' ) ) {
			$state = TCGiant_Sync_Importer::get_sync_state(); // Refresh.
		}

		$stats = $this->get_sync_stats();
		$license = TCGiant_Sync_Entitlements::instance();
		
		wp_send_json_success( array(
			'state'    => $state,
			'stats'    => $stats,
			'license'  => $license->get_status_for_ui(),
			// The queued imports' own progress, the scan's next batch waiting,
			// and whether Resume Import has a sync to carry on.
			'progress' => TCGiant_Sync_Importer::screen_progress( $state ),
		) );
	}

	/**
	 * AJAX: Get recent logs as HTML.
	 */
	public function ajax_get_logs() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
		}
		
		$entries = TCGiant_Sync_Logger::get_recent_entries( 20 );
		
		ob_start();
		if ( empty( $entries ) ) {
			echo '<div class="tc-log-entry tc-log-empty">No activity recorded yet.</div>';
		} else {
			foreach ( $entries as $entry ) {
				$level_class = '';
				$icon = '[Log]';
				switch ( $entry['level'] ) {
					case 'error':
						$level_class = 'tc-is-error';
						$icon = '[X]';
						break;
					case 'success':
						$level_class = 'tc-is-success';
						$icon = '[OK]';
						break;
					case 'warning':
						$level_class = 'tc-is-warning';
						$icon = '[!]';
						break;
				}
				printf(
					'<div class="tc-log-entry %s"><span class="tc-log-icon">%s</span><span class="tc-log-time">%s</span><span class="tc-log-msg">%s</span></div>',
					esc_attr( $level_class ),
					esc_html( $icon ),
					esc_html( $entry['timestamp'] ),
					esc_html( $entry['message'] )
				);
			}
		}
		$html = ob_get_clean();
		
		wp_send_json_success( array( 'html' => $html ) );
	}

	/**
	 * AJAX: Get eBay Store Categories for the dropdown selector.
	 */
	public function ajax_get_store_categories() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
		}

		if ( ! TCGiant_Sync_OAuth::instance()->is_authenticated() ) {
			wp_send_json_error( array( 'message' => 'Not connected to eBay.' ) );
		}

		// Read afresh, as a person pressing the button means it, into the one
		// tree of the shop's categories (3.33.0).
		$tree   = TCGiant_Sync_Shop_Categories::tree( true );
		$failed = (string) ( $tree['refresh_error'] ?? $tree['error'] );

		if ( '' !== $failed ) {
			wp_send_json_error( array( 'message' => $failed ) );
		}

		$categories = array();
		foreach ( $tree['categories'] as $row ) {
			$categories[] = array(
				'id'   => $row['id'],
				'name' => str_repeat( '- ', count( $row['levels'] ) - 1 ) . $row['name'],
				'raw'  => $row['name'],
			);
		}

		wp_send_json_success( array( 'categories' => $categories ) );
	}

	/**
	 * Get System Health Status.
	 */
	public function get_system_health() {
		$oauth = TCGiant_Sync_OAuth::instance();
		$settings = $oauth->get_settings();
		$health = array();

		// Attempt to fetch and cache Store Name if authenticated but unknown.
		if ( $oauth->is_authenticated() && empty( $settings['store_name'] ) ) {
			$api = TCGiant_Sync_API::instance();
			$locations = $api->request( 'sell/inventory/v1/location', 'GET' );
			
			if ( ! is_wp_error( $locations ) && ! empty( $locations['locations'][0]['name'] ) ) {
				$settings['store_name'] = $locations['locations'][0]['name'];
			} elseif ( ! is_wp_error( $locations ) && ! empty( $locations['locations'][0]['merchantLocationKey'] ) ) {
				$settings['store_name'] = $locations['locations'][0]['merchantLocationKey'];
			} else {
				$settings['store_name'] = 'Authenticated Account';
			}
			// Only the name, onto the settings as the database holds them now:
			// the call above may have refreshed the token, here or in another
			// request, and writing back the copy read before it put the old
			// token back.
			TCGiant_Sync_Inventory::save_settings_keys( array( 'store_name' => $settings['store_name'] ) );
		}

		$health['connection'] = array(
			'label'  => __( 'eBay Connection', 'tcgiant-sync' ),
			'status' => $oauth->is_authenticated() ? 'active' : 'inactive',
			'text'   => $oauth->is_authenticated() ? __( 'Connected', 'tcgiant-sync' ) : __( 'Disconnected', 'tcgiant-sync' ),
		);

		if ( $oauth->is_authenticated() ) {
			$health['store'] = array(
				'label'  => __( 'Connected Store', 'tcgiant-sync' ),
				'status' => 'active',
				'text'   => $settings['store_name'] ?? 'Unknown',
			);
		}

		// "Send website stock changes to eBay?", so the dashboard says whether
		// a website sale reaches eBay.
		$pushing = TCGiant_Sync_Inventory::pushes_enabled();
		$on      = __( 'On', 'tcgiant-sync' );
		$status  = 'active';
		if ( $pushing && TCGiant_Sync_Environment::write_block() ) {
			$on     = __( 'On (this copy is blocked from writing to eBay)', 'tcgiant-sync' );
			$status = 'warning';
		} elseif ( $pushing && ! TCGiant_Sync_Inventory::connected( TCGiant_Sync_OAuth::instance()->get_settings() ) ) {
			$on     = __( 'On (not connected)', 'tcgiant-sync' );
			$status = 'warning';
		}
		$health['stock_push'] = array(
			'label'  => __( 'Website stock to eBay', 'tcgiant-sync' ),
			'status' => $pushing ? $status : 'inactive',
			'text'   => $pushing ? $on : __( 'Off', 'tcgiant-sync' ),
		);

		// The PHP this site runs on, when it comes before the fix for
		// PHP2Shell (3.28.4). Only here: no notice, nothing stored.
		$php2shell = TCGiant_Sync_Environment::php2shell_row();
		if ( null !== $php2shell ) {
			$health['php2shell'] = $php2shell;
		}

		// Proactively refresh the token if needed before checking health.
		if ( $oauth->is_authenticated() ) {
			$oauth->get_access_token();
			$settings = $oauth->get_settings(); // Refresh local settings array with new expiry.
		}

		// Token Expiry.
		if ( $oauth->is_authenticated() && isset( $settings['token_expiry'] ) ) {
			$remaining = $settings['token_expiry'] - time();
			$health['token'] = array(
				'label'  => __( 'Token Health', 'tcgiant-sync' ),
				'status' => $remaining > 3600 ? 'active' : ( $remaining > 0 ? 'warning' : 'inactive' ),
				/* translators: %s: time remaining until token expires */
				'text'   => $remaining > 0 ? sprintf( __( 'Expires in %s', 'tcgiant-sync' ), human_time_diff( time(), $settings['token_expiry'] ) ) : __( 'Expired', 'tcgiant-sync' ),
			);
		}

		// Cron Status - FIXED: use correct hook name.
		$cron_active = wp_next_scheduled( 'tcgiant_sync_poll_ebay_cron' );
		$health['cron'] = array(
			'label'  => __( 'Auto-Sync Scheduler', 'tcgiant-sync' ),
			'status' => $cron_active ? 'active' : 'inactive',
			/* translators: %s: time remaining until next sync */
			'text'   => $cron_active ? sprintf( __( 'Next: %s', 'tcgiant-sync' ), human_time_diff( time(), $cron_active ) ) : __( 'Disabled', 'tcgiant-sync' ),
		);

		// Background task health.
		//
		// Everything the plugin does out of band — page scanning, image
		// localization, order import — depends on scheduled tasks actually
		// running. On a host that sets DISABLE_WP_CRON without a replacement,
		// they silently never fire, and the usual symptom is "my images never
		// downloaded" with nothing in the log to explain it.
		$cron_health = TCGiant_Sync_Cron::get_cron_health();

		if ( ! empty( $cron_health['overdue'] ) ) {
			$health['background'] = array(
				'label'  => __( 'Background Tasks', 'tcgiant-sync' ),
				'status' => 'warning',
				'text'   => sprintf(
					/* translators: %d: number of overdue scheduled tasks */
					_n( '%d task overdue — cron may not be running', '%d tasks overdue — cron may not be running', count( $cron_health['overdue'] ), 'tcgiant-sync' ),
					count( $cron_health['overdue'] )
				),
			);
		} elseif ( $cron_health['disabled'] ) {
			$health['background'] = array(
				'label'  => __( 'Background Tasks', 'tcgiant-sync' ),
				'status' => 'active',
				'text'   => __( 'WP-Cron disabled — running via admin activity', 'tcgiant-sync' ),
			);
		} else {
			$health['background'] = array(
				'label'  => __( 'Background Tasks', 'tcgiant-sync' ),
				'status' => 'active',
				'text'   => __( 'Up to date', 'tcgiant-sync' ),
			);
		}

		return $health;
	}

	/**
	 * Get sync statistics.
	 */
	public function get_sync_stats() {
		// Use a short transient to avoid running expensive DB queries on every poll.
		$cached = get_transient( 'tcgiant_sync_stats_cache' );
		if ( false !== $cached ) {
			// Always refresh the state (cheap get_option) for live status updates.
			$state = TCGiant_Sync_Importer::get_sync_state();
			$cached['last_completed'] = $state['last_completed'] ?? '';
			return $cached;
		}

		global $wpdb;

		// Count WooCommerce products synced from eBay.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$synced_products = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
			 WHERE p.post_type = 'product'
			 AND p.post_status IN ('publish','draft')
			 AND pm.meta_key = '_ebay_item_id'
			 AND pm.meta_value != ''"
		);

		// Pending Action Scheduler jobs (all sync groups).
		$pending_jobs = 0;
		if ( class_exists( 'ActionScheduler' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$pending_jobs = (int) $wpdb->get_var(
				"SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions
				 WHERE `group_id` IN (SELECT group_id FROM {$wpdb->prefix}actionscheduler_groups WHERE slug IN ('tcgiant_sync_group', 'tcgiant_sync_imports', 'tcgiant_sync_images', 'tcgiant_sync_stock'))
				 AND status = 'pending'"
			);
		}

		$state = TCGiant_Sync_Importer::get_sync_state();

		$stats = array(
			'synced_products' => $synced_products,
			'pending_jobs'    => $pending_jobs,
			'last_completed'  => $state['last_completed'] ?? '',
		);

		set_transient( 'tcgiant_sync_stats_cache', $stats, 30 );

		return $stats;
	}

	/**
	 * AJAX: Activate a license key.
	 */
	public function ajax_activate_license() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
		}

		$key = isset( $_POST['license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['license_key'] ) ) : '';
		$license = TCGiant_Sync_License::instance();
		$result = $license->activate_license( $key );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array(
			'message' => $result['message'],
			'license' => $license->get_status_for_ui(),
		) );
	}

	/**
	 * AJAX: Deactivate the current license.
	 */
	public function ajax_deactivate_license() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
		}

		$license = TCGiant_Sync_License::instance();
		$result = $license->deactivate_license();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array(
			'message' => $result['message'],
			'license' => $license->get_status_for_ui(),
		) );
	}

	// =========================================================================
	// Export / Push to eBay — Admin Methods
	// =========================================================================

	/**
	 * Keep the shop's choice of whose values a product's listing is sent
	 * (TCGiant_Sync_Ebay_Live::FOLLOW_META, 3.28.8): '1' the shop's defaults,
	 * '0' eBay's own, none to go by the origin.
	 *
	 * The eBay tab's box, which every save of the product posts: only a box
	 * the shop ticked or unticked changes anything (3.29.1) - one posted as
	 * it was shown ($shown, the tab's own record of it) leaves the choice as
	 * it is, a bulk action's included. A box changed is kept only where it
	 * differs from what the origin gives - the shop's defaults for a listing
	 * the plugin pushed, eBay's for one imported - and always, '1' or '0',
	 * for one not known yet (TCGiant_Sync_Ebay_Live::UNKNOWN), so the read
	 * its next Update makes cannot undo it.
	 *
	 * The bulk actions (set_follow_choice(), 3.29.1) are the shop's own
	 * choice whatever the origin ($explicit): '1' or '0' is kept; and null,
	 * "Decide by who made the listing", takes the choice away.
	 *
	 * Written only when it changes, and none kept is no row at all.
	 *
	 * @param int         $product_id Product.
	 * @param bool|null   $follow     Whether the box is ticked; null for no choice.
	 * @param bool        $explicit   Keep '1' or '0' whatever the origin gives.
	 * @param string|null $shown      The box as the tab showed it: '1' ticked,
	 *                                '0' not; null where the page did not say,
	 *                                read as it would show now.
	 * @return bool Whether anything was written.
	 */
	private static function save_follow_defaults( $product_id, $follow, $explicit, $shown ) {
		$value = '';
		if ( null !== $follow && $explicit ) {
			$value = $follow ? '1' : '0';
		} elseif ( null !== $follow ) {
			if ( null === $shown ) {
				$shown = TCGiant_Sync_Ebay_Live::follows_defaults( $product_id ) ? '1' : '0';
			}
			if ( ( $follow ? '1' : '0' ) === $shown ) {
				return false;
			}
			$origin = TCGiant_Sync_Ebay_Live::origin( $product_id );
			$value  = TCGiant_Sync_Ebay_Live::UNKNOWN !== $origin && $follow === TCGiant_Sync_Ebay_Live::origin_follows( $origin ) ? '' : ( $follow ? '1' : '0' );
		}
		if ( $value === (string) get_post_meta( $product_id, TCGiant_Sync_Ebay_Live::FOLLOW_META, true ) ) {
			return false;
		}
		if ( '' === $value ) {
			delete_post_meta( $product_id, TCGiant_Sync_Ebay_Live::FOLLOW_META );
		} else {
			update_post_meta( $product_id, TCGiant_Sync_Ebay_Live::FOLLOW_META, $value );
		}

		return true;
	}

	/**
	 * The box as the eBay tab showed it, posted beside it in $key (3.29.1):
	 * '1' ticked, '0' not, or null when the post does not say.
	 *
	 * @param string     $key    The posted field.
	 * @param array|null $posted What was posted: $_POST when null (3.39.0).
	 * @return string|null
	 */
	private static function posted_follow_shown( $key, $posted = null ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$posted = is_array( $posted ) ? $posted : $_POST;
		$shown  = isset( $posted[ $key ] ) ? sanitize_text_field( wp_unslash( $posted[ $key ] ) ) : '';

		return in_array( $shown, array( '0', '1' ), true ) ? $shown : null;
	}

	/**
	 * The bulk actions' choices (3.29.1), by the action's name on the
	 * products list: what each asks of save_follow_defaults().
	 */
	const FOLLOW_ACTIONS = array(
		'tcgiant_follow_send'   => 'send',
		'tcgiant_follow_keep'   => 'keep',
		'tcgiant_follow_origin' => 'origin',
	);

	/**
	 * Products the products list's bulk action changes in one request
	 * (3.29.1): the ones already so are passed over and not counted, so the
	 * same selection applied again goes on from where the last stopped. The
	 * rest are left as they are, and the notice says how many. The Listings
	 * screen's works through any number, FOLLOW_JOB_BATCH a request.
	 */
	const FOLLOW_REQUEST_CAP = 500;

	/**
	 * Transient, per user, that keeps what the products list's bulk action
	 * did for the notice after it (3.29.1), for five minutes, and is shown
	 * once: the counts never travel in the address.
	 */
	const FOLLOW_SAID = 'tcgiant_sync_follow_said_';

	/**
	 * Transient: "Keep back from eBay" or "Show at most on eBay" changed at
	 * the last save of the Settings screen (3.45.0), said once beside them -
	 * nothing was sent to eBay.
	 */
	const BUFFER_SAID = 'tcgiant_sync_buffer_said';

	/**
	 * Products a Listings screen job (TCGiant_Sync_Jobs) changes in one
	 * request (3.29.1): nothing is asked of eBay.
	 */
	const FOLLOW_JOB_BATCH = 100;

	/**
	 * One product's choice, from a bulk action (3.29.1): 'send' the shop's
	 * defaults to eBay on Update ('1'), 'keep' its listing's own values
	 * ('0'), whoever made the listing - a product not known yet included,
	 * so its next Update keeps eBay's values whatever its read finds - and
	 * 'origin' no choice of its own. Saved through the eBay tab box's own
	 * save (save_follow_defaults()), as an explicit choice. Only a product
	 * the user may edit, and only one with a listing, as the box is shown
	 * only for one. Nothing is sent to eBay.
	 *
	 * @param int    $product_id Product.
	 * @param string $choice     'send', 'keep' or 'origin'.
	 * @return string 'changed', 'same' (already so), 'unlinked', 'denied',
	 *                or 'invalid' for any other choice.
	 */
	public static function set_follow_choice( $product_id, $choice ) {
		$product_id = (int) $product_id;
		if ( ! in_array( $choice, self::FOLLOW_ACTIONS, true ) ) {
			return 'invalid';
		}
		if ( $product_id < 1 || ! current_user_can( 'edit_post', $product_id ) ) {
			return 'denied';
		}
		if ( '' === (string) get_post_meta( $product_id, '_ebay_item_id', true ) ) {
			return 'unlinked';
		}

		$before = (string) get_post_meta( $product_id, TCGiant_Sync_Ebay_Live::FOLLOW_META, true );
		self::save_follow_defaults( $product_id, 'origin' === $choice ? null : 'send' === $choice, true, null );

		return (string) get_post_meta( $product_id, TCGiant_Sync_Ebay_Live::FOLLOW_META, true ) === $before ? 'same' : 'changed';
	}

	/**
	 * A bulk action's choice for many products (3.29.1): in the order given,
	 * each through set_follow_choice(), until $cap of them have changed - one
	 * already so, with no listing or not the user's to edit costs a read and
	 * is not counted, so the same list applied again goes on past the ones
	 * done. Each one's meta is let go of once it is done, so a long list
	 * holds no more than one product's at a time. The notice's count is
	 * forgotten when any changed.
	 *
	 * @param int[]  $ids    Products.
	 * @param string $choice 'send', 'keep' or 'origin'; set_follow_choice()
	 *                       does nothing for any other.
	 * @param int    $cap    The most to change.
	 * @return array<string,int> changed, same, unlinked, denied, and left -
	 *                           the ones after the cap was reached, not looked at.
	 */
	public static function apply_follow_choice( array $ids, $choice, $cap ) {
		$counts = array( 'changed' => 0, 'same' => 0, 'unlinked' => 0, 'denied' => 0, 'left' => 0 );
		$ids    = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		$cap    = max( 0, (int) $cap );
		foreach ( $ids as $i => $id ) {
			if ( $counts['changed'] >= $cap ) {
				$counts['left'] = count( $ids ) - $i;
				break;
			}
			$said = self::set_follow_choice( $id, $choice );
			if ( isset( $counts[ $said ] ) ) {
				$counts[ $said ]++;
			}
			wp_cache_delete( $id, 'post_meta' );
		}
		if ( $counts['changed'] > 0 ) {
			TCGiant_Sync_Ebay_Live::forget_notice_count();
		}

		return $counts;
	}

	/**
	 * AJAX: Push a single product to eBay from the product edit screen.
	 */
	public function ajax_push_product() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
		}

		$product_id = isset( $_POST['product_id'] ) ? (int) $_POST['product_id'] : 0;
		if ( ! $product_id ) {
			wp_send_json_error( array( 'message' => 'Invalid product ID.' ) );
		}

		$exporter = TCGiant_Sync_Exporter::instance();

		// Save per-product override fields from the form before queuing.
		$override_fields = array(
			'override_category_id'        => '_ebay_export_category_id',
			'override_category_typed'     => '_ebay_export_category_typed',
			'override_condition_id'       => '_ebay_export_condition_id',
			'override_item_type'          => '_ebay_export_item_type',
			'override_condition_type'     => '_ebay_export_condition_type',
			'override_grader_id'          => '_ebay_export_grader_id',
			'override_grade_value'        => '_ebay_export_grade_value',
			'override_cert_number'        => '_ebay_export_cert_number',
			'override_coin_year'          => '_ebay_export_coin_year',
			'override_ungraded_condition' => '_ebay_export_ungraded_condition',
			'override_listing_type'       => '_ebay_export_listing_type',
			'override_listing_duration'   => '_ebay_export_listing_duration',
			'override_fulfillment_policy' => '_ebay_export_fulfillment_policy',
		);
		$cat_before = isset( $_POST['override_category_id'] ) ? array( (string) get_post_meta( $product_id, '_ebay_export_category_id', true ), (string) get_post_meta( $product_id, '_ebay_export_category_name', true ) ) : array( '', '' );
		foreach ( $override_fields as $post_key => $meta_key ) {
			if ( isset( $_POST[ $post_key ] ) ) {
				$value = sanitize_text_field( wp_unslash( $_POST[ $post_key ] ) );
				update_post_meta( $product_id, $meta_key, $value );
			}
		}
		// The category's name goes with it, never one left from another
		// category (3.28.9).
		if ( isset( $_POST['override_category_id'] ) ) {
			update_post_meta( $product_id, '_ebay_export_category_name', self::category_name_to_keep( $cat_before[0], sanitize_text_field( wp_unslash( $_POST['override_category_id'] ) ), $cat_before[1], isset( $_POST['override_category_name'] ) ? sanitize_text_field( wp_unslash( $_POST['override_category_name'] ) ) : null ) );
		}

		// Whose values the listing's pushes send, from its tab (3.28.8).
		$follow_posted = isset( $_POST['override_follow_defaults'] ) ? sanitize_text_field( wp_unslash( $_POST['override_follow_defaults'] ) ) : '';
		if ( in_array( $follow_posted, array( '0', '1' ), true ) ) {
			if ( self::save_follow_defaults( $product_id, '1' === $follow_posted, false, self::posted_follow_shown( 'override_follow_defaults_was' ) ) ) {
				TCGiant_Sync_Ebay_Live::forget_notice_count();
			}
		}

		// Item specifics travel with the button, because the product itself may
		// not have been saved since they were typed.
		if ( ! empty( $_POST['specifics_present'] ) ) {
			self::save_entered_specifics( $product_id, $_POST['specifics'] ?? array() );
		}

		// And so do its listing template and eBay-only description.
		if ( class_exists( 'TCGiant_Sync_Template_Admin' ) ) {
			TCGiant_Sync_Template_Admin::save_product_fields( $product_id, $_POST );
		}

		// And its eBay price (3.29.0).
		TCGiant_Sync_Ebay_Price::save_posted( $product_id, $_POST, 'override_ebay_price' );

		// And its product identifier (3.30.3).
		TCGiant_Sync_Identifiers::save_posted( $product_id, $_POST );

		// And its listing options (3.38.0).
		TCGiant_Sync_Listing_Options::save_posted( $product_id, $_POST );

		// Pre-push validation: check all requirements BEFORE queuing.
		// This gives the user instant feedback instead of async error discovery.
		//
		// A refusal here is saved on the product - but not over a push that is
		// under way or did not finish. That one may have made a listing, and
		// what the product says of it is what Link, Clear, Auto-Relist and
		// "Remove sold products" go by; and a dead push still saying pushing is
		// reported only while it does. The refusal is answered all the same.
		$keep_status = in_array( (string) get_post_meta( $product_id, '_ebay_export_status', true ), array( 'failed', 'pushing' ), true );

		$settings = $exporter->get_export_settings( $product_id );
		// As the push itself validates (3.28.5): a new listing's checks only
		// when it makes one, so a revise of a live listing is never refused
		// here, nor the product marked errored, for what the revise sends.
		$valid    = $exporter->validate_export_settings( $settings, TCGiant_Sync_Exporter::pushes_new_listing( $product_id ) );
		if ( is_wp_error( $valid ) ) {
			// Save error to product meta so it shows on page reload too.
			if ( ! $keep_status ) {
				update_post_meta( $product_id, '_ebay_export_status', 'error' );
				update_post_meta( $product_id, '_ebay_export_error', $valid->get_error_message() );
			}
			wp_send_json_error( array( 'message' => $valid->get_error_message() ) );
		}

		// Also check product has images (eBay requires at least 1).
		$product = wc_get_product( $product_id );
		if ( $product ) {
			$image_id  = $product->get_image_id();
			$gallery   = $product->get_gallery_image_ids();
			if ( empty( $image_id ) && empty( $gallery ) ) {
				$msg = __( 'Product has no images. eBay requires at least 1 photo.', 'tcgiant-sync' );
				if ( ! $keep_status ) {
					update_post_meta( $product_id, '_ebay_export_status', 'error' );
					update_post_meta( $product_id, '_ebay_export_error', $msg );
				}
				wp_send_json_error( array( 'message' => $msg ) );
			}
		}

		$queued = $exporter->push_product( $product_id );

		if ( $queued ) {
			wp_send_json_success( array( 'message' => 'Product queued for push to eBay. Check the Activity Log for results.' ) );
		} else {
			wp_send_json_error( array( 'message' => 'Could not queue product. It may not exist.' ) );
		}
	}

	/**
	 * AJAX: Clear export error for a product.
	 */
	public function ajax_clear_export_error() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
		}

		$product_id = isset( $_POST['product_id'] ) ? (int) $_POST['product_id'] : 0;
		if ( ! $product_id ) {
			wp_send_json_error( array( 'message' => 'Invalid product ID.' ) );
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			wp_send_json_error( array( 'message' => 'Product not found.' ) );
		}

		// A push that did not finish is not an error to clear away. What the
		// product says about it is what tells the Link that follows to mark it
		// pushed, and "Remove sold products" to keep it: cleared to nothing, a
		// product whose push had made the listing that sold was trashed. It
		// clears when the product is linked, or when a push of it finishes.
		if ( in_array( (string) $product->get_meta( '_ebay_export_status' ), array( 'failed', 'pushing' ), true ) ) {
			wp_send_json_error( array( 'message' => 'This push did not finish, so its notice stays until the product is linked to its listing or a push of it finishes.' ) );
		}

		$product->update_meta_data( '_ebay_export_status', '' );
		$product->update_meta_data( '_ebay_export_error', '' );
		$product->delete_meta_data( '_ebay_export_pushing_since' );
		// A save fires other plugins' save hooks: see
		// TCGiant_Sync_Runtime::guard_loops().
		TCGiant_Sync_Runtime::guard_loops();
		try {
			$product->save();
		} finally {
			TCGiant_Sync_Runtime::unguard_loops();
		}

		wp_send_json_success( array( 'message' => 'Error cleared.' ) );
	}

	/**
	 * AJAX: End an eBay listing from the product edit screen.
	 */
	public function ajax_end_listing() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
		}

		$product_id = absint( $_POST['product_id'] ?? 0 );
		if ( ! $product_id ) {
			wp_send_json_error( array( 'message' => 'Missing product ID.' ) );
		}

		$ebay_item_id = get_post_meta( $product_id, '_ebay_item_id', true );
		if ( empty( $ebay_item_id ) ) {
			wp_send_json_error( array( 'message' => 'No eBay Item ID found for this product.' ) );
		}

		// Do not end a listing that another product also claims — ending it
		// from a duplicate would close the original's live listing.
		$shared_with = TCGiant_Sync_Listing_Link::find_products_sharing_item_id( $product_id, $ebay_item_id );
		if ( ! empty( $shared_with ) ) {
			wp_send_json_error( array(
				'message' => sprintf(
					/* translators: 1: eBay Item ID, 2: comma-separated product IDs */
					__( 'Refusing to end eBay listing %1$s: product(s) #%2$s are linked to the same listing, so this product was probably duplicated from one of them. Ending it here would close their live listing. Use "Unlink from eBay" on this product instead.', 'tcgiant-sync' ),
					$ebay_item_id,
					implode( ', ', $shared_with )
				),
			) );
		}

		$api = TCGiant_Sync_API::instance();
		$result = $api->end_item( $ebay_item_id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		// Ended, when, and that the shop ended it - for the Listings screen.
		TCGiant_Sync_Inventory::record_shop_end( $product_id, (string) $ebay_item_id, $result );

		TCGiant_Sync_Logger::log( sprintf(
			'eBay listing %s ended from WordPress (product #%d).',
			$ebay_item_id, $product_id
		), 'success' );

		wp_send_json_success( array( 'message' => sprintf( 'Listing %s ended on eBay.', $ebay_item_id ) ) );
	}

	/**
	 * AJAX: Fetch business policies from eBay and return as JSON.
	 */
	public function ajax_fetch_policies() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
		}

		if ( ! TCGiant_Sync_OAuth::instance()->is_authenticated() ) {
			wp_send_json_error( array( 'message' => 'Not connected to eBay.' ) );
		}

		// What the listing templates' policy blocks read, before: when it
		// changes, Re-send to eBay counts again (3.34.0).
		$resend = class_exists( 'TCGiant_Sync_Template_Resend' );
		$before = $resend ? TCGiant_Sync_Template_Resend::policies_fingerprint() : '';

		// Bust cache so we always get fresh data on explicit refresh.
		TCGiant_Sync_Exporter::clear_policy_cache();

		$fulfillment = TCGiant_Sync_Exporter::get_policies( 'fulfillment' );
		$return      = TCGiant_Sync_Exporter::get_policies( 'return' );
		$payment     = TCGiant_Sync_Exporter::get_policies( 'payment' );

		if ( $resend && TCGiant_Sync_Template_Resend::policies_fingerprint() !== $before ) {
			TCGiant_Sync_Template_Resend::queue_scan( 'eBay policies fetched, and changed' );
		}

		if ( is_wp_error( $fulfillment ) ) {
			$raw_msg = $fulfillment->get_error_message();

			// 403 means the current OAuth token was issued without the sell.account scope.
			// The user must re-authenticate via Settings → Reconnect to get a new token.
			if ( false !== strpos( $raw_msg, '403' ) ) {
				wp_send_json_error( array(
					'message' => 'Permission denied (403). Your eBay token was issued without the required account scope. Go to Settings → Reconnect to re-authenticate, then try again.',
				) );
			}

			wp_send_json_error( array(
				'message' => 'Could not fetch policies: ' . $raw_msg . '. If this persists, try reconnecting to eBay via Settings.',
			) );
		}

		wp_send_json_success( array(
			'fulfillment' => is_array( $fulfillment ) ? $fulfillment : array(),
			'return'      => is_array( $return )      ? $return      : array(),
			'payment'     => is_array( $payment )     ? $payment     : array(),
		) );
	}

	/**
	 * AJAX: Return current export queue state for dashboard polling.
	 */
	public function ajax_export_status() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
		}
		wp_send_json_success( array(
			'state' => TCGiant_Sync_Exporter::get_export_state(),
		) );
	}

	/**
	 * AJAX: Browse eBay categories via the Taxonomy API.
	 * If parent_id is empty, returns root categories. Otherwise returns children.
	 */
	public function ajax_browse_categories() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
		}

		if ( ! TCGiant_Sync_OAuth::instance()->is_authenticated() ) {
			wp_send_json_error( array( 'message' => 'Not connected to eBay. Please connect first in Settings.' ) );
		}

		$parent_id = isset( $_POST['parent_id'] ) ? sanitize_text_field( wp_unslash( $_POST['parent_id'] ) ) : '';
		$tree      = isset( $_POST['tree'] ) ? sanitize_text_field( wp_unslash( $_POST['tree'] ) ) : '';
		$api = TCGiant_Sync_API::instance();

		// eBay Motors: Parts & Accessories (3.28.9), browsed in eBay Motors'
		// own tree from its Parts & Accessories down, for a shop on eBay US.
		if ( TCGiant_Sync_Motors::TREE === $tree ) {
			wp_send_json_success( array( 'categories' => self::browse_motors( $parent_id ) ) );
		}

		if ( empty( $parent_id ) ) {
			$result = $api->get_category_tree_root();
		} else {
			$result = $api->get_category_subtree( $parent_id );
		}

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		// At the top, for a shop on eBay US, the way into eBay Motors' Parts &
		// Accessories, which eBay keeps in a tree of its own.
		if ( empty( $parent_id ) && is_array( $result ) && TCGiant_Sync_Motors::applies( TCGiant_Sync_OAuth::instance()->get_settings()['marketplace'] ?? '' ) ) {
			$result[] = array(
				'id'   => TCGiant_Sync_Motors::PARTS,
				'name' => __( 'eBay Motors: Parts & Accessories', 'tcgiant-sync' ),
				'leaf' => false,
				'tree' => TCGiant_Sync_Motors::TREE,
			);
		}

		wp_send_json_success( array( 'categories' => $result ) );
	}

	/**
	 * The children of a category under eBay Motors' Parts & Accessories, in
	 * eBay Motors' tree (3.28.9), each marked with its tree and learnt as
	 * Parts & Accessories (TCGiant_Sync_Motors::learn()), so a push of one
	 * asks eBay nothing more to know it. Only from Parts & Accessories down:
	 * a parent not known to be under it lists nothing, and no vehicle
	 * category is offered.
	 *
	 * @param string $parent_id The category opened.
	 * @return array
	 */
	private static function browse_motors( $parent_id ) {
		$parent_id = TCGiant_Sync_Motors::clean_id( $parent_id );
		$known     = '' !== $parent_id ? TCGiant_Sync_Motors::record( $parent_id ) : null;
		if ( ! TCGiant_Sync_Motors::applies( TCGiant_Sync_OAuth::instance()->get_settings()['marketplace'] ?? '' )
			|| ( TCGiant_Sync_Motors::PARTS !== $parent_id && ! ( $known && TCGiant_Sync_Motors::BRANCH_PARTS === $known['b'] ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Only eBay Motors Parts & Accessories can be browsed here: open it from the top of the list.', 'tcgiant-sync' ) ) );
		}

		$result = TCGiant_Sync_API::instance()->get_category_children_in_tree( $parent_id, TCGiant_Sync_Motors::TREE );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		$learnt = array();
		foreach ( $result as $i => $category ) {
			$result[ $i ]['tree'] = TCGiant_Sync_Motors::TREE;
			$learnt[ (string) ( $category['id'] ?? '' ) ] = array( TCGiant_Sync_Motors::BRANCH_PARTS, $parent_id );
		}
		TCGiant_Sync_Motors::learn( $learnt );

		return $result;
	}

	/** The longest title Suggest Category asks eBay about, in characters (3.29.2). */
	const SUGGEST_TITLE_MAX = 300;

	/**
	 * The product's name as the eBay tab's Suggest Category button posts it
	 * (3.29.2): a JavaScript string literal, from wp_json_encode() with
	 * < > & ' and " written as \u escapes, so the name arrives exactly as
	 * it is and nothing in it can close the string or the script. It was
	 * esc_js() inside quotes, which wrote & and " as &amp; and &quot;: eBay
	 * was asked about "Pokemon &amp; Yu-Gi-Oh!".
	 *
	 * @param string $name The product's name.
	 * @return string A JavaScript string literal.
	 */
	public static function suggest_title_js( $name ) {
		$json = wp_json_encode( (string) $name, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

		return is_string( $json ) ? $json : '""';
	}

	/**
	 * The title Suggest Category asks eBay about, from what the page posted
	 * (unslashed) (3.29.2): the product's own words. Entities - an older
	 * page's esc_js(), or a name stored with &amp; - are read as the
	 * characters they stand for; tags, and a script's or style's contents,
	 * go, while a "<" that opens no tag ("<10 left") is kept, as
	 * sanitize_text_field() keeps it; control characters and runs of spaces
	 * become one space; invalid UTF-8 is nothing. Unlike
	 * sanitize_text_field(), "%" and what follows it are kept ("100%20pack",
	 * "100% Authentic"): get_suggested_categories() encodes them. At most
	 * SUGGEST_TITLE_MAX characters. Never shown back to the page.
	 *
	 * @param mixed $posted The posted title, unslashed.
	 * @return string
	 */
	public static function suggest_title( $posted ) {
		if ( ! is_scalar( $posted ) ) {
			return '';
		}

		$title = wp_specialchars_decode( wp_check_invalid_utf8( (string) $posted ), ENT_QUOTES );
		if ( false !== strpos( $title, '<' ) ) {
			$title = wp_specialchars_decode( wp_strip_all_tags( wp_pre_kses_less_than( $title ) ), ENT_QUOTES );
		}
		$title = trim( (string) preg_replace( '/[\x00-\x20\x7F]+/', ' ', $title ) );
		if ( mb_strlen( $title, 'UTF-8' ) > self::SUGGEST_TITLE_MAX ) {
			$title = rtrim( mb_substr( $title, 0, self::SUGGEST_TITLE_MAX, 'UTF-8' ) );
		}

		return $title;
	}

	/**
	 * AJAX: Suggest eBay categories based on a product title.
	 */
	public function ajax_suggest_category() {
		check_ajax_referer( 'tcgiant_sync_ajax' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
		}
		if ( ! TCGiant_Sync_OAuth::instance()->is_authenticated() ) {
			wp_send_json_error( array( 'message' => 'Not connected to eBay.' ) );
		}
		// The product's own title (3.29.2), never sanitize_text_field()'s:
		// that kept an older page's &amp; and deleted "%" with two hex digits.
		$title = isset( $_POST['title'] ) ? self::suggest_title( wp_unslash( $_POST['title'] ) ) : '';
		if ( empty( $title ) ) {
			wp_send_json_error( array( 'message' => 'No title provided.' ) );
		}
		$result = TCGiant_Sync_API::instance()->get_suggested_categories( $title );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		// And, for a shop on eBay US, eBay Motors' own suggestions (3.28.9):
		// its Parts & Accessories, by the ancestors eBay gives with each, named
		// as eBay Motors' and learnt so; never a vehicle category.
		if ( TCGiant_Sync_Motors::applies( TCGiant_Sync_OAuth::instance()->get_settings()['marketplace'] ?? '' ) ) {
			$motors = TCGiant_Sync_API::instance()->get_category_suggestions_in_tree( $title, TCGiant_Sync_Motors::TREE );
			$learnt = array();
			foreach ( is_wp_error( $motors ) ? array() : $motors as $s ) {
				$path   = TCGiant_Sync_Motors::motors_path( (string) $s['name'] );
				$branch = TCGiant_Sync_Motors::branch_of_ancestors( $s['ancestors'] );
				$branch = '' !== $branch ? $branch : TCGiant_Sync_Motors::branch_of_path( $path );
				if ( TCGiant_Sync_Motors::BRANCH_PARTS !== $branch ) {
					continue;
				}
				$learnt[ $s['id'] ] = array( $branch, (string) ( $s['ancestors'][0] ?? '' ) );
				$result[]           = array( 'id' => $s['id'], 'name' => $path, 'tree' => TCGiant_Sync_Motors::TREE );
				if ( count( $learnt ) >= 3 ) {
					break;
				}
			}
			TCGiant_Sync_Motors::learn( $learnt );
		}

		wp_send_json_success( array( 'suggestions' => $result ) );
	}

	/**
	 * Register "Push to eBay" as a WooCommerce bulk action.
	 *
	 * @param array $actions Existing bulk actions.
	 * @return array
	 */
	public function register_bulk_push_action( $actions ) {
		$actions['tcgiant_push_to_ebay']    = __( 'Push to eBay', 'tcgiant-sync' );
		$actions['tcgiant_set_fixed_gtc']   = __( 'eBay: set format to Fixed Price / GTC', 'tcgiant-sync' );
		$actions['tcgiant_set_auction_10']  = __( 'eBay: set format to Auction / 10 days', 'tcgiant-sync' );
		return $actions;
	}

	/**
	 * Listing formats offered as bulk actions.
	 *
	 * Sellers move the same stock between a 10-day auction and a 30-day GTC on a
	 * regular cycle, which meant editing every product by hand.
	 *
	 * @return array<string, array{type: string, duration: string, label: string}>
	 */
	private function bulk_listing_formats() {
		return array(
			'tcgiant_set_fixed_gtc'  => array(
				'type'     => 'FixedPriceItem',
				'duration' => 'GTC',
				'label'    => __( 'Fixed Price / GTC', 'tcgiant-sync' ),
			),
			'tcgiant_set_auction_10' => array(
				'type'     => 'Chinese',
				'duration' => 'Days_10',
				'label'    => __( 'Auction / 10 days', 'tcgiant-sync' ),
			),
		);
	}

	/**
	 * Handle the "Push to eBay" bulk action.
	 *
	 * @param string $redirect_to Redirect URL.
	 * @param string $action      Action name.
	 * @param int[]  $post_ids    Selected product IDs.
	 * @return string Modified redirect URL.
	 */
	public function handle_bulk_push_action( $redirect_to, $action, $post_ids ) {
		$formats = $this->bulk_listing_formats();

		if ( isset( $formats[ $action ] ) ) {
			$format  = $formats[ $action ];
			$changed = 0;

			foreach ( $post_ids as $post_id ) {
				$post_id = (int) $post_id;
				if ( ! current_user_can( 'edit_post', $post_id ) ) {
					continue;
				}
				update_post_meta( $post_id, '_ebay_export_listing_type', $format['type'] );
				update_post_meta( $post_id, '_ebay_export_listing_duration', $format['duration'] );
				$changed++;
			}

			return add_query_arg(
				array(
					'tcgiant_format_set'   => $changed,
					'tcgiant_format_label' => rawurlencode( $format['label'] ),
					'post_type'            => 'product',
				),
				$redirect_to
			);
		}

		if ( 'tcgiant_push_to_ebay' !== $action ) {
			return $redirect_to;
		}

		$exporter = TCGiant_Sync_Exporter::instance();
		$queued   = $exporter->bulk_push_products( $post_ids );

		return add_query_arg(
			array_merge(
				array(
					'tcgiant_pushed' => $queued,
					'post_type'      => 'product',
				),
				// What the day's cap on bulk pushes left out, when it left any,
				// and the waiting pushes this one replaced.
				self::bulk_cap_args( $exporter )
			),
			$redirect_to
		);
	}

	/**
	 * What the notice after a bulk push needs from the day's cap: the products
	 * it left out, and the waiting pushes the new one replaced. Nothing when
	 * neither, so the address is what it always was.
	 *
	 * @param TCGiant_Sync_Exporter $exporter The exporter that queued the push.
	 * @return array
	 */
	private static function bulk_cap_args( $exporter ) {
		$args = array();
		if ( $exporter->last_bulk_refused() > 0 ) {
			$args['tcgiant_not_pushed'] = $exporter->last_bulk_refused();
		}
		if ( $exporter->last_bulk_replaced() > 0 ) {
			$args['tcgiant_replaced'] = $exporter->last_bulk_replaced();
		}
		return $args;
	}

	/**
	 * The bulk actions that say whose values a listing's Updates send
	 * (3.29.1), by their name on the products list, in their words. The
	 * Listings screen offers the same three.
	 *
	 * @return array<string,string>
	 */
	public static function follow_action_labels() {
		return array(
			'tcgiant_follow_send'   => __( 'Send my shop defaults to eBay on Update', 'tcgiant-sync' ),
			'tcgiant_follow_keep'   => __( 'Keep each listing\'s own eBay values on Update', 'tcgiant-sync' ),
			'tcgiant_follow_origin' => __( 'Decide by who made the listing', 'tcgiant-sync' ),
		);
	}

	/**
	 * Those three on the products list (3.29.1), in a group of their own:
	 * WordPress draws an array of actions as an optgroup.
	 *
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public function register_follow_bulk_actions( $actions ) {
		$actions[ __( 'TCGiant Sync: what an Update sends eBay', 'tcgiant-sync' ) ] = self::follow_action_labels();
		return $actions;
	}

	/**
	 * Set the choice of the products chosen on the products list (3.29.1):
	 * at most FOLLOW_REQUEST_CAP changed a request. WordPress has checked the
	 * list's nonce before it runs a bulk action; it is checked again here,
	 * with the capability, so nothing else that applies this filter can set
	 * a choice. What it did is kept for the user's next page
	 * (FOLLOW_SAID), never put in the address. Nothing is sent to eBay.
	 *
	 * @param string $redirect_to Redirect URL.
	 * @param string $action      Action name.
	 * @param int[]  $post_ids    Products chosen.
	 * @return string
	 */
	public function handle_follow_bulk_action( $redirect_to, $action, $post_ids ) {
		if ( ! isset( self::FOLLOW_ACTIONS[ (string) $action ] ) ) {
			return $redirect_to;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'bulk-posts' ) || ! current_user_can( 'edit_products' ) ) {
			return $redirect_to;
		}

		$choice = self::FOLLOW_ACTIONS[ (string) $action ];
		$counts = self::apply_follow_choice( (array) $post_ids, $choice, self::FOLLOW_REQUEST_CAP );
		set_transient( self::FOLLOW_SAID . get_current_user_id(), array( 'choice' => $choice ) + $counts, 5 * MINUTE_IN_SECONDS );

		return $redirect_to;
	}

	/**
	 * What the products list's bulk action did (3.29.1), with its counts, on
	 * the products list: from the user's own record of it (FOLLOW_SAID), once.
	 */
	public function follow_bulk_notice() {
		if ( ! current_user_can( 'edit_products' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'edit-product' !== $screen->id ) {
			return;
		}
		// None kept, or not a record of the action's: no choice, so no notice.
		$said   = get_transient( self::FOLLOW_SAID . get_current_user_id() );
		$said   = is_array( $said ) ? $said : array();
		$choice = (string) ( $said['choice'] ?? '' );
		$counts = array();
		foreach ( array( 'changed', 'same', 'unlinked', 'denied', 'left' ) as $key ) {
			$counts[ $key ] = absint( $said[ $key ] ?? 0 );
		}
		$n = $counts['changed'];
		if ( 'send' === $choice ) {
			/* translators: %d: number of products */
			$lines = array( sprintf( _n( '%d product now sends your shop defaults to eBay at its next Update.', '%d products now send your shop defaults to eBay at their next Update.', $n, 'tcgiant-sync' ), $n ) );
		} elseif ( 'keep' === $choice ) {
			/* translators: %d: number of products */
			$lines = array( sprintf( _n( '%d product now keeps its listing\'s own values on eBay at its next Update.', '%d products now keep their listing\'s own values on eBay at their next Update.', $n, 'tcgiant-sync' ), $n ) );
		} elseif ( 'origin' === $choice ) {
			/* translators: %d: number of products */
			$lines = array( sprintf( _n( '%d product now goes by who made its listing.', '%d products now go by who made their listing.', $n, 'tcgiant-sync' ), $n ) );
		} else {
			return;
		}
		// Shown once.
		delete_transient( self::FOLLOW_SAID . get_current_user_id() );
		if ( $counts['same'] > 0 ) {
			/* translators: %d: number of products */
			$lines[] = sprintf( _n( '%d already did.', '%d already did.', $counts['same'], 'tcgiant-sync' ), $counts['same'] );
		}
		if ( $counts['unlinked'] > 0 ) {
			/* translators: %d: number of products */
			$lines[] = sprintf( _n( '%d has no eBay listing, so there is nothing to choose for it.', '%d have no eBay listing, so there is nothing to choose for them.', $counts['unlinked'], 'tcgiant-sync' ), $counts['unlinked'] );
		}
		if ( $counts['denied'] > 0 ) {
			/* translators: %d: number of products */
			$lines[] = sprintf( _n( '%d was not changed: you cannot edit it.', '%d were not changed: you cannot edit them.', $counts['denied'], 'tcgiant-sync' ), $counts['denied'] );
		}
		if ( $counts['left'] > 0 ) {
			$lines[] = sprintf(
				/* translators: 1: number of products, 2: how many are changed at a time */
				_n( '%1$d was not looked at: at most %2$s products are changed at a time here. Select it again, or use TCGiant Sync, Listings, which works through any number.', '%1$d were not looked at: at most %2$s products are changed at a time here. Select them again, or use TCGiant Sync, Listings, which works through any number.', $counts['left'], 'tcgiant-sync' ),
				$counts['left'],
				number_format_i18n( self::FOLLOW_REQUEST_CAP )
			);
		}
		$lines[] = __( 'Nothing has been sent to eBay: each listing gets it at its next Update.', 'tcgiant-sync' );

		echo '<div class="notice ' . ( $counts['left'] > 0 || $counts['denied'] > 0 ? 'notice-warning' : 'notice-success' ) . ' is-dismissible"><p>' . esc_html( implode( ' ', $lines ) ) . '</p></div>';
	}

	/**
	 * Transient, per user, that keeps what the products list's "Send stock
	 * to eBay" did for the notice after it (3.40.0), for five minutes, and
	 * is shown once: as FOLLOW_SAID, the counts never travel in the address.
	 */
	const SEND_STOCK_SAID = 'tcgiant_sync_send_stock_said_';

	/**
	 * "Send stock to eBay" on the products list (3.40.0), in a group of its
	 * own whose label says what it costs before it is chosen.
	 *
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public function register_send_stock_bulk_action( $actions ) {
		$actions[ __( 'TCGiant Sync: about one eBay call a listing', 'tcgiant-sync' ) ] = array(
			'tcgiant_send_stock' => __( 'Send stock to eBay', 'tcgiant-sync' ),
		);
		return $actions;
	}

	/**
	 * Send the stock of the products chosen on the products list to their
	 * eBay listings (3.40.0): TCGiant_Sync_Inventory::send_stock_to_ebay(),
	 * which only queues the pushes a stock change of each would. WordPress
	 * has checked the list's nonce before it runs a bulk action; it is
	 * checked again here, with the capability, as handle_follow_bulk_action()
	 * does. What it did is logged once and kept for the user's next page
	 * (SEND_STOCK_SAID), never put in the address.
	 *
	 * @param string $redirect_to Redirect URL.
	 * @param string $action      Action name.
	 * @param int[]  $post_ids    Products chosen.
	 * @return string
	 */
	public function handle_send_stock_bulk_action( $redirect_to, $action, $post_ids ) {
		if ( 'tcgiant_send_stock' !== (string) $action ) {
			return $redirect_to;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'bulk-posts' ) || ! current_user_can( 'edit_products' ) ) {
			return $redirect_to;
		}

		$said = TCGiant_Sync_Inventory::send_stock_to_ebay( (array) $post_ids );
		TCGiant_Sync_Inventory::log_send_stock( $said, 'products list', get_current_user_id() );
		set_transient( self::SEND_STOCK_SAID . get_current_user_id(), $said, 5 * MINUTE_IN_SECONDS );

		return $redirect_to;
	}

	/**
	 * What the products list's "Send stock to eBay" did (3.40.0), on the
	 * products list: from the user's own record of it (SEND_STOCK_SAID),
	 * once.
	 */
	public function send_stock_notice() {
		if ( ! current_user_can( 'edit_products' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'edit-product' !== $screen->id ) {
			return;
		}
		$said = get_transient( self::SEND_STOCK_SAID . get_current_user_id() );
		if ( ! is_array( $said ) ) {
			return;
		}
		// Shown once.
		delete_transient( self::SEND_STOCK_SAID . get_current_user_id() );

		$said    = TCGiant_Sync_Inventory::merge_send_stock( null, $said );
		$warning = TCGiant_Sync_Inventory::send_stock_warns( $said );

		echo '<div class="notice ' . ( $warning ? 'notice-warning' : 'notice-success' ) . ' is-dismissible"><p>' . esc_html( implode( ' ', TCGiant_Sync_Inventory::send_stock_lines( $said ) ) ) . '</p></div>';
	}

	/**
	 * What "Send stock to eBay" costs (3.40.0), said before it runs: on the
	 * Listings page, beside Apply and in its confirm. Short (fix round 1):
	 * about one call a listing; at 0 the push reads eBay first, and ends a
	 * listing only where eBay still shows stock.
	 *
	 * @return string
	 */
	public static function send_stock_cost_words() {
		return __( 'Sends each listing the stock WooCommerce has now, in the background, as a stock change would: about one eBay call a listing. At 0, eBay is read first: a listing eBay already shows at 0 is left alone; otherwise, with auto-end on, it is ended.', 'tcgiant-sync' );
	}

	/**
	 * Transient, per user, that keeps what a Stock Review row's "Send stock
	 * to eBay" did, for the notice at the list after it (3.42.0): a sibling
	 * of SEND_STOCK_SAID, kept five minutes and shown once, on Stock Review
	 * only.
	 */
	const SEND_STOCK_ROW_SAID = 'tcgiant_sync_send_stock_row_said_';

	/**
	 * "Send stock to eBay" on a row of Stock Review's list of stock pushes
	 * eBay refused (3.42.0): the row's product, sent as the products list's
	 * action sends it - TCGiant_Sync_Inventory::send_stock_to_ebay(), which
	 * only queues the push a stock change of it would, every rule of it
	 * unchanged, edit_post for the product among them. The row's own nonce,
	 * for its product and listing, and edit_products are checked first.
	 *
	 * Fix round 1: only a row the push would end -
	 * TCGiant_Sync_Inventory::row_push_target(), as the view asks it: the
	 * product there, on eBay, and its push going to that product and that
	 * row's listing. Any other (moved to another listing, unlinked, its
	 * stock kept by its variable product now, deleted or in the trash) is
	 * refused, in the notice and the log, with nothing queued; a product
	 * not there never reaches the action, whose edit_post WordPress refuses
	 * for a post that is not there.
	 *
	 * What it did is logged once; the product is marked as sent again while
	 * a push of it waits (note_sent_again()); and it is kept for the notice
	 * at the list (SEND_STOCK_ROW_SAID), never put in the address.
	 *
	 * @return void
	 */
	public function handle_send_stock_one() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked next, by its own nonce for this product and listing.
		$product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
		$item_id    = isset( $_POST['item_id'] ) && is_scalar( $_POST['item_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['item_id'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		check_admin_referer( 'tcgiant_send_stock_one_' . $product_id . '_' . $item_id );
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ), '', array( 'response' => 403 ) );
		}

		$check = TCGiant_Sync_Inventory::row_push_target( array( 'product_id' => $product_id, 'item_id' => $item_id ) );
		if ( '' !== $check['why'] ) {
			$words = TCGiant_Sync_Inventory::row_push_words( $check );
			/* translators: 1: product ID, 2: why */
			$said = array( 'row' => sprintf( __( 'Send stock to eBay: nothing was queued for #%1$d. %2$s', 'tcgiant-sync' ), $product_id, $words ) );
			// The log in English, by the refusal's code (fix round 2).
			$why = $check['why'];
			if ( 'moved' === $why ) {
				$why .= ' (it follows eBay listing ' . $check['item'] . ' now)';
			} elseif ( 'held' === $why ) {
				$why .= ' (its stock is kept by WC #' . $check['holder'] . ')';
			}
			TCGiant_Sync_Logger::log( sprintf( 'Send stock to eBay (Stock Review, user #%d): nothing queued for WC #%d, its row naming eBay listing %s - %s.', get_current_user_id(), $product_id, '' !== $item_id ? $item_id : '(none)', $why ) );
		} else {
			$said = TCGiant_Sync_Inventory::send_stock_to_ebay( array( $product_id ) );
			TCGiant_Sync_Inventory::note_sent_again( $product_id, $said, time() );
			TCGiant_Sync_Inventory::log_send_stock( $said, 'Stock Review', get_current_user_id() );
		}
		set_transient( self::SEND_STOCK_ROW_SAID . get_current_user_id(), $said, 5 * MINUTE_IN_SECONDS );

		wp_safe_redirect( admin_url( 'admin.php?page=tcgiant-stock-review' ) . '#tc-push-failures' );
		exit;
	}

	/**
	 * What a Stock Review row's "Send stock to eBay" did (3.42.0), for the
	 * notice at the list: from the user's own record of it
	 * (SEND_STOCK_ROW_SAID), once, and only for a user who can send it.
	 * A row refused (fix round 1) keeps its one sentence, as 'row'.
	 *
	 * @return array|null Its lists, or array( 'row' => words ), or null
	 *                    when there is none.
	 */
	public function take_send_stock_row_said() {
		if ( ! current_user_can( 'edit_products' ) ) {
			return null;
		}
		$said = get_transient( self::SEND_STOCK_ROW_SAID . get_current_user_id() );
		if ( ! is_array( $said ) ) {
			return null;
		}
		// Shown once.
		delete_transient( self::SEND_STOCK_ROW_SAID . get_current_user_id() );

		if ( isset( $said['row'] ) ) {
			return array( 'row' => (string) $said['row'] );
		}
		return TCGiant_Sync_Inventory::merge_send_stock( null, $said );
	}

	/**
	 * Once 3.28.8's pass has judged who made each listing linked before it,
	 * and its counts are known, say on TCGiant Sync's pages how many products
	 * judged imported have a push of the shop's on record and no choice of
	 * their own (3.29.1): their Updates keep eBay's values, and some may be
	 * listings the shop pushed and Updated since. Points to the Listings
	 * screen's filter for exactly those and to the two bulk actions; goes
	 * when none is left, or when dismissed, for good.
	 */
	public function origin_upgrade_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || false === strpos( (string) $screen->id, 'tcgiant' ) ) {
			return;
		}
		$count = TCGiant_Sync_Ebay_Live::pushed_imported_count();
		if ( $count < 1 ) {
			return;
		}

		$state   = get_option( TCGiant_Sync_Ebay_Live::SWEEP_OPTION, array() );
		$state   = is_array( $state ) ? $state : array();
		$review  = add_query_arg( 'listing_origin', 'import_pushed_open', admin_url( 'admin.php?page=tcgiant-listings' ) );
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=tcgiant_dismiss_origin_notice' ), 'tcgiant_dismiss_origin_notice' );
		$filter  = TCGiant_Sync_Ebay_Live::filter_options()['import_pushed_open'];
		$labels  = self::follow_action_labels();
		?>
		<div class="notice notice-warning" id="tc-origin-notice">
			<p>
				<strong>
					<?php
					/* translators: %d: number of products */
					echo esc_html( sprintf( _n( 'TCGiant Sync - %d product judged imported from eBay was pushed from here before, and nothing is chosen for it', 'TCGiant Sync - %d products judged imported from eBay were pushed from here before, and nothing is chosen for them', $count, 'tcgiant-sync' ), $count ) );
					?>
				</strong><br>
				<?php
				echo esc_html( sprintf(
					/* translators: 1: products judged imported, 2: judged pushed, 3: not known yet */
					__( 'Since 3.28.8, an Update of a listing imported from eBay leaves its category, condition, business policies, location and format as they are on eBay. At that update, TCGiant Sync judged who made each listing linked before it from what this site holds: %1$d imported from eBay, %2$d pushed from here, %3$d not known yet. These products count as imported, but a push from here is on record for each, and no choice has been made for them: their Updates keep eBay\'s values and send none of your shop defaults. Some may be listings you pushed from here and Updated since.', 'tcgiant-sync' ),
					(int) ( $state['import'] ?? 0 ),
					(int) ( $state['push'] ?? 0 ),
					(int) ( $state['unknown'] ?? 0 )
				) );
				?>
			</p>
			<p>
				<?php
				echo esc_html( sprintf(
					/* translators: 1: the Listings filter's choice, 2 and 3: the bulk actions' names */
					__( 'To see them, open Listings and filter by "%1$s". Tick the ones you pushed and choose the bulk action "%2$s", and the rest "%3$s". Each one you choose for leaves this count, and this notice goes when none is left. Nothing is sent to eBay until each one\'s next Update.', 'tcgiant-sync' ),
					$filter,
					$labels['tcgiant_follow_send'],
					$labels['tcgiant_follow_keep']
				) );
				?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $review ); ?>"><?php esc_html_e( 'See them in Listings', 'tcgiant-sync' ); ?></a>
				<a href="<?php echo esc_url( $dismiss ); ?>" style="margin-left:8px;"><?php esc_html_e( 'Do not show this again', 'tcgiant-sync' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Put the notice after 3.28.8's pass away for good (3.29.1).
	 */
	public function handle_dismiss_origin_notice() {
		check_admin_referer( 'tcgiant_dismiss_origin_notice' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		TCGiant_Sync_Ebay_Live::dismiss_notice();

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=tcgiant-sync' ) );
		exit;
	}

	/**
	 * Display admin notice after bulk push is queued.
	 */
	public function bulk_push_admin_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_REQUEST['tcgiant_format_set'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$count = (int) $_REQUEST['tcgiant_format_set'];
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$label = isset( $_REQUEST['tcgiant_format_label'] )
				? sanitize_text_field( rawurldecode( wp_unslash( $_REQUEST['tcgiant_format_label'] ) ) )
				: '';

			echo '<div class="notice notice-success is-dismissible"><p>';
			printf(
				/* translators: 1: number of products, 2: listing format name */
				esc_html( _n( '%1$d product set to %2$s.', '%1$d products set to %2$s.', $count, 'tcgiant-sync' ) ),
				(int) $count,
				esc_html( $label )
			);
			echo ' ';
			esc_html_e( 'Nothing has been sent to eBay yet. eBay cannot change the format of a listing that is live, so any of these already listed must be ended first: TCGiant Sync → Listings, tick them and choose End Listing. Then select the products again here and choose "Push to eBay" — each ended listing is replaced by a new one in the format you have just set.', 'tcgiant-sync' );
			echo '</p></div>';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		// Nothing queued on a copy: say why, not "0 products queued".
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_REQUEST['tcgiant_pushed'] ) && 0 === (int) $_REQUEST['tcgiant_pushed'] ) {
			$blocked = TCGiant_Sync_Environment::write_block();
			if ( $blocked ) {
				echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $blocked->get_error_message() ) . '</p></div>';
				return;
			}
		}

		if ( ! isset( $_REQUEST['tcgiant_pushed'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$count = (int) $_REQUEST['tcgiant_pushed'];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$left_out = isset( $_REQUEST['tcgiant_not_pushed'] ) ? (int) $_REQUEST['tcgiant_not_pushed'] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$replaced = isset( $_REQUEST['tcgiant_replaced'] ) ? (int) $_REQUEST['tcgiant_replaced'] : 0;
		echo '<div class="notice ' . ( $left_out > 0 ? 'notice-warning' : 'notice-success' ) . ' is-dismissible"><p>';
		printf(
			/* translators: %d: number of products queued */
			esc_html( _n( '%d product queued for push to eBay.', '%d products queued for push to eBay.', $count, 'tcgiant-sync' ) ),
			(int) $count
		);
		if ( $left_out > 0 ) {
			echo ' ';
			printf(
				/* translators: 1: number of products not queued, 2: the daily limit */
				esc_html( _n( '%1$d was not: this site\'s limit of %2$s bulk pushes a day has been reached. The limit resets tomorrow (midnight UTC), when you can push the rest; it is set in Listing Templates, Template settings.', '%1$d were not: this site\'s limit of %2$s bulk pushes a day has been reached. The limit resets tomorrow (midnight UTC), when you can push the rest; it is set in Listing Templates, Template settings.', $left_out, 'tcgiant-sync' ) ),
				(int) $left_out,
				esc_html( number_format_i18n( TCGiant_Sync_Exporter::bulk_push_cap() ) )
			);
		}
		if ( $replaced > 0 ) {
			echo ' ';
			printf(
				/* translators: %d: number of pushes */
				esc_html( _n( '%d push still waiting from your last bulk push was replaced by this one, and no longer counts towards today\'s limit.', '%d pushes still waiting from your last bulk push were replaced by this one, and no longer count towards today\'s limit.', $replaced, 'tcgiant-sync' ) ),
				(int) $replaced
			);
		}
		echo ' <a href="' . esc_url( admin_url( 'admin.php?page=tcgiant-sync' ) ) . '">' . esc_html__( 'View progress →', 'tcgiant-sync' ) . '</a></p></div>';
	}

	/**
	 * Offer to re-push coin listings that went to eBay before the category fix.
	 *
	 * Fixing the code only changed what future pushes send. Listings already on
	 * eBay stayed as they were, missing their grading descriptors and coin item
	 * specifics, and nothing about them looks wrong from inside WooCommerce —
	 * which is exactly why nobody reports it.
	 *
	 * The notice clears itself once those listings have been pushed again,
	 * because the push records the version that sent it.
	 */
	/**
	 * Warn when products whose eBay listing has ended still show stock.
	 *
	 * Worth interrupting for, because the failure is silent and it is the shape
	 * overselling takes: the item is sold, the listing is gone, and the shop is
	 * still offering it. Nothing else surfaces this — an ended listing is never
	 * imported again, so the ordinary sync cannot notice.
	 */
	/**
	 * Say so when a connection attempt came back refused.
	 *
	 * Without this the browser returns from eBay to a page that looks exactly
	 * as it did before, which reads as the button having done nothing at all.
	 */
	public function connect_failed_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$failure = get_transient( 'tcgiant_connect_error' );
		if ( empty( $failure ) || ! is_array( $failure ) ) {
			return;
		}

		delete_transient( 'tcgiant_connect_error' );
		?>
		<div class="notice notice-error">
			<p>
				<strong><?php esc_html_e( 'TCGiant Sync — connecting to eBay did not complete', 'tcgiant-sync' ); ?></strong><br>
				<?php
				printf(
					/* translators: %s: the reason eBay gave */
					esc_html__( 'eBay sent you back without completing the connection. Reason given: %s', 'tcgiant-sync' ),
					'<code>' . esc_html( $failure['error'] ) . '</code>'
				);
				?>
				<?php if ( ! empty( $failure['description'] ) ) : ?>
					<br><?php echo esc_html( $failure['description'] ); ?>
				<?php endif; ?>
			</p>
			<p><?php esc_html_e( 'If you did not cancel it yourself, try again — and if it keeps happening, run the connection test on the Settings page and send us what it says.', 'tcgiant-sync' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Listings on more than one eBay site, and what "Import listings from" does.
	 *
	 * Two notices, on the plugin's own pages only:
	 * - while every site is imported, a shop seen selling on two or more is told
	 *   the setting exists - once, until it dismisses it or a new site appears.
	 *   Nothing else would ever tell it: the products simply arrive;
	 * - while only the Primary eBay Marketplace is imported, a full sync that
	 *   found nothing on it says the marketplace looks wrong, since nothing new
	 *   is being imported at all. That one stays until the shop changes either
	 *   setting or a full sync finds listings on the marketplace.
	 */
	public function other_sites_notice() {
		$screen = get_current_screen();
		if ( ! $screen || false === strpos( (string) $screen->id, 'tcgiant' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings_url = admin_url( 'admin.php?page=tcgiant-settings' );
		$mismatch     = TCGiant_Sync_Sites::mismatch();

		if ( null !== $mismatch ) {
			?>
			<div class="notice notice-error">
				<p>
					<strong><?php esc_html_e( 'TCGiant Sync — no listings on your Primary eBay Marketplace', 'tcgiant-sync' ); ?></strong><br>
					<?php
					printf(
						/* translators: 1: the shop's eBay site, e.g. "eBay United States", 2: the sites found, e.g. "eBay Germany, eBay United Kingdom" */
						esc_html__( 'The last full sync found no listings on %1$s, your Primary eBay Marketplace, so nothing new was imported. Your listings are on %2$s. Change Primary eBay Marketplace, or set Import listings from to All eBay sites, in Settings.', 'tcgiant-sync' ),
						esc_html( TCGiant_Sync_Sites::primary_label() ),
						esc_html( implode( ', ', array_map( 'strval', (array) ( $mismatch['sites'] ?? array() ) ) ) )
					);
					?>
				</p>
				<p><a href="<?php echo esc_url( $settings_url ); ?>" class="button button-primary"><?php esc_html_e( 'Settings', 'tcgiant-sync' ); ?></a></p>
			</div>
			<?php
			return;
		}

		if ( TCGiant_Sync_Sites::primary_only() ) {
			return;
		}

		$sites = TCGiant_Sync_Sites::seen_labels();
		if ( count( $sites ) < 2 || TCGiant_Sync_Sites::notice_dismissed( $sites ) ) {
			return;
		}

		$dismiss_url = wp_nonce_url( admin_url( 'admin-post.php?action=tcgiant_dismiss_sites_notice' ), 'tcgiant_dismiss_sites_notice' );
		?>
		<div class="notice notice-info">
			<p>
				<strong><?php esc_html_e( 'TCGiant Sync — listings on more than one eBay site', 'tcgiant-sync' ); ?></strong><br>
				<?php
				printf(
					/* translators: %s: the eBay sites seen, e.g. "eBay Germany, eBay United States" */
					esc_html__( 'Your eBay account has listings on more than one eBay site (%s). All eBay sites are imported. To import only one site\'s listings, go to TCGiant Sync, Settings, Import listings from.', 'tcgiant-sync' ),
					esc_html( implode( ', ', $sites ) )
				);
				?>
			</p>
			<p>
				<a href="<?php echo esc_url( $settings_url ); ?>" class="button"><?php esc_html_e( 'Settings', 'tcgiant-sync' ); ?></a>
				<a href="<?php echo esc_url( $dismiss_url ); ?>" style="margin-left:8px;"><?php esc_html_e( 'Do not show this again', 'tcgiant-sync' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * The "more than one eBay site" notice's dismiss link.
	 */
	public function handle_dismiss_sites_notice() {
		check_admin_referer( 'tcgiant_dismiss_sites_notice' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		TCGiant_Sync_Sites::dismiss_notice();

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=tcgiant-sync' ) );
		exit;
	}

	/**
	 * The delta has fallen a day behind, or had to step over listings.
	 *
	 * Two shops ran for days with a sync that restarted the same window every
	 * hour while every screen looked normal; one of them removed sold items by
	 * hand the whole time. Both of these are things the shop needs to know.
	 */
	public function sync_health_notice() {
		$screen = get_current_screen();
		if ( ! $screen || ( ! in_array( $screen->id, array( 'edit-product', 'product' ), true ) && false === strpos( $screen->id, 'tcgiant' ) ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$held   = TCGiant_Sync_Importer::held_back_listings();
		$behind = TCGiant_Sync_Importer::delta_behind_seconds();
		$late   = $behind > TCGiant_Sync_Importer::delta_behind_threshold();

		if ( ! $late && empty( $held ) ) {
			return;
		}

		// A sync working through a backlog - after an update, say - is not a
		// broken one, and said so in the same red as one that had stopped.
		$catch_up = $late ? TCGiant_Sync_Importer::delta_catch_up() : null;

		// The death of the job that brings eBay's changes in - the delta, or a
		// full sync while one runs - not of whichever job died last. A photo
		// download dying on one product was being given as the reason.
		$state = TCGiant_Sync_Importer::get_sync_state();
		$job   = 'full' === ( $state['sync_mode'] ?? '' ) ? 'Full sync scan' : TCGiant_Sync_Importer::DELTA_JOB;
		$crash = TCGiant_Sync_Runtime::last_crash( $job );
		$crash = null !== $crash && ( time() - (int) $crash['at'] ) < DAY_IN_SECONDS ? (string) $crash['message'] : '';

		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$up_to  = wp_date( $format, time() - $behind );
		$ago    = human_time_diff( time() - $behind, time() );
		?>
		<div class="notice <?php echo null !== $catch_up ? 'notice-warning' : 'notice-error'; ?>">
			<?php if ( $late && null !== $catch_up ) : ?>
				<p>
					<strong><?php esc_html_e( 'TCGiant Sync — catching up with eBay', 'tcgiant-sync' ); ?></strong><br>
					<?php
					printf(
						/* translators: 1: date and time, 2: how long ago, e.g. "3 days" */
						esc_html__( 'Your shop has eBay\'s changes up to %1$s (%2$s ago), and the sync is working through the ones since then now. Sales, ended listings and new listings arrive as it reaches them.', 'tcgiant-sync' ),
						esc_html( $up_to ),
						esc_html( $ago )
					);
					?>
				</p>
				<?php if ( $catch_up['total'] > 0 ) : ?>
					<p>
						<?php
						printf(
							/* translators: 1: date and time, 2: listings done, 3: listings in all */
							esc_html__( 'Now on the changes from %1$s: %2$s of %3$s listings done.', 'tcgiant-sync' ),
							esc_html( wp_date( $format, (int) strtotime( $catch_up['from'] ) ) ),
							esc_html( number_format_i18n( $catch_up['done'] ) ),
							esc_html( number_format_i18n( $catch_up['total'] ) )
						);
						?>
					</p>
				<?php endif; ?>
				<?php if ( '' !== $catch_up['paused_for'] ) : ?>
					<p>
						<?php
						printf(
							/* translators: 1: eBay's or the connection's error, 2: time */
							esc_html__( 'Paused, because eBay could not be read just now (%1$s). It tries again by itself at %2$s.', 'tcgiant-sync' ),
							esc_html( $catch_up['paused_for'] ),
							esc_html( wp_date( get_option( 'time_format' ), $catch_up['paused_until'] ) )
						);
						?>
					</p>
				<?php endif; ?>
			<?php elseif ( $late ) : ?>
				<p>
					<strong><?php esc_html_e( 'TCGiant Sync — eBay changes are not reaching your shop', 'tcgiant-sync' ); ?></strong><br>
					<?php
					printf(
						/* translators: 1: date and time, 2: how long ago, e.g. "3 days" */
						esc_html__( 'Your shop has eBay\'s changes up to %1$s (%2$s ago). Sales, ended listings and new listings since then have not been applied.', 'tcgiant-sync' ),
						esc_html( $up_to ),
						esc_html( $ago )
					);
					?>
				</p>
				<?php
				// Only a pause that can be why it is red: running out of calls
				// never turns it red by itself.
				if ( '' !== (string) ( $state['delta_paused_for'] ?? '' ) && 'delta' === ( $state['sync_mode'] ?? '' )
					&& 'out_of_calls' !== ( $state['delta_paused_code'] ?? '' ) ) :
					?>
					<p>
						<?php
						printf(
							/* translators: %s: eBay's or the connection's error */
							esc_html__( 'It keeps pausing because eBay cannot be read (%s).', 'tcgiant-sync' ),
							esc_html( (string) $state['delta_paused_for'] )
						);
						?>
						<?php if ( 'no_token' === ( $state['delta_paused_code'] ?? '' ) ) : ?>
							<?php
							printf(
								/* translators: %s: link to the Settings page */
								esc_html__( 'eBay is not accepting this shop\'s connection. If this goes on, reconnect your eBay account on the %s page.', 'tcgiant-sync' ),
								'<a href="' . esc_url( admin_url( 'admin.php?page=tcgiant-settings' ) ) . '">' . esc_html__( 'Settings', 'tcgiant-sync' ) . '</a>'
							);
							?>
						<?php endif; ?>
					</p>
				<?php endif; ?>
				<?php if ( '' !== $crash ) : ?>
					<p><?php esc_html_e( 'The last run was stopped by the server:', 'tcgiant-sync' ); ?> <code><?php echo esc_html( $crash ); ?></code></p>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( ! empty( $held ) ) : ?>
				<?php
				// The listings the sync moved past, and the stock checks after
				// an eBay sale that gave up (3.28.0), said apart: a check that
				// gave up is not queued for anything - including the check of
				// a listing the sync moved past, which then gave up too.
				$gave_up = count( array_filter( $held, function ( $entry ) {
					return TCGiant_Sync_Importer::is_check_reason( $entry['why'] ?? '' )
						|| TCGiant_Sync_Importer::is_check_reason( $entry['check'] ?? '' );
				} ) );
				$moved   = count( $held ) - $gave_up;
				?>
				<p>
					<strong><?php esc_html_e( 'TCGiant Sync — listings to check by hand', 'tcgiant-sync' ); ?></strong>
					<?php if ( $moved > 0 ) : ?>
						<br>
						<?php
						printf(
							/* translators: %d: number of listings */
							esc_html( _n(
								'%d eBay listing could not be imported, so the sync moved past it. It was queued for a stock check of its own, but its other details may be out of date; the Activity Log says how the check went.',
								'%d eBay listings could not be imported, so the sync moved past them. Each was queued for a stock check of its own, but their other details may be out of date; the Activity Log says how each check went.',
								$moved,
								'tcgiant-sync'
							) ),
							(int) $moved
						);
						?>
					<?php endif; ?>
					<?php if ( $gave_up > 0 ) : ?>
						<br>
						<?php
						printf(
							/* translators: %d: number of listings */
							esc_html( _n(
								'%d stock check after an eBay sale could not reach eBay, so its stock here is unchanged; check it on Stock Review.',
								'%d stock checks after an eBay sale could not reach eBay, so their stock here is unchanged; check them on Stock Review.',
								$gave_up,
								'tcgiant-sync'
							) ),
							(int) $gave_up
						);
						?>
					<?php endif; ?>
				</p>
			<?php endif; ?>
			<p>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=tcgiant-stock-review' ) ); ?>" class="button"><?php esc_html_e( 'Stock Review', 'tcgiant-sync' ); ?></a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=tcgiant-logs' ) ); ?>" class="button"><?php esc_html_e( 'Activity Log', 'tcgiant-sync' ); ?></a>
			</p>
		</div>
		<?php
	}

	public function unsettled_stock_notice() {
		$screen = get_current_screen();
		if ( ! $screen || ( ! in_array( $screen->id, array( 'edit-product', 'product' ), true ) && false === strpos( $screen->id, 'tcgiant' ) ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// The Stock Review page lists these itself; saying it twice on the same
		// screen is noise.
		if ( isset( $_GET['page'] ) && 'tcgiant-stock-review' === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		// Cached: this runs on every admin page load on those screens.
		$count = get_transient( 'tcgiant_unsettled_stock_count' );
		if ( false === $count ) {
			$count = TCGiant_Sync_Inventory::count_unsettled_ended_products();
			set_transient( 'tcgiant_unsettled_stock_count', $count, 15 * MINUTE_IN_SECONDS );
		}

		if ( $count < 1 ) {
			return;
		}
		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'TCGiant Sync — stock may be overstated', 'tcgiant-sync' ); ?></strong><br>
				<?php
				printf(
					/* translators: %d: number of products */
					esc_html( _n(
						'%d product is still showing stock although its eBay listing has ended. If it sold, your shop is offering something you no longer have.',
						'%d products are still showing stock although their eBay listings have ended. If they sold, your shop is offering items you no longer have.',
						$count,
						'tcgiant-sync'
					) ),
					(int) $count
				);
				?>
			</p>
			<p>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=tcgiant-stock-review' ) ); ?>" class="button button-primary">
					<?php esc_html_e( 'Review and settle from eBay', 'tcgiant-sync' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	public function stale_coin_listings_notice() {
		$screen = get_current_screen();
		if ( ! $screen || ( ! in_array( $screen->id, array( 'edit-product', 'product' ), true ) && false === strpos( $screen->id, 'tcgiant' ) ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Cached: this runs on every admin page load on those screens.
		//
		// Only the listings that still say pushed. The finder also returns one
		// queued, under way, or whose push did not finish, for the button,
		// which sends again any an earlier press queued - but counted here,
		// they brought the banner straight back after a press, with the same
		// count, inviting another; and one whose push did not finish, which the
		// button leaves out, kept it up for good. That one has its own notice.
		$count = get_transient( 'tcgiant_stale_coin_count' );
		if ( false === $count ) {
			$count = 0;
			foreach ( TCGiant_Sync_Exporter::find_coin_listings_needing_refresh() as $product_id ) {
				if ( 'pushed' === (string) get_post_meta( $product_id, '_ebay_export_status', true ) ) {
					$count++;
				}
			}
			set_transient( 'tcgiant_stale_coin_count', $count, 15 * MINUTE_IN_SECONDS );
		}

		if ( $count < 1 ) {
			return;
		}

		$confirm = esc_js( __( 'This will send these listings to eBay again with their coin details. Continue?', 'tcgiant-sync' ) );
		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'TCGiant Sync — coin listings need updating on eBay', 'tcgiant-sync' ); ?></strong><br>
				<?php
				printf(
					/* translators: %d: number of listings */
					esc_html( _n(
						'%d listing was sent to eBay before the plugin recognised its category as a coin category, so it is missing its grading details, Certification, Grade, Year and Circulated/Uncirculated. Sending it again adds them.',
						'%d listings were sent to eBay before the plugin recognised their categories as coin categories, so they are missing their grading details, Certification, Grade, Year and Circulated/Uncirculated. Sending them again adds them.',
						$count,
						'tcgiant-sync'
					) ),
					(int) $count
				);
				?>
			</p>
			<p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
					<input type="hidden" name="action" value="tcgiant_refresh_coin_listings">
					<?php wp_nonce_field( 'tcgiant_refresh_coin_listings' ); ?>
					<button type="submit" class="button button-primary" onclick="return confirm('<?php echo $confirm; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>');">
						<?php esc_html_e( 'Update these listings on eBay', 'tcgiant-sync' ); ?>
					</button>
				</form>
				<span style="margin-left:8px;color:#646970;"><?php echo esc_html( TCGiant_Sync_Exporter::bulk_push_line() ); ?></span>
			</p>
		</div>
		<?php
	}

	/**
	 * Queue the stale coin listings for a fresh push.
	 */
	public function handle_refresh_coin_listings() {
		check_admin_referer( 'tcgiant_refresh_coin_listings' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		// The finder returns a coin listing while its refresh is queued, under
		// way, or did not finish. Queued is sent again: a bulk push cancels
		// every push still waiting, so a second press would otherwise drop
		// those the first had queued. A push that did not finish has been told
		// that pushing it again would list it twice, and sending it again from
		// here did exactly that: one linked to a listing that had ended, whose
		// relist died after eBay made the new one, was relisted a second time.
		// Its own notice says what to do. One still pushing is left be as
		// well: that push is sending what this would send, and if it dies it
		// is one of those.
		$product_ids = array();
		$unfinished  = array();
		foreach ( TCGiant_Sync_Exporter::find_coin_listings_needing_refresh() as $product_id ) {
			if ( '' === TCGiant_Sync_Exporter::push_progress( $product_id ) ) {
				$product_ids[] = (int) $product_id;
			} else {
				$unfinished[] = (int) $product_id;
			}
		}

		$exporter = TCGiant_Sync_Exporter::instance();
		$queued   = $exporter->bulk_push_products( $product_ids );

		delete_transient( 'tcgiant_stale_coin_count' );

		TCGiant_Sync_Logger::log( sprintf(
			'Queued %d coin listing(s) to be sent to eBay again with their coin item specifics.',
			$queued
		) );

		if ( $unfinished ) {
			$shown = array_slice( $unfinished, 0, 20 );
			TCGiant_Sync_Logger::warning( sprintf(
				'Left out %1$d coin listing(s) whose last push is still under way or did not finish (WC #%2$s%3$s): pushing one of those again could list it twice. Each product\'s eBay tab says what to do.',
				count( $unfinished ),
				implode( ', #', $shown ),
				count( $unfinished ) > count( $shown ) ? sprintf( ' and %d more', count( $unfinished ) - count( $shown ) ) : ''
			) );
		}

		wp_safe_redirect( add_query_arg(
			array_merge( array( 'tcgiant_pushed' => $queued, 'post_type' => 'product' ), self::bulk_cap_args( $exporter ) ),
			admin_url( 'edit.php' )
		) );
		exit;
	}

	/**
	 * Say plainly, on a staging copy, that nothing goes to eBay from it.
	 *
	 * The old wording promised that every write was disabled while the
	 * Inventory API quantity update was still going out. This is built from
	 * the same decision the API class acts on, so it cannot say one thing
	 * while the plugin does another.
	 *
	 * Normally shown on the plugin's own screens and the product screens. A
	 * shop that was sending changes before 3.28.0 and has now stopped sees it
	 * on every admin screen until someone answers it: if that shop is in fact
	 * the live one, every sale from now on is a quantity eBay never hears of.
	 *
	 * So does a site that is no longer at the address its eBay connection
	 * was made at (3.31.0), for the same reason: it may be the live shop,
	 * moved, and stays off eBay until someone says so.
	 */
	public function staging_admin_notice() {
		if ( ! TCGiant_Sync_Environment::write_block() ) {
			return;
		}

		$can_answer = current_user_can( 'manage_options' );
		$was_live   = $can_answer && 'now_copy' === TCGiant_Sync_Environment::pending_notice();

		if ( $can_answer && 'address:moved' === TCGiant_Sync_Environment::reason() ) {
			$this->moved_notice();
			return;
		}

		if ( ! $was_live ) {
			$screen = get_current_screen();
			if ( ! $screen ) {
				return;
			}
			$show_on = array( 'toplevel_page_tcgiant-sync', 'edit-product', 'product' );
			if ( ! in_array( $screen->id, $show_on, true ) && strpos( $screen->id, 'tcgiant' ) === false ) {
				return;
			}
		}

		$reason  = TCGiant_Sync_Environment::reason();
		$address = TCGiant_Sync_Environment::address( TCGiant_Sync_Environment::current_url() );
		$held    = TCGiant_Sync_Environment::blocked_count();
		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'TCGiant Sync - this site is treated as a staging copy', 'tcgiant-sync' ); ?></strong><br>
				<?php
				printf(
					/* translators: %s: why the site looks like a copy */
					esc_html__( 'Nothing is sent to eBay from this site: no stock, listing, relist or tracking changes. Reason: %s.', 'tcgiant-sync' ),
					esc_html( TCGiant_Sync_Environment::describe( $reason ) )
				);
				?>
				<?php if ( $held > 0 ) : ?>
					<?php
					printf(
						/* translators: %d: number of changes */
						esc_html( _n( '%d change was not sent in the last day.', '%d changes were not sent in the last day.', $held, 'tcgiant-sync' ) ),
						(int) $held
					);
					?>
				<?php endif; ?>
				<?php esc_html_e( 'Reading from eBay carries on as normal.', 'tcgiant-sync' ); ?>
			</p>
			<?php if ( $was_live ) : ?>
				<p><?php esc_html_e( 'Until this update, TCGiant Sync did send changes to eBay from this site.', 'tcgiant-sync' ); ?></p>
			<?php endif; ?>
			<?php if ( $can_answer && TCGiant_Sync_Environment::is_address_reason( $reason ) && '' !== $address ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="tcgiant_confirm_live">
					<?php wp_nonce_field( 'tcgiant_confirm_live' ); ?>
					<p>
						<button type="submit" class="button button-primary">
							<?php
							printf(
								/* translators: %s: the site's address, e.g. dev.example.com */
								esc_html__( 'This is my live shop - send changes to eBay from %s', 'tcgiant-sync' ),
								esc_html( $address )
							);
							?>
						</button>
						<?php esc_html_e( 'If this site is a copy of your shop, leave this alone. It applies to this address only; a copy made at any other address is judged afresh.', 'tcgiant-sync' ); ?>
					</p>
				</form>
			<?php elseif ( 0 === strpos( $reason, 'environment:' ) ) : ?>
				<p><?php esc_html_e( 'WordPress itself says this is not a production site. Only a change to WP_ENVIRONMENT_TYPE, in wp-config.php or your host\'s settings, changes that.', 'tcgiant-sync' ); ?></p>
			<?php elseif ( 'wp-config' === $reason ) : ?>
				<p><?php esc_html_e( 'wp-config.php says so, with define( \'TCGIANT_SYNC_IS_STAGING\', true ). Remove it, or set it to false, to send changes from this site.', 'tcgiant-sync' ); ?></p>
			<?php endif; ?>
			<?php if ( $was_live ) : ?>
				<p><a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=tcgiant_dismiss_env_notice' ), 'tcgiant_dismiss_env_notice' ) ); ?>"><?php esc_html_e( 'This is a copy - show this only on TCGiant Sync screens', 'tcgiant-sync' ); ?></a></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The notice for a site that is not at the address its eBay connection
	 * was made or confirmed at (3.31.0), with its one-click answer.
	 *
	 * Shown to administrators on every admin screen. Pressing the button is
	 * "This is my live shop" - the same handler, the same record - so the
	 * address is bound, and changes go to eBay from the next request.
	 *
	 * @return void
	 */
	private function moved_notice() {
		$then = array_slice( TCGiant_Sync_Environment::bound_addresses(), 0, 3 );
		$now  = TCGiant_Sync_Environment::stored_address();
		$held = TCGiant_Sync_Environment::blocked_count();
		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'TCGiant Sync - this site is not at the address it was connected to eBay at', 'tcgiant-sync' ); ?></strong><br>
				<?php
				printf(
					/* translators: 1: the address or addresses the eBay connection was made at, 2: the site's address now */
					esc_html__( 'Its eBay connection was made at %1$s, and this site is now at %2$s. Until an administrator confirms this is the live shop, nothing is sent to eBay from here: no stock, listing, relist or tracking changes.', 'tcgiant-sync' ),
					esc_html( $then ? implode( ', ', $then ) : __( 'another address', 'tcgiant-sync' ) ),
					esc_html( $now )
				);
				?>
				<?php if ( $held > 0 ) : ?>
					<?php
					printf(
						/* translators: %d: number of changes */
						esc_html( _n( '%d change was not sent in the last day.', '%d changes were not sent in the last day.', $held, 'tcgiant-sync' ) ),
						(int) $held
					);
					?>
				<?php endif; ?>
				<?php esc_html_e( 'Reading from eBay carries on as normal.', 'tcgiant-sync' ); ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="tcgiant_confirm_live">
				<?php wp_nonce_field( 'tcgiant_confirm_live' ); ?>
				<p>
					<button type="submit" class="button button-primary">
						<?php
						printf(
							/* translators: %s: the site's address, e.g. shop.example.com */
							esc_html__( 'This is my live shop - send changes to eBay from %s', 'tcgiant-sync' ),
							esc_html( $now )
						);
						?>
					</button>
					<?php esc_html_e( 'If you moved your shop to this address, press it. If this site is a copy - a staging or test site, or a backup restored somewhere else - leave this alone: your live shop is not affected.', 'tcgiant-sync' ); ?>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Tell a shop that was wrongly kept off eBay that it no longer is.
	 *
	 * Before 3.28.0 a live shop whose address merely contained 'dev-', '.local'
	 * or the like was judged a staging copy and sent nothing. It sends now, but
	 * nothing from before has been sent - deliberately: pushing every product
	 * at once from figures nobody has looked at could do more harm than the
	 * gap. Stock Review cannot show what was missed, so the shop is told what
	 * to check.
	 */
	public function environment_change_notice() {
		if ( ! current_user_can( 'manage_options' ) || 'now_live' !== TCGiant_Sync_Environment::pending_notice() ) {
			return;
		}

		// Not true any more if the site has since become a copy again.
		if ( TCGiant_Sync_Environment::write_block() ) {
			return;
		}
		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'TCGiant Sync now sends changes to eBay from this shop', 'tcgiant-sync' ); ?></strong><br>
				<?php esc_html_e( 'TCGiant Sync had been treating this shop as a staging copy and sent nothing to eBay. It now sends changes, but nothing from before has been sent: an item sold on this website in that time may still be for sale on eBay, and the weekly full sync may have put it back in stock here, from the quantity eBay still showed. Check the website orders from that time against your eBay listings and against the stock here: end or correct those on eBay, and set the stock here to what you hold.', 'tcgiant-sync' ); ?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? admin_url( 'admin.php?page=wc-orders' ) : admin_url( 'edit.php?post_type=shop_order' ) ); ?>"><?php esc_html_e( 'Open orders', 'tcgiant-sync' ); ?></a>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=tcgiant_dismiss_env_notice' ), 'tcgiant_dismiss_env_notice' ) ); ?>"><?php esc_html_e( 'Dismiss', 'tcgiant-sync' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * "This is my live shop": overrule an address rule for this address.
	 *
	 * Only an address rule - since 3.31.0 that includes a site no longer at
	 * the address its eBay connection was made at. A WP_ENVIRONMENT_TYPE that
	 * is not production, or TCGIANT_SYNC_IS_STAGING in wp-config.php, was set
	 * by someone on purpose and is changed where it was set.
	 */
	public function handle_confirm_live() {
		check_admin_referer( 'tcgiant_confirm_live' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		$was     = TCGiant_Sync_Environment::copy_reason();
		$user    = wp_get_current_user();
		$address = TCGiant_Sync_Environment::confirm_live( (int) $user->ID );

		if ( '' !== $address ) {
			TCGiant_Sync_Logger::log( sprintf(
				'%s (user #%d) confirmed that %s is the live shop. It had looked like a staging copy (%s); changes are sent to eBay from this address from now on. A copy at any other address is still judged by its own address.',
				$user->user_login,
				(int) $user->ID,
				$address,
				TCGiant_Sync_Environment::describe( $was )
			), 'warning' );
		}

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=tcgiant-sync' ) );
		exit;
	}

	/**
	 * Put away the one-time notice about the staging check changing.
	 */
	public function handle_dismiss_env_notice() {
		check_admin_referer( 'tcgiant_dismiss_env_notice' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		TCGiant_Sync_Environment::dismiss_notice();

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=tcgiant-sync' ) );
		exit;
	}

	/**
	 * Tell a shop that imports eBay auctions how its shop front changed.
	 *
	 * Shown once the one-time step at upgrade has turned "Import eBay
	 * auctions" on - see TCGiant_Sync_Mapper::upgrade_auction_import() - until
	 * someone dismisses it. Its auction products lost Add to cart at the same
	 * moment, and nothing else would say why.
	 */
	public function auction_import_notice() {
		if ( ! current_user_can( 'manage_options' ) || 'on' !== get_option( TCGiant_Sync_Mapper::AUCTION_NOTICE_OPTION, '' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || ( ! in_array( $screen->id, array( 'dashboard', 'edit-product', 'product' ), true ) && false === strpos( $screen->id, 'tcgiant' ) ) ) {
			return;
		}
		?>
		<div class="notice notice-info">
			<p>
				<strong><?php esc_html_e( 'TCGiant Sync - eBay auctions can no longer be bought on your website while they run', 'tcgiant-sync' ); ?></strong><br>
				<?php esc_html_e( 'A website sale used to take an auction item at whatever the bidding had reached, and then sold it twice or ended the auction and cancelled its bids. A product on a running auction now shows the opening bid or the current bid, with a link to the listing on eBay, instead of Add to cart. A product imported from an eBay auction also stays off sale here after the auction ends unsold, because its price is the opening bid on eBay rather than one you set. To sell one here, first set your own price, then push it as Fixed Price or unlink it on its eBay Listing tab. Your auction products are kept.', 'tcgiant-sync' ); ?>
			</p>
			<p><?php esc_html_e( 'Your shop already had products imported from eBay auctions, so Import eBay auctions has been turned on and new auctions keep arriving. Turn it off if you would rather not import them.', 'tcgiant-sync' ); ?></p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=tcgiant-settings#tc-import-auctions' ) ); ?>"><?php esc_html_e( 'Open the setting', 'tcgiant-sync' ); ?></a>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=tcgiant_dismiss_auction_notice' ), 'tcgiant_dismiss_auction_notice' ) ); ?>"><?php esc_html_e( 'Dismiss', 'tcgiant-sync' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Admin notice, once, after the update to 3.28.0, for a shop whose stock
	 * pushes "Reduce WooCommerce stock on eBay sale?" had switched off - turned
	 * on, or left off because WP-Lister for eBay was active: see
	 * TCGiant_Sync_Inventory::maybe_upgrade_push_switch(). Until the shop says
	 * Got it or saves Import Settings; and put away at once if the shop has
	 * already chosen otherwise.
	 */
	public function push_switch_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! TCGiant_Sync_Inventory::push_notice_pending() ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || ( ! in_array( $screen->id, array( 'dashboard', 'edit-product', 'product' ), true ) && false === strpos( $screen->id, 'tcgiant' ) ) ) {
			return;
		}

		// Nothing can reach eBay from here yet - not connected, or a staging
		// copy: the notice waits, still due, for the shop it is true of.
		if ( ! TCGiant_Sync_Inventory::connected( TCGiant_Sync_OAuth::instance()->get_settings() ) || TCGiant_Sync_Environment::write_block() ) {
			return;
		}

		$flipped = ! empty( TCGiant_Sync_Inventory::push_switch_record()['flipped'] );
		// Decided again by a later release (redecide_push_switch()): what this
		// version does, plainly - the upgrade's story is not this shop's.
		$again = ! empty( TCGiant_Sync_Inventory::push_switch_record()['redecided'] );
		// Left off at the upgrade because WP-Lister for eBay was active.
		$held = 'wplister' === ( TCGiant_Sync_Inventory::push_switch_record()['held'] ?? '' );

		// Turned on at the upgrade and since switched off, or left off and since
		// switched on: the shop has decided, and there is nothing to tell it.
		if ( TCGiant_Sync_Inventory::pushes_enabled() !== $flipped ) {
			TCGiant_Sync_Inventory::dismiss_push_notice();
			return;
		}
		?>
		<div class="notice notice-warning">
			<?php if ( $flipped && $again ) : ?>
				<p><strong><?php esc_html_e( 'TCGiant Sync now sends your website\'s stock changes to eBay', 'tcgiant-sync' ); ?></strong></p>
				<p><?php esc_html_e( 'This version of TCGiant Sync sends this site\'s website stock changes to eBay, as "Send website stock changes to eBay?" has never been chosen here. A website sale, a cancelled order, or a stock change made by hand, by import or by another plugin updates the linked eBay listing, and ends it at 0 if "Auto-end listing" is on. To stop it, set "Send website stock changes to eBay?" to No.', 'tcgiant-sync' ); ?></p>
			<?php elseif ( $again ) : ?>
				<p><strong><?php esc_html_e( 'TCGiant Sync is not sending your website\'s stock changes to eBay', 'tcgiant-sync' ); ?></strong></p>
				<p><?php esc_html_e( 'Website stock changes are not being sent to eBay on this site: this version of TCGiant Sync does not send them, as "Send website stock changes to eBay?" has never been chosen here. So an item sold on your website stays for sale on eBay. To keep eBay up to date, set "Send website stock changes to eBay?" to Yes.', 'tcgiant-sync' ); ?></p>
			<?php elseif ( $held ) : ?>
				<p><strong><?php esc_html_e( 'TCGiant Sync is not sending your website\'s stock changes to eBay', 'tcgiant-sync' ); ?></strong></p>
				<p><?php esc_html_e( 'WP-Lister for eBay was active on this site when TCGiant Sync updated, so sending them was left off. Two plugins sending stock to the same eBay listings overwrite each other\'s quantities, so let only one of them do it. To use TCGiant Sync\'s, turn off WP-Lister\'s stock sync, then set "Send website stock changes to eBay?" to Yes in Settings.', 'tcgiant-sync' ); ?></p>
			<?php elseif ( $flipped ) : ?>
				<p><strong><?php esc_html_e( 'TCGiant Sync now sends your website\'s stock changes to eBay', 'tcgiant-sync' ); ?></strong></p>
				<p><?php esc_html_e( 'They were switched off on this site because "Reduce WooCommerce stock on eBay sale?" was saved as No, and that setting was wrongly turning them off too. Now a website sale, a cancelled order, or a stock change made by hand, by import or by another plugin updates the linked eBay listing, and ends it at 0 if "Auto-end listing" is on.', 'tcgiant-sync' ); ?></p>
			<?php else : ?>
				<p><strong><?php esc_html_e( 'TCGiant Sync is not sending your website\'s stock changes to eBay', 'tcgiant-sync' ); ?></strong></p>
				<p><?php esc_html_e( 'Website stock changes are not being sent to eBay on this site, because "Reduce WooCommerce stock on eBay sale?" was saved as No, and that setting was wrongly turning them off too. So an item sold on your website stays for sale on eBay. To keep eBay up to date, turn on "Send website stock changes to eBay?".', 'tcgiant-sync' ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0 0 10px;">
				<input type="hidden" name="action" value="tcgiant_dismiss_push_notice">
				<?php wp_nonce_field( 'tcgiant_dismiss_push_notice' ); ?>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Got it', 'tcgiant-sync' ); ?></button>
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=tcgiant-settings#tc-push-stock' ) ); ?>"><?php esc_html_e( 'Change this in Settings', 'tcgiant-sync' ); ?></a>
			</form>
		</div>
		<?php
	}

	/**
	 * Put away the notice about the stock push switch.
	 */
	public function handle_dismiss_push_notice() {
		check_admin_referer( 'tcgiant_dismiss_push_notice' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		TCGiant_Sync_Inventory::dismiss_push_notice();

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=tcgiant-sync' ) );
		exit;
	}

	/**
	 * Put away the notice about auctions.
	 */
	public function handle_dismiss_auction_notice() {
		check_admin_referer( 'tcgiant_dismiss_auction_notice' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ) );
		}

		update_option( TCGiant_Sync_Mapper::AUCTION_NOTICE_OPTION, 'dismissed' );

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=tcgiant-sync' ) );
		exit;
	}

	/**
	 * The name to keep with a product's own category (3.28.9): the one sent
	 * with it, unless the ID changed and the name did not - a name the eBay
	 * tab's list or custom box left behind from the category before, which
	 * would otherwise be paired with this one. None without a category.
	 *
	 * @param string      $old_id      The category ID kept before.
	 * @param string      $new_id      The one saved now.
	 * @param string      $old_name    The name kept before.
	 * @param string|null $posted_name The name sent with it, null for none.
	 * @return string
	 */
	public static function category_name_to_keep( $old_id, $new_id, $old_name, $posted_name ) {
		$new_id = (string) $new_id;
		$name   = null === $posted_name ? (string) $old_name : (string) $posted_name;
		if ( '' === $new_id || ( $new_id !== (string) $old_id && $name === (string) $old_name ) ) {
			return '';
		}

		return $name;
	}

	/**
	 * Save per-product eBay export override fields.
	 *
	 * @param int $post_id WooCommerce Product ID.
	 */
	public function save_product_export_meta( $post_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checked its own nonce before this action.
		self::save_export_posted( $post_id, $_POST );
	}

	/**
	 * The eBay tab's save of a product's own eBay settings, from what was
	 * posted: the product screen's save (save_product_export_meta(), $_POST),
	 * and the bulk edit of eBay fields (3.39.0, TCGiant_Sync_Bulk_Edit), which
	 * posts only the field it changes, in the tab's own names - so a value
	 * goes through the same lines, cleaning and checks either way, and a field
	 * not posted is left as it is.
	 *
	 * @param int   $post_id WooCommerce Product ID.
	 * @param array $posted  What was posted, still slashed, by the tab's names.
	 */
	public static function save_export_posted( $post_id, array $posted ) {
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		// Whose values the listing's pushes send (3.28.8): the box is on the
		// tab only for a product with a listing.
		if ( ! empty( $posted['_ebay_export_follow_defaults_shown'] ) ) {
			if ( self::save_follow_defaults( $post_id, ! empty( $posted['_ebay_export_follow_defaults'] ), false, self::posted_follow_shown( '_ebay_export_follow_defaults_was', $posted ) ) ) {
				TCGiant_Sync_Ebay_Live::forget_notice_count();
			}
		}
		if ( isset( $posted['_ebay_export_category_id_select'] ) ) {
			$cat_select = sanitize_text_field( wp_unslash( $posted['_ebay_export_category_id_select'] ) );
			if ( 'custom' === $cat_select ) {
				$cat_val = isset( $posted['_ebay_export_category_id_custom'] ) ? sanitize_text_field( wp_unslash( $posted['_ebay_export_category_id_custom'] ) ) : '';
			} else {
				$cat_val = $cat_select;
			}
			$cat_before = array( (string) get_post_meta( $post_id, '_ebay_export_category_id', true ), (string) get_post_meta( $post_id, '_ebay_export_category_name', true ) );
			update_post_meta( $post_id, '_ebay_export_category_id', $cat_val );
			// Typed into the custom box: the shop's own, never mapped as a
			// retired ID (3.28.1). Chosen from the list, it is not typed.
			update_post_meta( $post_id, '_ebay_export_category_typed', 'custom' === $cat_select ? $cat_val : '' );
			// The category's name, never one left from another category
			// (3.28.9).
			update_post_meta( $post_id, '_ebay_export_category_name', self::category_name_to_keep( $cat_before[0], $cat_val, $cat_before[1], isset( $posted['_ebay_export_category_name'] ) ? sanitize_text_field( wp_unslash( $posted['_ebay_export_category_name'] ) ) : null ) );
		}
		if ( isset( $posted['_ebay_export_condition_id'] ) ) {
			update_post_meta( $post_id, '_ebay_export_condition_id', sanitize_text_field( wp_unslash( $posted['_ebay_export_condition_id'] ) ) );
		}
		// ConditionDescriptor overrides.
		$descriptor_fields = array(
			'_ebay_export_item_type',
			'_ebay_export_condition_type',
			'_ebay_export_cert_number',
			'_ebay_export_coin_year',
			'_ebay_export_listing_type',
			'_ebay_export_listing_duration',
			'_ebay_export_fulfillment_policy',
		);
		foreach ( $descriptor_fields as $field ) {
			if ( isset( $posted[ $field ] ) ) {
				update_post_meta( $post_id, $field, sanitize_text_field( wp_unslash( $posted[ $field ] ) ) );
			}
		}

		// Item specifics from the eBay Listing tab. Written only when that panel
		// was on screen with its fields rendered - saving a product whose panel
		// was never opened must leave what is stored alone, not clear it.
		if ( ! empty( $posted['_ebay_export_specifics_present'] ) ) {
			self::save_entered_specifics( $post_id, $posted['_ebay_export_specifics'] ?? array() );
		}

		// Its listing template and eBay-only description, likewise only when
		// they were on screen.
		if ( class_exists( 'TCGiant_Sync_Template_Admin' ) && isset( $posted['_tcgiant_tpl_nonce'] ) && wp_verify_nonce( sanitize_key( wp_unslash( $posted['_tcgiant_tpl_nonce'] ) ), 'tcgiant_tpl_product' ) ) {
			TCGiant_Sync_Template_Admin::save_product_fields( $post_id, $posted );
		}

		// Handle grader ID and grade value saving based on item type.
		if ( isset( $posted['_ebay_export_item_type'] ) ) {
			$item_type = sanitize_text_field( wp_unslash( $posted['_ebay_export_item_type'] ) );
			if ( 'tcg' === $item_type ) {
				if ( isset( $posted['_ebay_export_grader_id_tcg'] ) ) {
					update_post_meta( $post_id, '_ebay_export_grader_id', sanitize_text_field( wp_unslash( $posted['_ebay_export_grader_id_tcg'] ) ) );
				}
				if ( isset( $posted['_ebay_export_grade_value_tcg'] ) ) {
					update_post_meta( $post_id, '_ebay_export_grade_value', sanitize_text_field( wp_unslash( $posted['_ebay_export_grade_value_tcg'] ) ) );
				}
			} elseif ( 'coins' === $item_type ) {
				if ( isset( $posted['_ebay_export_grader_id_coins'] ) ) {
					update_post_meta( $post_id, '_ebay_export_grader_id', sanitize_text_field( wp_unslash( $posted['_ebay_export_grader_id_coins'] ) ) );
				}
				if ( isset( $posted['_ebay_export_grade_value_coins'] ) ) {
					update_post_meta( $post_id, '_ebay_export_grade_value', sanitize_text_field( wp_unslash( $posted['_ebay_export_grade_value_coins'] ) ) );
				}
			}
		} else {
			// Fallback if item type wasn't posted but grader fields were.
			if ( isset( $posted['_ebay_export_grader_id'] ) ) {
				update_post_meta( $post_id, '_ebay_export_grader_id', sanitize_text_field( wp_unslash( $posted['_ebay_export_grader_id'] ) ) );
			}
			if ( isset( $posted['_ebay_export_grade_value'] ) ) {
				update_post_meta( $post_id, '_ebay_export_grade_value', sanitize_text_field( wp_unslash( $posted['_ebay_export_grade_value'] ) ) );
			}
		}

		// Handle ungraded condition saving based on item type.
		if ( isset( $posted['_ebay_export_item_type'] ) ) {
			$item_type = sanitize_text_field( wp_unslash( $posted['_ebay_export_item_type'] ) );
			if ( 'tcg' === $item_type && isset( $posted['_ebay_export_ungraded_condition_tcg'] ) ) {
				update_post_meta( $post_id, '_ebay_export_ungraded_condition', sanitize_text_field( wp_unslash( $posted['_ebay_export_ungraded_condition_tcg'] ) ) );
			} elseif ( 'coins' === $item_type && isset( $posted['_ebay_export_ungraded_condition_coins'] ) ) {
				update_post_meta( $post_id, '_ebay_export_ungraded_condition', sanitize_text_field( wp_unslash( $posted['_ebay_export_ungraded_condition_coins'] ) ) );
			}
		} elseif ( isset( $posted['_ebay_export_ungraded_condition'] ) ) {
			update_post_meta( $post_id, '_ebay_export_ungraded_condition', sanitize_text_field( wp_unslash( $posted['_ebay_export_ungraded_condition'] ) ) );
		}
	}

	/**
	 * Clean a posted map of item specifics.
	 *
	 * Every other save path in this file hands its value straight to
	 * sanitize_text_field(), which returns an empty string when given an array -
	 * so an array-valued field saved that way stores nothing at all, silently.
	 * The keys are sanitized as well as the values, because aspect names come
	 * from eBay's taxonomy rather than from anything in this plugin.
	 *
	 * An empty value is KEPT, as an empty string. The panel renders a box for
	 * every aspect eBay lists, so an empty one means the merchant cleared it -
	 * which has to be told apart from an aspect that was never on screen.
	 *
	 * @param mixed $raw Raw $_POST value, still slashed.
	 * @return array<string,string> Name => value, blank NAMES dropped.
	 */
	private static function sanitize_specifics_input( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$clean = array();

		foreach ( wp_unslash( $raw ) as $name => $value ) {
			if ( is_array( $value ) ) {
				continue;
			}
			$name  = trim( sanitize_text_field( (string) $name ) );
			$value = trim( sanitize_text_field( (string) $value ) );
			if ( '' === $name ) {
				continue;
			}
			$clean[ $name ] = $value;
		}

		return $clean;
	}

	/**
	 * Store the item specifics typed into a product's eBay Listing tab.
	 *
	 * Called from all three paths that save per-product export settings - the
	 * product save, the Push button and the Verify button - because a value can
	 * be typed and then committed by any of them, and one of the three missing
	 * it would look exactly like the panel losing what was entered.
	 *
	 * Merged into what is stored, never substituted for it. The panel only ever
	 * shows the aspects eBay lists for the CURRENT category, so a product moved
	 * from one category to another posts a map that does not mention the values
	 * typed for the old one. Replacing wholesale deleted them - immediately
	 * below a line in the panel saying they were still being sent.
	 *
	 * @param int   $post_id Product id.
	 * @param mixed $raw     Raw $_POST value, still slashed.
	 * @return void
	 */
	private static function save_entered_specifics( $post_id, $raw ) {
		$posted = self::sanitize_specifics_input( $raw );
		$stored = get_post_meta( $post_id, '_ebay_export_specifics', true );
		$stored = is_array( $stored ) ? $stored : array();

		foreach ( $posted as $name => $value ) {
			if ( '' === $value ) {
				// On screen and emptied: that is a removal.
				unset( $stored[ $name ] );
				continue;
			}
			$stored[ $name ] = $value;
		}

		if ( empty( $stored ) ) {
			delete_post_meta( $post_id, '_ebay_export_specifics' );
			return;
		}

		update_post_meta( $post_id, '_ebay_export_specifics', $stored );
	}


	/**
	 * Attach a product to a listing that already exists on eBay.
	 *
	 * A push compares exactly one thing before deciding to create rather than
	 * update: the eBay item number stored on the product. Nothing is checked
	 * against eBay itself - not the SKU, not the title - so a product built in
	 * WooCommerce for something the seller had already listed by hand got a
	 * second listing, every time. A retailer asked what was being compared to
	 * stop that, and the honest answer was: that number, which they had no way
	 * to supply. Unlink existed; nothing put a link back.
	 *
	 * eBay is asked to confirm the listing before anything is written. That
	 * proves the number is real and belongs to this account, and returns the
	 * format - guessing that would send the next push through the wrong call.
	 *
	 * @return void
	 */
	public function ajax_link_ebay() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
		}

		$product_id = absint( $_POST['product_id'] ?? 0 );
		$item_id    = preg_replace( '/[^0-9]/', '', (string) wp_unslash( $_POST['ebay_item_id'] ?? '' ) );
		$product    = $product_id ? wc_get_product( $product_id ) : null;

		if ( ! $product ) {
			wp_send_json_error( array( 'message' => __( 'Product not found.', 'tcgiant-sync' ) ) );
		}

		if ( '' === $item_id ) {
			wp_send_json_error( array( 'message' => __( 'Enter the eBay item number - the long number at the end of the listing web address.', 'tcgiant-sync' ) ) );
		}

		// Two products pointing at one listing is the exact fault the duplicate
		// guard exists to catch. Do not hand-build one here.
		$shared = TCGiant_Sync_Listing_Link::find_products_sharing_item_id( $product_id, $item_id );
		if ( ! empty( $shared ) ) {
			wp_send_json_error( array(
				'message' => sprintf(
					/* translators: 1: comma-separated product IDs, 2: eBay Item ID */
					__( 'Product #%1$s is already linked to eBay listing %2$s. Unlink it there first, or link this product to a different listing.', 'tcgiant-sync' ),
					implode( ', #', $shared ),
					$item_id
				),
			) );
		}

		$response = TCGiant_Sync_API::instance()->get_item( $item_id );

		if ( is_wp_error( $response ) || empty( $response['Item'] ) ) {
			$why = is_wp_error( $response )
				? $response->get_error_message()
				: __( 'eBay has no listing with that number on your account.', 'tcgiant-sync' );

			wp_send_json_error( array(
				'message' => sprintf(
					/* translators: 1: eBay Item ID, 2: reason */
					__( 'Could not link to %1$s: %2$s', 'tcgiant-sync' ),
					$item_id,
					$why
				),
			) );
		}

		$item   = $response['Item'];
		$title  = (string) ( $item['Title'] ?? '' );
		// eBay's word for the format, or none: a FixedPriceItem eBay never
		// gave would let the stock push end an auction with no read.
		$type   = is_scalar( $item['ListingType'] ?? '' ) ? (string) ( $item['ListingType'] ?? '' ) : '';
		$status = (string) ( $item['SellingStatus']['ListingStatus'] ?? 'Active' );


		// GetItem answers for any public listing on eBay, so a number typed
		// wrongly - or copied off somebody else's page - would link without
		// complaint and then fail on every push afterwards. Prove it is ours
		// before writing anything.
		//
		// When our own account name cannot be read the link is allowed rather
		// than blocked: an eBay hiccup should not stop somebody linking, and
		// Unlink sits next to this in the panel if it turns out wrong.
		$seller = (string) ( $item['Seller']['UserID'] ?? '' );
		$ours   = TCGiant_Sync_API::instance()->get_seller_user_id();

		if ( '' !== $ours && '' !== $seller && 0 !== strcasecmp( $seller, $ours ) ) {
			wp_send_json_error( array(
				'message' => sprintf(
					/* translators: 1: eBay Item ID, 2: the seller who owns it */
					__( 'eBay listing %1$s belongs to %2$s, not to your account. Check the item number - it is the long number at the end of your own listing web address.', 'tcgiant-sync' ),
					$item_id,
					$seller
				),
			) );
		}

		if ( '' === $ours ) {
			TCGiant_Sync_Logger::warning( sprintf(
				'Linked WC #%1$d to eBay listing %2$s without confirming the account it belongs to - eBay did not answer GetUser.',
				$product_id,
				$item_id
			) );
		}

		// eBay says Active, Completed, Ended or Custom. Everything that is not
		// Active is over as far as this plugin is concerned, and the push path
		// reads the value back to decide whether to revise or to relist.
		$local_status = ( 'Active' === $status ) ? 'Active' : 'Ended';

		$price = $item['SellingStatus']['CurrentPrice'] ?? null;
		if ( is_array( $price ) ) {
			$price = $price['value'] ?? ( $price['#text'] ?? null );
		}
		$price = is_numeric( $price ) ? (float) $price : (float) $product->get_regular_price();

		// What is left, not what was listed.
		//
		// eBay's Quantity is the figure the listing was created with, and it
		// keeps reporting that after the goods have sold; availability is
		// Quantity minus QuantitySold, as eBay's own guidance says. Recording
		// the raw number meant linking a product to a sold single-item listing
		// stored a quantity of one against it for good - which the Listings
		// screen then showed beside a product holding none. The bulk importer
		// has always subtracted; this did not.
		$listed    = isset( $item['Quantity'] ) ? (int) $item['Quantity'] : 0;
		$sold      = isset( $item['SellingStatus']['QuantitySold'] ) ? (int) $item['SellingStatus']['QuantitySold'] : 0;
		$available = max( 0, $listed - $sold );

		// eBay states this in UTC as an ISO 8601 string, which is how every
		// other part of the plugin stores and reads it.
		$end_time   = (string) ( $item['ListingDetails']['EndTime'] ?? '' );
		$start_time = (string) ( $item['ListingDetails']['StartTime'] ?? '' );

		// Another listing's bids and prices would be shown on this one until
		// it is next imported.
		foreach ( TCGiant_Sync_Inventory::AUCTION_FIGURE_KEYS as $figure_key ) {
			$product->delete_meta_data( $figure_key );
		}

		// A listing linked by hand is not the one a push sent a description
		// to: what the product records of that send goes.
		if ( class_exists( 'TCGiant_Sync_Templates' ) && (string) $product->get_meta( '_tcgiant_tpl_item' ) !== (string) $item_id ) {
			foreach ( TCGiant_Sync_Templates::SENT_META as $sent_key ) {
				$product->delete_meta_data( $sent_key );
			}
		}
		$product->update_meta_data( '_ebay_item_id', $item_id );
		$product->update_meta_data( '_ebay_listing_status', $local_status );
		// The type itself is noted after the save (note_listing_type()); one
		// recorded for another listing says nothing about this one.
		if ( '' === $type ) {
			$product->delete_meta_data( '_ebay_listing_type' );
			$product->delete_meta_data( '_ebay_listing_type_item' );
		}

		// The eBay site this listing is on, from the answer in hand, or none
		// when eBay gave none (TCGiant_Sync_Sites). A product linked by hand
		// is often one the pruner kept when its old listing went, and that
		// listing's site must not stay behind on it: Stock Review would list
		// the shop's own as another site's, and Relist go by the wrong site.
		$linked_site = TCGiant_Sync_Sites::site_of( $item );
		if ( '' !== $linked_site ) {
			$product->update_meta_data( '_ebay_site', $linked_site );
		} else {
			$product->delete_meta_data( '_ebay_site' );
		}

		if ( '' !== $end_time ) {
			$product->update_meta_data( '_ebay_end_time', $end_time );
		}

		if ( '' !== $start_time ) {
			$product->update_meta_data( '_ebay_start_time', $start_time );
		}

		// Linking is what a push that did not finish asks the shop to do, and
		// the link completes that push: marked pushed, and dated. See
		// TCGiant_Sync_Listing_Link::complete_unfinished_push().
		TCGiant_Sync_Listing_Link::complete_unfinished_push( $product );
		$product->delete_meta_data( '_ebay_export_pushing_since' );
		// When a push that did not finish began, and what order sync took off
		// by listing meanwhile, are for the sync's own link of that push's
		// listing (3.28.7): linked by hand, there is none left to make.
		$product->delete_meta_data( '_ebay_push_attempt' );
		$product->delete_meta_data( '_ebay_push_attempt_last' );
		$product->delete_meta_data( '_ebay_unlinked_sold' );
		// Linked again: an Unlink it was given is over (3.53.0). The key is
		// TCGiant_Sync_Listing_Link::UNLINKED_META's.
		if ( ! empty( $product->get_meta( '_ebay_unlinked_from' ) ) ) {
			$product->delete_meta_data( '_ebay_unlinked_from' );
		}

		// Who made the listing (3.28.8): a push of this product when the
		// listing carries its push mark (3.28.7), as the import's link by the
		// mark has it; otherwise one made on eBay, whose own values its
		// Updates leave alone. Never judged from what an earlier listing left
		// on the product.
		$product->update_meta_data( TCGiant_Sync_Ebay_Live::ORIGIN_META, (int) $product_id === TCGiant_Sync_API::marked_product( $item['ApplicationData'] ?? '' ) ? 'push' : 'import' );
		$product->update_meta_data( TCGiant_Sync_Ebay_Live::ORIGIN_BY_META, TCGiant_Sync_Ebay_Live::BY_LINK );

		TCGiant_Sync_Runtime::guard_loops();
		try {
			$product->save();
		} finally {
			TCGiant_Sync_Runtime::unguard_loops();
		}

		// The type, with the listing it was read for, and the shop's note that
		// it has an auction when it is one - the stock push reads both before
		// an EndItem (3.28.0). After the save, so it is this listing's.
		if ( '' !== $type ) {
			TCGiant_Sync_Inventory::note_listing_type( $product_id, $item_id, $type );
		}

		// eBay's own values for it, from the answer in hand (3.28.8).
		TCGiant_Sync_Ebay_Live::record( $product_id, $item );

		TCGiant_Sync_DB::upsert( ( '' !== $type ? array( 'listing_type' => $type ) : array() ) + array(
			'product_id'     => $product_id,
			'ebay_item_id'   => $item_id,
			'listing_status' => $local_status,
			'ebay_price'     => $price,
			'ebay_quantity'  => $available,
			'ebay_url'       => 'https://www.ebay.com/itm/' . $item_id,
			'ebay_title'     => $title,
			'ebay_start_time' => $start_time,
			'ebay_end_time'  => $end_time,
			'last_synced'    => current_time( 'mysql' ),
		) );

		TCGiant_Sync_Logger::log( sprintf(
			'Linked WC #%1$d to the existing eBay listing %2$s ("%3$s").',
			$product_id,
			$item_id,
			$title
		), 'success' );

		wp_send_json_success( array(
			'message' => sprintf(
				/* translators: 1: eBay listing title, 2: eBay Item ID */
				__( 'Linked to "%1$s" (%2$s). Pushing this product now updates that listing instead of creating another one.', 'tcgiant-sync' ),
				$title,
				$item_id
			),
		) );
	}

	/**
	 * Which item specifics eBay requires for this product, and which we have.
	 *
	 * Asked for on demand rather than while the product screen renders. The
	 * answer is cached for a week per category, but the first call for a category
	 * is a live request to eBay, and a failed one is never cached at all - so a
	 * shop with an expired token would pay for it on the load of every single
	 * product page, whether anyone cared about item specifics or not.
	 *
	 * Nothing is saved here. What is typed is committed by Update, Push or
	 * Verify; this endpoint only answers questions.
	 *
	 * @return void
	 */
	public function ajax_category_aspects() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
		}

		$product_id = absint( $_POST['product_id'] ?? 0 );
		$product    = $product_id ? wc_get_product( $product_id ) : null;

		if ( ! $product ) {
			wp_send_json_error( array( 'message' => __( 'Product not found.', 'tcgiant-sync' ) ) );
		}

		$exporter = TCGiant_Sync_Exporter::instance();
		$settings = $exporter->get_export_settings( $product_id );

		// Answer for what is on the screen, not only for what has been saved. The
		// category is usually chosen and checked in the same breath, well before
		// anyone thinks to press Update.
		$live = array(
			'override_category_id'    => 'category_id',
			'override_category_typed' => 'category_typed',
			'override_item_type'      => 'item_type',
			'override_condition_type' => 'condition_type',
		);

		$saved_category = (string) ( $settings['category_id'] ?? '' );
		foreach ( $live as $post_key => $setting_key ) {
			if ( isset( $_POST[ $post_key ] ) && '' !== $_POST[ $post_key ] ) {
				$settings[ $setting_key ] = sanitize_text_field( wp_unslash( $_POST[ $post_key ] ) );
			}
		}

		// A category on the screen that is not the saved one is judged afresh
		// for its tree (3.28.9): the saved one's name and tree are not its.
		if ( (string) ( $settings['category_id'] ?? '' ) !== $saved_category ) {
			$settings['category_name'] = '';
			$settings                  = array_merge( $settings, TCGiant_Sync_Motors::category_fields( array( '_source' => array( 'category' => 'override' ) ) + $settings, (string) ( $settings['_listing_site'] ?? '' ) ) );
		}

		if ( ! empty( $_POST['specifics_present'] ) ) {
			$settings['specifics'] = self::sanitize_specifics_input( $_POST['specifics'] ?? array() );
		}

		$described = $exporter->describe_aspects( $product, $settings );

		if ( 'lookup_failed' === $described['status'] ) {
			TCGiant_Sync_Logger::error( sprintf(
				'Could not read the item specifics eBay requires for category %s: %s',
				$described['category_id'],
				$described['message']
			) );
		}

		wp_send_json_success( $described );
	}

	/**
	 * Add custom tab to WooCommerce Product Data metabox.
	 *
	 * @param array $tabs Current tabs.
	 * @return array
	 */
	public function add_sync_log_tab( $tabs ) {
		$tabs['tcgiant_ebay_listing'] = array(
			'label'    => __( 'eBay Listing', 'tcgiant-sync' ),
			'target'   => 'tcgiant_ebay_listing_data',
			'class'    => array( 'show_if_simple', 'show_if_variable' ),
			'priority' => 89,
		);
		return $tabs;
	}

	/**
	 * What Unlink asks first of a product that shares its eBay listing with
	 * another product (3.53.0), on the products list and the eBay tab alike:
	 * the other product keeps the listing, so the Unlink keeps no mark.
	 *
	 * @param string $ebay_item_id The listing's item number.
	 * @return string Plain text.
	 */
	private static function shared_unlink_confirm( $ebay_item_id ) {
		return sprintf(
			/* translators: %s: eBay item number */
			__( "Unlink this product from eBay listing %s, which it shares with another product?\n\nThis only removes the link stored in WordPress. The eBay listing itself is NOT changed or ended.", 'tcgiant-sync' ),
			$ebay_item_id
		);
	}
	/**
	 * Render the unified "eBay Listing" panel - combines item type, category,
	 * grading/condition, readiness checks, push button, and sync log.
	 */
	/**
	 * Whether a product's eBay listing is over.
	 *
	 * The recorded status is the reliable answer once a sync has seen it, but
	 * the end time gets there first: a listing that ran out an hour ago is
	 * finished whether or not anything has been round to notice yet.
	 *
	 * Only for a listing that runs for a fixed number of days, though. A Good
	 * 'Til Cancelled listing's end time is its next renewal: eBay moves it on
	 * a month every time, so a date gone by says nothing until a sync has
	 * read the listing again - and it showed a live listing as Ended, with
	 * Relist on its button (TCGiant_Sync_Exporter::end_time_says_ended()).
	 *
	 * Shared so the product screen and the products list cannot disagree about
	 * the same listing.
	 *
	 * @param string $ebay_item_id   Linked eBay Item ID, if any.
	 * @param string $listing_status Recorded status, e.g. "Active" or "Ended".
	 * @param string $end_time       Recorded end time, ISO 8601.
	 * @param string $duration       Recorded _ebay_listing_duration, e.g. "Days_7" or "GTC".
	 * @param string $listing_type   Recorded _ebay_listing_type.
	 * @return bool
	 */
	public static function listing_has_ended( $ebay_item_id, $listing_status, $end_time, $duration = '', $listing_type = '' ) {
		if ( empty( $ebay_item_id ) ) {
			return false;
		}

		if ( 'Ended' === $listing_status ) {
			return true;
		}

		return TCGiant_Sync_Exporter::end_time_says_ended( (string) $end_time, (string) $duration, (string) $listing_type );
	}

	/**
	 * What the product screens say about a push that is under way, or that
	 * did not finish.
	 *
	 * A push the host killed used to leave nothing to see: the product sat
	 * there unlinked, looking exactly like one nobody had pushed, while its
	 * listing was live on eBay - and the obvious thing to do then, pushing it
	 * again, lists it twice. A push that says it is still pushing long after
	 * any push could take is one of those, whether or not anything has been
	 * round to notice yet.
	 *
	 * Shared, so the product screen and the products list cannot disagree.
	 *
	 * @param int      $product_id   The product.
	 * @param string   $ebay_item_id The listing it is linked to, or ''.
	 * @param string   $where        'panel' for its edit screen, 'column' for the products list.
	 * @param int|null $now          Unix time, for the harness; now if null.
	 * @return string HTML, escaped, or '' when there is nothing to say.
	 */
	public static function push_state_notice( $product_id, $ebay_item_id, $where = 'panel', $now = null ) {
		$progress = TCGiant_Sync_Exporter::push_progress( $product_id, $now );

		if ( '' === $progress ) {
			return '';
		}

		$now   = null === $now ? time() : (int) $now;
		$since = (int) get_post_meta( $product_id, '_ebay_export_pushing_since', true );
		$ago   = $since > 0 ? human_time_diff( $since, $now ) : '';

		if ( 'pushing' === $progress ) {
			if ( 'column' === $where ) {
				return '<div class="tc-ebay-pushing">&#8987; ' . esc_html__( 'Pushing to eBay...', 'tcgiant-sync' ) . '</div>';
			}

			$text = '' !== $ago
				/* translators: %s: how long ago, e.g. "2 mins" */
				? sprintf( __( 'Pushing to eBay now - it started %s ago. Let it finish before pushing again.', 'tcgiant-sync' ), $ago )
				: __( 'Pushing to eBay now. Let it finish before pushing again.', 'tcgiant-sync' );

			return '<div id="tcgiant-export-pushing-notice" style="background:#f0f6fc;border:1px solid #b8d4f0;border-radius:4px;padding:8px 10px;margin:0 15px 10px;">'
				. '<p style="color:#1d4f7c;font-size:12px;margin:0;line-height:1.4;">' . esc_html( $text ) . '</p></div>';
		}

		// Unlinked, the listing it may have made is reached by Link. Linked,
		// there is no Link - it is offered only to a product with no listing -
		// and the push was revising that listing, or, if it had ended, making
		// a new one in its place. The old listing then looks just as it should,
		// so "check it before pushing again" led straight to a second new one.
		// The new one is reached by Unlink, then Link.
		$headline = '' === (string) $ebay_item_id
			? __( 'Push did not finish - check eBay, then use Link.', 'tcgiant-sync' )
			: __( 'Push did not finish - check eBay for a new listing.', 'tcgiant-sync' );

		if ( 'failed' === $progress ) {
			$detail = (string) get_post_meta( $product_id, '_ebay_export_error', true );
		} elseif ( '' === (string) $ebay_item_id ) {
			/* translators: %s: how long ago, e.g. "40 mins" */
			$detail = sprintf( __( 'It started %s ago and never reported back, so your server most likely stopped it. If the listing is on eBay, give this product its item number with Link below; pushing it again would list it twice.', 'tcgiant-sync' ), $ago );
		} elseif ( TCGiant_Sync_Exporter::linked_listing_ended( $product_id ) ) {
			/* translators: 1: how long ago, e.g. "40 mins", 2: eBay item number */
			$detail = sprintf( __( 'It started %1$s ago and never reported back, so your server most likely stopped it. It is linked to eBay listing %2$s, which had ended, so this push was making a new one in its place: look on eBay for it, and if it is there, Unlink this product and Link it to the new item number - pushing it again would list it twice.', 'tcgiant-sync' ), $ago, $ebay_item_id );
		} else {
			/* translators: 1: how long ago, e.g. "40 mins", 2: eBay item number */
			$detail = sprintf( __( 'It started %1$s ago and never reported back, so your server most likely stopped it. It is linked to eBay listing %2$s. If that listing had ended, this push was making a new one in its place: look on eBay for it, and if it is there, Unlink this product and Link it to the new item number - pushing it again would list it twice.', 'tcgiant-sync' ), $ago, $ebay_item_id );
		}

		if ( 'column' === $where ) {
			return '<div class="tc-ebay-error" title="' . esc_attr( $detail ) . '">&#9888; ' . esc_html( $headline ) . '</div>';
		}

		// The same notice as a push eBay refused, without its Clear. Clearing
		// this one blanked the product's push status, which is what tells Link
		// to mark it pushed and "Remove sold products" to keep it - so Clear,
		// then Link, had a product whose push made the listing trashed when it
		// sold. Link clears it, and so does a push of it that finishes.
		return '<div id="tcgiant-export-error-notice" style="background:#fff0f0;border:1px solid #fcc;border-radius:4px;padding:8px 10px;margin:0 15px 10px;">'
			. '<p style="color:#cc1818;font-size:12px;margin:0 0 4px;line-height:1.4;font-weight:600;">' . esc_html( $headline ) . '</p>'
			. ( '' !== $detail ? '<p style="color:#cc1818;font-size:12px;margin:0;line-height:1.4;">' . esc_html( $detail ) . '</p>' : '' )
			. '</div>';
	}

	public function render_ebay_listing_panel() {
		global $post;
		$product_id = $post->ID;
		$product    = wc_get_product( $product_id );

		// ---- Load all meta ----
		$ebay_item_id   = get_post_meta( $product_id, '_ebay_item_id', true );
		$export_status  = get_post_meta( $product_id, '_ebay_export_status', true );
		$export_error   = get_post_meta( $product_id, '_ebay_export_error', true );
		$last_pushed    = get_post_meta( $product_id, '_ebay_export_last_pushed', true );
		$listing_status = get_post_meta( $product_id, '_ebay_listing_status', true );
		$end_time       = get_post_meta( $product_id, '_ebay_end_time', true );
		$has_ended      = self::listing_has_ended( $ebay_item_id, $listing_status, $end_time, get_post_meta( $product_id, '_ebay_listing_duration', true ), get_post_meta( $product_id, '_ebay_listing_type', true ) );
		$cat_override   = get_post_meta( $product_id, '_ebay_export_category_id', true );
		$cat_name_saved = get_post_meta( $product_id, '_ebay_export_category_name', true );
		$item_type      = get_post_meta( $product_id, '_ebay_export_item_type', true );
		$cond_type      = get_post_meta( $product_id, '_ebay_export_condition_type', true );
		$grader_id      = get_post_meta( $product_id, '_ebay_export_grader_id', true );
		$grade_val      = get_post_meta( $product_id, '_ebay_export_grade_value', true );
		$cert_num       = get_post_meta( $product_id, '_ebay_export_cert_number', true );
		$coin_year      = get_post_meta( $product_id, '_ebay_export_coin_year', true );
		$ungraded       = get_post_meta( $product_id, '_ebay_export_ungraded_condition', true );
		$listing_type_override   = get_post_meta( $product_id, '_ebay_export_listing_type', true );
		$cond_id_override        = get_post_meta( $product_id, '_ebay_export_condition_id', true );
		$listing_dur_override    = get_post_meta( $product_id, '_ebay_export_listing_duration', true );
		$fulfillment_override    = get_post_meta( $product_id, '_ebay_export_fulfillment_policy', true );

		$global_settings = TCGiant_Sync_OAuth::instance()->get_settings();
		$global_cat      = $global_settings['export_category_id'] ?? '';
		$exporter        = TCGiant_Sync_Exporter::instance();
		$merged_settings = $exporter->get_export_settings( $product_id );
		$tcg_categories  = TCGiant_Sync_Catalog::get_categories();
		?>
		<div id="tcgiant_ebay_listing_data" class="panel woocommerce_options_panel hide_if_grouped hide_if_external">
		<style>
			.tc-ebay-section{border:1px solid #e0e0e0;border-radius:6px;margin:0 15px 12px;background:#fafafa;overflow:hidden}
			.tc-ebay-section-head{display:flex;align-items:center;gap:8px;padding:10px 14px;cursor:pointer;user-select:none;font-size:13px;font-weight:600;color:#23282d;background:#fafafa;transition:background .15s}
			.tc-ebay-section-head:hover{background:#f0f0f0}
			.tc-ebay-section-head .dashicons{font-size:14px;width:14px;height:14px;color:#666;transition:transform .2s}
			.tc-ebay-section-head.open .dashicons{transform:rotate(90deg)}
			.tc-ebay-section-body{padding:12px 14px;border-top:1px solid #e0e0e0;display:none}
			.tc-ebay-section-body.open{display:block}
			.tc-card-selector{display:flex;gap:10px;flex-wrap:wrap}
			.tc-card-option{flex:1;min-width:110px;border:2px solid #ddd;border-radius:8px;padding:14px 10px;text-align:center;cursor:pointer;transition:all .2s;background:#fff}
			.tc-card-option:hover{border-color:#2271b1;background:#f0f6fc}
			.tc-card-option.selected{border-color:#2271b1;background:#e8f2fb;box-shadow:0 0 0 1px #2271b1}
			.tc-card-icon{display:block;font-size:16px;margin-bottom:4px}
			.tc-card-icon .dashicons{font-size:28px;width:28px;height:28px;color:#2271b1}
			.tc-card-label{display:block;font-size:13px;font-weight:600;color:#333}
			.tc-card-desc{display:block;font-size:10px;color:#888;margin-top:2px}
			.tc-readiness{border:1px solid #c3e6cb;border-radius:5px;padding:8px 12px;margin:0 0 10px;background:#f0faf0;font-size:12px}
			.tc-readiness.has-issues{border-color:#f5c6cb;background:#fef8f8}
			.tc-readiness-title{font-weight:600;margin-bottom:3px}
			.tc-readiness-check{padding:1px 0}
			.tc-suggest-pills{display:flex;gap:6px;flex-wrap:wrap;margin-top:6px}
			.tc-suggest-pill{display:inline-block;background:#e8f2fb;border:1px solid #b8d4f0;border-radius:12px;padding:3px 10px;font-size:11px;color:#2271b1;cursor:pointer;transition:all .15s}
			.tc-suggest-pill:hover{background:#2271b1;color:#fff}
		</style>
		<div style="padding:12px 0;">

		<?php // ---- Error Notice ---- ?>
		<?php if ( 'error' === $export_status && ! empty( $export_error ) ) : ?>
			<div id="tcgiant-export-error-notice" style="background:#fff0f0;border:1px solid #fcc;border-radius:4px;padding:8px 10px;margin:0 15px 10px;">
				<p style="color:#cc1818;font-size:12px;margin:0 0 6px;line-height:1.4;"><?php echo esc_html( $export_error ); ?></p>
				<a href="#" id="tcgiant-dismiss-export-error" data-product-id="<?php echo esc_attr( $product_id ); ?>" style="display:inline-block;background:#cc1818;color:#fff;font-size:11px;font-weight:600;padding:3px 10px;border-radius:3px;text-decoration:none;cursor:pointer;"><?php esc_html_e( 'Clear Error', 'tcgiant-sync' ); ?></a>
			</div>
		<?php endif; ?>

		<?php
		// A push under way, or one that never came back. Up here with the error
		// a refused push leaves, the first thing on the tab, rather than down by
		// the Link box it points to.
		echo self::push_state_notice( $product_id, $ebay_item_id, 'panel' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built.
		?>

		<?php // ---- eBay Listing Status ---- ?>
		<?php if ( ! empty( $ebay_item_id ) ) : ?>
			<?php
			// An ended listing looked exactly like a live one here, so there was
			// nothing on the product to say whether it was still for sale.
			$tc_bg     = $has_ended ? '#fff8e5' : '#f0faf0';
			$tc_border = $has_ended ? '#f0d48a' : '#c3e6cb';
			$tc_pill   = $has_ended ? '#8a6d1f' : '#1e7e34';
			?>
			<div style="margin:0 15px 10px;padding:8px 12px;background:<?php echo esc_attr( $tc_bg ); ?>;border:1px solid <?php echo esc_attr( $tc_border ); ?>;border-radius:4px;font-size:12px;">
				<strong><?php esc_html_e( 'eBay Item:', 'tcgiant-sync' ); ?></strong>
				<a href="<?php echo esc_url( 'https://www.ebay.com/itm/' . $ebay_item_id ); ?>" target="_blank"><?php echo esc_html( $ebay_item_id ); ?> &nearr;</a>

				<span style="display:inline-block;margin-left:8px;padding:1px 8px;border-radius:10px;background:<?php echo esc_attr( $tc_pill ); ?>;color:#fff;font-weight:600;font-size:11px;">
					<?php echo $has_ended ? esc_html__( 'Ended', 'tcgiant-sync' ) : esc_html__( 'Active', 'tcgiant-sync' ); ?>
				</span>

				<?php if ( $has_ended && ! empty( $end_time ) && strtotime( $end_time ) ) : ?>
					<span style="color:#8a6d1f;margin-left:4px;">
						<?php
						printf(
							/* translators: %s: date and time the listing ended */
							esc_html__( 'on %s', 'tcgiant-sync' ),
							esc_html( date_i18n( get_option( 'date_format' ) . ' H:i', strtotime( $end_time ) ) )
						);
						?>
					</span>
				<?php endif; ?>

				<?php if ( $last_pushed ) : ?>
					<span style="color:#888;margin-left:6px;"><?php echo esc_html( 'Last pushed: ' . $last_pushed ); ?></span>
				<?php endif; ?>

				<?php
				// What the import recorded of the listing's shipping (3.27.6),
				// for a shop whose own code reads it. Read only.
				$tc_shipping = TCGiant_Sync_Mapper::stored_shipping_line( $product_id );
				?>
				<?php if ( '' !== $tc_shipping ) : ?>
					<div style="margin-top:5px;color:#555;">
						<?php
						printf(
							/* translators: %s: the listing's shipping policy, service and cost */
							esc_html__( 'eBay shipping: %s', 'tcgiant-sync' ),
							esc_html( $tc_shipping )
						);
						?>
					</div>
				<?php endif; ?>

				<?php if ( $has_ended ) : ?>
					<div style="margin-top:5px;color:#8a6d1f;">
						<?php esc_html_e( 'No longer live on eBay. Pushing this product will create a new listing with a new item number, because eBay does not allow an ended listing to be revised.', 'tcgiant-sync' ); ?>
					</div>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php // == STEP 1: ITEM TYPE == ?>
		<div class="tc-ebay-section" id="tc-section-item-type">
			<div class="tc-ebay-section-head open" data-target="tc-body-item-type">
				<span class="dashicons dashicons-arrow-right-alt2"></span>
				<span><?php esc_html_e( '1. Item Type', 'tcgiant-sync' ); ?></span>
				<span id="tc-step1-summary" style="font-weight:400;color:#888;font-size:12px;margin-left:auto;"><?php
					if ( 'coins' === $item_type ) { esc_html_e( 'Coins', 'tcgiant-sync' ); }
					elseif ( 'tcg' === $item_type ) { esc_html_e( 'Trading Cards', 'tcgiant-sync' ); }
					elseif ( 'other' === $item_type ) { esc_html_e( 'All Other', 'tcgiant-sync' ); }
				?></span>
			</div>
			<div class="tc-ebay-section-body open" id="tc-body-item-type">
				<p style="margin:0 0 8px;font-size:12px;color:#666;"><?php esc_html_e( 'What type of item is this?', 'tcgiant-sync' ); ?></p>
				<input type="hidden" name="_ebay_export_item_type" id="_ebay_export_item_type" value="<?php echo esc_attr( $item_type ); ?>">
				<div class="tc-card-selector">
					<div class="tc-card-option <?php echo 'tcg' === $item_type ? 'selected' : ''; ?>" data-value="tcg">
						<span class="tc-card-icon"><span class="dashicons dashicons-tickets-alt"></span></span>
						<span class="tc-card-label"><?php esc_html_e( 'Trading Cards', 'tcgiant-sync' ); ?></span>
						<span class="tc-card-desc"><?php esc_html_e( 'Pokemon, MTG, Yu-Gi-Oh, Sports', 'tcgiant-sync' ); ?></span>
					</div>
					<div class="tc-card-option <?php echo 'coins' === $item_type ? 'selected' : ''; ?>" data-value="coins">
						<span class="tc-card-icon"><span class="dashicons dashicons-money-alt"></span></span>
						<span class="tc-card-label"><?php esc_html_e( 'Coins', 'tcgiant-sync' ); ?></span>
						<span class="tc-card-desc"><?php esc_html_e( 'US, World, Bullion, Paper Money', 'tcgiant-sync' ); ?></span>
					</div>
					<div class="tc-card-option <?php echo 'other' === $item_type ? 'selected' : ''; ?>" data-value="other">
						<span class="tc-card-icon"><span class="dashicons dashicons-archive"></span></span>
						<span class="tc-card-label"><?php esc_html_e( 'All Other', 'tcgiant-sync' ); ?></span>
						<span class="tc-card-desc"><?php esc_html_e( 'Electronics, Clothing, Collectibles', 'tcgiant-sync' ); ?></span>
					</div>
				</div>
			</div>
		</div>

		<?php // == STEP 2: CATEGORY ==
			  // A category the list once offered under an ID eBay files elsewhere
			  // (TCGiant_Sync_Catalog::RETIRED_CATEGORIES) is shown as what it is,
			  // chosen, rather than as a blank custom entry; the push sends the
			  // category it was meant to be. One chosen from eBay's own tree is a
			  // custom category, as any other.
			  $retired_cat   = '' !== TCGiant_Sync_Catalog::retired_category( (string) $cat_override, (string) $cat_name_saved, (string) get_post_meta( $product_id, '_ebay_export_category_typed', true ) );
			  $cat_choices   = $tcg_categories;
			  if ( $retired_cat ) {
				  $cat_custom = $cat_choices['custom'] ?? null;
				  unset( $cat_choices['custom'] );
				  $cat_choices[ (string) $cat_override ] = TCGiant_Sync_Catalog::retired_category_label( $cat_override );
				  if ( null !== $cat_custom ) {
					  $cat_choices['custom'] = $cat_custom;
				  }
			  }
			  $is_custom_cat = ! empty( $cat_override ) && ! isset( $cat_choices[ $cat_override ] );
			  $select_val    = $is_custom_cat ? 'custom' : $cat_override;
			  $eff_cat       = $merged_settings['category_id'] ?? '';
			  $cat_retired   = $merged_settings['category_retired'] ?? array();
			  // A push revises a live listing, which keeps the category it is in
			  // (3.28.1, TCGiant_Sync_Exporter::keep_listing_category()); one that
			  // has ended is replaced by a new listing, in the mapped category.
			  $revises       = ! empty( $ebay_item_id ) && ! $has_ended;
		?>
		<div class="tc-ebay-section" id="tc-section-category">
			<div class="tc-ebay-section-head <?php echo ! empty( $item_type ) ? 'open' : ''; ?>" data-target="tc-body-category">
				<span class="dashicons dashicons-arrow-right-alt2"></span>
				<span><?php esc_html_e( '2. eBay Category', 'tcgiant-sync' ); ?></span>
				<span id="tc-step2-summary" style="font-weight:400;color:#888;font-size:12px;margin-left:auto;"><?php
					if ( $cat_name_saved && $cat_override ) { echo esc_html( $cat_name_saved . ' (' . $cat_override . ')' ); }
					elseif ( $eff_cat ) { echo esc_html( $eff_cat ); }
				?></span>
			</div>
			<div class="tc-ebay-section-body <?php echo ! empty( $item_type ) ? 'open' : ''; ?>" id="tc-body-category">
				<?php if ( $global_cat ) : ?>
					<p style="margin:0 0 6px;font-size:11px;color:#888;"><?php echo esc_html( sprintf( __( 'Global default: %s - override below for this product', 'tcgiant-sync' ), $global_cat ) ); ?></p>
				<?php endif; ?>
				<select name="_ebay_export_category_id_select" id="_ebay_export_category_id_select" style="width:100%;font-size:12px;margin-bottom:4px;">
				<?php foreach ( $cat_choices as $id => $label ) : ?>
					<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $select_val, $id ); ?>><?php
						if ( '' === $id ) { echo esc_html( $label ) . ( $global_cat ? ' (Global: ' . esc_html( $global_cat ) . ')' : '' ); }
						elseif ( $retired_cat && (string) $id === (string) $cat_override ) { echo esc_html( $label ); }
						else { echo esc_html( $label . ( 'custom' !== $id ? " ($id)" : '' ) ); }
					?></option>
				<?php endforeach; ?>
				</select>
				<?php if ( ! empty( $cat_retired['from'] ) && $revises ) : ?>
					<p class="tc-retired-category" style="margin:2px 0 6px;font-size:11px;color:#8a6d3b;"><?php
						echo esc_html( sprintf(
							/* translators: 1: where it is saved, 2: the old label, 3: its ID, 4: the category a new listing goes to, 5: that category's ID, 6: the eBay listing */
							__( 'The category saved %1$s, %2$s (%3$s), was wrong in TCGiant Sync\'s list until 3.28.1: eBay does not file trading cards under %3$s. Its eBay listing %6$s stays there, as eBay does not move a live listing to another category once it has sales, and a push revises it as it is. To move it to %4$s (%5$s), end the listing and push again: the new listing goes there.', 'tcgiant-sync' ),
							'product' === ( $cat_retired['source'] ?? '' ) ? __( 'for this product', 'tcgiant-sync' ) : __( 'as the default in Settings', 'tcgiant-sync' ),
							TCGiant_Sync_Catalog::RETIRED_CATEGORY_LABELS[ $cat_retired['from'] ] ?? $cat_retired['from'],
							$cat_retired['from'],
							TCGiant_Sync_Catalog::CARD_CATEGORY_NAMES[ $cat_retired['to'] ] ?? $cat_retired['to'],
							$cat_retired['to'],
							(string) $ebay_item_id
						) );
					?></p>
				<?php elseif ( ! empty( $cat_retired['from'] ) ) : ?>
					<p class="tc-retired-category" style="margin:2px 0 6px;font-size:11px;color:#8a6d3b;"><?php
						echo esc_html( sprintf(
							/* translators: 1: where it is saved, 2: the old label, 3: its ID, 4: the category pushes send, 5: that category's ID, 6: how to replace it */
							__( 'The category saved %1$s, %2$s (%3$s), was wrong in TCGiant Sync\'s list until 3.28.1: eBay does not file trading cards under %3$s. Pushes send %4$s (%5$s) instead, where eBay files those cards, and the log says so. %6$s', 'tcgiant-sync' ),
							'product' === ( $cat_retired['source'] ?? '' ) ? __( 'for this product', 'tcgiant-sync' ) : __( 'as the default in Settings', 'tcgiant-sync' ),
							TCGiant_Sync_Catalog::RETIRED_CATEGORY_LABELS[ $cat_retired['from'] ] ?? $cat_retired['from'],
							$cat_retired['from'],
							TCGiant_Sync_Catalog::CARD_CATEGORY_NAMES[ $cat_retired['to'] ] ?? $cat_retired['to'],
							$cat_retired['to'],
							'product' === ( $cat_retired['source'] ?? '' ) ? __( 'Choose a category here to replace it.', 'tcgiant-sync' ) : __( 'Choose one here for this product, or the default again in Settings.', 'tcgiant-sync' )
						) . ( '' !== TCGiant_Sync_Catalog::retired_category_note( $cat_retired['from'] ) ? ' ' . TCGiant_Sync_Catalog::retired_category_note( $cat_retired['from'] ) : '' ) );
					?></p>
				<?php endif; ?>
				<input type="text" name="_ebay_export_category_id_custom" id="_ebay_export_category_id_custom" value="<?php echo esc_attr( $is_custom_cat ? $cat_override : '' ); ?>" placeholder="<?php esc_attr_e( 'Enter eBay leaf category ID', 'tcgiant-sync' ); ?>" style="width:100%;font-size:12px;<?php echo 'custom' === $select_val ? '' : 'display:none;'; ?>">
				<input type="hidden" name="_ebay_export_category_name" id="_ebay_export_category_name" value="<?php echo esc_attr( $cat_name_saved ); ?>">
				<div id="tc-selected-category-label-product" style="margin-top:4px;font-size:11px;color:#16a34a;font-weight:500;<?php echo ( $cat_override && $cat_name_saved ) ? '' : 'display:none;'; ?>"><?php
					if ( $cat_override && $cat_name_saved ) { echo '&#10004; ' . esc_html( $cat_name_saved . ' (' . $cat_override . ')' . ( TCGiant_Sync_Motors::record( $cat_override ) ? ' - ' . __( 'eBay Motors', 'tcgiant-sync' ) : '' ) ); }
				?></div>
				<div id="tc-category-suggestions" style="margin-top:4px;">
					<button type="button" id="tc-suggest-category-btn" class="button" style="font-size:11px;margin-top:4px;"><span class="dashicons dashicons-lightbulb" style="font-size:13px;vertical-align:middle;margin-right:2px;"></span><?php esc_html_e( 'Suggest Category from Title', 'tcgiant-sync' ); ?></button>
					<div id="tc-suggest-pills" class="tc-suggest-pills" style="display:none;"></div>
				</div>
				<button type="button" class="button" id="tc-browse-categories-btn-product" style="margin-top:6px;font-size:11px;width:100%;"><span class="dashicons dashicons-category" style="font-size:13px;vertical-align:middle;margin-right:2px;"></span><?php esc_html_e( 'Browse eBay Categories', 'tcgiant-sync' ); ?></button>
				<div id="tc-category-browser-product" style="display:none;margin-top:6px;border:1px solid #e5e5e5;border-radius:4px;padding:8px;background:#f9fafb;">
					<div id="tc-category-breadcrumb-product" style="font-size:11px;color:#666;margin-bottom:6px;"></div>
					<div id="tc-category-drilldown-product" style="max-height:200px;overflow-y:auto;"></div>
					<div id="tc-category-browser-status-product" style="font-size:11px;color:#888;margin-top:4px;"></div>
				</div>
			</div>
		</div>

		<?php // == STEP 3: CONDITION == ?>
		<div class="tc-ebay-section" id="tc-section-condition">
			<div class="tc-ebay-section-head <?php echo ! empty( $item_type ) ? 'open' : ''; ?>" data-target="tc-body-condition">
				<span class="dashicons dashicons-arrow-right-alt2"></span>
				<span><?php esc_html_e( '3. Condition', 'tcgiant-sync' ); ?></span>
				<span id="tc-step3-summary" style="font-weight:400;color:#888;font-size:12px;margin-left:auto;"><?php
					if ( 'graded' === $cond_type ) {
						$all_g = TCGiant_Sync_Catalog::GRADERS_TCG + TCGiant_Sync_Catalog::GRADERS_COINS;
						$gl    = $grader_id ? array_search( $grader_id, $all_g, true ) : '';
						echo esc_html( 'Graded' . ( $gl ? ' - ' . $gl : '' ) . ( $grade_val ? ' ' . $grade_val : '' ) );
					} elseif ( 'ungraded' === $cond_type ) {
						$all_u = TCGiant_Sync_Catalog::UNGRADED_TCG + TCGiant_Sync_Catalog::UNGRADED_COINS;
						echo esc_html( 'Ungraded' . ( isset( $all_u[ $ungraded ] ) ? ' - ' . $all_u[ $ungraded ] : '' ) );
					}
				?></span>
			</div>
			<div class="tc-ebay-section-body <?php echo ! empty( $item_type ) ? 'open' : ''; ?>" id="tc-body-condition">
				<?php if ( empty( $item_type ) ) : ?>
					<p style="margin:0;font-size:12px;color:#999;"><?php esc_html_e( 'Select an Item Type above first.', 'tcgiant-sync' ); ?></p>
				<?php endif; ?>
				<div id="tc-condition-type-wrapper" style="<?php echo empty( $item_type ) ? 'display:none;' : ''; ?>">
					<p style="margin:0 0 8px;font-size:12px;color:#666;"><?php esc_html_e( 'What condition is this item in?', 'tcgiant-sync' ); ?></p>
					<input type="hidden" name="_ebay_export_condition_type" id="_ebay_export_condition_type" value="<?php echo esc_attr( $cond_type ); ?>">
					<div class="tc-card-selector" style="margin-bottom:10px;">
						<div class="tc-card-option <?php echo 'graded' === $cond_type ? 'selected' : ''; ?>" data-value="graded">
							<span class="tc-card-icon"><span class="dashicons dashicons-awards"></span></span>
							<span class="tc-card-label"><?php esc_html_e( 'Graded', 'tcgiant-sync' ); ?></span>
							<span class="tc-card-desc"><?php esc_html_e( 'Professionally graded & slabbed', 'tcgiant-sync' ); ?></span>
						</div>
						<div class="tc-card-option <?php echo 'ungraded' === $cond_type ? 'selected' : ''; ?>" data-value="ungraded">
							<span class="tc-card-icon"><span class="dashicons dashicons-archive"></span></span>
							<span class="tc-card-label"><?php esc_html_e( 'Ungraded', 'tcgiant-sync' ); ?></span>
							<span class="tc-card-desc"><?php esc_html_e( 'Raw / not professionally graded', 'tcgiant-sync' ); ?></span>
						</div>
					</div>
					<div id="tcgiant-graded-tcg-fields" style="<?php echo ( 'graded' !== $cond_type || 'tcg' !== $item_type ) ? 'display:none;' : ''; ?>"><?php
						$go1 = array( '' => __( '-- Select grader --', 'tcgiant-sync' ) );
						foreach ( TCGiant_Sync_Catalog::GRADERS_TCG as $gn => $gi ) { $go1[ $gi ] = $gn; }
						woocommerce_wp_select( array( 'id' => '_ebay_export_grader_id_tcg', 'label' => __( 'Professional Grader', 'tcgiant-sync' ), 'options' => $go1, 'value' => 'tcg' === $item_type ? $grader_id : '' ) );
						$go2 = array( '' => __( '-- Select grade --', 'tcgiant-sync' ) );
						foreach ( TCGiant_Sync_Catalog::GRADES_TCG as $g ) { $go2[ $g ] = $g; }
						woocommerce_wp_select( array( 'id' => '_ebay_export_grade_value_tcg', 'label' => __( 'Grade', 'tcgiant-sync' ), 'options' => $go2, 'value' => 'tcg' === $item_type ? $grade_val : '' ) );
					?></div>
					<div id="tcgiant-graded-coins-fields" style="<?php echo ( 'graded' !== $cond_type || 'coins' !== $item_type ) ? 'display:none;' : ''; ?>"><?php
						$co1 = array( '' => __( '-- Select grader --', 'tcgiant-sync' ) );
						foreach ( TCGiant_Sync_Catalog::GRADERS_COINS as $gn => $gi ) { $co1[ $gi ] = $gn; }
						woocommerce_wp_select( array( 'id' => '_ebay_export_grader_id_coins', 'label' => __( 'Professional Grader', 'tcgiant-sync' ), 'options' => $co1, 'value' => 'coins' === $item_type ? $grader_id : '' ) );
						$co2 = array( '' => __( '-- Select grade --', 'tcgiant-sync' ) );
						foreach ( TCGiant_Sync_Catalog::GRADES_COINS as $g ) { $co2[ $g ] = $g; }
						woocommerce_wp_select( array( 'id' => '_ebay_export_grade_value_coins', 'label' => __( 'Grade', 'tcgiant-sync' ), 'options' => $co2, 'value' => 'coins' === $item_type ? $grade_val : '' ) );
					?></div>
					<div id="tcgiant-graded-shared-fields" style="<?php echo ( 'graded' !== $cond_type || empty( $item_type ) ) ? 'display:none;' : ''; ?>"><?php
						woocommerce_wp_text_input( array( 'id' => '_ebay_export_cert_number', 'label' => __( 'Cert Number', 'tcgiant-sync' ), 'placeholder' => __( 'e.g. 12345678', 'tcgiant-sync' ), 'value' => $cert_num, 'desc_tip' => true, 'description' => __( 'The certification/slab number from the grading company.', 'tcgiant-sync' ) ) );
					?></div>
					<div id="tcgiant-coins-year-field" style="<?php echo 'coins' !== $item_type ? 'display:none;' : ''; ?>"><?php
						woocommerce_wp_text_input( array( 'id' => '_ebay_export_coin_year', 'label' => __( 'Year', 'tcgiant-sync' ), 'placeholder' => __( 'e.g. 1921', 'tcgiant-sync' ), 'value' => $coin_year, 'desc_tip' => true, 'description' => __( 'The year of the coin. Required by eBay for all Coins & Paper Money categories.', 'tcgiant-sync' ) ) );
					?></div>
					<div id="tcgiant-ungraded-tcg-fields" style="<?php echo ( 'ungraded' !== $cond_type || 'tcg' !== $item_type ) ? 'display:none;' : ''; ?>"><?php
						$uo1 = array( '' => __( '-- Select condition --', 'tcgiant-sync' ) );
						foreach ( TCGiant_Sync_Catalog::UNGRADED_TCG as $uid => $ul ) { $uo1[ $uid ] = $ul; }
						woocommerce_wp_select( array( 'id' => '_ebay_export_ungraded_condition_tcg', 'label' => __( 'Condition', 'tcgiant-sync' ), 'options' => $uo1, 'value' => 'tcg' === $item_type ? $ungraded : '' ) );
					?></div>
					<div id="tcgiant-ungraded-coins-fields" style="<?php echo ( 'ungraded' !== $cond_type || 'coins' !== $item_type ) ? 'display:none;' : ''; ?>"><?php
						$uo2 = array( '' => __( '-- Select condition --', 'tcgiant-sync' ) );
						foreach ( TCGiant_Sync_Catalog::UNGRADED_COINS as $uid => $ul ) { $uo2[ $uid ] = $ul; }
						woocommerce_wp_select( array( 'id' => '_ebay_export_ungraded_condition_coins', 'label' => __( 'Condition', 'tcgiant-sync' ), 'options' => $uo2, 'value' => 'coins' === $item_type ? $ungraded : '' ) );
					?></div>
				</div>
				<?php
				// The per-product condition, for item types eBay describes with a plain
				// ConditionID rather than with grading descriptors.
				//
				// This control existed until v1.5.1 and went out with the grading
				// rewrite. Nothing replaced it, and v1.7.5 then added the "All Other"
				// item type - whose condition is sent ONLY as a ConditionID - so a shop
				// selling anything but cards and coins has had a single condition for
				// its whole catalogue ever since. A networking retailer told us so:
				// their used switches would have gone up described as New.
				//
				// The Push and Verify buttons never stopped posting this field, so with
				// nothing rendering it they were posting an empty string and wiping
				// whatever was stored. Rendering it fixes that by itself.
				// The list without eBay's media-only four (TCGiant_Sync_Catalog::
				// plain_conditions(), which the bulk edit offers too, 3.39.0).
				$legacy_conditions = array( '' => __( '-- use the store default --', 'tcgiant-sync' ) ) + TCGiant_Sync_Catalog::plain_conditions();
				?>
				<div id="tc-legacy-condition-wrapper" style="<?php echo 'other' === $item_type ? '' : 'display:none;'; ?>">
					<?php
					woocommerce_wp_select( array(
						'id'          => '_ebay_export_condition_id',
						'label'       => __( 'Condition', 'tcgiant-sync' ),
						'options'     => $legacy_conditions,
						'value'       => $cond_id_override,
						'description' => __( 'This product only. Left on the store default, it follows Settings.', 'tcgiant-sync' ),
						'desc_tip'    => true,
					) );
					?>
				</div>
			</div>
		</div>

		<?php // == STEP 4: LISTING OPTIONS == ?>
		<div class="tc-ebay-section" id="tc-section-listing-options">
			<div class="tc-ebay-section-head <?php echo ! empty( $item_type ) ? 'open' : ''; ?>" data-target="tc-body-listing-options">
				<span class="dashicons dashicons-arrow-right-alt2"></span>
				<span><?php esc_html_e( '4. Listing Options', 'tcgiant-sync' ); ?></span>
				<span id="tc-step4-summary" style="font-weight:400;color:#888;font-size:12px;margin-left:auto;"><?php
					$lt = $merged_settings['listing_type'] ?? 'FixedPriceItem';
					$ld = $merged_settings['listing_duration'] ?? 'GTC';
					$lt_label = TCGiant_Sync_Catalog::LISTING_TYPES[ $lt ] ?? $lt;
					$ld_label = TCGiant_Sync_Catalog::LISTING_DURATIONS[ $ld ] ?? $ld;
					echo esc_html( $lt_label . ' · ' . $ld_label );
				?></span>
			</div>
			<div class="tc-ebay-section-body <?php echo ! empty( $item_type ) ? 'open' : ''; ?>" id="tc-body-listing-options">
				<?php
				// Listing Type.
				woocommerce_wp_select( array(
					'id'      => '_ebay_export_listing_type',
					'label'   => __( 'Listing Type', 'tcgiant-sync' ),
					'options' => array_merge(
						array( '' => __( '-- use profile setting --', 'tcgiant-sync' ) ),
						TCGiant_Sync_Catalog::LISTING_TYPES
					),
					'value'   => $listing_type_override,
				) );

				// Listing Duration.
				woocommerce_wp_select( array(
					'id'      => '_ebay_export_listing_duration',
					'label'   => __( 'Listing Duration', 'tcgiant-sync' ),
					'options' => array_merge(
						array( '' => __( '-- use profile setting --', 'tcgiant-sync' ) ),
						TCGiant_Sync_Catalog::LISTING_DURATIONS
					),
					'value'   => $listing_dur_override,
				) );

				// Shipping Policy Override.
				$fulfillment_policies = array( '' => __( '-- use profile setting --', 'tcgiant-sync' ) );
				$cached_policies = array( 'fulfillment' => get_option( 'tcgiant_export_policies_fulfillment', array() ) );
				if ( ! empty( $cached_policies['fulfillment'] ) && is_array( $cached_policies['fulfillment'] ) ) {
					foreach ( $cached_policies['fulfillment'] as $fp ) {
						if ( ! empty( $fp['id'] ) ) {
							$fulfillment_policies[ $fp['id'] ] = $fp['name'] ?? $fp['id'];
						}
					}
				}
				// Also include the currently-saved policy if it wasn't in the cache.
				if ( ! empty( $fulfillment_override ) && ! isset( $fulfillment_policies[ $fulfillment_override ] ) ) {
					$fulfillment_policies[ $fulfillment_override ] = $fulfillment_override;
				}
				woocommerce_wp_select( array(
					'id'          => '_ebay_export_fulfillment_policy',
					'label'       => __( 'Shipping Policy', 'tcgiant-sync' ),
					'options'     => $fulfillment_policies,
					'value'       => $fulfillment_override,
					'desc_tip'    => true,
					'description' => __( 'Override the global shipping/fulfillment policy for this product. Fetch policies from the Settings page first.', 'tcgiant-sync' ),
				) );
				?>
				<p style="margin:4px 0 0;font-size:11px;color:#888;padding-left:12px;">
					<?php esc_html_e( 'eBay rules: Fixed Price listings always run until cancelled. Auctions support 1, 3, 5, 7, or 10 Days.', 'tcgiant-sync' ); ?>
				</p>
				<?php if ( ! empty( $ebay_item_id ) ) : ?>
					<?php // Whose values this listing's pushes send (3.28.8). ?>
					<p class="form-field" style="margin:8px 0 0;padding-left:12px;">
						<?php // As it is shown - a choice of the shop's included - and posted back, so a save tells a box left as it was from one changed (3.29.1). ?>
						<?php $follow_shown = TCGiant_Sync_Ebay_Live::follows_defaults( $product_id ); ?>
						<input type="hidden" name="_ebay_export_follow_defaults_shown" value="1">
						<input type="hidden" id="_ebay_export_follow_defaults_was" name="_ebay_export_follow_defaults_was" value="<?php echo $follow_shown ? '1' : '0'; ?>">
						<label for="_ebay_export_follow_defaults" style="float:none;width:auto;margin:0;">
							<input type="checkbox" id="_ebay_export_follow_defaults" name="_ebay_export_follow_defaults" value="1" <?php checked( $follow_shown ); ?>>
							<?php esc_html_e( 'Send my shop defaults (category, condition, business policies, location, handling time) to eBay with this listing', 'tcgiant-sync' ); ?>
						</label>
						<span style="display:block;margin-top:2px;font-size:11px;color:#888;"><?php esc_html_e( 'Unticked, an Update leaves the listing\'s own values on eBay as they are, and sends only what you set here for this product. A listing imported from eBay starts unticked; one pushed from here starts ticked.', 'tcgiant-sync' ); ?></span>
						<?php if ( '' === (string) get_post_meta( $product_id, TCGiant_Sync_Ebay_Live::FOLLOW_META, true ) && TCGiant_Sync_Ebay_Live::UNKNOWN === TCGiant_Sync_Ebay_Live::origin( $product_id ) ) : ?>
							<?php // Not known yet who made it (3.28.8): said, and what the push does about it. ?>
							<span id="tc-origin-unknown" style="display:block;margin-top:2px;font-size:11px;color:#996800;"><?php echo esc_html( TCGiant_Sync_Exporter::read_held( (string) $ebay_item_id )
								? __( 'Whether this listing was imported from eBay or pushed from here is not known yet, and eBay could not be asked in the last hour: an Update until then sends only what you set here for this product. It is asked again at an Update after the hour.', 'tcgiant-sync' )
								: __( 'Whether this listing was imported from eBay or pushed from here is not known yet: its next Update asks eBay first, with one call, when the listing started, and goes by that. Until then it is treated as imported.', 'tcgiant-sync' ) ); ?></span>
						<?php endif; ?>
					</p>
				<?php endif; ?>
			</div>
		</div>

		<?php
		// == eBay PRICE: what a push sends eBay, and the product's own (3.29.0) ==
		if ( $product ) {
			TCGiant_Sync_Ebay_Price::render_product_section( $product );
		}

		// == STOCK ON eBay: "Keep back from eBay" and "Show at most on eBay",
		// the product's own (3.45.0) ==
		if ( $product && TCGiant_Sync_Stock_Buffer::available() ) {
			TCGiant_Sync_Stock_Buffer::render_product_section( $product );
		}

		// == PRODUCT IDENTIFIER: its UPC, EAN or ISBN, or none (3.30.3) ==
		if ( $product ) {
			TCGiant_Sync_Identifiers::render_product_section( $product );
		}

		// == MORE LISTING OPTIONS: subtitle, condition note, second category,
		// an auction's Buy It Now and reserve, Brand and MPN (3.38.0) ==
		if ( $product ) {
			TCGiant_Sync_Listing_Options::render_product_section( $product, (string) ( $global_settings['export_listing_type'] ?? 'FixedPriceItem' ) );
		}
		?>

		<?php // == STEP 5: ITEM SPECIFICS ==
			  $entered_specifics = get_post_meta( $product_id, '_ebay_export_specifics', true );
			  $entered_count     = is_array( $entered_specifics ) ? count( $entered_specifics ) : 0;
		?>
		<div class="tc-ebay-section" id="tc-section-aspects">
			<div class="tc-ebay-section-head" data-target="tc-body-aspects">
				<span class="dashicons dashicons-arrow-right-alt2"></span>
				<span><?php esc_html_e( '5. Item Specifics', 'tcgiant-sync' ); ?></span>
				<span id="tc-step5-summary" style="font-weight:400;color:#888;font-size:12px;margin-left:auto;"><?php
					echo esc_html(
						$entered_count > 0
							? sprintf( __( '%d filled in here', 'tcgiant-sync' ), $entered_count )
							: __( 'Not checked', 'tcgiant-sync' )
					);
				?></span>
			</div>
			<div class="tc-ebay-section-body" id="tc-body-aspects">
				<p style="margin:0 0 8px;font-size:12px;color:#666;">
					<?php esc_html_e( 'eBay requires particular item specifics for each category and refuses a listing that is missing one. This asks eBay which your category needs, and shows what would be sent for each.', 'tcgiant-sync' ); ?>
				</p>
				<button type="button" class="button" id="tc-check-aspects-btn" data-product-id="<?php echo esc_attr( $product_id ); ?>" style="font-size:12px;padding:3px 12px;"><?php esc_html_e( 'Check required item specifics', 'tcgiant-sync' ); ?></button>
				<span id="tc-aspects-status" style="margin-left:8px;font-size:12px;color:#555;"></span>
				<div id="tc-aspect-rows" style="margin-top:10px;"></div>
			</div>
		</div>

		<?php
		// == LISTING TEMPLATE ==
		if ( class_exists( 'TCGiant_Sync_Template_Admin' ) ) {
			TCGiant_Sync_Template_Admin::render_product_fields( $product_id );
		}
		?>

		<?php // == STEP 6: READINESS + PUSH ==
			  $checks = array();
			  // What a push sends: a revise keeps a retired ID (F2, 3.28.1).
			  $sent_settings = $revises ? TCGiant_Sync_Exporter::keep_listing_category( $merged_settings ) : $merged_settings;
			  $sent_cat      = (string) ( $sent_settings['category_id'] ?? '' );
			  // A listing the push could not read in the last hour is not read
			  // again until then (3.28.8): said as the push does meanwhile -
			  // refused where the value it waits on decides it, and otherwise
			  // sent without the product's partial condition.
			  $tc_held = $revises && TCGiant_Sync_Exporter::live_unknown_groups( $sent_settings ) && TCGiant_Sync_Exporter::read_held( (string) $ebay_item_id );
			  if ( $tc_held ) {
				  $sent_settings['_live_read_failed'] = true;
			  }
			  // An imported listing's Update leaves its category, condition and
			  // business policies as they are on eBay unless this product sets
			  // its own (3.28.8): said as such, never as missing.
			  $keeps_live = function ( $group ) use ( $revises, $sent_settings ) {
				  return $revises && ! TCGiant_Sync_Exporter::sends( $sent_settings, $group, true );
			  };
			  $as_on_ebay = __( 'as it is on eBay', 'tcgiant-sync' );
			  // Category
			  $tc_cat_at = count( $checks );
			  if ( $keeps_live( 'category' ) ) {
				  $tc_path  = (string) ( $sent_settings['category_name'] ?? '' );
				  $tc_parts = explode( ':', $tc_path );
				  $tc_leaf  = trim( (string) end( $tc_parts ) );
				  $checks[] = array( 'ok' => true, 'label' => sprintf( __( 'Category: %s', 'tcgiant-sync' ), 'live' === ( $sent_settings['_source']['category'] ?? '' ) && '' !== $sent_cat ? $as_on_ebay . ' - ' . ( '' !== $tc_leaf ? $tc_leaf . ' (' . $sent_cat . ')' : $sent_cat ) : $as_on_ebay ) );
			  } elseif ( ! empty( $cat_retired['from'] ) && $revises ) {
				  // Sent as it is, as eBay does not move a live listing: said, not refused.
				  $cd = sprintf( __( '%1$s (%2$s) - its eBay listing stays in this category, which eBay US does not file single trading cards under: to move it to %3$s (%4$s), end the listing and push again', 'tcgiant-sync' ), TCGiant_Sync_Catalog::RETIRED_CATEGORY_LABELS[ $cat_retired['from'] ] ?? $cat_retired['from'], $cat_retired['from'], TCGiant_Sync_Catalog::CARD_CATEGORY_NAMES[ $cat_retired['to'] ] ?? $cat_retired['to'], $cat_retired['to'] );
				  $checks[] = array( 'ok' => true, 'warn' => true, 'label' => sprintf( __( 'Category: %s', 'tcgiant-sync' ), $cd ) );
			  } elseif ( ! empty( $cat_retired['from'] ) ) {
				  // The retired ID's stored name is not the category sent.
				  $cd = sprintf( __( '%1$s (%2$s), in place of the retired %3$s', 'tcgiant-sync' ), TCGiant_Sync_Catalog::CARD_CATEGORY_NAMES[ $eff_cat ] ?? $eff_cat, $eff_cat, $cat_retired['from'] );
				  $mm = ! empty( $merged_settings['_category_mismatch'] );
				  $checks[] = array( 'ok' => ! $mm, 'label' => $mm ? sprintf( __( 'Category: %s - item type mismatch', 'tcgiant-sync' ), $cd ) : sprintf( __( 'Category: %s', 'tcgiant-sync' ), $cd ) );
			  } elseif ( '' !== TCGiant_Sync_Catalog::coin_parent_problem( $eff_cat ) ) {
				  // A coin parent, which eBay refuses as a listing's category (3.28.5):
				  // a new listing is refused it; a revise of the live one sends it.
				  // An Item Type that is not coins is still said, as a push refuses it.
				  $mm = ! empty( $merged_settings['_category_mismatch'] );
				  $checks[] = array( 'ok' => $revises && ! $mm, 'warn' => $revises && ! $mm, 'label' => sprintf( __( 'Category: %s', 'tcgiant-sync' ), TCGiant_Sync_Catalog::coin_parent_problem( $eff_cat ) ) . ( $mm ? __( ' - item type mismatch', 'tcgiant-sync' ) : '' ) );
			  } elseif ( ! empty( $eff_cat ) ) {
				  $cd = $cat_name_saved ? $cat_name_saved . ' (' . $eff_cat . ')' : $eff_cat;
				  $mm = ! empty( $merged_settings['_category_mismatch'] );
				  $checks[] = array( 'ok' => ! $mm, 'label' => $mm ? sprintf( __( 'Category: %s - item type mismatch', 'tcgiant-sync' ), $cd ) : sprintf( __( 'Category: %s', 'tcgiant-sync' ), $cd ) );
			  } else { $checks[] = array( 'ok' => false, 'label' => __( 'Category: Not set', 'tcgiant-sync' ) ); }
			  // Condition
			  $cte = $merged_settings['condition_type'] ?? ''; $ite = $merged_settings['item_type'] ?? '';
			  $tc_cond_at = count( $checks );
			  if ( $keeps_live( 'condition' ) ) {
				  $checks[] = array( 'ok' => true, 'label' => 'Condition: ' . $as_on_ebay );
			  } elseif ( 'other' === $ite ) {
				  // "All Other" uses simple ConditionID, no grading required.
				  $conditions = TCGiant_Sync_Catalog::CONDITIONS;
				  $cond_id    = $merged_settings['condition_id'] ?? '1000';
				  $cond_label = $conditions[ $cond_id ] ?? $cond_id;
				  // Was true whatever the condition said, so an id no longer on eBay's
				  // list - or one of the four it accepts only on books, film, music and
				  // games - went through as a green tick.
				  $cond_known = isset( $conditions[ $cond_id ] );
				  if ( ! $cond_known ) {
					  $cond_label .= ' - not a condition eBay publishes';
				  } elseif ( in_array( (string) $cond_id, TCGiant_Sync_Catalog::CONDITIONS_MEDIA_ONLY, true ) ) {
					  $cond_label .= ' - eBay accepts this one only on books, film, music and games';
				  }
				  $checks[] = array( 'ok' => $cond_known, 'label' => 'Condition: ' . $cond_label );
			  } elseif ( ! empty( $cte ) ) {
				  $cw = false;
				  if ( 'graded' === $cte ) {
					  $gi = $merged_settings['grader_id'] ?? ''; $gv = $merged_settings['grade_value'] ?? '';
					  $gm = 'coins' === $ite ? TCGiant_Sync_Catalog::GRADERS_COINS : TCGiant_Sync_Catalog::GRADERS_TCG;
					  $gn = $gi ? array_search( $gi, $gm, true ) : '';
					  $cl = 'Graded' . ( $gn ? ' - ' . $gn : '' ) . ( $gv ? ' ' . $gv : '' );
					  $co = ! empty( $gi ) && ! empty( $gv );
					  if ( ! $co ) { $cl .= ' - grader and grade required'; }
				  } else {
					  $uv = $merged_settings['ungraded_condition'] ?? '';
					  $um = 'coins' === $ite ? TCGiant_Sync_Catalog::UNGRADED_COINS : TCGiant_Sync_Catalog::UNGRADED_TCG;
					  $cl = 'Ungraded' . ( isset( $um[ $uv ] ) ? ' - ' . $um[ $uv ] : '' );
					  $co = ! empty( $uv );
					  if ( ! $co ) { $cl .= ' - condition required'; }
				  }
				  // eBay's table for trading cards (3.28.1), in the category a push
				  // sends: their details go only in its three single-card categories.
				  // Elsewhere a new listing is refused, in the push's words (3.28.5);
				  // a revise of the live listing, or a push on a site whose card
				  // categories were not checked, sends the item without them. Some
				  // graders and conditions it lists in only one or two of them; one
				  // it does not list goes all the same, as the table is behind eBay's
				  // own data, and is said.
				  if ( $co && '' !== $sent_cat && TCGiant_Sync_Exporter::takes_card_descriptors( $sent_settings ) ) {
					  $cp = TCGiant_Sync_Exporter::card_category_problem( $sent_settings );
					  if ( '' !== $cp && ! $revises ) {
						  $co = false; $cl .= ' - ' . $cp;
					  } elseif ( ! in_array( $sent_cat, TCGiant_Sync_Exporter::DESCRIPTOR_CATEGORIES_TCG, true ) ) {
						  $cw = true; $cl .= ' - ' . __( 'sent without card details: this category takes none', 'tcgiant-sync' );
					  } elseif ( 'graded' === $cte && ! TCGiant_Sync_Exporter::grader_valid_in( $gi, $sent_cat ) ) {
						  $cw = true; $cl .= ' - eBay\'s table of card graders does not list it for this category: sent as it is, eBay may refuse it';
					  } elseif ( 'graded' !== $cte && '' !== TCGiant_Sync_Exporter::ungraded_pair( $sent_settings ) ) {
						  // The shop's default goes as its pair (decision 17, 3.28.8).
						  $cw = true; $cl .= ' - ' . sprintf( __( 'eBay\'s table of card conditions does not list the default for this category: sent as %s', 'tcgiant-sync' ), TCGiant_Sync_Catalog::UNGRADED_TCG[ TCGiant_Sync_Exporter::ungraded_pair( $sent_settings ) ] ?? '' );
					  } elseif ( 'graded' !== $cte && ! TCGiant_Sync_Exporter::ungraded_valid_in( $uv, $sent_cat ) ) {
						  $cw = true; $cl .= ' - eBay\'s table of card conditions does not list it for this category: sent as it is, eBay may refuse it';
					  }
				  }
				  $checks[] = array( 'ok' => $co, 'warn' => $cw, 'label' => 'Condition: ' . $cl );
			  } else { $checks[] = array( 'ok' => false, 'label' => __( 'Condition: Not set', 'tcgiant-sync' ) ); }
			  // An imported listing's Update that sends its category or
			  // condition is held to the pair the listing will have (3.28.8),
			  // as the push refuses it: never a tick for a half not known.
			  $tc_pair = $revises ? TCGiant_Sync_Exporter::revise_pair_problems( $sent_settings ) : array();
			  foreach ( $tc_pair as $tc_group => $tc_problem ) {
				  $checks[ 'category' === $tc_group ? $tc_cat_at : $tc_cond_at ] = array( 'ok' => false, 'label' => 'category' === $tc_group ? sprintf( __( 'Category: %s', 'tcgiant-sync' ), $tc_problem ) : 'Condition: ' . $tc_problem );
			  }
			  // One the push reads from eBay first, with one call, and then
			  // checks (3.28.8): said, not a tick and not a refusal.
			  $tc_unread      = $revises ? TCGiant_Sync_Exporter::live_unknown_groups( $sent_settings ) : array();
			  $tc_unread_says = __( 'not read from eBay yet - the push reads this listing first, with one call, and checks it then', 'tcgiant-sync' );
			  foreach ( array_intersect( $tc_unread, array( 'category', 'condition' ) ) as $tc_group ) {
				  if ( $tc_held ) {
					  // Refused for it above, as the push is; or a partial
					  // condition of the product's own, left out.
					  if ( 'condition' === $tc_group && ! isset( $tc_pair['condition'] ) ) {
						  $checks[ $tc_cond_at ] = array( 'ok' => true, 'warn' => true, 'label' => 'Condition: ' . ( TCGiant_Sync_Exporter::goes_without_read( $sent_settings )
							  ? __( 'eBay\'s condition could not be read in the last hour, so this product\'s partial condition is not sent - the rest of the Update goes, and the listing is read again after the hour', 'tcgiant-sync' )
							  : __( 'eBay\'s condition could not be read in the last hour, so this product\'s partial condition is not sent; the listing is read again after the hour', 'tcgiant-sync' ) ) );
					  }
					  continue;
				  }
				  $checks[ 'category' === $tc_group ? $tc_cat_at : $tc_cond_at ] = array( 'ok' => true, 'warn' => true, 'label' => 'category' === $tc_group ? sprintf( __( 'Category: %s', 'tcgiant-sync' ), $tc_unread_says ) : 'Condition: ' . $tc_unread_says );
			  }
			  // eBay Motors (3.28.9): which site a push lists on, as far as is
			  // known here without asking eBay, and what it refuses there, in
			  // the push's words. What only eBay can say - the tree of a
			  // category not learnt yet, the conditions it takes - the push
			  // reads first.
			  $sent_settings['_request_site'] = TCGiant_Sync_Motors::request_site( $sent_settings, $revises );
			  $tc_motors = TCGiant_Sync_Motors::problems( $sent_settings, ! $revises );
			  if ( isset( $tc_motors['category'] ) ) {
				  $checks[ $tc_cat_at ] = array( 'ok' => false, 'label' => sprintf( __( 'Category: %s', 'tcgiant-sync' ), $tc_motors['category'] ) );
			  } elseif ( TCGiant_Sync_Motors::SITE === $sent_settings['_request_site'] && isset( $checks[ $tc_cat_at ]['label'] ) ) {
				  $checks[ $tc_cat_at ]['label'] .= ' - ' . __( 'on eBay Motors', 'tcgiant-sync' );
			  }
			  if ( isset( $tc_motors['condition'] ) ) {
				  $checks[ $tc_cond_at ] = array( 'ok' => false, 'label' => 'Condition: ' . $tc_motors['condition'] );
			  }
			  // Policies
			  $hp = ! empty( $merged_settings['fulfillment_policy_id'] ) && ! empty( $merged_settings['return_policy_id'] ) && ! empty( $merged_settings['payment_policy_id'] );
			  $tc_policies = $revises ? TCGiant_Sync_Exporter::policies_unknown_problem( $sent_settings ) : '';
			  if ( '' !== $tc_policies ) {
				  // Its own shipping policy beside two not known (3.28.8).
				  $checks[] = array( 'ok' => false, 'label' => sprintf( __( 'Business Policies: %s', 'tcgiant-sync' ), $tc_policies ) );
			  } elseif ( $revises && isset( $sent_settings['_policies_ignored'] ) ) {
				  // A listing that does not use business policies, or not all
				  // three (Q11): the product's own shipping policy is not applied.
				  $checks[] = array( 'ok' => true, 'warn' => true, 'label' => array() === $sent_settings['_policies_ignored']
					  ? __( 'Business Policies: this listing doesn\'t use business policies, so the product\'s shipping policy is not applied - its shipping and returns stay as they are on eBay', 'tcgiant-sync' )
					  : __( 'Business Policies: this listing has only some of the three business policies, which eBay changes only together, so the product\'s shipping policy is not applied - its policies stay as they are on eBay', 'tcgiant-sync' ) );
			  } elseif ( in_array( 'policies', $tc_unread, true ) ) {
				  $checks[] = array( 'ok' => true, 'warn' => true, 'label' => sprintf( __( 'Business Policies: %s', 'tcgiant-sync' ), $tc_unread_says ) );
			  } elseif ( $keeps_live( 'policies' ) ) {
				  $checks[] = array( 'ok' => true, 'label' => __( 'Business Policies: as they are on eBay', 'tcgiant-sync' ) );
			  } else {
				  $checks[] = array( 'ok' => $hp, 'label' => $hp ? __( 'Business Policies: Configured', 'tcgiant-sync' ) : __( 'Business Policies: Missing - configure in Settings', 'tcgiant-sync' ) );
			  }
			  if ( isset( $tc_motors['policies'] ) ) {
				  $checks[] = array( 'ok' => false, 'label' => sprintf( __( 'Business Policies: %s', 'tcgiant-sync' ), $tc_motors['policies'] ) );
			  }
			  // Images
			  $ii = $product ? array_filter( array_merge( array( $product->get_image_id() ), $product->get_gallery_image_ids() ) ) : array();
			  $io = count( $ii ) > 0;
			  $checks[] = array( 'ok' => $io, 'label' => $io ? sprintf( __( 'Images: %d photo(s)', 'tcgiant-sync' ), count( $ii ) ) : __( 'Images: No photos - eBay requires at least 1', 'tcgiant-sync' ) );
			  // Title
			  $tl = $product ? mb_strlen( $product->get_name() ) : 0;
			  $checks[] = array( 'ok' => $tl <= 80 && $tl > 0, 'label' => sprintf( __( 'Title: %d/80 characters', 'tcgiant-sync' ), $tl ) . ( $tl > 80 ? ' - will be truncated' : '' ) );
			  $all_ok = true;
			  foreach ( $checks as $c ) { if ( ! $c['ok'] ) { $all_ok = false; break; } }
		?>
		<div class="tc-ebay-section" id="tc-section-push">
			<div class="tc-ebay-section-head open" data-target="tc-body-push">
				<span class="dashicons dashicons-arrow-right-alt2"></span>
				<span><?php esc_html_e( '6. Push to eBay', 'tcgiant-sync' ); ?></span>
			</div>
			<div class="tc-ebay-section-body open" id="tc-body-push">
				<div class="tc-readiness <?php echo $all_ok ? '' : 'has-issues'; ?>">
					<div class="tc-readiness-title" style="color:<?php echo $all_ok ? '#1e7e34' : '#721c24'; ?>;"><?php echo $all_ok ? '&#10004; ' . esc_html__( 'Ready to push', 'tcgiant-sync' ) : '&#9888; ' . esc_html__( 'Not ready - fix issues above', 'tcgiant-sync' ); ?></div>
					<?php foreach ( $checks as $c ) : ?>
						<?php $c_warn = $c['ok'] && ! empty( $c['warn'] ); ?>
						<div class="tc-readiness-check" style="color:<?php echo $c_warn ? '#8a6d3b' : ( $c['ok'] ? '#333' : '#721c24' ); ?>;"><?php echo $c_warn ? '<span style="color:#c8a44a;">&#9679;</span>' : ( $c['ok'] ? '<span style="color:#1e7e34;">&#10004;</span>' : '<span style="color:#dc3545;">&#10008;</span>' ); ?> <?php echo esc_html( $c['label'] ); ?></div>
					<?php endforeach; ?>
					<div class="tc-readiness-check" id="tc-readiness-aspects" style="color:#8a6d3b;"><span style="color:#c8a44a;">&#9679;</span> <?php esc_html_e( 'Item specifics: not checked - open Item Specifics above', 'tcgiant-sync' ); ?></div>
					<?php
					// Advisory, and deliberately not one of $checks: a missing weight only
					// matters when this shop has asked for weights to be sent, and even
					// then only if the eBay policy works postage out from one - which
					// cannot be seen from here. So it says its piece without failing the box.
					if ( ! empty( $merged_settings['send_package_details'] ) && $product && ! $product->is_type( 'variable' ) ) :
						$pkg_weight = (float) $product->get_weight();
						?>
						<div class="tc-readiness-check" style="color:<?php echo $pkg_weight > 0 ? '#333' : '#8a6d3b'; ?>;">
							<?php if ( $pkg_weight > 0 ) : ?>
								<span style="color:#1e7e34;">&#10004;</span>
								<?php
								/* translators: 1: weight, 2: unit */
								echo esc_html( sprintf( __( 'Package weight: %1$s %2$s', 'tcgiant-sync' ), $pkg_weight, get_option( 'woocommerce_weight_unit', 'kg' ) ) );
								?>
							<?php else : ?>
								<span style="color:#c8a44a;">&#9679;</span>
								<?php esc_html_e( 'Package weight: not set, and your settings send weights to eBay. A postage policy that calculates from weight needs one.', 'tcgiant-sync' ); ?>
							<?php endif; ?>
						</div>
					<?php endif; ?>
				</div>
				<?php $bl = ! empty( $ebay_item_id ) ? __( 'Update eBay Listing', 'tcgiant-sync' ) : __( 'Push to eBay', 'tcgiant-sync' ); ?>
				<div style="display:flex;gap:8px;align-items:center;margin-top:4px;">
					<button type="button" id="tcgiant-push-btn" class="button button-primary" data-product-id="<?php echo esc_attr( $product_id ); ?>" style="font-size:13px;padding:4px 16px;"><span class="dashicons dashicons-upload" style="font-size:16px;width:16px;height:16px;vertical-align:middle;margin-right:4px;"></span><?php echo esc_html( $bl ); ?></button>
					<?php if ( empty( $ebay_item_id ) ) : ?>
					<button type="button" id="tcgiant-verify-btn" class="button" data-product-id="<?php echo esc_attr( $product_id ); ?>" style="font-size:12px;padding:4px 12px;" title="<?php esc_attr_e( 'Test listing without creating it — shows fees and catches errors', 'tcgiant-sync' ); ?>"><span class="dashicons dashicons-visibility" style="font-size:14px;width:14px;height:14px;vertical-align:middle;margin-right:3px;"></span><?php esc_html_e( 'Verify', 'tcgiant-sync' ); ?></button>
					<?php endif; ?>
				</div>
				<?php if ( empty( $ebay_item_id ) ) : ?>
				<?php
				// The key is TCGiant_Sync_Listing_Link::UNLINKED_META's.
				$unlinked_from = empty( get_post_meta( $product_id, '_ebay_unlinked_from', true ) ) ? null : TCGiant_Sync_Listing_Link::unlinked_from( $product_id );
				?>
				<div style="margin-top:10px;padding-top:8px;border-top:1px solid #e5e5e5;">
					<?php if ( null !== $unlinked_from ) : ?>
					<p class="tc-unlinked-from" style="margin:0 0 6px;font-size:12px;color:#b32d2e;">
						<?php
						// The live listing an Unlink left on eBay (3.53.0): a push
						// asks eBay about it first, and is refused while it is live.
						echo esc_html( sprintf(
							/* translators: 1: eBay item number, 2: the date it was unlinked */
							__( 'Unlinked from eBay listing %1$s on %2$s, while it was still live. Link it back with that number, or end it on eBay before pushing this product as a new listing.', 'tcgiant-sync' ),
							$unlinked_from['item'],
							date_i18n( get_option( 'date_format' ), $unlinked_from['at'] )
						) );
						?>
					</p>
					<?php endif; ?>
					<p style="margin:0 0 6px;font-size:11px;color:#666;">
						<?php esc_html_e( 'Already listed this on eBay yourself? Pushing would create a second listing - the only thing compared is the eBay item number stored here, and this product has none. Give it that number instead and pushing will update your existing listing.', 'tcgiant-sync' ); ?>
					</p>
					<div style="display:flex;gap:6px;align-items:center;">
						<input type="text" id="tc-link-item-id" autocomplete="off" value="<?php echo esc_attr( null !== $unlinked_from ? $unlinked_from['item'] : '' ); ?>" placeholder="<?php esc_attr_e( 'eBay item number', 'tcgiant-sync' ); ?>" style="max-width:180px;font-size:12px;">
						<button type="button" class="button" id="tc-link-ebay-btn" data-product-id="<?php echo esc_attr( $product_id ); ?>" style="font-size:12px;padding:3px 12px;"><?php esc_html_e( 'Link to this listing', 'tcgiant-sync' ); ?></button>
					</div>
					<span id="tc-link-status" style="display:block;margin-top:6px;font-size:12px;color:#555;"></span>
				</div>
				<?php else : ?>
				<div style="margin-top:10px;padding-top:8px;border-top:1px solid #e5e5e5;">
					<span style="font-size:11px;color:#666;">
						<?php
						/* translators: %s: eBay Item ID */
						printf( esc_html__( 'Linked to eBay listing %s.', 'tcgiant-sync' ), '<code>' . esc_html( $ebay_item_id ) . '</code>' );
						?>
					</span>
					<?php
					// What the Unlink button asks first (3.53.0), judged here, so
					// the script holds no judgement of its own: a live listing is
					// left for sale on eBay, and the product is not pushed as a new
					// listing while it is. Not one another product shares: that
					// one keeps it, the Unlink handler keeps no mark, and the
					// button asks what the products list's Unlink asks.
					if ( TCGiant_Sync_Listing_Link::find_products_sharing_item_id( $product_id, $ebay_item_id ) ) {
						$unlink_confirm = self::shared_unlink_confirm( $ebay_item_id );
					} elseif ( $has_ended ) {
						$unlink_confirm = sprintf(
							/* translators: %s: eBay item number */
							__( 'Forget the link to eBay listing %s? The listing itself is not changed.', 'tcgiant-sync' ),
							$ebay_item_id
						);
					} else {
						$unlink_confirm = sprintf(
							/* translators: %s: eBay item number */
							__( 'eBay listing %s is still live. Unlinking leaves it for sale on eBay, and this product can\'t be pushed as a new listing until that listing has ended or is linked to a product again. To stop selling it, use End Listing instead. Unlink anyway?', 'tcgiant-sync' ),
							$ebay_item_id
						);
					}
					?>
					<button type="button" class="button" id="tc-unlink-ebay-btn" data-product-id="<?php echo esc_attr( $product_id ); ?>" data-confirm="<?php echo esc_attr( $unlink_confirm ); ?>" style="font-size:11px;padding:2px 10px;margin-left:6px;"><?php esc_html_e( 'Unlink', 'tcgiant-sync' ); ?></button>
					<p style="margin:4px 0 0;font-size:11px;color:#888;">
						<?php esc_html_e( 'Unlinking only forgets the connection here. Your eBay listing is not changed. Pushing afterwards creates a new listing, but not while this one is still live on eBay.', 'tcgiant-sync' ); ?>
					</p>
					<span id="tc-link-status" style="display:block;margin-top:6px;font-size:12px;color:#555;"></span>
				</div>
				<?php endif; ?>
				<span id="tcgiant-push-status" style="display:block;margin-top:6px;font-size:12px;color:#555;"></span>
			</div>
		</div>

		<?php // == SYNC LOG (collapsed) ==
			  $logs = get_post_meta( $product_id, '_tcgiant_sync_log', true );
		?>
		<div class="tc-ebay-section" id="tc-section-sync-log">
			<div class="tc-ebay-section-head" data-target="tc-body-sync-log">
				<span class="dashicons dashicons-arrow-right-alt2"></span>
				<span><?php esc_html_e( 'Import Sync Log', 'tcgiant-sync' ); ?></span>
				<?php if ( ! empty( $logs ) && is_array( $logs ) ) : ?>
					<span style="font-weight:400;color:#888;font-size:11px;margin-left:auto;"><?php echo esc_html( count( $logs ) . ' entries' ); ?></span>
				<?php endif; ?>
			</div>
			<div class="tc-ebay-section-body" id="tc-body-sync-log">
				<?php if ( empty( $logs ) || ! is_array( $logs ) ) : ?>
					<p style="color:#888;margin:0;font-size:12px;"><?php esc_html_e( 'No import sync decisions logged yet.', 'tcgiant-sync' ); ?></p>
				<?php else : ?>
					<div style="max-height:250px;overflow-y:auto;">
					<?php foreach ( $logs as $entry ) : ?>
						<div style="margin-bottom:8px;padding-bottom:8px;border-bottom:1px solid #eee;">
							<strong style="color:#666;font-size:11px;"><?php echo esc_html( $entry['timestamp'] ?? 'Unknown Time' ); ?></strong>
							<?php if ( ! empty( $entry['decisions'] ) && is_array( $entry['decisions'] ) ) : ?>
								<ul style="margin-top:3px;padding-left:16px;margin-bottom:0;"><?php foreach ( $entry['decisions'] as $d ) : ?><li style="font-size:12px;"><?php echo esc_html( $d ); ?></li><?php endforeach; ?></ul>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</div>
		</div>

		</div></div>

		<script>
		(function($){
			// Accordion
			$('.tc-ebay-section-head').on('click',function(){var $h=$(this),$b=$('#'+$h.data('target'));$h.toggleClass('open');if($b.hasClass('open')){$b.removeClass('open').slideUp(200);}else{$b.addClass('open').slideDown(200);}});
			// Item Type cards
			$('#tc-section-item-type .tc-card-option').on('click',function(){var v=$(this).data('value');$('#tc-section-item-type .tc-card-option').removeClass('selected');$(this).addClass('selected');$('#_ebay_export_item_type').val(v);$('#tc-step1-summary').text(v==='coins'?'Coins':v==='other'?'All Other':'Trading Cards');$('#tc-section-category .tc-ebay-section-head,#tc-section-listing-options .tc-ebay-section-head').addClass('open');$('#tc-body-category,#tc-body-listing-options').addClass('open').slideDown(200);if(v==='other'){$('#tc-section-condition .tc-ebay-section-head').addClass('open');$('#tc-body-condition').addClass('open').slideDown(200);$('#tc-condition-type-wrapper').hide();$('#tc-body-condition p[style*="color:#999"]').hide();}else{$('#tc-section-condition .tc-ebay-section-head').addClass('open');$('#tc-body-condition').addClass('open').slideDown(200);$('#tc-condition-type-wrapper').show();$('#tc-body-condition p[style*="color:#999"]').hide();}tcGradingToggle();});
			// Condition Type cards
			$('#tc-section-condition .tc-card-selector .tc-card-option').on('click',function(){var v=$(this).data('value');$('#tc-section-condition .tc-card-selector .tc-card-option').removeClass('selected');$(this).addClass('selected');$('#_ebay_export_condition_type').val(v);tcGradingToggle();});
			// Grading toggle
			function tcGradingToggle(){var it=$('#_ebay_export_item_type').val(),ct=$('#_ebay_export_condition_type').val();if(it==='other'){$('#tcgiant-graded-tcg-fields,#tcgiant-graded-coins-fields,#tcgiant-graded-shared-fields,#tcgiant-ungraded-tcg-fields,#tcgiant-ungraded-coins-fields,#tcgiant-coins-year-field').hide();$('#tc-condition-type-wrapper').hide();$('#tc-legacy-condition-wrapper').show();return;}$('#tc-legacy-condition-wrapper').hide();$('#tcgiant-graded-tcg-fields').toggle(it==='tcg'&&ct==='graded');$('#tcgiant-graded-coins-fields').toggle(it==='coins'&&ct==='graded');$('#tcgiant-graded-shared-fields').toggle(it!==''&&ct==='graded');$('#tcgiant-ungraded-tcg-fields').toggle(it==='tcg'&&ct==='ungraded');$('#tcgiant-ungraded-coins-fields').toggle(it==='coins'&&ct==='ungraded');$('#tcgiant-coins-year-field').toggle(it==='coins');}
			// Category dropdown
			$('#_ebay_export_category_id_select').on('change',function(){$('#_ebay_export_category_id_custom').toggle($(this).val()==='custom');$('#_ebay_export_category_name').val('');$('#tc-selected-category-label-product').hide();});
			// A category typed in, or chosen from the list, has no name from the browser (3.28.9).
			$('#_ebay_export_category_id_custom').on('input',function(){$('#_ebay_export_category_name').val('');$('#tc-selected-category-label-product').hide();});
			// Category browser
			var ajaxUrl='<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>',nonce='<?php echo esc_js( wp_create_nonce( 'tcgiant_sync_ajax' ) ); ?>',trail=[];
			$('#tc-browse-categories-btn-product').on('click',function(){var $b=$('#tc-category-browser-product');$b.toggle();if($b.is(':visible')&&$('#tc-category-drilldown-product').children().length===0){var it=$('#_ebay_export_item_type').val(),sid='';if(it==='coins'){sid='11116';trail=[{id:'11116',name:'Coins & Paper Money'}];}else if(it==='tcg'){sid='2536';trail=[{id:'2536',name:'Collectible Card Games'}];}renderBread();loadCats(sid);}});
			function loadCats(pid,tree){var $d=$('#tc-category-drilldown-product'),$s=$('#tc-category-browser-status-product');$d.html('<div style="text-align:center;padding:12px;color:#888;">Loading...</div>');$s.text('');$.post(ajaxUrl,{action:'tcgiant_browse_categories',_ajax_nonce:nonce,parent_id:pid,tree:tree||''},function(r){if(!r.success){$d.html('<div style="color:#c00;padding:6px;">'+r.data.message+'</div>');return;}renderCats(r.data.categories);}).fail(function(){$d.html('<div style="color:#c00;padding:6px;">Request failed.</div>');});}
			function renderCats(cats){var $d=$('#tc-category-drilldown-product');$d.empty();if(!cats||!cats.length){$d.html('<div style="padding:6px;color:#888;">No subcategories.</div>');return;}$.each(cats,function(i,c){var $r=$('<div style="display:flex;align-items:center;justify-content:space-between;padding:5px 6px;border-bottom:1px solid #eee;cursor:pointer;font-size:12px;"></div>');$r.append($('<span style="flex:1;"></span>').text(c.name));$r.append(c.leaf?'<span style="color:#16a34a;font-size:10px;font-weight:600;">leaf</span>':'<span class="dashicons dashicons-arrow-right-alt2" style="color:#888;font-size:13px;width:13px;height:13px;"></span>');$r.on('mouseenter',function(){$(this).css('background','#f0f6fc');}).on('mouseleave',function(){$(this).css('background','');});$r.on('click',function(){if(c.leaf){selectCat(c.id,c.tree?$.map(trail,function(t){return t.name;}).concat([c.name]).join(' > '):c.name);$('#tc-category-browser-product').slideUp(200);trail=[];}else{trail.push({id:c.id,name:c.name,tree:c.tree||''});renderBread();loadCats(c.id,c.tree||'');}});$d.append($r);});}
			function selectCat(id,name){tcAspectsReset();$('#_ebay_export_category_id_select').val('custom');$('#_ebay_export_category_id_custom').val(id).show();$('#_ebay_export_category_name').val(name);$('#tc-selected-category-label-product').html('&#10004; '+name+' ('+id+')').show();$('#tc-step2-summary').text(name+' ('+id+')');}
			function renderBread(){var $bc=$('#tc-category-breadcrumb-product');$bc.empty();var $root=$('<a href="#" style="color:#2271b1;text-decoration:none;font-size:11px;">All</a>');$root.on('click',function(e){e.preventDefault();trail=[];renderBread();loadCats('');});$bc.append($root);$.each(trail,function(i,c){$bc.append('<span style="margin:0 3px;color:#aaa;"> &rsaquo; </span>');if(i<trail.length-1){var $l=$('<a href="#" style="color:#2271b1;text-decoration:none;font-size:11px;"></a>').text(c.name);(function(idx){$l.on('click',function(e){e.preventDefault();trail=trail.slice(0,idx+1);renderBread();loadCats(c.id,c.tree||'');});})(i);$bc.append($l);}else{$bc.append($('<b style="font-size:11px;"></b>').text(c.name));}});}
			// Category suggestion
			$('#tc-suggest-category-btn').on('click',function(){var btn=$(this),$p=$('#tc-suggest-pills'),title=<?php echo self::suggest_title_js( $product ? $product->get_name() : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a JSON string literal, < > & ' " as \u escapes. ?>;if(!title)return;btn.prop('disabled',true).text('Searching...');$.post(ajaxUrl,{action:'tcgiant_suggest_category',_ajax_nonce:nonce,title:title},function(r){btn.prop('disabled',false).html('<span class="dashicons dashicons-lightbulb" style="font-size:13px;vertical-align:middle;margin-right:2px;"></span> Suggest Category from Title');if(r.success&&r.data.suggestions&&r.data.suggestions.length){$p.empty().show();$.each(r.data.suggestions,function(i,s){var $pill=$('<span class="tc-suggest-pill"></span>').text(s.name+' ('+s.id+')');$pill.on('click',function(){selectCat(s.id,s.name);$p.slideUp(200);});$p.append($pill);});}else{$p.html('<span style="font-size:11px;color:#888;">No suggestions found.</span>').show();}}).fail(function(){btn.prop('disabled',false).html('<span class="dashicons dashicons-lightbulb" style="font-size:13px;vertical-align:middle;margin-right:2px;"></span> Suggest Category from Title');});});
			// Dismiss error
			$('#tcgiant-dismiss-export-error').on('click',function(e){e.preventDefault();$.post(ajaxUrl,{action:'tcgiant_clear_export_error',product_id:$(this).data('product-id'),_ajax_nonce:nonce});$('#tcgiant-export-error-notice').slideUp(200);});
			// Push
			$('#tcgiant-push-btn').on('click',function(){var btn=$(this),st=$('#tcgiant-push-status');btn.prop('disabled',true);st.css('color','#555').text('Saving & validating...');var cs=$('#_ebay_export_category_id_select').val()||'',cc=$('#_ebay_export_category_id_custom').val()||'',catId=(cs==='custom')?cc:cs,it=$('#_ebay_export_item_type').val()||'',sf=(it&&it!=='other')?'_'+it:'',gid=$('#_ebay_export_grader_id'+sf).val()||'',gv=$('#_ebay_export_grade_value'+sf).val()||'',uc=$('#_ebay_export_ungraded_condition'+sf).val()||'';$.post(ajaxUrl,{action:'tcgiant_push_product',product_id:btn.data('product-id'),override_category_id:catId,override_category_typed:(cs==='custom')?cc:'',override_category_name:$('#_ebay_export_category_name').val()||'',override_condition_id:$('#_ebay_export_condition_id').val()||'',override_item_type:it,override_condition_type:$('#_ebay_export_condition_type').val()||'',override_grader_id:gid,override_grade_value:gv,override_cert_number:$('[name="_ebay_export_cert_number"]').val()||'',override_coin_year:$('[name="_ebay_export_coin_year"]').val()||'',override_ungraded_condition:uc,override_listing_type:$('#_ebay_export_listing_type').val()||'',override_listing_duration:$('#_ebay_export_listing_duration').val()||'',override_fulfillment_policy:$('#_ebay_export_fulfillment_policy').val()||'',override_follow_defaults:$('#_ebay_export_follow_defaults').length?($('#_ebay_export_follow_defaults').is(':checked')?'1':'0'):'',override_follow_defaults_was:$('#_ebay_export_follow_defaults_was').val()||'',specifics_present:tcAspectsPresent(),specifics:tcAspectValues(),_tcgiant_tpl_fields:$('#_tcgiant_tpl_override').length?1:'',_tcgiant_tpl_override:$('#_tcgiant_tpl_override').val()||'',_tcgiant_ebay_description:$('#_tcgiant_ebay_description').val()||'',_ajax_nonce:nonce},function(r){if($('#_ebay_export_follow_defaults').length){$('#_ebay_export_follow_defaults_was').val($('#_ebay_export_follow_defaults').is(':checked')?'1':'0');}if(r.success){st.css('color','#2a8a2a').text('OK - '+r.data.message);}else{st.css('color','#cc1818').text('Error: '+(r.data?r.data.message:'Unknown error'));btn.prop('disabled',false);}});});
			// Item specifics: ask eBay what this category requires, and show it.
			function tcAspectValues(){var o={};$('#tc-aspect-rows [data-aspect]').each(function(){var n=$(this).data('aspect');if(n){o[n]=$.trim($(this).val()||'');}});return o;}
			function tcAspectsPresent(){return $('#tc-aspect-rows [data-aspect]').length?1:'';}
			// The readiness box belongs to the push section and was server-rendered from
			// checks that know nothing about aspects. Whatever we do to it has to be
			// undoable, or fixing the specifics leaves a red banner with nothing under it.
			function tcAspectBox(){var $r=$('#tc-readiness-aspects');if(!$r.length){return null;}var $box=$r.closest('.tc-readiness');if(!$box.data('tc-orig')){var $t=$box.find('.tc-readiness-title');$box.data('tc-orig',{html:$t.html(),style:$t.attr('style')||'',issues:$box.hasClass('has-issues')});}return $box;}
			function tcAspectRestore($box){var o=$box.data('tc-orig');if(!o){return;}if(!o.issues){$box.removeClass('has-issues');}$box.find('.tc-readiness-title').attr('style',o.style).html(o.html);}
			function tcAspectReadiness(missing){
				var $box=tcAspectBox();if(!$box){return;}var $r=$('#tc-readiness-aspects');
				if(missing===null){tcAspectRestore($box);$r.css('color','#8a6d3b').html('<span style="color:#c8a44a;">&#9679;</span> ').append(document.createTextNode('Item specifics: not checked'));return;}
				if(missing>0){$box.addClass('has-issues');$box.find('.tc-readiness-title').attr('style','color:#721c24;').html('&#9888; ').append(document.createTextNode('Not ready - fix issues above'));$r.css('color','#721c24').html('<span style="color:#dc3545;">&#10008;</span> ').append(document.createTextNode('Item specifics: '+missing+' required and empty'));return;}
				tcAspectRestore($box);$r.css('color','#333').html('<span style="color:#1e7e34;">&#10004;</span> ').append(document.createTextNode('Item specifics: every required one has a value'));
			}
			// One row. Everything eBay sent us goes in through .text() or .val(), never
			// as markup: aspect names and values are eBay's text, not ours.
			function tcAspectRow(a){
				var has=!!a.value,bad=a.required&&!has;
				var $row=$('<div>').css({display:'flex',alignItems:'center',gap:'6px',padding:'3px 0'});
				$row.append($('<span>').css({color:has?'#1e7e34':(bad?'#dc3545':'#999'),width:'14px'}).html(has?'&#10004;':(bad?'&#10008;':'&#9679;')));
				$row.append($('<span>').css({minWidth:'150px',fontSize:'12px',fontWeight:a.required?'600':'400'}).text(a.name+(a.required?' *':'')));
				var $in;
				// A closed list is only closed if we could show all of it. Cut short, the
				// dropdown becomes a dead end for anyone needing value 61 onwards.
				if(a.choices&&a.choices.length&&a.mode==='SELECTION_ONLY'&&!a.truncated){
					$in=$('<select>');$in.append($('<option>').val('').text('-- choose --'));
					var seen=false;$.each(a.choices,function(i,c){$in.append($('<option>').val(c).text(c));if(c===a.value){seen=true;}});
					if(has&&!seen){$in.append($('<option>').val(a.value).text(a.value));}
				}else{
					$in=$('<input type="text">');
					if(a.choices&&a.choices.length){var lid='tc-aspect-list-'+encodeURIComponent(a.name).replace(/[^A-Za-z0-9]/g,'');var $dl=$('<datalist>').attr('id',lid);$.each(a.choices,function(i,c){$dl.append($('<option>').val(c));});$row.append($dl);$in.attr('list',lid);}
				}
				$in.attr('data-aspect',a.name).attr('name','_ebay_export_specifics['+a.name+']').css({flex:'1',fontSize:'12px',maxWidth:'260px'});
				if(a.source==='entered'){$in.val(a.value);}else if(has){$in.attr('placeholder',a.value);}else if(a.required){$in.attr('placeholder','Required by eBay');}
				$row.append($in);
				var note='';
				if(a.source==='attribute'){note='from attribute: '+a.from;}else if(a.source==='listing'){note='from the listing settings';}
				if(note){$row.append($('<span>').css({fontSize:'11px',color:'#888'}).text(note));}
				return $row;
			}
			function tcRenderAspects(d){
				var $st=$('#tc-aspects-status'),$rows=$('#tc-aspect-rows'),$sum=$('#tc-step5-summary');
				$rows.empty().data('loaded',1);
				if(d.status!=='ok'){$st.css('color',d.status==='no_category'?'#8a6d3b':'#cc1818').text(d.message);$sum.text(d.status==='no_category'?'No category':'Could not check');tcAspectReadiness(null);return;}
				var missing=0,required=0;
				$rows.append($('<input type="hidden" name="_ebay_export_specifics_present" value="1">'));
				$.each(d.aspects,function(i,a){if(a.required){required++;if(!a.value){missing++;}}$rows.append(tcAspectRow(a));});
				if(!d.aspects.length){$rows.append($('<div>').css({fontSize:'12px',color:'#666'}).text('eBay lists no item specifics for this category.'));}
				// Values typed here for a category this product no longer uses. Shown as
				// real boxes, because a stored value that never gets a box again is one
				// nobody can correct or remove.
				var kept=[];
				$.each(d.entered_extra||{},function(name,value){kept.push({name:name,required:false,mode:'FREE_TEXT',choices:[],value:value,source:'entered',from:''});});
				if(kept.length){
					$rows.append($('<div>').css({marginTop:'10px',fontSize:'11px',color:'#666',fontWeight:'600'}).text('Also sent, though eBay does not list these for this category:'));
					$.each(kept,function(i,a){$rows.append(tcAspectRow(a));});
				}
				// The rest of the extras come from attributes or the grading fields and
				// cannot be edited here, so they are named rather than offered.
				var other=[];$.each(d.extra||{},function(k,v){if(!d.entered_extra||!(k in d.entered_extra)){other.push(k+': '+v);}});
				if(other.length){$rows.append($('<div>').css({marginTop:'8px',fontSize:'11px',color:'#888'}).text('Also sent from attributes or listing settings: '+other.join(', ')));}
				$st.css('color',missing?'#cc1818':'#1e7e34').text(missing?(missing+' of '+required+' required specifics have no value'):(required+' required, all filled'));
				$sum.text(missing?(missing+' missing'):'Complete');
				tcAspectReadiness(missing);
			}
			function tcCheckAspects(){
				var $btn=$('#tc-check-aspects-btn'),$st=$('#tc-aspects-status');
				if(!$btn.length||$btn.prop('disabled')){return;}
				var cs=$('#_ebay_export_category_id_select').val()||'',cc=$('#_ebay_export_category_id_custom').val()||'',catId=(cs==='custom')?cc:cs;
				$btn.prop('disabled',true);$st.css('color','#555').text('Asking eBay...');
				$.post(ajaxUrl,{action:'tcgiant_category_aspects',product_id:$btn.data('product-id'),override_category_id:catId,override_category_typed:(cs==='custom')?cc:'',override_item_type:$('#_ebay_export_item_type').val()||'',override_condition_type:$('#_ebay_export_condition_type').val()||'',specifics_present:tcAspectsPresent(),specifics:tcAspectValues(),_ajax_nonce:nonce},function(r){
					$btn.prop('disabled',false);
					if(!r.success){$st.css('color','#cc1818').text(r.data&&r.data.message?r.data.message:'Could not check.');tcAspectReadiness(null);return;}
					tcRenderAspects(r.data);
				}).fail(function(){$btn.prop('disabled',false);$st.css('color','#cc1818').text('Request failed.');tcAspectReadiness(null);});
			}
			// A different category means different requirements, and the answer on screen
			// is not one of them. Called from the category controls AND from selectCat(),
			// which sets those controls with .val() - a programmatic set fires no change
			// event, so Browse and Suggest would otherwise leave the old answer standing
			// and post the old category's values against the new one.
			function tcAspectsReset(){
				var $rows=$('#tc-aspect-rows');if(!$rows.data('loaded')){return;}
				$rows.empty().data('loaded',0);
				$('#tc-aspects-status').css('color','#8a6d3b').text('Category changed - check again.');
				$('#tc-step5-summary').text('Not checked');
				tcAspectReadiness(null);
			}
			$('#tc-check-aspects-btn').on('click',tcCheckAspects);
			// Checked once when the section is first opened, so nobody has to know to ask.
			$('#tc-section-aspects .tc-ebay-section-head').on('click',function(){if(!$('#tc-aspect-rows').data('loaded')){tcCheckAspects();}});
			$('#_ebay_export_category_id_select,#_ebay_export_category_id_custom').on('change',tcAspectsReset);
			// Link to a listing that already exists on eBay.
			$('#tc-link-ebay-btn').on('click',function(){
				var $b=$(this),$s=$('#tc-link-status'),id=$.trim($('#tc-link-item-id').val()||'');
				if(!id){$s.css('color','#cc1818').text('Enter the eBay item number first.');return;}
				$b.prop('disabled',true);$s.css('color','#555').text('Checking with eBay...');
				$.post(ajaxUrl,{action:'tcgiant_link_ebay',product_id:$b.data('product-id'),ebay_item_id:id,_ajax_nonce:nonce},function(r){
					$b.prop('disabled',false);
					if(!r.success){$s.css('color','#cc1818').text(r.data&&r.data.message?r.data.message:'Could not link.');return;}
					$s.css('color','#2a8a2a').text(r.data.message+' Reload this page to see the listing details.');
				}).fail(function(){$b.prop('disabled',false);$s.css('color','#cc1818').text('Request failed.');});
			});
			$('#tc-unlink-ebay-btn').on('click',function(){
				var $b=$(this),$s=$('#tc-link-status');
				if(!window.confirm($b.attr('data-confirm')||'Forget the link to this eBay listing? The listing itself is not changed.')){return;}
				$b.prop('disabled',true);$s.css('color','#555').text('Unlinking...');
				$.post(ajaxUrl,{action:'tcgiant_unlink_ebay',product_id:$b.data('product-id'),_ajax_nonce:nonce},function(r){
					$b.prop('disabled',false);
					if(!r.success){$s.css('color','#cc1818').text(r.data&&r.data.message?r.data.message:'Could not unlink.');return;}
					$s.css('color','#2a8a2a').text(r.data.message+' Reload this page.');
				}).fail(function(){$b.prop('disabled',false);$s.css('color','#cc1818').text('Request failed.');});
			});
			// Duration filtering based on listing type.
			var fpDurations={'FixedPriceItem':['GTC'],'Chinese':['Days_1','Days_3','Days_5','Days_7','Days_10']};
			$('#_ebay_export_listing_type').on('change',function(){var lt=$(this).val(),$dur=$('#_ebay_export_listing_duration');if(!lt){$dur.find('option').show();return;}var valid=fpDurations[lt]||[];$dur.find('option').each(function(){var v=$(this).val();if(!v){$(this).show();}else{$(this).toggle(valid.indexOf(v)>=0);}});if(valid.indexOf($dur.val())<0){$dur.val('');}}).trigger('change');
			// Verify (dry run)
			$('#tcgiant-verify-btn').on('click',function(){var btn=$(this),st=$('#tcgiant-push-status');btn.prop('disabled',true);st.css('color','#555').text('Verifying listing...');var cs=$('#_ebay_export_category_id_select').val()||'',cc=$('#_ebay_export_category_id_custom').val()||'',catId=(cs==='custom')?cc:cs,it=$('#_ebay_export_item_type').val()||'',sf=(it&&it!=='other')?'_'+it:'',gid=$('#_ebay_export_grader_id'+sf).val()||'',gv=$('#_ebay_export_grade_value'+sf).val()||'',uc=$('#_ebay_export_ungraded_condition'+sf).val()||'';$.post(ajaxUrl,{action:'tcgiant_verify_product',product_id:btn.data('product-id'),override_category_id:catId,override_category_typed:(cs==='custom')?cc:'',override_category_name:$('#_ebay_export_category_name').val()||'',override_condition_id:$('#_ebay_export_condition_id').val()||'',override_item_type:it,override_condition_type:$('#_ebay_export_condition_type').val()||'',override_grader_id:gid,override_grade_value:gv,override_cert_number:$('[name="_ebay_export_cert_number"]').val()||'',override_coin_year:$('[name="_ebay_export_coin_year"]').val()||'',override_ungraded_condition:uc,override_listing_type:$('#_ebay_export_listing_type').val()||'',override_listing_duration:$('#_ebay_export_listing_duration').val()||'',override_fulfillment_policy:$('#_ebay_export_fulfillment_policy').val()||'',specifics_present:tcAspectsPresent(),specifics:tcAspectValues(),_tcgiant_tpl_fields:$('#_tcgiant_tpl_override').length?1:'',_tcgiant_tpl_override:$('#_tcgiant_tpl_override').val()||'',_tcgiant_ebay_description:$('#_tcgiant_ebay_description').val()||'',_ajax_nonce:nonce},function(r){btn.prop('disabled',false);if(r.success){st.css('color','#2a8a2a').html(r.data.message.replace(/\n/g,'<br>'));}else{st.css('color','#cc1818').text('Verify failed: '+(r.data?r.data.message:'Unknown error'));}}).fail(function(){btn.prop('disabled',false);st.css('color','#cc1818').text('Verify request failed.');});});
		})(jQuery);
		</script>
		<?php
	}


	/**
	 * Add BIN Location field to WooCommerce Simple Product Inventory tab.
	 */
	public function add_bin_location_field() {
		echo '<div class="options_group">';
		woocommerce_wp_text_input( array(
			'id'          => '_bin_location',
			'label'       => __( 'BIN', 'tcgiant-sync' ),
			'placeholder' => 'Enter product BIN location here e.g R2S3B2',
			'desc_tip'    => 'true',
			'description' => __( 'The physical bin location of the product.', 'tcgiant-sync' ),
		) );
		echo '</div>';
	}

	/**
	 * Save BIN Location field for Simple Products.
	 *
	 * @param int $post_id Post ID.
	 */
	public function save_bin_location_field( $post_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['_bin_location'] ) ) {
			$bin_location = sanitize_text_field( wp_unslash( $_POST['_bin_location'] ) );
			update_post_meta( $post_id, '_bin_location', $bin_location );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Add BIN Location field to WooCommerce Variation Inventory options.
	 *
	 * @param int     $loop           Position in the loop.
	 * @param array   $variation_data Variation data.
	 * @param WP_Post $variation      Post data.
	 */
	public function add_variation_bin_location_field( $loop, $variation_data, $variation ) {
		$bin_location = get_post_meta( $variation->ID, '_bin_location', true );
		
		echo '<div class="options_group form-row form-row-full">';
		woocommerce_wp_text_input( array(
			'id'            => '_bin_location[' . $loop . ']',
			'label'         => __( 'BIN', 'tcgiant-sync' ),
			'placeholder'   => 'Enter product BIN location here e.g R2S3B2',
			'value'         => $bin_location,
			'wrapper_class' => 'form-row form-row-full',
		) );
		echo '</div>';
	}

	/**
	 * Save BIN Location field for Variations.
	 *
	 * @param int $variation_id Variation ID.
	 * @param int $i            Loop position.
	 */
	public function save_variation_bin_location_field( $variation_id, $i ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['_bin_location'][ $i ] ) ) {
			$bin_location = sanitize_text_field( wp_unslash( $_POST['_bin_location'][ $i ] ) );
			update_post_meta( $variation_id, '_bin_location', $bin_location );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	// =========================================================================
	// eBay Column on WooCommerce Products List
	// =========================================================================

	/**
	 * Add the "eBay" column to the WooCommerce products list table.
	 *
	 * @param array $columns Existing columns.
	 * @return array Modified columns.
	 */
	public function add_ebay_column( $columns ) {
		$columns['tcgiant_ebay'] = __( 'Push to eBay', 'tcgiant-sync' );
		return $columns;
	}

	/**
	 * Render the "eBay" column content for each product row.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Product (post) ID.
	 */
	public function render_ebay_column( $column, $post_id ) {
		if ( 'tcgiant_ebay' !== $column ) {
			return;
		}

		$ebay_item_id  = get_post_meta( $post_id, '_ebay_item_id', true );
		$last_pushed   = get_post_meta( $post_id, '_ebay_export_last_pushed', true );
		$export_status = get_post_meta( $post_id, '_ebay_export_status', true );
		$export_error  = get_post_meta( $post_id, '_ebay_export_error', true );
		$cat_override  = get_post_meta( $post_id, '_ebay_export_category_id', true );
		$cat_name      = get_post_meta( $post_id, '_ebay_export_category_name', true );

		$global_settings = TCGiant_Sync_OAuth::instance()->get_settings();
		$global_cat      = $global_settings['export_category_id'] ?? '';
		$global_cat_name = $global_settings['export_category_name'] ?? '';

		// Determine which category to display.
		if ( ! empty( $cat_override ) ) {
			$display_cat_id   = $cat_override;
			$display_cat_name = ! empty( $cat_name ) ? $cat_name : '';
			$cat_source       = '';
		} elseif ( ! empty( $global_cat ) ) {
			$display_cat_id   = $global_cat;
			$display_cat_name = ! empty( $global_cat_name ) ? $global_cat_name : '';
			$cat_source       = 'global';
		} else {
			$display_cat_id   = '';
			$display_cat_name = '';
			$cat_source       = '';
		}

		// A retired ID is named for what a push sends (3.28.1).
		$display_typed = 'global' === $cat_source ? (string) ( $global_settings['export_category_typed'] ?? '' ) : (string) get_post_meta( $post_id, '_ebay_export_category_typed', true );
		if ( ! empty( $display_cat_id ) && '' !== TCGiant_Sync_Catalog::retired_category( $display_cat_id, $display_cat_name, $display_typed ) ) {
			$display_cat_name = TCGiant_Sync_Catalog::retired_category_label( $display_cat_id );
		}

		// Also check the built-in categories list for a label.
		if ( ! empty( $display_cat_id ) && empty( $display_cat_name ) ) {
			$all_cats = TCGiant_Sync_Catalog::get_categories();
			if ( isset( $all_cats[ $display_cat_id ] ) ) {
				$display_cat_name = $all_cats[ $display_cat_id ];
			}
		}

		echo '<div class="tc-ebay-col">';

		// Category line.
		if ( ! empty( $display_cat_id ) ) {
			$cat_label = ! empty( $display_cat_name ) ? esc_html( $display_cat_name ) : esc_html( $display_cat_id );
			$source_badge = 'global' === $cat_source ? ' <span class="tc-ebay-global">(global)</span>' : '';
			echo '<div class="tc-ebay-cat" title="eBay Category ID: ' . esc_attr( $display_cat_id ) . '">' . $cat_label . $source_badge . '</div>';
		} else {
			echo '<div class="tc-ebay-cat tc-ebay-nocat">No eBay category</div>';
		}

		// eBay Item ID link if already pushed.
		if ( ! empty( $ebay_item_id ) ) {
			echo '<div class="tc-ebay-itemid"><a href="https://www.ebay.com/itm/' . esc_attr( $ebay_item_id ) . '" target="_blank" rel="noopener" title="View on eBay">Item ' . esc_html( $ebay_item_id ) . ' ↗</a></div>';
		}

		// Listing type, duration, and end time badges.
		$listing_type   = get_post_meta( $post_id, '_ebay_listing_type', true );
		$listing_dur    = get_post_meta( $post_id, '_ebay_listing_duration', true );
		$end_time       = get_post_meta( $post_id, '_ebay_end_time', true );
		$listing_status = get_post_meta( $post_id, '_ebay_listing_status', true );

		if ( ! empty( $listing_type ) ) {
			// Type badge.
			$type_labels = array(
				'Chinese'        => array( 'Auction', 'tc-badge-auction' ),
				'FixedPriceItem' => array( 'Fixed Price', 'tc-badge-fixed' ),
			);
			$type_info = $type_labels[ $listing_type ] ?? array( $listing_type, 'tc-badge-fixed' );

			// Duration label.
			$dur_labels = array(
				'Days_1'  => '1 Day',
				'Days_3'  => '3 Days',
				'Days_5'  => '5 Days',
				'Days_7'  => '7 Days',
				'Days_10' => '10 Days',
				'Days_30' => '30 Days',
				'GTC'     => 'GTC',
			);
			$dur_label = $dur_labels[ $listing_dur ] ?? $listing_dur;

			echo '<div class="tc-ebay-listing-info">';
			echo '<span class="tc-ebay-badge ' . esc_attr( $type_info[1] ) . '">' . esc_html( $type_info[0] ) . '</span>';
			if ( ! empty( $dur_label ) ) {
				echo ' <span class="tc-ebay-duration">' . esc_html( $dur_label ) . '</span>';
			}
			echo '</div>';

			// End time / status. The same judgement as the button below: a
			// Good 'Til Cancelled listing whose date has gone by has been
			// renewed, as far as anything here knows, not ended.
			if ( ! empty( $end_time ) ) {
				$end_ts = strtotime( $end_time );

				if ( self::listing_has_ended( $ebay_item_id, $listing_status, $end_time, $listing_dur, $listing_type ) ) {
					echo '<div class="tc-ebay-end tc-ended">⛔ Ended ' . esc_html( date_i18n( 'M j, Y', $end_ts ) ) . '</div>';
				} elseif ( $end_ts && $end_ts < time() ) {
					echo '<div class="tc-ebay-end">⏰ Renews (date on record ' . esc_html( date_i18n( 'M j, Y', $end_ts ) ) . ')</div>';
				} else {
					echo '<div class="tc-ebay-end">⏰ Ends ' . esc_html( date_i18n( 'M j, Y', $end_ts ) ) . '</div>';
				}
			}
		}

		// A push under way, or one that did not finish.
		echo self::push_state_notice( $post_id, $ebay_item_id, 'column' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built.

		// Error notice — show actual error message and link to logs.
		if ( 'error' === $export_status && ! empty( $export_error ) ) {
			$log_url = admin_url( 'admin.php?page=tcgiant-export' );
			// Truncate very long error messages for the column display.
			$display_error = mb_strlen( $export_error ) > 120 ? mb_substr( $export_error, 0, 117 ) . '…' : $export_error;
			echo '<div class="tc-ebay-error" title="' . esc_attr( $export_error ) . '">';
			echo '<a href="' . esc_url( $log_url ) . '" style="color:#d63638;text-decoration:none;">⚠ ' . esc_html( $display_error ) . '</a>';
			echo '</div>';
		}

		// Last pushed date.
		if ( ! empty( $last_pushed ) ) {
			echo '<div class="tc-ebay-pushed">✔ ' . esc_html( date_i18n( 'M j, Y', strtotime( $last_pushed ) ) ) . '</div>';
		}

		// Push/Update button.
		// An ended listing cannot be revised — pushing creates a fresh listing
		// instead. Say so on the button, rather than offering "Update" for
		// something that will produce a new Item ID.
		$listing_has_ended = self::listing_has_ended( $ebay_item_id, $listing_status, $end_time, $listing_dur, $listing_type );

		if ( $listing_has_ended ) {
			$btn_label = '↻ ' . __( 'Relist on eBay', 'tcgiant-sync' );
			$btn_class = 'tc-ebay-btn tc-ebay-btn-push';
		} elseif ( ! empty( $ebay_item_id ) ) {
			$btn_label = '↺ Update';
			$btn_class = 'tc-ebay-btn tc-ebay-btn-update';
		} else {
			$btn_label = '📤 Push to eBay';
			$btn_class = 'tc-ebay-btn tc-ebay-btn-push';
		}
		echo '<button type="button" class="' . esc_attr( $btn_class ) . '" data-product-id="' . esc_attr( $post_id ) . '">' . esc_html( $btn_label ) . '</button>';
		echo '<span class="tc-ebay-btn-status" data-product-id="' . esc_attr( $post_id ) . '"></span>';

		// End Listing button — only show for active (non-ended) listings, by
		// the same judgement as the button above.
		if ( ! empty( $ebay_item_id ) && ! $listing_has_ended ) {
			echo '<button type="button" class="tc-ebay-btn tc-ebay-btn-end" data-product-id="' . esc_attr( $post_id ) . '" title="End this listing on eBay">⛔ End Listing</button>';
		}

		// Unlink — for products that inherited another product's eBay Item ID
		// through duplication. Local only; the eBay listing is not touched.
		if ( ! empty( $ebay_item_id ) ) {
			$shared = TCGiant_Sync_Listing_Link::find_products_sharing_item_id( $post_id, $ebay_item_id );
			if ( ! empty( $shared ) ) {
				// What the button asks first comes from here (3.53.0), naming the
				// listing; the other product keeps it, so nothing is left unlinked
				// on eBay and no mark is kept.
				$unlink_confirm = self::shared_unlink_confirm( $ebay_item_id );
				echo '<button type="button" class="tc-ebay-btn tc-ebay-btn-unlink" data-product-id="' . esc_attr( $post_id ) . '" '
					. 'data-confirm="' . esc_attr( $unlink_confirm ) . '" '
					. 'title="' . esc_attr( sprintf(
						/* translators: %s: eBay item number */
						__( 'This product shares eBay listing %s with another product. Unlink it so it can be listed separately. The eBay listing is not changed.', 'tcgiant-sync' ),
						$ebay_item_id
					) ) . '">'
					. '🔗 ' . esc_html__( 'Unlink from eBay', 'tcgiant-sync' ) . '</button>';
				echo '<span class="tc-ebay-shared-warning" style="display:block;margin-top:4px;color:#b32d2e;font-size:11px;">'
					. esc_html( sprintf(
						/* translators: %s: comma-separated product IDs */
						__( 'Shares eBay listing with product #%s — push and end are blocked until unlinked.', 'tcgiant-sync' ),
						implode( ', #', $shared )
					) )
					. '</span>';
			}
		}

		echo '</div>';
	}

	/**
	 * Output inline CSS and JS for the eBay column on the product list page.
	 * Hooked to admin_footer-edit.php so it only fires on list table screens.
	 */
	public function render_product_list_inline_assets() {
		$screen = get_current_screen();
		if ( ! $screen || 'edit-product' !== $screen->id ) {
			return;
		}
		?>
		<style>
			/* eBay column styling */
			.column-tcgiant_ebay { width: 190px; }
			.tc-ebay-col { font-size: 12px; line-height: 1.5; }
			.tc-ebay-cat {
				color: #1d2327;
				font-weight: 500;
				margin-bottom: 3px;
				white-space: nowrap;
				overflow: hidden;
				text-overflow: ellipsis;
				max-width: 155px;
			}
			.tc-ebay-cat.tc-ebay-nocat { color: #d63638; font-weight: 400; }
			.tc-ebay-global { color: #888; font-weight: 400; font-size: 11px; }
			.tc-ebay-itemid { margin-bottom: 2px; }
			.tc-ebay-itemid a {
				color: #2271b1;
				text-decoration: none;
				font-size: 11px;
			}
			.tc-ebay-itemid a:hover { text-decoration: underline; }
			.tc-ebay-error {
				color: #d63638;
				font-size: 11px;
				margin-bottom: 2px;
				word-break: break-word;
				line-height: 1.4;
			}
			.tc-ebay-error a { cursor: pointer; }
			.tc-ebay-error a:hover { text-decoration: underline !important; }
			.tc-ebay-pushing {
				color: #2271b1;
				font-size: 11px;
				margin-bottom: 2px;
			}
			.tc-ebay-pushed {
				color: #00a32a;
				font-size: 11px;
				margin-bottom: 4px;
			}
			.tc-ebay-btn {
				display: inline-block;
				padding: 3px 10px;
				font-size: 11px;
				font-weight: 500;
				border-radius: 3px;
				cursor: pointer;
				border: 1px solid #2271b1;
				background: #2271b1;
				color: #fff;
				line-height: 1.6;
				transition: background 0.15s, border-color 0.15s;
			}
			.tc-ebay-btn:hover { background: #135e96; border-color: #135e96; }
			.tc-ebay-btn:disabled {
				opacity: 0.6;
				cursor: not-allowed;
			}
			.tc-ebay-btn-update {
				background: #fff;
				color: #2271b1;
				border-color: #2271b1;
			}
			.tc-ebay-btn-update:hover {
				background: #f0f6fc;
				color: #135e96;
				border-color: #135e96;
			}
			.tc-ebay-btn-end {
				background: #fff;
				color: #d63638;
				border-color: #d63638;
				margin-top: 4px;
			}
			.tc-ebay-btn-end:hover {
				background: #fcf0f1;
				color: #b32d2e;
				border-color: #b32d2e;
			}
			.tc-ebay-btn-status {
				display: block;
				font-size: 11px;
				margin-top: 3px;
				min-height: 16px;
			}
			.tc-ebay-btn-status.is-success { color: #00a32a; }
			.tc-ebay-btn-status.is-error { color: #d63638; }

			/* Listing type badges */
			.tc-ebay-listing-info { margin: 3px 0 2px; }
			.tc-ebay-badge {
				display: inline-block;
				padding: 1px 6px;
				font-size: 10px;
				font-weight: 600;
				text-transform: uppercase;
				border-radius: 3px;
				letter-spacing: 0.3px;
			}
			.tc-badge-auction {
				background: #fef0e5;
				color: #b35c00;
				border: 1px solid #f0c8a0;
			}
			.tc-badge-fixed {
				background: #e7f5ff;
				color: #0a6abf;
				border: 1px solid #a0d0f0;
			}
			.tc-ebay-duration {
				font-size: 10px;
				color: #757575;
				margin-left: 2px;
			}
			.tc-ebay-end {
				font-size: 11px;
				color: #646970;
				margin-bottom: 2px;
			}
			.tc-ebay-end.tc-ended {
				color: #d63638;
				font-weight: 600;
			}
		</style>
		<script>
		(function($){
			var nonce = '<?php echo esc_js( wp_create_nonce( 'tcgiant_sync_ajax' ) ); ?>';
			var ajaxUrl = '<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>';

			$(document).on('click', '.tc-ebay-btn:not(.tc-ebay-btn-end)', function(e) {
				e.preventDefault();
				var btn = $(this);
				var productId = btn.data('product-id');
				var statusEl = $('.tc-ebay-btn-status[data-product-id="' + productId + '"]');

				btn.prop('disabled', true);
				statusEl.removeClass('is-success is-error').text('Queuing…');

				$.post(ajaxUrl, {
					action: 'tcgiant_push_product',
					product_id: productId,
					_ajax_nonce: nonce
				}, function(res) {
					if (res.success) {
						statusEl.addClass('is-success').text('✔ Queued!');
						// Change button text to indicate it's been queued.
						btn.text('↺ Update');
						btn.removeClass('tc-ebay-btn-push').addClass('tc-ebay-btn-update');
						// Re-enable after a delay.
						setTimeout(function() {
							btn.prop('disabled', false);
							statusEl.text('');
						}, 5000);
					} else {
						var msg = res.data && res.data.message ? res.data.message : 'Unknown error';
						statusEl.addClass('is-error').text('✖ ' + msg);
						btn.prop('disabled', false);
					}
				}).fail(function() {
					statusEl.addClass('is-error').text('✖ Request failed');
					btn.prop('disabled', false);
				});
			});

			// End Listing button handler (product list page).
			$(document).on('click', '.tc-ebay-btn-end', function(e) {
				e.preventDefault();
				if (!confirm('Are you sure you want to end this eBay listing? This cannot be undone.')) return;
				var btn = $(this);
				var productId = btn.data('product-id');
				var statusEl = $('.tc-ebay-btn-status[data-product-id="' + productId + '"]');

				btn.prop('disabled', true);
				statusEl.removeClass('is-success is-error').text('Ending…');

				$.post(ajaxUrl, {
					action: 'tcgiant_end_listing',
					product_id: productId,
					_ajax_nonce: nonce
				}, function(res) {
					if (res.success) {
						statusEl.addClass('is-success').text('⛔ Ended');
						btn.remove();
					} else {
						var msg = res.data && res.data.message ? res.data.message : 'Unknown error';
						statusEl.addClass('is-error').text('✖ ' + msg);
						btn.prop('disabled', false);
					}
				}).fail(function() {
					statusEl.addClass('is-error').text('✖ Request failed');
					btn.prop('disabled', false);
				});
			});

			// Unlink handler — severs the local link only, eBay is untouched.
			$(document).on('click', '.tc-ebay-btn-unlink', function(e) {
				e.preventDefault();
				var btn = $(this);
				if (!confirm(btn.attr('data-confirm') || 'Unlink this product from its eBay listing?\n\nThis only removes the link stored in WordPress. The eBay listing itself is NOT changed or ended.')) return;
				var productId = btn.data('product-id');
				var statusEl = $('.tc-ebay-btn-status[data-product-id="' + productId + '"]');

				btn.prop('disabled', true);
				statusEl.removeClass('is-success is-error').text('Unlinking…');

				$.post(ajaxUrl, {
					action: 'tcgiant_unlink_ebay',
					product_id: productId,
					_ajax_nonce: nonce
				}, function(res) {
					if (res.success) {
						statusEl.addClass('is-success').text('✔ Unlinked');
						btn.remove();
						$('.tc-ebay-shared-warning').remove();
					} else {
						var msg = res.data && res.data.message ? res.data.message : 'Unknown error';
						statusEl.addClass('is-error').text('✖ ' + msg);
						btn.prop('disabled', false);
					}
				}).fail(function() {
					statusEl.addClass('is-error').text('✖ Request failed');
					btn.prop('disabled', false);
				});
			});
		})(jQuery);
		</script>
		<?php
	}

	/**
	 * Make the eBay column sortable.
	 */
	public function make_ebay_column_sortable( $columns ) {
		$columns['tcgiant_ebay'] = 'tcgiant_ebay';
		return $columns;
	}

	/**
	 * Render dropdown filter for eBay status on the Products list.
	 */
	public function render_ebay_status_filter( $post_type ) {
		if ( 'product' !== $post_type ) {
			return;
		}
		$current = isset( $_GET['tc_ebay_status'] ) ? sanitize_text_field( wp_unslash( $_GET['tc_ebay_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<select name="tc_ebay_status">
			<option value=""><?php esc_html_e( 'All eBay Statuses', 'tcgiant-sync' ); ?></option>
			<option value="listed" <?php selected( $current, 'listed' ); ?>><?php esc_html_e( '✅ Listed on eBay', 'tcgiant-sync' ); ?></option>
			<option value="not_listed" <?php selected( $current, 'not_listed' ); ?>><?php esc_html_e( '⬜ Not on eBay', 'tcgiant-sync' ); ?></option>
			<option value="ended" <?php selected( $current, 'ended' ); ?>><?php esc_html_e( '⛔ Ended', 'tcgiant-sync' ); ?></option>
			<option value="auction" <?php selected( $current, 'auction' ); ?>><?php esc_html_e( '🏷 Auctions Only', 'tcgiant-sync' ); ?></option>
			<option value="fixed" <?php selected( $current, 'fixed' ); ?>><?php esc_html_e( '💰 Fixed Price Only', 'tcgiant-sync' ); ?></option>
		</select>
		<?php if ( class_exists( 'TCGiant_Sync_Exporter' ) ) : ?>
			<span class="tc-bulk-push-count" style="display:inline-block;margin:5px 8px 0 4px;color:#646970;"><?php echo esc_html( TCGiant_Sync_Exporter::bulk_push_line() ); ?></span>
		<?php endif; ?>
		<?php
	}

	/**
	 * Handle the eBay status filter and sortable column in pre_get_posts.
	 */
	public function handle_ebay_status_filter( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}

		global $pagenow;
		if ( 'edit.php' !== $pagenow || 'product' !== ( $query->get( 'post_type' ) ?: '' ) ) {
			return;
		}

		// Filter by eBay status.
		$status = isset( $_GET['tc_ebay_status'] ) ? sanitize_text_field( wp_unslash( $_GET['tc_ebay_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! empty( $status ) ) {
			$meta_query = $query->get( 'meta_query' ) ?: array();

			switch ( $status ) {
				case 'listed':
					$meta_query[] = array(
						'key'     => '_ebay_item_id',
						'value'   => '',
						'compare' => '!=',
					);
					$meta_query[] = array(
						'relation' => 'OR',
						array(
							'key'     => '_ebay_listing_status',
							'value'   => 'Active',
							'compare' => '=',
						),
						array(
							'key'     => '_ebay_listing_status',
							'compare' => 'NOT EXISTS',
						),
					);
					break;
				case 'not_listed':
					$meta_query[] = array(
						'relation' => 'OR',
						array(
							'key'     => '_ebay_item_id',
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => '_ebay_item_id',
							'value'   => '',
							'compare' => '=',
						),
					);
					break;
				case 'ended':
					$meta_query[] = array(
						'key'     => '_ebay_listing_status',
						'value'   => 'Ended',
						'compare' => '=',
					);
					break;
				case 'auction':
					$meta_query[] = array(
						'key'     => '_ebay_listing_type',
						'value'   => 'Chinese',
						'compare' => '=',
					);
					break;
				case 'fixed':
					$meta_query[] = array(
						'key'     => '_ebay_listing_type',
						'value'   => 'FixedPriceItem',
						'compare' => '=',
					);
					break;
			}

			$query->set( 'meta_query', $meta_query );
		}

		// Handle sortable column.
		if ( 'tcgiant_ebay' === $query->get( 'orderby' ) ) {
			$query->set( 'meta_key', '_ebay_item_id' );
			$query->set( 'orderby', 'meta_value' );
		}
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Verify Product (Dry Run)
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * AJAX: Verify a product listing without creating it (VerifyAddItem).
	 */
	public function ajax_verify_product() {
		check_ajax_referer( 'tcgiant_sync_ajax' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
		}

		$product_id = isset( $_POST['product_id'] ) ? (int) $_POST['product_id'] : 0;
		if ( ! $product_id ) {
			wp_send_json_error( array( 'message' => 'Invalid product ID.' ) );
		}

		$exporter = TCGiant_Sync_Exporter::instance();

		// Save per-product override fields from the form before verifying.
		$override_fields = array(
			'override_category_id'        => '_ebay_export_category_id',
			'override_category_typed'     => '_ebay_export_category_typed',
			'override_condition_id'       => '_ebay_export_condition_id',
			'override_item_type'          => '_ebay_export_item_type',
			'override_condition_type'     => '_ebay_export_condition_type',
			'override_grader_id'          => '_ebay_export_grader_id',
			'override_grade_value'        => '_ebay_export_grade_value',
			'override_cert_number'        => '_ebay_export_cert_number',
			'override_coin_year'          => '_ebay_export_coin_year',
			'override_ungraded_condition' => '_ebay_export_ungraded_condition',
			'override_listing_type'       => '_ebay_export_listing_type',
			'override_listing_duration'   => '_ebay_export_listing_duration',
			'override_fulfillment_policy' => '_ebay_export_fulfillment_policy',
		);
		$cat_before = isset( $_POST['override_category_id'] ) ? array( (string) get_post_meta( $product_id, '_ebay_export_category_id', true ), (string) get_post_meta( $product_id, '_ebay_export_category_name', true ) ) : array( '', '' );
		foreach ( $override_fields as $post_key => $meta_key ) {
			if ( isset( $_POST[ $post_key ] ) ) {
				$value = sanitize_text_field( wp_unslash( $_POST[ $post_key ] ) );
				update_post_meta( $product_id, $meta_key, $value );
			}
		}
		// The category's name goes with it, never one left from another
		// category (3.28.9).
		if ( isset( $_POST['override_category_id'] ) ) {
			update_post_meta( $product_id, '_ebay_export_category_name', self::category_name_to_keep( $cat_before[0], sanitize_text_field( wp_unslash( $_POST['override_category_id'] ) ), $cat_before[1], isset( $_POST['override_category_name'] ) ? sanitize_text_field( wp_unslash( $_POST['override_category_name'] ) ) : null ) );
		}

		// Item specifics travel with the button, because the product itself may
		// not have been saved since they were typed.
		if ( ! empty( $_POST['specifics_present'] ) ) {
			self::save_entered_specifics( $product_id, $_POST['specifics'] ?? array() );
		}

		// And so do its listing template and eBay-only description.
		if ( class_exists( 'TCGiant_Sync_Template_Admin' ) ) {
			TCGiant_Sync_Template_Admin::save_product_fields( $product_id, $_POST );
		}

		// And its eBay price (3.29.0).
		TCGiant_Sync_Ebay_Price::save_posted( $product_id, $_POST, 'override_ebay_price' );

		// And its product identifier (3.30.3).
		TCGiant_Sync_Identifiers::save_posted( $product_id, $_POST );

		// And its listing options (3.38.0).
		TCGiant_Sync_Listing_Options::save_posted( $product_id, $_POST );

		// Settled as a new listing's, which Verify checks (3.28.9): an eBay
		// Motors category is verified on eBay Motors.
		$settings = $exporter->settle_motors( $exporter->get_export_settings( $product_id ), true );
		$valid    = $exporter->validate_export_settings( $settings );
		if ( is_wp_error( $valid ) ) {
			wp_send_json_error( array( 'message' => $valid->get_error_message() ) );
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			wp_send_json_error( array( 'message' => 'Product not found.' ) );
		}

		// The check Push runs, so Verify names the missing fields too. It did not:
		// a merchant who pressed Verify twice got eBay's wording each time and
		// never learned that the plugin could have told them which attribute to add.
		$missing_aspects = $exporter->find_missing_required_aspects( $product, $settings );
		if ( ! empty( $missing_aspects ) ) {
			wp_send_json_error( array( 'message' => sprintf(
				/* translators: %s: comma-separated list of eBay aspect names */
				__( 'eBay requires these item specifics for the selected category and they are empty: %s. Add them as product attributes (Product data, Attributes tab), then try again.', 'tcgiant-sync' ),
				implode( ', ', $missing_aspects )
			) ) );
		}

		// Build the item a push would add, and refuse what the push refuses
		// before any call: a description over eBay's 500,000 characters.
		$item_xml = $exporter->build_item_xml_public( $product, $settings );

		// A product unlinked from a live listing (3.53.0): Verify makes
		// nothing, so it is not refused, but says what a push would be - from
		// the mark alone, with no call to eBay (unlinked_verify_line() reads
		// it, and says nothing without one) - whatever else it says: after a
		// refusal made here, after eBay's, or after its success. Asked only
		// where the class that keeps the mark is loaded, which the line reads
		// it through.
		$unlinked = '';
		if ( class_exists( 'TCGiant_Sync_Listing_Link' ) ) {
			$unlinked = TCGiant_Sync_Exporter::unlinked_verify_line( $product_id );
		}
		// A refusal is shown as text (the script's .text()), so the line goes
		// as it is; a success as HTML, so escaped (below).
		$unlinked_said = '' !== $unlinked ? "\n" . $unlinked : '';

		$too_long = $exporter->description_too_long();
		if ( is_wp_error( $too_long ) ) {
			wp_send_json_error( array( 'message' => $too_long->get_error_message() . $unlinked_said ) );
		}

		// Through the call the push would add it with: VerifyAddFixedPriceItem
		// for anything fixed-price, variations above all, which VerifyAddItem
		// ignores. Verify checks a new listing, so the choice is made as for one,
		// from the format this product would be listed in now.
		$api    = TCGiant_Sync_API::instance();
		$fixed  = $exporter->uses_fixed_price_calls( $product, $settings, '' );
		$verify = function ( $item ) use ( $api, $fixed, $settings ) {
			$full_xml = '<Item>' . "\n" . $item . "\n" . '</Item>';
			return TCGiant_Sync_Exporter::on_listing_site( $settings, function () use ( $api, $fixed, $full_xml ) {
				return $fixed ? $api->verify_add_fixed_price_item( $full_xml ) : $api->verify_add_item( $full_xml );
			} );
		};
		$result = $verify( $item_xml );

		// eBay's refusal for a missing UPC, EAN or ISBN alone (3.30.3 fix
		// round 1): learnt, and checked once more with "Does not apply".
		$resend = $exporter->identifier_resend( $product, $settings, $result );
		if ( is_wp_error( $resend ) ) {
			$result = $resend;
		} elseif ( null !== $resend ) {
			$result = $verify( $resend );
		}

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() . $unlinked_said ) );
		}

		// Parse fees from normalized API response (name => amount).
		$fees = array();
		if ( ! empty( $result['fees'] ) ) {
			foreach ( $result['fees'] as $name => $amount ) {
				if ( $amount > 0 ) {
					$fees[] = $name . ': ' . self::fee_amount( $amount );
				}
			}
		}

		// eBay's Warning about the shop category, which otherwise reads as "No
		// errors" for a listing eBay would put in Other (3.33.0 fix round 1).
		$warned = TCGiant_Sync_Shop_Categories::verify_warning( $result );
		// And eBay's Warning that it would drop a listing option - a subtitle
		// or condition note the category does not take, a second category -
		// which a push would otherwise only log after the fact (3.38.0 fix
		// round 2).
		$warned = trim( $warned . ' ' . TCGiant_Sync_Listing_Options::verify_said( $result ) );

		$msg = '' === $warned ? __( '✅ Listing verified! No errors.', 'tcgiant-sync' ) : '⚠️ ' . $warned;
		if ( ! empty( $fees ) ) {
			$msg .= "\n" . __( 'Estimated fees: ', 'tcgiant-sync' ) . implode( ', ', $fees );
		}
		// The unlinked line (above), escaped: the page shows a success as HTML.
		if ( '' !== $unlinked ) {
			$msg .= "\n" . esc_html( $unlinked );
		}

		wp_send_json_success( array( 'message' => $msg, 'fees' => $fees ) );
	}

	/**
	 * A fee Verify reports, in the currency of the shop's eBay site.
	 *
	 * Every fee was shown with "$", whatever the site, so a shop on eBay.co.uk
	 * or eBay.de read its fees as dollars. eBay quotes them in the site's own
	 * currency. One this does not know is written after the amount by its
	 * code, and with no currency at all the amount is left bare rather than
	 * given a guess.
	 *
	 * @param float $amount The fee.
	 * @return string
	 */
	private static function fee_amount( $amount ) {
		$config   = TCGiant_Sync_API::instance()->get_marketplace_config();
		$currency = is_array( $config ) ? strtoupper( (string) ( $config['currency'] ?? '' ) ) : '';
		$symbols  = array( 'USD' => '$', 'GBP' => '£', 'EUR' => '€', 'CAD' => 'C$', 'AUD' => 'A$' );
		$number   = number_format( (float) $amount, 2 );

		if ( isset( $symbols[ $currency ] ) ) {
			return $symbols[ $currency ] . $number;
		}

		return 1 === preg_match( '/^[A-Z]{3}$/', $currency ) ? $number . ' ' . $currency : $number;
	}

	// ─────────────────────────────────────────────────────────────────────────
	// eBay Column on WooCommerce Orders
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Add eBay column to WooCommerce Orders list.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_order_ebay_column( $columns ) {
		$new_columns = array();
		foreach ( $columns as $key => $label ) {
			$new_columns[ $key ] = $label;
			if ( 'order_number' === $key ) {
				$new_columns['tcgiant_ebay_order'] = __( 'eBay', 'tcgiant-sync' );
			}
		}
		return $new_columns;
	}

	/**
	 * Render eBay column content (HPOS orders table).
	 *
	 * @param string   $column_name Column identifier.
	 * @param WC_Order $order       Order object.
	 */
	public function render_order_ebay_column( $column_name, $order ) {
		if ( 'tcgiant_ebay_order' !== $column_name ) {
			return;
		}

		$ebay_order_id = $order->get_meta( '_ebay_order_id' );
		if ( ! empty( $ebay_order_id ) ) {
			echo '<span style="display:inline-flex;align-items:center;gap:4px;font-size:12px;">';
			echo '<span style="color:#e53238;font-weight:600;">eBay</span> ';
			echo '<span style="color:#555;">' . esc_html( $ebay_order_id ) . '</span>';
			echo '</span>';
		} else {
			echo '<span style="color:#ccc;">—</span>';
		}
	}

	/**
	 * Render eBay column content (legacy post-based orders).
	 *
	 * @param string $column_name Column identifier.
	 * @param int    $post_id     Post ID.
	 */
	public function render_order_ebay_column_legacy( $column_name, $post_id ) {
		if ( 'tcgiant_ebay_order' !== $column_name ) {
			return;
		}

		$ebay_order_id = get_post_meta( $post_id, '_ebay_order_id', true );
		if ( ! empty( $ebay_order_id ) ) {
			echo '<span style="display:inline-flex;align-items:center;gap:4px;font-size:12px;">';
			echo '<span style="color:#e53238;font-weight:600;">eBay</span> ';
			echo '<span style="color:#555;">' . esc_html( $ebay_order_id ) . '</span>';
			echo '</span>';
		} else {
			echo '<span style="color:#ccc;">—</span>';
		}
	}
}
