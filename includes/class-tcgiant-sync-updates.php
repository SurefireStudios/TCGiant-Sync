<?php
/**
 * A newer TCGiant Sync, said on TCGiant Sync's own pages (3.47.0), and
 * one-click automatic updates.
 *
 * Shops do not update: updates arrive through the bundled Plugin Update
 * Checker (GitHub releases), which only shows WordPress's usual line on the
 * Plugins page, and nothing on the plugin's own pages said a new version was
 * out. So:
 *
 * - A notice on TCGiant Sync's own admin pages (never site-wide) when
 *   WordPress already knows a newer TCGiant Sync: "TCGiant Sync 3.48.0 is
 *   out. You're on 3.47.0.", with Update now (WordPress's own update link,
 *   for a user who can update plugins) and What's new (the plugin details
 *   popup the update checker serves, or the GitHub releases page). Each user
 *   can hide it for that version; a newer version shows it again.
 * - "Turn on automatic updates", in that notice and in Settings: the same as
 *   the Plugins page's "Enable auto-updates" link - this plugin's file added
 *   to WordPress's own auto_update_plugins site option (WordPress 5.5+), so
 *   it can be turned off there or here. Off unless the shop turns it on.
 * - A line on the dashboard's health card: "Plugin version: 3.47.0, no newer
 *   version known" or "3.47.0, 3.48.0 available" - never "up to date": the update
 *   checker's last check may have failed, or come before a release.
 *
 * What WordPress knows is read from the update_plugins site transient, where
 * the update checker puts its own last answer (its site_transient_update_plugins
 * filter, from the update it keeps in its external_updates-tcgiant-sync
 * option). Reading it makes no request: WordPress itself reads it on every
 * admin page, for the update counts in the menu and the toolbar. Nothing is
 * sent anywhere; the update checker's own schedule of checks is unchanged.
 *
 * Who sees what follows WordPress's own rules: on a network (multisite), only
 * a user who can update plugins (a super admin) is told of an update, as
 * WordPress's own update nag does, and automatic updates are set in Network
 * Admin, Plugins, as WordPress offers that switch there only. On a single
 * site, a user who cannot update plugins is told, without Update now.
 *
 * @package TCGiant_Sync
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The update notice, the automatic-updates switch and the health line.
 */
class TCGiant_Sync_Updates {

	/**
	 * Per user: the newer version whose notice the user hid. A newer one shows
	 * it again.
	 */
	const DISMISSED_META = 'tcgiant_sync_update_dismissed';

	/**
	 * WordPress's own list of the plugins it updates by itself (5.5+), a site
	 * option: what the Plugins page's "Enable auto-updates" link writes.
	 */
	const AUTO_OPTION = 'auto_update_plugins';

	/**
	 * The release notes on GitHub, where the plugin details popup cannot open.
	 */
	const RELEASES_URL = 'https://github.com/SurefireStudios/TCGiant-Sync/releases';

	/**
	 * The notice's "Hide until the next version" link (admin-post.php).
	 */
	const DISMISS_FORM = 'tcgiant_dismiss_update_notice';

	/**
	 * The automatic-updates switch's form (admin-post.php).
	 */
	const SWITCH_FORM = 'tcgiant_auto_updates';

	/**
	 * Hook the notice, its popup's scripts, and the two forms. Admin only.
	 */
	public static function register_admin() {
		add_action( 'admin_notices', array( __CLASS__, 'update_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_update_details' ) );
		add_action( 'admin_post_tcgiant_dismiss_update_notice', array( __CLASS__, 'handle_dismiss' ) );
		add_action( 'admin_post_tcgiant_auto_updates', array( __CLASS__, 'handle_auto_updates' ) );
	}

	/**
	 * This plugin's file, as WordPress names it: tcgiant-sync/tcgiant-sync.php.
	 *
	 * @return string
	 */
	public static function plugin_file() {
		return defined( 'TCGIANT_SYNC_BASENAME' ) ? (string) TCGIANT_SYNC_BASENAME : 'tcgiant-sync/tcgiant-sync.php';
	}

	/**
	 * The version running.
	 *
	 * @return string
	 */
	public static function installed() {
		return defined( 'TCGIANT_SYNC_VERSION' ) ? (string) TCGIANT_SYNC_VERSION : '';
	}

	/**
	 * Whether a text is a version number, as a release's is (3.48.0, 3.48.0-rc1).
	 *
	 * @param mixed $version The text.
	 * @return bool
	 */
	public static function is_version( $version ) {
		return is_string( $version ) && 1 === preg_match( '/^[0-9]+(\.[0-9]+){0,3}([-+.][0-9A-Za-z.]{1,20})?\z/', $version );
	}

	/**
	 * What WordPress already knows of this plugin's updates, from the
	 * update_plugins site transient. No request is made.
	 *
	 * 'available' - a newer version is offered ('version' is it); 'none_newer'
	 * - the plugin is listed and nothing newer is offered, which is all it says:
	 * the update checker's last check may have failed (it then keeps no
	 * update) or come before a release, so it is never "up to date";
	 * 'unknown' - WordPress holds nothing for it (the update checker not
	 * loaded, a transient another plugin emptied), or offers a new_version
	 * that is not a version (never printed; WordPress may still offer it).
	 * 'entry' is the plugin's own entry, as WordPress's auto-updater and
	 * Plugins page read it.
	 *
	 * @return array{state: string, version: string, entry: object|null}
	 */
	public static function known() {
		$have    = self::installed();
		$file    = self::plugin_file();
		$updates = get_site_transient( 'update_plugins' );

		if ( ! is_object( $updates ) ) {
			return array( 'state' => 'unknown', 'version' => $have, 'entry' => null );
		}

		$offered = ( isset( $updates->response ) && is_array( $updates->response ) && isset( $updates->response[ $file ] ) && is_object( $updates->response[ $file ] ) ) ? $updates->response[ $file ] : null;
		if ( null !== $offered ) {
			$new = isset( $offered->new_version ) ? (string) $offered->new_version : '';
			if ( ! self::is_version( $new ) || '' === $have ) {
				return array( 'state' => 'unknown', 'version' => $have, 'entry' => $offered );
			}
			if ( version_compare( $new, $have, '>' ) ) {
				return array( 'state' => 'available', 'version' => $new, 'entry' => $offered );
			}
			// Listed, nothing newer than what runs.
			return array( 'state' => 'none_newer', 'version' => $have, 'entry' => $offered );
		}

		if ( isset( $updates->no_update ) && is_array( $updates->no_update ) && isset( $updates->no_update[ $file ] ) && is_object( $updates->no_update[ $file ] ) ) {
			return array( 'state' => 'none_newer', 'version' => $have, 'entry' => $updates->no_update[ $file ] );
		}

		return array( 'state' => 'unknown', 'version' => $have, 'entry' => null );
	}

	/**
	 * What the release offered needs that this site has not, as WordPress
	 * judges it (is_php_version_compatible(), is_wp_version_compatible(), from
	 * the entry's requires_php and requires): its words, or '' when it can be
	 * installed here. WordPress's Plugins page then shows no update link, and
	 * its automatic updater skips the release; so do Update now and the words
	 * here.
	 *
	 * @param object|null $entry The plugin's entry in update_plugins.
	 * @return string
	 */
	public static function needs( $entry ) {
		$php = ( is_object( $entry ) && isset( $entry->requires_php ) && is_string( $entry->requires_php ) ) ? trim( $entry->requires_php ) : '';
		$wp  = ( is_object( $entry ) && isset( $entry->requires ) && is_string( $entry->requires ) ) ? trim( $entry->requires ) : '';
		if ( '' !== $php && function_exists( 'is_php_version_compatible' ) && ! is_php_version_compatible( $php ) ) {
			/* translators: 1: the PHP version the release needs, 2: this site's */
			return sprintf( __( 'It needs PHP %1$s, and this site runs PHP %2$s, so it cannot be installed here yet.', 'tcgiant-sync' ), $php, PHP_VERSION );
		}
		if ( '' !== $wp && function_exists( 'is_wp_version_compatible' ) && ! is_wp_version_compatible( $wp ) ) {
			/* translators: %s: the WordPress version the release needs */
			return sprintf( __( 'It needs WordPress %s or later, so it cannot be installed here yet.', 'tcgiant-sync' ), $wp );
		}
		return '';
	}

	/**
	 * Whether this user is told of updates at all: WordPress's rule for its own
	 * update nag - on a network, only a user who can update plugins.
	 *
	 * @return bool
	 */
	public static function tells_user() {
		return ! is_multisite() || current_user_can( 'update_plugins' );
	}

	/**
	 * Whether the current screen is one of TCGiant Sync's own pages.
	 *
	 * @return bool
	 */
	public static function on_own_page() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		return $screen && false !== strpos( (string) $screen->id, 'tcgiant' );
	}

	/**
	 * WordPress's own update link for this plugin (update.php?action=upgrade-plugin,
	 * its nonce upgrade-plugin_<file>), in the network admin on a network as
	 * WordPress's own links are. Only for a user who can update plugins.
	 *
	 * @return string
	 */
	public static function update_url() {
		$file = self::plugin_file();
		return wp_nonce_url( network_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $file ) ), 'upgrade-plugin_' . $file );
	}

	/**
	 * Whether What's new opens the plugin details popup the update checker
	 * serves: WordPress's plugin-install.php, which asks for install_plugins.
	 *
	 * @return bool
	 */
	public static function details_in_popup() {
		return current_user_can( 'install_plugins' );
	}

	/**
	 * What's new: the plugin details popup (its changelog section, the release
	 * notes), or the GitHub releases page where the popup cannot open.
	 *
	 * The popup asks the update checker for the plugin's details, as the
	 * Plugins page's "View details" does: that request is made when the link is
	 * clicked, never when the notice is drawn.
	 *
	 * @param object|null $entry The plugin's entry in update_plugins.
	 * @return string
	 */
	public static function details_url( $entry = null ) {
		if ( ! self::details_in_popup() ) {
			return self::RELEASES_URL;
		}
		$slug = ( is_object( $entry ) && isset( $entry->slug ) && is_string( $entry->slug ) && '' !== $entry->slug ) ? $entry->slug : dirname( self::plugin_file() );
		return network_admin_url( 'plugin-install.php?tab=plugin-information&plugin=' . rawurlencode( $slug ) . '&section=changelog&TB_iframe=true&width=600&height=800' );
	}

	/**
	 * Whether this plugin is in WordPress's auto_update_plugins.
	 *
	 * @return bool
	 */
	public static function auto_updates_on() {
		return in_array( self::plugin_file(), (array) get_site_option( self::AUTO_OPTION, array() ), true );
	}

	/**
	 * The automatic-updates switch, as WordPress's Plugins page would offer it
	 * to this user here:
	 *
	 * - '' - not offered: on a network (WordPress offers it in Network Admin,
	 *   Plugins, only), to a user who cannot update plugins, where WordPress
	 *   does not update plugins by itself (before 5.5, or turned off by the
	 *   site: wp_is_auto_update_enabled_for_type( 'plugin' )), or where
	 *   WordPress holds no update entry for the plugin (its Plugins page shows
	 *   no switch then either);
	 * - 'forced-on' / 'forced-off' - the site's own code decides, through
	 *   WordPress's auto_update_plugin filter (WordPress then shows the state,
	 *   with no switch);
	 * - 'on' / 'off' - the switch, as auto_update_plugins holds it.
	 *
	 * @param array|null $known known(), if already read.
	 * @return string
	 */
	public static function switch_state( $known = null ) {
		if ( is_multisite() || ! current_user_can( 'update_plugins' ) ) {
			return '';
		}
		if ( ! function_exists( 'wp_is_auto_update_enabled_for_type' ) || ! wp_is_auto_update_enabled_for_type( 'plugin' ) ) {
			return '';
		}
		$known = is_array( $known ) ? $known : self::known();
		if ( ! is_object( $known['entry'] ) ) {
			return '';
		}

		// WordPress's wp_is_auto_update_forced_for_item( 'plugin', null, $item )
		// (5.6+), which is this filter asked with null.
		$item         = clone $known['entry'];
		$item->plugin = self::plugin_file();
		$forced       = apply_filters( 'auto_update_plugin', null, $item );
		if ( null !== $forced ) {
			return $forced ? 'forced-on' : 'forced-off';
		}

		return self::auto_updates_on() ? 'on' : 'off';
	}

	/**
	 * Add this plugin to WordPress's auto_update_plugins, or take it off, as
	 * the Plugins page's link does: every other entry is left as it is. Logs
	 * one line when it changed, naming where the switch was pressed.
	 *
	 * @param bool   $on    Turn automatic updates on.
	 * @param string $where 'notice' (the update notice) or 'settings'.
	 * @return bool Whether the option changed.
	 */
	public static function set_auto_updates( $on, $where = 'settings' ) {
		$file = self::plugin_file();
		$list = array_values( array_filter( (array) get_site_option( self::AUTO_OPTION, array() ), 'is_string' ) );
		$has  = in_array( $file, $list, true );

		if ( (bool) $on === $has ) {
			return false;
		}

		if ( $on ) {
			$list[] = $file;
		} else {
			$list = array_values( array_diff( $list, array( $file ) ) );
		}
		update_site_option( self::AUTO_OPTION, array_values( array_unique( $list ) ) );

		if ( class_exists( 'TCGiant_Sync_Logger' ) ) {
			$from = 'notice' === $where ? 'the update notice' : 'TCGiant Sync\'s Settings';
			TCGiant_Sync_Logger::log(
				$on
					? sprintf( 'Automatic updates of TCGiant Sync turned on, from %s (WordPress\'s auto_update_plugins): WordPress installs each new release by itself, within about 12 hours of it.', $from )
					: sprintf( 'Automatic updates of TCGiant Sync turned off, from %s (WordPress\'s auto_update_plugins).', $from )
			);
		}
		return true;
	}

	/**
	 * The notice, on TCGiant Sync's own pages, when WordPress knows a newer
	 * version and this user has not hidden it for that version.
	 */
	public static function update_notice() {
		if ( ! self::on_own_page() || ! current_user_can( 'manage_options' ) || ! self::tells_user() ) {
			return;
		}

		$known = self::known();
		if ( 'available' !== $known['state'] ) {
			return;
		}

		$new    = $known['version'];
		$hidden = get_user_meta( get_current_user_id(), self::DISMISSED_META, true );
		if ( is_string( $hidden ) && self::is_version( $hidden ) && ! version_compare( $new, $hidden, '>' ) ) {
			return;
		}

		$needs      = self::needs( $known['entry'] );
		$can_update = current_user_can( 'update_plugins' ) && '' === $needs;
		$switch     = self::switch_state( $known );
		$dismiss    = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_FORM . '&version=' . rawurlencode( $new ) ), self::DISMISS_FORM );
		?>
		<div class="notice notice-info tcgiant-update-notice">
			<p>
				<strong>
					<?php
					printf(
						/* translators: 1: the newer version, e.g. 3.48.0, 2: the version running */
						esc_html__( 'TCGiant Sync %1$s is out. You\'re on %2$s.', 'tcgiant-sync' ),
						esc_html( $new ),
						esc_html( self::installed() )
					);
					?>
				</strong>
				<?php if ( '' !== $needs ) : ?>
					<?php echo esc_html( $needs ); ?>
				<?php elseif ( ! $can_update ) : ?>
					<?php esc_html_e( 'Ask whoever looks after this site\'s plugins to update it.', 'tcgiant-sync' ); ?>
				<?php elseif ( 'on' === $switch || 'forced-on' === $switch ) : ?>
					<?php esc_html_e( 'Automatic updates are on, so WordPress will install it by itself, within about 12 hours.', 'tcgiant-sync' ); ?>
				<?php endif; ?>
			</p>
			<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:0 0 10px;">
				<?php if ( $can_update ) : ?>
					<a href="<?php echo esc_url( self::update_url() ); ?>" class="button button-primary"><?php esc_html_e( 'Update now', 'tcgiant-sync' ); ?></a>
				<?php endif; ?>
				<?php self::details_link( $known['entry'], $new, 'button' ); ?>
				<?php if ( 'off' === $switch ) : ?>
					<?php self::switch_form( true, 'button', 'notice' ); ?>
				<?php endif; ?>
				<a href="<?php echo esc_url( $dismiss ); ?>"><?php esc_html_e( 'Hide until the next version', 'tcgiant-sync' ); ?></a>
			</div>
			<?php if ( 'off' === $switch ) : ?>
				<p class="description" style="margin-top:0;"><?php echo esc_html( '' === $needs ? self::notice_switch_words( $new ) : self::switch_words() ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * What automatic updates do, in the switch's words.
	 *
	 * @return string
	 */
	public static function switch_words() {
		return __( 'With automatic updates on, WordPress installs each new TCGiant Sync release by itself as it comes out, as it does for any plugin you turn them on for. You can turn them off again here, in TCGiant Sync\'s Settings, or on the Plugins page.', 'tcgiant-sync' );
	}

	/**
	 * The switch's words in the notice, where a release is already out: that
	 * one is installed at WordPress's next automatic update run, within about
	 * 12 hours, and each later one as it comes out.
	 *
	 * @param string $version The release out.
	 * @return string
	 */
	public static function notice_switch_words( $version ) {
		/* translators: %s: the release out, e.g. 3.48.0 */
		return sprintf( __( 'With automatic updates on, WordPress installs %s by itself within about 12 hours, and each later TCGiant Sync release as it comes out. You can turn them off again here, in TCGiant Sync\'s Settings, or on the Plugins page.', 'tcgiant-sync' ), $version );
	}

	/**
	 * The What's new link.
	 *
	 * @param object|null $entry   The plugin's entry in update_plugins.
	 * @param string      $version The version it is about.
	 * @param string      $class   Extra class.
	 */
	private static function details_link( $entry, $version, $class ) {
		if ( self::details_in_popup() ) {
			?>
			<a href="<?php echo esc_url( self::details_url( $entry ) ); ?>" class="thickbox open-plugin-details-modal <?php echo esc_attr( $class ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: a version, e.g. 3.48.0 */ __( 'What\'s new in TCGiant Sync %s', 'tcgiant-sync' ), $version ) ); ?>"><?php esc_html_e( 'What\'s new', 'tcgiant-sync' ); ?></a>
			<?php
			return;
		}
		?>
		<a href="<?php echo esc_url( self::RELEASES_URL ); ?>" class="<?php echo esc_attr( $class ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'What\'s new', 'tcgiant-sync' ); ?></a>
		<?php
	}

	/**
	 * The switch's form: one button, posted to admin-post.php with its nonce.
	 *
	 * @param bool   $on    Whether the button turns them on.
	 * @param string $class The button's class.
	 * @param string $where 'notice' or 'settings', for the log line.
	 */
	private static function switch_form( $on, $class, $where = 'settings' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0;display:inline;">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SWITCH_FORM ); ?>">
			<input type="hidden" name="state" value="<?php echo esc_attr( $on ? 'on' : 'off' ); ?>">
			<input type="hidden" name="from" value="<?php echo esc_attr( 'notice' === $where ? 'notice' : 'settings' ); ?>">
			<?php wp_nonce_field( self::SWITCH_FORM ); ?>
			<button type="submit" class="<?php echo esc_attr( $class ); ?>"><?php echo $on ? esc_html__( 'Turn on automatic updates', 'tcgiant-sync' ) : esc_html__( 'Turn off automatic updates', 'tcgiant-sync' ); ?></button>
		</form>
		<?php
	}

	/**
	 * Settings: the plugin's version, any newer one, and the switch.
	 */
	public static function render_settings_card() {
		$known  = self::known();
		$tell   = self::tells_user();
		$switch = self::switch_state( $known );
		$needs  = 'available' === $known['state'] ? self::needs( $known['entry'] ) : '';
		?>
		<div class="tc-card" id="tc-plugin-updates" style="margin-bottom:20px;">
			<h2><span class="dashicons dashicons-update"></span> <?php esc_html_e( 'Plugin updates', 'tcgiant-sync' ); ?></h2>
			<p>
				<?php if ( $tell && 'available' === $known['state'] ) : ?>
					<strong>
						<?php
						printf(
							/* translators: 1: the newer version, e.g. 3.48.0, 2: the version running */
							esc_html__( 'TCGiant Sync %1$s is out. You\'re on %2$s.', 'tcgiant-sync' ),
							esc_html( $known['version'] ),
							esc_html( self::installed() )
						);
						?>
					</strong>
					<?php echo esc_html( $needs ); ?>
				<?php elseif ( $tell && 'none_newer' === $known['state'] ) : ?>
					<?php
					printf(
						/* translators: %s: the version running, e.g. 3.47.0 */
						esc_html__( 'Plugin version: %s. No newer version known (WordPress checks about twice a day).', 'tcgiant-sync' ),
						esc_html( self::installed() )
					);
					?>
				<?php else : ?>
					<?php
					printf(
						/* translators: %s: the version running, e.g. 3.47.0 */
						esc_html__( 'Plugin version: %s.', 'tcgiant-sync' ),
						esc_html( self::installed() )
					);
					?>
				<?php endif; ?>
			</p>
			<?php if ( $tell && 'available' === $known['state'] ) : ?>
				<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:0 0 10px;">
					<?php if ( current_user_can( 'update_plugins' ) && '' === $needs ) : ?>
						<a href="<?php echo esc_url( self::update_url() ); ?>" class="tc-button"><?php esc_html_e( 'Update now', 'tcgiant-sync' ); ?></a>
					<?php endif; ?>
					<?php self::details_link( $known['entry'], $known['version'], 'tc-button secondary' ); ?>
				</div>
			<?php endif; ?>
			<p style="margin-bottom:6px;">
				<strong><?php esc_html_e( 'Automatic updates:', 'tcgiant-sync' ); ?></strong>
				<?php
				if ( 'on' === $switch ) {
					esc_html_e( 'On. WordPress installs each new release by itself as it comes out.', 'tcgiant-sync' );
				} elseif ( 'off' === $switch ) {
					esc_html_e( 'Off. Each new release waits for you to update it.', 'tcgiant-sync' );
				} elseif ( 'forced-on' === $switch ) {
					esc_html_e( 'On, set by this site\'s own code (WordPress\'s auto_update_plugin filter), so it cannot be changed here.', 'tcgiant-sync' );
				} elseif ( 'forced-off' === $switch ) {
					esc_html_e( 'Off, set by this site\'s own code (WordPress\'s auto_update_plugin filter), so it cannot be changed here.', 'tcgiant-sync' );
				} elseif ( is_multisite() ) {
					esc_html_e( 'On a network, they are set in Network Admin, Plugins.', 'tcgiant-sync' );
				} elseif ( ! current_user_can( 'update_plugins' ) ) {
					esc_html_e( 'Only someone who can update plugins can set them.', 'tcgiant-sync' );
				} else {
					esc_html_e( 'Not offered on this site: WordPress does not update plugins by itself here.', 'tcgiant-sync' );
				}
				?>
			</p>
			<?php if ( 'on' === $switch || 'off' === $switch ) : ?>
				<?php self::switch_form( 'off' === $switch, 'on' === $switch ? 'tc-button secondary' : 'tc-button' ); ?>
				<p class="tc-hint" style="margin-top:6px;"><?php echo esc_html( self::switch_words() ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The dashboard's health line: "Plugin version: 3.47.0, no newer version
	 * known", or "3.47.0, 3.48.0 available". Only the version for a user
	 * WordPress would not tell, or where it holds nothing.
	 *
	 * @return array{label: string, status: string, text: string}
	 */
	public static function health_row() {
		$have  = self::installed();
		$known = self::tells_user() ? self::known() : array( 'state' => 'unknown', 'version' => $have, 'entry' => null );

		if ( 'available' === $known['state'] ) {
			return array(
				'label'  => __( 'Plugin version', 'tcgiant-sync' ),
				'status' => 'warning',
				/* translators: 1: the version running, e.g. 3.47.0, 2: the newer version */
				'text'   => sprintf( __( '%1$s, %2$s available', 'tcgiant-sync' ), $have, $known['version'] ),
			);
		}

		return array(
			'label'  => __( 'Plugin version', 'tcgiant-sync' ),
			'status' => 'active',
			/* translators: %s: the version running, e.g. 3.47.0 */
			'text'   => 'none_newer' === $known['state'] ? sprintf( __( '%s, no newer version known', 'tcgiant-sync' ), $have ) : $have,
		);
	}

	/**
	 * The popup's scripts (WordPress's thickbox and plugin-install), on
	 * TCGiant Sync's own pages, only when the notice or Settings can link to it.
	 *
	 * @param string $hook_suffix The admin page.
	 */
	public static function enqueue_update_details( $hook_suffix ) {
		if ( false === strpos( (string) $hook_suffix, 'tcgiant' ) || ! current_user_can( 'manage_options' ) || ! self::tells_user() || ! self::details_in_popup() ) {
			return;
		}
		$known = self::known();
		if ( 'available' !== $known['state'] ) {
			return;
		}
		add_thickbox();
		wp_enqueue_script( 'plugin-install' );
	}

	/**
	 * The notice's "Hide until the next version": for this user, this version.
	 */
	public static function handle_dismiss() {
		check_admin_referer( self::DISMISS_FORM );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'tcgiant-sync' ), '', array( 'response' => 403 ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked above.
		$version = isset( $_GET['version'] ) ? sanitize_text_field( wp_unslash( $_GET['version'] ) ) : '';
		if ( self::is_version( $version ) ) {
			update_user_meta( get_current_user_id(), self::DISMISSED_META, $version );
		}

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=tcgiant-sync' ) );
		exit;
	}

	/**
	 * The switch's form: on or off, where WordPress would offer the switch.
	 */
	public static function handle_auto_updates() {
		check_admin_referer( self::SWITCH_FORM );
		$state = self::switch_state();
		if ( 'on' !== $state && 'off' !== $state ) {
			wp_die( esc_html__( 'Automatic updates of TCGiant Sync cannot be set here.', 'tcgiant-sync' ), '', array( 'response' => 403 ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
		$on = isset( $_POST['state'] ) && 'on' === sanitize_key( wp_unslash( $_POST['state'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
		$where = isset( $_POST['from'] ) && 'notice' === sanitize_key( wp_unslash( $_POST['from'] ) ) ? 'notice' : 'settings';
		self::set_auto_updates( $on, $where );

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=tcgiant-settings' ) );
		exit;
	}
}
