<?php

namespace App\Mcp\Tools;

use App\Mcp\Presenters\TaskPresenter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get-task')]
#[Description('Get everything on one task: its fields, the Client and Subcontractor descriptions, assignees, tags, logged time and the latest comments on each side (with comment ids for transfers).')]
#[IsReadOnly]
class GetTaskTool extends TeamPmTool
{
    public function handle(Request $request, TaskPresenter $tasks): ResponseFactory
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'task_id' => ['required', 'integer'],
            'comments_per_side' => ['nullable', 'integer', 'min:0', 'max:50'],
        ]);

        $task = $this->findTask($actor, $validated['task_id']);

        return Response::structured($tasks->detail($task, $actor, (int) ($validated['comments_per_side'] ?? 10)));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'task_id' => $schema->integer()->description('The task id (a task written #123 has id 123).')->required(),
            'comments_per_side' => $schema->integer()->min(0)->max(50)->description('How many of the latest comments to include on each side. Defaults to 10.'),
        ];
    }
}
