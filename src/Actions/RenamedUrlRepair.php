<?php

namespace ImageSeoWP\Actions;

use ImageSeoWP\Helpers\RenameRecords;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An editor that was open while ImageSEO renamed an image still holds the old
 * URL, and saving the post would publish a broken image. On save, replace
 * upload URLs that point to a file we renamed.
 *
 * A URL is changed only when all of these are true: it is on this site, the old
 * file no longer exists, exactly one attachment ever had that name, ImageSEO
 * recorded renaming it, and the new file exists.
 */
class RenamedUrlRepair {

	const MAX_URLS = 200;

	public function hooks() {
		add_filter( 'wp_insert_post_data', array( $this, 'repairContent' ), 10, 1 );
		add_filter( 'wp_update_attachment_metadata', array( $this, 'markReusedNames' ), 10, 2 );
	}

	/**
	 * A later upload may take a name we freed. From then on that name could mean
	 * either image, so stop repairing it.
	 */
	public function markReusedNames( $metadata, $attachmentId ) {
		if ( ! get_option( 'imageseo_has_renames' ) || empty( $metadata['file'] ) ) {
			return $metadata;
		}

		global $wpdb;
		$folder = dirname( $metadata['file'] );
		$names  = array( $metadata['file'] );
		if ( ! empty( $metadata['original_image'] ) ) {
			$names[] = $folder . '/' . $metadata['original_image'];
		}
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$names[] = $folder . '/' . $size['file'];
			}
		}
		$keys = array_values( array_unique( array_map( array( RenameRecords::class, 'renamedKey' ), $names ) ) );

		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id, meta_key FROM $wpdb->postmeta WHERE meta_key IN ($placeholders) AND post_id != %d", array_merge( $keys, array( (int) $attachmentId ) ) ) );

		foreach ( $rows as $row ) {
			$reused = RenameRecords::REUSED . substr( $row->meta_key, strlen( RenameRecords::RENAMED ) );
			$wpdb->update( $wpdb->postmeta, array( 'meta_key' => $reused ), array( 'meta_id' => (int) $row->meta_id ) );
			wp_cache_delete( (int) $row->post_id, 'post_meta' );
		}

		return $metadata;
	}

	public function repairContent( $data ) {
		if ( empty( $data['post_content'] ) || ! get_option( 'imageseo_has_renames' ) ) {
			return $data;
		}

		$uploads = wp_get_upload_dir();
		$path    = wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );
		if ( ! $path || false === strpos( $data['post_content'], $path . '/' ) ) {
			return $data;
		}

		// Changing a string's length would corrupt serialized data.
		if ( is_serialized( trim( wp_unslash( $data['post_content'] ) ) ) ) {
			return $data;
		}

		// The content here is slashed; file URLs contain no quotes or backslashes.
		// Group 1 is an optional scheme and host, group 2 the file in uploads.
		$pattern = '#(?<![^\s"\'=(\[,>])((?:https?:)?//[^/\s"\'\\\\<>?\#]+)?' . preg_quote( $path, '#' )
			. '/([^\s"\'\\\\<>?\#,()]+\.(?:jpe?g|png|webp))(?![A-Za-z0-9_.-])#i';

		if ( ! preg_match_all( $pattern, $data['post_content'], $matches, PREG_SET_ORDER ) ) {
			return $data;
		}

		$ownHosts = $this->ownHosts( $uploads['baseurl'] );
		$wanted   = array();
		foreach ( $matches as $match ) {
			if ( $this->isOwnHost( $match[1], $ownHosts ) ) {
				$wanted[ $match[2] ] = true;
			}
		}

		$repairs = $this->findRepairs( array_slice( array_keys( $wanted ), 0, self::MAX_URLS ), $uploads['basedir'] );
		if ( ! $repairs ) {
			return $data;
		}

		$repaired = preg_replace_callback(
			$pattern,
			function ( $match ) use ( $repairs, $ownHosts, $path ) {
				if ( ! isset( $repairs[ $match[2] ] ) || ! $this->isOwnHost( $match[1], $ownHosts ) ) {
					return $match[0];
				}
				return $match[1] . $path . '/' . $repairs[ $match[2] ];
			},
			$data['post_content']
		);

		if ( null !== $repaired ) {
			$data['post_content'] = $repaired;
		}

		return $data;
	}

	private function ownHosts( $uploadsUrl ) {
		$hosts = array();
		foreach ( array( $uploadsUrl, home_url(), site_url() ) as $url ) {
			$parts = wp_parse_url( $url );
			if ( ! empty( $parts['host'] ) ) {
				$hosts[] = strtolower( $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) );
			}
		}
		return array_unique( $hosts );
	}

	/** An empty value means a root-relative URL, which is on this site. */
	private function isOwnHost( $schemeAndHost, array $ownHosts ) {
		if ( '' === (string) $schemeAndHost ) {
			return true;
		}
		return in_array( strtolower( preg_replace( '#^(?:https?:)?//#i', '', $schemeAndHost ) ), $ownHosts, true );
	}

	/** old relative path => new relative path, only for names that are safe to change. */
	private function findRepairs( array $paths, $basedir ) {
		global $wpdb;

		if ( ! $paths ) {
			return array();
		}

		$keys = array();
		foreach ( $paths as $path ) {
			$keys[ RenameRecords::renamedKey( $path ) ] = $path;
			$keys[ RenameRecords::reusedKey( $path ) ]  = $path;
		}

		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key FROM $wpdb->postmeta WHERE meta_key IN ($placeholders)", array_keys( $keys ) ) );

		$owners = array();
		$reused = array();
		foreach ( $rows as $row ) {
			$old = $keys[ $row->meta_key ];
			if ( 0 === strpos( $row->meta_key, RenameRecords::REUSED ) ) {
				$reused[ $old ] = true;
			} else {
				$owners[ $old ][ (int) $row->post_id ] = true;
			}
		}

		$repairs = array();
		foreach ( $owners as $old => $ids ) {
			if ( isset( $reused[ $old ] ) || 1 !== count( $ids ) || file_exists( $basedir . '/' . $old ) ) {
				continue;
			}

			// Follow later renames of the same attachment only.
			$attachmentId = key( $ids );
			$current      = $old;
			$seen         = array();
			while ( ! isset( $seen[ $current ] ) ) {
				$seen[ $current ] = true;
				$next             = get_post_meta( $attachmentId, RenameRecords::renamedKey( $current ), true );
				if ( ! is_string( $next ) || '' === $next ) {
					break;
				}
				$current = $next;
			}

			if ( $current !== $old && file_exists( $basedir . '/' . $current ) ) {
				$repairs[ $old ] = $current;
			}
		}

		return $repairs;
	}
}
