<?php

namespace App\Mcp\Tools;

use App\Actions\Tasks\SyncTaskAssignees;
use App\Actions\Tasks\SyncTaskTags;
use App\Actions\Tasks\UpdateTask;
use App\Enums\TaskStatus;
use App\Mcp\Presenters\TaskPresenter;
use App\Models\Task;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('update-task')]
#[Description('Change anything on a task: title, the Client or Subcontractor description (Markdown; replaces the whole description, so start from get-task to keep what is there), status, priority, due date, estimate, hidden flags, list, assignees and tags. Only the fields you pass change, and either every change is saved or none is. Returns the fields that changed.')]
#[IsIdempotent]
class UpdateTaskTool extends TeamPmTool
{
    /**
     * The list inputs that add to or remove from the assignees and tags.
     *
     * @var list<string>
     */
    private const array SET_CHANGES = ['add_assignee_ids', 'remove_assignee_ids', 'add_tag_ids', 'remove_tag_ids'];

    public function handle(
        Request $request,
        UpdateTask $updateTask,
        SyncTaskAssignees $syncAssignees,
        SyncTaskTags $syncTags,
        TaskPresenter $tasks,
    ): ResponseFactory {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'task_id' => ['required', 'integer'],
            'title' => ['sometimes', 'string', 'max:255'],
            'client_description' => ['sometimes', 'nullable', 'string'],
            'subcontractor_description' => ['sometimes', 'nullable', 'string'],
            'status' => ['sometimes', Rule::enum(TaskStatus::class)],
            'priority' => ['sometimes', Rule::in(TaskPresenter::priorityNames())],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'estimated_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'hidden_from_clients' => ['sometimes', 'boolean'],
            'hidden_from_subcontractors' => ['sometimes', 'boolean'],
            'task_list_id' => ['sometimes', 'integer'],
            ...collect(self::SET_CHANGES)->flatMap(fn (string $field): array => [
                $field => ['sometimes', 'array', 'max:50'],
                $field.'.*' => ['integer'],
            ])->all(),
        ]);

        $task = $this->findTask($actor, $validated['task_id']);
        $changes = $this->fieldChanges($validated);

        if ($changes === [] && array_intersect(self::SET_CHANGES, array_keys($validated)) === []) {
            throw ValidationException::withMessages(['task_id' => __('Pass at least one field to change.')]);
        }

        $changed = DB::transaction(function () use ($actor, $task, $changes, $validated, $updateTask, $syncAssignees, $syncTags): array {
            $changed = $changes === [] ? [] : array_keys($updateTask->handle($actor, $task, $changes));

            if (isset($validated['add_assignee_ids']) || isset($validated['remove_assignee_ids'])) {
                $current = $task->assignees()->get()->filter(fn (User $user): bool => $actor->canSee($user))->modelKeys();
                $result = $syncAssignees->handle($actor, $task, $this->applySetChange($current, $validated['add_assignee_ids'] ?? [], $validated['remove_assignee_ids'] ?? []));

                if ($result['attached'] !== [] || $result['detached'] !== []) {
                    $changed[] = 'assignees';
                }
            }

            if (isset($validated['add_tag_ids']) || isset($validated['remove_tag_ids'])) {
                $current = $task->tags()->pluck('tags.id')->map(intval(...))->all();
                $result = $syncTags->handle($actor, $task, $this->applySetChange($current, $validated['add_tag_ids'] ?? [], $validated['remove_tag_ids'] ?? []));

                if ($result['attached'] !== [] || $result['detached'] !== []) {
                    $changed[] = 'tags';
                }
            }

            return $changed;
        });

        /** @var Task $fresh */
        $fresh = $task->fresh();

        return Response::structured([
            'changed' => $changed,
            'task' => $tasks->summary($fresh, $actor),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'task_id' => $schema->integer()->description('The task to change.')->required(),
            'title' => $schema->string()->max(255)->description('The new title.'),
            'client_description' => $schema->string()->nullable()->description('The whole new Client-side description, in Markdown. Clients see it. Null or "" clears it.'),
            'subcontractor_description' => $schema->string()->nullable()->description('The whole new Subcontractor-side description, in Markdown. Subcontractors see it. Null or "" clears it.'),
            'status' => $schema->string()->enum(array_map(fn (TaskStatus $status): string => $status->value, TaskStatus::cases())),
            'priority' => $schema->string()->enum(TaskPresenter::priorityNames()),
            'due_on' => $schema->string()->nullable()->description('The due date as YYYY-MM-DD, or null to remove it.'),
            'estimated_minutes' => $schema->integer()->nullable()->min(0)->description('The estimate in minutes, or null to remove it.'),
            'hidden_from_clients' => $schema->boolean()->description('Hide the task from clients.'),
            'hidden_from_subcontractors' => $schema->boolean()->description('Hide the task from subcontractors.'),
            'task_list_id' => $schema->integer()->description('Move the task to the end of this list in the same project.'),
            'add_assignee_ids' => $schema->array()->items($schema->integer())->description('User ids to assign (from get-project).'),
            'remove_assignee_ids' => $schema->array()->items($schema->integer())->description('User ids to unassign.'),
            'add_tag_ids' => $schema->array()->items($schema->integer())->description('Tag ids to add (from list-tags).'),
            'remove_tag_ids' => $schema->array()->items($schema->integer())->description('Tag ids to remove.'),
        ];
    }

    /**
     * The UpdateTask fields in the input, as the action takes them: descriptions as HTML and the priority as its value.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function fieldChanges(array $validated): array
    {
        $changes = [];

        foreach (UpdateTask::FIELDS as $field) {
            if (! array_key_exists($field, $validated)) {
                continue;
            }

            $value = $validated[$field];

            $changes[$field] = match ($field) {
                'client_description', 'subcontractor_description' => $this->markdownToHtml(is_string($value) ? $value : null),
                'priority' => TaskPresenter::priorityFromName((string) $value)?->value,
                default => $value,
            };
        }

        return $changes;
    }

    /**
     * The ids after adding and removing; an id both added and removed ends up removed.
     *
     * @param  array<int, int|string>  $current
     * @param  array<int, mixed>  $add
     * @param  array<int, mixed>  $remove
     * @return list<int>
     */
    private function applySetChange(array $current, array $add, array $remove): array
    {
        $ids = array_unique([...array_map(intval(...), $current), ...array_map(intval(...), $add)]);

        return array_values(array_diff($ids, array_map(intval(...), $remove)));
    }
}
