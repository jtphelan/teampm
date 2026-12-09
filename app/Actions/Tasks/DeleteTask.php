<?php

namespace App\Actions\Tasks;

use App\Actions\Activity\RecordActivity;
use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DeleteTask
{
    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * Move a task to the trash. It keeps its comments, files and time, and can be restored.
     *
     * @throws AuthorizationException when the actor may not delete the task (admins only)
     */
    public function handle(User $actor, Task $task): void
    {
        Gate::forUser($actor)->authorize('delete', $task);

        DB::transaction(function () use ($actor, $task): void {
            $task->delete();

            $this->recordActivity->taskDeleted($actor, $task);
        });
    }
}
