<?php

namespace ImageSeoWP\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Elementor writes image addresses into a cached CSS file per post
 * (backgrounds) and into cached HTML. After a rename those still name the old
 * file until they are rebuilt, so drop both for the posts whose saved data
 * named the image. Other posts keep their cache: clearing the whole site on
 * every request would keep a bulk run rebuilding it over and over. Elementor
 * rebuilds the files on the next page view.
 */
class PageBuilderCache {

	/**
	 * @param int[] $postIds Posts whose content or fields held a renamed address.
	 */
	public static function afterRename( array $postIds ) {
		if ( ! class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
			return;
		}
		foreach ( array_unique( array_map( 'intval', $postIds ) ) as $postId ) {
			if ( $postId <= 0 || wp_is_post_revision( $postId ) || ! self::isElementor( $postId ) ) {
				continue;
			}
			delete_post_meta( $postId, '_elementor_element_cache' );
			\Elementor\Core\Files\CSS\Post::create( $postId )->delete();
		}
	}

	private static function isElementor( $postId ) {
		foreach ( array( '_elementor_data', '_elementor_css', '_elementor_page_settings', '_elementor_element_cache' ) as $key ) {
			if ( metadata_exists( 'post', $postId, $key ) ) {
				return true;
			}
		}
		return false;
	}
}
