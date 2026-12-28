<?php

namespace App\Mcp\Tools;

use App\Actions\Tasks\UpdateTask;
use App\Enums\TaskStatus;
use App\Mcp\Presenters\TaskPresenter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('begin-task')]
#[Description('Begin work on a task: set its status to In progress. Starting a timer is separate (start-timer).')]
#[IsIdempotent]
class BeginTaskTool extends TeamPmTool
{
    public function handle(Request $request, UpdateTask $updateTask, TaskPresenter $tasks): ResponseFactory
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'task_id' => ['required', 'integer'],
        ]);

        $task = $this->findTask($actor, $validated['task_id']);
        $diff = $updateTask->handle($actor, $task, ['status' => TaskStatus::InProgress->value]);

        return Response::structured([
            'changed' => $diff !== [],
            'task' => $tasks->summary($task->refresh(), $actor),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'task_id' => $schema->integer()->description('The task to begin.')->required(),
        ];
    }
}
