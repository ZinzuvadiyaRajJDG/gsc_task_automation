<?php

namespace App\Services\Gsc;

use App\Exceptions\GscException;
use App\Models\GscConnection;
use App\Services\AppSettings;
use Google\Client;
use GuzzleHttp\Client as GuzzleClient;

/** Builds an authenticated Google\Client for a connection (service account or OAuth, read-only scope). */
class GoogleClientFactory
{
    public function __construct(private AppSettings $settings) {}

    public function serviceAccountCredentials(): ?array
    {
        $json = $this->settings->get('gsc.service_account');
        $data = $json ? json_decode($json, true) : null;

        return is_array($data) && ($data['type'] ?? null) === 'service_account' ? $data : null;
    }

    public function oauthConfig(): ?array
    {
        $id = $this->settings->get('gsc.oauth_client_id');
        $secret = $this->settings->get('gsc.oauth_client_secret');

        return filled($id) && filled($secret) ? ['client_id' => $id, 'client_secret' => $secret] : null;
    }

    public function base(): Client
    {
        $client = new Client;
        $client->setScopes(config('gsc.scopes'));
        $client->setApplicationName(config('app.name'));
        $client->setHttpClient(new GuzzleClient(['timeout' => config('gsc.http_timeout'), 'connect_timeout' => 15]));

        return $client;
    }

    public function oauthClient(string $redirectUri): Client
    {
        $cfg = $this->oauthConfig() ?? throw new GscException('Google OAuth client ID/secret are not configured (Settings → GSC Integration).', 'config');
        $client = $this->base();
        $client->setClientId($cfg['client_id']);
        $client->setClientSecret($cfg['client_secret']);
        $client->setRedirectUri($redirectUri);
        $client->setAccessType('offline');
        $client->setPrompt('consent');
        $client->setIncludeGrantedScopes(false);

        return $client;
    }

    public function forConnection(GscConnection $connection): Client
    {
        if ($connection->auth_type === GscConnection::AUTH_SERVICE_ACCOUNT) {
            $creds = $this->serviceAccountCredentials()
                ?? throw new GscException('No service account key is configured (Settings → GSC Integration).', 'config');
            $client = $this->base();
            $client->setAuthConfig($creds);

            return $client;
        }

        $client = $this->oauthClient(route('gsc.oauth.callback'));
        $refresh = $connection->refresh_token
            ?? throw new GscException('Google authorization is missing. Reconnect the client.', 'auth');

        // Refresh automatically; a revoked/expired grant surfaces as an auth problem (never retried blindly).
        $token = $client->fetchAccessTokenWithRefreshToken($refresh);
        if (isset($token['error'])) {
            $kind = in_array($token['error'], ['invalid_grant', 'unauthorized_client', 'invalid_client'], true) ? 'auth' : 'transient';
            throw new GscException('Google authorization failed: '.($token['error_description'] ?? $token['error']), $kind);
        }
        $client->setAccessToken($token);
        $connection->forceFill([
            'access_token' => $token['access_token'] ?? null,
            'access_token_expires_at' => isset($token['expires_in']) ? now()->addSeconds((int) $token['expires_in']) : null,
        ])->save();

        return $client;
    }
}
