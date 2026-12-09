<?php

namespace App\Actions\Tasks;

use App\Actions\Activity\RecordActivity;
use App\Actions\SanitizeHtml;
use App\Actions\Tasks\Concerns\InteractsWithTaskFields;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Events\TaskAssigned;
use App\Events\TaskCreated;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use App\Policies\TaskPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Creating a task is the one place that decides what each user type may set on a new task. Editing it afterwards
 * follows TaskPolicy::updateField() instead.
 */
class CreateTask
{
    use InteractsWithTaskFields;

    public function __construct(
        private SanitizeHtml $sanitizeHtml,
        private AssignableUsers $assignable,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * Create a task at the end of a list, with its assignees and tags. Input fields the actor may not set are ignored.
     * A task created by a client starts hidden from subcontractors, and one created by a subcontractor starts hidden
     * from clients; so a client can only assign admins and clients, and a subcontractor admins and subcontractors.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException when the actor may not view the list or create tasks in its project
     * @throws ValidationException when the input is invalid
     */
    public function handle(User $actor, TaskList $list, array $data): Task
    {
        $this->authorize($actor, $list);

        $data = Arr::only($data, $this->creatableFields($actor));

        $validated = Validator::make(
            $data,
            $this->rules($actor, array_values(array_unique([...array_keys($data), 'title']))),
        )->validate();

        $assigneeIds = Arr::wrap($validated['assignees'] ?? []);
        $tagIds = Arr::wrap($validated['tags'] ?? []);
        $attributes = [];

        foreach (Arr::except($validated, ['assignees', 'tags']) as $field => $value) {
            $attributes[$field] = $this->normalizeTaskValue($field, $value);
        }

        $task = $this->draft($actor, $list, $attributes);
        $task->forceFill([
            'position' => $this->nextPosition($list),
            'creator_id' => $actor->getKey(),
            'completed_at' => ($attributes['status'] ?? null) === TaskStatus::Completed ? now() : null,
        ]);

        $assignees = $this->assignees($actor, $task, $assigneeIds);
        $tagIds = $this->creatableTagIds($actor, $tagIds);

        DB::transaction(function () use ($actor, $task, $assignees, $tagIds): void {
            $task->save();
            $task->assignees()->attach($assignees->modelKeys());
            $task->tags()->attach($tagIds);

            $this->recordActivity->taskCreated($actor, $task);

            foreach ($assignees as $assignee) {
                $this->recordActivity->taskAssigned($actor, $task, $assignee);
            }
        });

        TaskCreated::dispatch($task, $actor);

        foreach ($assignees as $assignee) {
            TaskAssigned::dispatch($task, $assignee, $actor);
        }

        return $task;
    }

    /**
     * The fields each user type may set when creating a task. Assignees and tags are lists of user and tag ids; tags
     * must already exist.
     *
     * @return list<string>
     */
    public function creatableFields(User $actor): array
    {
        return match ($actor->type) {
            UserType::Admin => [
                'title', 'client_description', 'subcontractor_description', 'status', 'priority', 'due_on',
                'estimated_minutes', 'hidden_from_clients', 'hidden_from_subcontractors', 'assignees', 'tags',
            ],
            UserType::Client => ['title', 'client_description', 'priority', 'due_on', 'assignees', 'tags'],
            UserType::Subcontractor => ['title', 'subcontractor_description', 'status', 'assignees', 'tags'],
        };
    }

    /**
     * The statuses the actor may give a new task: any for admins, the unfinished ones a subcontractor may move a task
     * between, and none for clients, whose tasks start Not started.
     *
     * @return list<TaskStatus>
     */
    public function creatableStatuses(User $actor): array
    {
        return match ($actor->type) {
            UserType::Admin => TaskStatus::cases(),
            UserType::Client => [],
            UserType::Subcontractor => TaskPolicy::SUBCONTRACTOR_STATUSES,
        };
    }

    /**
     * The people the actor may assign to a new task in the list: active users who could view it and whom the actor
     * may see. Only an admin's hidden flags count; a client's or subcontractor's task gets its fixed flags.
     *
     * @param  array{hidden_from_clients?: bool, hidden_from_subcontractors?: bool}  $hiddenFlags
     * @return Collection<int, User>
     *
     * @throws AuthorizationException when the actor may not view the list or create tasks in its project
     */
    public function assignableUsers(User $actor, TaskList $list, array $hiddenFlags = []): Collection
    {
        $this->authorize($actor, $list);

        return $this->assignable->forNewTask($this->draft($actor, $list, $hiddenFlags), $actor);
    }

    /**
     * @throws AuthorizationException when the actor may not view the list or create tasks in its project
     */
    private function authorize(User $actor, TaskList $list): void
    {
        $gate = Gate::forUser($actor);
        $gate->authorize('view', $list);
        $gate->authorize('create', [Task::class, $list->loadMissing('project')->project]);
    }

    /**
     * An unsaved task in the list with the given attributes and the hidden flags the actor's task gets. The policies
     * can check who could view it before it exists.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function draft(User $actor, TaskList $list, array $attributes): Task
    {
        $task = new Task;
        $task->fill([...$attributes, ...$this->hiddenFlags($actor, $attributes)]);
        $task->taskList()->associate($list);
        $task->forceFill(['project_id' => $list->project_id]);

        return $task;
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, list<mixed>>
     */
    private function rules(User $actor, array $fields): array
    {
        $rules = $this->taskFieldRules($fields);

        if (isset($rules['status'])) {
            $rules['status'] = ['required', Rule::enum(TaskStatus::class)->only($this->creatableStatuses($actor))];
        }

        return [
            ...$rules,
            'assignees' => ['nullable', 'array'],
            'assignees.*' => ['integer'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['integer'],
        ];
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

    /**
     * The users to assign, each of whom the actor may assign to the draft task. The error never names anyone, so a
     * forged id can't reveal who exists.
     *
     * @param  array<int|string, mixed>  $userIds
     * @return Collection<int, User>
     *
     * @throws ValidationException when someone can't be assigned
     */
    private function assignees(User $actor, Task $task, array $userIds): Collection
    {
        $ids = $this->uniqueIds($userIds);

        if ($ids === []) {
            return new Collection;
        }

        $assignees = $this->assignable->forNewTask($task, $actor)->whereIn('id', $ids)->values();

        if ($assignees->count() !== count($ids)) {
            throw ValidationException::withMessages(['assignees' => __('Choose people who can be assigned to this task.')]);
        }

        return $assignees;
    }

    /**
     * The tags to attach, each of which the actor may use (Tag::usableBy). A tag they may not use gets the same error
     * as one that does not exist.
     *
     * @param  array<int|string, mixed>  $tagIds
     * @return list<int>
     *
     * @throws ValidationException when a tag does not exist or the actor may not use it
     */
    private function creatableTagIds(User $actor, array $tagIds): array
    {
        $ids = $this->uniqueIds($tagIds);

        if ($ids !== [] && Tag::query()->usableBy($actor)->whereKey($ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['tags' => __('Choose existing tags.')]);
        }

        return $ids;
    }

    /**
     * @param  array<int|string, mixed>  $ids
     * @return list<int>
     */
    private function uniqueIds(array $ids): array
    {
        return array_values(array_unique(array_map(fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids)));
    }

    private function nextPosition(TaskList $list): int
    {
        $last = Task::query()->where('task_list_id', $list->getKey())->max('position');

        return $last === null ? 0 : (int) $last + 1;
    }
}
