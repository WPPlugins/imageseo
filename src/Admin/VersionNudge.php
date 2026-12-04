<?php

namespace ImageSeoWP\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps installs from rotting on old versions — the pattern behind the worst
 * support cases (a paying customer sat on 3.2.4 through six fix releases and
 * escalated five times for bugs that were long fixed):
 *  - a red "update now" notice on the ImageSEO screens (where users actually
 *    look when something fails — not the Plugins page they never visit);
 *  - a one-time consent nudge to enable WordPress's native per-plugin
 *    auto-updates for ImageSEO.
 */
class VersionNudge {

	const PLUGIN_FILE  = 'imageseo/imageseo.php';
	const DISMISS_META = 'imageseo_autoupdate_nudge_dismissed';

	private static $instance;

	public static function get_instance(): VersionNudge {
		if ( ! isset( self::$instance ) ) {
			self::$instance = new VersionNudge();
		}

		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_notices', array( $this, 'maybe_show_notices' ) );
		add_action( 'admin_post_imageseo_enable_autoupdate', array( $this, 'enable_autoupdate' ) );
		add_action( 'admin_post_imageseo_dismiss_autoupdate_nudge', array( $this, 'dismiss_nudge' ) );
	}

	/**
	 * The newer version wp.org offers for this plugin, if any. Uses the
	 * update data WordPress core already fetched — no extra HTTP request.
	 *
	 * @return string|null
	 */
	public static function available_update() {
		$transient = get_site_transient( 'update_plugins' );
		if ( isset( $transient->response[ self::PLUGIN_FILE ]->new_version ) ) {
			return (string) $transient->response[ self::PLUGIN_FILE ]->new_version;
		}

		return null;
	}

	private function is_imageseo_screen(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check
		return isset( $_GET['page'] ) && 0 === strpos( sanitize_key( wp_unslash( $_GET['page'] ) ), 'imageseo' );
	}

	public function maybe_show_notices() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}

		// The update notice shows on EVERY admin screen, the way WordPress itself
		// announces core updates. Restricting it to the ImageSEO screens meant a
		// customer who never opens them never found out they were running a version
		// that cannot work — one paying site sat on 3.2.1 for five months calling an
		// API host that had been retired, and never saw a word about it.
		//
		// There is deliberately no "dismiss" here: the only way to clear this notice
		// is to update, which is the entire point. It disappears by itself the moment
		// there is nothing to update to.
		$new = self::available_update();
		if ( $new ) {
			$update_url = wp_nonce_url(
				self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . self::PLUGIN_FILE ),
				'upgrade-plugin_' . self::PLUGIN_FILE
			);
			echo '<div class="notice notice-error"><p><strong>'
				. sprintf(
					/* translators: 1: newest version, 2: installed version */
					esc_html__( 'ImageSEO %1$s is available — you are running %2$s. Most generation problems are fixed by updating.', 'imageseo' ),
					esc_html( $new ),
					esc_html( IMAGESEO_VERSION )
				)
				. '</strong> <a class="button button-primary" href="' . esc_url( $update_url ) . '">'
				. esc_html__( 'Update now', 'imageseo' ) . '</a></p></div>';
		}

		// The auto-update CONSENT ask stays on the ImageSEO screens. Unlike the
		// notice above it is a one-time question rather than a fault report, and
		// asking it on every admin page in the site would just be nagging.
		if ( ! $this->is_imageseo_screen() ) {
			return;
		}

		$auto = (array) get_site_option( 'auto_update_plugins', array() );
		if ( ! in_array( self::PLUGIN_FILE, $auto, true ) && ! get_user_meta( get_current_user_id(), self::DISMISS_META, true ) ) {
			$enable  = wp_nonce_url( admin_url( 'admin-post.php?action=imageseo_enable_autoupdate' ), 'imageseo_enable_autoupdate' );
			$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=imageseo_dismiss_autoupdate_nudge' ), 'imageseo_dismiss_autoupdate_nudge' );
			echo '<div class="notice notice-info"><p>'
				. esc_html__( 'Keep ImageSEO updated automatically? Updates regularly ship fixes for generation problems.', 'imageseo' )
				. ' <a class="button" href="' . esc_url( $enable ) . '">' . esc_html__( 'Enable auto-updates', 'imageseo' ) . '</a> '
				. '<a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'imageseo' ) . '</a></p></div>';
		}
	}

	public function enable_autoupdate() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'imageseo' ) );
		}
		check_admin_referer( 'imageseo_enable_autoupdate' );

		$auto = (array) get_site_option( 'auto_update_plugins', array() );
		if ( ! in_array( self::PLUGIN_FILE, $auto, true ) ) {
			$auto[] = self::PLUGIN_FILE;
			update_site_option( 'auto_update_plugins', $auto );
		}

		$this->redirect_back();
	}

	public function dismiss_nudge() {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'imageseo' ) );
		}
		check_admin_referer( 'imageseo_dismiss_autoupdate_nudge' );

		update_user_meta( get_current_user_id(), self::DISMISS_META, 1 );
		$this->redirect_back();
	}

	private function redirect_back() {
		$referer = wp_get_referer();
		wp_safe_redirect( $referer ? $referer : admin_url( 'admin.php?page=imageseo-settings' ) );
		exit;
	}
}
