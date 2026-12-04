<?php

namespace ImageSeoWP\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Replaces renamed image URLs in posts and post meta without breaking data
 * that other plugins store serialized.
 *
 * Until 3.2.18 this was a plain SQL REPLACE(). When the new name had a
 * different length, every serialized value holding the URL became unreadable
 * to the plugin that owns it (WooCommerce, page builders, SEO plugins...).
 *
 * Rules:
 * - An old address is replaced only where its file name ends there, so a
 *   longer name such as photo.jpg.webp (a file we never rename) stays.
 * - Plain text is replaced.
 * - Serialized data is unpacked, the strings inside are replaced, and it is
 *   packed again. A value is changed only if packing it again without any
 *   change gives back exactly the same bytes, so nothing else in it moves.
 * - Objects other than stdClass are never unpacked, so no other plugin's code
 *   runs; such values are left as they are.
 * - Values that are already unreadable are left as they are.
 * - Each row is written only if it still holds what was read.
 */
class SafeReplace {

	const BATCH = 200;

	/**
	 * @param array $pairs old string => new string. Only rows holding one of the
	 *                     old strings are read.
	 * @return array Counts: changed, skipped. posts: ids of the posts with a
	 *               changed row other than this plugin's own records.
	 */
	public static function apply( array $pairs ) {
		$pairs = array_filter(
			$pairs,
			function ( $new, $old ) {
				return '' !== (string) $old && $old !== $new;
			},
			ARRAY_FILTER_USE_BOTH
		);
		$stats = array( 'changed' => 0, 'skipped' => 0, 'posts' => array() );
		if ( ! $pairs ) {
			return $stats;
		}

		global $wpdb;
		$likes = array();
		foreach ( array_keys( $pairs ) as $old ) {
			$likes[] = '%' . $wpdb->esc_like( $old ) . '%';
		}

		$tables = array(
			array( $wpdb->postmeta, 'meta_id', 'meta_value', 'post_id', 'meta_key' ),
			array( $wpdb->posts, 'ID', 'post_content', 'ID', "''" ),
		);

		foreach ( $tables as list( $table, $idColumn, $column, $postColumn, $keyColumn ) ) {
			$after = 0;
			do {
				$where = implode( ' OR ', array_fill( 0, count( $likes ), "$column LIKE %s" ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names are ours.
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT $idColumn AS id, $postColumn AS post_id, $keyColumn AS row_key, $column AS value FROM $table WHERE $idColumn > %d AND ($where) ORDER BY $idColumn LIMIT %d", array_merge( array( $after ), $likes, array( self::BATCH ) ) ) );

				foreach ( $rows as $row ) {
					$after    = (int) $row->id;
					$newValue = self::replaceInValue( $row->value, $pairs );
					if ( null === $newValue ) {
						$stats['skipped']++;
						continue;
					}
					if ( $newValue === $row->value ) {
						continue;
					}
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$written = $wpdb->query( $wpdb->prepare( "UPDATE $table SET $column = %s WHERE $idColumn = %d AND BINARY $column = %s", $newValue, $row->id, $row->value ) );
					if ( $written ) {
						$stats['changed']++;
						if ( 0 !== strpos( (string) $row->row_key, '_imageseo_' ) ) {
							$stats['posts'][ (int) $row->post_id ] = (int) $row->post_id;
						}
						self::clearCache( $table === $wpdb->posts, (int) $row->post_id );
					} else {
						$stats['skipped']++;
					}
				}
			} while ( count( $rows ) === self::BATCH );
		}

		return $stats;
	}

	/**
	 * The value with every old string replaced, or null when it cannot be
	 * changed safely (and must be left as it is).
	 */
	public static function replaceInValue( $value, array $pairs ) {
		if ( ! is_string( $value ) ) {
			return null;
		}

		if ( self::isOtherSerialized( $value ) ) {
			return null; // An object format we never unpack (C:, E:): leave it.
		}

		if ( ! is_serialized( $value ) ) {
			return self::replaceInString( $value, $pairs );
		}

		$data = self::unpack( $value );
		if ( ! $data['ok'] ) {
			return null;
		}

		$changed = false;
		$walked  = self::walk( $data['value'], $pairs, $changed );
		if ( null === $walked ) {
			return null;
		}

		return $changed ? serialize( $walked['value'] ) : $value;
	}

	/**
	 * Like strtr() (longest old string first, replaced text not read again),
	 * but an old string counts only where the file name ends: not when it is
	 * followed by a letter, digit, "_" or "-", or by "." and one of those.
	 * Quotes, spaces, "\", "?", "#", "&", "<", ")", ",", "|", "]", the end of
	 * the value and a full stop ending a sentence all end a name.
	 *
	 * @return string|null null when the text could not be searched.
	 */
	public static function replaceInString( $text, array $pairs ) {
		$olds = array();
		foreach ( array_keys( $pairs ) as $old ) {
			if ( false !== strpos( $text, (string) $old ) ) {
				$olds[] = (string) $old;
			}
		}
		if ( ! $olds ) {
			return $text;
		}
		usort(
			$olds,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		$quoted = array();
		foreach ( $olds as $old ) {
			$quoted[] = preg_quote( $old, '~' );
		}

		return preg_replace_callback(
			'~(?:' . implode( '|', $quoted ) . ')(?![A-Za-z0-9_-]|\.[A-Za-z0-9_-])~',
			function ( $match ) use ( $pairs ) {
				return $pairs[ $match[0] ];
			},
			$text
		);
	}

	/**
	 * Serialized formats WordPress's is_serialized() does not recognise:
	 * C: (objects with their own Serializable format) and E: (enums). A plain
	 * text replace would change their length and break them.
	 */
	private static function isOtherSerialized( $value ) {
		return (bool) preg_match( '/^\s*(C:\d+:"[^"]+":\d+:\{|E:\d+:")/', $value );
	}

	/**
	 * Unserialize without running any class code, and only when packing the
	 * result again gives back the same bytes.
	 */
	public static function unpack( $value ) {
		$fail = array( 'ok' => false, 'value' => null );
		if ( ! is_string( $value ) || ! is_serialized( $value ) ) {
			return $fail;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		$data = @unserialize( $value, array( 'allowed_classes' => array( 'stdClass' ) ) );
		if ( false === $data && 'b:0;' !== $value ) {
			return $fail;
		}
		if ( serialize( $data ) !== $value || self::hasForeignObject( $data ) ) {
			return $fail;
		}

		return array( 'ok' => true, 'value' => $data );
	}

	private static function hasForeignObject( $data, $depth = 0 ) {
		if ( $depth > 64 ) {
			return true;
		}
		if ( is_object( $data ) ) {
			if ( ! ( $data instanceof \stdClass ) ) {
				return true;
			}
			$data = get_object_vars( $data );
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $item ) {
				if ( self::hasForeignObject( $item, $depth + 1 ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Returns array('value' => ...) or null when a nested value cannot be changed safely. */
	private static function walk( $data, array $pairs, &$changed, $depth = 0 ) {
		if ( $depth > 64 ) {
			return null;
		}

		if ( is_string( $data ) ) {
			if ( self::isOtherSerialized( $data ) ) {
				return null;
			}
			if ( is_serialized( $data ) ) {
				// Serialized data stored inside serialized data.
				$inner = self::replaceInValue( $data, $pairs );
				if ( null === $inner ) {
					return null;
				}
				if ( $inner !== $data ) {
					$changed = true;
				}
				return array( 'value' => $inner );
			}
			$new = self::replaceInString( $data, $pairs );
			if ( null === $new ) {
				return null;
			}
			if ( $new !== $data ) {
				$changed = true;
			}
			return array( 'value' => $new );
		}

		if ( is_array( $data ) ) {
			foreach ( $data as $key => $item ) {
				$result = self::walk( $item, $pairs, $changed, $depth + 1 );
				if ( null === $result ) {
					return null;
				}
				$data[ $key ] = $result['value'];
			}
			return array( 'value' => $data );
		}

		if ( $data instanceof \stdClass ) {
			foreach ( get_object_vars( $data ) as $key => $item ) {
				$result = self::walk( $item, $pairs, $changed, $depth + 1 );
				if ( null === $result ) {
					return null;
				}
				$data->$key = $result['value'];
			}
			return array( 'value' => $data );
		}

		return array( 'value' => $data );
	}

	public static function clearCache( $isPost, $postId ) {
		if ( $postId <= 0 ) {
			return;
		}
		if ( $isPost ) {
			clean_post_cache( $postId );
		} else {
			wp_cache_delete( $postId, 'post_meta' );
		}
	}
}
