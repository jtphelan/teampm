<?php

namespace App\Policies;

use App\Enums\AttachmentAudience;
use App\Models\Notebook;
use App\Models\Project;
use App\Models\User;
use App\Policies\Concerns\ChecksProjectAccess;
use App\Policies\Concerns\DeniesInactiveUsers;
use Illuminate\Auth\Access\Response;

/**
 * Notebooks are read by everyone in the project whose side their audience includes (Admins only: admins alone) and
 * written by admins.
 */
class NotebookPolicy
{
    use ChecksProjectAccess, DeniesInactiveUsers;

    public function view(User $user, Notebook $notebook): Response
    {
        if ($notebook->trashed() || ! in_array($notebook->audience, AttachmentAudience::visibleTo($user), true)) {
            return Response::denyAsNotFound();
        }

        return $this->canAccessProject($user, $notebook->project_id) ? Response::allow() : Response::denyAsNotFound();
    }

    public function create(User $user, Project $project): Response
    {
        if (! $this->canAccessProject($user, $project->id)) {
            return Response::denyAsNotFound();
        }

        return $user->isAdmin() ? Response::allow() : Response::deny();
    }

    public function update(User $user, Notebook $notebook): Response
    {
        return $this->adminOnly($user, $notebook);
    }

    public function delete(User $user, Notebook $notebook): Response
    {
        return $this->adminOnly($user, $notebook);
    }

    private function adminOnly(User $user, Notebook $notebook): Response
    {
        $view = $this->view($user, $notebook);

        if ($view->denied()) {
            return $view;
        }

        return $user->isAdmin() ? Response::allow() : Response::deny();
    }
}
