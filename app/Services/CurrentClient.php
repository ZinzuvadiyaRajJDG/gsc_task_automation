<?php

namespace App\Services;

use App\Models\Client;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Resolves the client selected in the header (?client= → session), limited to what the user may access. */
class CurrentClient
{
    /** @return Collection<int,Client> */
    public function options(User $user): Collection
    {
        return Client::accessibleBy($user)->orderBy('name')->get(['id', 'name', 'status']);
    }

    public function resolve(Request $request, User $user, bool $activeOnly = false): ?Client
    {
        $query = Client::accessibleBy($user)->with('gscConnection');
        if ($activeOnly) {
            $query->active();
        }

        $id = $request->query('client');
        if ($id !== null && ctype_digit((string) $id)) {
            $client = (clone $query)->whereKey((int) $id)->first();
            if ($client) {
                $request->session()->put('client_id', $client->id);

                return $client;
            }
        }

        if ($sid = $request->session()->get('client_id')) {
            $client = (clone $query)->whereKey($sid)->first();
            if ($client) {
                return $client;
            }
        }

        return $query->orderBy('name')->first();
    }
}
