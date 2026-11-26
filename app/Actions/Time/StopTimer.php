<?php

namespace App\Actions\Time;

use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\Timer;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class StopTimer
{
    /**
     * Stop the user's running timer and record it as a time entry, in one transaction. The minutes round up to the next
     * whole minute (at least one), and the entry is dated on the day the timer started in the user's timezone.
     *
     * A user may always stop their own timer, even after losing access to its task: the work happened. Returns null
     * when no timer is running.
     */
    public function handle(User $user): ?TimeEntry
    {
        return DB::transaction(function () use ($user): ?TimeEntry {
            $timer = Timer::query()->whereBelongsTo($user)->lockForUpdate()->first();

            if ($timer === null) {
                return null;
            }

            $task = Task::withTrashed()->findOrFail($timer->task_id);
            $endedAt = now()->startOfSecond();
            $elapsedSeconds = max(0, $timer->started_at->diffInSeconds($endedAt));

            $entry = new TimeEntry([
                'task_id' => $task->id,
                'project_id' => $task->project_id,
                'spent_on' => UserTime::dateOf($timer->started_at, $user),
                'minutes' => max(1, (int) ceil($elapsedSeconds / 60)),
                'started_at' => $timer->started_at,
                'ended_at' => $endedAt,
                'description' => $timer->description,
                'billable' => $timer->billable,
            ]);
            $entry->user()->associate($user);
            $entry->save();

            $timer->delete();

            return $entry;
        });
    }
}
