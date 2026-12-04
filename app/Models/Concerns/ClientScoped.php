<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/** Data isolation: limit a query to rows belonging to clients the user may access (admins: all). */
trait ClientScoped
{
    public function scopeAccessibleBy(Builder $q, User $user): Builder
    {
        if ($user->isAdmin()) {
            return $q;
        }

        return $q->whereIn($this->getTable().'.client_id', $user->clients()->select('clients.id'));
    }
}
