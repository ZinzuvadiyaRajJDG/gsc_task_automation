<?php

namespace App\Services\Gsc;

use App\Exceptions\GscException;
use App\Models\Client;
use App\Models\GscConnection;
use App\Services\ActivityLogger;

/** Connect / verify / disconnect a client's Search Console property. */
class ConnectionManager
{
    public function __construct(private GscTransport $transport, private ActivityLogger $log) {}

    /** Draft (unsaved) connection for listing properties with a given method. */
    public function draft(Client $client, string $method): GscConnection
    {
        $existing = $client->gscConnection;
        if ($existing && $existing->auth_type === $method) {
            return $existing;
        }

        return new GscConnection(['client_id' => $client->id, 'auth_type' => $method, 'status' => GscConnection::STATUS_NOT_CONNECTED]);
    }

    /**
     * Properties the credentials can access (permission 'siteUnverifiedUser' is not usable).
     *
     * @return array<int,array{siteUrl:string,permissionLevel:string,usable:bool}>
     */
    public function listProperties(Client $client, string $method): array
    {
        $sites = $this->transport->listSites($this->draft($client, $method));

        return collect($sites)->map(fn ($s) => $s + ['usable' => $s['permissionLevel'] !== 'siteUnverifiedUser'])
            ->sortBy('siteUrl')->values()->all();
    }

    /**
     * Save the chosen property after re-verifying it against Google (never trusting the posted value).
     *
     * @throws GscException
     */
    public function connect(Client $client, string $method, string $property, ?int $userId = null): GscConnection
    {
        $sites = collect($this->listProperties($client, $method));
        $site = $sites->firstWhere('siteUrl', $property);
        if (! $site) {
            throw new GscException('That property is not accessible with these credentials.', 'permission');
        }
        if (! $site['usable']) {
            throw new GscException('The credentials only have unverified access to this property. Grant at least Restricted user access in Search Console.', 'permission');
        }

        $conn = $this->draft($client, $method);
        $conn->fill([
            'client_id' => $client->id, 'auth_type' => $method, 'status' => GscConnection::STATUS_CONNECTED,
            'property_identifier' => $property, 'permission_level' => $site['permissionLevel'],
            'connected_at' => now(), 'last_error' => null, 'scopes' => implode(' ', config('gsc.scopes')),
        ])->save();
        $client->update(['gsc_property' => $property]);
        $client->setRelation('gscConnection', $conn);

        $this->log->log('gsc.connected', 'success', "Search Console connected: {$property}", ['method' => $method, 'permission' => $site['permissionLevel']], $client, $conn, $userId);

        return $conn;
    }

    /** Live check: property still listed AND a minimal Search Analytics request succeeds. */
    public function test(Client $client, ?int $userId = null): GscConnection
    {
        $conn = $client->gscConnection;
        if (! $conn || ! $conn->property_identifier) {
            throw new GscException('Search Console is not connected for this client.', 'config');
        }

        try {
            $sites = collect($this->transport->listSites($conn));
            if (! $sites->contains('siteUrl', $conn->property_identifier)) {
                throw new GscException('The property is no longer accessible to these credentials.', 'permission');
            }
            $end = DateRangeValidator::latestFinalDate()->toDateString();
            $this->transport->query($conn, $conn->property_identifier, [
                'startDate' => $end, 'endDate' => $end, 'dimensions' => [], 'type' => 'web', 'rowLimit' => 1, 'startRow' => 0, 'dataState' => 'all',
            ]);
        } catch (GscException $e) {
            $conn->forceFill([
                'status' => $e->kind === 'auth' ? GscConnection::STATUS_REVOKED : ($e->isAuthProblem() ? GscConnection::STATUS_ERROR : $conn->status),
                'last_test_ok' => false, 'last_tested_at' => now(), 'last_error' => mb_substr($e->getMessage(), 0, 500),
            ])->save();
            $this->log->log('gsc.test_failed', 'failure', 'Search Console connection test failed', ['error' => $e->getMessage(), 'kind' => $e->kind], $client, $conn, $userId);
            throw $e;
        }

        $conn->forceFill(['status' => GscConnection::STATUS_CONNECTED, 'last_test_ok' => true, 'last_tested_at' => now(), 'last_error' => null])->save();
        $this->log->log('gsc.test_passed', 'success', 'Search Console connection test passed', [], $client, $conn, $userId);

        return $conn;
    }

    public function disconnect(Client $client, ?int $userId = null): void
    {
        $conn = $client->gscConnection;
        if ($conn) {
            $conn->forceFill([
                'status' => GscConnection::STATUS_NOT_CONNECTED, 'property_identifier' => null, 'permission_level' => null,
                'refresh_token' => null, 'access_token' => null, 'access_token_expires_at' => null,
                'last_error' => null, 'last_test_ok' => null,
            ])->save();
        }
        $client->update(['gsc_property' => null]);
        $this->log->log('gsc.disconnected', 'success', 'Search Console disconnected', [], $client, null, $userId);
    }
}
