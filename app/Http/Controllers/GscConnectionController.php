<?php

namespace App\Http\Controllers;

use App\Exceptions\GscException;
use App\Models\Client;
use App\Models\GscConnection;
use App\Services\ActivityLogger;
use App\Services\Gsc\ConnectionManager;
use App\Services\Gsc\GoogleClientFactory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class GscConnectionController extends Controller
{
    public function __construct(private ConnectionManager $manager, private GoogleClientFactory $google) {}

    public function properties(Request $request, Client $client)
    {
        $this->authorize('manage', $client);
        $method = $request->query('method') === 'oauth' ? 'oauth' : 'service_account';

        $sites = [];
        $error = null;
        try {
            $sites = $this->manager->listProperties($client, $method);
        } catch (GscException $e) {
            $error = $e->getMessage();
        }

        return view('clients.gsc-properties', compact('client', 'method', 'sites', 'error') + [
            'serviceAccountEmail' => $this->google->serviceAccountCredentials()['client_email'] ?? null,
        ]);
    }

    public function selectProperty(Request $request, Client $client): RedirectResponse
    {
        $this->authorize('manage', $client);
        $data = $request->validate(['method' => ['required', 'in:service_account,oauth'], 'property' => ['required', 'string', 'max:255']]);

        try {
            $this->manager->connect($client, $data['method'], $data['property'], $request->user()->id);
            $this->manager->test($client, $request->user()->id);
        } catch (GscException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('clients.show', $client)->with('status', 'Search Console connected and verified with a live request.');
    }

    public function test(Request $request, Client $client): RedirectResponse
    {
        $this->authorize('manage', $client);
        try {
            $this->manager->test($client, $request->user()->id);
        } catch (GscException $e) {
            return back()->with('error', 'Connection test failed: '.$e->getMessage());
        }

        return back()->with('status', 'Connection test passed: the property is accessible and the Search Analytics API responded.');
    }

    public function disconnect(Request $request, Client $client): RedirectResponse
    {
        $this->authorize('manage', $client);
        $this->manager->disconnect($client, $request->user()->id);

        return back()->with('status', 'Search Console disconnected. Previously collected data was kept.');
    }

    public function oauthRedirect(Request $request, Client $client): RedirectResponse
    {
        $this->authorize('manage', $client);
        try {
            $g = $this->google->oauthClient(route('gsc.oauth.callback'));
        } catch (GscException $e) {
            return redirect()->route('clients.show', $client)->with('error', $e->getMessage());
        }

        $state = Str::random(40);
        $request->session()->put('gsc_oauth', ['state' => $state, 'client_id' => $client->id]);
        $g->setState($state);

        return redirect()->away($g->createAuthUrl());
    }

    public function oauthCallback(Request $request, ActivityLogger $log): RedirectResponse
    {
        $flow = $request->session()->pull('gsc_oauth');
        $client = $flow ? Client::find($flow['client_id']) : null;

        // CSRF protection for the OAuth round trip: the state must match what we issued for this session.
        if (! $flow || ! $client || ! hash_equals($flow['state'], (string) $request->query('state'))) {
            abort(403, 'Invalid or expired authorization state. Start the connection again.');
        }
        $this->authorize('manage', $client);

        if ($request->query('error') || ! $request->query('code')) {
            $log->log('gsc.oauth_denied', 'failure', 'Google authorization was not granted', ['error' => $request->query('error')], $client);

            return redirect()->route('clients.show', $client)->with('error', 'Google authorization was not granted.');
        }

        try {
            $g = $this->google->oauthClient(route('gsc.oauth.callback'));
            $token = $g->fetchAccessTokenWithAuthCode($request->query('code'));
        } catch (\Throwable $e) {
            return redirect()->route('clients.show', $client)->with('error', 'Could not complete Google authorization.');
        }

        if (isset($token['error']) || empty($token['refresh_token'])) {
            return redirect()->route('clients.show', $client)->with('error', 'Google did not return an offline refresh token. Remove this app from your Google account permissions and authorize again.');
        }

        $scopes = (string) ($token['scope'] ?? '');
        if (! str_contains($scopes, 'webmasters.readonly')) {
            return redirect()->route('clients.show', $client)->with('error', 'The read-only Search Console permission was not granted.');
        }

        GscConnection::updateOrCreate(['client_id' => $client->id], [
            'auth_type' => GscConnection::AUTH_OAUTH, 'status' => GscConnection::STATUS_NOT_CONNECTED, 'property_identifier' => null,
            'refresh_token' => $token['refresh_token'], 'access_token' => $token['access_token'] ?? null,
            'access_token_expires_at' => isset($token['expires_in']) ? now()->addSeconds((int) $token['expires_in']) : null,
            'scopes' => $scopes, 'last_error' => null,
        ]);
        $log->log('gsc.oauth_authorized', 'success', 'Google authorization granted (read-only)', [], $client);

        return redirect()->route('gsc.properties', ['client' => $client, 'method' => 'oauth']);
    }
}
