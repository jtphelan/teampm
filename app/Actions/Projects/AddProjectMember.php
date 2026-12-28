<?php

namespace App\Actions\Projects;

use App\Models\Project;
use App\Models\User;
use App\Policies\Concerns\ProjectMembershipCache;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class AddProjectMember
{
    public function __construct(private ProjectMembershipCache $memberships) {}

    /**
     * Add a client or subcontractor to a project. Adding an existing member changes nothing.
     *
     * @throws AuthorizationException when the actor may not manage the project's members
     * @throws ValidationException when the user can't be a member of the project
     */
    public function handle(Project $project, User $member, User $actor): void
    {
        Gate::forUser($actor)->authorize('manageMembers', $project);

        $this->attach($project, $member);
    }

    /**
     * Add the user to the project without an acting admin, as a confirmed public submission does. The membership
     * rules are the same; callers are responsible for deciding the user may join.
     *
     * @throws ValidationException when the user can't be a member of the project
     */
    public function attach(Project $project, User $member): void
    {
        if ($member->isAdmin()) {
            throw ValidationException::withMessages([
                'member' => __('Admins see every project, so they are never added as members.'),
            ]);
        }

        if (! $member->isActive()) {
            throw ValidationException::withMessages([
                'member' => __('A deactivated user can’t be added to a project.'),
            ]);
        }

        if ($member->isClient() && $member->company_id !== $project->company_id) {
            throw ValidationException::withMessages([
                'member' => __('A client can only be added to projects of their own company.'),
            ]);
        }

        $project->members()->syncWithoutDetaching([$member->getKey()]);
        $this->memberships->forget();
    }
}
