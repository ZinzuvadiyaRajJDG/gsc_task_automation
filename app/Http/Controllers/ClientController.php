<?php

namespace App\Http\Controllers;

use App\Http\Requests\ClientRequest;
use App\Models\Client;
use App\Models\GscConnection;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Gsc\GoogleClientFactory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ClientController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', Client::class);

        $q = Client::accessibleBy($request->user())->with('gscConnection');

        if ($s = trim((string) $request->query('search'))) {
            $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('website_url', 'like', "%{$s}%")->orWhere('gsc_property', 'like', "%{$s}%"));
        }
        if (in_array($status = $request->query('status'), [Client::STATUS_ACTIVE, Client::STATUS_INACTIVE], true)) {
            $q->where('status', $status);
        }
        if ($conn = $request->query('connection')) {
            $conn === GscConnection::STATUS_NOT_CONNECTED
                ? $q->whereDoesntHave('gscConnection', fn ($c) => $c->where('status', '!=', GscConnection::STATUS_NOT_CONNECTED))
                : $q->whereHas('gscConnection', fn ($c) => $c->where('status', $conn));
        }
        if (in_array($auto = $request->query('automation'), ['on', 'off'], true)) {
            $q->where('automation_enabled', $auto === 'on');
        }

        $sorts = ['name', 'created_at', 'last_data_fetch_at', 'last_analysis_at', 'id'];
        $sort = in_array($request->query('sort'), $sorts, true) ? $request->query('sort') : 'name';
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';

        return view('clients.index', [
            'clients' => $q->orderBy($sort, $dir)->paginate(15)->withQueryString(),
            'sort' => $sort, 'dir' => $dir,
        ]);
    }

    public function create()
    {
        $this->authorize('create', Client::class);

        return view('clients.form', ['client' => new Client, 'members' => $this->members(), 'assigned' => []]);
    }

    public function store(ClientRequest $request, ActivityLogger $log): RedirectResponse
    {
        $data = $request->validated();
        $client = Client::create([
            'name' => $data['name'], 'website_url' => $data['website_url'], 'website_host' => $data['website_host'],
            'notes' => $data['notes'] ?? null, 'status' => Client::STATUS_ACTIVE, 'created_by' => $request->user()->id,
        ]);
        $client->users()->sync($data['users'] ?? []);
        $log->log('client.created', 'success', "Client created: {$client->name}", ['website' => $client->website_url], $client, $client);

        return redirect()->route('clients.show', $client)->with('status', 'Client created. Connect Google Search Console to start collecting data.');
    }

    public function show(Client $client, GoogleClientFactory $google)
    {
        $this->authorize('view', $client);
        $client->load(['gscConnection', 'users']);

        return view('clients.show', [
            'client' => $client,
            'runs' => $client->fetchRuns()->latest('id')->limit(8)->get(),
            'serviceAccountEmail' => $google->serviceAccountCredentials()['client_email'] ?? null,
            'oauthConfigured' => $google->oauthConfig() !== null,
        ]);
    }

    public function edit(Client $client)
    {
        $this->authorize('update', $client);

        return view('clients.form', ['client' => $client, 'members' => $this->members(), 'assigned' => $client->users()->pluck('users.id')->all()]);
    }

    public function update(ClientRequest $request, Client $client, ActivityLogger $log): RedirectResponse
    {
        $data = $request->validated();
        $client->update(['name' => $data['name'], 'website_url' => $data['website_url'], 'website_host' => $data['website_host'], 'notes' => $data['notes'] ?? null]);
        $client->users()->sync($data['users'] ?? []);
        $log->log('client.updated', 'success', "Client updated: {$client->name}", [], $client, $client);

        return redirect()->route('clients.show', $client)->with('status', 'Client updated.');
    }

    /** Deactivation preserves every record; the client simply stops being eligible for new work. */
    public function toggleStatus(Client $client, ActivityLogger $log): RedirectResponse
    {
        $this->authorize('manage', $client);
        $client->status = $client->isActive() ? Client::STATUS_INACTIVE : Client::STATUS_ACTIVE;
        if (! $client->isActive()) {
            $client->automation_enabled = false;
        }
        $client->save();
        $log->log($client->isActive() ? 'client.activated' : 'client.deactivated', 'success', "Client {$client->status}: {$client->name}", [], $client, $client);

        return back()->with('status', $client->isActive() ? 'Client activated.' : 'Client deactivated. All data has been preserved.');
    }

    public function toggleAutomation(Client $client, ActivityLogger $log): RedirectResponse
    {
        $this->authorize('manage', $client);
        if (! $client->isActive()) {
            return back()->with('error', 'Activate the client before enabling automation.');
        }
        $client->automation_enabled = ! $client->automation_enabled;
        $client->save();
        $log->log('client.automation_toggled', 'success', 'Automation '.($client->automation_enabled ? 'enabled' : 'disabled').": {$client->name}", [], $client, $client);

        return back()->with('status', 'Automation '.($client->automation_enabled ? 'enabled' : 'disabled').' for this client.');
    }

    private function members()
    {
        return User::where('role', User::ROLE_MEMBER)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'email']);
    }
}
