<?php

namespace App\Policies;

use App\Enums\Side;
use App\Models\Comment;
use App\Models\Task;
use App\Models\User;
use App\Policies\Concerns\DeniesInactiveUsers;
use Illuminate\Auth\Access\Response;

class CommentPolicy
{
    use DeniesInactiveUsers;

    public function __construct(private TaskPolicy $tasks) {}

    /**
     * A comment is visible when it is not trashed, is on a side the user may see, and its task is visible.
     */
    public function view(User $user, Comment $comment): Response
    {
        if ($comment->trashed() || ! $user->canSeeSide($comment->side)) {
            return Response::denyAsNotFound();
        }

        $task = $comment->loadMissing('task')->getRelation('task');

        if (! $task instanceof Task) {
            return Response::denyAsNotFound();
        }

        return $this->tasks->view($user, $task);
    }

    /**
     * Users may comment on the sides they can see of tasks they can view.
     */
    public function create(User $user, Task $task, Side $side): Response
    {
        return $this->tasks->viewSide($user, $task, $side);
    }

    public function update(User $user, Comment $comment): Response
    {
        $view = $this->view($user, $comment);

        if ($view->denied()) {
            return $view;
        }

        return $comment->author()->is($user) ? Response::allow() : Response::deny();
    }

    public function delete(User $user, Comment $comment): Response
    {
        $view = $this->view($user, $comment);

        if ($view->denied()) {
            return $view;
        }

        return $user->isAdmin() || $comment->author()->is($user) ? Response::allow() : Response::deny();
    }

    /**
     * Only admins may transfer a comment to the other side; the action does not exist for anyone else.
     */
    public function transfer(User $user, Comment $comment): Response
    {
        $view = $this->view($user, $comment);

        if ($view->denied()) {
            return $view;
        }

        return $user->isAdmin() ? Response::allow() : Response::denyAsNotFound();
    }
}
