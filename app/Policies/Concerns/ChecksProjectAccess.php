<?php

namespace App\Policies\Concerns;

use App\Models\User;

trait ChecksProjectAccess
{
    /**
     * Admins may access every project; everyone else only the projects they are members of. During a web request the
     * membership is looked up once per user and project (see ProjectMembershipCache).
     */
    protected function canAccessProject(User $user, int $projectId): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return app(ProjectMembershipCache::class)->remember(
            $user->getKey(),
            $projectId,
            fn (): bool => $user->projects()->whereKey($projectId)->exists(),
        );
    }
}
