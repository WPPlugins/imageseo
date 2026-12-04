<?php

namespace ImageSeoWP\Actions\Admin\Notices;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One-time, permanently dismissible review invitation.
 *
 * wordpress.org Detailed Plugin Guidelines compliance (guidelines 9 and 11):
 *  - triggers at most ONCE per install, and only after a demonstrably
 *    successful bulk run (>= 25 images optimized, zero failures) — armed in
 *    BulkOptimizer::finalizeProcessing();
 *  - plain invitation: no reward, no incentive, no conditional routing of
 *    unhappy users to a different destination;
 *  - dismissal persists forever via a single state option (single source of
 *    truth, never re-armed).
 */
class ReviewAsk
{
	const OPTION = 'imageseo_review_ask_state'; // '' (never armed) | 'pending' | 'dismissed'
	const NONCE  = 'imageseo_dismiss_review_ask';

	public function hooks()
	{
		add_action( 'admin_notices', array( $this, 'maybeRender' ) );
		add_action( 'admin_post_imageseo_dismiss_review_ask', array( $this, 'dismiss' ) );
	}

	public function maybeRender()
	{
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( 'pending' !== get_option( self::OPTION, '' ) ) {
			return;
		}

		// Same source of truth as BulkOptimizer::maybeArmReviewAsk() /
		// getStatus(): the live run data, not the sometimes-lagging report.
		$imageData = get_option( 'imageseo_bulk_image_data', array() );
		$optimized = is_array( $imageData ) ? count( $imageData['optimizedIds'] ?? array() ) : 0;

		$dismissUrl = wp_nonce_url(
			admin_url( 'admin-post.php?action=imageseo_dismiss_review_ask' ),
			self::NONCE
		);

		include IMAGESEO_TEMPLATES_ADMIN_NOTICES . '/review-ask.php';
	}

	public function dismiss()
	{
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'imageseo' ) );
		}

		check_admin_referer( self::NONCE );

		update_option( self::OPTION, 'dismissed', false );

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
