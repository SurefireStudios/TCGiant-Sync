<?php
/**
 * For tests/test-bin-location-orders.php (3.53.0): "Bin Location Field" on
 * the Settings screen - the page drawn, and its saves through
 * TCGiant_Sync_Admin::sanitize_settings().
 *
 * Run in the Settings world (support/settings-world.php), as
 * test-settings-secrets.php is, with the real admin class and Settings view.
 * The database answers the list's one query with the rows each case gives
 * it, and counts the queries.
 *
 * usage: php tests/support/bin-location-settings.php   (prints JSON)
 *
 * @package TCGiant_Sync
 */

require __DIR__ . '/settings-world.php';

function esc_html_e( $text, $domain = null ) { echo esc_html( $text ); }
function esc_attr_e( $text, $domain = null ) { echo esc_attr( $text ); }
function selected( $a, $b = true, $echo = true ) { $out = ( (string) $a === (string) $b ) ? ' selected="selected"' : ''; if ( $echo ) { echo $out; } return $out; }
function checked( $a, $b = true, $echo = true ) { $out = ( (string) $a === (string) $b ) ? ' checked="checked"' : ''; if ( $echo ) { echo $out; } return $out; }
function settings_fields( $group ) { echo '<input type="hidden" name="option_page" value="' . esc_attr( $group ) . '">'; }
function wp_nonce_url( $url, $action = -1 ) { return $url . '&_wpnonce=nonce'; }
function wp_create_nonce( $action = -1 ) { return 'nonce'; }
function sanitize_textarea_field( $text ) { return trim( (string) $text ); }
function get_terms( $args = array() ) { return array(); }
function add_settings_error( $setting, $code, $message, $type = 'error' ) { $GLOBALS['SETTINGS_ERRORS'][] = array( $setting, $code, $message ); }

class TCGiant_Sync_Entitlements {
	public static function instance() { return new self(); }
	public function get_status_for_ui() { return array( 'is_pro' => false, 'upgrade_url' => 'https://tcgiant.example/pro', 'variant' => 'free' ); }
	public function __call( $name, $args ) { return null; }
}

/** The database: the list's query answered with $GLOBALS['BIN_ROWS'], and counted. */
class Bin_Settings_DB extends Settings_World_DB {
	public $asked = array();
	public function get_results( $query, $output = null ) {
		if ( false !== strpos( $query, 'AS filled' ) ) {
			$this->asked[] = $query;
			return array_map( function ( $row ) { return (object) $row; }, $GLOBALS['BIN_ROWS'] ?? array() );
		}
		return array();
	}
}
$GLOBALS['wpdb'] = new Bin_Settings_DB();

require dirname( __DIR__, 2 ) . '/admin/class-tcgiant-sync-admin.php';
$admin = ( new ReflectionClass( 'TCGiant_Sync_Admin' ) )->newInstanceWithoutConstructor();
$slot  = new ReflectionProperty( 'TCGiant_Sync_Admin', '_instance' );
if ( PHP_VERSION_ID < 80100 ) {
	$slot->setAccessible( true );
}
$slot->setValue( null, $admin );

/** The Settings screen, as a browser gets it, for the option as stored. */
function bin_settings_page( array $stored ) {
	TCGiant_Sync_OAuth::$settings = $stored;
	update_option( 'tcgiant_sync_ebay_settings', $stored );
	ob_start();
	include dirname( __DIR__, 2 ) . '/admin/views/settings.php';
	return ob_get_clean();
}

/** The field as the page draws it: its options (value, selected, words), the text box's value, and which form it is in. */
function bin_field( $page ) {
	$at   = strpos( $page, 'id="tc-bin-location-field"' );
	$end  = false === $at ? false : strpos( $page, '</div>', $at );
	$html = false === $at ? '' : substr( $page, $at, $end - $at );
	preg_match_all( '#<option value="([^"]*)"\s*( selected="selected")?\s*>([^<]*)</option>#', $html, $m, PREG_SET_ORDER );
	$options = array();
	foreach ( $m as $o ) {
		$options[] = array( $o[1], '' !== $o[2], $o[3] );
	}
	preg_match( '#name="tcgiant_sync_ebay_settings\[bin_location_field_typed\]" id="tc_bin_location_field_typed" value="([^"]*)"#', $html, $typed );
	$import_at = strpos( $page, 'value="import"' );
	$export_at = strpos( $page, 'value="export"' );
	return array(
		'options' => $options,
		'typed'   => $typed[1] ?? null,
		'form'    => ( false !== $at && $at > $import_at && $at < $export_at ) ? 'import' : 'other',
		'names'   => preg_match_all( '#name="tcgiant_sync_ebay_settings\[(bin_location_field(?:_typed)?)\]"#', $html, $n ) ? $n[1] : array(),
		'hint'    => false !== strpos( $html, 'If your bins are in another plugin&#039;s field, choose it here.' ),
	);
}

/** A save of the import form: what options.php hands the option's sanitiser. */
function bin_save( array $posted, $form = 'import' ) {
	global $admin;
	$GLOBALS['SETTINGS_ERRORS'] = array();
	$GLOBALS['W']['log']        = array();
	update_option( 'tcgiant_sync_ebay_settings', $admin->sanitize_settings( array_merge( array( TCGiant_Sync_Admin::SETTINGS_FORM_MARKER => $form ), $posted ) ) );
	$saved = get_option( 'tcgiant_sync_ebay_settings' );
	return array(
		'field'  => $saved['bin_location_field'] ?? null,
		'typed'  => array_key_exists( 'bin_location_field_typed', $saved ),
		'errors' => array_column( $GLOBALS['SETTINGS_ERRORS'], 2 ),
		'log'    => array_column( $GLOBALS['W']['log'], 1 ),
	);
}

$out  = array();
$wpdb = $GLOBALS['wpdb'];
$BASE = array( 'marketplace' => 'EBAY_US', 'sync_interval' => 'hourly', 'access_token' => 'harness', 'refresh_token' => 'harness' );

// The page, with the list read once.
$GLOBALS['BIN_ROWS'] = array(
	array( 'meta_key' => '_wc_bin', 'filled' => '6', 'example' => 'A-12' ),
	array( 'meta_key' => '_bin_location', 'filled' => '2', 'example' => 'A1' ),
	array( 'meta_key' => 'pick_rack', 'filled' => '1', 'example' => '<b>R9</b>' ),
	array( 'meta_key' => '_ebay_bin_seen', 'filled' => '3', 'example' => 'x' ),
	array( 'meta_key' => 'Bin Location', 'filled' => '4', 'example' => 'C3' ),
);
$GLOBALS['W']['transients'] = array();
$page                = bin_settings_page( $BASE );
$out['default']      = bin_field( $page );
$out['asked']        = count( $wpdb->asked );
$out['page_raw_tag'] = false !== strpos( $page, '<b>R9</b>' );
bin_settings_page( $BASE );
$out['asked_again'] = count( $wpdb->asked );
$out['stored_list'] = array_column( $GLOBALS['W']['transients']['tcgiant_sync_bin_fields'] ?? array(), 'key' );

// Another field chosen from the list; one typed.
$out['listed'] = bin_field( bin_settings_page( array_merge( $BASE, array( 'bin_location_field' => '_wc_bin' ) ) ) );
$out['custom'] = bin_field( bin_settings_page( array_merge( $BASE, array( 'bin_location_field' => '_my_custom' ) ) ) );

// Saves.
update_option( 'tcgiant_sync_ebay_settings', $BASE );
$out['save_listed']    = bin_save( array( 'bin_location_field' => '_wc_bin', 'bin_location_field_typed' => 'ignored_here' ) );
$out['save_typed']     = bin_save( array( 'bin_location_field' => '*other*', 'bin_location_field_typed' => '  my-bin_2  ' ) );
$out['save_bad']       = bin_save( array( 'bin_location_field' => '*other*', 'bin_location_field_typed' => 'bad key!' ) );
$out['save_empty']     = bin_save( array( 'bin_location_field' => '*other*', 'bin_location_field_typed' => '' ) );
$out['save_long']      = bin_save( array( 'bin_location_field' => '*other*', 'bin_location_field_typed' => str_repeat( 'b', 192 ) ) );
$out['save_191']       = bin_save( array( 'bin_location_field' => '*other*', 'bin_location_field_typed' => str_repeat( 'b', 191 ) ) );
$out['save_html']      = bin_save( array( 'bin_location_field' => '*other*', 'bin_location_field_typed' => '<script>x</script>' ) );
$out['save_spaced']    = bin_save( array( 'bin_location_field' => 'Bin Location', 'bin_location_field_typed' => '' ) );
$GLOBALS['W']['transients'] = array();
$out['save_kept']      = bin_save( array( 'bin_location_field' => 'Bin Location', 'bin_location_field_typed' => '' ) );
$out['save_unoffered'] = bin_save( array( 'bin_location_field' => 'Other Key', 'bin_location_field_typed' => '' ) );
$out['save_default']   = bin_save( array( 'bin_location_field' => '_bin_location', 'bin_location_field_typed' => '' ) );
$out['save_export']    = bin_save( array( 'bin_location_field' => 'pick_rack', 'export_category_id' => '261328' ), 'export' );
// Any other write of the option - a token refresh, the connection - is kept as written.
update_option( 'tcgiant_sync_ebay_settings', $admin->sanitize_settings( array_merge( get_option( 'tcgiant_sync_ebay_settings' ), array( 'access_token' => 'refreshed' ) ) ) );
$out['other_write'] = get_option( 'tcgiant_sync_ebay_settings' )['bin_location_field'] ?? null;
$out['forms']       = array( in_array( 'bin_location_field', TCGiant_Sync_Admin::SETTINGS_FORMS['import'], true ), in_array( 'bin_location_field_typed', TCGiant_Sync_Admin::SETTINGS_FORMS['import'], true ), in_array( 'bin_location_field', TCGiant_Sync_Admin::SETTINGS_FORMS['export'], true ) );

// The world's own checks are not this script's: it reports, and the harness checks.
$GLOBALS['harness_done'] = true;
echo json_encode( $out );
