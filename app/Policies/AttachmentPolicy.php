<?php

namespace App\Policies;

use App\Enums\AttachmentAudience;
use App\Enums\Side;
use App\Models\Attachment;
use App\Models\Task;
use App\Models\User;
use App\Policies\Concerns\DeniesInactiveUsers;
use Illuminate\Auth\Access\Response;

class AttachmentPolicy
{
    use DeniesInactiveUsers;

    public function __construct(private TaskPolicy $tasks) {}

    /**
     * A file is visible when its audience includes one of the user's sides (Admins only: admins alone) and its task is
     * visible.
     */
    public function view(User $user, Attachment $attachment): Response
    {
        if (! in_array($attachment->audience, AttachmentAudience::visibleTo($user), true)) {
            return Response::denyAsNotFound();
        }

        $task = $attachment->loadMissing('task')->getRelation('task');

        if (! $task instanceof Task) {
            return Response::denyAsNotFound();
        }

        return $this->tasks->view($user, $task);
    }

    /**
     * Admins may upload for any audience, including both sides and Admins only; everyone else only for their own side.
     */
    public function create(User $user, Task $task, AttachmentAudience $audience): Response
    {
        $view = $this->tasks->view($user, $task);

        if ($view->denied()) {
            return $view;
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

    public function delete(User $user, Attachment $attachment): Response
    {
        $view = $this->view($user, $attachment);

        if ($view->denied()) {
            return $view;
        }

        return $user->isAdmin() || $attachment->uploader()->is($user) ? Response::allow() : Response::deny();
    }
}
