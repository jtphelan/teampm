<?php

namespace App\Actions\TaskLists;

use App\Models\TaskList;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class DeleteTaskList
{
    /**
     * Delete an empty task list.
     *
     * @throws AuthorizationException when the actor may not view (404) or delete (403) the list, including when it
     *                                still holds tasks (deleted tasks count too)
     */
    public function handle(User $actor, TaskList $list): void
    {
        Gate::forUser($actor)->authorize('delete', $list);

        $list->delete();
    }
}
