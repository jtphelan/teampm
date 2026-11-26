<?php

namespace App\Actions\Tasks;

use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class RestoreTask
{
    /**
     * Bring a trashed task back.
     *
     * @throws AuthorizationException when the actor may not restore the task (admins only), or it is not trashed
     */
    public function handle(User $actor, Task $task): void
    {
        Gate::forUser($actor)->authorize('restore', $task);

        $task->restore();
    }
}
