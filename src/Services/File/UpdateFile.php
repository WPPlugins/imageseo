<?php

namespace ImageSeoWP\Services\File;

use ImageSeoWP\Helpers\RenameRecords;
use ImageSeoWP\Helpers\PageBuilderCache;
use ImageSeoWP\Helpers\SafeReplace;

if (!defined('ABSPATH')) {
	exit; // Exit if accessed directly
}

class UpdateFile
{
	/**
	 * Updates the filename of an attachment.
	 *
	 * @param int $attachmentId The attachment ID.
	 * @param string $newFilename The new filename.
	 * @return bool True if successful, false otherwise.
	 */
	public function updateFilename($attachmentId, $newFilename)
	{
		if (!$newFilename) {
			return false;
		}

		$metadata = wp_get_attachment_metadata($attachmentId);
		if (!$metadata || !isset($metadata['file'])) {
			return false;
		}

		$uploadDirectoryData = wp_get_upload_dir();
		$fileRootDirectories = explode('/', $metadata['file']);
		$oldFilename = end($fileRootDirectories);
		$fileRoot = str_replace($oldFilename, '', $metadata['file']);
		$src = $uploadDirectoryData['basedir'] . '/' . $metadata['file'];

		if (!file_exists($src)) {
			return false;
		}

		$newMetadata = $this->processFileUpdate($attachmentId, $src, $oldFilename, $newFilename, $metadata, $fileRoot, $uploadDirectoryData['basedir']);
		if (!$newMetadata) {
			return false;
		}

		return $this->finalizeUpdate($attachmentId, $newMetadata, $newMetadata['uniqueNewFilename']);
	}

	/**
	 * Handles the processing of the file update, including renaming and metadata adjustment.
	 */
	private function processFileUpdate($attachmentId, $src, $oldFilename, $newFilename, $metadata, $fileRoot, $baseDir)
	{
		$oldFilenameWithoutExtension = pathinfo($oldFilename, PATHINFO_FILENAME);
		$extension = pathinfo($newFilename, PATHINFO_EXTENSION);
		$newFilenameWithoutExtension = pathinfo($newFilename, PATHINFO_FILENAME);

		// Find a unique filename in the target directory
		$uniqueNewFilename = $this->findUniqueFilename($baseDir . '/' . $fileRoot, $newFilenameWithoutExtension, $extension);
		$destination = $baseDir . '/' . $fileRoot . $uniqueNewFilename;

		if (!@rename($src, $destination)) {
			return false;
		}

		$oldUrl = wp_get_attachment_url($attachmentId);
		$newUrl = substr($oldUrl, 0, -strlen($oldFilename)) . $uniqueNewFilename;

		// Every old => new URL; written to posts and post meta in one pass below.
		$urlPairs = array();
		$filteredPair = self::renameInUrl($oldUrl, $oldFilename, $uniqueNewFilename);
		if ($filteredPair) {
			$urlPairs[$oldUrl] = $filteredPair;
		}
		$rawBase = trailingslashit(dirname(wp_get_upload_dir()['baseurl'] . '/' . $metadata['file']));
		$urlPairs[$rawBase . $oldFilename] = $rawBase . $uniqueNewFilename;

		// Where the thumbnails are served from: next to the main file's URL (which
		// may be a CDN or https address), and under the raw uploads address.
		$sizeUrlBases = array_unique(array(
			trailingslashit(dirname($oldUrl)),
			trailingslashit(dirname(wp_get_upload_dir()['baseurl'] . '/' . $metadata['file'])),
		));

		// Update metadata for all sizes using the unique new filename
		$newMetadata = $metadata;
		$newMetadata['file'] = $fileRoot . $uniqueNewFilename; // Use the unique filename
		$newMetadata['uniqueNewFilename'] = $uniqueNewFilename;
		$renamed = array($fileRoot . $oldFilename => $fileRoot . $uniqueNewFilename);
		$newBase = pathinfo($uniqueNewFilename, PATHINFO_FILENAME);
		// Photos wider or taller than 2560px are stored as "name-scaled.jpg", but
		// their thumbnails are "name-300x200.jpg", without "-scaled".
		$unscaledBase = preg_replace('/-scaled(-\d+)?$/', '', $oldFilenameWithoutExtension);

		foreach (($metadata['sizes'] ?? array()) as $key => $size) {
			$sizeBase = strpos($size['file'], $oldFilenameWithoutExtension) === 0 ? $oldFilenameWithoutExtension : $unscaledBase;
			if ($sizeBase === '' || strpos($size['file'], $sizeBase) !== 0) {
				continue;
			}
			$srcBySize = $baseDir . '/' . $fileRoot . $size['file'];
			$newFileBySize = $newBase . substr($size['file'], strlen($sizeBase));
			$destinationBySize = $baseDir . '/' . $fileRoot . $newFileBySize;

			if (isset($renamed[$fileRoot . $size['file']])) {
				// Two size names that share one file: it has already moved.
				$newMetadata['sizes'][$key]['file'] = basename($renamed[$fileRoot . $size['file']]);
				continue;
			}

			// The URL WordPress (or a CDN plugin's filter) gives for this size.
			$filtered = wp_get_attachment_image_src($attachmentId, $key);

			// Never overwrite an existing file.
			if (file_exists($srcBySize) && !file_exists($destinationBySize) && @rename($srcBySize, $destinationBySize)) {
				$newMetadata['sizes'][$key]['file'] = $newFileBySize;
				$renamed[$fileRoot . $size['file']] = $fileRoot . $newFileBySize;

				$oldSizeUrls = array();
				foreach ($sizeUrlBases as $base) {
					$oldSizeUrls[] = $base . $size['file'];
				}
				if (!empty($filtered[0]) && basename($filtered[0]) === $size['file']) {
					$oldSizeUrls[] = $filtered[0];
				}
				foreach (array_unique($oldSizeUrls) as $oldSizeUrl) {
					$urlPairs[$oldSizeUrl] = substr($oldSizeUrl, 0, -strlen($size['file'])) . $newFileBySize;
				}
			}
		}

		// Page builders such as Elementor store URLs inside JSON, where every "/"
		// is written as "\/" and, with wp_json_encode(), every non-ASCII letter
		// as "\uXXXX". Replace those forms too.
		foreach ($urlPairs as $old => $new) {
			$urlPairs[str_replace('/', '\\/', $old)] = str_replace('/', '\\/', $new);
			$jsonOld = wp_json_encode((string) $old);
			$jsonNew = wp_json_encode((string) $new);
			if ($jsonOld && $jsonNew) {
				$urlPairs[substr($jsonOld, 1, -1)] = substr($jsonNew, 1, -1);
			}
		}

		// One pass over posts and post meta for all URLs of this image.
		PageBuilderCache::afterRename(SafeReplace::apply($urlPairs)['posts']);

		$this->rememberRenames($attachmentId, $renamed);

		return $newMetadata;
	}

	/**
	 * The URL with the old file name changed to the new one, touching only the
	 * last part of the address (never the folders or the host). When a filter
	 * changed the file name, only the old name without extension is changed,
	 * in that last part; null when the last part does not hold the old name.
	 */
	public static function renameInUrl($url, $oldFilename, $newFilename)
	{
		$url = (string) $url;
		$cut = strrpos($url, '/');
		if (false === $cut) {
			return null;
		}
		$dir  = substr($url, 0, $cut + 1);
		$last = substr($url, $cut + 1);
		if ($last === $oldFilename) {
			return $dir . $newFilename;
		}
		$oldBase = pathinfo($oldFilename, PATHINFO_FILENAME);
		$pos     = '' === $oldBase ? false : strrpos($last, $oldBase);
		if (false === $pos) {
			return null;
		}
		return $dir . substr($last, 0, $pos) . pathinfo($newFilename, PATHINFO_FILENAME) . substr($last, $pos + strlen($oldBase));
	}

	/**
	 * Keeps old => new file paths (relative to the uploads folder) so that a post
	 * saved later with an old URL can be corrected. See RenamedUrlRepair.
	 */
	private function rememberRenames($attachmentId, array $renamed)
	{
		// The key holds a hash of the old path, so lookups use the meta_key index.
		foreach ($renamed as $old => $new) {
			if ($old === $new) {
				continue;
			}
			update_post_meta($attachmentId, RenameRecords::renamedKey($old), wp_slash($new));
		}
		update_option('imageseo_has_renames', 1, true);
	}

	/**
	 * Updates filename for NextGen gallery images.
	 *
	 * @param int $attachmentId The attachment ID.
	 * @param string $newFilename The new filename.
	 * @return bool True if successful, false otherwise.
	 */
	public function updateFilenameForNextGen($attachmentId, $newFilename)
	{
		if (!$newFilename) {
			return false;
		}

		$storage = \C_Gallery_Storage::get_instance();
		$imageObj = imageseo_get_service('QueryNextGen')->getImage($attachmentId);

		if (!$imageObj) {
			return false;
		}

		$oldPaths = [
			'backup' => $storage->get_backup_abspath($imageObj),
			'full'   => $storage->get_image_abspath($imageObj),
			'thumbs' => $storage->get_image_abspath($imageObj, 'thumbs'),
		];

		$oldUrl = $storage->get_image_url($imageObj);
		$imageObj->filename = $newFilename;
		$newUrl = $storage->get_image_url($imageObj);

		foreach ($oldPaths as $type => $srcPath) {
			if (!file_exists($srcPath)) {
				continue;
			}

			$extension = pathinfo($newFilename, PATHINFO_EXTENSION);
			$newFilenameWithoutExtension = pathinfo($newFilename, PATHINFO_FILENAME);
			$newFilenameWithPrefix = $type === 'thumbs' ? sprintf('thumbs_%s', $newFilenameWithoutExtension) : $newFilenameWithoutExtension;

			$uniqueNewFilename = $this->findUniqueFilename(dirname($srcPath), $newFilenameWithPrefix, $extension);
			$destinationPath = dirname($srcPath) . '/' . $uniqueNewFilename;

			if (!@rename($srcPath, $destinationPath)) {
				return false;
			}
		}

		$this->updatePostmetas($oldUrl, $newUrl);
		$this->updatePosts($oldUrl, $newUrl);

		$image_mapper = \C_Image_Mapper::get_instance();
		$image_mapper->save($imageObj);

		return true;
	}

	/**
	 * Updates post meta to reflect the new image URLs.
	 */
	private function updatePostmetas($oldUrl, $newUrl)
	{
		// Posts and post meta are both handled by SafeReplace (see updatePosts).
	}

	/**
	 * Updates posts to replace old image URLs with new ones.
	 */
	private function updatePosts($oldUrl, $newUrl)
	{
		SafeReplace::apply(array($oldUrl => $newUrl));
	}

	private function finalizeUpdate($attachmentId, $newMetadata, $newFilenameWithoutExtension)
	{
		// Store the original metadata and file path before updating
		$originalMetadata = wp_get_attachment_metadata($attachmentId);
		$originalFilePath = get_attached_file($attachmentId);

		wp_update_attachment_metadata($attachmentId, $newMetadata);
		update_attached_file($attachmentId, $newMetadata['file']);

		// Update the post title and slug based on the new filename
		wp_update_post([
			'ID' => $attachmentId,
			'post_title' => $newFilenameWithoutExtension,
			'post_name' => sanitize_title($newFilenameWithoutExtension),
		]);

		// Save the original metadata and file path as post meta for potential rollback
		update_post_meta($attachmentId, '_old_wp_attachment_metadata', $originalMetadata);
		update_post_meta($attachmentId, '_old_wp_attached_file', $originalFilePath);

		return true;
	}

	/**
	 * Finds a unique filename by appending a numeric suffix if the original filename already exists.
	 *
	 * @param string $directory The directory to check in.
	 * @param string $filename The initial filename to check.
	 * @param string $extension The file extension.
	 * @return string Returns a unique filename with numeric suffix if necessary.
	 */
	private function findUniqueFilename($directory, $filename, $extension)
	{
		$baseFilename = $filename;
		$i = 1;

		// Check if the full filename exists, and append a suffix until it doesn't
		while (file_exists($directory . '/' . $filename . '.' . $extension)) {
			$filename = $baseFilename . '-' . $i;
			$i++;
		}

		return $filename . '.' . $extension;
	}
}
