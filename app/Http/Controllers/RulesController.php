<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\SeoRuleChange;
use App\Services\Analysis\RuleSet;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Step 15: editable detection rules (administrators only - enforced by the `admin` route middleware). */
class RulesController extends Controller
{
    public function __construct(private RuleSet $rules) {}

    public function show(Request $request)
    {
        [$scope, $client] = $this->scope($request);

        return view('settings.rules', [
            'scope' => $scope,
            'client' => $client,
            'clients' => Client::orderBy('name')->get(['id', 'name']),
            'definitions' => RuleSet::definitions(),
            'effective' => $this->rules->effective($client),
            'sources' => $client ? $this->rules->sources($client) : $this->globalSources(),
            'globalValues' => $this->rules->global(),
            'categories' => config('seo.categories'),
            'history' => SeoRuleChange::with('user')->where('scope_key', $scope)->latest('id')->limit(25)->get(),
            'overrideCount' => $client ? count($this->rules->stored($scope)) : count($this->rules->stored('global')),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        [$scope, $client] = $this->scope($request);
        $input = $request->input('rules', []);
        // Unchecked checkboxes are absent from the request: an empty category list is a valid choice.
        $input['enabled_categories'] = (array) ($input['enabled_categories'] ?? []);

        $base = $client ? $this->rules->global() : RuleSet::defaults();
        [$clean, $errors] = $this->rules->validate($input, $base);
        if ($errors) {
            return back()->withErrors($errors)->withInput();
        }

        $changes = $this->rules->save($scope, $clean, $request->user());

        return redirect()->route('settings.rules', $client ? ['scope' => $client->id] : [])
            ->with('status', $changes ? 'Rules saved ('.count($changes).' changed). New analyses use them; past analyses keep their own snapshot.' : 'No changes to save.');
    }

    public function restore(Request $request): RedirectResponse
    {
        [$scope, $client] = $this->scope($request);
        $n = $this->rules->restore($scope, $request->user());

        return redirect()->route('settings.rules', $client ? ['scope' => $client->id] : [])
            ->with('status', $n ? ($client ? 'Client overrides removed; this client now uses the global rules.' : 'Global rules restored to the built-in defaults.') : 'Nothing to restore.');
    }

    /** @return array{0:string,1:?Client} */
    private function scope(Request $request): array
    {
        $id = $request->input('scope', $request->query('scope'));
        if ($id !== null && $id !== '' && $id !== 'global') {
            $client = Client::findOrFail((int) $id);

            return [(string) $client->id, $client];
        }

        return ['global', null];
    }

    private function globalSources(): array
    {
        $stored = $this->rules->stored('global');

        return collect(array_keys(RuleSet::definitions()))->mapWithKeys(fn ($k) => [$k => array_key_exists($k, $stored) ? 'global' : 'default'])->all();
    }
}
