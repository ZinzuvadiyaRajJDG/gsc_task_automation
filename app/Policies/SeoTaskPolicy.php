<?php

namespace App\Policies;

use App\Models\SeoTask;
use App\Models\User;

/** Tasks inherit client data isolation. Only people (never the AI) can review; reopening is administrator-only. */
class SeoTaskPolicy
{
    public function viewAny(User $user): bool
    {
        return true; // lists are scoped via SeoTask::accessibleBy()
    }

    public function view(User $user, SeoTask $task): bool
    {
        return $user->canAccessClient($task->client_id);
    }

    public function review(User $user, SeoTask $task): bool
    {
        return $this->view($user, $task);
    }

    public function assign(User $user, SeoTask $task): bool
    {
        return $this->view($user, $task);
    }

    public function reopen(User $user, SeoTask $task): bool
    {
        return $user->isAdmin();
    }

    /** Deleting a task is administrator-only. */
    public function delete(User $user, SeoTask $task): bool
    {
        return $user->isAdmin();
    }
}
