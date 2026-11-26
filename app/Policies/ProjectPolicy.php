<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;
use App\Policies\Concerns\ChecksProjectAccess;
use App\Policies\Concerns\DeniesInactiveUsers;
use Illuminate\Auth\Access\Response;

class ProjectPolicy
{
    use ChecksProjectAccess, DeniesInactiveUsers;

    /**
     * Everyone may list projects; the list itself goes through Project::visibleTo().
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Project $project): Response
    {
        return $this->canAccessProject($user, $project->id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function create(User $user): Response
    {
        return $user->isAdmin() ? Response::allow() : Response::deny();
    }

    public function update(User $user, Project $project): Response
    {
        return $this->adminOnly($user, $project);
    }

    public function archive(User $user, Project $project): Response
    {
        return $this->adminOnly($user, $project);
    }

    public function manageMembers(User $user, Project $project): Response
    {
        return $this->adminOnly($user, $project);
    }

    public function star(User $user, Project $project): Response
    {
        return $this->view($user, $project);
    }

    private function adminOnly(User $user, Project $project): Response
    {
        $view = $this->view($user, $project);

        if ($view->denied()) {
            return $view;
        }

        return $user->isAdmin() ? Response::allow() : Response::deny();
    }
}
