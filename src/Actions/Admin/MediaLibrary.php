<?php

namespace ImageSeoWP\Actions\Admin;

use ImageSeoWP\Helpers\AttachmentMeta;
use ImageSeoWP\Processes\OnUploadImage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MediaLibrary {

	public object $optionService;
	public object $reportImageService;
	public object $generateFilename;
	public object $altService;

	public function __construct() {
		$this->optionService      = imageseo_get_service( 'Option' );
		$this->reportImageService = imageseo_get_service( 'ReportImage' );
		$this->generateFilename   = imageseo_get_service( 'GenerateFilename' );
		$this->altService         = imageseo_get_service( 'Alt' );
	}

	public function hooks() {
		if ( ! imageseo_allowed() ) {
			return;
		}

		add_filter( 'manage_media_columns', array( $this, 'manageMediaColumns' ) );
		add_action( 'manage_media_custom_column', array( $this, 'manageMediaCustomColumn' ), 10, 2 );

		add_action( 'wp_ajax_imageseo_media_alt_update', array( $this, 'ajaxAltUpdate' ) );

		add_filter( 'wp_generate_attachment_metadata', array( $this, 'createProcessOnUpload' ), 10, 3 );
		add_action( 'imageseo_upload_fallback', array( $this, 'processUnfinishedUpload' ) );
		add_action( 'delete_attachment', array( $this, 'updateDeleteCount' ), 100 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
	}

	public function muteOnUpload() {
		remove_filter( 'wp_generate_attachment_metadata', array( $this, 'createProcessOnUpload' ), 10 );
	}

	/**
	 * True while WordPress is saving the first request of a browser-processed
	 * upload (client-side media processing, WP 7.1+). Core asks the server to
	 * create no sub-sizes for it: the thumbnails and the final file arrive in
	 * later requests, ending with the finalize request.
	 */
	private function isFirstPassOfBrowserUpload( $context ) {
		return 'create' === $context
			&& defined( 'REST_REQUEST' ) && REST_REQUEST
			&& 100 === has_filter( 'intermediate_image_sizes_advanced', '__return_empty_array' );
	}

	/**
	 * Send the request only after WordPress has saved this attachment's
	 * metadata, which it does after the filter returns. Sent from inside the
	 * filter, a fast API reply could rename the file before that save, which
	 * then wrote the old file name back. If the metadata does not change (so no
	 * save hook fires), the request is sent when this PHP request ends.
	 */
	private function dispatchAfterMetadataIsSaved( $attachmentId, array $payload, $lock ) {
		$sent = false;
		$send = function () use ( &$sent, $attachmentId, $payload, $lock ) {
			if ( $sent ) {
				return;
			}
			$sent = true;

			$asyncRequest = OnUploadImage::getInstance();
			$asyncRequest->data( $payload );

			// The dispatch is non-blocking, so this only sees transport
			// failures (refused connection, DNS, cURL), such as a blocked
			// loopback. Try once more, and if it still cannot be sent, let a
			// later pass retry.
			$dispatched = $asyncRequest->dispatch();
			if ( is_wp_error( $dispatched ) ) {
				$dispatched = $asyncRequest->dispatch();
			}
			if ( is_wp_error( $dispatched ) ) {
				delete_transient( $lock );
				delete_post_meta( $attachmentId, '_imageseo_upload_dispatched' );
			}
		};

		$afterSave = function ( $metaId, $objectId, $metaKey ) use ( $send, $attachmentId ) {
			if ( (int) $objectId === $attachmentId && '_wp_attachment_metadata' === $metaKey ) {
				$send();
			}
		};

		add_action( 'added_post_meta', $afterSave, 10, 3 );
		add_action( 'updated_post_meta', $afterSave, 10, 3 );
		add_action( 'shutdown', $send );
	}

	/** Runs if a browser upload never reached finalize (tab closed, network lost). */
	/**
	 * Runs if a browser upload never reached finalize (tab closed, network
	 * lost), and 30 minutes after each dispatch: if no result arrived (the
	 * background request was refused, for example with 401 or 500), send it
	 * once more. At most two retries per image.
	 */
	public function processUnfinishedUpload( $attachmentId ) {
		if ( get_post_meta( $attachmentId, AttachmentMeta::REPORT, true ) || ! get_post( $attachmentId ) ) {
			return;
		}
		$attempts = (int) get_post_meta( $attachmentId, '_imageseo_upload_retries', true );
		if ( $attempts >= 2 ) {
			return;
		}
		update_post_meta( $attachmentId, '_imageseo_upload_retries', $attempts + 1 );
		delete_post_meta( $attachmentId, '_imageseo_upload_dispatched' );
		delete_transient( 'imageseo_upload_processed_' . (int) $attachmentId );
		$this->createProcessOnUpload( wp_get_attachment_metadata( $attachmentId ), $attachmentId, 'update' );
	}

	public function createProcessOnUpload( $metadata, $attachmentId, $context = 'create' ) {
		if ( ! wp_attachment_is_image( $attachmentId ) ) {
			return $metadata;
		}

		// Browser-processed upload: do nothing yet. Renaming now is undone,
		// because core saves its own copy of the metadata after this filter and
		// again at finalize. The finalize request calls this filter with
		// 'update' once every file exists.
		if ( $this->isFirstPassOfBrowserUpload( $context ) ) {
			if ( ! wp_next_scheduled( 'imageseo_upload_fallback', array( (int) $attachmentId ) ) ) {
				// Long enough that a slow or large browser upload has finished.
				wp_schedule_single_event( time() + 2 * HOUR_IN_SECONDS, 'imageseo_upload_fallback', array( (int) $attachmentId ) );
			}
			return $metadata;
		}
		wp_clear_scheduled_hook( 'imageseo_upload_fallback', array( (int) $attachmentId ) );

		// One billable generation per upload, however late a second pass comes
		// (a slow finalize, a retried finalize, regenerated thumbnails).
		if ( get_post_meta( $attachmentId, '_imageseo_upload_dispatched', true ) || get_post_meta( $attachmentId, AttachmentMeta::REPORT, true ) ) {
			return $metadata;
		}

		// Idempotency guard for a single upload.
		//
		// WordPress can call wp_generate_attachment_metadata more than once for
		// one uploaded image: today when a large image's sub-sizes are deferred
		// (a second 'update' pass), and — on by default — for every upload under
		// WordPress 7.1 client-side media processing ('create', then 'update'
		// after the finalize endpoint). Each call otherwise dispatches another
		// billable generation, so one upload was charged twice (confirmed in
		// production: same attachment, two single-image API calls ~1s apart).
		//
		// A short-lived per-attachment lock makes us act on only the FIRST call.
		// It can suppress a duplicate but never a first attempt: a brand-new
		// attachment has no lock so it always processes, and if the transient
		// store were unavailable the behaviour falls back to exactly the
		// previous one. The lock is taken before dispatching (so a duplicate is
		// stopped even if the dispatch is slow) and released again below when
		// the dispatch could not be sent at all, so a blocked loopback keeps the
		// second pass working as a retry instead of silently losing the alt text.
		$imageseoUploadLock = 'imageseo_upload_processed_' . (int) $attachmentId;
		if ( get_transient( $imageseoUploadLock ) ) {
			return $metadata;
		}
		set_transient( $imageseoUploadLock, 1, 3 * MINUTE_IN_SECONDS );

		$activeAltOnUpload     = $this->optionService->getOption( 'activeAltWriteUpload' );
		$activeRenameOnUpload  = $this->optionService->getOption( 'activeRenameWriteUpload' );
		$activeOptimizeTitle   = $this->optionService->getOption( 'activeOptimizeTitle' );
		$activeOptimizeCaption = $this->optionService->getOption( 'activeOptimizeCaption' );

		$total = get_option( 'imageseo_get_total_images' );
		if ( $total ) {
			update_option( 'imageseo_get_total_images', (int) $total + 1, false );
		}

		if ( ! $activeAltOnUpload ) {
			$total = get_option( 'imageseo_get_number_image_non_optimize_alt' );
			if ( $total ) {
				update_option( 'imageseo_get_number_image_non_optimize_alt', (int) $total + 1, false );
			}
		}

		if ( ! $activeAltOnUpload && ! $activeRenameOnUpload ) {
			return $metadata;
		}

		update_post_meta( $attachmentId, '_imageseo_upload_dispatched', time() );
		if ( ! wp_next_scheduled( 'imageseo_upload_fallback', array( (int) $attachmentId ) ) ) {
			wp_schedule_single_event( time() + 30 * MINUTE_IN_SECONDS, 'imageseo_upload_fallback', array( (int) $attachmentId ) );
		}

		$this->dispatchAfterMetadataIsSaved(
			(int) $attachmentId,
			array(
				'attachmentId'            => $attachmentId,
				'activeAltWriteUpload'    => $activeAltOnUpload,
				'activeRenameWriteUpload' => $activeRenameOnUpload,
				'activeOptimizeTitle'     => $activeOptimizeTitle,
				'activeOptimizeCaption'   => $activeOptimizeCaption,
			),
			$imageseoUploadLock
		);

		return $metadata;
	}

	/**
	 * @param int $attachmentId
	 */
	public function updateDeleteCount( int $attachmentId ) {
		if ( ! wp_attachment_is_image( $attachmentId ) ) {
			return;
		}

		$alt = $this->altService->getAlt( $attachmentId );

		$total = get_option( 'imageseo_get_number_image_non_optimize_alt' );
		if ( $total ) {
			update_option( 'imageseo_get_number_image_non_optimize_alt', (int) $total - 1, false );
		}

		$total = get_option( 'imageseo_get_total_images' );
		if ( $total ) {
			update_option( 'imageseo_get_total_images', (int) $total - 1, false );
		}
	}

	public function ajaxAltUpdate() {
		check_ajax_referer( 'imageseo_upload_nonce', '_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array(
					'code' => 'not_authorized',
				)
			);
			exit;
		}

		$postId = absint( $_POST['post_id'] );
		$alt    = wp_strip_all_tags( $_POST['alt'] );

		imageseo_get_service( 'Alt' )->updateAlt( $postId, $alt );
	}

	/**
	 * Activate array.
	 */
	public function manageMediaColumns( $columns ) {
		$columns['imageseo_alt']      = __( 'Alt (imageseo)', 'imageseo' );
		$columns['imageseo_filename'] = __( 'Filename (imageseo)', 'imageseo' );

		return $columns;
	}

	protected function renderAlt( $attachmentId ) {
		$alt = wp_strip_all_tags( $this->altService->getAlt( $attachmentId ) ); ?>
		<div class="media-column-imageseo-alt" data-id="<?php echo absint( $attachmentId ); ?>">
			<?php
			printf(
				'<script>
				var mediaColumnImageSeoAlt%d = {"alt":"%s"}
				</script>',
				absint( $attachmentId ),
				esc_js( $alt )
			);
			?>
		</div>
		<?php
	}

	public function renderFilename( $attachmentId ) {
		$filename = $this->generateFilename->getFilenameByAttachmentId( $attachmentId );
		?>
		<div class="media-column-imageseo-filename" data-id="<?php echo absint( $attachmentId ); ?>" data-filename="<?php echo esc_html( $filename ); ?>"></div>
		<?php
	}

	/**
	 * @param string $columnName Name of the custom column.
	 * @param $attachmentId
	 */
	public function manageMediaCustomColumn( string $columnName, $attachmentId ) {
		switch ( $columnName ) {
			case 'imageseo_alt':
				$this->renderAlt( $attachmentId );
				break;
			case 'imageseo_filename':
				$this->renderFilename( $attachmentId );
				break;
		}
	}

	/**
	 * enqueue scripts and styles for the media library
	 *
	 * @param [type] $page
	 * @return void
	 */
	public function enqueue_scripts( $page ) {
		if ( $page !== 'upload.php' ) {
			return;
		}

		$asset_script_path = IMAGESEO_DIR_DIST . '/adminv2/index.asset.php';
		$asset_file        = require $asset_script_path;
		wp_enqueue_media();
		wp_enqueue_script(
			'imageseo-admin-v2',
			IMAGESEO_URL_DIST . '/adminv2/index.js',
			$asset_file['dependencies'],
			$asset_file['version']
		);
		wp_enqueue_style(
			'imageseo-admin-v2',
			IMAGESEO_URL_DIST . '/adminv2/index.css',
			array( 'wp-components' ),
			$asset_file['version']
		);
	}
}
