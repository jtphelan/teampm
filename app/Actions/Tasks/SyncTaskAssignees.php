<?php

namespace App\Actions\Tasks;

use App\Events\TaskAssigned;
use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SyncTaskAssignees
{
    /**
     * Replace the assignees the actor can see. Assignees the actor can't see (a client never sees subcontractors, a
     * subcontractor never sees clients) stay assigned whatever the input says, so nobody changes or learns about the
     * other side's people. Every id given must be someone the actor can see, whether or not they're already assigned,
     * so the answer never tells which of the other side's people are; new assignees must also be active and able to
     * view the task.
     *
     * @param  array<int, int|string>  $userIds
     * @return array{attached: list<int>, detached: list<int>}
     *
     * @throws AuthorizationException when the actor may not assign the task
     * @throws ValidationException when a user can't be assigned
     */
    public function handle(User $actor, Task $task, array $userIds): array
    {
        Gate::forUser($actor)->authorize('assign', $task);

        $ids = array_values(array_unique(array_map(intval(...), $userIds)));
        $users = User::query()->whereKey($ids)->get()->keyBy('id');

        if ($users->count() !== count($ids) || $users->contains(fn (User $user): bool => ! $actor->canSee($user))) {
            throw ValidationException::withMessages(['assignees' => __('Choose existing people to assign.')]);
        }

        $keptIds = $task->assignees()->get()
            ->reject(fn (User $assignee): bool => $actor->canSee($assignee))
            ->modelKeys();

        foreach ($users as $user) {
            if (! $user->isActive() || Gate::forUser($user)->denies('view', $task)) {
                throw ValidationException::withMessages([
                    'assignees' => __(':name can’t be assigned, because they can’t see this task.', ['name' => $user->name]),
                ]);
            }
        }

        $result = DB::transaction(fn (): array => $task->assignees()->sync([...$ids, ...$keptIds]));

        $attached = array_values(array_map(intval(...), $result['attached']));
        $detached = array_values(array_map(intval(...), $result['detached']));

        foreach ($attached as $userId) {
            TaskAssigned::dispatch($task, $users->get($userId), $actor);
        }

        return ['attached' => $attached, 'detached' => $detached];
    }
}
