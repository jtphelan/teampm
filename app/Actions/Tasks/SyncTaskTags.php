<?php

namespace App\Actions\Tasks;

use App\Actions\Activity\RecordActivity;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SyncTaskTags
{
    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * Replace the task's tags. Every tag must already exist and be one the actor may use (Tag::usableBy); the tags
     * already on a task the actor can view always are.
     *
     * @param  array<int, int|string>  $tagIds
     * @return array{attached: list<int>, detached: list<int>}
     *
     * @throws AuthorizationException when the actor may not manage the task's tags
     * @throws ValidationException when a tag does not exist or the actor may not use it
     */
    public function handle(User $actor, Task $task, array $tagIds): array
    {
        Gate::forUser($actor)->authorize('manageTags', $task);

        $ids = array_values(array_unique(array_map(intval(...), $tagIds)));

        if (Tag::query()->usableBy($actor)->whereKey($ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['tags' => __('Choose existing tags.')]);
        }

        return DB::transaction(function () use ($actor, $task, $ids): array {
            $result = $task->tags()->sync($ids);

            $attached = array_values(array_map(intval(...), $result['attached']));
            $detached = array_values(array_map(intval(...), $result['detached']));

            $this->recordActivity->taskTagsChanged($actor, $task, $attached, $detached);

            return ['attached' => $attached, 'detached' => $detached];
        });
    }
}
