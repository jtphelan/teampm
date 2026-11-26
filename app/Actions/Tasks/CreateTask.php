<?php

namespace App\Actions\Tasks;

use App\Actions\SanitizeHtml;
use App\Actions\Tasks\Concerns\InteractsWithTaskFields;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Events\TaskCreated;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CreateTask
{
    use InteractsWithTaskFields;

    public function __construct(private SanitizeHtml $sanitizeHtml) {}

    /**
     * Create a task at the end of a list. Input fields the actor may not set are ignored. A task created by a client
     * starts hidden from subcontractors, and one created by a subcontractor starts hidden from clients.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException when the actor may not view the list or create tasks in its project
     * @throws ValidationException when the input is invalid
     */
    public function handle(User $actor, TaskList $list, array $data): Task
    {
        $gate = Gate::forUser($actor);
        $gate->authorize('view', $list);
        $gate->authorize('create', [Task::class, $list->loadMissing('project')->project]);

        $data = Arr::only($data, $this->creatableFields($actor));

        $validated = Validator::make(
            $data,
            $this->taskFieldRules(array_values(array_unique([...array_keys($data), 'title']))),
        )->validate();

        $attributes = [];

        foreach ($validated as $field => $value) {
            $attributes[$field] = $this->normalizeTaskValue($field, $value);
        }

        $task = new Task;
        $task->fill([...$attributes, ...$this->hiddenFlags($actor, $attributes), 'position' => $this->nextPosition($list)]);
        $task->taskList()->associate($list);
        $task->forceFill([
            'project_id' => $list->project_id,
            'creator_id' => $actor->getKey(),
            'completed_at' => ($attributes['status'] ?? null) === TaskStatus::Completed ? now() : null,
        ]);
        $task->save();

        TaskCreated::dispatch($task, $actor);

        return $task;
    }

    /**
     * The fields each user type may set when creating a task.
     *
     * @return list<string>
     */
    private function creatableFields(User $actor): array
    {
        return match ($actor->type) {
            UserType::Admin => [
                'title', 'client_description', 'subcontractor_description', 'status', 'priority', 'due_on',
                'estimated_minutes', 'hidden_from_clients', 'hidden_from_subcontractors',
            ],
            UserType::Client => ['title', 'client_description'],
            UserType::Subcontractor => ['title', 'subcontractor_description'],
        };
    }

    /**
     * Fail closed: a task created by one side stays hidden from the other until an admin un-hides it.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{hidden_from_clients: bool, hidden_from_subcontractors: bool}
     */
    private function hiddenFlags(User $actor, array $attributes): array
    {
        return match ($actor->type) {
            UserType::Admin => [
                'hidden_from_clients' => (bool) ($attributes['hidden_from_clients'] ?? false),
                'hidden_from_subcontractors' => (bool) ($attributes['hidden_from_subcontractors'] ?? false),
            ],
            UserType::Client => ['hidden_from_clients' => false, 'hidden_from_subcontractors' => true],
            UserType::Subcontractor => ['hidden_from_clients' => true, 'hidden_from_subcontractors' => false],
        };
    }

    private function nextPosition(TaskList $list): int
    {
        $last = Task::query()->where('task_list_id', $list->getKey())->max('position');

        return $last === null ? 0 : (int) $last + 1;
    }
}
