<?php

namespace App\Mcp\Tools;

use App\Actions\Time\StopTimer;
use App\Actions\Time\UpdateTimeEntry;
use App\Mcp\Presenters\TimePresenter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('stop-timer')]
#[Description('Stop your running timer and record the time as an entry on its task (rounded up to the minute, at most 12 hours). Pass a description to say what you did.')]
class StopTimerTool extends TeamPmTool
{
    public function handle(Request $request, StopTimer $stopTimer, UpdateTimeEntry $updateTimeEntry, TimePresenter $time): ResponseFactory
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $entry = $stopTimer->handle($actor);

        if ($entry === null) {
            return Response::structured(['stopped' => false, 'message' => __('No timer is running.')]);
        }

        if (isset($validated['description']) && trim($validated['description']) !== '') {
            $entry = $updateTimeEntry->handle($actor, $entry, $entry->spent_on, $entry->minutes, $validated['description'], $entry->billable);
        }

        return Response::structured([
            'stopped' => true,
            'entry' => $time->entry($entry->load('task'), $actor),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'description' => $schema->string()->max(2000)->description('What you did. Replaces the description the timer was started with.'),
        ];
    }
}
