<?php

namespace App\Actions\TaskLists;

use App\Actions\TaskLists\Concerns\InteractsWithTaskListFields;
use App\Enums\UserType;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class UpdateTaskList
{
    use InteractsWithTaskListFields;

    /**
     * Change a list's name, description or hidden flags, returning each field that actually changed with its previous
     * and new value. Other fields are ignored. Hiding a list unassigns the users it is now hidden from on every task
     * in it, since an assignee must always be able to view the task.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, array{from: mixed, to: mixed}>
     *
     * @throws AuthorizationException when the actor may not view (404) or update (403) the list
     * @throws ValidationException when a value is invalid
     */
    public function handle(User $actor, TaskList $list, array $changes): array
    {
        Gate::forUser($actor)->authorize('update', $list);

        $changes = Arr::only($changes, self::TASK_LIST_FIELDS);

        $validated = Validator::make($changes, $this->taskListFieldRules(array_keys($changes)))->validate();

        $diff = [];

        foreach ($validated as $field => $value) {
            $value = $this->normalizeTaskListValue($field, $value);
            $current = $list->getAttribute($field);

            if ($current !== $value) {
                $diff[$field] = ['from' => $current, 'to' => $value];
            }
        }

        if ($diff === []) {
            return [];
        }

        DB::transaction(function () use ($list, $diff): void {
            foreach ($diff as $field => $change) {
                $list->setAttribute($field, $change['to']);
            }

            $list->save();

            $newlyHiddenFlags = array_keys(array_filter(
                Arr::only($diff, ['hidden_from_clients', 'hidden_from_subcontractors']),
                fn (array $change): bool => $change['to'] === true,
            ));

            $this->unassignUsersHiddenFrom($list, $newlyHiddenFlags);
        });

        return $diff;
    }

    /**
     * Unassign the users of every type the given flags hide the list from, on all of its tasks (trashed ones too, so
     * restoring a task can't bring back an assignee who can't view it).
     *
     * @param  list<string>  $hiddenFlags
     */
    private function unassignUsersHiddenFrom(TaskList $list, array $hiddenFlags): void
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
