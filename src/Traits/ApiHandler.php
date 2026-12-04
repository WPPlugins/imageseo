<?php

namespace ImageSeoWP\Traits;

trait ApiHandler {

	public $optionService;
	public $altService;
	public $fileService;
	public $generateFilename;
	public $generateFilenameNG;
	public $clientService;
	public $bulkOptimizerQuery;

	public function setServices() {
		$this->optionService      = imageseo_get_service( 'Option' );
		$this->altService         = imageseo_get_service( 'Alt' );
		$this->fileService        = imageseo_get_service( 'UpdateFile' );
		$this->generateFilename   = imageseo_get_service( 'GenerateFilename' );
		$this->generateFilenameNG = imageseo_get_service( 'GenerateFilenameNextGen' );
		$this->clientService      = imageseo_get_service( 'ClientApi' );
		$this->bulkOptimizerQuery = imageseo_get_service( 'BulkOptimizerQuery' );
	}

	/**
	 * Creates an API image object.
	 *
	 * @param int $id The internal ID of the image.
	 * @param bool $isNextGen Whether the image is a NextGen image.
	 * @return array The API image object.
	 */
	public function createApiImage( $id, $isNextGen = false ) {
		$attachmentUrl = $isNextGen ? $this->_getNGUrl( $id ) : wp_get_attachment_url( $id );
		return array(
			'internalId' => $id,
			'url'        => $attachmentUrl,
			'requestUrl' => get_site_url(),
		);
	}

	private function _getNGUrl( $id ) {
		if ( ! class_exists( 'C_Gallery_Storage' ) ) {
			throw new \Exception( 'C_Gallery_Storage class not found. Maybe NextGen Gallery is not installed.' );
		}

		$storage = \C_Gallery_Storage::get_instance();
		return $storage->get_image_url( $id );
	}

	/**
	 * The API key for generation requests. Historically the key was stored
	 * under two option names ('apiKey' and 'api_key') and different code
	 * paths read different ones, so a partial write could leave an install
	 * with a valid key for the dashboard but a missing/stale one for
	 * generation. Prefer 'apiKey', fall back to 'api_key'.
	 */
	private function getGenerationApiKey() {
		$key = $this->optionService->getOption( 'apiKey' );
		if ( empty( $key ) ) {
			$key = $this->optionService->getOption( 'api_key' );
		}
		return $key;
	}

	/** The other spelling's key, if it differs — used for the auth-failure retry. */
	private function getAlternateApiKey( $usedKey ) {
		$candidates = array(
			$this->optionService->getOption( 'api_key' ),
			$this->optionService->getOption( 'apiKey' ),
		);
		foreach ( $candidates as $candidate ) {
			if ( ! empty( $candidate ) && $candidate !== $usedKey ) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * A request authenticated with $workingKey succeeded after the other
	 * spelling's key failed: persist the working key under BOTH option names
	 * so every code path uses it from now on (self-heal for diverged installs).
	 */
	private function healApiKeyOptions( $workingKey ) {
		$options            = $this->optionService->getOptions();
		$options['apiKey']  = $workingKey;
		$options['api_key'] = $workingKey;
		$this->optionService->setOptions( $options );
	}

	/** One raw request with the standard auth/telemetry headers. */
	private function doApiRequest( $method, $url, $key, $args = array() ) {
		$args['headers'] = array(
			'Content-Type'     => 'application/json',
			'Authorization'    => 'Bearer ' . $key,
			// Telemetry: lets the API record which plugin version each
			// install runs, so we can spot installs still on an old,
			// buggy version even though wp.org already ships the fix.
			'X-Plugin-Version' => IMAGESEO_VERSION,
		);

		return ( 'POST' === $method ) ? wp_remote_post( $url, $args ) : wp_remote_get( $url, $args );
	}

	/**
	 * Request with auth self-heal: a 401/404 is the signature of a
	 * missing/stale key under the spelling this path reads, so retry once
	 * with the other spelling's key and persist it on success.
	 */
	private function requestApiWithAuthHeal( $method, $url, $args = array() ) {
		$key      = $this->getGenerationApiKey();
		$response = $this->doApiRequest( $method, $url, $key, $args );

		if ( ! is_wp_error( $response ) ) {
			$code = wp_remote_retrieve_response_code( $response );
			if ( 401 === $code || 404 === $code ) {
				$altKey = $this->getAlternateApiKey( $key );
				if ( $altKey ) {
					$retry = $this->doApiRequest( $method, $url, $altKey, $args );
					if ( ! is_wp_error( $retry ) ) {
						$retryCode = wp_remote_retrieve_response_code( $retry );
						if ( $retryCode >= 200 && $retryCode < 300 ) {
							$this->healApiKeyOptions( $altKey );
							return $retry;
						}
					}
				}
			}
		}

		return $response;
	}

	/**
	 * Retrieves items by batch ID from the API.
	 *
	 * @param int $batchId The ID of the batch.
	 */
	private function getItemsByBatchId( $batchId ) {
		try {
			$response = $this->requestApiWithAuthHeal(
				'GET',
				IMAGESEO_API_URL . '/projects/v2/images/' . $batchId
			);

			if ( is_wp_error( $response ) ) {
				throw new \Exception( $response->get_error_message() );
			}

			$code = wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code >= 300 ) {
				throw new \Exception(
					sprintf(
						/* translators: 1: HTTP status code, 2: response body */
						__( 'ImageSEO API returned HTTP %1$d: %2$s', 'imageseo' ),
						$code,
						wp_remote_retrieve_body( $response )
					)
				);
			}

			$result = wp_remote_retrieve_body( $response );
			return json_decode( $result, true );
		} catch ( \Exception $e ) {
			return $e;
		}
	}

	private function sendRequestToApi( $images, $single = false ) {
		$dataObj = array(
			'images' => $images,
			'lang'   => $this->optionService->getOption( 'defaultLanguageIa' ),
		);

		try {
			$response = $this->requestApiWithAuthHeal(
				'POST',
				IMAGESEO_API_URL . '/projects/v2/' . ( $single ? 'image' : 'images' ) . '/',
				array(
					'body'    => json_encode( $dataObj ),
					'timeout' => $single ? 45 : 10,
				)
			);

			if ( is_wp_error( $response ) ) {
				throw new \Exception( $response->get_error_message() );
			}

			$code = wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code >= 300 ) {
				throw new \Exception(
					sprintf(
						/* translators: 1: HTTP status code, 2: response body */
						__( 'ImageSEO API returned HTTP %1$d: %2$s', 'imageseo' ),
						$code,
						wp_remote_retrieve_body( $response )
					)
				);
			}

			$result = wp_remote_retrieve_body( $response );
			return json_decode( $result, true );
		} catch ( \Exception $e ) {
			return $e;
		}
	}

	/**
	 * Fire-and-forget stall beacon. Called on the plugin admin page load (works
	 * even when WP-Cron is dead) so a stuck run becomes visible to our
	 * monitoring instead of the customer silently going dark.
	 */
	public function sendStallBeacon( $status, $stuckMinutes = 0, $details = '' ) {
		$apiKey = $this->getGenerationApiKey();
		if ( empty( $apiKey ) ) {
			return;
		}
		wp_remote_post(
			IMAGESEO_API_URL . '/projects/stall-beacon',
			array(
				'headers'  => array(
					'Content-Type'     => 'application/json',
					'Authorization'    => 'Bearer ' . $apiKey,
					'X-Plugin-Version' => IMAGESEO_VERSION,
				),
				'body'     => wp_json_encode(
					array(
						'status'       => $status,
						'stuckMinutes' => (int) $stuckMinutes,
						'details'      => (string) $details,
					)
				),
				'timeout'  => 5,
				'blocking' => false,
			)
		);
	}
}
