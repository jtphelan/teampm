<?php

namespace App\Policies\Concerns;

use App\Models\User;

trait ChecksProjectAccess
{
    /**
     * Admins may access every project; everyone else only the projects they are members of.
     */
    protected function canAccessProject(User $user, int $projectId): bool
    {
        return $user->isAdmin() || $user->projects()->whereKey($projectId)->exists();
    }
}
