<?php

namespace App\Mcp\Tools;

use App\Actions\Tasks\CreateTask;
use App\Enums\TaskStatus;
use App\Mcp\Presenters\TaskPresenter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create-task')]
#[Description('Create a task at the end of a task list (list ids come from get-project). Descriptions are Markdown: the Client description is what clients see and the Subcontractor description is what subcontractors see. Assignees are notified by email. Returns the new task and its URL.')]
class CreateTaskTool extends TeamPmTool
{
    public function handle(Request $request, CreateTask $createTask, TaskPresenter $tasks): ResponseFactory
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'task_list_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:255'],
            'client_description' => ['nullable', 'string'],
            'subcontractor_description' => ['nullable', 'string'],
            'status' => ['nullable', Rule::enum(TaskStatus::class)],
            'priority' => ['nullable', Rule::in(TaskPresenter::priorityNames())],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'estimated_minutes' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'hidden_from_clients' => ['nullable', 'boolean'],
            'hidden_from_subcontractors' => ['nullable', 'boolean'],
            'assignee_ids' => ['nullable', 'array', 'max:50'],
            'assignee_ids.*' => ['integer'],
            'tag_ids' => ['nullable', 'array', 'max:50'],
            'tag_ids.*' => ['integer'],
        ]);

        $list = $this->findList($actor, $validated['task_list_id']);

        $data = array_filter([
            'title' => $validated['title'],
            'client_description' => $this->markdownToHtml($validated['client_description'] ?? null),
            'subcontractor_description' => $this->markdownToHtml($validated['subcontractor_description'] ?? null),
            'status' => $validated['status'] ?? null,
            'priority' => isset($validated['priority']) ? TaskPresenter::priorityFromName($validated['priority'])?->value : null,
            'due_on' => $validated['due_on'] ?? null,
            'estimated_minutes' => $validated['estimated_minutes'] ?? null,
            'hidden_from_clients' => $validated['hidden_from_clients'] ?? null,
            'hidden_from_subcontractors' => $validated['hidden_from_subcontractors'] ?? null,
            'assignees' => $validated['assignee_ids'] ?? null,
            'tags' => $validated['tag_ids'] ?? null,
        ], fn (mixed $value): bool => $value !== null);

        $task = $createTask->handle($actor, $list, $data);

        return Response::structured([
            'task' => $tasks->summary($task, $actor),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'task_list_id' => $schema->integer()->description('The list to add the task to.')->required(),
            'title' => $schema->string()->max(255)->description('The task title.')->required(),
            'client_description' => $schema->string()->description('The Client-side description, in Markdown. Clients see it.'),
            'subcontractor_description' => $schema->string()->description('The Subcontractor-side description, in Markdown. Subcontractors see it.'),
            'status' => $schema->string()->enum(array_map(fn (TaskStatus $status): string => $status->value, TaskStatus::cases()))->description('Defaults to not_started.'),
            'priority' => $schema->string()->enum(TaskPresenter::priorityNames())->description('Defaults to medium.'),
            'due_on' => $schema->string()->description('The due date as YYYY-MM-DD.'),
            'estimated_minutes' => $schema->integer()->min(0)->description('The estimate in minutes.'),
            'hidden_from_clients' => $schema->boolean()->description('Hide the task from clients. Defaults to false.'),
            'hidden_from_subcontractors' => $schema->boolean()->description('Hide the task from subcontractors. Defaults to false.'),
            'assignee_ids' => $schema->array()->items($schema->integer())->description('User ids to assign (from get-project).'),
            'tag_ids' => $schema->array()->items($schema->integer())->description('Tag ids to add (from list-tags).'),
        ];
    }
}
