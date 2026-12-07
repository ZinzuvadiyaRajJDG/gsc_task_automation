<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Services\ClientDataCleaner;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Settings -> Client data: clear one client's tasks and opportunities (administrators only, via the `admin` middleware). */
class ClientDataController extends Controller
{
    public function __construct(private ClientDataCleaner $cleaner) {}

    public function show(Request $request): View
    {
        $clients = Client::orderBy('name')->get(['id', 'name']);
        $client = $request->filled('client') ? $clients->firstWhere('id', (int) $request->query('client')) : null;

        return view('settings.client-data', [
            'clients' => $clients,
            'client' => $client,
            'summary' => $client ? $this->cleaner->summary($client) : null,
            'busy' => $client ? $this->cleaner->busyReason($client) : null,
        ]);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'confirm_name' => ['required', 'string', 'max:255'],
            'include_history' => ['nullable', 'boolean'],
        ]);
        $client = Client::findOrFail($data['client_id']);
        $back = redirect()->route('settings.client-data', ['client' => $client->id]);

        if (trim($data['confirm_name']) !== $client->name) {
            return $back->withErrors(['confirm_name' => 'Type the client name exactly as shown to confirm.'])->withInput();
        }
        if ($reason = $this->cleaner->busyReason($client)) {
            return $back->with('error', $reason);
        }

        $deleted = $this->cleaner->clear($client, (bool) ($data['include_history'] ?? false), $request->user());

        return $back->with('status', "{$client->name} cleared: {$deleted['tasks']} task(s) and {$deleted['opportunities']} opportunity(ies) removed"
            .(($data['include_history'] ?? false) ? ", plus {$deleted['analyses']} analysis run(s) and {$deleted['fetches']} Search Console fetch(es)" : '')
            .'. Run a new analysis for a fresh search.');
    }
}
