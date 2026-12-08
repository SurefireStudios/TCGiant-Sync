<?php
/**
 * Settings Page View
 *
 * @package TCGiant_Sync
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$admin            = TCGiant_Sync_Admin::instance();
$is_authenticated = TCGiant_Sync_OAuth::instance()->is_authenticated();
$settings         = TCGiant_Sync_OAuth::instance()->get_settings();
$auth_url         = TCGiant_Sync_OAuth::instance()->get_authorization_url();
$license          = TCGiant_Sync_Entitlements::instance();
$license_ui       = $license->get_status_for_ui();

// Each form carries only its own settings, and says which form it is: a save
// from it changes those and keeps every other setting as stored
// (TCGiant_Sync_Admin::SETTINGS_FORMS). So nothing else - not the tokens or
// the relay's key (TCGiant_Sync_Admin::SECRET_SETTINGS), nor the other form's
// settings - is put in the page to be carried back.
$form_marker = function ( $form ) {
	return '<input type="hidden" name="tcgiant_sync_ebay_settings[' . esc_attr( TCGiant_Sync_Admin::SETTINGS_FORM_MARKER ) . ']" value="' . esc_attr( $form ) . '">';
};
// A checkbox list with every box unticked sends nothing: this says it was drawn.
$list_marker = function ( $key ) {
	return '<input type="hidden" name="tcgiant_sync_ebay_settings[' . esc_attr( TCGiant_Sync_Admin::SETTINGS_LISTS_MARKER ) . '][]" value="' . esc_attr( $key ) . '">';
};

// TCG-relevant eBay category map (ID => label).
$tcg_categories = TCGiant_Sync_Catalog::get_categories();

$current_category = $settings['export_category_id'] ?? '';
// A default the list once offered under an ID eBay files elsewhere (3.28.1,
// TCGiant_Sync_Catalog::RETIRED_CATEGORIES): shown as what it is, chosen. A
// push sends the category it was meant to be. One chosen from eBay's own
// tree is a custom category, as any other.
$retired_default = '' !== TCGiant_Sync_Catalog::retired_category( (string) $current_category, (string) ( $settings['export_category_name'] ?? '' ), (string) ( $settings['export_category_typed'] ?? '' ) );
$default_choices = $tcg_categories;
if ( $retired_default ) {
	$default_custom = $default_choices['custom'] ?? null;
	unset( $default_choices['custom'] );
	$default_choices[ (string) $current_category ] = TCGiant_Sync_Catalog::retired_category_label( $current_category );
	if ( null !== $default_custom ) {
		$default_choices['custom'] = $default_custom;
	}
}
// If the saved value isn't in our curated list, it's a custom ID.
$is_custom_cat = $current_category !== '' && ! array_key_exists( $current_category, $default_choices );
?>

<div class="wrap tc-dashboard-wrap">
	<div class="tc-header">
		<h1><?php esc_html_e( 'TCGiant Sync — Settings', 'tcgiant-sync' ); ?></h1>
		<p class="tc-subtitle"><?php esc_html_e( 'Manage your eBay connection, license, and sync configuration.', 'tcgiant-sync' ); ?></p>
	</div>

	<?php TCGiant_Sync_Admin::instance()->render_tabs( 'settings' ); ?>

	<?php if ( isset( $_GET['settings-updated'] ) ) : // phpcs:ignore ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'tcgiant-sync' ); ?></p></div>
	<?php endif; ?>
	<?php if ( isset( $_GET['disconnected'] ) ) : // phpcs:ignore ?>
		<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'eBay account disconnected.', 'tcgiant-sync' ); ?></p></div>
	<?php endif; ?>
	<?php if ( isset( $_GET['auth'] ) && 'success' === $_GET['auth'] ) : // phpcs:ignore ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Successfully authenticated with eBay.', 'tcgiant-sync' ); ?></p></div>
	<?php elseif ( isset( $_GET['auth'] ) && 'failed' === $_GET['auth'] ) : // phpcs:ignore ?>
		<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'eBay authentication failed. Please try again.', 'tcgiant-sync' ); ?></p></div>
	<?php elseif ( isset( $_GET['auth'] ) && 'invalid_state' === $_GET['auth'] ) : // phpcs:ignore ?>
		<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'eBay connection rejected: no pending authorization request. Always start the connection using the "Connect to eBay" button below — never by following a link from elsewhere.', 'tcgiant-sync' ); ?></p></div>
	<?php endif; ?>

	<!-- ─── TOP BAR: CONNECTION + LICENSE ─── -->
	<div class="tc-top-bar">

		<!-- eBay Connection -->
		<div class="tc-top-card">
			<div class="tc-top-card-left">
				<span class="dashicons dashicons-plugins-checked tc-top-card-icon"></span>
				<div class="tc-top-card-text">
					<h3><?php esc_html_e( 'eBay Connection', 'tcgiant-sync' ); ?></h3>
					<?php if ( $is_authenticated ) : ?>
						<p><span class="dashicons dashicons-yes-alt" style="color:var(--tc-success);font-size:13px;width:13px;height:13px;vertical-align:text-bottom;"></span>
						<?php echo esc_html( sprintf( __( 'Connected: %s', 'tcgiant-sync' ), $settings['store_name'] ?? 'eBay Store' ) ); ?></p>
					<?php else : ?>
						<p><span class="dashicons dashicons-warning" style="color:var(--tc-warning);font-size:13px;width:13px;height:13px;vertical-align:text-bottom;"></span>
						<?php esc_html_e( 'Not Connected', 'tcgiant-sync' ); ?></p>
					<?php endif; ?>
				</div>
			</div>
			<?php
			// A connection counts as live only when both tokens are present, so a
			// handshake that got part way through leaves a site looking entirely
			// unconnected while still holding something. Hiding the clear-out
			// button in that state stranded the leftovers with no way to shift
			// them, which is exactly when someone is told to disconnect and
			// reconnect and finds there is nothing to press.
			$leftover_connection = $is_authenticated
				|| ! empty( $settings['access_token'] )
				|| ! empty( $settings['refresh_token'] )
				|| ! empty( $settings['store_name'] )
				|| (bool) get_transient( 'tcgiant_oauth_state' );

			$clear_label = $is_authenticated
				? __( 'Disconnect', 'tcgiant-sync' )
				: __( 'Reset connection', 'tcgiant-sync' );

			$clear_confirm = $is_authenticated
				? __( 'Disconnect eBay account? This will stop synchronization until reconnected.', 'tcgiant-sync' )
				: __( 'Clear the leftover connection details and start fresh? Nothing on eBay is changed.', 'tcgiant-sync' );
			?>
			<div class="tc-top-card-right" style="display:flex;gap:6px;">
				<?php if ( $is_authenticated ) : ?>
					<a href="<?php echo esc_url( $auth_url ); ?>" class="tc-button secondary"><?php esc_html_e( 'Reconnect', 'tcgiant-sync' ); ?></a>
				<?php else : ?>
					<a href="<?php echo esc_url( $auth_url ); ?>" class="tc-button success"><?php esc_html_e( 'Connect to eBay', 'tcgiant-sync' ); ?></a>
				<?php endif; ?>

				<button type="button" class="tc-button secondary" id="tc-test-connection"><?php esc_html_e( 'Test connection', 'tcgiant-sync' ); ?></button>

				<?php // Last, and only when there is something to clear: a button
				      // that wipes nothing is worse than no button at all. ?>
				<?php if ( $leftover_connection ) : ?>
					<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=tcgiant_sync_disconnect' ), 'tcgiant_sync_disconnect' ) ); ?>" class="tc-button danger" onclick="return confirm('<?php echo esc_js( $clear_confirm ); ?>');"><?php echo esc_html( $clear_label ); ?></a>
				<?php endif; ?>
			</div>
		</div>

		<?php // Where the test writes its answer. Connecting fails in places a
		      // merchant cannot see, and "it does not work" is not something a
		      // host can act on; this turns it into a sentence they can. ?>
		<div id="tc-connection-test" style="display:none;margin:-6px 0 14px;padding:12px 14px;border-radius:4px;border:1px solid #dbe0e7;background:#fff;">
			<p id="tc-connection-test-summary" style="margin:0 0 8px;font-weight:600;"></p>
			<div id="tc-connection-test-rows" style="display:flex;flex-direction:column;gap:6px;"></div>
		</div>

		<script>
		(function($){
			var btn = $('#tc-test-connection');
			if (!btn.length) { return; }

			var box     = $('#tc-connection-test');
			var summary = $('#tc-connection-test-summary');
			var rows    = $('#tc-connection-test-rows');
			var nonce   = '<?php echo esc_js( wp_create_nonce( 'tcgiant_sync_ajax' ) ); ?>';
			var ajaxUrl = '<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>';
			var idle    = btn.text();

			function select(node){
				var range = document.createRange();
				range.selectNodeContents(node);
				var sel = window.getSelection();
				sel.removeAllRanges();
				sel.addRange(range);
			}

			var colours = {
				ok:          '#2b6a52',
				intercepted: '#a2352a',
				unreachable: '#a2352a',
				unexpected:  '#8a6d1f'
			};

			btn.on('click', function(){
				btn.prop('disabled', true).text('<?php echo esc_js( __( 'Testing…', 'tcgiant-sync' ) ); ?>');
				rows.empty();
				summary.text('');
				box.show();

				$.post(ajaxUrl, { action: 'tcgiant_test_connection', _ajax_nonce: nonce })
					.done(function(r){
						if (!r || !r.success) {
							summary.css('color', '#a2352a').text(
								(r && r.data && r.data.message) ? r.data.message : '<?php echo esc_js( __( 'The test could not be run.', 'tcgiant-sync' ) ); ?>'
							);
							return;
						}
						summary.css('color', r.data.reachable ? '#2b6a52' : '#a2352a').text(r.data.summary);
						$.each(r.data.results, function(i, row){
							// .text() throughout: these carry whatever a strange
							// server chose to send back, and it is never markup
							// as far as this page is concerned.
							var line = $('<div/>').css({fontSize:'13px', lineHeight:'1.5'});
							$('<strong/>').css('color', colours[row.state] || '#59636f').text(row.label + ': ').appendTo(line);
							$('<span/>').text(row.detail).appendTo(line);
							line.appendTo(rows);

							// The whole reply, for anything that was not a clean
							// answer. The summary line above is trimmed to stay
							// readable, and the log keeps a single line, so
							// asking someone to "send us what you received" was
							// asking for something they had no way to get at.
							if (row.raw) {
								var box = $('<details/>').css({marginTop:'2px'});
								$('<summary/>')
									.css({cursor:'pointer', fontSize:'12px', color:'#59636f'})
									.text('<?php echo esc_js( __( 'Show everything that came back', 'tcgiant-sync' ) ); ?>')
									.appendTo(box);

								var pre = $('<pre/>').css({
									whiteSpace:'pre-wrap', wordBreak:'break-word', fontSize:'11px',
									lineHeight:'1.45', margin:'6px 0 0', padding:'8px',
									background:'#f6f7f9', border:'1px solid #dbe0e7',
									borderRadius:'2px', maxHeight:'260px', overflow:'auto'
								}).text(row.raw);

								$('<button type="button" class="button"/>')
									.css({fontSize:'11px', height:'auto', padding:'2px 8px', marginTop:'6px'})
									.text('<?php echo esc_js( __( 'Copy', 'tcgiant-sync' ) ); ?>')
									.on('click', function(){
										var btn = $(this);
										var done = function(){ btn.text('<?php echo esc_js( __( 'Copied', 'tcgiant-sync' ) ); ?>'); };
										if (navigator.clipboard && navigator.clipboard.writeText) {
											navigator.clipboard.writeText(row.raw).then(done, function(){ select(pre[0]); });
										} else {
											select(pre[0]);
										}
									})
									.appendTo(box);

								pre.appendTo(box);
								box.appendTo(rows);
							}
						});
					})
					.fail(function(){
						summary.css('color', '#a2352a').text('<?php echo esc_js( __( 'The test could not be run — the request to this site failed.', 'tcgiant-sync' ) ); ?>');
					})
					.always(function(){
						btn.prop('disabled', false).text(idle);
					});
			});
		})(jQuery);
		</script>

		<!-- License -->
		<?php
		// Where the licence checks stand (3.36.0). An edition with no licence
		// has none, and shows nothing of them.
		$tc_check    = isset( $license_ui['check'] ) && is_array( $license_ui['check'] ) ? $license_ui['check'] : array();
		$tc_lstate   = (string) ( $tc_check['state'] ?? '' );
		// Who gave the last definitive answer (3.41.0): TCGiant's licence
		// server, or Lemon Squeezy, still asked when the server cannot be.
		$tc_lserver  = 'tcgiant' === ( $tc_check['answered_by'] ?? '' );
		$tc_lwho     = $tc_lserver ? __( 'TCGiant\'s licence server', 'tcgiant-sync' ) : __( 'Lemon Squeezy', 'tcgiant-sync' );
		$tc_lwords   = $tc_lserver ? (string) ( $tc_check['server_msg'] ?? '' ) : (string) ( $tc_check['ls_error'] ?? '' );
		$tc_lformat  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$tc_lwhen    = function ( $ts ) use ( $tc_lformat ) {
			return (int) $ts > 0 ? wp_date( $tc_lformat, (int) $ts ) : __( 'never', 'tcgiant-sync' );
		};
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the redirect's own note of what a Re-check found.
		$tc_rechecked = isset( $_GET['license_rechecked'] ) ? sanitize_key( wp_unslash( $_GET['license_rechecked'] ) ) : '';
		?>
		<div class="tc-top-card" id="tc-license-section">
			<div class="tc-top-card-left">
				<span class="dashicons dashicons-awards tc-top-card-icon"></span>
				<div class="tc-top-card-text">
					<h3><?php esc_html_e( 'License Status', 'tcgiant-sync' ); ?></h3>
					<?php if ( $license_ui['is_pro'] ) : ?>
						<p><span class="dashicons dashicons-yes-alt" style="color:var(--tc-success);font-size:13px;width:13px;height:13px;vertical-align:text-bottom;"></span>
						<?php esc_html_e( 'Pro License Active', 'tcgiant-sync' ); ?>
						<?php if ( 'lifetime' === $license_ui['variant'] ) : ?><span class="tc-lifetime-badge" style="margin-left:4px;"><?php esc_html_e( 'Lifetime', 'tcgiant-sync' ); ?></span><?php endif; ?></p>
						<?php if ( 'unclear' === $tc_lstate ) : ?>
							<p class="tc-license-meta" id="tc-license-unclear">
								<?php
								printf(
									/* translators: 1: date and time, 2: what the answer was, 3: date and time */
									esc_html__( 'Could not be checked since %1$s (%2$s), so it is still Pro. Next try: %3$s.', 'tcgiant-sync' ),
									esc_html( $tc_lwhen( $tc_check['unclear_since'] ?? 0 ) ),
									esc_html( (string) ( $tc_check['unclear_reason'] ?? '' ) ),
									esc_html( $tc_lwhen( $tc_check['next_check'] ?? 0 ) )
								);
								echo ' ';
								if ( (int) ( $tc_check['grace_until'] ?? 0 ) > 0 ) {
									printf(
										/* translators: %s: date and time */
										esc_html__( 'Its renewal date has passed: Pro holds until %s at the latest if it still cannot be checked.', 'tcgiant-sync' ),
										esc_html( $tc_lwhen( $tc_check['grace_until'] ) )
									);
								} else {
									esc_html_e( 'Pro holds for as long as it cannot be checked.', 'tcgiant-sync' );
								}
								?>
							</p>
						<?php elseif ( 'renewing' === $tc_lstate ) : ?>
							<p class="tc-license-meta" id="tc-license-renewing">
								<?php
								printf(
									/* translators: 1: date and time, 2: date and time */
									esc_html__( 'Its renewal date, %1$s, has passed, and it is being checked. It is still Pro meanwhile, until %2$s at the latest.', 'tcgiant-sync' ),
									esc_html( $tc_lwhen( $tc_check['expires'] ?? 0 ) ),
									esc_html( $tc_lwhen( $tc_check['grace_until'] ?? 0 ) )
								);
								?>
							</p>
						<?php endif; ?>
					<?php else : ?>
						<p><?php esc_html_e( 'Free Tier (Max 50 Products)', 'tcgiant-sync' ); ?></p>
						<?php if ( 'expired' === $tc_lstate && empty( $tc_check['reason_known'] ) ) : ?>
							<p class="tc-license-meta" id="tc-license-unchecked">
								<?php
								// Marked by an earlier version, with no reason stored
								// (fix round 2): not "no reason given".
								esc_html_e( 'Not checked since this version was installed: an earlier version marked this licence expired, which it also did when Lemon Squeezy could not be reached. A check is queued, or press Re-check.', 'tcgiant-sync' );
								?>
							</p>
						<?php elseif ( 'expired' === $tc_lstate ) : ?>
							<p class="tc-license-meta" id="tc-license-expired">
								<?php
								// A key the server does not know as this plugin's is not a
								// renewal's to fix (3.41.0 fix round 1).
								if ( $tc_lserver && in_array( (string) ( $tc_check['server_reason'] ?? '' ), array( 'key_unknown', 'foreign' ), true ) ) {
									printf(
										/* translators: %s: what the server said */
										esc_html__( 'Not valid: TCGiant\'s licence server does not know this key as a TCGiant Sync licence (%s). Check the key, then press Re-check.', 'tcgiant-sync' ),
										esc_html( '' !== $tc_lwords ? $tc_lwords : __( 'no reason given', 'tcgiant-sync' ) )
									);
								} else {
									printf(
										/* translators: 1: TCGiant's licence server, or Lemon Squeezy, 2: what it said */
										esc_html__( 'Expired: %1$s says this licence is not valid (%2$s). Renew it, then press Re-check; it is also checked every 6 hours.', 'tcgiant-sync' ),
										esc_html( $tc_lwho ),
										esc_html( '' !== $tc_lwords ? $tc_lwords : ( ! $tc_lserver && '' !== (string) ( $tc_check['ls_status'] ?? '' ) ? (string) $tc_check['ls_status'] : __( 'no reason given', 'tcgiant-sync' ) ) )
									);
								}
								?>
							</p>
						<?php elseif ( 'released' === $tc_lstate ) : ?>
							<p class="tc-license-meta" id="tc-license-released">
								<?php
								// This site's activation, not the key (fix round 1):
								// renewing would not bring it back.
								printf(
									/* translators: 1: TCGiant's licence server, or Lemon Squeezy, 2: what it said, 3: how it may have been released */
									esc_html__( 'This site\'s activation of the key is no longer valid at %1$s (%2$s), though the key itself has not expired. %3$s Enter the key again, beside this, to activate it on this site.', 'tcgiant-sync' ),
									esc_html( $tc_lwho ),
									esc_html( '' !== $tc_lwords ? $tc_lwords : __( 'no reason given', 'tcgiant-sync' ) ),
									esc_html( $tc_lserver ? __( 'It may have been released from another site, or by TCGiant support.', 'tcgiant-sync' ) : __( 'It may have been released, for example from your order page.', 'tcgiant-sync' ) )
								);
								?>
							</p>
						<?php elseif ( 'lapsed' === $tc_lstate ) : ?>
							<p class="tc-license-meta" id="tc-license-lapsed">
								<?php
								printf(
									/* translators: %s: date and time */
									esc_html__( 'Could not be checked: nothing has confirmed this licence since its renewal date, %s, more than 14 days ago, so the site is on the free tier until it can be. Press Re-check.', 'tcgiant-sync' ),
									esc_html( $tc_lwhen( $tc_check['expires'] ?? 0 ) )
								);
								?>
							</p>
						<?php endif; ?>
					<?php endif; ?>
					<?php if ( (int) ( $tc_check['stale_since'] ?? 0 ) > 0 ) : ?>
						<p class="tc-license-meta" id="tc-license-stale">
							<?php
							// Read from what is stored, nothing asked (fix round 1).
							printf(
								/* translators: %s: date and time */
								esc_html__( 'Licence checks are not running: none has finished since %s. They run in the background through Action Scheduler, which WP-Cron starts, so one of them is likely not running on this site: look for tcgiant_sync_license_check under WooCommerce > Status > Scheduled Actions, and check that WP-Cron runs (or a server cron calls wp-cron.php). Re-check runs one now.', 'tcgiant-sync' ),
								esc_html( $tc_lwhen( $tc_check['stale_since'] ) )
							);
							?>
						</p>
					<?php endif; ?>
					<?php if ( in_array( $tc_rechecked, array( 'valid', 'invalid', 'unclear' ), true ) ) : ?>
						<p class="tc-license-meta" id="tc-license-rechecked">
							<?php
							if ( 'valid' === $tc_rechecked ) {
								/* translators: %s: TCGiant's licence server, or Lemon Squeezy */
								printf( esc_html__( 'Re-checked: %s says this licence is valid.', 'tcgiant-sync' ), esc_html( $tc_lwho ) );
							} elseif ( 'invalid' === $tc_rechecked && 'released' === $tc_lstate ) {
								/* translators: %s: TCGiant's licence server, or Lemon Squeezy */
								printf( esc_html__( 'Re-checked: %s says this site\'s activation of the key is not valid.', 'tcgiant-sync' ), esc_html( $tc_lwho ) );
							} elseif ( 'invalid' === $tc_rechecked ) {
								/* translators: %s: TCGiant's licence server, or Lemon Squeezy */
								printf( esc_html__( 'Re-checked: %s says this licence is not valid.', 'tcgiant-sync' ), esc_html( $tc_lwho ) );
							} else {
								// Name Lemon Squeezy too when it was asked as well (fix round 1).
								if ( false !== strpos( (string) ( $tc_check['unclear_reason'] ?? '' ), '; Lemon Squeezy: ' ) ) {
									esc_html_e( 'Re-checked: neither TCGiant\'s licence server nor Lemon Squeezy could be asked, or said anything for sure, so nothing changed.', 'tcgiant-sync' );
								} else {
									esc_html_e( 'Re-checked: TCGiant\'s licence server could not be asked, or its answer said nothing for sure, so nothing changed.', 'tcgiant-sync' );
								}
							}
							?>
						</p>
					<?php endif; ?>
					<?php if ( '' !== $tc_lstate && 'none' !== $tc_lstate ) : ?>
						<details class="tc-license-meta" id="tc-license-details">
							<summary><?php esc_html_e( 'Licence details', 'tcgiant-sync' ); ?></summary>
							<?php
							// The server's status for the key ("active"), with its reason
							// when that says more ("expired (admin_disabled)"); "ok" adds nothing.
							$tc_server_word   = '' !== (string) ( $tc_check['server_status'] ?? '' ) ? (string) $tc_check['server_status'] : '-';
							$tc_server_reason = (string) ( $tc_check['server_reason'] ?? '' );
							if ( '' !== $tc_server_reason && 'ok' !== $tc_server_reason && $tc_server_reason !== $tc_server_word ) {
								$tc_server_word .= ' (' . $tc_server_reason . ')';
							}
							printf(
								/* translators: 1: TCGiant's licence server, or Lemon Squeezy, 2: date and time, 3: date and time, 4: its status of the key */
								esc_html__( 'Last answer from %1$s: %2$s. Next check: %3$s. Its status for the key: %4$s.', 'tcgiant-sync' ),
								esc_html( $tc_lwho ),
								esc_html( $tc_lwhen( $tc_check['checked_at'] ?? 0 ) ),
								esc_html( $tc_lwhen( $tc_check['next_check'] ?? 0 ) ),
								esc_html( $tc_lserver ? $tc_server_word : ( '' !== (string) ( $tc_check['ls_status'] ?? '' ) ? (string) $tc_check['ls_status'] : '-' ) )
							);
							if ( (int) ( $tc_check['token_until'] ?? 0 ) > 0 ) {
								echo ' ';
								printf(
									/* translators: %s: date and time */
									esc_html__( 'Its signed answer holds offline until %s.', 'tcgiant-sync' ),
									esc_html( $tc_lwhen( $tc_check['token_until'] ) )
								);
							}
							echo ' ';
							// The renewal date the 14 days count from, for support (fix round 1).
							if ( (int) ( $tc_check['expires'] ?? 0 ) > 0 ) {
								printf(
									/* translators: %s: date and time */
									esc_html__( 'Renews or ends: %s.', 'tcgiant-sync' ),
									esc_html( $tc_lwhen( $tc_check['expires'] ) )
								);
							} else {
								esc_html_e( 'No end date.', 'tcgiant-sync' );
							}
							// Lemon Squeezy's IDs only when Lemon Squeezy gave the
							// answer (3.41.0): the server checks them itself.
							if ( ! $tc_lserver ) {
								echo '<br>';
								printf(
									/* translators: 1: store ID, 2: product ID, 3: variant ID */
									esc_html__( 'Lemon Squeezy store %1$s, product %2$s, variant %3$s.', 'tcgiant-sync' ),
									esc_html( '' !== (string) ( $tc_check['store_id'] ?? '' ) ? (string) $tc_check['store_id'] : '-' ),
									esc_html( '' !== (string) ( $tc_check['product_id'] ?? '' ) ? (string) $tc_check['product_id'] : '-' ),
									esc_html( '' !== (string) ( $tc_check['variant_id'] ?? '' ) ? (string) $tc_check['variant_id'] : '-' )
								);
							}
							if ( ! $tc_lserver && 'mismatch' === ( $tc_check['ids'] ?? '' ) ) {
								echo ' ';
								printf(
									/* translators: %s: which store or product differs */
									esc_html__( 'Not this plugin\'s (%s): recorded only, Pro is kept.', 'tcgiant-sync' ),
									esc_html( (string) ( $tc_check['ids_noted'] ?? '' ) )
								);
							}
							?>
						</details>
					<?php endif; ?>
				</div>
			</div>
			<div class="tc-top-card-right" style="position:relative;">
				<?php if ( ! empty( $license_ui['has_key'] ) && '' !== $tc_lstate ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0;">
						<input type="hidden" name="action" value="tcgiant_recheck_license">
						<?php wp_nonce_field( 'tcgiant_recheck_license' ); ?>
						<button type="submit" class="tc-button secondary" id="tc-recheck-license"><?php esc_html_e( 'Re-check', 'tcgiant-sync' ); ?></button>
					</form>
				<?php endif; ?>
				<?php if ( $license_ui['is_pro'] ) : ?>
					<button type="button" class="tc-button secondary" id="tc-deactivate-license"><?php esc_html_e( 'Deactivate', 'tcgiant-sync' ); ?></button>
				<?php else : ?>
					<div style="display:flex;flex-direction:column;align-items:flex-end;">
						<div class="tc-license-row" style="margin:0;width:260px;">
							<input type="text" class="tc-input" id="tc-license-key" placeholder="<?php esc_attr_e( 'Enter license key...', 'tcgiant-sync' ); ?>" autocomplete="off" style="padding:7px 10px;">
							<button type="button" class="tc-button" id="tc-activate-license" style="padding:7px 14px;"><?php esc_html_e( 'Activate', 'tcgiant-sync' ); ?></button>
						</div>
						<div id="tc-license-message" class="tc-license-msg" style="display:none;position:absolute;top:40px;right:0;width:100%;box-sizing:border-box;z-index:10;"></div>
						<a href="<?php echo esc_url( $license_ui['upgrade_url'] ); ?>" target="_blank" rel="noopener" style="font-size:11px;margin-top:6px;color:var(--tc-primary);text-decoration:none;display:flex;align-items:center;gap:3px;font-weight:600;">
							<span class="dashicons dashicons-external" style="font-size:12px;width:12px;height:12px;"></span>
							<?php esc_html_e( 'Get TCGiant Sync Pro — $49/yr', 'tcgiant-sync' ); ?>
						</a>
					</div>
				<?php endif; ?>
			</div>
		</div>
	</div>

	<?php
	// Plugin updates (3.47.0): the version, any newer one WordPress knows, and
	// the automatic-updates switch - its own form, outside the settings forms.
	if ( class_exists( 'TCGiant_Sync_Updates' ) ) {
		TCGiant_Sync_Updates::render_settings_card();
	}
	?>

	<!-- ─── SETTINGS FORM ─── -->
	<div class="tc-row-2col">
		<div class="tc-card">
			<h2><span class="dashicons dashicons-download"></span> <?php esc_html_e( 'Import Settings', 'tcgiant-sync' ); ?></h2>
			<form method="post" action="options.php">
				<?php settings_fields( 'tcgiant_sync_ebay_group' ); ?>
				<?php
				echo $form_marker( 'import' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from esc_attr().
				?>

				<!-- General Settings -->
				<div class="tc-section" style="padding-top:0;border-top:none;margin-top:0;">
					<h3 class="tc-section-title"><?php esc_html_e( 'General', 'tcgiant-sync' ); ?></h3>
					<div class="tc-field">
						<label class="tc-label" for="ebay_marketplace"><?php esc_html_e( 'Primary eBay Marketplace', 'tcgiant-sync' ); ?></label>
						<select name="tcgiant_sync_ebay_settings[marketplace]" id="ebay_marketplace" class="tc-select">
							<?php
							$supported_marketplaces = TCGiant_Sync_API::MARKETPLACES;
							$current_marketplace = $settings['marketplace'] ?? 'EBAY_US';
							foreach ( $supported_marketplaces as $m_id => $m_data ) {
								printf( '<option value="%s" %s>%s</option>', esc_attr( $m_id ), selected( $current_marketplace, $m_id, false ), esc_html( $m_data['label'] ) );
							}
							?>
						</select>
						<p class="tc-hint"><?php esc_html_e( 'Select the eBay regional site where your listings are managed. This also sets the Country, Currency, and Site used when pushing listings.', 'tcgiant-sync' ); ?></p>
					</div>

					<div class="tc-field" style="margin-top:24px;">
						<label class="tc-label" for="custom_saved_categories"><?php esc_html_e( 'Saved Custom Categories', 'tcgiant-sync' ); ?></label>
						<textarea class="tc-input" id="custom_saved_categories" name="tcgiant_sync_ebay_settings[custom_saved_categories]" rows="4" placeholder="<?php esc_attr_e( "e.g.\n12345\n67890: Vintage Posters", 'tcgiant-sync' ); ?>"><?php echo esc_textarea( $settings['custom_saved_categories'] ?? '' ); ?></textarea>
						<p class="tc-hint">
							<?php esc_html_e( 'Enter custom eBay Category IDs to make them available in the category dropdowns. Enter one per line. Format: ID or ID: Label', 'tcgiant-sync' ); ?>
							<br><a href="https://www.isoldwhat.com/" target="_blank" rel="noopener"><?php esc_html_e( 'Find eBay Category IDs ↗', 'tcgiant-sync' ); ?></a>
						</p>
					</div>
				</div>

				<!-- Category Filter -->
				<div class="tc-section">
					<h3 class="tc-section-title"><?php esc_html_e( 'Import Filters', 'tcgiant-sync' ); ?></h3>

					<?php
					// Import listings from: every eBay site, or only the Primary eBay
					// Marketplace's - see TCGiant_Sync_Sites. Named by the marketplace
					// saved, since that is what it keys on; the script below follows
					// the select above until the form is saved.
					$tc_saved_mp    = is_string( $settings['marketplace'] ?? null ) ? $settings['marketplace'] : '';
					$tc_mp_label    = isset( TCGiant_Sync_API::MARKETPLACES[ $tc_saved_mp ] ) ? TCGiant_Sync_API::MARKETPLACES[ $tc_saved_mp ]['label'] : '';
					$tc_sites_value = TCGiant_Sync_Sites::PRIMARY === ( $settings[ TCGiant_Sync_Sites::SETTING ] ?? '' ) ? TCGiant_Sync_Sites::PRIMARY : TCGiant_Sync_Sites::ALL;
					$tc_sites_seen  = TCGiant_Sync_Sites::seen_labels();
					$tc_other_count = count( TCGiant_Sync_Sites::find_other_site_products() );
					?>
					<div class="tc-field" style="margin-bottom:16px;">
						<label class="tc-label"><?php esc_html_e( 'Import listings from', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[import_sites]" value="all" <?php checked( $tc_sites_value, TCGiant_Sync_Sites::ALL ); ?>> <?php esc_html_e( 'All eBay sites', 'tcgiant-sync' ); ?></label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[import_sites]" value="primary" <?php checked( $tc_sites_value, TCGiant_Sync_Sites::PRIMARY ); ?>>
								<?php
								printf(
									/* translators: %s: an eBay marketplace, e.g. "United States" */
									esc_html__( 'Only eBay %s, my Primary eBay Marketplace', 'tcgiant-sync' ),
									'<span id="tc-import-sites-label">' . esc_html( '' !== $tc_mp_label ? $tc_mp_label : __( '(not saved yet)', 'tcgiant-sync' ) ) . '</span>'
								);
								?>
							</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'If you sell on more than one eBay site, choose the second option to import only the listings on your Primary eBay Marketplace. Listings, sales and orders from other eBay sites are then left alone. Listings on your own site that buyers in other countries can see are still imported. Products already imported from other sites are not removed: they keep syncing until you move them to the trash on Stock Review.', 'tcgiant-sync' ); ?></p>
						<?php if ( '' === $tc_mp_label ) : ?>
							<p class="tc-hint" style="color:var(--tc-warning);"><?php esc_html_e( 'Save your Primary eBay Marketplace first; until then all sites are imported.', 'tcgiant-sync' ); ?></p>
						<?php endif; ?>
						<?php if ( ! empty( $tc_sites_seen ) ) : ?>
							<p class="tc-hint">
								<?php
								printf(
									/* translators: %s: eBay sites, e.g. "eBay United Kingdom, eBay United States" */
									esc_html__( 'Seen on your eBay account in the last 30 days: %s.', 'tcgiant-sync' ),
									esc_html( implode( ', ', $tc_sites_seen ) )
								);
								?>
							</p>
						<?php endif; ?>
						<?php if ( $tc_other_count > 0 ) : ?>
							<p class="tc-hint">
								<?php
								printf(
									/* translators: 1: number of products, 2: link to Stock Review */
									esc_html( _n( '%1$s product on your website came from another eBay site. Review it on %2$s.', '%1$s products on your website came from other eBay sites. Review them on %2$s.', $tc_other_count, 'tcgiant-sync' ) ),
									esc_html( number_format_i18n( $tc_other_count ) ),
									'<a href="' . esc_url( admin_url( 'admin.php?page=tcgiant-stock-review' ) ) . '">' . esc_html__( 'Stock Review', 'tcgiant-sync' ) . '</a>'
								);
								?>
							</p>
						<?php endif; ?>
						<script>
							( function () {
								var select = document.getElementById( 'ebay_marketplace' );
								var label  = document.getElementById( 'tc-import-sites-label' );
								if ( ! select || ! label ) { return; }
								select.addEventListener( 'change', function () {
									label.textContent = select.options[ select.selectedIndex ].text;
								} );
							}() );
						</script>
					</div>

					<?php
					// Determine if "import all" mode is active (no filters selected).
					$has_custom_cats   = ! empty( $settings['category_ids'] );
					$has_standard_cats = ! empty( $settings['import_standard_category_ids'] ) && is_array( $settings['import_standard_category_ids'] ) && count( $settings['import_standard_category_ids'] ) > 0;
					$import_all        = ! $has_custom_cats && ! $has_standard_cats;
					?>

					<!-- Import All Toggle -->
					<div class="tc-field" style="margin-bottom:16px;">
						<label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-size:14px;font-weight:600;">
							<span style="position:relative;display:inline-block;width:44px;height:24px;">
								<input type="checkbox" id="tc-import-all-toggle" <?php checked( $import_all ); ?> style="opacity:0;width:0;height:0;position:absolute;">
								<span class="tc-toggle-slider" style="position:absolute;cursor:pointer;top:0;left:0;right:0;bottom:0;background:<?php echo $import_all ? '#16a34a' : '#ccc'; ?>;border-radius:24px;transition:.3s;">
									<span style="position:absolute;content:'';height:18px;width:18px;left:<?php echo $import_all ? '22px' : '3px'; ?>;bottom:3px;background:#fff;border-radius:50%;transition:.3s;box-shadow:0 1px 3px rgba(0,0,0,.2);"></span>
								</span>
							</span>
							<?php esc_html_e( 'Import All Listings', 'tcgiant-sync' ); ?>
						</label>
						<p class="tc-hint" style="margin-top:6px;"><?php esc_html_e( 'When enabled, every active eBay listing is imported regardless of category. Turn off to filter by specific Custom or Standard categories.', 'tcgiant-sync' ); ?></p>
					</div>

					<!-- Category filters (hidden when Import All is ON) -->
					<div id="tc-category-filters" style="<?php echo $import_all ? 'display:none;' : ''; ?>">
						<div class="tc-field">
							<label class="tc-label"><?php esc_html_e( 'eBay Custom Store Categories to Import', 'tcgiant-sync' ); ?></label>
							<div class="tc-category-selector" id="tc-category-selector">
								<div class="tc-category-tags" id="tc-category-tags"></div>
								<input type="hidden" name="tcgiant_sync_ebay_settings[category_ids]" id="tc-category-hidden" value="<?php echo esc_attr( $settings['category_ids'] ?? '' ); ?>">
								<div style="display:flex;gap:6px;">
									<select class="tc-select" id="tc-category-dropdown" style="display:none;"></select>
									<button type="button" class="tc-button secondary" id="tc-load-categories" style="white-space:nowrap;flex-shrink:0;font-size:12px;"><?php esc_html_e( 'Load Store Categories', 'tcgiant-sync' ); ?></button>
								</div>
								<p class="tc-hint"><?php esc_html_e( 'Load your custom eBay store categories, then select which ones to import.', 'tcgiant-sync' ); ?></p>
							</div>
						</div>

						<div class="tc-field" style="margin-top:24px;">
							<label class="tc-label"><?php esc_html_e( 'eBay Standard Categories to Import', 'tcgiant-sync' ); ?></label>
							<?php
							$standard_cats = TCGiant_Sync_Catalog::get_categories();
							$selected_standard_cats = isset( $settings['import_standard_category_ids'] ) && is_array( $settings['import_standard_category_ids'] ) ? $settings['import_standard_category_ids'] : array();
							?>
							<div class="tc-checkbox-group" style="max-height:160px;overflow-y:auto;border:1px solid var(--tc-border);padding:12px;border-radius:4px;background:#fff;">
								<?php echo $list_marker( 'import_standard_category_ids' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from esc_attr(). ?>
								<?php foreach ( $standard_cats as $id => $label ) : 
									if ( '' === $id || 'custom' === $id ) continue;
								?>
									<label style="display:block;margin-bottom:6px;font-weight:normal;cursor:pointer;">
										<input type="checkbox" name="tcgiant_sync_ebay_settings[import_standard_category_ids][]" value="<?php echo esc_attr( $id ); ?>" <?php checked( in_array( $id, $selected_standard_cats ) ); ?>>
										<?php echo esc_html( $label . ' (' . $id . ')' ); ?>
									</label>
								<?php endforeach; ?>
								<?php
								// A retired ID ticked before 3.28.1 stays ticked, and says what it
								// is: the import compares it with each listing's category, and
								// eBay files no card listing under it. Left out of the list, the
								// next save would have cleared it - and a filter left empty
								// imports everything.
								$retired_filters = array_diff( array_intersect( array_map( 'strval', $selected_standard_cats ), array_map( 'strval', array_keys( TCGiant_Sync_Catalog::RETIRED_CATEGORIES ) ) ), array_map( 'strval', array_keys( $standard_cats ) ) );
								foreach ( $retired_filters as $id ) :
								?>
									<label class="tc-retired-category" style="display:block;margin-bottom:6px;font-weight:normal;cursor:pointer;color:#8a6d3b;">
										<input type="checkbox" name="tcgiant_sync_ebay_settings[import_standard_category_ids][]" value="<?php echo esc_attr( $id ); ?>" checked>
										<?php echo esc_html( TCGiant_Sync_Catalog::retired_category_label( $id ) ); ?>
									</label>
								<?php endforeach; ?>
							</div>
							<p class="tc-hint" style="margin-top:8px;"><?php esc_html_e( 'Only import items that belong to these standard eBay categories.', 'tcgiant-sync' ); ?></p>
							<?php if ( $retired_filters ) : ?>
								<p class="tc-hint tc-retired-category" style="color:#8a6d3b;"><?php esc_html_e( 'A category marked (retired) was wrong in TCGiant Sync\'s list until 3.28.1, and no card listing is filed under it, so it imports none.', 'tcgiant-sync' ); ?></p>
								<?php
								// Each box's own replacement, by name (3.28.5): not all
								// of them go to CCG Individual Cards.
								foreach ( $retired_filters as $id ) :
									$retired_to = TCGiant_Sync_Catalog::RETIRED_CATEGORIES[ (string) $id ];
								?>
									<p class="tc-hint tc-retired-category" style="color:#8a6d3b;margin-top:2px;"><?php
										echo esc_html( sprintf(
											/* translators: 1: the old label, 2: its ID, 3: the category to tick, 4: that category's ID */
											__( '%1$s (%2$s): tick %3$s (%4$s) instead, and untick this one.', 'tcgiant-sync' ),
											TCGiant_Sync_Catalog::RETIRED_CATEGORY_LABELS[ (string) $id ] ?? $id,
											$id,
											TCGiant_Sync_Catalog::CARD_CATEGORY_NAMES[ $retired_to ],
											$retired_to
										) );
									?></p>
								<?php endforeach; ?>
							<?php endif; ?>
						</div>
					</div>

					<div class="tc-field" style="margin-top:24px;">
						<label class="tc-label"><?php esc_html_e( 'WooCommerce Sync Categories', 'tcgiant-sync' ); ?></label>
						<?php
						$woo_cats          = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
						$selected_woo_cats = isset( $settings['woo_category_ids'] ) && is_array( $settings['woo_category_ids'] ) ? $settings['woo_category_ids'] : array();
						?>
						<div class="tc-checkbox-group" style="max-height:160px;overflow-y:auto;border:1px solid var(--tc-border);padding:12px;border-radius:4px;background:#fff;">
							<?php if ( ! empty( $woo_cats ) && ! is_wp_error( $woo_cats ) ) : ?>
								<?php echo $list_marker( 'woo_category_ids' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from esc_attr(). ?>
								<?php foreach ( $woo_cats as $cat ) : ?>
									<label style="display:block;margin-bottom:6px;font-weight:normal;cursor:pointer;">
										<input type="checkbox" name="tcgiant_sync_ebay_settings[woo_category_ids][]" value="<?php echo esc_attr( $cat->term_id ); ?>" <?php checked( in_array( $cat->term_id, $selected_woo_cats ) ); ?>>
										<?php echo esc_html( $cat->name ); ?>
									</label>
								<?php endforeach; ?>
							<?php else : ?>
								<p style="margin:0;font-size:13px;color:#666;"><?php esc_html_e( 'No WooCommerce categories found.', 'tcgiant-sync' ); ?></p>
							<?php endif; ?>
						</div>
						<p class="tc-hint" style="margin-top:8px;"><?php esc_html_e( 'Select which WooCommerce categories trigger eBay stock updates when sold. Leave empty to sync all.', 'tcgiant-sync' ); ?></p>
					</div>

					<div class="tc-field" style="margin-top:24px;">
						<label class="tc-label"><?php esc_html_e( 'Import Item Specifics as Product Tags', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[import_specs_as_tags]" value="1" <?php checked( $settings['import_specs_as_tags'] ?? '0', '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[import_specs_as_tags]" value="0" <?php checked( $settings['import_specs_as_tags'] ?? '0', '0' ); ?>> No</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'If enabled, all eBay Item Specifics will be added as WooCommerce Product Tags in addition to Product Attributes.', 'tcgiant-sync' ); ?></p>
					</div>

					<div class="tc-field" style="margin-top:24px;">
						<label class="tc-label"><?php esc_html_e( 'Show eBay\'s condition on products', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[import_condition_attrs]" value="1" <?php checked( $settings['import_condition_attrs'] ?? '0', '1' ); ?>> <?php esc_html_e( 'Yes', 'tcgiant-sync' ); ?></label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[import_condition_attrs]" value="0" <?php checked( $settings['import_condition_attrs'] ?? '0', '0' ); ?>> <?php esc_html_e( 'No', 'tcgiant-sync' ); ?></label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'Adds "Condition" and "Condition Notes" from eBay to each product and keeps them up to date at each sync. They are never sent back to eBay: to send your own condition to eBay, give it a different name. Press Fetch Inventory to fill products imported earlier; a card\'s grade or a note that eBay\'s listing pages leave out is filled in the next time that listing is read on its own (Sync Specific Items does it at once). Turned off, they stay as they are and stop updating.', 'tcgiant-sync' ); ?></p>
					</div>

					<div class="tc-field" style="margin-top:24px;">
						<label class="tc-label"><?php esc_html_e( 'Add eBay Shipping Cost to Product Price', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[bake_shipping_into_price]" value="1" <?php checked( $settings['bake_shipping_into_price'] ?? '0', '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[bake_shipping_into_price]" value="0" <?php checked( $settings['bake_shipping_into_price'] ?? '0', '0' ); ?>> No</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'If enabled, the eBay flat-rate shipping cost will be added to the product price on import. For example, a $10 item with $5 shipping becomes $15 in WooCommerce. Only applies to flat-rate shipping — calculated/free shipping items are unaffected.', 'tcgiant-sync' ); ?></p>
						<p class="tc-hint" style="margin-top:6px;"><strong><?php esc_html_e( '💡 Free Shipping Tip:', 'tcgiant-sync' ); ?></strong> <?php esc_html_e( 'Since shipping is baked into the price, you probably want to offer free shipping at checkout. Go to WooCommerce → Settings → Shipping → your zone → Add Shipping Method → "Free Shipping". Customers see one all-inclusive price with no separate shipping charge.', 'tcgiant-sync' ); ?></p>
					</div>

					<?php // Off unless chosen, or turned on at upgrade for a shop that already
					// had imported auctions (TCGiant_Sync_Mapper::upgrade_auction_import()). ?>
					<div class="tc-field" id="tc-import-auctions" style="margin-top:24px;">
						<label class="tc-label"><?php esc_html_e( 'Import eBay auctions', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[import_auctions]" value="1" <?php checked( $settings['import_auctions'] ?? '0', '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[import_auctions]" value="0" <?php checked( $settings['import_auctions'] ?? '0', '0' ); ?>> No</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'Off: auctions you start on eBay do not become products. On: they are imported, show their opening bid or current bid with a link to the auction on eBay, and cannot be bought on your website. Either way, a product already linked to an auction keeps syncing and cannot be bought on your website while the auction runs. One you listed at auction from WooCommerce goes back on sale here once eBay reports the auction ended unsold.', 'tcgiant-sync' ); ?></p>
					</div>

					<div class="tc-field" style="margin-top:24px;">
						<label class="tc-label" for="ebay_sku_maps_to"><?php esc_html_e( 'eBay SKU Maps To', 'tcgiant-sync' ); ?></label>
						<select name="tcgiant_sync_ebay_settings[sku_maps_to]" id="ebay_sku_maps_to" class="tc-select">
							<option value="sku" <?php selected( $settings['sku_maps_to'] ?? 'sku', 'sku' ); ?>><?php esc_html_e( 'Product SKU (Default)', 'tcgiant-sync' ); ?></option>
							<option value="bin_location" <?php selected( $settings['sku_maps_to'] ?? 'sku', 'bin_location' ); ?>><?php esc_html_e( 'Bin Location (Custom Field)', 'tcgiant-sync' ); ?></option>
							<option value="both" <?php selected( $settings['sku_maps_to'] ?? 'sku', 'both' ); ?>><?php esc_html_e( 'Both (Product SKU & Bin Location)', 'tcgiant-sync' ); ?></option>
						</select>
						<p class="tc-hint"><?php esc_html_e( 'If your eBay SKU field contains a warehouse/shelf location (e.g., "A3-B7") rather than a product identifier, select "Bin Location" to store it as a custom field instead. Select "Both" if you want it assigned to both the WooCommerce SKU and the Bin Location field.', 'tcgiant-sync' ); ?></p>
					</div>

					<?php // Which product field holds the shop's bins, shown on orders (3.53.0, TCGiant_Sync_Bin_Location). ?>
					<?php TCGiant_Sync_Bin_Location::render_setting( is_array( $settings ) ? $settings : array() ); ?>

					<div class="tc-field">
						<label class="tc-label" for="ebay_sku_prefix"><?php esc_html_e( 'SKU Format (Fallback)', 'tcgiant-sync' ); ?></label>
						<select name="tcgiant_sync_ebay_settings[sku_prefix]" id="ebay_sku_prefix" class="tc-select">
							<option value="none" <?php selected( $settings['sku_prefix'] ?? 'none', 'none' ); ?>><?php esc_html_e( 'Item Number Only (e.g., 185727729088)', 'tcgiant-sync' ); ?></option>
							<option value="ebay" <?php selected( $settings['sku_prefix'] ?? 'none', 'ebay' ); ?>><?php esc_html_e( 'EBAY- Prefix (e.g., EBAY-185727729088)', 'tcgiant-sync' ); ?></option>
						</select>
						<p class="tc-hint"><?php esc_html_e( 'When an eBay listing has no SKU, UPC, or EAN, the Item ID is used as the WooCommerce SKU. This controls whether to add the "EBAY-" prefix. Only affects new imports.', 'tcgiant-sync' ); ?></p>
					</div>

					<div class="tc-field" style="margin-top:24px;">
						<label class="tc-label"><?php esc_html_e( 'Preserve Categories (Do Not Trash)', 'tcgiant-sync' ); ?></label>
						<?php
						$selected_preserve_cats = isset( $settings['preserve_woo_category_ids'] ) && is_array( $settings['preserve_woo_category_ids'] ) ? $settings['preserve_woo_category_ids'] : array();
						?>
						<div class="tc-checkbox-group" style="max-height:160px;overflow-y:auto;border:1px solid var(--tc-border);padding:12px;border-radius:4px;background:#fff;">
							<?php if ( ! empty( $woo_cats ) && ! is_wp_error( $woo_cats ) ) : ?>
								<?php echo $list_marker( 'preserve_woo_category_ids' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from esc_attr(). ?>
								<?php foreach ( $woo_cats as $cat ) : ?>
									<label style="display:block;margin-bottom:6px;font-weight:normal;cursor:pointer;">
										<input type="checkbox" name="tcgiant_sync_ebay_settings[preserve_woo_category_ids][]" value="<?php echo esc_attr( $cat->term_id ); ?>" <?php checked( in_array( $cat->term_id, $selected_preserve_cats ) ); ?>>
										<?php echo esc_html( $cat->name ); ?>
									</label>
								<?php endforeach; ?>
							<?php else : ?>
								<p style="margin:0;font-size:13px;color:#666;"><?php esc_html_e( 'No WooCommerce categories found.', 'tcgiant-sync' ); ?></p>
							<?php endif; ?>
						</div>
						<p class="tc-hint" style="margin-top:8px;"><?php esc_html_e( 'Items in these categories are never moved to the Trash. When their eBay listing ends, stock is lowered to what eBay says is left on that listing, never raised, and they stay linked to the listing so it can be relisted.', 'tcgiant-sync' ); ?></p>
					</div>
				</div>

				<!-- Scheduling -->
				<div class="tc-section">
					<h3 class="tc-section-title"><?php esc_html_e( 'Scheduling', 'tcgiant-sync' ); ?></h3>
					<div class="tc-field">
						<?php // Hourly when unset, because that is what the scheduler actually does
						// (class-tcgiant-sync-cron.php: $settings['sync_interval'] ?? 'tcgiant_hourly').
						// This showed "Disabled" instead, so a shop that had never touched
						// the field and pressed Save switched off a sync that was running. ?>
						<label class="tc-label" for="ebay_sync_interval"><?php esc_html_e( 'Auto-Sync Interval', 'tcgiant-sync' ); ?></label>
						<select name="tcgiant_sync_ebay_settings[sync_interval]" id="ebay_sync_interval" class="tc-select">
							<option value="disabled" <?php selected( $settings['sync_interval'] ?? 'tcgiant_hourly', 'disabled' ); ?>><?php esc_html_e( 'Disabled (Manual Only)', 'tcgiant-sync' ); ?></option>
							<?php // Every 5 minutes (3.49.0), for paid plans: shown on the free plan, not offered (TCGiant_Sync_Cron::poll_schedule()). ?>
							<?php $tc_five_ok = ! empty( $license_ui['is_pro'] ); ?>
							<option value="tcgiant_5mins" <?php selected( $settings['sync_interval'] ?? 'tcgiant_hourly', 'tcgiant_5mins' ); ?><?php echo $tc_five_ok ? '' : ' disabled'; ?>><?php echo $tc_five_ok ? esc_html__( 'Every 5 Minutes', 'tcgiant-sync' ) : esc_html__( 'Every 5 Minutes (paid plans)', 'tcgiant-sync' ); ?></option>
							<option value="tcgiant_15mins" <?php selected( $settings['sync_interval'] ?? 'tcgiant_hourly', 'tcgiant_15mins' ); ?>><?php esc_html_e( 'Every 15 Minutes', 'tcgiant-sync' ); ?></option>
							<option value="tcgiant_hourly" <?php selected( $settings['sync_interval'] ?? 'tcgiant_hourly', 'tcgiant_hourly' ); ?>><?php esc_html_e( 'Hourly', 'tcgiant-sync' ); ?></option>
							<option value="twicedaily" <?php selected( $settings['sync_interval'] ?? 'tcgiant_hourly', 'twicedaily' ); ?>><?php esc_html_e( 'Twice Daily', 'tcgiant-sync' ); ?></option>
							<option value="daily" <?php selected( $settings['sync_interval'] ?? 'tcgiant_hourly', 'daily' ); ?>><?php esc_html_e( 'Daily', 'tcgiant-sync' ); ?></option>
						</select>
						<p class="tc-hint" id="tc-five-minutes"><?php esc_html_e( 'Every 5 Minutes, for paid plans, brings eBay sales here within about 5 minutes and imports eBay orders as often. WordPress runs its schedule only when someone visits your site, so a quiet site needs a real server cron, every 5 minutes, for it to happen. It uses about 580 eBay calls a day, where Every 15 Minutes uses about 190 (with order import on; about half of each with it off), and up to 3 more for each eBay sale. Orders awaiting payment for over a day, or more than 100 eBay orders a day, add more. When the day\'s eBay calls for every shop together near their limit, it runs every 15 minutes until they clear.', 'tcgiant-sync' ); ?></p>
						<?php if ( 'tcgiant_5mins' === ( $settings['sync_interval'] ?? '' ) ) : ?>
							<?php if ( ! $tc_five_ok ) : ?>
								<p class="tc-hint"><strong><?php esc_html_e( 'On the free plan it runs every 15 minutes.', 'tcgiant-sync' ); ?></strong></p>
							<?php elseif ( class_exists( 'TCGiant_Sync_Cron' ) && '' !== (string) get_option( TCGiant_Sync_Cron::SLOWED_OPTION, '' ) ) : ?>
								<p class="tc-hint"><strong><?php esc_html_e( 'Running every 15 minutes for now: today\'s eBay calls for every shop together are near their limit.', 'tcgiant-sync' ); ?></strong></p>
							<?php endif; ?>
						<?php endif; ?>
					</div>
					<div class="tc-field">
						<label class="tc-label"><?php esc_html_e( 'Host listing images on eBay?', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[host_images_on_ebay]" value="1" <?php checked( $settings['host_images_on_ebay'] ?? '0', '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[host_images_on_ebay]" value="0" <?php checked( $settings['host_images_on_ebay'] ?? '0', '0' ); ?>> No</label>
						</div>
						<p class="description"><?php esc_html_e( 'By default, listings point at images on this site, which means eBay has to be able to reach it. Turn this on to upload each image to eBay Picture Services instead — necessary if your site is password-protected, behind bot protection, or may change domain. Uploads are cached, so repeat pushes do not re-upload.', 'tcgiant-sync' ); ?></p>
					</div>
					<div class="tc-field">
						<label class="tc-label" for="ebay_import_image_width"><?php esc_html_e( 'Imported Image Size', 'tcgiant-sync' ); ?></label>
						<select name="tcgiant_sync_ebay_settings[import_image_width]" id="ebay_import_image_width" class="tc-select">
							<option value="0" <?php selected( (string) ( $settings['import_image_width'] ?? '0' ), '0' ); ?>><?php esc_html_e( 'Original — full size from eBay (largest files)', 'tcgiant-sync' ); ?></option>
							<option value="1200" <?php selected( (string) ( $settings['import_image_width'] ?? '0' ), '1200' ); ?>><?php esc_html_e( 'Large — up to 1200px', 'tcgiant-sync' ); ?></option>
							<option value="800" <?php selected( (string) ( $settings['import_image_width'] ?? '0' ), '800' ); ?>><?php esc_html_e( 'Medium — up to 800px (recommended)', 'tcgiant-sync' ); ?></option>
							<option value="600" <?php selected( (string) ( $settings['import_image_width'] ?? '0' ), '600' ); ?>><?php esc_html_e( 'Small — up to 600px (smallest files)', 'tcgiant-sync' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'eBay can serve any of these sizes, so a smaller choice is downloaded instead of being resized afterwards — it saves download time as well as disk space, and every thumbnail WordPress generates from it shrinks too. 800px is ample for a product page on most themes. Roughly 100-300KB per image at Original, against 50-120KB at Medium. Only affects images downloaded from now on; existing images are left alone.', 'tcgiant-sync' ); ?> <?php esc_html_e( 'Photos downloaded from eBay also skip the 1536 px and 2048 px copies WordPress makes of large images, which at the sizes eBay serves only repeat the photo itself. Your own uploads still get them.', 'tcgiant-sync' ); ?></p>
					</div>
					<div class="tc-field">
						<label class="tc-label" for="ebay_log_level"><?php esc_html_e( 'Log Detail', 'tcgiant-sync' ); ?></label>
						<select name="tcgiant_sync_ebay_settings[log_level]" id="ebay_log_level" class="tc-select">
							<option value="info" <?php selected( $settings['log_level'] ?? 'info', 'info' ); ?>><?php esc_html_e( 'Everything (default)', 'tcgiant-sync' ); ?></option>
							<option value="warning" <?php selected( $settings['log_level'] ?? 'info', 'warning' ); ?>><?php esc_html_e( 'Warnings and errors only', 'tcgiant-sync' ); ?></option>
							<option value="error" <?php selected( $settings['log_level'] ?? 'info', 'error' ); ?>><?php esc_html_e( 'Errors only', 'tcgiant-sync' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Every imported product writes a log line. On stores with thousands of listings, switching to "Warnings and errors only" noticeably reduces disk activity during a sync.', 'tcgiant-sync' ); ?></p>
					</div>
					<?php // What is actually happening, chosen or not - see
					// TCGiant_Sync_Inventory::pushes_enabled(). ?>
					<?php $tc_push_stock = TCGiant_Sync_Inventory::pushes_enabled( $settings ) ? '1' : '0'; ?>
					<div class="tc-field" id="tc-push-stock">
						<?php // What it was drawn with: left as it is, a never-chosen switch stays unstored (TCGiant_Sync_Admin::DRAWN_SETTINGS). ?>
						<input type="hidden" name="tcgiant_sync_ebay_settings[push_stock_to_ebay_drawn]" value="<?php echo esc_attr( $tc_push_stock ); ?>">
						<label class="tc-label"><?php esc_html_e( 'Send website stock changes to eBay?', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[push_stock_to_ebay]" value="1" <?php checked( $tc_push_stock, '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[push_stock_to_ebay]" value="0" <?php checked( $tc_push_stock, '0' ); ?>> No</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'When stock changes here - a website sale, a cancelled order, or an edit by hand, import or another plugin - the linked eBay listing is updated to match. A product that allows backorders is treated the same: at 0 or below, its eBay listing is ended, as "Auto-end listing" below decides. Turn this off only if something else keeps eBay\'s quantities up to date.', 'tcgiant-sync' ); ?></p>
					</div>
					<?php // A stock buffer for eBay (3.45.0): TCGiant_Sync_Stock_Buffer, empty unless the shop fills it in. ?>
					<?php if ( TCGiant_Sync_Stock_Buffer::available() ) : ?>
						<?php $tc_buffer_said = get_transient( TCGiant_Sync_Admin::BUFFER_SAID ); ?>
						<?php if ( $tc_buffer_said ) : ?>
							<?php delete_transient( TCGiant_Sync_Admin::BUFFER_SAID ); ?>
							<div class="notice notice-info inline" style="margin:0 0 10px;"><p><?php esc_html_e( '"Keep back from eBay" or "Show at most on eBay" changed. Nothing was sent to eBay: each listing takes the new figure at its next stock change. To apply it now, use Send stock to eBay (Bulk actions).', 'tcgiant-sync' ); ?></p></div>
						<?php endif; ?>
						<div class="tc-field">
							<label class="tc-label" for="tc_stock_keep_back"><?php esc_html_e( 'Keep back from eBay', 'tcgiant-sync' ); ?></label>
							<input type="number" min="0" step="1" class="tc-input" id="tc_stock_keep_back" style="max-width:120px;" name="tcgiant_sync_ebay_settings[<?php echo esc_attr( TCGiant_Sync_Stock_Buffer::KEEP_SETTING ); ?>]" value="<?php echo esc_attr( TCGiant_Sync_Stock_Buffer::typed( $settings[ TCGiant_Sync_Stock_Buffer::KEEP_SETTING ] ?? '' ) ); ?>">
							<p class="tc-hint"><?php esc_html_e( 'eBay is sent your stock less this many, never below 0 - for stock you also sell elsewhere. Empty or 0: none. If this leaves 0 for eBay, the listing is treated as out of stock. A product\'s eBay tab can set its own.', 'tcgiant-sync' ); ?></p>
						</div>
						<div class="tc-field">
							<label class="tc-label" for="tc_stock_show_at_most"><?php esc_html_e( 'Show at most on eBay', 'tcgiant-sync' ); ?></label>
							<input type="number" min="0" step="1" class="tc-input" id="tc_stock_show_at_most" style="max-width:120px;" name="tcgiant_sync_ebay_settings[<?php echo esc_attr( TCGiant_Sync_Stock_Buffer::CAP_SETTING ); ?>]" value="<?php echo esc_attr( TCGiant_Sync_Stock_Buffer::typed( $settings[ TCGiant_Sync_Stock_Buffer::CAP_SETTING ] ?? '' ) ); ?>">
							<p class="tc-hint"><?php esc_html_e( 'eBay is sent no more than this many, whatever your stock, and topped up again after each eBay sale - but with 1 and Out-of-Stock control off, eBay ends the listing at the sale. Empty or 0: no limit. With both, eBay is sent your stock less "Keep back from eBay", no more than this. For products whose stock WooCommerce tracks, never an auction. Changing either sends nothing by itself: each listing takes the new figure at its next stock change. To apply it now, use Send stock to eBay (Bulk actions). eBay\'s quantity is then not your stock: an import or a sync takes only eBay\'s own sales off it.', 'tcgiant-sync' ); ?></p>
						</div>
					<?php endif; ?>
					<div class="tc-field">
						<label class="tc-label"><?php esc_html_e( 'Take eBay sales off stock for products not linked to a listing?', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[enable_order_sync]" value="1" <?php checked( $settings['enable_order_sync'] ?? '0', '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[enable_order_sync]" value="0" <?php checked( $settings['enable_order_sync'] ?? '0', '0' ); ?>> No</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'For products an eBay sale matches by SKU that are not linked to an eBay listing. Linked products follow eBay whatever this says, and each eBay sale of one is checked against eBay. It has no effect on what is sent to eBay.', 'tcgiant-sync' ); ?></p>
					</div>
					<div class="tc-field">
						<label class="tc-label"><?php esc_html_e( 'Check stock against eBay weekly?', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[enable_reconciliation]" value="1" <?php checked( $settings['enable_reconciliation'] ?? '1', '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[enable_reconciliation]" value="0" <?php checked( $settings['enable_reconciliation'] ?? '1', '0' ); ?>> No</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'Compares your stock against eBay once a week and writes anything that disagrees to the log, including products whose listing has ended but which are still showing stock. It only reports; nothing is changed without you asking. Leave this on unless the weekly run is a problem for your host.', 'tcgiant-sync' ); ?></p>
					</div>
					<div class="tc-field">
						<label class="tc-label"><?php esc_html_e( 'Import eBay orders into WooCommerce?', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[enable_order_import]" value="1" <?php checked( $settings['enable_order_import'] ?? '0', '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[enable_order_import]" value="0" <?php checked( $settings['enable_order_import'] ?? '0', '0' ); ?>> No</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'When enabled, eBay orders are imported as WooCommerce orders every 15 minutes (every 5 with Every 5 Minutes): one the buyer has not paid for yet as Pending payment, a paid one as Processing. Each follows eBay when it is paid or cancelled, unless you have changed its status yourself. Tracking numbers are pushed back to eBay when orders are marked "Completed".', 'tcgiant-sync' ); ?></p>
					</div>
					<?php // WooCommerce's emails to eBay buyers (3.43.0): No unless chosen - TCGiant_Sync_Order_Followthrough::EMAILS_SETTING and BUYER_EMAILS. ?>
					<div class="tc-field">
						<label class="tc-label"><?php esc_html_e( 'Send WooCommerce\'s emails to eBay buyers?', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[ebay_buyer_emails]" value="1" <?php checked( $settings['ebay_buyer_emails'] ?? '0', '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[ebay_buyer_emails]" value="0" <?php checked( $settings['ebay_buyer_emails'] ?? '0', '0' ); ?>> No</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'eBay already emails the buyer of an eBay order about the purchase, the payment, the shipping and any refund. With No, WooCommerce\'s own emails to the customer - Processing, Completed, On hold, Failed, Cancelled and Customer note, and the review request and fulfilment emails where those WooCommerce features are on - are not sent for orders imported from eBay; WooCommerce\'s log notes each as not sent, its "email type is disabled". What you send by hand still goes: Order details, a note to the customer, or an email sent again from the order screen or WooCommerce\'s app. Emails to your shop and website orders are not affected, and the Refunded order email is never sent for an eBay order. It applies to every order imported from eBay, even with order import off.', 'tcgiant-sync' ); ?></p>
					</div>
					<?php // Feedback for eBay buyers, and eBay's refunds (3.37.0): the values TCGiant_Sync_Order_Followthrough reads (TRIGGERS, COMMENT_MAX, DEFAULT_COMMENT). ?>
					<?php $tc_feedback = in_array( (string) ( $settings['feedback_buyers'] ?? '' ), array( 'paid', 'completed' ), true ) ? (string) $settings['feedback_buyers'] : 'off'; ?>
					<?php $tc_comment = trim( (string) ( $settings['feedback_comment'] ?? '' ) ); ?>
					<div class="tc-field">
						<label class="tc-label" for="ebay_feedback_buyers"><?php esc_html_e( 'Leave positive feedback for eBay buyers', 'tcgiant-sync' ); ?></label>
						<select name="tcgiant_sync_ebay_settings[feedback_buyers]" id="ebay_feedback_buyers" class="tc-select">
							<option value="off" <?php selected( $tc_feedback, 'off' ); ?>><?php esc_html_e( 'Off', 'tcgiant-sync' ); ?></option>
							<option value="paid" <?php selected( $tc_feedback, 'paid' ); ?>><?php esc_html_e( 'When eBay says the order is paid', 'tcgiant-sync' ); ?></option>
							<option value="completed" <?php selected( $tc_feedback, 'completed' ); ?>><?php esc_html_e( 'When the order is marked Completed here', 'tcgiant-sync' ); ?></option>
						</select>
						<?php $tc_feedback_held = (int) get_option( 'tcgiant_sync_feedback_held', 0 ); ?>
						<?php if ( $tc_feedback_held > 0 ) : ?>
							<p class="tc-hint"><strong><?php echo esc_html( sprintf( /* translators: %s: when Emergency Stop was pressed, UTC */ __( 'Held since Emergency Stop (%s UTC): no feedback is sent until you save these settings, or press Resume Import or Fetch Inventory.', 'tcgiant-sync' ), gmdate( 'Y-m-d H:i', $tc_feedback_held ) ) ); ?></strong></p>
						<?php endif; ?>
						<p class="tc-hint"><?php esc_html_e( 'Leaves positive feedback on eBay for the buyer of each imported eBay order, once for each item of the order, with the comment below - in the background, a call to eBay for each item, waiting while eBay calls are short. Never for an order eBay says is unpaid, cancelled or refunded, or that is cancelled, refunded or failed here, and never after eBay\'s 60 days. Feedback left by hand in Seller Hub is left alone. Only orders that are paid, or marked Completed, after you choose this get feedback: nothing is sent for older ones - but turning on order import at the same time imports the last 24 hours of orders, and with "When eBay says the order is paid" those already paid get feedback. A staging or development copy sends none, and queues none. After Emergency Stop, feedback waits until you save these settings or press Resume Import or Fetch Inventory. Feedback cannot be taken back once it is left. Needs "Import eBay orders into WooCommerce?" on.', 'tcgiant-sync' ); ?></p>
					</div>
					<div class="tc-field">
						<label class="tc-label" for="ebay_feedback_comment"><?php esc_html_e( 'Feedback comment', 'tcgiant-sync' ); ?></label>
						<input type="text" class="tc-input" id="ebay_feedback_comment" name="tcgiant_sync_ebay_settings[feedback_comment]" maxlength="80" value="<?php echo esc_attr( '' !== $tc_comment ? $tc_comment : 'Great buyer, thank you!' ); ?>">
						<p class="tc-hint"><?php esc_html_e( 'Up to 80 characters, as eBay\'s own feedback form takes. Left empty, "Great buyer, thank you!" is sent.', 'tcgiant-sync' ); ?></p>
					</div>
					<div class="tc-field">
						<label class="tc-label"><?php esc_html_e( 'Record eBay refunds on WooCommerce orders?', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[record_ebay_refunds]" value="1" <?php checked( $settings['record_ebay_refunds'] ?? '1', '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[record_ebay_refunds]" value="0" <?php checked( $settings['record_ebay_refunds'] ?? '1', '0' ); ?>> No</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'Every six hours, asks eBay which orders changed and records each refund you made on eBay on the WooCommerce order imported from it - eBay\'s amount, once, with an order note - so your WooCommerce totals match. A full refund sets the order to Refunded. Nothing is sent to eBay or the buyer, no stock changes, and no order is ever created. The first check reads the last two days. Needs "Import eBay orders into WooCommerce?" on.', 'tcgiant-sync' ); ?></p>
					</div>
					<div class="tc-field">
						<label class="tc-label"><?php esc_html_e( 'Auto-end listing when stock reaches 0?', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[auto_end_zero_stock]" value="1" <?php checked( $settings['auto_end_zero_stock'] ?? '1', '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[auto_end_zero_stock]" value="0" <?php checked( $settings['auto_end_zero_stock'] ?? '1', '0' ); ?>> No</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'Yes ends the eBay listing when WooCommerce stock reaches 0. No keeps it live at 0, hidden from search, using eBay\'s Out-of-Stock control - turn that on in eBay\'s selling preferences. Without it eBay will not accept 0, and the listing is ended anyway so it cannot oversell. Listings with variations never end because one variation sold out.', 'tcgiant-sync' ); ?></p>
					</div>
					<div class="tc-field">
						<label class="tc-label"><?php esc_html_e( 'Disable background image localization?', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[disable_image_localization]" value="1" <?php checked( $settings['disable_image_localization'] ?? '0', '1' ); ?>> Yes (keep eBay-hosted URLs)</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[disable_image_localization]" value="0" <?php checked( $settings['disable_image_localization'] ?? '0', '0' ); ?>> No (download to Media Library)</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'When enabled, product images remain as eBay-hosted URLs and are never downloaded. This saves disk space and speeds up sync dramatically.', 'tcgiant-sync' ); ?></p>
					</div>
					<div class="tc-field">
						<label class="tc-label"><?php esc_html_e( 'Remove products when their eBay listing sells out?', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[remove_sold_products]" value="1" <?php checked( $settings['remove_sold_products'] ?? '1', '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[remove_sold_products]" value="0" <?php checked( $settings['remove_sold_products'] ?? '1', '0' ); ?>> No</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'Moves the product to the trash once its listing has sold out, so sold items leave your shop on their own. Only applies to listings that actually sold: one that ran out keeps its product and whatever stock was unsold, and so does one you ended yourself - unless you chose Yes for "When you end a listing on eBay, set its website stock to 0?" below, which sets that stock to 0. Products you pushed to eBay yourself are never removed, and neither is anything in your Preserve Categories.', 'tcgiant-sync' ); ?></p>
					</div>
					<div class="tc-field">
						<label class="tc-label"><?php esc_html_e( 'When you end a listing on eBay, set its website stock to 0?', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[end_zeroes_stock]" value="1" <?php checked( $settings['end_zeroes_stock'] ?? '0', '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[end_zeroes_stock]" value="0" <?php checked( $settings['end_zeroes_stock'] ?? '0', '0' ); ?>> No</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'For a listing you end yourself on eBay, in Seller Hub or another tool, while your website still has stock: once the sync brings the end in, the website stock is set to 0, so it stops selling here too. Never for an eBay sale, a listing TCGiant Sync ends, or stock you add back after the end. Only listings you end after choosing Yes. While your website has stock, the sync reads an ended listing with unsold units once from eBay, to see whether you ended it: one eBay call each, eBay\'s own ends and relists included. If you end a listing to list it again (Sell Similar, say), its website stock may go to 0 until the sync imports the new listing.', 'tcgiant-sync' ); ?></p>
					</div>
					<div class="tc-field">
						<label class="tc-label"><?php esc_html_e( 'Auto-relist ended listings?', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[auto_relist_enabled]" value="1" <?php checked( $settings['auto_relist_enabled'] ?? '0', '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[auto_relist_enabled]" value="0" <?php checked( $settings['auto_relist_enabled'] ?? '0', '0' ); ?>> No</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'Automatically relist ended eBay listings during daily maintenance (3 AM) if WooCommerce stock is still > 0. Max 50 per day, each costing 2 eBay calls and eBay\'s usual fees for a relist. A listing you end with End Listing in TCGiant Sync from version 3.28.3 on stays ended. From 3.28.5 on, Auto-Relist also checks each ended listing with eBay before relisting it, and leaves one you ended in Seller Hub while your website still had stock. One the sync had brought in before then may be relisted if it still has stock.', 'tcgiant-sync' ); ?></p>
					</div>
				</div>

				<!-- Data Mapping -->
				<div class="tc-section">
					<h3 class="tc-section-title"><?php esc_html_e( 'Data Mapping (Re-imports)', 'tcgiant-sync' ); ?></h3>
					<p class="tc-hint" style="margin-bottom:12px;"><?php esc_html_e( 'When an existing product is re-synced, which platform wins? Stock is always updated from eBay.', 'tcgiant-sync' ); ?></p>
					<p class="tc-hint" style="margin-bottom:12px;"><?php esc_html_e( 'Global attributes you have set in WooCommerce are never overwritten, whatever these are set to: a listing\'s variations can only add their values to a product\'s attributes and mark them as used for variations (see Overwrite Attributes). Overwrite Attributes only governs the plain text ones eBay sends as item specifics.', 'tcgiant-sync' ); ?></p>
					<?php
					$mapping_fields = array(
						'overwrite_title'       => array( 'label' => __( 'Overwrite Title', 'tcgiant-sync' ), 'default' => '0' ),
						'overwrite_desc'        => array( 'label' => __( 'Overwrite Description', 'tcgiant-sync' ), 'default' => '0' ),
						'overwrite_price'       => array( 'label' => __( 'Overwrite Price', 'tcgiant-sync' ), 'default' => '1' ),
						'overwrite_images'      => array( 'label' => __( 'Overwrite Images', 'tcgiant-sync' ), 'default' => '0' ),
						'overwrite_taxonomy'    => array( 'label' => __( 'Overwrite Categories &amp; Tags', 'tcgiant-sync' ), 'default' => '0' ),
						'overwrite_attributes'  => array( 'label' => __( 'Overwrite Attributes', 'tcgiant-sync' ), 'default' => '0' ),
						'overwrite_weight_dims' => array( 'label' => __( 'Overwrite Weight &amp; Dimensions', 'tcgiant-sync' ), 'default' => '1' ),
					);
					foreach ( $mapping_fields as $field_key => $field ) :
					?>
					<div class="tc-field">
						<label class="tc-label"><?php echo esc_html( $field['label'] ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[<?php echo esc_attr( $field_key ); ?>]" value="1" <?php checked( $settings[ $field_key ] ?? $field['default'], '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[<?php echo esc_attr( $field_key ); ?>]" value="0" <?php checked( $settings[ $field_key ] ?? $field['default'], '0' ); ?>> No</label>
						</div>
						<?php if ( 'overwrite_images' === $field_key ) : ?>
							<p class="tc-hint"><?php esc_html_e( 'Yes: when a listing\'s photos change on eBay, a product whose photos came from eBay shows eBay\'s photos, in eBay\'s order, eBay\'s first as its main photo. No: its own stay, and photos new on eBay are added to the end of its gallery. Either way, a product you have pushed keeps its own photos, its main photo and its gallery\'s order, since what eBay shows of it is what you sent: only photos added to the listing on eBay are added, to the end of its gallery. A photo it already has is never downloaded again.', 'tcgiant-sync' ); ?></p>
						<?php endif; ?>
						<?php if ( 'overwrite_desc' === $field_key ) : ?>
							<p class="tc-hint"><?php esc_html_e( 'A listing sent with a TCGiant listing template brings back only its description, not the template around it, and only what the template\'s cleaning kept of it: no videos, no links off eBay, no pictures not served over https, and its shortcodes as what they showed. So while the listing still holds what TCGiant sent it, the product\'s own description is left as it is.', 'tcgiant-sync' ); ?></p>
						<?php endif; ?>
						<?php if ( 'overwrite_attributes' === $field_key ) : ?>
							<p class="tc-hint"><?php esc_html_e( 'The attributes a listing\'s variations are made of, such as Color or Size, are always kept in step with eBay, whatever this is set to: each value eBay\'s variations sell is added to the product\'s attribute of that name, a global one included, so your website can offer it. So a value you take off a product here comes back at its next sync while its eBay listing still sells it. A variation that holds one of your global attribute\'s values keeps it, though you have renamed it or eBay spells it otherwise.', 'tcgiant-sync' ); ?></p>
						<?php endif; ?>
					</div>
					<?php endforeach; ?>
					<div class="tc-field">
						<label class="tc-label"><?php esc_html_e( 'Add eBay\'s new variation values to global attributes?', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[add_variation_terms]" value="1" <?php checked( $settings['add_variation_terms'] ?? '0', '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[add_variation_terms]" value="0" <?php checked( $settings['add_variation_terms'] ?? '0', '0' ); ?>> No</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'For a product whose variations use one of your global attributes (Products > Attributes). When eBay sells a variation with a value that attribute does not have yet, Yes adds the value to the attribute, so your website can offer the variation. No leaves your global attributes as they are: the variation is kept up to date, but your website does not offer it until you add the value yourself, and the log says which. Either way, no global attribute or value is ever renamed, changed or removed, and products new from eBay keep eBay\'s values in attributes of their own, as before.', 'tcgiant-sync' ); ?></p>
					</div>
				</div>

				<!-- On Uninstall -->
				<div class="tc-section">
					<h3 class="tc-section-title"><?php esc_html_e( 'When This Plugin Is Deleted', 'tcgiant-sync' ); ?></h3>
					<div class="tc-field">
						<label class="tc-label"><?php esc_html_e( 'Also delete the settings and eBay links?', 'tcgiant-sync' ); ?></label>
						<div class="tc-radio-group">
							<label><input type="radio" name="tcgiant_sync_ebay_settings[delete_data_on_uninstall]" value="1" <?php checked( $settings['delete_data_on_uninstall'] ?? '0', '1' ); ?>> Yes</label>
							<label><input type="radio" name="tcgiant_sync_ebay_settings[delete_data_on_uninstall]" value="0" <?php checked( $settings['delete_data_on_uninstall'] ?? '0', '0' ); ?>> No</label>
						</div>
						<p class="tc-hint"><?php esc_html_e( 'Your products and orders are never deleted either way. This covers only the records this plugin keeps: your settings, the eBay connection, your listing templates and blocks, each product\'s eBay-only description, and the links saying which product came from which listing. Leave this on No if you might reinstall or move to a different version, because those links cannot be rebuilt and a later sync would not recognise products it had already imported.', 'tcgiant-sync' ); ?></p>
					</div>
				</div>

				<div class="tc-form-footer" style="padding-top:16px;margin-top:16px;border-top:1px solid var(--tc-border);">
					<button type="submit" class="tc-button full-width" style="font-size:14px;padding:12px 20px;"><?php esc_html_e( 'Save Import Settings', 'tcgiant-sync' ); ?></button>
				</div>
			</form>
		</div><!-- /.tc-card — Import Settings -->

		<!-- Push to eBay Settings -->
		<div class="tc-card">
			<h2><span class="dashicons dashicons-upload"></span> <?php esc_html_e( 'Push to eBay Settings', 'tcgiant-sync' ); ?></h2>

			<?php if ( ! $is_authenticated ) : ?>
				<p class="tc-hint" style="color:var(--tc-warning);"><?php esc_html_e( 'Connect to eBay above to configure export settings.', 'tcgiant-sync' ); ?></p>
			<?php else : ?>

			<?php
			$policies_configured = ! empty( $settings['export_fulfillment_policy'] )
			                    && ! empty( $settings['export_return_policy'] )
			                    && ! empty( $settings['export_payment_policy'] );
			$notice_border = $policies_configured ? '#2271b1' : '#d63638';
			$notice_bg     = $policies_configured ? '#f0f6fc'  : '#fcf0f1';
			$notice_color  = $policies_configured ? '#2271b1'  : '#d63638';
			?>
			<div style="border-left:4px solid <?php echo esc_attr( $notice_border ); ?>;background:<?php echo esc_attr( $notice_bg ); ?>;padding:10px 14px;border-radius:0 4px 4px 0;margin-bottom:16px;font-size:13px;line-height:1.5;">
				<p style="margin:0 0 4px;font-weight:600;color:<?php echo esc_attr( $notice_color ); ?>;">
					<?php if ( $policies_configured ) : ?>
						<?php esc_html_e( '✔ Business Policies are configured.', 'tcgiant-sync' ); ?>
					<?php else : ?>
						<?php esc_html_e( '⚠ Prerequisite: eBay Business Policies must be enabled on your account.', 'tcgiant-sync' ); ?>
					<?php endif; ?>
				</p>
				<p style="margin:0;color:#444;">
					<?php if ( $policies_configured ) : ?>
						<?php esc_html_e( 'Your shipping, return, and payment policies are saved. Re-fetch any time you update them on eBay.', 'tcgiant-sync' ); ?>
					<?php else : ?>
						<?php esc_html_e( 'To push listings, your eBay seller account must be enrolled in Business Policies (Shipping, Returns & Payments). Most accounts already have this. If the Fetch button returns an error, check your account first.', 'tcgiant-sync' ); ?>
						<br>
						<a href="https://www.ebay.com/help/selling/listings/selling-policies/business-policies?id=4212" target="_blank" rel="noopener" style="color:#666;"><?php esc_html_e( 'What are Business Policies? ↗', 'tcgiant-sync' ); ?></a>
					<?php endif; ?>
				</p>
			</div>

			<form method="post" action="options.php">
				<?php settings_fields( 'tcgiant_sync_ebay_group' ); ?>
				<?php
				echo $form_marker( 'export' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from esc_attr().
				?>

				<!-- Default Category -->
				<div class="tc-field">
					<label class="tc-label" for="export_category_select"><?php esc_html_e( 'Default eBay Category', 'tcgiant-sync' ); ?></label>
					<select class="tc-select" id="export_category_select" style="margin-bottom:6px;">
						<?php foreach ( $default_choices as $cat_id => $cat_label ) : ?>
							<option value="<?php echo esc_attr( $cat_id ); ?>"
								<?php selected( $is_custom_cat ? 'custom' : $current_category, $cat_id ); ?>>
								<?php echo esc_html( $cat_id && $cat_id !== 'custom' && ! ( $retired_default && (string) $cat_id === (string) $current_category ) ? $cat_label . ' (' . $cat_id . ')' : $cat_label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<?php if ( $retired_default ) : ?>
						<p class="tc-hint tc-retired-category" style="color:#8a6d3b;"><?php
							$retired_to = TCGiant_Sync_Catalog::RETIRED_CATEGORIES[ (string) $current_category ];
							echo esc_html( sprintf(
								/* translators: 1: the old label, 2: its ID, 3: the category pushes send, 4: that category's ID */
								__( 'The default saved here, %1$s (%2$s), was wrong in TCGiant Sync\'s list until 3.28.1: eBay does not file trading cards under %2$s. Pushes send %3$s (%4$s) instead, where eBay files those cards, and the log says so. Choose a category here to replace it.', 'tcgiant-sync' ),
								TCGiant_Sync_Catalog::RETIRED_CATEGORY_LABELS[ (string) $current_category ] ?? $current_category,
								$current_category,
								TCGiant_Sync_Catalog::CARD_CATEGORY_NAMES[ $retired_to ],
								$retired_to
							) . ( '' !== TCGiant_Sync_Catalog::retired_category_note( $current_category ) ? ' ' . TCGiant_Sync_Catalog::retired_category_note( $current_category ) : '' ) );
						?></p>
					<?php endif; ?>
					<input type="text" class="tc-input" id="export_category_id_custom"
						name="tcgiant_sync_ebay_settings[export_category_id]"
						value="<?php echo esc_attr( $current_category ); ?>"
						placeholder="<?php esc_attr_e( 'Enter numeric eBay Category ID', 'tcgiant-sync' ); ?>"
						style="display:<?php echo ( ! $current_category || $is_custom_cat ) ? 'block' : 'none'; ?>;">
					<input type="hidden" id="export_category_name" name="tcgiant_sync_ebay_settings[export_category_name]" value="<?php echo esc_attr( $settings['export_category_name'] ?? '' ); ?>">
					<?php // The ID typed into the box, as typed: the shop's own, never mapped as a retired ID (3.28.1). Set on save, below. ?>
					<input type="hidden" id="export_category_typed" name="tcgiant_sync_ebay_settings[export_category_typed]" value="<?php echo esc_attr( (string) ( $settings['export_category_typed'] ?? '' ) === (string) $current_category ? (string) $current_category : '' ); ?>">
					<?php
					$saved_cat_name = $settings['export_category_name'] ?? '';
					$show_selected  = $current_category && $saved_cat_name;
					?>
					<div id="tc-selected-category-label" style="margin-top:6px; font-size:12px; color:#16a34a; font-weight:500; <?php echo $show_selected ? '' : 'display:none;'; ?>">
						<?php if ( $show_selected ) : ?>
							✔ <?php echo esc_html( $saved_cat_name ); ?> (<?php echo esc_html( $current_category ); ?>)
						<?php endif; ?>
					</div>
					<button type="button" class="tc-button secondary" id="tc-browse-categories-btn" style="margin-top:6px;font-size:12px;">
						<span class="dashicons dashicons-category" style="font-size:14px;vertical-align:middle;margin-right:2px;"></span>
						<?php esc_html_e( 'Browse eBay Categories', 'tcgiant-sync' ); ?>
					</button>
					<div id="tc-category-browser" style="display:none; margin-top:8px; border:1px solid var(--tc-border); border-radius:6px; padding:12px; background:#f9fafb;">
						<div id="tc-category-breadcrumb" style="font-size:12px; color:#666; margin-bottom:8px;"></div>
						<div id="tc-category-drilldown" style="max-height:250px; overflow-y:auto;"></div>
						<div id="tc-category-browser-status" style="font-size:12px; color:#888; margin-top:6px;"></div>
					</div>
					<p class="tc-hint"><?php esc_html_e( 'Choose a common category, browse the full eBay tree, or select "Custom" to enter any category ID. Per-product overrides available on the product edit screen.', 'tcgiant-sync' ); ?></p>
				</div>

				<!-- Condition Type -->
				<div class="tc-field">
					<label class="tc-label" for="export_condition_type"><?php esc_html_e( 'Condition Type', 'tcgiant-sync' ); ?></label>
					<select class="tc-select" id="export_condition_type" name="tcgiant_sync_ebay_settings[export_condition_type]">
						<option value="" <?php selected( $settings['export_condition_type'] ?? '', '' ); ?>><?php esc_html_e( 'None (Legacy — use for non-TCG/Coins categories)', 'tcgiant-sync' ); ?></option>
						<option value="graded" <?php selected( $settings['export_condition_type'] ?? '', 'graded' ); ?>><?php esc_html_e( 'Graded: Professionally graded', 'tcgiant-sync' ); ?></option>
						<option value="ungraded" <?php selected( $settings['export_condition_type'] ?? '', 'ungraded' ); ?>><?php esc_html_e( 'Ungraded: Not professionally graded', 'tcgiant-sync' ); ?></option>
					</select>
					<p class="tc-hint"><?php esc_html_e( 'Required for Trading Cards and Coins categories. Select "None" for other categories to use the legacy condition below.', 'tcgiant-sync' ); ?></p>
				</div>

				<!-- Graded Fields (shown when Condition Type = graded) -->
				<div id="tc-graded-fields" style="display:none; border-left:3px solid var(--tc-primary, #2563eb); padding-left:14px; margin-top:4px;">
					<div class="tc-field">
						<label class="tc-label" for="export_grader_id"><?php esc_html_e( 'Professional Grader', 'tcgiant-sync' ); ?></label>
						<select class="tc-select" id="export_grader_id" name="tcgiant_sync_ebay_settings[export_grader_id]">
							<option value=""><?php esc_html_e( '— Select grader —', 'tcgiant-sync' ); ?></option>
							<?php 
							$all_graders = array_merge( TCGiant_Sync_Catalog::GRADERS_TCG, TCGiant_Sync_Catalog::GRADERS_COINS );
							foreach ( $all_graders as $gname => $gid ) : ?>
								<option value="<?php echo esc_attr( $gid ); ?>" <?php selected( $settings['export_grader_id'] ?? '', $gid ); ?>>
									<?php echo esc_html( $gname ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="tc-field">
						<label class="tc-label" for="export_grade_value"><?php esc_html_e( 'Grade', 'tcgiant-sync' ); ?></label>
						<select class="tc-select" id="export_grade_value" name="tcgiant_sync_ebay_settings[export_grade_value]">
							<option value=""><?php esc_html_e( '— Select grade —', 'tcgiant-sync' ); ?></option>
							<?php
							$all_grades = array_merge( TCGiant_Sync_Catalog::GRADES_TCG, TCGiant_Sync_Catalog::GRADES_COINS );
							foreach ( array_unique( $all_grades ) as $grade ) : ?>
								<option value="<?php echo esc_attr( $grade ); ?>" <?php selected( $settings['export_grade_value'] ?? '', $grade ); ?>>
									<?php echo esc_html( $grade ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="tc-field">
						<label class="tc-label" for="export_cert_number"><?php esc_html_e( 'Certification Number', 'tcgiant-sync' ); ?> <span style="color:#888; font-weight:normal;"><?php esc_html_e( '(optional)', 'tcgiant-sync' ); ?></span></label>
						<input type="text" class="tc-input" id="export_cert_number"
							name="tcgiant_sync_ebay_settings[export_cert_number]"
							value="<?php echo esc_attr( $settings['export_cert_number'] ?? '' ); ?>"
							placeholder="<?php esc_attr_e( 'e.g. 95422421', 'tcgiant-sync' ); ?>">
						<p class="tc-hint"><?php esc_html_e( 'The slab certification number. Can be overridden per-product.', 'tcgiant-sync' ); ?></p>
					</div>
				</div>

				<!-- Ungraded Fields (shown when Condition Type = ungraded) -->
				<div id="tc-ungraded-fields" style="display:none; border-left:3px solid var(--tc-warning, #f59e0b); padding-left:14px; margin-top:4px;">
					<div class="tc-field">
						<label class="tc-label" for="export_ungraded_condition"><?php esc_html_e( 'Card / Coin Condition', 'tcgiant-sync' ); ?></label>
						<select class="tc-select" id="export_ungraded_condition" name="tcgiant_sync_ebay_settings[export_ungraded_condition]">
							<option value=""><?php esc_html_e( '— Select condition —', 'tcgiant-sync' ); ?></option>
							<optgroup label="<?php esc_attr_e( 'Trading Cards', 'tcgiant-sync' ); ?>" id="tc-ungraded-tcg-group">
								<?php foreach ( TCGiant_Sync_Catalog::UNGRADED_TCG as $uid => $ulabel ) : ?>
									<option value="<?php echo esc_attr( $uid ); ?>" <?php selected( $settings['export_ungraded_condition'] ?? '', $uid ); ?>>
										<?php echo esc_html( $ulabel ); ?>
									</option>
								<?php endforeach; ?>
							</optgroup>
							<optgroup label="<?php esc_attr_e( 'Coins', 'tcgiant-sync' ); ?>" id="tc-ungraded-coins-group">
								<?php foreach ( TCGiant_Sync_Catalog::UNGRADED_COINS as $uid => $ulabel ) : ?>
									<option value="<?php echo esc_attr( $uid ); ?>" <?php selected( $settings['export_ungraded_condition'] ?? '', $uid ); ?>>
										<?php echo esc_html( $ulabel ); ?>
									</option>
								<?php endforeach; ?>
							</optgroup>
						</select>
						<p class="tc-hint"><?php esc_html_e( 'The available conditions depend on whether your category is Trading Cards or Coins.', 'tcgiant-sync' ); ?></p>
					</div>
				</div>

				<!-- Legacy Condition (shown when Condition Type = none) -->
				<div id="tc-legacy-condition" style="display:none;">
					<div class="tc-field">
						<label class="tc-label" for="export_condition_id"><?php esc_html_e( 'Legacy Condition', 'tcgiant-sync' ); ?></label>
						<select class="tc-select" id="export_condition_id" name="tcgiant_sync_ebay_settings[export_condition_id]">
							<?php
							// Grouped, so the restricted grades cannot be picked by mistake.
							//
							// eBay refuses the media grades outside books, film, music and games,
							// and two of them read as ordinary words - "Very Good", "Good" - that a
							// shop selling anything else would reach for first.
							$tc_cond_saved  = $settings['export_condition_id'] ?? '1000';
							$tc_cond_groups = array(
								__( 'Any category', 'tcgiant-sync' )                       => array(),
								__( 'Books, film, music and games only', 'tcgiant-sync' ) => array(),
							);
							$tc_cond_names  = array_keys( $tc_cond_groups );

							foreach ( TCGiant_Sync_Catalog::CONDITIONS as $cid => $clabel ) {
								$tc_media = in_array( (string) $cid, TCGiant_Sync_Catalog::CONDITIONS_MEDIA_ONLY, true );
								$tc_cond_groups[ $tc_cond_names[ $tc_media ? 1 : 0 ] ][ $cid ] = $clabel;
							}
							?>
							<?php foreach ( $tc_cond_groups as $tc_group => $tc_items ) : ?>
								<?php if ( ! empty( $tc_items ) ) : ?>
									<optgroup label="<?php echo esc_attr( $tc_group ); ?>">
										<?php foreach ( $tc_items as $cid => $clabel ) : ?>
											<option value="<?php echo esc_attr( $cid ); ?>" <?php selected( $tc_cond_saved, $cid ); ?>>
												<?php echo esc_html( $clabel ); ?>
											</option>
										<?php endforeach; ?>
									</optgroup>
								<?php endif; ?>
							<?php endforeach; ?>
						</select>
						<p class="tc-hint"><?php esc_html_e( 'Used for categories that do not require ConditionDescriptors (non-TCG/Coins).', 'tcgiant-sync' ); ?></p>
					</div>
				</div>

				<!-- Item Location -->
				<div class="tc-field">
					<label class="tc-label" for="export_location"><?php esc_html_e( 'Item Location', 'tcgiant-sync' ); ?></label>
					<input type="text" class="tc-input" id="export_location"
						name="tcgiant_sync_ebay_settings[export_location]"
						value="<?php echo esc_attr( $settings['export_location'] ?? '' ); ?>"
						placeholder="<?php esc_attr_e( 'e.g. Chicago, IL or London, UK', 'tcgiant-sync' ); ?>">
					<p class="tc-hint"><?php esc_html_e( 'City and state where items ship from. Required by eBay for all listings.', 'tcgiant-sync' ); ?></p>
				</div>

				<!-- Postal Code -->
				<div class="tc-field">
					<label class="tc-label" for="export_postal_code"><?php esc_html_e( 'Postal Code', 'tcgiant-sync' ); ?></label>
					<input type="text" class="tc-input" id="export_postal_code"
						name="tcgiant_sync_ebay_settings[export_postal_code]"
						value="<?php echo esc_attr( $settings['export_postal_code'] ?? '' ); ?>"
						placeholder="<?php esc_attr_e( 'e.g. 60601 or SW1A 1AA', 'tcgiant-sync' ); ?>">
					<p class="tc-hint"><?php esc_html_e( 'ZIP / postal code of your shipping origin. Required by eBay for all listings.', 'tcgiant-sync' ); ?></p>
				</div>

				<!-- Business Policies -->
				<div class="tc-field">
					<label class="tc-label"><?php esc_html_e( 'Business Policies', 'tcgiant-sync' ); ?></label>
					<button type="button" class="tc-button secondary" id="tc-fetch-policies" style="margin-bottom:10px;font-size:12px;">
						<span class="dashicons dashicons-update" style="font-size:14px;vertical-align:middle;"></span>
						<?php esc_html_e( 'Fetch / Refresh Policies from eBay', 'tcgiant-sync' ); ?>
					</button>
					<span id="tc-policy-status" style="font-size:12px;color:#555;margin-left:8px;"></span>

					<div style="display:flex;flex-direction:column;gap:8px;margin-top:4px;">
						<?php
						$policy_fields = array(
							'export_fulfillment_policy' => __( 'Shipping / Fulfillment Policy', 'tcgiant-sync' ),
							'export_return_policy'      => __( 'Return Policy', 'tcgiant-sync' ),
							'export_payment_policy'     => __( 'Payment Policy', 'tcgiant-sync' ),
						);
						$policy_ids = array( 'fulfillment', 'return', 'payment' );
						$i = 0;
						foreach ( $policy_fields as $field_key => $field_label ) :
						$pid = $policy_ids[ $i++ ];
						?>
						<div>
							<label style="font-size:12px;color:#555;display:block;margin-bottom:3px;"><?php echo esc_html( $field_label ); ?></label>
							<select class="tc-select" id="tc-policy-<?php echo esc_attr( $pid ); ?>"
								name="tcgiant_sync_ebay_settings[<?php echo esc_attr( $field_key ); ?>]"
								style="font-size:12px;">
								<option value=""><?php esc_html_e( '— Click Fetch to load —', 'tcgiant-sync' ); ?></option>
								<?php if ( ! empty( $settings[ $field_key ] ) ) : ?>
									<option value="<?php echo esc_attr( $settings[ $field_key ] ); ?>" selected>
										<?php echo esc_html( $settings[ $field_key ] ); ?>
									</option>
								<?php endif; ?>
							</select>
						</div>
						<?php endforeach; ?>
					</div>
					<p class="tc-hint" style="margin-top:8px;"><?php esc_html_e( 'Select your eBay Business Policies. Per-product overrides available in the product editor.', 'tcgiant-sync' ); ?></p>
				</div>

				<!-- Listing Type & Duration -->
				<div class="tc-field">
					<label class="tc-label"><?php esc_html_e( 'Default Listing Type & Duration', 'tcgiant-sync' ); ?></label>
					<div style="display:flex;gap:12px;flex-wrap:wrap;">
						<div style="flex:1;min-width:180px;">
							<label style="font-size:12px;color:#555;display:block;margin-bottom:3px;"><?php esc_html_e( 'Listing Type', 'tcgiant-sync' ); ?></label>
							<select class="tc-select" name="tcgiant_sync_ebay_settings[export_listing_type]" id="export_listing_type">
								<?php foreach ( TCGiant_Sync_Catalog::LISTING_TYPES as $lt_val => $lt_label ) : ?>
									<option value="<?php echo esc_attr( $lt_val ); ?>" <?php selected( $settings['export_listing_type'] ?? 'FixedPriceItem', $lt_val ); ?>>
										<?php echo esc_html( $lt_label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</div>
						<div style="flex:1;min-width:180px;">
							<label style="font-size:12px;color:#555;display:block;margin-bottom:3px;"><?php esc_html_e( 'Listing Duration', 'tcgiant-sync' ); ?></label>
							<select class="tc-select" name="tcgiant_sync_ebay_settings[export_listing_duration]" id="export_listing_duration">
								<?php foreach ( TCGiant_Sync_Catalog::LISTING_DURATIONS as $ld_val => $ld_label ) : ?>
									<?php // Which formats this duration is legal for, so the script below can hide the rest. ?>
									<option value="<?php echo esc_attr( $ld_val ); ?>" data-types="<?php echo esc_attr( implode( ' ', array_keys( array_filter( TCGiant_Sync_Catalog::DURATIONS_BY_TYPE, function ( $ds ) use ( $ld_val ) { return in_array( $ld_val, $ds, true ); } ) ) ) ); ?>" <?php selected( $settings['export_listing_duration'] ?? 'GTC', $ld_val ); ?>>
										<?php echo esc_html( $ld_label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</div>
					</div>
					<p class="tc-hint"><?php esc_html_e( 'Default for all listings. Can be overridden per-product. Fixed Price listings on eBay always run until cancelled; auctions run 1 to 10 days.', 'tcgiant-sync' ); ?></p>
					<script>
						// Only the durations eBay will accept for the chosen format. Every one
						// was offered before this, so a seller could pick 90 Days for a fixed
						// price listing and have every push refused afterwards.
						( function () {
							var type = document.getElementById( 'export_listing_type' );
							var dur  = document.getElementById( 'export_listing_duration' );
							if ( ! type || ! dur ) { return; }
							function sync() {
								var chosen = type.value, fallback = null, ok = false;
								Array.prototype.forEach.call( dur.options, function ( o ) {
									var types = ( o.getAttribute( 'data-types' ) || '' ).split( ' ' );
									var legal = types.indexOf( chosen ) >= 0;
									o.hidden = o.disabled = ! legal;
									if ( legal ) { if ( fallback === null ) { fallback = o.value; } if ( o.value === dur.value ) { ok = true; } }
								} );
								if ( ! ok && fallback !== null ) { dur.value = fallback; }
							}
							type.addEventListener( 'change', sync );
							sync();
						}() );
					</script>
				</div>

				<!-- Quantity when stock is not tracked -->
				<div class="tc-field">
					<label class="tc-label" for="export_default_quantity"><?php esc_html_e( 'Quantity When Stock Is Not Tracked', 'tcgiant-sync' ); ?></label>
					<input type="number" min="1" step="1" class="tc-input" id="export_default_quantity"
						name="tcgiant_sync_ebay_settings[export_default_quantity]"
						value="<?php echo esc_attr( $settings['export_default_quantity'] ?? '1' ); ?>" style="max-width:120px;">
					<p class="tc-hint"><?php esc_html_e( 'Only used for products with WooCommerce stock management turned off, where there is no quantity to read. Products that do track stock always list their real quantity. Leave at 1 if you sell single items.', 'tcgiant-sync' ); ?></p>
				</div>

				<?php // The eBay price rule and tax (3.29.0). ?>
				<?php TCGiant_Sync_Ebay_Price::render_settings_fields( is_array( $settings ) ? $settings : array() ); ?>

				<!-- A product with no UPC, EAN or ISBN (3.30.3) -->
				<div class="tc-field">
					<label class="tc-label"><?php esc_html_e( 'Products With No UPC, EAN or ISBN', 'tcgiant-sync' ); ?></label>
					<div class="tc-radio-group">
						<label><input type="radio" name="tcgiant_sync_ebay_settings[export_identifier_unavailable]" value="1" <?php checked( $settings['export_identifier_unavailable'] ?? '1', '1' ); ?>> <?php esc_html_e( 'When a product has no UPC, EAN or ISBN and its eBay category requires one, send eBay\'s "Does not apply"', 'tcgiant-sync' ); ?></label>
						<label><input type="radio" name="tcgiant_sync_ebay_settings[export_identifier_unavailable]" value="0" <?php checked( $settings['export_identifier_unavailable'] ?? '1', '0' ); ?>> <?php esc_html_e( 'Do not push it: say what is missing', 'tcgiant-sync' ); ?></label>
					</div>
					<p class="tc-hint"><?php esc_html_e( 'eBay refuses a new listing with no product identifier in a category that requires one. "Does not apply" is eBay\'s own wording for your eBay site (for example "Nicht zutreffend" on eBay Germany), as eBay gives it. Use it only for products that really have no barcode: a product\'s UPC, EAN or ISBN goes on its eBay tab (or in WooCommerce\'s GTIN field) and is always sent instead. A product can also be marked as having none on its eBay tab, whatever this says. If eBay refuses a new listing for a missing identifier all the same, this decides whether it is sent once more with "Does not apply". Updates and relists of listings already on eBay send no identifier.', 'tcgiant-sync' ); ?></p>
				</div>

				<!-- A product's WooCommerce brand as eBay's Brand (3.38.0, TCGiant_Sync_Listing_Options::WOO_BRAND_SETTING) -->
				<?php $tc_brands_here = function_exists( 'taxonomy_exists' ) && taxonomy_exists( 'product_brand' ); ?>
				<div class="tc-field">
					<label class="tc-label"><?php esc_html_e( 'WooCommerce Brands as eBay\'s Brand', 'tcgiant-sync' ); ?></label>
					<div class="tc-radio-group">
						<label><input type="radio" name="tcgiant_sync_ebay_settings[export_woo_brand]" value="1" <?php checked( $settings['export_woo_brand'] ?? '0', '1' ); ?>> <?php esc_html_e( 'Send each product\'s WooCommerce brand as eBay\'s Brand when its Brand field is empty', 'tcgiant-sync' ); ?></label>
						<label><input type="radio" name="tcgiant_sync_ebay_settings[export_woo_brand]" value="0" <?php checked( $settings['export_woo_brand'] ?? '0', '0' ); ?>> <?php esc_html_e( 'Off', 'tcgiant-sync' ); ?></label>
					</div>
					<p class="tc-hint"><?php esc_html_e( 'Turning this on changes the item specifics of every product with a brand, at its next push or Update: its brand from WooCommerce Brands goes to eBay as the item specific Brand. Only where the product\'s Brand field (on its eBay tab) is empty and its item specifics have no Brand already: the Brand field, and an attribute or item specific named Brand, always win. One brand goes by its name; a brand with a brand under it, the one below; a product with several brands that are not one line sends none, and the log says so. An Update sends it only with the product\'s other item specifics, and never to a live auction: an Update of a live auction keeps the Brand it was listed with, and a brand changed since goes with a new listing. A relist keeps the item specifics the listing had. Not sent at item level for a variable product whose variations differ by Brand. eBay charges no fee for Brand.', 'tcgiant-sync' ); ?></p>
					<p class="tc-hint"><?php echo $tc_brands_here ? esc_html__( 'WooCommerce Brands is on this site.', 'tcgiant-sync' ) : esc_html__( 'WooCommerce Brands is not on this site (it is part of WooCommerce from 9.6), so this does nothing here until it is.', 'tcgiant-sync' ); ?></p>
				</div>

				<!-- Package weight and size -->
				<div class="tc-field">
					<label class="tc-label"><?php esc_html_e( 'Send Package Weight and Size to eBay?', 'tcgiant-sync' ); ?></label>
					<div class="tc-radio-group">
						<label><input type="radio" name="tcgiant_sync_ebay_settings[export_send_package_details]" value="1" <?php checked( $settings['export_send_package_details'] ?? '0', '1' ); ?>> Yes</label>
						<label><input type="radio" name="tcgiant_sync_ebay_settings[export_send_package_details]" value="0" <?php checked( $settings['export_send_package_details'] ?? '0', '0' ); ?>> No</label>
					</div>
					<p class="tc-hint"><?php esc_html_e( 'Sends each product\'s WooCommerce weight and dimensions with the listing. Needed if your eBay shipping policy calculates postage by weight; not needed for flat-rate postage. Off by default so existing listings are not changed until you choose. For a variable product the heaviest variation is used.', 'tcgiant-sync' ); ?></p>
				</div>

				<!-- Best Offer -->
				<div class="tc-field">
					<label class="tc-label"><?php esc_html_e( 'Best Offer', 'tcgiant-sync' ); ?></label>
					<div class="tc-radio-group">
						<label><input type="radio" name="tcgiant_sync_ebay_settings[best_offer_enabled]" value="1" <?php checked( $settings['best_offer_enabled'] ?? '0', '1' ); ?>> <?php esc_html_e( 'Enable Best Offer on new listings', 'tcgiant-sync' ); ?></label>
						<label><input type="radio" name="tcgiant_sync_ebay_settings[best_offer_enabled]" value="0" <?php checked( $settings['best_offer_enabled'] ?? '0', '0' ); ?>> <?php esc_html_e( 'Disabled', 'tcgiant-sync' ); ?></label>
					</div>
					<div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:8px;">
						<div style="flex:1;min-width:160px;">
							<label style="font-size:12px;color:#555;display:block;margin-bottom:3px;"><?php esc_html_e( 'Auto-Accept at (% or $)', 'tcgiant-sync' ); ?></label>
							<input type="text" class="tc-input" name="tcgiant_sync_ebay_settings[best_offer_auto_accept]" value="<?php echo esc_attr( $settings['best_offer_auto_accept'] ?? '' ); ?>" placeholder="e.g. 0.95 or 49.99" style="width:100%;" />
						</div>
						<div style="flex:1;min-width:160px;">
							<label style="font-size:12px;color:#555;display:block;margin-bottom:3px;"><?php esc_html_e( 'Auto-Decline below (% or $)', 'tcgiant-sync' ); ?></label>
							<input type="text" class="tc-input" name="tcgiant_sync_ebay_settings[best_offer_auto_decline]" value="<?php echo esc_attr( $settings['best_offer_auto_decline'] ?? '' ); ?>" placeholder="e.g. 0.70 or 25.00" style="width:100%;" />
						</div>
					</div>
					<p class="tc-hint"><?php esc_html_e( 'Turns Best Offer on for new fixed-price listings of the products that use your defaults: not for listings imported from eBay, nor for listings with variations, which eBay does not allow Best Offer on; and an Update of a listing already on eBay leaves its Best Offer as it is.', 'tcgiant-sync' ); ?></p>
					<p class="tc-hint"><?php esc_html_e( 'Use a decimal (0.95) for percentage of price, or a dollar amount (49.99) for a fixed threshold. Each must be below the price, and auto-decline below auto-accept, or that one is left out and the log says so.', 'tcgiant-sync' ); ?></p>
				</div>

				<!-- GPSR (EU Product Safety) -->
				<div class="tc-field">
					<label class="tc-label"><?php esc_html_e( 'GPSR Compliance, EU Product Safety', 'tcgiant-sync' ); ?></label>
					<div class="tc-radio-group">
						<label><input type="radio" name="tcgiant_sync_ebay_settings[gpsr_enabled]" value="1" <?php checked( $settings['gpsr_enabled'] ?? '0', '1' ); ?>> <?php esc_html_e( 'Include GPSR fields on listings', 'tcgiant-sync' ); ?></label>
						<label><input type="radio" name="tcgiant_sync_ebay_settings[gpsr_enabled]" value="0" <?php checked( $settings['gpsr_enabled'] ?? '0', '0' ); ?>> <?php esc_html_e( 'Disabled', 'tcgiant-sync' ); ?></label>
					</div>
					<div style="margin-top:8px;">
						<label style="font-size:12px;color:#555;display:block;margin-bottom:3px;"><?php esc_html_e( 'Manufacturer Name', 'tcgiant-sync' ); ?></label>
						<input type="text" class="tc-input" name="tcgiant_sync_ebay_settings[gpsr_manufacturer_name]" value="<?php echo esc_attr( $settings['gpsr_manufacturer_name'] ?? '' ); ?>" style="width:100%;margin-bottom:8px;" />
						<label style="font-size:12px;color:#555;display:block;margin-bottom:3px;"><?php esc_html_e( 'Manufacturer Address', 'tcgiant-sync' ); ?></label>
						<input type="text" class="tc-input" name="tcgiant_sync_ebay_settings[gpsr_manufacturer_address]" value="<?php echo esc_attr( $settings['gpsr_manufacturer_address'] ?? '' ); ?>" style="width:100%;margin-bottom:8px;" />
						<label style="font-size:12px;color:#555;display:block;margin-bottom:3px;"><?php esc_html_e( 'EU Responsible Person (if different)', 'tcgiant-sync' ); ?></label>
						<input type="text" class="tc-input" name="tcgiant_sync_ebay_settings[gpsr_eu_responsible]" value="<?php echo esc_attr( $settings['gpsr_eu_responsible'] ?? '' ); ?>" style="width:100%;" />
					</div>
					<p class="tc-hint"><?php esc_html_e( 'Sent to eBay as the listing\'s manufacturer (name and address) and EU Responsible Person, on new listings and on Updates of listings you pushed. Listings imported from eBay keep their own. eBay takes up to 100 characters for a name and 180 for the address.', 'tcgiant-sync' ); ?></p>
					<p class="tc-hint"><?php esc_html_e( 'Required for EU sellers.', 'tcgiant-sync' ); ?></p>
				</div>

				<div class="tc-form-footer" style="padding-top:16px;margin-top:16px;border-top:1px solid var(--tc-border);">
					<button type="submit" class="tc-button full-width" style="font-size:14px;padding:12px 20px;"><?php esc_html_e( 'Save Export Settings', 'tcgiant-sync' ); ?></button>
				</div>
			</form>
			<?php endif; ?>
		</div>
	</div>

	<?php
	// Filterable item specifics (3.35.0), where its class is loaded.
	if ( class_exists( 'TCGiant_Sync_Filterable' ) ) {
		require TCGIANT_SYNC_PATH . 'admin/views/filterable.php';
	}
	?>
</div>

<script>
(function($){
	// The default typed into the box, rather than chosen from the list, is
	// saved as typed (3.28.1): a retired ID typed there is never mapped.
	$('#export_category_id_custom').closest('form').on('submit', function(){
		var sel = $('#export_category_select').val();
		$('#export_category_typed').val( ( sel === 'custom' || sel === '' ) ? $('#export_category_id_custom').val() : '' );
	});

	// Category dropdown → show/hide custom text input.
	$('#export_category_select').on('change', function(){
		var val = $(this).val();
		var $input = $('#export_category_id_custom');
		if (val === 'custom' || val === '') {
			$input.show().val('').focus();
		} else {
			$input.val(val).hide();
		}
	});

	// Condition Type → show/hide graded/ungraded/legacy fields.
	function toggleConditionFields() {
		var type = $('#export_condition_type').val();
		$('#tc-graded-fields').toggle(type === 'graded');
		$('#tc-ungraded-fields').toggle(type === 'ungraded');
		$('#tc-legacy-condition').toggle(type === '' || !type);
	}
	$('#export_condition_type').on('change', toggleConditionFields);
	toggleConditionFields(); // Init on page load.

	// ─── Category Browser (Drill-Down) ───
	function initCategoryBrowser(opts) {
		var $btn        = $(opts.btn);
		var $browser    = $(opts.browser);
		var $breadcrumb = $(opts.breadcrumb);
		var $drilldown  = $(opts.drilldown);
		var $status     = $(opts.status);
		var onSelect    = opts.onSelect;
		var trail       = []; // [{id, name}]

		$btn.on('click', function() {
			$browser.toggle();
			if ($browser.is(':visible') && $drilldown.children().length === 0) {
				loadCategories('');
			}
		});

		// tree: '100' inside eBay Motors' Parts & Accessories (3.28.9), which
		// eBay keeps in a category tree of its own.
		function loadCategories(parentId, tree) {
			$drilldown.html('<div style="text-align:center;padding:16px;color:#888;">Loading…</div>');
			$status.text('');
			$.post(tcgiantSync.ajaxUrl, {
				action: 'tcgiant_browse_categories',
				_ajax_nonce: tcgiantSync.nonce,
				parent_id: parentId,
				tree: tree || ''
			}, function(res) {
				if (!res.success) {
					$drilldown.html('<div style="color:#cc1818;padding:8px;">'+res.data.message+'</div>');
					return;
				}
				renderCategories(res.data.categories);
			}).fail(function() {
				$drilldown.html('<div style="color:#cc1818;padding:8px;">Request failed. Please try again.</div>');
			});
		}

		function renderCategories(cats) {
			$drilldown.empty();
			if (!cats || cats.length === 0) {
				$drilldown.html('<div style="padding:8px;color:#888;">No subcategories found.</div>');
				return;
			}
			var $list = $('<div></div>');
			$.each(cats, function(i, cat) {
				var $item = $('<div style="display:flex;align-items:center;justify-content:space-between;padding:6px 8px;border-bottom:1px solid #eee;cursor:pointer;font-size:13px;transition:background 0.15s;"></div>');
				var $label = $('<span style="flex:1;"></span>').text(cat.name);
				$item.append($label);
				if (!cat.leaf) {
					$item.append('<span class="dashicons dashicons-arrow-right-alt2" style="color:#888;font-size:14px;width:14px;height:14px;"></span>');
				} else {
					$item.append('<span style="color:#888;font-size:11px;">leaf</span>');
				}
				$item.on('mouseenter', function() { $(this).css('background', '#f0f6fc'); });
				$item.on('mouseleave', function() { $(this).css('background', ''); });
				$item.on('click', function() {
					if (cat.leaf) {
						selectCategory(cat);
					} else {
						trail.push({id: cat.id, name: cat.name, tree: cat.tree || ''});
						renderBreadcrumb();
						loadCategories(cat.id, cat.tree || '');
						// No "use this one" here: eBay accepts only bottom-level categories,
						// and offering the parent someone has just opened is how a merchant
						// ends up with "Input data for tag <Item.PrimaryCategory.CategoryID>
						// is invalid or missing" from eBay and nothing to explain it. The
						// product panel's browser has always refused non-leaf categories.
						$status.text('Keep opening categories until there are none left inside - eBay only accepts the bottom level.');
					}
				});
				$list.append($item);
			});
			$drilldown.append($list);
		}

		function renderBreadcrumb() {
			$breadcrumb.empty();
			var $root = $('<a href="#" style="color:#2271b1;text-decoration:none;">All Categories</a>');
			$root.on('click', function(e) {
				e.preventDefault();
				trail = [];
				renderBreadcrumb();
				loadCategories('');
				$status.text('');
			});
			$breadcrumb.append($root);
			$.each(trail, function(i, crumb) {
				$breadcrumb.append('<span style="margin:0 4px;color:#aaa;"> › </span>');
				if (i < trail.length - 1) {
					var $link = $('<a href="#" style="color:#2271b1;text-decoration:none;"></a>').text(crumb.name);
					(function(idx) {
						$link.on('click', function(e) {
							e.preventDefault();
							trail = trail.slice(0, idx + 1);
							renderBreadcrumb();
							loadCategories(crumb.id, crumb.tree || '');
							$status.text('');
						});
					})(i);
					$breadcrumb.append($link);
				} else {
					$breadcrumb.append($('<strong></strong>').text(crumb.name));
				}
			});
		}

		function selectCategory(cat) {
			// An eBay Motors category is kept with its path, which says so.
			var name = cat.tree ? $.map(trail, function(c) { return c.name; }).concat([cat.name]).join(' > ') : cat.name;
			onSelect(cat.id, name);
			$status.html('✔ Selected: <strong></strong> (' + cat.id + ')').find('strong').text(name);
			$browser.slideUp(200);
			trail = [];
		}

	}

	// Init for Settings page
	if ($('#tc-browse-categories-btn').length) {
		initCategoryBrowser({
			btn: '#tc-browse-categories-btn',
			browser: '#tc-category-browser',
			breadcrumb: '#tc-category-breadcrumb',
			drilldown: '#tc-category-drilldown',
			status: '#tc-category-browser-status',
			onSelect: function(id, name) {
				$('#export_category_select').val('custom');
				$('#export_category_id_custom').val(id).show();
				$('#export_category_name').val(name);
				$('#tc-selected-category-label').html('✔ ' + name + ' (' + id + ')').show();
			}
		});
	}
})(jQuery);
</script>
