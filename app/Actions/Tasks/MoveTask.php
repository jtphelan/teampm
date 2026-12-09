<?php

namespace App\Actions\Tasks;

use App\Actions\Activity\RecordActivity;
use App\Events\TaskUpdated;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class MoveTask
{
    public function __construct(
        private UnassignHiddenAssignees $unassignHiddenAssignees,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * Move a task to a zero-based position in a list of the same project, renumbering the tasks in the lists it
     * leaves and joins. A position past the end puts the task last. Moving it into a list hidden from some people
     * unassigns those of them who can no longer view it.
     *
     * @throws AuthorizationException when the actor may not reorder the task (admins only)
     * @throws ValidationException when the list is in another project
     */
    public function handle(User $actor, Task $task, TaskList $toList, int $position): void
    {
        $gate = Gate::forUser($actor);
        $gate->authorize('updateField', [$task, 'position']);
        $gate->authorize('view', $toList);

        if ($toList->project_id !== $task->project_id) {
            throw ValidationException::withMessages([
                'task_list_id' => __('Choose a list in the task’s project.'),
            ]);
        }

        $fromListId = $task->task_list_id;
        $changesList = $fromListId !== $toList->getKey();

        if ($changesList) {
            $gate->authorize('updateField', [$task, 'task_list_id']);
        }

        DB::transaction(function () use ($actor, $task, $toList, $fromListId, $changesList, &$position): void {
            $order = $this->orderedTaskIds($toList->getKey(), except: $task->getKey());
            $position = max(0, min($position, count($order)));
            array_splice($order, $position, 0, [$task->getKey()]);

            if ($changesList) {
                $task->taskList()->associate($toList);
                $task->position = $position;
                $task->save();

                $this->unassignHiddenAssignees->fromTask($task);

                $this->recordActivity->taskChanged($actor, $task, [
                    'task_list_id' => ['from' => $fromListId, 'to' => $toList->getKey()],
                ]);

                $this->renumber($this->orderedTaskIds($fromListId));
            }

            $this->renumber($order);
        });

        $task->position = $position;
        $task->syncOriginalAttribute('position');

        if ($changesList) {
            TaskUpdated::dispatch($task, $actor, ['task_list_id' => ['from' => $fromListId, 'to' => $toList->getKey()]]);
        }
    }

    /**
     * The ids of the list's tasks in their current order, locked until the transaction ends.
     *
     * @return list<int>
     */
    private function orderedTaskIds(int $listId, ?int $except = null): array
    {
        $ids = Task::query()
            ->where('task_list_id', $listId)
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->orderBy('position')
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->all();

        return array_values(array_map(intval(...), $ids));
    }

    /**
     * Number the tasks 0, 1, 2… in the given order, without touching their timestamps.
     *
     * @param  list<int>  $taskIds
     */
    private function renumber(array $taskIds): void
    {
        foreach ($taskIds as $position => $taskId) {
            Task::query()->toBase()
                ->where('id', $taskId)
                ->where('position', '!=', $position)
                ->update(['position' => $position]);
        }
    }
}
