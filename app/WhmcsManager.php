<?php

namespace App;

use DarthSoup\WhmcsApi\Client;

class WhmcsManager
{
    public $config = [];

    public function __construct($config = [])
    {
        $this->config = $config;
    }

    /**
     * A WHMCS API client for this team's settings (darthsoup/php-whmcs-api 1.x: the client is configured directly,
     * the old whmcs.* config keys are not read any more).
     */
    public function client(): Client
    {
        $client = new Client();
        // url() appends /includes/api.php itself.
        $client->url(self::normalizeUrl((string) ($this->config['whmcs_url'] ?? '')));

        if (($this->config['whmcs_auth_type'] ?? '') === 'password') {
            // The library sends md5(password), as WHMCS expects.
            $client->authenticate((string) ($this->config['whmcs_username'] ?? ''), (string) ($this->config['whmcs_password'] ?? ''), Client::AUTH_LOGIN_CREDENTIALS);
        } else {
            $client->authenticate((string) ($this->config['whmcs_api_identifier'] ?? ''), (string) ($this->config['whmcs_api_secret'] ?? ''), Client::AUTH_API_CREDENTIALS);
        }

        return $client;
    }

    /**
     * "members.example.com" or "https://members.example.com/" -> "https://members.example.com". Without a scheme
     * the client reads the value as a path and fails with "Host can not be empty".
     */
    public static function normalizeUrl(string $url): string
    {
        $url = trim($url);
        if ($url !== '' && !preg_match('~^https?://~i', $url)) {
            $url = 'https://' . ltrim($url, '/');
        }

        return rtrim($url, '/');
    }

    public function getProducts()
    {
        return $this->client()->orders()->getProducts();
    }
}
