<?php
/**
 * Harness: a newer TCGiant Sync said on its own pages, and one-click
 * automatic updates (3.47.0).
 *
 * Loaded for real: TCGiant_Sync_Updates; WordPress's own plugin.php and
 * WP_Hook (tests/wordpress); and the bundled Plugin Update Checker, built as
 * tcgiant-sync.php builds it, its own files untouched - so what the notice
 * reads is what the update checker really puts in update_plugins, through its
 * site_transient_update_plugins filter, from the update it keeps. WordPress's
 * get_site_transient() is played as WordPress runs it (the pre_ filter, the
 * stored value, the site_transient_ filter).
 *
 * WordPress's automatic updater is not on disk here: the lines of it this
 * relies on are played from WordPress's source as known (WP_Automatic_Updater:
 * run() updates each entry of update_plugins' response, update() hands
 * $item->plugin to Plugin_Upgrader::upgrade(), should_update() takes the
 * user's choice from auto_update_plugins by $item->plugin and asks the
 * auto_update_plugin filter last; WP_Upgrader::run() and install_package()
 * fire upgrader_package_options, upgrader_pre_install and
 * upgrader_source_selection with the hook_extra Plugin_Upgrader::upgrade()
 * gives, array( 'plugin' => $plugin, ... )) and said so in the notes.
 *
 * Every HTTP request is counted: wp_remote_*() and wp_safe_remote_*() played
 * as WordPress's (pre_http_request first). None may be made.
 *
 * @package TCGiant_Sync
 */

$pass = 0;
$fail = 0;

function check( $label, $got, $want ) {
	global $pass, $fail;
	$ok = ( $got === $want );
	if ( $ok ) { $pass++; } else { $fail++; }
	printf( "  %s  %-96s got %-14s want %s\n", $ok ? 'PASS' : 'FAIL', $label, str_replace( "\n", ' ', var_export( $got, true ) ), str_replace( "\n", ' ', var_export( $want, true ) ) );
}

$ROOT = dirname( __DIR__ );

// The version this tree is, read from its header (as WordPress reads it).
preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', (string) file_get_contents( $ROOT . '/tcgiant-sync.php' ), $tcg_v );
define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_DEBUG', false );
define( 'WP_PLUGIN_DIR', dirname( $ROOT ) );
define( 'WPMU_PLUGIN_DIR', $ROOT . '/__no_mu_plugins__' );
define( 'TCGIANT_SYNC_VERSION', $tcg_v[1] );
define( 'TCGIANT_SYNC_BASENAME', 'tcgiant-sync/tcgiant-sync.php' );
define( 'TCGIANT_SYNC_FILE', $ROOT . '/tcgiant-sync.php' );

if ( ! function_exists( 'str_starts_with' ) ) {
	function str_starts_with( $haystack, $needle ) { return 0 === strncmp( $haystack, $needle, strlen( $needle ) ); }
}
/** WordPress's, less its stream wrappers. */
function wp_normalize_path( $path ) {
	$path = preg_replace( '|(?<=.)/+|', '/', str_replace( '\\', '/', $path ) );
	return ':' === substr( $path, 1, 1 ) ? ucfirst( $path ) : $path;
}
require __DIR__ . '/wordpress/plugin.php';
// This tree as the plugin's folder, as WordPress has a plugin linked in from elsewhere
// (wp_register_plugin_realpath()): its file is tcgiant-sync/tcgiant-sync.php.
$GLOBALS['wp_plugin_paths'] = array( wp_normalize_path( WP_PLUGIN_DIR . '/tcgiant-sync' ) => wp_normalize_path( $ROOT ) );

// --- WordPress, played -------------------------------------------------------------

class Harness_Redirect extends Exception {}
class Harness_Die extends Exception {}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $code;
		public function __construct( $code = '', $message = '' ) { $this->code = $code; unset( $message ); }
	}
}
/** WordPress's skin for an automatic update: no plugin named on it. */
class Automatic_Upgrader_Skin {
	public $said = array();
	public function feedback( $text ) { $this->said[] = $text; }
}
/** The filesystem an update is unpacked into: one folder, as GitHub's zip has. */
class Harness_Filesystem {
	public $moved = array();
	public function dirlist( $dir ) { unset( $dir ); return array( 'SurefireStudios-TCGiant-Sync-1a2b3c4' => array( 'type' => 'd' ) ); }
	public function is_dir( $dir ) { unset( $dir ); return true; }
	public function mkdir( $dir ) { unset( $dir ); return true; }
	public function move( $from, $to, $overwrite = false ) { unset( $overwrite ); $this->moved[] = array( $from, $to ); return true; }
	public function rmdir( $dir, $recursive = false ) { unset( $dir, $recursive ); return true; }
}

$GLOBALS['W'] = array();
/** A fresh site: single, one admin who can do everything, nothing stored. */
function fresh_site( $caps = null ) {
	$GLOBALS['W'] = array(
		'multisite'  => false,
		'uid'        => 1,
		'caps'       => null !== $caps ? $caps : array( 'manage_options', 'update_plugins', 'install_plugins' ),
		'screen'     => (object) array( 'id' => 'toplevel_page_tcgiant-sync' ),
		'usermeta'   => array(),
		'referer'    => 'https://shop.test/wp-admin/admin.php?page=tcgiant-settings',
		'enqueued'   => array(),
		'log'        => array(),
		'auto_off'   => false,
		'site_opts'  => $GLOBALS['W']['site_opts'] ?? array(),
		'opt_writes' => array(),
		'stored_transient' => false,
	);
	$_GET = $_POST = $_REQUEST = array();
}
$GLOBALS['HTTP'] = 0;
$GLOBALS['W']    = array( 'site_opts' => array() );
fresh_site();

function __( $text ) { return $text; }
function esc_html__( $text ) { return esc_html( $text ); }
function esc_html_e( $text ) { echo esc_html( $text ); }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
/** As WordPress: an & is drawn as &#038;. */
function esc_url( $url ) { return str_replace( array( '&amp;', '&', '"', '<', '>' ), array( '&', '&#038;', '%22', '%3C', '%3E' ), (string) $url ); }
function sanitize_text_field( $text ) { return trim( strip_tags( (string) $text ) ); }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function trailingslashit( $path ) { return rtrim( $path, '/\\' ) . '/'; }
function is_multisite() { return $GLOBALS['W']['multisite']; }
function is_admin() { return true; }
function current_user_can( $cap ) { return in_array( $cap, $GLOBALS['W']['caps'], true ); }
function get_current_user_id() { return $GLOBALS['W']['uid']; }
function get_current_screen() { return $GLOBALS['W']['screen']; }
function admin_url( $path = '' ) { return 'https://shop.test/wp-admin/' . ltrim( $path, '/' ); }
function network_admin_url( $path = '' ) { return is_multisite() ? 'https://shop.test/wp-admin/network/' . ltrim( $path, '/' ) : admin_url( $path ); }
/** WordPress's, both forms: ( key, value, url ) and ( array, url ) - the update checker's GitHub calls use the second. */
function add_query_arg( ...$a ) {
	if ( is_array( $a[0] ) ) {
		$url = (string) $a[1];
		foreach ( $a[0] as $k => $v ) {
			$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . $k . '=' . rawurlencode( (string) $v );
		}
		return $url;
	}
	return $a[2] . ( false === strpos( $a[2], '?' ) ? '?' : '&' ) . $a[0] . '=' . $a[1];
}
/** WordPress's (wp-includes/functions.php, 5.2), the site's PHP and WordPress played. */
$GLOBALS['SITE_PHP'] = PHP_VERSION;
$GLOBALS['wp_version'] = '7.1.3';
function is_php_version_compatible( $required ) { return empty( $required ) || version_compare( $GLOBALS['SITE_PHP'], $required, '>=' ); }
function is_wp_version_compatible( $required ) { return empty( $required ) || version_compare( $GLOBALS['wp_version'], $required, '>=' ); }
function wp_create_nonce( $action ) { return substr( md5( 'nonce|' . $action . '|' . get_current_user_id() ), 0, 10 ); }
/** As WordPress: the URL with its nonce, & drawn as &amp;. */
function wp_nonce_url( $url, $action ) { return esc_html( add_query_arg( '_wpnonce', wp_create_nonce( $action ), str_replace( '&amp;', '&', $url ) ) ); }
function wp_nonce_field( $action ) { echo '<input type="hidden" id="_wpnonce" name="_wpnonce" value="' . esc_attr( wp_create_nonce( $action ) ) . '" /><input type="hidden" name="_wp_http_referer" value="/wp-admin/admin.php?page=tcgiant-settings" />'; }
function check_admin_referer( $action ) {
	if ( ( $_REQUEST['_wpnonce'] ?? '' ) !== wp_create_nonce( $action ) ) {
		throw new Harness_Die( 'The link you followed has expired.' );
	}
	return 1;
}
function wp_die( $message = '' ) { throw new Harness_Die( (string) $message ); }
function wp_get_referer() { return $GLOBALS['W']['referer']; }
function wp_safe_redirect( $url ) { throw new Harness_Redirect( $url ); }
function get_user_meta( $uid, $key, $single = false ) { unset( $single ); return $GLOBALS['W']['usermeta'][ $uid ][ $key ] ?? ''; }
function update_user_meta( $uid, $key, $value ) { $GLOBALS['W']['usermeta'][ $uid ][ $key ] = $value; return true; }
function get_site_option( $name, $default = false ) { return array_key_exists( $name, $GLOBALS['W']['site_opts'] ) ? $GLOBALS['W']['site_opts'][ $name ] : $default; }
function update_site_option( $name, $value ) { $GLOBALS['W']['site_opts'][ $name ] = $value; $GLOBALS['W']['opt_writes'][] = $name; return true; }
function delete_site_option( $name ) { unset( $GLOBALS['W']['site_opts'][ $name ] ); return true; }
function get_option( $name, $default = false ) { return get_site_option( $name, $default ); }
/** As WordPress's get_site_transient(): the pre_ filter, the stored value, the filter on it. */
function get_site_transient( $transient ) {
	$pre = apply_filters( "pre_site_transient_{$transient}", false, $transient );
	if ( false !== $pre ) {
		return $pre;
	}
	$value = 'update_plugins' === $transient ? $GLOBALS['W']['stored_transient'] : false;
	return apply_filters( "site_transient_{$transient}", $value, $transient );
}
/** WordPress 5.5+'s, in wp-admin/includes/update.php. */
function wp_is_auto_update_enabled_for_type( $type ) {
	$enabled = ! $GLOBALS['W']['auto_off'];
	return 'plugin' === $type ? apply_filters( 'plugins_auto_update_enabled', $enabled ) : false;
}
function add_thickbox() { $GLOBALS['W']['enqueued'][] = 'thickbox'; }
function wp_enqueue_script( $handle ) { $GLOBALS['W']['enqueued'][] = $handle; }
// The update checker's own needs.
function get_plugin_data( $file ) { unset( $file ); return array( 'Name' => 'TCGiant Sync', 'Version' => TCGIANT_SYNC_VERSION, 'PluginURI' => 'https://tcgiant.com/pro/', 'TextDomain' => 'tcgiant-sync' ); }
function wp_next_scheduled( $hook ) { return $GLOBALS['W']['cron'][ $hook ] ?? false; }
function wp_schedule_event( $time, $recurrence, $hook ) { $GLOBALS['W']['cron'][ $hook ] = $time; unset( $recurrence ); return true; }
function wp_clear_scheduled_hook( $hook ) { unset( $GLOBALS['W']['cron'][ $hook ] ); }
function wp_rand( $min = 0, $max = 0 ) { return (int) ( ( $min + $max ) / 2 ); }
function wp_doing_cron() { return false; }
// Every way WordPress makes an HTTP request, counted; pre_http_request asked first, as WP_Http::request() does.
function harness_http( $url, $args = array() ) {
	$GLOBALS['HTTP']++;
	$pre = apply_filters( 'pre_http_request', false, $args, $url );
	return false !== $pre ? $pre : new WP_Error( 'harness', 'no network here' );
}
function wp_remote_get( $url, $args = array() ) { return harness_http( $url, $args ); }
function wp_remote_post( $url, $args = array() ) { return harness_http( $url, $args ); }
function wp_remote_head( $url, $args = array() ) { return harness_http( $url, $args ); }
function wp_remote_request( $url, $args = array() ) { return harness_http( $url, $args ); }
function wp_safe_remote_get( $url, $args = array() ) { return harness_http( $url, $args ); }
function wp_safe_remote_post( $url, $args = array() ) { return harness_http( $url, $args ); }
function wp_safe_remote_request( $url, $args = array() ) { return harness_http( $url, $args ); }
$GLOBALS['PRE_HTTP'] = 0;
add_filter( 'pre_http_request', function ( $pre ) { $GLOBALS['PRE_HTTP']++; return $pre; }, 1 );

class TCGiant_Sync_Logger {
	public static function log( $message, $level = 'info' ) { $GLOBALS['W']['log'][] = array( $level, $message ); }
}

require $ROOT . '/includes/class-tcgiant-sync-updates.php';

// --- the update checker, built as tcgiant-sync.php builds it ------------------------

require $ROOT . '/includes/plugin-update-checker/plugin-update-checker.php';
$PUC = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
	'https://github.com/SurefireStudios/TCGiant-Sync/',
	TCGIANT_SYNC_FILE,
	'tcgiant-sync'
);
$PUC->setBranch( 'main' );
$tcg_main = (string) file_get_contents( $ROOT . '/tcgiant-sync.php' );
$HAVE     = TCGIANT_SYNC_VERSION;
$FILE     = 'tcgiant-sync/tcgiant-sync.php';

/** The update checker's last answer, as its own check would have kept it: a newer version on GitHub, or none. */
function puc_knows( $version ) {
	global $PUC;
	$update = null;
	if ( null !== $version ) {
		$update = \YahnisElsts\PluginUpdateChecker\v5p7\Plugin\Update::fromObject( (object) array(
			'slug'         => 'tcgiant-sync',
			'version'      => $version,
			'download_url' => 'https://api.github.com/repos/SurefireStudios/TCGiant-Sync/zipball/v' . $version,
			'homepage'     => 'https://tcgiant.com/pro/',
			'requires_php' => '7.4',
			'tested'       => '7.1',
		) );
	}
	$PUC->getUpdateState()->setUpdate( $update )->save();
}
/** A version above this one, by its last part. */
function newer( $by = 1 ) {
	$parts = explode( '.', TCGIANT_SYNC_VERSION );
	$parts[ count( $parts ) - 1 ] = (string) ( (int) end( $parts ) + $by );
	return implode( '.', $parts );
}
function draw( $callback ) {
	ob_start();
	try {
		call_user_func( $callback );
	} finally {
		$html = (string) ob_get_clean();
	}
	return $html;
}
function notice() { return draw( array( 'TCGiant_Sync_Updates', 'update_notice' ) ); }
function card() { return draw( array( 'TCGiant_Sync_Updates', 'render_settings_card' ) ); }
/** Every href in some HTML, as a browser reads it. */
function hrefs( $html ) {
	preg_match_all( '/href="([^"]*)"/', $html, $m );
	return array_map( function ( $h ) { return html_entity_decode( $h, ENT_QUOTES, 'UTF-8' ); }, $m[1] );
}
function href_with( $html, $needle ) {
	foreach ( hrefs( $html ) as $h ) {
		if ( false !== strpos( $h, $needle ) ) {
			return $h;
		}
	}
	return '';
}
function query_of( $url ) {
	parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
	return $q;
}
/** A request to admin-post.php: its handler run; where it sent the browser, or why it stopped. */
function post_to( $handler, array $get, array $post = array() ) {
	$_GET     = $get;
	$_POST    = $post;
	$_REQUEST = array_merge( $get, $post );
	try {
		call_user_func( array( 'TCGiant_Sync_Updates', $handler ) );
		$out = 'returned';
	} catch ( Harness_Redirect $r ) {
		$out = 'redirect ' . $r->getMessage();
	} catch ( Harness_Die $d ) {
		$out = 'died ' . $d->getMessage();
	}
	$_GET = $_POST = $_REQUEST = array();
	return $out;
}
function auto_list() { return get_site_option( 'auto_update_plugins', 'unset' ); }

// ─────────────────────────────────────────────────────────────────────────────
echo "\nWHAT THE UPDATE CHECKER PUTS IN update_plugins\n" . str_repeat( '=', 140 ) . "\n";

check( 'tcgiant-sync.php builds the update checker this way (GitHub, its slug, branch main)', array( false !== strpos( $tcg_main, "PucFactory::buildUpdateChecker(\n\t\t\t'https://github.com/SurefireStudios/TCGiant-Sync/',\n\t\t\tTCGIANT_SYNC_FILE,\n\t\t\t'tcgiant-sync'\n\t\t);" ), false !== strpos( $tcg_main, "->setBranch('main');" ) ), array( true, true ) );
check( '  a GitHub checker of this plugin\'s file, its slug and folder', array( get_class( $PUC ), $PUC->pluginFile, $PUC->slug, $PUC->directoryName ), array( 'YahnisElsts\PluginUpdateChecker\v5p7\Vcs\PluginUpdateChecker', $FILE, 'tcgiant-sync', 'tcgiant-sync' ) );

puc_knows( null );
$t = get_site_transient( 'update_plugins' );
check( 'nothing newer: no entry in response, a no_update entry (the update checker adds one for the Plugins page\'s switch)', array( isset( $t->response[ $FILE ] ), isset( $t->no_update[ $FILE ] ) ), array( false, true ) );
$e = $t->no_update[ $FILE ];
check( '  its fields: id, slug, plugin, new_version (the version running), package', array( $e->id, $e->slug, $e->plugin, $e->new_version, $e->package ), array( $FILE, 'tcgiant-sync', $FILE, $HAVE, '' ) );
check( '  known(): no newer version known (never "up to date"), the entry kept', array( TCGiant_Sync_Updates::known()['state'], TCGiant_Sync_Updates::known()['version'], TCGiant_Sync_Updates::known()['entry']->plugin ), array( 'none_newer', $HAVE, $FILE ) );

$NEW = newer();
puc_knows( $NEW );
$t = get_site_transient( 'update_plugins' );
$e = $t->response[ $FILE ] ?? null;
check( 'a newer version known: the entry in response, keyed by the plugin\'s file, none in no_update', array( is_object( $e ), isset( $t->no_update[ $FILE ] ) ), array( true, false ) );
check( '  its fields: slug, plugin, new_version, package (GitHub\'s zip), id (the update checker\'s 0), autoupdate false', array( $e->slug, $e->plugin, $e->new_version, $e->package, $e->id, $e->autoupdate ), array( 'tcgiant-sync', $FILE, $NEW, 'https://api.github.com/repos/SurefireStudios/TCGiant-Sync/zipball/v' . $NEW, 0, false ) );
check( '  known(): available, that version', array( TCGiant_Sync_Updates::known()['state'], TCGiant_Sync_Updates::known()['version'] ), array( 'available', $NEW ) );
puc_knows( $HAVE );
check( 'the update checker keeping the version running (just updated): no newer version known', array( isset( get_site_transient( 'update_plugins' )->response[ $FILE ] ), TCGiant_Sync_Updates::known()['state'] ), array( false, 'none_newer' ) );
puc_knows( null );
add_filter( 'pre_site_transient_update_plugins', $tcg_empty = function () { return (object) array( 'response' => array(), 'no_update' => array() ); } );
check( 'WordPress holding nothing for the plugin (the update checker not there): unknown', array( TCGiant_Sync_Updates::known()['state'], TCGiant_Sync_Updates::known()['entry'] ), array( 'unknown', null ) );
remove_filter( 'pre_site_transient_update_plugins', $tcg_empty );
add_filter( 'pre_site_transient_update_plugins', $tcg_odd = function () { return (object) array( 'response' => array( 'tcgiant-sync/tcgiant-sync.php' => (object) array( 'new_version' => '9.9.9<script>', 'plugin' => 'tcgiant-sync/tcgiant-sync.php' ) ) ); } );
check( '  a new_version that is not a version: unknown (never printed, never "no newer": WordPress may still offer it), the entry kept', array( TCGiant_Sync_Updates::known()['state'], TCGiant_Sync_Updates::known()['entry']->plugin ?? null, TCGiant_Sync_Updates::health_row()['text'] ), array( 'unknown', $FILE, $HAVE ) );
foreach ( array( "3.48.0\n", '3.48.0 ', ' 3.48.0', '3.48.0<b>x</b>', 'v3.48.0', '' ) as $tcg_bad ) {
	add_filter( 'pre_site_transient_update_plugins', $tcg_bad_f = function () use ( $tcg_bad ) { return (object) array( 'response' => array( 'tcgiant-sync/tcgiant-sync.php' => (object) array( 'new_version' => $tcg_bad, 'plugin' => 'tcgiant-sync/tcgiant-sync.php' ) ) ); } );
	check( '    ' . json_encode( $tcg_bad ) . ': not a version (anchored at the end), unknown', array( TCGiant_Sync_Updates::is_version( $tcg_bad ), TCGiant_Sync_Updates::known()['state'] ), array( false, 'unknown' ) );
	remove_filter( 'pre_site_transient_update_plugins', $tcg_bad_f );
}
remove_filter( 'pre_site_transient_update_plugins', $tcg_odd );
add_filter( 'pre_site_transient_update_plugins', $tcg_old = function () { return (object) array( 'response' => array( 'tcgiant-sync/tcgiant-sync.php' => (object) array( 'new_version' => '3.30.4', 'plugin' => 'tcgiant-sync/tcgiant-sync.php' ) ) ); } );
check( '  an older version listed: never offered, no newer version known', TCGiant_Sync_Updates::known()['state'], 'none_newer' );
remove_filter( 'pre_site_transient_update_plugins', $tcg_old );
add_filter( 'pre_site_transient_update_plugins', $tcg_same = function () { return (object) array( 'response' => array( 'tcgiant-sync/tcgiant-sync.php' => (object) array( 'new_version' => TCGIANT_SYNC_VERSION, 'plugin' => 'tcgiant-sync/tcgiant-sync.php' ) ) ); } );
check( '  the version running listed as new: never offered, no newer version known', array( TCGiant_Sync_Updates::known()['state'], TCGiant_Sync_Updates::health_row()['text'] ), array( 'none_newer', $HAVE . ', no newer version known' ) );
remove_filter( 'pre_site_transient_update_plugins', $tcg_same );
add_filter( 'pre_site_transient_update_plugins', $tcg_none = function () { return 'not an object'; } );
check( '  a transient that is not an object: unknown', TCGiant_Sync_Updates::known()['state'], 'unknown' );
remove_filter( 'pre_site_transient_update_plugins', $tcg_none );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nWORDPRESS'S AUTOMATIC UPDATER AND THE UPDATE CHECKER'S ENTRY\n" . str_repeat( '=', 140 ) . "\n";

/**
 * WordPress 5.5+'s WP_Automatic_Updater::should_update() for a plugin, the
 * lines that decide (played from WordPress's source as known, not fetched):
 * an entry's own autoupdate flag forces it; else the user's choice, the
 * plugin's file ($item->plugin) in auto_update_plugins; disable_autoupdate
 * stops it; the auto_update_plugin filter has the last word; a PHP the
 * release requires above this one stops it.
 */
function wp_should_update_plugin( $item ) {
	if ( ! empty( $item->autoupdate ) ) {
		$update = true;
	} else {
		$update = in_array( $item->plugin, (array) get_site_option( 'auto_update_plugins', array() ), true );
	}
	if ( ! empty( $item->disable_autoupdate ) ) {
		$update = false;
	}
	$update = apply_filters( 'auto_update_plugin', $update, $item );
	if ( ! $update ) {
		return false;
	}
	return ! ( ! empty( $item->requires_php ) && version_compare( PHP_VERSION, $item->requires_php, '<' ) );
}
/** WP_Automatic_Updater::run(): each entry of update_plugins' response it would update, by update()'s $item->plugin. */
function wp_auto_updates_due() {
	$due     = array();
	$updates = get_site_transient( 'update_plugins' );
	foreach ( ( is_object( $updates ) && ! empty( $updates->response ) ) ? $updates->response : array() as $item ) {
		if ( wp_should_update_plugin( $item ) ) {
			$due[] = $item->plugin;
		}
	}
	return $due;
}

fresh_site();
puc_knows( $NEW );
check( 'a newer version, automatic updates off (the default): WordPress\'s updater leaves it', array( auto_list(), wp_auto_updates_due() ), array( 'unset', array() ) );
TCGiant_Sync_Updates::set_auto_updates( true );
check( 'turned on here: the plugin\'s file in auto_update_plugins, and WordPress\'s updater takes the update checker\'s entry', array( auto_list(), wp_auto_updates_due() ), array( array( $FILE ), array( $FILE ) ) );
$e = get_site_transient( 'update_plugins' )->response[ $FILE ];
check( '  update() hands $item->plugin to Plugin_Upgrader::upgrade(): the plugin\'s file, the package GitHub\'s zip', array( $e->plugin, '' !== (string) $e->package ), array( $FILE, true ) );
check( '  the entry\'s autoupdate (false: the update checker never forces) leaves the choice to the user', array( $e->autoupdate, isset( $e->disable_autoupdate ) ), array( false, false ) );
add_filter( 'auto_update_plugin', $tcg_never = function () { return false; } );
check( '  a site\'s own auto_update_plugin filter still has the last word', wp_auto_updates_due(), array() );
remove_filter( 'auto_update_plugin', $tcg_never );
puc_knows( null );
check( '  nothing newer: nothing to update (the no_update entry is not updated)', wp_auto_updates_due(), array() );
puc_knows( $NEW );
TCGiant_Sync_Updates::set_auto_updates( false );
check( 'turned off here: out of auto_update_plugins, and WordPress\'s updater leaves it', array( auto_list(), wp_auto_updates_due() ), array( array(), array() ) );

// The folder: GitHub's zip unpacks to SurefireStudios-TCGiant-Sync-<commit>; the
// update checker renames it to tcgiant-sync on upgrader_source_selection, but only
// for an upgrade it knows is this plugin's. An automatic update's skin names no
// plugin, so it must learn it from the hook_extra Plugin_Upgrader::upgrade() gives.
global $wp_filesystem;
$wp_filesystem = new Harness_Filesystem();
$remote        = 'C:/wp/wp-content/upgrade/tcgiant-sync-3-48-0-zip';
$source        = $remote . '/SurefireStudios-TCGiant-Sync-1a2b3c4/';
$upgrader      = (object) array( 'skin' => new Automatic_Upgrader_Skin() );
$hook_extra    = array( 'plugin' => $e->plugin, 'type' => 'plugin', 'action' => 'update', 'temp_backup' => array() );
// WP_Upgrader::run(), then install_package(): the three filters, in WordPress's order.
apply_filters( 'upgrader_package_options', array( 'package' => $e->package, 'destination' => WP_PLUGIN_DIR, 'clear_destination' => true, 'clear_working' => true, 'hook_extra' => $hook_extra ) );
apply_filters( 'upgrader_pre_install', true, $hook_extra );
$picked = apply_filters( 'upgrader_source_selection', $source, $remote, $upgrader, $hook_extra );
check( 'an automatic update of it: the update checker renames GitHub\'s folder to tcgiant-sync, as in an update by hand', array( $picked, $wp_filesystem->moved ), array( $remote . '/tcgiant-sync/', array( array( $source, $remote . '/tcgiant-sync/' ) ) ) );
apply_filters( 'upgrader_post_install', true, $hook_extra, array() );
$wp_filesystem->moved = array();
apply_filters( 'upgrader_package_options', array( 'package' => 'https://example.test/other.zip', 'hook_extra' => array( 'plugin' => 'other/other.php', 'type' => 'plugin', 'action' => 'update' ) ) );
check( '  and another plugin\'s automatic update is left as it is', array( apply_filters( 'upgrader_source_selection', $source, $remote, $upgrader, array() ), $wp_filesystem->moved ), array( $source, array() ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nTHE NOTICE\n" . str_repeat( '=', 140 ) . "\n";

fresh_site();
puc_knows( $NEW );
$html = notice();
check( 'shown on TCGiant Sync\'s dashboard: "TCGiant Sync <new> is out. You\'re on <this>."', array( substr_count( $html, 'class="notice notice-info tcgiant-update-notice"' ), false !== strpos( $html, esc_html( 'TCGiant Sync ' . $NEW . ' is out. You\'re on ' . $HAVE . '.' ) ) ), array( 1, true ) );
check( '  with Update now, What\'s new, Turn on automatic updates and Hide until the next version', array( false !== strpos( $html, '>Update now</a>' ), false !== strpos( $html, '>What&#039;s new</a>' ), false !== strpos( $html, 'Turn on automatic updates</button>' ), false !== strpos( $html, '>Hide until the next version</a>' ) ), array( true, true, true, true ) );
foreach ( array( 'tcgiant-sync_page_tcgiant-settings', 'tcgiant-sync_page_tcgiant-listings', 'tcgiant-sync_page_tcgiant-stock-review', 'admin_page_tcgiant-wizard' ) as $id ) {
	$GLOBALS['W']['screen'] = (object) array( 'id' => $id );
	check( '  shown on ' . $id, substr_count( notice(), 'tcgiant-update-notice' ), 1 );
}
foreach ( array( 'plugins', 'dashboard', 'edit-product', 'product', 'woocommerce_page_wc-orders', 'update-core' ) as $id ) {
	$GLOBALS['W']['screen'] = (object) array( 'id' => $id );
	check( 'not shown on WordPress\'s or WooCommerce\'s own pages: ' . $id, notice(), '' );
}
$GLOBALS['W']['screen'] = null;
check( '  nor with no screen', notice(), '' );
$GLOBALS['W']['screen'] = (object) array( 'id' => 'toplevel_page_tcgiant-sync' );
puc_knows( null );
check( 'not shown when no newer version is known', notice(), '' );
add_filter( 'pre_site_transient_update_plugins', $tcg_empty );
check( '  nor when WordPress holds nothing for the plugin', notice(), '' );
remove_filter( 'pre_site_transient_update_plugins', $tcg_empty );
add_filter( 'pre_site_transient_update_plugins', $tcg_odd );
check( '  nor for a new_version that is not a version (never printed)', notice(), '' );
remove_filter( 'pre_site_transient_update_plugins', $tcg_odd );
puc_knows( $NEW );

// The links and their nonces.
$html   = notice();
$update = href_with( $html, 'update.php' );
$uq     = query_of( $update );
check( 'Update now: WordPress\'s own update link, update.php?action=upgrade-plugin for the plugin\'s file', array( strtok( $update, '?' ), $uq['action'] ?? '', $uq['plugin'] ?? '' ), array( 'https://shop.test/wp-admin/update.php', 'upgrade-plugin', $FILE ) );
check( '  its nonce WordPress\'s own action, upgrade-plugin_<file> (update.php\'s check_admin_referer)', $uq['_wpnonce'] ?? '', wp_create_nonce( 'upgrade-plugin_' . $FILE ) );
$details = href_with( $html, 'plugin-install.php' );
$dq      = query_of( $details );
check( 'What\'s new: the plugin details popup, its changelog (the release notes the update checker serves)', array( strtok( $details, '?' ), $dq['tab'] ?? '', $dq['plugin'] ?? '', $dq['section'] ?? '', $dq['TB_iframe'] ?? '' ), array( 'https://shop.test/wp-admin/plugin-install.php', 'plugin-information', 'tcgiant-sync', 'changelog', 'true' ) );
check( '  opened as WordPress\'s popup (thickbox, open-plugin-details-modal)', 1 === preg_match( '/href="[^"]*plugin-install\.php[^"]*" class="thickbox open-plugin-details-modal button"/', $html ), true );
$hide = href_with( $html, 'admin-post.php?action=tcgiant_dismiss_update_notice' );
$hq   = query_of( $hide );
check( 'Hide until the next version: admin-post.php, the version named, its own nonce', array( $hq['action'] ?? '', $hq['version'] ?? '', $hq['_wpnonce'] ?? '' ), array( 'tcgiant_dismiss_update_notice', $NEW, wp_create_nonce( 'tcgiant_dismiss_update_notice' ) ) );
check( 'Turn on automatic updates: a form to admin-post.php, state on, its own nonce', array( false !== strpos( $html, 'action="https://shop.test/wp-admin/admin-post.php"' ), false !== strpos( $html, 'name="action" value="tcgiant_auto_updates"' ), false !== strpos( $html, 'name="state" value="on"' ), false !== strpos( $html, 'name="_wpnonce" value="' . wp_create_nonce( 'tcgiant_auto_updates' ) . '"' ) ), array( true, true, true, true ) );
check( '  its words: the release out installed within about 12 hours, each later one as it comes out, and it can be turned off', array( false !== strpos( $html, esc_html( 'WordPress installs ' . $NEW . ' by itself within about 12 hours, and each later TCGiant Sync release as it comes out.' ) ), false !== strpos( $html, 'You can turn them off again here, in TCGiant Sync&#039;s Settings, or on the Plugins page.' ), false !== strpos( $html, 'name="from" value="notice"' ) ), array( true, true, true ) );
check( 'the page\'s scripts for the popup: WordPress\'s thickbox and plugin-install, on this page only', array( draw( function () { TCGiant_Sync_Updates::enqueue_update_details( 'toplevel_page_tcgiant-sync' ); } ), $GLOBALS['W']['enqueued'] ), array( '', array( 'thickbox', 'plugin-install' ) ) );
$GLOBALS['W']['enqueued'] = array();
TCGiant_Sync_Updates::enqueue_update_details( 'plugins.php' );
TCGiant_Sync_Updates::enqueue_update_details( 'index.php' );
check( '  none on other pages', $GLOBALS['W']['enqueued'], array() );
puc_knows( null );
TCGiant_Sync_Updates::enqueue_update_details( 'tcgiant-sync_page_tcgiant-settings' );
check( '  none when no newer version is known', $GLOBALS['W']['enqueued'], array() );
puc_knows( $NEW );

// A release this site's PHP or WordPress cannot take (LOW 4): said, no Update now, no "will install".
fresh_site();
puc_knows( $NEW );
add_filter( 'site_transient_update_plugins', $tcg_needs = function ( $t ) { if ( isset( $t->response['tcgiant-sync/tcgiant-sync.php'] ) ) { $t->response['tcgiant-sync/tcgiant-sync.php']->requires_php = $GLOBALS['NEEDS_PHP']; $t->response['tcgiant-sync/tcgiant-sync.php']->requires = $GLOBALS['NEEDS_WP']; } return $t; }, 20 );
$GLOBALS['NEEDS_PHP'] = '99.1';
$GLOBALS['NEEDS_WP']  = '';
$html = notice();
check( 'a release needing PHP 99.1: told, with what it needs and this site\'s PHP; no Update now', array( substr_count( $html, 'tcgiant-update-notice' ), false !== strpos( $html, esc_html( 'It needs PHP 99.1, and this site runs PHP ' . PHP_VERSION . ', so it cannot be installed here yet.' ) ), href_with( $html, 'update.php' ), href_with( $html, 'plugin-install.php' ) !== '' ), array( 1, true, '', true ) );
check( '  the switch\'s words not promising it (the general words)', array( false !== strpos( $html, 'within about 12 hours' ), false !== strpos( $html, 'WordPress installs each new TCGiant Sync release by itself as it comes out' ) ), array( false, true ) );
TCGiant_Sync_Updates::set_auto_updates( true );
$html = notice();
check( '  with automatic updates on: no "will install" (WordPress\'s updater skips it)', array( false !== strpos( $html, 'will install it by itself' ), false !== strpos( $html, 'It needs PHP 99.1' ) ), array( false, true ) );
$html = card();
check( '  Settings: said, no Update now, What\'s new kept', array( false !== strpos( $html, 'It needs PHP 99.1' ), href_with( $html, 'update.php' ), href_with( $html, 'plugin-install.php' ) !== '' ), array( true, '', true ) );
TCGiant_Sync_Updates::set_auto_updates( false );
$GLOBALS['NEEDS_PHP'] = '';
$GLOBALS['NEEDS_WP']  = '99.2';
$html = notice();
check( 'a release needing WordPress 99.2: told, no Update now', array( false !== strpos( $html, 'It needs WordPress 99.2 or later, so it cannot be installed here yet.' ), href_with( $html, 'update.php' ) ), array( true, '' ) );
$GLOBALS['NEEDS_PHP'] = '7.4';
$GLOBALS['NEEDS_WP']  = '5.8';
$html = notice();
check( 'a release this site meets (PHP 7.4, WordPress 5.8): Update now as before, no "needs"', array( href_with( $html, 'update.php' ) !== '', false !== strpos( $html, 'It needs' ) ), array( true, false ) );
$GLOBALS['SITE_PHP'] = '7.3.33';
check( '  this site on PHP 7.3: needs PHP 7.4', TCGiant_Sync_Updates::needs( get_site_transient( 'update_plugins' )->response[ $FILE ] ), 'It needs PHP 7.4, and this site runs PHP ' . PHP_VERSION . ', so it cannot be installed here yet.' );
$GLOBALS['SITE_PHP'] = PHP_VERSION;
check( '  the update checker\'s own entry carries requires_php as a string or false, and no requires: nothing needed', array( TCGiant_Sync_Updates::needs( (object) array( 'requires_php' => false ) ), TCGiant_Sync_Updates::needs( null ), TCGiant_Sync_Updates::needs( (object) array() ) ), array( '', '', '' ) );
remove_filter( 'site_transient_update_plugins', $tcg_needs, 20 );
fresh_site();
puc_knows( $NEW );
$html = notice();

// Escaped: the installed version printed is text.
check( 'the versions are printed as text', array( false !== strpos( $html, '<strong>' ), substr_count( $html, '<script' ) ), array( true, 0 ) );

// Capabilities.
fresh_site( array( 'manage_options', 'update_plugins' ) );
$html = notice();
check( 'no install_plugins: What\'s new is the GitHub releases page, in a new tab', array( href_with( $html, 'github.com' ), false !== strpos( $html, 'target="_blank" rel="noopener noreferrer"' ), href_with( $html, 'plugin-install.php' ) ), array( 'https://github.com/SurefireStudios/TCGiant-Sync/releases', true, '' ) );
TCGiant_Sync_Updates::enqueue_update_details( 'toplevel_page_tcgiant-sync' );
check( '  and no popup scripts', $GLOBALS['W']['enqueued'], array() );
fresh_site( array( 'manage_options' ) );
$html = notice();
check( 'manage_options without update_plugins (one site): told, with no Update now and no switch', array( substr_count( $html, 'tcgiant-update-notice' ), href_with( $html, 'update.php' ), false !== strpos( $html, 'Turn on automatic updates' ), false !== strpos( $html, 'Ask whoever looks after this site&#039;s plugins to update it.' ) ), array( 1, '', false, true ) );
fresh_site( array( 'update_plugins', 'install_plugins' ) );
check( 'without manage_options (not one who sees TCGiant Sync\'s pages): nothing', notice(), '' );

// A network.
fresh_site( array( 'manage_options' ) );
$GLOBALS['W']['multisite'] = true;
check( 'a network\'s site admin, who cannot update plugins: nothing, as WordPress tells only those who can', notice(), '' );
fresh_site();
$GLOBALS['W']['multisite'] = true;
$html   = notice();
$update = href_with( $html, 'update.php' );
check( 'a network\'s super admin: told; Update now in the network admin, as WordPress\'s own links are', array( substr_count( $html, 'tcgiant-update-notice' ), strtok( $update, '?' ), query_of( $update )['_wpnonce'] ?? '' ), array( 1, 'https://shop.test/wp-admin/network/update.php', wp_create_nonce( 'upgrade-plugin_' . $FILE ) ) );
check( '  What\'s new in the network admin\'s plugin-install.php', strtok( href_with( $html, 'plugin-install.php' ), '?' ), 'https://shop.test/wp-admin/network/plugin-install.php' );
check( '  and no switch: WordPress sets automatic updates in Network Admin, Plugins, only', array( false !== strpos( $html, 'Turn on automatic updates' ), TCGiant_Sync_Updates::switch_state() ), array( false, '' ) );

// Hidden for a version, per user.
fresh_site();
puc_knows( $NEW );
check( 'Hide until the next version, with its nonce: saved for this user, back where the user was', array( post_to( 'handle_dismiss', array( 'action' => 'tcgiant_dismiss_update_notice', 'version' => $NEW, '_wpnonce' => wp_create_nonce( 'tcgiant_dismiss_update_notice' ) ) ), get_user_meta( 1, 'tcgiant_sync_update_dismissed', true ) ), array( 'redirect https://shop.test/wp-admin/admin.php?page=tcgiant-settings', $NEW ) );
check( '  the notice is gone for this user', notice(), '' );
$GLOBALS['W']['uid'] = 2;
check( '  and still shown to another', substr_count( notice(), 'tcgiant-update-notice' ), 1 );
$GLOBALS['W']['uid'] = 1;
$NEWER = newer( 2 );
puc_knows( $NEWER );
check( 'a newer version again: shown again, naming it', array( substr_count( notice(), 'tcgiant-update-notice' ), false !== strpos( notice(), esc_html( 'TCGiant Sync ' . $NEWER . ' is out.' ) ) ), array( 1, true ) );
puc_knows( $NEW );
check( '  the update checker back at the version hidden: hidden', notice(), '' );
$GLOBALS['W']['referer'] = false;
check( 'with no referer: back to the dashboard', post_to( 'handle_dismiss', array( 'version' => $NEWER, '_wpnonce' => wp_create_nonce( 'tcgiant_dismiss_update_notice' ) ) ), 'redirect https://shop.test/wp-admin/admin.php?page=tcgiant-sync' );
fresh_site();
check( 'without its nonce: stopped, nothing saved', array( post_to( 'handle_dismiss', array( 'version' => $NEW, '_wpnonce' => 'wrong' ) ), get_user_meta( 1, 'tcgiant_sync_update_dismissed', true ) ), array( 'died The link you followed has expired.', '' ) );
check( '  another user\'s nonce: stopped', ( function () use ( $NEW ) { $GLOBALS['W']['uid'] = 7; $n = wp_create_nonce( 'tcgiant_dismiss_update_notice' ); $GLOBALS['W']['uid'] = 1; return post_to( 'handle_dismiss', array( 'version' => $NEW, '_wpnonce' => $n ) ); } )(), 'died The link you followed has expired.' );
check( '  a version that is not one: nothing saved', array( post_to( 'handle_dismiss', array( 'version' => 'latest', '_wpnonce' => wp_create_nonce( 'tcgiant_dismiss_update_notice' ) ) ), get_user_meta( 1, 'tcgiant_sync_update_dismissed', true ) ), array( 'redirect https://shop.test/wp-admin/admin.php?page=tcgiant-settings', '' ) );
fresh_site( array( 'update_plugins' ) );
check( '  without manage_options: stopped, nothing saved', array( post_to( 'handle_dismiss', array( 'version' => $NEW, '_wpnonce' => wp_create_nonce( 'tcgiant_dismiss_update_notice' ) ) ), get_user_meta( 1, 'tcgiant_sync_update_dismissed', true ) ), array( 'died Unauthorized.', '' ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nTHE AUTOMATIC-UPDATES SWITCH\n" . str_repeat( '=', 140 ) . "\n";

fresh_site();
puc_knows( $NEW );
$GLOBALS['W']['site_opts']['auto_update_plugins'] = array( 'akismet/akismet.php', 'woocommerce/woocommerce.php' );
check( 'off by default: shown off, auto_update_plugins as the site has it', array( TCGiant_Sync_Updates::switch_state(), auto_list() ), array( 'off', array( 'akismet/akismet.php', 'woocommerce/woocommerce.php' ) ) );
$writes = count( $GLOBALS['W']['opt_writes'] );
notice();
card();
TCGiant_Sync_Updates::health_row();
check( '  drawing the notice, Settings and the health line writes nothing to it', array_values( array_filter( array_slice( $GLOBALS['W']['opt_writes'], $writes ), function ( $o ) { return 'auto_update_plugins' === $o; } ) ), array() );
check( 'turned on (the form, its nonce): added, every other entry kept; back where the user was', array( post_to( 'handle_auto_updates', array(), array( 'action' => 'tcgiant_auto_updates', 'state' => 'on', '_wpnonce' => wp_create_nonce( 'tcgiant_auto_updates' ) ) ), auto_list() ), array( 'redirect https://shop.test/wp-admin/admin.php?page=tcgiant-settings', array( 'akismet/akismet.php', 'woocommerce/woocommerce.php', $FILE ) ) );
check( '  the switch on; one log line, naming Settings (no from: Settings)', array( TCGiant_Sync_Updates::switch_state(), count( $GLOBALS['W']['log'] ), false !== strpos( $GLOBALS['W']['log'][0][1] ?? '', 'Automatic updates of TCGiant Sync turned on, from TCGiant Sync\'s Settings' ) ), array( 'on', 1, true ) );
check( '  turned on again: listed once, nothing logged', array( TCGiant_Sync_Updates::set_auto_updates( true ), auto_list(), count( $GLOBALS['W']['log'] ) ), array( false, array( 'akismet/akismet.php', 'woocommerce/woocommerce.php', $FILE ), 1 ) );
$html = notice();
check( '  the notice says WordPress will install it by itself within about 12 hours, and offers no switch', array( false !== strpos( $html, 'Automatic updates are on, so WordPress will install it by itself, within about 12 hours.' ), false !== strpos( $html, 'tcgiant_auto_updates' ) ), array( true, false ) );
check( 'turned off: only this plugin taken off', array( post_to( 'handle_auto_updates', array(), array( 'state' => 'off', 'from' => 'settings', '_wpnonce' => wp_create_nonce( 'tcgiant_auto_updates' ) ) ), auto_list(), TCGiant_Sync_Updates::switch_state() ), array( 'redirect https://shop.test/wp-admin/admin.php?page=tcgiant-settings', array( 'akismet/akismet.php', 'woocommerce/woocommerce.php' ), 'off' ) );
check( '  one log line, naming Settings', array( count( $GLOBALS['W']['log'] ), false !== strpos( $GLOBALS['W']['log'][1][1] ?? '', 'Automatic updates of TCGiant Sync turned off, from TCGiant Sync\'s Settings' ) ), array( 2, true ) );
post_to( 'handle_auto_updates', array(), array( 'state' => 'on', 'from' => 'notice', '_wpnonce' => wp_create_nonce( 'tcgiant_auto_updates' ) ) );
check( '  turned on from the notice: its log line says so', array( count( $GLOBALS['W']['log'] ), false !== strpos( $GLOBALS['W']['log'][2][1] ?? '', 'Automatic updates of TCGiant Sync turned on, from the update notice' ) ), array( 3, true ) );
post_to( 'handle_auto_updates', array(), array( 'state' => 'off', 'from' => '<b>x</b>', '_wpnonce' => wp_create_nonce( 'tcgiant_auto_updates' ) ) );
check( '  a from that is neither: Settings', array( count( $GLOBALS['W']['log'] ), false !== strpos( $GLOBALS['W']['log'][3][1] ?? '', 'turned off, from TCGiant Sync\'s Settings' ) ), array( 4, true ) );
array_splice( $GLOBALS['W']['log'], 2 );
check( '  turned off again: nothing changes', array( TCGiant_Sync_Updates::set_auto_updates( false ), count( $GLOBALS['W']['log'] ) ), array( false, 2 ) );
unset( $GLOBALS['W']['site_opts']['auto_update_plugins'] );
TCGiant_Sync_Updates::set_auto_updates( true );
check( 'with no auto_update_plugins yet: the list is this plugin', auto_list(), array( $FILE ) );
$GLOBALS['W']['site_opts']['auto_update_plugins'] = array( 3 => 'a/a.php', 'tcgiant-sync/tcgiant-sync.php', 'tcgiant-sync/tcgiant-sync.php', 9 => 'b/b.php' );
TCGiant_Sync_Updates::set_auto_updates( false );
check( '  listed twice by someone else, then turned off: gone, a plain list kept', auto_list(), array( 'a/a.php', 'b/b.php' ) );
check( 'without its nonce: stopped, nothing changed', array( post_to( 'handle_auto_updates', array(), array( 'state' => 'on', '_wpnonce' => 'wrong' ) ), auto_list() ), array( 'died The link you followed has expired.', array( 'a/a.php', 'b/b.php' ) ) );
check( 'a state that is not on: off', array( post_to( 'handle_auto_updates', array(), array( 'state' => 'yes', '_wpnonce' => wp_create_nonce( 'tcgiant_auto_updates' ) ) ), auto_list() ), array( 'redirect https://shop.test/wp-admin/admin.php?page=tcgiant-settings', array( 'a/a.php', 'b/b.php' ) ) );

// Shown and hidden as WordPress allows.
fresh_site();
puc_knows( $NEW );
$GLOBALS['W']['site_opts']['auto_update_plugins'] = array();
$GLOBALS['W']['auto_off'] = true;
check( 'WordPress not updating plugins by itself here (wp_is_auto_update_enabled_for_type): no switch', array( TCGiant_Sync_Updates::switch_state(), false !== strpos( notice(), 'tcgiant_auto_updates' ) ), array( '', false ) );
check( '  and its form refused', array( post_to( 'handle_auto_updates', array(), array( 'state' => 'on', '_wpnonce' => wp_create_nonce( 'tcgiant_auto_updates' ) ) ), auto_list() ), array( 'died Automatic updates of TCGiant Sync cannot be set here.', array() ) );
$GLOBALS['W']['auto_off'] = false;
add_filter( 'plugins_auto_update_enabled', '__return_false_harness' );
function __return_false_harness() { return false; }
check( '  turned off by plugins_auto_update_enabled: no switch', TCGiant_Sync_Updates::switch_state(), '' );
remove_filter( 'plugins_auto_update_enabled', '__return_false_harness' );
fresh_site( array( 'manage_options', 'install_plugins' ) );
check( 'a user who cannot update plugins: no switch, the form refused', array( TCGiant_Sync_Updates::switch_state(), post_to( 'handle_auto_updates', array(), array( 'state' => 'on', '_wpnonce' => wp_create_nonce( 'tcgiant_auto_updates' ) ) ), auto_list() ), array( '', 'died Automatic updates of TCGiant Sync cannot be set here.', array() ) );
fresh_site();
$GLOBALS['W']['multisite'] = true;
check( 'a network (even a super admin): no switch here, the form refused', array( TCGiant_Sync_Updates::switch_state(), post_to( 'handle_auto_updates', array(), array( 'state' => 'on', '_wpnonce' => wp_create_nonce( 'tcgiant_auto_updates' ) ) ), auto_list() ), array( '', 'died Automatic updates of TCGiant Sync cannot be set here.', array() ) );
fresh_site();
add_filter( 'pre_site_transient_update_plugins', $tcg_empty );
check( 'WordPress holding no entry for the plugin (its Plugins page shows no switch then): no switch', TCGiant_Sync_Updates::switch_state(), '' );
remove_filter( 'pre_site_transient_update_plugins', $tcg_empty );
puc_knows( null );
check( 'no newer version known: the switch still offered (the update checker\'s no_update entry), off', TCGiant_Sync_Updates::switch_state(), 'off' );
$tcg_items = array();
add_filter( 'auto_update_plugin', $tcg_force = function ( $update, $item ) use ( &$tcg_items ) { $tcg_items[] = array( $update, $item->plugin ); return true; }, 10, 2 );
check( 'forced on by the site\'s auto_update_plugin filter (asked with null and the plugin, as WordPress asks): shown, not a switch', array( TCGiant_Sync_Updates::switch_state(), $tcg_items[0] ?? null ), array( 'forced-on', array( null, $FILE ) ) );
check( '  its form refused', post_to( 'handle_auto_updates', array(), array( 'state' => 'off', '_wpnonce' => wp_create_nonce( 'tcgiant_auto_updates' ) ) ), 'died Automatic updates of TCGiant Sync cannot be set here.' );
remove_filter( 'auto_update_plugin', $tcg_force, 10 );
add_filter( 'auto_update_plugin', $tcg_never );
check( '  forced off: shown, not a switch', TCGiant_Sync_Updates::switch_state(), 'forced-off' );
remove_filter( 'auto_update_plugin', $tcg_never );

// Settings.
fresh_site();
puc_knows( null );
$html = card();
check( 'Settings, no newer version known: "Plugin version: <this>. No newer version known (WordPress checks about twice a day)."; Automatic updates: Off, with the switch and its words', array( false !== strpos( $html, esc_html( 'Plugin version: ' . $HAVE . '. No newer version known (WordPress checks about twice a day).' ) ) && false === strpos( $html, 'up to date' ), false !== strpos( $html, 'Off. Each new release waits for you to update it.' ), false !== strpos( $html, 'Turn on automatic updates</button>' ), false !== strpos( $html, 'name="_wpnonce" value="' . wp_create_nonce( 'tcgiant_auto_updates' ) . '"' ), false !== strpos( $html, 'installs each new TCGiant Sync release by itself as it comes out' ), false !== strpos( $html, 'turn them off again' ) ), array( true, true, true, true, true, true ) );
check( '  no Update now, no What\'s new', array( href_with( $html, 'update.php' ), href_with( $html, 'plugin-install.php' ) ), array( '', '' ) );
TCGiant_Sync_Updates::set_auto_updates( true );
$html = card();
check( '  turned on: On, each release by itself as it comes out; the switch turns them off', array( false !== strpos( $html, 'On. WordPress installs each new release by itself as it comes out.' ), false !== strpos( $html, 'name="state" value="off"' ), false !== strpos( $html, 'Turn off automatic updates</button>' ) ), array( true, true, true ) );
puc_knows( $NEW );
$html = card();
check( 'Settings, a newer version: said, with Update now and What\'s new', array( false !== strpos( $html, esc_html( 'TCGiant Sync ' . $NEW . ' is out. You\'re on ' . $HAVE . '.' ) ), query_of( href_with( $html, 'update.php' ) )['_wpnonce'] ?? '', ( query_of( href_with( $html, 'plugin-install.php' ) )['plugin'] ?? '' ) ), array( true, wp_create_nonce( 'upgrade-plugin_' . $FILE ), 'tcgiant-sync' ) );
TCGiant_Sync_Updates::set_auto_updates( false );
add_filter( 'auto_update_plugin', $tcg_never );
check( '  forced off by the site: said, no switch', array( false !== strpos( card(), 'Off, set by this site&#039;s own code' ), false !== strpos( card(), 'tcgiant_auto_updates' ) ), array( true, false ) );
remove_filter( 'auto_update_plugin', $tcg_never );
fresh_site( array( 'manage_options' ) );
check( '  a user who cannot update plugins: the version and what is out, no Update now, no switch', array( false !== strpos( card(), esc_html( 'TCGiant Sync ' . $NEW . ' is out.' ) ), href_with( card(), 'update.php' ), false !== strpos( card(), 'Only someone who can update plugins can set them.' ) ), array( true, '', true ) );
$GLOBALS['W']['multisite'] = true;
check( '  a network\'s site admin: the version only; automatic updates in Network Admin, Plugins', array( false !== strpos( card(), esc_html( 'Plugin version: ' . $HAVE . '.' ) ), false !== strpos( card(), ' is out.' ), false !== strpos( card(), 'On a network, they are set in Network Admin, Plugins.' ) ), array( true, false, true ) );
fresh_site();
$GLOBALS['W']['auto_off'] = true;
check( '  WordPress not updating plugins by itself: said, no switch', array( false !== strpos( card(), 'Not offered on this site' ), false !== strpos( card(), 'tcgiant_auto_updates' ) ), array( true, false ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nTHE DASHBOARD'S HEALTH LINE\n" . str_repeat( '=', 140 ) . "\n";

fresh_site();
puc_knows( null );
check( 'nothing newer known: "Plugin version: <this>, no newer version known" (never "up to date")', TCGiant_Sync_Updates::health_row(), array( 'label' => 'Plugin version', 'status' => 'active', 'text' => $HAVE . ', no newer version known' ) );
puc_knows( $NEW );
check( 'a newer version known: "<this>, <new> available", a warning', TCGiant_Sync_Updates::health_row(), array( 'label' => 'Plugin version', 'status' => 'warning', 'text' => $HAVE . ', ' . $NEW . ' available' ) );
TCGiant_Sync_Updates::set_auto_updates( true );
check( '  the same with automatic updates on', TCGiant_Sync_Updates::health_row()['text'], $HAVE . ', ' . $NEW . ' available' );
add_filter( 'pre_site_transient_update_plugins', $tcg_empty );
check( 'WordPress holding nothing for it: the version only', TCGiant_Sync_Updates::health_row(), array( 'label' => 'Plugin version', 'status' => 'active', 'text' => $HAVE ) );
remove_filter( 'pre_site_transient_update_plugins', $tcg_empty );
fresh_site( array( 'manage_options' ) );
$GLOBALS['W']['multisite'] = true;
check( 'a network\'s site admin, who cannot update plugins: the version only', TCGiant_Sync_Updates::health_row()['text'], $HAVE );
fresh_site( array( 'manage_options' ) );
check( 'one site, a user who cannot update plugins: told, as WordPress tells', TCGiant_Sync_Updates::health_row()['text'], $HAVE . ', ' . $NEW . ' available' );

$view = (string) file_get_contents( $ROOT . '/admin/views/dashboard.php' );
check( 'the dashboard adds the line to its health rows, after get_system_health(), where the class is loaded', 1 === preg_match( "/\\\$health\s+= \\\$admin->get_system_health\(\);.*\nif \( class_exists\( 'TCGiant_Sync_Updates' \) \) \{\n\t\\\$health\['plugin_version'\] = TCGiant_Sync_Updates::health_row\(\);\n\}\n/s", $view ), true );
$from = (int) strpos( $view, '<?php foreach ( $health as $metric ) : ?>' );
$to   = (int) strpos( $view, '<?php endforeach; ?>', $from ) + strlen( '<?php endforeach; ?>' );
$loop = substr( $view, $from, $to - $from );
function draw_health( array $health, $loop ) {
	ob_start();
	eval( '?>' . $loop ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
	return (string) ob_get_clean();
}
fresh_site();
$html = draw_health( array( 'background' => array( 'label' => 'Background Tasks', 'status' => 'active', 'text' => 'Up to date' ), 'plugin_version' => TCGiant_Sync_Updates::health_row() ), $loop );
check( '  drawn by the dashboard\'s own loop, under Background Tasks: "Plugin version" and its text', array( $from > 0 && $to > $from, false !== strpos( $html, '<span class="health-label">Plugin version</span>' ), false !== strpos( $html, '<span class="status-badge warning">' . esc_html( $HAVE . ', ' . $NEW . ' available' ) . '</span>' ), strpos( $html, 'Background Tasks' ) < strpos( $html, 'Plugin version' ) ), array( true, true, true, true ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nNO REQUEST IS MADE\n" . str_repeat( '=', 140 ) . "\n";

$last_check = $PUC->getUpdateState()->getLastCheck();
fresh_site();
puc_knows( $NEW );
$GLOBALS['HTTP'] = $GLOBALS['PRE_HTTP'] = 0;
foreach ( array( null, array( 'manage_options' ), array( 'manage_options', 'update_plugins' ) ) as $caps ) {
	foreach ( array( false, true ) as $multi ) {
		fresh_site( $caps );
		$GLOBALS['W']['multisite'] = $multi;
		notice();
		card();
		TCGiant_Sync_Updates::health_row();
		TCGiant_Sync_Updates::known();
		TCGiant_Sync_Updates::switch_state();
		TCGiant_Sync_Updates::enqueue_update_details( 'toplevel_page_tcgiant-sync' );
	}
}
fresh_site();
post_to( 'handle_dismiss', array( 'version' => $NEW, '_wpnonce' => wp_create_nonce( 'tcgiant_dismiss_update_notice' ) ) );
post_to( 'handle_auto_updates', array(), array( 'state' => 'on', '_wpnonce' => wp_create_nonce( 'tcgiant_auto_updates' ) ) );
post_to( 'handle_auto_updates', array(), array( 'state' => 'off', '_wpnonce' => wp_create_nonce( 'tcgiant_auto_updates' ) ) );
puc_knows( null );
notice();
card();
TCGiant_Sync_Updates::health_row();
check( 'the notice, Settings, the health line, the scripts and both forms, every user and site: no HTTP request (wp_remote_*, pre_http_request)', array( $GLOBALS['HTTP'], $GLOBALS['PRE_HTTP'] ), array( 0, 0 ) );
check( '  and the update checker was not made to check (its last check as it was)', $PUC->getUpdateState()->getLastCheck(), $last_check );
$GLOBALS['HTTP'] = 0;
wp_remote_get( 'https://api.github.com/' );
check( '  (the counter counts: one request played here is one)', array( $GLOBALS['HTTP'], $GLOBALS['PRE_HTTP'] ), array( 1, 1 ) );
$src = (string) file_get_contents( $ROOT . '/includes/class-tcgiant-sync-updates.php' );
check( 'the class asks nothing of the network, sets no transient, and writes only the user\'s hide and auto_update_plugins', array( preg_match_all( '/wp_(safe_)?remote_|wp_update_plugins|checkForUpdates|set_site_transient|set_transient|update_option\(|curl_|file_get_contents|fsockopen/', $src ), substr_count( $src, 'update_site_option(' ), substr_count( $src, 'update_user_meta(' ) ), array( 0, 1, 1 ) );

// ─────────────────────────────────────────────────────────────────────────────
echo "\nONLY A PUBLISHED RELEASE, AND WHAT A FAILED CHECK SAYS (GitHub played)\n" . str_repeat( '=', 140 ) . "\n";

// The update checker's own check, against GitHub played through
// pre_http_request (no network): review 1's probe 1 world, copied (its
// helpers and GitHub by URL path), here after the harness's own prefix.
function is_wp_error( $t ) { return $t instanceof WP_Error; }
function wp_remote_retrieve_response_code( $r ) { return is_array( $r ) ? (int) ( $r['response']['code'] ?? 0 ) : ''; }
function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }
function wp_remote_retrieve_headers( $r ) { return is_array( $r ) ? ( $r['headers'] ?? array() ) : array(); }
function wp_remote_retrieve_header( $r, $h ) { return is_array( $r ) ? ( $r['headers'][ $h ] ?? '' ) : ''; }
function get_bloginfo( $what = '' ) { unset( $what ); return $GLOBALS['wp_version']; }
/** WordPress's, wp-includes/functions.php. */
function _cleanup_header_comment( $str ) { return trim( preg_replace( '/\s*(?:\*\/|\?>).*/', '', $str ) ); }
function get_locale() { return 'en_US'; }
function get_user_locale() { return 'en_US'; }
function load_textdomain( $d, $f ) { unset( $d, $f ); return false; }
function plugins_url( $p = '', $f = '' ) { unset( $f ); return 'https://shop.test/wp-content/plugins/x/' . ltrim( $p, '/' ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_kses_post( $s ) { return (string) $s; }
function wp_json_encode( $d ) { return json_encode( $d ); }
function get_available_languages( $d = null ) { unset( $d ); return array(); }
function wp_get_installed_translations( $t ) { unset( $t ); return array(); }
$GLOBALS['GH']      = array();
$GLOBALS['GH_SEEN'] = array();
$GLOBALS['FILEV']   = array();
$GLOBALS['MAIN_V']  = null;
$GH_REPO = '/repos/SurefireStudios/TCGiant-Sync';
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	unset( $args );
	$GLOBALS['GH_SEEN'][] = preg_replace( '#^https://api\.github\.com/repos/SurefireStudios/TCGiant-Sync#', '', $url );
	if ( false !== $pre ) {
		return $pre;
	}
	if ( false !== strpos( $url, '/contents/tcgiant-sync.php' ) ) {
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
		$ref = $q['ref'] ?? '';
		$v   = $GLOBALS['FILEV'][ $ref ] ?? ( 'main' === $ref ? $GLOBALS['MAIN_V'] : null );
		if ( null === $v ) {
			return array( 'response' => array( 'code' => 404 ), 'body' => '{}', 'headers' => array() );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'content' => base64_encode( "<?php\n/**\n * Plugin Name: TCGiant Sync\n * Version:     $v\n * Requires PHP: 7.4\n */\n" ), 'encoding' => 'base64' ) ), 'headers' => array() );
	}
	$path = (string) parse_url( $url, PHP_URL_PATH );
	foreach ( $GLOBALS['GH'] as $want => $answer ) {
		if ( $path === $want ) {
			if ( is_int( $answer ) ) {
				return array( 'response' => array( 'code' => $answer ), 'body' => '{"message":"API rate limit exceeded"}', 'headers' => array() );
			}
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $answer ), 'headers' => array() );
		}
	}
	return array( 'response' => array( 'code' => 404 ), 'body' => '{"message":"Not Found"}', 'headers' => array() );
}, 5, 3 );
function gh_release( $tag ) {
	return array( 'tag_name' => $tag, 'draft' => false, 'prerelease' => false, 'created_at' => '2026-11-30T10:00:00Z', 'zipball_url' => 'https://api.github.com/repos/SurefireStudios/TCGiant-Sync/zipball/' . $tag, 'body' => 'Release notes for ' . $tag, 'assets' => array() );
}
/** GitHub's answers: path => answer (an int: that HTTP status); the header's version at each ref; main's. */
function gh( array $paths, array $versions = array(), $main = null ) {
	$GLOBALS['GH']     = $paths;
	$GLOBALS['FILEV']  = $versions;
	$GLOBALS['MAIN_V'] = $main;
}
/** The update checker's own check, as its schedule runs it; what update_plugins then holds for the plugin. */
function check_now() {
	global $PUC, $FILE;
	$GLOBALS['GH_SEEN'] = array();
	$PUC->checkForUpdates();
	return get_site_transient( 'update_plugins' )->response[ $FILE ] ?? null;
}
fresh_site();
$NEW_TAG = 'v' . $NEW;
gh( array( $GH_REPO . '/releases/latest' => gh_release( $NEW_TAG ) ), array( $NEW_TAG => $NEW ) );
$e = check_now();
check( 'a published release: offered, GitHub\'s zip of its tag; the notice and the health line say it', array( $e->new_version ?? null, $e->package ?? null, TCGiant_Sync_Updates::health_row()['text'], substr_count( notice(), 'tcgiant-update-notice' ) ), array( $NEW, 'https://api.github.com/repos/SurefireStudios/TCGiant-Sync/zipball/' . $NEW_TAG, $HAVE . ', ' . $NEW . ' available', 1 ) );
// Review 1's probe 1 D: the next check fails (GitHub's rate limit on every call).
gh( array( $GH_REPO . '/releases/latest' => 403, $GH_REPO . '/tags' => 403, $GH_REPO . '/branches/main' => 403 ) );
$e = check_now();
check( 'the next check fails (403 everywhere): the update checker keeps no update; the words claim nothing ("no newer version known", never "up to date")', array( $e, TCGiant_Sync_Updates::known()['state'], TCGiant_Sync_Updates::health_row()['text'], notice(), false !== strpos( card(), 'No newer version known (WordPress checks about twice a day).' ), false !== strpos( card() . TCGiant_Sync_Updates::health_row()['text'], 'up to date' ) ), array( null, 'none_newer', $HAVE . ', no newer version known', '', true, false ) );
// A fresh install: the update checker has no data at all.
$PUC->resetUpdateState();
check( 'a fresh install, before any check (the update checker holds nothing): "no newer version known", the switch offered', array( $PUC->getUpdateState()->getLastCheck(), TCGiant_Sync_Updates::known()['state'], TCGiant_Sync_Updates::health_row()['text'], TCGiant_Sync_Updates::switch_state() ), array( 0, 'none_newer', $HAVE . ', no newer version known', 'off' ) );
// A stale check: its last check long ago, nothing kept.
$st = $PUC->getUpdateState();
$st->setLastCheckToNow()->setUpdate( null )->save();
$tcg_lc = new ReflectionProperty( get_class( $st ), 'lastCheck' );
if ( PHP_VERSION_ID < 80100 ) {
	$tcg_lc->setAccessible( true );
}
$tcg_lc->setValue( $st, 1 );
check( '  a stale check (its last check long ago, nothing kept): the same words, nothing claimed', array( $st->getLastCheck(), TCGiant_Sync_Updates::health_row()['text'], false !== strpos( card(), 'up to date' ) ), array( 1, $HAVE . ', no newer version known', false ) );

// Review 1's probes 1 E and F: the update checker's fallbacks, on its own.
$tcg_tags = array( array( 'name' => 'v' . $HAVE, 'zipball_url' => 'https://api.github.com/repos/SurefireStudios/TCGiant-Sync/zipball/v' . $HAVE ), array( 'name' => 'v' . newer( 2 ), 'zipball_url' => 'https://api.github.com/repos/SurefireStudios/TCGiant-Sync/zipball/v' . newer( 2 ) ) );
gh( array( $GH_REPO . '/releases/latest' => 502, $GH_REPO . '/tags' => $tcg_tags ), array( 'v' . newer( 2 ) => newer( 2 ) ) );
$e = check_now();
check( 'the update checker alone, /releases/latest failing: the highest tag offered, no release needed (review 1, E)', array( $e->new_version ?? null, $e->package ?? null ), array( newer( 2 ), 'https://api.github.com/repos/SurefireStudios/TCGiant-Sync/zipball/v' . newer( 2 ) ) );
$tcg_main_branch = array( 'name' => 'main', 'commit' => array( 'commit' => array( 'author' => array( 'date' => '2026-11-30T09:00:00Z' ) ) ) );
gh( array( $GH_REPO . '/releases/latest' => 502, $GH_REPO . '/tags' => 502, $GH_REPO . '/branches/main' => $tcg_main_branch ), array(), $NEW );
$e = check_now();
check( '  releases and tags failing: main itself offered, a zip of the branch (review 1, F)', array( $e->new_version ?? null, $e->package ?? null ), array( $NEW, 'https://api.github.com/repos/SurefireStudios/TCGiant-Sync/zipball/main' ) );

// tcgiant-sync.php's own filter, taken from its text and run on this checker.
preg_match( "/\n\t\t(\\\$tcgiant_update_checker->addFilter\('vcs_update_detection_strategies', function \(\\\$strategies\) \{\n.*?\n\t\t\}\);)\n/s", $tcg_main, $tcg_f );
check( 'tcgiant-sync.php keeps the update checker to published releases, right after setBranch(\'main\')', array( isset( $tcg_f[1] ), false !== strpos( $tcg_main, "->setBranch('main');\n\t\t// Only a published release is ever offered (3.47.0)" ), false !== strpos( $tcg_f[1] ?? '', "array_intersect_key((array) \$strategies, array('latest_release' => true))" ) ), array( true, true, true ) );
$tcgiant_update_checker = $PUC;
eval( $tcg_f[1] ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
$e = check_now();
check( 'with it: releases and tags failing, main answering - nothing offered; GitHub asked only for the latest release (review 1, G)', array( $e, $GLOBALS['GH_SEEN'] ), array( null, array( '/releases/latest' ) ) );
gh( array( $GH_REPO . '/releases/latest' => 502, $GH_REPO . '/tags' => $tcg_tags ), array( 'v' . newer( 2 ) => newer( 2 ) ) );
$e = check_now();
check( '  /releases/latest failing, an unreleased tag: nothing offered (E closed); nothing for the switch to install', array( $e, wp_auto_updates_due() ), array( null, array() ) );
gh( array( $GH_REPO . '/releases/latest' => 404, $GH_REPO . '/tags' => $tcg_tags, $GH_REPO . '/branches/main' => $tcg_main_branch ), array( 'v' . newer( 2 ) => newer( 2 ) ), newer( 3 ) );
$e = check_now();
check( '  no release at all (404), tags and main answering: nothing offered', $e, null );
gh( array( $GH_REPO . '/releases/latest' => gh_release( $NEW_TAG ) ), array( $NEW_TAG => $NEW ) );
$e = check_now();
check( '  a published release: still offered, its zip unchanged (review 1, G2)', array( $e->new_version ?? null, $e->package ?? null ), array( $NEW, 'https://api.github.com/repos/SurefireStudios/TCGiant-Sync/zipball/' . $NEW_TAG ) );
gh( array( $GH_REPO . '/releases/latest' => 502 ) );
$e = check_now();
check( '  GitHub failing then: nothing offered until the next good check, and the words claim nothing', array( $e, TCGiant_Sync_Updates::health_row()['text'] ), array( null, $HAVE . ', no newer version known' ) );
$PUC->resetUpdateState();

// ─────────────────────────────────────────────────────────────────────────────
echo "\nTHE CODE AROUND IT\n" . str_repeat( '=', 140 ) . "\n";

$core = (string) file_get_contents( $ROOT . '/includes/class-tcgiant-sync.php' );
check( 'registered in the admin, after the admin class', false !== strpos( $core, "\t\t\tTCGiant_Sync_Admin::instance();\n\t\t\t// A newer TCGiant Sync on its own pages, and one-click automatic\n\t\t\t// updates (3.47.0): read from what WordPress already knows.\n\t\t\tTCGiant_Sync_Updates::register_admin();\n" ), true );
TCGiant_Sync_Updates::register_admin();
check( '  its hooks: the notice, the popup\'s scripts, the two forms', array( has_action( 'admin_notices', array( 'TCGiant_Sync_Updates', 'update_notice' ) ), has_action( 'admin_enqueue_scripts', array( 'TCGiant_Sync_Updates', 'enqueue_update_details' ) ), has_action( 'admin_post_tcgiant_dismiss_update_notice', array( 'TCGiant_Sync_Updates', 'handle_dismiss' ) ), has_action( 'admin_post_tcgiant_auto_updates', array( 'TCGiant_Sync_Updates', 'handle_auto_updates' ) ), has_action( 'admin_post_nopriv_tcgiant_auto_updates' ) ), array( 10, 10, 10, 10, false ) );
$settings = (string) file_get_contents( $ROOT . '/admin/views/settings.php' );
$card_at  = strpos( $settings, 'TCGiant_Sync_Updates::render_settings_card();' );
check( 'Settings draws the card where the class is loaded, before the settings forms (its form is not inside one)', array( substr_count( $settings, "\tif ( class_exists( 'TCGiant_Sync_Updates' ) ) {\n\t\tTCGiant_Sync_Updates::render_settings_card();\n\t}\n" ), false !== $card_at && $card_at < strpos( $settings, '<form method="post" action="options.php">' ), false !== $card_at && $card_at > strpos( $settings, 'id="tc-license-section"' ) ), array( 1, true, true ) );
$uninstall = (string) file_get_contents( $ROOT . '/uninstall.php' );
check( 'uninstall deletes each user\'s hide, and leaves WordPress\'s auto_update_plugins to WordPress', array( substr_count( $uninstall, "\"DELETE FROM {\$wpdb->usermeta} WHERE meta_key = 'tcgiant_sync_update_dismissed'\"" ), substr_count( $uninstall, 'auto_update_plugins' ) ), array( 1, 1 ) );
check( 'the meta\'s name is the class\'s', TCGiant_Sync_Updates::DISMISSED_META, 'tcgiant_sync_update_dismissed' );
check( 'tcgiant-sync.php still loads the update checker as before (nothing of it changed here)', substr_count( $tcg_main, "require_once TCGIANT_SYNC_PATH . 'includes/plugin-update-checker/plugin-update-checker.php';" ), 1 );

$readme = (string) file_get_contents( $ROOT . '/readme.txt' );
$chg    = (string) file_get_contents( $ROOT . '/changelog.txt' );
check( 'the readme\'s 3.47.0 entry, dated or not yet', 1 === preg_match( '/^= 3\.47\.0 - (YYYY-MM-DD|\d{4}-\d{2}-\d{2}) =$/m', $readme ), true );
check( '  says it reads what WordPress knows, the switch is off unless turned on, and nothing is sent', array( false !== strpos( $readme, 'Turn on automatic updates' ), false !== strpos( $readme, 'off unless you turn it on' ), false !== strpos( $readme, 'nothing is sent anywhere' ) ), array( true, true, true ) );
check( '  and What\'s new\'s requests, the words "no newer version known", and published releases only', array( false !== strpos( $readme, 'except What\'s new, which fetches the release notes from GitHub when you click it, as the Plugins page\'s View details does' ), false !== strpos( $readme, '"3.47.0, no newer version known"' ), false !== strpos( $readme, 'Only a published release is ever offered as an update.' ), false !== strpos( $readme, '"3.47.0, up to date"' ) ), array( true, true, true, false ) );
check( 'the changelog\'s 3.47.0 entry, dated or not yet', 1 === preg_match( '/^(YYYY-MM-DD|\d{4}-\d{2}-\d{2}) - version 3\.47\.0$/m', $chg ), true );

printf( "\n  %d passed, %d failed\n\n", $pass, $fail );
exit( $fail > 0 ? 1 : 0 );
