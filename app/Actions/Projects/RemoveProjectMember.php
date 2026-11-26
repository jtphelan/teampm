<?php

namespace App\Actions\Projects;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Policies\Concerns\ProjectMembershipCache;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class RemoveProjectMember
{
    public function __construct(private ProjectMembershipCache $memberships) {}

    /**
     * Remove a client or subcontractor from a project, and unassign them from every task in it, trashed ones included.
     * Removing a user who is not a member changes nothing.
     *
     * @throws AuthorizationException when the actor may not manage the project's members
     * @throws ValidationException when the user is an admin, who is never a member
     */
    public function handle(Project $project, User $member, User $actor): void
    {
        Gate::forUser($actor)->authorize('manageMembers', $project);

        if ($member->isAdmin()) {
            throw ValidationException::withMessages([
                'member' => __('Admins see every project, so they can’t be removed from one.'),
            ]);
        }

        DB::transaction(function () use ($project, $member): void {
            $project->members()->detach($member->getKey());

            $member->assignedTasks()
                ->newPivotQuery()
                ->whereIn('task_id', Task::withTrashed()->where('project_id', $project->getKey())->select('id'))
                ->delete();
        });

        $this->memberships->forget();
    }
}
