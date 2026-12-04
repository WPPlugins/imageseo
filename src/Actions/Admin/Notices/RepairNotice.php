<?php

namespace ImageSeoWP\Actions\Admin\Notices;

use ImageSeoWP\Actions\SerializedRepair;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells site admins what the one-time repair found (see SerializedRepair),
 * once it has finished, and only if it repaired something or found something
 * it could not repair. Dismissible; the list stays available.
 */
class RepairNotice {

	const DISMISSED = 'imageseo_repair_notice_dismissed';
	const NONCE     = 'imageseo_dismiss_repair_notice';
	const PAGE      = 'imageseo-repair-log';

	public function hooks() {
		add_action( 'admin_notices', array( $this, 'maybeRender' ) );
		add_action( 'admin_post_imageseo_dismiss_repair_notice', array( $this, 'dismiss' ) );
		add_action( 'admin_menu', array( $this, 'registerPage' ) );
		add_action( 'admin_post_imageseo_restore_repaired_row', array( $this, 'restoreRow' ) );
	}

	private function counts() {
		$state = get_option( SerializedRepair::STATE );
		if ( ! is_array( $state ) || 'done' !== ( $state['status'] ?? '' ) ) {
			return null;
		}
		// Exact counts are in the state; the list may be capped.
		$found = (int) ( $state['repaired'] ?? 0 );
		$count = 'count' === ( $state['mode'] ?? 'repair' );
		return array(
			'repaired'     => $count ? 0 : $found,
			'would-repair' => $count ? $found : 0,
			'unproven'     => (int) ( $state['unproven'] ?? 0 ) + (int) ( $state['skipped'] ?? 0 ) + (int) ( $state['too_large'] ?? 0 ),
		);
	}

	public function maybeRender() {
		if ( ! current_user_can( 'manage_options' ) || get_option( self::DISMISSED ) ) {
			return;
		}
		$counts = $this->counts();
		if ( ! $counts || ! array_sum( $counts ) ) {
			return;
		}

		$listUrl    = admin_url( 'admin.php?page=' . self::PAGE );
		$dismissUrl = wp_nonce_url( admin_url( 'admin-post.php?action=imageseo_dismiss_repair_notice' ), self::NONCE );

		$lines = array();
		$lines[] = __( 'Earlier versions of ImageSEO could make some data saved by other plugins (for example galleries or page layouts) unreadable when an image was renamed. After this update, ImageSEO checked your site once.', 'imageseo' );
		if ( $counts['repaired'] ) {
			/* translators: %d: number of repaired items */
			$lines[] = sprintf( _n( 'It repaired %d item. A backup of it is kept.', 'It repaired %d items. A backup of each is kept.', $counts['repaired'], 'imageseo' ), $counts['repaired'] );
		}
		if ( $counts['would-repair'] ) {
			/* translators: %d: number of items */
			$lines[] = sprintf( _n( 'It found %d item it can repair. Repair is switched off on this site, so nothing was changed.', 'It found %d items it can repair. Repair is switched off on this site, so nothing was changed.', $counts['would-repair'], 'imageseo' ), $counts['would-repair'] );
		}
		if ( $counts['unproven'] ) {
			/* translators: %d: number of items */
			$lines[] = sprintf( _n( '%d item could not be repaired safely and was left as it was.', '%d items could not be repaired safely and were left as they were.', $counts['unproven'], 'imageseo' ), $counts['unproven'] );
		}

		echo '<div class="notice notice-warning"><p><strong>ImageSEO</strong></p>';
		foreach ( $lines as $line ) {
			echo '<p>' . esc_html( $line ) . '</p>';
		}
		echo '<p><a class="button button-primary" href="' . esc_url( $listUrl ) . '">' . esc_html__( 'See the list', 'imageseo' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( $dismissUrl ) . '">' . esc_html__( 'Dismiss', 'imageseo' ) . '</a></p></div>';
	}

	public function dismiss() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'imageseo' ) );
		}
		check_admin_referer( self::NONCE );
		update_option( self::DISMISSED, 1, false );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	public function registerPage() {
		// Not in the menu; reached from the notice.
		add_submenu_page( 'options.php', __( 'ImageSEO repair list', 'imageseo' ), '', 'manage_options', self::PAGE, array( $this, 'renderPage' ) );
	}

	public function renderPage() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$labels = array(
			'repaired'          => __( 'Repaired (backup kept)', 'imageseo' ),
			'would-repair'      => __( 'Can be repaired (repair is off)', 'imageseo' ),
			'unproven'          => __( 'Left as it was', 'imageseo' ),
			'no-backup-skipped' => __( 'Left as it was (backup could not be saved)', 'imageseo' ),
			'restored'          => __( 'Restored to the value before the repair', 'imageseo' ),
		);
		$messages = array(
			'restored' => __( 'Restored. The item now holds the value it had before the repair.', 'imageseo' ),
			'changed'  => __( 'Not restored: this item has changed since the repair, so restoring it would undo those changes.', 'imageseo' ),
			'missing'  => __( 'Not restored: this item or its backup no longer exists.', 'imageseo' ),
			'already'  => __( 'This item was already restored. Nothing was changed.', 'imageseo' ),
			'failed'   => __( 'Not restored: the database did not accept the change. Please try again.', 'imageseo' ),
		);
		$done = isset( $_GET['imageseo_restore'] ) ? sanitize_key( wp_unslash( $_GET['imageseo_restore'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		echo '<div class="wrap"><h1>' . esc_html__( 'ImageSEO repair list', 'imageseo' ) . '</h1>';
		if ( isset( $messages[ $done ] ) ) {
			echo '<div class="notice ' . ( 'restored' === $done ? 'notice-success' : 'notice-warning' ) . '"><p>' . esc_html( $messages[ $done ] ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Items that ImageSEO found unreadable after earlier versions renamed an image. "Where" is the post and the name of the saved field.', 'imageseo' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'When', 'imageseo' ) . '</th><th>' . esc_html__( 'Result', 'imageseo' ) . '</th><th>' . esc_html__( 'Where', 'imageseo' ) . '</th><th>' . esc_html__( 'Image names involved', 'imageseo' ) . '</th><th></th></tr></thead><tbody>';
		$log = (array) get_option( SerializedRepair::LOG, array() );
		if ( ! $log ) {
			echo '<tr><td colspan="5">' . esc_html__( 'Nothing found.', 'imageseo' ) . '</td></tr>';
		}
		foreach ( $log as $entry ) {
			$postId = (int) ( $entry['post_id'] ?? 0 );
			$where  = $postId ? sprintf( '<a href="%s">%s</a>', esc_url( get_edit_post_link( $postId ) ?: '#' ), esc_html( get_the_title( $postId ) ?: '#' . $postId ) ) : '';
			$where .= ' <code>' . esc_html( ( 'posts' === ( $entry['table'] ?? '' ) ? 'post_content' : (string) ( $entry['label'] ?? '' ) ) ) . '</code>';
			$names  = array_map( 'basename', (array) ( $entry['names'] ?? array() ) );
			$action = '';
			if ( 'repaired' === ( $entry['result'] ?? '' ) ) {
				$table  = (string) ( $entry['table'] ?? '' );
				$rowId  = (int) ( $entry['id'] ?? 0 );
				$url    = wp_nonce_url( admin_url( 'admin-post.php?action=imageseo_restore_repaired_row&table=' . rawurlencode( $table ) . '&id=' . $rowId ), 'imageseo_restore_' . $table . '_' . $rowId );
				$action = '<a href="' . esc_url( $url ) . '" onclick="return confirm(\'' . esc_js( __( 'Put back the value this item had before the repair? It was unreadable then.', 'imageseo' ) ) . '\');">' . esc_html__( 'Restore', 'imageseo' ) . '</a>';
			}
			echo '<tr><td>' . esc_html( wp_date( 'Y-m-d H:i', (int) ( $entry['time'] ?? 0 ) ) ) . '</td><td>' . esc_html( $labels[ $entry['result'] ?? '' ] ?? (string) ( $entry['result'] ?? '' ) ) . '</td><td>' . $where . '</td><td>' . esc_html( implode( ', ', $names ) ) . '</td><td>' . $action . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $where is escaped above.
		}
		echo '</tbody></table></div>';
	}

	public function restoreRow() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'imageseo' ) );
		}
		$table = isset( $_GET['table'] ) ? sanitize_key( wp_unslash( $_GET['table'] ) ) : '';
		$rowId = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'imageseo_restore_' . $table . '_' . $rowId );

		$result = SerializedRepair::restore( $table, $rowId );
		wp_safe_redirect( add_query_arg( 'imageseo_restore', $result, admin_url( 'admin.php?page=' . self::PAGE ) ) );
		exit;
	}
}
