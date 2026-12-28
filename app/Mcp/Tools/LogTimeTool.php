<?php

namespace App\Mcp\Tools;

use App\Actions\Time\LogTime;
use App\Actions\Time\UserTime;
use App\Mcp\Presenters\TimePresenter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('log-time')]
#[Description('Log time you spent on a task without a timer: 1 to 1,440 minutes on a day that is not in the future.')]
class LogTimeTool extends TeamPmTool
{
    public function handle(Request $request, LogTime $logTime, TimePresenter $time): ResponseFactory
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'task_id' => ['required', 'integer'],
            'minutes' => ['required', 'integer'],
            'spent_on' => ['nullable', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string'],
            'billable' => ['nullable', 'boolean'],
        ]);

        $task = $this->findTask($actor, $validated['task_id']);

        $entry = $logTime->handle(
            $actor,
            $task,
            $validated['spent_on'] ?? UserTime::today($actor),
            (int) $validated['minutes'],
            $validated['description'] ?? null,
            (bool) ($validated['billable'] ?? true),
        );

        return Response::structured([
            'entry' => $time->entry($entry->load('task'), $actor),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'task_id' => $schema->integer()->description('The task the time was spent on.')->required(),
            'minutes' => $schema->integer()->min(1)->max(1440)->description('Minutes spent, 1 to 1,440 (90 for an hour and a half).')->required(),
            'spent_on' => $schema->string()->description('The day as YYYY-MM-DD. Defaults to today in your timezone.'),
            'description' => $schema->string()->max(2000)->description('What you did.'),
            'billable' => $schema->boolean()->description('Whether the time is billable. Defaults to true.'),
        ];
    }
}
