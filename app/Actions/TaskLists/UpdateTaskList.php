<?php

namespace App\Actions\TaskLists;

use App\Actions\Activity\RecordActivity;
use App\Actions\TaskLists\Concerns\InteractsWithTaskListFields;
use App\Actions\Tasks\UnassignHiddenAssignees;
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

    public function __construct(
        private UnassignHiddenAssignees $unassignHiddenAssignees,
        private RecordActivity $recordActivity,
    ) {}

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

        DB::transaction(function () use ($actor, $list, $diff): void {
            foreach ($diff as $field => $change) {
                $list->setAttribute($field, $change['to']);
            }

            $list->save();

            $newlyHiddenFlags = array_keys(array_filter(
                Arr::only($diff, ['hidden_from_clients', 'hidden_from_subcontractors']),
                fn (array $change): bool => $change['to'] === true,
            ));

            $this->unassignHiddenAssignees->fromListTasks($list, $newlyHiddenFlags);

            $this->recordActivity->taskListChanged($actor, $list, $diff);
        });

        return $diff;
    }
}
