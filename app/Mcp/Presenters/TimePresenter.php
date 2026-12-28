<?php

namespace App\Mcp\Presenters;

use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\Timer;
use App\Models\User;

/**
 * Time entries and running timers for MCP tool output.
 */
class TimePresenter
{
    public function __construct(private PersonPresenter $people) {}

    /**
     * @return array<string, mixed>
     */
    public function entry(TimeEntry $entry, User $viewer): array
    {
        return [
            'id' => $entry->id,
            'task' => $this->task($entry->task),
            'spent_on' => $entry->spent_on->toDateString(),
            'minutes' => $entry->minutes,
            'description' => $entry->description,
            'billable' => $entry->billable,
            'started_at' => $this->people->moment($entry->started_at, $viewer),
            'ended_at' => $this->people->moment($entry->ended_at, $viewer),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function timer(Timer $timer, User $viewer): array
    {
        return [
            'task' => $this->task($timer->task),
            'started_at' => $this->people->moment($timer->started_at, $viewer),
            'running_minutes' => (int) ceil($timer->started_at->diffInSeconds(now(), absolute: true) / 60),
            'description' => $timer->description,
            'billable' => $timer->billable,
        ];
    }

    /**
     * @return array{id: int, title: string, url: string}
     */
    private function task(Task $task): array
    {
        return ['id' => $task->id, 'title' => $task->title, 'url' => TaskPresenter::url($task)];
    }
}
