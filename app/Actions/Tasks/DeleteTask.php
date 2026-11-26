<?php

namespace App\Actions\Tasks;

use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class DeleteTask
{
    /**
     * Move a task to the trash. It keeps its comments, files and time, and can be restored.
     *
     * @throws AuthorizationException when the actor may not delete the task (admins only)
     */
    public function handle(User $actor, Task $task): void
    {
        Gate::forUser($actor)->authorize('delete', $task);

        $task->delete();
    }
}
