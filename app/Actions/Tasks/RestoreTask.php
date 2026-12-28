<?php

namespace App\Actions\Tasks;

use App\Actions\Activity\RecordActivity;
use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class RestoreTask
{
    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * Bring a trashed task back.
     *
     * @throws AuthorizationException when the actor may not restore the task (admins only), or it is not trashed
     */
    public function handle(User $actor, Task $task): void
    {
        Gate::forUser($actor)->authorize('restore', $task);

        DB::transaction(function () use ($actor, $task): void {
            $task->restore();

            $this->recordActivity->taskRestored($actor, $task);
        });
    }
}
