<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rendered by \ImageSeoWP\Actions\Admin\Notices\ReviewAsk::maybeRender().
 *
 * @var int    $optimized  Successfully optimized image count of the last bulk run.
 * @var string $dismissUrl Nonce-protected permanent-dismiss URL.
 */
?>
<div class="notice notice-success imageseo-review-ask">
	<p>
		<?php
		if ( $optimized > 0 ) {
			echo esc_html(
				sprintf(
					/* translators: %d: number of successfully optimized images in the last bulk run. */
					__( 'ImageSEO just finished optimizing %d images without a single error. If the plugin is working well for you, an honest review on WordPress.org genuinely helps.', 'imageseo' ),
					$optimized
				)
			);
		} else {
			esc_html_e( 'If ImageSEO is working well for you, an honest review on WordPress.org genuinely helps.', 'imageseo' );
		}
		?>
	</p>
	<p>
		<a class="button button-primary" href="https://wordpress.org/support/plugin/imageseo/reviews/#new-post" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Leave a review', 'imageseo' ); ?></a>
		&nbsp;
		<a href="<?php echo esc_url( $dismissUrl ); ?>"><?php esc_html_e( 'Dismiss forever', 'imageseo' ); ?></a>
	</p>
</div>
