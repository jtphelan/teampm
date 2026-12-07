<?php

namespace App\Policies;

use App\Enums\Side;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Policies\Concerns\ChecksProjectAccess;
use App\Policies\Concerns\DeniesInactiveUsers;
use Illuminate\Auth\Access\Response;

class TaskPolicy
{
    use ChecksProjectAccess, DeniesInactiveUsers;

    /**
     * Every task field that can be changed after creation.
     *
     * @var list<string>
     */
    public const array FIELDS = [
        'title',
        'client_description',
        'subcontractor_description',
        'status',
        'priority',
        'due_on',
        'estimated_minutes',
        'hidden_from_clients',
        'hidden_from_subcontractors',
        'task_list_id',
        'position',
        'assignees',
        'tags',
    ];

    /**
     * The statuses a subcontractor may move a task between.
     *
     * @var list<TaskStatus>
     */
    public const array SUBCONTRACTOR_STATUSES = [
        TaskStatus::NotStarted,
        TaskStatus::InProgress,
        TaskStatus::QualityAssurance,
    ];

    /**
     * A task is visible when it is not trashed, its project is visible, and neither it nor its list is hidden from
     * the user's type.
     */
    public function view(User $user, Task $task): Response
    {
        if ($task->trashed() || ! $this->canAccessProject($user, $task->project_id)) {
            return Response::denyAsNotFound();
        }

        $hiddenFlag = $user->type->hiddenFlagColumn();

        if ($hiddenFlag === null) {
            return Response::allow();
        }

        if ($task->getAttribute($hiddenFlag) || $task->loadMissing('taskList')->taskList->getAttribute($hiddenFlag)) {
            return Response::denyAsNotFound();
        }

        return Response::allow();
    }

    /**
     * Admins and project members may create tasks in a project.
     */
    public function create(User $user, Project $project): Response
    {
        return $this->canAccessProject($user, $project->id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * The single allowlist of the task fields each user type may change.
     */
    public function updateField(User $user, Task $task, string $field): Response
    {
        $view = $this->view($user, $task);

        if ($view->denied()) {
            return $view;
        }

        if (! in_array($field, self::FIELDS, true)) {
            return Response::deny();
        }

        $isCreator = $task->creator()->is($user);

        $allowed = match ($user->type) {
            UserType::Admin => true,
            UserType::Client => in_array($field, ['priority', 'due_on', 'assignees', 'tags'], true)
                || ($isCreator && in_array($field, ['title', 'client_description'], true)),
            UserType::Subcontractor => in_array($field, ['status', 'assignees', 'tags'], true)
                || ($isCreator && in_array($field, ['title', 'subcontractor_description'], true)),
        };

        return $allowed ? Response::allow() : Response::deny();
    }

    /**
     * Admins may set any status; subcontractors may move an unfinished task between Not started, In progress and QA.
     */
    public function updateStatus(User $user, Task $task, TaskStatus $to): Response
    {
        $view = $this->view($user, $task);

        if ($view->denied()) {
            return $view;
        }

        $allowed = match ($user->type) {
            UserType::Admin => true,
            UserType::Client => false,
            UserType::Subcontractor => $task->status !== TaskStatus::Completed
                && in_array($to, self::SUBCONTRACTOR_STATUSES, true),
        };

        return $allowed ? Response::allow() : Response::deny();
    }

    /**
     * Anyone who may change the task's assignees (updateField). SyncTaskAssignees limits a client or subcontractor to the
     * people they can see, and keeps everyone else assigned.
     */
    public function assign(User $user, Task $task): Response
    {
        return $this->updateField($user, $task, 'assignees');
    }

    public function delete(User $user, Task $task): Response
    {
        return $this->adminOnly($user, $task);
    }

    /**
     * Only admins may restore a trashed task; to everyone else a trashed task does not exist.
     */
    public function restore(User $user, Task $task): Response
    {
        if (! $user->isAdmin()) {
            return $this->view($user, $task)->allowed() ? Response::deny() : Response::denyAsNotFound();
        }

        return $task->trashed() ? Response::allow() : Response::deny();
    }

    /**
     * Anyone who may change the task's tags (updateField), using only tags they may use (Tag::usableBy). New tags are
     * made on the admin Tags page.
     */
    public function manageTags(User $user, Task $task): Response
    {
        return $this->updateField($user, $task, 'tags');
    }

    public function setHiddenFlags(User $user, Task $task): Response
    {
        return $this->adminOnly($user, $task);
    }

    /**
     * The other side's description, comments and files do not exist for clients and subcontractors.
     */
    public function viewSide(User $user, Task $task, Side $side): Response
    {
        $view = $this->view($user, $task);

        if ($view->denied()) {
            return $view;
        }

        return $user->canSeeSide($side) ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * Admins and subcontractors may track time on tasks they can view. Time does not exist for clients.
     */
    public function trackTime(User $user, Task $task): Response
    {
        $view = $this->view($user, $task);

        if ($view->denied()) {
            return $view;
        }

        return $user->isClient() ? Response::denyAsNotFound() : Response::allow();
    }

    /**
     * Only admins may see everyone's time on a task; subcontractors see their own entries through TimeEntryPolicy.
     */
    public function viewTime(User $user, Task $task): Response
    {
        $view = $this->view($user, $task);

        if ($view->denied()) {
            return $view;
        }

        return match ($user->type) {
            UserType::Admin => Response::allow(),
            UserType::Client => Response::denyAsNotFound(),
            UserType::Subcontractor => Response::deny(),
        };
    }

    private function adminOnly(User $user, Task $task): Response
    {
        $view = $this->view($user, $task);

        if ($view->denied()) {
            return $view;
        }

        return $user->isAdmin() ? Response::allow() : Response::deny();
    }
}
