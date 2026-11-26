<?php

namespace App\Actions\Tasks;

use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SyncTaskTags
{
    /**
     * Replace the task's tags.
     *
     * @param  array<int, int|string>  $tagIds
     * @return array{attached: list<int>, detached: list<int>}
     *
     * @throws AuthorizationException when the actor may not manage the task's tags
     * @throws ValidationException when a tag does not exist
     */
    public function handle(User $actor, Task $task, array $tagIds): array
    {
        Gate::forUser($actor)->authorize('manageTags', $task);

        $ids = array_values(array_unique(array_map(intval(...), $tagIds)));

        if (Tag::query()->whereKey($ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['tags' => __('Choose existing tags.')]);
        }

        $result = DB::transaction(fn (): array => $task->tags()->sync($ids));

        return [
            'attached' => array_values(array_map(intval(...), $result['attached'])),
            'detached' => array_values(array_map(intval(...), $result['detached'])),
        ];
    }
}
