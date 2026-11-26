<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\TaskList;
use App\Models\User;
use App\Policies\Concerns\ChecksProjectAccess;
use App\Policies\Concerns\DeniesInactiveUsers;
use Illuminate\Auth\Access\Response;

class TaskListPolicy
{
    use ChecksProjectAccess, DeniesInactiveUsers;

    public function view(User $user, TaskList $taskList): Response
    {
        if (! $this->canAccessProject($user, $taskList->project_id)) {
            return Response::denyAsNotFound();
        }

        $hiddenFlag = $user->type->hiddenFlagColumn();

        if ($hiddenFlag !== null && $taskList->getAttribute($hiddenFlag)) {
            return Response::denyAsNotFound();
        }

        return Response::allow();
    }

    public function create(User $user, Project $project): Response
    {
        if (! $this->canAccessProject($user, $project->id)) {
            return Response::denyAsNotFound();
        }

        return $user->isAdmin() ? Response::allow() : Response::deny();
    }

    public function update(User $user, TaskList $taskList): Response
    {
        return $this->adminOnly($user, $taskList);
    }

    /**
     * Only an empty list may be deleted; trashed tasks still count, since their foreign key restricts the delete.
     */
    public function delete(User $user, TaskList $taskList): Response
    {
        $adminOnly = $this->adminOnly($user, $taskList);

        if ($adminOnly->denied()) {
            return $adminOnly;
        }

        return $taskList->tasks()->withTrashed()->exists()
            ? Response::deny('Only a list with no tasks, including deleted tasks, can be deleted.')
            : Response::allow();
    }

    /**
     * Reorder the task lists within the given project.
     */
    public function reorder(User $user, Project $project): Response
    {
        return $this->create($user, $project);
    }

    private function adminOnly(User $user, TaskList $taskList): Response
    {
        $view = $this->view($user, $taskList);

        if ($view->denied()) {
            return $view;
        }

        return $user->isAdmin() ? Response::allow() : Response::deny();
    }
}
