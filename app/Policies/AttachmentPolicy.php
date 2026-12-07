<?php

namespace App\Policies;

use App\Enums\AttachmentAudience;
use App\Enums\Side;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Policies\Concerns\DeniesInactiveUsers;
use Illuminate\Auth\Access\Response;

class AttachmentPolicy
{
    use DeniesInactiveUsers;

    public function __construct(private TaskPolicy $tasks, private ProjectPolicy $projects) {}

    /**
     * A file is visible when its audience includes one of the user's sides (Admins only: admins alone) and its task is
     * visible. A project file has no task; its project must be visible instead.
     */
    public function view(User $user, Attachment $attachment): Response
    {
        if (! in_array($attachment->audience, AttachmentAudience::visibleTo($user), true)) {
            return Response::denyAsNotFound();
        }

        if ($attachment->isProjectFile()) {
            $project = $attachment->loadMissing('project')->getRelation('project');

            return $project instanceof Project ? $this->projects->view($user, $project) : Response::denyAsNotFound();
        }

        $task = $attachment->loadMissing('task')->getRelation('task');

        if (! $task instanceof Task) {
            return Response::denyAsNotFound();
        }

        return $this->tasks->view($user, $task);
    }

    /**
     * Admins may upload for any task audience, including both sides; everyone else only for their own side. Task files
     * are never Admins only.
     */
    public function create(User $user, Task $task, AttachmentAudience $audience): Response
    {
        $view = $this->tasks->view($user, $task);

        if ($view->denied()) {
            return $view;
        }

        if (! in_array($audience, AttachmentAudience::forTasks(), true)) {
            return Response::deny();
        }

        if (! in_array($audience, AttachmentAudience::visibleTo($user), true)) {
            return Response::denyAsNotFound();
        }

        $ownSideAudiences = array_map(
            fn (Side $side): AttachmentAudience => AttachmentAudience::forSide($side),
            $user->visibleSides(),
        );

        return $user->isAdmin() || in_array($audience, $ownSideAudiences, true)
            ? Response::allow()
            : Response::deny();
    }

    /**
     * Only admins add project files, for any audience.
     */
    public function createForProject(User $user, Project $project, AttachmentAudience $audience): Response
    {
        $view = $this->projects->view($user, $project);

        if ($view->denied()) {
            return $view;
        }

        return $user->isAdmin() ? Response::allow() : Response::deny();
    }

    /**
     * Admins may delete any file they can see; others only task files they uploaded. Project files are admin-managed.
     */
    public function delete(User $user, Attachment $attachment): Response
    {
        $view = $this->view($user, $attachment);

        if ($view->denied()) {
            return $view;
        }

        if ($user->isAdmin()) {
            return Response::allow();
        }

        return ! $attachment->isProjectFile() && $attachment->uploader()->is($user) ? Response::allow() : Response::deny();
    }
}
