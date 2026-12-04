<?php

namespace ImageSeoWP\Actions;

use ImageSeoWP\Helpers\AttachmentMeta;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RestApi {


	public $namespace = 'imageseo/v1';

	public function hooks() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/settings/',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_settings' ),
				'permission_callback' => array( $this, 'settings_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/settings/',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'update_settings' ),
				'permission_callback' => array( $this, 'settings_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/register/',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'register' ),
				'permission_callback' => array( $this, 'settings_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/validate-api-key/',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'validate_api_key' ),
				'permission_callback' => array( $this, 'settings_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/start-bulk-optimizer/',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'start_bulk_optimizer' ),
				'permission_callback' => array( $this, 'settings_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/get-bulk-optimizer-status/',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_bulk_optimizer_status' ),
				'permission_callback' => array( $this, 'settings_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/stop-bulk-optimizer/',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'stop_bulk_optimizer' ),
				'permission_callback' => array( $this, 'settings_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/optimize-image/',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'optimize_image' ),
				'permission_callback' => array( $this, 'settings_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/generate-alt-text/',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'generate_alt_text' ),
				'permission_callback' => array( $this, 'settings_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/save-property/',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'save_property' ),
				'permission_callback' => array( $this, 'settings_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/optimizer-errors/',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_optimizer_errors' ),
				'permission_callback' => array( $this, 'settings_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/debug-info/',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_debug_info' ),
				'permission_callback' => array( $this, 'settings_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/image-query/',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'image_query' ),
				'permission_callback' => array( $this, 'settings_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/check-image/',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'check_image' ),
				'permission_callback' => array( $this, 'settings_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/health/',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_health' ),
				'permission_callback' => array( $this, 'settings_permissions_check' ),
			)
		);
	}

	/**
	 * One-glance install health. Separates "your account is fine" from "this
	 * install is broken" — the distinction that caused a paying customer to
	 * escalate five times ("credits but no generation") when the real problem
	 * was entirely inside their WordPress. Probes the API directly so it can
	 * tell an UNREACHABLE API (firewall) apart from an INVALID key — the two
	 * failure modes the old generic "error" hid.
	 */
	public function get_health(): WP_REST_Response {
		$optionService = imageseo_get_service( 'Option' );
		$apiKey        = $optionService->getOption( 'apiKey' );
		if ( empty( $apiKey ) ) {
			$apiKey = $optionService->getOption( 'api_key' );
		}

		$connection = array( 'reachable' => false, 'detail' => '' );
		$apiKeyInfo = array( 'present' => ! empty( $apiKey ), 'valid' => false );
		$credits    = null;

		if ( ! empty( $apiKey ) ) {
			$response = wp_remote_get(
				IMAGESEO_API_URL . '/projects/owner',
				array(
					'headers' => array(
						'Content-Type'     => 'application/json',
						'Authorization'    => 'Bearer ' . $apiKey,
						'X-Plugin-Version' => IMAGESEO_VERSION,
					),
					'timeout' => 15,
				)
			);

			if ( is_wp_error( $response ) ) {
				// Never left this WordPress successfully — almost always an
				// outbound firewall blocking api.imageseo.io.
				$connection['detail'] = __( 'Your server could not reach api.imageseo.io — a hosting or company firewall may be blocking outbound requests.', 'imageseo' );
			} else {
				$connection['reachable'] = true;
				$code                    = wp_remote_retrieve_response_code( $response );
				if ( 200 === $code ) {
					$body = json_decode( wp_remote_retrieve_body( $response ), true );
					if ( isset( $body['user'] ) ) {
						$apiKeyInfo['valid'] = true;
						$user                = $body['user'];
						$limit               = isset( $user['plan']['limitImages'] ) ? (int) $user['plan']['limitImages'] : 0;
						$bonus               = isset( $user['bonusStockImages'] ) ? (int) $user['bonusStockImages'] : 0;
						$used                = isset( $user['currentRequestImages'] ) ? (int) $user['currentRequestImages'] : 0;
						$credits             = max( 0, $limit + $bonus - $used );
					}
				} elseif ( 401 === $code || 403 === $code ) {
					$apiKeyInfo['detail'] = __( 'Your API key was rejected. Copy it again from app.imageseo.io and re-save it.', 'imageseo' );
				} else {
					$apiKeyInfo['detail'] = sprintf(
						/* translators: %d: HTTP status code */
						__( 'Unexpected response from the API (HTTP %d).', 'imageseo' ),
						$code
					);
				}
			}
		}

		$latest = class_exists( '\ImageSeoWP\Admin\VersionNudge' ) ? \ImageSeoWP\Admin\VersionNudge::available_update() : null;

		// WP-Cron drives the bulk optimizer's background processing; a dead cron
		// is the "stuck run" wedge. Surface it plainly.
		$cronDisabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$cron         = array(
			'ok'     => ! $cronDisabled,
			'detail' => $cronDisabled ? __( 'WP-Cron is disabled (DISABLE_WP_CRON). Background optimization needs a real system cron calling wp-cron.php.', 'imageseo' ) : '',
		);

		return new WP_REST_Response(
			array(
				'connection'    => $connection,
				'apiKey'        => $apiKeyInfo,
				'credits'       => $credits,
				'version'       => array(
					'current'         => IMAGESEO_VERSION,
					'latest'          => $latest,
					'updateAvailable' => (bool) ( $latest && version_compare( IMAGESEO_VERSION, $latest, '<' ) ),
				),
				'cron'          => $cron,
				'lastSuccessAt' => get_option( 'imageseo_last_success_at', null ),
			),
			200
		);
	}

	public function settings_permissions_check(): bool {
		return current_user_can( 'manage_options' );
	}

	public function get_settings(): WP_REST_Response {
		$options = $this->convert_to_camel_case( imageseo_get_options() );
		return new WP_REST_Response( $options, 200 );
	}

	public function update_settings( $request ): WP_REST_Response {
		$settings = $request->get_json_params();
		update_option( IMAGESEO_SLUG, $this->sanitize_settings( $settings ) );
		return new WP_REST_Response( $settings, 200 );
	}

	public function register( $request ): WP_REST_Response {
		$data     = $request->get_json_params();
		$required = array( 'email', 'password', 'firstName', 'lastName', 'terms' );

		$missing = array();
		foreach ( $required as $field ) {
			if ( ! isset( $data[ $field ] ) ) {
				$missing[] = $field;
			}
		}

		if ( ! empty( $missing ) ) {
			return new WP_REST_Response(
				array(
					'message' => __( 'Missing required fields', 'imageseo' ),
					'fields'  => $missing,
				),
				400
			);
		}

		$register = imageseo_get_service( 'Register' );
		$user     = $register->register(
			$data['email'],
			$data['password'],
			array(
				'firstname'   => $data['firstName'],
				'lastname'    => $data['lastName'],
				'newsletters' => $data['newsletters'] ?? false,
			)
		);

		if ( $user === null ) {
			return new WP_REST_Response(
				array(
					'message' => __( 'Error registering user', 'imageseo' ),
				),
				500
			);
		}

		$this->_validate_api_key( $user['projects'][0]['apiKey'] );

		return new WP_REST_Response( $user, 200 );
	}

	public function validate_api_key( $request ): WP_REST_Response {
		$data  = $request->get_json_params();
		$owner = $this->_validate_api_key( $data['apiKey'] );

		return new WP_REST_Response( $owner, 200 );
	}

	private function _validate_api_key( $apiKey ): WP_REST_Response {
		$owner = imageseo_get_service( 'ClientApi' )->validateApiKey( $apiKey );
		if ( $owner === null ) {
			return new WP_REST_Response(
				array(
					'message' => __( 'Invalid API Key', 'imageseo' ),
				),
				400
			);
		}

		do_action( 'imageseo_api_key_validated', $owner['user'], $owner['project'] );
		return new WP_REST_Response( $owner, 200 );
	}

	public function optimize_image( $request ): WP_REST_Response {
		$optimizer = imageseo_get_service( 'Optimizer' );
		$data      = $request->get_json_params();
		$action    = $data['action'] ?? 'optimizeAll';

		switch ( $action ) {
			case 'optimizeAlt':
				$return = $optimizer->getAndSetAlt( $data['id'] );
				break;
			case 'optimizeFilename':
				$return = $optimizer->getAndUpdateFilename( $data['id'] );
				break;
			default:
				$return = $optimizer->getAndSetOptimizedImage( $data['id'] );
				break;
		}

		return new WP_REST_Response( $return, 200 );
	}

	public function generate_alt_text( $request ): WP_REST_Response {
		$optimizer = imageseo_get_service( 'Optimizer' );
		$data      = $request->get_json_params();
		$id        = $data['id'] ?? '';
		$url       = $data['url'] ?? '';

		$return = $id ? $optimizer->generateAltText( $id ) : $optimizer->generateAltTextForUrl( $url );

		return new WP_REST_Response( $return, 200 );
	}

	public function save_property( $request ): WP_REST_Response {
		$optimizer = imageseo_get_service( 'Optimizer' );
		$data      = $request->get_json_params();
		$action    = $data['action'] ?? '';

		switch ( $action ) {
			case 'saveAlt':
				$optimizer->_updateAlt(
					array(
						'internalId' => $data['id'],
						'altText'    => $data['value'],
					)
				);

				$return = array( 'altText' => $data['value'] );
				$optimizer->getAndUpdateMeta( $data['id'], 'altText', $data['value'] );
				break;
			case 'saveFilename':
				$filename = $optimizer->_updateFilename(
					$data['id'],
					array(
						'internalId' => $data['id'],
						'filename'   => $data['value'],
					)
				);
				$return   = array( 'filename' => $filename );

				$optimizer->getAndUpdateMeta( $data['id'], 'filename', $filename );
				break;
			default:
				$return = array( 'error' => 'Invalid action' );
				break;
		}

		return new WP_REST_Response( $return, 200 );
	}

	public function image_query(): WP_REST_Response {
		$totalImages = imageseo_get_service( 'QueryImages' )->getTotalImages(
			array(
				'withCache'  => false,
				'forceQuery' => true,
			)
		);
		$totalNoAlt  = imageseo_get_service( 'QueryImages' )->getNumberImageNonOptimizeAlt(
			array(
				'withCache'  => false,
				'forceQuery' => true,
			)
		);

		return new WP_REST_Response(
			array(
				'totalImages' => $totalImages,
				'totalNoAlt'  => $totalNoAlt,
			),
			200
		);
	}

	public function start_bulk_optimizer(): WP_REST_Response {
		$bulkOptimizer = imageseo_get_service( 'BulkOptimizer' );
		$data          = $bulkOptimizer->start();

		return new WP_REST_Response( $data, 200 );
	}

	public function get_bulk_optimizer_status(): WP_REST_Response {
		$bulkOptimizer = imageseo_get_service( 'BulkOptimizer' );
		$data          = $bulkOptimizer->getStatus();

		return new WP_REST_Response( $data, 200 );
	}

	public function stop_bulk_optimizer(): WP_REST_Response {
		$bulkOptimizer = imageseo_get_service( 'BulkOptimizer' );
		$data          = $bulkOptimizer->stop();

		return new WP_REST_Response( $data, 200 );
	}

	public function get_optimizer_errors(): WP_REST_Response {
		$bulkOptimizer = imageseo_get_service( 'BulkOptimizer' );
		$data          = $bulkOptimizer->getErrors();

		return new WP_REST_Response( $data, 200 );
	}

	public function get_debug_info(): WP_REST_Response {
		$bulkOptimizer = imageseo_get_service( 'BulkOptimizer' );
		$data          = $bulkOptimizer->getDebug();

		return new WP_REST_Response( $data, 200 );
	}

	private function sanitize_settings( $settings ): array {
		$options = $this->convert_to_camel_case( imageseo_get_options() );
		foreach ( $settings as $key => $value ) {
			switch ( $key ) {
				case 'apiKey':
				case 'api_key':
					$options['api_key'] = sanitize_text_field( $value );
					$options['apiKey']  = sanitize_text_field( $value );
					break;
				case 'allowed':
					$options['allowed'] = (bool) $value;
					break;
				case 'active_alt_write_upload':
				case 'activeAltWriteUpload':
					$options['activeAltWriteUpload']    = (bool) $value;
					$options['active_alt_write_upload'] = (bool) $value;
					break;
				case 'activeRenameWriteUpload':
				case 'active_rename_write_upload':
					$options['activeRenameWriteUpload']    = (bool) $value;
					$options['active_rename_write_upload'] = (bool) $value;
					break;
				case 'optimizeTitle':
				case 'optimizeCaption':
				case 'activeOptimizeTitle':
				case 'activeOptimizeCaption':
					$options[ $key ] = (bool) $value;
					break;
				case 'default_language_ia':
				case 'defaultLanguageIa':
					$options['default_language_ia'] = sanitize_text_field( $value );
					$options['defaultLanguageIa']   = sanitize_text_field( $value );
					break;
				case 'alt_template_default':
				case 'altTemplateDefault':
					$options['alt_template_default'] = sanitize_text_field( $value );
					$options['altTemplateDefault']   = sanitize_text_field( $value );
					break;
				case 'social_media_post_types':
				case 'socialMediaPostTypes':
					$options['social_media_post_types'] = array_map( 'sanitize_text_field', $value );
					$options['socialMediaPostTypes']    = array_map( 'sanitize_text_field', $value );
					break;
				case 'social_media_type':
				case 'socialMediaType':
					$options['social_media_type'] = array_map( 'sanitize_text_field', $value );
					$options['socialMediaType']   = array_map( 'sanitize_text_field', $value );
					break;
				case 'altFilter':
					$options['altFilter'] = sanitize_text_field( $value );
					break;
				case 'altFill':
					$options['altFill'] = sanitize_text_field( $value );
					break;
				case 'optimizeAlt':
					$options['optimizeAlt'] = (bool) $value;
					break;
				case 'optimizeFile':
					$options['optimizeFile'] = (bool) $value;
					break;
				case 'language':
					$options['language'] = sanitize_text_field( $value );
					break;
				case 'social_media_settings':
				case 'socialMediaSettings':
					$values = array(
						'layout'                 => sanitize_text_field( $value['layout'] ),
						'textColor'              => sanitize_hex_color( $value['textColor'] ),
						'contentBackgroundColor' => sanitize_hex_color( $value['contentBackgroundColor'] ),
						'starColor'              => sanitize_hex_color( $value['starColor'] ),
						'visibilitySubTitle'     => (bool) $value['visibilitySubTitle'],
						'visibilitySubTitleTwo'  => (bool) $value['visibilitySubTitleTwo'],
						'visibilityRating'       => (bool) $value['visibilityRating'],
						'visibilityAvatar'       => (bool) $value['visibilityAvatar'],
						'logoUrl'                => esc_url( $value['logoUrl'] ),
						'defaultBgImg'           => esc_url( $value['defaultBgImg'] ),
						'textAlignment'          => sanitize_text_field( $value['textAlignment'] ),
					);

					$options['social_media_settings'] = $values;
					$options['socialMediaSettings']   = $values;
					break;
			}
		}
		return $options;
	}

	public function check_image( $request ) {
		$data = $request->get_json_params();
		$id   = $data['id'] ?? '';
		$url  = $data['url'] ?? '';

		if ( empty( $id ) && empty( $url ) ) {
			return new WP_REST_Response(
				array(
					'message' => __( 'Missing required fields', 'imageseo' ),
				),
				400
			);
		}

		$meta = get_post_meta( $id, AttachmentMeta::REPORT, true );
		$url  = wp_get_attachment_url( $id );
		return new WP_REST_Response( $this->convert_to_camel_case( array_merge( $meta, array( 'url' => $url ) ) ), 200 );
	}

	private function convert_to_camel_case( $options ): array {
		$camelCased = array();
		foreach ( $options as $key => $value ) {
			// Always keep the original key. This array is also what
			// update_settings() saves back, and readers use BOTH snake_case
			// and camelCase spellings — dropping the originals silently
			// destroyed snake-keyed options (api_key included) on every save.
			$camelCased[ $key ] = $value;

			// strpos() returns false (never -1) when there is no underscore —
			// the old `=== -1` check made every key take the conversion path.
			if ( strpos( $key, '_' ) === false ) {
				continue;
			}

			$camelCaseKey                = lcfirst( str_replace( '_', '', ucwords( $key, '_' ) ) );
			$camelCased[ $camelCaseKey ] = $value;
		}

		return $camelCased;
	}
}
