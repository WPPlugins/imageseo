<?php

namespace ImageSeoWP\Services;

use Exception;
use ImageSeoWP\Helpers\AttachmentMeta;
use ImageSeoWP\Traits\ApiHandler;

if (!defined('ABSPATH')) {
	exit;
}

class Optimizer
{
	use ApiHandler;
	public static $instance;

	/**
	 * Human-readable reason the last API request failed. The admin UIs render
	 * the 'error' field verbatim, so this is what turns a bare "error" into an
	 * actionable diagnosis for the customer.
	 */
	private $lastRequestError = '';

	public static function getInstance()
	{
		if (!isset(self::$instance) && !(self::$instance instanceof Optimizer)) {
			self::$instance = new Optimizer();
		}

		return self::$instance;
	}

	public function __construct()
	{
		$this->setServices();
	}

	public function generateAltText($attachmentId)
	{
		$imageMeta = get_post_meta($attachmentId, AttachmentMeta::REPORT, true);
		// 86400 = 1 day
		if (
			!empty($imageMeta)
			&& isset($imageMeta['timestamp'])
			&& (time() - $imageMeta['timestamp']) < 86400
		) {
			$this->setOptimizationFlag($attachmentId, 'altText');

			return $imageMeta;
		}

		if (imageseo_get_service('UserInfo')->hasLimitExcedeed()) {
			return ['error' => 'limit exceeded'];
		}

		$image = $this->_requestOptimization($attachmentId);

		if ($image === null || $image['failed']) {
			return $this->failureResponse($image);
		}

		if (isset($imageMeta['forced_altText'])) {
			$imageMeta['forced_altText'] = false;
		}

		update_post_meta($attachmentId, AttachmentMeta::REPORT, $image);

		return $image;
	}

	public function generateAltTextForUrl($url)
	{
		if (imageseo_get_service('UserInfo')->hasLimitExcedeed()) {
			return ['error' => 'limit exceeded'];
		}

		$image = $this->_requestOptimizationForUrl($url);

		if ($image === null || $image['failed']) {
			return $this->failureResponse($image);
		}

		return $image;
	}

	/**
	 * Build the ['error' => ..., 'message' => ...] payload the admin UIs
	 * render. Prefers the transport-level diagnosis captured by the last
	 * request, then the API's failureDetails, then a generic fallback —
	 * never the bare string "error".
	 */
	private function failureResponse($image)
	{
		$details = is_array($image) && isset($image['failureDetails']) ? (string) $image['failureDetails'] : '';
		$error   = $this->lastRequestError;
		if ('' === $error) {
			$error = '' !== $details
				? $details
				: __('The image could not be processed. Please try again, and if it keeps failing contact hello@imageseo.io.', 'imageseo');
		}

		// When an update exists, say so right in the error — the moment
		// something fails is the moment the user actually reads messages,
		// and most historic failures were long-fixed in newer versions.
		$newVersion = \ImageSeoWP\Admin\VersionNudge::available_update();
		if ($newVersion) {
			$error .= ' ' . sprintf(
				/* translators: 1: installed version, 2: newest version */
				__('Note: you are running an outdated plugin version (%1$s) — most errors are fixed by updating to %2$s (Plugins → Update).', 'imageseo'),
				IMAGESEO_VERSION,
				$newVersion
			);
		}

		return ['error' => $error, 'message' => $details];
	}

	/**
	 * Turn a transport exception into a message a site owner can act on.
	 * A WP_Error-sourced exception (cURL timeout/refused/DNS) means the
	 * request never reached the API — almost always an outbound firewall.
	 */
	private function describeRequestFailure(Exception $e)
	{
		$msg = $e->getMessage();
		if (false !== strpos($msg, 'ImageSEO API returned HTTP')) {
			return $msg;
		}

		return sprintf(
			/* translators: %s: technical error detail */
			__('Your server could not reach the ImageSEO API (api.imageseo.io). This usually means a hosting or company firewall is blocking outbound requests — please ask your IT/hosting to allow HTTPS to api.imageseo.io. Technical detail: %s', 'imageseo'),
			$msg
		);
	}

	public function getAndSetAlt($attachmentId)
	{
		$imageMeta = get_post_meta($attachmentId, AttachmentMeta::REPORT, true);
		// 86400 = 1 day
		if (
			!empty($imageMeta)
			&& isset($imageMeta['timestamp'])
			&& (time() - $imageMeta['timestamp']) < 86400
		) {
			$this->_updateAlt($imageMeta);
			$this->setOptimizationFlag($attachmentId, 'altText');

			return $imageMeta;
		}

		if (imageseo_get_service('UserInfo')->hasLimitExcedeed()) {
			return ['error' => 'limit exceeded'];
		}

		$image = $this->_requestOptimization($attachmentId);

		if ($image === null || $image['failed']) {
			return $this->failureResponse($image);
		}

		$this->_updateAlt($image);
		$this->setOptimizationFlag($attachmentId, 'altText');

		if (isset($imageMeta['forced_altText'])) {
			$imageMeta['forced_altText'] = false;
		}

		update_post_meta($attachmentId, AttachmentMeta::REPORT, $image);

		return $image;
	}

	public function getAndUpdateFilename($attachmentId)
	{
		$imageMeta = get_post_meta($attachmentId, AttachmentMeta::REPORT, true);
		// 86400 = 1 day
		if (
			!empty($imageMeta)
			&& isset($imageMeta['timestamp'])
			&& (time() - $imageMeta['timestamp']) < 86400
		) {
			$filename = $this->_updateFilename($imageMeta['internalId'], $imageMeta);
			$this->setOptimizationFlag($attachmentId, 'filename');

			return array_merge($imageMeta, ['filename' => $filename]);
		}

		if (imageseo_get_service('UserInfo')->hasLimitExcedeed()) {
			return ['error' => 'limit exceeded'];
		}

		$image = $this->_requestOptimization($attachmentId);

		if ($image === null || $image['failed']) {
			return $this->failureResponse($image);
		}

		$filename = $this->_updateFilename($image['internalId'], $image);
		$this->setOptimizationFlag($attachmentId, 'filename');

		if (isset($imageMeta['forced_filename'])) {
			$imageMeta['forced_filename'] = false;
		}

		update_post_meta($attachmentId, AttachmentMeta::REPORT, $image);

		return array_merge($image, ['filename' => $filename]);
	}

	private function setOptimizationFlag($attachmentId, $type)
	{
		$meta = get_post_meta($attachmentId, AttachmentMeta::REPORT, true);
		if (empty($meta)) {
			$meta = [];
		}
		if (!isset($meta['optimizedParts'])) {
			$meta['optimizedParts'] = [];
		}

		if (is_array($type)) {
			foreach ($type as $t) {
				$meta['optimizedParts'][$t] = true;
			}
		} else {
			$meta['optimizedParts'][$type] = true;
		}

		$meta['fullyOptimized'] = isset($meta['optimizedParts']['altText']) && isset($meta['optimizedParts']['filename']);

		update_post_meta($attachmentId, AttachmentMeta::REPORT, $meta);
	}

	public function getAndSetOptimizedImage($attachmentId)
	{
		$imageMeta = get_post_meta($attachmentId, AttachmentMeta::REPORT, true);
		// 86400 = 1 day
		if (
			!empty($imageMeta)
			&& isset($imageMeta['timestamp'])
			&& (time() - $imageMeta['timestamp']) < 86400
		) {
			$this->setOptimizationFlag($attachmentId, ['altText', 'filename']);
			return $imageMeta;
		}

		if (imageseo_get_service('UserInfo')->hasLimitExcedeed()) {
			return ['error' => 'limit exceeded'];
		}

		$image = $this->_requestOptimization($attachmentId);

		if ($image === null || $image['failed']) {
			return $this->failureResponse($image);
		}

		$this->_updateAlt($image);
		$filename = $this->_updateFilename($attachmentId, $image);
		$this->setOptimizationFlag($attachmentId, ['altText', 'filename']);
		if (isset($imageMeta['forced'])) {
			$imageMeta['forced'] = false;
		}

		update_post_meta($attachmentId, AttachmentMeta::REPORT, $image);

		return array_merge($image, ['filename' => $filename]);
	}

	private function _requestOptimization($attachmentId)
	{
		$this->lastRequestError = '';

		$extension = $this->generateFilename->getExtensionFilenameByAttachmentId($attachmentId);
		if (!in_array($extension, ['png', 'jpg', 'jpeg', 'webp'])) {
			$this->lastRequestError = sprintf(
				/* translators: %s: file extension */
				__('This image type (.%s) is not supported — only PNG, JPG, JPEG and WEBP can be optimized.', 'imageseo'),
				$extension
			);

			return;
		}

		$images = [
			$this->createApiImage($attachmentId)
		];

		$response = $this->sendRequestToApi($images, true);

		if ($response instanceof Exception) {
			error_log($response->getMessage());
			$this->lastRequestError = $this->describeRequestFailure($response);

			return;
		}

		if (!isset($response['batchId'])) {
			$this->lastRequestError = __('Unexpected response from the ImageSEO API (no batch ID). Please try again or contact hello@imageseo.io.', 'imageseo');

			return;
		}

		if (!empty($response['failed'])) {
			error_log($response['failureDetails']);
		}

		$batchId = $response['batchId'];
		$items   = $this->getItemsByBatchId($batchId);
		if ($items instanceof Exception) {
			error_log($items->getMessage());
			$this->lastRequestError = $this->describeRequestFailure($items);

			return;
		}

		$image              = $items[0];
		$image['timestamp'] = time();

		// Record the last genuinely-successful optimization for the Health tab.
		if ( empty( $image['failed'] ) ) {
			update_option( 'imageseo_last_success_at', time() );
		}

		return $image;
	}

	private function _requestOptimizationForUrl($url)
	{
		$this->lastRequestError = '';

		$images = [
			[
				'internalId' => 0,
				'url'        => $url,
				'requestUrl' => get_site_url(),
			]
		];

		$response = $this->sendRequestToApi($images, true);

		if ($response instanceof Exception) {
			error_log($response->getMessage());
			$this->lastRequestError = $this->describeRequestFailure($response);

			return;
		}

		if (!isset($response['batchId'])) {
			$this->lastRequestError = __('Unexpected response from the ImageSEO API (no batch ID). Please try again or contact hello@imageseo.io.', 'imageseo');

			return;
		}

		$batchId = $response['batchId'];
		$items   = $this->getItemsByBatchId($batchId);
		if ($items instanceof Exception) {
			error_log($items->getMessage());
			$this->lastRequestError = $this->describeRequestFailure($items);

			return;
		}

		$image              = $items[0];
		$image['timestamp'] = time();

		// Record the last genuinely-successful optimization for the Health tab.
		if ( empty( $image['failed'] ) ) {
			update_option( 'imageseo_last_success_at', time() );
		}

		return $image;
	}

	public function _updateAlt($image)
	{
		$this->altService->updateAlt($image['internalId'], $image['altText']);
	}

	public function _updateFilename($attachmentId, $image): string
	{
		if (empty($image['filename'])) {
			return '';
		}

		$extension = $this->generateFilename->getExtensionFilenameByAttachmentId($attachmentId);
		$filename = $image['filename'];

		if (strpos($filename, '.') !== false) {
			$filename = pathinfo($filename, PATHINFO_FILENAME);
		}

		$this->fileService->updateFilename(
			$image['internalId'],
			sprintf('%s.%s', $filename, $extension)
		);

		return sprintf('%s.%s', $filename, $extension);
	}

	public function getAndUpdateMeta($attachmentId, $prop, $val)
	{
		$meta = get_post_meta($attachmentId, AttachmentMeta::REPORT, true);
		if (empty($meta)) {
			$forcedProp = 'forced_' . $prop;
			$meta = [
				$forcedProp => true,
			];
		}
		$meta[$prop] = $val;
		update_post_meta($attachmentId, AttachmentMeta::REPORT, $meta);
	}
}
