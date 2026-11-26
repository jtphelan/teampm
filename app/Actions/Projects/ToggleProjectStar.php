<?php

namespace App\Actions\Projects;

use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class ToggleProjectStar
{
    /**
     * Star or unstar a project for the user, returning whether it is now starred. A member's star lives on their
     * membership row; an admin's row exists only while the project is starred.
     *
     * @throws AuthorizationException when the user may not view the project
     */
    public function handle(Project $project, User $user): bool
    {
        Gate::forUser($user)->authorize('star', $project);

        $members = $project->members();
        $row = $members->newPivotQuery()->where('user_id', $user->getKey())->first(['starred_at']);

        if ($row === null) {
            $members->attach($user->getKey(), ['starred_at' => now()]);

            return true;
        }

        if ($row->starred_at === null) {
            $members->updateExistingPivot($user->getKey(), ['starred_at' => now()]);

            return true;
        }

        if ($user->isAdmin()) {
            $members->detach($user->getKey());
        } else {
            $members->updateExistingPivot($user->getKey(), ['starred_at' => null]);
        }

        return false;
    }
}
