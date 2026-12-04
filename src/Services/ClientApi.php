<?php

namespace ImageSeoWP\Services;

if (!defined('ABSPATH')) {
    exit;
}

use ImageSeo\Client\Client;

class ClientApi
{
    protected $client = null;
	public $optionService;
    public function __construct()
    {
        $this->optionService = imageseo_get_service('Option');
    }

    /**
     * The API key for dashboard/owner requests. The key was historically
     * stored under two option names ('api_key' and 'apiKey') read by
     * different code paths, so a partial write could leave one spelling
     * missing or stale. Prefer 'api_key', fall back to 'apiKey'.
     */
    private function getDashboardApiKey()
    {
        $key = $this->optionService->getOption('api_key');
        if (empty($key)) {
            $key = $this->optionService->getOption('apiKey');
        }

        return $key;
    }

    /** The other spelling's key, if it differs — used for the owner-lookup retry. */
    private function getAlternateApiKey($usedKey)
    {
        $candidates = [
            $this->optionService->getOption('apiKey'),
            $this->optionService->getOption('api_key'),
        ];
        foreach ($candidates as $candidate) {
            if (!empty($candidate) && $candidate !== $usedKey) {
                return $candidate;
            }
        }

        return null;
    }

    /** Persist a proven-working key under BOTH option names (self-heal). */
    private function healApiKeyOptions($workingKey)
    {
        $options = $this->optionService->getOptions();
        $options['api_key'] = $workingKey;
        $options['apiKey'] = $workingKey;
        $this->optionService->setOptions($options);
    }

    public function getHeaders($apiKey = null)
    {
        $headers = [
            'Content-Type' => 'application/json',
        ];

        if ($apiKey) {
            $headers['Authorization'] = $apiKey;
        } else {
            $headers['Authorization'] = $this->getDashboardApiKey();
        }

        return $headers;
    }

    /**
     * @return ImageSeo\Client\Client
     */
    public function getClient($apiKey = null)
    {
        if (null === $apiKey) {
            $apiKey = $this->getDashboardApiKey();
        }

        $options = [];
        if (defined('IMAGESEO_API_URL')) {
            $options['host'] = IMAGESEO_API_URL;
        }

        if ($this->client) {
            return $this->client;
        }

        $this->client = new Client($apiKey, $options);
        return $this->client;
    }

    /**
     * @param string $apiKey
     *
     * @return array
     */
    public function getOwnerByApiKey()
    {
        $key = $this->getDashboardApiKey();
        if (!$key) {
            return null;
        }

        $body = $this->fetchOwner($key);
        if (null !== $body) {
            return $body;
        }

        // The stored key for this path may be stale while the other
        // spelling's key is the valid one — retry with it and persist it
        // under both names if it works (self-heal for diverged installs).
        $altKey = $this->getAlternateApiKey($key);
        if ($altKey) {
            $body = $this->fetchOwner($altKey);
            if (null !== $body) {
                $this->healApiKeyOptions($altKey);

                return $body;
            }
        }

        return null;
    }

    /** One owner lookup; null unless the response contains user+project. */
    private function fetchOwner($apiKey)
    {
        try {
            $response = wp_remote_get(IMAGESEO_API_URL . '/projects/owner', [
                'headers' => $this->getHeaders($apiKey),
                'timeout' => 50,
            ]);
            $body = json_decode(wp_remote_retrieve_body($response), true);
        } catch (\Exception $e) {
            return null;
        }

		if(!isset($body['user']) || !isset($body['project'])){
			return null;
		}

        return $body;
    }

    /**
     * @param string $apiKey
     *
     * @return array
     */
    public function validateApiKey($apiKey = null)
    {
        try {
            $headers = $this->getHeaders();
            $headers['Authorization'] = $apiKey;

            $response = wp_remote_get(IMAGESEO_API_URL . '/projects/owner', [
                'headers' => $headers,
                'timeout' => 50,
            ]);
            $body = json_decode(wp_remote_retrieve_body($response), true);
        } catch (\Exception $e) {
            return null;
        }

		if(!isset($body['user']) || !isset($body['project'])){
			return null;
		}

        return $body;
    }

    /**
     * @return array
     */
    public function getLanguages()
    {
        $apiKey = $this->getDashboardApiKey();

        return $this->getClient($apiKey)->getResource('Languages')->getLanguages();
    }

    /**
     * @param array $data
     *
     * @return Image
     */
    public function generateSocialMediaImage($data)
    {
        if (!$this->getDashboardApiKey()) {
            return null;
        }

        list($body) = $this->getClient()->getResource('SocialMedia')->generateSocialMediaImage($data);

        return $body;
    }
}
