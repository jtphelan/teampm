<?php

namespace App\Actions\Tasks;

use App\Enums\UserType;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * An assignee must always be able to view the task. After a change that can hide a task from people (its hidden
 * flags, its list, or its list's hidden flags), these drop the assignees it is now hidden from.
 */
class UnassignHiddenAssignees
{
    /**
     * Unassign the task's assignees who can no longer view it.
     */
    public function fromTask(Task $task): void
    {
        $hiddenFrom = $task->assignees()
            ->get()
            ->reject(fn (User $assignee): bool => Gate::forUser($assignee)->allows('view', $task));

        if ($hiddenFrom->isNotEmpty()) {
            $task->assignees()->detach($hiddenFrom->modelKeys());
        }
    }

    /**
     * Unassign the users of every type the given flags hide the list from, on all of its tasks (trashed ones too, so
     * restoring a task can't bring back an assignee who can't view it).
     *
     * @param  list<string>  $hiddenFlags
     */
    public function fromListTasks(TaskList $list, array $hiddenFlags): void
    {
        $hiddenTypes = array_values(array_map(
            fn (UserType $type): string => $type->value,
            array_filter(
                UserType::cases(),
                fn (UserType $type): bool => in_array($type->hiddenFlagColumn(), $hiddenFlags, true),
            ),
        ));

        if ($hiddenTypes === []) {
            return;
        }

        (new Task)->assignees()->newPivotStatement()
            ->whereIn('task_id', Task::withTrashed()->where('task_list_id', $list->getKey())->select('id'))
            ->whereIn('user_id', User::query()->whereIn('type', $hiddenTypes)->select('id'))
            ->delete();
    }
}
