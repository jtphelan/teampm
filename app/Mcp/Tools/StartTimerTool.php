<?php

namespace App\Mcp\Tools;

use App\Actions\Time\StartTimer;
use App\Mcp\Presenters\TimePresenter;
use App\Models\Task;
use App\Models\Timer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('start-timer')]
#[Description('Start your timer on a task. You run one timer at a time: if it is already running on another task this fails and names that task, unless you pass stop_running true, which stops and records the running timer first. Starting the task that is already running changes nothing.')]
class StartTimerTool extends TeamPmTool
{
    public function handle(Request $request, StartTimer $startTimer, TimePresenter $time): ResponseFactory
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'task_id' => ['required', 'integer'],
            'description' => ['nullable', 'string', 'max:255'],
            'billable' => ['nullable', 'boolean'],
            'stop_running' => ['nullable', 'boolean'],
        ]);

        $task = $this->findTask($actor, $validated['task_id']);
        $running = Timer::query()->whereBelongsTo($actor)->with('task')->first();
        $replacesRunning = $running !== null && $running->task_id !== $task->id;

        if ($replacesRunning && ! ($validated['stop_running'] ?? false)) {
            $runningTask = Task::query()->visibleTo($actor)->find($running->task_id);

            throw ValidationException::withMessages([
                'stop_running' => __('Your timer is already running on :task. Pass stop_running true to stop and record it, then start this one.', [
                    'task' => $runningTask === null ? __('another task') : '#'.$runningTask->id.' “'.$runningTask->title.'”',
                ]),
            ]);
        }

        $timer = $startTimer->handle($actor, $task, $validated['description'] ?? null, (bool) ($validated['billable'] ?? true));

        return Response::structured([
            'timer' => $time->timer($timer->load('task'), $actor),
            'stopped_previous_timer' => $replacesRunning,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'task_id' => $schema->integer()->description('The task to time.')->required(),
            'description' => $schema->string()->max(255)->description('What you are working on.'),
            'billable' => $schema->boolean()->description('Whether the time is billable. Defaults to true.'),
            'stop_running' => $schema->boolean()->description('Stop and record a timer running on another task first.'),
        ];
    }
}
