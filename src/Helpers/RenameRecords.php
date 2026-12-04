<?php

namespace ImageSeoWP\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Post meta keys that record ImageSEO renames. The path is hashed into the key
 * so lookups use the meta_key index (meta_value has none).
 *
 * _imageseo_rn_<md5(old path)> = new path   (on the attachment that was renamed)
 * _imageseo_ru_<md5(old path)> = new path   (same, after another upload took the old name)
 */
class RenameRecords {

	const RENAMED = '_imageseo_rn_';
	const REUSED  = '_imageseo_ru_';

	public static function renamedKey( $path ) {
		return self::RENAMED . md5( $path );
	}

	public static function reusedKey( $path ) {
		return self::REUSED . md5( $path );
	}
}
