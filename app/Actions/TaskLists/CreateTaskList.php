<?php

namespace App\Actions\TaskLists;

use App\Actions\Activity\RecordActivity;
use App\Actions\TaskLists\Concerns\InteractsWithTaskListFields;
use App\Models\Project;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CreateTaskList
{
    use InteractsWithTaskListFields;

    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * Create a task list after the project's last list. Fields other than the name, description and hidden flags
     * are ignored.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException when the actor may not create lists in the project (admins only)
     * @throws ValidationException when the input is invalid
     */
    public function handle(User $actor, Project $project, array $data): TaskList
    {
        Gate::forUser($actor)->authorize('create', [TaskList::class, $project]);

        $data = Arr::only($data, self::TASK_LIST_FIELDS);

        $validated = Validator::make(
            $data,
            $this->taskListFieldRules(array_values(array_unique([...array_keys($data), 'name']))),
        )->validate();

        $attributes = [];

        foreach ($validated as $field => $value) {
            $attributes[$field] = $this->normalizeTaskListValue($field, $value);
        }

        $list = new TaskList;
        $list->fill([...$attributes, 'position' => $this->nextPosition($project)]);
        $list->project()->associate($project);

        DB::transaction(function () use ($actor, $list): void {
            $list->save();

            $this->recordActivity->taskListCreated($actor, $list);
        });

        return $list;
    }

    private function nextPosition(Project $project): int
    {
        $last = TaskList::query()->where('project_id', $project->getKey())->max('position');

        return $last === null ? 0 : (int) $last + 1;
    }
}
