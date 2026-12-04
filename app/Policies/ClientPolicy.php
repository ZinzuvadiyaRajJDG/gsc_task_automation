<?php

namespace App\Policies;

use App\Models\Client;
use App\Models\User;

class ClientPolicy
{
    public function viewAny(User $user): bool
    {
        return true; // lists are scoped via Client::accessibleBy()
    }

    public function view(User $user, Client $client): bool
    {
        return $user->canAccessClient($client);
    }

    /** Collect/refresh source data for a client (a permitted analysis action). */
    public function fetchData(User $user, Client $client): bool
    {
        return $client->isActive() && $user->canAccessClient($client);
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, Client $client): bool
    {
        return $user->isAdmin();
    }

    /** Activate/deactivate, automation toggle, GSC connect/disconnect. */
    public function manage(User $user, Client $client): bool
    {
        return $user->isAdmin();
    }
}
