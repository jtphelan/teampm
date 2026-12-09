<?php

namespace App\Actions\Time;

use App\Actions\Activity\RecordActivity;
use App\Actions\Time\Concerns\SerializesTimerChanges;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\Timer;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class StopTimer
{
    use SerializesTimerChanges;

    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * The longest time a timer records: a timer left running overnight is assumed to be forgotten, not worked.
     */
    public const int MAX_MINUTES = 720;

    /**
     * Stop the user's running timer and record it as a time entry, in one transaction. The minutes round up to the next
     * whole minute (at least one) and are capped at twelve hours, and the entry is dated on the day the timer started in
     * the user's timezone. A capped entry ends twelve hours after it started, so its times match its minutes.
     *
     * A user may always stop their own timer, even after losing access to its task: the work happened. Returns null
     * when no timer is running, or when $startedBefore is given and the running timer started at or after it.
     */
    public function handle(User $user, ?CarbonInterface $startedBefore = null): ?TimeEntry
    {
        return DB::transaction(function () use ($user, $startedBefore): ?TimeEntry {
            $this->lockTimerOwner($user);
            $timer = Timer::query()->whereBelongsTo($user)->lockForUpdate()->first();

            if ($timer === null || ($startedBefore !== null && $timer->started_at->gte($startedBefore))) {
                return null;
            }

            $task = Task::withTrashed()->findOrFail($timer->task_id);
            $endedAt = now()->startOfSecond();
            $elapsedSeconds = max(0, $timer->started_at->diffInSeconds($endedAt));
            $minutes = max(1, (int) ceil($elapsedSeconds / 60));

            if ($minutes > self::MAX_MINUTES) {
                $minutes = self::MAX_MINUTES;
                $endedAt = $timer->started_at->copy()->addMinutes(self::MAX_MINUTES);
            }

            $entry = new TimeEntry([
                'task_id' => $task->id,
                'project_id' => $task->project_id,
                'spent_on' => UserTime::dateOf($timer->started_at, $user),
                'minutes' => $minutes,
                'started_at' => $timer->started_at,
                'ended_at' => $endedAt,
                'description' => $timer->description,
                'billable' => $timer->billable,
            ]);
            $entry->user()->associate($user);
            $entry->save();

            $this->recordActivity->timeLogged($entry, $user);

            $timer->delete();

            return $entry;
        });
    }
}
